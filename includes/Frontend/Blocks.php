<?php
/**
 * Blocks.
 *
 * @package Bidflex
 */

namespace Bidflex\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Dynamic blocks rendered in PHP (no build step).
 */
final class Blocks {

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register' ) );
	}

	/**
	 * Registers the editor script and the blocks.
	 */
	public function register(): void {
		wp_register_script(
			'bidfx-blocks-editor',
			BIDFX_URL . 'assets/js/blocks-editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
			BIDFX_VERSION,
			true
		);
		wp_set_script_translations( 'bidfx-blocks-editor', 'bidflex', BIDFX_DIR . 'languages' );

		register_block_type( BIDFX_DIR . 'blocks/auctions' );
		register_block_type( BIDFX_DIR . 'blocks/auction' );
		register_block_type( BIDFX_DIR . 'blocks/my-auctions' );
	}
}
