<?php
/**
 * Contract of a payment gateway.
 *
 * @package Bidflex
 */

namespace Bidflex\Payments;

use Bidflex\Auction\Auction;

defined( 'ABSPATH' ) || exit;

/**
 * How the winner pays: WooCommerce, Stripe or manually.
 */
interface GatewayInterface {

	/**
	 * Slug stored in _bidfx_payment_gateway.
	 */
	public function id(): string;

	/**
	 * Human name.
	 */
	public function label(): string;

	/**
	 * Whether it can be used on this site.
	 */
	public function is_available(): bool;

	/**
	 * Whether the winner gets a payment link.
	 */
	public function has_link(): bool;

	/**
	 * Called when the payment starts (e.g. creates the WooCommerce order).
	 *
	 * @param Auction $auction Auction awaiting payment.
	 * @param int     $amount  Amount to charge (cents).
	 */
	public function prepare( Auction $auction, int $amount ): void;

	/**
	 * Where to send the winner to pay.
	 *
	 * @param Auction $auction Auction awaiting payment.
	 * @return string|\WP_Error
	 */
	public function checkout_url( Auction $auction );

	/**
	 * Called when the payment is no longer wanted (deadline expired or auction cancelled).
	 *
	 * @param Auction $auction Auction.
	 */
	public function on_expire( Auction $auction ): void;
}
