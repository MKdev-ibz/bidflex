<?php
/**
 * Places bids and accepts Dutch prices.
 *
 * @package Bidflex
 */

namespace Bidflex\Bids;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Auction\Types\DutchType;
use Bidflex\Auction\Types\ForwardType;
use Bidflex\Auction\Types\OffersType;
use Bidflex\Auction\Types\ReverseType;
use Bidflex\Lock;
use Bidflex\Money;
use Bidflex\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Every write of a bid happens here, under the auction lock.
 */
final class BidService {

	/**
	 * Places a bid on a forward auction.
	 *
	 * The minimum is recalculated under the lock, so two people bidding the same
	 * amount at the same time cannot both lead: the second one gets an error
	 * with the new minimum.
	 *
	 * @param Auction $auction Forward auction.
	 * @param int     $user_id Bidder.
	 * @param int     $amount  Amount in cents.
	 * @return array{bid_id:int,amount:int,previous:object|null}|\WP_Error
	 */
	public static function place_bid( Auction $auction, int $user_id, int $amount ) {
		if ( 'forward' !== $auction->type() ) {
			return new \WP_Error( 'bidfx_wrong_type', __( 'This auction does not accept this action.', 'bidflex' ), array( 'status' => 400 ) );
		}
		if ( ! Permissions::can_bid( $auction, $user_id ) ) {
			return new \WP_Error( 'bidfx_forbidden', __( 'Your account cannot take part in this auction.', 'bidflex' ), array( 'status' => 403 ) );
		}
		if ( $amount <= 0 ) {
			return new \WP_Error( 'bidfx_amount', __( 'Enter a valid amount.', 'bidflex' ), array( 'status' => 400 ) );
		}

		$auction = Scheduler::refresh( $auction );
		$id      = $auction->id();

		if ( ! Lock::acquire( $id ) ) {
			return new \WP_Error( 'bidfx_busy', __( 'The auction is busy. Please try again.', 'bidflex' ), array( 'status' => 409 ) );
		}

		try {
			$auction = $auction->fresh();
			$now     = time();

			if ( ! $auction || StateMachine::ACTIVE !== $auction->state() || $now < $auction->start() || $now >= $auction->end() ) {
				return new \WP_Error( 'bidfx_not_active', __( 'Sorry, this auction is no longer active.', 'bidflex' ), array( 'status' => 409 ) );
			}

			$leading = BidRepository::leading( $id, 'DESC' );

			if ( $leading && (int) $leading->user_id === $user_id ) {
				return new \WP_Error( 'bidfx_already_leading', __( 'You already have the highest bid.', 'bidflex' ), array( 'status' => 409 ) );
			}

			$min = ForwardType::min_bid( $auction, $leading );
			if ( $amount < $min ) {
				return new \WP_Error(
					'bidfx_too_low',
					sprintf(
						/* translators: %s: minimum bid. */
						__( 'The minimum bid is now %s.', 'bidflex' ),
						Money::format( $min )
					),
					array(
						'status'  => 409,
						'min_bid' => $min,
					)
				);
			}

			/**
			 * Lets add-ons reject a bid (under the auction lock).
			 *
			 * @param \WP_Error|null $error   Return a WP_Error to reject the bid.
			 * @param Auction        $auction Auction.
			 * @param int            $user_id Bidder.
			 * @param int            $amount  Amount in cents.
			 * @param object|null    $leading Current leading bid.
			 */
			$error = apply_filters( 'bidfx_validate_bid', null, $auction, $user_id, $amount, $leading );
			if ( is_wp_error( $error ) ) {
				return $error;
			}

			$bid_id = BidRepository::insert(
				array(
					'auction_id' => $id,
					'user_id'    => $user_id,
					'amount'     => $amount,
					'kind'       => 'manual',
					'status'     => 'active',
				)
			);
			if ( ! $bid_id ) {
				return new \WP_Error( 'bidfx_db', __( 'The bid could not be saved. Please try again.', 'bidflex' ), array( 'status' => 500 ) );
			}
			if ( $leading ) {
				BidRepository::set_status( (int) $leading->id, 'outbid' );
			}

			$bid = BidRepository::get( $bid_id );

			/**
			 * Fires under the auction lock right after a bid is saved
			 * (e.g. to extend the end time). Keep it fast.
			 *
			 * @param Auction     $auction  Auction.
			 * @param object      $bid      New bid.
			 * @param object|null $previous Bid that was leading before.
			 */
			do_action( 'bidfx_bid_committed', $auction, $bid, $leading );
		} finally {
			Lock::release( $id );
		}

		/**
		 * Fires after a bid is placed, outside the lock (emails, logs…).
		 *
		 * @param int         $auction_id Auction ID.
		 * @param object      $bid        New bid.
		 * @param object|null $previous   Bid that was leading before.
		 */
		do_action( 'bidfx_bid_placed', $id, $bid, $leading );

		return array(
			'bid_id'   => $bid_id,
			'amount'   => $amount,
			'previous' => $leading,
		);
	}

	/**
	 * Maximum length of the comment of an offer.
	 */
	const NOTE_MAX = 1000;

	/**
	 * Sends an offer to a reverse auction (must beat the lowest offer) or to an
	 * open-offers auction (any amount within the budget, several per provider).
	 *
	 * @param Auction $auction Reverse or open-offers auction.
	 * @param int     $user_id Provider.
	 * @param int     $amount  Amount in cents.
	 * @param string  $note    Optional comment (what is included, terms…).
	 * @return array{bid_id:int,amount:int,previous:object|null}|\WP_Error
	 */
	public static function place_offer( Auction $auction, int $user_id, int $amount, string $note = '' ) {
		if ( ! Permissions::is_offer_type( $auction->type() ) ) {
			return new \WP_Error( 'bidfx_wrong_type', __( 'This auction does not accept this action.', 'bidflex' ), array( 'status' => 400 ) );
		}
		if ( ! Permissions::can_bid( $auction, $user_id ) ) {
			return new \WP_Error( 'bidfx_forbidden', __( 'Only registered providers can send offers.', 'bidflex' ), array( 'status' => 403 ) );
		}
		if ( $amount <= 0 ) {
			return new \WP_Error( 'bidfx_amount', __( 'Enter a valid amount.', 'bidflex' ), array( 'status' => 400 ) );
		}
		$note = trim( sanitize_textarea_field( $note ) );
		if ( mb_strlen( $note ) > self::NOTE_MAX ) {
			return new \WP_Error(
				'bidfx_note',
				/* translators: %d: maximum number of characters. */
				sprintf( __( 'The comment can have up to %d characters.', 'bidflex' ), self::NOTE_MAX ),
				array( 'status' => 400 )
			);
		}

		$auction = Scheduler::refresh( $auction );
		$id      = $auction->id();

		if ( ! Lock::acquire( $id ) ) {
			return new \WP_Error( 'bidfx_busy', __( 'The auction is busy. Please try again.', 'bidflex' ), array( 'status' => 409 ) );
		}

		try {
			$auction = $auction->fresh();
			$now     = time();

			if ( ! $auction || StateMachine::ACTIVE !== $auction->state() || $now < $auction->start() || $now >= $auction->end() ) {
				return new \WP_Error( 'bidfx_not_active', __( 'Sorry, this auction is no longer active.', 'bidflex' ), array( 'status' => 409 ) );
			}

			$open    = 'offers' === $auction->type();
			$leading = $open ? null : BidRepository::leading( $id, 'ASC' );
			$max     = $open ? self::budget( $auction ) : ReverseType::max_offer( $auction, $leading );

			if ( $open ) {
				$limit = OffersType::max_per_provider( $auction );
				if ( $limit > 0 && count( OffersType::offers_of( $id, $user_id ) ) >= $limit ) {
					return new \WP_Error(
						'bidfx_offer_limit',
						/* translators: %d: maximum number of offers. */
						sprintf( _n( 'You can send up to %d offer to this auction.', 'You can send up to %d offers to this auction.', $limit, 'bidflex' ), $limit ),
						array( 'status' => 409 )
					);
				}
			}

			if ( null !== $max && $amount > $max ) {
				return new \WP_Error(
					'bidfx_too_high',
					$open
						/* translators: %s: maximum budget. */
						? sprintf( __( 'The maximum budget is %s.', 'bidflex' ), Money::format( $max ) )
						: ( $max > 0
						/* translators: %s: maximum offer. */
						? sprintf( __( 'The maximum offer is now %s.', 'bidflex' ), Money::format( $max ) )
						: __( 'No lower offer is possible.', 'bidflex' ) ),
					array(
						'status'  => 409,
						'max_bid' => $max,
					)
				);
			}

			/** This filter is documented in includes/Bids/BidService.php */
			$error = apply_filters( 'bidfx_validate_bid', null, $auction, $user_id, $amount, $leading );
			if ( is_wp_error( $error ) ) {
				return $error;
			}

			$bid_id = BidRepository::insert(
				array(
					'auction_id' => $id,
					'user_id'    => $user_id,
					'amount'     => $amount,
					'kind'       => 'offer',
					'status'     => 'active',
					'note'       => '' === $note ? null : $note,
				)
			);
			if ( ! $bid_id ) {
				return new \WP_Error( 'bidfx_db', __( 'The offer could not be saved. Please try again.', 'bidflex' ), array( 'status' => 500 ) );
			}
			if ( $leading ) {
				BidRepository::set_status( (int) $leading->id, 'outbid' );
			}

			$bid = BidRepository::get( $bid_id );

			/** This action is documented in includes/Bids/BidService.php */
			do_action( 'bidfx_bid_committed', $auction, $bid, $leading );
		} finally {
			Lock::release( $id );
		}

		/** This action is documented in includes/Bids/BidService.php */
		do_action( 'bidfx_bid_placed', $id, $bid, $leading );

		return array(
			'bid_id'   => $bid_id,
			'amount'   => $amount,
			'previous' => $leading,
		);
	}

	/**
	 * Maximum budget of an auction (null = no limit).
	 *
	 * @param Auction $auction Auction.
	 */
	private static function budget( Auction $auction ): ?int {
		$budget = $auction->amount( 'start_price' );
		return $budget > 0 ? $budget : null;
	}

	/**
	 * The admin chooses the winning offer of an open-offers auction that has ended.
	 *
	 * @param int $auction_id Auction ID.
	 * @param int $bid_id     Chosen offer.
	 * @return true|\WP_Error
	 */
	public static function choose_offer( int $auction_id, int $bid_id ) {
		$bid = BidRepository::get( $bid_id );
		if ( ! $bid || (int) $bid->auction_id !== $auction_id || ! in_array( $bid->status, BidRepository::LIVE_STATUSES, true ) ) {
			return new \WP_Error( 'bidfx_bid', __( 'This offer cannot be chosen.', 'bidflex' ) );
		}

		if ( ! Lock::acquire( $auction_id ) ) {
			return new \WP_Error( 'bidfx_busy', __( 'The auction is busy. Please try again.', 'bidflex' ) );
		}

		try {
			if ( ! StateMachine::transition( $auction_id, StateMachine::PENDING_CHOICE, StateMachine::AWARDED ) ) {
				return new \WP_Error( 'bidfx_state', __( 'An offer can only be chosen when the auction has ended and no offer has been chosen yet.', 'bidflex' ) );
			}
			update_post_meta( $auction_id, '_bidfx_winner_bid_id', $bid_id );
			update_post_meta( $auction_id, '_bidfx_winner_user_id', (int) $bid->user_id );
			update_post_meta( $auction_id, '_bidfx_final_price', (int) $bid->amount );
			BidRepository::set_status( $bid_id, 'winning' );
		} finally {
			Lock::release( $auction_id );
		}

		/**
		 * Fires after the admin chooses the winning offer of an open-offers auction.
		 *
		 * @param int    $auction_id Auction ID.
		 * @param object $bid        Chosen offer.
		 */
		do_action( 'bidfx_offer_chosen', $auction_id, BidRepository::get( $bid_id ) );

		return true;
	}

	/**
	 * Closes an open-offers auction without choosing any offer.
	 *
	 * @param int $auction_id Auction ID.
	 * @return true|\WP_Error
	 */
	public static function close_without_choice( int $auction_id ) {
		if ( ! Lock::acquire( $auction_id ) ) {
			return new \WP_Error( 'bidfx_busy', __( 'The auction is busy. Please try again.', 'bidflex' ) );
		}
		try {
			$ok = StateMachine::transition( $auction_id, StateMachine::PENDING_CHOICE, StateMachine::UNSOLD );
		} finally {
			Lock::release( $auction_id );
		}
		if ( ! $ok ) {
			return new \WP_Error( 'bidfx_state', __( 'That action is not possible in the current state of the auction.', 'bidflex' ) );
		}

		/**
		 * Fires after an open-offers auction is closed without choosing an offer.
		 *
		 * @param int $auction_id Auction ID.
		 */
		do_action( 'bidfx_offers_declined', $auction_id );
		return true;
	}

	/**
	 * Voids a bid (admin only). The leading bid is recalculated from the rest.
	 * Only while the auction is still running.
	 *
	 * @param int $bid_id Bid ID.
	 * @return true|\WP_Error
	 */
	public static function void_bid( int $bid_id ) {
		$bid = BidRepository::get( $bid_id );
		if ( ! $bid || ! in_array( $bid->status, BidRepository::LIVE_STATUSES, true ) ) {
			return new \WP_Error( 'bidfx_bid', __( 'This bid cannot be voided.', 'bidflex' ) );
		}
		$id = (int) $bid->auction_id;

		if ( ! Lock::acquire( $id ) ) {
			return new \WP_Error( 'bidfx_busy', __( 'The auction is busy. Please try again.', 'bidflex' ) );
		}

		try {
			$auction = Auction::get( $id );
			if ( ! $auction || StateMachine::ACTIVE !== $auction->state() ) {
				return new \WP_Error( 'bidfx_not_active', __( 'Bids can only be voided while the auction is active.', 'bidflex' ) );
			}

			BidRepository::set_status( $bid_id, 'void' );

			// The new leader (if any) becomes the active bid again.
			if ( in_array( $auction->type(), array( 'forward', 'reverse' ), true ) ) {
				$leading = BidRepository::leading( $id, 'reverse' === $auction->type() ? 'ASC' : 'DESC' );
				if ( $leading ) {
					BidRepository::set_status( (int) $leading->id, 'active' );
				}
			}
		} finally {
			Lock::release( $id );
		}

		/**
		 * Fires after an admin voids a bid.
		 *
		 * @param int    $auction_id Auction ID.
		 * @param object $bid        Voided bid (as it was).
		 */
		do_action( 'bidfx_bid_voided', $id, $bid );

		return true;
	}

	/**
	 * Accepts the current price of a Dutch auction. Only one person can win:
	 * the price is recalculated on the server and the state change is atomic.
	 *
	 * @param Auction $auction    Dutch auction.
	 * @param int     $user_id    Buyer.
	 * @param int     $seen_price Price the buyer saw (cents). The buyer never pays more than this.
	 * @return array{price:int,bid_id:int}|\WP_Error
	 */
	public static function accept_dutch( Auction $auction, int $user_id, int $seen_price ) {
		if ( 'dutch' !== $auction->type() ) {
			return new \WP_Error( 'bidfx_wrong_type', __( 'This auction does not accept this action.', 'bidflex' ), array( 'status' => 400 ) );
		}
		if ( ! Permissions::can_bid( $auction, $user_id ) ) {
			return new \WP_Error( 'bidfx_forbidden', __( 'Your account cannot take part in this auction.', 'bidflex' ), array( 'status' => 403 ) );
		}

		// Apply pending time transitions before taking the lock.
		$auction = Scheduler::refresh( $auction );
		$id      = $auction->id();

		if ( ! Lock::acquire( $id ) ) {
			return new \WP_Error( 'bidfx_busy', __( 'The auction is busy. Please try again.', 'bidflex' ), array( 'status' => 409 ) );
		}

		try {
			$auction = $auction->fresh();
			$now     = time();

			if ( ! $auction || StateMachine::ACTIVE !== $auction->state() || $now < $auction->start() || $now >= $auction->end() ) {
				return new \WP_Error( 'bidfx_not_active', __( 'Sorry, this auction is no longer active.', 'bidflex' ), array( 'status' => 409 ) );
			}

			$price = DutchType::price_at( $auction, $now );

			if ( $seen_price > 0 && $price > $seen_price ) {
				return new \WP_Error(
					'bidfx_price_changed',
					sprintf(
						/* translators: %s: current price. */
						__( 'The price has changed to %s. Please confirm again.', 'bidflex' ),
						Money::format( $price )
					),
					array( 'status' => 409 )
				);
			}

			$bid_id = BidRepository::insert(
				array(
					'auction_id' => $id,
					'user_id'    => $user_id,
					'amount'     => $price,
					'kind'       => 'accept',
					'status'     => 'winning',
				)
			);

			if ( ! $bid_id ) {
				return new \WP_Error( 'bidfx_db', __( 'The bid could not be saved. Please try again.', 'bidflex' ), array( 'status' => 500 ) );
			}

			if ( ! StateMachine::transition( $id, StateMachine::ACTIVE, StateMachine::AWAITING_PAYMENT ) ) {
				BidRepository::set_status( $bid_id, 'void' );
				return new \WP_Error( 'bidfx_not_active', __( 'Sorry, someone else was faster.', 'bidflex' ), array( 'status' => 409 ) );
			}

			update_post_meta( $id, '_bidfx_winner_bid_id', $bid_id );
			update_post_meta( $id, '_bidfx_winner_user_id', $user_id );
			update_post_meta( $id, '_bidfx_final_price', $price );
			wp_clear_scheduled_hook( Scheduler::CLOSE_HOOK, array( $id ) );
		} finally {
			Lock::release( $id );
		}

		/** This action is documented in includes/Scheduler.php */
		do_action( 'bidfx_auction_closed', $id, StateMachine::AWAITING_PAYMENT, BidRepository::get( $bid_id ) );

		return array(
			'price'  => $price,
			'bid_id' => $bid_id,
		);
	}
}
