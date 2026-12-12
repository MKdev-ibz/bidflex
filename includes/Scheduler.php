<?php
/**
 * Opens and closes auctions on time.
 *
 * @package Bidflex
 */

namespace Bidflex;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Bids\BidRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Three layers, so an auction is never left open:
 * 1. a single cron event at the end of each auction;
 * 2. a sweep every five minutes;
 * 3. a lazy refresh whenever an auction is read (page, REST, admin).
 */
final class Scheduler {

	const CLOSE_HOOK = 'bidfx_close_auction';
	const SWEEP_HOOK = 'bidfx_sweep';
	const SCHEDULE   = 'bidfx_five_minutes';

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'cron_schedules', array( $this, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 5 minutes is intended.
		add_action( 'init', array( $this, 'ensure_sweep' ) );
		add_action( self::SWEEP_HOOK, array( self::class, 'sweep' ) );
		add_action( self::CLOSE_HOOK, array( self::class, 'refresh_id' ) );
		add_action( 'before_delete_post', array( $this, 'on_delete' ), 10, 2 );
		add_action( 'wp_trash_post', array( $this, 'on_trash' ) );
	}

	/**
	 * Adds the five-minute cron schedule.
	 *
	 * @param array<string,array<string,mixed>> $schedules Schedules.
	 * @return array<string,array<string,mixed>>
	 */
	public function add_schedule( $schedules ) {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes (Bidflex)', 'bidflex' ),
		);
		return $schedules;
	}

	/**
	 * Makes sure the sweep is scheduled.
	 */
	public function ensure_sweep(): void {
		if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::SWEEP_HOOK );
		}
	}

	/**
	 * Schedules (or re-schedules) the closing event of an auction.
	 *
	 * @param Auction $auction Auction.
	 */
	public static function schedule_close( Auction $auction ): void {
		wp_clear_scheduled_hook( self::CLOSE_HOOK, array( $auction->id() ) );
		if ( in_array( $auction->state(), array( StateMachine::SCHEDULED, StateMachine::ACTIVE ), true ) && $auction->end() > time() ) {
			wp_schedule_single_event( $auction->end(), self::CLOSE_HOOK, array( $auction->id() ) );
		}
	}

	/**
	 * Cron callback.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public static function refresh_id( $auction_id ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( $auction ) {
			self::refresh( $auction );
		}
	}

	/**
	 * Applies the time-based transitions an auction is due (open, close).
	 *
	 * @param Auction $auction Auction.
	 * @return Auction The auction as it is now.
	 */
	public static function refresh( Auction $auction ): Auction {
		$state = $auction->state();
		$now   = time();

		if ( 'publish' !== $auction->post()->post_status ) {
			return $auction;
		}

		if ( StateMachine::SCHEDULED === $state && $now >= $auction->start() ) {
			StateMachine::transition( $auction->id(), StateMachine::SCHEDULED, StateMachine::ACTIVE );
			$state = StateMachine::ACTIVE;
		}

		if ( StateMachine::ACTIVE === $state && $now >= $auction->end() ) {
			self::close( $auction );
		}

		$auction = $auction->fresh() ?? $auction;

		if ( StateMachine::AWAITING_PAYMENT === $auction->state() ) {
			$auction = Payments\PaymentService::maybe_expire( $auction );
		}

		return $auction;
	}

	/**
	 * Closes an active auction whose time is over.
	 *
	 * @param Auction $auction Auction.
	 * @return bool True when this call closed it.
	 */
	public static function close( Auction $auction ): bool {
		$id = $auction->id();
		if ( ! Lock::acquire( $id ) ) {
			return false;
		}

		try {
			$auction = $auction->fresh();
			$handler = $auction ? $auction->handler() : null;

			if ( ! $auction || ! $handler || StateMachine::ACTIVE !== $auction->state() || time() < $auction->end() ) {
				return false;
			}

			$result = $handler->close( $auction );

			if ( ! StateMachine::transition( $auction->id(), StateMachine::ACTIVE, $result['state'] ) ) {
				return false;
			}

			$bid = $result['bid'];
			if ( $bid ) {
				update_post_meta( $auction->id(), '_bidfx_winner_bid_id', (int) $bid->id );
				update_post_meta( $auction->id(), '_bidfx_winner_user_id', (int) $bid->user_id );
				update_post_meta( $auction->id(), '_bidfx_final_price', (int) $bid->amount );
				BidRepository::set_status( (int) $bid->id, 'winning' );
			}

			/**
			 * Fires after an auction is closed by time.
			 *
			 * @param int         $auction_id Auction ID.
			 * @param string      $state      New state.
			 * @param object|null $bid        Winning bid, if any.
			 */
			do_action( 'bidfx_auction_closed', $auction->id(), $result['state'], $bid );

			return true;
		} finally {
			Lock::release( $id );
		}
	}

	/**
	 * Sets the setup state (draft, scheduled or active) after an admin edit,
	 * as long as the auction has no bids, and re-schedules the closing.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public static function sync_after_edit( int $auction_id ): void {
		if ( ! Lock::acquire( $auction_id ) ) {
			return;
		}

		try {
			$auction = Auction::get( $auction_id );
			if ( ! $auction ) {
				return;
			}

			$state = $auction->state();
			$setup = array( StateMachine::DRAFT, StateMachine::SCHEDULED, StateMachine::ACTIVE );

			if ( in_array( $state, $setup, true ) && 0 === BidRepository::count( $auction_id ) ) {
				if ( 'publish' !== $auction->post()->post_status ) {
					$target = StateMachine::DRAFT;
				} else {
					$target = time() < $auction->start() ? StateMachine::SCHEDULED : StateMachine::ACTIVE;
				}
				StateMachine::force( $auction_id, $target );
			}
		} finally {
			Lock::release( $auction_id );
		}

		$auction = Auction::get( $auction_id );
		if ( $auction ) {
			self::schedule_close( $auction );
			self::refresh( $auction );
		}
	}

	/**
	 * Five-minute sweep: opens and closes the auctions that are due.
	 */
	public static function sweep(): void {
		$now = time();
		$ids = get_posts(
			array(
				'post_type'      => Auction::POST_TYPE,
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => 100,
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Runs every five minutes from cron.
				'meta_query'     => array(
					'relation' => 'OR',
					array(
						'relation' => 'AND',
						array(
							'key'   => StateMachine::META_KEY,
							'value' => StateMachine::SCHEDULED,
						),
						array(
							'key'     => '_bidfx_start',
							'value'   => $now,
							'compare' => '<=',
							'type'    => 'NUMERIC',
						),
					),
					array(
						'relation' => 'AND',
						array(
							'key'   => StateMachine::META_KEY,
							'value' => StateMachine::ACTIVE,
						),
						array(
							'key'     => '_bidfx_end',
							'value'   => $now,
							'compare' => '<=',
							'type'    => 'NUMERIC',
						),
					),
					array(
						'relation' => 'AND',
						array(
							'key'   => StateMachine::META_KEY,
							'value' => StateMachine::AWAITING_PAYMENT,
						),
						array(
							'key'     => '_bidfx_payment_due',
							'value'   => $now,
							'compare' => '<=',
							'type'    => 'NUMERIC',
						),
					),
				),
			)
		);

		foreach ( $ids as $id ) {
			self::refresh_id( (int) $id );
		}
	}

	/**
	 * Removes the bids and the scheduled event of a deleted auction.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function on_delete( $post_id, $post ): void {
		if ( $post instanceof \WP_Post && Auction::POST_TYPE === $post->post_type ) {
			wp_clear_scheduled_hook( self::CLOSE_HOOK, array( (int) $post_id ) );
			BidRepository::delete_for_auction( (int) $post_id );
		}
	}

	/**
	 * A trashed auction stops: its closing event is removed.
	 *
	 * @param int $post_id Post ID.
	 */
	public function on_trash( $post_id ): void {
		if ( Auction::POST_TYPE === get_post_type( (int) $post_id ) ) {
			wp_clear_scheduled_hook( self::CLOSE_HOOK, array( (int) $post_id ) );
		}
	}
}
