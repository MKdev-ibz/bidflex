<?php
/**
 * Auction model.
 *
 * @package Bidflex
 */

namespace Bidflex\Auction;

use Bidflex\Auction\Types\Registry;
use Bidflex\Auction\Types\TypeInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Read access to one auction (a bidfx_auction post and its meta).
 */
final class Auction {

	const POST_TYPE = 'bidfx_auction';

	/**
	 * Amount meta keys (cents), without the _bidfx_ prefix.
	 */
	const AMOUNT_KEYS = array( 'start_price', 'min_step', 'reserve_price', 'floor_price', 'current_amount', 'final_price' );

	/**
	 * Underlying post.
	 *
	 * @var \WP_Post
	 */
	private \WP_Post $post;

	/**
	 * Constructor.
	 *
	 * @param \WP_Post $post Auction post.
	 */
	private function __construct( \WP_Post $post ) {
		$this->post = $post;
	}

	/**
	 * Loads an auction.
	 *
	 * @param int $id Post ID.
	 */
	public static function get( int $id ): ?self {
		$post = get_post( $id );
		return ( $post instanceof \WP_Post && self::POST_TYPE === $post->post_type ) ? new self( $post ) : null;
	}

	/**
	 * Auctions attached to a host post, newest first.
	 *
	 * @param int $host_id Host post ID.
	 * @return self[]
	 */
	public static function for_host( int $host_id ): array {
		$posts = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_parent'    => $host_id,
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page' => 100,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		return array_map( static fn( \WP_Post $post ) => new self( $post ), $posts );
	}

	/**
	 * Post ID.
	 */
	public function id(): int {
		return (int) $this->post->ID;
	}

	/**
	 * Underlying post.
	 */
	public function post(): \WP_Post {
		return $this->post;
	}

	/**
	 * Host post ID.
	 */
	public function host_id(): int {
		return (int) $this->post->post_parent;
	}

	/**
	 * Raw meta value.
	 *
	 * @param string $key Key without the _bidfx_ prefix.
	 * @return mixed
	 */
	public function meta( string $key ) {
		return get_post_meta( $this->id(), '_bidfx_' . $key, true );
	}

	/**
	 * Type slug (forward, reverse, dutch).
	 */
	public function type(): string {
		return (string) $this->meta( 'type' );
	}

	/**
	 * Type handler.
	 */
	public function handler(): ?TypeInterface {
		return Registry::get( $this->type() );
	}

	/**
	 * Current state.
	 */
	public function state(): string {
		$state = (string) get_post_meta( $this->id(), StateMachine::META_KEY, true );
		return '' === $state ? StateMachine::DRAFT : $state;
	}

	/**
	 * Start timestamp (UTC).
	 */
	public function start(): int {
		return (int) $this->meta( 'start' );
	}

	/**
	 * End timestamp (UTC).
	 */
	public function end(): int {
		return (int) $this->meta( 'end' );
	}

	/**
	 * Service/event date shown with the auction (0 = none).
	 */
	public function item_date(): int {
		return (int) $this->meta( 'item_date' );
	}

	/**
	 * Dutch price-drop interval in seconds, frozen when the auction was saved.
	 */
	public function interval(): int {
		return max( 1, (int) $this->meta( 'interval' ) );
	}

	/**
	 * An amount in cents (0 when empty).
	 *
	 * @param string $key One of AMOUNT_KEYS.
	 */
	public function amount( string $key ): int {
		return (int) $this->meta( $key );
	}

	/**
	 * Re-reads the auction from the database.
	 */
	public function fresh(): ?self {
		clean_post_cache( $this->id() );
		return self::get( $this->id() );
	}
}
