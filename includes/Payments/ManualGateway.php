<?php
/**
 * Manual payment.
 *
 * @package Bidflex
 */

namespace Bidflex\Payments;

use Bidflex\Auction\Auction;

defined( 'ABSPATH' ) || exit;

/**
 * No online payment: the site owner contacts the winner and marks the auction as paid.
 */
final class ManualGateway implements GatewayInterface {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'manual';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Manual (no online payment)', 'bidflex' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function has_link(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function prepare( Auction $auction, int $amount ): void {}

	/**
	 * {@inheritDoc}
	 */
	public function checkout_url( Auction $auction ) {
		return new \WP_Error( 'bidfx_manual', __( 'This auction is paid directly to the seller, who will contact you.', 'bidflex' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function on_expire( Auction $auction ): void {}
}
