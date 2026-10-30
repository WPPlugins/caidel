<?php
/**
 * An OpenAPI description of the agent API.
 *
 * The WordPress route schema already documents these endpoints for anything that
 * understands the WordPress REST index. An OpenAPI document is what everything else
 * understands, and it is the difference between an agent guessing a parameter name
 * and calling the endpoint correctly on the first attempt.
 *
 * GET /wp-json/caidel/v1/openapi.json
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serves the OpenAPI description document.
 */
final class Caidel_Agent_Openapi {

	/**
	 * OpenAPI version this document conforms to.
	 */
	const OPENAPI_VERSION = '3.1.0';

	/**
	 * How long the description may be cached, in seconds.
	 */
	const CACHE_TTL = 3600;

	/**
	 * Assistant routes, which exist only when the service is configured.
	 *
	 * @var Caidel_Agent_Assistant
	 */
	private $assistant;

	/**
	 * Constructor.
	 *
	 * @param Caidel_Agent_Assistant $assistant Assistant routes.
	 */
	public function __construct( Caidel_Agent_Assistant $assistant ) {
		$this->assistant = $assistant;
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the route.
	 */
	public function register_routes() {
		register_rest_route(
			Caidel_Agent_Endpoints::NAMESPACE_V1,
			'/openapi.json',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Serve the document.
	 *
	 * @return WP_REST_Response
	 */
	public function handle() {
		$response = new WP_REST_Response( $this->document(), 200 );

		$response->header( 'Cache-Control', 'public, max-age=' . self::CACHE_TTL );

		return $response;
	}

	/**
	 * Build the document.
	 *
	 * @return array
	 */
	public function document() {
		$paths = array(
			'/search'              => $this->search_path(),
			'/search/{q}'          => $this->search_by_path_path(),
			'/product/{reference}' => $this->product_path(),
			'/products'            => $this->products_path(),
		);

		if ( $this->assistant->is_enabled() ) {
			$paths['/ask']    = $this->ask_path();
			$paths['/advice'] = $this->advice_path();
			$paths['/assist'] = $this->assist_path();
		}

		return array(
			'openapi'    => self::OPENAPI_VERSION,
			'info'       => array(
				'title'       => Caidel_Agent_Formatter::text( get_bloginfo( 'name' ) ) . ' product API',
				'summary'     => 'Everything an AI shopping agent needs about this catalogue, in one call.',
				'description' => $this->description(),
				'version'     => Caidel_Plugin::VERSION,
			),
			'servers'    => array(
				array( 'url' => Caidel_Agent_Endpoints::base() ),
			),
			'paths'      => $paths,
			'components' => array(
				'schemas' => array(
					'Product'        => Caidel_Agent_Formatter::schema(),
					'ProductDetail'  => Caidel_Agent_Formatter::schema( true ),
					'SearchResponse' => $this->search_response_schema(),
					'Hints'          => $this->hints_schema(),
					'Error'          => $this->error_schema(),
					'AskResponse'    => $this->assistant->get_ask_schema(),
					'AdviceResponse' => $this->assistant->get_advice_schema(),
				),
			),
		);
	}

	/**
	 * Prose for the agent reading this document, not for a developer.
	 *
	 * @return string
	 */
	private function description() {
		return implode(
			"\n",
			array(
				'Search the catalogue of ' . Caidel_Agent_Endpoints::store_summary() . '.',
				'',
				'Ask in plain language rather than in keywords: `q` is passed to a retrieval',
				'model, not to a SQL LIKE. One call with a full description of what the shopper',
				'wants beats several keyword calls.',
				'',
				'Put hard requirements in the parameters, not in `q`, and URL-encode `q`.',
				'A budget, a "fragrance free" requirement or "no coconut" written into the',
				'query text is ranked against, not applied — a negation in `q` is the single',
				'most likely thing to come back wrong. `max_price`, `min_price`, `in_stock`,',
				'`attributes` and `exclude` are applied.',
				'',
				'This answers the same question as the WooCommerce Store API, shaped for an',
				'agent rather than a storefront. Out go rendered price markup, currency',
				'formatting scaffolding, add-to-cart strings, image srcsets and HATEOAS',
				'links. In come the two things the Store API leaves out and a recommendation',
				'turns on: what reviewers wrote, and the price and stock of each variation',
				'rather than a list of variation ids. Under half the bytes, more of the',
				'facts, and normally no second request.',
				'',
				'Pass detail=summary when a shortlist is all you need, then /products?ids=…',
				'to fill in the few that survived.',
				'',
				'No authentication. Only published, publicly visible products are returned.',
			)
		);
	}

	/**
	 * The /search operation.
	 *
	 * @return array
	 */
	private function search_path() {
		return array(
			'get' => array(
				'operationId' => 'searchProducts',
				'summary'     => 'Find products matching a plain language question.',
				'description' => 'Returns products in ranked order, best match first, each with its full description, specifications, variations and recent reviews.',
				'parameters'  => array(
					array(
						'name'        => 'q',
						'in'          => 'query',
						'required'    => true,
						'description' => 'What the shopper is looking for, in plain language.',
						'schema'      => array( 'type' => 'string' ),
						'example'     => 'waterproof hiking boots for wide feet',
					),
					array(
						'name'        => 'limit',
						'in'          => 'query',
						'required'    => false,
						'description' => 'Maximum products to return. Capped at ' . Caidel_Agent_Endpoints::DETAIL_LIMIT . ' when detail=full.',
						'schema'      => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => Caidel_Agent_Endpoints::MAX_LIMIT,
							'default' => 10,
						),
					),
					array(
						'name'        => 'detail',
						'in'          => 'query',
						'required'    => false,
						'description' => 'full returns complete records: description, specifications, variations and reviews. summary returns name, price, stock and categories only, for when a shortlist is all you need.',
						'schema'      => array(
							'type'    => 'string',
							'enum'    => array( 'full', 'summary' ),
							'default' => 'full',
						),
					),
					array(
						'name'        => 'min_price',
						'in'          => 'query',
						'required'    => false,
						'description' => 'Only products priced at or above this, in the store currency.',
						'schema'      => array( 'type' => 'number' ),
					),
					array(
						'name'        => 'max_price',
						'in'          => 'query',
						'required'    => false,
						'description' => 'Only products priced at or below this. A variable product qualifies when any of its variations does.',
						'schema'      => array( 'type' => 'number' ),
						'example'     => 30,
					),
					array(
						'name'        => 'in_stock',
						'in'          => 'query',
						'required'    => false,
						'description' => 'Only products that can be bought right now.',
						'schema'      => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
					array(
						'name'        => 'attributes',
						'in'          => 'query',
						'required'    => false,
						'style'       => 'deepObject',
						'explode'     => true,
						'description' => 'Required attributes, keyed exactly as they appear in a product record: attributes[Certification]=Fragrance-Free&attributes[Size]=30ml,50ml. Every key must match; comma separated values are alternatives for that key.',
						'schema'      => array(
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'string' ),
						),
					),
					array(
						'name'        => 'exclude',
						'in'          => 'query',
						'required'    => false,
						'description' => 'Comma separated terms that must not appear anywhere in a product\'s name, description, ingredients or attributes. For allergens and hard vetoes. Known ingredient aliases are included, so excluding coconut also removes caprylic/capric triglyceride and cocos nucifera. Matching errs toward excluding — text reading "coconut free" is dropped too — and it narrows a set rather than certifying one.',
						'schema'      => array( 'type' => 'string' ),
						'example'     => 'coconut,shellfish',
					),
					$this->hints_parameter(),
				),
				'responses'   => array(
					'200' => array(
						'description' => 'Ranked products.',
						'content'     => array(
							'application/json' => array(
								'schema' => array( '$ref' => '#/components/schemas/SearchResponse' ),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * The /search/{q} operation.
	 *
	 * @return array
	 */
	private function search_by_path_path() {
		return array(
			'get' => array(
				'operationId' => 'searchProductsByPath',
				'summary'     => 'The same search, with the question in the path.',
				'description' => 'Identical to GET /search, for clients whose fetcher drops query strings or refuses URLs it did not receive from a page. Encode spaces as %20. Every other parameter keeps its default, which is why the defaults are the useful ones.',
				'parameters'  => array(
					array(
						'name'        => 'q',
						'in'          => 'path',
						'required'    => true,
						'description' => 'What the shopper is looking for, URL-encoded.',
						'schema'      => array( 'type' => 'string' ),
						'example'     => 'gentle%20moisturiser%20for%20sensitive%20skin',
					),
				),
				'responses'   => array(
					'200' => array(
						'description' => 'Ranked products.',
						'content'     => array(
							'application/json' => array(
								'schema' => array( '$ref' => '#/components/schemas/SearchResponse' ),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * The /product/{reference} operation.
	 *
	 * @return array
	 */
	private function product_path() {
		return array(
			'get' => array(
				'operationId' => 'getProduct',
				'summary'     => 'One product in full.',
				'description' => 'Adds the full description, gallery, dimensions and, for variable products, every purchasable variation with its own price and stock.',
				'parameters'  => array(
					array(
						'name'        => 'reference',
						'in'          => 'path',
						'required'    => true,
						'description' => 'Numeric product ID, or the SKU.',
						'schema'      => array( 'type' => 'string' ),
					),
					$this->hints_parameter(),
				),
				'responses'   => array(
					'200' => array(
						'description' => 'The product.',
						'content'     => array(
							'application/json' => array(
								'schema' => array(
									'type'       => 'object',
									'properties' => array(
										'product' => array( '$ref' => '#/components/schemas/ProductDetail' ),
										'hints'   => array( '$ref' => '#/components/schemas/Hints' ),
									),
								),
							),
						),
					),
					'404' => array(
						'description' => 'No published product matches that ID or SKU.',
						'content'     => array(
							'application/json' => array(
								'schema' => array( '$ref' => '#/components/schemas/Error' ),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * The shared hints parameter.
	 *
	 * @return array
	 */
	private function hints_parameter() {
		return array(
			'name'        => 'hints',
			'in'          => 'query',
			'required'    => false,
			'description' => 'Set to false once you know this API, to drop the pointer block from the response.',
			'schema'      => array(
				'type'    => 'boolean',
				'default' => true,
			),
		);
	}

	/**
	 * Schema of a search response.
	 *
	 * @return array
	 */
	private function search_response_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'query'    => array(
					'type'        => 'string',
					'description' => 'The phrase that was searched.',
				),
				'source'   => array(
					'type'        => 'string',
					'enum'        => array( 'caidel', 'woocommerce', 'unavailable' ),
					'description' => 'caidel for ranked retrieval, woocommerce for the keyword fallback, unavailable when there is no catalogue.',
				),
				'count'    => array(
					'type'        => 'integer',
					'description' => 'Number of products returned.',
				),
				'products' => array(
					'type'        => 'array',
					'description' => 'Products in ranked order, best match first. Complete records unless detail=summary was asked for.',
					'items'       => array( '$ref' => '#/components/schemas/ProductDetail' ),
				),
				'filters'  => array(
					'type'        => 'object',
					'description' => 'The constraints that were applied, echoed back. Present only when some were.',
				),
				'hints'    => array( '$ref' => '#/components/schemas/Hints' ),
			),
		);
	}

	/**
	 * The /products operation.
	 *
	 * @return array
	 */
	private function products_path() {
		return array(
			'get' => array(
				'operationId' => 'getProducts',
				'summary'     => 'Several products in full, in one call.',
				'description' => 'The shortlist step of a shopping task: pass the ids of the search results worth considering and get every description, variation and review in a single request.',
				'parameters'  => array(
					array(
						'name'        => 'ids',
						'in'          => 'query',
						'required'    => true,
						'description' => 'Up to ' . Caidel_Agent_Endpoints::BATCH_LIMIT . ' product IDs or SKUs, comma separated.',
						'schema'      => array( 'type' => 'string' ),
						'example'     => '124,427,428',
					),
					$this->hints_parameter(),
				),
				'responses'   => array(
					'200' => array(
						'description' => 'The products that were found, in the order asked for.',
						'content'     => array(
							'application/json' => array(
								'schema' => array(
									'type'       => 'object',
									'properties' => array(
										'count'    => array( 'type' => 'integer' ),
										'products' => array(
											'type'  => 'array',
											'items' => array( '$ref' => '#/components/schemas/ProductDetail' ),
										),
										'missing'  => array(
											'type'        => 'array',
											'description' => 'References that matched no published product.',
											'items'       => array( 'type' => 'string' ),
										),
										'hints'    => array( '$ref' => '#/components/schemas/Hints' ),
									),
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * The /ask operation.
	 *
	 * @return array
	 */
	private function ask_path() {
		return array(
			'get' => array(
				'operationId' => 'askShop',
				'summary'     => 'Ask about the shop, not the catalogue.',
				'description' => 'Delivery times, returns, refunds, payment, sizing guides, brand and category information. Returns quotable passages of the shop\'s own pages with the URL each came from. It does not read products: send product questions to /search.',
				'parameters'  => array(
					array(
						'name'        => 'q',
						'in'          => 'query',
						'required'    => true,
						'description' => 'The question, as the shopper asked it.',
						'schema'      => array( 'type' => 'string' ),
						'example'     => 'how long does delivery take',
					),
					array(
						'name'        => 'limit',
						'in'          => 'query',
						'required'    => false,
						'description' => 'Maximum passages to return.',
						'schema'      => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => Caidel_Assistant_Client::MAX_PASSAGES,
							'default' => 6,
						),
					),
					$this->hints_parameter(),
				),
				'responses'   => array(
					'200' => array(
						'description' => 'Passages with their sources.',
						'content'     => array(
							'application/json' => array(
								'schema' => array( '$ref' => '#/components/schemas/AskResponse' ),
							),
						),
					),
					'503' => array(
						'description' => 'The assistant service is unreachable. Product search does not depend on it and still works.',
						'content'     => array(
							'application/json' => array(
								'schema' => array( '$ref' => '#/components/schemas/Error' ),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * The /advice operation.
	 *
	 * @return array
	 */
	private function advice_path() {
		return array(
			'get' => array(
				'operationId' => 'getAdvice',
				'summary'     => 'A written recommendation with reasons.',
				'description' => 'The shop\'s own assistant reads the catalogue and the shop pages, writes a short answer and picks products with one sentence each on why they fit. Price and stock are read live from WooCommerce rather than from the index. Pass the shopper\'s message unchanged and in their own language; the answer follows it. An empty product list and an empty summary are both valid answers, not errors.',
				'parameters'  => array(
					array(
						'name'        => 'q',
						'in'          => 'query',
						'required'    => true,
						'description' => 'What the shopper said, verbatim and untranslated.',
						'schema'      => array( 'type' => 'string' ),
						'example'     => 'fragrance-free moisturiser for sensitive skin',
					),
					array(
						'name'        => 'limit',
						'in'          => 'query',
						'required'    => false,
						'description' => 'Maximum products to recommend.',
						'schema'      => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => Caidel_Assistant_Client::MAX_PRODUCTS,
							'default' => 3,
						),
					),
					$this->hints_parameter(),
				),
				'responses'   => array(
					'200' => array(
						'description' => 'An answer and the products behind it.',
						'content'     => array(
							'application/json' => array(
								'schema' => array( '$ref' => '#/components/schemas/AdviceResponse' ),
							),
						),
					),
					'503' => array(
						'description' => 'The assistant service is unreachable. Product search does not depend on it and still works.',
						'content'     => array(
							'application/json' => array(
								'schema' => array( '$ref' => '#/components/schemas/Error' ),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * The /assist operation.
	 *
	 * @return array
	 */
	private function assist_path() {
		return array(
			'post' => array(
				'operationId' => 'assist',
				'summary'     => 'A conversation with the shop assistant.',
				'description' => 'Everything /advice does, plus the two things a conversation needs and a recommendation does not: the turns that came before, and the page the shopper is on, so that "is this right for me?" is answered about the product they are looking at. It also answers questions about the shop itself — delivery, returns, terms — which /advice does not attempt. Nothing is stored: send the history back on each turn, and it is never written down at either end.',
				'requestBody' => array(
					'required' => true,
					'content'  => array(
						'application/json' => array(
							'schema' => array(
								'type'       => 'object',
								'required'   => array( 'message' ),
								'properties' => array(
									'message' => array(
										'type'        => 'string',
										'description' => 'What the shopper just said, verbatim.',
									),
									'history' => array(
										'type'        => 'array',
										'description' => 'Earlier turns, oldest first.',
										'items'       => array(
											'type'       => 'object',
											'properties' => array(
												'role'    => array(
													'type' => 'string',
													'enum' => array( 'user', 'assistant' ),
												),
												'content' => array( 'type' => 'string' ),
											),
										),
									),
									'page'    => array(
										'type'        => 'object',
										'description' => 'Where the shopper is standing: product_id, title, url.',
									),
									'limit'   => array(
										'type'    => 'integer',
										'minimum' => 1,
										'maximum' => Caidel_Assistant_Client::MAX_PRODUCTS,
										'default' => 3,
									),
								),
							),
						),
					),
				),
				'responses'   => array(
					'200' => array(
						'description' => 'The assistant\'s answer, in the same shape /advice returns.',
						'content'     => array(
							'application/json' => array(
								'schema' => array( '$ref' => '#/components/schemas/AdviceResponse' ),
							),
						),
					),
					'503' => array(
						'description' => 'The assistant service is unreachable. Product search does not depend on it and still works.',
						'content'     => array(
							'application/json' => array(
								'schema' => array( '$ref' => '#/components/schemas/Error' ),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Schema of the pointer block.
	 *
	 * @return array
	 */
	private function hints_schema() {
		return array(
			'type'        => 'object',
			'description' => 'Where the rest of this API lives.',
			'properties'  => array(
				'docs'      => array( 'type' => 'string' ),
				'mcp'       => array( 'type' => 'string' ),
				'products'  => array( 'type' => 'string' ),
				'ask'       => array( 'type' => 'string' ),
				'advice'    => array( 'type' => 'string' ),
				'max_limit' => array( 'type' => 'integer' ),
			),
		);
	}

	/**
	 * Schema of a WordPress REST error.
	 *
	 * @return array
	 */
	private function error_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'code'    => array( 'type' => 'string' ),
				'message' => array( 'type' => 'string' ),
				'data'    => array(
					'type'       => 'object',
					'properties' => array( 'status' => array( 'type' => 'integer' ) ),
				),
			),
		);
	}
}
