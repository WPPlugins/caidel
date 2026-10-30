<?php
/**
 * A public, agent-facing product API.
 *
 * Deliberately a separate route rather than a reshaping of
 * /wc/store/v1/products: that endpoint is a documented, stable surface with other
 * consumers — blocks, integrations, storefront code — and quietly changing its
 * payload would break them. This one is ours to shape.
 *
 * Shaped to end the task in one call. The Store API answers the same question, but
 * spends its payload on things a model cannot use — rendered price markup, currency
 * formatting scaffolding, add-to-cart strings, image srcsets, HATEOAS links — while
 * leaving out two facts that decide recommendations: what reviewers actually wrote,
 * and the price and stock of each individual variation, which it lists by id alone.
 * This endpoint inverts that. Measured on the same four products it is under half
 * the bytes and carries strictly more of what an agent needs.
 *
 * GET /wp-json/caidel/v1/search?q=…&limit=…&max_price=…&attributes[Certification]=…
 * GET /wp-json/caidel/v1/product/{id or sku}
 * GET /wp-json/caidel/v1/products?ids=1,2,3
 *
 * The payload builders are public because the MCP server answers its tool calls
 * from them: one implementation, two protocols, no chance of the JSON and the
 * tool result drifting apart.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and serves the agent routes.
 */
final class Caidel_Agent_Rest {

	/**
	 * REST namespace.
	 */
	const NAMESPACE_V1 = Caidel_Agent_Endpoints::NAMESPACE_V1;

	/**
	 * Largest result set an agent may request.
	 */
	const MAX_LIMIT = Caidel_Agent_Endpoints::MAX_LIMIT;

	/**
	 * Largest result set when full records are asked for.
	 *
	 * A full record runs an order of magnitude larger than a list entry, so the
	 * ceiling drops with it. An agent wanting fifty full products is describing a
	 * catalogue export, not a shortlist.
	 */
	const DETAIL_LIMIT = Caidel_Agent_Endpoints::DETAIL_LIMIT;

	/**
	 * Largest batch of products fetched by reference.
	 */
	const BATCH_LIMIT = Caidel_Agent_Endpoints::BATCH_LIMIT;

	/**
	 * Largest candidate pool considered when filters are applied.
	 */
	const FILTER_POOL = 100;

	/**
	 * How long a response may be reused, in seconds.
	 *
	 * Short, because stock and price move. Long enough that a crawl of a hundred
	 * products does not become a hundred trips to the retrieval service.
	 */
	const CACHE_TTL = 60;

	/**
	 * Retrieval client.
	 *
	 * @var Caidel_Search_Client
	 */
	private $client;

	/**
	 * Product formatter.
	 *
	 * @var Caidel_Agent_Formatter
	 */
	private $formatter;

	/**
	 * Constructor.
	 *
	 * @param Caidel_Search_Client   $client    Retrieval client.
	 * @param Caidel_Agent_Formatter $formatter Product formatter.
	 */
	public function __construct( Caidel_Search_Client $client, Caidel_Agent_Formatter $formatter ) {
		$this->client    = $client;
		$this->formatter = $formatter;
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/search',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_search' ),
					// Public: an external shopping agent holds no credentials, and this
					// exposes nothing a visitor cannot already read on the storefront.
					'permission_callback' => '__return_true',
					'args'                => $this->search_args(),
				),
				// A schema turns /wp-json/caidel/v1 into documentation an agent can
				// read without being told the API exists in the first place.
				'schema' => array( $this, 'get_search_schema' ),
			)
		);

		/*
		 * The same search, with the question in the path.
		 *
		 * Not sugar. Of five shopping agents tested against this store, three found
		 * the documented endpoint and could not call it: one reported that its
		 * fetch tool drops the query string, and returned 400 five times running
		 * against a required `q`; two more refused to open a URL they had built
		 * themselves rather than followed from a page. A path carries the question
		 * through every one of those tools.
		 *
		 * Everything else keeps its default, which is why the defaults are the
		 * useful ones: `detail=full` means this single URL still answers the whole
		 * catalogue half of a shopping task.
		 */
		$path_args      = $this->search_args();
		$path_args['q'] = array(
			'description'       => 'What the shopper is looking for, in plain language, URL-encoded into the path.',
			'type'              => 'string',
			'required'          => true,
			'sanitize_callback' => array( $this, 'sanitize_path_query' ),
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/search/(?P<q>.+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_search' ),
					'permission_callback' => '__return_true',
					'args'                => $path_args,
				),
				'schema' => array( $this, 'get_search_schema' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/product/(?P<reference>[^/]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_product' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'reference' => array(
							'description'       => 'Numeric product ID, or the SKU.',
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'hints'     => $this->hints_arg(),
					),
				),
				'schema' => array( $this, 'get_product_schema' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/products',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_products' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'ids'   => array(
							'description' => 'Up to ' . self::BATCH_LIMIT . ' product IDs or SKUs, comma separated. Use this after a search rather than calling /product once per result.',
							'type'        => 'string',
							'required'    => true,
						),
						'hints' => $this->hints_arg(),
					),
				),
				'schema' => array( $this, 'get_products_schema' ),
			)
		);
	}

	/**
	 * Arguments of the search route.
	 *
	 * @return array
	 */
	private function search_args() {
		return array(
			'q'          => array(
				'description'       => 'What the shopper is looking for, in plain language.',
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'limit'      => array(
				'description'       => 'Maximum products to return. Capped at ' . self::DETAIL_LIMIT . ' for full records, ' . self::MAX_LIMIT . ' for summaries.',
				'type'              => 'integer',
				'default'           => 10,
				'minimum'           => 1,
				'maximum'           => self::MAX_LIMIT,
				'sanitize_callback' => 'absint',
			),
			'detail'     => array(
				'description' => 'full returns everything known about each product: description, specifications, variations and recent reviews. summary returns name, price, stock and categories only, for when a shortlist is all you need.',
				'type'        => 'string',
				'default'     => 'full',
				'enum'        => array( 'full', 'summary' ),
			),
			'min_price'  => array(
				'description' => 'Only products priced at or above this, in the store currency.',
				'type'        => 'number',
			),
			'max_price'  => array(
				'description' => 'Only products priced at or below this. A variable product qualifies when any of its variations does.',
				'type'        => 'number',
			),
			'in_stock'   => array(
				'description' => 'Only products that can be bought right now.',
				'type'        => 'boolean',
				'default'     => false,
			),
			'attributes' => array(
				'description' => 'Required attributes, as they appear in a product record. Repeat the parameter per facet, comma separate alternatives: attributes[Certification]=Fragrance-Free&attributes[Size]=30ml,50ml. All facets must match, any listed value satisfies one.',
				'type'        => 'object',
			),
			'exclude'    => array(
				'description' => 'Comma separated terms that must not appear anywhere in a product\'s name, description, ingredients or attributes. For allergens and anything else a shopper must not be shown: exclude=coconut,shellfish. Known ingredient aliases are included, so excluding coconut also removes caprylic/capric triglyceride and cocos nucifera. Matching errs toward excluding — a product whose text says "coconut free" is dropped too — and it narrows a set rather than certifying one.',
				'type'        => 'string',
			),
			'hints'      => $this->hints_arg(),
		);
	}

	/**
	 * A search phrase taken from the URL path.
	 *
	 * Decoded before it is sanitised, and in that order for a reason:
	 * sanitize_text_field strips percent-encoded octets outright, so sanitising
	 * first turns "warm%20socks" into "warmsocks" — one word, no error, and a
	 * search that quietly means something else.
	 *
	 * @param string $value Raw path segment.
	 * @return string
	 */
	public function sanitize_path_query( $value ) {
		return sanitize_text_field( rawurldecode( (string) $value ) );
	}

	/**
	 * The shared hints argument.
	 *
	 * @return array
	 */
	private function hints_arg() {
		return array(
			'description' => 'Include pointers to the rest of the agent API in the response.',
			'type'        => 'boolean',
			'default'     => true,
		);
	}

	/**
	 * Serve a search.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_search( $request ) {
		$phrase   = (string) $request->get_param( 'q' );
		$criteria = Caidel_Agent_Criteria::from_params( $request->get_params() );

		$payload = $this->search_payload(
			$phrase,
			array(
				'limit'    => (int) $request->get_param( 'limit' ),
				'detail'   => (string) $request->get_param( 'detail' ),
				'hints'    => (bool) $request->get_param( 'hints' ),
				'criteria' => $criteria,
			)
		);

		$endpoint = Caidel_Analytics_Recorder::endpoint_from_request( 'rest.search' );
		$query_id = Caidel_Analytics_Recorder::new_query_id();

		Caidel_Analytics_Recorder::record_tool_call( $endpoint, array(), $query_id );
		Caidel_Analytics_Recorder::record_response(
			$endpoint,
			$phrase,
			Caidel_Analytics_Recorder::product_ids( $payload ),
			array(
				'query_id' => $query_id,
				'limit'    => (int) $request->get_param( 'limit' ),
				// What the caller asked to narrow by — price bounds, attributes,
				// allergens to exclude. Echoed back in the response already; this
				// is the first time it is kept.
				'filters'  => $criteria->is_empty() ? null : $criteria->to_array(),
				// Whether CAIDEL's own retrieval answered, or it fell back to
				// WooCommerce, or nothing was available at all.
				'source'   => isset( $payload['source'] ) ? (string) $payload['source'] : '',
			)
		);

		return $this->respond( Caidel_Analytics_Attribution::tag_payload( $payload, $query_id, $endpoint ) );
	}

	/**
	 * Serve one product.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_product( $request ) {
		$payload = $this->product_payload(
			(string) $request->get_param( 'reference' ),
			(bool) $request->get_param( 'hints' )
		);

		$endpoint = Caidel_Analytics_Recorder::endpoint_from_request( 'rest.product' );
		$query_id = Caidel_Analytics_Recorder::new_query_id();

		Caidel_Analytics_Recorder::record_lookup(
			$endpoint,
			(string) $request->get_param( 'reference' ),
			$query_id,
			array( 'found' => null !== $payload )
		);

		/*
		 * The record sits under `product`, not at the top level — this used to
		 * read $payload['url'], which never exists here, so a single-product
		 * response went out with an untagged link and its click could never be
		 * attributed to the lookup that produced it.
		 */
		if ( isset( $payload['product']['url'] ) && '' !== $payload['product']['url'] ) {
			$payload['product']['url'] = Caidel_Analytics_Attribution::tag_url( $payload['product']['url'], $query_id, $endpoint );
		}

		if ( null === $payload ) {
			return new WP_Error(
				'caidel_product_not_found',
				'No published product matches that ID or SKU.',
				array( 'status' => 404 )
			);
		}

		return $this->respond( $payload );
	}

	/**
	 * Serve several products at once.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_products( $request ) {
		$references = array_map( 'trim', explode( ',', (string) $request->get_param( 'ids' ) ) );

		$endpoint = Caidel_Analytics_Recorder::endpoint_from_request( 'rest.products' );
		$query_id = Caidel_Analytics_Recorder::new_query_id();

		Caidel_Analytics_Recorder::record_lookup(
			$endpoint,
			implode( ', ', $references ),
			$query_id,
			array( 'asked_for' => count( $references ) )
		);

		return $this->respond(
			Caidel_Analytics_Attribution::tag_payload(
				$this->products_payload( $references, (bool) $request->get_param( 'hints' ) ),
				$query_id,
				$endpoint
			)
		);
	}

	/**
	 * Search results as the payload both protocols return.
	 *
	 * @param string $phrase  Search phrase.
	 * @param array  $options limit, detail, hints and criteria.
	 * @return array
	 */
	public function search_payload( $phrase, array $options = array() ) {
		$options = wp_parse_args(
			$options,
			array(
				'limit'    => 10,
				'detail'   => 'full',
				'hints'    => true,
				'criteria' => null,
			)
		);

		$phrase   = trim( (string) $phrase );
		$full     = 'summary' !== $options['detail'];
		$ceiling  = $full ? self::DETAIL_LIMIT : self::MAX_LIMIT;
		$limit    = min( $ceiling, max( 1, (int) $options['limit'] ) );
		$criteria = $options['criteria'] instanceof Caidel_Agent_Criteria
			? $options['criteria']
			: Caidel_Agent_Criteria::from_params( array() );

		if ( ! function_exists( 'wc_get_products' ) ) {
			return $this->finish(
				array(
					'query'    => $phrase,
					'source'   => 'unavailable',
					'count'    => 0,
					'products' => array(),
				),
				$criteria,
				$options['hints']
			);
		}

		// Sent upstream so they apply before the service cuts to what it considers
		// relevant, and re-applied below so the answer is still correct when the
		// service is older than these parameters. See Criteria::service_args().
		$ids    = $this->client->search( $phrase, $criteria->service_args() );
		$source = 'caidel';

		// A WP_Error means the retrieval API was unreachable or is switched off.
		// Keyword search is a worse answer than a ranked one, but far better than none.
		if ( is_wp_error( $ids ) ) {
			$ids    = null;
			$source = 'woocommerce';
		}

		$products = null === $ids
			? $this->keyword_search( $phrase, $limit, $criteria )
			: $this->by_ids( $ids, $limit, $criteria );

		$records = array();

		foreach ( $products as $product ) {
			$records[] = $full
				? $this->formatter->format_detail( $product )
				: $this->formatter->format( $product );
		}

		return $this->finish(
			array(
				'query'    => $phrase,
				'source'   => $source,
				'count'    => count( $records ),
				'products' => $records,
			),
			$criteria,
			$options['hints']
		);
	}

	/**
	 * One product in full, or null when nothing matches.
	 *
	 * @param string $reference  Product ID or SKU.
	 * @param bool   $with_hints Whether to append API pointers.
	 * @return array|null
	 */
	public function product_payload( $reference, $with_hints = true ) {
		$product = $this->resolve( $reference );

		if ( null === $product ) {
			return null;
		}

		return $this->with_hints(
			array( 'product' => $this->formatter->format_detail( $product ) ),
			$with_hints
		);
	}

	/**
	 * Several products in full.
	 *
	 * The shortlist step of a shopping task is inherently plural: an agent has five
	 * candidates from a search and needs the descriptions that separate them. Five
	 * round trips to do that is four too many.
	 *
	 * @param array $references  Product IDs or SKUs.
	 * @param bool  $with_hints  Whether to append API pointers.
	 * @return array
	 */
	public function products_payload( array $references, $with_hints = true ) {
		$references = array_values( array_filter( array_unique( array_map( 'strval', $references ) ), 'strlen' ) );
		$references = array_slice( $references, 0, self::BATCH_LIMIT );

		$records = array();
		$missing = array();

		foreach ( $references as $reference ) {
			$product = $this->resolve( $reference );

			if ( null === $product ) {
				$missing[] = $reference;

				continue;
			}

			$records[] = $this->formatter->format_detail( $product );
		}

		$payload = array(
			'count'    => count( $records ),
			'products' => $records,
		);

		if ( $missing ) {
			// Named rather than silently dropped: an agent that asked for five and
			// got four needs to know which one it is still missing.
			$payload['missing'] = $missing;
		}

		return $this->with_hints( $payload, $with_hints );
	}

	/**
	 * Resolve an ID or SKU to a published product.
	 *
	 * @param string $reference Product ID or SKU.
	 * @return WC_Product|null
	 */
	private function resolve( $reference ) {
		$reference = trim( (string) $reference );

		if ( '' === $reference || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}

		$product = null;

		if ( ctype_digit( $reference ) ) {
			$product = wc_get_product( (int) $reference );
		}

		if ( ! $product && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$by_sku = wc_get_product_id_by_sku( $reference );

			if ( $by_sku ) {
				$product = wc_get_product( $by_sku );
			}
		}

		// Only what a visitor could already reach: a draft or private product is not
		// published knowledge, whoever is asking.
		if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() ) {
			return null;
		}

		return $product;
	}

	/**
	 * Add the applied filters and the API pointers.
	 *
	 * @param array                 $payload    Response payload.
	 * @param Caidel_Agent_Criteria $criteria   Applied constraints.
	 * @param bool                  $with_hints Whether to append pointers.
	 * @return array
	 */
	private function finish( array $payload, Caidel_Agent_Criteria $criteria, $with_hints ) {
		if ( ! $criteria->is_empty() ) {
			// Echoed so an agent can see the constraint was understood as written,
			// rather than inferring it from a result set that looks plausible.
			$payload['filters'] = $criteria->to_array();
		}

		return $this->with_hints( $payload, $with_hints );
	}

	/**
	 * Append the API pointers when asked for.
	 *
	 * @param array $payload    Response payload.
	 * @param bool  $with_hints Whether to append.
	 * @return array
	 */
	private function with_hints( array $payload, $with_hints ) {
		if ( $with_hints ) {
			$payload['hints'] = Caidel_Agent_Endpoints::hints();
		}

		return $payload;
	}

	/**
	 * Wrap a payload with cache headers.
	 *
	 * Agents fan out: one shopping task can mean thirty requests in a few seconds.
	 * Without a cache directive every one of them reaches PHP.
	 *
	 * @param array $payload Response payload.
	 * @return WP_REST_Response
	 */
	private function respond( array $payload ) {
		$response = new WP_REST_Response( $payload, 200 );

		$response->header( 'Cache-Control', 'public, max-age=' . self::CACHE_TTL );
		$response->header( 'Link', '<' . Caidel_Agent_Endpoints::openapi() . '>; rel="service-desc"; type="application/json"' );

		return $response;
	}

	/**
	 * Load products for a ranked ID list, preserving that ranking.
	 *
	 * Visibility, stock rules and publish status are applied by WooCommerce, so an
	 * ID the index still believes in but the store has removed simply drops out.
	 *
	 * @param array                 $ids      Ordered product IDs.
	 * @param int                   $limit    Maximum products.
	 * @param Caidel_Agent_Criteria $criteria Constraints to apply.
	 * @return array
	 */
	private function by_ids( array $ids, $limit, Caidel_Agent_Criteria $criteria ) {
		if ( ! $ids ) {
			return array();
		}

		/*
		 * Unfiltered, twice the limit is plenty of slack for products the store has
		 * since hidden. Filtered, the whole candidate set has to be considered:
		 * the one product under thirty euros may be ranked fortieth, and cutting the
		 * pool to the limit first would report it as not existing.
		 */
		$pool = $criteria->is_empty() ? $limit * 2 : min( count( $ids ), self::FILTER_POOL );

		$found = wc_get_products(
			array(
				'status'     => 'publish',
				'visibility' => 'search',
				'include'    => array_slice( $ids, 0, $pool ),
				'limit'      => $pool,
			)
		);

		$by_id = array();

		foreach ( $found as $product ) {
			$by_id[ $product->get_id() ] = $product;
		}

		// Reorder in PHP rather than relying on the data store to honour the order.
		$ordered = array();

		foreach ( $ids as $id ) {
			if ( ! isset( $by_id[ $id ] ) ) {
				continue;
			}

			if ( ! $criteria->matches( $by_id[ $id ] ) ) {
				continue;
			}

			$ordered[] = $by_id[ $id ];

			if ( count( $ordered ) >= $limit ) {
				break;
			}
		}

		return $ordered;
	}

	/**
	 * Native WooCommerce keyword search, used when retrieval is unavailable.
	 *
	 * @param string                $phrase   Search phrase.
	 * @param int                   $limit    Maximum products.
	 * @param Caidel_Agent_Criteria $criteria Constraints to apply.
	 * @return array
	 */
	private function keyword_search( $phrase, $limit, Caidel_Agent_Criteria $criteria ) {
		if ( '' === $phrase ) {
			return array();
		}

		$pool = $criteria->is_empty() ? $limit : min( self::FILTER_POOL, max( $limit * 5, 50 ) );

		$found = wc_get_products(
			array(
				'status'     => 'publish',
				'visibility' => 'search',
				's'          => $phrase,
				'limit'      => $pool,
			)
		);

		if ( $criteria->is_empty() ) {
			return $found;
		}

		$kept = array();

		foreach ( $found as $product ) {
			if ( ! $criteria->matches( $product ) ) {
				continue;
			}

			$kept[] = $product;

			if ( count( $kept ) >= $limit ) {
				break;
			}
		}

		return $kept;
	}

	/**
	 * Schema for a search response.
	 *
	 * @return array
	 */
	public function get_search_schema() {
		return array(
			'$schema'     => 'http://json-schema.org/draft-04/schema#',
			'title'       => 'caidel-agent-search',
			'type'        => 'object',
			'description' => 'Ranked products for a plain language shopping question.',
			'properties'  => array(
				'query'    => array(
					'description' => 'The phrase that was searched.',
					'type'        => 'string',
				),
				'source'   => array(
					'description' => 'caidel for ranked retrieval, woocommerce for the keyword fallback, unavailable when there is no catalogue.',
					'type'        => 'string',
					'enum'        => array( 'caidel', 'woocommerce', 'unavailable' ),
				),
				'count'    => array(
					'description' => 'Number of products returned.',
					'type'        => 'integer',
				),
				'products' => array(
					'description' => 'Products in ranked order, best match first. Complete records unless detail=summary was asked for.',
					'type'        => 'array',
					'items'       => Caidel_Agent_Formatter::schema( true ),
				),
				'filters'  => array(
					'description' => 'The constraints that were applied, present only when some were.',
					'type'        => 'object',
				),
				'hints'    => self::hints_schema(),
			),
		);
	}

	/**
	 * Schema for a product response.
	 *
	 * @return array
	 */
	public function get_product_schema() {
		return array(
			'$schema'     => 'http://json-schema.org/draft-04/schema#',
			'title'       => 'caidel-agent-product',
			'type'        => 'object',
			'description' => 'One product in full.',
			'properties'  => array(
				'product' => Caidel_Agent_Formatter::schema( true ),
				'hints'   => self::hints_schema(),
			),
		);
	}

	/**
	 * Schema for a batch response.
	 *
	 * @return array
	 */
	public function get_products_schema() {
		return array(
			'$schema'     => 'http://json-schema.org/draft-04/schema#',
			'title'       => 'caidel-agent-products',
			'type'        => 'object',
			'description' => 'Several products in full, in the order they were asked for.',
			'properties'  => array(
				'count'    => array(
					'description' => 'Number of products returned.',
					'type'        => 'integer',
				),
				'products' => array(
					'type'  => 'array',
					'items' => Caidel_Agent_Formatter::schema( true ),
				),
				'missing'  => array(
					'description' => 'References that matched no published product.',
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
				),
				'hints'    => self::hints_schema(),
			),
		);
	}

	/**
	 * Schema for the pointer block.
	 *
	 * @return array
	 */
	private static function hints_schema() {
		return array(
			'description' => 'Where the rest of this API lives.',
			'type'        => 'object',
			'properties'  => array(
				'docs'      => array(
					'description' => 'OpenAPI 3.1 description of these endpoints.',
					'type'        => 'string',
				),
				'mcp'       => array(
					'description' => 'MCP server over Streamable HTTP.',
					'type'        => 'string',
				),
				'products'  => array(
					'description' => 'Batch product detail URL template.',
					'type'        => 'string',
				),
				'ask'       => array(
					'description' => 'Questions about the shop rather than the catalogue.',
					'type'        => 'string',
				),
				'advice'    => array(
					'description' => 'A written recommendation with reasons.',
					'type'        => 'string',
				),
				'max_limit' => array(
					'description' => 'Largest limit the search endpoint accepts.',
					'type'        => 'integer',
				),
			),
		);
	}
}
