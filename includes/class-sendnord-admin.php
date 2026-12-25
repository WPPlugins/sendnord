<?php
/**
 * The Sendnord admin page, in tabs: Connection, Signup forms, Form plugins,
 * WooCommerce and Users. Every change is a nonce-checked POST to
 * admin-post.php by an administrator.
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_Admin {
	const PAGE = 'sendnord';
	const CAP  = 'manage_options';

	/** Checkboxes saved by each tab (saving one tab never touches another's). */
	const TAB_FLAGS = array(
		'forms'       => array( 'optin_registration', 'optin_comments', 'optin_checkout' ),
		'woocommerce' => array( 'woo_orders', 'woo_products', 'woo_abandoned', 'woo_browse', 'woo_catalog', 'woo_coupons' ),
		'users'       => array( 'users_sync' ),
	);

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_finish_oauth' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
		add_action( 'admin_post_sendnord_action', array( __CLASS__, 'handle' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SENDNORD_FILE ), array( __CLASS__, 'links' ) );
	}

	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'sendnord' ) . '</a>' );
		return $links;
	}

	public static function url( array $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) );
	}

	public static function menu() {
		add_menu_page( 'Sendnord', 'Sendnord', self::CAP, self::PAGE, array( __CLASS__, 'render' ), 'dashicons-email-alt', 58 );
	}

	/** Suggested text for the site's privacy policy (Settings › Privacy). */
	public static function privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . __( 'We use Sendnord to send email. When you sign up through a form or tick an email checkbox, your email address, the details you entered, your IP address, browser and the page you were on are sent to Sendnord as a record of your consent.', 'sendnord' ) . '</p>'
			. '<p>' . __( 'If you shop with us, your email address, name, phone, company, city, country and order details (products, prices, discounts) are sent to Sendnord so we can send order-related email and see what our email campaigns lead to. If you enter your email at checkout, the contents of your cart are sent too, so we can remind you of it. Buying does not subscribe you to marketing email.', 'sendnord' ) . '</p>'
			. '<p>' . __( 'Sendnord privacy policy: https://sendnord.com/privacy', 'sendnord' ) . '</p>';
		wp_add_privacy_policy_content( 'Sendnord', wp_kses_post( $text ) );
	}

	/** The OAuth redirect lands on this page with ?code&state (or ?error). */
	public static function maybe_finish_oauth() {
		// Sendnord can't send a WordPress nonce back. OAuth's state does the same job: random, single-use, valid
		// for 15 minutes and only for the administrator who started signing in (see Sendnord_OAuth).
		if ( ! isset( $_GET['page'] ) || self::PAGE !== $_GET['page'] || ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( isset( $_GET['error'] ) && isset( $_GET['state'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$error = sanitize_key( wp_unslash( $_GET['error'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( 'invalid_scope' === $error ) {
				// Sendnord doesn't offer product sync to this plugin yet: connect without it.
				$retry = Sendnord_OAuth::retry_without_store( sanitize_text_field( wp_unslash( $_GET['state'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( $retry ) {
					wp_redirect( $retry ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Sendnord's own sign-in page.
					exit;
				}
			}
			wp_safe_redirect( self::url( array( 'sendnord_notice' => 'denied' ) ) );
			exit;
		}
		if ( ! isset( $_GET['code'], $_GET['state'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		try {
			Sendnord_OAuth::complete( sanitize_text_field( wp_unslash( $_GET['code'] ) ), sanitize_text_field( wp_unslash( $_GET['state'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			delete_transient( 'sendnord_forms' );
			Sendnord_Store::after_connect();
			$notice = 'connected';
		} catch ( Sendnord_Api_Error $e ) {
			Sendnord_Settings::record_error( 'connection', $e->getMessage() );
			$notice = 'connect_failed';
		}
		wp_safe_redirect( self::url( array( 'sendnord_notice' => $notice ) ) );
		exit;
	}

	private static function posted( $key ) {
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() checks the nonce first.
	}

	public static function handle() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'sendnord' ) );
		}
		check_admin_referer( 'sendnord_action' );
		$do     = sanitize_key( self::posted( 'do' ) );
		$tab    = sanitize_key( self::posted( 'tab' ) );
		$args   = array( 'tab' => $tab );
		$notice = 'saved';
		try {
			switch ( $do ) {
				case 'oauth':
					if ( ! Sendnord_OAuth::available() ) {
						$notice = 'oauth_http';
						break;
					}
					wp_redirect( Sendnord_OAuth::authorize_url() ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Sendnord's own sign-in page.
					exit;
				case 'api_key':
					Sendnord_OAuth::connect_api_key( self::posted( 'api_key' ) );
					delete_transient( 'sendnord_forms' );
					Sendnord_Store::after_connect();
					$notice = 'connected';
					break;
				case 'test':
					Sendnord_OAuth::store_account();
					$notice = 'test_ok';
					break;
				case 'disconnect':
					Sendnord_OAuth::disconnect();
					Sendnord_Coupons::schedule();
					$notice = 'disconnected';
					break;
				case 'save':
					self::save_tab( $tab );
					break;
				case 'import':
					$months = isset( $_POST['months'] ) ? max( 1, min( 60, (int) $_POST['months'] ) ) : 24;
					Sendnord_Woo::start_import( $months );
					$notice = 'import_started';
					break;
				case 'catalog_sync':
					$notice = Sendnord_Store::start_full_sync() ? 'sync_started' : 'failed';
					break;
				case 'users_backfill':
					Sendnord_Users::start_backfill();
					$notice = 'users_started';
					break;
				case 'bridge_save':
					$key           = self::posted( 'bridge' );
					$args['form']  = $key;
					$notice        = self::save_bridge( $key );
					if ( 'bridge_saved' === $notice ) {
						unset( $args['form'] );
					}
					break;
				case 'clear_errors':
					delete_option( Sendnord_Settings::ERRORS );
					break;
			}
		} catch ( Sendnord_Api_Error $e ) {
			Sendnord_Settings::record_error( $do, $e->getMessage() );
			$notice = 'failed';
		}
		wp_safe_redirect( self::url( array_filter( $args ) + array( 'sendnord_notice' => $notice ) ) );
		exit;
	}

	private static function save_tab( $tab ) {
		$vals = array();
		foreach ( isset( self::TAB_FLAGS[ $tab ] ) ? self::TAB_FLAGS[ $tab ] : array() as $k ) {
			$vals[ $k ] = ! empty( $_POST[ $k ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in handle().
		}
		if ( 'forms' === $tab ) {
			$vals['optin_form']  = preg_replace( '/[^A-Za-z0-9_-]/', '', self::posted( 'optin_form' ) );
			$vals['optin_label'] = self::posted( 'optin_label' ); // Empty: the translated default.
		}
		if ( 'users' === $tab ) {
			$roles = isset( $_POST['users_roles'] ) && is_array( $_POST['users_roles'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['users_roles'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in handle().
			$known = array_keys( wp_roles()->get_names() );
			$vals['users_roles'] = array_values( array_intersect( $roles, $known ) );
		}
		Sendnord_Settings::update( $vals );
		if ( in_array( $tab, array( 'woocommerce', 'users' ), true ) && class_exists( 'WooCommerce' ) ) {
			Sendnord_Store::register();
			Sendnord_Coupons::schedule();
			$state = Sendnord_Settings::get( 'catalog_state' );
			if ( Sendnord_Store::catalog_on() && ( ! is_array( $state ) || empty( $state['started'] ) ) ) {
				Sendnord_Store::start_full_sync();
			}
		}
	}

	private static function save_bridge( $key ) {
		if ( ! Sendnord_Bridges::valid_key( $key ) ) {
			return 'failed';
		}
		$forms = Sendnord_Bridges::forms();
		if ( ! isset( $forms[ $key ] ) ) {
			return 'failed';
		}
		$input = array();
		foreach ( array( 'form', 'email', 'consent', 'consent_field', 'attest' ) as $k ) {
			$input[ $k ] = self::posted( $k );
		}
		foreach ( Sendnord_Bridges::TARGETS as $t ) {
			$input[ 'map_' . $t ] = self::posted( 'map_' . $t );
		}
		$bridge = Sendnord_Bridges::from_input( $input, $forms[ $key ][2], Sendnord_Bridges::get( $key ) );
		if ( is_array( $bridge ) && isset( $bridge['error'] ) ) {
			return 'bridge_' . $bridge['error'];
		}
		if ( $bridge && '' === $bridge['email'] ) {
			return 'bridge_email';
		}
		Sendnord_Bridges::save( $key, $bridge );
		Sendnord_Store::register();
		return 'bridge_saved';
	}

	// ── building blocks ──────────────────────────────────────────────────────

	private static function action_form( $do, $label, $class = 'button', $extra = '', $tab = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
		wp_nonce_field( 'sendnord_action' );
		echo '<input type="hidden" name="action" value="sendnord_action"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts by the caller.
		echo '<button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	private static function open_form( $do, $tab ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'sendnord_action' );
		echo '<input type="hidden" name="action" value="sendnord_action"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
	}

	private static function checkbox( $name, $label, $help = '' ) {
		echo '<p><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( (bool) Sendnord_Settings::get( $name ), true, false ) . '> ' . esc_html( $label ) . '</label>';
		if ( $help ) {
			echo '<br><span class="description">' . esc_html( $help ) . '</span>';
		}
		echo '</p>';
	}

	private static function select( $name, array $options, $current, $empty_label ) {
		$html = '<select name="' . esc_attr( $name ) . '"><option value="">' . esc_html( $empty_label ) . '</option>';
		foreach ( $options as $value => $label ) {
			$html .= '<option value="' . esc_attr( $value ) . '"' . selected( (string) $current, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	private static function when( $ts ) {
		return $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $ts ) : '';
	}

	// ── page ─────────────────────────────────────────────────────────────────

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$notices = array(
			'connected'           => array( 'success', __( 'Connected to Sendnord.', 'sendnord' ) ),
			'disconnected'        => array( 'success', __( 'Disconnected. Sendnord no longer receives data from this site.', 'sendnord' ) ),
			'test_ok'             => array( 'success', __( 'The connection works.', 'sendnord' ) ),
			'saved'               => array( 'success', __( 'Settings saved.', 'sendnord' ) ),
			'import_started'      => array( 'success', __( 'Importing past orders in the background. This page shows the progress.', 'sendnord' ) ),
			'sync_started'        => array( 'success', __( 'Sending your products to Sendnord in the background. This page shows the progress.', 'sendnord' ) ),
			'users_started'       => array( 'success', __( 'Adding existing users in the background. This page shows the progress.', 'sendnord' ) ),
			'bridge_saved'        => array( 'success', __( 'Form connection saved.', 'sendnord' ) ),
			'bridge_attest'       => array( 'error', __( 'To use the whole form as consent, confirm that the form asks people to sign up for email.', 'sendnord' ) ),
			'bridge_consent_field' => array( 'error', __( 'Choose the checkbox people tick to agree to email.', 'sendnord' ) ),
			'bridge_email'        => array( 'error', __( 'Choose the field that holds the email address.', 'sendnord' ) ),
			'oauth_http'          => array( 'error', __( 'Signing in needs a site on https. Connect with an API key instead.', 'sendnord' ) ),
			'denied'              => array( 'warning', __( 'Sendnord access was not granted.', 'sendnord' ) ),
			'connect_failed'      => array( 'error', __( 'Connecting failed. See Recent problems below.', 'sendnord' ) ),
			'failed'              => array( 'error', __( 'That did not work. See Recent problems below.', 'sendnord' ) ),
		);
		$key = isset( $_GET['sendnord_notice'] ) ? sanitize_key( wp_unslash( $_GET['sendnord_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses which message to show.
		echo '<div class="wrap"><h1>Sendnord</h1>';
		if ( isset( $notices[ $key ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $notices[ $key ][0] ) . ' is-dismissible"><p>' . esc_html( $notices[ $key ][1] ) . '</p></div>';
		}
		if ( ! Sendnord_Settings::connected() ) {
			self::render_connect();
			self::render_errors( '' );
			echo '</div>';
			return;
		}
		$tabs = array(
			'connection' => __( 'Connection', 'sendnord' ),
			'forms'      => __( 'Signup forms', 'sendnord' ),
			'plugins'    => __( 'Form plugins', 'sendnord' ),
		);
		if ( class_exists( 'WooCommerce' ) ) {
			$tabs['woocommerce'] = 'WooCommerce';
		}
		$tabs['users'] = __( 'Users', 'sendnord' );
		$tab           = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses which tab to show.
		$tab           = isset( $tabs[ $tab ] ) ? $tab : 'connection';
		echo '<nav class="nav-tab-wrapper" style="margin-bottom:16px">';
		foreach ( $tabs as $slug => $label ) {
			echo '<a href="' . esc_url( self::url( array( 'tab' => $slug ) ) ) . '" class="nav-tab' . ( $slug === $tab ? ' nav-tab-active' : '' ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		call_user_func( array( __CLASS__, 'render_' . $tab ) );
		echo '</div>';
	}

	private static function render_connect() {
		echo '<h2>' . esc_html__( 'Connection', 'sendnord' ) . '</h2>';
		echo '<p>' . esc_html__( 'Connect this site to your Sendnord account.', 'sendnord' ) . '</p>';
		$oauth   = Sendnord_OAuth::available();
		$key_box = '<input type="password" name="api_key" class="regular-text" autocomplete="off" required> ';
		$key_doc = '<p class="description">' . esc_html__( 'In Sendnord, open Settings › API keys and create a key with these permissions: Contacts read and write, Forms read, Events write, and Store write for WooCommerce products and coupons.', 'sendnord' ) . '</p>';
		if ( $oauth ) {
			echo '<p>' . esc_html__( 'You will sign in to Sendnord and approve access.', 'sendnord' ) . '</p>';
			self::action_form( 'oauth', __( 'Connect to Sendnord', 'sendnord' ), 'button button-primary' );
			echo '<details style="margin-top:12px"><summary>' . esc_html__( 'Use an API key instead', 'sendnord' ) . '</summary>' . $key_doc; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			self::action_form( 'api_key', __( 'Connect with API key', 'sendnord' ), 'button', $key_box );
			echo '</details>';
			return;
		}
		echo '<p>' . esc_html__( 'This site does not use https, so it connects with an API key.', 'sendnord' ) . '</p>' . $key_doc; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		self::action_form( 'api_key', __( 'Connect with API key', 'sendnord' ), 'button button-primary', $key_box );
	}

	private static function render_connection() {
		$creds = Sendnord_Settings::credentials();
		$name  = (string) Sendnord_Settings::get( 'account_name' );
		echo '<p>' . sprintf(
			/* translators: 1: Sendnord account name, 2: how it is connected */
			esc_html__( 'Connected to %1$s (%2$s).', 'sendnord' ),
			'<strong>' . esc_html( $name ? $name : __( 'your Sendnord account', 'sendnord' ) ) . '</strong>',
			'oauth' === $creds['type'] ? esc_html__( 'signed in', 'sendnord' ) : esc_html__( 'API key', 'sendnord' )
		) . '</p>';
		self::action_form( 'test', __( 'Test connection', 'sendnord' ), 'button', '', 'connection' );
		self::action_form( 'disconnect', __( 'Disconnect', 'sendnord' ), 'button', '', 'connection' );
		self::render_errors( 'connection' );
	}

	private static function render_forms() {
		$forms = Sendnord_Forms::forms();
		self::open_form( 'save', 'forms' );
		echo '<h2>' . esc_html__( 'Signup forms', 'sendnord' ) . '</h2><p>' . esc_html__( 'Add the "Sendnord form" block to any page, or the shortcode below. Forms are designed in Sendnord.', 'sendnord' ) . '</p>';
		if ( $forms ) {
			echo '<table class="widefat striped" style="max-width:720px"><thead><tr><th>' . esc_html__( 'Form', 'sendnord' ) . '</th><th>' . esc_html__( 'Shortcode', 'sendnord' ) . '</th></tr></thead><tbody>';
			foreach ( $forms as $f ) {
				echo '<tr><td>' . esc_html( $f['name'] ) . '</td><td><code>[sendnord_form id="' . esc_html( $f['public_id'] ) . '"]</code></td></tr>';
			}
			echo '</tbody></table>';
		} else {
			echo '<p class="description">' . esc_html__( 'No active forms yet. Create one in Sendnord under Forms.', 'sendnord' ) . '</p>';
		}
		echo '<h2>' . esc_html__( 'Email opt-in checkboxes', 'sendnord' ) . '</h2>';
		echo '<p>' . esc_html__( 'An unticked checkbox. Only people who tick it are subscribed, through the form you choose (its list, double opt-in and consent record apply).', 'sendnord' ) . '</p>';
		$options = array();
		foreach ( $forms as $f ) {
			$options[ $f['public_id'] ] = $f['name'];
		}
		echo '<p><label>' . esc_html__( 'Subscribe through', 'sendnord' ) . ' ' . self::select( 'optin_form', $options, Sendnord_Settings::get( 'optin_form' ), __( 'Off', 'sendnord' ) ) . '</label></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- select() escapes.
		echo '<p><label>' . esc_html__( 'Checkbox text', 'sendnord' ) . '<br><input type="text" class="large-text" name="optin_label" value="' . esc_attr( Sendnord_Optins::label() ) . '"></label></p>';
		self::checkbox( 'optin_registration', __( 'On the registration form', 'sendnord' ) );
		self::checkbox( 'optin_comments', __( 'On the comment form', 'sendnord' ) );
		if ( class_exists( 'WooCommerce' ) ) {
			self::checkbox( 'optin_checkout', __( 'At WooCommerce checkout', 'sendnord' ) );
		}
		submit_button( __( 'Save settings', 'sendnord' ) );
		echo '</form>';
		self::render_errors( 'forms' );
	}

	private static function render_plugins() {
		$plugins = Sendnord_Bridges::plugins();
		$edit    = isset( $_GET['form'] ) ? sanitize_text_field( wp_unslash( $_GET['form'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses which form to show.
		if ( ! $plugins ) {
			echo '<p>' . esc_html__( 'Send signups from Contact Form 7, WPForms, Elementor Pro, Gravity Forms or Ninja Forms to Sendnord. None of them is active on this site.', 'sendnord' ) . '</p>';
			return;
		}
		$forms = Sendnord_Bridges::forms();
		if ( $edit && isset( $forms[ $edit ] ) ) {
			self::render_bridge( $edit, $forms[ $edit ] );
			return;
		}
		echo '<p>' . esc_html__( 'Choose which forms sign people up in Sendnord. Only people who agree to email are sent: they tick a checkbox in the form, or the whole form is a signup form.', 'sendnord' ) . '</p>';
		$sendnord = array();
		foreach ( Sendnord_Forms::forms() as $f ) {
			$sendnord[ $f['public_id'] ] = $f['name'];
		}
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>' . esc_html__( 'Form', 'sendnord' ) . '</th><th>' . esc_html__( 'Plugin', 'sendnord' ) . '</th><th>' . esc_html__( 'Signs up through', 'sendnord' ) . '</th><th></th></tr></thead><tbody>';
		if ( ! $forms ) {
			echo '<tr><td colspan="4">' . esc_html__( 'No forms yet.', 'sendnord' ) . '</td></tr>';
		}
		foreach ( $forms as $key => $form ) {
			$bridge = Sendnord_Bridges::get( $key );
			$target = $bridge ? ( isset( $sendnord[ $bridge['form'] ] ) ? $sendnord[ $bridge['form'] ] : $bridge['form'] ) : '—';
			echo '<tr><td>' . esc_html( $form[1] ) . '</td><td>' . esc_html( $plugins[ $form[0] ] ) . '</td><td>' . esc_html( $target );
			if ( $bridge && ! Sendnord_Bridges::consent_ok( $bridge, $form[2] ) ) {
				echo '<br><strong>' . esc_html__( 'Not sending: the consent checkbox was removed from this form or now has several choices. Choose one again.', 'sendnord' ) . '</strong>';
			}
			echo '</td>'
				. '<td><a href="' . esc_url( self::url( array( 'tab' => 'plugins', 'form' => $key ) ) ) . '">' . esc_html( $bridge ? __( 'Edit', 'sendnord' ) : __( 'Set up', 'sendnord' ) ) . '</a></td></tr>';
		}
		echo '</tbody></table>';
		if ( isset( $plugins['elementor'] ) ) {
			echo '<p class="description">' . esc_html__( 'Elementor forms appear here after their first submission: send a test entry to set one up.', 'sendnord' ) . '</p>';
		}
		self::render_errors( 'plugins' );
	}

	private static function render_bridge( $key, array $form ) {
		$bridge = Sendnord_Bridges::get( $key );
		$fields = $form[2];
		$labels = array();
		foreach ( $fields as $k => $f ) {
			$labels[ $k ] = $f[0];
		}
		$boxes = array_intersect_key( $labels, Sendnord_Bridges::consent_fields( $fields ) );
		$value = static function ( $name ) use ( $bridge, $fields ) {
			if ( $bridge ) {
				if ( in_array( $name, array( 'email', 'consent_field' ), true ) ) {
					return $bridge[ $name ];
				}
				return isset( $bridge['map'][ $name ] ) ? $bridge['map'][ $name ] : '';
			}
			return Sendnord_Bridges::guess( $fields, $name );
		};
		$sendnord = array();
		foreach ( Sendnord_Forms::forms() as $f ) {
			$sendnord[ $f['public_id'] ] = $f['name'];
		}
		echo '<p><a href="' . esc_url( self::url( array( 'tab' => 'plugins' ) ) ) . '">&larr; ' . esc_html__( 'All forms', 'sendnord' ) . '</a></p>';
		echo '<h2>' . esc_html( $form[1] ) . '</h2>';
		self::open_form( 'bridge_save', 'plugins' );
		echo '<input type="hidden" name="bridge" value="' . esc_attr( $key ) . '">';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Sign up through', 'sendnord' ) . '</th><td>' . self::select( 'form', $sendnord, $bridge ? $bridge['form'] : '', __( 'Off: don\'t send this form', 'sendnord' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- select() escapes.
			. '<p class="description">' . esc_html__( 'The Sendnord form whose list, double opt-in and consent text apply.', 'sendnord' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Email', 'sendnord' ) . '</th><td>' . self::select( 'email', $labels, $value( 'email' ), __( 'Choose a field', 'sendnord' ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- select() escapes.
		$mode = $bridge ? $bridge['consent'] : 'field';
		echo '<tr><th scope="row">' . esc_html__( 'Consent', 'sendnord' ) . '</th><td>';
		echo '<p><label><input type="radio" name="consent" value="field"' . checked( 'field', $mode, false ) . '> ' . esc_html__( 'Only when this checkbox is ticked:', 'sendnord' ) . '</label> '
			. self::select( 'consent_field', $boxes, $value( 'consent_field' ), __( 'Choose a checkbox', 'sendnord' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- select() escapes.
		echo '<p class="description" style="margin-left:24px">' . esc_html(
			$boxes
				? __( 'Choose the checkbox whose text says people will get email from you. It must start unticked. A box about terms or privacy is not consent to email. Checkbox lists with several choices are not shown.', 'sendnord' )
				: __( 'This form has no checkbox for consent. Add one with a single choice, such as "Email me news and offers".', 'sendnord' )
		) . '</p>';
		echo '<p><label><input type="radio" name="consent" value="form"' . checked( 'form', $mode, false ) . '> ' . esc_html__( 'Everyone who sends the form', 'sendnord' ) . '</label></p>';
		echo '<p style="margin-left:24px"><label><input type="checkbox" name="attest" value="1"' . checked( $bridge && ! empty( $bridge['attested_at'] ), true, false ) . '> '
			. esc_html__( 'I confirm this form is a signup form: it tells people they will get email from us, and sending it is how they ask for it.', 'sendnord' ) . '</label>';
		if ( $bridge && ! empty( $bridge['attested_at'] ) ) {
			$who = get_userdata( (int) $bridge['attested_by'] );
			echo '<br><span class="description">' . esc_html(
				sprintf(
					/* translators: 1: user name, 2: date */
					__( 'Confirmed by %1$s on %2$s.', 'sendnord' ),
					$who ? $who->display_name : '#' . (int) $bridge['attested_by'],
					self::when( $bridge['attested_at'] )
				)
			) . '</span>';
		}
		echo '</p></td></tr>';
		$targets = array(
			'name'       => __( 'Name', 'sendnord' ),
			'first_name' => __( 'First name', 'sendnord' ),
			'last_name'  => __( 'Last name', 'sendnord' ),
			'phone'      => __( 'Phone', 'sendnord' ),
			'company'    => __( 'Company', 'sendnord' ),
			'job_title'  => __( 'Job title', 'sendnord' ),
			'city'       => __( 'City', 'sendnord' ),
			'country'    => __( 'Country', 'sendnord' ),
		);
		foreach ( $targets as $t => $label ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . self::select( 'map_' . $t, $labels, $value( $t ), __( 'Not sent', 'sendnord' ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- select() escapes.
		}
		echo '</tbody></table>';
		submit_button( __( 'Save', 'sendnord' ) );
		echo '</form>';
	}

	private static function render_woocommerce() {
		if ( ! Sendnord_Store::allowed() ) {
			$creds = Sendnord_Settings::credentials();
			echo '<div class="notice notice-warning inline"><p>';
			if ( 'oauth' === $creds['type'] ) {
				echo esc_html__( 'Product sync and coupon codes need a new permission. Disconnect and connect again to approve it.', 'sendnord' );
			} else {
				echo esc_html__( 'Product sync and coupon codes need an API key with the Store write permission. Disconnect and connect with such a key.', 'sendnord' );
			}
			echo '</p></div>';
		}
		self::open_form( 'save', 'woocommerce' );
		echo '<h2>' . esc_html__( 'What this store sends', 'sendnord' ) . '</h2>';
		self::checkbox( 'woo_orders', __( 'Orders', 'sendnord' ), __( 'Placed, fulfilled, cancelled and refunded orders, for post-purchase automations, segments and revenue reports. Buyers are added without marketing consent unless they tick the opt-in.', 'sendnord' ) );
		self::checkbox( 'woo_products', __( 'Each product ordered', 'sendnord' ), __( 'One Ordered Product event per line, for product and category segments.', 'sendnord' ) );
		self::checkbox( 'woo_abandoned', __( 'Abandoned checkouts', 'sendnord' ), __( 'Started Checkout when a shopper enters their email at checkout, with a link that restores their cart.', 'sendnord' ) );
		self::checkbox( 'woo_browse', __( 'Product views and add to cart', 'sendnord' ), __( 'Only for shoppers who are logged in or already entered their email. Off by default.', 'sendnord' ) );
		self::checkbox( 'woo_catalog', __( 'Product catalogue', 'sendnord' ), __( 'Published products with prices, images and stock, for product blocks in emails: best sellers, newest, products you pick and products related to an order.', 'sendnord' ) );
		self::checkbox( 'woo_coupons', __( 'Unique coupon codes', 'sendnord' ), __( 'Lets Sendnord coupons of the kind WooCommerce make one-time codes in this store, copied from a coupon you choose.', 'sendnord' ) );
		submit_button( __( 'Save settings', 'sendnord' ) );
		echo '</form>';

		if ( Sendnord_Store::catalog_on() ) {
			echo '<h2>' . esc_html__( 'Product catalogue', 'sendnord' ) . '</h2>';
			$state = Sendnord_Settings::get( 'catalog_state' );
			$store = Sendnord_Settings::get( 'store' );
			if ( is_array( $state ) && ! empty( $state['started'] ) && empty( $state['done'] ) ) {
				/* translators: %d: number of products */
				echo '<p>' . esc_html( sprintf( __( 'Sending products: %d so far.', 'sendnord' ), (int) $state['sent'] ) ) . '</p>';
			} elseif ( is_array( $state ) && ! empty( $state['finished'] ) ) {
				echo '<p>' . esc_html(
					sprintf(
						/* translators: 1: number of products, 2: date */
						__( '%1$d products in Sendnord. Last full sync %2$s; changes are sent as you make them.', 'sendnord' ),
						is_array( $store ) && isset( $store['product_count'] ) ? (int) $store['product_count'] : (int) $state['sent'],
						self::when( $state['finished'] )
					)
				) . '</p>';
			}
			self::action_form( 'catalog_sync', __( 'Sync all products now', 'sendnord' ), 'button', '', 'woocommerce' );
		}

		if ( Sendnord_Coupons::enabled() ) {
			echo '<h2>' . esc_html__( 'Unique coupon codes', 'sendnord' ) . '</h2>';
			echo '<p>' . esc_html__( 'In Sendnord, open Coupons, create a coupon of the kind WooCommerce and enter the code of a coupon in this store. Its discount and rules are copied into codes that work once, for one customer.', 'sendnord' ) . '</p>';
		}

		echo '<h2>' . esc_html__( 'Past orders', 'sendnord' ) . '</h2>';
		$state = Sendnord_Settings::get( 'import_state' );
		if ( is_array( $state ) && ! empty( $state['started'] ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of orders */
					empty( $state['done'] ) ? __( 'Importing: %d orders so far.', 'sendnord' ) : __( 'Imported %d orders.', 'sendnord' ),
					(int) $state['orders']
				)
			) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'Import paid orders so segments and reports include your history. Past orders never start automations.', 'sendnord' ) . '</p>';
		self::action_form( 'import', __( 'Import past orders', 'sendnord' ), 'button', '<label>' . esc_html__( 'From the last', 'sendnord' ) . ' <select name="months"><option value="6">6</option><option value="12">12</option><option value="24" selected>24</option></select> ' . esc_html__( 'months', 'sendnord' ) . '</label> ', 'woocommerce' );
		self::render_errors( 'woocommerce' );
	}

	private static function render_users() {
		self::open_form( 'save', 'users' );
		echo '<h2>' . esc_html__( 'Users', 'sendnord' ) . '</h2>';
		self::checkbox( 'users_sync', __( 'Add users to Sendnord', 'sendnord' ), __( 'Users with the roles below become Sendnord contacts with a Created Account event, for segments and welcome automations. This does not subscribe them: they only get marketing email after signing up through a form or opt-in checkbox.', 'sendnord' ) );
		$selected = Sendnord_Users::roles();
		echo '<fieldset style="margin-left:24px">';
		foreach ( wp_roles()->get_names() as $role => $name ) {
			echo '<label style="display:block"><input type="checkbox" name="users_roles[]" value="' . esc_attr( $role ) . '"' . checked( in_array( $role, $selected, true ), true, false ) . '> ' . esc_html( translate_user_role( $name ) ) . '</label>';
		}
		echo '</fieldset>';
		submit_button( __( 'Save settings', 'sendnord' ) );
		echo '</form>';
		if ( Sendnord_Settings::get( 'users_sync' ) ) {
			$state = Sendnord_Settings::get( 'users_state' );
			if ( is_array( $state ) && ! empty( $state['started'] ) ) {
				echo '<p>' . esc_html(
					sprintf(
						/* translators: %d: number of users */
						empty( $state['done'] ) ? __( 'Adding users: %d so far.', 'sendnord' ) : __( 'Added %d users.', 'sendnord' ),
						(int) $state['users']
					)
				) . '</p>';
			}
			echo '<p class="description">' . esc_html__( 'Existing users are added as history: their account events never start automations.', 'sendnord' ) . '</p>';
			self::action_form( 'users_backfill', __( 'Add existing users', 'sendnord' ), 'button', '', 'users' );
		}
		self::render_errors( 'users' );
	}

	private static function render_errors( $tab ) {
		$errors = get_option( Sendnord_Settings::ERRORS, array() );
		if ( ! $errors ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Recent problems', 'sendnord' ) . '</h2><table class="widefat striped" style="max-width:900px"><tbody>';
		foreach ( $errors as $e ) {
			echo '<tr><td style="width:170px">' . esc_html( self::when( $e['at'] ) ) . '</td><td style="width:140px">' . esc_html( $e['context'] ) . '</td><td>' . esc_html( $e['message'] ) . '</td></tr>';
		}
		echo '</tbody></table><p>';
		self::action_form( 'clear_errors', __( 'Clear', 'sendnord' ), 'button', '', $tab );
		echo '</p>';
	}
}
