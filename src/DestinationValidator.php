<?php

namespace PV\Redirects;

use function __;
use function array_intersect_key;
use function asort;
use function count;
use function get_option;
use function get_sites;
use function gmdate;
use function in_array;
use function is_array;
use function is_multisite;
use function min;
use function restore_current_blog;
use function switch_to_blog;
use function time;
use function update_option;
use function wp_clear_scheduled_hook;
use function wp_next_scheduled;
use function wp_schedule_event;
use function wp_schedule_single_event;

/**
 * The opt-in destination validator: a daily cron event that exists only while the
 * `validate_destinations` setting is on. It reads what was checked and when, checks only what
 * is due, and waits longer after every pass. Results live in the non-autoloaded option
 * `pv_redirects_validation`, keyed by destination, so rules that share a destination share one
 * check and a changed destination is due at once. See docs/decisions/0016.
 *
 * @phpstan-import-type Map from RedirectMap
 * @phpstan-import-type Verdict from DestinationChecker
 *
 * @phpstan-type Entry array{status: 'ok'|'broken'|'unknown', reason: string, code?: int, checked: int, due: int, streak: int}
 * @phpstan-type Result array{status: 'ok'|'broken'|'unknown'|'pending', message: string, checked_at: string|null, next_check_at: string|null}
 */
final class DestinationValidator {

	public const CRON_HOOK = 'pv_redirects_validate_destinations';

	private const OPTION = 'pv_redirects_validation';

	/** One-time event behind "Check all"; each batch schedules the next while work is left. */
	public const CHECK_ALL_HOOK = 'pv_redirects_check_all_destinations';

	/** HTTP requests per daily run, GET fallbacks and requests to this site included. */
	public const MAX_REQUESTS_PER_DAILY_RUN = 3;

	/** HTTP requests per "Check all" batch. Small and spaced out, so no site sees a burst. */
	public const MAX_REQUESTS_PER_BATCH = 5;

	private const SECONDS_BETWEEN_BATCHES = 15 * MINUTE_IN_SECONDS;

	/** Local lookups per run; each costs a few queries. */
	public const MAX_LOCAL_CHECKS_PER_RUN = 200;

	/** Checks in a row without any answer before an address is called broken. */
	private const NO_ANSWER_LIMIT = 3;

	/** Outcomes worth an early retry although they do not prove the destination broken. */
	private const INCONCLUSIVE_REASONS = [ 'no_answer', 'refused', 'server_error' ];

	/**
	 * WP-Cron runs late by a varying amount; without slack a daily check would skip days.
	 * Also the least time between two checks that count as separate evidence.
	 */
	private const EARLY_SECONDS = 12 * HOUR_IN_SECONDS;

	public static function isEnabled(): bool {
		return Settings::all()['validate_destinations'];
	}

	/**
	 * Make the cron event match the setting. RedirectMap::rebuild() calls this, and every
	 * settings write and activation ends in a rebuild.
	 */
	public static function syncSchedule( bool $is_enabled ): void {
		$is_scheduled = wp_next_scheduled( self::CRON_HOOK ) !== false;

		if ( $is_enabled && ! $is_scheduled ) {
			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		} elseif ( ! $is_enabled && $is_scheduled ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}

		if ( ! $is_enabled && self::isCheckAllRunning() ) {
			wp_clear_scheduled_hook( self::CHECK_ALL_HOOK );
		}
	}

	/** Activation hook: the map rebuild covers only the current site of a network. */
	public static function activate( bool $is_network_wide = false ): void {
		self::forEachSite( $is_network_wide, static fn () => self::syncSchedule( self::isEnabled() ) );
	}

	/** Deactivation hook. */
	public static function deactivate( bool $is_network_wide = false ): void {
		self::forEachSite( $is_network_wide, static fn () => self::syncSchedule( false ) );
	}

	/** Daily cron callback. */
	public static function run(): void {
		if ( ! self::isEnabled() ) {
			self::syncSchedule( false );

			return;
		}

		// The batches cover everything that is due; running both would add up to a burst.
		if ( ! self::isCheckAllRunning() ) {
			self::checkDue( self::MAX_REQUESTS_PER_DAILY_RUN );
		}
	}

	/** "Check all" cron callback: one batch, then another later if anything is still due. */
	public static function runCheckAllBatch(): void {
		if ( ! self::isEnabled() ) {
			self::syncSchedule( false );

			return;
		}

		if ( self::checkDue( self::MAX_REQUESTS_PER_BATCH ) > 0 ) {
			wp_schedule_single_event( time() + self::SECONDS_BETWEEN_BATCHES, self::CHECK_ALL_HOOK );
		}
	}

	/**
	 * Make every destination due and start checking in batches. Does nothing while a previous
	 * start is still at work, so a second click cannot repeat finished requests.
	 */
	public static function startCheckAll(): void {
		if ( self::isCheckAllRunning() ) {
			return;
		}

		$entries = self::load();

		foreach ( $entries as $destination => $entry ) {
			$entries[$destination]['due'] = 0;
		}

		update_option( self::OPTION, $entries, false );
		wp_schedule_single_event( time(), self::CHECK_ALL_HOOK );
	}

	public static function isCheckAllRunning(): bool {
		return wp_next_scheduled( self::CHECK_ALL_HOOK ) !== false;
	}

	/** How many distinct destinations are due for a check. */
	public static function countDue(): int {
		$map = RedirectMap::getShape();

		return $map['v'] === 0 ? 0 : count( self::dueDestinations( self::destinations( $map ), self::load(), time() ) );
	}

	/**
	 * Check what is due, within the limits, and save only when something changed.
	 *
	 * @return int How many destinations are still due.
	 */
	private static function checkDue( int $requests_left ): int {
		$map = RedirectMap::getShape();

		if ( $map['v'] === 0 ) {
			return 0;
		}

		$now          = time();
		$stored       = self::load();
		$destinations = self::destinations( $map );
		// Forget destinations that no rule uses any more.
		$entries           = array_intersect_key( $stored, $destinations );
		$local_checks_left = self::MAX_LOCAL_CHECKS_PER_RUN;

		foreach ( self::dueDestinations( $destinations, $entries, $now ) as $destination => $unused ) {
			$classified   = DestinationChecker::classify( (string) $destination );
			$previous     = $entries[$destination] ?? null;
			$used_request = false;

			if ( $classified['kind'] === 'settled' ) {
				$verdict = $classified['verdict'];
			} elseif ( $classified['kind'] === 'local' ) {
				if ( $local_checks_left === 0 ) {
					continue;
				}

				--$local_checks_left;
				$verdict = DestinationChecker::checkLocal( $classified['url'], $classified['path'], $classified['query'], $map );

				if ( $verdict['reason'] === 'unconfirmed' ) {
					$confirmed = DestinationChecker::checkByRequest( $classified['url'], $requests_left, 'GET' );

					if ( $confirmed === null ) {
						// Still due, but behind the others, so waiting entries cannot use up every lookup.
						$entries[$destination] = $previous !== null && $previous['status'] === 'broken'
							? [ 'due' => $now ] + $previous
							: $verdict + [ 'checked' => $now, 'due' => $now, 'streak' => 1 ];
						continue;
					}

					$verdict      = $confirmed;
					$used_request = true;
				}
			} else {
				$verdict      = DestinationChecker::checkByRequest( $classified['url'], $requests_left );
				$used_request = true;

				if ( $verdict === null ) {
					// Still due; both limits leave room for a whole check at the start of a run.
					continue;
				}
			}

			$entries[$destination] = self::entry( $verdict, $previous, $used_request, $now );
		}

		if ( $entries !== $stored ) {
			update_option( self::OPTION, $entries, false );
		}

		return count( self::dueDestinations( $destinations, $entries, $now ) );
	}

	/**
	 * What is due, longest overdue first, so a backlog is worked through evenly.
	 *
	 * @param  array<array-key, true>   $destinations
	 * @param  array<array-key, Entry>  $entries
	 *
	 * @return array<array-key, int>
	 */
	private static function dueDestinations( array $destinations, array $entries, int $now ): array {
		$due = [];

		foreach ( $destinations as $destination => $unused ) {
			$due_at = $entries[$destination]['due'] ?? 0;

			if ( $due_at <= $now + self::EARLY_SECONDS ) {
				$due[$destination] = $due_at;
			}
		}

		asort( $due );

		return $due;
	}

	/**
	 * Every stored result by destination. Read once per listing and pass to resultFor().
	 *
	 * @return array<array-key, Entry>
	 */
	public static function load(): array {
		$stored = get_option( self::OPTION, [] );

		/** @var array<array-key, Entry> */
		return is_array( $stored ) ? $stored : [];
	}

	/**
	 * The result for one destination, ready to show.
	 *
	 * @param  array<array-key, Entry>  $entries
	 *
	 * @return Result
	 */
	public static function resultFor( string $destination, array $entries ): array {
		$entry = $entries[$destination] ?? null;

		if ( $entry === null ) {
			return [
				'status'        => 'pending',
				'message'       => __( 'Not checked yet.', 'pv-redirects' ),
				'checked_at'    => null,
				'next_check_at' => null,
			];
		}

		return [
			'status'        => $entry['status'],
			'message'       => DestinationChecker::describe( $destination, $entry['reason'], $entry['code'] ?? 0 ),
			'checked_at'    => gmdate( 'Y-m-d\TH:i:s\Z', $entry['checked'] ),
			// Null when it is due already.
			'next_check_at' => $entry['due'] > time() ? gmdate( 'Y-m-d\TH:i:s\Z', $entry['due'] ) : null,
		];
	}

	/**
	 * Record a verdict and decide when to look again: the first wait, doubled for every check
	 * in a row with the same reason, up to a cap. Checks close together count once: several
	 * "Check all" runs in an hour say nothing about the coming weeks.
	 *
	 * @param  Verdict     $verdict
	 * @param  Entry|null  $previous
	 *
	 * @return Entry
	 */
	private static function entry( array $verdict, ?array $previous, bool $used_request, int $now ): array {
		$streak = 1;

		if ( $previous !== null && $previous['reason'] === $verdict['reason'] ) {
			$streak = $previous['streak'] + ( $now - $previous['checked'] >= self::EARLY_SECONDS ? 1 : 0 );
		}

		if ( $verdict['reason'] === 'no_answer' && $streak >= self::NO_ANSWER_LIMIT ) {
			$verdict['status'] = 'broken';
		}

		$needs_retry = $verdict['status'] === 'broken' || in_array( $verdict['reason'], self::INCONCLUSIVE_REASONS, true );

		if ( $used_request ) {
			[ $first_days, $most_days ] = $needs_retry ? [ 1, 30 ] : [ 7, 90 ];
		} else {
			[ $first_days, $most_days ] = $needs_retry ? [ 1, 7 ] : [ 1, 30 ];
		}

		// The cap is reached long before 2^10.
		$days = min( $most_days, $first_days * 2 ** min( $streak - 1, 10 ) );

		return $verdict + [
			'checked' => $now,
			'due'     => $now + $days * DAY_IN_SECONDS,
			'streak'  => $streak,
		];
	}

	/**
	 * Every distinct destination visitors can be sent to, as array keys.
	 *
	 * @param  Map  $map
	 *
	 * @return array<array-key, true>
	 */
	private static function destinations( array $map ): array {
		$destinations = [];

		foreach ( [ $map['exact'], $map['wildcards'], $map['posts'] ] as $rules ) {
			foreach ( $rules as $rule ) {
				$destinations[$rule['to']] = true;
			}
		}

		return $destinations;
	}

	/**
	 * @param  callable(): void  $callback
	 */
	private static function forEachSite( bool $is_network_wide, callable $callback ): void {
		if ( ! $is_network_wide || ! is_multisite() ) {
			$callback();

			return;
		}

		foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $site_id ) {
			switch_to_blog( (int) $site_id );
			$callback();
			restore_current_blog();
		}
	}
}
