<?php

namespace PV\Redirects;

use function __;
use function array_intersect_key;
use function asort;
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

	/** HTTP requests per run, fallbacks and followed redirects included. */
	public const MAX_EXTERNAL_REQUESTS_PER_RUN = 3;

	/** Local lookups per run; each costs a few queries. */
	public const MAX_LOCAL_CHECKS_PER_RUN = 200;

	/** Checks in a row without any answer before an address is called broken. */
	private const NO_ANSWER_LIMIT = 3;

	/** Outcomes worth an early retry although they do not prove the destination broken. */
	private const INCONCLUSIVE_REASONS = [ 'no_answer', 'refused', 'server_error', 'too_many_redirects' ];

	/** WP-Cron runs late by a varying amount; without slack a daily check would skip days. */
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
	}

	/** Activation hook: the map rebuild covers only the current site of a network. */
	public static function activate( bool $is_network_wide = false ): void {
		self::forEachSite( $is_network_wide, static fn () => self::syncSchedule( self::isEnabled() ) );
	}

	/** Deactivation hook. */
	public static function deactivate( bool $is_network_wide = false ): void {
		self::forEachSite( $is_network_wide, static fn () => self::syncSchedule( false ) );
	}

	/**
	 * Cron callback: check what is due, within the limits, and save only when something changed.
	 */
	public static function run(): void {
		if ( ! self::isEnabled() ) {
			self::syncSchedule( false );

			return;
		}

		$map = RedirectMap::getShape();

		if ( $map['v'] === 0 ) {
			return;
		}

		$now          = time();
		$stored       = self::load();
		$destinations = self::destinations( $map );
		// Forget destinations that no rule uses any more.
		$entries = array_intersect_key( $stored, $destinations );
		$due     = [];

		foreach ( $destinations as $destination => $unused ) {
			$due_at = $entries[$destination]['due'] ?? 0;

			if ( $due_at <= $now + self::EARLY_SECONDS ) {
				$due[$destination] = $due_at;
			}
		}

		// Longest overdue first, so a backlog is worked through evenly.
		asort( $due );

		$local_checks_left = self::MAX_LOCAL_CHECKS_PER_RUN;
		$requests_left     = self::MAX_EXTERNAL_REQUESTS_PER_RUN;

		foreach ( $due as $destination => $unused ) {
			$classified  = DestinationChecker::classify( (string) $destination );
			$is_external = false;

			if ( $classified['kind'] === 'settled' ) {
				$verdict = $classified['verdict'];
			} elseif ( $classified['kind'] === 'local' ) {
				if ( $local_checks_left === 0 ) {
					continue;
				}

				--$local_checks_left;
				$verdict = DestinationChecker::checkLocal( $classified['url'], $classified['path'], $classified['query'], $map );
			} else {
				if ( $requests_left === 0 ) {
					continue;
				}

				$is_external  = true;
				$had_full_run = $requests_left === self::MAX_EXTERNAL_REQUESTS_PER_RUN;
				$verdict      = DestinationChecker::checkExternal( $classified['url'], $requests_left );

				if ( $verdict === null ) {
					if ( ! $had_full_run ) {
						// Still due, so it goes ahead next time with every request available.
						continue;
					}

					$verdict = [ 'status' => 'unknown', 'reason' => 'too_many_redirects' ];
				}
			}

			$entries[$destination] = self::entry( $verdict, $entries[$destination] ?? null, $is_external, $now );
		}

		if ( $entries !== $stored ) {
			update_option( self::OPTION, $entries, false );
		}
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
			'next_check_at' => gmdate( 'Y-m-d\TH:i:s\Z', $entry['due'] ),
		];
	}

	/**
	 * Record a verdict and decide when to look again: the first wait, doubled for every check
	 * in a row with the same reason, up to a cap.
	 *
	 * @param  Verdict     $verdict
	 * @param  Entry|null  $previous
	 *
	 * @return Entry
	 */
	private static function entry( array $verdict, ?array $previous, bool $is_external, int $now ): array {
		$streak = $previous !== null && $previous['reason'] === $verdict['reason'] ? $previous['streak'] + 1 : 1;

		if ( $verdict['reason'] === 'no_answer' && $streak >= self::NO_ANSWER_LIMIT ) {
			$verdict['status'] = 'broken';
		}

		$needs_retry = $verdict['status'] === 'broken' || in_array( $verdict['reason'], self::INCONCLUSIVE_REASONS, true );

		if ( $is_external ) {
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
