<?php
/**
 * Uninstall: deletes the data only if the admin asked for it in the settings.
 * On a multisite network, each site is cleaned according to its own settings.
 *
 * @package Bidflex
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$bidfx_clean = static function () {
	global $wpdb;

	$settings = get_option( 'bidfx_settings', array() );

	wp_clear_scheduled_hook( 'bidfx_sweep' );
	wp_unschedule_hook( 'bidfx_close_auction' );
	wp_unschedule_hook( 'bidfx_open_auction' );
	wp_unschedule_hook( 'bidfx_cron_payment_reminder' );
	wp_unschedule_hook( 'bidfx_cron_payment_expire' );
	wp_unschedule_hook( 'bidfx_ending_soon' );

	if ( empty( $settings['delete_data'] ) ) {
		return;
	}

	$ids = get_posts(
		array(
			'post_type'      => 'bidfx_auction',
			'post_status'    => 'any',
			'fields'         => 'ids',
			'posts_per_page' => -1,
		)
	);
	foreach ( $ids as $id ) {
		wp_delete_post( (int) $id, true );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin table.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'bidfx_bids' ) );

	// Watch lists of this site.
	delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'bidfx_watch', '', true );

	remove_role( 'bidfx_bidder' );
	remove_role( 'bidfx_provider' );
	$admin = get_role( 'administrator' );
	if ( $admin ) {
		foreach ( array( 'bidfx_manage', 'bidfx_bid', 'bidfx_offer' ) as $cap ) {
			$admin->remove_cap( $cap );
		}
	}

	delete_option( 'bidfx_settings' );
	delete_option( 'bidfx_db_version' );
	delete_option( 'bidfx_rewrite' );
};

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $bidfx_site ) {
		switch_to_blog( $bidfx_site );
		$bidfx_clean();
		restore_current_blog();
	}
} else {
	$bidfx_clean();
}
