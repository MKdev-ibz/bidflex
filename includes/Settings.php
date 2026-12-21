<?php
/**
 * Settings accessor.
 *
 * @package Bidflex
 */

namespace Bidflex;

use Bidflex\Auction\Types\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the plugin settings (stored in a single option).
 */
final class Settings {

	const OPTION = 'bidfx_settings';

	/**
	 * Default values.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'post_types'          => array(),
			'active_type'         => 'dutch',
			'currency_symbol'     => '€',
			'currency_position'   => 'right_space',
			'thousand_sep'        => '.',
			'decimal_sep'         => ',',
			'terms_url'           => '',
			'bid_permission'      => 'any',
			'bids_per_minute'     => 10,
			'poll_interval'       => 30,
			'dutch_interval'      => 10,
			'gateway'             => 'auto',
			'currency_code'       => 'EUR',
			'stripe_mode'         => 'test',
			'stripe_secret_test'  => '',
			'stripe_secret_live'  => '',
			'stripe_webhook_test' => '',
			'stripe_webhook_live' => '',
			'payment_hours'       => 48,
			'reminder_hours'      => 12,
			'emails_off'          => array(),
			'ending_soon_minutes' => 60,
			'account_tab'         => true,
			'delete_data'         => false,
		);
	}

	/**
	 * All settings merged with the defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Post types where auctions can be attached.
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		$types = array_filter( array_map( 'strval', (array) self::get( 'post_types' ) ) );
		return array_values( array_filter( $types, 'post_type_exists' ) );
	}

	/**
	 * Auction types that can be used for new auctions.
	 *
	 * The free plugin allows one active type; Bidflex Pro extends the list.
	 *
	 * @return string[]
	 */
	public static function enabled_types(): array {
		$types = array( (string) self::get( 'active_type' ) );

		/**
		 * Filters the auction types available for new auctions.
		 *
		 * @param string[] $types Type slugs.
		 */
		$types = (array) apply_filters( 'bidfx_enabled_types', $types );

		return array_values( array_intersect( array_map( 'strval', $types ), array_keys( Registry::all() ) ) );
	}

	/**
	 * Global Dutch price-drop interval, in seconds.
	 */
	public static function dutch_interval_seconds(): int {
		return max( 1, (int) self::get( 'dutch_interval' ) ) * MINUTE_IN_SECONDS;
	}
}
