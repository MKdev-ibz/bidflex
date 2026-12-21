<?php
/**
 * Payment info and actions in the auction status box.
 *
 * @package Bidflex
 */

namespace Bidflex\Admin;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Dates;
use Bidflex\Lock;
use Bidflex\Money;
use Bidflex\Payments\PaymentService;
use Bidflex\Payments\Refunds;
use Bidflex\Payments\StripeGateway;
use Bidflex\Payments\WooGateway;
use Bidflex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Mark as paid, resend the payment email, give a new deadline, close as unsold, relaunch.
 */
final class PaymentActions {

	const ACTION = 'bidfx_payment_action';

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'bidfx_auction_status_box', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Actions available in each state.
	 *
	 * @param Auction $auction Auction.
	 * @return array<string,string> Action => label.
	 */
	private function actions( Auction $auction ): array {
		$labels = array(
			'mark_paid' => __( 'Mark as paid', 'bidflex' ),
			'resend'    => __( 'Resend payment email', 'bidflex' ),
			'reopen'    => __( 'Give a new deadline', 'bidflex' ),
			'unsold'    => __( 'Close without sale', 'bidflex' ),
			'relaunch'  => __( 'Relaunch auction', 'bidflex' ),
		);
		$by_state = array(
			StateMachine::AWAITING_PAYMENT => array( 'mark_paid', 'resend' ),
			StateMachine::PAYMENT_EXPIRED  => array( 'mark_paid', 'reopen', 'unsold', 'relaunch' ),
			StateMachine::UNSOLD           => array( 'relaunch' ),
			StateMachine::CANCELLED        => array( 'relaunch' ),
			StateMachine::REFUNDED         => array( 'relaunch' ),
		);
		$actions = $by_state[ $auction->state() ] ?? array();
		// Without the winner's account there is nobody to give a new deadline to.
		if ( ! get_userdata( (int) $auction->meta( 'winner_user_id' ) ) ) {
			$actions = array_diff( $actions, array( 'resend', 'reopen' ) );
		}
		return array_intersect_key( $labels, array_flip( $actions ) );
	}

	/**
	 * Payment details and buttons.
	 *
	 * @param Auction $auction Auction.
	 */
	public function render( Auction $auction ): void {
		$gateway_id = (string) $auction->meta( 'payment_gateway' );

		if ( '' !== $gateway_id ) {
			$gateway = PaymentService::gateway_for( $auction );
			echo '<h4>' . esc_html__( 'Payment', 'bidflex' ) . '</h4><ul class="bidfx-status-list">';
			printf( '<li>%1$s <strong>%2$s</strong></li>', esc_html__( 'Method:', 'bidflex' ), esc_html( $gateway->label() ) );
			printf( '<li>%1$s <strong>%2$s</strong></li>', esc_html__( 'Amount:', 'bidflex' ), esc_html( Money::format( (int) $auction->meta( 'payment_amount' ) ) ) );
			if ( $auction->meta( 'paid_at' ) ) {
				printf( '<li>%1$s <strong>%2$s</strong></li>', esc_html__( 'Paid on:', 'bidflex' ), esc_html( Dates::format( (int) $auction->meta( 'paid_at' ) ) ) );
			} else {
				printf( '<li>%1$s <strong>%2$s</strong></li>', esc_html__( 'Deadline:', 'bidflex' ), esc_html( Dates::format( (int) $auction->meta( 'payment_due' ) ) ) );
			}
			if ( $gateway instanceof WooGateway ) {
				$order = $gateway->order( $auction );
				if ( $order ) {
					printf(
						'<li><a href="%1$s">%2$s</a> (%3$s)</li>',
						esc_url( $order->get_edit_order_url() ),
						/* translators: %s: order number. */
						esc_html( sprintf( __( 'Order #%s', 'bidflex' ), $order->get_order_number() ) ),
						esc_html( wc_get_order_status_name( $order->get_status() ) )
					);
				}
			}
			echo '</ul>';
			$this->render_payments( $auction );
		}

		$unexpected = array_filter( (array) $auction->meta( 'unexpected_payments' ), 'is_array' );
		if ( $unexpected ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Payments received that did not match. Check them in your payment provider and refund them if needed:', 'bidflex' ) . '</p><ul class="bidfx-status-list">';
			foreach ( $unexpected as $payment ) {
				printf( '<li><strong>%1$s</strong> · %2$s<br><code style="word-break:break-all">%3$s</code>', esc_html( PaymentService::unexpected_amount( $payment ) ), esc_html( Dates::format( (int) ( $payment['time'] ?? 0 ) ) ), esc_html( (string) ( $payment['ref'] ?? '' ) ) );
				$this->render_refund( $auction, (string) ( $payment['ref'] ?? '' ), $payment, (string) ( $payment['currency'] ?? '' ) );
				echo '</li>';
			}
			echo '</ul></div>';
		}

		if ( StateMachine::PAYMENT_EXPIRED === $auction->state() && 'winner_deleted' === $auction->meta( 'expired_reason' ) ) {
			echo '<p class="description">' . esc_html__( 'The winner deleted their account before paying.', 'bidflex' ) . '</p>';
		}

		foreach ( $this->actions( $auction ) as $action => $label ) {
			$url = wp_nonce_url(
				admin_url( 'admin-post.php?action=' . self::ACTION . '&do=' . $action . '&auction=' . $auction->id() ),
				self::ACTION . '_' . $action . '_' . $auction->id()
			);
			printf( '<p><a class="button" href="%1$s">%2$s</a></p>', esc_url( $url ), esc_html( $label ) );
		}
	}

	/**
	 * Payments received, with their refunds.
	 *
	 * @param Auction $auction Auction.
	 */
	private function render_payments( Auction $auction ): void {
		$payments = Refunds::payments( $auction );
		if ( ! $payments ) {
			return;
		}
		echo '<h4>' . esc_html__( 'Payments received', 'bidflex' ) . '</h4><ul class="bidfx-status-list">';
		foreach ( $payments as $payment ) {
			printf( '<li><strong>%1$s</strong> · %2$s', esc_html( Money::format( (int) $payment['amount'] ) ), esc_html( Dates::format( (int) $payment['time'] ) ) );
			$this->render_refund( $auction, (string) $payment['id'], $payment, '' );
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * What was refunded of a payment and how to refund the rest.
	 *
	 * @param Auction             $auction    Auction.
	 * @param string              $payment_id Payment ID.
	 * @param array<string,mixed> $payment    amount and refunded, in cents.
	 * @param string              $currency   Currency code ('' = the one of the auctions).
	 */
	private function render_refund( Auction $auction, string $payment_id, array $payment, string $currency ): void {
		$show     = static fn( int $amount ) => '' === $currency ? Money::format( $amount ) : PaymentService::unexpected_amount( compact( 'amount', 'currency' ) );
		$refunded = (int) ( $payment['refunded'] ?? 0 );
		$left     = (int) ( $payment['amount'] ?? 0 ) - $refunded;
		if ( $refunded > 0 ) {
			/* translators: %s: amount. */
			echo '<br>' . esc_html( sprintf( __( 'Refunded: %s', 'bidflex' ), $show( $refunded ) ) );
		}
		if ( $left <= 0 ) {
			return;
		}

		if ( str_starts_with( $payment_id, 'woocommerce:' ) ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) substr( $payment_id, strlen( 'woocommerce:' ) ) ) : false;
			if ( $order instanceof \WC_Order ) {
				printf( '<br><a href="%1$s">%2$s</a>', esc_url( $order->get_edit_order_url() ), esc_html__( 'Refund it from the order', 'bidflex' ) );
			}
			return;
		}

		if ( str_starts_with( $payment_id, 'stripe:' ) ) {
			/* translators: %s: amount. */
			$label = sprintf( __( 'Refund %s with Stripe', 'bidflex' ), $show( $left ) );
			/* translators: %s: amount. */
			$confirm = sprintf( __( 'Refund %s to the card or account used to pay? This cannot be undone.', 'bidflex' ), $show( $left ) );
		} else {
			$label = __( 'Mark as refunded', 'bidflex' );
			/* translators: %s: amount. */
			$confirm = sprintf( __( 'This only notes that you have already returned %s yourself. Continue?', 'bidflex' ), $show( $left ) );
		}
		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=' . self::ACTION . '&do=refund&auction=' . $auction->id() . '&payment=' . rawurlencode( $payment_id ) ),
			self::ACTION . '_refund_' . $auction->id()
		);
		printf(
			'<br><a class="button button-small" href="%1$s" data-confirm="%2$s" onclick="return confirm( this.dataset.confirm );">%3$s</a>',
			esc_url( $url ),
			esc_attr( $confirm ),
			esc_html( $label )
		);
	}

	/**
	 * Refunds what is left of a payment.
	 *
	 * @param Auction $auction    Auction.
	 * @param string  $payment_id Payment ID.
	 * @return string Notice key.
	 */
	private function refund( Auction $auction, string $payment_id ): string {
		$currency = (string) Settings::get( 'currency_code' );
		$payment  = null;
		foreach ( array_filter( (array) $auction->meta( 'unexpected_payments' ), 'is_array' ) as $row ) {
			if ( ( $row['ref'] ?? '' ) === $payment_id ) {
				$payment  = $row;
				$currency = (string) ( $row['currency'] ?? $currency );
			}
		}
		foreach ( Refunds::payments( $auction ) as $row ) {
			if ( $row['id'] === $payment_id ) {
				$payment = $row;
			}
		}

		$before = (int) ( $payment['refunded'] ?? 0 );
		$left   = (int) ( $payment['amount'] ?? 0 ) - $before;
		if ( $left <= 0 || str_starts_with( $payment_id, 'woocommerce:' ) ) {
			return 'invalid';
		}
		if ( ! str_starts_with( $payment_id, 'stripe:' ) ) {
			return PaymentService::SETTLED === Refunds::set_refunded( $auction->id(), $payment_id, $before + $left ) ? 'refunded' : 'invalid';
		}

		$result = ( new StripeGateway() )->refund( $auction, $payment_id, $left, $before, $currency );
		if ( is_wp_error( $result ) ) {
			set_transient( 'bidfx_refund_error_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS );
			return 'refund_error';
		}
		return 'refunded';
	}

	/**
	 * Runs an action.
	 */
	public function handle(): void {
		$id     = isset( $_GET['auction'] ) ? absint( $_GET['auction'] ) : 0;
		$action = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		check_admin_referer( self::ACTION . '_' . $action . '_' . $id );

		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bidflex' ), 403 );
		}

		$auction = Auction::get( $id );
		if ( $auction && 'refund' === $action ) {
			$payment = isset( $_GET['payment'] ) ? sanitize_text_field( wp_unslash( $_GET['payment'] ) ) : '';
			$this->back( $id, $this->refund( $auction, $payment ) );
		}
		if ( ! $auction || ! array_key_exists( $action, $this->actions( $auction ) ) ) {
			$this->back( $id, 'invalid' );
		}

		$result = 'done';
		switch ( $action ) {
			case 'mark_paid':
				PaymentService::mark_paid( $id, 'manual:' . get_current_user_id() );
				break;
			case 'resend':
				// Sent on request even if the "You won" email is turned off in the settings.
				$force = static fn( $enabled, $email ) => 'won' === $email ? true : $enabled;
				add_filter( 'bidfx_email_enabled', $force, 10, 2 );
				/** This action is documented in includes/Payments/PaymentService.php */
				do_action( 'bidfx_payment_started', $id );
				remove_filter( 'bidfx_email_enabled', $force, 10 );
				break;
			case 'reopen':
				$result = PaymentService::reopen( $auction ) ? 'done' : 'invalid';
				break;
			case 'unsold':
				if ( Lock::acquire( $id ) ) {
					try {
						$result = StateMachine::transition( $id, StateMachine::PAYMENT_EXPIRED, StateMachine::UNSOLD ) ? 'done' : 'invalid';
					} finally {
						Lock::release( $id );
					}
				}
				break;
			case 'relaunch':
				$new = $this->relaunch( $auction );
				if ( $new ) {
					wp_safe_redirect( add_query_arg( 'bidfx_notice', 'relaunched', (string) get_edit_post_link( $new, 'url' ) ) );
					exit;
				}
				$result = 'invalid';
				break;
		}

		$this->back( $id, $result );
	}

	/**
	 * Creates a draft copy of an auction (same post, type and prices, no dates).
	 *
	 * @param Auction $auction Auction to copy.
	 * @return int New auction ID (0 on failure).
	 */
	private function relaunch( Auction $auction ): int {
		$new = wp_insert_post(
			array(
				'post_type'   => Auction::POST_TYPE,
				'post_status' => 'draft',
				'post_parent' => $auction->host_id(),
				'post_title'  => $auction->post()->post_title,
			),
			true
		);
		if ( is_wp_error( $new ) ) {
			return 0;
		}
		foreach ( array( 'type', 'interval', 'start_price', 'min_step', 'reserve_price', 'floor_price', 'deposit_percent' ) as $key ) {
			$value = $auction->meta( $key );
			if ( '' !== (string) $value ) {
				update_post_meta( $new, '_bidfx_' . $key, $value );
			}
		}
		update_post_meta( $new, StateMachine::META_KEY, StateMachine::DRAFT );

		/**
		 * Fires after an auction is relaunched as a new draft.
		 *
		 * @param int $new_id      New auction ID.
		 * @param int $original_id Original auction ID.
		 */
		do_action( 'bidfx_auction_relaunched', $new, $auction->id() );
		return $new;
	}

	/**
	 * Redirects back to the auction with a notice.
	 *
	 * @param int    $id     Auction ID.
	 * @param string $result Notice key.
	 */
	private function back( int $id, string $result ): void {
		wp_safe_redirect( add_query_arg( 'bidfx_notice', $result, (string) get_edit_post_link( $id, 'url' ) ) );
		exit;
	}

	/**
	 * Result notice.
	 */
	public function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$key      = isset( $_GET['bidfx_notice'] ) ? sanitize_key( wp_unslash( $_GET['bidfx_notice'] ) ) : '';
		$messages = array(
			'done'       => array( 'success', __( 'Done.', 'bidflex' ) ),
			'refunded'   => array( 'success', __( 'The refund has been noted.', 'bidflex' ) ),
			'relaunched' => array( 'success', __( 'A new draft auction was created with the same post and prices. Set the dates and publish it.', 'bidflex' ) ),
			'invalid'    => array( 'error', __( 'That action is not possible in the current state of the auction.', 'bidflex' ) ),
		);
		if ( 'refund_error' === $key ) {
			$messages[ $key ] = array(
				'error',
				/* translators: %s: error message from Stripe. */
				trim( sprintf( __( 'The refund could not be completed. %s', 'bidflex' ), (string) get_transient( 'bidfx_refund_error_' . get_current_user_id() ) ) ),
			);
		}
		if ( isset( $messages[ $key ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $messages[ $key ][0] ), esc_html( $messages[ $key ][1] ) );
		}
	}
}
