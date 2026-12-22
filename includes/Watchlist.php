<?php
/**
 * Watch list: auctions a user follows without having to bid.
 *
 * Kept as a user option (one per site in a network) with the IDs between commas
 * (",12,45,"), so the followers of an auction can be found with one query.
 *
 * @package Bidflex
 */

namespace Bidflex;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;

defined( 'ABSPATH' ) || exit;

/**
 * Follow and unfollow auctions.
 */
final class Watchlist {

	public const OPTION = 'bidfx_watch';

	/** Auctions a user can follow at the same time. */
	public const MAX = 200;

	/**
	 * Auction IDs a user follows.
	 *
	 * @param int $user_id User ID.
	 * @return int[]
	 */
	public static function ids( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$raw = (string) get_user_option( self::OPTION, $user_id );
		return array_values( array_filter( array_map( 'intval', explode( ',', $raw ) ) ) );
	}

	/**
	 * Whether a user follows an auction.
	 *
	 * @param int $user_id    User ID.
	 * @param int $auction_id Auction ID.
	 */
	public static function has( int $user_id, int $auction_id ): bool {
		return in_array( $auction_id, self::ids( $user_id ), true );
	}

	/**
	 * Follows an auction.
	 *
	 * @param int $user_id    User ID.
	 * @param int $auction_id Auction ID.
	 * @return true|\WP_Error
	 */
	public static function add( int $user_id, int $auction_id ) {
		$ids = self::ids( $user_id );
		if ( in_array( $auction_id, $ids, true ) ) {
			return true;
		}
		if ( count( $ids ) >= self::MAX ) {
			// Forget the auctions that have ended before refusing.
			$ids = array_values( array_filter( $ids, array( self::class, 'is_open' ) ) );
			if ( count( $ids ) >= self::MAX ) {
				return new \WP_Error( 'bidfx_watch_full', __( 'You follow too many auctions. Stop following some first.', 'bidflex' ), array( 'status' => 400 ) );
			}
		}
		$ids[] = $auction_id;
		self::save( $user_id, $ids );
		return true;
	}

	/**
	 * Stops following an auction.
	 *
	 * @param int $user_id    User ID.
	 * @param int $auction_id Auction ID.
	 */
	public static function remove( int $user_id, int $auction_id ): void {
		self::save( $user_id, array_diff( self::ids( $user_id ), array( $auction_id ) ) );
	}

	/**
	 * Users who follow an auction.
	 *
	 * @param int $auction_id Auction ID.
	 * @return int[]
	 */
	public static function followers( int $auction_id ): array {
		global $wpdb;
		// One query instead of reading every user: the list is a plain text with commas.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lookup by value of our own user option.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s",
				$wpdb->get_blog_prefix() . self::OPTION,
				'%,' . $wpdb->esc_like( (string) $auction_id ) . ',%'
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Whether an auction has not ended yet (it can still be followed).
	 *
	 * @param int $auction_id Auction ID.
	 */
	public static function is_open( int $auction_id ): bool {
		$auction = Auction::get( $auction_id );
		return $auction && in_array( $auction->state(), array( StateMachine::SCHEDULED, StateMachine::ACTIVE ), true );
	}

	/**
	 * Stores the list.
	 *
	 * @param int   $user_id User ID.
	 * @param int[] $ids     Auction IDs.
	 */
	private static function save( int $user_id, array $ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			delete_user_option( $user_id, self::OPTION );
			return;
		}
		update_user_option( $user_id, self::OPTION, ',' . implode( ',', $ids ) . ',' );
	}
}
