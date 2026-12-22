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
use Bidflex\Auction\Types\ForwardType;
use Bidflex\Auction\Types\OffersType;
use Bidflex\Auction\Types\ReverseType;
use Bidflex\Bids\BidRepository;
use Bidflex\Bids\Permissions;
use Bidflex\Dates;
use Bidflex\Money;
use Bidflex\Payments\PaymentService;
use Bidflex\Watchlist;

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
				'is_owner'  => Permissions::is_owner( $auction, $user_id ),
				'watching'  => Watchlist::has( $user_id, $auction->id() ),
			),
		);

		if ( 'dutch' === $auction->type() && 'active' === $phase ) {
			$steps = DutchType::steps( $auction->start(), $auction->end(), $auction->interval() );
			$n     = intdiv( max( 0, $now - $auction->start() ), $auction->interval() );
			if ( $n < $steps - 1 ) {
				$data['next_drop'] = $auction->start() + ( $n + 1 ) * $auction->interval();
			}
		}

		if ( 'forward' === $auction->type() ) {
			$data = self::forward_data( $auction, $user_id, $data );
		} elseif ( 'reverse' === $auction->type() ) {
			$data = self::reverse_data( $auction, $user_id, $data );
		} elseif ( 'offers' === $auction->type() ) {
			$data = self::offers_data( $auction, $user_id, $data );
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
	 * Forward auction: minimum next bid, reserve status, the user's position and the history.
	 *
	 * @param Auction             $auction Auction.
	 * @param int                 $user_id Current user.
	 * @param array<string,mixed> $data    Payload so far.
	 * @return array<string,mixed>
	 */
	private static function forward_data( Auction $auction, int $user_id, array $data ): array {
		$leading = BidRepository::leading( $auction->id(), 'DESC' );
		$min     = ForwardType::min_bid( $auction, $leading );
		$history = self::history( $auction->id(), $user_id );

		$data['price']['label'] = $leading ? __( 'Current bid', 'bidflex' ) : __( 'Starting price', 'bidflex' );

		$data['bid'] = array(
			'min'           => $min,
			'min_formatted' => Money::format( $min ),
			'min_input'     => Money::to_local_input( $min ),
			'reserve'       => ForwardType::reserve_status( $auction, $leading ),
		);

		$status = '';
		if ( $user_id > 0 && $leading ) {
			if ( (int) $leading->user_id === $user_id ) {
				$status = 'leading';
			} elseif ( $history['has_mine'] ) {
				$status = 'outbid';
			}
		}
		$data['user']['status'] = $status;
		$data['history']        = $history['rows'];

		return $data;
	}

	/**
	 * Reverse auction: maximum next offer, the provider's position and the
	 * anonymised offers. Comments are only shown to the admin.
	 *
	 * @param Auction             $auction Auction.
	 * @param int                 $user_id Current user.
	 * @param array<string,mixed> $data    Payload so far.
	 * @return array<string,mixed>
	 */
	private static function reverse_data( Auction $auction, int $user_id, array $data ): array {
		$leading = BidRepository::leading( $auction->id(), 'ASC' );
		$max     = ReverseType::max_offer( $auction, $leading );
		$history = self::history( $auction->id(), $user_id, 'reverse' );

		if ( $leading ) {
			$data['price']['label'] = __( 'Lowest offer', 'bidflex' );
		} elseif ( $auction->amount( 'start_price' ) > 0 ) {
			$data['price']['label'] = __( 'Maximum budget', 'bidflex' );
		} else {
			$data['price']['label'] = __( 'No offers yet', 'bidflex' );
		}

		$data['bid'] = array(
			'max'           => $max,
			'max_formatted' => null === $max ? '' : Money::format( $max ),
			'max_input'     => ( null === $max || $max <= 0 ) ? '' : Money::to_local_input( $max ),
			'reserve'       => '',
		);

		$status = '';
		if ( $user_id > 0 && $leading ) {
			if ( (int) $leading->user_id === $user_id ) {
				$status = 'leading';
			} elseif ( $history['has_mine'] ) {
				$status = 'outbid';
			}
		}
		$data['user']['status'] = $status;
		$data['history']        = $history['rows'];

		return $data;
	}

	/**
	 * Open offers: sealed. Everyone sees the budget and how many offers there are;
	 * each provider sees only their own offers (with their comments).
	 *
	 * @param Auction             $auction Auction.
	 * @param int                 $user_id Current user.
	 * @param array<string,mixed> $data    Payload so far.
	 * @return array<string,mixed>
	 */
	private static function offers_data( Auction $auction, int $user_id, array $data ): array {
		$budget = $auction->amount( 'start_price' );
		$mine   = OffersType::offers_of( $auction->id(), $user_id );
		$limit  = OffersType::max_per_provider( $auction );

		$data['price']['label'] = $budget > 0 ? __( 'Maximum budget', 'bidflex' ) : __( 'Open offers', 'bidflex' );

		$data['bid'] = array(
			'max'           => $budget > 0 ? $budget : null,
			'max_formatted' => $budget > 0 ? Money::format( $budget ) : '',
			'max_input'     => '',
			'reserve'       => '',
			'offers_left'   => $limit > 0 ? max( 0, $limit - count( $mine ) ) : null,
		);

		$data['user']['status'] = '';
		$data['mine']           = array_map(
			static fn( $bid ) => array(
				'amount' => Money::format( (int) $bid->amount ),
				'note'   => (string) $bid->note,
				'time'   => Dates::format( (int) strtotime( $bid->created_at . ' UTC' ) ),
			),
			$mine
		);

		return $data;
	}

	/**
	 * Anonymised bid history: "Bidder 1, 2, 3…" ("Provider N" in reverse
	 * auctions), with a fixed number per auction in order of each person's
	 * first bid, and "You" for the current user.
	 *
	 * @param int    $auction_id Auction ID.
	 * @param int    $user_id    Current user.
	 * @param string $type       Auction type.
	 * @return array{rows:array<int,array<string,mixed>>,has_mine:bool}
	 */
	public static function history( int $auction_id, int $user_id, string $type = 'forward' ): array {
		/**
		 * Filters how many bids the public history shows (newest first).
		 *
		 * @param int $limit Rows.
		 */
		$limit = max( 1, (int) apply_filters( 'bidfx_history_limit', 20 ) );
		$saved = self::history_rows( $auction_id, $limit );
		$rows  = array();

		foreach ( $saved['rows'] as $row ) {
			$mine   = $user_id > 0 && $row['user'] === $user_id;
			$rows[] = array(
				'bidder' => $mine
					? __( 'You', 'bidflex' )
					: sprintf(
						'reverse' === $type
							/* translators: %d: provider number. */
							? __( 'Provider %d', 'bidflex' )
							/* translators: %d: bidder number. */
							: __( 'Bidder %d', 'bidflex' ),
						$row['number']
					),
				'is_you' => $mine,
				'amount' => Money::format( $row['amount'] ),
				'time'   => Dates::format( $row['time'] ),
			);
		}

		return array(
			'rows'     => $rows,
			'has_mine' => $user_id > 0 && in_array( $user_id, $saved['users'], true ),
		);
	}

	/**
	 * What the history needs, the same for every visitor. Open pages ask for it
	 * all the time, so it is kept until something changes in the bids.
	 *
	 * @param int $auction_id Auction ID.
	 * @param int $limit      Rows.
	 * @return array{version:string,rows:array<int,array{user:int,number:int,amount:int,time:int}>,users:int[]}
	 */
	private static function history_rows( int $auction_id, int $limit ): array {
		$key     = 'bidfx_history_' . $auction_id;
		$version = $limit . ':' . BidRepository::version( $auction_id );
		$saved   = get_transient( $key );
		if ( is_array( $saved ) && ( $saved['version'] ?? '' ) === $version ) {
			return $saved;
		}

		$numbers = array();
		$rows    = array();
		$users   = array();
		foreach ( array_reverse( BidRepository::for_auction( $auction_id, 5000 ) ) as $bid ) { // Oldest first.
			$uid = (int) $bid->user_id;
			// Bids of erased users (user_id 0) are numbered one by one.
			$person = $uid > 0 ? 'u' . $uid : 'b' . $bid->id;
			if ( ! isset( $numbers[ $person ] ) ) {
				$numbers[ $person ] = count( $numbers ) + 1;
			}
			if ( ! in_array( $bid->status, BidRepository::LIVE_STATUSES, true ) ) {
				continue;
			}

			$users[ $uid ] = $uid;
			$rows[]        = array(
				'user'   => $uid,
				'number' => $numbers[ $person ],
				'amount' => (int) $bid->amount,
				'time'   => (int) strtotime( $bid->created_at . ' UTC' ),
			);
		}

		$saved = array(
			'version' => $version,
			'rows'    => array_slice( array_reverse( $rows ), 0, $limit ),
			'users'   => array_values( $users ),
		);
		set_transient( $key, $saved, HOUR_IN_SECONDS );
		return $saved;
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
		} elseif ( 'offers' === $auction->type() ) {
			$current = $initial; // Sealed: only the budget is public.
		} else {
			$leading = BidRepository::leading( $auction->id(), Permissions::is_offer_type( $auction->type() ) ? 'ASC' : 'DESC' );
			$current = $leading ? (int) $leading->amount : $initial;
		}

		return array(
			'current'           => $current,
			'current_formatted' => $current ? Money::format( $current ) : '',
			'initial'           => $initial,
			'initial_formatted' => $initial ? Money::format( $initial ) : '',
			'label'             => match ( $auction->type() ) {
				'dutch'   => __( 'Current price', 'bidflex' ),
				'reverse' => __( 'Lowest offer', 'bidflex' ),
				default   => __( 'Current bid', 'bidflex' ),
			},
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

		if ( 'reverse' === $auction->type() && StateMachine::AWARDED === $state ) {
			return $is_winner
				/* translators: %s: winning offer. */
				? sprintf( __( 'Your offer of %s was the lowest and has won. We will contact you shortly.', 'bidflex' ), Money::format( $final ) )
				/* translators: %s: winning offer. */
				: sprintf( __( 'The auction has ended. The lowest offer, %s, has won.', 'bidflex' ), Money::format( $final ) );
		}

		if ( Permissions::is_offer_type( $auction->type() ) ) {
			switch ( $state ) {
				case StateMachine::AWARDED:
					return $is_winner
						/* translators: %s: chosen offer. */
						? sprintf( __( 'Your offer of %s has been chosen. We will contact you shortly.', 'bidflex' ), Money::format( $final ) )
						: __( 'The auction has ended and an offer has been chosen.', 'bidflex' );
				case StateMachine::PENDING_CHOICE:
					return __( 'The auction has ended. The offers are being reviewed.', 'bidflex' );
				case StateMachine::CANCELLED:
					return __( 'This auction was cancelled.', 'bidflex' );
				default:
					return BidRepository::count( $auction->id() ) > 0
						? __( 'The auction has ended without choosing an offer.', 'bidflex' )
						: __( 'The auction has ended without offers.', 'bidflex' );
			}
		}

		if ( $is_winner ) {
			if ( StateMachine::PAID === $state ) {
				return __( 'Payment received. Thank you!', 'bidflex' );
			}
			if ( StateMachine::REFUNDED === $state ) {
				return __( 'Your payment has been refunded.', 'bidflex' );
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
				if ( 'forward' === $auction->type() && 'not_met' === ForwardType::reserve_status( $auction, BidRepository::leading( $auction->id(), 'DESC' ) ) && BidRepository::count( $auction->id() ) > 0 ) {
					return __( 'The auction has ended. The reserve price was not reached.', 'bidflex' );
				}
				return __( 'This auction ended without a buyer.', 'bidflex' );
		}
	}
}
