<?php
/**
 * Uninstall handler for LinkClear.
 *
 * Removes custom database tables, options, transients, and scheduled hooks
 * when the user has opted into clean uninstall in Settings.
 *
 * @package LinkClear
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! get_option( 'linkclear_cleanup_on_uninstall' ) ) {
	return;
}

global $wpdb;

$linkclear_occurrences_table = $wpdb->prefix . 'linkclear_occurrences';
$linkclear_urls_table        = $wpdb->prefix . 'linkclear_urls';

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $linkclear_occurrences_table ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $linkclear_urls_table ) );

$linkclear_options = array(
	'linkclear_db_version',
	'linkclear_batch_size',
	'linkclear_timeout',
	'linkclear_check_images',
	'linkclear_post_types',
	'linkclear_cleanup_on_uninstall',
	'linkclear_extract_cursor',
	'linkclear_scan_status',
);

foreach ( $linkclear_options as $linkclear_option ) {
	delete_option( $linkclear_option );
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	$wpdb->prepare(
		'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
		$wpdb->options,
		$wpdb->esc_like( '_transient_linkclear_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_linkclear_' ) . '%'
	)
);

wp_clear_scheduled_hook( 'linkclear_cron_tick' );
