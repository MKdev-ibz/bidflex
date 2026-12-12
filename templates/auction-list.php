<?php
/**
 * List of auctions of a post.
 *
 * Override it in your theme: your-theme/bidflex/auction-list.php
 *
 * @package Bidflex
 *
 * @var array $args { @type string[] $cards Rendered auction cards (already escaped). }
 */

defined( 'ABSPATH' ) || exit;

if ( array() === $args['cards'] ) {
	echo '<p class="bidfx-empty">' . esc_html__( 'There are no auctions right now.', 'bidflex' ) . '</p>';
	return;
}
?>
<div class="bidfx-auctions">
	<?php
	foreach ( $args['cards'] as $bidfx_card ) {
		echo $bidfx_card; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered by the auction-card template, which escapes its output.
	}
	?>
</div>
