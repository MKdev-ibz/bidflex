<?php
/**
 * Per-auction database lock.
 *
 * @package Bidflex
 */

namespace Bidflex;

defined( 'ABSPATH' ) || exit;

/**
 * Serialises every write on one auction (bids, closing, editing) with a MySQL named lock.
 */
final class Lock {

	/**
	 * Acquires the lock of an auction.
	 *
	 * @param int $auction_id Auction ID.
	 * @param int $timeout    Seconds to wait.
	 */
	public static function acquire( int $auction_id, int $timeout = 5 ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named locks cannot be cached.
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::name( $auction_id ), $timeout ) );
	}

	/**
	 * Releases the lock of an auction.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public static function release( int $auction_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named locks cannot be cached.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::name( $auction_id ) ) );
	}

	/**
	 * Lock name, unique per database and auction.
	 *
	 * @param int $auction_id Auction ID.
	 */
	private static function name( int $auction_id ): string {
		global $wpdb;
		return substr( $wpdb->prefix . 'bidfx_' . $auction_id, 0, 64 );
	}
}
