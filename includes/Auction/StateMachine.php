<?php
/**
 * Auction states and atomic transitions.
 *
 * @package Bidflex
 */

namespace Bidflex\Auction;

defined( 'ABSPATH' ) || exit;

/**
 * Knows the valid states and moves an auction from one to another atomically.
 */
final class StateMachine {

	const DRAFT            = 'draft';
	const SCHEDULED        = 'scheduled';
	const ACTIVE           = 'active';
	const AWAITING_PAYMENT = 'awaiting_payment';
	const PAID             = 'paid';
	const REFUNDED         = 'refunded';
	const PAYMENT_EXPIRED  = 'payment_expired';
	const PENDING_CHOICE   = 'pending_choice';
	const AWARDED          = 'awarded';
	const UNSOLD           = 'unsold';
	const CANCELLED        = 'cancelled';

	const META_KEY = '_bidfx_state';

	/**
	 * Allowed transitions: from => [to, ...].
	 */
	const TRANSITIONS = array(
		self::DRAFT            => array( self::SCHEDULED, self::ACTIVE, self::CANCELLED ),
		self::SCHEDULED        => array( self::DRAFT, self::ACTIVE, self::CANCELLED ),
		self::ACTIVE           => array( self::SCHEDULED, self::DRAFT, self::AWAITING_PAYMENT, self::PENDING_CHOICE, self::AWARDED, self::UNSOLD, self::CANCELLED ),
		self::AWAITING_PAYMENT => array( self::PAID, self::PAYMENT_EXPIRED, self::CANCELLED ),
		self::PAYMENT_EXPIRED  => array( self::AWAITING_PAYMENT, self::PAID, self::UNSOLD, self::CANCELLED ),
		self::PENDING_CHOICE   => array( self::AWARDED, self::UNSOLD, self::CANCELLED ),
		self::PAID             => array( self::REFUNDED ),
		self::REFUNDED         => array(),
		self::AWARDED          => array(),
		self::UNSOLD           => array(),
		self::CANCELLED        => array(),
	);

	/**
	 * Human labels.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			self::DRAFT            => __( 'Draft', 'bidflex' ),
			self::SCHEDULED        => __( 'Scheduled', 'bidflex' ),
			self::ACTIVE           => __( 'Active', 'bidflex' ),
			self::AWAITING_PAYMENT => __( 'Awaiting payment', 'bidflex' ),
			self::PAID             => __( 'Paid', 'bidflex' ),
			self::REFUNDED         => __( 'Refunded', 'bidflex' ),
			self::PAYMENT_EXPIRED  => __( 'Payment expired', 'bidflex' ),
			self::PENDING_CHOICE   => __( 'Pending choice', 'bidflex' ),
			self::AWARDED          => __( 'Awarded', 'bidflex' ),
			self::UNSOLD           => __( 'Unsold', 'bidflex' ),
			self::CANCELLED        => __( 'Cancelled', 'bidflex' ),
		);
	}

	/**
	 * Label of one state.
	 *
	 * @param string $state State.
	 */
	public static function label( string $state ): string {
		$labels = self::labels();
		return $labels[ $state ] ?? $labels[ self::DRAFT ];
	}

	/**
	 * Whether the state is final (nothing else can happen, except a refund).
	 *
	 * @param string $state State.
	 */
	public static function is_final( string $state ): bool {
		return array() === array_diff( self::TRANSITIONS[ $state ] ?? array(), array( self::REFUNDED ) );
	}

	/**
	 * Whether a transition is allowed.
	 *
	 * @param string $from Current state.
	 * @param string $to   New state.
	 */
	public static function can( string $from, string $to ): bool {
		$allowed = in_array( $to, self::TRANSITIONS[ $from ] ?? array(), true );

		/**
		 * Filters whether a state change is allowed (e.g. Bidflex Pro reopens a
		 * paid deposit to collect the rest of the price).
		 *
		 * @param bool   $allowed Whether it is allowed.
		 * @param string $from    Current state.
		 * @param string $to      New state.
		 */
		return (bool) apply_filters( 'bidfx_can_transition', $allowed, $from, $to );
	}

	/**
	 * Moves an auction from one state to another only if it is still in $from.
	 *
	 * The UPDATE is conditional, so when two requests race only one succeeds.
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $from       Expected current state.
	 * @param string $to         New state.
	 * @return bool True when this request made the change.
	 */
	public static function transition( int $auction_id, string $from, string $to ): bool {
		global $wpdb;

		if ( ! self::can( $from, $to ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-set; the cache is cleared below.
		$rows = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND meta_value = %s",
				$to,
				$auction_id,
				self::META_KEY,
				$from
			)
		);

		if ( 1 !== $rows ) {
			return false;
		}

		wp_cache_delete( $auction_id, 'post_meta' );

		/**
		 * Fires after an auction changes state.
		 *
		 * @param int    $auction_id Auction ID.
		 * @param string $from       Previous state.
		 * @param string $to         New state.
		 */
		do_action( 'bidfx_state_changed', $auction_id, $from, $to );

		return true;
	}

	/**
	 * Sets the state without checks. Only for setup states (draft, scheduled, active)
	 * while the auction has no bids, under the auction lock.
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $state      State.
	 */
	public static function force( int $auction_id, string $state ): void {
		$from = (string) get_post_meta( $auction_id, self::META_KEY, true );
		if ( $from === $state ) {
			return;
		}
		update_post_meta( $auction_id, self::META_KEY, $state );

		/** This action is documented in includes/Auction/StateMachine.php */
		do_action( 'bidfx_state_changed', $auction_id, $from, $state );
	}
}
