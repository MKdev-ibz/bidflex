<?php
/**
 * Front-end assets.
 *
 * @package Bidflex
 */

namespace Bidflex\Frontend;

use Bidflex\Money;
use Bidflex\Rest\Routes;
use Bidflex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the auction CSS and JS only on pages that show an auction.
 */
final class Assets {

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ) );
	}

	/**
	 * Registers the handles.
	 */
	public static function register(): void {
		wp_register_style( 'bidfx-auction', BIDFX_URL . 'assets/css/auction.css', array(), BIDFX_VERSION );
		wp_register_script(
			'bidfx-auction',
			BIDFX_URL . 'assets/js/auction.js',
			array(),
			BIDFX_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Enqueues the assets (once) with their configuration.
	 */
	public static function enqueue(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;

		wp_enqueue_style( 'bidfx-auction' );
		wp_enqueue_script( 'bidfx-auction' );
		wp_localize_script(
			'bidfx-auction',
			'bidfxConfig',
			array(
				'restUrl'  => esc_url_raw( rest_url( Routes::NAMESPACE . '/' ) ),
				'nonce'    => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'poll'     => max( 5, (int) Settings::get( 'poll_interval' ) ),
				'currency' => Money::js_config(),
				'i18n'     => array(
					'day'          => __( 'day', 'bidflex' ),
					'days'         => __( 'days', 'bidflex' ),
					/* translators: %s: price. */
					'confirm'      => __( 'Do you want to buy it for %s? This commits you to pay.', 'bidflex' ),
					/* translators: %s: bid amount. */
					'confirmBid'   => __( 'Do you want to bid %s? If you win, you commit to pay this amount.', 'bidflex' ),
					/* translators: %s: minimum bid. */
					'tooLow'       => __( 'The minimum bid is %s.', 'bidflex' ),
					/* translators: %s: offer amount. */
					'confirmOffer' => __( 'Do you want to offer %s? If your offer is chosen, you commit to provide it for this amount.', 'bidflex' ),
					/* translators: %s: maximum offer. */
					'tooHigh'      => __( 'The maximum offer is %s.', 'bidflex' ),
					'invalid'      => __( 'Enter a valid amount.', 'bidflex' ),
					'terms'        => __( 'Please accept the auction terms.', 'bidflex' ),
					'error'        => __( 'Something went wrong. Please try again.', 'bidflex' ),
					'sending'      => __( 'Sending…', 'bidflex' ),
				),
			)
		);
	}
}
