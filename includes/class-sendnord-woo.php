<?php
/**
 * WooCommerce → Sendnord: the standard ecommerce events, so automations
 * (welcome, abandoned checkout, post-purchase, win-back), segments ("placed an
 * order in the last 90 days", "bought from category X") and revenue
 * attribution work on store data.
 *
 *   Placed Order      when the order is first paid / processing / on-hold
 *   Ordered Product   one per line item, with the Placed Order
 *   Fulfilled Order   order completed
 *   Cancelled Order   order cancelled
 *   Refunded Order    each refund (full or partial)
 *   Started Checkout  the shopper's email is known at checkout, with a link
 *                     that restores their cart (abandoned-checkout flows)
 *   Added to Cart / Viewed Product   for identified shoppers only (optional)
 *
 * Every event has a unique_id, so retries and the history import never count
 * twice. Buying never subscribes anyone: a customer is created in Sendnord
 * without marketing consent unless they tick the checkout opt-in.
 *
 * @package Sendnord
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sendnord_Woo {
	const IMPORT_HOOK = 'sendnord_import_orders';
	const RESTORE_ARG = 'sendnord_cart';
	const PAID        = array( 'processing', 'completed', 'on-hold' );

	public static function init() {
		if ( ! Sendnord_Settings::connected() ) {
			return;
		}
		if ( Sendnord_Settings::get( 'woo_orders' ) ) {
			add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status' ), 20, 4 );
			add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refund' ), 20, 2 );
		}
		if ( Sendnord_Settings::get( 'woo_abandoned' ) ) {
			add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'on_classic_checkout_update' ) );
			// Block checkout: the email is sent with cart/update-customer as the shopper types it. The checkout
			// hook only fires when an existing order is paid (CheckoutOrder), i.e. after the purchase.
			add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( __CLASS__, 'on_block_checkout_update' ), 20, 2 );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'checkout_script' ) );
			add_action( 'wp_loaded', array( __CLASS__, 'maybe_restore_cart' ), 20 );
		}
		if ( Sendnord_Settings::get( 'woo_browse' ) ) {
			add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add_to_cart' ), 20, 6 );
			add_action( 'template_redirect', array( __CLASS__, 'on_view_product' ) );
		}
		add_action( self::IMPORT_HOOK, array( __CLASS__, 'import_batch' ) );
	}

	// ── building events ──────────────────────────────────────────────────────

	public static function item_payload( $item ) {
		$product = $item->get_product();
		$cats    = array();
		$image   = '';
		$url     = '';
		$sku     = '';
		if ( $product ) {
			$parent = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
			$terms  = get_the_terms( $parent, 'product_cat' );
			$cats   = is_array( $terms ) ? wp_list_pluck( $terms, 'name' ) : array();
			$image  = wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' );
			$url    = get_permalink( $parent );
			$sku    = $product->get_sku();
		}
		$qty = max( 1, (int) $item->get_quantity() );
		return array(
			'product_id'   => (int) $item->get_product_id(),
			'variation_id' => (int) $item->get_variation_id(),
			'sku'          => (string) $sku,
			'name'         => (string) $item->get_name(),
			'quantity'     => $qty,
			'item_price'   => round( (float) $item->get_total() / $qty, 2 ),
			'row_total'    => round( (float) $item->get_total(), 2 ),
			'categories'   => array_values( $cats ),
			'url'          => $url ? (string) $url : null,
			'image_url'    => $image ? (string) $image : null,
		);
	}

	public static function order_properties( $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = self::item_payload( $item );
		}
		$cats = array();
		foreach ( $items as $i ) {
			$cats = array_merge( $cats, $i['categories'] );
		}
		return array(
			'order_id'       => (int) $order->get_id(),
			'order_number'   => (string) $order->get_order_number(),
			'items'          => $items,
			'item_names'     => array_values( wp_list_pluck( $items, 'name' ) ),
			'item_count'     => array_sum( wp_list_pluck( $items, 'quantity' ) ),
			'categories'     => array_values( array_unique( $cats ) ),
			'discount_codes' => array_values( $order->get_coupon_codes() ),
			'discount_total' => round( (float) $order->get_discount_total(), 2 ),
			'shipping_total' => round( (float) $order->get_shipping_total(), 2 ),
			'tax_total'      => round( (float) $order->get_total_tax(), 2 ),
			'payment_method' => (string) $order->get_payment_method_title(),
			'billing_city'   => (string) $order->get_billing_city(),
			'billing_country'=> (string) $order->get_billing_country(),
			'source'         => 'woocommerce',
			'store_url'      => home_url( '/' ),
		);
	}

	private static function event( $order, $name, $unique, array $props, $value, $occurred = null ) {
		return array(
			'email'       => (string) $order->get_billing_email(),
			'name'        => $name,
			'unique_id'   => 'wc:' . self::store_key() . ':' . $unique,
			'value'       => round( (float) $value, 2 ),
			'currency'    => (string) $order->get_currency(),
			'occurred_at' => $occurred ? $occurred : time(),
			'properties'  => $props,
		);
	}

	/** Separates two stores on one Sendnord account (same order numbers). */
	public static function store_key() {
		return substr( md5( home_url() ), 0, 8 );
	}

	/** Placed Order + one Ordered Product per line. */
	public static function placed_events( $order, $occurred = null ) {
		$props    = self::order_properties( $order );
		$created  = $order->get_date_created();
		$occurred = $occurred ? $occurred : ( $created ? $created->getTimestamp() : time() );
		$events   = array( self::event( $order, 'Placed Order', $order->get_id() . ':placed', $props, $order->get_total(), $occurred ) );
		if ( Sendnord_Settings::get( 'woo_products' ) ) {
			foreach ( $order->get_items() as $item_id => $item ) {
				$p = self::item_payload( $item );
				$p['order_id'] = (int) $order->get_id();
				$events[] = self::event( $order, 'Ordered Product', $order->get_id() . ':item:' . $item_id, $p, $p['row_total'], $occurred );
			}
		}
		return $events;
	}

	public static function profile( $order ) {
		return array_filter(
			array(
				'name'    => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'phone'   => (string) $order->get_billing_phone(),
				'company' => (string) $order->get_billing_company(),
				'city'    => (string) $order->get_billing_city(),
				'country' => (string) $order->get_billing_country(),
			)
		);
	}

	/** Events first (they create the subscriber, without consent), then names. */
	private static function send( $order, array $events, $context ) {
		$email = $order->get_billing_email();
		if ( ! is_email( $email ) ) {
			return;
		}
		$job     = array( 'method' => 'POST', 'path' => '/events/bulk', 'body' => array( 'events' => $events, 'source' => 'woocommerce' ), 'context' => $context );
		$profile = self::profile( $order );
		if ( $profile ) {
			$job['then'] = array(
				'method'  => 'PUT',
				'path'    => '/subscribers/' . rawurlencode( $email ),
				'query'   => array( 'identified_by' => 'email' ),
				'body'    => $profile,
				'context' => $context,
			);
		}
		Sendnord_Queue::push( $job );
	}

	// ── order lifecycle ──────────────────────────────────────────────────────

	public static function on_status( $order_id, $from, $to, $order = null ) {
		$order = $order ? $order : wc_get_order( $order_id );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) || is_a( $order, 'WC_Order_Refund' ) ) {
			return;
		}
		$events = array();
		if ( in_array( $to, self::PAID, true ) && ! $order->get_meta( '_sendnord_placed' ) ) {
			$order->update_meta_data( '_sendnord_placed', time() );
			$order->save_meta_data();
			// Live: "now", so a late payment (bank transfer) still starts flows.
			$events = self::placed_events( $order, time() );
			Sendnord_Optins::subscribe_from_order( $order );
		}
		$props = array( 'order_id' => (int) $order->get_id(), 'order_number' => (string) $order->get_order_number(), 'source' => 'woocommerce' );
		if ( 'completed' === $to ) {
			$events[] = self::event( $order, 'Fulfilled Order', $order->get_id() . ':fulfilled', self::order_properties( $order ), $order->get_total() );
		} elseif ( 'cancelled' === $to ) {
			$events[] = self::event( $order, 'Cancelled Order', $order->get_id() . ':cancelled', $props + array( 'previous_status' => $from ), $order->get_total() );
		}
		if ( $events ) {
			self::send( $order, $events, 'order ' . $order->get_order_number() );
		}
	}

	public static function on_refund( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order || ! $refund ) {
			return;
		}
		$props = array(
			'order_id'      => (int) $order->get_id(),
			'order_number'  => (string) $order->get_order_number(),
			'reason'        => (string) $refund->get_reason(),
			'full_refund'   => 'refunded' === $order->get_status(),
			'source'        => 'woocommerce',
		);
		self::send( $order, array( self::event( $order, 'Refunded Order', $order->get_id() . ':refund:' . $refund_id, $props, abs( (float) $refund->get_amount() ) ) ), 'refund ' . $order->get_order_number() );
	}

	// ── abandoned checkout ───────────────────────────────────────────────────

	/** Classic checkout doesn't refresh on the email field: make it. */
	public static function checkout_script() {
		if ( function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() ) {
			wp_add_inline_script( 'wc-checkout', "jQuery(function($){ $(document.body).on('change','#billing_email',function(){ $(document.body).trigger('update_checkout'); }); });" );
		}
	}

	public static function on_classic_checkout_update( $posted ) {
		parse_str( (string) $posted, $data );
		$email = isset( $data['billing_email'] ) ? sanitize_email( $data['billing_email'] ) : '';
		self::started_checkout( $email );
	}

	public static function on_block_checkout_update( $customer, $request ) {
		$billing = $request instanceof WP_REST_Request ? $request->get_param( 'billing_address' ) : null;
		$email   = is_array( $billing ) && isset( $billing['email'] ) ? sanitize_email( $billing['email'] ) : '';
		self::started_checkout( $email );
	}

	public static function cart_snapshot() {
		$items = array();
		if ( ! WC()->cart ) {
			return $items;
		}
		foreach ( WC()->cart->get_cart() as $line ) {
			$items[] = array(
				'product_id'   => (int) $line['product_id'],
				'variation_id' => (int) $line['variation_id'],
				'variation'    => isset( $line['variation'] ) ? (array) $line['variation'] : array(),
				'quantity'     => (int) $line['quantity'],
			);
		}
		return $items;
	}

	/** One Started Checkout per cart content + email, with a restore link. */
	public static function started_checkout( $email ) {
		if ( ! is_email( $email ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}
		$snapshot = self::cart_snapshot();
		$hash     = md5( strtolower( $email ) . wp_json_encode( $snapshot ) );
		if ( WC()->session && WC()->session->get( 'sendnord_checkout' ) === $hash ) {
			return;
		}
		if ( WC()->session ) {
			WC()->session->set( 'sendnord_checkout', $hash );
			WC()->session->set( 'sendnord_email', $email );
		}
		$token = wp_generate_password( 24, false );
		set_transient( 'sendnord_cart_' . $token, $snapshot, 30 * DAY_IN_SECONDS );
		$items = array();
		$total = 0.0;
		foreach ( WC()->cart->get_cart() as $line ) {
			$product = $line['data'];
			$row     = (float) $line['line_total'];
			$total  += $row;
			$image   = $product ? wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) : false;
			$items[] = array(
				'product_id' => (int) $line['product_id'],
				'name'       => $product ? $product->get_name() : '',
				'quantity'   => (int) $line['quantity'],
				'row_total'  => round( $row, 2 ),
				'url'        => get_permalink( $line['product_id'] ),
				'image_url'  => $image ? (string) $image : null, // false when the product has no image.
			);
		}
		Sendnord_Queue::push(
			array(
				'method'  => 'POST',
				'path'    => '/events',
				'context' => 'checkout',
				'body'    => array(
					'source'     => 'woocommerce',
					'email'      => $email,
					'name'       => 'Started Checkout',
					'unique_id'  => 'wc:' . self::store_key() . ':checkout:' . $hash,
					'value'      => round( $total, 2 ),
					'currency'   => get_woocommerce_currency(),
					// When it happened, not when the queue delivers it.
					'occurred_at' => time(),
					'properties' => array(
						'items'        => $items,
						'item_names'   => array_values( wp_list_pluck( $items, 'name' ) ),
						'item_count'   => array_sum( wp_list_pluck( $items, 'quantity' ) ),
						'checkout_url' => add_query_arg( self::RESTORE_ARG, $token, wc_get_checkout_url() ),
						'source'       => 'woocommerce',
					),
				),
			)
		);
	}

	/**
	 * ?sendnord_cart=<token>: put the saved items back and open checkout. The
	 * link is opened from an email, possibly weeks later, so it can't carry a
	 * nonce: the random 24-character token is what allows it. It only changes the
	 * visitor's own cart.
	 */
	public static function maybe_restore_cart() {
		if ( empty( $_GET[ self::RESTORE_ARG ] ) || ! WC()->cart ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$token    = preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET[ self::RESTORE_ARG ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$snapshot = get_transient( 'sendnord_cart_' . $token );
		if ( is_array( $snapshot ) && $snapshot ) {
			WC()->cart->empty_cart();
			foreach ( $snapshot as $line ) {
				WC()->cart->add_to_cart( $line['product_id'], max( 1, $line['quantity'] ), $line['variation_id'], $line['variation'] );
			}
		}
		wp_safe_redirect( remove_query_arg( self::RESTORE_ARG ) );
		exit;
	}

	// ── browse events (identified shoppers only) ─────────────────────────────

	private static function known_email() {
		$user = wp_get_current_user();
		if ( $user && $user->exists() && is_email( $user->user_email ) ) {
			return $user->user_email;
		}
		$email = WC()->session ? WC()->session->get( 'sendnord_email' ) : '';
		return is_email( $email ) ? $email : '';
	}

	public static function on_add_to_cart( $key, $product_id, $quantity, $variation_id = 0, $variation = array(), $data = array() ) {
		$email   = self::known_email();
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $email || ! $product ) {
			return;
		}
		Sendnord_Queue::push(
			array(
				'method'  => 'POST',
				'path'    => '/events',
				'context' => 'cart',
				'body'    => array(
					'source'     => 'woocommerce',
					'email'      => $email,
					'name'       => 'Added to Cart',
					'unique_id'  => 'wc:' . self::store_key() . ':atc:' . md5( $email . $key . microtime() ),
					'value'      => round( (float) $product->get_price() * (int) $quantity, 2 ),
					'currency'   => get_woocommerce_currency(),
					'occurred_at' => time(),
					'properties' => array( 'product_id' => (int) $product_id, 'name' => $product->get_name(), 'quantity' => (int) $quantity, 'url' => get_permalink( $product_id ), 'source' => 'woocommerce' ),
				),
			)
		);
	}

	public static function on_view_product() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$email   = self::known_email();
		$product = wc_get_product( get_queried_object_id() );
		if ( ! $email || ! $product ) {
			return;
		}
		$hour = (int) floor( time() / HOUR_IN_SECONDS );
		Sendnord_Queue::push(
			array(
				'method'  => 'POST',
				'path'    => '/events',
				'context' => 'browse',
				'body'    => array(
					'source'     => 'woocommerce',
					'email'      => $email,
					'name'       => 'Viewed Product',
					// One per product per hour per person.
					'unique_id'  => 'wc:' . self::store_key() . ':view:' . md5( $email . $product->get_id() . $hour ),
					'value'      => round( (float) $product->get_price(), 2 ),
					'currency'   => get_woocommerce_currency(),
					'occurred_at' => time(),
					'properties' => array( 'product_id' => (int) $product->get_id(), 'name' => $product->get_name(), 'url' => get_permalink( $product->get_id() ), 'source' => 'woocommerce' ),
				),
			)
		);
	}

	// ── history import ───────────────────────────────────────────────────────

	public static function start_import( $months = 24 ) {
		Sendnord_Settings::update(
			array(
				'import_state' => array(
					'page'    => 1,
					'since'   => time() - (int) $months * 30 * DAY_IN_SECONDS,
					'orders'  => 0,
					'started' => time(),
					'done'    => false,
				),
			)
		);
		wp_schedule_single_event( time() + 5, self::IMPORT_HOOK );
	}

	/** 25 orders a run; unique_ids make reruns and overlaps harmless. */
	public static function import_batch() {
		$state = Sendnord_Settings::get( 'import_state' );
		if ( ! is_array( $state ) || ! empty( $state['done'] ) || empty( $state['page'] ) ) {
			return;
		}
		$orders = wc_get_orders(
			array(
				'limit'        => 25,
				'page'         => (int) $state['page'],
				'status'       => array( 'wc-processing', 'wc-completed' ),
				'type'         => 'shop_order',
				'orderby'      => 'ID',
				'order'        => 'ASC',
				'date_created' => '>=' . (int) $state['since'],
			)
		);
		$events = array();
		foreach ( $orders as $order ) {
			if ( is_email( $order->get_billing_email() ) ) {
				$events = array_merge( $events, self::placed_events( $order ) );
				if ( 'completed' === $order->get_status() ) {
					$completed = $order->get_date_completed();
					$events[]  = self::event( $order, 'Fulfilled Order', $order->get_id() . ':fulfilled', array( 'order_id' => (int) $order->get_id(), 'source' => 'woocommerce' ), $order->get_total(), $completed ? $completed->getTimestamp() : null );
				}
			}
		}
		try {
			foreach ( array_chunk( $events, 500 ) as $chunk ) {
				Sendnord_Api::request( 'POST', '/events/bulk', array( 'events' => $chunk, 'source' => 'woocommerce' ) );
			}
		} catch ( Sendnord_Api_Error $e ) {
			if ( $e->retryable ) {
				wp_schedule_single_event( time() + max( 60, $e->retry_after ), self::IMPORT_HOOK );
				return;
			}
			Sendnord_Settings::record_error( 'import', $e->getMessage() );
			$state['done']  = true;
			$state['error'] = $e->getMessage();
			Sendnord_Settings::update( array( 'import_state' => $state ) );
			return;
		}
		$state['orders'] += count( $orders );
		$state['page']   += 1;
		$state['done']    = count( $orders ) < 25;
		Sendnord_Settings::update( array( 'import_state' => $state ) );
		if ( ! $state['done'] ) {
			wp_schedule_single_event( time() + 2, self::IMPORT_HOOK );
		}
	}
}
