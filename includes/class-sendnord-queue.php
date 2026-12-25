<?php
/**
 * Background delivery with retries, so a slow or unavailable Sendnord never
 * slows checkout or loses an order. Uses WooCommerce's Action Scheduler when
 * present (logged, visible under Tools › Scheduled Actions), else WP-Cron.
 *
 * Retries: rate limits (429, honouring Retry-After) and server errors back off
 * 1, 5, 15, 60, 240 minutes; client errors (4xx) are recorded and dropped.
 * Every event carries a unique_id, so a retried delivery is stored once.
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_Queue {
	const HOOK    = 'sendnord_deliver';
	const GROUP   = 'sendnord';
	const BACKOFF = array( 60, 300, 900, 3600, 14400 );

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 1 );
	}

	/** Queue an API call. $job = [method, path, body, query?, context?]. */
	public static function push( array $job, $delay = 0 ) {
		$job = array_merge( array( 'query' => array(), 'attempt' => 0, 'context' => 'sync' ), $job );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + (int) $delay, self::HOOK, array( $job ), self::GROUP );
		} else {
			wp_schedule_single_event( time() + (int) $delay, self::HOOK, array( $job ) );
		}
	}

	public static function run( $job ) {
		if ( ! is_array( $job ) || empty( $job['path'] ) || ! Sendnord_Settings::connected() ) {
			return;
		}
		try {
			Sendnord_Api::request( $job['method'], $job['path'], isset( $job['body'] ) ? $job['body'] : null, (array) $job['query'] );
			if ( ! empty( $job['then'] ) && is_array( $job['then'] ) ) {
				self::push( $job['then'] );
			}
		} catch ( Sendnord_Api_Error $e ) {
			$attempt = (int) $job['attempt'];
			if ( $e->retryable && $attempt < count( self::BACKOFF ) ) {
				$job['attempt'] = $attempt + 1;
				self::push( $job, max( self::BACKOFF[ $attempt ], (int) $e->retry_after ) );
				return;
			}
			Sendnord_Settings::record_error( $job['context'], $e->getMessage() );
		}
	}
}
