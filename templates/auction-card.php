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
$bidfx_offers  = in_array( $bidfx_type, array( 'reverse', 'offers' ), true );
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
			<p class="bidfx-auction__label" data-bidfx-field="price_label"><?php echo esc_html( $bidfx_price['label'] ); ?></p>
			<p class="bidfx-auction__price" data-bidfx-field="price"><?php echo esc_html( $bidfx_price['current_formatted'] ); ?></p>
			<p class="bidfx-auction__count">
				<?php echo $bidfx_offers ? esc_html__( 'Offers:', 'bidflex' ) : esc_html__( 'Bids:', 'bidflex' ); ?> <span data-bidfx-field="bids_count"><?php echo esc_html( (string) $bidfx_data['bids_count'] ); ?></span>
			</p>
			<?php if ( 'forward' === $bidfx_type ) : ?>
				<?php $bidfx_reserve = $bidfx_data['bid']['reserve']; ?>
				<p class="bidfx-auction__reserve" data-bidfx-reserve="not_met" <?php echo 'not_met' === $bidfx_reserve ? '' : 'hidden'; ?>><?php esc_html_e( 'Reserve price not reached yet.', 'bidflex' ); ?></p>
				<p class="bidfx-auction__reserve is-met" data-bidfx-reserve="met" <?php echo 'met' === $bidfx_reserve ? '' : 'hidden'; ?>><?php esc_html_e( 'Reserve price reached.', 'bidflex' ); ?></p>
			<?php endif; ?>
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
			<p class="bidfx-auction__notice">
				<?php
				if ( ! empty( $bidfx_user['is_owner'] ) ) {
					esc_html_e( 'You published this auction, so you cannot take part in it.', 'bidflex' );
				} elseif ( $bidfx_offers ) {
					esc_html_e( 'Only registered providers can send offers.', 'bidflex' );
				} else {
					esc_html_e( 'Your account cannot take part in this auction.', 'bidflex' );
				}
				?>
			</p>
		<?php elseif ( in_array( $bidfx_type, array( 'dutch', 'forward', 'reverse', 'offers' ), true ) ) : ?>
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
			<?php if ( 'dutch' === $bidfx_type ) : ?>
				<button type="button" class="bidfx-auction__button wp-element-button" data-bidfx-accept>
					<?php esc_html_e( 'Buy it for', 'bidflex' ); ?> <span data-bidfx-field="price"><?php echo esc_html( $bidfx_price['current_formatted'] ); ?></span>
				</button>
			<?php elseif ( $bidfx_offers ) : ?>
				<?php
				$bidfx_status = $bidfx_user['status'] ?? '';
				$bidfx_max    = $bidfx_data['bid']['max'];
				$bidfx_left   = $bidfx_data['bid']['offers_left'] ?? null;
				?>
				<?php if ( 'reverse' === $bidfx_type ) : ?>
					<p class="bidfx-auction__you is-leading" data-bidfx-you="leading" <?php echo 'leading' === $bidfx_status ? '' : 'hidden'; ?>><?php esc_html_e( 'Your offer is the lowest.', 'bidflex' ); ?></p>
					<p class="bidfx-auction__you is-outbid" data-bidfx-you="outbid" <?php echo 'outbid' === $bidfx_status ? '' : 'hidden'; ?>><?php esc_html_e( 'There is a lower offer than yours.', 'bidflex' ); ?></p>
				<?php else : ?>
					<p class="bidfx-auction__min"><?php esc_html_e( 'Offers are sealed: nobody else sees your amount. You can send more than one offer, for example for different options.', 'bidflex' ); ?></p>
					<p class="bidfx-auction__min" data-bidfx-left <?php echo null === $bidfx_left ? 'hidden' : ''; ?>>
						<?php esc_html_e( 'Offers you can still send:', 'bidflex' ); ?> <span data-bidfx-field="offers_left"><?php echo esc_html( (string) $bidfx_left ); ?></span>
					</p>
				<?php endif; ?>
				<form class="bidfx-auction__form" data-bidfx-bid-form novalidate>
					<label class="bidfx-auction__field-label" for="<?php echo esc_attr( $bidfx_uid ); ?>-amount"><?php esc_html_e( 'Your offer', 'bidflex' ); ?></label>
					<input type="text" inputmode="decimal" autocomplete="off" class="bidfx-auction__input" id="<?php echo esc_attr( $bidfx_uid ); ?>-amount" name="amount" value="<?php echo esc_attr( $bidfx_data['bid']['max_input'] ); ?>" aria-describedby="<?php echo esc_attr( $bidfx_uid ); ?>-max" data-bidfx-amount>
					<span class="bidfx-auction__min" id="<?php echo esc_attr( $bidfx_uid ); ?>-max" data-bidfx-limit <?php echo null === $bidfx_max ? 'hidden' : ''; ?>>
						<?php echo 'offers' === $bidfx_type ? esc_html__( 'Maximum budget:', 'bidflex' ) : esc_html__( 'Maximum offer:', 'bidflex' ); ?> <span data-bidfx-field="max_offer"><?php echo esc_html( $bidfx_data['bid']['max_formatted'] ); ?></span>
					</span>
					<label class="bidfx-auction__field-label" for="<?php echo esc_attr( $bidfx_uid ); ?>-note"><?php esc_html_e( 'Comment (optional)', 'bidflex' ); ?></label>
					<textarea class="bidfx-auction__note" id="<?php echo esc_attr( $bidfx_uid ); ?>-note" name="note" rows="3" maxlength="<?php echo esc_attr( (string) \Bidflex\Bids\BidService::NOTE_MAX ); ?>" aria-describedby="<?php echo esc_attr( $bidfx_uid ); ?>-note-help" data-bidfx-note></textarea>
					<span class="bidfx-auction__min" id="<?php echo esc_attr( $bidfx_uid ); ?>-note-help"><?php esc_html_e( 'What your offer includes, delivery times… Only the organiser sees it.', 'bidflex' ); ?></span>
					<span>
						<button type="submit" class="bidfx-auction__button wp-element-button"><?php esc_html_e( 'Send offer', 'bidflex' ); ?></button>
					</span>
				</form>
			<?php else : ?>
				<?php $bidfx_status = $bidfx_user['status'] ?? ''; ?>
				<p class="bidfx-auction__you is-leading" data-bidfx-you="leading" <?php echo 'leading' === $bidfx_status ? '' : 'hidden'; ?>><?php esc_html_e( 'You have the highest bid.', 'bidflex' ); ?></p>
				<p class="bidfx-auction__you is-outbid" data-bidfx-you="outbid" <?php echo 'outbid' === $bidfx_status ? '' : 'hidden'; ?>><?php esc_html_e( 'You have been outbid.', 'bidflex' ); ?></p>
				<form class="bidfx-auction__form" data-bidfx-bid-form novalidate>
					<label class="bidfx-auction__field-label" for="<?php echo esc_attr( $bidfx_uid ); ?>-amount"><?php esc_html_e( 'Your bid', 'bidflex' ); ?></label>
					<span class="bidfx-auction__field">
						<input type="text" inputmode="decimal" autocomplete="off" class="bidfx-auction__input" id="<?php echo esc_attr( $bidfx_uid ); ?>-amount" name="amount" value="<?php echo esc_attr( $bidfx_data['bid']['min_input'] ); ?>" aria-describedby="<?php echo esc_attr( $bidfx_uid ); ?>-min" data-bidfx-amount>
						<button type="submit" class="bidfx-auction__button wp-element-button"><?php esc_html_e( 'Place bid', 'bidflex' ); ?></button>
					</span>
					<span class="bidfx-auction__min" id="<?php echo esc_attr( $bidfx_uid ); ?>-min">
						<?php esc_html_e( 'Minimum bid:', 'bidflex' ); ?> <span data-bidfx-field="min_bid"><?php echo esc_html( $bidfx_data['bid']['min_formatted'] ); ?></span>
					</span>
				</form>
			<?php endif; ?>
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

	<div class="bidfx-auction__watch" data-bidfx-section="scheduled active" <?php echo in_array( $bidfx_phase, array( 'scheduled', 'active' ), true ) ? '' : 'hidden'; ?>>
		<?php if ( ! $bidfx_user['logged_in'] ) : ?>
			<a href="<?php echo esc_url( $args['login_url'] ); ?>"><?php esc_html_e( 'Log in to follow this auction', 'bidflex' ); ?></a>
		<?php elseif ( empty( $bidfx_user['is_owner'] ) ) : ?>
			<button type="button" class="bidfx-auction__watch-button" data-bidfx-watch data-label-on="<?php esc_attr_e( 'Stop following', 'bidflex' ); ?>" data-label-off="<?php esc_attr_e( 'Follow this auction', 'bidflex' ); ?>">
				<?php echo empty( $bidfx_user['watching'] ) ? esc_html__( 'Follow this auction', 'bidflex' ) : esc_html__( 'Stop following', 'bidflex' ); ?>
			</button>
		<?php endif; ?>
	</div>

	<p class="bidfx-auction__message" data-bidfx-message role="status" aria-live="polite"></p>

	<?php if ( isset( $bidfx_data['mine'] ) ) : ?>
		<div class="bidfx-auction__history" data-bidfx-section="active ended" data-bidfx-mine-box <?php echo ( in_array( $bidfx_phase, array( 'active', 'ended' ), true ) && array() !== $bidfx_data['mine'] ) ? '' : 'hidden'; ?>>
			<h4 class="bidfx-auction__history-title"><?php esc_html_e( 'Your offers', 'bidflex' ); ?></h4>
			<ol class="bidfx-auction__history-list" data-bidfx-mine>
				<?php foreach ( $bidfx_data['mine'] as $bidfx_row ) : ?>
					<li>
						<span class="bidfx-history__bidder"><?php echo esc_html( $bidfx_row['time'] ); ?></span>
						<span class="bidfx-history__amount"><?php echo esc_html( $bidfx_row['amount'] ); ?></span>
						<span class="bidfx-history__time"><?php echo esc_html( $bidfx_row['note'] ); ?></span>
					</li>
				<?php endforeach; ?>
			</ol>
		</div>
	<?php endif; ?>

	<?php if ( isset( $bidfx_data['history'] ) ) : ?>
		<div class="bidfx-auction__history" data-bidfx-section="active ended" <?php echo in_array( $bidfx_phase, array( 'active', 'ended' ), true ) ? '' : 'hidden'; ?>>
			<h4 class="bidfx-auction__history-title"><?php echo 'reverse' === $bidfx_type ? esc_html__( 'Offers', 'bidflex' ) : esc_html__( 'Bid history', 'bidflex' ); ?></h4>
			<p class="bidfx-auction__history-empty" data-bidfx-history-empty <?php echo array() === $bidfx_data['history'] ? '' : 'hidden'; ?>><?php echo 'reverse' === $bidfx_type ? esc_html__( 'No offers yet.', 'bidflex' ) : esc_html__( 'No bids yet. Be the first!', 'bidflex' ); ?></p>
			<ol class="bidfx-auction__history-list" data-bidfx-history>
				<?php foreach ( $bidfx_data['history'] as $bidfx_row ) : ?>
					<li class="<?php echo $bidfx_row['is_you'] ? 'is-you' : ''; ?>">
						<span class="bidfx-history__bidder"><?php echo esc_html( $bidfx_row['bidder'] ); ?></span>
						<span class="bidfx-history__amount"><?php echo esc_html( $bidfx_row['amount'] ); ?></span>
						<span class="bidfx-history__time"><?php echo esc_html( $bidfx_row['time'] ); ?></span>
					</li>
				<?php endforeach; ?>
			</ol>
		</div>
	<?php endif; ?>

	<div class="bidfx-auction__result" data-bidfx-section="ended" <?php echo 'ended' === $bidfx_phase ? '' : 'hidden'; ?>>
		<p data-bidfx-field="result"><?php echo esc_html( $bidfx_data['result'] ); ?></p>
		<p>
			<a class="bidfx-auction__button wp-element-button" data-bidfx-pay href="<?php echo esc_url( $bidfx_user['pay_url'] ? $bidfx_user['pay_url'] : '#' ); ?>" <?php echo $bidfx_user['pay_url'] ? '' : 'hidden'; ?>><?php esc_html_e( 'Pay now', 'bidflex' ); ?></a>
		</p>
	</div>
</section>
