<?php
/**
 * Internal post type that stores auctions.
 *
 * @package Bidflex
 */

namespace Bidflex\Auction;

defined( 'ABSPATH' ) || exit;

/**
 * Registers bidfx_auction: not public, managed from the admin only.
 */
final class PostType {

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register' ) );
	}

	/**
	 * Registers the post type. Every capability maps to bidfx_manage.
	 */
	public function register(): void {
		$cap = 'bidfx_manage';

		register_post_type(
			Auction::POST_TYPE,
			array(
				'labels'              => array(
					'name'               => __( 'Auctions', 'bidflex' ),
					'singular_name'      => __( 'Auction', 'bidflex' ),
					'menu_name'          => __( 'Bidflex', 'bidflex' ),
					'all_items'          => __( 'All auctions', 'bidflex' ),
					'add_new'            => __( 'Add auction', 'bidflex' ),
					'add_new_item'       => __( 'Add auction', 'bidflex' ),
					'edit_item'          => __( 'Edit auction', 'bidflex' ),
					'new_item'           => __( 'New auction', 'bidflex' ),
					'search_items'       => __( 'Search auctions', 'bidflex' ),
					'not_found'          => __( 'No auctions found.', 'bidflex' ),
					'not_found_in_trash' => __( 'No auctions found in Trash.', 'bidflex' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => false,
				'menu_position'       => 56,
				'menu_icon'           => 'dashicons-hammer',
				'hierarchical'        => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'supports'            => false,
				'map_meta_cap'        => false,
				'capabilities'        => array(
					'edit_post'              => $cap,
					'read_post'              => $cap,
					'delete_post'            => $cap,
					'edit_posts'             => $cap,
					'edit_others_posts'      => $cap,
					'delete_posts'           => $cap,
					'publish_posts'          => $cap,
					'read_private_posts'     => $cap,
					'create_posts'           => $cap,
					'delete_private_posts'   => $cap,
					'delete_published_posts' => $cap,
					'delete_others_posts'    => $cap,
					'edit_private_posts'     => $cap,
					'edit_published_posts'   => $cap,
				),
			)
		);
	}
}
