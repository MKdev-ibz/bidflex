<?php
/**
 * Offers box: open offers (the admin chooses the winner) and reverse auctions (read only).
 *
 * @package Bidflex
 */

namespace Bidflex\Admin;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Auction\Types\OffersType;
use Bidflex\Auction\Types\ReverseType;
use Bidflex\Bids\Permissions;
use Bidflex\Bids\BidService;
use Bidflex\Dates;
use Bidflex\Money;
use Bidflex\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * "Offers by provider" box with the choose / close buttons.
 */
final class OfferChoice {

	const ACTION = 'bidfx_offer_choice';

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'add_meta_boxes_' . Auction::POST_TYPE, array( $this, 'add_box' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Adds the box to reverse and open-offers auctions.
	 *
	 * @param \WP_Post $post Auction post.
	 */
	public function add_box( $post ): void {
		$auction = $post instanceof \WP_Post ? Auction::get( $post->ID ) : null;
		if ( ! $auction || ! Permissions::is_offer_type( $auction->type() ) ) {
			return;
		}
		$title = 'offers' === $auction->type() ? __( 'Offers', 'bidflex' ) : __( 'Best offer of each provider', 'bidflex' );
		add_meta_box( 'bidfx_offers', $title, array( $this, 'render' ), Auction::POST_TYPE, 'normal', 'high' );
	}

	/**
	 * Open offers: every offer, with the buttons when it is time to choose.
	 * Reverse: best offer of each provider (the lowest wins on its own).
	 *
	 * @param \WP_Post $post Auction post.
	 */
	public function render( \WP_Post $post ): void {
		$auction = Auction::get( $post->ID );
		if ( ! $auction ) {
			return;
		}
		$auction = Scheduler::refresh( $auction );
		$state   = $auction->state();
		$offers  = 'offers' === $auction->type() ? OffersType::all_offers( $auction->id() ) : ReverseType::best_per_provider( $auction->id() );
		$choose  = StateMachine::PENDING_CHOICE === $state;
		$winner  = (int) $auction->meta( 'winner_bid_id' );

		if ( array() === $offers ) {
			echo '<p>' . esc_html__( 'No offers yet.', 'bidflex' ) . '</p>';
			return;
		}

		if ( $choose ) {
			echo '<p><strong>' . esc_html__( 'The auction has ended. Choose the offer you prefer: the provider will be notified, and so will the others.', 'bidflex' ) . '</strong></p>';
		} elseif ( StateMachine::ACTIVE === $state ) {
			echo '<p>' . esc_html(
				'offers' === $auction->type()
					? __( 'The auction is still running. You can choose an offer when it ends.', 'bidflex' )
					: __( 'The auction is still running. When it ends, the lowest offer wins automatically.', 'bidflex' )
			) . '</p>';
		}
		?>
		<table class="widefat striped bidfx-offers">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Provider', 'bidflex' ); ?></th>
					<th><?php esc_html_e( 'Offer', 'bidflex' ); ?></th>
					<th><?php esc_html_e( 'Comment', 'bidflex' ); ?></th>
					<th><?php esc_html_e( 'Date', 'bidflex' ); ?></th>
					<?php if ( $choose || $winner ) : ?>
						<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'bidflex' ); ?></span></th>
					<?php endif; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $offers as $offer ) : ?>
					<tr>
						<td><?php echo esc_html( $this->provider( (int) $offer->user_id ) ); ?></td>
						<td><strong><?php echo esc_html( Money::format( (int) $offer->amount ) ); ?></strong></td>
						<td><?php echo nl2br( esc_html( (string) $offer->note ) ); ?></td>
						<td><?php echo esc_html( Dates::format( (int) strtotime( $offer->created_at . ' UTC' ) ) ); ?></td>
						<?php if ( $choose ) : ?>
							<td>
								<?php
								printf(
									'<a class="button button-primary" href="%1$s" onclick="return confirm(%2$s);">%3$s</a>',
									esc_url( $this->url( $auction->id(), 'choose', (int) $offer->id ) ),
									esc_attr( (string) wp_json_encode( __( 'Choose this offer? The provider and the other participants will be notified. This cannot be undone.', 'bidflex' ) ) ),
									esc_html__( 'Choose this offer', 'bidflex' )
								);
								?>
							</td>
						<?php elseif ( $winner ) : ?>
							<td>
								<?php if ( (int) $offer->id === $winner ) : ?>
									<strong><?php esc_html_e( 'Winner', 'bidflex' ); ?></strong>
								<?php endif; ?>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		if ( $choose ) {
			printf(
				'<p><a class="button" href="%1$s" onclick="return confirm(%2$s);">%3$s</a></p>',
				esc_url( $this->url( $auction->id(), 'decline', 0 ) ),
				esc_attr( (string) wp_json_encode( __( 'Close the auction without choosing any offer? The participants will be notified.', 'bidflex' ) ) ),
				esc_html__( 'Close without choosing', 'bidflex' )
			);
		}
	}

	/**
	 * Runs the choose / decline action.
	 */
	public function handle(): void {
		$id     = isset( $_GET['auction'] ) ? absint( $_GET['auction'] ) : 0;
		$bid_id = isset( $_GET['bid'] ) ? absint( $_GET['bid'] ) : 0;
		$action = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		check_admin_referer( self::ACTION . '_' . $action . '_' . $id . '_' . $bid_id );

		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bidflex' ), 403 );
		}

		if ( 'choose' === $action ) {
			$result = BidService::choose_offer( $id, $bid_id );
			$notice = is_wp_error( $result ) ? 'invalid' : 'offer_chosen';
		} elseif ( 'decline' === $action ) {
			$result = BidService::close_without_choice( $id );
			$notice = is_wp_error( $result ) ? 'invalid' : 'offers_declined';
		} else {
			$notice = 'invalid';
		}

		wp_safe_redirect( add_query_arg( 'bidfx_notice', $notice, (string) get_edit_post_link( $id, 'url' ) ) );
		exit;
	}

	/**
	 * Result notice.
	 */
	public function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$key      = isset( $_GET['bidfx_notice'] ) ? sanitize_key( wp_unslash( $_GET['bidfx_notice'] ) ) : '';
		$messages = array(
			'offer_chosen'    => __( 'Offer chosen. The provider and the other participants have been notified.', 'bidflex' ),
			'offers_declined' => __( 'The auction was closed without choosing an offer. The participants have been notified.', 'bidflex' ),
		);
		if ( isset( $messages[ $key ] ) ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $messages[ $key ] ) );
		}
	}

	/**
	 * Action URL with its nonce.
	 *
	 * @param int    $auction_id Auction ID.
	 * @param string $action     choose or decline.
	 * @param int    $bid_id     Offer (0 for decline).
	 */
	private function url( int $auction_id, string $action, int $bid_id ): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=' . self::ACTION . '&do=' . $action . '&auction=' . $auction_id . '&bid=' . $bid_id ),
			self::ACTION . '_' . $action . '_' . $auction_id . '_' . $bid_id
		);
	}

	/**
	 * "Name (email)" of a provider, for the admin only.
	 *
	 * @param int $user_id User ID.
	 */
	private function provider( int $user_id ): string {
		$user = $user_id ? get_userdata( $user_id ) : false;
		return $user ? sprintf( '%s (%s)', $user->display_name, $user->user_email ) : __( 'Deleted user', 'bidflex' );
	}
}
