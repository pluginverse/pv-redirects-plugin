<?php

namespace PV\Redirects\Tests;

use PV\Redirects\OptionStore;
use PV\Redirects\PermalinkRewriter;
use PV\Redirects\PostMetaStore;
use PV\Redirects\RedirectMap;
use PV\Redirects\Settings;

use function add_action;
use function add_filter;
use function apply_filters;
use function get_option;
use function get_permalink;
use function has_filter;
use function home_url;
use function register_post_type;
use function remove_action;
use function remove_all_filters;
use function remove_filter;
use function unregister_post_type;
use function update_option;
use function wp_list_pages;

/**
 * Opt-in permalink rewriting: off by default, starts at template_include, and links exactly
 * where the redirect would have sent the visitor. render() fires the real hook, so the
 * wiring in pv-redirects.php is covered too.
 */
final class PermalinkRewriterTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		PermalinkRewriter::stop();
		unset( $_GET['action'] );
		$this->set_permalink_structure( '/%postname%/' );
	}

	protected function tearDown(): void {
		PermalinkRewriter::stop();
		remove_all_filters( 'pv/redirects/rewrite_permalinks' );
		remove_all_filters( 'pv/redirects/destination' );
		unset( $_GET['action'] );

		parent::tearDown();
	}

	/** Reach the point where WordPress includes the template of a public page. */
	private static function render(): void {
		static::assertSame( '/theme/index.php', apply_filters( 'template_include', '/theme/index.php' ) );
	}

	private static function optIn(): void {
		add_filter( 'pv/redirects/rewrite_permalinks', '__return_true' );
	}

	private static function isRewriting(): bool {
		return has_filter( 'post_link', '\PV\Redirects\PermalinkRewriter::rewrite' ) !== false;
	}

	private static function redirectedPost( string $slug, string $to, int $status = 301, string $post_type = 'post' ): int {
		$post_id = self::factory()->post->create( [ 'post_name' => $slug, 'post_type' => $post_type ] );
		PostMetaStore::set( $post_id, $to, $status, true );

		return $post_id;
	}

	// ---------------------------------------------------------------- opt-in

	public function testOffByDefault(): void {
		$post_id = self::redirectedPost( 'old', '/new/' );

		self::render();

		static::assertFalse( self::isRewriting() );
		static::assertSame( home_url( '/old/' ), get_permalink( $post_id ) );
	}

	public function testOptInAloneDoesNotRewriteBeforeATemplateRenders(): void {
		$post_id = self::redirectedPost( 'old', '/new/' );
		self::optIn();

		static::assertSame( home_url( '/old/' ), get_permalink( $post_id ) );
	}

	// ---------------------------------------------------------------- which links

	public function testRewritesEveryPostTypeLink(): void {
		register_post_type( 'pv_book', [ 'public' => true ] );

		try {
			$post_id       = self::redirectedPost( 'old-post', '/new-post/' );
			$page_id       = self::redirectedPost( 'old-page', 'https://ext.example/page', 302, 'page' );
			$book_id       = self::redirectedPost( 'old-book', '/new-book/', 308, 'pv_book' );
			$attachment_id = self::factory()->attachment->create( [ 'post_name' => 'old-file' ] );
			PostMetaStore::set( $attachment_id, '/new-file/', 301, true );
			$untouched_id = self::factory()->post->create( [ 'post_name' => 'untouched' ] );

			self::optIn();
			self::render();

			static::assertSame( home_url( '/new-post/' ), get_permalink( $post_id ) );
			static::assertSame( 'https://ext.example/page', get_permalink( $page_id ) );
			static::assertSame( home_url( '/new-book/' ), get_permalink( $book_id ) );
			static::assertSame( home_url( '/new-file/' ), get_permalink( $attachment_id ) );
			static::assertSame( home_url( '/untouched/' ), get_permalink( $untouched_id ) );
		} finally {
			unregister_post_type( 'pv_book' );
		}
	}

	public function testAttachmentsOfARedirectedPostKeepTheirOwnLinks(): void {
		$parent_id     = self::redirectedPost( 'old-parent', 'https://ext.example/landing' );
		$plain_id      = self::factory()->attachment->create( [ 'post_name' => 'photo', 'post_parent' => $parent_id ] );
		$redirected_id = self::factory()->attachment->create( [ 'post_name' => 'moved', 'post_parent' => $parent_id ] );
		OptionStore::set( '/old-parent/moved/', '/new-file/', 301 );

		self::optIn();
		self::render();

		static::assertSame( 'https://ext.example/landing', get_permalink( $parent_id ) );
		static::assertSame( home_url( '/old-parent/photo/' ), get_permalink( $plain_id ) );
		static::assertSame( home_url( '/new-file/' ), get_permalink( $redirected_id ) );
		static::assertSame( home_url( '/old-parent/%postname%/' ), get_permalink( $plain_id, true ) );
	}

	public function testPageListsLinkToTheDestination(): void {
		self::redirectedPost( 'old-page', 'https://ext.example/page', 301, 'page' );

		self::optIn();
		self::render();

		static::assertStringContainsString( 'href="https://ext.example/page"', (string) wp_list_pages( [ 'echo' => false ] ) );
	}

	public function testStandaloneRuleBeatsThePostsOwnRedirect(): void {
		$post_id = self::redirectedPost( 'contested', '/from-post/' );
		OptionStore::set( '/contested/', '/from-standalone/', 301 );

		self::optIn();
		self::render();

		static::assertSame( home_url( '/from-standalone/' ), get_permalink( $post_id ) );
	}

	public function testWildcardRuleRewritesWithCaptures(): void {
		$parent_id = self::factory()->post->create( [ 'post_name' => 'team', 'post_type' => 'page' ] );
		$child_id  = self::factory()->post->create( [ 'post_name' => 'ana', 'post_type' => 'page', 'post_parent' => $parent_id ] );
		OptionStore::set( '/team/*', '/people/*', 301 );

		self::optIn();
		self::render();

		static::assertSame( home_url( '/people/ana/' ), get_permalink( $child_id ) );
	}

	public function testFollowsResolvedChains(): void {
		$post_id = self::redirectedPost( 'first', '/middle/' );
		OptionStore::set( '/middle/', '/end/', 301 );

		self::optIn();
		self::render();

		static::assertSame( home_url( '/end/' ), get_permalink( $post_id ) );
	}

	public function testDriftedPermalinkFallsBackToThePostIndex(): void {
		$post_id = self::factory()->post->create( [ 'post_name' => 'renamed' ] );
		$this->seedMap( self::makeMap( [], [], [ $post_id => [ 'to' => '/new/', 'status' => 301 ] ] ) );

		self::optIn();
		self::render();

		static::assertSame( home_url( '/new/' ), get_permalink( $post_id ) );
	}

	// ---------------------------------------------------------------- same URL as the redirect

	public function testKeepsThePermalinkQueryLikeTheRedirectDoes(): void {
		$add_language = static fn ( string $permalink ): string => $permalink . '?lang=fr';
		add_filter( 'post_link', $add_language );

		try {
			$post_id = self::redirectedPost( 'old', '/new/#part' );

			self::optIn();
			self::render();

			static::assertSame( home_url( '/new/?lang=fr#part' ), get_permalink( $post_id ) );
		} finally {
			remove_filter( 'post_link', $add_language );
		}
	}

	public function testDestinationFilterAppliesAndRedirectActionDoesNot(): void {
		$post_id   = self::redirectedPost( 'old', '/new/' );
		$redirects = 0;
		$arguments = [];
		$count     = static function () use ( &$redirects ): void {
			++$redirects;
		};
		add_action( 'pv/redirects/redirect', $count );
		add_filter(
			'pv/redirects/destination',
			static function ( string $destination, array $rule, string $request ) use ( &$arguments ): string {
				$arguments[] = [ $destination, $rule['to'], $request ];

				return 'https://filtered.example/';
			},
			10,
			3
		);

		try {
			self::optIn();
			self::render();

			static::assertSame( 'https://filtered.example/', get_permalink( $post_id ) );
			static::assertSame( 'https://filtered.example/', get_permalink( $post_id ) );
			static::assertSame( [ [ home_url( '/new/' ), '/new/', '/old/' ] ], $arguments, 'Each link resolves once per request' );
			static::assertSame( 0, $redirects );
		} finally {
			remove_action( 'pv/redirects/redirect', $count );
		}
	}

	public function testDestinationFilterMayCallGetPermalink(): void {
		$post_id = self::redirectedPost( 'old', '/new/' );
		add_filter( 'pv/redirects/destination', static fn (): string => get_permalink( $post_id ) . '?seen=1' );

		self::optIn();
		self::render();

		static::assertSame( home_url( '/old/?seen=1' ), get_permalink( $post_id ) );
	}

	// ---------------------------------------------------------------- left alone

	public function testDisabledRedirectsAreNotRewritten(): void {
		$post_id = self::redirectedPost( 'old', '/new/' );
		Settings::update( [ 'enabled' => false ] );

		self::optIn();
		self::render();

		static::assertSame( home_url( '/old/' ), get_permalink( $post_id ) );
	}

	public function testBypassParameterKeepsRealLinks(): void {
		$post_id        = self::redirectedPost( 'old', '/new/' );
		$_GET['action'] = 'no-redirect';

		self::optIn();
		self::render();

		static::assertFalse( self::isRewriting() );
		static::assertSame( home_url( '/old/' ), get_permalink( $post_id ) );
	}

	public function testPermalinkTemplatesAndSamplesAreUntouched(): void {
		$post_id = self::redirectedPost( 'old', '/new/' );
		$page_id = self::redirectedPost( 'old-page', '/new-page/', 301, 'page' );

		self::optIn();
		self::render();

		static::assertSame( home_url( '/%postname%/' ), get_permalink( $post_id, true ) );
		static::assertSame( home_url( '/%pagename%/' ), get_permalink( $page_id, true ) );
		static::assertSame( home_url( '/old-page/' ), apply_filters( 'page_link', home_url( '/old-page/' ), $page_id, true ) );
	}

	public function testPermalinkOutsideASubdirectoryHomeIsUntouched(): void {
		$home = get_option( 'home' );
		update_option( 'home', 'http://localhost/blog' );

		try {
			OptionStore::set( '/old/', '/new/', 301 );
			OptionStore::set( '/*', '/caught/', 301 );
			self::optIn();
			self::render();

			static::assertSame( 'http://localhost/blog/new/', apply_filters( 'post_link', 'http://localhost/blog/old/', 0, false ) );
			static::assertSame( 'http://localhost/old/', apply_filters( 'post_link', 'http://localhost/old/', 0, false ) );
			static::assertSame( 'http://localhost/blog-archive/old/', apply_filters( 'post_link', 'http://localhost/blog-archive/old/', 0, false ) );
		} finally {
			update_option( 'home', $home );
		}
	}

	public function testPermalinkOnAnotherHostIsUntouched(): void {
		OptionStore::set( '/old/', '/new/', 301 );
		$post_id   = self::factory()->post->create( [ 'post_name' => 'old' ] );
		$to_mirror = static fn (): string => 'https://mirror.example/old/';
		add_filter( 'post_link', $to_mirror );

		try {
			self::optIn();
			self::render();

			static::assertSame( 'https://mirror.example/old/', get_permalink( $post_id ) );
		} finally {
			remove_filter( 'post_link', $to_mirror );
		}
	}

	// ---------------------------------------------------------------- map safety and cost

	public function testRebuildWhileRewritingKeepsRealKeys(): void {
		$post_id = self::redirectedPost( 'old', '/new/' );
		$before  = RedirectMap::getShape();

		self::optIn();
		self::render();
		static::assertSame( home_url( '/new/' ), get_permalink( $post_id ) );

		$after = RedirectMap::rebuild();

		static::assertSame( $before['exact'], $after['exact'] );
		static::assertFalse( self::isRewriting() );
		static::assertSame( home_url( '/old/' ), get_permalink( $post_id ) );
	}

	public function testRewritingAddsNoQueries(): void {
		global $wpdb;

		$post_ids = [ self::redirectedPost( 'one', '/new-one/' ), self::redirectedPost( 'two', '/new-two/' ) ];
		array_map( 'get_permalink', $post_ids );

		self::optIn();
		$queries_before = $wpdb->num_queries;
		self::render();
		$links = array_map( 'get_permalink', $post_ids );

		static::assertSame( [ home_url( '/new-one/' ), home_url( '/new-two/' ) ], $links );
		static::assertSame( $queries_before, $wpdb->num_queries );
	}
}
