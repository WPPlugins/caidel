<?php
/**
 * What happened after the shopper found something.
 *
 * Add-to-cart and orders are captured on WooCommerce's own hooks rather than in
 * the browser, and that is not a preference. Themes render add-to-cart
 * differently, some do it over AJAX and some do not, and an order is completed on
 * a payment provider's page where no script of ours runs. Server side is the only
 * place all three are reliably visible.
 *
 * ## The attribution travels in the page, not in a cookie
 *
 * The link between a product and the answer that surfaced it arrives with the
 * add-to-cart request itself: the product page a shopper reached through one of
 * our links carries the answer's token in its add-to-cart form, and a results
 * page's buttons carry it as an attribute WooCommerce's own script posts. So
 * the join is exact — this basket, this answer — and needs nothing stored on
 * the shopper's device. A product added from a page we never answered is
 * recorded as unattributed, which is the honest word for it.
 *
 * From the basket onwards it rides in the WooCommerce session, which the cart
 * needs anyway and which is built to survive a shopper leaving for iDEAL or
 * PayPal and coming back. At checkout it is copied onto the order itself, so it
 * stays true after every session involved has expired.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records cart and order events, and the attribution that connects them.
 */
final class Caidel_Analytics_Commerce {

	/**
	 * Key holding the attribution map in the WooCommerce session.
	 */
	const SESSION_KEY = 'caidel_attribution';

	/**
	 * How long an attribution survives into an order, in seconds.
	 */
	const ORDER_WINDOW = 604800;

	/**
	 * Order meta holding what CAIDEL contributed to it.
	 */
	const ORDER_META = '_caidel_attribution';

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add_to_cart' ), 10, 6 );

		// Both checkouts. The block checkout does not fire the classic hook, and a
		// shop that switched to it would otherwise record carts and no orders —
		// which looks exactly like a shop whose shoppers never buy.
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_checkout' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_store_api_checkout' ), 10, 1 );
	}

	/**
	 * Record a cart addition, and remember what put the product in front of them.
	 *
	 * @param string $cart_item_key Cart item key.
	 * @param int    $product_id    Product added.
	 * @param int    $quantity      Quantity.
	 * @param int    $variation_id  Variation, when the product is variable.
	 * @param array  $variation     Variation attributes.
	 * @param array  $cart_item_data Extra cart item data.
	 */
	public static function on_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id = 0, $variation = array(), $cart_item_data = array() ) {
		unset( $cart_item_key, $variation_id, $variation, $cart_item_data );

		$product_id = absint( $product_id );

		if ( ! $product_id || ! Caidel_Analytics_Session::is_recording() ) {
			return;
		}

		$attribution = Caidel_Analytics_Attribution::claim_from_request();

		Caidel_Analytics_Recorder::record(
			'add_to_cart',
			$attribution ? $attribution['endpoint'] : 'unattributed',
			array(
				'query_id'   => $attribution ? $attribution['query_id'] : '',
				'product_id' => $product_id,
				'payload'    => array(
					'qty'        => max( 1, absint( $quantity ) ),
					'attributed' => (bool) $attribution,
				),
			)
		);

		if ( $attribution ) {
			self::remember( $product_id, $attribution );
		}
	}

	/**
	 * Classic checkout.
	 *
	 * @param int   $order_id    Order id.
	 * @param array $posted_data Submitted checkout data.
	 * @param mixed $order       Order object.
	 */
	public static function on_checkout( $order_id, $posted_data = array(), $order = null ) {
		unset( $posted_data );

		self::record_order( $order instanceof WC_Order ? $order : wc_get_order( $order_id ) );
	}

	/**
	 * Block checkout.
	 *
	 * @param mixed $order Order object.
	 */
	public static function on_store_api_checkout( $order ) {
		self::record_order( $order );
	}

	/**
	 * Record what an order owed to CAIDEL, if anything.
	 *
	 * Only what the basket remembered counts. There is no second look at the
	 * event log: without a session of our own there is nothing to look it up
	 * by, and a line the basket did not connect to an answer is a line we
	 * cannot honestly claim.
	 *
	 * @param mixed $order Order object.
	 */
	private static function record_order( $order ) {
		if ( ! $order instanceof WC_Order || ! Caidel_Analytics_Session::is_recording() ) {
			return;
		}

		$remembered = self::remembered();
		$attributed = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product_id = (int) $item->get_product_id();

			if ( empty( $remembered[ $product_id ] ) ) {
				continue;
			}

			$attribution               = $remembered[ $product_id ];
			$attributed[ $product_id ] = $attribution;

			Caidel_Analytics_Recorder::record(
				'order',
				$attribution['endpoint'],
				array(
					'query_id'   => $attribution['query_id'],
					'product_id' => $product_id,
					'payload'    => array(
						'order_id' => $order->get_id(),
						'qty'      => (int) $item->get_quantity(),
						'line'     => (float) $item->get_total(),
						'currency' => $order->get_currency(),
					),
				)
			);
		}

		if ( $attributed ) {
			// Written onto the order so the connection survives every session that
			// produced it, and so a merchant looking at one order can see what
			// CAIDEL had to do with it.
			$order->update_meta_data( self::ORDER_META, wp_json_encode( $attributed ) );
			$order->save();
		}
	}

	/**
	 * Keep an attribution where checkout will still find it.
	 *
	 * @param int   $product_id  Product.
	 * @param array $attribution `query_id` and `endpoint`.
	 */
	private static function remember( $product_id, array $attribution ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		$map                = self::remembered();
		$map[ $product_id ] = array(
			'query_id' => $attribution['query_id'],
			'endpoint' => $attribution['endpoint'],
			'at'       => time(),
		);

		WC()->session->set( self::SESSION_KEY, $map );
	}

	/**
	 * Attributions held in the WooCommerce session, still inside the window.
	 *
	 * @return array
	 */
	private static function remembered() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return array();
		}

		$map = WC()->session->get( self::SESSION_KEY );
		$map = is_array( $map ) ? $map : array();
		$now = time();

		foreach ( $map as $product_id => $entry ) {
			$at = isset( $entry['at'] ) ? (int) $entry['at'] : 0;

			if ( $at <= 0 || ( $now - $at ) > self::ORDER_WINDOW || empty( $entry['query_id'] ) || empty( $entry['endpoint'] ) ) {
				unset( $map[ $product_id ] );
			}
		}

		return $map;
	}
}
