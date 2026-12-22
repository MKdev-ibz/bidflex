<?php
/**
 * Plugin Name:       Bidflex
 * Plugin URI:        https://desarrollowebdigital.com/plugins/bidflex/
 * Description:       Forward, reverse, open-offers and Dutch auctions on any post type.
 * Version:           0.3.0
 * Requires at least: 6.5
 * Requires PHP:      8.2
 * Author:            Desarrollo Web Digital
 * Author URI:        https://desarrollowebdigital.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bidflex
 * Domain Path:       /languages
 *
 * @package Bidflex
 */

defined( 'ABSPATH' ) || exit;

define( 'BIDFX_VERSION', '0.3.0' );
define( 'BIDFX_DB_VERSION', '1' );
define( 'BIDFX_FILE', __FILE__ );
define( 'BIDFX_DIR', plugin_dir_path( __FILE__ ) );
define( 'BIDFX_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Bidflex\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = BIDFX_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'Bidflex\\Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Bidflex\\Install', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Bidflex\\Plugin', 'instance' ) );

// Compatible with WooCommerce High-Performance Order Storage (only CRUD methods are used).
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);
