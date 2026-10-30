<?php
/**
 * Substitutes the CAIDEL candidate set into WooCommerce product search queries.
 *
 * The API decides which products and in what order. Everything downstream —
 * visibility, stock rules, filtering, sorting, rendering — stays with WooCommerce.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Intercepts the public product-search surfaces.
 */
final class Caidel_Search_Query {

	/**
	 * Query var used to tag queries we have taken over.
	 */
	const FLAG = 'caidel_search';

	/**
	 * Route of the REST request being served, if any.
	 *
	 * @var string
	 */
	private static $rest_route = '';

	/**
	 * The REST request being served, if any.
	 *
	 * @var WP_REST_Request|null
	 */
	private static $rest_request = null;

	/**
	 * Retrieval client.
	 *
	 * @var Caidel_Search_Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param Caidel_Search_Client $client Retrieval client.
	 */
	public function __construct( Caidel_Search_Client $client ) {
		$this->client = $client;
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_filter( 'rest_pre_dispatch', array( $this, 'capture_rest_request' ), 1, 3 );

		/*
		 * Priority 5: WooCommerce computes its catalog ordering args from its own
		 * pre_get_posts at priority 10. The candidate set has to exist before that,
		 * or force_relevance_order() sees no active search and declines to act.
		 */
		add_action( 'pre_get_posts', array( $this, 'maybe_take_over' ), 5 );
		add_filter( 'loop_shop_post_in', array( $this, 'supply_candidate_ids' ), 20 );
		add_filter( 'posts_search', array( $this, 'suppress_native_search_sql' ), 20, 2 );
		add_filter( 'woocommerce_get_catalog_ordering_args', array( $this, 'force_relevance_order' ), 20, 3 );

		/*
		 * Impressions are recorded here rather than at interception, because what
		 * a shopper is shown is not the candidate set: filters, pagination and
		 * sorting all run afterwards. By `wp` the main query has executed, so its
		 * posts are exactly the products on the page in front of them.
		 */
		add_action( 'wp', array( $this, 'record_storefront_impressions' ) );

		/*
		 * The links on the results page carry the query's attribution token,
		 * exactly like the links the API and the advice block hand out. Without
		 * this the storefront was the one surface whose clicks could never be
		 * recorded: the impressions said what the shopper saw, and the product
		 * page had no way to know they came from the search. The classic loop
		 * filters its own link; block themes build theirs from the permalink.
		 */
		add_filter( 'woocommerce_loop_product_link', array( $this, 'tag_loop_link' ), 20, 1 );
		add_filter( 'post_type_link', array( $this, 'tag_block_link' ), 20, 2 );

		// The results page's own add-to-cart buttons: a shopper who adds straight
		// from the list never opens a product page, so the token rides on the
		// button as an attribute WooCommerce's add-to-cart script posts.
		add_filter( 'woocommerce_loop_add_to_cart_args', array( $this, 'carry_on_loop_button' ), 20, 2 );
	}

	/**
	 * The classic product loop's link, tagged with the search's token.
	 *
	 * @param string $link Product URL.
	 * @return string
	 */
	public function tag_loop_link( $link ) {
		return $this->tagged_link( (string) $link );
	}

	/**
	 * Put the answer's token on a results-page add-to-cart button.
	 *
	 * The candidate set bounds it the same way it bounds the links: a shopper
	 * adding a product the search did not answer with is not our basket.
	 *
	 * @param array      $args    Button arguments; `attributes` is rendered as HTML attributes.
	 * @param WC_Product $product The product the button adds.
	 * @return array
	 */
	public function carry_on_loop_button( $args, $product ) {
		if ( ! is_array( $args ) || is_admin() || ! is_search() || ! Caidel_Search::is_active() ) {
			return $args;
		}

		$query_id = Caidel_Search::query_id();

		if ( '' === $query_id || ! $product instanceof WC_Product || ! in_array( (int) $product->get_id(), array_map( 'intval', Caidel_Search::candidate_ids() ), true ) ) {
			return $args;
		}

		$token = Caidel_Analytics_Attribution::token( $query_id, 'storefront_search' );

		if ( '' === $token ) {
			return $args;
		}

		if ( empty( $args['attributes'] ) || ! is_array( $args['attributes'] ) ) {
			$args['attributes'] = array();
		}

		$args['attributes'][ 'data-' . Caidel_Analytics_Attribution::FIELD ] = $token;

		return $args;
	}

	/**
	 * A product permalink rendered inside the results loop, tagged the same way.
	 *
	 * Not gated on the loop, deliberately. A block theme's Product Collection
	 * renders the results from its own WP_Query, so `is_main_query()` is false
	 * and the global `in_the_loop()` stays false exactly where the results are.
	 * What bounds it instead is the candidate set: only a product the search
	 * actually answered with is tagged, so a "related products" block beside
	 * the results tags nothing it should not — and a candidate linked twice on
	 * the page is the same result twice.
	 *
	 * @param string  $link Permalink.
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public function tag_block_link( $link, $post ) {
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || ! did_action( 'wp' ) ) {
			return $link;
		}

		if ( ! in_array( (int) $post->ID, array_map( 'intval', Caidel_Search::candidate_ids() ), true ) ) {
			return $link;
		}

		return $this->tagged_link( (string) $link );
	}

	/**
	 * A link with this search's token, or the link as it was.
	 *
	 * Idempotent, because the classic loop's link has already been through
	 * `post_type_link`; and silent outside a CAIDEL-answered search, where
	 * there is no query to attribute a click to.
	 *
	 * @param string $link Product URL.
	 * @return string
	 */
	private function tagged_link( $link ) {
		if ( '' === $link || is_admin() || ! is_search() || ! Caidel_Search::is_active() ) {
			return $link;
		}

		$query_id = Caidel_Search::query_id();

		if ( '' === $query_id || false !== strpos( $link, Caidel_Analytics_Attribution::PARAM . '=' ) ) {
			return $link;
		}

		return Caidel_Analytics_Attribution::tag_url( $link, $query_id, 'storefront_search' );
	}

	/**
	 * Record what the shopper was actually shown.
	 */
	public function record_storefront_impressions() {
		if ( ! Caidel_Search::is_active() || is_admin() ) {
			return;
		}

		$query_id = Caidel_Search::query_id();

		if ( '' === $query_id ) {
			return;
		}

		global $wp_query;

		if ( ! $wp_query instanceof WP_Query ) {
			return;
		}

		$position = 0;

		foreach ( (array) $wp_query->posts as $post ) {
			$product_id = $post instanceof WP_Post ? (int) $post->ID : absint( $post );

			if ( ! $product_id ) {
				continue;
			}

			++$position;

			Caidel_Analytics_Recorder::record(
				'impression',
				'storefront_search',
				array(
					'query_id'   => $query_id,
					'product_id' => $product_id,
					'position'   => $position,
				)
			);
		}
	}

	/**
	 * Remember which REST route is being served.
	 *
	 * @param mixed           $result  Pre-dispatch result.
	 * @param WP_REST_Server  $server  Server instance.
	 * @param WP_REST_Request $request Request instance.
	 * @return mixed
	 */
	public function capture_rest_request( $result, $server, $request ) {
		self::$rest_route   = $request instanceof WP_REST_Request ? (string) $request->get_route() : '';
		self::$rest_request = $request instanceof WP_REST_Request ? $request : null;

		return $result;
	}

	/**
	 * Replace the result set of a supported product search.
	 *
	 * @param WP_Query $query Query being prepared.
	 */
	public function maybe_take_over( $query ) {
		if ( ! $query instanceof WP_Query ) {
			return;
		}

		$surface = $this->detect_surface( $query );

		if ( ! $surface ) {
			return;
		}

		$ids = $this->client->search( $surface['phrase'] );

		// A WP_Error means fall back: native WooCommerce search runs untouched.
		if ( is_wp_error( $ids ) ) {
			return;
		}

		Caidel_Search::activate( $surface['phrase'], $ids );

		/*
		 * The candidate count, not the page size: this is how many products the
		 * retrieval API considered relevant, which is the number that says whether
		 * a query was answered. What the shopper then sees is recorded as
		 * impressions once the query has run.
		 */
		$is_front  = 'front' === $surface['surface'];
		$endpoints = array(
			'front'     => 'storefront_search',
			'store_api' => 'rest.store_api',
			'wp_rest'   => 'rest.wp_rest',
		);
		$endpoint  = isset( $endpoints[ $surface['surface'] ] ) ? $endpoints[ $surface['surface'] ] : 'rest.store_api';
		$query_id  = Caidel_Analytics_Recorder::record_response(
			$endpoint,
			$surface['phrase'],
			$ids,
			array(
				// The front end records its own impressions from what the page
				// ended up showing; a REST caller receives the candidate set
				// itself, so there is nothing later to wait for.
				'impressions' => ! $is_front,
			)
		);

		Caidel_Search::set_query_id( $query_id );

		/*
		 * An empty post__in is silently ignored by WP_Query and would return the
		 * entire catalogue. Zero results is a valid answer, so force it.
		 */
		$query->set( 'post__in', $ids ? $ids : array( 0 ) );
		$query->set( self::FLAG, 1 );

		/*
		 * The Store API resolves its own `search` var through WooCommerce's product
		 * search path, which posts_search never sees. Left in place it would
		 * intersect with our set and gut the ranking.
		 */
		if ( '' !== (string) $query->get( 'search' ) ) {
			$query->set( 'search', '' );
		}

		// Front-end ordering is handled by force_relevance_order(); REST has no
		// equivalent filter, so set it here when the caller expressed no preference.
		if ( 'front' !== $surface['surface'] && ! $this->rest_caller_chose_order() ) {
			$query->set( 'orderby', 'post__in' );
			$query->set( 'order', '' );
		}
	}

	/**
	 * Supply the candidate set to WooCommerce's product loop.
	 *
	 * WC_Query::product_query() overwrites post__in outright with the result of this
	 * filter, so setting the query var alone is not enough for the main query.
	 *
	 * @param array $ids Candidate IDs contributed by other extensions.
	 * @return array
	 */
	public function supply_candidate_ids( $ids ) {
		if ( ! Caidel_Search::is_active() ) {
			return $ids;
		}

		$ours = Caidel_Search::candidate_ids();

		// Another extension is already narrowing the loop: respect it by
		// intersecting, keeping our ranking as the surviving order.
		if ( ! empty( $ids ) ) {
			$ours = array_values( array_intersect( $ours, array_map( 'absint', (array) $ids ) ) );
		}

		return $ours ? $ours : array( 0 );
	}

	/**
	 * Neutralise the native search SQL without unsetting `s`.
	 *
	 * Clearing `s` would break is_search() and the "Search results for…" heading.
	 *
	 * @param string   $sql   Search SQL fragment.
	 * @param WP_Query $query Query being run.
	 * @return string
	 */
	public function suppress_native_search_sql( $sql, $query ) {
		if ( $query instanceof WP_Query && $query->get( self::FLAG ) ) {
			return '';
		}

		return $sql;
	}

	/**
	 * Keep API order when the shopper has not chosen a sort of their own.
	 *
	 * @param array  $args    Catalog ordering args.
	 * @param string $orderby Requested orderby.
	 * @param string $order   Requested order.
	 * @return array
	 */
	public function force_relevance_order( $args, $orderby, $order ) {
		unset( $order );

		if ( ! Caidel_Search::is_active() ) {
			return $args;
		}

		// Shopper picked price, name or rating: let WooCommerce sort our set.
		if ( ! in_array( (string) $orderby, array( '', 'relevance', 'menu_order' ), true ) ) {
			return $args;
		}

		$args['orderby']  = 'post__in';
		$args['order']    = '';
		$args['meta_key'] = ''; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key

		return $args;
	}

	/**
	 * Identify a supported search surface and extract its phrase.
	 *
	 * @param WP_Query $query Query being prepared.
	 * @return array|false
	 */
	private function detect_surface( $query ) {
		if ( $query->get( self::FLAG ) ) {
			return false;
		}

		if ( is_admin() && ! wp_doing_ajax() && ! $this->is_rest() ) {
			return false;
		}

		if ( ! $this->targets_products( $query ) ) {
			return false;
		}

		if ( $this->is_rest() ) {
			$route = self::$rest_route;

			// Authenticated integration surfaces stay on native search.
			if ( 0 === strpos( $route, '/wc/v1' ) || 0 === strpos( $route, '/wc/v2' ) || 0 === strpos( $route, '/wc/v3' ) ) {
				return false;
			}

			if ( '/wc/store/v1/products' === $route ) {
				$phrase = trim( (string) $query->get( 'search' ) );

				return '' === $phrase ? false : array(
					'surface' => 'store_api',
					'phrase'  => $phrase,
				);
			}

			if ( '/wp/v2/product' === $route ) {
				$phrase = trim( (string) $query->get( 's' ) );

				return '' === $phrase ? false : array(
					'surface' => 'wp_rest',
					'phrase'  => $phrase,
				);
			}

			return false;
		}

		if ( ! $query->is_main_query() || ! $query->is_search() ) {
			return false;
		}

		$phrase = trim( (string) $query->get( 's' ) );

		return '' === $phrase ? false : array(
			'surface' => 'front',
			'phrase'  => $phrase,
		);
	}

	/**
	 * Whether the query is scoped to products.
	 *
	 * @param WP_Query $query Query being prepared.
	 * @return bool
	 */
	private function targets_products( $query ) {
		$post_type = $query->get( 'post_type' );

		return in_array( 'product', (array) $post_type, true );
	}

	/**
	 * Whether a REST request is being served.
	 *
	 * @return bool
	 */
	private function is_rest() {
		return defined( 'REST_REQUEST' ) && REST_REQUEST && '' !== self::$rest_route;
	}

	/**
	 * Whether a REST caller explicitly asked for an ordering.
	 *
	 * @return bool
	 */
	private function rest_caller_chose_order() {
		if ( ! self::$rest_request instanceof WP_REST_Request ) {
			return false;
		}

		$params = self::$rest_request->get_query_params();

		return isset( $params['orderby'] );
	}
}
