<?php
/**
 * Limit of bids per minute.
 *
 * @package Bidflex
 */

namespace Bidflex\Bids;

use Bidflex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Counts the bids each user tries to place, valid or not, so a script cannot
 * flood an auction (every attempt waits for the auction lock).
 */
final class RateLimiter {

	/**
	 * Notes an attempt and says whether it can go on.
	 *
	 * @param int $user_id Bidder.
	 * @return true|\WP_Error
	 */
	public static function check( int $user_id ) {
		/**
		 * Filters how many bids or offers a user can send per minute (0 = no limit).
		 *
		 * @param int $limit   Attempts per minute, in all the auctions together.
		 * @param int $user_id Bidder.
		 */
		$limit = (int) apply_filters( 'bidfx_bids_per_minute', (int) Settings::get( 'bids_per_minute' ), $user_id );
		if ( $limit <= 0 || $user_id <= 0 ) {
			return true;
		}

		global $wpdb;
		$lock  = substr( $wpdb->prefix . 'bidfx_rate_' . $user_id, 0, 64 );
		$error = new \WP_Error( 'bidfx_too_many', __( 'You are bidding too fast. Please wait a minute and try again.', 'bidflex' ), array( 'status' => 429 ) );

		// Without the lock, requests sent at the same time would all read the same count.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named locks cannot be cached.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) ) ) {
			return $error;
		}

		try {
			$key  = 'bidfx_rate_' . $user_id;
			$now  = time();
			$past = array_filter( (array) get_transient( $key ), static fn( $time ) => (int) $time > $now - MINUTE_IN_SECONDS );
			if ( count( $past ) >= $limit ) {
				return $error;
			}
			$past[] = $now;
			set_transient( $key, array_values( $past ), MINUTE_IN_SECONDS );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named locks cannot be cached.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		return true;
	}
}
