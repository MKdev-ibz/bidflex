<?php
/**
 * Personal data: WordPress exporter and eraser, deleted users, privacy policy text.
 *
 * @package Bidflex
 */

namespace Bidflex;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Bids\BidRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The only personal data the plugin stores is the link between a bid and its
 * WordPress user (plus the comment of an offer). Names and emails are always
 * read from the user account.
 */
final class Privacy {

	const PER_PAGE = 100;

	/**
	 * States in which the user still has something pending with the organiser:
	 * their bids are kept until it is resolved.
	 */
	const PENDING_STATES = array( StateMachine::SCHEDULED, StateMachine::ACTIVE, StateMachine::AWAITING_PAYMENT, StateMachine::PAYMENT_EXPIRED, StateMachine::PENDING_CHOICE );

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
		add_action( 'deleted_user', array( $this, 'on_user_deleted' ) );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
	}

	/**
	 * Registers the exporter.
	 *
	 * @param array<string,array<string,mixed>> $exporters Exporters.
	 * @return array<string,array<string,mixed>>
	 */
	public function add_exporter( $exporters ) {
		$exporters['bidflex'] = array(
			'exporter_friendly_name' => __( 'Bidflex bids and offers', 'bidflex' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param array<string,array<string,mixed>> $erasers Erasers.
	 * @return array<string,array<string,mixed>>
	 */
	public function add_eraser( $erasers ) {
		$erasers['bidflex'] = array(
			'eraser_friendly_name' => __( 'Bidflex bids and offers', 'bidflex' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Exports the bids and offers of a user.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (from 1).
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public function export( $email, $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$page  = max( 1, (int) $page );
		$bids  = BidRepository::for_user( $user->ID, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$items = array();

		foreach ( $bids as $bid ) {
			$auction = Auction::get( (int) $bid->auction_id );
			$host    = $auction ? get_post( $auction->host_id() ) : null;
			$handler = $auction ? $auction->handler() : null;
			$data    = array(
				array(
					'name'  => __( 'Auction', 'bidflex' ),
					'value' => $host ? get_the_title( $host ) : '#' . (int) $bid->auction_id,
				),
				array(
					'name'  => __( 'Auction type', 'bidflex' ),
					'value' => $handler ? $handler->label() : '',
				),
				array(
					'name'  => __( 'Amount', 'bidflex' ),
					'value' => Money::format( (int) $bid->amount ),
				),
				array(
					'name'  => __( 'Date', 'bidflex' ),
					'value' => Dates::format( (int) strtotime( $bid->created_at . ' UTC' ) ),
				),
				array(
					'name'  => __( 'Status', 'bidflex' ),
					'value' => (string) $bid->status,
				),
			);
			if ( '' !== (string) $bid->note ) {
				$data[] = array(
					'name'  => __( 'Comment', 'bidflex' ),
					'value' => (string) $bid->note,
				);
			}
			$items[] = array(
				'group_id'    => 'bidflex-bids',
				'group_label' => __( 'Auction bids and offers', 'bidflex' ),
				'item_id'     => 'bidflex-bid-' . (int) $bid->id,
				'data'        => $data,
			);
		}

		// The watch list goes with the first page.
		if ( 1 === $page ) {
			foreach ( Watchlist::ids( $user->ID ) as $auction_id ) {
				$auction = Auction::get( $auction_id );
				$host    = $auction ? get_post( $auction->host_id() ) : null;
				$items[] = array(
					'group_id'    => 'bidflex-watch',
					'group_label' => __( 'Auctions followed', 'bidflex' ),
					'item_id'     => 'bidflex-watch-' . $auction_id,
					'data'        => array(
						array(
							'name'  => __( 'Auction', 'bidflex' ),
							'value' => $host ? get_the_title( $host ) : '#' . $auction_id,
						),
					),
				);
			}
		}

		return array(
			'data' => $items,
			'done' => count( $bids ) < self::PER_PAGE,
		);
	}

	/**
	 * Anonymises the bids and offers of a user (the amounts stay). Bids in auctions
	 * that are still running or pending payment or choice are kept until they end.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (unused: anonymised rows leave the result set).
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public function erase( $email, $page = 1 ): array {
		unset( $page );
		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);

		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return $result;
		}

		$retained = array();
		$offset   = 0;
		do {
			$bids = BidRepository::for_user( $user->ID, self::PER_PAGE, $offset );
			foreach ( $bids as $bid ) {
				$state = (string) get_post_meta( (int) $bid->auction_id, StateMachine::META_KEY, true );
				if ( in_array( $state, self::PENDING_STATES, true ) && 'void' !== $bid->status ) {
					$retained[ (int) $bid->auction_id ] = true;
					++$offset;
					continue;
				}
				BidRepository::anonymize( (int) $bid->id );
				$result['items_removed'] = true;
			}
		} while ( count( $bids ) === self::PER_PAGE );

		// Auctions they won and that are over no longer point to them.
		$this->forget_winner( $user->ID );

		if ( Watchlist::ids( $user->ID ) ) {
			delete_user_option( $user->ID, Watchlist::OPTION );
			$result['items_removed'] = true;
		}

		if ( $retained ) {
			$result['items_retained'] = true;
			$result['messages'][]     = sprintf(
				/* translators: %d: number of auctions. */
				_n(
					'Bids in %d auction were kept because the auction is still running or pending payment or a decision. Erase them again when it is over.',
					'Bids in %d auctions were kept because the auctions are still running or pending payment or a decision. Erase them again when they are over.',
					count( $retained ),
					'bidflex'
				),
				count( $retained )
			);
		}

		return $result;
	}

	/**
	 * A deleted WordPress user: all their bids are anonymised.
	 *
	 * @param int $user_id User ID.
	 */
	public function on_user_deleted( $user_id ): void {
		$user_id = (int) $user_id;

		// They won and had not paid yet: nobody can pay any more, so the wait
		// ends now and the administration is told (instead of waiting for the deadline).
		foreach ( $this->won_by( $user_id ) as $auction_id ) {
			$auction = Auction::get( $auction_id );
			if ( $auction && StateMachine::AWAITING_PAYMENT === $auction->state() ) {
				Payments\PaymentService::expire( $auction, 'winner_deleted' );
			}
		}

		do {
			$bids = BidRepository::for_user( $user_id, self::PER_PAGE );
			foreach ( $bids as $bid ) {
				BidRepository::anonymize( (int) $bid->id );
			}
		} while ( count( $bids ) === self::PER_PAGE );
		$this->forget_winner( $user_id, true );
	}

	/**
	 * Removes the winner user ID from finished auctions (the amount stays).
	 *
	 * @param int  $user_id User ID.
	 * @param bool $all     Also in auctions that are not finished.
	 */
	private function forget_winner( int $user_id, bool $all = false ): void {
		foreach ( $this->won_by( $user_id ) as $id ) {
			$state = (string) get_post_meta( $id, StateMachine::META_KEY, true );
			if ( $all || ! in_array( $state, self::PENDING_STATES, true ) ) {
				update_post_meta( $id, '_bidfx_winner_user_id', 0 );
			}
		}
	}

	/**
	 * Auctions won by a user.
	 *
	 * @param int $user_id User ID.
	 * @return int[]
	 */
	private function won_by( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'      => Auction::POST_TYPE,
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Only on erasure requests.
				'meta_key'       => '_bidfx_winner_user_id',
				'meta_value'     => $user_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Only on erasure requests.
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Suggested text for the privacy policy (a factual description of what the
	 * plugin stores; the legal wording is up to the site owner).
	 */
	public function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p class="privacy-policy-tutorial">' . esc_html__( 'This is a description of the data Bidflex stores. Adapt it to your site: the legal wording is your responsibility.', 'bidflex' ) . '</p>';
		$text .= '<p>' . esc_html__( 'When you bid or send an offer in an auction, we store the amount, the date and time, your user account and, in offers, the comment you write. Other visitors only see the amounts, without names (“Bidder 1”, “Provider 2”…); offer comments are only seen by the site administration. We do not store your IP address.', 'bidflex' ) . '</p>';
		$text .= '<p>' . esc_html__( 'If you win, your name and email are used to contact you and, if you pay online, to create the order or the payment session.', 'bidflex' ) . '</p>';
		$text .= '<p>' . esc_html__( 'You can ask for a copy of these data or for them to be erased. On erasure your bids are kept as anonymous amounts, so that the auction history remains correct; bids in auctions that are still running or pending payment are kept until they end.', 'bidflex' ) . '</p>';
		wp_add_privacy_policy_content( 'Bidflex', wp_kses_post( $text ) );
	}
}
