<?php
/**
 * WordPress objects as the records the retrieval service reads.
 *
 * Deliberately narrow. The knowledge export describes a shop completely — 71
 * fields per product, arbitrary post meta included — because its job is to be a
 * portable snapshot a human can read. This has the opposite job: it runs on every
 * product save, so it carries what the service actually opens and nothing else.
 *
 * Two of the fields left out are worth naming. `custom_fields` is arbitrary post
 * meta, holding whatever every other plugin on the site decided to store there,
 * including things a merchant would not knowingly send anywhere. And the export's
 * manifest carries a versioned list of active plugins — a vulnerability inventory
 * of the shop — which nothing on the receiving side has ever read.
 *
 * The cost of the split is one mapping to keep in step: when the service starts
 * reading a new field, this has to send it. That failure is cheap and visible —
 * the field is simply absent — and it buys not shipping the rest.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds sync records from WordPress objects.
 */
final class Caidel_Sync_Records {

	/**
	 * Identity of the shop itself.
	 *
	 * @return array
	 */
	public static function site() {
		return array(
			'name'     => get_bloginfo( 'name' ),
			'home_url' => home_url( '/' ),
			'locale'   => get_locale(),
			'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
		);
	}

	/**
	 * A product, with its variation ids.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public static function product( $product ) {
		// The knowledge exporter is loaded on demand, so its class is usually absent
		// here. The brand taxonomy list is worth borrowing rather than copying: a
		// shop using a third-party brands plugin is exactly the case a duplicated
		// list would get wrong six months from now.
		self::load_knowledge();

		$currency   = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		$categories = get_the_terms( $product->get_id(), 'product_cat' );
		$categories = is_array( $categories ) ? $categories : array();

		$record = array(
			'id'                 => $product->get_id(),
			'type'               => $product->get_type(),
			'status'             => $product->get_status(),
			'name'               => $product->get_name(),
			'sku'                => $product->get_sku(),
			'gtin'               => method_exists( $product, 'get_global_unique_id' ) ? $product->get_global_unique_id() : '',
			'permalink'          => get_permalink( $product->get_id() ),
			'catalog_visibility' => $product->get_catalog_visibility(),
			'brands'             => self::term_names( $product->get_id(), Caidel_Knowledge_Products::brand_taxonomies() ),
			'categories'         => self::term_names( $product->get_id(), array( 'product_cat' ) ),
			// Real paths now, where both used to be the bare names. Paths feed
			// the identity chunk and the rerank text, so a re-sent product ranks
			// a little differently; measured, not assumed.
			'category_paths'     => array_values( array_unique( array_map( array( 'Caidel_Knowledge_Products', 'term_path' ), $categories ) ) ),
			// Every category the product is under, ancestors included. A rule
			// scoped to "Skincare" reaches a product in "Skincare > Serums" by set
			// intersection on these; ids survive a rename, paths do not.
			'category_ids'       => self::category_closure( $categories ),
			'tags'               => self::term_names( $product->get_id(), array( 'product_tag' ) ),
			'short_description'  => self::text( $product->get_short_description() ),
			'description'        => self::text( $product->get_description() ),
			'attributes'         => self::attributes( $product ),
			'currency'           => $currency,
			'price'              => $product->get_price(),
			'regular_price'      => $product->get_regular_price(),
			'sale_price'         => $product->get_sale_price(),
			'on_sale'            => $product->is_on_sale(),
			'in_stock'           => $product->is_in_stock(),
			'availability_text'  => self::availability( $product ),
			'stock_quantity'     => $product->get_stock_quantity(),
			'image_url'          => wp_get_attachment_url( $product->get_image_id() ),
			'image_alt'          => (string) get_post_meta( $product->get_image_id(), '_wp_attachment_image_alt', true ),
			'average_rating'     => $product->get_average_rating(),
			'rating_count'       => $product->get_rating_count(),
			'variation_ids'      => $product->is_type( 'variable' ) ? array_map( 'absint', $product->get_children() ) : array(),
			'grouped_skus'       => array(),
		);

		if ( $product->is_type( 'grouped' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );

				if ( $child && $child->get_sku() ) {
					$record['grouped_skus'][] = $child->get_sku();
				}
			}
		}

		return $record;
	}

	/**
	 * One variation of a variable product.
	 *
	 * @param WC_Product_Variation $variation Variation.
	 * @return array
	 */
	public static function variation( $variation ) {
		$attributes = array();

		foreach ( $variation->get_variation_attributes() as $name => $value ) {
			if ( '' === $value ) {
				continue;
			}

			$taxonomy     = str_replace( 'attribute_', '', $name );
			$attributes[] = array(
				'label' => wc_attribute_label( $taxonomy ),
				'value' => self::attribute_value( $taxonomy, $value ),
			);
		}

		return array(
			'id'                   => $variation->get_id(),
			'parent_id'            => $variation->get_parent_id(),
			'type'                 => 'variation',
			'status'               => $variation->get_status(),
			'name'                 => $variation->get_name(),
			'sku'                  => $variation->get_sku(),
			'permalink'            => $variation->get_permalink(),
			'currency'             => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'price'                => $variation->get_price(),
			'in_stock'             => $variation->is_in_stock(),
			'availability_text'    => self::availability( $variation ),
			'variation_attributes' => $attributes,
		);
	}

	/**
	 * A page or post, as markdown.
	 *
	 * @param WP_Post $post Post.
	 * @return array
	 */
	public static function document( $post ) {
		require_once dirname( __DIR__ ) . '/knowledge/class-caidel-html-to-markdown.php';

		$functional = self::is_functional( $post );

		return array(
			'post_type'       => $post->post_type,
			'slug'            => $post->post_name ? $post->post_name : (string) $post->ID,
			'title'           => get_the_title( $post ),
			'url'             => get_permalink( $post ),
			'policy_type'     => self::policy_type( $post ),
			'functional_page' => $functional,
			'body'            => Caidel_Html_To_Markdown::convert( self::rendered( $post, $functional ), home_url( '/' ) ),
		);
	}

	/**
	 * A document's content as a reader would see it, without letting a block
	 * take the sync run down with it.
	 *
	 * `the_content` renders blocks and shortcodes, which is what makes a
	 * page's prose complete. It also runs every block's render callback, and
	 * WooCommerce's Cart block hydrates the storefront when it renders — which
	 * in a cron request, where the storefront's functions were never loaded,
	 * is a fatal error. That fatal killed the whole drain after the session
	 * had been opened: no records, no commit, no events, no status written,
	 * and the screen kept showing whatever error the previous run had left.
	 *
	 * So: the cart, checkout and account pages are never rendered (their
	 * prose is the block itself; the record already says they are functional),
	 * and any other render that throws falls back to the stored text with the
	 * block markup stripped. One bad page costs its own formatting, not the
	 * catalogue's sync.
	 *
	 * @param WP_Post $post       Post.
	 * @param bool    $functional Whether it is one of WooCommerce's functional pages.
	 * @return string HTML.
	 */
	private static function rendered( $post, $functional ) {
		$raw = (string) $post->post_content;

		if ( $functional ) {
			return wpautop( function_exists( 'excerpt_remove_blocks' ) ? excerpt_remove_blocks( $raw ) : strip_shortcodes( $raw ) );
		}

		try {
			return (string) apply_filters( 'the_content', $raw );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A page that cannot render is worth one line in the log.
			error_log( sprintf( 'CAIDEL: could not render %s #%d for sync, sending its stored text instead: %s', $post->post_type, $post->ID, $error->getMessage() ) );

			return wpautop( function_exists( 'excerpt_remove_blocks' ) ? excerpt_remove_blocks( $raw ) : strip_shortcodes( $raw ) );
		}
	}

	/**
	 * A taxonomy term that carries editorial prose.
	 *
	 * @param WP_Term $term Term.
	 * @param string  $kind `category` or `brand`.
	 * @return array
	 */
	public static function term( $term, $kind ) {
		self::load_knowledge();

		return array(
			'kind'          => $kind,
			'taxonomy'      => $term->taxonomy,
			'name'          => $term->name,
			'slug'          => $term->slug,
			'path'          => Caidel_Knowledge_Products::term_path( $term ),
			'parent_id'     => (int) $term->parent,
			'description'   => self::text( $term->description ),
			'product_count' => (int) $term->count,
			'url'           => (string) get_term_link( $term ),
		);
	}

	/**
	 * A merchant's instruction to the assistant.
	 *
	 * @param WP_Post $post Rule post.
	 * @return array|null
	 */
	public static function instruction( $post ) {
		return Caidel_Agent_Rules::record( $post );
	}

	/**
	 * A merchant's private policy.
	 *
	 * @param WP_Post $post Rule post.
	 * @return array|null
	 */
	public static function policy( $post ) {
		return Caidel_Agent_Rules::record( $post );
	}

	/**
	 * A merchant's ranking preference: a control, a strength, no prose.
	 *
	 * @param WP_Post $post Rule post.
	 * @return array|null
	 */
	public static function preference( $post ) {
		return Caidel_Agent_Rules::record( $post );
	}

	/**
	 * Term ids of these categories and every ancestor, without duplicates.
	 *
	 * @param WP_Term[] $terms Categories a product is in.
	 * @return int[]
	 */
	private static function category_closure( array $terms ) {
		$ids = array();

		foreach ( $terms as $term ) {
			if ( ! $term instanceof WP_Term ) {
				continue;
			}

			$ids[ (int) $term->term_id ] = true;

			foreach ( get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) as $ancestor ) {
				$ids[ (int) $ancestor ] = true;
			}
		}

		$ids = array_keys( $ids );
		sort( $ids );

		return $ids;
	}

	/**
	 * Load the knowledge helpers this builder borrows.
	 */
	private static function load_knowledge() {
		if ( ! class_exists( 'Caidel_Knowledge_Products' ) ) {
			require_once dirname( __DIR__ ) . '/knowledge/class-caidel-html-to-markdown.php';
			require_once dirname( __DIR__ ) . '/knowledge/class-caidel-knowledge-products.php';
		}

		if ( ! class_exists( 'Caidel_Knowledge_Content' ) ) {
			require_once dirname( __DIR__ ) . '/knowledge/class-caidel-knowledge-content.php';
		}
	}

	/**
	 * An approved product review.
	 *
	 * @param WP_Comment $comment Comment.
	 * @return array
	 */
	public static function review( $comment ) {
		$product = wc_get_product( $comment->comment_post_ID );

		return array(
			'product_id'   => (int) $comment->comment_post_ID,
			'product_name' => $product ? $product->get_name() : '',
			'product_url'  => $product ? get_permalink( $product->get_id() ) : '',
			'author'       => $comment->comment_author,
			'rating'       => (int) get_comment_meta( $comment->comment_ID, 'rating', true ),
			'verified'     => (bool) get_comment_meta( $comment->comment_ID, 'verified', true ),
			'content'      => self::text( $comment->comment_content ),
		);
	}

	/**
	 * Term names for a product across taxonomies.
	 *
	 * @param int   $product_id Product.
	 * @param array $taxonomies Taxonomy names.
	 * @return array
	 */
	private static function term_names( $product_id, array $taxonomies ) {
		$names = array();

		foreach ( $taxonomies as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			$terms = get_the_terms( $product_id, $taxonomy );

			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$names[] = $term->name;
				}
			}
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * Attributes as the service expects them: a label and its values.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	private static function attributes( $product ) {
		$out = array();

		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				continue;
			}

			$values = array();

			if ( $attribute->is_taxonomy() ) {
				foreach ( wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) ) as $name ) {
					$values[] = array( 'name' => $name );
				}
			} else {
				foreach ( $attribute->get_options() as $option ) {
					$values[] = array( 'name' => $option );
				}
			}

			if ( $values ) {
				$out[] = array(
					'label'  => wc_attribute_label( $attribute->get_name() ),
					'values' => $values,
				);
			}
		}

		return $out;
	}

	/**
	 * A readable attribute value, resolving taxonomy slugs to names.
	 *
	 * @param string $taxonomy Attribute taxonomy.
	 * @param string $value    Stored value.
	 * @return string
	 */
	private static function attribute_value( $taxonomy, $value ) {
		if ( taxonomy_exists( $taxonomy ) ) {
			$term = get_term_by( 'slug', $value, $taxonomy );

			if ( $term instanceof WP_Term ) {
				return $term->name;
			}
		}

		return (string) $value;
	}

	/**
	 * Stock availability as a shopper would read it.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return string
	 */
	private static function availability( $product ) {
		$availability = $product->get_availability();

		return isset( $availability['availability'] ) ? wp_strip_all_tags( (string) $availability['availability'] ) : '';
	}

	/**
	 * Which policy a page is the canonical copy of, if any.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private static function policy_type( $post ) {
		self::load_knowledge();

		return Caidel_Knowledge_Content::detect_policy_type( $post );
	}

	/**
	 * Whether a page is interface rather than knowledge.
	 *
	 * Basket, checkout and my-account are button labels and form headings. Indexed,
	 * they put "Proceed to checkout" in front of a shopper who asked about
	 * delivery.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	private static function is_functional( $post ) {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return false;
		}

		$functional = array( 'cart', 'checkout', 'myaccount' );

		foreach ( $functional as $page ) {
			if ( (int) wc_get_page_id( $page ) === (int) $post->ID ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Plain text from stored HTML.
	 *
	 * @param string $html Stored content.
	 * @return string
	 */
	private static function text( $html ) {
		return trim( wp_strip_all_tags( (string) $html ) );
	}
}
