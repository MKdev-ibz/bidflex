<?php
/**
 * Reverse auction.
 *
 * @package Bidflex
 */

namespace Bidflex\Auction\Types;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Bids\BidRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Providers make offers that go down; the admin chooses the winner when the time is over.
 */
final class ReverseType implements TypeInterface {

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'reverse';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Reverse auction', 'bidflex' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Providers make lower and lower offers; when the time is over you choose the offer you prefer.', 'bidflex' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function fields(): array {
		return array(
			'start_price' => array(
				'label'    => __( 'Maximum budget', 'bidflex' ),
				'required' => false,
				'help'     => __( 'Optional. Offers above this amount are not accepted.', 'bidflex' ),
			),
			'min_step'    => array(
				'label'    => __( 'Minimum decrement', 'bidflex' ),
				'required' => true,
				'help'     => __( 'Each new offer must be lower than the lowest one by at least this amount.', 'bidflex' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( array $data ): array {
		$errors = array();
		if ( empty( $data['min_step'] ) ) {
			$errors[] = __( 'The minimum decrement must be greater than zero.', 'bidflex' );
		} elseif ( ! empty( $data['start_price'] ) && $data['min_step'] >= $data['start_price'] ) {
			$errors[] = __( 'The minimum decrement must be lower than the maximum budget.', 'bidflex' );
		}
		return $errors;
	}

	/**
	 * Highest amount the next offer can have: the budget for the first offer
	 * (null = no limit), then the lowest offer minus the minimum decrement.
	 * 0 means no lower offer is possible any more.
	 *
	 * @param Auction     $auction Auction.
	 * @param object|null $leading Lowest offer (null = no offers).
	 */
	public static function max_offer( Auction $auction, ?object $leading ): ?int {
		if ( $leading ) {
			$max = max( 0, (int) $leading->amount - max( 1, $auction->amount( 'min_step' ) ) );
		} else {
			$budget = $auction->amount( 'start_price' );
			$max    = $budget > 0 ? $budget : null;
		}

		/**
		 * Filters the maximum next offer of a reverse auction (null = no limit).
		 *
		 * @param int|null    $max     Maximum, in cents.
		 * @param Auction     $auction Auction.
		 * @param object|null $leading Lowest offer.
		 */
		$max = apply_filters( 'bidfx_max_offer', $max, $auction, $leading );
		return null === $max ? null : (int) $max;
	}

	/**
	 * Best (lowest, which is also the latest) live offer of each provider, lowest first.
	 *
	 * @param int $auction_id Auction ID.
	 * @return object[]
	 */
	public static function best_per_provider( int $auction_id ): array {
		$best = array();
		foreach ( BidRepository::for_auction( $auction_id ) as $bid ) {
			if ( ! in_array( $bid->status, BidRepository::LIVE_STATUSES, true ) ) {
				continue;
			}
			$key = (int) $bid->user_id > 0 ? 'u' . $bid->user_id : 'b' . $bid->id;
			if ( ! isset( $best[ $key ] ) || (int) $bid->amount < (int) $best[ $key ]->amount ) {
				$best[ $key ] = $bid;
			}
		}
		$best = array_values( $best );
		usort(
			$best,
			static fn( $a, $b ) => array( (int) $a->amount, $a->created_at ) <=> array( (int) $b->amount, $b->created_at )
		);
		return $best;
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
