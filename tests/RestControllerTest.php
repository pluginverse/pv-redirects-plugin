<?php

namespace PV\Redirects\Tests;

use PV\Redirects\OptionStore;
use PV\Redirects\PostMetaStore;
use PV\Redirects\RedirectMap;
use PV\Redirects\Settings;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_UnitTest_Factory;

use function get_post;
use function metadata_exists;
use function wp_set_current_user;
use function wp_update_post;

/**
 * REST contract tests through the in-process REST server (rest_get_server(); no HTTP).
 * Success bodies keep the `{ success, data }` envelope and the payload is asserted here;
 * every error carries the WP_Error JSON contract — top-level `code`, human `message`,
 * and `data.status` — whether this WP returns it as WP_Error or wrapped in
 * WP_REST_Response. Every mutation must leave `pv_redirects_map` rebuilt.
 */
final class RestControllerTest extends TestCase {

	private static int $admin_id = 0;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void {
		self::$admin_id = $factory->user->create( [ 'role' => 'administrator' ] );
	}

	public static function wpTearDownAfterClass(): void {
		self::delete_user( self::$admin_id );
	}

	protected function setUp(): void {
		parent::setUp();

		wp_set_current_user( self::$admin_id );
	}

	protected function tearDown(): void {
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	// ---------------------------------------------------------------- list

	public function testListEmptyReturnsPagedEnvelope(): void {
		$data = $this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/redirects' ),
			200
		);

		static::assertSame( [], $data['redirects'] );
		static::assertSame( 0, $data['total'] );
		static::assertSame( 1, $data['page'] );
		static::assertSame( 50, $data['per_page'] );
	}

	public function testListReturnsSeededRowsAndSlicesPages(): void {
		OptionStore::set( '/one/', '/first/', 301 );
		OptionStore::set( '/two/', '/second/', 302 );
		OptionStore::set( '/three/', '/third/', 308 );

		$data = $this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/redirects', [
				'page'     => 2,
				'per_page' => 2,
			] ),
			200
		);

		static::assertSame( 3, $data['total'] );
		static::assertSame( 2, $data['page'] );
		static::assertSame( 2, $data['per_page'] );
		static::assertSame( [ '/three/' ], array_keys( $data['redirects'] ), 'Page two holds the third seeded row only' );
		static::assertSame( [ 'to' => '/third/', 'status' => 308 ], $data['redirects']['/three/'] );
	}

	// ---------------------------------------------------------------- create

	public function testGuardedCreateRejectsMatchingExistingKey(): void {
		OptionStore::set( '/path?a=1&b=2', '/existing', 301 );
		$response = $this->dispatch( WP_REST_Server::CREATABLE, '/pv-redirects/v1/redirects', [ 'request' => '/PATH?a=1&b=2', 'to' => '/new', 'status' => 301, 'reject_existing' => true ] );
		$this->assertErrorResponse( $response, 'pv_redirects_conflict', 409 );
		static::assertSame( '/existing', OptionStore::get( '/path?a=1&b=2' )['to'] );
	}

	public function testGuardedCreateAcceptsDistinctKeyAndRegularCreateStillUpdates(): void {
		OptionStore::set( '/one', '/old', 301 );
		$this->assertSuccessResponse( $this->dispatch( WP_REST_Server::CREATABLE, '/pv-redirects/v1/redirects', [ 'request' => '/two', 'to' => '/new', 'status' => 301, 'reject_existing' => true ] ), 201 );
		$this->assertSuccessResponse( $this->dispatch( WP_REST_Server::CREATABLE, '/pv-redirects/v1/redirects', [ 'request' => '/one', 'to' => '/updated', 'status' => 301 ] ), 201 );
		static::assertSame( '/updated', OptionStore::get( '/one' )['to'] );
	}

	public function testCreateReturns201WithRowAndRebuildsMap(): void {
		$this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::CREATABLE, '/pv-redirects/v1/redirects', [
				'request' => '/new-page',
				'to'      => '/existing-page',
				'status'  => 301,
			] ),
			201,
			[
				'request' => '/new-page',
				'to'      => '/existing-page',
				'status'  => 301,
			]
		);

		$row = OptionStore::get( '/new-page' );

		static::assertNotNull( $row );
		static::assertSame( '/existing-page', $row['to'] );
		static::assertSame( 301, $row['status'] );

		static::assertSame(
			[ 'to' => '/existing-page', 'status' => 301, 'src' => 'o' ],
			RedirectMap::get()['exact']['/new-page'] ?? null,
			'Creating via REST must rebuild the computed map'
		);
	}

	public function testCreateMissingFieldsReturnsMissingParamError(): void {
		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::CREATABLE, '/pv-redirects/v1/redirects', [
				'request' => '/incomplete',
			] ),
			'rest_missing_callback_param',
			400
		);

		static::assertNull( OptionStore::get( '/incomplete' ), 'A rejected create must not store a row' );
	}

	public function testCreateBadStatusReturnsPluginInvalidStatusError(): void {
		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::CREATABLE, '/pv-redirects/v1/redirects', [
				'request' => '/x',
				'to'      => '/y',
				'status'  => 500,
			] ),
			'pv_redirects_invalid_status',
			400
		);

		static::assertNull( OptionStore::get( '/x' ), 'A rejected create must not store a row' );
		static::assertSame( [], RedirectMap::get()['exact'] ?? [], 'A rejected create must not touch the map' );
	}

	public function testCreateTooManyWildcardsReturnsInvalidRequestError(): void {
		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::CREATABLE, '/pv-redirects/v1/redirects', [
				'request' => '/a/*/*/*/*/*/*/*/*/*',
				'to'      => '/y',
				'status'  => 301,
			] ),
			'pv_redirects_invalid_request',
			400
		);

		static::assertNull( OptionStore::get( '/a/*/*/*/*/*/*/*/*/*' ), 'A rejected create must not store a row' );
	}

	public function testUpdateTooManyWildcardsReturnsInvalidRequestError(): void {
		OptionStore::set( '/old', '/a', 301 );

		$this->assertErrorResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/redirects/old', [
				// Route-captured keys arrive percent-encoded; nine '*' exceeds the cap either way.
				'to'     => '/b',
				'status' => 301,
				'request' => '/a/*/*/*/*/*/*/*/*/*',
			] ),
			'pv_redirects_invalid_request',
			400
		);
	}

	public function testCreateControlCharacterDestinationReturnsInvalidDestinationError(): void {
		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::CREATABLE, '/pv-redirects/v1/redirects', [
				'request' => '/x',
				'to'      => "/y\r\nX-Injected: yes",
				'status'  => 301,
			] ),
			'pv_redirects_invalid_destination',
			400
		);

		static::assertNull( OptionStore::get( '/x' ), 'A rejected create must not store a row' );
	}

	// ---------------------------------------------------------------- get

	public function testGetReturnsStoredRow(): void {
		OptionStore::set( '/old-page', '/new-page', 302 );

		$this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/redirects/old-page' ),
			200,
			[
				'to'     => '/new-page',
				'status' => 302,
			]
		);
	}

	public function testGetDecodesPercentEncodedRequestKey(): void {
		OptionStore::set( '/nested/path/', '/landing/', 301 );

		$route = '/pv-redirects/v1/redirects/'.rawurlencode( '/nested/path/' );

		$this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, $route ),
			200,
			[
				'to'     => '/landing/',
				'status' => 301,
			]
		);
	}

	public function testGetUnknownRequestKeyReturnsNotFound(): void {
		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/redirects/nope' ),
			'pv_redirects_not_found',
			404
		);
	}

	// ---------------------------------------------------------------- update

	public function testUpdateReplacesRowAndRebuildsMap(): void {
		OptionStore::set( '/old', '/a', 301 );

		$this->assertSuccessResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/redirects/old', [
				'to'     => '/b',
				'status' => 307,
			] ),
			200,
			[
				'request' => 'old',
				'to'      => '/b',
				'status'  => 307,
			]
		);

		static::assertSame(
			[ 'to' => '/b', 'status' => 307, 'src' => 'o' ],
			RedirectMap::get()['exact']['/old'] ?? null,
			'Updating via REST must rebuild the computed map'
		);
	}

	public function testUpdateUpsertsUnknownKey(): void {
		$this->assertSuccessResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/redirects/added-via-put', [
				'to'     => '/dest',
				'status' => 308,
			] ),
			200
		);

		static::assertNotNull( OptionStore::get( '/added-via-put' ), 'PUT upserts by request key' );
	}

	public function testUpdateBadStatusReturnsPluginInvalidStatusErrorAndKeepsRow(): void {
		OptionStore::set( '/old', '/a', 301 );

		$this->assertErrorResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/redirects/old', [
				'to'     => '/b',
				'status' => 999,
			] ),
			'pv_redirects_invalid_status',
			400
		);

		static::assertSame( '/a', OptionStore::get( '/old' )['to'] ?? null, 'A rejected update must leave the stored row untouched' );
	}

	// ---------------------------------------------------------------- delete

	public function testDeleteRemovesRowAndRebuildsMap(): void {
		OptionStore::set( '/gone', '/somewhere', 301 );

		$this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::DELETABLE, '/pv-redirects/v1/redirects/gone' ),
			200,
			[
				'request' => 'gone',
				'deleted' => true,
			]
		);

		static::assertNull( OptionStore::get( '/gone' ) );
		static::assertSame( [], RedirectMap::get()['exact'] ?? [], 'Deleting via REST must rebuild the computed map' );
	}

	public function testDeleteUnknownRequestKeyReturnsNotFound(): void {
		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::DELETABLE, '/pv-redirects/v1/redirects/never-there' ),
			'pv_redirects_not_found',
			404
		);
	}

	public function testCollectionMutationsPreserveLiteralKeysAndRebuildMap(): void {
		foreach ( [ '/nested/path/', '/literal%2Fpart/', '/plus+sign/', '/search/?q=a%20b', '/wild/*' ] as $key ) {
			OptionStore::set( $key, '/before/', 301 );
			$this->assertSuccessResponse( $this->dispatchJson( 'PUT', [ 'request' => $key, 'to' => '/after/', 'status' => 302 ] ), 200, [ 'request' => $key, 'to' => '/after/', 'status' => 302 ] );
			static::assertSame( [ 'to' => '/after/', 'status' => 302 ], OptionStore::get( $key ) );
			if ( ! str_contains( $key, '*' ) ) {
				static::assertSame( '/after/', RedirectMap::get()['exact'][strtolower( $key )]['to'] ?? null );
			}
			$this->assertSuccessResponse( $this->dispatchJson( 'DELETE', [ 'request' => $key ] ), 200, [ 'request' => $key, 'deleted' => true ] );
			static::assertNull( OptionStore::get( $key ) );
			static::assertSame( [], RedirectMap::get()['exact'] );
			static::assertSame( [], RedirectMap::get()['wildcards'] );
		}
	}

	public function testCollectionMutationsRejectMissingAndUnknownKeys(): void {
		$this->assertErrorResponse( $this->dispatchJson( 'PUT', [ 'to' => '/x', 'status' => 301 ] ), 'rest_missing_callback_param', 400 );
		$this->assertErrorResponse( $this->dispatchJson( 'DELETE', [] ), 'rest_missing_callback_param', 400 );
		$this->assertErrorResponse( $this->dispatchJson( 'DELETE', [ 'request' => '/missing/' ] ), 'pv_redirects_not_found', 404 );
	}

	public function testCollectionMutationsRequireAuthorization(): void {
		wp_set_current_user( 0 );
		$this->assertErrorResponse( $this->dispatchJson( 'PUT', [ 'request' => '/x', 'to' => '/y', 'status' => 301 ] ), 'rest_forbidden', 401 );
		$this->assertErrorResponse( $this->dispatchJson( 'DELETE', [ 'request' => '/x' ] ), 'rest_forbidden', 401 );
	}

	/** @param array<string, mixed> $params */
	private function dispatchJson( string $method, array $params ): WP_REST_Response|WP_Error {
		$request = new WP_REST_Request( $method, '/pv-redirects/v1/redirects' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );
		return rest_get_server()->dispatch( $request );
	}

	// ---------------------------------------------------------------- post redirects & unified entries

	public function testListRedirectEntriesCombinesStandaloneAndPostRedirectsWithCountsAndPaging(): void {
		$this->set_permalink_structure( '/%postname%/' );

		OptionStore::set( '/one/', '/first/', 301 );
		OptionStore::set( '/two/', '/second/', 302 );

		$page_id = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Legacy Pricing & Plans',
				'post_name'  => 'legacy-pricing',
			]
		);
		$post_id = self::factory()->post->create(
			[
				'post_type'  => 'post',
				'post_title' => 'Old Launch',
				'post_name'  => 'old-launch',
			]
		);

		PostMetaStore::set( $page_id, '/pricing/', 301, true );
		PostMetaStore::set( $post_id, '/blog/launch/', 307, false );

		$all_page_1 = $this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/redirect-entries', [
				'source'   => 'all',
				'page'     => 1,
				'per_page' => 3,
			] ),
			200
		);

		static::assertSame( 4, $all_page_1['total'] );
		static::assertSame( [ 'all' => 4, 'standalone' => 2, 'post' => 2 ], $all_page_1['counts'] );
		static::assertCount( 3, $all_page_1['entries'] );
		static::assertSame( 'standalone', $all_page_1['entries'][0]['source'] );
		static::assertSame( '/one/', $all_page_1['entries'][0]['request'] );
		static::assertSame( 'standalone', $all_page_1['entries'][1]['source'] );
		static::assertSame( '/two/', $all_page_1['entries'][1]['request'] );
		static::assertSame( 'post', $all_page_1['entries'][2]['source'] );
		static::assertSame( $page_id, $all_page_1['entries'][2]['post_id'] );
		static::assertSame( '/legacy-pricing/', $all_page_1['entries'][2]['request'] );
		static::assertSame( 'Legacy Pricing & Plans', $all_page_1['entries'][2]['post_title'] );
		static::assertSame( 'page', $all_page_1['entries'][2]['post_type'] );
		static::assertSame( 'Page', $all_page_1['entries'][2]['post_type_label'] );
		static::assertTrue( $all_page_1['entries'][2]['active'] );
		static::assertIsString( $all_page_1['entries'][2]['edit_url'] );
		static::assertStringNotContainsString( '&amp;', $all_page_1['entries'][2]['edit_url'] );

		$all_page_2 = $this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/redirect-entries', [
				'source'   => 'all',
				'page'     => 2,
				'per_page' => 3,
			] ),
			200
		);

		static::assertCount( 1, $all_page_2['entries'] );
		static::assertSame( $post_id, $all_page_2['entries'][0]['post_id'] );
		static::assertFalse( $all_page_2['entries'][0]['active'] );

		$standalone_only = $this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/redirect-entries', [
				'source' => 'standalone',
			] ),
			200
		);

		static::assertSame( 2, $standalone_only['total'] );
		static::assertSame( [ 'all' => 4, 'standalone' => 2, 'post' => 2 ], $standalone_only['counts'] );
		static::assertCount( 2, $standalone_only['entries'] );

		$post_only = $this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/redirect-entries', [
				'source' => 'post',
			] ),
			200
		);

		static::assertSame( 2, $post_only['total'] );
		static::assertSame( [ 'all' => 4, 'standalone' => 2, 'post' => 2 ], $post_only['counts'] );
		static::assertCount( 2, $post_only['entries'] );
		static::assertSame( [ $page_id, $post_id ], [ $post_only['entries'][0]['post_id'], $post_only['entries'][1]['post_id'] ] );
	}

	public function testListRedirectEntriesKeepsCollidingStandaloneAndPostPathsDistinct(): void {
		$this->set_permalink_structure( '/%postname%/' );

		OptionStore::set( '/same-path/', '/standalone-target/', 301 );

		$page_id = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => 'Same Path Page',
				'post_name'  => 'same-path',
			]
		);
		PostMetaStore::set( $page_id, '/post-target/', 302, true );

		$data = $this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/redirect-entries' ),
			200
		);

		static::assertSame( 2, $data['total'] );
		static::assertSame( 'standalone', $data['entries'][0]['source'] );
		static::assertSame( '/standalone-target/', $data['entries'][0]['to'] );
		static::assertSame( 'post', $data['entries'][1]['source'] );
		static::assertSame( $page_id, $data['entries'][1]['post_id'] );
		static::assertSame( '/post-target/', $data['entries'][1]['to'] );
	}

	public function testListPostRedirectsPagesExistingPostRedirectsAndDisallowsPostCreation(): void {
		OptionStore::set( '/standalone/', '/target/', 301 );
		$first  = self::factory()->post->create( [ 'post_title' => 'First' ] );
		$second = self::factory()->post->create( [ 'post_title' => 'Second' ] );
		self::factory()->post->create( [ 'post_title' => 'Unattached' ] );

		PostMetaStore::set( $first, '/a/', 301, true );
		PostMetaStore::set( $second, '/b/', 302, false );

		$data = $this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/post-redirects', [
				'page'     => 2,
				'per_page' => 1,
			] ),
			200
		);

		static::assertSame( 2, $data['total'] );
		static::assertCount( 1, $data['redirects'] );
		static::assertSame( $second, $data['redirects'][0]['post_id'] );
		static::assertFalse( $data['redirects'][0]['active'] );

		// Creating new post redirects via POST /post-redirects is intentionally unsupported.
		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::CREATABLE, '/pv-redirects/v1/post-redirects', [
				'post_id' => $first,
				'to'      => '/c/',
				'status'  => 301,
			] ),
			'rest_no_route',
			404
		);
	}

	public function testGetPostRedirectReturnsExistingAnd404WhenUnattached(): void {
		$attached   = self::factory()->post->create( [ 'post_title' => 'Attached Page', 'post_type' => 'page' ] );
		$unattached = self::factory()->post->create( [ 'post_title' => 'Plain Page', 'post_type' => 'page' ] );
		PostMetaStore::set( $attached, '/new-home/', 308, true );

		$this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/post-redirects/'.$attached ),
			200,
			[
				'post_id' => $attached,
				'to'      => '/new-home/',
				'status'  => 308,
				'active'  => true,
			]
		);

		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/post-redirects/'.$unattached ),
			'pv_redirects_not_found',
			404
		);

		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/post-redirects/999999' ),
			'pv_redirects_not_found',
			404
		);
	}

	public function testUpdatePostRedirectEditsExistingRebuildsMapAndRejectsUnattachedPosts(): void {
		$this->set_permalink_structure( '/%postname%/' );

		$attached   = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'edit-me' ] );
		$unattached = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'never-attach' ] );
		$trashed    = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'trashed-me' ] );

		PostMetaStore::set( $attached, '/before/', 301, true );
		PostMetaStore::set( $trashed, '/trash-dest/', 301, true );
		wp_update_post( [ 'ID' => $trashed, 'post_status' => 'trash' ] );

		// Deactivate and update destination/status: must drop from computed map.
		$this->assertSuccessResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/post-redirects/'.$attached, [
				'to'     => '/after/',
				'status' => 302,
				'active' => false,
			] ),
			200,
			[
				'post_id' => $attached,
				'to'      => '/after/',
				'status'  => 302,
				'active'  => false,
			]
		);

		static::assertArrayNotHasKey( $attached, RedirectMap::get()['posts'] ?? [] );
		static::assertArrayNotHasKey( '/edit-me/', RedirectMap::get()['exact'] ?? [] );

		// Omitting active keeps its current false state.
		$this->assertSuccessResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/post-redirects/'.$attached, [
				'to'     => '/still-inactive/',
				'status' => 307,
			] ),
			200,
			[
				'to'     => '/still-inactive/',
				'status' => 307,
				'active' => false,
			]
		);

		// Re-activating puts the post back in the computed map immediately.
		$this->assertSuccessResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/post-redirects/'.$attached, [
				'to'     => '/live-again/',
				'status' => 308,
				'active' => true,
			] ),
			200,
			[
				'to'     => '/live-again/',
				'status' => 308,
				'active' => true,
			]
		);

		static::assertSame( [ 'to' => '/live-again/', 'status' => 308 ], RedirectMap::get()['posts'][ $attached ] ?? null );

		// Cannot attach a redirect to a post that does not already have one.
		$this->assertErrorResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/post-redirects/'.$unattached, [
				'to'     => '/should-not-save/',
				'status' => 301,
				'active' => true,
			] ),
			'pv_redirects_not_found',
			404
		);
		static::assertFalse( metadata_exists( 'post', $unattached, PostMetaStore::META_TO ) );

		// Cannot edit a trashed post's redirect.
		$this->assertErrorResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/post-redirects/'.$trashed, [
				'to'     => '/x/',
				'status' => 301,
			] ),
			'pv_redirects_not_found',
			404
		);

		// Validation errors leave the existing post redirect untouched.
		$this->assertErrorResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/post-redirects/'.$attached, [
				'to'     => '/bad-status/',
				'status' => 500,
			] ),
			'pv_redirects_invalid_status',
			400
		);
		$this->assertErrorResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/post-redirects/'.$attached, [
				'to'     => '   ',
				'status' => 301,
			] ),
			'pv_redirects_invalid_destination',
			400
		);
		$this->assertErrorResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/post-redirects/'.$attached, [
				'to'     => "/injected\r\nHeader: yes",
				'status' => 301,
			] ),
			'pv_redirects_invalid_destination',
			400
		);

		static::assertSame( '/live-again/', PostMetaStore::get( $attached )['to'] );
		static::assertSame( 308, PostMetaStore::get( $attached )['status'] );
	}

	public function testDeletePostRedirectRemovesOnlyMetaRebuildsMapAndKeepsPost(): void {
		$this->set_permalink_structure( '/%postname%/' );

		$page_id = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'keep-this-page' ] );
		PostMetaStore::set( $page_id, '/elsewhere/', 301, true );
		static::assertArrayHasKey( $page_id, RedirectMap::get()['posts'] ?? [] );

		$this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::DELETABLE, '/pv-redirects/v1/post-redirects/'.$page_id ),
			200,
			[
				'post_id' => $page_id,
				'deleted' => true,
			]
		);

		static::assertFalse( metadata_exists( 'post', $page_id, PostMetaStore::META_TO ) );
		static::assertFalse( metadata_exists( 'post', $page_id, PostMetaStore::META_STATUS ) );
		static::assertFalse( metadata_exists( 'post', $page_id, PostMetaStore::META_ACTIVE ) );
		static::assertArrayNotHasKey( $page_id, RedirectMap::get()['posts'] ?? [] );
		static::assertArrayNotHasKey( '/keep-this-page/', RedirectMap::get()['exact'] ?? [] );

		$post = get_post( $page_id );
		static::assertInstanceOf( WP_Post::class, $post, 'Deleting a post redirect must never delete the page/post itself' );
		static::assertSame( 'publish', $post->post_status );

		// Deleting a second time returns 404.
		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::DELETABLE, '/pv-redirects/v1/post-redirects/'.$page_id ),
			'pv_redirects_not_found',
			404
		);
	}

	public function testPostRedirectAndEntryRoutesRequireAuthorization(): void {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		PostMetaStore::set( $page_id, '/target/', 301, true );

		wp_set_current_user( 0 );

		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/redirect-entries' ),
			'rest_forbidden',
			401
		);
		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/post-redirects' ),
			'rest_forbidden',
			401
		);
		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/post-redirects/'.$page_id ),
			'rest_forbidden',
			401
		);
		$this->assertErrorResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/post-redirects/'.$page_id, [ 'to' => '/x/', 'status' => 301 ] ),
			'rest_forbidden',
			401
		);
		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::DELETABLE, '/pv-redirects/v1/post-redirects/'.$page_id ),
			'rest_forbidden',
			401
		);

		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		wp_set_current_user( $author_id );

		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/redirect-entries' ),
			'rest_forbidden',
			403
		);
		$this->assertErrorResponse(
			$this->dispatch( 'PUT', '/pv-redirects/v1/post-redirects/'.$page_id, [ 'to' => '/x/', 'status' => 301 ] ),
			'rest_forbidden',
			403
		);
		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::DELETABLE, '/pv-redirects/v1/post-redirects/'.$page_id ),
			'rest_forbidden',
			403
		);
	}

	// ---------------------------------------------------------------- settings

	public function testSettingsRoundtripRebuildsMapSnapshot(): void {
		$this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/settings' ),
			200,
			[
				'enabled'        => true,
				'case_sensitive' => false,
				'preserve_qs'    => true,
				'default_status' => 301,
			]
		);

		$saved = $this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::CREATABLE, '/pv-redirects/v1/settings', [
				'settings' => [
					'enabled'        => false,
					'default_status' => 302,
				],
			] ),
			200
		);

		static::assertFalse( $saved['enabled'] );
		static::assertSame( 302, $saved['default_status'] );
		static::assertTrue( $saved['preserve_qs'], 'POST /settings merges the partial object over current values' );

		$this->assertSuccessResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/settings' ),
			200,
			[
				'enabled'        => false,
				'default_status' => 302,
			]
		);

		static::assertFalse( RedirectMap::get()['settings']['enabled'] ?? true, 'Saving settings must rebuild the map snapshot' );
	}

	public function testSettingsInvalidDefaultStatusReturnsInvalidSettingsError(): void {
		OptionStore::set( '/seed', '/x', 301 );

		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::CREATABLE, '/pv-redirects/v1/settings', [
				'settings' => [
					'default_status' => 500,
				],
			] ),
			'pv_redirects_invalid_settings',
			400
		);

		static::assertSame( 301, Settings::all()['default_status'], 'A rejected settings write must not change stored values' );
		static::assertSame( 301, RedirectMap::get()['settings']['default_status'] ?? null, 'A rejected settings write must not rebuild the map' );
		static::assertNotNull( RedirectMap::get()['exact']['/seed'] ?? null, 'A rejected settings write must leave the map rows intact' );
	}

	// ---------------------------------------------------------------- permission

	public function testUnauthenticatedRequestsAreRejectedWith401(): void {
		wp_set_current_user( 0 );

		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::READABLE, '/pv-redirects/v1/redirects' ),
			'rest_forbidden',
			401
		);

		$this->assertErrorResponse(
			$this->dispatch( WP_REST_Server::CREATABLE, '/pv-redirects/v1/settings', [
				'settings' => [ 'enabled' => false ],
			] ),
			'rest_forbidden',
			401
		);
	}

	// ---------------------------------------------------------------- shared destination contract

	/** @dataProvider \PV\Redirects\Tests\AdminTest::unsupportedSchemeProvider */
	public function testEveryRedirectMutationRejectsUnsupportedDestinationScheme( string $destination ): void {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		PostMetaStore::set( $page_id, '/before/', 301, true );
		OptionStore::set( '/scheme/', '/before/', 301 );

		foreach ( [
			[ 'POST', '/pv-redirects/v1/redirects' ],
			[ 'PUT', '/pv-redirects/v1/redirects' ],
			[ 'PUT', '/pv-redirects/v1/redirects/scheme' ],
			[ 'PUT', '/pv-redirects/v1/post-redirects/'.$page_id ],
		] as [ $method, $route ] ) {
			$this->assertErrorResponse(
				$this->dispatch( $method, $route, [ 'request' => '/scheme/', 'to' => $destination, 'status' => 302 ] ),
				'pv_redirects_invalid_destination',
				400
			);
			static::assertSame( [ 'to' => '/before/', 'status' => 301 ], OptionStore::get( '/scheme/' ) );
			static::assertSame( [ 'to' => '/before/', 'status' => 301, 'active' => true ], PostMetaStore::get( $page_id ) );
		}
	}

	/** @dataProvider \PV\Redirects\Tests\AdminTest::acceptedDestinationProvider */
	public function testManagerPreservesAcceptedDestinationsAcrossStores( string $destination ): void {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		PostMetaStore::set( $page_id, '/before/', 301, true );

		$this->assertSuccessResponse( $this->dispatch( 'POST', '/pv-redirects/v1/redirects', [
			'request' => '/accepted/', 'to' => $destination, 'status' => 301,
		] ), 201, [ 'to' => $destination ] );
		$this->assertSuccessResponse( $this->dispatch( 'PUT', '/pv-redirects/v1/post-redirects/'.$page_id, [
			'to' => $destination, 'status' => 301,
		] ), 200, [ 'to' => $destination ] );

		static::assertSame( $destination, OptionStore::get( '/accepted/' )['to'] );
		static::assertSame( $destination, PostMetaStore::get( $page_id )['to'] );
	}

	/** @dataProvider \PV\Redirects\Tests\AdminTest::surroundingWhitespaceProvider */
	public function testManagerTrimsDestinationsAcrossStores( string $entered, string $stored ): void {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		PostMetaStore::set( $page_id, '/before/', 301, true );

		$this->assertSuccessResponse( $this->dispatch( 'POST', '/pv-redirects/v1/redirects', [
			'request' => '/trimmed/', 'to' => $entered, 'status' => 301,
		] ), 201, [ 'to' => $stored ] );
		$this->assertSuccessResponse( $this->dispatch( 'PUT', '/pv-redirects/v1/post-redirects/'.$page_id, [
			'to' => $entered, 'status' => 301,
		] ), 200, [ 'to' => $stored ] );

		static::assertSame( $stored, OptionStore::get( '/trimmed/' )['to'] );
		static::assertSame( $stored, PostMetaStore::get( $page_id )['to'] );
	}

	/** @dataProvider blankDestinationProvider */
	public function testManagerRejectsBlankDestinations( string $destination ): void {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		PostMetaStore::set( $page_id, '/before/', 301, true );
		OptionStore::set( '/blank/', '/before/', 301 );

		foreach ( [
			[ 'POST', '/pv-redirects/v1/redirects' ],
			[ 'PUT', '/pv-redirects/v1/redirects' ],
			[ 'PUT', '/pv-redirects/v1/redirects/blank' ],
			[ 'PUT', '/pv-redirects/v1/post-redirects/'.$page_id ],
		] as [ $method, $route ] ) {
			$this->assertErrorResponse(
				$this->dispatch( $method, $route, [ 'request' => '/blank/', 'to' => $destination, 'status' => 302 ] ),
				'pv_redirects_invalid_destination',
				400
			);
			static::assertSame( [ 'to' => '/before/', 'status' => 301 ], OptionStore::get( '/blank/' ) );
			static::assertSame( [ 'to' => '/before/', 'status' => 301, 'active' => true ], PostMetaStore::get( $page_id ) );
		}
	}

	/** @return array<string, array{string}> */
	public static function blankDestinationProvider(): array {
		return [
			'empty'      => [ '' ],
			'spaces'     => [ '   ' ],
			'line break' => [ "\n" ],
		];
	}

	// ---------------------------------------------------------------- helpers

	/**
	 * Dispatch one request through the in-process REST server.
	 *
	 * @param  string               $method HTTP method. WP_REST_Server::EDITABLE is a
	 *                                      comma list ('PATCH, PUT, POST') and must not
	 *                                      be used here — WP_REST_Request expects one verb.
	 * @param  string               $route  Full route, e.g. `/pv-redirects/v1/redirects`.
	 * @param  array<string, mixed> $params Request parameters.
	 *
	 * @return WP_REST_Response|WP_Error The server's dispatch result.
	 */
	private function dispatch( string $method, string $route, array $params = [] ): WP_REST_Response|WP_Error {
		$request = new WP_REST_Request( $method, $route );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Assert a success envelope: status code plus `{ success: true, data }`, with the
	 * given key/value pairs asserted inside the `data` payload. Returns the payload —
	 * the same object api.js consumers receive after the client unwraps the envelope.
	 *
	 * @param  array<string, mixed> $expected_data
	 *
	 * @return array<string, mixed>
	 */
	private function assertSuccessResponse( WP_REST_Response|WP_Error $response, int $status, array $expected_data = [] ): array {
		static::assertInstanceOf( WP_REST_Response::class, $response );
		static::assertSame( $status, $response->get_status() );

		$data = $response->get_data();

		static::assertIsArray( $data );
		static::assertSame( true, $data['success'] ?? null, 'Success bodies must carry the { success, data } envelope' );

		$payload = $data['data'] ?? null;

		static::assertIsArray( $payload, 'Success bodies must carry the payload under data' );

		foreach ( $expected_data as $key => $value ) {
			static::assertSame( $value, $payload[ $key ] ?? null, "Response data['{$key}']" );
		}

		return $payload;
	}

	/**
	 * Assert the WP_Error JSON contract — top-level `code`, human `message`, and
	 * `data.status` — accepting both shapes dispatch() produces across WP versions:
	 * a bare WP_Error or a WP_REST_Response wrapping the error payload.
	 */
	private function assertErrorResponse( WP_REST_Response|WP_Error $response, string $code, int $status ): void {
		if ( $response instanceof WP_Error ) {
			static::assertSame( $code, $response->get_error_code() );
			static::assertSame( $status, $response->get_error_data( 'status' ) );
			static::assertNotSame( '', $response->get_error_message(), 'Errors must carry a human message' );

			return;
		}

		static::assertInstanceOf( WP_REST_Response::class, $response );
		static::assertSame( $status, $response->get_status() );

		$data = $response->get_data();

		static::assertIsArray( $data );
		static::assertSame( $code, $data['code'] ?? null );
		static::assertSame( $status, $data['data']['status'] ?? null );
		static::assertNotSame( '', $data['message'] ?? '', 'Errors must carry a human message' );
	}
}
