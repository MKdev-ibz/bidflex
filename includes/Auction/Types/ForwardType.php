<?php
/**
 * Forward (classic) auction.
 *
 * @package Bidflex
 */

namespace Bidflex\Auction\Types;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Bids\BidRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Highest bid wins when the time is over, if it reaches the hidden reserve.
 */
final class ForwardType implements TypeInterface {

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'forward';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Forward auction', 'bidflex' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'The highest bid when the time is over wins.', 'bidflex' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function fields(): array {
		return array(
			'start_price'   => array(
				'label'    => __( 'Starting price', 'bidflex' ),
				'required' => true,
			),
			'min_step'      => array(
				'label'    => __( 'Minimum increment', 'bidflex' ),
				'required' => true,
				'help'     => __( 'Each new bid must beat the leading bid by at least this amount.', 'bidflex' ),
			),
			'reserve_price' => array(
				'label'    => __( 'Hidden reserve price', 'bidflex' ),
				'required' => false,
				'help'     => __( 'Optional. If the highest bid does not reach it, the item is not sold. Bidders never see this amount.', 'bidflex' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( array $data ): array {
		$errors = array();
		if ( empty( $data['start_price'] ) ) {
			$errors[] = __( 'The starting price must be greater than zero.', 'bidflex' );
		}
		if ( empty( $data['min_step'] ) ) {
			$errors[] = __( 'The minimum increment must be greater than zero.', 'bidflex' );
		}
		if ( ! empty( $data['reserve_price'] ) && ! empty( $data['start_price'] ) && $data['reserve_price'] < $data['start_price'] ) {
			$errors[] = __( 'The reserve price cannot be lower than the starting price.', 'bidflex' );
		}
		return $errors;
	}

	/**
	 * Lowest amount the next bid can have: the starting price for the first bid,
	 * then the leading bid plus the minimum increment.
	 *
	 * @param Auction     $auction Auction.
	 * @param object|null $leading Leading bid (null = no bids).
	 */
	public static function min_bid( Auction $auction, ?object $leading ): int {
		$min = $leading
			? (int) $leading->amount + max( 1, $auction->amount( 'min_step' ) )
			: max( 1, $auction->amount( 'start_price' ) );

		/**
		 * Filters the minimum next bid of a forward auction.
		 *
		 * @param int         $min     Minimum, in cents.
		 * @param Auction     $auction Auction.
		 * @param object|null $leading Leading bid.
		 */
		return (int) apply_filters( 'bidfx_min_bid', $min, $auction, $leading );
	}

	/**
	 * Public reserve status: '' (no reserve), 'met' or 'not_met'. Never the amount.
	 *
	 * @param Auction     $auction Auction.
	 * @param object|null $leading Leading bid.
	 */
	public static function reserve_status( Auction $auction, ?object $leading ): string {
		$reserve = $auction->amount( 'reserve_price' );
		if ( $reserve <= 0 ) {
			return '';
		}
		return ( $leading && (int) $leading->amount >= $reserve ) ? 'met' : 'not_met';
	}

	/**
	 * {@inheritDoc}
	 */
	public function close( Auction $auction ): array {
		$bid = BidRepository::leading( $auction->id(), 'DESC' );
		if ( ! $bid ) {
			return array(
				'state' => StateMachine::UNSOLD,
				'bid'   => null,
			);
		}

		$reserve = $auction->amount( 'reserve_price' );
		if ( $reserve > 0 && (int) $bid->amount < $reserve ) {
			return array(
				'state' => StateMachine::UNSOLD,
				'bid'   => null,
			);
		}

		return array(
			'state' => StateMachine::AWAITING_PAYMENT,
			'bid'   => $bid,
		);
	}
}
