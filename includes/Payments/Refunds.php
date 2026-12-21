<?php
/**
 * Payments received for an auction and their refunds.
 *
 * @package Bidflex
 */

namespace Bidflex\Payments;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps track of what was paid and what was given back. Totals are cumulative,
 * so the same refund can be reported many times (button + webhook) safely.
 */
final class Refunds {

	/**
	 * Notes down a payment that was accepted. Call it under the auction lock.
	 *
	 * @param Auction $auction   Auction, as it was waiting for the payment.
	 * @param string  $reference Payment reference (order, session, "manual:<user>").
	 */
	public static function note_payment( Auction $auction, string $reference ): void {
		$list = self::payments( $auction );
		// The same person can mark the deposit and the rest by hand: the number tells them apart.
		if ( '' === $reference || str_starts_with( $reference, 'manual:' ) ) {
			$reference = ( '' === $reference ? 'manual' : $reference ) . '#' . ( count( $list ) + 1 );
		}
		$list[] = array(
			'id'       => $reference,
			'amount'   => (int) $auction->meta( 'payment_amount' ),
			'time'     => time(),
			'refunded' => 0,
		);
		update_post_meta( $auction->id(), '_bidfx_payments', $list );
	}

	/**
	 * Accepted payments of an auction, oldest first. Auctions paid before
	 * version 0.2.0 only kept the references: the amounts are worked out.
	 *
	 * @param Auction $auction Auction.
	 * @return array<int,array{id:string,amount:int,time:int,refunded:int}>
	 */
	public static function payments( Auction $auction ): array {
		$list = $auction->meta( 'payments' );
		if ( is_array( $list ) ) {
			return $list;
		}

		$refs = array_values( array_filter( (array) $auction->meta( 'paid_refs' ) ) );
		$ref  = (string) $auction->meta( 'paid_ref' );
		if ( '' !== $ref && ! in_array( $ref, $refs, true ) ) {
			$refs[] = $ref;
		}

		// Waiting for the rest: the amount noted is the one still to be paid.
		$charged = (int) $auction->meta( 'payment_amount' );
		$last    = StateMachine::PAID === $auction->state() ? count( $refs ) - 1 : -1;
		$list    = array();
		foreach ( $refs as $i => $ref ) {
			$list[] = array(
				'id'       => $ref,
				// The one before the last is a deposit: what the last one did not cover.
				'amount'   => $last === $i ? $charged : max( 0, $auction->amount( 'final_price' ) - $charged ),
				'time'     => (int) $auction->meta( 'paid_at' ),
				'refunded' => 0,
			);
		}
		return $list;
	}

	/**
	 * Notes how much of a payment has been given back so far.
	 *
	 * When nothing is left of any payment, a paid auction becomes "refunded".
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $payment_id Payment ID (see payments()) or reference of an unexpected payment.
	 * @param int    $total      Total refunded so far, in cents.
	 * @return string PaymentService::SETTLED, DUPLICATE (nothing new), BUSY (try again) or UNEXPECTED (unknown payment).
	 */
	public static function set_refunded( int $auction_id, string $payment_id, int $total ): string {
		if ( ! Lock::acquire( $auction_id ) ) {
			return PaymentService::BUSY;
		}
		try {
			clean_post_cache( $auction_id );
			$auction = Auction::get( $auction_id );
			if ( ! $auction ) {
				return PaymentService::UNEXPECTED;
			}

			$expected = true;
			$list     = self::payments( $auction );
			$row      = array_search( $payment_id, array_column( $list, 'id' ), true );
			if ( false === $row ) {
				$expected = false;
				$list     = array_values( array_filter( (array) $auction->meta( 'unexpected_payments' ), 'is_array' ) );
				$row      = array_search( $payment_id, array_column( $list, 'ref' ), true );
			}
			if ( false === $row ) {
				return PaymentService::UNEXPECTED;
			}

			$before = (int) ( $list[ $row ]['refunded'] ?? 0 );
			$total  = min( $total, (int) $list[ $row ]['amount'] );
			if ( $total <= $before ) {
				return PaymentService::DUPLICATE;
			}
			$list[ $row ]['refunded'] = $total;
			update_post_meta( $auction_id, $expected ? '_bidfx_payments' : '_bidfx_unexpected_payments', $list );

			$full = $expected && array() === array_filter( $list, static fn( $p ) => (int) $p['refunded'] < (int) $p['amount'] );
			if ( $full && StateMachine::PAID === $auction->state() ) {
				StateMachine::transition( $auction_id, StateMachine::PAID, StateMachine::REFUNDED );
			}
		} finally {
			Lock::release( $auction_id );
		}

		if ( $expected ) {
			/**
			 * Fires when money of an accepted payment is given back.
			 *
			 * @param int  $auction_id Auction ID.
			 * @param int  $amount     Amount refunded now, in cents.
			 * @param bool $full       Whether nothing is left to refund.
			 */
			do_action( 'bidfx_payment_refunded', $auction_id, $total - $before, $full );
		}
		return PaymentService::SETTLED;
	}
}
