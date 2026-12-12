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
use Bidflex\Lock;
use Bidflex\Money;
use Bidflex\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Every write of a bid happens here, under the auction lock.
 */
final class BidService {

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
