<?php
/**
 * Date helpers. Timestamps are stored in UTC and shown in the site time zone.
 *
 * @package Bidflex
 */

namespace Bidflex;

defined( 'ABSPATH' ) || exit;

/**
 * Converts between timestamps and the site time zone.
 */
final class Dates {

	/**
	 * Timestamp to the value of a datetime-local input.
	 *
	 * @param int $timestamp UTC timestamp (0 = empty).
	 */
	public static function to_input( int $timestamp ): string {
		return $timestamp > 0 ? (string) wp_date( 'Y-m-d\TH:i', $timestamp ) : '';
	}

	/**
	 * Datetime-local input value (site time zone) to a timestamp.
	 *
	 * @param string $value Raw value.
	 * @return int|null Timestamp, or null when empty or invalid.
	 */
	public static function from_input( string $value ): ?int {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', $value, wp_timezone() );
		return $date ? $date->getTimestamp() : null;
	}

	/**
	 * Human date and time in the site format.
	 *
	 * @param int $timestamp UTC timestamp.
	 */
	public static function format( int $timestamp ): string {
		if ( $timestamp <= 0 ) {
			return '—';
		}
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}
}
