<?php
/**
 * Shortcodes.
 *
 * @package Bidflex
 */

namespace Bidflex\Frontend;

use Bidflex\Auction\Auction;

defined( 'ABSPATH' ) || exit;

/**
 * [bidflex_auctions post_id="" show="current|all"], [bidflex_auction id=""] and [bidflex_my_auctions].
 */
final class Shortcodes {

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register' ) );
	}

	/**
	 * Registers the shortcodes.
	 */
	public function register(): void {
		add_shortcode( 'bidflex_auctions', array( $this, 'auctions' ) );
		add_shortcode( 'bidflex_auction', array( $this, 'auction' ) );
		add_shortcode( 'bidflex_my_auctions', array( $this, 'my_auctions' ) );
	}

	/**
	 * Auctions of a post (the current one by default).
	 *
	 * @param array<string,string>|string $atts Attributes.
	 */
	public function auctions( $atts ): string {
		$atts = shortcode_atts(
			array(
				'post_id' => 0,
				'show'    => 'current',
			),
			$atts,
			'bidflex_auctions'
		);

		$host_id = absint( $atts['post_id'] ) ? absint( $atts['post_id'] ) : (int) get_the_ID();
		if ( ! $host_id ) {
			return '';
		}
		return Renderer::host_auctions( $host_id, 'all' === $atts['show'] ? 'all' : 'current' );
	}

	/**
	 * One auction by ID.
	 *
	 * @param array<string,string>|string $atts Attributes.
	 */
	public function auction( $atts ): string {
		$atts    = shortcode_atts( array( 'id' => 0 ), $atts, 'bidflex_auction' );
		$auction = Auction::get( absint( $atts['id'] ) );
		return $auction ? Renderer::auction( $auction ) : '';
	}

	/**
	 * Auctions of the current user.
	 */
	public function my_auctions(): string {
		return MyAuctions::render( get_current_user_id() );
	}
}
