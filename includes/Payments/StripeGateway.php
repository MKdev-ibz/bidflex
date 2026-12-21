<?php
/**
 * Stripe Checkout payment (without WooCommerce).
 *
 * @package Bidflex
 */

namespace Bidflex\Payments;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Lock;
use Bidflex\Money;
use Bidflex\Rest\Routes;
use Bidflex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the Stripe API directly (no SDK). A Checkout Session is created when the
 * winner clicks the payment link (sessions expire after 24 h). The payment is
 * confirmed by the webhook and, as a fallback, when the winner comes back.
 */
final class StripeGateway implements GatewayInterface {

	const API       = 'https://api.stripe.com/v1/';
	const TOLERANCE = 300;

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_action( 'template_redirect', array( $this, 'handle_return' ) );
		add_filter( 'allowed_redirect_hosts', array( $this, 'allow_checkout_host' ) );
		// Before add-ons start another payment (which forgets the session).
		add_action( 'bidfx_payment_completed', array( $this, 'close_if_paid_elsewhere' ), 5, 2 );
	}

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'stripe';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Stripe', 'bidflex' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available(): bool {
		return '' !== $this->secret();
	}

	/**
	 * {@inheritDoc}
	 */
	public function has_link(): bool {
		return true;
	}

	/**
	 * Whether test mode is on.
	 */
	public static function is_test(): bool {
		return 'live' !== Settings::get( 'stripe_mode' );
	}

	/**
	 * Secret key of the current mode.
	 */
	private function secret(): string {
		return trim( (string) Settings::get( self::is_test() ? 'stripe_secret_test' : 'stripe_secret_live' ) );
	}

	/**
	 * Webhook signing secret of the current mode.
	 */
	private function webhook_secret(): string {
		return trim( (string) Settings::get( self::is_test() ? 'stripe_webhook_test' : 'stripe_webhook_live' ) );
	}

	/**
	 * Webhook URL to paste in the Stripe dashboard.
	 */
	public static function webhook_url(): string {
		return rest_url( Routes::NAMESPACE . '/stripe/webhook' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function prepare( Auction $auction, int $amount ): void {}

	/**
	 * {@inheritDoc}
	 */
	public function checkout_url( Auction $auction ) {
		// One payment page at a time: two clicks (or two tabs) must not end in two charges.
		if ( ! Lock::acquire( $auction->id() ) ) {
			return new \WP_Error( 'bidfx_busy', __( 'The auction is busy. Please try again.', 'bidflex' ) );
		}
		try {
			$auction = $auction->fresh() ?? $auction;
			$result  = StateMachine::AWAITING_PAYMENT === $auction->state() ? $this->current_session( $auction ) : $this->back_url( $auction );
			if ( null === $result ) {
				$result = $this->new_session( $auction );
			}
		} finally {
			Lock::release( $auction->id() );
		}

		if ( is_array( $result ) ) {
			// Already paid, but the notification has not arrived.
			$this->confirm_session( $result );
			return $this->back_url( $auction );
		}
		return $result;
	}

	/**
	 * Page to go back to after paying.
	 *
	 * @param Auction $auction Auction.
	 */
	private function back_url( Auction $auction ): string {
		$back = (string) get_permalink( $auction->host_id() );
		return '' !== $back ? $back : home_url( '/' );
	}

	/**
	 * Looks at the payment page opened before, if any.
	 *
	 * @param Auction $auction Auction awaiting payment.
	 * @return string|array<string,mixed>|\WP_Error|null Its URL if it can still be used, the session if it is already paid, an error, or null when a new one is needed.
	 */
	private function current_session( Auction $auction ) {
		$id = (string) $auction->meta( 'stripe_session' );
		if ( '' === $id ) {
			return null;
		}

		$session = $this->api( 'GET', 'checkout/sessions/' . rawurlencode( $id ) . '?expand[]=payment_intent' );
		if ( is_wp_error( $session ) ) {
			$data = $session->get_error_data();
			// Not found: the keys or the mode changed. Any other error: unknown, so do not risk a second charge.
			return 404 === ( is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0 ) ? null : $session;
		}

		$status = (string) ( $session['status'] ?? '' );
		if ( 'complete' === $status ) {
			if ( 'paid' === ( $session['payment_status'] ?? '' ) ) {
				return $session;
			}
			$intent = is_array( $session['payment_intent'] ?? null ) ? $session['payment_intent'] : array();
			return 'processing' === ( $intent['status'] ?? '' )
				? new \WP_Error( 'bidfx_stripe_processing', __( 'Your payment is being processed. You will receive an email when it is confirmed.', 'bidflex' ) )
				: null;
		}
		if ( 'open' === $status ) {
			if ( ! empty( $session['url'] ) && $this->is_expected( $session, $auction ) ) {
				return (string) $session['url'];
			}
			$closed = $this->api( 'POST', 'checkout/sessions/' . rawurlencode( $id ) . '/expire' );
			return is_wp_error( $closed ) ? $closed : null;
		}
		return null;
	}

	/**
	 * Whether a session is for the amount and currency the auction is waiting for.
	 *
	 * @param array<string,mixed> $session Checkout Session object.
	 * @param Auction             $auction Auction.
	 */
	private function is_expected( array $session, Auction $auction ): bool {
		return (int) ( $session['amount_total'] ?? -1 ) === Money::to_stripe( (int) $auction->meta( 'payment_amount' ), (string) Settings::get( 'currency_code' ) )
			&& strtolower( (string) ( $session['currency'] ?? '' ) ) === strtolower( (string) Settings::get( 'currency_code' ) );
	}

	/**
	 * Creates a payment page.
	 *
	 * @param Auction $auction Auction awaiting payment.
	 * @return string|\WP_Error
	 */
	private function new_session( Auction $auction ) {
		$user    = get_userdata( (int) $auction->meta( 'winner_user_id' ) );
		$amount  = (int) $auction->meta( 'payment_amount' );
		$back    = $this->back_url( $auction );
		$success = add_query_arg( 'bidfx_stripe_return', $auction->id(), $back ) . '&session_id={CHECKOUT_SESSION_ID}';

		$body = array(
			'mode'                                          => 'payment',
			'client_reference_id'                           => (string) $auction->id(),
			'metadata[bidfx_auction_id]'                    => (string) $auction->id(),
			'metadata[bidfx_site]'                          => home_url( '/' ),
			'payment_intent_data[metadata][bidfx_auction_id]' => (string) $auction->id(),
			'line_items[0][quantity]'                       => 1,
			'line_items[0][price_data][currency]'           => strtolower( (string) Settings::get( 'currency_code' ) ),
			'line_items[0][price_data][unit_amount]'        => Money::to_stripe( $amount, (string) Settings::get( 'currency_code' ) ),
			'line_items[0][price_data][product_data][name]' => PaymentService::item_name( $auction, $amount ),
			'success_url'                                   => $success,
			'cancel_url'                                    => $back,
		);
		if ( $user ) {
			$body['customer_email'] = $user->user_email;
		}

		/**
		 * Filters the parameters of the Stripe Checkout Session.
		 *
		 * @param array<string,mixed> $body    Form parameters.
		 * @param Auction             $auction Auction.
		 */
		$body = (array) apply_filters( 'bidfx_stripe_session_params', $body, $auction );

		$session = $this->api( 'POST', 'checkout/sessions', $body );
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		if ( empty( $session['url'] ) || empty( $session['id'] ) ) {
			return new \WP_Error( 'bidfx_stripe', __( 'Stripe did not return a payment page.', 'bidflex' ) );
		}

		update_post_meta( $auction->id(), '_bidfx_stripe_session', sanitize_text_field( $session['id'] ) );
		return (string) $session['url'];
	}

	/**
	 * {@inheritDoc}
	 */
	public function on_expire( Auction $auction ): void {
		$session = (string) $auction->meta( 'stripe_session' );
		if ( '' !== $session ) {
			// Close the open payment page, if any (errors are irrelevant: it may be already expired).
			$this->api( 'POST', 'checkout/sessions/' . rawurlencode( $session ) . '/expire' );
		}
	}

	/**
	 * Closes the open payment page when the payment came by another way (marked by hand).
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $reference  Payment reference.
	 */
	public function close_if_paid_elsewhere( $auction_id, $reference = '' ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( $auction && ! str_starts_with( (string) $reference, 'stripe:' ) ) {
			$this->on_expire( $auction );
		}
	}

	/**
	 * Calls the Stripe API.
	 *
	 * @param string              $method HTTP method.
	 * @param string              $path   Path after /v1/.
	 * @param array<string,mixed> $body   Form parameters.
	 * @param string              $once   Idempotency key: Stripe does a repeated request only once.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function api( string $method, string $path, array $body = array(), string $once = '' ) {
		$secret = $this->secret();
		if ( '' === $secret ) {
			return new \WP_Error( 'bidfx_stripe_keys', __( 'Stripe is not configured.', 'bidflex' ) );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array( 'Authorization' => 'Bearer ' . $secret ),
		);
		if ( array() !== $body ) {
			$args['body'] = $body;
		}
		if ( '' !== $once ) {
			$args['headers']['Idempotency-Key'] = $once;
		}

		$response = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();

		if ( $code >= 400 ) {
			$message = $data['error']['message'] ?? __( 'Stripe returned an error.', 'bidflex' );
			return new \WP_Error( 'bidfx_stripe', (string) $message, array( 'status' => $code ) );
		}
		return $data;
	}

	/**
	 * Webhook route.
	 */
	public function register_route(): void {
		register_rest_route(
			Routes::NAMESPACE,
			'/stripe/webhook',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'webhook' ),
				// Public on purpose: Stripe calls it. Authenticity is checked with the signature.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Receives Stripe events.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function webhook( \WP_REST_Request $request ) {
		$payload = $request->get_body();
		$secret  = $this->webhook_secret();

		if ( '' === $secret || ! self::verify_signature( $payload, (string) $request->get_header( 'stripe_signature' ), $secret ) ) {
			return new \WP_Error( 'bidfx_signature', 'Invalid signature.', array( 'status' => 400 ) );
		}

		$event = json_decode( $payload, true );
		$type  = is_array( $event ) ? (string) ( $event['type'] ?? '' ) : '';

		if ( in_array( $type, array( 'checkout.session.completed', 'checkout.session.async_payment_succeeded' ), true ) ) {
			$result = $this->confirm_session( (array) ( $event['data']['object'] ?? array() ) );
			if ( PaymentService::BUSY === $result ) {
				// Not saved: with an error, Stripe sends the notification again later.
				return new \WP_Error( 'bidfx_busy', 'Busy, try again.', array( 'status' => 503 ) );
			}
		}

		if ( 'charge.refunded' === $type && PaymentService::BUSY === $this->note_refund( (array) ( $event['data']['object'] ?? array() ) ) ) {
			return new \WP_Error( 'bidfx_busy', 'Busy, try again.', array( 'status' => 503 ) );
		}

		return rest_ensure_response( array( 'received' => true ) );
	}

	/**
	 * Payment intent of a session (where Stripe keeps the charge).
	 *
	 * @param string $reference Payment reference ("stripe:cs_…").
	 * @return string|\WP_Error
	 */
	private function intent_of( string $reference ) {
		$session = $this->api( 'GET', 'checkout/sessions/' . rawurlencode( substr( $reference, strlen( 'stripe:' ) ) ) );
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		$intent = $session['payment_intent'] ?? '';
		$intent = (string) ( is_array( $intent ) ? ( $intent['id'] ?? '' ) : $intent );
		return '' !== $intent ? $intent : new \WP_Error( 'bidfx_stripe', __( 'Stripe did not find this payment.', 'bidflex' ), array( 'status' => 404 ) );
	}

	/**
	 * Refunds in Stripe what is left of a payment.
	 *
	 * @param Auction $auction   Auction.
	 * @param string  $reference Payment reference ("stripe:cs_…").
	 * @param int     $amount    Amount to refund, in cents.
	 * @param int     $before    Amount refunded before, in cents.
	 * @param string  $currency  Currency of the payment.
	 * @return true|\WP_Error
	 */
	public function refund( Auction $auction, string $reference, int $amount, int $before, string $currency ) {
		$intent = $this->intent_of( $reference );
		if ( is_wp_error( $intent ) ) {
			return $intent;
		}
		$refund = $this->api(
			'POST',
			'refunds',
			array(
				'payment_intent'             => $intent,
				'amount'                     => Money::to_stripe( $amount, $currency ),
				'metadata[bidfx_auction_id]' => (string) $auction->id(),
			),
			'bidfx-refund-' . md5( home_url( '/' ) . '|' . $reference . '|' . $before . '|' . $amount )
		);
		if ( is_wp_error( $refund ) ) {
			return $refund;
		}
		if ( in_array( $refund['status'] ?? '', array( 'failed', 'canceled' ), true ) ) {
			return new \WP_Error( 'bidfx_stripe', __( 'Stripe could not refund this payment. Check it in the Stripe dashboard.', 'bidflex' ) );
		}
		if ( PaymentService::BUSY === Refunds::set_refunded( $auction->id(), $reference, $before + $amount ) ) {
			return new \WP_Error( 'bidfx_busy', __( 'Stripe has made the refund, but it could not be noted here because the auction was busy. Click the button again: the money will not be refunded twice.', 'bidflex' ) );
		}
		return true;
	}

	/**
	 * Webhook: a refund made here or in the Stripe dashboard.
	 *
	 * @param array<string,mixed> $charge Charge object. Its metadata is a copy of the payment intent's.
	 * @return string Result of Refunds::set_refunded(), or '' when it is not one of our payments.
	 */
	private function note_refund( array $charge ): string {
		$auction = Auction::get( (int) ( $charge['metadata']['bidfx_auction_id'] ?? 0 ) );
		$intent  = $charge['payment_intent'] ?? '';
		$intent  = (string) ( is_array( $intent ) ? ( $intent['id'] ?? '' ) : $intent );
		if ( ! $auction || '' === $intent ) {
			return '';
		}

		$references = array_merge(
			array_column( Refunds::payments( $auction ), 'id' ),
			array_column( array_filter( (array) $auction->meta( 'unexpected_payments' ), 'is_array' ), 'ref' )
		);
		foreach ( $references as $reference ) {
			if ( ! str_starts_with( $reference, 'stripe:' ) ) {
				continue;
			}
			$found = $this->intent_of( $reference );
			if ( is_wp_error( $found ) ) {
				$data = $found->get_error_data();
				if ( 404 === ( is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0 ) ) {
					continue; // From other keys or mode.
				}
				return PaymentService::BUSY; // Stripe will send the notification again.
			}
			if ( $found === $intent ) {
				return Refunds::set_refunded( $auction->id(), $reference, Money::from_stripe( (int) ( $charge['amount_refunded'] ?? 0 ), (string) ( $charge['currency'] ?? '' ) ) );
			}
		}
		return '';
	}

	/**
	 * Verifies the Stripe-Signature header (HMAC-SHA256 of "timestamp.payload").
	 *
	 * @param string $payload   Raw body.
	 * @param string $header    Stripe-Signature header.
	 * @param string $secret    Webhook signing secret (whsec_…).
	 * @param int    $tolerance Max age in seconds.
	 */
	public static function verify_signature( string $payload, string $header, string $secret, int $tolerance = self::TOLERANCE ): bool {
		$timestamp  = 0;
		$signatures = array();
		foreach ( explode( ',', $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $pair ) ) {
				continue;
			}
			if ( 't' === $pair[0] ) {
				$timestamp = (int) $pair[1];
			} elseif ( 'v1' === $pair[0] ) {
				$signatures[] = $pair[1];
			}
		}

		if ( ! $timestamp || array() === $signatures || abs( time() - $timestamp ) > $tolerance ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );
		foreach ( $signatures as $signature ) {
			if ( hash_equals( $expected, $signature ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Marks the auction as paid if the session is paid and is the one the auction
	 * is waiting for. Any other paid session of this site is noted as unexpected.
	 *
	 * @param array<string,mixed> $session Checkout Session object.
	 * @return string Result of PaymentService::settle(), or '' when there is nothing to do.
	 */
	public function confirm_session( array $session ): string {
		$auction_id = (int) ( $session['metadata']['bidfx_auction_id'] ?? ( $session['client_reference_id'] ?? 0 ) );
		$auction    = Auction::get( $auction_id );
		$session_id = sanitize_text_field( (string) ( $session['id'] ?? '' ) );
		if ( ! $auction || '' === $session_id || 'paid' !== ( $session['payment_status'] ?? '' ) ) {
			return '';
		}

		$reference = 'stripe:' . $session_id;
		$result    = PaymentService::settle(
			$auction_id,
			$reference,
			fn( Auction $now ) => (string) $now->meta( 'stripe_session' ) === $session_id && $this->is_expected( $session, $now )
		);

		if ( PaymentService::UNEXPECTED === $result ) {
			// The same Stripe account can be used by other plugins or other sites: their payments are not ours.
			$site = $session['metadata']['bidfx_site'] ?? null;
			if ( ! isset( $session['metadata']['bidfx_auction_id'] ) || ( null !== $site && home_url( '/' ) !== $site ) ) {
				return '';
			}
			$currency = sanitize_text_field( (string) ( $session['currency'] ?? '' ) );
			$noted    = PaymentService::note_unexpected( $auction_id, $reference, Money::from_stripe( (int) ( $session['amount_total'] ?? 0 ), $currency ), $currency );
			return PaymentService::BUSY === $noted ? $noted : $result;
		}
		return $result;
	}

	/**
	 * When the winner comes back from Stripe, checks the session (fallback if the
	 * webhook is not configured) and redirects to a clean URL.
	 */
	public function handle_return(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Coming back from Stripe; the session is verified against the Stripe API.
		if ( ! isset( $_GET['bidfx_stripe_return'], $_GET['session_id'] ) ) {
			return;
		}
		$auction_id = absint( $_GET['bidfx_stripe_return'] );
		$session_id = preg_replace( '/[^A-Za-z0-9_]/', '', sanitize_text_field( wp_unslash( $_GET['session_id'] ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$auction = Auction::get( $auction_id );
		if ( $auction && '' !== $session_id && $session_id === (string) $auction->meta( 'stripe_session' ) ) {
			$session = $this->api( 'GET', 'checkout/sessions/' . rawurlencode( $session_id ) );
			if ( is_array( $session ) ) {
				$this->confirm_session( $session );
			}
		}

		$back = $auction ? (string) get_permalink( $auction->host_id() ) : '';
		wp_safe_redirect( ( '' !== $back ? $back : home_url( '/' ) ) . ( $auction ? '#bidfx-' . $auction_id : '' ) );
		exit;
	}

	/**
	 * Lets wp_safe_redirect() send the winner to Stripe Checkout.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public function allow_checkout_host( $hosts ) {
		$hosts[] = 'checkout.stripe.com';
		return $hosts;
	}
}
