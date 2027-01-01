<?php
/**
 * PV Redirects uninstaller.
 *
 * Namespace: PV\Redirects. The plugin classes are autoloaded by the plugin
 * bootstrap; this file is loaded directly by WordPress during uninstall,
 * so it stays procedural on purpose.
 *
 * Removes everything the plugin wrote:
 *
 * - Options: pv_redirects, pv_redirects_map, pv_redirects_settings,
 *   pv_redirects_validation, pv_redirects_validation_lock,
 *   pv_redirects_check_all_started.
 * - Cron events: pv_redirects_validate_destinations,
 *   pv_redirects_check_all_destinations.
 * - Post meta: _pv_redirect_to, _pv_redirect_status, _pv_redirect_active
 *   across all posts, via one $wpdb query on the postmeta table.
 *
 * Multisite: the options and postmeta tables are site-scoped, so every
 * site in the network is switched to and cleaned in turn.
 *
 * @package pv-redirects
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

/**
 * Delete the current site's PV Redirects data: options plus per-post
 * redirect meta. Both tables are site-scoped, so only the switched-to
 * site is touched.
 */
function pv_redirects_delete_site_data(): void {
    global $wpdb;

    // Options: quick redirects, the computed map, settings, and destination check results.
    delete_option( 'pv_redirects' );
    delete_option( 'pv_redirects_map' );
    delete_option( 'pv_redirects_settings' );
    delete_option( 'pv_redirects_validation' );
    delete_option( 'pv_redirects_validation_lock' );
    delete_option( 'pv_redirects_check_all_started' );

    wp_clear_scheduled_hook( 'pv_redirects_validate_destinations' );
    wp_clear_scheduled_hook( 'pv_redirects_check_all_destinations' );

    // Per-post redirect meta, across all posts and post types, in one query.
    $meta_keys    = array( '_pv_redirect_to', '_pv_redirect_status', '_pv_redirect_active' );
    $placeholders = implode( ', ', array_fill( 0, count( $meta_keys ), '%s' ) );

    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( {$placeholders} )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $meta_keys
        )
    );
}

if ( is_multisite() ) {
    foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $pv_redirects_site_id ) {
        switch_to_blog( (int) $pv_redirects_site_id );
        pv_redirects_delete_site_data();
        restore_current_blog();
    }
} else {
    pv_redirects_delete_site_data();
}
