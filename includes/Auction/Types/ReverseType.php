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
		}
		return $errors;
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
