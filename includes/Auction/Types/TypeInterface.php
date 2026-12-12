<?php
/**
 * Contract of an auction type.
 *
 * @package Bidflex
 */

namespace Bidflex\Auction\Types;

use Bidflex\Auction\Auction;

defined( 'ABSPATH' ) || exit;

/**
 * What changes between auction types: fields, validation and how they close.
 */
interface TypeInterface {

	/**
	 * Slug stored in _bidfx_type.
	 */
	public function slug(): string;

	/**
	 * Human name.
	 */
	public function label(): string;

	/**
	 * One-line explanation for the admin.
	 */
	public function description(): string;

	/**
	 * Amount fields of this type (keys of Auction::AMOUNT_KEYS).
	 *
	 * @return array<string,array{label:string,required:bool,help?:string}>
	 */
	public function fields(): array;

	/**
	 * Validates the auction settings.
	 *
	 * @param array<string,mixed> $data Amounts (cents or null) plus start, end and interval.
	 * @return string[] Error messages.
	 */
	public function validate( array $data ): array;

	/**
	 * Decides the outcome when the time is over.
	 *
	 * @param Auction $auction Auction (state active).
	 * @return array{state:string,bid:?object} New state and winning bid, if any.
	 */
	public function close( Auction $auction ): array;
}
