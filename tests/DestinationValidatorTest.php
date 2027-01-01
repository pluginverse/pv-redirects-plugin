<?php

namespace PV\Redirects\Tests;

use PV\Redirects\DestinationChecker;
use PV\Redirects\DestinationValidator;
use PV\Redirects\OptionStore;
use PV\Redirects\PostMetaStore;
use PV\Redirects\RedirectMap;
use PV\Redirects\Settings;
use WP_Error;
use WP_REST_Request;

use function add_filter;
use function array_column;
use function get_option;
use function get_permalink;
use function update_option;
use function wp_next_scheduled;

/**
 * The opt-in destination validator: schedule, limits, back-off, verdicts, and where results
 * show. Every HTTP request is answered by a filter: 404 on this site, 200 elsewhere.
 */
final class DestinationValidatorTest extends TestCase {

	private const HOOK   = 'pv_redirects_validate_destinations';
	private const CHECK_ALL_HOOK = 'pv_redirects_check_all_destinations';
	private const OPTION = 'pv_redirects_validation';

	/** @var list<string> "METHOD url" of every request made. */
	private array $requests = [];

	/** @var array<string, array{int, string}|WP_Error> Answer by "METHOD url" or url: [status, location]. */
	private array $answers = [];

	protected function setUp(): void {
		parent::setUp();

		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies(); // The category and tag rules depend on the structure above.
		flush_rewrite_rules( false );
		$this->requests = [];
		$this->answers  = [];

		add_filter( 'pre_http_request', function ( mixed $pre, array $arguments, string $url ): array|WP_Error {
			$request          = $arguments['method'].' '.$url;
			$this->requests[] = $request;
			static::assertSame( 0, $arguments['redirection'], 'WordPress must not follow redirects uncounted' );
			static::assertTrue( $arguments['reject_unsafe_urls'] );
			$answer = $this->answers[$request] ?? $this->answers[$url] ?? [ str_starts_with( $url, home_url() ) ? 404 : 200, '' ];

			return $answer instanceof WP_Error ? $answer : [
				'headers'  => $answer[1] === '' ? [] : [ 'location' => $answer[1] ],
				'body'     => '',
				'response' => [ 'code' => $answer[0], 'message' => '' ],
				'cookies'  => [],
				'filename' => null,
			];
		}, 10, 3 );
	}

	// ---------------------------------------------------------------- schedule

	public function testOffByDefaultWithoutEventOrResults(): void {
		OptionStore::set( '/old/', 'http://some-section/some-page/', 301 );
		DestinationValidator::run();

		static::assertFalse( Settings::get( 'validate_destinations' ) );
		static::assertFalse( wp_next_scheduled( self::HOOK ) );
		static::assertFalse( get_option( self::OPTION ) );
	}

	public function testSettingAddsAndRemovesOneDailyEvent(): void {
		$this->turnOn();
		$scheduled = wp_next_scheduled( self::HOOK );
		static::assertNotFalse( $scheduled );
		static::assertSame( 'daily', wp_get_schedule( self::HOOK ) );

		RedirectMap::rebuild();
		static::assertSame( $scheduled, wp_next_scheduled( self::HOOK ), 'A rebuild keeps the event as it is' );

		Settings::update( [ 'validate_destinations' => false ] );
		static::assertFalse( wp_next_scheduled( self::HOOK ) );
	}

	public function testDeactivationRemovesAndActivationRestoresEvent(): void {
		$this->turnOn();
		DestinationValidator::deactivate();
		static::assertFalse( wp_next_scheduled( self::HOOK ) );
		DestinationValidator::activate();
		static::assertNotFalse( wp_next_scheduled( self::HOOK ) );
	}

	public function testLeftoverEventRemovesItselfWhenOff(): void {
		wp_schedule_event( time(), 'daily', self::HOOK );
		DestinationValidator::run();
		static::assertFalse( wp_next_scheduled( self::HOOK ) );
	}

	public function testSwitchingTheSettingIsNotARedirectChange(): void {
		RedirectMap::rebuild();
		$fired = did_action( 'pv/redirects/changed' );
		$this->turnOn();
		static::assertSame( $fired, did_action( 'pv/redirects/changed' ) );
		static::assertArrayNotHasKey( 'validate_destinations', RedirectMap::get()['settings'] );
	}

	// ---------------------------------------------------------------- verdicts without requests

	public function testSingleLabelHostIsReportedWithItsLikelyPathAndNeverRewritten(): void {
		$this->check( 'http://some-section/some-page/' );

		static::assertSame( 'broken', $this->statusOf( 'http://some-section/some-page/' ) );
		$message = DestinationValidator::resultFor( 'http://some-section/some-page/', DestinationValidator::load() )['message'];
		static::assertStringContainsString( '"some-section" is not a full domain name', $message );
		static::assertStringContainsString( '/some-section/some-page/', $message );
		static::assertSame( 'http://some-section/some-page/', OptionStore::get( '/source-0/' )['to'] );
		static::assertSame( [], $this->requests );
	}

	/**
	 * @dataProvider settledDestinations
	 */
	public function testClassifiesWithoutIo( string $destination, string $status, string $reason ): void {
		$classified = DestinationChecker::classify( $destination );
		static::assertSame( 'settled', $classified['kind'] );
		static::assertSame( [ 'status' => $status, 'reason' => $reason ], $classified['verdict'] );
	}

	/** @return array<string, array{string, string, string}> */
	public function settledDestinations(): array {
		return [
			'single label'          => [ 'https://intranet', 'broken', 'no_domain' ],
			'single label and dot'  => [ 'http://section./page', 'broken', 'no_domain' ],
			'single label wildcard' => [ 'http://section/*', 'broken', 'no_domain' ],
			'no host'               => [ 'http:/page/', 'broken', 'no_domain' ],
			'three slashes'         => [ 'http:///page/', 'broken', 'no_domain' ],
			'email'                 => [ 'mailto:a@example.com', 'unknown', 'not_web_address' ],
			'local wildcard'        => [ '/new/*', 'unknown', 'wildcard' ],
			'external wildcard'     => [ 'https://example.com/*', 'unknown', 'wildcard' ],
		];
	}

	public function testHomeHostIsLocalEvenWithoutADot(): void {
		update_option( 'home', 'http://localhost:8888/blog' );

		static::assertSame( 'local', DestinationChecker::classify( 'http://localhost:8888/blog/page/' )['kind'] );
		static::assertSame( '/page/', DestinationChecker::classify( '/page/' )['path'] );
		static::assertSame( 'outside_site', DestinationChecker::classify( 'http://localhost:8888/blogger/' )['verdict']['reason'] );
		static::assertSame( 'no_domain', DestinationChecker::classify( 'http://localhost/blog/page/' )['verdict']['reason'] );
	}

	public function testLocalDestinations(): void {
		$parent    = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'parent' ] );
		$child     = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'child', 'post_parent' => $parent ] );
		$draft     = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		$permalink = get_permalink( $child );
		self::factory()->category->create( [ 'slug' => 'news' ] );

		$expected = [
			'/'                     => [ 'ok', 'found' ],
			'/parent/child/'        => [ 'ok', 'found' ],
			'parent'                => [ 'ok', 'found' ],
			$permalink.'#part'      => [ 'ok', 'found' ],
			(string) $child         => [ 'ok', 'found' ],
			'/category/news/'       => [ 'unknown', 'not_a_page' ],
			'/files/report.pdf'     => [ 'unknown', 'not_a_page' ],
			'/wp-content/uploads/'  => [ 'unknown', 'not_a_page' ],
			'/?s=term'              => [ 'unknown', 'not_a_page' ],
		];
		$this->check( ...array_map( 'strval', array_keys( $expected ) ) );

		foreach ( $expected as $destination => [ $status, $reason ] ) {
			$entry = DestinationValidator::load()[$destination];
			static::assertSame( [ $status, $reason ], [ $entry['status'], $entry['reason'] ], (string) $destination );
		}

		static::assertSame( [], $this->requests, 'These local addresses never cause a request' );

		// Only a page that looks missing is confirmed by asking the site itself.
		$this->check( (string) $draft, '/?p=99999999', '/parent/nothing-here/' );
		static::assertSame( [ 'gone', 'gone', 'gone' ], array_column( DestinationValidator::load(), 'reason' ) );
		static::assertSame(
			[ 'GET '.home_url( "/?p=$draft" ), 'GET '.home_url( '/?p=99999999' ), 'GET '.home_url( '/parent/nothing-here/' ) ],
			$this->requests
		);
	}

	public function testPageThatOnlyAPluginKnowsPasses(): void {
		$this->answers = [
			home_url( '/generated/' ) => [ 200, '' ],
			home_url( '/renamed/' )   => [ 301, home_url( '/new-name/' ) ],
		];
		$this->check( '/generated/', '/renamed/' );
		static::assertSame( [ 'ok', 'ok' ], array_column( DestinationValidator::load(), 'status' ) );
	}

	public function testMissingPageWaitsForARequestAndStaysBrokenMeanwhile(): void {
		$this->check( '/gone-1/', '/gone-2/', '/gone-3/', '/gone-4/' );
		static::assertSame( [ 'broken', 'broken', 'broken', 'unknown' ], array_column( DestinationValidator::load(), 'status' ) );
		static::assertNull( DestinationValidator::resultFor( '/gone-4/', DestinationValidator::load() )['next_check_at'] );

		$this->makeDueAndRun( false );
		static::assertCount( 6, $this->requests );
		static::assertSame( 'broken', $this->statusOf( '/gone-3/' ) );

		DestinationValidator::run();
		static::assertSame( [ 'broken', 'broken', 'broken', 'broken' ], array_column( DestinationValidator::load(), 'status' ) );
	}

	public function testCustomRewriteRuleIsUnknown(): void {
		add_rewrite_rule( '^calculator/?$', 'index.php?calculator=1', 'top' );
		flush_rewrite_rules( false );
		$this->check( '/calculator/' );
		static::assertSame( 'unknown', $this->statusOf( '/calculator/' ) );
	}

	public function testPlainPermalinksProveNothingAboutPaths(): void {
		$this->set_permalink_structure( '' );
		$this->check( '/some-path/' );
		static::assertSame( 'unknown', $this->statusOf( '/some-path/' ) );
	}

	public function testRuleChainsAndLoops(): void {
		OptionStore::set( '/first/', '/second/', 301 );
		OptionStore::set( '/second/', '/missing-target/', 302 );
		OptionStore::set( '/slash/', '/slash', 301 );
		OptionStore::set( '/ping/', '/pong/', 301 );
		OptionStore::set( '/pong/', '/ping/', 301 );
		OptionStore::set( '/grow/*', '/grow/more/*', 301 );
		OptionStore::set( '/enter/', '/grow/x', 301 );
		$this->turnOn();
		DestinationValidator::run();

		static::assertSame( 'redirect', DestinationValidator::load()['/second/']['reason'] );
		static::assertSame( 'gone', DestinationValidator::load()['/missing-target/']['reason'] );

		foreach ( [ '/slash', '/ping/', '/pong/', '/grow/x' ] as $looping ) {
			static::assertSame( 'loop', DestinationValidator::load()[$looping]['reason'], $looping );
		}
	}

	public function testChainsEndWhereRedirectsDoNotRun(): void {
		OptionStore::set( '/wp*', '/hub/', 301 );
		OptionStore::set( '/hub/', '/wp-admin/', 301 );
		OptionStore::set( '/go/', '/hub/', 301 );
		OptionStore::set( '/plain/', '/plain/?action=no-redirect', 301 );
		$this->turnOn();
		DestinationValidator::run();
		static::assertSame( 'redirect', DestinationValidator::load()['/hub/']['reason'] );
		static::assertNotSame( 'loop', DestinationValidator::load()['/plain/?action=no-redirect']['reason'] );
	}

	public function testChainsCarryTheQueryLikeRealRedirects(): void {
		OptionStore::set( '/promo/', '/landing/?v=2', 302 );
		OptionStore::set( '/landing/', '/target/', 302 );
		OptionStore::set( '/target/?v=2', '/final/', 302 );
		OptionStore::set( '/target/', '/landing/', 302 );
		OptionStore::set( '/start/', '/new/?src=old', 302 );
		OptionStore::set( '/new/?src=old', '/step/', 302 );
		OptionStore::set( '/step/?src=old', '/new/', 302 );
		$this->turnOn();
		DestinationValidator::run();
		static::assertSame( 'redirect', DestinationValidator::load()['/landing/?v=2']['reason'] );
		static::assertSame( 'loop', DestinationValidator::load()['/new/?src=old']['reason'] );
	}

	public function testPostRedirectingToItsOwnIdIsALoop(): void {
		$post_id = self::factory()->post->create();
		PostMetaStore::set( $post_id, (string) $post_id, 301, true );
		$this->turnOn();
		DestinationValidator::run();
		static::assertSame( 'loop', DestinationValidator::load()[$post_id]['reason'] );
	}

	public function testLoopBetweenPostsByIdIsFound(): void {
		[ $first, $second ] = self::factory()->post->create_many( 2 );
		PostMetaStore::set( $first, (string) $second, 302, true );
		PostMetaStore::set( $second, (string) $first, 302, true );
		$this->turnOn();
		DestinationValidator::run();
		static::assertSame( [ 'loop', 'loop' ], array_column( DestinationValidator::load(), 'reason' ) );
	}

	public function testPostRedirectingToItselfWithoutRedirectsIsNotALoop(): void {
		$post_id = self::factory()->post->create();
		PostMetaStore::set( $post_id, "/?p=$post_id&action=no-redirect", 302, true );
		$this->turnOn();
		DestinationValidator::run();
		static::assertSame( [ 'found' ], array_column( DestinationValidator::load(), 'reason' ) );
	}

	public function testRenamedPostRedirectingToItsNewAddressIsALoop(): void {
		$post_id = self::factory()->post->create( [ 'post_name' => 'before' ] );
		PostMetaStore::set( $post_id, '/after/', 301, true );
		$this->turnOn();
		// A new slug does not rebuild the map; the redirect then works by post ID.
		wp_update_post( [ 'ID' => $post_id, 'post_name' => 'after' ] );
		static::assertArrayNotHasKey( '/after/', RedirectMap::get()['exact'] );
		DestinationValidator::run();
		static::assertSame( 'loop', DestinationValidator::load()['/after/']['reason'] );
	}

	// ---------------------------------------------------------------- external requests

	public function testAtMostThreeExternalRequestsPerRunOldestFirst(): void {
		$urls = array_map( static fn ( int $number ): string => "https://example.com/page-$number", range( 1, 7 ) );
		$this->check( ...$urls );
		static::assertCount( 3, $this->requests );

		DestinationValidator::run();
		static::assertCount( 6, $this->requests );

		DestinationValidator::run();
		DestinationValidator::run();
		static::assertCount( 7, $this->requests, 'Nothing is due after the first pass' );
		static::assertSame( array_map( static fn ( string $url ): string => 'HEAD '.$url, $urls ), $this->requests );
	}

	public function testFallbackGetCountsAndAnInterruptedCheckStaysDue(): void {
		$this->answers = [
			'HEAD https://example.com/no-head'  => [ 405, '' ],
			'HEAD https://example.com/no-head2' => [ 403, '' ],
		];
		$this->check( 'https://example.com/no-head', 'https://example.com/no-head2' );

		static::assertSame( [ 'HEAD https://example.com/no-head', 'GET https://example.com/no-head', 'HEAD https://example.com/no-head2' ], $this->requests );
		static::assertSame( 'ok', $this->statusOf( 'https://example.com/no-head' ) );
		static::assertSame( 'pending', $this->statusOf( 'https://example.com/no-head2' ) );

		DestinationValidator::run();
		static::assertSame( 'ok', $this->statusOf( 'https://example.com/no-head2' ) );
	}

	public function testRedirectPassesWithoutBeingFollowed(): void {
		$this->answers = [ 'https://example.com/old' => [ 301, 'https://example.com/new' ] ];
		$this->check( 'https://example.com/old' );
		static::assertSame( [ 'HEAD https://example.com/old' ], $this->requests );
		static::assertSame( 'ok', $this->statusOf( 'https://example.com/old' ) );
	}

	/**
	 * @dataProvider externalAnswers
	 */
	public function testExternalAnswers( int $code, string $status, int $requests ): void {
		$this->answers = [ 'https://example.com/page' => [ $code, '' ] ];
		$this->check( 'https://example.com/page' );
		static::assertSame( $status, $this->statusOf( 'https://example.com/page' ) );
		static::assertCount( $requests, $this->requests );
	}

	/** @return array<int, array{int, string, int}> */
	public function externalAnswers(): array {
		return [
			200 => [ 200, 'ok', 1 ],
			204 => [ 204, 'ok', 1 ],
			301 => [ 301, 'ok', 1 ],
			302 => [ 302, 'ok', 1 ],
			401 => [ 401, 'unknown', 2 ],
			403 => [ 403, 'unknown', 2 ],
			404 => [ 404, 'broken', 2 ],
			410 => [ 410, 'broken', 2 ],
			429 => [ 429, 'unknown', 1 ],
			503 => [ 503, 'unknown', 1 ],
			999 => [ 999, 'unknown', 1 ],
		];
	}

	public function testOnlyRepeatedSilenceIsBroken(): void {
		$url           = 'https://example.com/slow';
		$this->answers = [ $url => new WP_Error( 'http_request_failed', 'Timed out' ) ];
		$this->check( $url );
		static::assertSame( 'unknown', $this->statusOf( $url ) );

		$this->makeDueAndRun();
		static::assertSame( 'unknown', $this->statusOf( $url ) );

		$this->makeDueAndRun();
		static::assertSame( 'broken', $this->statusOf( $url ) );

		$this->answers = [];
		$this->makeDueAndRun();
		static::assertSame( 'ok', $this->statusOf( $url ) );
		static::assertSame( 1, DestinationValidator::load()[$url]['streak'] );
	}

	public function testForbiddenRequestIsNeverBroken(): void {
		$this->answers = [
			'http://10.0.0.1/page'       => new WP_Error( 'http_request_failed', 'Invalid' ),
			'https://example.com/locked' => new WP_Error( 'http_request_not_executed', 'Blocked' ),
			'https://[2606:4700::1111]/' => new WP_Error( 'http_request_failed', 'Invalid' ),
		];
		$this->check( 'http://10.0.0.1/page', 'https://example.com/locked', 'https://[2606:4700::1111]/' );

		for ( $run = 0; $run < 3; ++$run ) {
			$this->makeDueAndRun();
		}

		static::assertSame( [ 'request_not_allowed', 'request_not_allowed', 'request_not_allowed' ], array_column( DestinationValidator::load(), 'reason' ) );
		static::assertSame( [ 'unknown', 'unknown', 'unknown' ], array_column( DestinationValidator::load(), 'status' ) );
	}

	// ---------------------------------------------------------------- check all

	public function testCheckAllRunsInSpacedBatchesUntilDone(): void {
		$urls = array_map( static fn ( int $number ): string => "https://example.com/page-$number", range( 1, 12 ) );
		$this->check( ...$urls );
		$this->ageEntries( 1 );
		$this->requests = [];
		DestinationValidator::startCheckAll();
		static::assertSame( 12, DestinationValidator::countDue() );

		DestinationValidator::run();
		static::assertSame( [], $this->requests, 'The daily run leaves the work to the batches' );

		foreach ( [ 5, 10, 12 ] as $batch => $expected_requests ) {
			$this->runCheckAllEvent();
			static::assertCount( $expected_requests, $this->requests );
			$next = wp_next_scheduled( self::CHECK_ALL_HOOK );

			if ( $batch < 2 ) {
				static::assertEqualsWithDelta( time() + 15 * MINUTE_IN_SECONDS, $next, 2 );
				DestinationValidator::startCheckAll();
				static::assertSame( 12 - $expected_requests, DestinationValidator::countDue(), 'A second start does not start over' );
			}
		}

		static::assertFalse( $next, 'Nothing is scheduled once everything is checked' );
		static::assertEqualsCanonicalizing( array_map( static fn ( string $url ): string => 'HEAD '.$url, $urls ), $this->requests );
	}

	public function testRepeatedCheckAllIsNotEvidenceOverTime(): void {
		$url           = 'https://example.com/slow';
		$this->answers = [ $url => new WP_Error( 'http_request_failed', 'Timed out' ) ];
		$this->check( $url );

		for ( $click = 0; $click < 4; ++$click ) {
			$this->ageEntries( MINUTE_IN_SECONDS );
			DestinationValidator::startCheckAll();
			$this->runCheckAllEvent();
		}

		static::assertCount( 5, $this->requests );
		static::assertSame( 'unknown', $this->statusOf( $url ) );
		static::assertSame( 1, DestinationValidator::load()[$url]['streak'] );
	}

	public function testCheckAllBatchCountsFallbackRequestsAndFinishes(): void {
		$urls = [];

		for ( $number = 1; $number <= 4; ++$number ) {
			$urls[]                               = "https://example.com/gone-$number";
			$this->answers[ end( $urls ) ] = [ 404, '' ];
		}

		update_option( 'pv_redirects', array_map( static fn ( string $url ): array => [ 'to' => $url, 'status' => 301 ], array_combine( [ '/1/', '/2/', '/3/', '/4/' ], $urls ) ) );
		$this->turnOn();
		DestinationValidator::startCheckAll();
		$this->runCheckAllEvent();
		static::assertCount( 5, $this->requests );
		$this->runCheckAllEvent();
		static::assertSame( [ 'broken', 'broken', 'broken', 'broken' ], array_column( DestinationValidator::load(), 'status' ) );
		static::assertFalse( wp_next_scheduled( self::CHECK_ALL_HOOK ) );
	}

	public function testTurningOffStopsCheckAll(): void {
		$this->check( '/' );
		DestinationValidator::startCheckAll();
		Settings::update( [ 'validate_destinations' => false ] );
		static::assertFalse( wp_next_scheduled( self::CHECK_ALL_HOOK ) );
		static::assertFalse( DestinationValidator::isCheckAllRunning() );
	}

	public function testOnlyOneRunAtATimeAndALateBatchContinues(): void {
		$urls = array_map( static fn ( int $number ): string => "https://example.com/page-$number", range( 1, 8 ) );
		$this->check( ...$urls );
		$this->ageEntries( 1 );
		$this->requests = [];
		DestinationValidator::startCheckAll();

		// While the first batch waits for its first answer, everything else tries to start too.
		$nested = false;
		add_filter( 'pre_http_request', function ( mixed $answer ) use ( &$nested ): mixed {
			if ( ! $nested ) {
				$nested = true;
				static::assertTrue( DestinationValidator::isCheckAllRunning(), 'Still running although its event is off the schedule' );
				DestinationValidator::startCheckAll();
				static::assertGreaterThan( time() + 10 * MINUTE_IN_SECONDS, wp_next_scheduled( self::CHECK_ALL_HOOK ), 'No batch right behind this one' );
				DestinationValidator::run();
			}

			return $answer;
		}, 11 );
		$this->runCheckAllEvent();
		static::assertCount( 5, $this->requests );
		static::assertSame( 3, DestinationValidator::countDue() );
		static::assertCount( 1, array_filter( _get_cron_array(), static fn ( array $events ): bool => isset( $events[self::CHECK_ALL_HOOK] ) ), 'No second chain' );

		// A crash can lose the next event; the daily run puts it back.
		wp_clear_scheduled_hook( self::CHECK_ALL_HOOK );
		DestinationValidator::run();
		static::assertCount( 5, $this->requests );
		static::assertNotFalse( wp_next_scheduled( self::CHECK_ALL_HOOK ) );
		$this->runCheckAllEvent();
		static::assertCount( 8, $this->requests );
		static::assertFalse( DestinationValidator::isCheckAllRunning() );
	}

	public function testCheckAllStartedDuringADailyRunFollowsIt(): void {
		add_filter( 'pre_http_request', static function ( mixed $answer ): mixed {
			DestinationValidator::startCheckAll();

			return $answer;
		}, 11 );
		$this->check( 'https://example.com/page' );
		static::assertEqualsWithDelta( time() + 15 * MINUTE_IN_SECONDS, wp_next_scheduled( self::CHECK_ALL_HOOK ), 2 );
	}

	public function testTurningOffDuringABatchLeavesNothingBehind(): void {
		$this->check( 'https://example.com/page' );
		$this->ageEntries( 1 );
		DestinationValidator::startCheckAll();
		add_filter( 'pre_http_request', static function ( mixed $answer ): mixed {
			DestinationValidator::deactivate();

			return $answer;
		}, 11 );
		$this->runCheckAllEvent();
		static::assertFalse( wp_next_scheduled( self::CHECK_ALL_HOOK ) );
		static::assertFalse( DestinationValidator::isCheckAllRunning() );
	}

	public function testALockLeftByADeadRunExpires(): void {
		global $wpdb;
		$wpdb->insert( $wpdb->options, [ 'option_name' => 'pv_redirects_validation_lock', 'option_value' => (string) time(), 'autoload' => 'no' ] );
		$this->check( '/' );
		static::assertSame( [], DestinationValidator::load() );

		$wpdb->update( $wpdb->options, [ 'option_value' => (string) ( time() - HOUR_IN_SECONDS ) ], [ 'option_name' => 'pv_redirects_validation_lock' ] );
		DestinationValidator::run();
		static::assertSame( 'ok', $this->statusOf( '/' ) );
		static::assertNull( $wpdb->get_var( "SELECT option_id FROM {$wpdb->options} WHERE option_name = 'pv_redirects_validation_lock'" ) );
	}

	public function testARunReleasesOnlyItsOwnLock(): void {
		global $wpdb;
		$newer_lock = time().':another-run';
		add_filter( 'pre_http_request', static function ( mixed $answer ) use ( $wpdb, $newer_lock ): mixed {
			$wpdb->update( $wpdb->options, [ 'option_value' => $newer_lock ], [ 'option_name' => 'pv_redirects_validation_lock' ] );

			return $answer;
		}, 11 );
		$this->check( 'https://example.com/page' );
		static::assertSame( $newer_lock, $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'pv_redirects_validation_lock'" ) );
	}

	public function testTurningOffStopsCheckAllEvenWithoutADailyEvent(): void {
		$this->check( '/' );
		DestinationValidator::startCheckAll();
		wp_clear_scheduled_hook( self::HOOK );
		DestinationValidator::deactivate();
		static::assertFalse( wp_next_scheduled( self::CHECK_ALL_HOOK ) );
		static::assertFalse( DestinationValidator::isCheckAllRunning() );
	}

	public function testALongCheckAllGivesEachDestinationOneTurn(): void {
		$this->answers = [ 'https://example.com/slow' => new WP_Error( 'http_request_failed', 'Timed out' ) ];
		$this->check( 'https://example.com/slow' );
		$this->ageEntries( 1 );
		DestinationValidator::startCheckAll();
		$this->runCheckAllEvent();
		static::assertFalse( wp_next_scheduled( self::CHECK_ALL_HOOK ), 'A wait of one day must not put it back in the queue' );
		static::assertCount( 2, $this->requests );
	}

	public function testWaitingForARequestKeepsTheEarlierAnswer(): void {
		for ( $number = 1; $number <= 4; ++$number ) {
			$this->answers[ home_url( "/generated-$number/" ) ] = [ 200, '' ];
		}

		$this->check( '/generated-1/', '/generated-2/', '/generated-3/', '/generated-4/' );
		DestinationValidator::run();
		$this->ageEntries( DAY_IN_SECONDS );
		$this->makeDueAndRun();
		static::assertSame( [ 'ok', 'ok', 'ok', 'ok' ], array_column( DestinationValidator::load(), 'status' ) );
		DestinationValidator::run();
		static::assertSame( [ 2, 2, 2, 2 ], array_column( DestinationValidator::load(), 'streak' ) );
	}

	public function testRestStartsCheckAllOnlyForAdministratorsWhileOn(): void {
		$start = static fn () => rest_do_request( new WP_REST_Request( 'POST', '/pv-redirects/v1/validation/check-all' ) );
		wp_set_current_user( 0 );
		static::assertSame( 401, $start()->get_status() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		static::assertSame( 409, $start()->get_status() );
		static::assertArrayNotHasKey( 'check_all', $this->listEntries( 'all' ) );

		$this->check( '/' );
		static::assertSame( [ 'is_running' => false, 'remaining' => 0 ], $this->listEntries( 'broken' )['check_all'] );
		$this->ageEntries( 1 );
		$response = $start();
		static::assertSame( 202, $response->get_status() );
		static::assertSame( [ 'is_running' => true, 'remaining' => 1 ], $response->get_data()['data'] );
	}

	// ---------------------------------------------------------------- back-off and storage

	/**
	 * @dataProvider backOffSchedules
	 *
	 * @param list<int> $expected_days
	 */
	public function testWaitDoublesUpToACap( string $destination, int $code, array $expected_days ): void {
		$this->answers = [ 'https://example.com/page' => [ $code, '' ] ];
		$this->check( $destination );
		$days = [];

		foreach ( $expected_days as $ignored ) {
			$entry  = DestinationValidator::load()[$destination];
			$days[] = ( $entry['due'] - $entry['checked'] ) / DAY_IN_SECONDS;
			$this->makeDueAndRun();
		}

		static::assertSame( $expected_days, $days );
	}

	/** @return array<string, array{string, int, list<int>}> */
	public function backOffSchedules(): array {
		return [
			'local pass'      => [ '/', 200, [ 1, 2, 4, 8, 16, 30, 30 ] ],
			'local failure'   => [ 'http://section/', 200, [ 1, 2, 4, 7, 7 ] ],
			'local missing'   => [ '/nothing-here/', 200, [ 1, 2, 4, 8, 16, 30, 30 ] ],
			'external pass'   => [ 'https://example.com/page', 200, [ 7, 14, 28, 56, 90, 90 ] ],
			'external broken' => [ 'https://example.com/page', 404, [ 1, 2, 4, 8, 16, 30, 30 ] ],
			'external 503'    => [ 'https://example.com/page', 503, [ 1, 2, 4, 8, 16, 30, 30 ] ],
		];
	}

	public function testNothingDueWritesNothing(): void {
		$this->check( '/', 'https://example.com/page' );
		$writes = 0;
		add_filter( 'pre_update_option_'.self::OPTION, static function ( mixed $value ) use ( &$writes ): mixed {
			++$writes;

			return $value;
		} );
		DestinationValidator::run();
		static::assertSame( 0, $writes );
		static::assertCount( 1, $this->requests );
	}

	public function testALateCronRunDoesNotSkipTheNextDay(): void {
		$this->check( '/' );
		$entries             = DestinationValidator::load();
		$entries['/']['checked'] -= 18 * HOUR_IN_SECONDS;
		$entries['/']['due'] = time() + 6 * HOUR_IN_SECONDS;
		update_option( self::OPTION, $entries, false );
		DestinationValidator::run();
		static::assertSame( 2, DestinationValidator::load()['/']['streak'] );
	}

	public function testLocalChecksAreLimitedButBadHostsAreAllFoundAtOnce(): void {
		$rows = [];

		for ( $number = 0; $number < 210; ++$number ) {
			$rows["/local-$number/"] = [ 'to' => "/gone-$number/", 'status' => 301 ];
			$rows["/host-$number/"]  = [ 'to' => "http://host-$number/", 'status' => 301 ];
		}

		update_option( 'pv_redirects', $rows );
		$this->turnOn();
		DestinationValidator::run();
		static::assertCount( 410, DestinationValidator::load() );
		static::assertCount( 3, $this->requests );
		DestinationValidator::run();
		static::assertCount( 420, DestinationValidator::load(), 'Entries waiting for a request let new ones go first' );
	}

	public function testChangedDestinationIsRecheckedAndUnusedEntryDropped(): void {
		$this->check( '/nothing-here/' );
		OptionStore::set( '/source-0/', '/', 301 );
		DestinationValidator::run();
		static::assertSame( [ '/' ], array_keys( DestinationValidator::load() ) );

		OptionStore::delete( '/source-0/' );
		DestinationValidator::run();
		static::assertSame( [], DestinationValidator::load() );
	}

	public function testResultsAreNotAutoloadedAndStayOutOfTheMap(): void {
		$this->check( '/nothing-here/' );
		wp_cache_delete( 'alloptions', 'options' );
		static::assertArrayNotHasKey( self::OPTION, wp_load_alloptions() );
		static::assertSame( [ 'to', 'status', 'src' ], array_keys( RedirectMap::get()['exact']['/source-0/'] ) );
	}

	public function testUninstallRemovesResultsAndEvent(): void {
		$this->check( '/nothing-here/' );
		DestinationValidator::startCheckAll();

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'pv-redirects/pv-redirects.php' );
		}

		require dirname( __DIR__ ).'/uninstall.php';
		static::assertFalse( get_option( self::OPTION ) );
		static::assertFalse( wp_next_scheduled( self::HOOK ) );
		static::assertFalse( wp_next_scheduled( self::CHECK_ALL_HOOK ) );
	}

	// ---------------------------------------------------------------- results in REST

	public function testRestListsResultsAndFiltersBrokenOnlyWhileOn(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$active   = self::factory()->post->create();
		$inactive = self::factory()->post->create();
		OptionStore::set( '/good/', '/', 301 );
		OptionStore::set( '/bad/', '/nothing-here/', 301 );
		PostMetaStore::set( $active, 'http://section/page/', 301, true );
		PostMetaStore::set( $inactive, '/nothing-here/', 301, false );

		$off = $this->listEntries( 'all' );
		static::assertSame( [ 'all' => 4, 'standalone' => 2, 'post' => 2 ], $off['counts'] );
		static::assertArrayNotHasKey( 'validation', $off['entries'][0] );
		$off_broken = $this->listEntries( 'broken' );
		static::assertSame( [ [], 0 ], [ $off_broken['entries'], $off_broken['total'] ] );
		static::assertArrayNotHasKey( 'broken', $off_broken['counts'] );

		$this->turnOn();
		static::assertSame( 'pending', $this->listEntries( 'all' )['entries'][0]['validation']['status'] );
		DestinationValidator::run();

		$all = $this->listEntries( 'all' );
		static::assertSame( 2, $all['counts']['broken'] );
		static::assertSame( [ 'ok', 'broken', 'broken', null ], array_map( static fn ( array $entry ): ?string => $entry['validation']['status'] ?? null, $all['entries'] ) );
		static::assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $all['entries'][0]['validation']['checked_at'] );

		$broken = $this->listEntries( 'broken' );
		static::assertSame( 2, $broken['total'] );
		static::assertSame( [ '/nothing-here/', 'http://section/page/' ], array_column( $broken['entries'], 'to' ) );
		static::assertSame( [ 'http://section/page/' ], array_column( $this->listEntries( 'broken', 2, 1 )['entries'], 'to' ) );
	}

	// ---------------------------------------------------------------- helpers

	private function turnOn(): void {
		Settings::update( [ 'validate_destinations' => true ] );
	}

	/** Replace all rules with one per destination, then run the check once. */
	private function check( string ...$destinations ): void {
		$rows = [];

		foreach ( $destinations as $index => $destination ) {
			$rows["/source-$index/"] = [ 'to' => $destination, 'status' => 301 ];
		}

		update_option( 'pv_redirects', $rows );
		$this->turnOn();
		DestinationValidator::run();
	}

	/** Pretend every wait is over; $is_later also moves the last check into the past. */
	private function makeDueAndRun( bool $is_later = true ): void {
		$entries = array_map(
			static fn ( array $entry ): array => [ 'due' => 0, 'checked' => $entry['checked'] - ( $is_later ? DAY_IN_SECONDS : 0 ) ] + $entry,
			DestinationValidator::load()
		);
		update_option( self::OPTION, $entries, false );
		DestinationValidator::run();
	}

	private function ageEntries( int $seconds ): void {
		$entries = array_map( static fn ( array $entry ): array => [ 'checked' => $entry['checked'] - $seconds ] + $entry, DestinationValidator::load() );
		update_option( self::OPTION, $entries, false );
	}

	/** Like WP-Cron: take the event off the schedule, then run it. */
	private function runCheckAllEvent(): void {
		wp_clear_scheduled_hook( self::CHECK_ALL_HOOK );
		do_action( self::CHECK_ALL_HOOK );
	}

	private function statusOf( string $destination ): string {
		return DestinationValidator::resultFor( $destination, DestinationValidator::load() )['status'];
	}

	/** @return array<string, mixed> */
	private function listEntries( string $source, int $page = 1, int $per_page = 50 ): array {
		$request = new WP_REST_Request( 'GET', '/pv-redirects/v1/redirect-entries' );
		$request->set_query_params( [ 'source' => $source, 'page' => $page, 'per_page' => $per_page ] );

		return rest_do_request( $request )->get_data()['data'];
	}
}
