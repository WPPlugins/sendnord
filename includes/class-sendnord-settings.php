<?php
/**
 * Options. Credentials live in their own non-autoloaded option, encrypted.
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_Settings {
	const OPTION      = 'sendnord_settings';
	const CREDENTIALS = 'sendnord_credentials';
	const ERRORS      = 'sendnord_recent_errors';

	public static function defaults() {
		return array(
			'account_name'          => '',
			'account_id'            => 0,
			'optin_form'            => '',
			// Empty means the translated default, see Sendnord_Optins::label(). No __() here: this runs on
			// plugins_loaded, and translating before init makes WordPress 6.7+ log a "_load_textdomain_just_in_time" notice.
			'optin_label'           => '',
			'optin_registration'    => false,
			'optin_comments'        => false,
			'optin_checkout'        => true,
			'woo_orders'            => true,
			'woo_products'          => true,
			'woo_abandoned'         => true,
			'woo_browse'            => false,
			'woo_catalog'           => true,
			'woo_coupons'           => true,
			'users_sync'            => false,
			'users_roles'           => array( 'customer', 'subscriber' ),
			'import_state'          => array(),
			'catalog_state'         => array(),
			'users_state'           => array(),
			'store'                 => array(),
			'store_scope_missing'   => false,
			'coupons_next'          => 0,
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function update( array $values ) {
		update_option( self::OPTION, array_merge( self::all(), $values ), false );
	}

	/** @return array{type:string,access_token?:string,refresh_token?:string,expires_at?:int,api_key?:string}|null */
	public static function credentials() {
		$stored = get_option( self::CREDENTIALS, '' );
		if ( ! $stored ) {
			return null;
		}
		$json = json_decode( Sendnord_Crypto::decrypt( $stored ), true );
		return is_array( $json ) && ! empty( $json['type'] ) ? $json : null;
	}

	public static function save_credentials( array $creds ) {
		update_option( self::CREDENTIALS, Sendnord_Crypto::encrypt( wp_json_encode( $creds ) ), false );
	}

	public static function clear_credentials() {
		delete_option( self::CREDENTIALS );
	}

	public static function connected() {
		return null !== self::credentials();
	}

	/** Remember a failure for the settings screen. Never stores secrets or bodies. */
	public static function record_error( $context, $message ) {
		$errors = get_option( self::ERRORS, array() );
		$errors = is_array( $errors ) ? $errors : array();
		array_unshift(
			$errors,
			array(
				'at'      => time(),
				'context' => substr( sanitize_text_field( (string) $context ), 0, 80 ),
				// Server messages are escaped when thrown; decode so the log's esc_html() shows them once.
				'message' => substr( sanitize_text_field( wp_specialchars_decode( (string) $message, ENT_QUOTES ) ), 0, 300 ),
			)
		);
		update_option( self::ERRORS, array_slice( $errors, 0, 20 ), false );
	}
}
