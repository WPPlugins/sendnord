<?php
/**
 * Unique WooCommerce coupon codes for Sendnord emails.
 *
 * In Sendnord you create a coupon of the kind "WooCommerce" and name a
 * template: an ordinary WooCommerce coupon with the discount and rules you
 * want. Every few minutes this site asks Sendnord which codes to make
 * (POST /store/coupon-requests), makes each as a copy of the template that
 * works once, for one customer, until the end date Sendnord gives, and reports
 * them (POST /store/coupon-codes). Sendnord only puts a code in an email after
 * the store has confirmed it exists.
 *
 * Expired copies nobody used are deleted after 30 days.
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_Coupons {
	const HOOK        = 'sendnord_coupons';
	const META        = '_sendnord_coupon';
	const EVERY       = 300;
	const TIME_BUDGET = 20;
	const KEEP_DAYS   = 30;

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
	}

	public static function enabled() {
		return Sendnord_Store::allowed() && (bool) Sendnord_Settings::get( 'woo_coupons' );
	}

	/** A recurring check every five minutes while coupons are on; none when off. */
	public static function schedule() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		$scheduled = as_has_scheduled_action( self::HOOK, array(), Sendnord_Queue::GROUP );
		if ( self::enabled() && ! $scheduled ) {
			as_schedule_recurring_action( time() + 30, self::EVERY, self::HOOK, array(), Sendnord_Queue::GROUP );
			Sendnord_Settings::update( array( 'coupons_next' => 0 ) );
		} elseif ( ! self::enabled() && $scheduled ) {
			as_unschedule_all_actions( self::HOOK, array(), Sendnord_Queue::GROUP );
		}
	}

	/**
	 * Ask Sendnord what to make, make it, report it. Sendnord says when to ask
	 * again (sooner while there is more to make, rarely without coupons).
	 */
	public static function run() {
		if ( ! self::enabled() || time() < (int) Sendnord_Settings::get( 'coupons_next' ) ) {
			return;
		}
		$deadline = time() + self::TIME_BUDGET;
		$wait     = self::EVERY;
		do {
			try {
				$res = Sendnord_Api::request( 'POST', '/store/coupon-requests', array( 'store' => Sendnord_Woo::store_key() ) );
			} catch ( Sendnord_Api_Error $e ) {
				if ( 404 === $e->status ) {
					Sendnord_Store::register(); // Sendnord didn't know the store yet.
				} elseif ( ! $e->retryable ) {
					Sendnord_Settings::record_error( 'coupons', $e->getMessage() );
				}
				return;
			}
			$wait    = isset( $res['poll_after'] ) ? max( 60, min( 3600, (int) $res['poll_after'] ) ) : self::EVERY;
			$batches = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();
			foreach ( $batches as $batch ) {
				self::make_batch( $batch, $deadline );
			}
		} while ( $batches && $wait <= 60 && time() < $deadline );
		// The recurring action runs every five minutes; skip runs until Sendnord's hint.
		Sendnord_Settings::update( array( 'coupons_next' => $wait > self::EVERY ? time() + $wait - 30 : 0 ) );
	}

	/** Make one coupon's codes and report them; stops at the deadline (the rest are offered again). */
	public static function make_batch( array $batch, $deadline ) {
		$coupon_id = isset( $batch['coupon_id'] ) ? (int) $batch['coupon_id'] : 0;
		$codes     = isset( $batch['codes'] ) && is_array( $batch['codes'] ) ? $batch['codes'] : array();
		if ( ! $coupon_id || ! $codes ) {
			return;
		}
		$report      = array(
			'store'     => Sendnord_Woo::store_key(),
			'coupon_id' => $coupon_id,
			'made'      => array(),
			'failed'    => array(),
		);
		$template_id = ! empty( $batch['template'] ) ? wc_get_coupon_id_by_code( (string) $batch['template'] ) : 0;
		if ( ! $template_id ) {
			$report['failed'] = array_values( $codes );
			$report['error']  = 'template_missing';
			Sendnord_Settings::record_error(
				'coupons',
				sprintf(
					/* translators: %s: coupon code */
					__( 'The template coupon "%s" was not found in WooCommerce. Sendnord emails with this coupon wait until it exists.', 'sendnord' ),
					isset( $batch['template'] ) ? (string) $batch['template'] : ''
				)
			);
		} else {
			$template = new WC_Coupon( $template_id );
			foreach ( $codes as $code ) {
				if ( time() >= $deadline ) {
					break;
				}
				$code = (string) $code;
				if ( ! preg_match( '/^[A-Za-z0-9_-]{4,64}$/', $code ) ) {
					continue;
				}
				try {
					if ( self::make_code( $template, $code, $batch ) ) {
						$report['made'][] = $code;
					} else {
						$report['failed'][] = $code;
					}
				} catch ( Exception $e ) {
					$report['failed'][] = $code;
				}
			}
			if ( $report['failed'] && ! $report['made'] ) {
				$report['error'] = 'store_error';
			}
		}
		if ( ! $report['made'] && ! $report['failed'] ) {
			return;
		}
		try {
			Sendnord_Api::request( 'POST', '/store/coupon-codes', $report );
		} catch ( Sendnord_Api_Error $e ) {
			// Unreported codes are offered again in 15 minutes; a code that exists already counts as made.
			Sendnord_Settings::record_error( 'coupons', $e->getMessage() );
		}
	}

	/**
	 * One copy of the template: same discount and rules, one use, one use per
	 * customer, ends when Sendnord says (never, if it gives no end).
	 */
	public static function make_code( $template, $code, array $batch ) {
		if ( wc_get_coupon_id_by_code( $code ) ) {
			return true; // Made on an earlier run whose report was lost.
		}
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_description(
			sprintf(
				/* translators: %s: Sendnord coupon name */
				__( 'Made by Sendnord for "%s". One use.', 'sendnord' ),
				isset( $batch['name'] ) ? sanitize_text_field( (string) $batch['name'] ) : ''
			)
		);
		$coupon->set_discount_type( $template->get_discount_type() );
		$coupon->set_amount( $template->get_amount() );
		$coupon->set_individual_use( $template->get_individual_use() );
		$coupon->set_product_ids( $template->get_product_ids() );
		$coupon->set_excluded_product_ids( $template->get_excluded_product_ids() );
		$coupon->set_product_categories( $template->get_product_categories() );
		$coupon->set_excluded_product_categories( $template->get_excluded_product_categories() );
		$coupon->set_exclude_sale_items( $template->get_exclude_sale_items() );
		$coupon->set_minimum_amount( $template->get_minimum_amount() );
		$coupon->set_maximum_amount( $template->get_maximum_amount() );
		$coupon->set_free_shipping( $template->get_free_shipping() );
		$coupon->set_limit_usage_to_x_items( $template->get_limit_usage_to_x_items() );
		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->set_date_expires( ! empty( $batch['expires_ts'] ) ? (int) $batch['expires_ts'] : null );
		$coupon->update_meta_data( self::META, (int) $batch['coupon_id'] );
		$coupon->save();
		return $coupon->get_id() > 0;
	}

	/** Daily: delete Sendnord copies that ended over 30 days ago unused (200 a day at most). */
	public static function clean_up() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 200,
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- daily, capped at 200, only Sendnord's own copies.
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'     => self::META,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => 'date_expires',
						'value'   => time() - self::KEEP_DAYS * DAY_IN_SECONDS,
						'compare' => '<',
						'type'    => 'NUMERIC',
					),
					array(
						'key'     => 'usage_count',
						'value'   => 0,
						'compare' => '=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_post( (int) $id, true );
		}
		return count( $ids );
	}
}
