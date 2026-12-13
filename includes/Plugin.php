<?php
/**
 * Plugin bootstrap.
 *
 * @package Bidflex
 */

namespace Bidflex;

defined( 'ABSPATH' ) || exit;

/**
 * Wires every component of the plugin.
 */
final class Plugin {

	/**
	 * Single instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Returns (and boots, the first time) the plugin instance.
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Registers the hooks of every component.
	 */
	private function boot(): void {
		Install::maybe_upgrade();

		// Translations from translate.wordpress.org take priority; the bundled ones are the fallback.
		add_action( 'init', array( $this, 'load_textdomain' ), 0 );

		( new Auction\PostType() )->register_hooks();
		( new Scheduler() )->register_hooks();
		( new Rest\Routes() )->register_hooks();
		( new Frontend\Assets() )->register_hooks();
		( new Frontend\Shortcodes() )->register_hooks();
		( new Frontend\Blocks() )->register_hooks();
		( new Payments\PaymentService() )->register_hooks();
		( new Emails\Notifications() )->register_hooks();
		( new Frontend\Account() )->register_hooks();
		( new Privacy() )->register_hooks();

		if ( is_admin() ) {
			( new Admin\SettingsPage() )->register_hooks();
			( new Admin\AuctionEditor() )->register_hooks();
			( new Admin\HostMetabox() )->register_hooks();
			( new Admin\AuctionList() )->register_hooks();
			( new Admin\PaymentActions() )->register_hooks();
			( new Admin\OfferChoice() )->register_hooks();
		}

		/**
		 * Fires once Bidflex is loaded. Add-ons (Bidflex Pro) hook here.
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'bidfx_loaded', $this );
	}

	/**
	 * Loads the bundled translations.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'bidflex', false, dirname( plugin_basename( BIDFX_FILE ) ) . '/languages' );
	}
}
