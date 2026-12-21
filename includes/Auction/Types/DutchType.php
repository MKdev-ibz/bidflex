<?php
/**
 * Dutch (descending price) auction.
 *
 * @package Bidflex
 */

namespace Bidflex\Auction\Types;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;

defined( 'ABSPATH' ) || exit;

/**
 * The price drops step by step from the initial price to the minimum;
 * the first person who accepts the current price wins.
 *
 * Steps = floor(duration / interval). The last step is exactly the minimum price.
 * Example: 1000 → 400 in 60 min every 10 min = 1000, 880, 760, 640, 520, 400.
 */
final class DutchType implements TypeInterface {

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'dutch';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Dutch auction', 'bidflex' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'The price drops at regular intervals; the first person who accepts the current price wins.', 'bidflex' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function fields(): array {
		return array(
			'start_price' => array(
				'label'    => __( 'Initial price', 'bidflex' ),
				'required' => true,
			),
			'floor_price' => array(
				'label'    => __( 'Minimum price', 'bidflex' ),
				'required' => true,
				'help'     => __( 'The price reached in the last step. It never goes below this amount.', 'bidflex' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( array $data ): array {
		$errors = array();
		$start  = (int) ( $data['start_price'] ?? 0 );
		$floor  = $data['floor_price'] ?? null;

		if ( $start <= 0 ) {
			$errors[] = __( 'The initial price must be greater than zero.', 'bidflex' );
		}
		if ( null === $floor ) {
			$errors[] = __( 'Enter the minimum price.', 'bidflex' );
		} elseif ( $start > 0 && (int) $floor >= $start ) {
			$errors[] = __( 'The minimum price must be lower than the initial price.', 'bidflex' );
		}

		if ( ! empty( $data['start'] ) && ! empty( $data['end'] ) && $data['end'] > $data['start'] ) {
			$steps = self::steps( (int) $data['start'], (int) $data['end'], (int) $data['interval'] );
			if ( $steps < 2 ) {
				$errors[] = sprintf(
					/* translators: %d: interval in minutes. */
					__( 'The auction must last at least two price steps (the interval is %d minutes).', 'bidflex' ),
					(int) round( (int) $data['interval'] / MINUTE_IN_SECONDS )
				);
			}
		}

		return $errors;
	}

	/**
	 * {@inheritDoc}
	 */
	public function close( Auction $auction ): array {
		// Nobody accepted any price before the end.
		return array(
			'state' => StateMachine::UNSOLD,
			'bid'   => null,
		);
	}

	/**
	 * Number of different prices.
	 *
	 * @param int $start    Start timestamp.
	 * @param int $end      End timestamp.
	 * @param int $interval Seconds between drops.
	 */
	public static function steps( int $start, int $end, int $interval ): int {
		return $interval > 0 ? intdiv( max( 0, $end - $start ), $interval ) : 0;
	}

	/**
	 * Price of step $n (0-based). Drops are rounded down to the cent, so the last
	 * step is forced to the minimum price and the price never goes below it.
	 *
	 * @param int $n           Step.
	 * @param int $steps       Total steps (>= 2).
	 * @param int $start_price Initial price (cents).
	 * @param int $floor_price Minimum price (cents).
	 */
	public static function price_for_step( int $n, int $steps, int $start_price, int $floor_price ): int {
		$drops = $steps - 1;
		if ( $n >= $drops ) {
			return $floor_price;
		}
		$unit = \Bidflex\Money::unit();
		$drop = intdiv( $start_price - $floor_price, $drops * $unit ) * $unit;
		return max( $floor_price, $start_price - $drop * max( 0, $n ) );
	}

	/**
	 * Price schedule of an auction.
	 *
	 * @param int $start       Start timestamp.
	 * @param int $end         End timestamp.
	 * @param int $interval    Seconds between drops.
	 * @param int $start_price Initial price (cents).
	 * @param int $floor_price Minimum price (cents).
	 * @return array<int,array{time:int,price:int}> One row per step.
	 */
	public static function schedule( int $start, int $end, int $interval, int $start_price, int $floor_price ): array {
		$steps = self::steps( $start, $end, $interval );
		if ( $steps < 2 ) {
			return array();
		}
		$rows = array();
		for ( $n = 0; $n < $steps; $n++ ) {
			$rows[] = array(
				'time'  => $start + $n * $interval,
				'price' => self::price_for_step( $n, $steps, $start_price, $floor_price ),
			);
		}
		return $rows;
	}

	/**
	 * Price at a given moment.
	 *
	 * @param Auction $auction Auction.
	 * @param int     $now     Timestamp.
	 */
	public static function price_at( Auction $auction, int $now ): int {
		$steps = self::steps( $auction->start(), $auction->end(), $auction->interval() );
		$start = $auction->amount( 'start_price' );
		if ( $steps < 2 || $now < $auction->start() ) {
			return $start;
		}
		$n = intdiv( $now - $auction->start(), $auction->interval() );
		return self::price_for_step( $n, $steps, $start, $auction->amount( 'floor_price' ) );
	}
}
