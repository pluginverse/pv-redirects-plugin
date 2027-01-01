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
 * show. Every HTTP request is answered by a filter; an unexpected one fails the test.
 */
final class DestinationValidatorTest extends TestCase {

	private const HOOK   = 'pv_redirects_validate_destinations';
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
			$answer = $this->answers[$request] ?? $this->answers[$url] ?? [ 200, '' ];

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
		$renamed   = self::factory()->post->create( [ 'post_name' => 'current-name' ] );
		$permalink = get_permalink( $child );
		add_post_meta( $renamed, '_wp_old_slug', 'former-name' );
		self::factory()->category->create( [ 'slug' => 'news' ] );

		$expected = [
			'/'                     => [ 'ok', 'found' ],
			'/parent/child/'        => [ 'ok', 'found' ],
			'parent'                => [ 'ok', 'found' ],
			$permalink.'#part'      => [ 'ok', 'found' ],
			(string) $child         => [ 'ok', 'found' ],
			(string) $draft         => [ 'broken', 'missing' ],
			'/?p=99999999'          => [ 'broken', 'missing' ],
			'/nothing-here/'        => [ 'broken', 'missing' ],
			'/parent/nothing-here/' => [ 'broken', 'missing' ],
			'/current/'             => [ 'unknown', 'similar_page' ],
			'/former-name/'         => [ 'unknown', 'similar_page' ],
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

		static::assertSame( [], $this->requests, 'Local addresses never cause a request' );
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
		static::assertSame( 'missing', DestinationValidator::load()['/missing-target/']['reason'] );

		foreach ( [ '/slash', '/ping/', '/pong/', '/grow/x' ] as $looping ) {
			static::assertSame( 'loop', DestinationValidator::load()[$looping]['reason'], $looping );
		}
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

	public function testFollowedRedirectsCount(): void {
		$this->answers = [
			'http://example.com/old'      => [ 301, 'https://example.com/old' ],
			'https://example.com/old'     => [ 302, '/new#top' ],
			'https://example.com/circle'  => [ 302, 'https://example.com/circle' ],
		];
		$this->check( 'http://example.com/old' );
		static::assertSame( [ 'HEAD http://example.com/old', 'HEAD https://example.com/old', 'HEAD https://example.com/new' ], $this->requests );
		static::assertSame( 'ok', $this->statusOf( 'http://example.com/old' ) );

		$this->requests = [];
		$this->check( 'https://example.com/circle' );
		static::assertCount( 3, $this->requests );
		static::assertSame( 'too_many_redirects', DestinationValidator::load()['https://example.com/circle']['reason'] );
		static::assertSame( 'unknown', $this->statusOf( 'https://example.com/circle' ) );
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
		];
		$this->check( 'http://10.0.0.1/page', 'https://example.com/locked' );

		for ( $run = 0; $run < 3; ++$run ) {
			$this->makeDueAndRun();
		}

		static::assertSame( [ 'request_not_allowed', 'request_not_allowed' ], array_column( DestinationValidator::load(), 'reason' ) );
		static::assertSame( [ 'unknown', 'unknown' ], array_column( DestinationValidator::load(), 'status' ) );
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
			'local failure'   => [ '/nothing-here/', 200, [ 1, 2, 4, 7, 7 ] ],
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
		DestinationValidator::run();
		static::assertCount( 420, DestinationValidator::load() );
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

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'pv-redirects/pv-redirects.php' );
		}

		require dirname( __DIR__ ).'/uninstall.php';
		static::assertFalse( get_option( self::OPTION ) );
		static::assertFalse( wp_next_scheduled( self::HOOK ) );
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

	private function makeDueAndRun(): void {
		$entries = array_map( static fn ( array $entry ): array => [ 'due' => 0 ] + $entry, DestinationValidator::load() );
		update_option( self::OPTION, $entries, false );
		DestinationValidator::run();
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
