<?php

namespace PV\Redirects;

use function __;
use function array_intersect_key;
use function asort;
use function count;
use function delete_option;
use function get_option;
use function get_sites;
use function gmdate;
use function in_array;
use function is_array;
use function is_multisite;
use function is_numeric;
use function min;
use function restore_current_blog;
use function switch_to_blog;
use function time;
use function update_option;
use function wp_cache_delete;
use function wp_clear_scheduled_hook;
use function wp_generate_uuid4;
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

	/** When "Check all" was started; exists only while it is at work. */
	private const CHECK_ALL_OPTION = 'pv_redirects_check_all_started';

	private const LOCK_OPTION = 'pv_redirects_validation_lock';

	/** Well above the longest run, so only a run that died loses its lock. */
	private const LOCK_SECONDS = 5 * MINUTE_IN_SECONDS;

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
			if ( wp_next_scheduled( self::CHECK_ALL_HOOK ) === false ) {
				delete_option( self::CHECK_ALL_OPTION ); // A start left from before checks were off.
			}

			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		} elseif ( ! $is_enabled && ( $is_scheduled || wp_next_scheduled( self::CHECK_ALL_HOOK ) !== false ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			wp_clear_scheduled_hook( self::CHECK_ALL_HOOK );
			delete_option( self::CHECK_ALL_OPTION );
		}
	}

	/** Activation hook: the map rebuild covers only the current site of a network. */
	public static function activate( bool $is_network_wide = false ): void {
		self::forEachSite( $is_network_wide, static fn () => self::syncSchedule( self::isEnabled() ) );
	}

	/** Deactivation hook. */
	public static function deactivate( bool $is_network_wide = false ): void {
		self::forEachSite(
			$is_network_wide,
			static function (): void {
				self::syncSchedule( false );
				delete_option( self::CHECK_ALL_OPTION );
			}
		);
	}

	/** Daily cron callback. */
	public static function run(): void {
		if ( ! self::isEnabled() ) {
			self::syncSchedule( false );

			return;
		}

		// The batches cover every destination; running both would add up to a burst.
		if ( self::isCheckAllRunning() ) {
			self::resumeCheckAll();

			return;
		}

		self::checkDue( self::MAX_REQUESTS_PER_DAILY_RUN, null );
	}

	/** "Check all" cron callback: one batch, then another later while anything is left. */
	public static function runCheckAllBatch(): void {
		if ( ! self::isEnabled() ) {
			self::syncSchedule( false );
			delete_option( self::CHECK_ALL_OPTION );

			return;
		}

		$started_at = self::checkAllStartedAt();

		if ( $started_at === null ) {
			return;
		}

		$remaining = self::checkDue( self::MAX_REQUESTS_PER_BATCH, $started_at );

		// Checks may have been turned off meanwhile; that removes the start time.
		wp_cache_delete( self::CHECK_ALL_OPTION, 'options' );

		if ( self::checkAllStartedAt() === null ) {
			return;
		}

		if ( $remaining === 0 ) {
			delete_option( self::CHECK_ALL_OPTION );
			wp_clear_scheduled_hook( self::CHECK_ALL_HOOK );
		} elseif ( wp_next_scheduled( self::CHECK_ALL_HOOK ) === false ) {
			wp_schedule_single_event( time() + self::SECONDS_BETWEEN_BATCHES, self::CHECK_ALL_HOOK );
		}
	}

	/**
	 * Start checking everything in batches. Does nothing while a previous start is still at
	 * work, so a second click cannot repeat finished requests. Only the start time is stored:
	 * whatever was last checked before it is left to do, and a run in progress cannot
	 * overwrite that.
	 */
	public static function startCheckAll(): void {
		if ( ! self::isCheckAllRunning() ) {
			update_option( self::CHECK_ALL_OPTION, time(), false );
		}

		self::resumeCheckAll();
	}

	public static function isCheckAllRunning(): bool {
		return self::checkAllStartedAt() !== null;
	}

	/** How many distinct destinations wait for a check, by "Check all" while it runs. */
	public static function countDue(): int {
		$map = RedirectMap::getShape();

		return $map['v'] === 0 ? 0 : count( self::dueDestinations( self::destinations( $map ), self::load(), time(), self::checkAllStartedAt() ) );
	}

	private static function checkAllStartedAt(): ?int {
		$started_at = get_option( self::CHECK_ALL_OPTION, null );

		return is_numeric( $started_at ) ? (int) $started_at : null;
	}

	/**
	 * Make sure a batch is scheduled: now, or after the usual pause when a run is at work, so
	 * that the two do not add up to a burst. Also repairs a lost event.
	 */
	private static function resumeCheckAll(): void {
		if ( wp_next_scheduled( self::CHECK_ALL_HOOK ) === false ) {
			wp_schedule_single_event( time() + ( self::isLocked() ? self::SECONDS_BETWEEN_BATCHES : 0 ), self::CHECK_ALL_HOOK );
		}
	}

	private static function isLocked(): bool {
		return self::isLiveLock( self::readLock() );
	}

	/** A lock is "<time>:<unique id>". */
	private static function isLiveLock( ?string $lock ): bool {
		return $lock !== null && (int) $lock > time() - self::LOCK_SECONDS;
	}

	/** Read past the object cache: another process may hold the lock. */
	private static function readLock(): ?string {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * One run at a time: two would exceed the limits and overwrite each other's results.
	 *
	 * @return string|null The lock to release; null when another run holds it.
	 */
	private static function acquireLock(): ?string {
		global $wpdb;

		$existing = self::readLock();

		if ( self::isLiveLock( $existing ) ) {
			return null;
		}

		if ( $existing !== null ) {
			self::releaseLock( $existing ); // Left behind by a run that died.
		}

		$lock = time().':'.wp_generate_uuid4();

		// INSERT IGNORE lets only one process win, like WP_Upgrader::create_lock().
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::LOCK_OPTION, $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		return $inserted === 1 ? $lock : null;
	}

	/** Remove exactly this lock, never one that another process took in the meantime. */
	private static function releaseLock( string $lock ): void {
		global $wpdb;

		$wpdb->delete( $wpdb->options, [ 'option_name' => self::LOCK_OPTION, 'option_value' => $lock ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Check what is due while holding the lock.
	 *
	 * @param  int|null  $check_all_started_at  Null for the daily schedule.
	 *
	 * @return int|null How many destinations are left; null when another run is at work.
	 */
	private static function checkDue( int $requests_left, ?int $check_all_started_at ): ?int {
		$lock = self::acquireLock();

		if ( $lock === null ) {
			return null;
		}

		try {
			return self::checkDueLocked( $requests_left, $check_all_started_at );
		} finally {
			self::releaseLock( $lock );
		}
	}

	/**
	 * Check what is due, within the limits, and save only when something changed.
	 *
	 * @return int How many destinations are left.
	 */
	private static function checkDueLocked( int $requests_left, ?int $check_all_started_at ): int {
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

		foreach ( self::dueDestinations( $destinations, $entries, $now, $check_all_started_at ) as $destination => $unused ) {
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
						// An earlier answer stands until the next one, except that the page was there.
						$entries[$destination] = $previous !== null && $previous['reason'] !== 'found'
							? [ 'due' => $now ] + $previous
							: $verdict + [ 'checked' => 0, 'due' => $now, 'streak' => 1 ];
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

		return count( self::dueDestinations( $destinations, $entries, $now, $check_all_started_at ) );
	}

	/**
	 * What is due, longest overdue first, so a backlog is worked through evenly. "Check all"
	 * goes by the last check instead of the schedule, so each destination gets one turn.
	 *
	 * @param  array<array-key, true>   $destinations
	 * @param  array<array-key, Entry>  $entries
	 *
	 * @return array<array-key, int>
	 */
	private static function dueDestinations( array $destinations, array $entries, int $now, ?int $check_all_started_at ): array {
		$due = [];

		foreach ( $destinations as $destination => $unused ) {
			$due_at = $entries[$destination]['due'] ?? 0;
			$is_due = $check_all_started_at === null
				? $due_at <= $now + self::EARLY_SECONDS
				: ( $entries[$destination]['checked'] ?? 0 ) < $check_all_started_at;

			if ( $is_due ) {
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
			'checked_at'    => $entry['checked'] > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $entry['checked'] ) : null,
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
