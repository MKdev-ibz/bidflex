<?php
/**
 * Columns and filters of the auctions list.
 *
 * @package Bidflex
 */

namespace Bidflex\Admin;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Auction\Types\DutchType;
use Bidflex\Bids\BidRepository;
use Bidflex\Dates;
use Bidflex\Money;
use Bidflex\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Bidflex → All auctions.
 */
final class AuctionList {

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		$type = Auction::POST_TYPE;
		add_filter( "manage_{$type}_posts_columns", array( $this, 'columns' ) );
		add_action( "manage_{$type}_posts_custom_column", array( $this, 'column' ), 10, 2 );
		add_filter( "manage_edit-{$type}_sortable_columns", array( $this, 'sortable' ) );
		add_action( 'restrict_manage_posts', array( $this, 'state_filter' ) );
		add_action( 'pre_get_posts', array( $this, 'query' ) );
		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
	}

	/**
	 * Columns.
	 *
	 * @param array<string,string> $columns Columns.
	 * @return array<string,string>
	 */
	public function columns( $columns ) {
		return array(
			'cb'           => $columns['cb'] ?? '',
			'title'        => __( 'Auction', 'bidflex' ),
			'bidfx_type'   => __( 'Type', 'bidflex' ),
			'bidfx_state'  => __( 'Status', 'bidflex' ),
			'bidfx_start'  => __( 'Starts', 'bidflex' ),
			'bidfx_end'    => __( 'Ends', 'bidflex' ),
			'bidfx_price'  => __( 'Price', 'bidflex' ),
			'bidfx_bids'   => __( 'Bids', 'bidflex' ),
		);
	}

	/**
	 * Column content.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post ID.
	 */
	public function column( $column, $post_id ): void {
		static $cache = array();
		if ( ! isset( $cache[ $post_id ] ) ) {
			$auction           = Auction::get( (int) $post_id );
			$cache[ $post_id ] = $auction ? Scheduler::refresh( $auction ) : null;
		}
		$auction = $cache[ $post_id ];
		if ( ! $auction ) {
			return;
		}

		switch ( $column ) {
			case 'bidfx_type':
				$handler = $auction->handler();
				echo esc_html( $handler ? $handler->label() : '—' );
				break;
			case 'bidfx_state':
				printf( '<span class="bidfx-state bidfx-state--%1$s">%2$s</span>', esc_attr( $auction->state() ), esc_html( StateMachine::label( $auction->state() ) ) );
				break;
			case 'bidfx_start':
				echo esc_html( Dates::format( $auction->start() ) );
				break;
			case 'bidfx_end':
				echo esc_html( Dates::format( $auction->end() ) );
				break;
			case 'bidfx_price':
				echo esc_html( $this->price_label( $auction ) );
				break;
			case 'bidfx_bids':
				echo esc_html( (string) BidRepository::count( $auction->id() ) );
				break;
		}
	}

	/**
	 * Most relevant price for the list.
	 *
	 * @param Auction $auction Auction.
	 */
	private function price_label( Auction $auction ): string {
		if ( $auction->amount( 'final_price' ) ) {
			return Money::format( $auction->amount( 'final_price' ) );
		}
		if ( 'dutch' === $auction->type() && StateMachine::ACTIVE === $auction->state() ) {
			return Money::format( DutchType::price_at( $auction, time() ) );
		}
		$leading = BidRepository::leading( $auction->id(), \Bidflex\Bids\Permissions::is_offer_type( $auction->type() ) ? 'ASC' : 'DESC' );
		if ( $leading ) {
			return Money::format( (int) $leading->amount );
		}
		return $auction->amount( 'start_price' ) ? Money::format( $auction->amount( 'start_price' ) ) : '—';
	}

	/**
	 * Sortable columns.
	 *
	 * @param array<string,string> $columns Columns.
	 * @return array<string,string>
	 */
	public function sortable( $columns ) {
		$columns['bidfx_start'] = 'bidfx_start';
		$columns['bidfx_end']   = 'bidfx_end';
		return $columns;
	}

	/**
	 * State dropdown above the list.
	 *
	 * @param string $post_type Post type.
	 */
	public function state_filter( $post_type ): void {
		if ( Auction::POST_TYPE !== $post_type ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- List filter.
		$current = isset( $_GET['bidfx_state'] ) ? sanitize_key( wp_unslash( $_GET['bidfx_state'] ) ) : '';
		echo '<select name="bidfx_state"><option value="">' . esc_html__( 'All statuses', 'bidflex' ) . '</option>';
		foreach ( StateMachine::labels() as $state => $label ) {
			printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $state ), selected( $current, $state, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * Applies the state filter and the date sorting.
	 *
	 * @param \WP_Query $query Query.
	 */
	public function query( $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || Auction::POST_TYPE !== $query->get( 'post_type' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- List filter.
		$state = isset( $_GET['bidfx_state'] ) ? sanitize_key( wp_unslash( $_GET['bidfx_state'] ) ) : '';
		if ( '' !== $state && array_key_exists( $state, StateMachine::labels() ) ) {
			$query->set( 'meta_key', StateMachine::META_KEY ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin filter.
			$query->set( 'meta_value', $state ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Admin filter.
		}

		$orderby = $query->get( 'orderby' );
		if ( in_array( $orderby, array( 'bidfx_start', 'bidfx_end' ), true ) ) {
			$query->set(
				'meta_query', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin sorting.
				array(
					'bidfx_date' => array(
						'key'  => '_' . $orderby,
						'type' => 'NUMERIC',
					),
				)
			);
			$query->set( 'orderby', 'bidfx_date' );
		}
	}

	/**
	 * Removes Quick Edit (it would bypass validation).
	 *
	 * @param array<string,string> $actions Row actions.
	 * @param \WP_Post             $post    Post.
	 * @return array<string,string>
	 */
	public function row_actions( $actions, $post ) {
		if ( $post instanceof \WP_Post && Auction::POST_TYPE === $post->post_type ) {
			unset( $actions['inline hide-if-no-js'] );
		}
		return $actions;
	}
}
