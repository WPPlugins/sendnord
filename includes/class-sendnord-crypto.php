<?php
/**
 * Secrets at rest: tokens and API keys are stored encrypted (libsodium
 * secretbox, bundled with WordPress via sodium_compat) under a key derived from
 * this site's AUTH salt, so a database dump alone doesn't reveal them.
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_Crypto {
	const PREFIX = 'snenc1:';

	private static function key() {
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : '';
		if ( defined( 'SENDNORD_ENCRYPTION_KEY' ) && SENDNORD_ENCRYPTION_KEY ) {
			$salt = SENDNORD_ENCRYPTION_KEY;
		}
		return hash( 'sha256', 'sendnord|' . $salt, true );
	}

	public static function encrypt( $plain ) {
		if ( '' === (string) $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( (string) $plain, $nonce, self::key() );
		return self::PREFIX . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/** Returns '' when the value can't be opened (salts changed: reconnect). */
	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, self::key() );
		return false === $plain ? '' : $plain;
	}
}
