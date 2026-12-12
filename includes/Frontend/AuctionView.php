<?php
/**
 * Public data of an auction (what the page and the REST API show).
 *
 * @package Bidflex
 */

namespace Bidflex\Frontend;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Auction\Types\DutchType;
use Bidflex\Bids\BidRepository;
use Bidflex\Bids\Permissions;
use Bidflex\Dates;
use Bidflex\Money;
use Bidflex\Payments\PaymentService;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the public payload. Never includes hidden data (reserve, minimum price, bidder names).
 */
final class AuctionView {

	/**
	 * Phase shown on the page: scheduled, active or ended ('' = not public).
	 *
	 * @param Auction $auction Auction.
	 */
	public static function phase( Auction $auction ): string {
		if ( 'publish' !== $auction->post()->post_status ) {
			return '';
		}
		switch ( $auction->state() ) {
			case StateMachine::DRAFT:
				return '';
			case StateMachine::SCHEDULED:
				return 'scheduled';
			case StateMachine::ACTIVE:
				return 'active';
			default:
				return 'ended';
		}
	}

	/**
	 * Whether visitors can see the auction (published, with a visible host post).
	 *
	 * @param Auction $auction Auction.
	 */
	public static function is_visible( Auction $auction ): bool {
		if ( '' === self::phase( $auction ) ) {
			return false;
		}
		$host = get_post( $auction->host_id() );
		return $host && ( 'publish' === $host->post_status || current_user_can( 'read_post', $host->ID ) );
	}

	/**
	 * Public payload.
	 *
	 * @param Auction $auction Auction (already refreshed).
	 * @param int     $user_id Current user (0 = visitor).
	 * @return array<string,mixed>
	 */
	public static function data( Auction $auction, int $user_id ): array {
		$now     = time();
		$phase   = self::phase( $auction );
		$handler = $auction->handler();
		$winner  = (int) $auction->meta( 'winner_user_id' );

		$data = array(
			'id'          => $auction->id(),
			'type'        => $auction->type(),
			'type_label'  => $handler ? $handler->label() : '',
			'state'       => $auction->state(),
			'phase'       => $phase,
			'server_time' => $now,
			'start'       => $auction->start(),
			'end'         => $auction->end(),
			'bids_count'  => BidRepository::count( $auction->id() ),
			'price'       => self::price( $auction, $now ),
			'next_drop'   => null,
			'result'      => '',
			'user'        => array(
				'logged_in' => $user_id > 0,
				'can_bid'   => Permissions::can_bid( $auction, $user_id ),
				'is_winner' => $user_id > 0 && $winner === $user_id,
			),
		);

		if ( 'dutch' === $auction->type() && 'active' === $phase ) {
			$steps = DutchType::steps( $auction->start(), $auction->end(), $auction->interval() );
			$n     = intdiv( max( 0, $now - $auction->start() ), $auction->interval() );
			if ( $n < $steps - 1 ) {
				$data['next_drop'] = $auction->start() + ( $n + 1 ) * $auction->interval();
			}
		}

		if ( 'ended' === $phase ) {
			$data['result'] = self::result_message( $auction, $data['user']['is_winner'] );
		}

		// Only the winner gets the payment link.
		$data['user']['pay_url'] = $data['user']['is_winner'] ? PaymentService::pay_url( $auction ) : '';

		/**
		 * Filters the public data of an auction.
		 *
		 * @param array<string,mixed> $data    Payload.
		 * @param Auction             $auction Auction.
		 * @param int                 $user_id Current user.
		 */
		return (array) apply_filters( 'bidfx_auction_view', $data, $auction, $user_id );
	}

	/**
	 * Price block of the payload.
	 *
	 * @param Auction $auction Auction.
	 * @param int     $now     Timestamp.
	 * @return array<string,mixed>
	 */
	private static function price( Auction $auction, int $now ): array {
		$initial = $auction->amount( 'start_price' );
		$final   = $auction->amount( 'final_price' );

		if ( $final ) {
			$current = $final;
		} elseif ( 'dutch' === $auction->type() ) {
			$current = DutchType::price_at( $auction, $now );
		} else {
			$leading = BidRepository::leading( $auction->id(), 'reverse' === $auction->type() ? 'ASC' : 'DESC' );
			$current = $leading ? (int) $leading->amount : $initial;
		}

		return array(
			'current'           => $current,
			'current_formatted' => $current ? Money::format( $current ) : '',
			'initial'           => $initial,
			'initial_formatted' => $initial ? Money::format( $initial ) : '',
		);
	}

	/**
	 * Text shown when the auction is over.
	 *
	 * @param Auction $auction   Auction.
	 * @param bool    $is_winner Whether the current user won.
	 */
	private static function result_message( Auction $auction, bool $is_winner ): string {
		$final = $auction->amount( 'final_price' );

		$state = $auction->state();

		if ( $is_winner ) {
			if ( StateMachine::PAID === $state ) {
				return __( 'Payment received. Thank you!', 'bidflex' );
			}
			if ( StateMachine::AWAITING_PAYMENT === $state ) {
				if ( '' !== PaymentService::pay_url( $auction ) ) {
					return sprintf(
						/* translators: 1: final price, 2: amount to pay, 3: deadline. */
						__( 'You won this auction for %1$s. Please pay %2$s before %3$s.', 'bidflex' ),
						Money::format( $final ),
						Money::format( (int) $auction->meta( 'payment_amount' ) ),
						Dates::format( (int) $auction->meta( 'payment_due' ) )
					);
				}
				return sprintf(
					/* translators: %s: final price. */
					__( 'You won this auction for %s. We will contact you to arrange the payment.', 'bidflex' ),
					Money::format( $final )
				);
			}
		}

		switch ( $state ) {
			case StateMachine::AWAITING_PAYMENT:
			case StateMachine::PAID:
			case StateMachine::PAYMENT_EXPIRED:
			case StateMachine::AWARDED:
				if ( $is_winner ) {
					return sprintf(
						/* translators: %s: final price. */
						__( 'You won this auction for %s.', 'bidflex' ),
						Money::format( $final )
					);
				}
				return $final
					/* translators: %s: final price. */
					? sprintf( __( 'Sold for %s.', 'bidflex' ), Money::format( $final ) )
					: __( 'This auction has a winner.', 'bidflex' );
			case StateMachine::PENDING_CHOICE:
				return __( 'The auction has ended. The offers are being reviewed.', 'bidflex' );
			case StateMachine::CANCELLED:
				return __( 'This auction was cancelled.', 'bidflex' );
			default:
				return __( 'This auction ended without a buyer.', 'bidflex' );
		}
	}
}
