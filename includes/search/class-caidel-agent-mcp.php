<?php
/**
 * An MCP server for the catalogue, over Streamable HTTP.
 *
 * The REST endpoint is for an agent that has to be told an API exists. MCP is for
 * one that binds to the store as a tool: it asks what the store can do, gets back
 * typed tools with schemas, and calls them. That is the difference between guessing
 * a URL and knowing the shape of the answer before making the request.
 *
 * POST /wp-json/caidel/v1/mcp
 *
 * Stateless: any node behind a load balancer can answer any request, which is the only
 * sane choice inside shared WordPress hosting. Server initiated streams are not
 * offered, so GET is 405.
 *
 * A session id *is* issued at initialize, and that does not change the above. Nothing
 * is stored, validated or expired: the id is an opaque label the client carries back,
 * and a request arriving at a different node with a session that node never issued is
 * answered exactly the same way. It buys one thing — analytics can tell that six tool
 * calls were one conversation rather than six shoppers — and it buys it without the
 * server having to remember anybody. Because it is never trusted, it is never a
 * credential, and a client that drops it simply goes uncounted.
 *
 * @see Caidel_Analytics_Session::from_header() for what happens to the value.
 *
 * Tool calls are answered from Caidel_Agent_Rest, so the tool result and the JSON
 * endpoint can never disagree.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serves the MCP endpoint.
 */
final class Caidel_Agent_Mcp {

	/**
	 * Protocol revision this server implements.
	 */
	const PROTOCOL_VERSION = '2025-06-18';

	/**
	 * Revisions this server will speak if a client asks for one of them.
	 */
	const SUPPORTED_PROTOCOLS = array( '2025-06-18', '2025-03-26', '2024-11-05' );

	/**
	 * Server identity reported at initialize.
	 */
	const SERVER_NAME = 'caidel-woocommerce';

	/**
	 * Payload builders.
	 *
	 * @var Caidel_Agent_Rest
	 */
	private $rest;

	/**
	 * Assistant payload builders.
	 *
	 * @var Caidel_Agent_Assistant
	 */
	private $assistant;

	/**
	 * Session id minted for this initialize, if one was.
	 *
	 * Lives for the length of one request and is never persisted: see the file
	 * docblock for why that is enough.
	 *
	 * @var string
	 */
	private $issued_session = '';

	/**
	 * Protocol revision agreed for this request.
	 *
	 * @var string
	 */
	private $protocol_version = '';

	/**
	 * Constructor.
	 *
	 * @param Caidel_Agent_Rest      $rest      Catalogue payload builders.
	 * @param Caidel_Agent_Assistant $assistant Assistant payload builders.
	 */
	public function __construct( Caidel_Agent_Rest $rest, Caidel_Agent_Assistant $assistant ) {
		$this->rest      = $rest;
		$this->assistant = $assistant;
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_allowed_cors_headers', array( $this, 'allow_cors_headers' ) );
		add_filter( 'rest_exposed_cors_headers', array( $this, 'expose_cors_headers' ) );
	}

	/**
	 * Register the route.
	 */
	public function register_routes() {
		register_rest_route(
			Caidel_Agent_Endpoints::NAMESPACE_V1,
			'/mcp',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'handle_post' ),
					// Public for the same reason the search endpoint is: this exposes
					// only what any visitor can already read on the storefront.
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_get' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Let a browser based client send the protocol headers.
	 *
	 * `X-Caidel-Session` is not an MCP header and belongs to the JSON endpoints,
	 * but this filter is global to the REST API and is the only place the plugin
	 * touches CORS, so it is declared here rather than in a second filter that
	 * would be easy to miss when this list changes.
	 *
	 * @param array $headers Allowed request headers.
	 * @return array
	 */
	public function allow_cors_headers( $headers ) {
		$headers[] = 'MCP-Protocol-Version';
		$headers[] = 'Mcp-Session-Id';
		$headers[] = 'Last-Event-ID';
		$headers[] = 'X-Caidel-Session';

		return $headers;
	}

	/**
	 * Let a browser based client read the protocol headers back.
	 *
	 * @param array $headers Exposed response headers.
	 * @return array
	 */
	public function expose_cors_headers( $headers ) {
		$headers[] = 'MCP-Protocol-Version';
		$headers[] = 'Mcp-Session-Id';

		return $headers;
	}

	/**
	 * Answer a GET.
	 *
	 * This server never pushes messages, so there is no stream to open.
	 *
	 * @return WP_REST_Response
	 */
	public function handle_get() {
		$response = new WP_REST_Response(
			$this->error_body( null, -32000, 'This MCP server does not offer server initiated streams. POST JSON-RPC messages instead.' ),
			405
		);

		$response->header( 'Allow', 'POST' );

		return $response;
	}

	/**
	 * Answer a POST carrying one JSON-RPC message.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_post( $request ) {
		$message = $request->get_json_params();

		if ( ! is_array( $message ) ) {
			return $this->reply( $this->error_body( null, -32700, 'Parse error: the body must be a JSON-RPC message.' ), 400 );
		}

		// Batching was removed from the protocol in the 2025-06-18 revision.
		if ( isset( $message[0] ) ) {
			return $this->reply( $this->error_body( null, -32600, 'Batched requests are not supported. Send one message per request.' ), 400 );
		}

		$id     = isset( $message['id'] ) ? $message['id'] : null;
		$method = isset( $message['method'] ) ? (string) $message['method'] : '';
		$params = isset( $message['params'] ) && is_array( $message['params'] ) ? $message['params'] : array();

		// A notification carries no id and expects no body, only an acknowledgement.
		if ( null === $id ) {
			return $this->reply( null, 202 );
		}

		switch ( $method ) {
			case 'initialize':
				return $this->reply( $this->result_body( $id, $this->initialize( $params ) ) );

			case 'ping':
				return $this->reply( $this->result_body( $id, new stdClass() ) );

			case 'tools/list':
				return $this->reply( $this->result_body( $id, array( 'tools' => $this->tools() ) ) );

			case 'tools/call':
				return $this->call_tool( $id, $params );

			default:
				return $this->reply( $this->error_body( $id, -32601, 'Unknown method: ' . $method ) );
		}
	}

	/**
	 * The initialize result.
	 *
	 * @param array $params Client parameters.
	 * @return array
	 */
	private function initialize( array $params ) {
		$requested = isset( $params['protocolVersion'] ) ? (string) $params['protocolVersion'] : '';
		$version   = in_array( $requested, self::SUPPORTED_PROTOCOLS, true ) ? $requested : self::PROTOCOL_VERSION;

		$this->protocol_version = $version;

		// Only minted here, and only when the client did not bring one of its own:
		// a client that already has a session is mid-conversation, and replacing its
		// id would split that conversation in two.
		if ( empty( $_SERVER['HTTP_MCP_SESSION_ID'] ) ) {
			$this->issued_session = Caidel_Analytics_Session::mint();
		}

		return array(
			'protocolVersion' => $version,
			'capabilities'    => array(
				'tools' => array( 'listChanged' => false ),
			),
			'serverInfo'      => array(
				'name'    => self::SERVER_NAME,
				'title'   => Caidel_Agent_Formatter::text( get_bloginfo( 'name' ) ),
				'version' => Caidel_Plugin::VERSION,
			),
			'instructions'    => $this->instructions(),
		);
	}

	/**
	 * How an agent should use this store.
	 *
	 * @return string
	 */
	private function instructions() {
		$lines = array(
			'Catalogue of ' . Caidel_Agent_Endpoints::store_summary() . '.',
			'',
		);

		if ( $this->assistant->is_enabled() ) {
			$lines = array_merge(
				$lines,
				array(
					'Start with recommend_products when a shopper describes what they want,',
					'and ask_shop when they ask about the shop itself. Both answer in this',
					'shop\'s own words and hand you the evidence with the answer — the catalogue',
					'text a reason was written from, and the pages it drew on, with URLs. You do',
					'not have to reconstruct the reasoning from product pages, and a claim you',
					'repeat from them is one the shop stands behind.',
					'',
					'search_products is for the work only it can do: enumerating, filtering, and',
					'being certain that nothing else qualifies.',
					'',
				)
			);
		} else {
			$lines = array_merge(
				$lines,
				array(
					'Call search_products with the shopper\'s request in plain language, not as',
					'keywords: the query is answered by a retrieval model.',
					'',
				)
			);
		}

		$lines = array_merge(
			$lines,
			array(
				'Put hard constraints in the arguments, not in the query text. A budget, a',
				'"fragrance free" requirement or "no coconut" passed as prose is ranked',
				'against, not applied — a negation in the text is the single most likely',
				'thing to come back wrong. Use max_price, in_stock, attributes and exclude.',
				'',
				'Always link the shopper to the product `url`. Prices are decimal strings in ' . ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'the store currency' ) . '.',
			)
		);

		// This lands in an agent's system context, so it is introduced as the
		// shop's request rather than pasted as if it were ours.
		$request = class_exists( 'Caidel_Agent_Discovery' ) ? Caidel_Agent_Discovery::shop_request() : '';

		if ( '' !== $request ) {
			$lines[] = '';
			$lines[] = 'This shop asks of you: ' . $request;
		}

		// The shop's own words for what shoppers ask — confirmed by the
		// merchant, so an agent asks in terms the shop understands.
		$vocabulary = class_exists( 'Caidel_Agent_Discovery' ) ? Caidel_Agent_Discovery::vocabulary_lines() : array();

		if ( $vocabulary ) {
			$lines[] = '';
			$lines[] = 'What shoppers say, and what this shop calls it (search understands both; name the shop\'s term): '
				. implode( '; ', array_map( static fn( $line ) => ltrim( $line, '- ' ), array_slice( $vocabulary, 0, 8 ) ) ) . '.';
		}

		return implode(
			"\n",
			$lines
		);
	}

	/**
	 * The tool list.
	 *
	 * @return array
	 */
	private function tools() {
		$read_only = array(
			'readOnlyHint'    => true,
			'destructiveHint' => false,
			'idempotentHint'  => true,
			'openWorldHint'   => false,
		);

		$tools = array();

		/*
		 * The assistant tools are listed first, and the order is the argument. A
		 * model picks from this list roughly in the order it reads it, and an
		 * earlier version put search at the top: agents took it, rebuilt the
		 * reasoning from product pages themselves, and reached conclusions this
		 * shop could not stand behind. What answers with the shop's own evidence
		 * goes first; what enumerates the catalogue comes after.
		 */
		if ( $this->assistant->is_enabled() ) {
			$tools[] = array(
				'name'         => 'recommend_products',
				'title'        => 'Recommend, with reasons and evidence',
				'description'  => 'Reach for this first when a shopper describes what they want. The shop\'s own assistant reads the catalogue and the shop\'s published pages, and returns products with a written reason for each — plus what that reason was written from: `evidence` is the catalogue text it had, `matched_on` is what put the product there, `sources` are the shop pages it drew on with URLs. Every claim is checkable without another call. What the shopper must avoid is applied through bundles and ingredient aliases, and anything recommended that still carries one is flagged `contains`. Pass their message unchanged, in their own language. An empty product list is a valid answer. When summary is empty the model did not answer in time: each reason is then raw catalogue text, so use it as evidence and write the recommendation yourself.',
				'inputSchema'  => array(
					'type'       => 'object',
					'properties' => array(
						'message' => array(
							'type'        => 'string',
							'description' => 'What the shopper said, verbatim and untranslated.',
						),
						'limit'   => array(
							'type'        => 'integer',
							'description' => 'Maximum products to recommend.',
							'minimum'     => 1,
							'maximum'     => Caidel_Assistant_Client::MAX_PRODUCTS,
							'default'     => 3,
						),
					),
					'required'   => array( 'message' ),
				),
				'outputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'query'    => array( 'type' => 'string' ),
						'summary'  => array( 'type' => 'string' ),
						'count'    => array( 'type' => 'integer' ),
						'products' => array(
							'type'  => 'array',
							'items' => Caidel_Agent_Formatter::schema( true ),
						),
					),
				),
				'annotations'  => $read_only,
			);

			$tools[] = array(
				'name'         => 'ask_shop',
				'title'        => 'Ask about the shop',
				'description'  => 'The only tool that answers questions about the shop rather than the catalogue: delivery times, returns, refunds, payment, sizing guides, brand and category information. Returns quotable passages from the shop\'s own pages, each with the URL to cite. search_products cannot answer these and will not try.',
				'inputSchema'  => array(
					'type'       => 'object',
					'properties' => array(
						'question' => array(
							'type'        => 'string',
							'description' => 'The shopper\'s question, as they asked it.',
						),
						'limit'    => array(
							'type'        => 'integer',
							'description' => 'Maximum passages to return.',
							'minimum'     => 1,
							'maximum'     => Caidel_Assistant_Client::MAX_PASSAGES,
							'default'     => 6,
						),
					),
					'required'   => array( 'question' ),
				),
				'outputSchema' => array(
					'type'       => 'object',
					'properties' => array(
						'query'    => array( 'type' => 'string' ),
						'count'    => array( 'type' => 'integer' ),
						'passages' => array( 'type' => 'array' ),
						'sources'  => array( 'type' => 'array' ),
					),
				),
				'annotations'  => $read_only,
			);
		}

		$tools[] = array(
			'name'         => 'search_products',
			'title'        => 'Search the catalogue',
			'description'  => 'Ranked products with everything known about each: description, specifications, per-variation price and stock, and recent review text. Use it when you need to enumerate or to be certain — "nothing else in this shop qualifies" is a claim only a filter over the whole catalogue can make. It does not reason for you and it does not read the shop\'s pages; recommend_products does both.',
			'inputSchema'  => array(
				'type'       => 'object',
				'properties' => array(
					'query'      => array(
						'type'        => 'string',
						'description' => 'What the shopper is looking for, in plain language. Describe the need, not keywords.',
					),
					'limit'      => array(
						'type'        => 'integer',
						'description' => 'Maximum products to return. Capped at ' . Caidel_Agent_Endpoints::DETAIL_LIMIT . ' for full records.',
						'minimum'     => 1,
						'maximum'     => Caidel_Agent_Endpoints::MAX_LIMIT,
						'default'     => 10,
					),
					'detail'     => array(
						'type'        => 'string',
						'description' => 'full returns complete records. summary returns name, price, stock and categories only, for when you just want a shortlist.',
						'enum'        => array( 'full', 'summary' ),
						'default'     => 'full',
					),
					'min_price'  => array(
						'type'        => 'number',
						'description' => 'Only products priced at or above this.',
					),
					'max_price'  => array(
						'type'        => 'number',
						'description' => 'Only products priced at or below this. State a budget here rather than in the query text.',
					),
					'in_stock'   => array(
						'type'        => 'boolean',
						'description' => 'Only products that can be bought right now.',
					),
					'attributes' => array(
						'type'                 => 'object',
						'description'          => 'Required attributes, exactly as they appear in a product record, for example {"Certification": "Fragrance-Free", "Size": "30ml,50ml"}. All keys must match; comma separated values are alternatives.',
						'additionalProperties' => array( 'type' => 'string' ),
					),
					'exclude'    => array(
						'type'        => 'string',
						'description' => 'Comma separated terms that must not appear anywhere in a product\'s name, description, ingredients or attributes. Use this for allergens and hard vetoes — "no coconut" in the query text is ranked against, not applied. Known ingredient aliases and bundled products are included.',
					),
				),
				'required'   => array( 'query' ),
			),
			'outputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'query'    => array( 'type' => 'string' ),
					'source'   => array( 'type' => 'string' ),
					'count'    => array( 'type' => 'integer' ),
					'products' => array(
						'type'  => 'array',
						'items' => Caidel_Agent_Formatter::schema( true ),
					),
					'filters'  => array( 'type' => 'object' ),
				),
			),
			'annotations'  => $read_only,
		);

		$tools[] = array(
			'name'         => 'get_products',
			'title'        => 'Get several products',
			'description'  => 'Full records for up to ' . Caidel_Agent_Endpoints::BATCH_LIMIT . ' products in one call. Use this on a shortlist instead of calling get_product repeatedly.',
			'inputSchema'  => array(
				'type'       => 'object',
				'properties' => array(
					'references' => array(
						'type'        => 'array',
						'description' => 'Product IDs or SKUs.',
						'items'       => array( 'type' => 'string' ),
						'maxItems'    => Caidel_Agent_Endpoints::BATCH_LIMIT,
					),
				),
				'required'   => array( 'references' ),
			),
			'outputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'count'    => array( 'type' => 'integer' ),
					'products' => array(
						'type'  => 'array',
						'items' => Caidel_Agent_Formatter::schema( true ),
					),
					'missing'  => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
			),
			'annotations'  => $read_only,
		);

		$tools[] = array(
			'name'         => 'get_product',
			'title'        => 'Get one product',
			'description'  => 'Everything known about one product: full description, images, dimensions, recent reviews and, for variable products, each variation with its own price and stock. Takes the id from a search result, or a SKU.',
			'inputSchema'  => array(
				'type'       => 'object',
				'properties' => array(
					'reference' => array(
						'type'        => 'string',
						'description' => 'Numeric product ID, or the SKU.',
					),
				),
				'required'   => array( 'reference' ),
			),
			'outputSchema' => array(
				'type'       => 'object',
				'properties' => array(
					'product' => Caidel_Agent_Formatter::schema( true ),
				),
			),
			'annotations'  => $read_only,
		);

		return $tools;
	}

	/**
	 * Run a tool.
	 *
	 * @param mixed $id     Request id.
	 * @param array $params Call parameters.
	 * @return WP_REST_Response
	 */
	private function call_tool( $id, array $params ) {
		$name      = isset( $params['name'] ) ? (string) $params['name'] : '';
		$arguments = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();

		/*
		 * Recorded before the dispatch rather than inside each branch. Every MCP
		 * call arrives as a POST to one URL, so without this there is no way to
		 * answer which tools an agent actually uses — and the answer to that is
		 * what says whether the assistant tools earn their place in tools/list.
		 *
		 * The tool payloads are built by calling Caidel_Agent_Rest's payload
		 * builders directly rather than its route handlers, so nothing here is
		 * counted twice on the REST surface.
		 *
		 * `'mcp.' . $name` rather than a lookup table: every tool name this server
		 * exposes (search_products, get_product, get_products, ask_shop,
		 * recommend_products) already matches an entry in ENDPOINT_SURFACE
		 * verbatim. A call for a tool that does not exist fails the record() check
		 * silently and is rejected below by the unknown-tool branch either way.
		 */
		$endpoint = 'mcp.' . $name;

		/*
		 * One id for the whole call, minted here and handed to everything below.
		 * The branches used to record a second `tool_call` of their own with a
		 * different id, so every lookup wrote two rows, the tool_calls metric
		 * counted double, and nothing could be gathered back into one interaction.
		 */
		$query_id = Caidel_Analytics_Recorder::new_query_id();

		Caidel_Analytics_Recorder::record_tool_call( $endpoint, array(), $query_id );

		if ( ! class_exists( 'WooCommerce' ) ) {
			return $this->reply( $this->result_body( $id, $this->tool_failure( 'This store has no catalogue available right now.' ) ) );
		}

		if ( 'search_products' === $name ) {
			$query = isset( $arguments['query'] ) ? trim( (string) $arguments['query'] ) : '';

			if ( '' === $query ) {
				return $this->reply( $this->error_body( $id, -32602, 'search_products requires a non-empty query.' ) );
			}

			// Hints are dropped: tools/list already described this surface, so the
			// pointer block would be tokens spent saying something known.
			$payload = $this->rest->search_payload(
				$query,
				array(
					'limit'    => isset( $arguments['limit'] ) ? (int) $arguments['limit'] : 10,
					'detail'   => isset( $arguments['detail'] ) ? (string) $arguments['detail'] : 'summary',
					'hints'    => false,
					'criteria' => Caidel_Agent_Criteria::from_params( $arguments ),
				)
			);

			$criteria = Caidel_Agent_Criteria::from_params( $arguments );

			Caidel_Analytics_Recorder::record_response(
				$endpoint,
				$query,
				Caidel_Analytics_Recorder::product_ids( $payload ),
				array(
					'query_id' => $query_id,
					'limit'    => isset( $arguments['limit'] ) ? (int) $arguments['limit'] : 10,
					'filters'  => $criteria->is_empty() ? null : $criteria->to_array(),
					'source'   => isset( $payload['source'] ) ? (string) $payload['source'] : '',
				)
			);

			return $this->reply(
				$this->result_body(
					$id,
					$this->tool_success( Caidel_Analytics_Attribution::tag_payload( $payload, $query_id, $endpoint ) )
				)
			);
		}

		if ( 'get_product' === $name ) {
			$reference = isset( $arguments['reference'] ) ? trim( (string) $arguments['reference'] ) : '';

			if ( '' === $reference ) {
				return $this->reply( $this->error_body( $id, -32602, 'get_product requires a product ID or SKU.' ) );
			}

			$payload = $this->rest->product_payload( $reference, false );

			Caidel_Analytics_Recorder::record_lookup(
				$endpoint,
				$reference,
				$query_id,
				array( 'found' => null !== $payload )
			);

			if ( is_array( $payload ) && ! empty( $payload['url'] ) ) {
				$payload['url'] = Caidel_Analytics_Attribution::tag_url( $payload['url'], $query_id, $endpoint );
			}

			if ( null === $payload ) {
				return $this->reply(
					$this->result_body( $id, $this->tool_failure( 'No published product matches "' . $reference . '". Use search_products to find one.' ) )
				);
			}

			return $this->reply( $this->result_body( $id, $this->tool_success( $payload ) ) );
		}

		if ( 'get_products' === $name ) {
			$references = isset( $arguments['references'] ) && is_array( $arguments['references'] ) ? $arguments['references'] : array();

			if ( ! $references ) {
				return $this->reply( $this->error_body( $id, -32602, 'get_products requires a non-empty references array.' ) );
			}

			Caidel_Analytics_Recorder::record_lookup(
				$endpoint,
				implode( ', ', array_map( 'strval', $references ) ),
				$query_id,
				array( 'asked_for' => count( $references ) )
			);

			return $this->reply(
				$this->result_body(
					$id,
					$this->tool_success(
						Caidel_Analytics_Attribution::tag_payload(
							$this->rest->products_payload( $references, false ),
							$query_id,
							$endpoint
						)
					)
				)
			);
		}

		if ( 'ask_shop' === $name || 'recommend_products' === $name ) {
			return $this->call_assistant( $id, $name, $arguments, $query_id );
		}

		return $this->reply( $this->error_body( $id, -32602, 'Unknown tool: ' . $name ) );
	}

	/**
	 * Run one of the assistant tools.
	 *
	 * @param mixed  $id        Request id.
	 * @param string $name      Tool name.
	 * @param array  $arguments Call arguments.
	 * @param string $query_id  Id shared with the tool_call already recorded.
	 * @return WP_REST_Response
	 */
	private function call_assistant( $id, $name, array $arguments, $query_id = '' ) {
		if ( ! $this->assistant->is_enabled() ) {
			return $this->reply( $this->error_body( $id, -32602, 'Unknown tool: ' . $name ) );
		}

		$ask      = 'ask_shop' === $name;
		$endpoint = 'mcp.' . $name;
		$key      = $ask ? 'question' : 'message';
		$text     = isset( $arguments[ $key ] ) ? trim( (string) $arguments[ $key ] ) : '';
		$limit    = isset( $arguments['limit'] ) ? (int) $arguments['limit'] : ( $ask ? 6 : 3 );

		if ( '' === $text ) {
			return $this->reply( $this->error_body( $id, -32602, $name . ' requires a non-empty ' . $key . '.' ) );
		}

		$payload = $ask
			? $this->assistant->ask_payload( $text, $limit, false )
			: $this->assistant->advice_payload( $text, $limit, false );

		if ( $ask ) {
			// A shop question, not a catalogue one. Counting an empty product list
			// here as a failed search would fill the zero-results report with
			// delivery and returns questions, which it answers correctly.
			Caidel_Analytics_Recorder::record(
				'query',
				$endpoint,
				array(
					'query_id' => $query_id,
					'payload'  => array(
						'q'      => $text,
						'kind'   => 'knowledge',
						'answer' => Caidel_Agent_Assistant::answer_record( $payload ),
					),
				)
			);
		} else {
			Caidel_Analytics_Recorder::record_response(
				$endpoint,
				$text,
				is_wp_error( $payload ) ? array() : Caidel_Analytics_Recorder::product_ids( $payload ),
				array(
					'query_id'    => $query_id,
					'unavailable' => is_wp_error( $payload ),
					'fallback'    => ! is_wp_error( $payload ) && empty( $payload['summary'] ),
				)
			);
		}

		// A service outage is a tool level failure: the model should be told so it
		// can fall back to search_products rather than the client raising.
		if ( is_wp_error( $payload ) ) {
			return $this->reply( $this->result_body( $id, $this->tool_failure( $payload->get_error_message() ) ) );
		}

		return $this->reply(
			$this->result_body(
				$id,
				$this->tool_success( Caidel_Analytics_Attribution::tag_payload( $payload, $query_id, $endpoint ) )
			)
		);
	}

	/**
	 * A successful tool result.
	 *
	 * The payload is sent twice on purpose: as structured content for a client that
	 * reads the output schema, and as text for one that does not.
	 *
	 * @param array $payload Tool payload.
	 * @return array
	 */
	private function tool_success( array $payload ) {
		return array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				),
			),
			'structuredContent' => $payload,
			'isError'           => false,
		);
	}

	/**
	 * A tool level failure.
	 *
	 * Reported inside the result rather than as a JSON-RPC error, so the model sees
	 * what went wrong and can choose another call instead of the client raising.
	 *
	 * @param string $message Explanation for the model.
	 * @return array
	 */
	private function tool_failure( $message ) {
		return array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => $message,
				),
			),
			'isError' => true,
		);
	}

	/**
	 * A JSON-RPC result envelope.
	 *
	 * @param mixed $id     Request id.
	 * @param mixed $result Result payload.
	 * @return array
	 */
	private function result_body( $id, $result ) {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => $result,
		);
	}

	/**
	 * A JSON-RPC error envelope.
	 *
	 * @param mixed  $id      Request id, null when unknown.
	 * @param int    $code    JSON-RPC error code.
	 * @param string $message Error message.
	 * @return array
	 */
	private function error_body( $id, $code, $message ) {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => array(
				'code'    => $code,
				'message' => $message,
			),
		);
	}

	/**
	 * Send a message.
	 *
	 * @param array|null $body   Response body.
	 * @param int        $status HTTP status.
	 * @return WP_REST_Response
	 */
	private function reply( $body, $status = 200 ) {
		$response = new WP_REST_Response( $body, $status );

		$response->header( 'MCP-Protocol-Version', $this->protocol_version() );
		$response->header( 'Cache-Control', 'no-store' );

		// The specification returns the session only at initialize; afterwards the
		// client is the one carrying it.
		if ( '' !== $this->issued_session ) {
			$response->header( 'Mcp-Session-Id', $this->issued_session );
		}

		return $response;
	}

	/**
	 * The protocol revision this response speaks.
	 *
	 * Answering with the constant regardless of what was negotiated told a client
	 * that asked for an older revision, and was granted it, that it had been given
	 * the newest one. On requests after initialize the client restates the version
	 * in a header, which is the only record of the negotiation that survives — this
	 * server keeps no state between requests.
	 *
	 * @return string
	 */
	private function protocol_version() {
		if ( '' !== $this->protocol_version ) {
			return $this->protocol_version;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared against a closed list.
		$declared = isset( $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ) ) : '';

		return in_array( $declared, self::SUPPORTED_PROTOCOLS, true ) ? $declared : self::PROTOCOL_VERSION;
	}
}
