<?php
/**
 * WooCommerce payment.
 *
 * @package Bidflex
 */

namespace Bidflex\Payments;

use Bidflex\Auction\Auction;

defined( 'ABSPATH' ) || exit;

/**
 * Creates a pending order with the winning price and sends the winner to its
 * "pay for order" page. Works with any WooCommerce payment method, and the
 * price cannot be tampered with. Compatible with HPOS (only CRUD methods).
 */
final class WooGateway implements GatewayInterface {

	const ORDER_META = '_bidfx_auction_id';

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_order_status_changed', array( $this, 'status_changed' ), 10, 4 );
		add_action( 'woocommerce_order_refunded', array( $this, 'refunded' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'woocommerce';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'WooCommerce', 'bidflex' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available(): bool {
		return function_exists( 'wc_create_order' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function has_link(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function prepare( Auction $auction, int $amount ): void {
		// A previous pending order (e.g. before reopening the payment) is cancelled.
		$this->cancel_order( $auction, __( 'Replaced by a new auction payment order.', 'bidflex' ) );

		$user_id = (int) $auction->meta( 'winner_user_id' );
		$order   = wc_create_order(
			array(
				'customer_id' => $user_id,
				'created_via' => 'bidflex',
			)
		);
		if ( is_wp_error( $order ) ) {
			return;
		}

		$host    = get_post( $auction->host_id() );
		$product = $host ? wc_get_product( $host->ID ) : false;

		$customer = new \WC_Customer( $user_id );
		$billing  = array_filter( (array) $customer->get_billing() );
		$user     = get_userdata( $user_id );
		if ( $user ) {
			$billing += array(
				'email'      => $user->user_email,
				'first_name' => $user->first_name,
				'last_name'  => $user->last_name,
			);
		}
		$order->set_address( $billing, 'billing' );

		// The auction price is what the winner pays: taxes are taken out of it, never added.
		$gross     = $amount / 100;
		$tax_class = $this->tax_class( $auction, $product );
		$taxes     = $this->included_taxes( $auction, $order, $product, $tax_class, $gross );
		$net       = $gross - array_sum( array_map( 'wc_round_tax_total', $taxes ) );

		$item = new \WC_Order_Item_Product();
		if ( $product ) {
			$item->set_product( $product );
		}
		$item->set_name( PaymentService::item_name( $auction, $amount ) );
		$item->set_quantity( 1 );
		$item->set_tax_class( $tax_class );
		$item->set_subtotal( wc_format_decimal( $net ) );
		$item->set_total( wc_format_decimal( $net ) );
		$item->set_taxes(
			array(
				'total'    => $taxes,
				'subtotal' => $taxes,
			)
		);
		$order->add_item( $item );

		$order->update_meta_data( self::ORDER_META, $auction->id() );
		$order->update_taxes();
		$order->calculate_totals( false );
		$order->set_status(
			'pending',
			sprintf(
				/* translators: %d: auction ID. */
				__( 'Order created by Bidflex for auction #%d.', 'bidflex' ),
				$auction->id()
			)
		);
		$order->save();

		update_post_meta( $auction->id(), '_bidfx_payment_ref', $order->get_id() );
	}

	/**
	 * {@inheritDoc}
	 */
	public function checkout_url( Auction $auction ) {
		$order = $this->order( $auction );
		if ( ! $order || ! $order->needs_payment() ) {
			return new \WP_Error( 'bidfx_no_order', __( 'The payment order is not available. Please contact us.', 'bidflex' ) );
		}
		return $order->get_checkout_payment_url();
	}

	/**
	 * {@inheritDoc}
	 */
	public function on_expire( Auction $auction ): void {
		$this->cancel_order( $auction, __( 'Auction payment deadline expired or auction cancelled.', 'bidflex' ) );
	}

	/**
	 * Marks the auction as paid when its current order is paid.
	 *
	 * @param int       $order_id Order ID.
	 * @param string    $from     Old status.
	 * @param string    $to       New status.
	 * @param \WC_Order $order    Order.
	 */
	public function status_changed( $order_id, $from, $to, $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$auction_id = (int) $order->get_meta( self::ORDER_META );
		if ( ! $auction_id || (int) get_post_meta( $auction_id, '_bidfx_payment_ref', true ) !== (int) $order_id ) {
			return;
		}
		if ( in_array( $to, wc_get_is_paid_statuses(), true ) ) {
			PaymentService::mark_paid( $auction_id, 'woocommerce:' . $order_id );
		}
	}

	/**
	 * Notes on the auction what WooCommerce has refunded of its order.
	 *
	 * @param int $order_id Order ID.
	 */
	public function refunded( $order_id ): void {
		$order      = wc_get_order( $order_id );
		$auction_id = $order instanceof \WC_Order ? (int) $order->get_meta( self::ORDER_META ) : 0;
		if ( $auction_id ) {
			Refunds::set_refunded( $auction_id, 'woocommerce:' . $order_id, (int) round( (float) $order->get_total_refunded() * 100 ) );
		}
	}

	/**
	 * Tax class of the line: the product's, or the standard rate for other post types.
	 *
	 * @param Auction           $auction Auction.
	 * @param \WC_Product|false $product Auctioned product, if the host is one.
	 */
	private function tax_class( Auction $auction, $product ): string {
		$class = $product ? $product->get_tax_class() : '';

		/**
		 * Filters the tax class used for the auction order line.
		 *
		 * @param string  $class   Tax class ('' = standard).
		 * @param Auction $auction Auction.
		 */
		return (string) apply_filters( 'bidfx_tax_class', $class, $auction );
	}

	/**
	 * Taxes included in the auction price, by rate ID (empty when taxes do not apply).
	 *
	 * @param Auction           $auction   Auction.
	 * @param \WC_Order         $order     Order (with the billing address set).
	 * @param \WC_Product|false $product   Auctioned product, if any.
	 * @param string            $tax_class Tax class.
	 * @param float             $gross     Auction price, taxes included.
	 * @return array<int,float>
	 */
	private function included_taxes( Auction $auction, \WC_Order $order, $product, string $tax_class, float $gross ): array {
		/**
		 * Filters whether the auction price includes taxes (default: yes, it is the total paid).
		 * Return false to charge the auction price as a net amount without taxes.
		 *
		 * @param bool    $includes Whether taxes are included and must be broken down.
		 * @param Auction $auction  Auction.
		 */
		if ( ! wc_tax_enabled() || ! apply_filters( 'bidfx_price_includes_tax', true, $auction ) ) {
			return array();
		}
		if ( $product && 'taxable' !== $product->get_tax_status() ) {
			return array();
		}

		$based_on = get_option( 'woocommerce_tax_based_on' );
		if ( 'base' === $based_on || '' === $order->get_billing_country() ) {
			$location = array(
				'country'  => WC()->countries->get_base_country(),
				'state'    => WC()->countries->get_base_state(),
				'postcode' => WC()->countries->get_base_postcode(),
				'city'     => WC()->countries->get_base_city(),
			);
		} else {
			$location = array(
				'country'  => $order->get_billing_country(),
				'state'    => $order->get_billing_state(),
				'postcode' => $order->get_billing_postcode(),
				'city'     => $order->get_billing_city(),
			);
		}

		$rates = \WC_Tax::find_rates( $location + array( 'tax_class' => $tax_class ) );
		return $rates ? \WC_Tax::calc_tax( $gross, $rates, true ) : array();
	}

	/**
	 * Current order of an auction.
	 *
	 * @param Auction $auction Auction.
	 * @return \WC_Order|null
	 */
	public function order( Auction $auction ): ?\WC_Order {
		$ref   = (int) $auction->meta( 'payment_ref' );
		$order = $ref && function_exists( 'wc_get_order' ) ? wc_get_order( $ref ) : false;
		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * Cancels the current order if it is still unpaid.
	 *
	 * @param Auction $auction Auction.
	 * @param string  $note    Order note.
	 */
	private function cancel_order( Auction $auction, string $note ): void {
		$order = $this->order( $auction );
		// On-hold orders (e.g. bank transfer already chosen) are left for the admin to decide.
		if ( $order && $order->has_status( array( 'pending', 'failed' ) ) ) {
			$order->update_status( 'cancelled', $note );
		}
	}
}
