<?php
/**
 * "Auctions" box on the enabled post types.
 *
 * @package Bidflex
 */

namespace Bidflex\Admin;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Dates;
use Bidflex\Scheduler;
use Bidflex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the auctions of a post and links to create a new one.
 */
final class HostMetabox {

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_box' ), 10, 2 );
	}

	/**
	 * Adds the box to the enabled post types.
	 *
	 * @param string   $post_type Post type.
	 * @param \WP_Post $post      Post.
	 */
	public function add_box( $post_type, $post ): void {
		if ( ! in_array( $post_type, Settings::post_types(), true ) || ! current_user_can( 'bidfx_manage' ) ) {
			return;
		}
		add_meta_box( 'bidfx_host_auctions', __( 'Auctions', 'bidflex' ), array( $this, 'render' ), $post_type, 'normal', 'default' );
	}

	/**
	 * Box content.
	 *
	 * @param \WP_Post $post Host post.
	 */
	public function render( \WP_Post $post ): void {
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p>' . esc_html__( 'Save this post first to add auctions to it.', 'bidflex' ) . '</p>';
			return;
		}

		$auctions = Auction::for_host( $post->ID );

		if ( array() === $auctions ) {
			echo '<p>' . esc_html__( 'This post has no auctions yet.', 'bidflex' ) . '</p>';
		} else {
			?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Auction', 'bidflex' ); ?></th>
						<th><?php esc_html_e( 'Type', 'bidflex' ); ?></th>
						<th><?php esc_html_e( 'Status', 'bidflex' ); ?></th>
						<th><?php esc_html_e( 'Starts', 'bidflex' ); ?></th>
						<th><?php esc_html_e( 'Ends', 'bidflex' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $auctions as $auction ) :
						$auction = Scheduler::refresh( $auction );
						$handler = $auction->handler();
						?>
						<tr>
							<td><a href="<?php echo esc_url( (string) get_edit_post_link( $auction->id() ) ); ?>">#<?php echo esc_html( (string) $auction->id() ); ?></a></td>
							<td><?php echo esc_html( $handler ? $handler->label() : '—' ); ?></td>
							<td><?php echo esc_html( StateMachine::label( $auction->state() ) ); ?></td>
							<td><?php echo esc_html( Dates::format( $auction->start() ) ); ?></td>
							<td><?php echo esc_html( Dates::format( $auction->end() ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		}

		$url = admin_url( 'post-new.php?post_type=' . Auction::POST_TYPE . '&bidfx_host=' . $post->ID );
		printf( '<p><a class="button" href="%1$s">%2$s</a></p>', esc_url( $url ), esc_html__( 'Add auction', 'bidflex' ) );
	}
}
