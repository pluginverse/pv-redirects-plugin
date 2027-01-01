<?php

namespace PV\Redirects;

use InvalidArgumentException;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function __;
use function array_filter;
use function array_slice;
use function array_values;
use function count;
use function current_user_can;
use function get_edit_post_link;
use function get_permalink;
use function get_post_status_object;
use function get_post_type_object;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_object;
use function is_string;
use function rawurldecode;
use function register_rest_route;
use function sprintf;
use function trim;

/**
 * REST API backing the admin app: namespace `pv-redirects/v1`, `manage_options` on every
 * route. Success bodies keep the `{ success, data }` envelope; errors are standard
 * WP_Error responses (top-level `code`, `message`, `data.status`) with `pv_redirects_*`
 * codes, so WP REST clients read them natively. Write routes need no explicit rebuild —
 * the stores rebuild the computed map internally on every mutation.
 */
final class RestController {

	private const API_NAMESPACE = 'pv-redirects/v1';

	/**
	 * `rest_api_init` hook: register all routes.
	 */
	public static function registerRoutes(): void {
		register_rest_route(
			self::API_NAMESPACE,
			'/redirects',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => '\PV\Redirects\RestController::listRedirects',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => [
						'page'     => [
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						],
						'per_page' => [
							'type'    => 'integer',
							'default' => 50,
							'minimum' => 1,
							'maximum' => 500,
						],
					],
				],
				[
					'methods'             => 'PUT',
					'callback'            => '\PV\Redirects\RestController::updateCollectionRedirect',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => self::requestArg() + [
						'to'     => [ 'type' => 'string', 'required' => true ],
						'status' => [ 'type' => 'integer', 'required' => true ],
					],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => '\PV\Redirects\RestController::deleteCollectionRedirect',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => self::requestArg(),
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => '\PV\Redirects\RestController::createRedirect',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => [
						'request' => [
							'type'     => 'string',
							'required' => true,
						],
						'to'      => [
							'type'     => 'string',
							'required' => true,
						],
						// No enum: a bad status reaches the controller so the error contract
						// stays pv_redirects_invalid_status (400) across entry points.
						'status'  => [
							'type'     => 'integer',
							'required' => true,
						],
					],
				],
			]
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/redirects/(?P<request>.+)',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => '\PV\Redirects\RestController::getRedirect',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => self::requestArg(),
				],
				[
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => '\PV\Redirects\RestController::updateRedirect',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => self::requestArg() + [
						'to'     => [
							'type'     => 'string',
							'required' => true,
						],
						// No enum: see the POST /redirects status arg.
						'status' => [
							'type'     => 'integer',
							'required' => true,
						],
					],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => '\PV\Redirects\RestController::deleteRedirect',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => self::requestArg(),
				],
			]
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/redirect-entries',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => '\PV\Redirects\RestController::listRedirectEntries',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => [
						'source'   => [
							'type'    => 'string',
							'default' => 'all',
							'enum'    => [ 'all', 'standalone', 'post', 'broken' ],
						],
						'page'     => [
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						],
						'per_page' => [
							'type'    => 'integer',
							'default' => 50,
							'minimum' => 1,
							'maximum' => 500,
						],
					],
				],
			]
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/post-redirects',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => '\PV\Redirects\RestController::listPostRedirects',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => [
						'page'     => [
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						],
						'per_page' => [
							'type'    => 'integer',
							'default' => 50,
							'minimum' => 1,
							'maximum' => 500,
						],
					],
				],
			]
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/post-redirects/(?P<post_id>\d+)',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => '\PV\Redirects\RestController::getPostRedirect',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => self::postIdArg(),
				],
				[
					'methods'             => 'PUT',
					'callback'            => '\PV\Redirects\RestController::updatePostRedirect',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => self::postIdArg() + [
						'to'     => [
							'type'     => 'string',
							'required' => true,
						],
						// No enum: bad status reaches the controller so the error contract
						// stays pv_redirects_invalid_status (400) across entry points.
						'status' => [
							'type'     => 'integer',
							'required' => true,
						],
						'active' => [
							'type'     => 'boolean',
							'required' => false,
						],
					],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => '\PV\Redirects\RestController::deletePostRedirect',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => self::postIdArg(),
				],
			]
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/validation/check-all',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => '\PV\Redirects\RestController::startCheckAll',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
				],
			]
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/settings',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => '\PV\Redirects\RestController::getSettings',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => '\PV\Redirects\RestController::updateSettings',
					'permission_callback' => '\PV\Redirects\RestController::canManage',
					'args'                => [
						'settings' => [
							'type'     => 'object',
							'required' => true,
						],
					],
				],
			]
		);
	}

	/**
	 * GET /redirects — paged list.
	 */
	public static function listRedirects( WP_REST_Request $request ): WP_REST_Response {
		$rows     = OptionStore::all();
		$page     = self::positiveInt( $request->get_param( 'page' ), 1 );
		$per_page = self::positiveInt( $request->get_param( 'per_page' ), 50 );

		return new WP_REST_Response(
			[
				'success' => true,
				'data'    => [
					'redirects' => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page, true ),
					'total'     => count( $rows ),
					'page'      => $page,
					'per_page'  => $per_page,
				],
			],
			200
		);
	}

	/**
	 * POST /redirects — create (201; 400 pv_redirects_invalid_status on a bad status).
	 */
	public static function createRedirect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::upsert( self::stringParam( $request, 'request' ), $request, 201 );
	}

	/** PUT /redirects — upsert using the literal request key in the body. */
	public static function updateCollectionRedirect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::upsert( self::stringParam( $request, 'request' ), $request, 200 );
	}

	/** DELETE /redirects — delete using the literal request key in the body. */
	public static function deleteCollectionRedirect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::deleteKey( self::stringParam( $request, 'request' ) );
	}

	/**
	 * GET /redirects/{request} — 404 when the key is unknown.
	 */
	public static function getRedirect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$row = OptionStore::get( self::requestParam( $request ) );

		if ( $row === null ) {
			return self::error( 'pv_redirects_not_found', __( 'Redirect not found.', 'pv-redirects' ), 404 );
		}

		return new WP_REST_Response( [ 'success' => true, 'data' => $row ], 200 );
	}

	/**
	 * PUT /redirects/{request} — upsert by request key.
	 */
	public static function updateRedirect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::upsert( self::requestParam( $request ), $request, 200 );
	}

	/**
	 * DELETE /redirects/{request} — 404 when the key is unknown.
	 */
	public static function deleteRedirect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::deleteKey( self::requestParam( $request ) );
	}

	private static function deleteKey( string $request_key ): WP_REST_Response|WP_Error {
		if ( ! OptionStore::delete( $request_key ) ) {
			return self::error( 'pv_redirects_not_found', __( 'Redirect not found.', 'pv-redirects' ), 404 );
		}

		return new WP_REST_Response(
			[
				'success' => true,
				'data'    => [ 'request' => $request_key, 'deleted' => true ],
			],
			200
		);
	}

	/**
	 * GET /redirect-entries — unified paged list across standalone and post-attached
	 * redirects, with source filter (`all` | `standalone` | `post`) and per-source counts. While
	 * destination checks are on, entries also carry `validation` and `broken` filters by it.
	 */
	public static function listRedirectEntries( WP_REST_Request $request ): WP_REST_Response {
		$source = self::stringParam( $request, 'source' );

		if ( ! in_array( $source, [ 'all', 'standalone', 'post', 'broken' ], true ) ) {
			$source = 'all';
		}

		$page     = self::positiveInt( $request->get_param( 'page' ), 1 );
		$per_page = self::positiveInt( $request->get_param( 'per_page' ), 50 );
		$offset   = ( $page - 1 ) * $per_page;

		$standalone_rows = OptionStore::all();
		$post_rows       = PostMetaStore::allRedirectPosts();
		$counts          = [
			'all'        => count( $standalone_rows ) + count( $post_rows ),
			'standalone' => count( $standalone_rows ),
			'post'       => count( $post_rows ),
		];

		// Null while destination checks are off: the response then carries nothing about them.
		$validation = DestinationValidator::isEnabled() ? DestinationValidator::load() : null;

		if ( $validation === null && $source === 'broken' ) {
			$standalone_rows = [];
			$post_rows       = [];
		}

		if ( $validation !== null ) {
			$is_broken         = static fn ( array $row ): bool => ( $row['active'] ?? true ) && ( $validation[$row['to']]['status'] ?? '' ) === 'broken';
			$broken_standalone = array_filter( $standalone_rows, $is_broken );
			$broken_posts      = array_values( array_filter( $post_rows, $is_broken ) );
			$counts['broken']  = count( $broken_standalone ) + count( $broken_posts );

			if ( $source === 'broken' ) {
				// From here on, listed like `all`.
				$standalone_rows = $broken_standalone;
				$post_rows       = $broken_posts;
			}
		}

		$standalone_count = count( $standalone_rows );

		$entries = [];

		if ( $source === 'standalone' ) {
			foreach ( array_slice( $standalone_rows, $offset, $per_page, true ) as $request_key => $row ) {
				$entries[] = self::serializeStandaloneRedirect( $request_key, $row );
			}

			$total = $counts['standalone'];
		} elseif ( $source === 'post' ) {
			foreach ( array_slice( $post_rows, $offset, $per_page ) as $row ) {
				$entries[] = self::serializePostRedirect( $row['post'], $row );
			}

			$total = $counts['post'];
		} else {
			if ( $offset < $standalone_count ) {
				foreach ( array_slice( $standalone_rows, $offset, $per_page, true ) as $request_key => $row ) {
					$entries[] = self::serializeStandaloneRedirect( $request_key, $row );
				}

				$remaining = $per_page - count( $entries );

				if ( $remaining > 0 ) {
					foreach ( array_slice( $post_rows, 0, $remaining ) as $row ) {
						$entries[] = self::serializePostRedirect( $row['post'], $row );
					}
				}
			} else {
				foreach ( array_slice( $post_rows, $offset - $standalone_count, $per_page ) as $row ) {
					$entries[] = self::serializePostRedirect( $row['post'], $row );
				}
			}

			$total = $standalone_count + count( $post_rows );
		}

		if ( $validation !== null ) {
			foreach ( $entries as $index => $entry ) {
				// Inactive redirects are not checked: no visitor reaches them.
				$entries[$index]['validation'] = $entry['active'] ? DestinationValidator::resultFor( $entry['to'], $validation ) : null;
			}
		}

		$data = [
			'entries'  => $entries,
			'total'    => $total,
			'counts'   => $counts,
			'page'     => $page,
			'per_page' => $per_page,
		];

		if ( $validation !== null ) {
			$data['check_all'] = self::checkAllProgress();
		}

		return new WP_REST_Response( [ 'success' => true, 'data' => $data ], 200 );
	}

	/**
	 * POST /validation/check-all — check every destination again, in spaced batches (202; 409
	 * pv_redirects_checks_off while destination checks are off).
	 */
	public static function startCheckAll(): WP_REST_Response|WP_Error {
		if ( ! DestinationValidator::isEnabled() ) {
			return self::error( 'pv_redirects_checks_off', __( 'Turn on "Check destinations" in the settings first.', 'pv-redirects' ), 409 );
		}

		DestinationValidator::startCheckAll();

		return new WP_REST_Response( [ 'success' => true, 'data' => self::checkAllProgress() ], 202 );
	}

	/**
	 * @return array{is_running: bool, remaining: int}
	 */
	private static function checkAllProgress(): array {
		return [
			'is_running' => DestinationValidator::isCheckAllRunning(),
			'remaining'  => DestinationValidator::countDue(),
		];
	}

	/**
	 * GET /post-redirects — paged list of existing post-attached redirects.
	 */
	public static function listPostRedirects( WP_REST_Request $request ): WP_REST_Response {
		$post_rows = PostMetaStore::allRedirectPosts();
		$page      = self::positiveInt( $request->get_param( 'page' ), 1 );
		$per_page  = self::positiveInt( $request->get_param( 'per_page' ), 50 );
		$entries   = [];

		foreach ( array_slice( $post_rows, ( $page - 1 ) * $per_page, $per_page ) as $row ) {
			$entries[] = self::serializePostRedirect( $row['post'], $row );
		}

		return new WP_REST_Response(
			[
				'success' => true,
				'data'    => [
					'redirects' => $entries,
					'total'     => count( $post_rows ),
					'page'      => $page,
					'per_page'  => $per_page,
				],
			],
			200
		);
	}

	/**
	 * GET /post-redirects/{post_id} — 404 when the post does not exist or carries no redirect.
	 */
	public static function getPostRedirect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post = PostMetaStore::findRedirectPost( self::positiveInt( $request->get_param( 'post_id' ), 0 ) );

		if ( $post === null ) {
			return self::error( 'pv_redirects_not_found', __( 'Post redirect not found.', 'pv-redirects' ), 404 );
		}

		return new WP_REST_Response(
			[
				'success' => true,
				'data'    => self::serializePostRedirect( $post, PostMetaStore::get( $post->ID ) ),
			],
			200
		);
	}

	/**
	 * PUT /post-redirects/{post_id} — update an existing post-attached redirect only.
	 * Rejects posts that do not already carry a redirect with 404 so new redirects stay
	 * standalone.
	 */
	public static function updatePostRedirect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post = PostMetaStore::findRedirectPost( self::positiveInt( $request->get_param( 'post_id' ), 0 ) );

		if ( $post === null ) {
			return self::error( 'pv_redirects_not_found', __( 'Post redirect not found.', 'pv-redirects' ), 404 );
		}

		$to     = self::stringParam( $request, 'to' );
		$status = self::intParam( $request, 'status', 0 );

		if ( ! in_array( $status, OptionStore::STATUSES, true ) ) {
			return self::error(
				'pv_redirects_invalid_status',
				__( 'Invalid redirect status; expected one of: 301, 302, 307, 308.', 'pv-redirects' ),
				400
			);
		}

		if ( trim( $to ) === '' ) {
			return self::error(
				'pv_redirects_invalid_destination',
				__( 'Invalid redirect destination; destination is required.', 'pv-redirects' ),
				400
			);
		}

		$destination_validation = self::validateDestination( $to );
		if ( $destination_validation instanceof WP_Error ) {
			return $destination_validation;
		}

		$active_param = $request->get_param( 'active' );
		$active       = is_bool( $active_param ) ? $active_param : PostMetaStore::get( $post->ID )['active'];

		PostMetaStore::set( $post->ID, $to, $status, $active );

		return new WP_REST_Response(
			[
				'success' => true,
				'data'    => self::serializePostRedirect( $post, PostMetaStore::get( $post->ID ) ),
			],
			200
		);
	}

	/**
	 * DELETE /post-redirects/{post_id} — remove redirect meta from a post without deleting
	 * the post itself; 404 when the post does not exist or carries no redirect.
	 */
	public static function deletePostRedirect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post = PostMetaStore::findRedirectPost( self::positiveInt( $request->get_param( 'post_id' ), 0 ) );

		if ( $post === null ) {
			return self::error( 'pv_redirects_not_found', __( 'Post redirect not found.', 'pv-redirects' ), 404 );
		}

		PostMetaStore::delete( $post->ID );

		return new WP_REST_Response(
			[
				'success' => true,
				'data'    => [
					'post_id' => $post->ID,
					'deleted' => true,
				],
			],
			200
		);
	}

	/**
	 * GET /settings — current settings merged over defaults.
	 */
	public static function getSettings( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			[
				'success' => true,
				'data'    => Settings::all(),
			],
			200
		);
	}

	/**
	 * POST /settings — merge a partial settings object and rebuild the map.
	 */
	public static function updateSettings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$partial = $request->get_param( 'settings' );

		if ( ! is_array( $partial ) ) {
			return self::error( 'pv_redirects_invalid_settings', __( 'Settings must be an object.', 'pv-redirects' ), 400 );
		}

		try {
			Settings::update( $partial );
		} catch ( InvalidArgumentException ) {
			return self::error( 'pv_redirects_invalid_settings', __( 'Invalid settings value.', 'pv-redirects' ), 400 );
		}

		return new WP_REST_Response(
			[
				'success' => true,
				'data'    => Settings::all(),
			],
			200
		);
	}

	public static function canManage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Create/update one redirect row. Each validation failure maps to its own 400
	 * pv_redirects_* code: invalid_status, invalid_request (wildcard cap), or
	 * invalid_destination (control characters / length / unsupported scheme).
	 */
	private static function upsert( string $request_key, WP_REST_Request $request, int $status_code ): WP_REST_Response|WP_Error {
		$to     = self::stringParam( $request, 'to' );
		$status = self::intParam( $request, 'status', 0 );

		$error = self::upsertValidationError( $request_key, $to, $status );

		if ( $error !== null ) {
			return $error;
		}

		if ( $status_code === 201 && $request->get_param( 'reject_existing' ) === true ) {
			$case_sensitive = Settings::all()['case_sensitive'];
			$normalized = Matcher::normalizeExactKey( trim( $request_key ), $case_sensitive );
			foreach ( OptionStore::all() as $existing_key => $existing_row ) {
				if ( Matcher::normalizeExactKey( $existing_key, $case_sensitive ) === $normalized ) {
					return self::error( 'pv_redirects_conflict', __( 'A redirect already matches this request. Edit the existing redirect instead.', 'pv-redirects' ), 409 );
				}
			}
		}

		OptionStore::set( $request_key, $to, $status );

		$row = OptionStore::get( $request_key ) ?? [ 'to' => $to, 'status' => $status ];

		return new WP_REST_Response(
			[
				'success' => true,
				'data'    => [
					'request' => $request_key,
					'to'      => $row['to'],
					'status'  => $row['status'],
				],
			],
			$status_code
		);
	}

	/**
	 * Validate one create/update payload; null when it passes. The checks delegate to
	 * OptionStore (the same rules every entry point enforces), and each failure mode gets
	 * its own pv_redirects_* code so REST clients can distinguish them.
	 */
	private static function upsertValidationError( string $request_key, string $to, int $status ): ?WP_Error {
		if ( ! in_array( $status, OptionStore::STATUSES, true ) ) {
			return self::error(
				'pv_redirects_invalid_status',
				__( 'Invalid redirect status; expected one of: 301, 302, 307, 308.', 'pv-redirects' ),
				400
			);
		}

		try {
			OptionStore::assertValidRequestKey( $request_key );
		} catch ( InvalidArgumentException ) {
			return self::error(
				'pv_redirects_invalid_request',
				sprintf(
					/* translators: %d: maximum number of "*" wildcards. */
					__( 'Invalid redirect request; a wildcard pattern may contain at most %1$d "*".', 'pv-redirects' ),
					Matcher::MAX_WILDCARD_STARS
				),
				400
			);
		}

		// The store trims the destination (ADR-0015); a blank one would become an empty
		// redirect, so require it here like the post-redirect route does.
		if ( trim( $to ) === '' ) {
			return self::error(
				'pv_redirects_invalid_destination',
				__( 'Invalid redirect destination; destination is required.', 'pv-redirects' ),
				400
			);
		}

		$destination_validation = self::validateDestination( $to );

		return $destination_validation instanceof WP_Error ? $destination_validation : null;
	}

	/** Shared REST validation for manager routes and the editor's meta argument. */
	public static function validateDestination( mixed $destination ): bool|WP_Error {
		if ( ! is_string( $destination ) ) {
			return false;
		}

		try {
			OptionStore::assertValidDestination( $destination );
		} catch ( InvalidArgumentException ) {
			return self::error(
				'pv_redirects_invalid_destination',
				__( 'Invalid redirect destination; control characters, destinations longer than 2048 characters, and unsupported URL schemes are not allowed.', 'pv-redirects' ),
				400
			);
		}

		return true;
	}

	/**
	 * The URL-captured request key. WP hands callbacks the raw, still percent-encoded regex
	 * match (available through get_param() — URL params are part of the request's parameter
	 * set), so it is decoded here — with rawurldecode so literal '+' in keys survives
	 * (urldecode would turn it into a space).
	 */
	private static function requestParam( WP_REST_Request $request ): string {
		$raw = $request->get_param( 'request' );

		return is_string( $raw ) ? rawurldecode( $raw ) : '';
	}

	/**
	 * @param  array{to: string, status: int}  $row
	 *
	 * @return array{source: 'standalone', request: string, to: string, status: int, active: true}
	 */
	private static function serializeStandaloneRedirect( string $request_key, array $row ): array {
		return [
			'source'  => 'standalone',
			'request' => $request_key,
			'to'      => $row['to'],
			'status'  => $row['status'],
			'active'  => true,
		];
	}

	/**
	 * @param  array{to: string, status: int, active: bool}  $rule
	 *
	 * @return array{source: 'post', post_id: int, request: string, to: string, status: int, active: bool, post_title: string, post_type: string, post_type_label: string, post_status: string, post_status_label: string, edit_url: string|null}
	 */
	private static function serializePostRedirect( WP_Post $post, array $rule ): array {
		$permalink = get_permalink( $post->ID );
		$request   = is_string( $permalink ) && $permalink !== '' ? RedirectMap::permalinkPath( $permalink ) : '';

		$post_type_object = get_post_type_object( $post->post_type );
		$post_type_label  = $post_type_object !== null && $post_type_object->labels->singular_name !== ''
			? $post_type_object->labels->singular_name
			: $post->post_type;

		$post_status_object = get_post_status_object( $post->post_status );
		$post_status_label  = is_object( $post_status_object )
			&& isset( $post_status_object->label )
			&& is_string( $post_status_object->label )
			&& $post_status_object->label !== ''
			? $post_status_object->label
			: $post->post_status;

		$edit_url = get_edit_post_link( $post->ID, 'raw' );

		return [
			'source'            => 'post',
			'post_id'           => $post->ID,
			'request'           => $request,
			'to'                => $rule['to'],
			'status'            => $rule['status'],
			'active'            => $rule['active'],
			'post_title'        => $post->post_title,
			'post_type'         => $post->post_type,
			'post_type_label'   => $post_type_label,
			'post_status'       => $post->post_status,
			'post_status_label' => $post_status_label,
			'edit_url'          => is_string( $edit_url ) && $edit_url !== '' ? $edit_url : null,
		];
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private static function requestArg(): array {
		return [
			'request' => [
				'type'     => 'string',
				'required' => true,
			],
		];
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private static function postIdArg(): array {
		return [
			'post_id' => [
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			],
		];
	}

	private static function stringParam( WP_REST_Request $request, string $key ): string {
		$value = $request->get_param( $key );

		return is_string( $value ) ? $value : '';
	}

	private static function intParam( WP_REST_Request $request, string $key, int $default ): int {
		$value = $request->get_param( $key );

		return is_int( $value ) ? $value : $default;
	}

	private static function positiveInt( mixed $value, int $default ): int {
		return is_int( $value ) && $value >= 1 ? $value : $default;
	}

	/**
	 * One error in the standard WP_Error shape: the server renders top-level
	 * `code`, `message`, and `data` (with the HTTP `status`) natively.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
