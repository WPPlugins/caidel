<?php
/**
 * Renders a product as the compact record an agent reasons with.
 *
 * The WooCommerce Store API product object runs to roughly 1,500 tokens, most of it
 * image srcsets, rendered price markup, add-to-cart strings and HATEOAS links. None
 * of that helps a model decide what to recommend, and a ten-result response spends
 * around 15,000 tokens before the first product name is read.
 *
 * Built from WC_Product rather than from Store API output, so prices and stock are
 * read live and the shape does not depend on another endpoint's schema.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Compact product records for agent consumption.
 */
final class Caidel_Agent_Formatter {

	/**
	 * Maximum characters of fallback summary text.
	 */
	const SUMMARY_LIMIT = 240;

	/**
	 * Taxonomies that may carry a brand, in order of preference.
	 */
	const BRAND_TAXONOMIES = array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'berocket_brand' );

	/**
	 * Maximum gallery images described for one product.
	 */
	const GALLERY_LIMIT = 8;

	/**
	 * Maximum variations described for one product.
	 */
	const VARIATION_LIMIT = 50;

	/**
	 * Maximum reviews quoted for one product.
	 */
	const REVIEW_LIMIT = 5;

	/**
	 * Maximum characters of one quoted review.
	 */
	const REVIEW_TEXT_LIMIT = 300;

	/**
	 * Reduce a product to the fields an agent needs.
	 *
	 * Absent or default values are omitted rather than sent as null: across a result
	 * set that is a large share of the saving, and a model reads a missing key the
	 * same way it reads an empty one.
	 *
	 * @param WC_Product $product Product to describe.
	 * @return array
	 */
	public function format( $product ) {
		$record = array(
			'id'   => $product->get_id(),
			'name' => self::text( $product->get_name() ),
		);

		if ( $product->get_sku() ) {
			$record['sku'] = $product->get_sku();
		}

		$record['url'] = get_permalink( $product->get_id() );

		$summary = self::text( $product->get_short_description() );

		if ( '' === $summary ) {
			$summary = self::text( $product->get_description(), self::SUMMARY_LIMIT );
		}

		if ( '' !== $summary ) {
			$record['summary'] = $summary;
		}

		$this->add_prices( $record, $product );

		$record['in_stock'] = $product->is_in_stock();

		if ( $product->managing_stock() && null !== $product->get_stock_quantity() ) {
			$low = $product->get_low_stock_amount();
			$low = '' === $low ? (int) get_option( 'woocommerce_notify_low_stock_amount', 2 ) : (int) $low;

			if ( $product->get_stock_quantity() > 0 && $product->get_stock_quantity() <= $low ) {
				$record['low_stock'] = (int) $product->get_stock_quantity();
			}
		}

		// Type only when it changes how an agent must act.
		if ( 'simple' !== $product->get_type() ) {
			$record['type'] = $product->get_type();
		}

		$brands = $this->term_names( $product->get_id(), self::BRAND_TAXONOMIES );

		if ( $brands ) {
			$record['brand'] = $brands[0];
		}

		$categories = $this->term_names( $product->get_id(), array( 'product_cat' ) );

		if ( $categories ) {
			$record['categories'] = $categories;
		}

		$attributes = self::visible_attributes( $product );

		if ( $attributes ) {
			$record['attributes'] = $attributes;
		}

		if ( $product->get_review_count() ) {
			$record['rating']  = (float) $product->get_average_rating();
			$record['reviews'] = (int) $product->get_review_count();
		}

		$image_id = $product->get_image_id();

		if ( $image_id ) {
			$record['image'] = wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' );
		}

		return $record;
	}

	/**
	 * Everything about one product, for an agent that has chosen it.
	 *
	 * A search result is a shortlist entry and stays lean. Once an agent asks about a
	 * single product it is deciding whether to recommend it, and the cost of the extra
	 * fields is paid once rather than per result.
	 *
	 * @param WC_Product $product Product to describe.
	 * @return array
	 */
	public function format_detail( $product ) {
		$record = $this->format( $product );

		$short       = self::text( $product->get_short_description() );
		$description = self::text( $product->get_description() );

		if ( '' !== $description ) {
			$record['description'] = $description;
		}

		// format() falls back to a truncated description when there is no short one.
		// With the full text present that fallback is only a repeated prefix.
		if ( '' === $short ) {
			unset( $record['summary'] );
		}

		if ( $product->managing_stock() && null !== $product->get_stock_quantity() ) {
			$record['stock_quantity'] = (int) $product->get_stock_quantity();
		}

		if ( $product->is_on_backorder( 1 ) ) {
			$record['on_backorder'] = true;
		}

		$tags = $this->term_names( $product->get_id(), array( 'product_tag' ) );

		if ( $tags ) {
			$record['tags'] = $tags;
		}

		$gallery = array();

		foreach ( $product->get_gallery_image_ids() as $image_id ) {
			$url = wp_get_attachment_image_url( $image_id, 'large' );

			if ( $url ) {
				$gallery[] = $url;
			}
		}

		if ( $gallery ) {
			$record['gallery'] = array_slice( $gallery, 0, self::GALLERY_LIMIT );
		}

		$dimensions = $this->dimensions( $product );

		if ( $dimensions ) {
			$record['dimensions'] = $dimensions;
		}

		if ( '' !== (string) $product->get_weight() ) {
			$record['weight'] = $product->get_weight() . ' ' . get_option( 'woocommerce_weight_unit', 'kg' );
		}

		$variations = $this->variations( $product );

		if ( $variations ) {
			$record['variations'] = $variations;
		}

		$highlights = $this->review_highlights( $product );

		if ( $highlights ) {
			$record['review_highlights'] = $highlights;
		}

		$record['updated'] = $product->get_date_modified() ? $product->get_date_modified()->date( DATE_ATOM ) : '';

		if ( '' === $record['updated'] ) {
			unset( $record['updated'] );
		}

		return $record;
	}

	/**
	 * What buyers said, in their words.
	 *
	 * A star average tells an agent a product is liked. It does not tell it that a
	 * reviewer with reactive skin reported no sting, which is the sentence that
	 * settles a recommendation. Author names are left out: they identify a person
	 * and add nothing to the decision.
	 *
	 * @param WC_Product $product Product to read.
	 * @return array
	 */
	private function review_highlights( $product ) {
		if ( ! $product->get_review_count() ) {
			return array();
		}

		$comments = get_comments(
			array(
				'post_id'  => $product->get_id(),
				'status'   => 'approve',
				'type__in' => array( 'review', 'comment' ),
				'number'   => self::REVIEW_LIMIT,
				'orderby'  => 'comment_date_gmt',
				'order'    => 'DESC',
			)
		);

		$rows = array();

		foreach ( $comments as $comment ) {
			$rating = (int) get_comment_meta( $comment->comment_ID, 'rating', true );

			// An unrated comment is a question or a note, not a verdict on the
			// product, and reading it as one would mislead.
			if ( $rating < 1 ) {
				continue;
			}

			$text = self::text( $comment->comment_content, self::REVIEW_TEXT_LIMIT );

			if ( '' === $text ) {
				continue;
			}

			$rows[] = array(
				'rating' => $rating,
				'date'   => mysql2date( DATE_ATOM, $comment->comment_date_gmt, false ),
				'text'   => $text,
			);
		}

		return $rows;
	}

	/**
	 * Physical size, when the store records one.
	 *
	 * @param WC_Product $product Product to measure.
	 * @return array
	 */
	private function dimensions( $product ) {
		$values = array(
			'length' => (string) $product->get_length(),
			'width'  => (string) $product->get_width(),
			'height' => (string) $product->get_height(),
		);

		$values = array_filter(
			$values,
			static function ( $value ) {
				return '' !== $value;
			}
		);

		if ( ! $values ) {
			return array();
		}

		$values['unit'] = get_option( 'woocommerce_dimension_unit', 'cm' );

		return $values;
	}

	/**
	 * Purchasable variations, each with the price and stock that apply to it.
	 *
	 * Without these an agent recommending a variable product cannot answer the only
	 * question that matters next: is the size the shopper wants actually in stock.
	 *
	 * @param WC_Product $product Product to expand.
	 * @return array
	 */
	private function variations( $product ) {
		if ( ! $product->is_type( 'variable' ) ) {
			return array();
		}

		$decimals = wc_get_price_decimals();
		$rows     = array();

		foreach ( array_slice( $product->get_children(), 0, self::VARIATION_LIMIT ) as $child_id ) {
			$variation = wc_get_product( $child_id );

			if ( ! $variation instanceof WC_Product_Variation || ! $variation->variation_is_visible() ) {
				continue;
			}

			$row = array( 'id' => $variation->get_id() );

			if ( $variation->get_sku() ) {
				$row['sku'] = $variation->get_sku();
			}

			$attributes = $this->variation_attributes( $variation, $product );

			if ( $attributes ) {
				$row['attributes'] = $attributes;
			}

			$row['price']    = number_format( (float) wc_get_price_to_display( $variation ), $decimals, '.', '' );
			$row['in_stock'] = $variation->is_in_stock();

			if ( $variation->managing_stock() && null !== $variation->get_stock_quantity() ) {
				$row['stock_quantity'] = (int) $variation->get_stock_quantity();
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Variation attributes as labels and readable values rather than slugs.
	 *
	 * @param WC_Product_Variation $variation Variation to read.
	 * @param WC_Product           $owner     Parent product, which carries the labels
	 *                                        a merchant typed for custom attributes.
	 * @return array
	 */
	private function variation_attributes( $variation, $owner ) {
		$flat = array();

		foreach ( $variation->get_variation_attributes( false ) as $name => $value ) {
			if ( '' === $value ) {
				// An empty value means "any", which is not a fact worth sending.
				continue;
			}

			$label = wc_attribute_label( $name, $owner );

			if ( taxonomy_exists( $name ) ) {
				$term = get_term_by( 'slug', $value, $name );

				if ( $term instanceof WP_Term ) {
					$value = $term->name;
				}
			}

			$flat[ self::text( $label ) ] = self::text( $value );
		}

		return $flat;
	}

	/**
	 * JSON Schema for a product record.
	 *
	 * Written once and reused by the REST route schema, the OpenAPI description and
	 * the MCP tool output schemas, so all three describe the same object.
	 *
	 * @param bool $detail Whether to describe the full product record.
	 * @return array
	 */
	public static function schema( $detail = false ) {
		$properties = array(
			'id'            => array(
				'description' => 'WooCommerce product ID.',
				'type'        => 'integer',
			),
			'name'          => array(
				'description' => 'Product name.',
				'type'        => 'string',
			),
			'sku'           => array(
				'description' => 'Stock keeping unit, when the store uses one.',
				'type'        => 'string',
			),
			'url'           => array(
				'description' => 'Canonical product page. Send a shopper here to buy.',
				'type'        => 'string',
			),
			'summary'       => array(
				'description' => 'Short description, or the opening of the long one.',
				'type'        => 'string',
			),
			'price'         => array(
				'description' => 'Price as a decimal string, shown as a shopper sees it.',
				'type'        => 'string',
			),
			'price_from'    => array(
				'description' => 'Lowest variation price, for variable products.',
				'type'        => 'string',
			),
			'price_to'      => array(
				'description' => 'Highest variation price, for variable products.',
				'type'        => 'string',
			),
			'regular_price' => array(
				'description' => 'Price before the current sale.',
				'type'        => 'string',
			),
			'on_sale'       => array(
				'description' => 'Present and true while the product is discounted.',
				'type'        => 'boolean',
			),
			'currency'      => array(
				'description' => 'ISO 4217 currency code.',
				'type'        => 'string',
			),
			'in_stock'      => array(
				'description' => 'Whether the product can be bought right now.',
				'type'        => 'boolean',
			),
			'low_stock'     => array(
				'description' => 'Units left, present only when the store considers stock low.',
				'type'        => 'integer',
			),
			'type'          => array(
				'description' => 'Product type, present only when it is not a simple product.',
				'type'        => 'string',
			),
			'brand'         => array(
				'description' => 'Brand name, when the store records brands.',
				'type'        => 'string',
			),
			'categories'    => array(
				'description' => 'Category names.',
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
			),
			'attributes'    => array(
				'description' => 'Visible attributes as label to values.',
				'type'        => 'object',
			),
			'rating'        => array(
				'description' => 'Average review score out of five.',
				'type'        => 'number',
			),
			'reviews'       => array(
				'description' => 'Number of reviews behind the rating.',
				'type'        => 'integer',
			),
			'image'         => array(
				'description' => 'Main product image.',
				'type'        => 'string',
			),
		);

		if ( $detail ) {
			$properties = array_merge(
				$properties,
				array(
					'description'       => array(
						'description' => 'Full product description as plain text.',
						'type'        => 'string',
					),
					'stock_quantity'    => array(
						'description' => 'Units in stock, when the store tracks quantity.',
						'type'        => 'integer',
					),
					'on_backorder'      => array(
						'description' => 'Present and true when the product is only available on backorder.',
						'type'        => 'boolean',
					),
					'tags'              => array(
						'description' => 'Product tags.',
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
					),
					'gallery'           => array(
						'description' => 'Additional product images.',
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
					),
					'dimensions'        => array(
						'description' => 'Length, width, height and the unit they are in.',
						'type'        => 'object',
					),
					'weight'            => array(
						'description' => 'Weight with its unit.',
						'type'        => 'string',
					),
					'variations'        => array(
						'description' => 'Purchasable variations, each with its own price and stock.',
						'type'        => 'array',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'id'             => array( 'type' => 'integer' ),
								'sku'            => array( 'type' => 'string' ),
								'attributes'     => array( 'type' => 'object' ),
								'price'          => array( 'type' => 'string' ),
								'in_stock'       => array( 'type' => 'boolean' ),
								'stock_quantity' => array( 'type' => 'integer' ),
							),
						),
					),
					'review_highlights' => array(
						'description' => 'Recent rated reviews in the buyers\' own words, newest first.',
						'type'        => 'array',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'rating' => array( 'type' => 'integer' ),
								'date'   => array( 'type' => 'string' ),
								'text'   => array( 'type' => 'string' ),
							),
						),
					),
					'updated'           => array(
						'description' => 'When the product was last changed, ISO 8601.',
						'type'        => 'string',
					),
				)
			);
		}

		return array(
			'type'        => 'object',
			'description' => $detail ? 'A product in full.' : 'A product as it appears in a result list.',
			'properties'  => $properties,
		);
	}

	/**
	 * Add price fields as decimal strings in the store currency.
	 *
	 * Prices reflect the store's tax display setting, so they match what a shopper
	 * sees rather than a raw stored value.
	 *
	 * @param array      $record  Record being built, by reference.
	 * @param WC_Product $product Product to price.
	 */
	private function add_prices( array &$record, $product ) {
		$decimals = wc_get_price_decimals();

		if ( $product->is_type( 'variable' ) ) {
			$prices = $product->get_variation_prices( true );

			if ( ! empty( $prices['price'] ) ) {
				$values               = array_map( 'floatval', $prices['price'] );
				$record['price_from'] = number_format( min( $values ), $decimals, '.', '' );
				$record['price_to']   = number_format( max( $values ), $decimals, '.', '' );
			}
		} else {
			$record['price'] = number_format( (float) wc_get_price_to_display( $product ), $decimals, '.', '' );
		}

		if ( $product->is_on_sale() && '' !== $product->get_regular_price() ) {
			$record['on_sale']       = true;
			$record['regular_price'] = number_format(
				(float) wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) ),
				$decimals,
				'.',
				''
			);
		}

		$record['currency'] = get_woocommerce_currency();
	}

	/**
	 * Flatten visible attributes to label => values.
	 *
	 * Public and static because attribute filtering has to test a product against
	 * exactly the labels and values the record advertises. An agent that reads
	 * `Certification: ["Fragrance-Free"]` and then filters on it must get a hit.
	 *
	 * @param WC_Product $product Product to inspect.
	 * @return array
	 */
	public static function visible_attributes( $product ) {
		$flat = array();

		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute || ! $attribute->get_visible() ) {
				continue;
			}

			$name   = $attribute->get_name();
			$values = array();

			if ( $attribute->is_taxonomy() ) {
				$terms  = wp_get_post_terms( $product->get_id(), $name, array( 'fields' => 'names' ) );
				$values = is_wp_error( $terms ) ? array() : $terms;
			} else {
				$values = $attribute->get_options();
			}

			$values = array_values( array_filter( array_map( array( __CLASS__, 'text' ), $values ) ) );

			if ( $values ) {
				$flat[ self::text( wc_attribute_label( $name, $product ) ) ] = $values;
			}
		}

		return $flat;
	}

	/**
	 * Term names attached to a product across one or more taxonomies.
	 *
	 * @param int   $product_id Product ID.
	 * @param array $taxonomies Taxonomy names.
	 * @return array
	 */
	private function term_names( $product_id, array $taxonomies ) {
		$names = array();

		foreach ( $taxonomies as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			$terms = wp_get_post_terms( $product_id, $taxonomy, array( 'fields' => 'names' ) );

			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$names[] = self::text( $term );
				}
			}
		}

		return array_values( array_filter( $names ) );
	}

	/**
	 * Strip markup, decode entities and collapse whitespace.
	 *
	 * @param string $value Source text or markup.
	 * @param int    $limit Maximum characters, 0 for no limit.
	 * @return string
	 */
	public static function text( $value, $limit = 0 ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );

		if ( $limit > 0 && function_exists( 'mb_strlen' ) && mb_strlen( $text ) > $limit ) {
			$text = rtrim( mb_substr( $text, 0, $limit ) ) . '…';
		}

		return $text;
	}
}
