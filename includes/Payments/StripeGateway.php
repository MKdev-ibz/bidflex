<?php
/**
 * Stripe Checkout payment (without WooCommerce).
 *
 * @package Bidflex
 */

namespace Bidflex\Payments;

use Bidflex\Auction\Auction;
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
		$user    = get_userdata( (int) $auction->meta( 'winner_user_id' ) );
		$amount  = (int) $auction->meta( 'payment_amount' );
		$back    = (string) get_permalink( $auction->host_id() );
		$back    = '' !== $back ? $back : home_url( '/' );
		$success = add_query_arg( 'bidfx_stripe_return', $auction->id(), $back ) . '&session_id={CHECKOUT_SESSION_ID}';

		$body = array(
			'mode'                                          => 'payment',
			'client_reference_id'                           => (string) $auction->id(),
			'metadata[bidfx_auction_id]'                    => (string) $auction->id(),
			'payment_intent_data[metadata][bidfx_auction_id]' => (string) $auction->id(),
			'line_items[0][quantity]'                       => 1,
			'line_items[0][price_data][currency]'           => strtolower( (string) Settings::get( 'currency_code' ) ),
			'line_items[0][price_data][unit_amount]'        => $amount,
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
	 * Calls the Stripe API.
	 *
	 * @param string              $method HTTP method.
	 * @param string              $path   Path after /v1/.
	 * @param array<string,mixed> $body   Form parameters.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function api( string $method, string $path, array $body = array() ) {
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
			$this->confirm_session( (array) ( $event['data']['object'] ?? array() ) );
		}

		return rest_ensure_response( array( 'received' => true ) );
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
	 * Marks the auction as paid if the session is paid and matches the expected amount.
	 *
	 * @param array<string,mixed> $session Checkout Session object.
	 */
	public function confirm_session( array $session ): bool {
		$auction_id = (int) ( $session['metadata']['bidfx_auction_id'] ?? ( $session['client_reference_id'] ?? 0 ) );
		$auction    = Auction::get( $auction_id );
		if ( ! $auction || 'paid' !== ( $session['payment_status'] ?? '' ) ) {
			return false;
		}

		$expected_currency = strtolower( (string) Settings::get( 'currency_code' ) );
		if ( (int) ( $session['amount_total'] ?? -1 ) !== (int) $auction->meta( 'payment_amount' ) || strtolower( (string) ( $session['currency'] ?? '' ) ) !== $expected_currency ) {
			return false;
		}

		return PaymentService::mark_paid( $auction_id, 'stripe:' . sanitize_text_field( (string) ( $session['id'] ?? '' ) ) );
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
