/**
 * REST client for the `pv-redirects/v1` namespace.
 *
 * Error responses are standard WP_Error JSON — top-level `code`, `message`, `data` — so
 * api-fetch rejects with the parsed error and `error.message` is the human message.
 * Success bodies are `{ success, data }` and the `data` payload is unwrapped here.
 */

import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

const NAMESPACE = '/pv-redirects/v1';
const PER_PAGE = 20;

/**
 * Perform one REST request and unwrap the `{ success, data }` envelope.
 *
 * @param {string}           path    Path below the namespace, e.g. `/redirects`.
 * @param {Object|undefined} options Extra api-fetch options (method, data).
 * @return {Promise<Object>} The response's `data` payload.
 */
async function request( path, options = {} ) {
	const body = await apiFetch( {
		...options,
		path: NAMESPACE + path,
	} );

	if ( ! body || body.success !== true ) {
		throw new Error(
			body?.message ?? __( 'Request failed.', 'pv-redirects' )
		);
	}

	return body.data;
}

/**
 * List redirects across standalone and/or post-attached sources (one page).
 *
 * @param {string} source Source filter: `all`, `standalone`, `post`, or `broken`.
 * @param {number} page   1-based page number.
 * @return {Promise<Object>} Paged data: `entries`, `total`, `counts`, `page`, and `per_page`.
 */
export function listRedirectEntries( source, page ) {
	return request(
		`/redirect-entries?source=${ encodeURIComponent(
			source
		) }&page=${ page }&per_page=${ PER_PAGE }`
	);
}

/**
 * Create one redirect.
 *
 * @param {string}  requestPath    Request path (site path starting with `/`).
 * @param {string}  to             Destination.
 * @param {number}  status         HTTP status (301/302/307/308).
 * @param {boolean} rejectExisting Reject matching existing keys.
 */
export function createRedirect(
	requestPath,
	to,
	status,
	rejectExisting = false
) {
	return request( '/redirects', {
		method: 'POST',
		data: {
			request: requestPath,
			to,
			status,
			reject_existing: rejectExisting,
		},
	} );
}

/**
 * Update one redirect by its literal request key.
 *
 * @param {string} requestPath Request path.
 * @param {string} to          Destination.
 * @param {number} status      HTTP status.
 */
export function updateRedirect( requestPath, to, status ) {
	return request( '/redirects', {
		method: 'PUT',
		data: { request: requestPath, to, status },
	} );
}

/**
 * Delete one redirect by request key.
 *
 * @param {string} requestPath Request path.
 */
export function deleteRedirect( requestPath ) {
	return request( '/redirects', {
		method: 'DELETE',
		data: { request: requestPath },
	} );
}

/**
 * Update an existing redirect attached to a WordPress post or page.
 *
 * @param {number}  postId WordPress post ID.
 * @param {string}  to     Destination.
 * @param {number}  status HTTP status (301/302/307/308).
 * @param {boolean} active Whether the post redirect is active.
 */
export function updatePostRedirect( postId, to, status, active ) {
	return request( `/post-redirects/${ postId }`, {
		method: 'PUT',
		data: { to, status, active },
	} );
}

/**
 * Remove redirect metadata from a WordPress post or page without deleting the content.
 *
 * @param {number} postId WordPress post ID.
 */
export function deletePostRedirect( postId ) {
	return request( `/post-redirects/${ postId }`, {
		method: 'DELETE',
	} );
}

/**
 * Check every destination again, in spaced background batches.
 *
 * @return {Promise<Object>} Progress: `is_running` and `remaining`.
 */
export function startCheckAll() {
	return request( '/validation/check-all', { method: 'POST' } );
}

/**
 * @return {Promise<Object>} The settings object.
 */
export function getSettings() {
	return request( '/settings' );
}

/**
 * Save settings (the server merges the partial object and rebuilds the map).
 *
 * @param {Object} settings Settings object.
 * @return {Promise<Object>} The saved settings object.
 */
export function saveSettings( settings ) {
	return request( '/settings', { method: 'POST', data: { settings } } );
}
