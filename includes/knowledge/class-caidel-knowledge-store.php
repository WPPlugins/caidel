<?php
/**
 * Store policy extraction: shipping, payment, tax, coupons and store setup.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exports the commercial rules a shopper is subject to at checkout.
 */
final class Caidel_Knowledge_Store {

	/**
	 * Whether coupons that are not publicly advertised may be exported.
	 *
	 * @var bool
	 */
	private $include_private_coupons;

	/**
	 * Constructor.
	 *
	 * @param bool $include_private_coupons Export non-advertised coupons too.
	 */
	public function __construct( $include_private_coupons = false ) {
		$this->include_private_coupons = (bool) $include_private_coupons;
	}

	/**
	 * Export every store dataset.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	public function export( Caidel_Knowledge_Writer $writer ) {
		$store    = $this->store_info();
		$shipping = $this->shipping();
		$payment  = $this->payment();
		$tax      = $this->tax();

		$writer->add_json( 'store/store-info.json', $store );
		$writer->add_json( 'store/shipping.json', $shipping, count( $shipping['zones'] ) );
		$writer->add_json( 'store/payment.json', $payment, count( $payment['gateways'] ) );
		$writer->add_json( 'store/tax.json', $tax );
		$writer->add_string( 'store/store.md', $this->store_markdown( $store, $shipping, $payment, $tax ) );

		$this->export_coupons( $writer );
	}

	/**
	 * Store identity, currency, units and catalogue behaviour.
	 *
	 * @return array
	 */
	private function store_info() {
		$base = wc_get_base_location();

		return array(
			'name'               => Caidel_Html_To_Markdown::decode( get_bloginfo( 'name' ) ),
			'url'                => home_url( '/' ),
			'address'            => array(
				'line1'        => get_option( 'woocommerce_store_address' ),
				'line2'        => get_option( 'woocommerce_store_address_2' ),
				'city'         => get_option( 'woocommerce_store_city' ),
				'postcode'     => get_option( 'woocommerce_store_postcode' ),
				'country'      => isset( $base['country'] ) ? $base['country'] : '',
				'state'        => isset( $base['state'] ) ? $base['state'] : '',
				'country_name' => isset( $base['country'] ) ? $this->country_name( $base['country'] ) : '',
			),
			'currency'           => array(
				'code'               => get_woocommerce_currency(),
				'symbol'             => html_entity_decode( get_woocommerce_currency_symbol() ),
				'position'           => get_option( 'woocommerce_currency_pos' ),
				'thousand_separator' => wc_get_price_thousand_separator(),
				'decimal_separator'  => wc_get_price_decimal_separator(),
				'decimals'           => wc_get_price_decimals(),
			),
			'units'              => array(
				'weight'    => get_option( 'woocommerce_weight_unit' ),
				'dimension' => get_option( 'woocommerce_dimension_unit' ),
			),
			'selling_locations'  => $this->country_names( $this->allowed_countries() ),
			'shipping_locations' => $this->country_names( $this->shipping_countries() ),
			'store_notice'       => 'yes' === get_option( 'woocommerce_demo_store' ) ? Caidel_Html_To_Markdown::decode( (string) get_option( 'woocommerce_demo_store_notice' ) ) : '',
			'pages'              => $this->store_pages(),
			'catalogue'          => array(
				'reviews_enabled'         => 'yes' === get_option( 'woocommerce_enable_reviews' ),
				'verified_reviews_only'   => 'yes' === get_option( 'woocommerce_review_rating_verification_required' ),
				'ratings_enabled'         => 'yes' === get_option( 'woocommerce_enable_review_rating' ),
				'hide_out_of_stock_items' => 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ),
				'stock_display_format'    => get_option( 'woocommerce_stock_format' ),
				'low_stock_threshold'     => get_option( 'woocommerce_notify_low_stock_amount' ),
				'manage_stock'            => 'yes' === get_option( 'woocommerce_manage_stock' ),
				'products_per_page'       => get_option( 'woocommerce_catalog_columns' ),
			),
			'checkout'           => array(
				'coupons_enabled'     => 'yes' === get_option( 'woocommerce_enable_coupons' ),
				'guest_checkout'      => 'yes' === get_option( 'woocommerce_enable_guest_checkout' ),
				'signup_at_checkout'  => 'yes' === get_option( 'woocommerce_enable_signup_and_login_from_checkout' ),
				'order_notes_enabled' => 'yes' === get_option( 'woocommerce_enable_order_comments' ),
				'terms_page_url'      => $this->page_url( (int) wc_get_page_id( 'terms' ) ),
			),
			'tax_display'        => array(
				'prices_include_tax' => 'yes' === get_option( 'woocommerce_prices_include_tax' ),
				'taxes_enabled'      => wc_tax_enabled(),
				'display_in_shop'    => get_option( 'woocommerce_tax_display_shop' ),
				'display_in_cart'    => get_option( 'woocommerce_tax_display_cart' ),
				'price_suffix'       => get_option( 'woocommerce_price_display_suffix' ),
			),
		);
	}

	/**
	 * Shipping zones, their regions, methods and costs.
	 *
	 * @return array
	 */
	private function shipping() {
		$zones = array();

		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return array(
				'zones'            => $zones,
				'shipping_classes' => array(),
			);
		}

		$raw   = WC_Shipping_Zones::get_zones();
		$raw[] = array( 'zone_id' => 0 );

		foreach ( $raw as $entry ) {
			$zone = WC_Shipping_Zones::get_zone( (int) $entry['zone_id'] );

			if ( ! $zone ) {
				continue;
			}

			$methods = array();

			foreach ( $zone->get_shipping_methods( true ) as $method ) {
				$methods[] = array(
					'id'          => $method->id,
					'instance_id' => $method->get_instance_id(),
					'title'       => Caidel_Html_To_Markdown::decode( $method->get_title() ),
					'type'        => $method->id,
					'tax_status'  => isset( $method->tax_status ) ? $method->tax_status : '',
					'settings'    => $this->method_settings( $method ),
				);
			}

			if ( empty( $methods ) ) {
				continue;
			}

			$zones[] = array(
				'id'      => $zone->get_id(),
				'name'    => $zone->get_zone_name(),
				'regions' => $zone->get_formatted_location(),
				'methods' => $methods,
			);
		}

		return array(
			'zones'            => $zones,
			'shipping_classes' => $this->shipping_classes(),
		);
	}

	/**
	 * Public facing settings of a shipping method.
	 *
	 * @param WC_Shipping_Method $method Shipping method instance.
	 * @return array
	 */
	private function method_settings( $method ) {
		$settings = array();
		$raw      = isset( $method->instance_settings ) ? (array) $method->instance_settings : array();

		foreach ( $raw as $key => $value ) {
			if ( in_array( $key, array( 'title', 'enabled' ), true ) ) {
				continue;
			}

			if ( is_scalar( $value ) && '' === (string) $value ) {
				continue;
			}

			$settings[ $key ] = $value;
		}

		return $settings;
	}

	/**
	 * Shipping classes with their descriptions.
	 *
	 * @return array
	 */
	private function shipping_classes() {
		$classes = array();
		$terms   = get_terms(
			array(
				'taxonomy'   => 'product_shipping_class',
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $terms ) ) {
			return $classes;
		}

		foreach ( $terms as $term ) {
			$classes[] = array(
				'id'            => $term->term_id,
				'name'          => Caidel_Html_To_Markdown::decode( $term->name ),
				'slug'          => $term->slug,
				'description'   => Caidel_Html_To_Markdown::convert( $term->description ),
				'product_count' => $term->count,
			);
		}

		return $classes;
	}

	/**
	 * Enabled payment gateways as a shopper sees them.
	 *
	 * @return array
	 */
	private function payment() {
		$gateways = array();

		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return array( 'gateways' => $gateways );
		}

		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( 'yes' !== $gateway->enabled ) {
				continue;
			}

			$gateways[] = array(
				'id'               => $gateway->id,
				'title'            => Caidel_Html_To_Markdown::decode( $gateway->get_title() ),
				'description'      => Caidel_Html_To_Markdown::to_text( $gateway->get_description() ),
				'method_title'     => Caidel_Html_To_Markdown::decode( $gateway->get_method_title() ),
				'supports_refunds' => $gateway->supports( 'refunds' ),
				'order'            => isset( $gateway->settings['order'] ) ? $gateway->settings['order'] : '',
			);
		}

		return array( 'gateways' => $gateways );
	}

	/**
	 * Tax classes and their rate tables.
	 *
	 * @return array
	 */
	private function tax() {
		$classes = array();

		if ( ! class_exists( 'WC_Tax' ) || ! wc_tax_enabled() ) {
			return array(
				'enabled' => false,
				'classes' => $classes,
			);
		}

		$labels = array_combine( WC_Tax::get_tax_class_slugs(), WC_Tax::get_tax_classes() );

		foreach ( WC_Tax::get_tax_class_slugs() as $slug ) {
			$classes[] = $this->tax_class( $slug, isset( $labels[ $slug ] ) ? $labels[ $slug ] : $slug );
		}

		array_unshift( $classes, $this->tax_class( '', __( 'Standard rate', 'caidel' ) ) );

		return array(
			'enabled'            => true,
			'prices_include_tax' => 'yes' === get_option( 'woocommerce_prices_include_tax' ),
			'classes'            => $classes,
		);
	}

	/**
	 * Rate table for one tax class.
	 *
	 * @param string $slug  Tax class slug, empty for the standard class.
	 * @param string $label Human readable class name.
	 * @return array
	 */
	private function tax_class( $slug, $label ) {
		$rates = array();

		foreach ( WC_Tax::get_rates_for_tax_class( $slug ) as $rate ) {
			$rates[] = array(
				'id'                  => isset( $rate->tax_rate_id ) ? (int) $rate->tax_rate_id : 0,
				'country'             => isset( $rate->tax_rate_country ) ? $rate->tax_rate_country : '',
				'state'               => isset( $rate->tax_rate_state ) ? $rate->tax_rate_state : '',
				'postcode'            => isset( $rate->postcode ) ? $rate->postcode : array(),
				'city'                => isset( $rate->city ) ? $rate->city : array(),
				'name'                => isset( $rate->tax_rate_name ) ? $rate->tax_rate_name : '',
				'rate'                => isset( $rate->tax_rate ) ? (float) $rate->tax_rate : 0,
				'priority'            => isset( $rate->tax_rate_priority ) ? (int) $rate->tax_rate_priority : 0,
				'compound'            => isset( $rate->tax_rate_compound ) ? (bool) $rate->tax_rate_compound : false,
				'applies_to_shipping' => isset( $rate->tax_rate_shipping ) ? (bool) $rate->tax_rate_shipping : false,
			);
		}

		return array(
			'slug'  => '' === $slug ? 'standard' : $slug,
			'name'  => $label,
			'rates' => $rates,
		);
	}

	/**
	 * Export coupons, keeping non-advertised ones behind the opt-in flag.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	private function export_coupons( Caidel_Knowledge_Writer $writer ) {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return;
		}

		$coupon_posts = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		if ( empty( $coupon_posts ) ) {
			return;
		}

		$writer->open_csv(
			'store/coupons.csv',
			array( 'code', 'publicly_advertised', 'advertised_on', 'description', 'discount_type', 'amount', 'currency', 'free_shipping', 'minimum_amount', 'maximum_amount', 'individual_use', 'excludes_sale_items', 'product_skus', 'excluded_product_skus', 'category_slugs', 'excluded_category_slugs', 'usage_limit', 'usage_limit_per_user', 'expires_at' )
		);

		$skipped = 0;

		foreach ( $coupon_posts as $post ) {
			$coupon     = new WC_Coupon( $post->ID );
			$advertised = $this->coupon_is_advertised( $coupon->get_code() );
			$is_public  = false !== $advertised;

			if ( ! $is_public && ! $this->include_private_coupons ) {
				++$skipped;
				continue;
			}

			$expires = $coupon->get_date_expires();

			$writer->write_csv_row(
				'store/coupons.csv',
				array(
					$coupon->get_code(),
					$is_public,
					$is_public ? $advertised : '',
					Caidel_Html_To_Markdown::to_text( $coupon->get_description() ),
					$coupon->get_discount_type(),
					$coupon->get_amount(),
					get_woocommerce_currency(),
					$coupon->get_free_shipping(),
					$coupon->get_minimum_amount(),
					$coupon->get_maximum_amount(),
					$coupon->get_individual_use(),
					$coupon->get_exclude_sale_items(),
					$this->slugs_for_products( $coupon->get_product_ids() ),
					$this->slugs_for_products( $coupon->get_excluded_product_ids() ),
					$this->slugs_for_terms( $coupon->get_product_categories() ),
					$this->slugs_for_terms( $coupon->get_excluded_product_categories() ),
					$coupon->get_usage_limit(),
					$coupon->get_usage_limit_per_user(),
					$expires ? $expires->date( DATE_ATOM ) : '',
				)
			);
		}

		if ( $skipped > 0 ) {
			$writer->add_string(
				'store/coupons-withheld.txt',
				sprintf(
					/* translators: %d: number of coupons. */
					__( "%d coupon(s) were not exported because their codes do not appear anywhere in public site content.\nEnable \"Include non-advertised coupons\" in the CAIDEL settings to include them.\n", 'caidel' ),
					$skipped
				)
			);
		}
	}

	/**
	 * Find where a coupon code is publicly advertised, if anywhere.
	 *
	 * @param string $code Coupon code.
	 * @return string|false URL or label where the code appears, false otherwise.
	 */
	private function coupon_is_advertised( $code ) {
		global $wpdb;

		$code = trim( (string) $code );

		if ( '' === $code ) {
			return false;
		}

		$notice = 'yes' === get_option( 'woocommerce_demo_store' ) ? (string) get_option( 'woocommerce_demo_store_notice' ) : '';

		if ( '' !== $notice && false !== stripos( $notice, $code ) ) {
			return 'store notice';
		}

		$like = '%' . $wpdb->esc_like( $code ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_status = 'publish'
				AND post_type NOT IN ( 'shop_coupon', 'revision' )
				AND ( post_content LIKE %s OR post_title LIKE %s OR post_excerpt LIKE %s )
				LIMIT 1",
				$like,
				$like,
				$like
			)
		);

		return $post_id ? get_permalink( (int) $post_id ) : false;
	}

	/**
	 * Resolve product IDs to SKUs or slugs.
	 *
	 * @param array $ids Product IDs.
	 * @return string
	 */
	private function slugs_for_products( $ids ) {
		$values = array();

		foreach ( (array) $ids as $id ) {
			$product = wc_get_product( $id );

			if ( $product ) {
				$sku      = $product->get_sku();
				$values[] = '' === $sku ? $product->get_slug() : $sku;
			}
		}

		return implode( ' | ', $values );
	}

	/**
	 * Resolve category IDs to slugs.
	 *
	 * @param array $ids Term IDs.
	 * @return string
	 */
	private function slugs_for_terms( $ids ) {
		$values = array();

		foreach ( (array) $ids as $id ) {
			$term = get_term( (int) $id, 'product_cat' );

			if ( $term instanceof WP_Term ) {
				$values[] = $term->slug;
			}
		}

		return implode( ' | ', $values );
	}

	/**
	 * WooCommerce page URLs.
	 *
	 * @return array
	 */
	private function store_pages() {
		$pages = array();

		foreach ( array( 'shop', 'cart', 'checkout', 'myaccount', 'terms' ) as $key ) {
			$url = $this->page_url( (int) wc_get_page_id( $key ) );

			if ( '' !== $url ) {
				$pages[ $key ] = $url;
			}
		}

		return $pages;
	}

	/**
	 * Permalink for a page ID, empty when unset.
	 *
	 * @param int $page_id Page ID.
	 * @return string
	 */
	private function page_url( $page_id ) {
		return $page_id > 0 ? (string) get_permalink( $page_id ) : '';
	}

	/**
	 * Countries the store sells to.
	 *
	 * @return array
	 */
	private function allowed_countries() {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return array();
		}

		return array_keys( WC()->countries->get_allowed_countries() );
	}

	/**
	 * Countries the store ships to.
	 *
	 * @return array
	 */
	private function shipping_countries() {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return array();
		}

		return array_keys( WC()->countries->get_shipping_countries() );
	}

	/**
	 * Map country codes to their names.
	 *
	 * @param array $codes Country codes.
	 * @return array
	 */
	private function country_names( $codes ) {
		$names = array();

		foreach ( $codes as $code ) {
			$names[ $code ] = $this->country_name( $code );
		}

		return $names;
	}

	/**
	 * Name for a country code.
	 *
	 * @param string $code Country code.
	 * @return string
	 */
	private function country_name( $code ) {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return $code;
		}

		$countries = WC()->countries->get_countries();

		return isset( $countries[ $code ] ) ? $countries[ $code ] : $code;
	}

	/**
	 * Render the store rules as Markdown prose for retrieval.
	 *
	 * @param array $store    Store info.
	 * @param array $shipping Shipping data.
	 * @param array $payment  Payment data.
	 * @param array $tax      Tax data.
	 * @return string
	 */
	private function store_markdown( array $store, array $shipping, array $payment, array $tax ) {
		$lines = array();

		$lines[] = '# ' . $store['name'] . ' — store information';
		$lines[] = '';
		$lines[] = '## Location and currency';
		$lines[] = '';

		$address = array_filter( array( $store['address']['line1'], $store['address']['line2'], $store['address']['postcode'] . ' ' . $store['address']['city'], $store['address']['country_name'] ) );

		$lines[] = '- Address: ' . implode( ', ', array_map( 'trim', $address ) );
		$lines[] = '- Currency: ' . $store['currency']['code'] . ' (' . $store['currency']['symbol'] . ')';
		$lines[] = '- Weight unit: ' . $store['units']['weight'] . ', dimension unit: ' . $store['units']['dimension'];
		$lines[] = '- Sells to: ' . ( empty( $store['selling_locations'] ) ? 'not restricted' : implode( ', ', $store['selling_locations'] ) );
		$lines[] = '- Ships to: ' . ( empty( $store['shipping_locations'] ) ? 'not restricted' : implode( ', ', $store['shipping_locations'] ) );

		if ( '' !== $store['store_notice'] ) {
			$lines[] = '- Store notice: ' . $store['store_notice'];
		}

		$lines[] = '';
		$lines[] = '## Shipping';
		$lines[] = '';

		if ( empty( $shipping['zones'] ) ) {
			$lines[] = 'No shipping zones are configured.';
		}

		foreach ( $shipping['zones'] as $zone ) {
			$lines[] = '### ' . $zone['name'];
			$lines[] = '';
			$lines[] = '- Applies to: ' . ( '' !== $zone['regions'] ? $zone['regions'] : 'everywhere not covered by another zone' );

			foreach ( $zone['methods'] as $method ) {
				$detail = array();

				foreach ( $method['settings'] as $key => $value ) {
					if ( is_scalar( $value ) ) {
						$detail[] = $key . ' = ' . $value;
					}
				}

				$lines[] = '- ' . $method['title'] . ' (' . $method['type'] . ')' . ( empty( $detail ) ? '' : ': ' . implode( ', ', $detail ) );
			}

			$lines[] = '';
		}

		if ( ! empty( $shipping['shipping_classes'] ) ) {
			$lines[] = '### Shipping classes';
			$lines[] = '';

			foreach ( $shipping['shipping_classes'] as $class ) {
				$lines[] = '- ' . $class['name'] . ' (`' . $class['slug'] . '`)' . ( '' !== $class['description'] ? ': ' . $class['description'] : '' );
			}

			$lines[] = '';
		}

		$lines[] = '## Payment methods';
		$lines[] = '';

		if ( empty( $payment['gateways'] ) ) {
			$lines[] = 'No payment gateways are enabled.';
		}

		foreach ( $payment['gateways'] as $gateway ) {
			$lines[] = '- **' . $gateway['title'] . '**' . ( '' !== $gateway['description'] ? ' — ' . $gateway['description'] : '' );
		}

		$lines[] = '';
		$lines[] = '## Tax';
		$lines[] = '';

		if ( empty( $tax['enabled'] ) ) {
			$lines[] = 'Taxes are disabled for this store.';
		} else {
			$lines[] = '- Displayed prices ' . ( $tax['prices_include_tax'] ? 'include' : 'exclude' ) . ' tax.';

			foreach ( $tax['classes'] as $class ) {
				if ( empty( $class['rates'] ) ) {
					continue;
				}

				$lines[] = '';
				$lines[] = '### ' . $class['name'];
				$lines[] = '';

				foreach ( $class['rates'] as $rate ) {
					$where   = trim( $rate['country'] . ( '' !== $rate['state'] ? '/' . $rate['state'] : '' ) );
					$lines[] = '- ' . ( '' === $where ? 'All locations' : $where ) . ': ' . $rate['rate'] . '% ' . $rate['name'] . ( $rate['applies_to_shipping'] ? ' (also applied to shipping)' : '' );
				}
			}
		}

		$lines[] = '';
		$lines[] = '## Checkout';
		$lines[] = '';
		$lines[] = '- Guest checkout: ' . ( $store['checkout']['guest_checkout'] ? 'allowed' : 'not allowed' );
		$lines[] = '- Coupons: ' . ( $store['checkout']['coupons_enabled'] ? 'accepted' : 'not accepted' );
		$lines[] = '- Order notes: ' . ( $store['checkout']['order_notes_enabled'] ? 'available' : 'not available' );

		return implode( "\n", $lines ) . "\n";
	}
}
