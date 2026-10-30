<?php
/**
 * Writing events down.
 *
 * One entry point, so there is one place where consent is checked, one place
 * where a query id is minted and one place that knows the table's shape. Every
 * surface — storefront search, the advice block, the chat, the REST API, the MCP
 * server, WooCommerce's cart and order hooks — calls `record()` and nothing else.
 *
 * ## Two dimensions, not one
 *
 * `channel` used to be one column trying to answer two questions: was a human
 * looking at a rendered page, and which specific door did they use. That put
 * every REST route behind `rest_api` and every MCP tool behind `mcp`, which is
 * the one thing the plugin could not tell a merchant: whether their agent
 * traffic is `/search` or `/advice` or someone polling `/product` by SKU.
 *
 * So there are two columns. `surface` is `browser`, `api` or `none` — three
 * values, never more, because it is a structural fact about the caller, not a
 * label anyone chooses per request. `endpoint` is the specific door, and
 * `ENDPOINT_SURFACE` is the single map that says which surface each one belongs
 * to — so a caller states the endpoint and the surface follows, and there is no
 * way to record a pair that contradicts itself.
 *
 * Nothing here is allowed to break a page. A shopper searching for shampoo must
 * not see an error because an analytics insert failed, so the write is best
 * effort and its failure is invisible to them. The cost of that choice is that a
 * broken table loses events silently, which is why the dashboard checks the
 * schema rather than inferring health from row counts.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records analytics events into the shop's own tables.
 */
final class Caidel_Analytics_Recorder {

	/**
	 * Events this recorder accepts.
	 *
	 * A closed list, checked on write. A typo in a channel name somewhere in the
	 * plugin would otherwise become a silent hole in a metric that nobody notices
	 * until the number looks wrong months later.
	 */
	const EVENTS = array(
		'query',
		'response',
		'no_results',
		'impression',
		'click',
		'add_to_cart',
		'order',
		'refine',
		'chat_turn',
		'tool_call',
	);

	/**
	 * Every endpoint this recorder accepts, mapped to the surface it belongs to.
	 *
	 * A closed list, checked on write, for the same reason EVENTS is: a typo
	 * here is a silent hole in the data viewer, not an error anyone sees.
	 *
	 * The browser-side four are what `channel` used to hold outright. The api
	 * side is `channel`'s old `rest_api` and `mcp` values, split open into the
	 * actual route or tool — which is the entire point of this table existing.
	 *
	 * Append only, and always immediately before `unattributed`.
	 * Caidel_Analytics_Attribution builds its token codec from this array's key
	 * order, and a signed token already on a link somewhere decodes by position —
	 * inserting a key in the middle or removing one would silently relabel every
	 * token minted before the change.
	 */
	const ENDPOINT_SURFACE = array(
		'storefront_search'      => 'on_site',
		'advice_block'           => 'on_site',
		'chat'                   => 'on_site',
		'native_search'          => 'on_site',
		// WooCommerce's own Store API and WordPress' own REST product search,
		// intercepted and served CAIDEL's ranking rather than native keyword
		// matching. A different door from caidel/v1/search: it is reached by a
		// caller that does not know CAIDEL exists, using a URL this plugin does
		// not control the shape of.
		'rest.store_api'         => 'api',
		'rest.wp_rest'           => 'api',
		'rest.search'            => 'api',
		'rest.product'           => 'api',
		'rest.products'          => 'api',
		'rest.advice'            => 'api',
		'rest.ask'               => 'api',
		'rest.assist'            => 'api',
		'mcp.search_products'    => 'api',
		'mcp.get_product'        => 'api',
		'mcp.get_products'       => 'api',
		'mcp.ask_shop'           => 'api',
		'mcp.recommend_products' => 'api',
		// Commerce that CAIDEL cannot claim: a cart addition or an order for a
		// product we never put in front of this shopper. Recorded rather than
		// dropped, because "how much of the shop's trade goes through CAIDEL" is
		// only answerable if the other side of it is counted too — and filing it
		// under a real endpoint would credit that endpoint with other people's
		// work. Surface `none`: it did not come through a door of ours at all.
		'unattributed'           => 'none',
	);

	/**
	 * Whether the schema check has already run this request.
	 *
	 * @var bool|null
	 */
	private static $installed = null;

	/**
	 * A new query id, grouping a query with everything that follows from it.
	 *
	 * @return string
	 */
	public static function new_query_id() {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Which endpoint a REST request should be recorded against.
	 *
	 * The advice block and the chat call the same routes an agent calls, so the
	 * route alone cannot tell them apart. Our own JavaScript says who it is in a
	 * header; anything that does not send it is recorded under `$api_endpoint`,
	 * the route actually reached.
	 *
	 * A header rather than a query parameter for two reasons: parameters are
	 * registered in the route schema and would appear in the published OpenAPI
	 * document, advertising a knob no agent should think about; and a header
	 * keeps the public contract exactly as it is.
	 *
	 * This is self-declared and therefore a hint, not proof. Nothing depends on
	 * it being truthful — there is no incentive to lie and no access it grants —
	 * and crawlers are separated by client type regardless of what they claim.
	 *
	 * @param string $api_endpoint The `rest.*` endpoint this route is, used when
	 *                             the header is absent or unrecognised.
	 * @return string
	 */
	public static function endpoint_from_request( $api_endpoint ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared against a closed list below.
		$declared = isset( $_SERVER['HTTP_X_CAIDEL_SURFACE'] ) ? strtolower( trim( (string) wp_unslash( $_SERVER['HTTP_X_CAIDEL_SURFACE'] ) ) ) : '';

		return in_array( $declared, array( 'advice_block', 'chat' ), true ) ? $declared : $api_endpoint;
	}

	/**
	 * Product ids from a response payload, in the order they were returned.
	 *
	 * @param array $payload A payload with a `products` list.
	 * @return array
	 */
	public static function product_ids( $payload ) {
		if ( ! is_array( $payload ) || empty( $payload['products'] ) || ! is_array( $payload['products'] ) ) {
			return array();
		}

		$ids = array();

		foreach ( $payload['products'] as $product ) {
			if ( is_array( $product ) && ! empty( $product['id'] ) ) {
				$ids[] = absint( $product['id'] );
			}
		}

		return $ids;
	}

	/**
	 * Record that an endpoint was called, independent of whether it returned a
	 * list of products.
	 *
	 * Exists because "which endpoints are being used" would otherwise be
	 * unanswerable for a product lookup, which produces no query to count.
	 *
	 * @param string $endpoint One of self::ENDPOINT_SURFACE.
	 * @param array  $payload  Optional extra context.
	 * @param string $query_id Optional query id, so links handed out by a lookup
	 *                         are attributable to the call that produced them.
	 */
	public static function record_tool_call( $endpoint, array $payload = array(), $query_id = '' ) {
		self::record(
			'tool_call',
			$endpoint,
			array(
				'query_id' => $query_id,
				'payload'  => $payload,
			)
		);
	}

	/**
	 * Record a fetch of a product the caller already knew about.
	 *
	 * Deliberately *not* a `query` event, which is what makes it a sub-event of
	 * the session rather than a row of its own in the Query Viewer. An agent
	 * pulling a SKU it already has is not somebody asking the shop a question,
	 * and mixing the two would bury the questions — it would also put SKUs into
	 * the Overview's "what people searched for" list, which reads as nonsense.
	 *
	 * The reference is stored so the expansion can say *which* product was
	 * fetched rather than only that something was.
	 *
	 * @param string $endpoint  One of self::ENDPOINT_SURFACE.
	 * @param string $reference The SKU or id asked for.
	 * @param string $query_id  Id shared with the rest of this call.
	 * @param array  $payload   Optional extra context.
	 */
	public static function record_lookup( $endpoint, $reference, $query_id, array $payload = array() ) {
		self::record_tool_call(
			$endpoint,
			array_merge(
				array( 'reference' => mb_substr( trim( (string) $reference ), 0, 120 ) ),
				$payload
			),
			$query_id
		);
	}

	/**
	 * Record one event.
	 *
	 * @param string $event    One of self::EVENTS.
	 * @param string $endpoint One of self::ENDPOINT_SURFACE. Its surface is
	 *                         looked up, not supplied — see the class docblock.
	 * @param array  $args     Optional query_id, product_id, position, payload.
	 * @return bool Whether a row was written.
	 */
	public static function record( $event, $endpoint, array $args = array() ) {
		if ( ! Caidel_Analytics_Session::is_recording() ) {
			return false;
		}

		if ( ! in_array( $event, self::EVENTS, true ) || ! isset( self::ENDPOINT_SURFACE[ $endpoint ] ) ) {
			return false;
		}

		if ( ! self::table_ready() ) {
			return false;
		}

		$surface    = self::ENDPOINT_SURFACE[ $endpoint ];
		$session_id = isset( $args['session_id'] )
			? Caidel_Analytics_Session::normalise( $args['session_id'] )
			: Caidel_Analytics_Session::id();

		$now = microtime( true );

		// Normally derived from the surface and the user agent. Overridable
		// because a landing click is a browser following an agent's link: the
		// endpoint that minted the link is the agent's, the visitor is not.
		$visitor = isset( $args['visitor'] )
			? array(
				'visitor'      => (string) $args['visitor'],
				'visitor_name' => isset( $args['visitor_name'] ) ? (string) $args['visitor_name'] : '',
			)
			: Caidel_Analytics_Session::visitor( $surface );

		$row = array(
			'event_uid'    => bin2hex( random_bytes( 16 ) ),
			'occurred_at'  => gmdate( 'Y-m-d H:i:s', (int) $now ),
			'occurred_ms'  => (int) round( ( $now - floor( $now ) ) * 1000 ),
			'session_id'   => $session_id,
			'surface'      => $surface,
			'endpoint'     => $endpoint,
			'event'        => $event,
			'query_id'     => isset( $args['query_id'] ) ? substr( preg_replace( '/[^0-9a-f]/', '', (string) $args['query_id'] ), 0, 32 ) : '',
			'product_id'   => isset( $args['product_id'] ) ? absint( $args['product_id'] ) : 0,
			'position'     => isset( $args['position'] ) ? absint( $args['position'] ) : 0,
			'bucket'       => Caidel_Analytics_Session::bucket( $session_id ),
			'visitor'      => $visitor['visitor'],
			'visitor_name' => $visitor['visitor_name'],
			'shipped'      => 0,
			'payload'      => self::encode_payload( isset( $args['payload'] ) ? $args['payload'] : array() ),
		);

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Analytics writes go to our own table and must not be cached.
		$written = $wpdb->insert(
			Caidel_Analytics_Store::events_table(),
			$row,
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%s' )
		);

		return false !== $written;
	}

	/**
	 * Record a query and everything it put in front of the caller, together.
	 *
	 * Impressions are written for every product shown, not only the ones clicked.
	 * None of the merchant-facing rates needs them — click-through is counted per
	 * response, not per product — and they are by far the highest-volume event
	 * here. They are recorded because the products a shopper was shown and passed
	 * over are the only evidence of what they rejected, and a model trained
	 * without that learns to recognise plausible products rather than to tell
	 * them apart.
	 *
	 * `impressions => false` records the query and its outcome but leaves the
	 * impressions to the caller. The storefront needs that: the candidate set is
	 * known when the query is intercepted, but what a shopper is *shown* is only
	 * settled after filters, sorting and pagination have run. The products list
	 * is still required in that case — it is what distinguishes a search that
	 * found nothing from one that found plenty.
	 *
	 * @param string $endpoint One of self::ENDPOINT_SURFACE.
	 * @param string $query    The shopper's words.
	 * @param array  $products Product ids in the order they were shown.
	 * @param array  $context  Optional latency_ms, fallback, matched_on, limit, via, impressions.
	 * @return string The query id, or an empty string when nothing was recorded.
	 */
	public static function record_response( $endpoint, $query, array $products, array $context = array() ) {
		if ( ! Caidel_Analytics_Session::is_recording() ) {
			return '';
		}

		/*
		 * A caller may supply the id so that everything one interaction produced
		 * shares it — the `tool_call` recorded before the work started, the query,
		 * the response, its impressions, and the links tagged in the answer. When
		 * they did not share it, the Query Viewer could not gather an interaction
		 * back together, which is the whole basis of its one-row-per-query grain.
		 */
		$query_id = isset( $context['query_id'] ) && '' !== $context['query_id']
			? (string) $context['query_id']
			: self::new_query_id();
		$matched  = isset( $context['matched_on'] ) && is_array( $context['matched_on'] ) ? $context['matched_on'] : array();

		/*
		 * A closed list, so a caller cannot quietly widen what gets stored by
		 * passing an extra key. `latency_ms` and `tool` used to be here and were
		 * removed: no caller ever passed either, and a whitelist entry nothing
		 * writes reads like a field that exists.
		 *
		 * `filters` is what an agent asked to constrain the search by — price
		 * bounds, attributes, allergens to exclude. It was being echoed straight
		 * back in the API response and then dropped on the floor, which made
		 * "what are agents actually asking for" unanswerable.
		 */
		$payload = array_merge(
			array( 'q' => (string) $query ),
			array_intersect_key(
				$context,
				array_flip( array( 'fallback', 'limit', 'via', 'unavailable', 'filters', 'source', 'kind', 'reference', 'answer', 'preferred', 'steered' ) )
			)
		);

		self::record(
			'query',
			$endpoint,
			array(
				'query_id' => $query_id,
				'payload'  => $payload,
			)
		);

		if ( empty( $products ) ) {
			/*
			 * `conversational` marks a turn that was not necessarily asking for
			 * products at all. "Do you ship to Belgium" returning none is a correct
			 * answer, not a gap in the catalogue, and counting it as a zero-result
			 * search would fill the report that drives product-copy suggestions
			 * with delivery and returns questions.
			 *
			 * Such a turn is still recorded — as a response that returned nothing —
			 * so it stays visible without being mistaken for a failure.
			 */
			self::record(
				empty( $context['conversational'] ) ? 'no_results' : 'response',
				$endpoint,
				array(
					'query_id' => $query_id,
					'payload'  => array_merge( $payload, array( 'count' => 0 ) ),
				)
			);

			return $query_id;
		}

		self::record(
			'response',
			$endpoint,
			array(
				'query_id' => $query_id,
				'payload'  => array_merge( $payload, array( 'count' => count( $products ) ) ),
			)
		);

		if ( isset( $context['impressions'] ) && false === $context['impressions'] ) {
			return $query_id;
		}

		$position = 0;

		foreach ( $products as $product_id ) {
			++$position;
			$product_id = absint( $product_id );

			if ( ! $product_id ) {
				continue;
			}

			self::record(
				'impression',
				$endpoint,
				array(
					'query_id'   => $query_id,
					'product_id' => $product_id,
					'position'   => $position,
					'payload'    => isset( $matched[ $product_id ] ) ? array( 'matched_on' => $matched[ $product_id ] ) : array(),
				)
			);
		}

		return $query_id;
	}

	/**
	 * JSON for the payload column, bounded.
	 *
	 * Query text is the one field here a visitor controls, and it is stored
	 * verbatim because the whole point is to read what they actually typed. The
	 * cap is what stops a scripted caller writing megabytes per request.
	 *
	 * @param array $payload Arbitrary small values.
	 * @return string
	 */
	private static function encode_payload( array $payload ) {
		if ( empty( $payload ) ) {
			return '';
		}

		if ( isset( $payload['q'] ) ) {
			$payload['q'] = mb_substr( trim( (string) $payload['q'] ), 0, 500 );
		}

		$json = wp_json_encode( $payload );

		if ( ! is_string( $json ) ) {
			return '';
		}

		return mb_substr( $json, 0, 4000 );
	}

	/**
	 * Whether the events table is there to write to.
	 *
	 * @return bool
	 */
	private static function table_ready() {
		if ( null === self::$installed ) {
			self::$installed = Caidel_Analytics_Store::is_installed();
		}

		return self::$installed;
	}
}
