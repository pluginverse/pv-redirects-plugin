<?php

namespace PV\Redirects;

use WP_Post;

use function add_filter;
use function apply_filters;
use function explode;
use function get_current_blog_id;
use function home_url;
use function in_array;
use function is_int;
use function is_string;
use function remove_filter;
use function wp_parse_url;

/**
 * Opt-in permalink rewriting (docs/decisions/0012): on public HTML pages, a link to a
 * redirected post points straight at the destination and saves the visitor a request. Off
 * unless `pv/redirects/rewrite_permalinks` returns true. Reads only the computed map.
 *
 * @phpstan-import-type Map from RedirectMap
 */
final class PermalinkRewriter {

	private const LINK_FILTERS = [ 'post_link', 'page_link', 'post_type_link', 'attachment_link' ];

	private const CALLBACK = '\PV\Redirects\PermalinkRewriter::rewrite';

	/**
	 * The map per blog ID, so switch_to_blog() reads the right site's rules. Kept because
	 * every get_option() call unserializes the whole map again.
	 *
	 * @var array<int, Map|array{v: 0}>
	 */
	private static array $maps = [];

	/**
	 * Finished links by original permalink.
	 *
	 * @var array<string, string>
	 */
	private static array $links = [];

	/**
	 * `template_include` filter, used as the "a public HTML page is about to render" signal.
	 * The admin, REST, cron, feeds and sitemaps never reach it, and core's own redirects,
	 * which also call get_permalink(), have already run.
	 */
	public static function start( mixed $template ): mixed {
		if ( ! RedirectHandler::hasBypassParameter() && (bool) apply_filters( 'pv/redirects/rewrite_permalinks', false ) ) {
			foreach ( self::LINK_FILTERS as $link_filter ) {
				// Last, so it sees the finished permalink — the one the map is keyed by.
				add_filter( $link_filter, self::CALLBACK, PHP_INT_MAX, 4 );
			}
		}

		return $template;
	}

	/**
	 * Back to real permalinks for the rest of the request. RedirectMap::rebuild() needs
	 * this: keys built from rewritten permalinks would be destinations.
	 */
	public static function stop(): void {
		foreach ( self::LINK_FILTERS as $link_filter ) {
			remove_filter( $link_filter, self::CALLBACK, PHP_INT_MAX );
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
		if ( ! is_string( $permalink ) || $permalink === '' || in_array( true, $template_flags, true ) ) {
			return $permalink;
		}

		if ( ! isset( self::$links[$permalink] ) ) {
			// Stored before resolving: a pv/redirects/destination callback that asks for this
			// permalink gets the real one instead of recursing.
			self::$links[$permalink] = $permalink;
			self::$links[$permalink] = self::resolve( $permalink, $post instanceof WP_Post ? $post->ID : $post );
		}

		return self::$links[$permalink];
	}

	private static function resolve( string $permalink, mixed $post_id ): string {
		// The map is keyed by path alone, so another host's URL could match by accident.
		if ( wp_parse_url( $permalink, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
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
