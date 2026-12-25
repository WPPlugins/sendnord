<?php
/**
 * Unticked "email me news" checkboxes on registration, comments and the
 * WooCommerce checkout (classic and block checkout). Ticking it signs the
 * person up through the chosen Sendnord form, so that form's list, double
 * opt-in and consent text apply, with the visitor's IP / browser / page kept as
 * proof. Not ticking it never subscribes anyone.
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_Optins {
	const FIELD      = 'sendnord_optin';
	const NONCE      = 'sendnord_optin_nonce';
	const BLOCK_ID   = 'sendnord/marketing-optin';
	const ORDER_META = '_sendnord_optin';

	/** The classic checkout's tick, read before WooCommerce signs a new customer in (null: not read). */
	private static $checkout_tick = null;

	public static function init() {
		if ( ! Sendnord_Settings::get( 'optin_form' ) ) {
			return;
		}
		if ( Sendnord_Settings::get( 'optin_registration' ) ) {
			add_action( 'register_form', array( __CLASS__, 'checkbox' ) );
			add_action( 'user_register', array( __CLASS__, 'on_register' ) );
		}
		if ( Sendnord_Settings::get( 'optin_comments' ) ) {
			add_filter( 'comment_form_submit_field', array( __CLASS__, 'comment_checkbox' ), 10 );
			add_action( 'comment_post', array( __CLASS__, 'on_comment' ), 10, 3 );
		}
		if ( Sendnord_Settings::get( 'optin_checkout' ) ) {
			add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'checkbox' ) );
			add_action( 'woocommerce_checkout_process', array( __CLASS__, 'remember_checkout_tick' ) );
			add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'classic_checkout_meta' ), 10, 2 );
			add_action( 'woocommerce_init', array( __CLASS__, 'register_block_field' ) );
			add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'block_checkout_meta' ) );
		}
	}

	public static function label() {
		$label = (string) Sendnord_Settings::get( 'optin_label' );
		return '' !== $label ? $label : __( 'Email me news and offers. I can unsubscribe at any time.', 'sendnord' );
	}

	public static function checkbox() {
		wp_nonce_field( self::FIELD, self::NONCE, false );
		echo '<p class="form-row sendnord-optin"><label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">'
			. '<input type="checkbox" class="woocommerce-form__input-checkbox input-checkbox" name="' . esc_attr( self::FIELD ) . '" value="1"> '
			. '<span>' . esc_html( self::label() ) . '</span></label></p>';
	}

	public static function comment_checkbox( $submit ) {
		ob_start();
		self::checkbox();
		return ob_get_clean() . $submit;
	}

	/** Our own nonce: WordPress has none on the registration and comment forms. */
	private static function ticked() {
		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), self::FIELD ) ) {
			return false;
		}
		return ! empty( $_POST[ self::FIELD ] );
	}

	private static function page() {
		return wp_get_referer() ? wp_get_referer() : home_url( '/' );
	}

	public static function on_register( $user_id ) {
		// An account made at checkout: the order signs them up, see subscribe_from_order().
		if ( null !== self::$checkout_tick || ! self::ticked() ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( $user && is_email( $user->user_email ) ) {
			Sendnord_Forms::submit( Sendnord_Settings::get( 'optin_form' ), $user->user_email, array( 'name' => $user->display_name ), true, self::page() );
		}
	}

	public static function on_comment( $comment_id, $approved, $data ) {
		if ( ! self::ticked() || 'spam' === $approved || empty( $data['comment_author_email'] ) ) {
			return;
		}
		Sendnord_Forms::submit( Sendnord_Settings::get( 'optin_form' ), $data['comment_author_email'], array( 'name' => $data['comment_author'] ), true, get_permalink( $data['comment_post_ID'] ) );
	}

	// ── WooCommerce: remember the choice on the order, subscribe when it's placed ──

	/** An account made during checkout signs the shopper in, and nonces belong to a user: check it before that. */
	public static function remember_checkout_tick() {
		self::$checkout_tick = self::ticked();
	}

	public static function classic_checkout_meta( $order, $data ) {
		if ( null === self::$checkout_tick ? self::ticked() : self::$checkout_tick ) {
			$order->update_meta_data( self::ORDER_META, self::evidence( wc_get_checkout_url() ) );
		}
	}

	/** Block checkout: an additional checkout field (WooCommerce 8.9+). */
	public static function register_block_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::BLOCK_ID,
				'label'    => self::label(),
				'location' => 'order',
				'type'     => 'checkbox',
				'required' => false,
			)
		);
	}

	public static function block_checkout_meta( $order ) {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Package' ) ) {
			return;
		}
		try {
			$fields = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );
			if ( $fields->get_field_from_object( self::BLOCK_ID, $order, 'other' ) ) {
				$order->update_meta_data( self::ORDER_META, self::evidence( wc_get_checkout_url() ) );
				$order->save_meta_data();
			}
		} catch ( \Throwable $e ) {
			Sendnord_Settings::record_error( 'checkout', 'Could not read the checkout opt-in.' );
		}
	}

	private static function evidence( $page ) {
		return array_merge( Sendnord_Forms::visitor(), array( 'source_url' => $page, 'at' => time() ) );
	}

	/** Called by Sendnord_Woo when an order is placed. Background, with retries. */
	public static function subscribe_from_order( $order ) {
		$evidence = $order->get_meta( self::ORDER_META );
		$form     = Sendnord_Settings::get( 'optin_form' );
		if ( ! is_array( $evidence ) || ! $form || $order->get_meta( '_sendnord_optin_sent' ) ) {
			return;
		}
		$order->update_meta_data( '_sendnord_optin_sent', time() );
		$order->save_meta_data();
		Sendnord_Queue::push(
			array(
				'method'  => 'POST',
				'path'    => '/forms/' . rawurlencode( $form ) . '/submissions',
				'context' => 'checkout opt-in',
				'body'    => array(
					'email'      => $order->get_billing_email(),
					'consent'    => true,
					'fields'     => (object) array_filter(
						array(
							'name'    => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
							'phone'   => $order->get_billing_phone(),
							'city'    => $order->get_billing_city(),
							'country' => $order->get_billing_country(),
						)
					),
					'visitor_ip' => isset( $evidence['visitor_ip'] ) ? $evidence['visitor_ip'] : $order->get_customer_ip_address(),
					'user_agent' => isset( $evidence['user_agent'] ) ? $evidence['user_agent'] : $order->get_customer_user_agent(),
					'source_url' => isset( $evidence['source_url'] ) ? $evidence['source_url'] : null,
				),
			)
		);
	}
}
