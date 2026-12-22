<?php
/**
 * Activation, deactivation and schema upgrades.
 *
 * @package Bidflex
 */

namespace Bidflex;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the bids table, roles and default settings.
 */
final class Install {

	/**
	 * Activation hook.
	 */
	public static function activate(): void {
		self::install();
	}

	/**
	 * Deactivation hook: removes scheduled events (data is kept).
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( Scheduler::SWEEP_HOOK );
		wp_unschedule_hook( Scheduler::CLOSE_HOOK );
		wp_unschedule_hook( Scheduler::OPEN_HOOK );
		wp_unschedule_hook( Payments\PaymentService::CRON_REMINDER );
		wp_unschedule_hook( Payments\PaymentService::CRON_EXPIRE );
		wp_unschedule_hook( Scheduler::ENDING_HOOK );
	}

	/**
	 * Runs the installer when the stored schema version is outdated.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( 'bidfx_db_version' ) !== BIDFX_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates or updates the table, roles, capabilities and options.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = Bids\BidRepository::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  auction_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  amount bigint(20) NOT NULL,
  max_amount bigint(20) DEFAULT NULL,
  kind varchar(20) NOT NULL DEFAULT 'manual',
  status varchar(20) NOT NULL DEFAULT 'active',
  note text,
  created_at datetime(6) NOT NULL,
  PRIMARY KEY  (id),
  KEY auction_amount (auction_id,amount),
  KEY auction_created (auction_id,created_at),
  KEY user_id (user_id)
) {$charset};"
		);

		self::add_roles();

		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::defaults() );
		}

		update_option( 'bidfx_db_version', BIDFX_DB_VERSION );
	}

	/**
	 * Adds the Bidder and Provider roles and the admin capabilities.
	 */
	private static function add_roles(): void {
		if ( ! get_role( 'bidfx_bidder' ) ) {
			add_role(
				'bidfx_bidder',
				__( 'Bidder', 'bidflex' ),
				array(
					'read'      => true,
					'bidfx_bid' => true,
				)
			);
		}

		if ( ! get_role( 'bidfx_provider' ) ) {
			add_role(
				'bidfx_provider',
				__( 'Provider', 'bidflex' ),
				array(
					'read'        => true,
					'bidfx_bid'   => true,
					'bidfx_offer' => true,
				)
			);
		}

		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( array( 'bidfx_manage', 'bidfx_bid', 'bidfx_offer' ) as $cap ) {
				$admin->add_cap( $cap );
			}
		}
	}
}
