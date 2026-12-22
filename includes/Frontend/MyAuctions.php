<?php
/**
 * "My auctions": the auctions the current user has taken part in.
 *
 * @package Bidflex
 */

namespace Bidflex\Frontend;

use Bidflex\Auction\Auction;
use Bidflex\Bids\BidRepository;
use Bidflex\Dates;
use Bidflex\Money;
use Bidflex\Scheduler;
use Bidflex\Watchlist;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the rows (active, won, finished) and renders templates/my-auctions.php.
 */
final class MyAuctions {

	/**
	 * Rendered list for a user (a login link for visitors).
	 *
	 * @param int $user_id User ID.
	 */
	public static function render( int $user_id ): string {
		wp_enqueue_style( 'bidfx-auction' );

		return Renderer::template(
			'my-auctions',
			array(
				'logged_in' => $user_id > 0,
				'login_url' => wp_login_url( (string) get_permalink() ),
				'groups'    => $user_id > 0 ? self::groups( $user_id ) : array(),
			)
		);
	}

	/**
	 * Rows grouped by: active (scheduled or running), won and finished.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,array{title:string,rows:array<int,array<string,mixed>>}>
	 */
	public static function groups( int $user_id ): array {
		$groups = array(
			'active'      => array(
				'title' => __( 'In progress', 'bidflex' ),
				'rows'  => array(),
			),
			'won'         => array(
				'title' => __( 'Won', 'bidflex' ),
				'rows'  => array(),
			),
			'finished'    => array(
				'title' => __( 'Finished', 'bidflex' ),
				'rows'  => array(),
			),
			'watching'    => array(
				'title' => __( 'Following', 'bidflex' ),
				'rows'  => array(),
			),
		);
		$taken_part = array();

		foreach ( BidRepository::auctions_of_user( $user_id ) as $auction_id ) {
			$auction = Auction::get( $auction_id );
			if ( ! $auction || 'trash' === $auction->post()->post_status ) {
				continue;
			}
			$taken_part[ $auction_id ] = true;
			$auction                   = Scheduler::refresh( $auction );
			$row                       = self::row( $auction, $user_id );
			if ( null === $row ) {
				continue;
			}
			if ( 'ended' !== $row['phase'] ) {
				$groups['active']['rows'][] = $row;
			} elseif ( $row['is_winner'] ) {
				$groups['won']['rows'][] = $row;
			} else {
				$groups['finished']['rows'][] = $row;
			}
		}

		// Followed and not taken part in yet. Once they end they leave the list.
		foreach ( Watchlist::ids( $user_id ) as $auction_id ) {
			$auction = isset( $taken_part[ $auction_id ] ) ? null : Auction::get( $auction_id );
			if ( ! $auction || 'publish' !== $auction->post()->post_status ) {
				continue;
			}
			$row = self::row( Scheduler::refresh( $auction ), $user_id );
			if ( null !== $row && 'ended' !== $row['phase'] ) {
				$groups['watching']['rows'][] = $row;
			}
		}

		/**
		 * Filters the "My auctions" groups.
		 *
		 * @param array<string,mixed> $groups  Groups.
		 * @param int                 $user_id User ID.
		 */
		return (array) apply_filters( 'bidfx_my_auctions', $groups, $user_id );
	}

	/**
	 * One row.
	 *
	 * @param Auction $auction Auction (refreshed).
	 * @param int     $user_id User ID.
	 * @return array<string,mixed>|null
	 */
	private static function row( Auction $auction, int $user_id ): ?array {
		$data = AuctionView::data( $auction, $user_id );
		if ( '' === $data['phase'] ) {
			return null;
		}

		$host  = get_post( $auction->host_id() );
		$title = $host ? get_the_title( $host ) : __( '(deleted)', 'bidflex' );
		$url   = ( $host && 'publish' === $host->post_status ) ? get_permalink( $host ) . '#bidfx-' . $auction->id() : '';

		$mine = array_values(
			array_filter(
				BidRepository::for_auction( $auction->id() ),
				static fn( $bid ) => (int) $bid->user_id === $user_id && 'void' !== $bid->status
			)
		);
		$amounts = array_map( static fn( $bid ) => (int) $bid->amount, $mine );

		switch ( $auction->type() ) {
			case 'forward':
				$yours = $amounts ? Money::format( max( $amounts ) ) : '';
				break;
			case 'offers':
				$yours = sprintf(
					/* translators: %d: number of offers. */
					_n( '%d offer', '%d offers', count( $amounts ), 'bidflex' ),
					count( $amounts )
				);
				break;
			default:
				$yours = $amounts ? Money::format( min( $amounts ) ) : '';
		}

		// Price shown next to the user's own amount.
		$price       = 'offers' === $auction->type() ? '' : (string) $data['price']['current_formatted'];
		$price_label = (string) ( $data['price']['label'] ?? '' );
		if ( 'ended' === $data['phase'] && '' !== $price ) {
			$final = $auction->amount( 'final_price' );
			if ( $final ) {
				$price       = Money::format( $final );
				$price_label = __( 'Final price', 'bidflex' );
			} else {
				$price_label = 'reverse' === $auction->type() ? __( 'Lowest offer', 'bidflex' ) : __( 'Highest bid', 'bidflex' );
			}
		}

		return array(
			'id'          => $auction->id(),
			'title'       => $title,
			'url'         => $url,
			'type_label'  => $data['type_label'],
			'phase'       => $data['phase'],
			'yours'       => $yours,
			'price'       => $price,
			'price_label' => $price_label,
			'status'      => self::status_text( $auction, $data ),
			'date_label'  => 'scheduled' === $data['phase'] ? __( 'Starts', 'bidflex' ) : ( 'active' === $data['phase'] ? __( 'Ends', 'bidflex' ) : __( 'Ended', 'bidflex' ) ),
			'date'        => Dates::format( 'scheduled' === $data['phase'] ? $auction->start() : $auction->end() ),
			'is_winner'   => (bool) $data['user']['is_winner'],
			'pay_url'     => (string) $data['user']['pay_url'],
		);
	}

	/**
	 * Position of the user in a running auction, or the result when it has ended.
	 *
	 * @param Auction             $auction Auction.
	 * @param array<string,mixed> $data    Public data for the user.
	 */
	private static function status_text( Auction $auction, array $data ): string {
		if ( 'ended' === $data['phase'] ) {
			return (string) $data['result'];
		}
		if ( 'scheduled' === $data['phase'] ) {
			return __( 'Not started yet.', 'bidflex' );
		}

		$status  = (string) ( $data['user']['status'] ?? '' );
		$reverse = 'reverse' === $auction->type();
		if ( 'leading' === $status ) {
			return $reverse ? __( 'Your offer is the lowest.', 'bidflex' ) : __( 'You have the highest bid.', 'bidflex' );
		}
		if ( 'outbid' === $status ) {
			return $reverse ? __( 'There is a lower offer than yours.', 'bidflex' ) : __( 'You have been outbid.', 'bidflex' );
		}
		return 'offers' === $auction->type() ? __( 'Offers are sealed. The result will be known when the auction ends.', 'bidflex' ) : '';
	}
}
