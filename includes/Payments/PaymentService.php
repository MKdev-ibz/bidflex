<?php
/**
 * Payment flow of a won auction.
 *
 * @package Bidflex
 */

namespace Bidflex\Payments;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Lock;
use Bidflex\Money;
use Bidflex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Starts the payment when an auction is won, serves the payment link,
 * sends reminders, expires unpaid auctions and marks them as paid.
 */
final class PaymentService {

	const CRON_REMINDER = 'bidfx_cron_payment_reminder';
	const CRON_EXPIRE   = 'bidfx_cron_payment_expire';

	// Results of settle().
	const SETTLED    = 'settled';
	const DUPLICATE  = 'duplicate';
	const BUSY       = 'busy';
	const UNEXPECTED = 'unexpected';

	/**
	 * Gateway instances.
	 *
	 * @var array<string,GatewayInterface>|null
	 */
	private static ?array $gateways = null;

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		foreach ( self::gateways() as $gateway ) {
			if ( method_exists( $gateway, 'register_hooks' ) ) {
				$gateway->register_hooks();
			}
		}
		add_action( 'bidfx_auction_closed', array( self::class, 'on_closed' ), 10, 2 );
		add_action( 'bidfx_state_changed', array( self::class, 'on_state_changed' ), 10, 3 );
		add_action( self::CRON_REMINDER, array( self::class, 'remind' ) );
		add_action( self::CRON_EXPIRE, array( self::class, 'expire_id' ) );
		add_action( 'template_redirect', array( self::class, 'handle_pay_link' ) );
	}

	/**
	 * Available gateways by ID.
	 *
	 * @return array<string,GatewayInterface>
	 */
	public static function gateways(): array {
		if ( null === self::$gateways ) {
			$gateways = array();
			foreach ( array( new WooGateway(), new StripeGateway(), new ManualGateway() ) as $gateway ) {
				$gateways[ $gateway->id() ] = $gateway;
			}

			/**
			 * Filters the payment gateways.
			 *
			 * @param array<string,GatewayInterface> $gateways Gateways by ID.
			 */
			$filtered       = apply_filters( 'bidfx_payment_gateways', $gateways );
			self::$gateways = array_filter( is_array( $filtered ) ? $filtered : $gateways, static fn( $g ) => $g instanceof GatewayInterface );
		}
		return self::$gateways;
	}

	/**
	 * Gateway for new payments: the chosen one, or WooCommerce → Stripe → manual.
	 */
	public static function select(): GatewayInterface {
		$gateways = self::gateways();
		$chosen   = (string) Settings::get( 'gateway' );

		if ( isset( $gateways[ $chosen ] ) && $gateways[ $chosen ]->is_available() ) {
			return $gateways[ $chosen ];
		}
		foreach ( array( 'woocommerce', 'stripe' ) as $id ) {
			if ( isset( $gateways[ $id ] ) && $gateways[ $id ]->is_available() ) {
				return $gateways[ $id ];
			}
		}
		return $gateways['manual'] ?? new ManualGateway();
	}

	/**
	 * Gateway used by an auction.
	 *
	 * @param Auction $auction Auction.
	 */
	public static function gateway_for( Auction $auction ): GatewayInterface {
		$id       = (string) $auction->meta( 'payment_gateway' );
		$gateways = self::gateways();
		return $gateways[ $id ] ?? self::select();
	}

	/**
	 * Name of the line item: "Post title (auction #12)", with the deposit if any.
	 *
	 * @param Auction $auction Auction.
	 * @param int     $amount  Amount charged.
	 */
	public static function item_name( Auction $auction, int $amount ): string {
		$name = sprintf(
			/* translators: 1: auctioned post title, 2: auction ID. */
			__( '%1$s (auction #%2$d)', 'bidflex' ),
			get_the_title( $auction->host_id() ),
			$auction->id()
		);
		$final = $auction->amount( 'final_price' );
		if ( $final > 0 && $amount < $final ) {
			$name .= ' – ' . sprintf(
				/* translators: 1: amount charged now, 2: final price. */
				__( 'deposit of %1$s out of %2$s', 'bidflex' ),
				Money::format( $amount ),
				Money::format( $final )
			);
		}

		/**
		 * Filters the name of the payment line (order item or Stripe product).
		 *
		 * @param string  $name    Line name.
		 * @param Auction $auction Auction.
		 * @param int     $amount  Amount charged, in cents.
		 */
		return (string) apply_filters( 'bidfx_payment_item_name', $name, $auction, $amount );
	}

	/**
	 * Starts the payment when an auction is won.
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $state      New state.
	 */
	public static function on_closed( $auction_id, $state ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( $auction && StateMachine::AWAITING_PAYMENT === $state ) {
			self::start( $auction );
		}
	}

	/**
	 * Sets the amount, deadline and token, prepares the gateway and schedules the events.
	 *
	 * @param Auction $auction Auction awaiting payment.
	 */
	public static function start( Auction $auction ): void {
		$id      = $auction->id();
		$final   = $auction->amount( 'final_price' );
		$percent = (int) $auction->meta( 'deposit_percent' );
		$percent = ( $percent > 0 && $percent <= 100 ) ? $percent : 100;

		/**
		 * Filters the amount charged to the winner (Bidflex Pro uses it for deposits).
		 *
		 * @param int     $amount  Amount in cents.
		 * @param Auction $auction Auction.
		 */
		$amount  = Money::round( (int) apply_filters( 'bidfx_payment_amount', (int) round( $final * $percent / 100 ), $auction ) );
		$gateway = self::select();
		$hours   = max( 1, (int) Settings::get( 'payment_hours' ) );

		update_post_meta( $id, '_bidfx_payment_amount', $amount );
		update_post_meta( $id, '_bidfx_payment_gateway', $gateway->id() );
		update_post_meta( $id, '_bidfx_payment_due', time() + $hours * HOUR_IN_SECONDS );
		update_post_meta( $id, '_bidfx_pay_token', wp_generate_password( 32, false ) );
		delete_post_meta( $id, '_bidfx_payment_ref' );
		delete_post_meta( $id, '_bidfx_stripe_session' );

		$auction = $auction->fresh() ?? $auction;
		$gateway->prepare( $auction, $amount );
		self::schedule( $auction );

		/**
		 * Fires when the winner has to pay (send the "you won" email here).
		 *
		 * @param int $auction_id Auction ID.
		 */
		do_action( 'bidfx_payment_started', $id );
	}

	/**
	 * Schedules the reminder and the expiry.
	 *
	 * @param Auction $auction Auction.
	 */
	private static function schedule( Auction $auction ): void {
		$id  = $auction->id();
		$due = (int) $auction->meta( 'payment_due' );
		self::unschedule( $id );

		$reminder = $due - max( 0, (int) Settings::get( 'reminder_hours' ) ) * HOUR_IN_SECONDS;
		if ( (int) Settings::get( 'reminder_hours' ) > 0 && $reminder > time() ) {
			wp_schedule_single_event( $reminder, self::CRON_REMINDER, array( $id ) );
		}
		wp_schedule_single_event( $due, self::CRON_EXPIRE, array( $id ) );
	}

	/**
	 * Removes the payment events of an auction.
	 *
	 * @param int $auction_id Auction ID.
	 */
	private static function unschedule( int $auction_id ): void {
		wp_clear_scheduled_hook( self::CRON_REMINDER, array( $auction_id ) );
		wp_clear_scheduled_hook( self::CRON_EXPIRE, array( $auction_id ) );
	}

	/**
	 * Public payment link (empty for manual payment or when nothing is due).
	 *
	 * @param Auction $auction Auction.
	 */
	public static function pay_url( Auction $auction ): string {
		$token = (string) $auction->meta( 'pay_token' );
		if ( StateMachine::AWAITING_PAYMENT !== $auction->state() || '' === $token || ! self::gateway_for( $auction )->has_link() ) {
			return '';
		}
		return add_query_arg(
			array(
				'bidfx_pay' => $auction->id(),
				'key'       => $token,
			),
			home_url( '/' )
		);
	}

	/**
	 * Payment link: checks the token and the winner, then sends them to the gateway.
	 */
	public static function handle_pay_link(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Emailed link protected by a random token and by the winner's login.
		if ( ! isset( $_GET['bidfx_pay'], $_GET['key'] ) ) {
			return;
		}
		$id  = absint( $_GET['bidfx_pay'] );
		$key = sanitize_text_field( wp_unslash( $_GET['key'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$auction = Auction::get( $id );
		if ( ! $auction || '' === $key || ! hash_equals( (string) $auction->meta( 'pay_token' ), $key ) ) {
			wp_die( esc_html__( 'This payment link is not valid.', 'bidflex' ), '', array( 'response' => 404 ) );
		}

		$auction = self::maybe_expire( $auction );
		$back    = (string) get_permalink( $auction->host_id() );

		if ( StateMachine::PAID === $auction->state() ) {
			wp_safe_redirect( ( '' !== $back ? $back : home_url( '/' ) ) . '#bidfx-' . $id );
			exit;
		}
		if ( StateMachine::AWAITING_PAYMENT !== $auction->state() ) {
			wp_die( esc_html__( 'This payment link has expired. Please contact us.', 'bidflex' ), '', array( 'response' => 410 ) );
		}

		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( self::pay_url( $auction ) ) );
			exit;
		}
		if ( get_current_user_id() !== (int) $auction->meta( 'winner_user_id' ) ) {
			wp_die( esc_html__( 'This payment link belongs to another account. Log in with the account you used to bid.', 'bidflex' ), '', array( 'response' => 403 ) );
		}

		$url = self::gateway_for( $auction )->checkout_url( $auction );
		if ( is_wp_error( $url ) ) {
			wp_die( esc_html( $url->get_error_message() ), '', array( 'response' => 503 ) );
		}

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Marks an auction as paid (idempotent).
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $reference  Payment reference (order, session…).
	 * @return bool True when this call marked it.
	 */
	public static function mark_paid( int $auction_id, string $reference = '' ): bool {
		return self::SETTLED === self::settle( $auction_id, $reference );
	}

	/**
	 * Applies a payment to an auction. Each reference counts only once, even if
	 * the auction waits for another payment afterwards (deposit + rest).
	 *
	 * @param int           $auction_id Auction ID.
	 * @param string        $reference  Payment reference (order, session…).
	 * @param callable|null $matches    Receives the Auction as it is now, under the lock. Return false if the payment is not the expected one.
	 * @return string SETTLED, DUPLICATE, BUSY (try again) or UNEXPECTED.
	 */
	public static function settle( int $auction_id, string $reference, ?callable $matches = null ): string {
		if ( ! Lock::acquire( $auction_id ) ) {
			return self::BUSY;
		}
		try {
			// Another request may have changed it while this one waited for the lock.
			clean_post_cache( $auction_id );
			$auction = Auction::get( $auction_id );
			if ( ! $auction ) {
				return self::UNEXPECTED;
			}

			// "manual:<user>" is not unique: the same person can mark the deposit and the rest.
			$unique = '' !== $reference && ! str_starts_with( $reference, 'manual:' );
			$used   = array_filter( (array) $auction->meta( 'paid_refs' ) );
			if ( $unique && ( in_array( $reference, $used, true ) || (string) $auction->meta( 'paid_ref' ) === $reference ) ) {
				return self::DUPLICATE;
			}

			$state = $auction->state();
			if ( ! in_array( $state, array( StateMachine::AWAITING_PAYMENT, StateMachine::PAYMENT_EXPIRED ), true ) || ( $matches && ! $matches( $auction ) ) ) {
				return self::UNEXPECTED;
			}
			if ( ! StateMachine::transition( $auction_id, $state, StateMachine::PAID ) ) {
				return self::BUSY;
			}
			Refunds::note_payment( $auction, $reference );
			update_post_meta( $auction_id, '_bidfx_paid_at', time() );
			if ( '' !== $reference ) {
				update_post_meta( $auction_id, '_bidfx_paid_ref', $reference );
			}
			if ( $unique ) {
				$used[] = $reference;
				update_post_meta( $auction_id, '_bidfx_paid_refs', array_values( $used ) );
			}
			self::unschedule( $auction_id );
		} finally {
			Lock::release( $auction_id );
		}

		/**
		 * Fires when an auction is paid.
		 *
		 * @param int    $auction_id Auction ID.
		 * @param string $reference  Payment reference.
		 */
		do_action( 'bidfx_payment_completed', $auction_id, $reference );
		return self::SETTLED;
	}

	/**
	 * Notes down money received that does not match what the auction was waiting
	 * for (paid twice, another amount…), so the administration can refund it.
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $reference  Payment reference.
	 * @param int    $amount     Amount in cents.
	 * @param string $currency   Currency code.
	 * @return string SETTLED when noted now, DUPLICATE if it already was, or BUSY (try again).
	 */
	public static function note_unexpected( int $auction_id, string $reference, int $amount, string $currency ): string {
		if ( ! Lock::acquire( $auction_id ) ) {
			return self::BUSY;
		}
		try {
			clean_post_cache( $auction_id );
			$list = array_filter( (array) get_post_meta( $auction_id, '_bidfx_unexpected_payments', true ), 'is_array' );
			if ( in_array( $reference, array_column( $list, 'ref' ), true ) ) {
				return self::DUPLICATE;
			}
			$payment = array(
				'ref'      => $reference,
				'amount'   => $amount,
				'currency' => strtoupper( $currency ),
				'time'     => time(),
			);
			$list[]  = $payment;
			update_post_meta( $auction_id, '_bidfx_unexpected_payments', array_values( $list ) );
		} finally {
			Lock::release( $auction_id );
		}

		/**
		 * Fires when a payment is received that the auction was not waiting for.
		 *
		 * @param int                 $auction_id Auction ID.
		 * @param array<string,mixed> $payment    ref, amount (cents), currency and time.
		 */
		do_action( 'bidfx_unexpected_payment', $auction_id, $payment );
		return self::SETTLED;
	}

	/**
	 * Amount of an unexpected payment, in its own currency.
	 *
	 * @param array<string,mixed> $payment Payment noted by note_unexpected().
	 */
	public static function unexpected_amount( array $payment ): string {
		$currency = (string) ( $payment['currency'] ?? '' );
		$amount   = (int) ( $payment['amount'] ?? 0 );
		return strtoupper( (string) Settings::get( 'currency_code' ) ) === $currency
			? Money::format( $amount )
			: number_format_i18n( $amount / 100, Money::decimals( $currency ) ) . ' ' . $currency;
	}

	/**
	 * Cron: payment reminder.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public static function remind( $auction_id ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( $auction && StateMachine::AWAITING_PAYMENT === $auction->state() ) {
			/**
			 * Fires when the payment deadline is near (send the reminder here).
			 *
			 * @param int $auction_id Auction ID.
			 */
			do_action( 'bidfx_payment_reminder_due', $auction->id() );
		}
	}

	/**
	 * Cron: payment deadline.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public static function expire_id( $auction_id ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( $auction ) {
			self::maybe_expire( $auction );
		}
	}

	/**
	 * Expires the payment if the deadline has passed.
	 *
	 * @param Auction $auction Auction.
	 * @return Auction The auction as it is now.
	 */
	public static function maybe_expire( Auction $auction ): Auction {
		$due = (int) $auction->meta( 'payment_due' );
		if ( StateMachine::AWAITING_PAYMENT !== $auction->state() || ! $due || time() < $due ) {
			return $auction;
		}

		self::expire( $auction, 'deadline' );
		return $auction->fresh() ?? $auction;
	}

	/**
	 * Ends the wait for the payment now (the pending order or session is cancelled).
	 *
	 * @param Auction $auction Auction awaiting payment.
	 * @param string  $reason  'deadline' (not paid in time) or 'winner_deleted' (the winner's account was deleted).
	 * @return bool Whether it changed.
	 */
	public static function expire( Auction $auction, string $reason ): bool {
		$id      = $auction->id();
		$expired = false;
		if ( Lock::acquire( $id ) ) {
			try {
				$expired = StateMachine::transition( $id, StateMachine::AWAITING_PAYMENT, StateMachine::PAYMENT_EXPIRED );
			} finally {
				Lock::release( $id );
			}
		}
		if ( $expired ) {
			update_post_meta( $id, '_bidfx_expired_reason', sanitize_key( $reason ) );
			/**
			 * Fires when the payment is no longer expected from the winner.
			 *
			 * @param int    $auction_id Auction ID.
			 * @param string $reason     'deadline' or 'winner_deleted'.
			 */
			do_action( 'bidfx_payment_expired', $id, $reason );
		}
		return $expired;
	}

	/**
	 * Gives the winner a new deadline after it expired.
	 *
	 * @param Auction $auction Auction with an expired payment.
	 */
	public static function reopen( Auction $auction ): bool {
		if ( ! StateMachine::transition( $auction->id(), StateMachine::PAYMENT_EXPIRED, StateMachine::AWAITING_PAYMENT ) ) {
			return false;
		}
		self::start( $auction->fresh() ?? $auction );
		return true;
	}

	/**
	 * Cleans up the gateway when a payment is no longer expected.
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $from       Previous state.
	 * @param string $to         New state.
	 */
	public static function on_state_changed( $auction_id, $from, $to ): void {
		$stop = array( StateMachine::PAYMENT_EXPIRED, StateMachine::CANCELLED, StateMachine::UNSOLD );
		if ( StateMachine::AWAITING_PAYMENT === $from && in_array( $to, $stop, true ) ) {
			self::unschedule( (int) $auction_id );
			$auction = Auction::get( (int) $auction_id );
			if ( $auction ) {
				self::gateway_for( $auction )->on_expire( $auction );
			}
		}
	}
}
