<?php

namespace PV\Redirects\Tests;

use PV\Redirects\OptionStore;
use PV\Redirects\PostMetaStore;
use PV\Redirects\RedirectMap;
use PV\Redirects\Settings;

use function add_action;
use function add_filter;
use function remove_action;
use function remove_filter;
use function update_option;
use function update_post_meta;

/**
 * pv/redirects/changed: fires after the new map is stored, only when something a visitor
 * would notice changed, and says what. Payload contract per docs/decisions/0013.
 */
final class RedirectChangeEventTest extends TestCase {

	/** @var list<array<string, mixed>> */
	private array $events = [];

	/** @var callable */
	private $listener;

	protected function setUp(): void {
		parent::setUp();

		PostMetaStore::rebuildPendingMap();
		$this->set_permalink_structure( '/%postname%/' );
		RedirectMap::rebuild();

		$this->events   = [];
		$this->listener = function ( array $changes ): void {
			$this->events[] = $changes;
		};
		add_action( 'pv/redirects/changed', $this->listener );
	}

	protected function tearDown(): void {
		remove_action( 'pv/redirects/changed', $this->listener );

		parent::tearDown();
	}

	/** @return array<string, mixed> */
	private static function change( string $request, ?int $post_id, ?array $before, ?array $after ): array {
		return [ 'request' => $request, 'post_id' => $post_id, 'before' => $before, 'after' => $after ];
	}

	/** @return array{to: string, status: int} */
	private static function to( string $to, int $status = 301 ): array {
		return [ 'to' => $to, 'status' => $status ];
	}

	public function testReportsAStandaloneRedirectAddedEditedAndRemoved(): void {
		OptionStore::set( '/old/', '/a/', 301 );
		OptionStore::set( '/old/', '/b/', 302 );
		OptionStore::delete( '/old/' );

		static::assertSame(
			[
				[ 'redirects' => [ self::change( '/old/', null, null, self::to( '/a/' ) ) ], 'settings' => [] ],
				[ 'redirects' => [ self::change( '/old/', null, self::to( '/a/' ), self::to( '/b/', 302 ) ) ], 'settings' => [] ],
				[ 'redirects' => [ self::change( '/old/', null, self::to( '/b/', 302 ), null ) ], 'settings' => [] ],
			],
			$this->events
		);
	}

	public function testReportsThePostIdOfAPostRedirect(): void {
		$post_id = self::factory()->post->create( [ 'post_name' => 'old-post' ] );

		PostMetaStore::set( $post_id, '/new/', 301, true );
		PostMetaStore::set( $post_id, '/new/', 301, false );

		static::assertSame(
			[
				[ self::change( '/old-post/', $post_id, null, self::to( '/new/' ) ) ],
				[ self::change( '/old-post/', $post_id, self::to( '/new/' ), null ) ],
			],
			array_column( $this->events, 'redirects' )
		);
	}

	public function testKeepsThePostIdWhenAStandaloneRuleTakesOverItsPath(): void {
		$post_id = self::factory()->post->create( [ 'post_name' => 'contested' ] );
		PostMetaStore::set( $post_id, '/from-post/', 301, true );
		$this->events = [];

		OptionStore::set( '/contested/', '/from-standalone/', 301 );

		static::assertSame(
			[ [ self::change( '/contested/', $post_id, self::to( '/from-post/' ), self::to( '/from-standalone/' ) ) ] ],
			array_column( $this->events, 'redirects' )
		);
	}

	public function testReportsAWildcardByItsPattern(): void {
		OptionStore::set( '/old-blog/*', '/blog/*', 301 );

		static::assertSame(
			[ [ self::change( '/old-blog/*', null, null, self::to( '/blog/*' ) ) ] ],
			array_column( $this->events, 'redirects' )
		);
	}

	public function testReportsEarlierHopsWhenTheirFinalDestinationChanges(): void {
		OptionStore::set( '/a/', '/b/', 301 );
		OptionStore::set( '/b/', '/c/', 301 );
		$this->events = [];

		OptionStore::set( '/b/', '/d/', 301 );

		static::assertSame(
			[
				[
					self::change( '/a/', null, self::to( '/c/' ), self::to( '/d/' ) ),
					self::change( '/b/', null, self::to( '/c/' ), self::to( '/d/' ) ),
				],
			],
			array_column( $this->events, 'redirects' )
		);
	}

	public function testReportsOnlySettingsThatChanged(): void {
		Settings::update( [ 'enabled' => false, 'preserve_qs' => true ] );

		static::assertSame(
			[ [ 'redirects' => [], 'settings' => [ 'enabled' => [ 'before' => true, 'after' => false ] ] ] ],
			$this->events
		);
	}

	public function testStaysQuietWhenNothingChanged(): void {
		OptionStore::set( '/old/', '/a/', 301 );
		$this->events = [];

		RedirectMap::rebuild();
		OptionStore::set( '/old/', '/a/', 301 );

		static::assertSame( [], $this->events );
	}

	public function testStaysQuietWhenTheMapCannotBeStored(): void {
		$keep_old_map = static fn ( mixed $new, mixed $old ): mixed => $old;
		add_filter( 'pre_update_option_pv_redirects_map', $keep_old_map, 10, 2 );

		try {
			OptionStore::set( '/old/', '/a/', 301 );
			static::assertSame( [], $this->events );
		} finally {
			remove_filter( 'pre_update_option_pv_redirects_map', $keep_old_map );
		}

		RedirectMap::rebuild();

		static::assertCount( 1, $this->events, 'The next successful rebuild announces the change' );
	}

	public function testUpgradingAnOldMapWithMixedCaseQueriesIsNotAChange(): void {
		update_option( 'pv_redirects', [ '/old/?Foo=Bar' => [ 'to' => '/new/', 'status' => 301 ] ] );
		$this->seedMap( self::makeMap( [ '/old/?Foo=Bar' => [ 'to' => '/new/', 'status' => 301, 'src' => 'o' ] ] ) );

		RedirectMap::upgrade();

		static::assertArrayHasKey( '/old/?foo=bar', RedirectMap::get()['exact'] );
		static::assertSame( [], $this->events );
	}

	public function testOneEditorSaveFiresOneEventAfterTheMapIsStored(): void {
		$post_id         = self::factory()->post->create( [ 'post_name' => 'edited' ] );
		$stored_at_event = null;
		$read_map        = static function () use ( &$stored_at_event ): void {
			$stored_at_event = RedirectMap::getShape();
		};
		add_action( 'pv/redirects/changed', $read_map );

		try {
			update_post_meta( $post_id, PostMetaStore::META_TO, '/new/' );
			update_post_meta( $post_id, PostMetaStore::META_STATUS, '302' );
			update_post_meta( $post_id, PostMetaStore::META_ACTIVE, '1' );
			static::assertSame( [], $this->events, 'Nothing is announced before the new redirects are live' );

			PostMetaStore::rebuildPendingMap();
		} finally {
			remove_action( 'pv/redirects/changed', $read_map );
		}

		static::assertCount( 1, $this->events );
		static::assertSame( '/new/', $stored_at_event['exact']['/edited/']['to'] ?? null );
	}
}
