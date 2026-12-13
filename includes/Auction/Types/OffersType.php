<?php
/**
 * Open offers (request for quotes).
 *
 * @package Bidflex
 */

namespace Bidflex\Auction\Types;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Bids\BidRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Providers send one or more sealed offers with their conditions;
 * when the time is over the admin chooses any of them.
 */
final class OffersType implements TypeInterface {

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'offers';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Open offers', 'bidflex' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Providers send one or more sealed offers with their conditions; when the time is over you choose the one you prefer.', 'bidflex' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function fields(): array {
		return array(
			'start_price' => array(
				'label'    => __( 'Maximum budget', 'bidflex' ),
				'required' => false,
				'help'     => __( 'Optional. Offers above this amount are not accepted. Providers see it.', 'bidflex' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( array $data ): array {
		return array();
	}

	/**
	 * How many offers one provider can send to one auction.
	 *
	 * @param Auction $auction Auction.
	 */
	public static function max_per_provider( Auction $auction ): int {
		/**
		 * Filters how many offers one provider can send to an open-offers auction.
		 *
		 * @param int     $max     Maximum (0 = no limit).
		 * @param Auction $auction Auction.
		 */
		return max( 0, (int) apply_filters( 'bidfx_max_offers_per_provider', 5, $auction ) );
	}

	/**
	 * Live offers of a user in an auction, newest first.
	 *
	 * @param int $auction_id Auction ID.
	 * @param int $user_id    User ID.
	 * @return object[]
	 */
	public static function offers_of( int $auction_id, int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		return array_values(
			array_filter(
				BidRepository::for_auction( $auction_id ),
				static fn( $bid ) => (int) $bid->user_id === $user_id && in_array( $bid->status, BidRepository::LIVE_STATUSES, true )
			)
		);
	}

	/**
	 * All live offers, lowest first (for the admin).
	 *
	 * @param int $auction_id Auction ID.
	 * @return object[]
	 */
	public static function all_offers( int $auction_id ): array {
		$offers = array_values(
			array_filter(
				BidRepository::for_auction( $auction_id ),
				static fn( $bid ) => in_array( $bid->status, BidRepository::LIVE_STATUSES, true )
			)
		);
		usort(
			$offers,
			static fn( $a, $b ) => array( (int) $a->amount, $a->created_at ) <=> array( (int) $b->amount, $b->created_at )
		);
		return $offers;
	}

	/**
	 * {@inheritDoc}
	 */
	public function close( Auction $auction ): array {
		return array(
			'state' => BidRepository::count( $auction->id() ) > 0 ? StateMachine::PENDING_CHOICE : StateMachine::UNSOLD,
			'bid'   => null,
		);
	}
}
