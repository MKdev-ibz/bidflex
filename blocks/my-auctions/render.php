<?php
/**
 * Render of bidflex/my-auctions.
 *
 * @package Bidflex
 */

use Bidflex\Frontend\MyAuctions;

defined( 'ABSPATH' ) || exit;
?>
<div <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by core. ?>>
	<?php echo MyAuctions::render( get_current_user_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Template escapes its output. ?>
</div>
