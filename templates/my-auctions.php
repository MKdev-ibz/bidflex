<?php
/**
 * "My auctions" list.
 *
 * Override it in your theme: your-theme/bidflex/my-auctions.php
 *
 * @package Bidflex
 *
 * @var array $args {
 *     @type bool   $logged_in Whether the visitor is logged in.
 *     @type string $login_url Login URL that returns to this page.
 *     @type array  $groups    active / won / finished / watching, each with title and rows (see MyAuctions::row()).
 * }
 */

defined( 'ABSPATH' ) || exit;

$bidfx_groups = $args['groups'];
$bidfx_total  = array_sum( array_map( static fn( $g ) => count( $g['rows'] ), $bidfx_groups ) );
?>
<div class="bidfx-my">
	<?php if ( ! $args['logged_in'] ) : ?>
		<p><a href="<?php echo esc_url( $args['login_url'] ); ?>"><?php esc_html_e( 'Log in to see your auctions.', 'bidflex' ); ?></a></p>
	<?php elseif ( 0 === $bidfx_total ) : ?>
		<p><?php esc_html_e( 'You have not taken part in any auction yet.', 'bidflex' ); ?></p>
	<?php else : ?>
		<?php foreach ( $bidfx_groups as $bidfx_key => $bidfx_group ) : ?>
			<?php
			if ( array() === $bidfx_group['rows'] ) {
				continue;
			}
			?>
			<section class="bidfx-my__group bidfx-my__group--<?php echo esc_attr( $bidfx_key ); ?>">
				<h3 class="bidfx-my__title"><?php echo esc_html( $bidfx_group['title'] ); ?></h3>
				<ul class="bidfx-my__list">
					<?php foreach ( $bidfx_group['rows'] as $bidfx_row ) : ?>
						<li class="bidfx-my__item">
							<p class="bidfx-my__name">
								<?php if ( $bidfx_row['url'] ) : ?>
									<a href="<?php echo esc_url( $bidfx_row['url'] ); ?>"><?php echo esc_html( $bidfx_row['title'] ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $bidfx_row['title'] ); ?>
								<?php endif; ?>
								<span class="bidfx-my__type"><?php echo esc_html( $bidfx_row['type_label'] ); ?></span>
							</p>
							<dl class="bidfx-my__facts">
								<?php if ( '' !== $bidfx_row['yours'] ) : ?>
									<div><dt><?php esc_html_e( 'Yours', 'bidflex' ); ?></dt><dd><?php echo esc_html( $bidfx_row['yours'] ); ?></dd></div>
								<?php endif; ?>
								<?php if ( '' !== $bidfx_row['price'] ) : ?>
									<div><dt><?php echo esc_html( $bidfx_row['price_label'] ); ?></dt><dd><?php echo esc_html( $bidfx_row['price'] ); ?></dd></div>
								<?php endif; ?>
								<div><dt><?php echo esc_html( $bidfx_row['date_label'] ); ?></dt><dd><?php echo esc_html( $bidfx_row['date'] ); ?></dd></div>
							</dl>
							<?php if ( '' !== $bidfx_row['status'] ) : ?>
								<p class="bidfx-my__status"><?php echo esc_html( $bidfx_row['status'] ); ?></p>
							<?php endif; ?>
							<?php if ( $bidfx_row['pay_url'] ) : ?>
								<p><a class="bidfx-auction__button wp-element-button" href="<?php echo esc_url( $bidfx_row['pay_url'] ); ?>"><?php esc_html_e( 'Pay now', 'bidflex' ); ?></a></p>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endforeach; ?>
	<?php endif; ?>
</div>
