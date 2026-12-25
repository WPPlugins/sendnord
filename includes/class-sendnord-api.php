<?php
/**
 * Calls to the Sendnord public API (https://api.sendnord.com/api/v1).
 *
 * OAuth access tokens are refreshed shortly before expiry; Sendnord rotates the
 * refresh token on every use, so a site-wide lock keeps two requests from
 * spending the same refresh token. A revoked grant disconnects the plugin
 * instead of retrying forever.
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_Api_Error extends Exception {
	/** @var int */
	public $status;
	/** @var bool */
	public $retryable;
	/** @var int seconds */
	public $retry_after;
	/** @var string Sendnord's error code, e.g. insufficient_scope */
	public $error_code;

	public function __construct( $message, $status = 0, $retryable = false, $retry_after = 0, $error_code = '' ) {
		parent::__construct( $message );
		$this->status      = (int) $status;
		$this->retryable   = (bool) $retryable;
		$this->retry_after = (int) $retry_after;
		$this->error_code  = (string) $error_code;
	}
}

class Sendnord_Api {
	const TIMEOUT = 15;

	/**
	 * @return array decoded JSON (empty array for empty bodies)
	 * @throws Sendnord_Api_Error
	 */
	public static function request( $method, $path, $body = null, array $query = array(), $allow_404 = false ) {
		$creds = Sendnord_Settings::credentials();
		if ( ! $creds ) {
			throw new Sendnord_Api_Error( 'Not connected to Sendnord.', 0, false );
		}
		$response = self::send( $method, $path, $body, $query, self::auth_headers( $creds ) );
		$status   = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $status && 'oauth' === $creds['type'] ) {
			// Token expired early or was rotated elsewhere: refresh once and retry.
			$creds    = self::refresh( true );
			$response = self::send( $method, $path, $body, $query, self::auth_headers( $creds ) );
			$status   = (int) wp_remote_retrieve_response_code( $response );
		}
		return self::decode( $response, $status, $allow_404 );
	}

	private static function send( $method, $path, $body, array $query, array $headers ) {
		$url = SENDNORD_API_BASE . '/api/v1' . $path;
		if ( $query ) {
			$url = add_query_arg( array_map( 'rawurlencode', $query ), $url );
		}
		$args = array(
			'method'     => strtoupper( $method ),
			'timeout'    => self::TIMEOUT,
			'headers'    => $headers + array(
				'Accept'     => 'application/json',
				'User-Agent' => 'Sendnord-WordPress/' . SENDNORD_VERSION,
			),
			'user-agent' => 'Sendnord-WordPress/' . SENDNORD_VERSION,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new Sendnord_Api_Error( 'Sendnord could not be reached.', 0, true, 60 );
		}
		return $response;
	}

	private static function decode( $response, $status, $allow_404 ) {
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();
		if ( $status >= 200 && $status < 300 ) {
			return $data;
		}
		if ( 404 === $status && $allow_404 ) {
			return null;
		}
		$detail = isset( $data['detail'] ) ? $data['detail'] : ( isset( $data['message'] ) ? $data['message'] : '' );
		if ( is_array( $detail ) ) {
			$detail = isset( $detail['message'] ) ? $detail['message'] : wp_json_encode( $detail );
		}
		$message = $detail ? (string) $detail : sprintf( 'Sendnord answered HTTP %d.', $status );
		if ( 401 === $status ) {
			self::disconnected_by_sendnord();
			throw new Sendnord_Api_Error( 'Sendnord access was revoked. Connect again on the Sendnord page in the WordPress admin.', 401, false );
		}
		$retry_after = (int) wp_remote_retrieve_header( $response, 'retry-after' );
		$retryable   = 429 === $status || $status >= 500;
		$code        = isset( $data['code'] ) && is_string( $data['code'] ) ? $data['code'] : '';
		if ( '' === $code && isset( $data['error']['code'] ) && is_string( $data['error']['code'] ) ) {
			$code = $data['error']['code'];
		}
		throw new Sendnord_Api_Error( esc_html( $message ), (int) $status, (bool) $retryable, (int) ( $retry_after ? $retry_after : 60 ), esc_html( $code ) );
	}

	private static function auth_headers( array $creds ) {
		if ( 'api_key' === $creds['type'] ) {
			return array( 'api-key' => $creds['api_key'] );
		}
		if ( empty( $creds['access_token'] ) || (int) $creds['expires_at'] < time() + 60 ) {
			$creds = self::refresh( false );
		}
		return array( 'Authorization' => 'Bearer ' . $creds['access_token'] );
	}

	/**
	 * Exchange the refresh token (rotating) for a new pair.
	 *
	 * @throws Sendnord_Api_Error
	 */
	public static function refresh( $force ) {
		$lock = 'sendnord_refresh_lock';
		for ( $i = 0; $i < 10 && get_transient( $lock ); $i++ ) {
			usleep( 300000 ); // Another request is refreshing: wait for its result.
		}
		$creds = Sendnord_Settings::credentials();
		if ( ! $creds || 'oauth' !== $creds['type'] ) {
			throw new Sendnord_Api_Error( 'Not connected to Sendnord.', 0, false );
		}
		if ( ! $force && ! empty( $creds['access_token'] ) && (int) $creds['expires_at'] >= time() + 60 ) {
			return $creds; // Refreshed by the request we waited for.
		}
		set_transient( $lock, 1, 30 );
		try {
			$tokens = self::token_request(
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $creds['refresh_token'],
					'client_id'     => SENDNORD_OAUTH_CLIENT_ID,
				)
			);
			$creds = array(
				'type'          => 'oauth',
				'access_token'  => $tokens['access_token'],
				'refresh_token' => isset( $tokens['refresh_token'] ) ? $tokens['refresh_token'] : $creds['refresh_token'],
				'expires_at'    => time() + (int) ( isset( $tokens['expires_in'] ) ? $tokens['expires_in'] : 3600 ),
				'scope'         => isset( $tokens['scope'] ) ? $tokens['scope'] : ( isset( $creds['scope'] ) ? $creds['scope'] : '' ),
			);
			Sendnord_Settings::save_credentials( $creds );
			return $creds;
		} finally {
			delete_transient( $lock );
		}
	}

	/** POST /oauth/token (form-encoded). @throws Sendnord_Api_Error */
	public static function token_request( array $form ) {
		$response = wp_remote_post(
			SENDNORD_API_BASE . '/oauth/token',
			array(
				'timeout' => self::TIMEOUT,
				'body'    => $form,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new Sendnord_Api_Error( 'Sendnord could not be reached.', 0, true, 60 );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 === $status && is_array( $data ) && ! empty( $data['access_token'] ) ) {
			return $data;
		}
		$error = is_array( $data ) && isset( $data['error'] ) ? $data['error'] : '';
		if ( 'invalid_grant' === $error ) {
			self::disconnected_by_sendnord();
			throw new Sendnord_Api_Error( 'Sendnord access was revoked. Connect again on the Sendnord page in the WordPress admin.', 401, false );
		}
		throw new Sendnord_Api_Error( 'Sendnord sign-in failed.', (int) $status, (bool) ( $status >= 500 ), 60 );
	}

	private static function disconnected_by_sendnord() {
		Sendnord_Settings::clear_credentials();
		Sendnord_Settings::record_error( 'connection', 'Sendnord access was revoked or expired. Connect again.' );
	}
}
