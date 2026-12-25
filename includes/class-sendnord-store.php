<?php
/**
 * The WooCommerce store in Sendnord: registration and the product catalogue.
 *
 * Registration (PUT /store) tells Sendnord the store's name, currency and what
 * this site sends; it runs on connect, when settings are saved and daily.
 *
 * The catalogue feeds product blocks in Sendnord emails (best sellers, newest,
 * picked products, products related to an order or cart):
 *   - a full sync on connect and weekly, 100 products a step in the
 *     background; when it ends, Sendnord drops products the sync didn't see
 *   - between full syncs, a product that is saved, changes stock or leaves the
 *     shop is sent within a minute
 * Only published products that are visible in the shop are sent.
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_Store {
	const DAILY_HOOK   = 'sendnord_daily';
	const SYNC_HOOK    = 'sendnord_catalog_sync';
	const FLUSH_HOOK   = 'sendnord_catalog_flush';
	const DIRTY_OPTION = 'sendnord_catalog_dirty';
	const BATCH        = 100;
	const MAX_DIRTY    = 2000;
	const RESYNC_DAYS  = 7;
	const MAX_ATTEMPTS = 8;

	/** @var int[] products changed during this request, written once at shutdown */
	private static $changed = array();
	/** @var int[] products removed during this request */
	private static $removed = array();

	public static function init() {
		add_action( self::DAILY_HOOK, array( __CLASS__, 'daily' ) );
		add_action( self::SYNC_HOOK, array( __CLASS__, 'sync_batch' ) );
		add_action( self::FLUSH_HOOK, array( __CLASS__, 'flush' ) );
		if ( ! Sendnord_Settings::connected() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
		if ( ! self::catalog_on() ) {
			return;
		}
		add_action( 'woocommerce_new_product', array( __CLASS__, 'changed' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'changed' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'changed' ) );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'variation_changed' ) );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'variation_changed' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'status_changed' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'deleted' ) );
		add_action( 'shutdown', array( __CLASS__, 'remember_changes' ) );
	}

	/** Whether this connection may sync the store (OAuth grants without store:write may not). */
	public static function allowed() {
		return class_exists( 'WooCommerce' ) && Sendnord_Settings::connected() && Sendnord_OAuth::has_scope( 'store:write' )
			&& ! Sendnord_Settings::get( 'store_scope_missing' );
	}

	public static function catalog_on() {
		return self::allowed() && (bool) Sendnord_Settings::get( 'woo_catalog' );
	}

	public static function features() {
		$map = array(
			'orders'    => (bool) Sendnord_Settings::get( 'woo_orders' ),
			'checkouts' => (bool) Sendnord_Settings::get( 'woo_abandoned' ),
			'catalog'   => (bool) Sendnord_Settings::get( 'woo_catalog' ),
			'coupons'   => (bool) Sendnord_Settings::get( 'woo_coupons' ),
			'forms'     => Sendnord_Bridges::any_active(),
			'users'     => (bool) Sendnord_Settings::get( 'users_sync' ),
		);
		return array_keys( array_filter( $map ) );
	}

	/**
	 * PUT /store. Returns the store as Sendnord has it (with server_time), or null.
	 */
	public static function register() {
		if ( ! class_exists( 'WooCommerce' ) || ! Sendnord_Settings::connected() || ! Sendnord_OAuth::has_scope( 'store:write' ) ) {
			return null;
		}
		$body = array(
			'store'            => Sendnord_Woo::store_key(),
			'name'             => substr( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ), 0, 255 ),
			'url'              => home_url( '/' ),
			'currency'         => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : null,
			'plugin_version'   => SENDNORD_VERSION,
			'platform_version' => defined( 'WC_VERSION' ) ? WC_VERSION : null,
			'features'         => self::features(),
		);
		try {
			$res = Sendnord_Api::request( 'PUT', '/store', $body );
		} catch ( Sendnord_Api_Error $e ) {
			if ( 403 === $e->status ) {
				// The API key (or an old sign-in) may not sync products: say so once, stop trying.
				Sendnord_Settings::update( array( 'store_scope_missing' => true ) );
			}
			Sendnord_Settings::record_error( 'store', $e->getMessage() );
			return null;
		}
		$store = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();
		Sendnord_Settings::update(
			array(
				'store'               => array(
					'at'                => time(),
					'product_count'     => isset( $store['product_count'] ) ? (int) $store['product_count'] : 0,
					'catalog_synced_at' => isset( $store['catalog_synced_at'] ) ? (string) $store['catalog_synced_at'] : '',
				),
				'store_scope_missing' => false,
			)
		);
		return $store;
	}

	/** After connecting: register, then a first full sync. */
	public static function after_connect() {
		Sendnord_Settings::update( array( 'store_scope_missing' => false ) );
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		if ( self::catalog_on() ) {
			self::start_full_sync();
		} else {
			self::register();
		}
		Sendnord_Coupons::schedule();
	}

	public static function daily() {
		if ( ! Sendnord_Settings::connected() ) {
			return;
		}
		Sendnord_Bridges::prune();
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		$state = Sendnord_Settings::get( 'catalog_state' );
		$last  = is_array( $state ) && ! empty( $state['finished'] ) ? (int) $state['finished'] : 0;
		$busy  = is_array( $state ) && ! empty( $state['started'] ) && empty( $state['done'] ) && (int) $state['started'] > time() - DAY_IN_SECONDS;
		if ( self::catalog_on() && ! $busy && $last < time() - self::RESYNC_DAYS * DAY_IN_SECONDS ) {
			self::start_full_sync();
		} else {
			self::register();
		}
		Sendnord_Coupons::schedule();
		Sendnord_Coupons::clean_up();
	}

	// ── product payload ──────────────────────────────────────────────────────

	/** What Sendnord stores for a product, or null if it shouldn't be in the catalogue. */
	public static function product_payload( $product ) {
		if ( ! $product || ! is_object( $product ) || $product->get_parent_id() || 'publish' !== $product->get_status() ) {
			return null;
		}
		if ( 'hidden' === $product->get_catalog_visibility() || '' !== (string) $product->get_post_password() ) {
			return null;
		}
		$id      = $product->get_id();
		$price   = self::display_price( $product, $product->get_price() );
		$regular = null;
		if ( $product->is_on_sale() ) {
			$regular = $product->is_type( 'variable' )
				? self::display_price( $product, $product->get_variation_regular_price( 'min' ) )
				: self::display_price( $product, $product->get_regular_price() );
		}
		$terms   = get_the_terms( $id, 'product_cat' );
		$image   = $product->get_image_id() ? wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_single' ) : '';
		$text    = $product->get_short_description() ? $product->get_short_description() : $product->get_description();
		$created = $product->get_date_created();
		$updated = $product->get_date_modified();
		$stock   = $product->get_stock_quantity();
		return array(
			'id'            => (string) $id,
			'sku'           => (string) $product->get_sku(),
			'name'          => wp_strip_all_tags( (string) $product->get_name() ),
			'url'           => (string) get_permalink( $id ),
			'image_url'     => $image ? (string) $image : null,
			'price'         => $price,
			'regular_price' => $regular,
			'currency'      => get_woocommerce_currency(),
			'categories'    => is_array( $terms ) ? array_values( array_map( 'html_entity_decode', wp_list_pluck( $terms, 'name' ) ) ) : array(),
			'in_stock'      => (bool) $product->is_in_stock(),
			'stock_qty'     => null === $stock ? null : (int) $stock,
			'total_sales'   => (int) $product->get_total_sales(),
			'description'   => self::excerpt( $text ),
			'published_at'  => $created ? $created->getTimestamp() : null,
			'updated_at'    => $updated ? $updated->getTimestamp() : null,
		);
	}

	/** The price as the shop shows it (with or without tax, per the store's setting). */
	private static function display_price( $product, $amount ) {
		if ( '' === $amount || null === $amount ) {
			return null;
		}
		$shown = function_exists( 'wc_get_price_to_display' ) ? wc_get_price_to_display( $product, array( 'price' => (float) $amount ) ) : (float) $amount;
		return round( (float) $shown, 2 );
	}

	private static function excerpt( $html ) {
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( (string) $html ) ) ) );
		if ( '' === $text ) {
			return null;
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 500 ) : substr( $text, 0, 500 );
	}

	// ── changes between full syncs ───────────────────────────────────────────

	public static function changed( $product_id ) {
		self::$changed[ (int) $product_id ] = true;
	}

	public static function variation_changed( $variation_id ) {
		$parent = wp_get_post_parent_id( (int) $variation_id );
		if ( $parent ) {
			self::$changed[ (int) $parent ] = true;
		}
	}

	/** Published → draft / private / trash: leaves the catalogue. Back to published: returns. */
	public static function status_changed( $new_status, $old_status, $post ) {
		if ( ! $post || 'product' !== $post->post_type || $new_status === $old_status ) {
			return;
		}
		if ( 'publish' === $new_status ) {
			self::$changed[ (int) $post->ID ] = true;
		} elseif ( 'publish' === $old_status ) {
			self::$removed[ (int) $post->ID ] = true;
		}
	}

	public static function deleted( $post_id ) {
		if ( 'product' === get_post_type( $post_id ) ) {
			self::$removed[ (int) $post_id ] = true;
		}
	}

	/** One option write per request, and one delivery a minute later for all of them. */
	public static function remember_changes() {
		if ( ! self::$changed && ! self::$removed ) {
			return;
		}
		$dirty = get_option( self::DIRTY_OPTION, array() );
		$dirty = is_array( $dirty ) ? $dirty : array();
		foreach ( array_keys( self::$changed ) as $id ) {
			$dirty[ $id ] = 1;
		}
		foreach ( array_keys( self::$removed ) as $id ) {
			$dirty[ $id ] = 1; // Flush finds it gone or unpublished and deletes it.
		}
		self::$changed = array();
		self::$removed = array();
		if ( count( $dirty ) > self::MAX_DIRTY ) {
			// A bulk edit or import: a full sync is cheaper than one by one.
			delete_option( self::DIRTY_OPTION );
			self::start_full_sync();
			return;
		}
		update_option( self::DIRTY_OPTION, $dirty, false );
		self::schedule( self::FLUSH_HOOK, 60 );
	}

	/** Send up to BATCH changed products; deletes what is no longer in the shop. */
	public static function flush() {
		$dirty = get_option( self::DIRTY_OPTION, array() );
		if ( ! is_array( $dirty ) || ! $dirty || ! self::catalog_on() ) {
			return;
		}
		$ids      = array_slice( array_keys( $dirty ), 0, self::BATCH );
		$products = array();
		$gone     = array();
		foreach ( $ids as $id ) {
			$payload = self::product_payload( wc_get_product( $id ) );
			if ( $payload ) {
				$products[] = $payload;
			} else {
				$gone[] = (string) $id;
			}
		}
		try {
			if ( $products ) {
				self::upsert( $products );
			}
			if ( $gone ) {
				Sendnord_Api::request( 'POST', '/store/products/delete', array( 'store' => Sendnord_Woo::store_key(), 'ids' => $gone ) );
			}
		} catch ( Sendnord_Api_Error $e ) {
			if ( 404 === $e->status && self::register() ) {
				self::schedule( self::FLUSH_HOOK, 5, true ); // Sendnord didn't know the store yet.
				return;
			}
			if ( $e->retryable ) {
				self::schedule( self::FLUSH_HOOK, max( 300, $e->retry_after ), true );
				return;
			}
			Sendnord_Settings::record_error( 'products', $e->getMessage() );
		}
		$dirty = get_option( self::DIRTY_OPTION, array() );
		$dirty = is_array( $dirty ) ? $dirty : array();
		foreach ( $ids as $id ) {
			unset( $dirty[ $id ] );
		}
		if ( $dirty ) {
			update_option( self::DIRTY_OPTION, $dirty, false );
			self::schedule( self::FLUSH_HOOK, 5, true );
		} else {
			delete_option( self::DIRTY_OPTION );
		}
	}

	/** POST /store/products; products Sendnord rejects are noted once per batch. */
	private static function upsert( array $products ) {
		$res      = Sendnord_Api::request( 'POST', '/store/products', array( 'store' => Sendnord_Woo::store_key(), 'products' => $products ) );
		$rejected = isset( $res['data']['rejected'] ) && is_array( $res['data']['rejected'] ) ? $res['data']['rejected'] : array();
		if ( $rejected ) {
			$first = $rejected[0];
			$index = isset( $first['index'] ) ? (int) $first['index'] : 0;
			$name  = isset( $products[ $index ]['name'] ) ? $products[ $index ]['name'] : '';
			Sendnord_Settings::record_error(
				'products',
				sprintf(
					/* translators: 1: number of products, 2: product name, 3: reason */
					__( '%1$d products were not added to Sendnord, for example "%2$s": %3$s', 'sendnord' ),
					count( $rejected ),
					$name,
					isset( $first['message'] ) ? $first['message'] : ''
				)
			);
		}
		return isset( $res['data']['accepted'] ) ? (int) $res['data']['accepted'] : count( $products );
	}

	// ── full sync ────────────────────────────────────────────────────────────

	public static function start_full_sync() {
		if ( ! self::catalog_on() ) {
			return false;
		}
		$store = self::register();
		if ( ! $store || empty( $store['server_time'] ) ) {
			return false;
		}
		Sendnord_Settings::update(
			array(
				'catalog_state' => array(
					'started_at' => (string) $store['server_time'],
					'started'    => time(),
					'page'       => 1,
					'sent'       => 0,
					'attempt'    => 0,
					'done'       => false,
					'finished'   => 0,
				),
			)
		);
		self::schedule( self::SYNC_HOOK, 5 );
		return true;
	}

	/** One page of products, then the next; the last one ends the sync. */
	public static function sync_batch() {
		$state = Sendnord_Settings::get( 'catalog_state' );
		if ( ! is_array( $state ) || ! empty( $state['done'] ) || empty( $state['page'] ) || ! self::catalog_on() ) {
			return;
		}
		$page     = wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => self::BATCH,
				'page'    => (int) $state['page'],
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);
		$products = array();
		foreach ( $page as $product ) {
			$payload = self::product_payload( $product );
			if ( $payload ) {
				$products[] = $payload;
			}
		}
		$last = count( $page ) < self::BATCH;
		try {
			if ( $products ) {
				self::upsert( $products );
			}
			if ( $last ) {
				Sendnord_Api::request( 'POST', '/store/products/sync-complete', array( 'store' => Sendnord_Woo::store_key(), 'started_at' => $state['started_at'] ) );
			}
		} catch ( Sendnord_Api_Error $e ) {
			$state['attempt'] = (int) $state['attempt'] + 1;
			if ( $e->retryable && $state['attempt'] <= self::MAX_ATTEMPTS ) {
				Sendnord_Settings::update( array( 'catalog_state' => $state ) );
				self::schedule( self::SYNC_HOOK, max( 60 * $state['attempt'], $e->retry_after ), true );
				return;
			}
			Sendnord_Settings::record_error( 'products', $e->getMessage() );
			$state['done']  = true;
			$state['error'] = substr( sanitize_text_field( $e->getMessage() ), 0, 200 );
			Sendnord_Settings::update( array( 'catalog_state' => $state ) );
			return;
		}
		$state['sent']   += count( $products );
		$state['page']   += 1;
		$state['attempt'] = 0;
		if ( $last ) {
			$state['done']     = true;
			$state['finished'] = time();
			self::register(); // Refreshes the product count shown on the settings page.
		}
		Sendnord_Settings::update( array( 'catalog_state' => $state ) );
		if ( ! $last ) {
			self::schedule( self::SYNC_HOOK, 2, true );
		}
	}

	/**
	 * One pending run per hook: Action Scheduler with WooCommerce, else WP-Cron.
	 * A run scheduling its own next step skips the check (Action Scheduler
	 * counts the running action as scheduled).
	 */
	private static function schedule( $hook, $delay, $from_run = false ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			if ( $from_run || ! as_has_scheduled_action( $hook, array(), Sendnord_Queue::GROUP ) ) {
				as_schedule_single_action( time() + (int) $delay, $hook, array(), Sendnord_Queue::GROUP );
			}
			return;
		}
		if ( $from_run || ! wp_next_scheduled( $hook ) ) {
			wp_schedule_single_event( time() + (int) $delay, $hook );
		}
	}
}
