<?php
/**
 * Emails sent along the auction lifecycle.
 *
 * @package Bidflex
 */

namespace Bidflex\Emails;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Bids\BidRepository;
use Bidflex\Dates;
use Bidflex\Money;
use Bidflex\Payments\PaymentService;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal set needed by the payment flow. Phase 6 adds the rest and the settings.
 */
final class Notifications {

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'bidfx_payment_started', array( $this, 'payment_started' ) );
		add_action( 'bidfx_payment_reminder_due', array( $this, 'payment_reminder' ) );
		add_action( 'bidfx_payment_expired', array( $this, 'payment_expired' ) );
		add_action( 'bidfx_payment_completed', array( $this, 'payment_completed' ) );
		add_action( 'bidfx_auction_closed', array( $this, 'closed_without_payment' ), 20, 2 );
		add_action( 'bidfx_bid_placed', array( $this, 'outbid' ), 10, 3 );
		add_action( 'bidfx_offer_chosen', array( $this, 'offer_chosen' ), 10, 2 );
		add_action( 'bidfx_offers_declined', array( $this, 'offers_declined' ) );
	}

	/**
	 * Reverse auction: the chosen provider and the others.
	 *
	 * @param int    $auction_id Auction ID.
	 * @param object $bid        Chosen offer.
	 */
	public function offer_chosen( $auction_id, $bid ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction || ! $bid ) {
			return;
		}
		$title  = $this->title( $auction );
		$winner = get_userdata( (int) $bid->user_id );

		if ( $winner instanceof \WP_User ) {
			Mailer::send(
				$winner->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'Your offer has been chosen: %s', 'bidflex' ), $title ),
				array(
					sprintf(
						/* translators: 1: user name, 2: auctioned item, 3: offer amount. */
						__( 'Hello %1$s, your offer for “%2$s” (%3$s) has been chosen.', 'bidflex' ),
						$winner->display_name,
						$title,
						Money::format( (int) $bid->amount )
					),
					__( 'We will contact you shortly to arrange the next steps.', 'bidflex' ),
				)
			);
		}

		foreach ( $this->participants( $auction, (int) $bid->user_id ) as $user ) {
			Mailer::send(
				$user->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'Your offer was not chosen: %s', 'bidflex' ), $title ),
				array(
					sprintf(
						/* translators: 1: user name, 2: auctioned item. */
						__( 'Hello %1$s, thank you for your offer for “%2$s”. This time another offer has been chosen.', 'bidflex' ),
						$user->display_name,
						$title
					),
				)
			);
		}
	}

	/**
	 * Reverse auction closed without choosing: every participant.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public function offers_declined( $auction_id ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction ) {
			return;
		}
		$title = $this->title( $auction );
		foreach ( $this->participants( $auction, 0 ) as $user ) {
			Mailer::send(
				$user->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'Auction closed: %s', 'bidflex' ), $title ),
				array(
					sprintf(
						/* translators: 1: user name, 2: auctioned item. */
						__( 'Hello %1$s, thank you for your offer for “%2$s”. The auction has been closed without choosing any offer.', 'bidflex' ),
						$user->display_name,
						$title
					),
				)
			);
		}
	}

	/**
	 * Users with a live bid or offer in an auction, except one.
	 *
	 * @param Auction $auction Auction.
	 * @param int     $except  User ID to leave out.
	 * @return \WP_User[]
	 */
	private function participants( Auction $auction, int $except ): array {
		$users = array();
		foreach ( BidRepository::for_auction( $auction->id() ) as $row ) {
			$uid = (int) $row->user_id;
			if ( $uid <= 0 || $uid === $except || isset( $users[ $uid ] ) || ! in_array( $row->status, BidRepository::LIVE_STATUSES, true ) ) {
				continue;
			}
			$user = get_userdata( $uid );
			if ( $user instanceof \WP_User ) {
				$users[ $uid ] = $user;
			}
		}
		return array_values( $users );
	}

	/**
	 * Previous leader of a forward auction: "you have been outbid".
	 *
	 * @param int         $auction_id Auction ID.
	 * @param object      $bid        New bid.
	 * @param object|null $previous   Bid that was leading before.
	 */
	public function outbid( $auction_id, $bid, $previous ): void {
		if ( ! $previous || ! $bid || (int) $previous->user_id === (int) $bid->user_id ) {
			return;
		}
		$auction = Auction::get( (int) $auction_id );
		$user    = get_userdata( (int) $previous->user_id );
		if ( ! $auction || ! $user instanceof \WP_User ) {
			return;
		}

		/**
		 * Whether to send the "you have been outbid" email.
		 *
		 * @param bool     $send    Send it.
		 * @param Auction  $auction Auction.
		 * @param \WP_User $user    Outbid user.
		 */
		if ( ! apply_filters( 'bidfx_send_outbid_email', true, $auction, $user ) ) {
			return;
		}

		$title = $this->title( $auction );
		$url   = get_permalink( $auction->host_id() );

		if ( 'reverse' === $auction->type() ) {
			Mailer::send(
				$user->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'There is a lower offer: %s', 'bidflex' ), $title ),
				array(
					sprintf(
						/* translators: 1: user name, 2: auctioned item, 3: lowest offer. */
						__( 'Hello %1$s, someone has sent a lower offer for “%2$s”. The lowest offer is now %3$s.', 'bidflex' ),
						$user->display_name,
						$title,
						Money::format( (int) $bid->amount )
					),
					sprintf(
						/* translators: %s: end date. */
						__( 'The auction ends on %s.', 'bidflex' ),
						Dates::format( $auction->end() )
					),
				),
				$url ? $url . '#bidfx-' . $auction->id() : '',
				__( 'Improve your offer', 'bidflex' )
			);
			return;
		}

		Mailer::send(
			$user->user_email,
			/* translators: %s: auctioned item. */
			sprintf( __( 'You have been outbid: %s', 'bidflex' ), $title ),
			array(
				sprintf(
					/* translators: 1: user name, 2: auctioned item, 3: new highest bid. */
					__( 'Hello %1$s, someone has placed a higher bid on “%2$s”. The highest bid is now %3$s.', 'bidflex' ),
					$user->display_name,
					$title,
					Money::format( (int) $bid->amount )
				),
				sprintf(
					/* translators: %s: end date. */
					__( 'The auction ends on %s.', 'bidflex' ),
					Dates::format( $auction->end() )
				),
			),
			$url ? $url . '#bidfx-' . $auction->id() : '',
			__( 'Bid again', 'bidflex' )
		);
	}

	/**
	 * Winner: "you won" with the payment link. Admin: auction finished.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public function payment_started( $auction_id ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction ) {
			return;
		}
		$title  = $this->title( $auction );
		$amount = Money::format( (int) $auction->meta( 'payment_amount' ) );
		$due    = Dates::format( (int) $auction->meta( 'payment_due' ) );
		$link   = PaymentService::pay_url( $auction );
		$winner = $this->winner( $auction );

		if ( $winner ) {
			$paragraphs = array(
				sprintf(
					/* translators: 1: user name, 2: auctioned item, 3: final price. */
					__( 'Hello %1$s, congratulations! You won the auction for “%2$s” for %3$s.', 'bidflex' ),
					$winner->display_name,
					$title,
					Money::format( $auction->amount( 'final_price' ) )
				),
			);
			if ( '' !== $link ) {
				$paragraphs[] = sprintf(
					/* translators: 1: amount, 2: deadline. */
					__( 'Please pay %1$s before %2$s. After that date the auction may be offered to someone else.', 'bidflex' ),
					$amount,
					$due
				);
				$paragraphs[] = __( 'You will need to log in with the account you used to bid.', 'bidflex' );
			} else {
				$paragraphs[] = __( 'We will contact you shortly to arrange the payment.', 'bidflex' );
			}
			Mailer::send(
				$winner->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'You won the auction: %s', 'bidflex' ), $title ),
				$paragraphs,
				$link,
				__( 'Pay now', 'bidflex' )
			);
		}

		$this->to_admin(
			$auction,
			/* translators: %s: auctioned item. */
			sprintf( __( 'Auction won: %s', 'bidflex' ), $title ),
			array(
				sprintf(
					/* translators: 1: auctioned item, 2: winner, 3: price. */
					__( 'The auction for “%1$s” was won by %2$s for %3$s.', 'bidflex' ),
					$title,
					$winner ? $winner->display_name . ' (' . $winner->user_email . ')' : '—',
					Money::format( $auction->amount( 'final_price' ) )
				),
				sprintf(
					/* translators: 1: payment method, 2: deadline. */
					__( 'Payment method: %1$s. Deadline: %2$s.', 'bidflex' ),
					PaymentService::gateway_for( $auction )->label(),
					$due
				),
			)
		);
	}

	/**
	 * Winner: payment reminder.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public function payment_reminder( $auction_id ): void {
		$auction = Auction::get( (int) $auction_id );
		$winner  = $auction ? $this->winner( $auction ) : null;
		if ( ! $auction || ! $winner ) {
			return;
		}
		$title = $this->title( $auction );
		Mailer::send(
			$winner->user_email,
			/* translators: %s: auctioned item. */
			sprintf( __( 'Reminder: payment pending for %s', 'bidflex' ), $title ),
			array(
				sprintf(
					/* translators: 1: auctioned item, 2: amount, 3: deadline. */
					__( 'The payment for “%1$s” (%2$s) is still pending. The deadline is %3$s.', 'bidflex' ),
					$title,
					Money::format( (int) $auction->meta( 'payment_amount' ) ),
					Dates::format( (int) $auction->meta( 'payment_due' ) )
				),
			),
			PaymentService::pay_url( $auction ),
			__( 'Pay now', 'bidflex' )
		);
	}

	/**
	 * Winner and admin: the deadline expired.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public function payment_expired( $auction_id ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction ) {
			return;
		}
		$title  = $this->title( $auction );
		$winner = $this->winner( $auction );
		if ( $winner ) {
			Mailer::send(
				$winner->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'Payment deadline expired: %s', 'bidflex' ), $title ),
				array(
					/* translators: %s: auctioned item. */
					sprintf( __( 'The deadline to pay for “%s” has expired. If you think this is a mistake, please contact us.', 'bidflex' ), $title ),
				)
			);
		}
		$this->to_admin(
			$auction,
			/* translators: %s: auctioned item. */
			sprintf( __( 'Payment not received: %s', 'bidflex' ), $title ),
			array(
				/* translators: %s: auctioned item. */
				sprintf( __( 'The winner of “%s” did not pay in time. You can give them a new deadline, relaunch the auction or close it from the auction screen.', 'bidflex' ), $title ),
			)
		);
	}

	/**
	 * Winner and admin: payment received.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public function payment_completed( $auction_id ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction ) {
			return;
		}
		$title  = $this->title( $auction );
		$amount = Money::format( (int) $auction->meta( 'payment_amount' ) );
		$winner = $this->winner( $auction );
		if ( $winner ) {
			Mailer::send(
				$winner->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'Payment received: %s', 'bidflex' ), $title ),
				array(
					/* translators: 1: amount, 2: auctioned item. */
					sprintf( __( 'We have received your payment of %1$s for “%2$s”. Thank you!', 'bidflex' ), $amount, $title ),
				)
			);
		}
		$this->to_admin(
			$auction,
			/* translators: %s: auctioned item. */
			sprintf( __( 'Payment received: %s', 'bidflex' ), $title ),
			array(
				/* translators: 1: amount, 2: auctioned item. */
				sprintf( __( 'The winner has paid %1$s for “%2$s”.', 'bidflex' ), $amount, $title ),
			)
		);
	}

	/**
	 * Admin: auction finished without a payment (unsold or pending choice).
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $state      New state.
	 */
	public function closed_without_payment( $auction_id, $state ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction || ! in_array( $state, array( StateMachine::UNSOLD, StateMachine::PENDING_CHOICE ), true ) ) {
			return;
		}
		$title = $this->title( $auction );
		$text  = StateMachine::PENDING_CHOICE === $state
			/* translators: %s: auctioned item. */
			? sprintf( __( 'The reverse auction for “%s” has ended. Choose the winning offer from the auction screen.', 'bidflex' ), $title )
			/* translators: %s: auctioned item. */
			: sprintf( __( 'The auction for “%s” ended without a buyer.', 'bidflex' ), $title );

		$this->to_admin(
			$auction,
			/* translators: %s: auctioned item. */
			sprintf( __( 'Auction ended: %s', 'bidflex' ), $title ),
			array( $text )
		);
	}

	/**
	 * Sends an email to the site admin with a link to the auction.
	 *
	 * @param Auction  $auction    Auction.
	 * @param string   $subject    Subject.
	 * @param string[] $paragraphs Paragraphs.
	 */
	private function to_admin( Auction $auction, string $subject, array $paragraphs ): void {
		Mailer::send(
			(string) get_option( 'admin_email' ),
			$subject,
			$paragraphs,
			admin_url( 'post.php?post=' . $auction->id() . '&action=edit' ),
			__( 'View auction', 'bidflex' )
		);
	}

	/**
	 * Title of the auctioned post.
	 *
	 * @param Auction $auction Auction.
	 */
	private function title( Auction $auction ): string {
		return wp_specialchars_decode( get_the_title( $auction->host_id() ), ENT_QUOTES );
	}

	/**
	 * Winner user.
	 *
	 * @param Auction $auction Auction.
	 */
	private function winner( Auction $auction ): ?\WP_User {
		$user = get_userdata( (int) $auction->meta( 'winner_user_id' ) );
		return $user instanceof \WP_User ? $user : null;
	}
}
