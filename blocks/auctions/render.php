<?php
/**
 * Render of bidflex/auctions.
 *
 * @package Bidflex
 *
 * @var array     $attributes Block attributes.
 * @var \WP_Block $block      Block instance.
 */

use Bidflex\Frontend\Renderer;

defined( 'ABSPATH' ) || exit;

$bidfx_host = ! empty( $attributes['postId'] ) ? (int) $attributes['postId'] : (int) ( $block->context['postId'] ?? get_the_ID() );
$bidfx_show = ( $attributes['show'] ?? 'current' ) === 'all' ? 'all' : 'current';

if ( ! $bidfx_host ) {
	return;
}
?>
<div <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by core. ?>>
	<?php echo Renderer::host_auctions( $bidfx_host, $bidfx_show ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Templates escape their output. ?>
</div>
