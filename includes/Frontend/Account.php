<?php
/**
 * "Auctions" tab in the WooCommerce "My account" page.
 *
 * @package Bidflex
 */

namespace Bidflex\Frontend;

use Bidflex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a WooCommerce account endpoint that shows "My auctions".
 */
final class Account {

	/**
	 * Endpoint slug.
	 */
	public static function endpoint(): string {
		/**
		 * Filters the slug of the "Auctions" tab in My account.
		 *
		 * @param string $slug Endpoint slug.
		 */
		return sanitize_title( (string) apply_filters( 'bidfx_account_endpoint', 'auctions' ) );
	}

	/**
	 * Hooks (only with WooCommerce and the setting on).
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'maybe_flush' ), 99 );
		if ( ! class_exists( 'WooCommerce' ) || ! Settings::get( 'account_tab' ) ) {
			return;
		}
		$endpoint = self::endpoint();
		add_filter( 'woocommerce_get_query_vars', array( $this, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_items' ) );
		add_action( 'woocommerce_account_' . $endpoint . '_endpoint', array( $this, 'content' ) );
		add_filter( 'woocommerce_endpoint_' . $endpoint . '_title', array( $this, 'title' ) );
	}

	/**
	 * Registers the endpoint with WooCommerce.
	 *
	 * @param array<string,string> $vars Query vars.
	 * @return array<string,string>
	 */
	public function query_vars( $vars ) {
		$vars[ self::endpoint() ] = self::endpoint();
		return $vars;
	}

	/**
	 * Adds the tab before "Log out".
	 *
	 * @param array<string,string> $items Menu items.
	 * @return array<string,string>
	 */
	public function menu_items( $items ) {
		$logout = $items['customer-logout'] ?? null;
		unset( $items['customer-logout'] );
		$items[ self::endpoint() ] = __( 'Auctions', 'bidflex' );
		if ( null !== $logout ) {
			$items['customer-logout'] = $logout;
		}
		return $items;
	}

	/**
	 * Tab content.
	 */
	public function content(): void {
		echo MyAuctions::render( get_current_user_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Template escapes its output.
	}

	/**
	 * Tab title.
	 */
	public function title(): string {
		return __( 'Auctions', 'bidflex' );
	}

	/**
	 * Flushes the rewrite rules once when the endpoint appears or disappears
	 * (plugin version or setting changed), so the tab URL works without visiting Permalinks.
	 */
	public function maybe_flush(): void {
		$key = BIDFX_VERSION . '|' . ( class_exists( 'WooCommerce' ) && Settings::get( 'account_tab' ) ? self::endpoint() : '' );
		if ( get_option( 'bidfx_rewrite' ) !== $key ) {
			flush_rewrite_rules( false );
			update_option( 'bidfx_rewrite', $key, false );
		}
	}
}
