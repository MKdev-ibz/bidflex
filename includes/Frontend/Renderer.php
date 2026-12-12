<?php
/**
 * Renders auctions with overridable templates.
 *
 * @package Bidflex
 */

namespace Bidflex\Frontend;

use Bidflex\Auction\Auction;
use Bidflex\Scheduler;
use Bidflex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Single entry point used by shortcodes, blocks and (in Pro) Elementor widgets.
 *
 * Templates live in /templates and can be overridden in the theme at
 * your-theme/bidflex/<name>.php.
 */
final class Renderer {

	/**
	 * Card of one auction.
	 *
	 * @param Auction $auction Auction.
	 */
	public static function auction( Auction $auction ): string {
		$auction = Scheduler::refresh( $auction );
		if ( ! AuctionView::is_visible( $auction ) ) {
			return '';
		}

		Assets::enqueue();

		$user_id = get_current_user_id();
		$data    = AuctionView::data( $auction, $user_id );

		return self::template(
			'auction-card',
			array(
				'auction'   => $auction,
				'data'      => $data,
				'terms_url' => (string) Settings::get( 'terms_url' ),
				'login_url' => wp_login_url( (string) get_permalink() ),
				'can_join'  => (bool) get_option( 'users_can_register' ),
			)
		);
	}

	/**
	 * Auctions of a host post.
	 *
	 * @param int    $host_id Host post ID.
	 * @param string $show    current (scheduled and active) or all.
	 */
	public static function host_auctions( int $host_id, string $show = 'current' ): string {
		$cards = array();
		foreach ( Auction::for_host( $host_id ) as $auction ) {
			$auction = Scheduler::refresh( $auction );
			$phase   = AuctionView::phase( $auction );
			if ( '' === $phase || ( 'current' === $show && 'ended' === $phase ) ) {
				continue;
			}
			$html = self::auction( $auction );
			if ( '' !== $html ) {
				$cards[] = $html;
			}
		}

		return self::template(
			'auction-list',
			array(
				'cards' => array_reverse( $cards ),
			)
		);
	}

	/**
	 * Renders a template (theme override first).
	 *
	 * @param string              $name Template name without .php.
	 * @param array<string,mixed> $args Variables, available as $args.
	 */
	public static function template( string $name, array $args ): string {
		$file = locate_template( 'bidflex/' . $name . '.php' );
		if ( '' === $file ) {
			$file = BIDFX_DIR . 'templates/' . $name . '.php';
		}

		/**
		 * Filters the template file.
		 *
		 * @param string              $file Absolute path.
		 * @param string              $name Template name.
		 * @param array<string,mixed> $args Variables.
		 */
		$file = (string) apply_filters( 'bidfx_template', $file, $name, $args );

		ob_start();
		load_template( $file, false, $args );
		return (string) ob_get_clean();
	}
}
