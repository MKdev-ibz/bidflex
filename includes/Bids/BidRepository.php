<?php
/**
 * Bids table access.
 *
 * @package Bidflex
 */

namespace Bidflex\Bids;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the {prefix}bidfx_bids table.
 */
final class BidRepository {

	/**
	 * Statuses that count towards the leading bid.
	 */
	const LIVE_STATUSES = array( 'active', 'outbid', 'winning' );

	/**
	 * Table name.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'bidfx_bids';
	}

	/**
	 * Inserts a bid.
	 *
	 * @param array<string,mixed> $data auction_id, user_id, amount and optionally max_amount, kind, status, note.
	 * @return int New bid ID (0 on failure).
	 */
	public static function insert( array $data ): int {
		global $wpdb;

		$row = array(
			'auction_id' => (int) $data['auction_id'],
			'user_id'    => (int) $data['user_id'],
			'amount'     => (int) $data['amount'],
			'max_amount' => isset( $data['max_amount'] ) ? (int) $data['max_amount'] : null,
			'kind'       => (string) ( $data['kind'] ?? 'manual' ),
			'status'     => (string) ( $data['status'] ?? 'active' ),
			'note'       => isset( $data['note'] ) ? (string) $data['note'] : null,
			'created_at' => self::now(),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		$ok = $wpdb->insert( self::table(), $row, array( '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s' ) );

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * One bid.
	 *
	 * @param int $bid_id Bid ID.
	 */
	public static function get( int $bid_id ): ?object {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, must be fresh.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $bid_id ) );
		return $row ? $row : null;
	}

	/**
	 * Leading bid: highest (DESC) or lowest (ASC) amount; ties go to the earliest
	 * (for DESC, a bid marked as outbid never wins a tie).
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $order      DESC (forward) or ASC (reverse).
	 */
	public static function leading( int $auction_id, string $order = 'DESC' ): ?object {
		global $wpdb;
		[ $s1, $s2, $s3 ] = self::LIVE_STATUSES;

		if ( 'ASC' === $order ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, must be fresh.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE auction_id = %d AND status IN (%s, %s, %s) ORDER BY amount ASC, created_at ASC, id ASC LIMIT 1', self::table(), $auction_id, $s1, $s2, $s3 ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, must be fresh.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE auction_id = %d AND status IN (%s, %s, %s) ORDER BY amount DESC, (status = %s) ASC, created_at ASC, id ASC LIMIT 1', self::table(), $auction_id, $s1, $s2, $s3, 'outbid' ) );
		}
		return $row ? $row : null;
	}

	/**
	 * Bids of an auction, newest first.
	 *
	 * @param int $auction_id Auction ID.
	 * @param int $limit      Max rows.
	 * @return object[]
	 */
	public static function for_auction( int $auction_id, int $limit = 500 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE auction_id = %d ORDER BY created_at DESC, id DESC LIMIT %d', self::table(), $auction_id, $limit ) );
	}

	/**
	 * Changes whenever the public history of an auction does (new, voided or anonymised bids).
	 *
	 * @param int $auction_id Auction ID.
	 */
	public static function version( int $auction_id ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, must be fresh.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*), MAX(id), SUM(user_id), SUM(amount), SUM(IF(status = 'void', id, 0)) FROM %i WHERE auction_id = %d", self::table(), $auction_id ), ARRAY_N );
		return implode( '-', array_map( 'strval', (array) $row ) );
	}

	/**
	 * Auctions a user has taken part in (with at least one bid that was not voided),
	 * most recent activity first.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Max auctions.
	 * @return int[]
	 */
	public static function auctions_of_user( int $user_id, int $limit = 100 ): array {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, must be fresh.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT auction_id FROM %i WHERE user_id = %d AND status <> 'void' GROUP BY auction_id ORDER BY MAX(created_at) DESC LIMIT %d", self::table(), $user_id, $limit ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Bids of a user (all auctions), newest first. For the personal data exporter and eraser.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Max rows.
	 * @param int $offset  Offset.
	 * @return object[]
	 */
	public static function for_user( int $user_id, int $limit = 100, int $offset = 0 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', self::table(), $user_id, $limit, $offset ) );
	}

	/**
	 * Removes the link between a bid and its author: user_id = 0 and no comment.
	 * The amount and date stay, so the auction history keeps adding up.
	 *
	 * @param int $bid_id Bid ID.
	 */
	public static function anonymize( int $bid_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET user_id = 0, note = NULL WHERE id = %d', self::table(), $bid_id ) );
	}

	/**
	 * Number of live bids of an auction.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public static function count( int $auction_id ): int {
		global $wpdb;
		[ $s1, $s2, $s3 ] = self::LIVE_STATUSES;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE auction_id = %d AND status IN (%s, %s, %s)', self::table(), $auction_id, $s1, $s2, $s3 ) );
	}

	/**
	 * Changes the status of a bid.
	 *
	 * @param int    $bid_id Bid ID.
	 * @param string $status New status.
	 */
	public static function set_status( int $bid_id, string $status ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update( self::table(), array( 'status' => $status ), array( 'id' => $bid_id ), array( '%s' ), array( '%d' ) );
	}

	/**
	 * Changes the maximum of a bid (automatic bidding).
	 *
	 * @param int $bid_id Bid ID.
	 * @param int $max    Maximum, in cents.
	 */
	public static function set_max( int $bid_id, int $max ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->update( self::table(), array( 'max_amount' => $max ), array( 'id' => $bid_id ), array( '%d' ), array( '%d' ) );
	}

	/**
	 * Deletes every bid of an auction.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public static function delete_for_auction( int $auction_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->delete( self::table(), array( 'auction_id' => $auction_id ), array( '%d' ) );
	}

	/**
	 * Current UTC time with microseconds, for tie-breaking.
	 */
	private static function now(): string {
		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d H:i:s.u' );
	}
}
