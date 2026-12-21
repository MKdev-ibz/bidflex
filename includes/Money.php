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
	 * Currencies without decimals.
	 */
	const NO_DECIMALS = array( 'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );

	/**
	 * Currencies of three decimals (Bidflex uses two; Stripe needs the third).
	 */
	const THREE_DECIMALS = array( 'BHD', 'JOD', 'KWD', 'OMR', 'TND' );

	/**
	 * Currency of the auctions (ISO code).
	 */
	public static function currency(): string {
		return strtoupper( function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : (string) Settings::get( 'currency_code' ) );
	}

	/**
	 * Decimals of a currency: 0 or 2.
	 *
	 * @param string $currency ISO code ('' = the one of the auctions).
	 */
	public static function decimals( string $currency = '' ): int {
		return in_array( '' === $currency ? self::currency() : strtoupper( $currency ), self::NO_DECIMALS, true ) ? 0 : 2;
	}

	/**
	 * Smallest amount of the currency, in cents: 1, or 100 without decimals.
	 */
	public static function unit(): int {
		return 0 === self::decimals() ? 100 : 1;
	}

	/**
	 * Rounds an amount to what can really be paid in the currency.
	 *
	 * @param int $cents Amount.
	 */
	public static function round( int $cents ): int {
		return (int) round( $cents / self::unit() ) * self::unit();
	}

	/**
	 * How many of our cents one unit of a Stripe amount is worth.
	 *
	 * @param string $currency ISO code.
	 */
	private static function stripe_factor( string $currency ): float {
		$currency = strtoupper( $currency );
		if ( in_array( $currency, self::THREE_DECIMALS, true ) ) {
			return 0.1;
		}
		// Stripe still takes these two in cents, although they have no decimals.
		return 0 === self::decimals( $currency ) && ! in_array( $currency, array( 'ISK', 'UGX' ), true ) ? 100 : 1;
	}

	/**
	 * Cents to the amount Stripe expects, which depends on the currency.
	 *
	 * @param int    $cents    Amount.
	 * @param string $currency ISO code.
	 */
	public static function to_stripe( int $cents, string $currency ): int {
		return (int) round( $cents / self::stripe_factor( $currency ) );
	}

	/**
	 * Amount from Stripe to cents.
	 *
	 * @param int    $amount   Amount as Stripe gives it.
	 * @param string $currency ISO code.
	 */
	public static function from_stripe( int $amount, string $currency ): int {
		return (int) round( $amount * self::stripe_factor( $currency ) );
	}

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
		$decimals = (int) str_pad( $parts[1] ?? '', 2, '0' );
		if ( $decimals > 0 && 0 === self::decimals() ) {
			return null; // "100.50" does not exist in this currency.
		}
		return ( (int) $parts[0] ) * 100 + $decimals;
	}

	/**
	 * Parses an amount typed by a visitor, with or without thousands separators
	 * ("1.250,50", "1,250.50", "1250,5", "1 250", "€ 1.250").
	 *
	 * Rules: when both "." and "," appear, the last one is the decimal separator.
	 * When only one appears, it is a thousands separator if it repeats or is
	 * followed by exactly three digits; otherwise it is the decimal separator.
	 *
	 * @param string $value Raw value.
	 * @return int|null Cents, or null when empty or invalid.
	 */
	public static function parse( string $value ): ?int {
		$value = (string) preg_replace( '/[^\d.,]/u', '', $value );
		if ( '' === $value ) {
			return null;
		}

		$dot   = strrpos( $value, '.' );
		$comma = strrpos( $value, ',' );

		if ( false !== $dot && false !== $comma ) {
			$decimal = $dot > $comma ? '.' : ',';
		} elseif ( false !== $dot || false !== $comma ) {
			$sep     = false !== $dot ? '.' : ',';
			$after   = substr( $value, (int) strrpos( $value, $sep ) + 1 );
			$decimal = ( substr_count( $value, $sep ) > 1 || 3 === strlen( $after ) ) ? '' : $sep;
		} else {
			$decimal = '';
		}

		$thousands = array_diff( array( '.', ',' ), array( $decimal ) );
		$value     = str_replace( $thousands, '', $value );

		return self::to_cents( $value );
	}

	/**
	 * Currency format for the browser (mirrors format()).
	 *
	 * @return array{symbol:string,position:string,thousand:string,decimal:string,decimals:int}
	 */
	public static function js_config(): array {
		if ( function_exists( 'get_woocommerce_currency_symbol' ) ) {
			return array(
				'symbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
				'position' => (string) get_option( 'woocommerce_currency_pos', 'left' ),
				'thousand' => wc_get_price_thousand_separator(),
				'decimal'  => wc_get_price_decimal_separator(),
				'decimals' => self::decimals(),
			);
		}
		return array(
			'symbol'   => (string) Settings::get( 'currency_symbol' ),
			'position' => (string) Settings::get( 'currency_position' ),
			'thousand' => (string) Settings::get( 'thousand_sep' ),
			'decimal'  => (string) Settings::get( 'decimal_sep' ),
			'decimals' => self::decimals(),
		);
	}

	/**
	 * Cents in the shop's own number format, without symbol ("1.250,50"), for inputs.
	 *
	 * @param int $cents Amount.
	 */
	public static function to_local_input( int $cents ): string {
		$cfg = self::js_config();
		return number_format( $cents / 100, $cfg['decimals'], $cfg['decimal'], $cfg['thousand'] );
	}

	/**
	 * Cents to the "1234.56" form used by number inputs.
	 *
	 * @param int $cents Amount.
	 */
	public static function to_input( int $cents ): string {
		return 0 === self::decimals() ? (string) (int) round( $cents / 100 ) : sprintf( '%d.%02d', intdiv( $cents, 100 ), $cents % 100 );
	}

	/**
	 * Formats an amount with the currency of WooCommerce or of the plugin settings.
	 *
	 * @param int $cents Amount.
	 */
	public static function format( int $cents ): string {
		$cfg    = self::js_config();
		$number = number_format( $cents / 100, $cfg['decimals'], $cfg['decimal'], $cfg['thousand'] );

		switch ( $cfg['position'] ) {
			case 'left':
				return $cfg['symbol'] . $number;
			case 'left_space':
				return $cfg['symbol'] . ' ' . $number;
			case 'right':
				return $number . $cfg['symbol'];
			default:
				return $number . ' ' . $cfg['symbol'];
		}
	}
}
