<?php

namespace PV\Redirects;

use function __;
use function array_diff;
use function array_intersect;
use function array_keys;
use function array_merge;
use function checkdnsrr;
use function explode;
use function file_exists;
use function get_current_blog_id;
use function get_post_types;
use function get_site_by_path;
use function gethostbyname;
use function home_url;
use function in_array;
use function is_array;
use function is_multisite;
use function is_post_publicly_viewable;
use function is_string;
use function is_wp_error;
use function ltrim;
use function parse_str;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function rawurldecode;
use function rest_get_url_prefix;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function url_to_postid;
use function wp_http_validate_url;
use function wp_parse_url;
use function wp_remote_retrieve_response_code;
use function wp_safe_remote_get;
use function wp_safe_remote_head;
use function wp_sanitize_redirect;

/**
 * Judges one redirect destination; stores nothing and never changes a redirect.
 * `broken` needs evidence, and whatever cannot be proved either way is `unknown`
 * (docs/decisions/0016). Called only from cron, never on the front-end read path.
 *
 * @phpstan-import-type Map from RedirectMap
 * @phpstan-import-type ExactRule from RedirectMap
 * @phpstan-import-type PostRule from RedirectMap
 * @phpstan-import-type WildcardRule from Matcher
 *
 * @phpstan-type Verdict array{status: 'ok'|'broken'|'unknown', reason: string, code?: int}
 * @phpstan-type Classified array{kind: 'settled', verdict: Verdict}|array{kind: 'local', url: string, path: string, query: string}|array{kind: 'external', url: string}
 */
final class DestinationChecker {

	/** Browsers stop following redirects at about this many hops. */
	private const MAX_REDIRECT_HOPS = 20;

	private const REQUEST_TIMEOUT_SECONDS = 5;

	/** Query vars that name one post or page in a rewrite rule. */
	private const SINGULAR_QUERY_VARS = [ 'pagename', 'name', 'attachment', 'p', 'page_id', 'attachment_id' ];

	/** Query vars that may accompany them without changing what is asked for. */
	private const SINGULAR_MODIFIERS = [ 'page', 'post_type', 'year', 'monthnum', 'day', 'hour', 'minute', 'second', 'category_name', 'author_name' ];

	/**
	 * Sort a destination by what it costs to check, without any I/O: already `settled`, a
	 * `local` lookup, or an `external` request.
	 *
	 * @return Classified
	 */
	public static function classify( string $destination ): array {
		// PHP cannot parse "http:///page/", so the resolver would take it for a relative path.
		if ( preg_match( '#^https?:/{3}#i', $destination ) === 1 ) {
			return self::settled( 'broken', 'no_domain' );
		}

		$url   = Matcher::resolveDestination( $destination, [], home_url() );
		$parts = wp_parse_url( $url );

		if ( $parts === false ) {
			return self::settled( 'broken', 'invalid_url' );
		}

		if ( ! in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true ) ) {
			return self::settled( 'unknown', 'not_web_address' );
		}

		$host = rtrim( strtolower( $parts['host'] ?? '' ), '.' );

		if ( $host === '' ) {
			return self::settled( 'broken', 'no_domain' );
		}

		$is_home = self::isHomeOrigin( $parts );

		// A dotless host cannot be a public domain. A bracketed IPv6 address has no dots either.
		if ( ! $is_home && ! str_contains( $host, '.' ) && ! str_starts_with( $host, '[' ) && ! str_contains( $host, '*' ) ) {
			return self::settled( 'broken', 'no_domain' );
		}

		if ( str_contains( $destination, '*' ) ) {
			return self::settled( 'unknown', 'wildcard' );
		}

		if ( ! $is_home ) {
			return [ 'kind' => 'external', 'url' => $url ];
		}

		$path      = $parts['path'] ?? '/';
		$home_path = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );

		if ( $home_path !== '' ) {
			if ( $path !== $home_path && ! str_starts_with( $path, $home_path.'/' ) ) {
				return self::settled( 'unknown', 'outside_site' );
			}

			$path = substr( $path, strlen( $home_path ) );
		}

		return [
			'kind'  => 'local',
			'url'   => $url,
			'path'  => $path === '' ? '/' : $path,
			'query' => $parts['query'] ?? '',
		];
	}

	/**
	 * Check an address on this site with the rules in memory and a few queries; no request.
	 * `unconfirmed` means no published page was found, so only a request can settle it: a
	 * plugin may generate the page, or WordPress may redirect to a similar or renamed one.
	 *
	 * @param  Map  $map
	 *
	 * @return Verdict
	 */
	public static function checkLocal( string $url, string $path, string $query, array $map ): array {
		if ( self::belongsToAnotherSite( $url ) ) {
			return [ 'status' => 'unknown', 'reason' => 'outside_site' ];
		}

		// No post lives there.
		if ( preg_match( '#^/(?:wp-admin|wp-includes|wp-content|'.preg_quote( rest_get_url_prefix(), '#' ).')(?:/|$)#i', $path ) === 1 ) {
			return [ 'status' => 'unknown', 'reason' => 'not_a_page' ];
		}

		$through_rules = self::followRules( $url, $path, $query, $map );

		if ( $through_rules !== null ) {
			return $through_rules;
		}

		if ( $path === '/' && $query === '' ) {
			return [ 'status' => 'ok', 'reason' => 'found' ];
		}

		$post_id = url_to_postid( $url );

		if ( $post_id > 0 ) {
			return is_post_publicly_viewable( $post_id )
				? [ 'status' => 'ok', 'reason' => 'found' ]
				: [ 'status' => 'unknown', 'reason' => 'unconfirmed' ];
		}

		if ( $path === '/' || self::looksLikeFile( $path ) || ! self::asksForOnePost( $path ) ) {
			return [ 'status' => 'unknown', 'reason' => 'not_a_page' ];
		}

		return [ 'status' => 'unknown', 'reason' => 'unconfirmed' ];
	}

	/**
	 * Ask an address whether it exists. Any 2xx or 3xx passes; redirects are not followed.
	 * Every request, a GET fallback included, takes one from $requests_left. Null when that
	 * runs out first.
	 *
	 * @param  'HEAD'|'GET'  $method  GET skips the cheaper first try.
	 *
	 * @return Verdict|null
	 */
	public static function checkByRequest( string $url, int &$requests_left, string $method = 'HEAD' ): ?array {
		// What visitors are sent: wp_redirect() applies the same encoding.
		$url = explode( '#', wp_sanitize_redirect( $url ) )[0];

		while ( $requests_left > 0 ) {
			--$requests_left;

			$arguments = [ 'timeout' => self::REQUEST_TIMEOUT_SECONDS, 'redirection' => 0 ];
			$response  = $method === 'HEAD'
				? wp_safe_remote_head( $url, $arguments )
				: wp_safe_remote_get( $url, $arguments + [ 'limit_response_size' => 1024 ] );

			if ( is_wp_error( $response ) ) {
				return [
					'status' => 'unknown',
					'reason' => self::isRequestForbidden( $url, (string) $response->get_error_code() ) ? 'request_not_allowed' : 'no_answer',
				];
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			// Some servers refuse or mishandle HEAD, so a refusal counts only after a GET.
			if ( $method === 'HEAD' && ( ( $code >= 400 && $code < 500 && $code !== 429 ) || $code === 501 ) ) {
				$method = 'GET';
				continue;
			}

			return self::verdictForCode( $code );
		}

		return null;
	}

	/**
	 * One sentence for administrators about a verdict.
	 */
	public static function describe( string $destination, string $reason, int $code = 0 ): string {
		switch ( $reason ) {
			case 'found':
				return __( 'A published page was found.', 'pv-redirects' );
			case 'redirect':
				return __( 'Leads to another redirect, which is checked separately.', 'pv-redirects' );
			case 'answered':
				return __( 'The address answered normally.', 'pv-redirects' );
			case 'no_domain':
				return self::describeMissingDomain( $destination );
			case 'invalid_url':
				return __( 'This is not a valid web address.', 'pv-redirects' );
			case 'loop':
				return __( 'This redirect leads back to itself, so visitors never arrive.', 'pv-redirects' );
			case 'unconfirmed':
				return __( 'No published page was found. Waiting for a request to confirm this.', 'pv-redirects' );
			case 'gone':
				/* translators: %d: HTTP status code. */
				return sprintf( __( 'This page does not exist (HTTP %d).', 'pv-redirects' ), $code );
			case 'no_answer':
				return __( 'The address did not answer. The site may be down, or this server may not be able to reach it.', 'pv-redirects' );
			case 'refused':
			case 'server_error':
				/* translators: %d: HTTP status code. */
				return sprintf( __( 'The address did not give a clear answer (HTTP %d). The page may still work for visitors.', 'pv-redirects' ), $code );
			case 'request_not_allowed':
				return __( 'WordPress does not allow this server to contact this address.', 'pv-redirects' );
			case 'wildcard':
				return __( 'Cannot be checked: the destination depends on the matched text.', 'pv-redirects' );
			case 'not_web_address':
				return __( 'Cannot be checked: this is not a web address.', 'pv-redirects' );
			case 'outside_site':
				return __( 'Cannot be checked: this address is outside this WordPress site.', 'pv-redirects' );
			default:
				return __( 'Cannot be checked: this may be a file, an archive, or an address that another part of the site handles.', 'pv-redirects' );
		}
	}

	/**
	 * Name the likely cause: a page path typed without its leading slash. Only a suggestion,
	 * because a dotless host can be intentional (docs/decisions/0015, 0016).
	 */
	private static function describeMissingDomain( string $destination ): string {
		$rest = (string) preg_replace( '#^[a-z][a-z0-9+.-]*:/*#i', '', $destination );

		if ( $rest === '' ) {
			return __( 'This address has no domain name.', 'pv-redirects' );
		}

		return sprintf(
			/* translators: 1: first part of the address, 2: suggested site path. */
			__( '"%1$s" is not a full domain name. If this is a page on this site, the destination should probably be "%2$s".', 'pv-redirects' ),
			explode( '/', $rest )[0],
			'/'.$rest
		);
	}

	/**
	 * @param  'ok'|'broken'|'unknown'  $status
	 *
	 * @return array{kind: 'settled', verdict: Verdict}
	 */
	private static function settled( string $status, string $reason ): array {
		return [ 'kind' => 'settled', 'verdict' => [ 'status' => $status, 'reason' => $reason ] ];
	}

	/**
	 * Whether a URL is on the home URL's host and port. Scheme and a leading "www." are ignored.
	 *
	 * @param  array{scheme?: string, host?: string, port?: int, path?: string, query?: string, ...}  $parts
	 */
	private static function isHomeOrigin( array $parts ): bool {
		$home = wp_parse_url( home_url() );

		return $home !== false && self::origin( $home ) === self::origin( $parts );
	}

	/**
	 * @param  array{scheme?: string, host?: string, port?: int, ...}  $parts
	 */
	private static function origin( array $parts ): string {
		$host = (string) preg_replace( '#^www\.#', '', rtrim( strtolower( $parts['host'] ?? '' ), '.' ) );
		$port = $parts['port'] ?? 80;

		return $host.':'.( $port === 443 ? 80 : $port );
	}

	/** On multisite, another site of the network can own part of this site's address space. */
	private static function belongsToAnotherSite( string $url ): bool {
		if ( ! is_multisite() ) {
			return false;
		}

		$site = get_site_by_path( (string) wp_parse_url( $url, PHP_URL_HOST ), (string) wp_parse_url( $url, PHP_URL_PATH ) );

		return $site !== false && (int) $site->blog_id !== get_current_blog_id();
	}

	/**
	 * Follow this site's own rules from an address, in memory. Null when no rule matches it.
	 *
	 * @param  Map  $map
	 *
	 * @return Verdict|null
	 */
	private static function followRules( string $url, string $path, string $query, array $map ): ?array {
		$visited = [];

		for ( $hop = 0; $hop < self::MAX_REDIRECT_HOPS; ++$hop ) {
			$match = self::skipsRules( $url, $path, $query ) ? null : self::matchRule( $path, $query, $map );

			if ( $match === null ) {
				return $hop === 0 ? null : [ 'status' => 'ok', 'reason' => 'redirect' ];
			}

			$address = $path.'?'.$query;

			if ( isset( $visited[$address] ) ) {
				break;
			}

			$visited[$address] = true;

			$next = self::classify( RedirectHandler::destinationUrl( $map, $query, $match['rule'], $match['captures'] ) );

			if ( $next['kind'] !== 'local' ) {
				return [ 'status' => 'ok', 'reason' => 'redirect' ];
			}

			$url   = $next['url'];
			$path  = $next['path'];
			$query = $next['query'];
		}

		return [ 'status' => 'broken', 'reason' => 'loop' ];
	}

	/**
	 * The rule a visitor would meet: by address, else by post ID as in
	 * RedirectHandler::templateRedirect().
	 *
	 * @param  Map  $map
	 *
	 * @return array{rule: ExactRule|WildcardRule|PostRule, captures: array<string, string>}|null
	 */
	private static function matchRule( string $path, string $query, array $map ): ?array {
		$match = RedirectHandler::matchPath( $map, $path, $query );

		if ( $match !== null || preg_match( '#(?:^|&)(?:p|page_id|attachment_id)=(\d+)#', $query, $matches ) !== 1 ) {
			return $match;
		}

		$rule = $map['posts'][(int) $matches[1]] ?? null;

		return $rule === null ? null : [ 'rule' => $rule, 'captures' => [] ];
	}

	/** Addresses RedirectHandler leaves alone, so a chain of redirects ends there. */
	private static function skipsRules( string $url, string $path, string $query ): bool {
		parse_str( $query, $query_vars );

		return preg_match( '#^/(?:wp-admin|'.preg_quote( rest_get_url_prefix(), '#' ).')(?:/|$)#i', $path ) === 1
			|| ( $query_vars['action'] ?? '' ) === 'no-redirect'
			|| ( $query_vars['rest_route'] ?? '' ) !== ''
			|| self::belongsToAnotherSite( $url );
	}

	/** An unresolved path that the web server may answer without WordPress. */
	private static function looksLikeFile( string $path ): bool {
		if ( preg_match( '#\.[a-z0-9]{1,8}/?$#i', $path ) === 1 ) {
			return true;
		}

		$decoded = rawurldecode( $path );

		return ! str_contains( $decoded, '..' ) && ! str_contains( $decoded, "\0" ) && file_exists( ABSPATH.ltrim( $decoded, '/' ) );
	}

	/**
	 * Whether WordPress would look for one post or page at this path. Only then does finding
	 * nothing prove that the page is missing. Mirrors the rule loop in WP::parse_request().
	 */
	private static function asksForOnePost( string $path ): bool {
		global $wp_rewrite;

		$request = ltrim( $path, '/' );
		$rules   = $wp_rewrite->wp_rewrite_rules();

		foreach ( is_array( $rules ) ? $rules : [] as $pattern => $template ) {
			if ( ! is_string( $template ) || ( preg_match( "#^$pattern#", $request ) !== 1 && preg_match( "#^$pattern#", rawurldecode( $request ) ) !== 1 ) ) {
				continue;
			}

			// With verbose page rules, WordPress skips a page rule whose page does not exist.
			if ( $wp_rewrite->use_verbose_page_rules && preg_match( '/pagename=\$matches\[\d+\]/', $template ) === 1 ) {
				continue;
			}

			parse_str( (string) preg_replace( '#^.*\?#', '', $template ), $query_vars );

			$requested = array_keys( $query_vars );
			$singular  = self::SINGULAR_QUERY_VARS;

			foreach ( get_post_types( [], 'objects' ) as $post_type ) {
				if ( is_string( $post_type->query_var ) && $post_type->query_var !== '' ) {
					$singular[] = $post_type->query_var;
				}
			}

			return array_intersect( $requested, $singular ) !== []
				&& array_diff( $requested, array_merge( $singular, self::SINGULAR_MODIFIERS ) ) === [];
		}

		return false;
	}

	/**
	 * Tell "this server may not ask" from "nobody answered". wp_http_validate_url() also fails
	 * when a host name does not resolve, which is a missing answer, and for IPv6, which it
	 * does not support.
	 */
	private static function isRequestForbidden( string $url, string $error_code ): bool {
		if ( $error_code === 'http_request_not_executed' ) {
			return true;
		}

		if ( wp_http_validate_url( $url ) !== false ) {
			return false;
		}

		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		return str_starts_with( $host, '[' )
			|| preg_match( '#^[\d.]+$#', $host ) === 1
			|| gethostbyname( $host ) !== $host
			|| checkdnsrr( $host, 'AAAA' );
	}

	/**
	 * @return Verdict
	 */
	private static function verdictForCode( int $code ): array {
		if ( $code >= 200 && $code < 400 ) {
			return [ 'status' => 'ok', 'reason' => 'answered', 'code' => $code ];
		}

		if ( $code === 404 || $code === 410 ) {
			return [ 'status' => 'broken', 'reason' => 'gone', 'code' => $code ];
		}

		return [ 'status' => 'unknown', 'reason' => $code >= 500 && $code < 600 ? 'server_error' : 'refused', 'code' => $code ];
	}
}
