<?php
/**
 * Auction edit screen.
 *
 * @package Bidflex
 */

namespace Bidflex\Admin;

use Bidflex\Auction\Auction;
use Bidflex\Auction\StateMachine;
use Bidflex\Auction\Types\DutchType;
use Bidflex\Auction\Types\Registry;
use Bidflex\Bids\BidRepository;
use Bidflex\Bids\BidService;
use Bidflex\Dates;
use Bidflex\Lock;
use Bidflex\Money;
use Bidflex\Scheduler;
use Bidflex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Meta boxes, validation and saving of an auction.
 */
final class AuctionEditor {

	const NONCE = 'bidfx_auction_nonce';

	/**
	 * Fields that cannot change once the auction has bids.
	 */
	const LOCKED_WITH_BIDS = array( 'type', 'start', 'interval', 'start_price', 'min_step', 'reserve_price', 'floor_price' );

	/**
	 * Parsed submissions by post ID (wp_insert_post_data and save_post read the same data).
	 *
	 * @var array<int,array{data:array<string,mixed>,errors:string[]}>
	 */
	private array $collected = array();

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'add_meta_boxes_' . Auction::POST_TYPE, array( $this, 'add_boxes' ) );
		add_filter( 'wp_insert_post_data', array( $this, 'filter_post_data' ), 10, 2 );
		add_action( 'save_post_' . Auction::POST_TYPE, array( $this, 'save' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_bidfx_cancel', array( $this, 'handle_cancel' ) );
		add_action( 'admin_post_bidfx_void_bid', array( $this, 'handle_void_bid' ) );
		add_filter( 'post_updated_messages', array( $this, 'messages' ) );
	}

	/**
	 * Admin CSS and JS on auction screens.
	 *
	 * @param string $hook Current admin page.
	 */
	public function assets( $hook ): void {
		$screen = get_current_screen();
		if ( ! $screen || Auction::POST_TYPE !== $screen->post_type ) {
			return;
		}
		wp_enqueue_style( 'bidfx-admin', BIDFX_URL . 'assets/css/admin.css', array(), BIDFX_VERSION );
		if ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_script( 'bidfx-admin-auction', BIDFX_URL . 'assets/js/admin-auction.js', array(), BIDFX_VERSION, true );
		}
	}

	/**
	 * Meta boxes.
	 */
	public function add_boxes(): void {
		add_meta_box( 'bidfx_details', __( 'Auction details', 'bidflex' ), array( $this, 'box_details' ), Auction::POST_TYPE, 'normal', 'high' );
		add_meta_box( 'bidfx_status', __( 'Auction status', 'bidflex' ), array( $this, 'box_status' ), Auction::POST_TYPE, 'side', 'high' );
		add_meta_box( 'bidfx_bids', __( 'Bids', 'bidflex' ), array( $this, 'box_bids' ), Auction::POST_TYPE, 'normal', 'default' );
	}

	/**
	 * Details box: host, type, dates and amounts.
	 *
	 * @param \WP_Post $post Auction post.
	 */
	public function box_details( \WP_Post $post ): void {
		$auction  = Auction::get( $post->ID );
		$has_bids = BidRepository::count( $post->ID ) > 0;
		$type     = $auction ? $auction->type() : '';
		$enabled  = Settings::enabled_types();
		$host_id  = $auction ? $auction->host_id() : 0;

		if ( ! $host_id ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Prefill from the "Add auction" link of the host post.
			$host_id = isset( $_GET['bidfx_host'] ) ? absint( $_GET['bidfx_host'] ) : 0;
		}

		wp_nonce_field( 'bidfx_save_' . $post->ID, self::NONCE );

		if ( $has_bids ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'This auction already has bids: the type, start date and prices can no longer be changed.', 'bidflex' ) . '</p></div>';
		}

		if ( array() === $enabled && '' === $type ) {
			echo '<p>' . esc_html__( 'No auction type is enabled. Check the Bidflex settings.', 'bidflex' ) . '</p>';
			return;
		}

		$lock = static fn( string $key ): string => ( $has_bids && in_array( $key, self::LOCKED_WITH_BIDS, true ) ) ? ' disabled' : '';
		?>
		<table class="form-table bidfx-form" role="presentation">
			<tr>
				<th scope="row"><label for="bidfx-host"><?php esc_html_e( 'Auctioned post', 'bidflex' ); ?></label></th>
				<td><?php $this->render_host_field( $host_id ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Type', 'bidflex' ); ?></th>
				<td><?php $this->render_type_field( $type, $enabled ); ?></td>
			</tr>
			<tr>
				<th scope="row"><label for="bidfx-start"><?php esc_html_e( 'Starts', 'bidflex' ); ?></label></th>
				<td><input type="datetime-local" id="bidfx-start" name="bidfx[start]" value="<?php echo esc_attr( Dates::to_input( $auction ? $auction->start() : 0 ) ); ?>" required<?php echo esc_attr( $lock( 'start' ) ); ?>></td>
			</tr>
			<tr>
				<th scope="row"><label for="bidfx-end"><?php esc_html_e( 'Ends', 'bidflex' ); ?></label></th>
				<td>
					<input type="datetime-local" id="bidfx-end" name="bidfx[end]" value="<?php echo esc_attr( Dates::to_input( $auction ? $auction->end() : 0 ) ); ?>" required>
					<p class="description">
						<?php
						printf(
							/* translators: %s: time zone name. */
							esc_html__( 'Times in the site time zone (%s).', 'bidflex' ),
							esc_html( wp_timezone_string() )
						);
						?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="bidfx-item-date"><?php esc_html_e( 'Service or event date', 'bidflex' ); ?></label></th>
				<td>
					<input type="datetime-local" id="bidfx-item-date" name="bidfx[item_date]" value="<?php echo esc_attr( Dates::to_input( $auction ? $auction->item_date() : 0 ) ); ?>">
					<p class="description"><?php esc_html_e( 'Optional. For example, the day of the trip or the rental that is being auctioned.', 'bidflex' ); ?></p>
				</td>
			</tr>
			<?php
			foreach ( Registry::all() as $slug => $handler ) {
				foreach ( $handler->fields() as $key => $field ) {
					$value = ( $auction && $auction->type() === $slug && '' !== (string) $auction->meta( $key ) ) ? Money::to_input( $auction->amount( $key ) ) : '';
					?>
					<tr class="bidfx-type-field" data-bidfx-type="<?php echo esc_attr( $slug ); ?>">
						<th scope="row"><label for="bidfx-<?php echo esc_attr( $slug . '-' . $key ); ?>"><?php echo esc_html( $field['label'] ); ?></label></th>
						<td>
							<input type="number" step="0.01" min="0" class="regular-text" id="bidfx-<?php echo esc_attr( $slug . '-' . $key ); ?>" name="bidfx[amounts][<?php echo esc_attr( $slug ); ?>][<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $value ); ?>"<?php echo $field['required'] ? ' data-required="1"' : ''; ?><?php echo esc_attr( $lock( $key ) ); ?>>
							<?php if ( ! empty( $field['help'] ) ) : ?>
								<p class="description"><?php echo esc_html( $field['help'] ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<?php
				}
			}

			/**
			 * Lets add-ons print extra rows in the details box.
			 *
			 * @param Auction|null $auction  Auction (null when new).
			 * @param bool         $has_bids Whether it has bids.
			 */
			do_action( 'bidfx_auction_fields', $auction, $has_bids );
			?>
		</table>
		<?php
		if ( $auction && 'dutch' === $auction->type() ) {
			$this->render_dutch_schedule( $auction );
		}
	}

	/**
	 * Host post field.
	 *
	 * @param int $host_id Host post ID.
	 */
	private function render_host_field( int $host_id ): void {
		$host = $host_id ? get_post( $host_id ) : null;
		if ( $host ) {
			printf(
				'<input type="hidden" name="bidfx[host_id]" value="%1$d"><strong>%2$s</strong> <span class="description">(%3$s)</span> <a href="%4$s">%5$s</a>',
				(int) $host->ID,
				esc_html( get_the_title( $host ) ),
				esc_html( get_post_type_object( $host->post_type )->labels->singular_name ?? $host->post_type ),
				esc_url( (string) get_edit_post_link( $host->ID ) ),
				esc_html__( 'Edit post', 'bidflex' )
			);
			return;
		}
		?>
		<input type="number" min="1" id="bidfx-host" name="bidfx[host_id]" value="" class="small-text" required>
		<p class="description"><?php esc_html_e( 'ID of the post being auctioned. Tip: create auctions from the “Auctions” box of the post itself.', 'bidflex' ); ?></p>
		<?php
	}

	/**
	 * Type field: fixed label, or a select when an add-on enables several types.
	 *
	 * @param string   $type    Saved type ('' when new).
	 * @param string[] $enabled Enabled types.
	 */
	private function render_type_field( string $type, array $enabled ): void {
		if ( '' !== $type ) {
			$handler = Registry::get( $type );
			printf( '<input type="hidden" id="bidfx-type" value="%1$s"><strong>%2$s</strong>', esc_attr( $type ), esc_html( $handler ? $handler->label() : $type ) );
			return;
		}

		if ( 1 === count( $enabled ) ) {
			$handler = Registry::get( $enabled[0] );
			printf(
				'<input type="hidden" id="bidfx-type" name="bidfx[type]" value="%1$s"><strong>%2$s</strong><p class="description">%3$s</p>',
				esc_attr( $enabled[0] ),
				esc_html( $handler->label() ),
				esc_html( $handler->description() )
			);
			return;
		}

		echo '<select id="bidfx-type" name="bidfx[type]">';
		foreach ( $enabled as $slug ) {
			printf( '<option value="%1$s">%2$s</option>', esc_attr( $slug ), esc_html( Registry::get( $slug )->label() ) );
		}
		echo '</select>';
	}

	/**
	 * Table of Dutch price steps.
	 *
	 * @param Auction $auction Dutch auction.
	 */
	private function render_dutch_schedule( Auction $auction ): void {
		$rows = DutchType::schedule( $auction->start(), $auction->end(), $auction->interval(), $auction->amount( 'start_price' ), $auction->amount( 'floor_price' ) );
		if ( array() === $rows ) {
			return;
		}
		$remainder = ( $auction->end() - $auction->start() ) % $auction->interval();
		?>
		<h3><?php esc_html_e( 'Price steps', 'bidflex' ); ?></h3>
		<p class="description">
			<?php
			printf(
				/* translators: 1: number of steps, 2: minutes. */
				esc_html__( '%1$d steps, one every %2$d minutes.', 'bidflex' ),
				count( $rows ),
				(int) round( $auction->interval() / MINUTE_IN_SECONDS )
			);
			if ( $remainder > 0 ) {
				echo ' ' . esc_html__( 'The duration is not a multiple of the interval, so the last step lasts longer.', 'bidflex' );
			}
			?>
		</p>
		<table class="widefat striped bidfx-steps">
			<thead><tr><th><?php esc_html_e( 'From', 'bidflex' ); ?></th><th><?php esc_html_e( 'Price', 'bidflex' ); ?></th></tr></thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr><td><?php echo esc_html( Dates::format( $row['time'] ) ); ?></td><td><?php echo esc_html( Money::format( $row['price'] ) ); ?></td></tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Status box.
	 *
	 * @param \WP_Post $post Auction post.
	 */
	public function box_status( \WP_Post $post ): void {
		$auction = Auction::get( $post->ID );
		if ( ! $auction ) {
			return;
		}
		$auction = Scheduler::refresh( $auction );
		$state   = $auction->state();
		$count   = BidRepository::count( $auction->id() );
		$handler = $auction->handler();
		$leading = ( $handler && $count ) ? BidRepository::leading( $auction->id(), \Bidflex\Bids\Permissions::is_offer_type( $auction->type() ) ? 'ASC' : 'DESC' ) : null;
		?>
		<p><span class="bidfx-state bidfx-state--<?php echo esc_attr( $state ); ?>"><?php echo esc_html( StateMachine::label( $state ) ); ?></span></p>
		<ul class="bidfx-status-list">
			<li><?php esc_html_e( 'Bids:', 'bidflex' ); ?> <strong><?php echo esc_html( (string) $count ); ?></strong></li>
			<?php if ( 'dutch' === $auction->type() && StateMachine::ACTIVE === $state ) : ?>
				<li><?php esc_html_e( 'Current price:', 'bidflex' ); ?> <strong><?php echo esc_html( Money::format( DutchType::price_at( $auction, time() ) ) ); ?></strong></li>
			<?php endif; ?>
			<?php if ( $leading ) : ?>
				<li><?php esc_html_e( 'Leading:', 'bidflex' ); ?> <strong><?php echo esc_html( Money::format( (int) $leading->amount ) ); ?></strong></li>
			<?php endif; ?>
			<?php if ( $auction->amount( 'final_price' ) ) : ?>
				<li><?php esc_html_e( 'Final price:', 'bidflex' ); ?> <strong><?php echo esc_html( Money::format( $auction->amount( 'final_price' ) ) ); ?></strong></li>
				<li><?php esc_html_e( 'Winner:', 'bidflex' ); ?> <strong><?php echo esc_html( $this->user_label( (int) $auction->meta( 'winner_user_id' ) ) ); ?></strong></li>
			<?php endif; ?>
		</ul>
		<?php
		if ( 'publish' === $post->post_status && ! StateMachine::is_final( $state ) ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=bidfx_cancel&auction=' . $auction->id() ), 'bidfx_cancel_' . $auction->id() );
			printf(
				'<p><a href="%1$s" class="button bidfx-cancel" onclick="return confirm(%2$s);">%3$s</a></p>',
				esc_url( $url ),
				esc_attr( wp_json_encode( __( 'Cancel this auction? Bidders will not be able to bid any more and this cannot be undone.', 'bidflex' ) ) ),
				esc_html__( 'Cancel auction', 'bidflex' )
			);
		}

		/**
		 * Lets add-ons add actions to the status box.
		 *
		 * @param Auction $auction Auction.
		 */
		do_action( 'bidfx_auction_status_box', $auction );
	}

	/**
	 * Bids box.
	 *
	 * @param \WP_Post $post Auction post.
	 */
	public function box_bids( \WP_Post $post ): void {
		$bids = BidRepository::for_auction( $post->ID );
		if ( array() === $bids ) {
			echo '<p>' . esc_html__( 'No bids yet.', 'bidflex' ) . '</p>';
			return;
		}
		$auction  = Auction::get( $post->ID );
		$can_void = $auction && StateMachine::ACTIVE === $auction->state();
		$kinds    = array(
			'manual' => __( 'Bid', 'bidflex' ),
			'accept' => __( 'Accepted price', 'bidflex' ),
			'offer'  => __( 'Offer', 'bidflex' ),
		);

		/**
		 * Filters the labels of the bid kinds in the admin list.
		 *
		 * @param array<string,string> $kinds Kind => label.
		 */
		$kinds = (array) apply_filters( 'bidfx_bid_kinds', $kinds );
		$statuses = array(
			'active'  => __( 'Leading', 'bidflex' ),
			'outbid'  => __( 'Outbid', 'bidflex' ),
			'winning' => __( 'Winner', 'bidflex' ),
			'void'    => __( 'Voided', 'bidflex' ),
		);
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Date', 'bidflex' ); ?></th>
					<th><?php esc_html_e( 'User', 'bidflex' ); ?></th>
					<th><?php esc_html_e( 'Amount', 'bidflex' ); ?></th>
					<th><?php esc_html_e( 'Kind', 'bidflex' ); ?></th>
					<th><?php esc_html_e( 'Status', 'bidflex' ); ?></th>
					<th><?php esc_html_e( 'Note', 'bidflex' ); ?></th>
					<?php if ( $can_void ) : ?>
						<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'bidflex' ); ?></span></th>
					<?php endif; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $bids as $bid ) : ?>
					<tr class="<?php echo 'void' === $bid->status ? 'bidfx-bid--void' : ''; ?>">
						<td><?php echo esc_html( Dates::format( (int) strtotime( $bid->created_at . ' UTC' ) ) ); ?></td>
						<td><?php echo esc_html( $this->user_label( (int) $bid->user_id ) ); ?></td>
						<td><?php echo esc_html( Money::format( (int) $bid->amount ) ); ?></td>
						<td><?php echo esc_html( $kinds[ $bid->kind ] ?? $bid->kind ); ?></td>
						<td><?php echo esc_html( $statuses[ $bid->status ] ?? $bid->status ); ?></td>
						<td><?php echo esc_html( (string) $bid->note ); ?></td>
						<?php if ( $can_void ) : ?>
							<td>
								<?php
								if ( in_array( $bid->status, BidRepository::LIVE_STATUSES, true ) ) {
									$url = wp_nonce_url( admin_url( 'admin-post.php?action=bidfx_void_bid&bid=' . (int) $bid->id ), 'bidfx_void_bid_' . (int) $bid->id );
									printf(
										'<a href="%1$s" class="bidfx-void" onclick="return confirm(%2$s);">%3$s</a>',
										esc_url( $url ),
										esc_attr( (string) wp_json_encode( __( 'Void this bid? It will no longer count and cannot be restored.', 'bidflex' ) ) ),
										esc_html__( 'Void', 'bidflex' )
									);
								}
								?>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * "Name (email)" of a user, for the admin only.
	 *
	 * @param int $user_id User ID.
	 */
	private function user_label( int $user_id ): string {
		$user = $user_id ? get_userdata( $user_id ) : false;
		return $user ? sprintf( '%s (%s)', $user->display_name, $user->user_email ) : __( 'Deleted user', 'bidflex' );
	}

	/**
	 * Whether the current request is a valid save of this auction.
	 *
	 * @param int $post_id Post ID.
	 */
	private function is_valid_save( int $post_id ): bool {
		if ( ! $post_id || ! isset( $_POST[ self::NONCE ] ) ) {
			return false;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) );
		return (bool) wp_verify_nonce( $nonce, 'bidfx_save_' . $post_id ) && current_user_can( 'edit_post', $post_id );
	}

	/**
	 * One posted scalar field (the nonce was checked in is_valid_save()).
	 *
	 * @param string ...$path Keys inside $_POST['bidfx'].
	 */
	private function posted( string ...$path ): string {
		$value = isset( $_POST['bidfx'] ) ? wp_unslash( $_POST['bidfx'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked in is_valid_save(); each leaf is sanitized below.
		foreach ( $path as $key ) {
			if ( ! is_array( $value ) || ! isset( $value[ $key ] ) ) {
				return '';
			}
			$value = $value[ $key ];
		}
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}

	/**
	 * Parses and validates the submission once per request.
	 *
	 * @param int $post_id Post ID.
	 * @return array{data:array<string,mixed>,errors:string[]}
	 */
	private function collect( int $post_id ): array {
		if ( isset( $this->collected[ $post_id ] ) ) {
			return $this->collected[ $post_id ];
		}

		$auction  = Auction::get( $post_id );
		$has_bids = BidRepository::count( $post_id ) > 0;
		$errors   = array();

		// Type: fixed once saved; otherwise one of the enabled types.
		$type = $auction ? $auction->type() : '';
		if ( '' === $type ) {
			$posted  = sanitize_key( $this->posted( 'type' ) );
			$enabled = Settings::enabled_types();
			$type    = in_array( $posted, $enabled, true ) ? $posted : ( $enabled[0] ?? '' );
		}
		$handler = Registry::get( $type );

		$data = array(
			'host_id'   => absint( $this->posted( 'host_id' ) ),
			'type'      => $type,
			'start'     => Dates::from_input( $this->posted( 'start' ) ),
			'end'       => Dates::from_input( $this->posted( 'end' ) ),
			'item_date' => Dates::from_input( $this->posted( 'item_date' ) ),
			'interval'  => Settings::dutch_interval_seconds(),
		);
		foreach ( $handler ? array_keys( $handler->fields() ) : array() as $key ) {
			$data[ $key ] = Money::to_cents( $this->posted( 'amounts', $type, $key ) );
		}

		// Locked values come from the database, whatever was posted.
		if ( $has_bids && $auction ) {
			foreach ( self::LOCKED_WITH_BIDS as $key ) {
				if ( 'type' === $key ) {
					continue;
				}
				$stored       = $auction->meta( $key );
				$data[ $key ] = '' === (string) $stored ? null : (int) $stored;
			}
		}

		// Validation.
		$host = $data['host_id'] ? get_post( $data['host_id'] ) : null;
		if ( ! $host || ! in_array( $host->post_type, Settings::post_types(), true ) ) {
			$errors[]        = __( 'Choose a post of one of the post types enabled in the Bidflex settings.', 'bidflex' );
			$data['host_id'] = $auction ? $auction->host_id() : 0;
		}
		if ( ! $handler ) {
			$errors[] = __( 'No auction type is enabled.', 'bidflex' );
		}
		if ( ! $data['start'] || ! $data['end'] ) {
			$errors[] = __( 'Enter the start and end dates.', 'bidflex' );
		} elseif ( $data['end'] <= $data['start'] ) {
			$errors[] = __( 'The end must be after the start.', 'bidflex' );
		}
		if ( $handler ) {
			$errors = array_merge( $errors, $handler->validate( $data ) );
		}

		/**
		 * Filters the validation errors of an auction.
		 *
		 * @param string[]            $errors  Error messages.
		 * @param array<string,mixed> $data    Parsed data.
		 * @param int                 $post_id Auction ID.
		 */
		$errors = (array) apply_filters( 'bidfx_validate_auction', $errors, $data, $post_id );

		$this->collected[ $post_id ] = array(
			'data'   => $data,
			'errors' => $errors,
		);
		return $this->collected[ $post_id ];
	}

	/**
	 * Sets the parent, the title and, when invalid, keeps the auction as a draft.
	 *
	 * @param array<string,mixed> $data    Post data to save.
	 * @param array<string,mixed> $postarr Raw post array.
	 * @return array<string,mixed>
	 */
	public function filter_post_data( $data, $postarr ) {
		if ( Auction::POST_TYPE !== ( $data['post_type'] ?? '' ) ) {
			return $data;
		}
		$post_id = (int) ( $postarr['ID'] ?? 0 );
		if ( ! $this->is_valid_save( $post_id ) ) {
			return $data;
		}

		$parsed = $this->collect( $post_id );
		$host   = (int) $parsed['data']['host_id'];

		$data['post_parent'] = $host;
		$data['post_title']  = sprintf(
			/* translators: 1: auction ID, 2: auctioned post title. */
			__( 'Auction #%1$d – %2$s', 'bidflex' ),
			$post_id,
			$host ? get_the_title( $host ) : __( '(no post)', 'bidflex' )
		);

		if ( array() !== $parsed['errors'] && in_array( $data['post_status'], array( 'publish', 'future', 'pending' ), true ) ) {
			$data['post_status'] = 'draft';
		}
		if ( 'future' === $data['post_status'] ) {
			// The auction start date rules, not the post date.
			$data['post_status'] = 'publish';
		}

		return $data;
	}

	/**
	 * Saves the meta and syncs the state.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function save( $post_id, $post ): void {
		$post_id = (int) $post_id;
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || ! $this->is_valid_save( $post_id ) ) {
			return;
		}

		$parsed = $this->collect( $post_id );
		$data   = $parsed['data'];

		if ( ! Lock::acquire( $post_id ) ) {
			$parsed['errors'][] = __( 'The auction is busy (someone is bidding). Try again.', 'bidflex' );
		} else {
			try {
				$has_bids = BidRepository::count( $post_id ) > 0;
				foreach ( $data as $key => $value ) {
					if ( 'host_id' === $key || ( $has_bids && in_array( $key, self::LOCKED_WITH_BIDS, true ) ) ) {
						continue;
					}
					if ( null === $value || '' === $value ) {
						delete_post_meta( $post_id, '_bidfx_' . $key );
					} else {
						update_post_meta( $post_id, '_bidfx_' . $key, $value );
					}
				}
				// Clear the amount fields of other types (e.g. a reserve price left from another type).
				$keep = array_keys( $data );
				foreach ( Auction::AMOUNT_KEYS as $key ) {
					if ( ! in_array( $key, $keep, true ) && ! in_array( $key, array( 'current_amount', 'final_price' ), true ) ) {
						delete_post_meta( $post_id, '_bidfx_' . $key );
					}
				}
				if ( '' === (string) get_post_meta( $post_id, StateMachine::META_KEY, true ) ) {
					add_post_meta( $post_id, StateMachine::META_KEY, StateMachine::DRAFT, true );
				}
			} finally {
				Lock::release( $post_id );
			}
		}

		if ( array() !== $parsed['errors'] ) {
			set_transient( 'bidfx_errors_' . get_current_user_id(), $parsed['errors'], MINUTE_IN_SECONDS );
		}

		/**
		 * Fires after an auction is saved from the admin, before the state sync.
		 *
		 * @param int                 $post_id Auction ID.
		 * @param array<string,mixed> $data    Parsed data.
		 */
		do_action( 'bidfx_auction_saved', $post_id, $data );

		Scheduler::sync_after_edit( $post_id );
	}

	/**
	 * Shows the validation errors after saving.
	 */
	public function notices(): void {
		$void_key   = 'bidfx_void_error_' . get_current_user_id();
		$void_error = get_transient( $void_key );
		if ( is_string( $void_error ) && '' !== $void_error ) {
			delete_transient( $void_key );
			echo '<div class="notice notice-error"><p>' . esc_html( $void_error ) . '</p></div>';
		}

		$key    = 'bidfx_errors_' . get_current_user_id();
		$errors = get_transient( $key );
		if ( ! is_array( $errors ) || array() === $errors ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'The auction was saved as a draft because:', 'bidflex' ) . '</strong></p><ul>';
		foreach ( $errors as $error ) {
			echo '<li>' . esc_html( $error ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Cancels an auction.
	 */
	public function handle_cancel(): void {
		$id = isset( $_GET['auction'] ) ? absint( $_GET['auction'] ) : 0;
		check_admin_referer( 'bidfx_cancel_' . $id );
		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bidflex' ), 403 );
		}

		$auction = Auction::get( $id );
		if ( $auction && Lock::acquire( $id ) ) {
			try {
				$state = (string) get_post_meta( $id, StateMachine::META_KEY, true );
				if ( StateMachine::transition( $id, $state, StateMachine::CANCELLED ) ) {
					wp_clear_scheduled_hook( Scheduler::CLOSE_HOOK, array( $id ) );
				}
			} finally {
				Lock::release( $id );
			}
		}

		wp_safe_redirect( (string) get_edit_post_link( $id, 'url' ) );
		exit;
	}

	/**
	 * Voids a bid from the bids box.
	 */
	public function handle_void_bid(): void {
		$bid_id = isset( $_GET['bid'] ) ? absint( $_GET['bid'] ) : 0;
		check_admin_referer( 'bidfx_void_bid_' . $bid_id );

		$bid = BidRepository::get( $bid_id );
		$id  = $bid ? (int) $bid->auction_id : 0;
		if ( ! $bid || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bidflex' ), 403 );
		}

		$result = BidService::void_bid( $bid_id );
		if ( is_wp_error( $result ) ) {
			set_transient( 'bidfx_void_error_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS );
		}

		wp_safe_redirect( (string) get_edit_post_link( $id, 'url' ) );
		exit;
	}

	/**
	 * Post updated messages without "View post" links (auctions have no public URL).
	 *
	 * @param array<string,array<int,string>> $messages Messages.
	 * @return array<string,array<int,string>>
	 */
	public function messages( $messages ) {
		$saved                                = __( 'Auction saved.', 'bidflex' );
		$messages[ Auction::POST_TYPE ]       = array_fill( 0, 11, $saved );
		$messages[ Auction::POST_TYPE ][0]    = '';
		$messages[ Auction::POST_TYPE ][6]    = __( 'Auction published.', 'bidflex' );
		$messages[ Auction::POST_TYPE ][10]   = __( 'Auction draft saved.', 'bidflex' );
		return $messages;
	}
}
