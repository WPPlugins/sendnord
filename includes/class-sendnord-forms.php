<?php
/**
 * Sendnord signup forms on the site: a block ("Sendnord form") and the
 * [sendnord_form id="..."] shortcode. The form renders from its Sendnord
 * configuration (fields, labels, consent text, double opt-in) and is submitted
 * to WordPress, which forwards it server-side with the visitor's IP, browser
 * and page as proof of consent. No key ever reaches the browser.
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_Forms {
	const ACTION   = 'sendnord_subscribe';
	const STANDARD = array( 'name', 'phone', 'company', 'job_title', 'country', 'city' );

	public static function init() {
		add_shortcode( 'sendnord_form', array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'rest_routes' ) );
	}

	public static function register_block() {
		if ( function_exists( 'register_block_type' ) ) {
			register_block_type( SENDNORD_DIR . 'blocks/form', array( 'render_callback' => array( __CLASS__, 'render_block' ) ) );
		}
	}

	/** Editor-only list of forms for the block's picker. */
	public static function rest_routes() {
		register_rest_route(
			'sendnord/v1',
			'/forms',
			array(
				'methods'             => 'GET',
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'callback'            => static function () {
					return rest_ensure_response( self::forms() );
				},
			)
		);
	}

	/** The workspace's active forms, cached 10 minutes. */
	public static function forms() {
		$cached = get_transient( 'sendnord_forms' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$out = array();
		try {
			$res = Sendnord_Api::request( 'GET', '/forms', null, array( 'limit' => '100' ) );
			foreach ( (array) ( isset( $res['data'] ) ? $res['data'] : array() ) as $f ) {
				if ( isset( $f['status'] ) && 'active' !== $f['status'] ) {
					continue;
				}
				$out[] = array( 'public_id' => (string) $f['public_id'], 'name' => (string) $f['name'] );
			}
			set_transient( 'sendnord_forms', $out, 10 * MINUTE_IN_SECONDS );
		} catch ( Sendnord_Api_Error $e ) {
			Sendnord_Settings::record_error( 'forms', $e->getMessage() );
		}
		return $out;
	}

	/** A form's public config (fields, consent, texts), cached 10 minutes. */
	public static function config( $public_id ) {
		$public_id = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $public_id );
		if ( '' === $public_id ) {
			return null;
		}
		$key    = 'sendnord_form_' . md5( $public_id );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$res = wp_remote_get( SENDNORD_API_BASE . '/track/optin/form/' . rawurlencode( $public_id ), array( 'timeout' => 10 ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$form = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $form ) ) {
			return null;
		}
		set_transient( $key, $form, 10 * MINUTE_IN_SECONDS );
		return $form;
	}

	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => '' ), $atts, 'sendnord_form' );
		return self::render( $atts['id'] );
	}

	public static function render_block( $attributes ) {
		return self::render( isset( $attributes['formId'] ) ? $attributes['formId'] : '' );
	}

	public static function render( $public_id ) {
		$form = self::config( $public_id );
		if ( ! $form ) {
			return current_user_can( 'edit_posts' )
				? '<p class="sendnord-form-missing">' . esc_html__( 'This Sendnord form is not available. Check that it is active in Sendnord.', 'sendnord' ) . '</p>'
				: '';
		}
		$cfg    = isset( $form['config'] ) && is_array( $form['config'] ) ? $form['config'] : array();
		$fields = isset( $cfg['fields'] ) && is_array( $cfg['fields'] ) ? $cfg['fields'] : array( array( 'key' => 'email', 'enabled' => true, 'required' => true ) );
		// Only chooses which message to show after a signup; changes nothing.
		$status = isset( $_GET['sendnord'] ) && isset( $_GET['sendnord_form'] ) && $_GET['sendnord_form'] === $form['public_id'] // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? sanitize_key( wp_unslash( $_GET['sendnord'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		wp_enqueue_style( 'sendnord-form', SENDNORD_URL . 'assets/form.css', array(), SENDNORD_VERSION );

		ob_start();
		// The id is the anchor the form returns to after sending (see handle()).
		echo '<div class="sendnord-form" id="' . esc_attr( 'sendnord-' . $form['public_id'] ) . '">';
		if ( ! empty( $cfg['title'] ) ) {
			echo '<h3 class="sendnord-form__title">' . esc_html( $cfg['title'] ) . '</h3>';
		}
		if ( ! empty( $cfg['description'] ) ) {
			echo '<p class="sendnord-form__description">' . esc_html( $cfg['description'] ) . '</p>';
		}
		if ( 'subscribed' === $status || 'pending' === $status ) {
			$msg = 'pending' === $status
				? ( ! empty( $cfg['confirmMessage'] ) ? $cfg['confirmMessage'] : __( 'Almost done: check your inbox and confirm your subscription.', 'sendnord' ) )
				: ( ! empty( $cfg['successMessage'] ) ? $cfg['successMessage'] : __( 'Thanks for subscribing!', 'sendnord' ) );
			echo '<p class="sendnord-form__notice" role="status">' . esc_html( $msg ) . '</p></div>';
			return ob_get_clean();
		}
		if ( 'error' === $status ) {
			echo '<p class="sendnord-form__error" role="alert">' . esc_html__( 'Something went wrong. Please try again.', 'sendnord' ) . '</p>';
		}
		if ( 'consent' === $status ) {
			echo '<p class="sendnord-form__error" role="alert">' . esc_html__( 'Please tick the box to agree before subscribing.', 'sendnord' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="sendnord_form" value="' . esc_attr( $form['public_id'] ) . '">';
		wp_nonce_field( 'sendnord_form_' . $form['public_id'], 'sendnord_nonce' );
		foreach ( $fields as $f ) {
			if ( empty( $f['enabled'] ) && 'email' !== $f['key'] ) {
				continue;
			}
			$key      = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $f['key'] );
			$required = ! empty( $f['required'] ) || 'email' === $key;
			$label    = ! empty( $f['label'] ) ? $f['label'] : ucwords( str_replace( '_', ' ', $key ) );
			$type     = 'email' === $key ? 'email' : ( 'phone' === $key ? 'tel' : 'text' );
			$id       = 'sendnord-' . esc_attr( $form['public_id'] ) . '-' . $key;
			echo '<p class="sendnord-form__field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . ( $required ? ' <span aria-hidden="true">*</span>' : '' ) . '</label>';
			echo '<input id="' . esc_attr( $id ) . '" type="' . esc_attr( $type ) . '" name="sendnord_fields[' . esc_attr( $key ) . ']"'
				. ( ! empty( $f['placeholder'] ) ? ' placeholder="' . esc_attr( $f['placeholder'] ) . '"' : '' )
				. ( 'email' === $key ? ' autocomplete="email"' : '' ) . ( $required ? ' required' : '' ) . '></p>';
		}
		$consent = isset( $cfg['consent'] ) && is_array( $cfg['consent'] ) ? $cfg['consent'] : array();
		if ( ! empty( $consent['required'] ) ) {
			$label  = ! empty( $consent['label'] ) ? $consent['label'] : __( 'I agree to receive emails.', 'sendnord' );
			$policy = ! empty( $consent['policyUrl'] ) ? esc_url( (string) $consent['policyUrl'], array( 'http', 'https' ) ) : '';
			$link   = '';
			if ( $policy ) {
				// As on the hosted form: "... accept the <privacy policy>" links to the policy.
				$link = ' <a href="' . $policy . '" target="_blank" rel="noopener noreferrer">' . esc_html( ! empty( $consent['policyLabel'] ) ? (string) $consent['policyLabel'] : __( 'Privacy policy', 'sendnord' ) ) . '</a>';
			}
			echo '<p class="sendnord-form__consent"><label><input type="checkbox" name="sendnord_consent" value="1" required> <span>' . esc_html( $label ) . $link . '</span></label></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $link is built from esc_url() and esc_html().
		}
		// Honeypot: hidden from people, filled by bots.
		echo '<p class="sendnord-form__hp" aria-hidden="true"><label>Website <input type="text" name="sendnord_website" tabindex="-1" autocomplete="off"></label></p>';
		$button = ! empty( $cfg['buttonLabel'] ) ? $cfg['buttonLabel'] : __( 'Subscribe', 'sendnord' );
		echo '<p><button type="submit" class="sendnord-form__submit wp-element-button">' . esc_html( $button ) . '</button></p>';
		echo '</form></div>';
		return ob_get_clean();
	}

	/** Visitor evidence for the consent record. */
	public static function visitor() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return array(
			'visitor_ip' => filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : null,
			'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 500 ) : null,
		);
	}

	/**
	 * Submit a signup to Sendnord now (the visitor waits for the answer).
	 *
	 * @return string subscribed|pending|error
	 */
	public static function submit( $public_id, $email, array $fields, $consent, $source_url, $honeypot = '' ) {
		$clean = array();
		foreach ( $fields as $k => $v ) {
			$k = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $k );
			if ( '' !== $k && 'email' !== $k && is_scalar( $v ) && '' !== trim( (string) $v ) ) {
				$clean[ $k ] = substr( sanitize_text_field( (string) $v ), 0, 255 );
			}
		}
		$body = array_merge(
			array(
				'email'      => $email,
				'fields'     => (object) $clean,
				'consent'    => (bool) $consent,
				'source_url' => $source_url ? substr( esc_url_raw( $source_url ), 0, 2000 ) : null,
				'website'    => $honeypot ? substr( (string) $honeypot, 0, 200 ) : null,
			),
			self::visitor()
		);
		try {
			$res = Sendnord_Api::request( 'POST', '/forms/' . rawurlencode( $public_id ) . '/submissions', $body );
			return isset( $res['status'] ) && 'pending' === $res['status'] ? 'pending' : 'subscribed';
		} catch ( Sendnord_Api_Error $e ) {
			if ( $e->retryable ) {
				// Keep the signup: deliver it in the background.
				Sendnord_Queue::push( array( 'method' => 'POST', 'path' => '/forms/' . rawurlencode( $public_id ) . '/submissions', 'body' => $body, 'context' => 'form' ), 60 );
				return 'subscribed';
			}
			Sendnord_Settings::record_error( 'form', $e->getMessage() );
			return 'error';
		}
	}

	/** Rate limit: 5 signups per IP per 10 minutes. */
	private static function throttled() {
		$v   = self::visitor();
		$key = 'sendnord_rl_' . md5( (string) $v['visitor_ip'] );
		$n   = (int) get_transient( $key );
		set_transient( $key, $n + 1, 10 * MINUTE_IN_SECONDS );
		return $n >= 5;
	}

	public static function handle() {
		// Each form has its own nonce, so its id is read first; nothing happens before the nonce is checked below.
		$public_id = isset( $_POST['sendnord_form'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_POST['sendnord_form'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- see above.
		$back      = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		$back      = remove_query_arg( array( 'sendnord', 'sendnord_form' ), $back );
		$go        = static function ( $status ) use ( $back, $public_id ) {
			wp_safe_redirect( add_query_arg( array( 'sendnord' => $status, 'sendnord_form' => $public_id ), $back ) . '#sendnord-' . $public_id );
			exit;
		};
		if ( '' === $public_id || ! isset( $_POST['sendnord_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sendnord_nonce'] ) ), 'sendnord_form_' . $public_id ) ) {
			$go( 'error' );
		}
		$fields = isset( $_POST['sendnord_fields'] ) && is_array( $_POST['sendnord_fields'] ) ? map_deep( wp_unslash( $_POST['sendnord_fields'] ), 'sanitize_text_field' ) : array();
		$email  = isset( $fields['email'] ) ? sanitize_email( $fields['email'] ) : '';
		if ( ! is_email( $email ) ) {
			$go( 'error' );
		}
		$honeypot = isset( $_POST['sendnord_website'] ) ? sanitize_text_field( wp_unslash( $_POST['sendnord_website'] ) ) : '';
		if ( '' !== $honeypot ) {
			$go( 'subscribed' ); // Bots learn nothing.
		}
		$form = self::config( $public_id );
		if ( ! $form || ! isset( $form['config'] ) || ! is_array( $form['config'] ) ) {
			$go( 'error' ); // Whether the form requires consent is unknown: nothing is sent.
		}
		$consent = ! empty( $_POST['sendnord_consent'] );
		if ( ! empty( $form['config']['consent']['required'] ) && ! $consent ) {
			$go( 'consent' );
		}
		if ( self::throttled() ) {
			$go( 'error' );
		}
		$go( self::submit( $public_id, $email, $fields, $consent, $back ) );
	}
}
