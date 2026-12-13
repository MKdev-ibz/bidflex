<?php
/**
 * Registry of auction types.
 *
 * @package Bidflex
 */

namespace Bidflex\Auction\Types;

defined( 'ABSPATH' ) || exit;

/**
 * Holds one instance of each auction type.
 */
final class Registry {

	/**
	 * Instances by slug.
	 *
	 * @var array<string,TypeInterface>|null
	 */
	private static ?array $types = null;

	/**
	 * All types.
	 *
	 * @return array<string,TypeInterface>
	 */
	public static function all(): array {
		if ( null === self::$types ) {
			$types = array();
			foreach ( array( new ForwardType(), new ReverseType(), new OffersType(), new DutchType() ) as $type ) {
				$types[ $type->slug() ] = $type;
			}

			/**
			 * Filters the registered auction types.
			 *
			 * @param array<string,TypeInterface> $types Types by slug.
			 */
			$filtered = apply_filters( 'bidfx_types', $types );

			self::$types = array_filter(
				is_array( $filtered ) ? $filtered : $types,
				static fn( $type ) => $type instanceof TypeInterface
			);
		}
		return self::$types;
	}

	/**
	 * One type.
	 *
	 * @param string $slug Type slug.
	 */
	public static function get( string $slug ): ?TypeInterface {
		return self::all()[ $slug ] ?? null;
	}
}
