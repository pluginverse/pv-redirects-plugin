<?php

namespace PV\Redirects;

use WP_Post;

use function add_filter;
use function apply_filters;
use function explode;
use function get_attachment_link;
use function get_current_blog_id;
use function home_url;
use function in_array;
use function is_int;
use function is_string;
use function remove_filter;
use function set_url_scheme;
use function str_contains;
use function str_starts_with;

/**
 * Opt-in permalink rewriting (docs/decisions/0012): on public HTML pages, a link to a
 * redirected post points straight at the destination and saves the visitor a request. Off
 * unless `pv/redirects/rewrite_permalinks` returns true. Reads only the computed map.
 *
 * @phpstan-import-type Map from RedirectMap
 */
final class PermalinkRewriter {

	private const LINK_FILTERS = [
		'post_link'       => '\PV\Redirects\PermalinkRewriter::rewrite',
		'page_link'       => '\PV\Redirects\PermalinkRewriter::rewrite',
		'post_type_link'  => '\PV\Redirects\PermalinkRewriter::rewrite',
		'attachment_link' => '\PV\Redirects\PermalinkRewriter::rewriteAttachment',
	];

	/**
	 * The map per blog ID, so switch_to_blog() reads the right site's rules. Kept because
	 * every get_option() call unserializes the whole map again.
	 *
	 * @var array<int, Map|array{v: 0}>
	 */
	private static array $maps = [];

	/**
	 * Finished links by blog ID and original permalink.
	 *
	 * @var array<int, array<string, string>>
	 */
	private static array $links = [];

	/** True while an attachment's real permalink is being built. */
	private static bool $paused = false;

	/**
	 * `template_include` filter, used as the "a public HTML page is about to render" signal.
	 * The admin, REST, cron, feeds and sitemaps never reach it, and core's own redirects,
	 * which also call get_permalink(), have already run.
	 */
	public static function start( mixed $template ): mixed {
		if ( ! RedirectHandler::hasBypassParameter() && (bool) apply_filters( 'pv/redirects/rewrite_permalinks', false ) ) {
			foreach ( self::LINK_FILTERS as $link_filter => $callback ) {
				// Last, so it sees the finished permalink — the one the map is keyed by.
				add_filter( $link_filter, $callback, PHP_INT_MAX, 4 );
			}
		}

		return $template;
	}

	/**
	 * Back to real permalinks for the rest of the request. RedirectMap::rebuild() needs
	 * this: keys built from rewritten permalinks would be destinations.
	 */
	public static function stop(): void {
		foreach ( self::LINK_FILTERS as $link_filter => $callback ) {
			remove_filter( $link_filter, $callback, PHP_INT_MAX );
		}

		self::$maps  = [];
		self::$links = [];
	}

	/**
	 * Permalink filter: the URL the redirect would send a visitor of this permalink to, or
	 * the permalink itself when nothing redirects it.
	 *
	 * @param  mixed  $permalink
	 * @param  mixed  $post              WP_Post or post ID, depending on the filter.
	 * @param  mixed  ...$template_flags $leavename and $sample: the caller wants a permalink
	 *                                   template or preview, not a link to follow.
	 */
	public static function rewrite( mixed $permalink, mixed $post = 0, mixed ...$template_flags ): mixed {
		if ( self::$paused || ! is_string( $permalink ) || $permalink === '' || in_array( true, $template_flags, true ) ) {
			return $permalink;
		}

		// page_link and attachment_link do not pass $leavename, so look for its placeholders.
		if ( str_contains( $permalink, '%pagename%' ) || str_contains( $permalink, '%postname%' ) ) {
			return $permalink;
		}

		$blog_id = get_current_blog_id();

		if ( ! isset( self::$links[$blog_id][$permalink] ) ) {
			// Stored before resolving: a pv/redirects/destination callback that asks for this
			// permalink gets the real one instead of recursing.
			self::$links[$blog_id][$permalink] = $permalink;
			self::$links[$blog_id][$permalink] = self::resolve( $permalink, $post instanceof WP_Post ? $post->ID : $post );
		}

		return self::$links[$blog_id][$permalink];
	}

	/**
	 * `attachment_link` filter. WordPress builds this link by extending the parent post's
	 * permalink, which is already a destination when the parent redirects. Build it again
	 * from the real one first.
	 */
	public static function rewriteAttachment( mixed $permalink, mixed $attachment_id = 0 ): mixed {
		if ( self::$paused || ! is_string( $permalink ) || ! is_int( $attachment_id ) ) {
			return $permalink;
		}

		self::$paused = true;

		try {
			$permalink = get_attachment_link( $attachment_id, str_contains( $permalink, '%postname%' ) );
		} finally {
			self::$paused = false;
		}

		return self::rewrite( $permalink, $attachment_id );
	}

	private static function resolve( string $permalink, mixed $post_id ): string {
		// The map is keyed by path alone, so a URL outside this site could match by accident.
		if ( ! str_starts_with( set_url_scheme( $permalink ), set_url_scheme( home_url( '/' ) ) ) ) {
			return $permalink;
		}

		$map = self::$maps[get_current_blog_id()] ??= RedirectMap::getShape();

		if ( $map['v'] === 0 || $map['settings']['enabled'] === false ) {
			return $permalink;
		}

		[ $path, $query ] = explode( '?', RedirectMap::permalinkPath( $permalink ), 2 ) + [ 1 => '' ];

		$match = RedirectHandler::matchPath( $map, $path, $query );
		$rule  = $match['rule'] ?? ( is_int( $post_id ) ? $map['posts'][$post_id] ?? null : null );

		if ( $rule === null ) {
			return $permalink;
		}

		$destination = RedirectHandler::destinationUrl( $map, $query, $rule, $match['captures'] ?? [] );

		return (string) apply_filters( 'pv/redirects/destination', $destination, $rule, $path );
	}
}
