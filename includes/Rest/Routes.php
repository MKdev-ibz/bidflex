<?php
/**
 * REST API: bidfx/v1.
 *
 * @package Bidflex
 */

namespace Bidflex\Rest;

use Bidflex\Auction\Auction;
use Bidflex\Bids\BidRepository;
use Bidflex\Bids\BidService;
use Bidflex\Bids\Permissions;
use Bidflex\Bids\RateLimiter;
use Bidflex\Frontend\AuctionView;
use Bidflex\Money;
use Bidflex\Scheduler;
use Bidflex\Settings;
use Bidflex\Watchlist;
use Bidflex\Auction\StateMachine;

defined( 'ABSPATH' ) || exit;

/**
 * Live state of an auction and bidding actions.
 */
final class Routes {

	const NAMESPACE = 'bidfx/v1';

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	/**
	 * Routes.
	 */
	public function register(): void {
		register_rest_route(
			self::NAMESPACE,
			'/auctions/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_auction' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/auctions/(?P<id>\d+)/accept',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'accept' ),
				'permission_callback' => array( $this, 'require_login' ),
				'args'                => array(
					'id'         => array(
						'type'     => 'integer',
						'required' => true,
					),
					'seen_price' => array(
						'type'     => 'integer',
						'minimum'  => 0,
						'required' => true,
					),
					'terms'      => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/auctions/(?P<id>\d+)/bids',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'bid' ),
				'permission_callback' => array( $this, 'require_login' ),
				'args'                => array(
					'id'     => array(
						'type'     => 'integer',
						'required' => true,
					),
					// As typed by the bidder ("1.250,50"): parsed on the server.
					'amount' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'terms'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
					// Reverse auctions: optional comment of the offer.
					'note'   => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/auctions/(?P<id>\d+)/watch',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'watch' ),
					'permission_callback' => array( $this, 'require_login' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'watch' ),
					'permission_callback' => array( $this, 'require_login' ),
				),
				'args' => array(
					'id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);

		/**
		 * Lets add-ons register more routes in the bidfx/v1 namespace.
		 *
		 * @param Routes $routes This object.
		 */
		do_action( 'bidfx_rest_routes', $this );
	}

	/**
	 * Logged-in users only.
	 *
	 * @return true|\WP_Error
	 */
	public function require_login() {
		if ( is_user_logged_in() ) {
			return true;
		}
		return new \WP_Error( 'bidfx_login', __( 'Please log in to take part.', 'bidflex' ), array( 'status' => 401 ) );
	}

	/**
	 * Loads a visible auction or returns a 404.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return Auction|\WP_Error
	 */
	private function load( \WP_REST_Request $request ) {
		$auction = Auction::get( (int) $request['id'] );
		if ( ! $auction || ! AuctionView::is_visible( $auction ) ) {
			return new \WP_Error( 'bidfx_not_found', __( 'Auction not found.', 'bidflex' ), array( 'status' => 404 ) );
		}
		return Scheduler::refresh( $auction );
	}

	/**
	 * GET /auctions/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_auction( \WP_REST_Request $request ) {
		$auction = $this->load( $request );
		if ( is_wp_error( $auction ) ) {
			return $auction;
		}
		return $this->no_cache( rest_ensure_response( AuctionView::data( $auction, get_current_user_id() ) ) );
	}

	/**
	 * POST (follow) or DELETE (stop following) /auctions/{id}/watch.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function watch( \WP_REST_Request $request ) {
		$auction = $this->load( $request );
		if ( is_wp_error( $auction ) ) {
			return $auction;
		}
		$user_id = get_current_user_id();
		if ( 'DELETE' === $request->get_method() ) {
			Watchlist::remove( $user_id, $auction->id() );
			$message = __( 'You no longer follow this auction.', 'bidflex' );
		} else {
			if ( ! Watchlist::is_open( $auction->id() ) ) {
				return new \WP_Error( 'bidfx_watch_ended', __( 'This auction has ended.', 'bidflex' ), array( 'status' => 400 ) );
			}
			$added = Watchlist::add( $user_id, $auction->id() );
			if ( is_wp_error( $added ) ) {
				return $added;
			}
			$message = StateMachine::SCHEDULED === $auction->state()
				? __( 'You follow this auction. We will email you when it starts and shortly before it ends.', 'bidflex' )
				: __( 'You follow this auction. We will email you shortly before it ends.', 'bidflex' );
		}
		return $this->no_cache(
			rest_ensure_response(
				array(
					'success' => true,
					'message' => $message,
					'auction' => AuctionView::data( $auction, $user_id ),
				)
			)
		);
	}

	/**
	 * POST /auctions/{id}/accept (Dutch).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function accept( \WP_REST_Request $request ) {
		$auction = $this->load( $request );
		if ( is_wp_error( $auction ) ) {
			return $auction;
		}

		if ( '' !== (string) Settings::get( 'terms_url' ) && ! $request['terms'] ) {
			return new \WP_Error( 'bidfx_terms', __( 'Please accept the auction terms.', 'bidflex' ), array( 'status' => 400 ) );
		}

		$user_id = get_current_user_id();
		$allowed = RateLimiter::check( $user_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$result = BidService::accept_dutch( $auction, $user_id, (int) $request['seen_price'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$auction = $auction->fresh() ?? $auction;

		return $this->no_cache(
			rest_ensure_response(
				array(
					'success' => true,
					'message' => sprintf(
						/* translators: %s: price. */
						__( 'Done! It is yours for %s. You will receive an email with the next steps.', 'bidflex' ),
						Money::format( $result['price'] )
					),
					'auction' => AuctionView::data( $auction, $user_id ),
				)
			)
		);
	}

	/**
	 * POST /auctions/{id}/bids (forward bids, reverse and open offers).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function bid( \WP_REST_Request $request ) {
		$auction = $this->load( $request );
		if ( is_wp_error( $auction ) ) {
			return $auction;
		}

		if ( '' !== (string) Settings::get( 'terms_url' ) && ! $request['terms'] ) {
			return new \WP_Error( 'bidfx_terms', __( 'Please accept the auction terms.', 'bidflex' ), array( 'status' => 400 ) );
		}

		$amount = Money::parse( (string) $request['amount'] );
		if ( null === $amount || $amount <= 0 ) {
			return new \WP_Error( 'bidfx_amount', __( 'Enter a valid amount.', 'bidflex' ), array( 'status' => 400 ) );
		}

		$user_id = get_current_user_id();
		$allowed = RateLimiter::check( $user_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$type    = $auction->type();
		$result  = Permissions::is_offer_type( $type )
			? BidService::place_offer( $auction, $user_id, $amount, (string) $request['note'] )
			: BidService::place_bid( $auction, $user_id, $amount );
		if ( is_wp_error( $result ) ) {
			// Send the fresh state along, so the card shows the new minimum.
			$fresh = $auction->fresh();
			if ( $fresh ) {
				$result->add_data( array_merge( (array) $result->get_error_data(), array( 'auction' => AuctionView::data( $fresh, $user_id ) ) ) );
			}
			return $result;
		}

		$auction = $auction->fresh() ?? $auction;

		// An add-on (automatic bidding) may have answered the bid straight away.
		$leading = 'forward' === $type ? BidRepository::leading( $auction->id(), 'DESC' ) : null;
		if ( $leading && (int) $leading->user_id !== $user_id ) {
			$type = 'forward_outbid';
		}

		return $this->no_cache(
			rest_ensure_response(
				array(
					'success' => true,
					'message' => match ( $type ) {
						/* translators: 1: bid amount, 2: current bid. */
						'forward_outbid' => sprintf( __( 'Your bid of %1$s has been placed, but another bidder had a higher automatic bid. The current bid is %2$s.', 'bidflex' ), Money::format( $result['amount'] ), Money::format( (int) $leading->amount ) ),
						/* translators: %s: offer amount. */
						'reverse' => sprintf( __( 'Your offer of %s has been sent. It is the lowest offer right now.', 'bidflex' ), Money::format( $result['amount'] ) ),
						/* translators: %s: offer amount. */
						'offers'  => sprintf( __( 'Your offer of %s has been sent.', 'bidflex' ), Money::format( $result['amount'] ) ),
						/* translators: %s: bid amount. */
						default   => sprintf( __( 'Your bid of %s has been placed. You have the highest bid.', 'bidflex' ), Money::format( $result['amount'] ) ),
					},
					'auction' => AuctionView::data( $auction, $user_id ),
				)
			)
		);
	}

	/**
	 * Live data must never be cached.
	 *
	 * @param \WP_REST_Response $response Response.
	 */
	private function no_cache( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		return $response;
	}
}
