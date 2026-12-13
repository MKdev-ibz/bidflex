<?php
/**
 * Who can bid.
 *
 * @package Bidflex
 */

namespace Bidflex\Bids;

use Bidflex\Auction\Auction;
use Bidflex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Bidding permission checks (always by capability, never by role name).
 */
final class Permissions {

	/**
	 * Types where providers send offers (reverse auction and open offers).
	 *
	 * @param string $type Type slug.
	 */
	public static function is_offer_type( string $type ): bool {
		return in_array( $type, array( 'reverse', 'offers' ), true );
	}

	/**
	 * Whether a user may bid (or make offers) in an auction.
	 *
	 * @param Auction $auction Auction.
	 * @param int     $user_id User ID (0 = visitor).
	 */
	public static function can_bid( Auction $auction, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		if ( self::is_offer_type( $auction->type() ) ) {
			$allowed = user_can( $user_id, 'bidfx_offer' );
		} elseif ( 'capability' === Settings::get( 'bid_permission' ) ) {
			$allowed = user_can( $user_id, 'bidfx_bid' );
		} else {
			$allowed = true;
		}

		/**
		 * Filters whether a user may bid in an auction.
		 *
		 * @param bool    $allowed Whether the user may bid.
		 * @param Auction $auction Auction.
		 * @param int     $user_id User ID.
		 */
		return (bool) apply_filters( 'bidfx_user_can_bid', $allowed, $auction, $user_id );
	}
}
