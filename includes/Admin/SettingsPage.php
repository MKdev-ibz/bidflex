<?php
/**
 * Settings screen.
 *
 * @package Bidflex
 */

namespace Bidflex\Admin;

use Bidflex\Auction\Auction;
use Bidflex\Auction\Types\Registry;
use Bidflex\Emails\Catalog;
use Bidflex\Payments\PaymentService;
use Bidflex\Payments\StripeGateway;
use Bidflex\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Bidflex → Settings, with one tab per group of options.
 */
final class SettingsPage {

	const SLUG  = 'bidfx-settings';
	const GROUP = 'bidfx_settings_group';

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register' ) );
		add_action( 'admin_notices', array( $this, 'setup_notice' ) );
	}

	/**
	 * Tabs: slug => label.
	 *
	 * @return array<string,string>
	 */
	private function tabs(): array {
		/**
		 * Filters the settings tabs.
		 *
		 * @param array<string,string> $tabs Slug => label.
		 */
		return (array) apply_filters(
			'bidfx_settings_tabs',
			array(
				'general'       => __( 'General', 'bidflex' ),
				'participation' => __( 'Participation', 'bidflex' ),
				'dutch'         => __( 'Dutch auction', 'bidflex' ),
				'payments'      => __( 'Payments', 'bidflex' ),
				'emails'        => __( 'Emails', 'bidflex' ),
				'advanced'      => __( 'Advanced', 'bidflex' ),
			)
		);
	}

	/**
	 * Current tab.
	 */
	private function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general';
		return array_key_exists( $tab, $this->tabs() ) ? $tab : 'general';
	}

	/**
	 * Submenu under Bidflex.
	 */
	public function menu(): void {
		add_submenu_page(
			'edit.php?post_type=' . Auction::POST_TYPE,
			__( 'Bidflex settings', 'bidflex' ),
			__( 'Settings', 'bidflex' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Registers the option, sections and fields.
	 */
	public function register(): void {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);

		$s = Settings::all();

		// General.
		add_settings_section( 'bidfx_general', '', '__return_false', 'bidfx-general' );
		add_settings_field( 'post_types', __( 'Post types with auctions', 'bidflex' ), array( $this, 'field_post_types' ), 'bidfx-general', 'bidfx_general' );
		add_settings_field( 'active_type', __( 'Auction type', 'bidflex' ), array( $this, 'field_active_type' ), 'bidfx-general', 'bidfx_general' );
		add_settings_field( 'currency', __( 'Currency', 'bidflex' ), array( $this, 'field_currency' ), 'bidfx-general', 'bidfx_general' );
		add_settings_field(
			'terms_url',
			__( 'Auction terms page', 'bidflex' ),
			array( $this, 'field_text' ),
			'bidfx-general',
			'bidfx_general',
			array(
				'key'   => 'terms_url',
				'type'  => 'url',
				'value' => $s['terms_url'],
				'help'  => __( 'Optional. If set, bidders must accept these terms before bidding. The text of the terms is your responsibility.', 'bidflex' ),
			)
		);

		// Participation.
		add_settings_section( 'bidfx_participation', '', '__return_false', 'bidfx-participation' );
		add_settings_field( 'bid_permission', __( 'Who can bid', 'bidflex' ), array( $this, 'field_bid_permission' ), 'bidfx-participation', 'bidfx_participation' );
		add_settings_field(
			'bids_per_minute',
			__( 'Bids per minute', 'bidflex' ),
			array( $this, 'field_text' ),
			'bidfx-participation',
			'bidfx_participation',
			array(
				'key'    => 'bids_per_minute',
				'type'   => 'number',
				'value'  => $s['bids_per_minute'],
				'min'    => 0,
				'max'    => 120,
				'suffix' => __( 'per person', 'bidflex' ),
				'help'   => __( 'Rejected attempts also count, so an automated script cannot flood an auction. 0 = no limit.', 'bidflex' ),
			)
		);
		add_settings_field( 'account_tab', __( '“My auctions”', 'bidflex' ), array( $this, 'field_account_tab' ), 'bidfx-participation', 'bidfx_participation' );
		add_settings_field(
			'poll_interval',
			__( 'Live update every', 'bidflex' ),
			array( $this, 'field_text' ),
			'bidfx-participation',
			'bidfx_participation',
			array(
				'key'    => 'poll_interval',
				'type'   => 'number',
				'value'  => $s['poll_interval'],
				'min'    => 5,
				'max'    => 120,
				'suffix' => __( 'seconds', 'bidflex' ),
				'help'   => __( 'How often open auction pages check for new bids from other people. In the last two minutes of an auction they check every 5 seconds. Countdowns and Dutch price drops do not depend on this value.', 'bidflex' ),
			)
		);

		// Dutch.
		add_settings_section( 'bidfx_dutch', '', '__return_false', 'bidfx-dutch' );
		add_settings_field(
			'dutch_interval',
			__( 'Price drops every', 'bidflex' ),
			array( $this, 'field_text' ),
			'bidfx-dutch',
			'bidfx_dutch',
			array(
				'key'    => 'dutch_interval',
				'type'   => 'number',
				'value'  => $s['dutch_interval'],
				'min'    => 1,
				'max'    => 1440,
				'suffix' => __( 'minutes', 'bidflex' ),
				'help'   => __( 'The drop per step is calculated so the last step is exactly the minimum price. Each auction keeps the interval it had when it was saved, so changing it here does not affect auctions with bids.', 'bidflex' ),
			)
		);

		// Payments.
		add_settings_section( 'bidfx_payments', '', array( $this, 'payments_intro' ), 'bidfx-payments' );
		add_settings_field( 'gateway', __( 'Payment method', 'bidflex' ), array( $this, 'field_gateway' ), 'bidfx-payments', 'bidfx_payments' );
		add_settings_field(
			'payment_hours',
			__( 'Time to pay', 'bidflex' ),
			array( $this, 'field_text' ),
			'bidfx-payments',
			'bidfx_payments',
			array(
				'key'    => 'payment_hours',
				'type'   => 'number',
				'value'  => $s['payment_hours'],
				'min'    => 1,
				'max'    => 720,
				'suffix' => __( 'hours', 'bidflex' ),
				'help'   => __( 'After this time without payment, the auction is marked as “Payment expired” and you decide what to do.', 'bidflex' ),
			)
		);
		add_settings_field(
			'reminder_hours',
			__( 'Reminder', 'bidflex' ),
			array( $this, 'field_text' ),
			'bidfx-payments',
			'bidfx_payments',
			array(
				'key'    => 'reminder_hours',
				'type'   => 'number',
				'value'  => $s['reminder_hours'],
				'min'    => 0,
				'max'    => 168,
				'suffix' => __( 'hours before the deadline', 'bidflex' ),
				'help'   => __( '0 = no reminder.', 'bidflex' ),
			)
		);
		add_settings_field( 'stripe', __( 'Stripe', 'bidflex' ), array( $this, 'field_stripe' ), 'bidfx-payments', 'bidfx_payments' );

		// Emails.
		add_settings_section( 'bidfx_emails', '', array( $this, 'emails_intro' ), 'bidfx-emails' );
		add_settings_field( 'emails_off', __( 'Emails sent', 'bidflex' ), array( $this, 'field_emails' ), 'bidfx-emails', 'bidfx_emails' );
		add_settings_field(
			'ending_soon_minutes',
			__( '“Ends soon” email', 'bidflex' ),
			array( $this, 'field_text' ),
			'bidfx-emails',
			'bidfx_emails',
			array(
				'key'    => 'ending_soon_minutes',
				'type'   => 'number',
				'value'  => $s['ending_soon_minutes'],
				'min'    => 0,
				'max'    => 10080,
				'suffix' => __( 'minutes before the end', 'bidflex' ),
				'help'   => __( 'Sent once to everyone who has bid or sent an offer. 0 = never. Dutch auctions do not send it.', 'bidflex' ),
			)
		);

		// Advanced.
		add_settings_section( 'bidfx_advanced', '', '__return_false', 'bidfx-advanced' );
		add_settings_field( 'delete_data', __( 'Uninstall', 'bidflex' ), array( $this, 'field_delete_data' ), 'bidfx-advanced', 'bidfx_advanced' );

		/**
		 * Lets add-ons register their own sections and fields.
		 */
		do_action( 'bidfx_register_settings' );
	}

	/**
	 * Sanitizes the submitted tab and keeps the values of the other tabs.
	 *
	 * @param mixed $input Submitted values.
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		$out   = Settings::all();
		$input = is_array( $input ) ? $input : array();
		$tab   = isset( $input['_tab'] ) ? sanitize_key( $input['_tab'] ) : '';

		switch ( $tab ) {
			case 'general':
				$allowed           = array_keys( $this->public_post_types() );
				$posted            = array_map( 'sanitize_key', (array) ( $input['post_types'] ?? array() ) );
				$out['post_types'] = array_values( array_intersect( $posted, $allowed ) );

				$type = sanitize_key( $input['active_type'] ?? '' );
				if ( Registry::get( $type ) ) {
					$out['active_type'] = $type;
				}

				$out['currency_symbol'] = sanitize_text_field( $input['currency_symbol'] ?? $out['currency_symbol'] );
				$position               = sanitize_key( $input['currency_position'] ?? '' );
				if ( in_array( $position, array( 'left', 'left_space', 'right', 'right_space' ), true ) ) {
					$out['currency_position'] = $position;
				}
				$out['thousand_sep'] = substr( sanitize_text_field( $input['thousand_sep'] ?? $out['thousand_sep'] ), 0, 3 );
				$out['decimal_sep']  = substr( sanitize_text_field( $input['decimal_sep'] ?? $out['decimal_sep'] ), 0, 3 );
				$out['terms_url']    = esc_url_raw( $input['terms_url'] ?? '' );
				break;

			case 'participation':
				$permission            = sanitize_key( $input['bid_permission'] ?? '' );
				$out['bid_permission'] = in_array( $permission, array( 'any', 'capability' ), true ) ? $permission : 'any';
				$out['poll_interval']  = min( 120, max( 5, absint( $input['poll_interval'] ?? 30 ) ) );
				$out['account_tab']    = ! empty( $input['account_tab'] );

				$out['bids_per_minute'] = min( 120, absint( $input['bids_per_minute'] ?? 10 ) );
				break;

			case 'emails':
				// Checked boxes are the emails that stay on.
				$on                         = array_map( 'sanitize_key', (array) ( $input['emails_on'] ?? array() ) );
				$out['emails_off']          = array_values( array_diff( Catalog::ids(), $on ) );
				$out['ending_soon_minutes'] = min( 10080, absint( $input['ending_soon_minutes'] ?? 60 ) );
				break;

			case 'dutch':
				$out['dutch_interval'] = min( 1440, max( 1, absint( $input['dutch_interval'] ?? 10 ) ) );
				break;

			case 'payments':
				$gateway        = sanitize_key( $input['gateway'] ?? 'auto' );
				$out['gateway'] = in_array( $gateway, array( 'auto', 'woocommerce', 'stripe', 'manual' ), true ) ? $gateway : 'auto';

				$out['payment_hours']  = min( 720, max( 1, absint( $input['payment_hours'] ?? 48 ) ) );
				$out['reminder_hours'] = min( 168, absint( $input['reminder_hours'] ?? 12 ) );
				$out['stripe_mode']    = 'live' === ( $input['stripe_mode'] ?? '' ) ? 'live' : 'test';

				$code = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) ( $input['currency_code'] ?? '' ) ) );
				if ( 3 === strlen( $code ) ) {
					$out['currency_code'] = $code;
				}

				// Secrets: an empty field keeps the saved value; "-" deletes it.
				foreach ( array( 'stripe_secret_test', 'stripe_secret_live', 'stripe_webhook_test', 'stripe_webhook_live' ) as $key ) {
					$value = trim( sanitize_text_field( (string) ( $input[ $key ] ?? '' ) ) );
					if ( '-' === $value ) {
						$out[ $key ] = '';
					} elseif ( '' !== $value ) {
						$out[ $key ] = $value;
					}
				}
				break;

			case 'advanced':
				$out['delete_data'] = ! empty( $input['delete_data'] );
				break;
		}

		/**
		 * Filters the sanitized settings (add-ons sanitize their own keys here).
		 *
		 * @param array<string,mixed> $out   Sanitized settings.
		 * @param array<string,mixed> $input Raw input.
		 * @param string              $tab   Submitted tab.
		 */
		return (array) apply_filters( 'bidfx_sanitize_settings', $out, $input, $tab );
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$current = $this->current_tab();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Bidflex settings', 'bidflex' ); ?></h1>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $this->tabs() as $slug => $label ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'tab', $slug ) ); ?>" class="nav-tab <?php echo $slug === $current ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<form method="post" action="options.php">
				<?php
				settings_fields( self::GROUP );
				printf( '<input type="hidden" name="%s[_tab]" value="%s">', esc_attr( Settings::OPTION ), esc_attr( $current ) );
				do_settings_sections( 'bidfx-' . $current );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Generic text/number/url field.
	 *
	 * @param array<string,mixed> $args Field arguments.
	 */
	public function field_text( array $args ): void {
		printf(
			'<input type="%1$s" name="%2$s[%3$s]" id="bidfx-%3$s" value="%4$s" class="%5$s" %6$s %7$s> %8$s',
			esc_attr( $args['type'] ),
			esc_attr( Settings::OPTION ),
			esc_attr( $args['key'] ),
			esc_attr( (string) $args['value'] ),
			'number' === $args['type'] ? 'small-text' : 'regular-text',
			isset( $args['min'] ) ? 'min="' . esc_attr( (string) $args['min'] ) . '"' : '',
			isset( $args['max'] ) ? 'max="' . esc_attr( (string) $args['max'] ) . '"' : '',
			esc_html( $args['suffix'] ?? '' )
		);
		if ( ! empty( $args['help'] ) ) {
			echo '<p class="description">' . esc_html( $args['help'] ) . '</p>';
		}
	}

	/**
	 * Post types checkboxes.
	 */
	public function field_post_types(): void {
		$selected = Settings::post_types();
		echo '<fieldset>';
		foreach ( $this->public_post_types() as $name => $label ) {
			printf(
				'<label><input type="checkbox" name="%1$s[post_types][]" value="%2$s" %3$s> %4$s</label><br>',
				esc_attr( Settings::OPTION ),
				esc_attr( $name ),
				checked( in_array( $name, $selected, true ), true, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset><p class="description">' . esc_html__( 'Posts of these types get an “Auctions” box where you can create auctions for them.', 'bidflex' ) . '</p>';
	}

	/**
	 * Active auction type (one in the free version).
	 */
	public function field_active_type(): void {
		/**
		 * Lets Bidflex Pro replace this field (several types at once).
		 *
		 * @param bool $handled Whether the field was rendered by an add-on.
		 */
		if ( apply_filters( 'bidfx_render_type_setting', false ) ) {
			return;
		}

		$active = (string) Settings::get( 'active_type' );
		echo '<fieldset>';
		foreach ( Registry::all() as $slug => $type ) {
			printf(
				'<label><input type="radio" name="%1$s[active_type]" value="%2$s" %3$s> <strong>%4$s</strong> — %5$s</label><br>',
				esc_attr( Settings::OPTION ),
				esc_attr( $slug ),
				checked( $active, $slug, false ),
				esc_html( $type->label() ),
				esc_html( $type->description() )
			);
		}
		echo '</fieldset><p class="description">' . esc_html__( 'New auctions use this type. Existing auctions keep their own type until they finish.', 'bidflex' ) . '</p>';
	}

	/**
	 * Intro of the Emails tab.
	 */
	public function emails_intro(): void {
		echo '<p>' . esc_html__( 'Choose which emails the plugin sends. They use a simple HTML template that you can override in your theme (your-theme/bidflex/email.php).', 'bidflex' ) . '</p>';
	}

	/**
	 * One checkbox per email, grouped by recipient.
	 */
	public function field_emails(): void {
		$off = (array) Settings::get( 'emails_off' );
		foreach ( Catalog::groups() as $group => $emails ) {
			echo '<fieldset class="bidfx-emails"><legend><strong>' . esc_html( $group ) . '</strong></legend>';
			foreach ( (array) $emails as $id => $label ) {
				printf(
					'<label><input type="checkbox" name="%1$s[emails_on][]" value="%2$s" %3$s> %4$s</label><br>',
					esc_attr( Settings::OPTION ),
					esc_attr( $id ),
					checked( ! in_array( $id, $off, true ), true, false ),
					esc_html( $label )
				);
			}
			echo '</fieldset>';
		}
		echo '<p class="description">' . esc_html__( 'If you turn off “You won”, the winner will not receive the payment link: send it yourself or use “Resend payment email” on the auction screen.', 'bidflex' ) . '</p>';
	}

	/**
	 * "My auctions" tab in the WooCommerce account.
	 */
	public function field_account_tab(): void {
		printf(
			'<label><input type="checkbox" name="%1$s[account_tab]" value="1" %2$s> %3$s</label>',
			esc_attr( Settings::OPTION ),
			checked( (bool) Settings::get( 'account_tab' ), true, false ),
			esc_html__( 'Add an “Auctions” tab to the WooCommerce “My account” page', 'bidflex' )
		);
		echo '<p class="description">' . esc_html__( 'Without WooCommerce, put the [bidflex_my_auctions] shortcode or the “My auctions” block on any page.', 'bidflex' ) . '</p>';
	}

	/**
	 * Currency format (only without WooCommerce).
	 */
	public function field_currency(): void {
		if ( class_exists( 'WooCommerce' ) ) {
			echo '<p>' . esc_html__( 'WooCommerce is active: its currency settings are used.', 'bidflex' ) . '</p>';
			return;
		}

		$s         = Settings::all();
		$o         = Settings::OPTION;
		$positions = array(
			'left'        => __( 'Left (€99.99)', 'bidflex' ),
			'left_space'  => __( 'Left with space (€ 99.99)', 'bidflex' ),
			'right'       => __( 'Right (99.99€)', 'bidflex' ),
			'right_space' => __( 'Right with space (99.99 €)', 'bidflex' ),
		);
		?>
		<p>
			<label><?php esc_html_e( 'Symbol', 'bidflex' ); ?> <input type="text" class="small-text" name="<?php echo esc_attr( $o ); ?>[currency_symbol]" value="<?php echo esc_attr( $s['currency_symbol'] ); ?>"></label>
			<label><?php esc_html_e( 'Position', 'bidflex' ); ?>
				<select name="<?php echo esc_attr( $o ); ?>[currency_position]">
					<?php foreach ( $positions as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $s['currency_position'], $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		</p>
		<p>
			<label><?php esc_html_e( 'Thousand separator', 'bidflex' ); ?> <input type="text" class="small-text" name="<?php echo esc_attr( $o ); ?>[thousand_sep]" value="<?php echo esc_attr( $s['thousand_sep'] ); ?>"></label>
			<label><?php esc_html_e( 'Decimal separator', 'bidflex' ); ?> <input type="text" class="small-text" name="<?php echo esc_attr( $o ); ?>[decimal_sep]" value="<?php echo esc_attr( $s['decimal_sep'] ); ?>"></label>
		</p>
		<?php
	}

	/**
	 * Who can bid.
	 */
	public function field_bid_permission(): void {
		$value   = (string) Settings::get( 'bid_permission' );
		$options = array(
			'any'        => __( 'Any logged-in user', 'bidflex' ),
			'capability' => __( 'Only users with the Bidder or Provider role (or administrators)', 'bidflex' ),
		);
		echo '<fieldset>';
		foreach ( $options as $key => $label ) {
			printf(
				'<label><input type="radio" name="%1$s[bid_permission]" value="%2$s" %3$s> %4$s</label><br>',
				esc_attr( Settings::OPTION ),
				esc_attr( $key ),
				checked( $value, $key, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset><p class="description">' . esc_html__( 'Applies to forward and Dutch auctions. Reverse auctions always require the Provider role.', 'bidflex' ) . '</p>';
	}

	/**
	 * Intro of the payments tab: which method is in use right now.
	 */
	public function payments_intro(): void {
		$gateway = PaymentService::select();
		printf(
			'<p>%1$s <strong>%2$s</strong></p>',
			esc_html__( 'Payment method used for new winners:', 'bidflex' ),
			esc_html( $gateway->label() )
		);
	}

	/**
	 * Payment method select.
	 */
	public function field_gateway(): void {
		$value   = (string) Settings::get( 'gateway' );
		$options = array(
			'auto'        => __( 'Automatic: WooCommerce if active, otherwise Stripe if configured, otherwise manual', 'bidflex' ),
			'woocommerce' => __( 'WooCommerce (an order is created for the winner)', 'bidflex' ),
			'stripe'      => __( 'Stripe (payment page from Stripe, without WooCommerce)', 'bidflex' ),
			'manual'      => __( 'Manual (you contact the winner and mark the auction as paid)', 'bidflex' ),
		);
		echo '<fieldset>';
		foreach ( $options as $key => $label ) {
			printf(
				'<label><input type="radio" name="%1$s[gateway]" value="%2$s" %3$s> %4$s</label><br>',
				esc_attr( Settings::OPTION ),
				esc_attr( $key ),
				checked( $value, $key, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset><p class="description">' . esc_html__( 'If the chosen method is not available (e.g. WooCommerce is deactivated), the automatic order is used.', 'bidflex' ) . '</p>';
	}

	/**
	 * Stripe keys.
	 */
	public function field_stripe(): void {
		$s = Settings::all();
		$o = Settings::OPTION;
		?>
		<p>
			<label><input type="radio" name="<?php echo esc_attr( $o ); ?>[stripe_mode]" value="test" <?php checked( $s['stripe_mode'], 'test' ); ?>> <?php esc_html_e( 'Test mode', 'bidflex' ); ?></label>
			&nbsp;
			<label><input type="radio" name="<?php echo esc_attr( $o ); ?>[stripe_mode]" value="live" <?php checked( $s['stripe_mode'], 'live' ); ?>> <?php esc_html_e( 'Live mode', 'bidflex' ); ?></label>
		</p>
		<p>
			<label><?php esc_html_e( 'Currency (ISO code)', 'bidflex' ); ?>
				<input type="text" class="small-text" maxlength="3" name="<?php echo esc_attr( $o ); ?>[currency_code]" value="<?php echo esc_attr( $s['currency_code'] ); ?>">
			</label>
		</p>
		<?php
		$fields = array(
			'stripe_secret_test'  => __( 'Test secret key (sk_test_…)', 'bidflex' ),
			'stripe_webhook_test' => __( 'Test webhook signing secret (whsec_…)', 'bidflex' ),
			'stripe_secret_live'  => __( 'Live secret key (sk_live_…)', 'bidflex' ),
			'stripe_webhook_live' => __( 'Live webhook signing secret (whsec_…)', 'bidflex' ),
		);
		foreach ( $fields as $key => $label ) {
			$saved = '' !== (string) $s[ $key ];
			printf(
				'<p><label>%1$s<br><input type="password" autocomplete="off" class="regular-text" name="%2$s[%3$s]" value="" placeholder="%4$s"></label></p>',
				esc_html( $label ),
				esc_attr( $o ),
				esc_attr( $key ),
				esc_attr( $saved ? __( 'Saved (leave empty to keep it, type - to delete it)', 'bidflex' ) : '' )
			);
		}
		?>
		<p class="description">
			<?php esc_html_e( 'In the Stripe dashboard, create a webhook endpoint with this URL and the events checkout.session.completed, checkout.session.async_payment_succeeded and charge.refunded:', 'bidflex' ); ?>
			<br><code><?php echo esc_html( StripeGateway::webhook_url() ); ?></code>
		</p>
		<p class="description"><?php esc_html_e( 'Without the webhook, payments are still confirmed when the winner returns to your site after paying, but the webhook is more reliable.', 'bidflex' ); ?></p>
		<?php
	}

	/**
	 * Delete data on uninstall.
	 */
	public function field_delete_data(): void {
		printf(
			'<label><input type="checkbox" name="%1$s[delete_data]" value="1" %2$s> %3$s</label>',
			esc_attr( Settings::OPTION ),
			checked( (bool) Settings::get( 'delete_data' ), true, false ),
			esc_html__( 'Delete all auctions, bids, roles and settings when the plugin is deleted', 'bidflex' )
		);
	}

	/**
	 * Public post types except media.
	 *
	 * @return array<string,string> Name => label.
	 */
	private function public_post_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $object ) {
			if ( 'attachment' !== $name ) {
				$out[ $name ] = $object->labels->name;
			}
		}
		return $out;
	}

	/**
	 * Reminds the admin to choose the post types.
	 */
	public function setup_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || Auction::POST_TYPE !== $screen->post_type || ! current_user_can( 'manage_options' ) || array() !== Settings::post_types() ) {
			return;
		}
		$url = admin_url( 'edit.php?post_type=' . Auction::POST_TYPE . '&page=' . self::SLUG );
		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'Bidflex: choose the post types that can have auctions before creating one.', 'bidflex' ),
			esc_url( $url ),
			esc_html__( 'Go to settings', 'bidflex' )
		);
	}
}
