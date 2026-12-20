<?php

namespace PV\Redirects\Tests;

use Closure;
use PV\Redirects\Admin;
use PV\Redirects\Matcher;
use PV\Redirects\OptionStore;
use PV\Redirects\PostMetaStore;
use PV\Redirects\RedirectHandler;
use PV\Redirects\RedirectMap;
use WP_REST_Request;
use WP_REST_Response;

use function add_filter;
use function get_post;
use function get_post_meta;
use function home_url;
use function metadata_exists;
use function remove_all_filters;
use function rest_get_server;
use function str_repeat;
use function update_option;
use function wp_json_encode;
use function wp_set_current_user;

/**
 * Admin shell tests: the `_pv_redirect_*` meta auth callback capability boundary. Writing
 * a redirect points visitors at an arbitrary URL, so the callback must demand
 * `manage_options` (filterable via pv/redirects/post_meta_capability) — NOT edit_post,
 * which would let Authors redirect their own posts to external URLs.
 */
final class AdminTest extends TestCase {

	private static int $author_id = 0;
	private static int $admin_id  = 0;

	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void {
		self::$author_id = $factory->user->create( [ 'role' => 'author' ] );
		self::$admin_id  = $factory->user->create( [ 'role' => 'administrator' ] );
	}

	public static function wpTearDownAfterClass(): void {
		self::delete_user( self::$author_id );
		self::delete_user( self::$admin_id );
	}

	protected function setUp(): void {
		parent::setUp();

		// WP's test teardown unregisters all meta; restore the production registration
		// and build REST routes from it instead of reusing another test's cached schema.
		Admin::registerMeta();
		$GLOBALS['wp_rest_server'] = null;
	}

	protected function tearDown(): void {
		PostMetaStore::rebuildPendingMap();

		// Clear any capability filter a test installed, so the boundary resets.
		remove_all_filters( 'pv/redirects/post_meta_capability' );
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;

		parent::tearDown();
	}

	/**
	 * Capture the auth callback registerMeta() hands to register_post_meta(), via the
	 * register_meta_args filter — the same closure WP calls on every meta write.
	 *
	 * @return Closure
	 */
	private function captureAuthCallback(): Closure {
		$captured = [];
		$listener = static function ( array $args, array $defaults, string $object_type, string $meta_key ) use ( &$captured ): array {
			$captured[ $meta_key ] = $args;

			return $args;
		};
		add_filter( 'register_meta_args', $listener, 10, 4 );

		Admin::registerMeta();

		remove_filter( 'register_meta_args', $listener, 10 );

		$auth_callback = $captured[ PostMetaStore::META_TO ]['auth_callback'] ?? null;

		static::assertInstanceOf( Closure::class, $auth_callback, 'Fixture: the auth callback must be captured' );

		return $auth_callback;
	}

	public function testAuthCallbackRejectsAuthorOnOwnPost(): void {
		$post_id = self::factory()->post->create( [ 'post_author' => self::$author_id ] );
		$auth    = $this->captureAuthCallback();

		wp_set_current_user( self::$author_id );

		static::assertFalse(
			$auth( true, PostMetaStore::META_TO, $post_id ),
			'An Author can edit_post their own post but must not set a redirect'
		);
	}

	public function testAuthCallbackAcceptsAdmin(): void {
		$post_id = self::factory()->post->create();
		$auth    = $this->captureAuthCallback();

		wp_set_current_user( self::$admin_id );

		static::assertTrue( $auth( true, PostMetaStore::META_TO, $post_id ) );
	}

	public function testCapabilityFilterRestoresQpprStyleAuthorAccess(): void {
		$post_id = self::factory()->post->create( [ 'post_author' => self::$author_id ] );
		$auth    = $this->captureAuthCallback();

		add_filter(
			'pv/redirects/post_meta_capability',
			static fn (): string => 'edit_posts'
		);

		wp_set_current_user( self::$author_id );

		static::assertTrue(
			$auth( true, PostMetaStore::META_TO, $post_id ),
			'Sites must be able to lower the capability via the filter (QPPR parity)'
		);
	}

	/** @dataProvider acceptedDestinationProvider */
	public function testRestMetaStoresDestinationUnchanged( string $destination ): void {
		$page_id  = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$response = $this->updatePageMeta( $page_id, [ PostMetaStore::META_TO => $destination ] );

		static::assertSame( 200, $response->get_status() );
		static::assertSame( $destination, get_post_meta( $page_id, PostMetaStore::META_TO, true ) );
		static::assertSame( $destination, $response->get_data()['meta'][PostMetaStore::META_TO] );
	}

	public static function acceptedDestinationProvider(): array {
		return [
			'slashless path'       => [ 'services/implants/' ],
			'site path'            => [ '/about/' ],
			'absolute URL'         => [ 'https://example.com/x' ],
			'numeric post ID'      => [ '123' ],
			'single-label host'    => [ 'http://contact-us/example/' ],
			'localhost'            => [ 'http://localhost/example/' ],
			'mixed-case scheme'    => [ 'HTTPS://example.com/x' ],
			'allowed mail scheme'  => [ 'mailto:hello@example.com' ],
			'allowed phone scheme' => [ 'tel:+12025550123' ],
			'URL characters'       => [ 'services/implant guide/?one=1&two=2#more' ],
			'length boundary'      => [ '/'.str_repeat( 'a', 2047 ) ],
		];
	}

	/** @dataProvider homePathProvider */
	public function testRestMetaSlashlessPathResolvesBelowHome( string $home_path ): void {
		update_option( 'home', 'https://example.com'.$home_path );
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );

		$response = $this->updatePageMeta( $page_id, [
			PostMetaStore::META_TO     => 'services/implants/',
			PostMetaStore::META_STATUS => '301',
			PostMetaStore::META_ACTIVE => '1',
		] );

		static::assertSame( 200, $response->get_status() );
		PostMetaStore::rebuildPendingMap();
		$map = RedirectMap::getShape();

		static::assertSame( 'services/implants/', $map['posts'][$page_id]['to'] );
		static::assertSame( home_url( '/services/implants/' ), Matcher::resolveDestination( $map['posts'][$page_id]['to'], [], home_url() ) );
		static::assertSame( home_url( '/services/implants/' ), RedirectHandler::destinationUrl( $map, '', $map['posts'][$page_id], [] ) );
	}

	public static function homePathProvider(): array {
		return [ 'root' => [ '' ], 'subdirectory' => [ '/network/site' ] ];
	}

	/** @dataProvider invalidDestinationProvider */
	public function testRestMetaRejectsInvalidDestinationBeforeAnyWrite( string $destination ): void {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page', 'post_title' => 'Original title' ] );
		$response = $this->updatePageMeta( $page_id, [
			PostMetaStore::META_TO     => $destination,
			PostMetaStore::META_STATUS => '302',
			PostMetaStore::META_ACTIVE => '1',
		], [ 'title' => 'Rejected title' ] );

		static::assertSame( 400, $response->get_status() );
		static::assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		static::assertFalse( metadata_exists( 'post', $page_id, PostMetaStore::META_TO ) );
		static::assertFalse( metadata_exists( 'post', $page_id, PostMetaStore::META_STATUS ) );
		static::assertFalse( metadata_exists( 'post', $page_id, PostMetaStore::META_ACTIVE ) );
		static::assertSame( 'Original title', get_post( $page_id )->post_title );
	}

	/** @dataProvider invalidDestinationProvider */
	public function testRestMetaRejectedUpdatePreservesExistingDestination( string $destination ): void {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		PostMetaStore::set( $page_id, '/before/', 301, true );
		$map_before = RedirectMap::get();

		$response = $this->updatePageMeta( $page_id, [
			PostMetaStore::META_TO     => $destination,
			PostMetaStore::META_STATUS => '302',
			PostMetaStore::META_ACTIVE => '',
		] );

		static::assertSame( 400, $response->get_status() );
		static::assertSame( [ 'to' => '/before/', 'status' => 301, 'active' => true ], PostMetaStore::get( $page_id ) );
		PostMetaStore::rebuildPendingMap();
		static::assertSame( $map_before, RedirectMap::get() );
	}

	public static function invalidDestinationProvider(): array {
		return [
			'newline'         => [ "/bad/\npath" ],
			'carriage return' => [ "/bad/\rpath" ],
			'tab'             => [ "/bad/\tpath" ],
			'null byte'       => [ "/bad/\0path" ],
			'delete control'  => [ "/bad/\x7Fpath" ],
			'2049 bytes'      => [ '/'.str_repeat( 'a', 2048 ) ],
		] + self::unsupportedSchemeProvider();
	}

	public static function unsupportedSchemeProvider(): array {
		return [
			'javascript'         => [ 'javascript:alert(1)' ],
			'mixed-case script'  => [ 'JaVaScRiPt:alert(1)' ],
			'data'               => [ 'data:text/plain,example' ],
			'unsupported scheme' => [ 'made-up://example.com/x' ],
			'space before script' => [ ' javascript:alert(1)' ],
			'tab before script'   => [ "\tjavascript:alert(1)\n" ],
		];
	}

	/** @dataProvider surroundingWhitespaceProvider */
	public function testRestMetaTrimsSurroundingWhitespace( string $entered, string $stored ): void {
		$page_id  = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$response = $this->updatePageMeta( $page_id, [ PostMetaStore::META_TO => $entered ] );

		static::assertSame( 200, $response->get_status() );
		static::assertSame( $stored, get_post_meta( $page_id, PostMetaStore::META_TO, true ) );
		static::assertSame( $stored, $response->get_data()['meta'][PostMetaStore::META_TO] );
	}

	/**
	 * Destinations as pasted (surrounding whitespace) and as stored, shared by every writer's
	 * tests (ADR-0015).
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function surroundingWhitespaceProvider(): array {
		return [
			'leading space'       => [ ' /about/', '/about/' ],
			'trailing space'      => [ '/about/ ', '/about/' ],
			'spaced absolute URL' => [ '  https://example.com/x  ', 'https://example.com/x' ],
			'pasted line break'   => [ "services/implants/\r\n", 'services/implants/' ],
			'tab before post ID'  => [ "\t123", '123' ],
			'inner space kept'    => [ ' services/implant guide/ ', 'services/implant guide/' ],
		];
	}

	public function testRestMetaLeadingSpaceResolvesBelowHome(): void {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );

		$response = $this->updatePageMeta( $page_id, [
			PostMetaStore::META_TO     => ' /about/',
			PostMetaStore::META_STATUS => '301',
			PostMetaStore::META_ACTIVE => '1',
		] );

		static::assertSame( 200, $response->get_status() );
		PostMetaStore::rebuildPendingMap();
		$map = RedirectMap::getShape();

		static::assertSame( home_url( '/about/' ), RedirectHandler::destinationUrl( $map, '', $map['posts'][$page_id], [] ) );
	}

	public function testRestMetaWhitespaceOnlyDestinationClearsIt(): void {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		PostMetaStore::set( $page_id, '/before/', 301, true );

		static::assertSame( 200, $this->updatePageMeta( $page_id, [ PostMetaStore::META_TO => "  \n" ] )->get_status() );
		static::assertSame( '', get_post_meta( $page_id, PostMetaStore::META_TO, true ) );
	}

	public function testRestMetaAllowsClearingAndResettingDestination(): void {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		PostMetaStore::set( $page_id, '/before/', 301, true );

		static::assertSame( 200, $this->updatePageMeta( $page_id, [ PostMetaStore::META_TO => '' ] )->get_status() );
		static::assertSame( '', get_post_meta( $page_id, PostMetaStore::META_TO, true ) );
		PostMetaStore::set( $page_id, '/before/', 301, true );
		static::assertSame( 200, $this->updatePageMeta( $page_id, [ PostMetaStore::META_TO => null ] )->get_status() );
		static::assertFalse( metadata_exists( 'post', $page_id, PostMetaStore::META_TO ) );
	}

	public function testRestMetaRejectsInvalidDestinationOnPageCreation(): void {
		$response = $this->updatePageMeta( 0, [ PostMetaStore::META_TO => "/bad/\npath" ] );
		static::assertSame( 400, $response->get_status() );
	}

	public function testUpgradePreservesStoredSingleLabelHosts(): void {
		$page_id     = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$destination = 'http://contact-us/example/';
		PostMetaStore::set( $page_id, $destination, 301, true );
		OptionStore::set( '/legacy/', $destination, 301 );
		$old_map      = RedirectMap::get();
		$old_map['v'] = 2;
		update_option( 'pv_redirects_map', $old_map );

		RedirectMap::upgrade();

		static::assertSame( $destination, get_post_meta( $page_id, PostMetaStore::META_TO, true ) );
		static::assertSame( $destination, OptionStore::get( '/legacy/' )['to'] );
		static::assertSame( $destination, RedirectMap::get()['posts'][$page_id]['to'] );
	}

	private function updatePageMeta( int $page_id, array $meta, array $post_fields = [] ): WP_REST_Response {
		wp_set_current_user( self::$admin_id );
		$request = new WP_REST_Request( 'POST', '/wp/v2/pages'.( $page_id > 0 ? '/'.$page_id : '' ) );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( [ 'meta' => $meta ] + $post_fields ) );
		$response = rest_get_server()->dispatch( $request );
		static::assertInstanceOf( WP_REST_Response::class, $response );

		return $response;
	}
}
