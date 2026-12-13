<?php
/**
 * Uninstall: deletes the data only if the admin asked for it in the settings.
 *
 * @package Bidflex
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$bidfx_settings = get_option( 'bidfx_settings', array() );

wp_clear_scheduled_hook( 'bidfx_sweep' );
wp_unschedule_hook( 'bidfx_close_auction' );
wp_unschedule_hook( 'bidfx_cron_payment_reminder' );
wp_unschedule_hook( 'bidfx_cron_payment_expire' );
wp_unschedule_hook( 'bidfx_ending_soon' );

if ( empty( $bidfx_settings['delete_data'] ) ) {
	return;
}

global $wpdb;

$bidfx_ids = get_posts(
	array(
		'post_type'      => 'bidfx_auction',
		'post_status'    => 'any',
		'fields'         => 'ids',
		'posts_per_page' => -1,
	)
);
foreach ( $bidfx_ids as $bidfx_id ) {
	wp_delete_post( (int) $bidfx_id, true );
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin table.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'bidfx_bids' ) );

remove_role( 'bidfx_bidder' );
remove_role( 'bidfx_provider' );
$bidfx_admin = get_role( 'administrator' );
if ( $bidfx_admin ) {
	foreach ( array( 'bidfx_manage', 'bidfx_bid', 'bidfx_offer' ) as $bidfx_cap ) {
		$bidfx_admin->remove_cap( $bidfx_cap );
	}
}

delete_option( 'bidfx_settings' );
delete_option( 'bidfx_db_version' );
delete_option( 'bidfx_rewrite' );
