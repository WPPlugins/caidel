<?php
/**
 * WooCommerce catalogue extraction for the knowledge export.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exports products, variations, taxonomies, attributes and reviews.
 */
final class Caidel_Knowledge_Products {

	/**
	 * How many products are loaded per batch.
	 */
	const BATCH_SIZE = 100;

	/**
	 * Meta keys that carry no underscore prefix but are still internals.
	 */
	const INTERNAL_META_KEYS = array( 'total_sales', 'product_url', 'button_text' );

	/**
	 * Column order for products.csv.
	 *
	 * @var array
	 */
	private static $columns = array(
		'id',
		'parent_id',
		'type',
		'sku',
		'gtin',
		'name',
		'permalink',
		'slug',
		'status',
		'catalog_visibility',
		'featured',
		'published_at',
		'modified_at',
		'short_description',
		'description',
		'categories',
		'category_slugs',
		'category_paths',
		'tags',
		'brands',
		'currency',
		'regular_price',
		'sale_price',
		'price',
		'price_including_tax',
		'price_excluding_tax',
		'on_sale',
		'sale_starts_at',
		'sale_ends_at',
		'tax_status',
		'tax_class',
		'purchasable',
		'in_stock',
		'stock_status',
		'availability_text',
		'manage_stock',
		'stock_quantity',
		'backorders',
		'low_stock_amount',
		'sold_individually',
		'weight',
		'weight_unit',
		'length',
		'width',
		'height',
		'dimension_unit',
		'shipping_class',
		'shipping_required',
		'virtual',
		'downloadable',
		'attributes',
		'variation_attributes',
		'default_attributes',
		'variation_count',
		'variation_ids',
		'average_rating',
		'rating_count',
		'review_count',
		'total_sales',
		'menu_order',
		'upsell_skus',
		'cross_sell_skus',
		'grouped_skus',
		'external_url',
		'external_button_text',
		'image_url',
		'image_alt',
		'gallery_urls',
		'gallery_alts',
		'other_taxonomies',
		'custom_fields',
	);

	/**
	 * Export the catalogue.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	public function export( Caidel_Knowledge_Writer $writer ) {
		$writer->open_csv( 'products/products.csv', self::$columns );

		$page     = 1;
		$currency = get_woocommerce_currency();

		do {
			$products = wc_get_products(
				array(
					'status'  => array( 'publish' ),
					'limit'   => self::BATCH_SIZE,
					'page'    => $page,
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'objects',
				)
			);

			foreach ( $products as $product ) {
				$this->write_product( $writer, $product, $currency );

				if ( $product->is_type( 'variable' ) ) {
					foreach ( $product->get_children() as $child_id ) {
						$variation = wc_get_product( $child_id );

						if ( $variation instanceof WC_Product_Variation ) {
							$this->write_product( $writer, $variation, $currency, $product );
						}
					}
				}
			}

			++$page;
			$found = count( $products );
		} while ( self::BATCH_SIZE === $found );

		$this->export_terms( $writer );
		$this->export_attributes( $writer );
		$this->export_reviews( $writer );
	}

	/**
	 * Write one product or variation to both the CSV and the JSONL dataset.
	 *
	 * @param Caidel_Knowledge_Writer $writer   Export writer.
	 * @param WC_Product              $product  Product or variation.
	 * @param string                  $currency Store currency code.
	 * @param WC_Product|null         $parent_product Parent product for variations.
	 */
	private function write_product( Caidel_Knowledge_Writer $writer, $product, $currency, $parent_product = null ) {
		$record = $this->build_record( $product, $currency, $parent_product );
		$row    = array();

		foreach ( self::$columns as $column ) {
			$row[] = $this->flatten( $column, isset( $record[ $column ] ) ? $record[ $column ] : '' );
		}

		$writer->write_csv_row( 'products/products.csv', $row );
		$writer->write_jsonl( 'products/products.jsonl', $record );
		$writer->write_jsonl( 'structured-data/products.jsonl', $this->build_structured_data( $product, $record ) );
	}

	/**
	 * Build the full record for a product or variation.
	 *
	 * @param WC_Product      $product  Product or variation.
	 * @param string          $currency Store currency code.
	 * @param WC_Product|null $parent_product Parent product for variations.
	 * @return array
	 */
	private function build_record( $product, $currency, $parent_product = null ) {
		$id            = $product->get_id();
		$is_variation  = $product instanceof WC_Product_Variation;
		$categories    = $this->terms_for( $id, 'product_cat', $parent_product );
		$tags          = $this->terms_for( $id, 'product_tag', $parent_product );
		$brands        = $this->brand_terms( $is_variation && $parent_product ? $parent_product->get_id() : $id );
		$image_id      = $product->get_image_id();
		$gallery_ids   = $product->get_gallery_image_ids();
		$sale_from     = $product->get_date_on_sale_from();
		$sale_to       = $product->get_date_on_sale_to();
		$created       = $product->get_date_created();
		$modified      = $product->get_date_modified();
		$availability  = $product->get_availability();
		$variation_ids = $product->is_type( 'variable' ) ? $product->get_children() : array();

		$record = array(
			'id'                   => $id,
			'parent_id'            => $product->get_parent_id(),
			'type'                 => $is_variation ? 'variation' : $product->get_type(),
			'sku'                  => $product->get_sku(),
			'gtin'                 => method_exists( $product, 'get_global_unique_id' ) ? $product->get_global_unique_id() : '',
			'name'                 => Caidel_Html_To_Markdown::decode( $is_variation ? $this->variation_name( $product ) : $product->get_name() ),
			'permalink'            => $product->get_permalink(),
			'slug'                 => $product->get_slug(),
			'status'               => $product->get_status(),
			'catalog_visibility'   => $is_variation && $parent_product ? $parent_product->get_catalog_visibility() : $product->get_catalog_visibility(),
			'featured'             => $product->is_featured(),
			'published_at'         => $created ? $created->date( DATE_ATOM ) : '',
			'modified_at'          => $modified ? $modified->date( DATE_ATOM ) : '',
			'short_description'    => Caidel_Html_To_Markdown::convert( $product->get_short_description() ),
			'description'          => Caidel_Html_To_Markdown::convert( $product->get_description() ),
			'categories'           => wp_list_pluck( $categories, 'name' ),
			'category_slugs'       => wp_list_pluck( $categories, 'slug' ),
			'category_paths'       => wp_list_pluck( $categories, 'path' ),
			'tags'                 => wp_list_pluck( $tags, 'name' ),
			'brands'               => wp_list_pluck( $brands, 'name' ),
			'currency'             => $currency,
			'regular_price'        => $product->get_regular_price(),
			'sale_price'           => $product->get_sale_price(),
			'price'                => $product->get_price(),
			'price_including_tax'  => $product->get_price() >= 0 ? wc_get_price_including_tax( $product ) : '',
			'price_excluding_tax'  => $product->get_price() >= 0 ? wc_get_price_excluding_tax( $product ) : '',
			'on_sale'              => $product->is_on_sale(),
			'sale_starts_at'       => $sale_from ? $sale_from->date( DATE_ATOM ) : '',
			'sale_ends_at'         => $sale_to ? $sale_to->date( DATE_ATOM ) : '',
			'tax_status'           => $product->get_tax_status(),
			'tax_class'            => $product->get_tax_class(),
			'purchasable'          => $product->is_purchasable(),
			'in_stock'             => $product->is_in_stock(),
			'stock_status'         => $product->get_stock_status(),
			'availability_text'    => isset( $availability['availability'] ) ? wp_strip_all_tags( $availability['availability'] ) : '',
			'manage_stock'         => $product->managing_stock(),
			'stock_quantity'       => $product->get_stock_quantity(),
			'backorders'           => $product->get_backorders(),
			'low_stock_amount'     => $product->get_low_stock_amount(),
			'sold_individually'    => $product->is_sold_individually(),
			'weight'               => $product->get_weight(),
			'weight_unit'          => get_option( 'woocommerce_weight_unit' ),
			'length'               => $product->get_length(),
			'width'                => $product->get_width(),
			'height'               => $product->get_height(),
			'dimension_unit'       => get_option( 'woocommerce_dimension_unit' ),
			'shipping_class'       => $product->get_shipping_class(),
			'shipping_required'    => $product->needs_shipping(),
			'virtual'              => $product->is_virtual(),
			'downloadable'         => $product->is_downloadable(),
			'attributes'           => $is_variation ? array() : $this->attributes_for( $product ),
			'variation_attributes' => $is_variation ? $this->variation_attributes_for( $product ) : array(),
			'default_attributes'   => $product->is_type( 'variable' ) ? $this->default_attributes_for( $product ) : array(),
			'variation_count'      => count( $variation_ids ),
			'variation_ids'        => $variation_ids,
			'average_rating'       => $product->get_average_rating(),
			'rating_count'         => $product->get_rating_count(),
			'review_count'         => $product->get_review_count(),
			'total_sales'          => (int) $product->get_total_sales(),
			'menu_order'           => $product->get_menu_order(),
			'upsell_skus'          => $this->skus_for( $product->get_upsell_ids() ),
			'cross_sell_skus'      => $this->skus_for( $product->get_cross_sell_ids() ),
			'grouped_skus'         => $product->is_type( 'grouped' ) ? $this->skus_for( $product->get_children() ) : array(),
			'external_url'         => $product->is_type( 'external' ) ? $product->get_product_url() : '',
			'external_button_text' => $product->is_type( 'external' ) ? $product->get_button_text() : '',
			'image_url'            => $image_id ? wp_get_attachment_image_url( $image_id, 'full' ) : '',
			'image_alt'            => $image_id ? $this->alt_text( $image_id ) : '',
			'gallery_urls'         => array_values(
				array_filter(
					array_map(
						static function ( $gid ) {
							return wp_get_attachment_image_url( $gid, 'full' );
						},
						$gallery_ids
					)
				)
			),
			'gallery_alts'         => array_map( array( $this, 'alt_text' ), $gallery_ids ),
			'other_taxonomies'     => $this->other_taxonomies_for( $is_variation && $parent_product ? $parent_product->get_id() : $id ),
			'custom_fields'        => $this->custom_fields_for( $id ),
		);

		return $record;
	}

	/**
	 * Name a variation so it stands on its own in a retrieval index.
	 *
	 * WooCommerce returns the parent name for a variation, which makes every
	 * row of a variable product look identical.
	 *
	 * @param WC_Product_Variation $variation Variation.
	 * @return string
	 */
	private function variation_name( $variation ) {
		$name    = $variation->get_name();
		$summary = function_exists( 'wc_get_formatted_variation' ) ? wc_get_formatted_variation( $variation, true, false ) : '';
		$summary = trim( wp_strip_all_tags( (string) $summary ) );

		if ( '' === $summary || false !== strpos( $name, $summary ) ) {
			return $name;
		}

		return $name . ' - ' . $summary;
	}

	/**
	 * Resolve the visible attributes of a product.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	private function attributes_for( $product ) {
		$attributes = array();

		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				continue;
			}

			$name   = $attribute->get_name();
			$values = array();

			if ( $attribute->is_taxonomy() ) {
				$terms = wp_get_post_terms( $product->get_id(), $name );

				if ( ! is_wp_error( $terms ) ) {
					foreach ( $terms as $term ) {
						$values[] = array(
							'name'        => Caidel_Html_To_Markdown::decode( $term->name ),
							'slug'        => $term->slug,
							'description' => $term->description,
						);
					}
				}
			} else {
				foreach ( $attribute->get_options() as $option ) {
					$values[] = array(
						'name'        => $option,
						'slug'        => sanitize_title( $option ),
						'description' => '',
					);
				}
			}

			$attributes[] = array(
				'label'               => Caidel_Html_To_Markdown::decode( wc_attribute_label( $name, $product ) ),
				'taxonomy'            => $attribute->is_taxonomy() ? $name : '',
				'global'              => $attribute->is_taxonomy(),
				'used_for_variations' => $attribute->get_variation(),
				'visible'             => $attribute->get_visible(),
				'values'              => $values,
			);
		}

		return $attributes;
	}

	/**
	 * Resolve the attribute combination a variation represents.
	 *
	 * @param WC_Product_Variation $variation Variation.
	 * @return array
	 */
	private function variation_attributes_for( $variation ) {
		$resolved = array();

		foreach ( $variation->get_attributes() as $taxonomy => $value ) {
			$label = wc_attribute_label( $taxonomy );
			$name  = $value;

			if ( taxonomy_exists( $taxonomy ) && '' !== $value ) {
				$term = get_term_by( 'slug', $value, $taxonomy );

				if ( $term instanceof WP_Term ) {
					$name = $term->name;
				}
			}

			$resolved[] = array(
				'label' => Caidel_Html_To_Markdown::decode( $label ),
				'slug'  => $value,
				'value' => '' === $value ? __( 'Any', 'caidel' ) : Caidel_Html_To_Markdown::decode( $name ),
			);
		}

		return $resolved;
	}

	/**
	 * Resolve the pre-selected variation attributes of a variable product.
	 *
	 * @param WC_Product_Variable $product Variable product.
	 * @return array
	 */
	private function default_attributes_for( $product ) {
		$resolved = array();

		foreach ( $product->get_default_attributes() as $taxonomy => $value ) {
			$name = $value;

			if ( taxonomy_exists( $taxonomy ) ) {
				$term = get_term_by( 'slug', $value, $taxonomy );

				if ( $term instanceof WP_Term ) {
					$name = $term->name;
				}
			}

			$resolved[] = array(
				'label' => Caidel_Html_To_Markdown::decode( wc_attribute_label( $taxonomy ) ),
				'slug'  => $value,
				'value' => Caidel_Html_To_Markdown::decode( $name ),
			);
		}

		return $resolved;
	}

	/**
	 * Terms of a taxonomy for a product, including the full ancestor path.
	 *
	 * @param int             $product_id Product ID.
	 * @param string          $taxonomy   Taxonomy name.
	 * @param WC_Product|null $parent_product Parent product for variations.
	 * @return array
	 */
	private function terms_for( $product_id, $taxonomy, $parent_product = null ) {
		if ( $parent_product instanceof WC_Product ) {
			$product_id = $parent_product->get_id();
		}

		$terms = wp_get_post_terms( $product_id, $taxonomy );

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		$resolved = array();

		foreach ( $terms as $term ) {
			$resolved[] = array(
				'id'   => $term->term_id,
				'name' => Caidel_Html_To_Markdown::decode( $term->name ),
				'slug' => $term->slug,
				'path' => self::term_path( $term ),
			);
		}

		return $resolved;
	}

	/**
	 * Brand terms for a product, across the common brand taxonomies.
	 *
	 * @param int $product_id Product ID.
	 * @return array
	 */
	private function brand_terms( $product_id ) {
		$resolved = array();

		foreach ( self::brand_taxonomies() as $taxonomy ) {
			$terms = wp_get_post_terms( $product_id, $taxonomy );

			if ( is_wp_error( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				$resolved[] = array(
					'taxonomy' => $taxonomy,
					'name'     => Caidel_Html_To_Markdown::decode( $term->name ),
					'slug'     => $term->slug,
				);
			}
		}

		return $resolved;
	}

	/**
	 * Brand taxonomies registered on this site.
	 *
	 * @return array
	 */
	public static function brand_taxonomies() {
		$candidates = array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'pa_brand', 'berocket_brand' );
		$found      = array();

		foreach ( $candidates as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				$found[] = $taxonomy;
			}
		}

		return $found;
	}

	/**
	 * Any additional product taxonomies that are not covered by dedicated columns.
	 *
	 * @param int $product_id Product ID.
	 * @return array
	 */
	private function other_taxonomies_for( $product_id ) {
		$skip     = array_merge( array( 'product_cat', 'product_tag', 'product_type', 'product_visibility', 'product_shipping_class' ), self::brand_taxonomies() );
		$resolved = array();

		foreach ( get_object_taxonomies( 'product', 'objects' ) as $taxonomy ) {
			if ( in_array( $taxonomy->name, $skip, true ) || 0 === strpos( $taxonomy->name, 'pa_' ) ) {
				continue;
			}

			if ( ! $taxonomy->public ) {
				continue;
			}

			$terms = wp_get_post_terms( $product_id, $taxonomy->name );

			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}

			$resolved[ $taxonomy->name ] = array_map( array( 'Caidel_Html_To_Markdown', 'decode' ), wp_list_pluck( $terms, 'name' ) );
		}

		return $resolved;
	}

	/**
	 * Public custom fields stored against a product.
	 *
	 * Keys prefixed with an underscore are WordPress/WooCommerce internals and
	 * are never public, so they are skipped.
	 *
	 * @param int $product_id Product ID.
	 * @return array
	 */
	private function custom_fields_for( $product_id ) {
		$fields = array();

		foreach ( (array) get_post_meta( $product_id ) as $key => $values ) {
			if ( '' === $key || '_' === substr( $key, 0, 1 ) ) {
				continue;
			}

			if ( in_array( $key, self::INTERNAL_META_KEYS, true ) ) {
				continue;
			}

			// Variation attribute meta is already exported as variation_attributes.
			if ( 0 === strpos( $key, 'attribute_' ) ) {
				continue;
			}

			$value = is_array( $values ) && isset( $values[0] ) ? $values[0] : '';

			if ( ! is_scalar( $value ) || '' === $value ) {
				continue;
			}

			$fields[ $key ] = (string) $value;
		}

		return $fields;
	}

	/**
	 * Human readable "Parent > Child" path for a term.
	 *
	 * Shared with the sync records and the agent rules, which need the same
	 * string the export writes so a path in a rule matches a path on a product.
	 *
	 * @param WP_Term $term Term.
	 * @return string
	 */
	public static function term_path( $term ) {
		$names  = array( Caidel_Html_To_Markdown::decode( $term->name ) );
		$parent = (int) $term->parent;
		$guard  = 0;

		while ( $parent > 0 && $guard < 10 ) {
			$ancestor = get_term( $parent, $term->taxonomy );

			if ( ! $ancestor instanceof WP_Term ) {
				break;
			}

			array_unshift( $names, Caidel_Html_To_Markdown::decode( $ancestor->name ) );
			$parent = (int) $ancestor->parent;
			++$guard;
		}

		return implode( ' > ', $names );
	}

	/**
	 * Resolve product IDs to SKUs, falling back to the ID.
	 *
	 * @param array $ids Product IDs.
	 * @return array
	 */
	private function skus_for( $ids ) {
		$skus = array();

		foreach ( (array) $ids as $id ) {
			$product = wc_get_product( $id );

			if ( ! $product ) {
				continue;
			}

			$sku    = $product->get_sku();
			$skus[] = '' === $sku ? (string) $id : $sku;
		}

		return $skus;
	}

	/**
	 * Alt text for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public function alt_text( $attachment_id ) {
		return (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
	}

	/**
	 * Export product categories, tags, brands and shipping classes.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	private function export_terms( Caidel_Knowledge_Writer $writer ) {
		$taxonomies = array_merge(
			array(
				'product_cat'            => 'products/categories.csv',
				'product_tag'            => 'products/tags.csv',
				'product_shipping_class' => 'products/shipping-classes.csv',
			),
			array_fill_keys( self::brand_taxonomies(), 'products/brands.csv' )
		);

		foreach ( $taxonomies as $taxonomy => $file ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			if ( ! $writer->has( $file ) ) {
				$writer->open_csv( $file, array( 'taxonomy', 'id', 'name', 'slug', 'path', 'parent_id', 'description', 'product_count', 'url', 'image_url', 'image_alt' ) );
			}

			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
				)
			);

			if ( is_wp_error( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				$image_id = (int) get_term_meta( $term->term_id, 'thumbnail_id', true );

				$writer->write_csv_row(
					$file,
					array(
						$taxonomy,
						$term->term_id,
						Caidel_Html_To_Markdown::decode( $term->name ),
						$term->slug,
						self::term_path( $term ),
						$term->parent,
						Caidel_Html_To_Markdown::convert( $term->description ),
						$term->count,
						get_term_link( $term ),
						$image_id ? wp_get_attachment_image_url( $image_id, 'full' ) : '',
						$image_id ? $this->alt_text( $image_id ) : '',
					)
				);
			}
		}
	}

	/**
	 * Export the full attribute space: every global attribute and all its terms.
	 *
	 * This tells an agent which facets and values exist before it searches.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	private function export_attributes( Caidel_Knowledge_Writer $writer ) {
		if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
			return;
		}

		$writer->open_csv(
			'products/attributes.csv',
			array( 'attribute_id', 'attribute_label', 'attribute_slug', 'taxonomy', 'type', 'order_by', 'has_archives', 'term_id', 'term_name', 'term_slug', 'term_description', 'product_count', 'term_url' )
		);

		foreach ( wc_get_attribute_taxonomies() as $attribute ) {
			$taxonomy = wc_attribute_taxonomy_name( $attribute->attribute_name );

			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
				)
			);

			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				$writer->write_csv_row(
					'products/attributes.csv',
					array(
						$attribute->attribute_id,
						Caidel_Html_To_Markdown::decode( $attribute->attribute_label ),
						$attribute->attribute_name,
						$taxonomy,
						$attribute->attribute_type,
						$attribute->attribute_orderby,
						(bool) $attribute->attribute_public,
						$term->term_id,
						Caidel_Html_To_Markdown::decode( $term->name ),
						$term->slug,
						Caidel_Html_To_Markdown::convert( $term->description ),
						$term->count,
						$attribute->attribute_public ? get_term_link( $term ) : '',
					)
				);
			}
		}
	}

	/**
	 * Export approved product reviews.
	 *
	 * @param Caidel_Knowledge_Writer $writer Export writer.
	 */
	private function export_reviews( Caidel_Knowledge_Writer $writer ) {
		$writer->open_csv(
			'products/reviews.csv',
			array( 'review_id', 'product_id', 'product_sku', 'product_name', 'product_url', 'author', 'rating', 'verified_owner', 'published_at', 'content' )
		);

		$comments = get_comments(
			array(
				'post_type' => 'product',
				'status'    => 'approve',
				'type__in'  => array( 'review', 'comment' ),
				'orderby'   => 'comment_date_gmt',
				'order'     => 'ASC',
			)
		);

		foreach ( $comments as $comment ) {
			$rating   = (int) get_comment_meta( $comment->comment_ID, 'rating', true );
			$verified = (string) get_comment_meta( $comment->comment_ID, 'verified', true );

			/*
			 * WooCommerce ratings run 1-5. A missing rating stores an empty
			 * string and a rating of 0 is not a rating at all: both shapes turn
			 * up on comments left on a product outside the review form, which
			 * is how spam usually arrives. Neither belongs in the corpus.
			 */
			if ( $rating < 1 || $rating > 5 ) {
				continue;
			}

			$product = wc_get_product( $comment->comment_post_ID );

			$writer->write_csv_row(
				'products/reviews.csv',
				array(
					$comment->comment_ID,
					$comment->comment_post_ID,
					$product ? $product->get_sku() : '',
					Caidel_Html_To_Markdown::decode( $product ? $product->get_name() : get_the_title( $comment->comment_post_ID ) ),
					get_permalink( $comment->comment_post_ID ),
					$comment->comment_author,
					$rating,
					'1' === $verified,
					mysql2date( DATE_ATOM, $comment->comment_date_gmt ),
					Caidel_Html_To_Markdown::to_text( $comment->comment_content ),
				)
			);
		}
	}

	/**
	 * Build schema.org Product data equivalent to what a crawler sees.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $record  Flattened record.
	 * @return array
	 */
	private function build_structured_data( $product, array $record ) {
		$availability = 'instock' === $record['stock_status'] ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock';

		if ( 'onbackorder' === $record['stock_status'] ) {
			$availability = 'https://schema.org/BackOrder';
		}

		$data = array(
			'@context'    => 'https://schema.org',
			'@type'       => 'Product',
			'@id'         => $record['permalink'] . '#product-' . $record['id'],
			'name'        => $record['name'],
			'url'         => $record['permalink'],
			'description' => Caidel_Html_To_Markdown::to_text( $product->get_short_description() ? $product->get_short_description() : $product->get_description() ),
			'sku'         => $record['sku'],
			'offers'      => array(
				array(
					'@type'         => 'Offer',
					'price'         => $record['price'],
					'priceCurrency' => $record['currency'],
					'availability'  => $availability,
					'url'           => $record['permalink'],
				),
			),
		);

		if ( '' !== $record['gtin'] ) {
			$data['gtin'] = $record['gtin'];
		}

		if ( '' !== $record['image_url'] ) {
			$data['image'] = $record['image_url'];
		}

		if ( ! empty( $record['brands'] ) ) {
			$data['brand'] = array(
				'@type' => 'Brand',
				'name'  => $record['brands'][0],
			);
		}

		if ( $record['rating_count'] > 0 ) {
			$data['aggregateRating'] = array(
				'@type'       => 'AggregateRating',
				'ratingValue' => $record['average_rating'],
				'ratingCount' => $record['rating_count'],
				'reviewCount' => $record['review_count'],
			);
		}

		return $data;
	}

	/**
	 * Flatten a record value into a CSV friendly string.
	 *
	 * @param string $column Column name.
	 * @param mixed  $value  Raw value.
	 * @return string
	 */
	private function flatten( $column, $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'yes' : 'no';
		}

		if ( ! is_array( $value ) ) {
			return (string) $value;
		}

		switch ( $column ) {
			case 'attributes':
				$parts = array();

				foreach ( $value as $attribute ) {
					$parts[] = $attribute['label'] . ': ' . implode( ' | ', wp_list_pluck( $attribute['values'], 'name' ) );
				}

				return implode( '; ', $parts );

			case 'variation_attributes':
			case 'default_attributes':
				$parts = array();

				foreach ( $value as $attribute ) {
					$parts[] = $attribute['label'] . ': ' . $attribute['value'];
				}

				return implode( '; ', $parts );

			case 'other_taxonomies':
			case 'custom_fields':
				return (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

			case 'brands':
				return implode( ' | ', $value );
		}

		$flat = array();

		foreach ( $value as $item ) {
			$flat[] = is_scalar( $item ) ? (string) $item : (string) wp_json_encode( $item );
		}

		return implode( ' | ', $flat );
	}
}
