<?php
/**
 * Render of bidflex/auction.
 *
 * @package Bidflex
 *
 * @var array $attributes Block attributes.
 */

use Bidflex\Auction\Auction;
use Bidflex\Frontend\Renderer;

defined( 'ABSPATH' ) || exit;

$bidfx_auction = Auction::get( (int) ( $attributes['auctionId'] ?? 0 ) );
$bidfx_html    = $bidfx_auction ? Renderer::auction( $bidfx_auction ) : '';

if ( '' === $bidfx_html ) {
	return;
}
?>
<div <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by core. ?>>
	<?php echo $bidfx_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Template escapes its output. ?>
</div>
