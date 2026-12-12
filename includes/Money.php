<?php
/**
 * Money helpers. Amounts are always integers in cents.
 *
 * @package Bidflex
 */

namespace Bidflex;

defined( 'ABSPATH' ) || exit;

/**
 * Converts and formats amounts.
 */
final class Money {

	/**
	 * Parses a decimal string ("1234.5", "1234,50") into cents.
	 *
	 * @param string $value Raw value.
	 * @return int|null Cents, or null when empty or invalid.
	 */
	public static function to_cents( string $value ): ?int {
		$value = str_replace( array( ' ', ',' ), array( '', '.' ), trim( $value ) );
		if ( '' === $value || ! preg_match( '/^\d+(\.\d{1,2})?$/', $value ) ) {
			return null;
		}
		$parts    = explode( '.', $value );
		$decimals = str_pad( $parts[1] ?? '', 2, '0' );
		return ( (int) $parts[0] ) * 100 + (int) $decimals;
	}

	/**
	 * Cents to the "1234.56" form used by number inputs.
	 *
	 * @param int $cents Amount.
	 */
	public static function to_input( int $cents ): string {
		return sprintf( '%d.%02d', intdiv( $cents, 100 ), $cents % 100 );
	}

	/**
	 * Formats an amount with the currency of WooCommerce or of the plugin settings.
	 *
	 * @param int $cents Amount.
	 */
	public static function format( int $cents ): string {
		if ( function_exists( 'get_woocommerce_currency_symbol' ) ) {
			$symbol   = html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' );
			$position = (string) get_option( 'woocommerce_currency_pos', 'left' );
			$thousand = wc_get_price_thousand_separator();
			$decimal  = wc_get_price_decimal_separator();
		} else {
			$symbol   = (string) Settings::get( 'currency_symbol' );
			$position = (string) Settings::get( 'currency_position' );
			$thousand = (string) Settings::get( 'thousand_sep' );
			$decimal  = (string) Settings::get( 'decimal_sep' );
		}

		$number = number_format( $cents / 100, 2, $decimal, $thousand );

		switch ( $position ) {
			case 'left':
				return $symbol . $number;
			case 'left_space':
				return $symbol . ' ' . $number;
			case 'right':
				return $number . $symbol;
			default:
				return $number . ' ' . $symbol;
		}
	}
}
