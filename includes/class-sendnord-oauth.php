<?php
/**
 * "Connect to Sendnord": OAuth 2.0 authorization code + PKCE (S256) with the
 * public WordPress client. The redirect is this site's own
 * /wp-admin/admin.php?page=sendnord (also under an install folder, such as
 * /shop/wp-admin/admin.php), which Sendnord accepts for any https site
 * (per-site redirect policy). An API key is the fallback for plain-http sites
 * or where sign-in is blocked.
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_OAuth {
	const SCOPES = 'contacts:read contacts:write forms:read events:write store:write';
	/** What plugin 1.0 asked for: used if Sendnord doesn't offer store:write yet. */
	const BASE_SCOPES = 'contacts:read contacts:write forms:read events:write';

	public static function redirect_uri() {
		return admin_url( 'admin.php?page=sendnord' );
	}

	/** Sendnord only signs in https sites (and localhost while developing). */
	public static function available() {
		$url  = self::redirect_uri();
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return 0 === strpos( $url, 'https://' ) || in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true );
	}

	/** Whether the connection may sync the store's products and make coupon codes. */
	public static function has_scope( $scope ) {
		$creds = Sendnord_Settings::credentials();
		if ( ! $creds ) {
			return false;
		}
		if ( 'oauth' !== $creds['type'] ) {
			return true; // An API key's permissions show when it's used.
		}
		return in_array( $scope, preg_split( '/\s+/', isset( $creds['scope'] ) ? (string) $creds['scope'] : '' ), true );
	}

	private static function b64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/** The authorize URL; the verifier is kept server-side, bound to this admin. */
	public static function authorize_url( $scopes = self::SCOPES ) {
		$verifier = self::b64url( random_bytes( 48 ) );
		$state    = self::b64url( random_bytes( 24 ) );
		set_transient(
			'sendnord_oauth_' . $state,
			array(
				'verifier' => $verifier,
				'user'     => get_current_user_id(),
				'scopes'   => $scopes,
			),
			15 * MINUTE_IN_SECONDS
		);
		return add_query_arg(
			array(
				'response_type'         => 'code',
				'client_id'             => SENDNORD_OAUTH_CLIENT_ID,
				'redirect_uri'          => rawurlencode( self::redirect_uri() ),
				'scope'                 => rawurlencode( $scopes ),
				'state'                 => $state,
				'code_challenge'        => self::b64url( hash( 'sha256', $verifier, true ) ),
				'code_challenge_method' => 'S256',
			),
			SENDNORD_APP_BASE . '/oauth/authorize'
		);
	}

	/**
	 * Sendnord answered invalid_scope: it doesn't offer store sync to this
	 * plugin yet. Ask again without it (once), so connecting still works.
	 *
	 * @return string|null the new authorize URL, or null
	 */
	public static function retry_without_store( $state ) {
		$key   = 'sendnord_oauth_' . preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $state );
		$saved = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $saved ) || (int) $saved['user'] !== get_current_user_id() || ( isset( $saved['scopes'] ) && self::BASE_SCOPES === $saved['scopes'] ) ) {
			return null;
		}
		return self::authorize_url( self::BASE_SCOPES );
	}

	/**
	 * Finish the flow on the redirect back.
	 *
	 * @throws Sendnord_Api_Error
	 */
	public static function complete( $code, $state ) {
		$key   = 'sendnord_oauth_' . preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $state );
		$saved = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $saved ) || (int) $saved['user'] !== get_current_user_id() ) {
			throw new Sendnord_Api_Error( 'That sign-in link expired. Click Connect to Sendnord again.', 400, false );
		}
		$tokens = Sendnord_Api::token_request(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => (string) $code,
				'redirect_uri'  => self::redirect_uri(),
				'client_id'     => SENDNORD_OAUTH_CLIENT_ID,
				'code_verifier' => $saved['verifier'],
			)
		);
		Sendnord_Settings::save_credentials(
			array(
				'type'          => 'oauth',
				'access_token'  => $tokens['access_token'],
				'refresh_token' => isset( $tokens['refresh_token'] ) ? $tokens['refresh_token'] : '',
				'expires_at'    => time() + (int) ( isset( $tokens['expires_in'] ) ? $tokens['expires_in'] : 3600 ),
				'scope'         => isset( $tokens['scope'] ) ? $tokens['scope'] : ( isset( $saved['scopes'] ) ? $saved['scopes'] : self::SCOPES ),
			)
		);
		self::store_account();
	}

	/** Connect with an API key instead. @throws Sendnord_Api_Error */
	public static function connect_api_key( $key ) {
		$key = trim( (string) $key );
		if ( '' === $key ) {
			throw new Sendnord_Api_Error( 'Paste an API key.', 400, false );
		}
		$previous = Sendnord_Settings::credentials();
		Sendnord_Settings::save_credentials( array( 'type' => 'api_key', 'api_key' => $key ) );
		try {
			self::store_account();
		} catch ( Sendnord_Api_Error $e ) {
			if ( $previous ) {
				Sendnord_Settings::save_credentials( $previous );
			} else {
				Sendnord_Settings::clear_credentials();
			}
			throw new Sendnord_Api_Error( 'Sendnord did not accept that API key.', (int) $e->status, false );
		}
	}

	/** GET /me: also the connection test. */
	public static function store_account() {
		$me      = Sendnord_Api::request( 'GET', '/me' );
		$account = isset( $me['data']['account'] ) ? $me['data']['account'] : array();
		Sendnord_Settings::update(
			array(
				'account_name' => isset( $account['name'] ) ? (string) $account['name'] : ( isset( $account['email'] ) ? (string) $account['email'] : '' ),
				'account_id'   => isset( $account['id'] ) ? (int) $account['id'] : 0,
			)
		);
		return $account;
	}

	/** Revoke at Sendnord (best effort), then forget locally. */
	public static function disconnect() {
		$creds = Sendnord_Settings::credentials();
		if ( $creds && 'oauth' === $creds['type'] && ! empty( $creds['refresh_token'] ) ) {
			wp_remote_post(
				SENDNORD_API_BASE . '/oauth/revoke',
				array(
					'timeout'  => 10,
					'blocking' => false,
					'body'     => array(
						'token'           => $creds['refresh_token'],
						'token_type_hint' => 'refresh_token',
						'client_id'       => SENDNORD_OAUTH_CLIENT_ID,
					),
				)
			);
		}
		Sendnord_Settings::clear_credentials();
		Sendnord_Settings::update( array( 'account_name' => '', 'account_id' => 0 ) );
	}
}
