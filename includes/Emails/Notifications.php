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
use Bidflex\Bids\Permissions;
use Bidflex\Dates;
use Bidflex\Money;
use Bidflex\Payments\PaymentService;
use Bidflex\Scheduler;
use Bidflex\Watchlist;

defined( 'ABSPATH' ) || exit;

/**
 * Every email of the auction lifecycle. Each one has an ID (see Catalog) and can be turned off in the settings.
 */
final class Notifications {

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'bidfx_payment_started', array( $this, 'payment_started' ) );
		add_action( 'bidfx_payment_reminder_due', array( $this, 'payment_reminder' ) );
		add_action( 'bidfx_payment_expired', array( $this, 'payment_expired' ), 10, 2 );
		add_action( 'bidfx_payment_completed', array( $this, 'payment_completed' ) );
		add_action( 'bidfx_payment_refunded', array( $this, 'payment_refunded' ), 10, 2 );
		add_action( 'bidfx_unexpected_payment', array( $this, 'unexpected_payment' ), 10, 2 );
		add_action( 'bidfx_auction_closed', array( $this, 'closed_without_payment' ), 20, 3 );
		add_action( 'bidfx_bid_placed', array( $this, 'outbid' ), 10, 3 );
		add_action( 'bidfx_offer_chosen', array( $this, 'offer_chosen' ), 10, 2 );
		add_action( 'bidfx_offers_declined', array( $this, 'offers_declined' ) );
		add_action( 'bidfx_auction_closed', array( $this, 'forward_lost' ), 20, 3 );
		add_action( Scheduler::ENDING_HOOK, array( $this, 'ending_soon' ) );
		add_action( 'bidfx_state_changed', array( $this, 'started' ), 10, 3 );
	}

	/**
	 * Forward auction: everyone who bid and did not win.
	 *
	 * @param int         $auction_id Auction ID.
	 * @param string      $state      New state.
	 * @param object|null $bid        Winning bid, if any.
	 */
	public function forward_lost( $auction_id, $state, $bid = null ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction || 'forward' !== $auction->type() || ! in_array( $state, array( StateMachine::AWAITING_PAYMENT, StateMachine::UNSOLD ), true ) ) {
			return;
		}
		$title  = $this->title( $auction );
		$winner = $bid ? (int) $bid->user_id : 0;

		foreach ( $this->participants( $auction, $winner ) as $user ) {
			Mailer::send_email(
				'lost',
				$user->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'The auction has ended: %s', 'bidflex' ), $title ),
				array(
					$bid
						? sprintf(
							/* translators: 1: user name, 2: auctioned item, 3: winning bid. */
							__( 'Hello %1$s, the auction for “%2$s” has ended. This time another bid won (%3$s). Thank you for taking part.', 'bidflex' ),
							$user->display_name,
							$title,
							Money::format( (int) $bid->amount )
						)
						: sprintf(
							/* translators: 1: user name, 2: auctioned item. */
							__( 'Hello %1$s, the auction for “%2$s” has ended without a sale because the reserve price was not reached. Thank you for taking part.', 'bidflex' ),
							$user->display_name,
							$title
						),
				),
				auction: $auction
			);
		}
	}

	/**
	 * Everyone who has bid or sent an offer: the auction ends soon. Sent once.
	 *
	 * @param int $auction_id Auction ID.
	 */
	public function ending_soon( $auction_id ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction || 'dutch' === $auction->type() || StateMachine::ACTIVE !== $auction->state()
			|| 'publish' !== $auction->post()->post_status || $auction->end() <= time() || $auction->meta( 'ending_soon_sent' ) ) {
			return;
		}
		update_post_meta( $auction->id(), '_bidfx_ending_soon_sent', time() );

		$title  = $this->title( $auction );
		$url    = get_permalink( $auction->host_id() );
		$offers = Permissions::is_offer_type( $auction->type() );

		foreach ( $this->with_followers( $auction, $this->participants( $auction, 0 ) ) as $user ) {
			Mailer::send_email(
				'ending_soon',
				$user->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'The auction ends soon: %s', 'bidflex' ), $title ),
				array(
					sprintf(
						/* translators: 1: user name, 2: auctioned item, 3: end date. */
						__( 'Hello %1$s, the auction for “%2$s” ends on %3$s.', 'bidflex' ),
						$user->display_name,
						$title,
						Dates::format( $auction->end() )
					),
					$offers
						? __( 'If you want to improve or add an offer, this is the moment.', 'bidflex' )
						: __( 'If you want to bid again, this is the moment.', 'bidflex' ),
				),
				$url ? $url . '#bidfx-' . $auction->id() : '',
				__( 'View auction', 'bidflex' ),
				auction: $auction
			);
		}
	}

	/**
	 * Followers of a scheduled auction: it has started. Sent once.
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $from       Previous state.
	 * @param string $to         New state.
	 */
	public function started( $auction_id, $from, $to ): void {
		// Moved back to scheduled (new start date): it may be announced again.
		if ( StateMachine::SCHEDULED === $to ) {
			delete_post_meta( (int) $auction_id, '_bidfx_started_sent' );
			return;
		}
		if ( StateMachine::SCHEDULED !== $from || StateMachine::ACTIVE !== $to ) {
			return;
		}
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction || 'publish' !== $auction->post()->post_status || $auction->end() <= time() || $auction->meta( 'started_sent' ) ) {
			return;
		}
		update_post_meta( $auction->id(), '_bidfx_started_sent', time() );

		$title = $this->title( $auction );
		$url   = get_permalink( $auction->host_id() );
		foreach ( $this->with_followers( $auction, array() ) as $user ) {
			Mailer::send_email(
				'started',
				$user->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'The auction has started: %s', 'bidflex' ), $title ),
				array(
					sprintf(
						/* translators: 1: user name, 2: auctioned item, 3: end date. */
						__( 'Hello %1$s, the auction for “%2$s” you follow has started. It ends on %3$s.', 'bidflex' ),
						$user->display_name,
						$title,
						Dates::format( $auction->end() )
					),
					__( 'You receive this email because you follow this auction. You can stop following it from the auction page.', 'bidflex' ),
				),
				$url ? $url . '#bidfx-' . $auction->id() : '',
				__( 'View auction', 'bidflex' ),
				auction: $auction
			);
		}
	}

	/**
	 * Adds the followers of an auction to a list of users, without repeating anyone.
	 * Owners of the auction are left out: they cannot take part.
	 *
	 * @param Auction    $auction Auction.
	 * @param \WP_User[] $users   Users.
	 * @return \WP_User[]
	 */
	private function with_followers( Auction $auction, array $users ): array {
		$out = array();
		foreach ( $users as $user ) {
			$out[ $user->ID ] = $user;
		}
		foreach ( Watchlist::followers( $auction->id() ) as $uid ) {
			if ( isset( $out[ $uid ] ) || Permissions::is_owner( $auction, $uid ) ) {
				continue;
			}
			$user = get_userdata( $uid );
			if ( $user instanceof \WP_User ) {
				$out[ $uid ] = $user;
			}
		}
		return array_values( $out );
	}

	/**
	 * Winning offer (chosen in open offers, lowest in reverse): the winner and the others.
	 *
	 * @param int    $auction_id Auction ID.
	 * @param object $bid        Winning offer.
	 */
	public function offer_chosen( $auction_id, $bid ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction || ! $bid ) {
			return;
		}
		$title   = $this->title( $auction );
		$winner  = get_userdata( (int) $bid->user_id );
		$reverse = 'reverse' === $auction->type();

		if ( $winner instanceof \WP_User ) {
			Mailer::send_email(
				'offer_won',
				$winner->user_email,
				$reverse
					/* translators: %s: auctioned item. */
					? sprintf( __( 'Your offer has won: %s', 'bidflex' ), $title )
					/* translators: %s: auctioned item. */
					: sprintf( __( 'Your offer has been chosen: %s', 'bidflex' ), $title ),
				array(
					sprintf(
						$reverse
							/* translators: 1: user name, 2: auctioned item, 3: offer amount. */
							? __( 'Hello %1$s, your offer for “%2$s” (%3$s) was the lowest and has won.', 'bidflex' )
							/* translators: 1: user name, 2: auctioned item, 3: offer amount. */
							: __( 'Hello %1$s, your offer for “%2$s” (%3$s) has been chosen.', 'bidflex' ),
						$winner->display_name,
						$title,
						Money::format( (int) $bid->amount )
					),
					__( 'We will contact you shortly to arrange the next steps.', 'bidflex' ),
				),
				auction: $auction
			);
		}

		foreach ( $this->participants( $auction, (int) $bid->user_id ) as $user ) {
			Mailer::send_email(
				'offer_lost',
				$user->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'Your offer was not chosen: %s', 'bidflex' ), $title ),
				array(
					sprintf(
						$reverse
							/* translators: 1: user name, 2: auctioned item. */
							? __( 'Hello %1$s, thank you for your offer for “%2$s”. This time a lower offer has won.', 'bidflex' )
							/* translators: 1: user name, 2: auctioned item. */
							: __( 'Hello %1$s, thank you for your offer for “%2$s”. This time another offer has been chosen.', 'bidflex' ),
						$user->display_name,
						$title
					),
				),
				auction: $auction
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
			Mailer::send_email(
				'offers_declined',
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
				),
				auction: $auction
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
			Mailer::send_email(
				'lower_offer',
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
				__( 'Improve your offer', 'bidflex' ),
				auction: $auction
			);
			return;
		}

		Mailer::send_email(
			'outbid',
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
			__( 'Bid again', 'bidflex' ),
			auction: $auction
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
			Mailer::send_email(
				'won',
				$winner->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'You won the auction: %s', 'bidflex' ), $title ),
				$paragraphs,
				$link,
				__( 'Pay now', 'bidflex' ),
				auction: $auction
			);
		}

		$this->to_admin(
			'admin_won',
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
		Mailer::send_email(
			'payment_reminder',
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
			__( 'Pay now', 'bidflex' ),
			auction: $auction
		);
	}

	/**
	 * Winner and admin: the deadline expired (admin only, if the winner deleted their account).
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $reason     deadline | winner_deleted.
	 */
	public function payment_expired( $auction_id, $reason = 'deadline' ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction ) {
			return;
		}
		$title = $this->title( $auction );

		if ( 'winner_deleted' === $reason ) {
			$this->to_admin(
				'admin_payment_expired',
				$auction,
				/* translators: %s: auctioned item. */
				sprintf( __( 'The winner deleted their account: %s', 'bidflex' ), $title ),
				array(
					/* translators: %s: auctioned item. */
					sprintf( __( 'The account of the winner of “%s” was deleted before paying, so the payment can no longer be completed.', 'bidflex' ), $title ),
					__( 'The auction is now marked as “payment expired” and the pending payment has been cancelled. You can relaunch it or close it without sale from the auction screen.', 'bidflex' ),
				)
			);
			return;
		}

		$winner = $this->winner( $auction );
		if ( $winner ) {
			Mailer::send_email(
				'payment_expired',
				$winner->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'Payment deadline expired: %s', 'bidflex' ), $title ),
				array(
					/* translators: %s: auctioned item. */
					sprintf( __( 'The deadline to pay for “%s” has expired. If you think this is a mistake, please contact us.', 'bidflex' ), $title ),
				),
				auction: $auction
			);
		}
		$this->to_admin(
			'admin_payment_expired',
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
	 * Admin: money received that the auction was not waiting for.
	 *
	 * @param int                 $auction_id Auction ID.
	 * @param array<string,mixed> $payment    ref, amount, currency and time.
	 */
	public function unexpected_payment( $auction_id, $payment ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction || ! is_array( $payment ) ) {
			return;
		}
		$title = $this->title( $auction );
		$this->to_admin(
			'admin_unexpected_payment',
			$auction,
			/* translators: %s: auctioned item. */
			sprintf( __( 'Unexpected payment, please check it: %s', 'bidflex' ), $title ),
			array(
				sprintf(
					/* translators: 1: amount, 2: auctioned item. */
					__( 'A payment of %1$s for “%2$s” has been received, but it does not match what the auction was waiting for. It may have been paid twice.', 'bidflex' ),
					PaymentService::unexpected_amount( $payment ),
					$title
				),
				sprintf(
					/* translators: %s: payment reference. */
					__( 'The auction has not changed. Check the payment in your payment provider and refund it if needed. Reference: %s', 'bidflex' ),
					(string) ( $payment['ref'] ?? '' )
				),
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
			Mailer::send_email(
				'payment_received',
				$winner->user_email,
				/* translators: %s: auctioned item. */
				sprintf( __( 'Payment received: %s', 'bidflex' ), $title ),
				array(
					/* translators: 1: amount, 2: auctioned item. */
					sprintf( __( 'We have received your payment of %1$s for “%2$s”. Thank you!', 'bidflex' ), $amount, $title ),
				),
				auction: $auction
			);
		}
		$this->to_admin(
			'admin_payment_received',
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
	 * Winner: money given back.
	 *
	 * @param int $auction_id Auction ID.
	 * @param int $amount     Amount refunded now, in cents.
	 */
	public function payment_refunded( $auction_id, $amount ): void {
		$auction = Auction::get( (int) $auction_id );
		$winner  = $auction ? $this->winner( $auction ) : null;
		if ( ! $auction || ! $winner ) {
			return;
		}
		$title = $this->title( $auction );
		Mailer::send_email(
			'payment_refunded',
			$winner->user_email,
			/* translators: %s: auctioned item. */
			sprintf( __( 'Payment refunded: %s', 'bidflex' ), $title ),
			array(
				/* translators: 1: amount, 2: auctioned item. */
				sprintf( __( 'We have refunded %1$s of your payment for “%2$s”.', 'bidflex' ), Money::format( (int) $amount ), $title ),
				__( 'Depending on your bank, it can take a few days to appear in your account.', 'bidflex' ),
			),
			auction: $auction
		);
	}

	/**
	 * Auction finished without a payment: unsold, pending choice (open offers)
	 * or awarded (reverse: also tells the providers).
	 *
	 * @param int         $auction_id Auction ID.
	 * @param string      $state      New state.
	 * @param object|null $bid        Winning bid, if any.
	 */
	public function closed_without_payment( $auction_id, $state, $bid = null ): void {
		$auction = Auction::get( (int) $auction_id );
		if ( ! $auction || ! in_array( $state, array( StateMachine::UNSOLD, StateMachine::PENDING_CHOICE, StateMachine::AWARDED ), true ) ) {
			return;
		}
		$title = $this->title( $auction );

		if ( StateMachine::AWARDED === $state ) {
			// Reverse auction: the lowest offer won automatically.
			if ( ! $bid ) {
				return;
			}
			$this->offer_chosen( $auction->id(), $bid );
			$winner = get_userdata( (int) $bid->user_id );
			$text   = sprintf(
				/* translators: 1: auctioned item, 2: provider, 3: offer amount. */
				__( 'The reverse auction for “%1$s” has ended. The lowest offer, from %2$s, is %3$s.', 'bidflex' ),
				$title,
				$winner instanceof \WP_User ? $winner->display_name . ' (' . $winner->user_email . ')' : '—',
				Money::format( (int) $bid->amount )
			);
		} elseif ( StateMachine::PENDING_CHOICE === $state ) {
			/* translators: %s: auctioned item. */
			$text = sprintf( __( 'The auction for “%s” has ended. Choose the winning offer from the auction screen.', 'bidflex' ), $title );
		} else {
			/* translators: %s: auctioned item. */
			$text = sprintf( __( 'The auction for “%s” ended without a buyer.', 'bidflex' ), $title );
		}

		$this->to_admin(
			'admin_ended',
			$auction,
			/* translators: %s: auctioned item. */
			sprintf( __( 'Auction ended: %s', 'bidflex' ), $title ),
			array( $text )
		);
	}

	/**
	 * Sends an email to the site admin with a link to the auction.
	 *
	 * @param string   $id         Email ID (see Catalog).
	 * @param Auction  $auction    Auction.
	 * @param string   $subject    Subject.
	 * @param string[] $paragraphs Paragraphs.
	 */
	private function to_admin( string $id, Auction $auction, string $subject, array $paragraphs ): void {
		Mailer::send_email(
			$id,
			(string) get_option( 'admin_email' ),
			$subject,
			$paragraphs,
			admin_url( 'post.php?post=' . $auction->id() . '&action=edit' ),
			__( 'View auction', 'bidflex' ),
			auction: $auction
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
