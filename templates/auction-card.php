<?php
/**
 * Card of one auction.
 *
 * Override it in your theme: your-theme/bidflex/auction-card.php
 * The live updates rely on the data-bidfx-* attributes: keep them if you override it.
 *
 * @package Bidflex
 *
 * @var array $args {
 *     @type \Bidflex\Auction\Auction $auction   Auction.
 *     @type array                    $data      Public data (see AuctionView::data()).
 *     @type string                   $terms_url Terms page URL ('' = none).
 *     @type string                   $login_url Login URL that returns to this page.
 *     @type bool                     $can_join  Whether visitors can register.
 * }
 */

use Bidflex\Dates;

defined( 'ABSPATH' ) || exit;

$bidfx_auction = $args['auction'];
$bidfx_data    = $args['data'];
$bidfx_phase   = $bidfx_data['phase'];
$bidfx_type    = $bidfx_data['type'];
$bidfx_price   = $bidfx_data['price'];
$bidfx_user    = $bidfx_data['user'];
$bidfx_item    = $bidfx_auction->item_date();
$bidfx_uid     = 'bidfx-' . $bidfx_auction->id();
?>
<section class="bidfx-auction bidfx-auction--<?php echo esc_attr( $bidfx_type ); ?>" id="<?php echo esc_attr( $bidfx_uid ); ?>" data-bidfx-auction="<?php echo esc_attr( (string) $bidfx_auction->id() ); ?>" data-bidfx-phase="<?php echo esc_attr( $bidfx_phase ); ?>" data-bidfx-state="<?php echo esc_attr( (string) wp_json_encode( $bidfx_data ) ); ?>" aria-labelledby="<?php echo esc_attr( $bidfx_uid ); ?>-title">

	<header class="bidfx-auction__header">
		<h3 class="bidfx-auction__title" id="<?php echo esc_attr( $bidfx_uid ); ?>-title"><?php echo esc_html( $bidfx_data['type_label'] ); ?></h3>
		<?php if ( $bidfx_item ) : ?>
			<p class="bidfx-auction__item-date">
				<?php
				printf(
					/* translators: %s: date of the service or event. */
					esc_html__( 'For %s', 'bidflex' ),
					esc_html( Dates::format( $bidfx_item ) )
				);
				?>
			</p>
		<?php endif; ?>
	</header>

	<?php /* Time left: shown in every auction type. */ ?>
	<div class="bidfx-auction__timer" data-bidfx-section="scheduled" <?php echo 'scheduled' === $bidfx_phase ? '' : 'hidden'; ?>>
		<span class="bidfx-auction__timer-label"><?php esc_html_e( 'Starts in', 'bidflex' ); ?></span>
		<span class="bidfx-countdown" data-bidfx-countdown="start" role="timer" aria-live="off">—</span>
		<span class="bidfx-auction__timer-date"><?php echo esc_html( Dates::format( $bidfx_auction->start() ) ); ?></span>
	</div>
	<div class="bidfx-auction__timer" data-bidfx-section="active" <?php echo 'active' === $bidfx_phase ? '' : 'hidden'; ?>>
		<span class="bidfx-auction__timer-label"><?php esc_html_e( 'Ends in', 'bidflex' ); ?></span>
		<span class="bidfx-countdown" data-bidfx-countdown="end" role="timer" aria-live="off">—</span>
		<span class="bidfx-auction__timer-date"><?php echo esc_html( Dates::format( $bidfx_auction->end() ) ); ?></span>
	</div>

	<div class="bidfx-auction__prices" data-bidfx-section="scheduled active" <?php echo in_array( $bidfx_phase, array( 'scheduled', 'active' ), true ) ? '' : 'hidden'; ?>>
		<?php if ( 'dutch' === $bidfx_type ) : ?>
			<p class="bidfx-auction__label"><?php esc_html_e( 'Current price', 'bidflex' ); ?></p>
			<p class="bidfx-auction__price" data-bidfx-field="price"><?php echo esc_html( $bidfx_price['current_formatted'] ); ?></p>
			<p class="bidfx-auction__initial">
				<?php esc_html_e( 'Initial price:', 'bidflex' ); ?>
				<span data-bidfx-field="initial"><?php echo esc_html( $bidfx_price['initial_formatted'] ); ?></span>
			</p>
			<p class="bidfx-auction__next" data-bidfx-next <?php echo $bidfx_data['next_drop'] ? '' : 'hidden'; ?>>
				<?php esc_html_e( 'Next price drop in', 'bidflex' ); ?>
				<span class="bidfx-countdown" data-bidfx-countdown="next_drop">—</span>
			</p>
		<?php else : ?>
			<p class="bidfx-auction__label"><?php echo 'reverse' === $bidfx_type ? esc_html__( 'Lowest offer', 'bidflex' ) : esc_html__( 'Current bid', 'bidflex' ); ?></p>
			<p class="bidfx-auction__price" data-bidfx-field="price"><?php echo esc_html( $bidfx_price['current_formatted'] ); ?></p>
			<p class="bidfx-auction__count">
				<?php esc_html_e( 'Bids:', 'bidflex' ); ?> <span data-bidfx-field="bids_count"><?php echo esc_html( (string) $bidfx_data['bids_count'] ); ?></span>
			</p>
		<?php endif; ?>
	</div>

	<div class="bidfx-auction__action" data-bidfx-section="active" <?php echo 'active' === $bidfx_phase ? '' : 'hidden'; ?>>
		<?php if ( ! $bidfx_user['logged_in'] ) : ?>
			<p class="bidfx-auction__login">
				<a href="<?php echo esc_url( $args['login_url'] ); ?>"><?php esc_html_e( 'Log in to take part', 'bidflex' ); ?></a>
				<?php if ( $args['can_join'] ) : ?>
					· <a href="<?php echo esc_url( wp_registration_url() ); ?>"><?php esc_html_e( 'Create an account', 'bidflex' ); ?></a>
				<?php endif; ?>
			</p>
		<?php elseif ( ! $bidfx_user['can_bid'] ) : ?>
			<p class="bidfx-auction__notice"><?php esc_html_e( 'Your account cannot take part in this auction.', 'bidflex' ); ?></p>
		<?php elseif ( 'dutch' === $bidfx_type ) : ?>
			<?php if ( '' !== $args['terms_url'] ) : ?>
				<p class="bidfx-auction__terms">
					<label>
						<input type="checkbox" data-bidfx-terms>
						<?php
						printf(
							/* translators: %s: link to the auction terms. */
							esc_html__( 'I accept the %s.', 'bidflex' ),
							'<a href="' . esc_url( $args['terms_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'auction terms', 'bidflex' ) . '</a>'
						);
						?>
					</label>
				</p>
			<?php endif; ?>
			<button type="button" class="bidfx-auction__button wp-element-button" data-bidfx-accept>
				<?php esc_html_e( 'Buy it for', 'bidflex' ); ?> <span data-bidfx-field="price"><?php echo esc_html( $bidfx_price['current_formatted'] ); ?></span>
			</button>
		<?php endif; ?>
		<?php
		/**
		 * Lets other auction types (and add-ons) print their bidding form.
		 *
		 * @param \Bidflex\Auction\Auction $auction Auction.
		 * @param array                    $data    Public data.
		 */
		do_action( 'bidfx_auction_card_action', $bidfx_auction, $bidfx_data );
		?>
	</div>

	<p class="bidfx-auction__message" data-bidfx-message role="status" aria-live="polite"></p>

	<div class="bidfx-auction__result" data-bidfx-section="ended" <?php echo 'ended' === $bidfx_phase ? '' : 'hidden'; ?>>
		<p data-bidfx-field="result"><?php echo esc_html( $bidfx_data['result'] ); ?></p>
		<p>
			<a class="bidfx-auction__button wp-element-button" data-bidfx-pay href="<?php echo esc_url( $bidfx_user['pay_url'] ? $bidfx_user['pay_url'] : '#' ); ?>" <?php echo $bidfx_user['pay_url'] ? '' : 'hidden'; ?>><?php esc_html_e( 'Pay now', 'bidflex' ); ?></a>
		</p>
	</div>
</section>
