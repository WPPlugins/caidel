<?php
/**
 * Agent-facing routes over the CAIDEL assistant service.
 *
 * GET /wp-json/caidel/v1/ask?q=…      shop knowledge: delivery, returns, payment
 * GET /wp-json/caidel/v1/advice?q=…   a written recommendation with reasons
 *
 * Proxied rather than advertised directly. The service needs the site host and the
 * deployment origin, neither of which an outside agent can know, and its product
 * records are snapshots from the last export: price, stock and name are as they were
 * when the catalogue was indexed. Every product here is reloaded from WooCommerce
 * before it is returned, so an agent never reads a stale price.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and serves the assistant routes.
 */
final class Caidel_Agent_Assistant {

	/**
	 * How long an answer may be reused, in seconds.
	 */
	const CACHE_TTL = 60;

	/**
	 * Conversation turns accepted from a client.
	 */
	const MAX_TURNS = 12;

	/**
	 * Characters kept from one turn.
	 */
	const TURN_CHARS = 600;

	/**
	 * Products shown in the chat when the assistant is refused and the shop's own
	 * search answers instead.
	 */
	const FALLBACK_LIMIT = 4;

	/**
	 * Assistant client.
	 *
	 * @var Caidel_Assistant_Client
	 */
	private $client;

	/**
	 * Product formatter.
	 *
	 * @var Caidel_Agent_Formatter
	 */
	private $formatter;

	/**
	 * Product search, for the chat to fall back on.
	 *
	 * @var Caidel_Agent_Rest|null
	 */
	private $search;

	/**
	 * Constructor.
	 *
	 * @param Caidel_Assistant_Client $client    Assistant client.
	 * @param Caidel_Agent_Formatter  $formatter Product formatter.
	 * @param Caidel_Agent_Rest|null  $search    Product search, which works without the service.
	 */
	public function __construct( Caidel_Assistant_Client $client, Caidel_Agent_Formatter $formatter, $search = null ) {
		$this->client    = $client;
		$this->formatter = $formatter;
		$this->search    = $search instanceof Caidel_Agent_Rest ? $search : null;
	}

	/**
	 * Whether the service is configured for this store.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->client->is_enabled();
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
			Caidel_Agent_Endpoints::NAMESPACE_V1,
			'/ask',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_ask' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'q'     => array(
							'description'       => 'A question about the shop itself: delivery, returns, payment, sizing, brand or category information. Ask it as the shopper asked it.',
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'limit' => array(
							'description'       => 'Maximum passages to return.',
							'type'              => 'integer',
							'default'           => 6,
							'minimum'           => 1,
							'maximum'           => Caidel_Assistant_Client::MAX_PASSAGES,
							'sanitize_callback' => 'absint',
						),
						'hints' => array(
							'description' => 'Include pointers to the rest of the agent API in the response.',
							'type'        => 'boolean',
							'default'     => true,
						),
					),
				),
				'schema' => array( $this, 'get_ask_schema' ),
			)
		);

		/*
		 * POST, alone among these routes. A conversation does not fit in a query
		 * string and is not cacheable, so the two reasons the others are GETs both
		 * fail. It is still a read: nothing is stored at either end, and the
		 * history arrives from the shopper's own browser.
		 */
		register_rest_route(
			Caidel_Agent_Endpoints::NAMESPACE_V1,
			'/assist',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'handle_assist' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'message' => array(
							'description'       => 'What the shopper just said, in their own words.',
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'history' => array(
							'description' => 'Earlier turns, oldest first, each {role: user|assistant, content}. Held by the caller: this store keeps none of it.',
							'type'        => 'array',
						),
						'page'    => array(
							'description' => 'Where the shopper is standing: {product_id, title, url}. A question about "this" is about the product on this page.',
							'type'        => 'object',
						),
						'limit'   => array(
							'description'       => 'Maximum products to recommend.',
							'type'              => 'integer',
							'default'           => 3,
							'minimum'           => 1,
							'maximum'           => Caidel_Assistant_Client::MAX_PRODUCTS,
							'sanitize_callback' => 'absint',
						),
						'hints'   => array(
							'description' => 'Include pointers to the rest of the agent API in the response.',
							'type'        => 'boolean',
							'default'     => false,
						),
					),
				),
				'schema' => array( $this, 'get_advice_schema' ),
			)
		);

		register_rest_route(
			Caidel_Agent_Endpoints::NAMESPACE_V1,
			'/advice',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_advice' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'q'     => array(
							'description'       => 'The shopper\'s message in their own words and language. Do not translate it, and do not reduce it to keywords.',
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'limit' => array(
							'description'       => 'Maximum products to recommend.',
							'type'              => 'integer',
							'default'           => 3,
							'minimum'           => 1,
							'maximum'           => Caidel_Assistant_Client::MAX_PRODUCTS,
							'sanitize_callback' => 'absint',
						),
						'hints' => array(
							'description' => 'Include pointers to the rest of the agent API in the response.',
							'type'        => 'boolean',
							'default'     => true,
						),
					),
				),
				'schema' => array( $this, 'get_advice_schema' ),
			)
		);
	}

	/**
	 * What a knowledge answer said, small enough to keep.
	 *
	 * A shop question has no products to point at, so the row would otherwise
	 * record that something was asked and nothing about what came back. This
	 * keeps the pages the answer was drawn from and one short excerpt — enough
	 * for a merchant to see whether their shop answered well, and far short of
	 * storing whole passages for every question ever asked.
	 *
	 * @param mixed $payload An ask payload, or a WP_Error.
	 * @return array|null
	 */
	public static function answer_record( $payload ) {
		if ( ! is_array( $payload ) ) {
			return null;
		}

		$titles = array();

		foreach ( array( 'sources', 'passages' ) as $key ) {
			foreach ( (array) ( isset( $payload[ $key ] ) ? $payload[ $key ] : array() ) as $row ) {
				if ( is_array( $row ) && ! empty( $row['title'] ) ) {
					$titles[] = mb_substr( (string) $row['title'], 0, 80 );
				}
			}
		}

		$record = array(
			'count'   => isset( $payload['count'] ) ? (int) $payload['count'] : 0,
			'sources' => array_slice( array_values( array_unique( $titles ) ), 0, 5 ),
		);

		if ( ! empty( $payload['passages'][0]['text'] ) ) {
			$record['excerpt'] = mb_substr( trim( (string) $payload['passages'][0]['text'] ), 0, 300 );
		}

		return $record;
	}

	/**
	 * Serve a shop knowledge question.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_ask( $request ) {
		$question = (string) $request->get_param( 'q' );
		$payload  = $this->ask_payload(
			$question,
			(int) $request->get_param( 'limit' ),
			(bool) $request->get_param( 'hints' )
		);

		$endpoint = Caidel_Analytics_Recorder::endpoint_from_request( 'rest.ask' );
		$query_id = Caidel_Analytics_Recorder::new_query_id();

		Caidel_Analytics_Recorder::record_tool_call( $endpoint, array(), $query_id );

		/*
		 * Recorded as a query with no products rather than through
		 * record_response(): this endpoint answers questions about the shop, so an
		 * empty product list is its normal shape and counting it as a failed
		 * search would put every delivery question into the zero-results report.
		 */
		Caidel_Analytics_Recorder::record(
			'query',
			$endpoint,
			array(
				'query_id' => $query_id,
				'payload'  => array(
					'q'      => $question,
					'kind'   => 'knowledge',
					'answer' => self::answer_record( $payload ),
				),
			)
		);

		return is_wp_error( $payload ) ? $payload : $this->respond( $payload );
	}

	/**
	 * Serve a recommendation.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_advice( $request ) {
		$message = (string) $request->get_param( 'q' );
		$payload = $this->advice_payload(
			$message,
			(int) $request->get_param( 'limit' ),
			(bool) $request->get_param( 'hints' )
		);

		$endpoint = Caidel_Analytics_Recorder::endpoint_from_request( 'rest.advice' );
		$query_id = Caidel_Analytics_Recorder::new_query_id();

		Caidel_Analytics_Recorder::record_tool_call( $endpoint, array(), $query_id );
		$this->record_advice( $endpoint, $message, $payload, false, $query_id );

		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		return $this->respond( Caidel_Analytics_Attribution::tag_payload( $payload, $query_id, $endpoint ) );
	}

	/**
	 * Serve one turn of a conversation.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_assist( $request ) {
		$message = (string) $request->get_param( 'message' );
		$payload = $this->assist_payload(
			$message,
			$this->clean_history( $request->get_param( 'history' ) ),
			$this->clean_page( $request->get_param( 'page' ) ),
			(int) $request->get_param( 'limit' ),
			(bool) $request->get_param( 'hints' )
		);

		$endpoint = Caidel_Analytics_Recorder::endpoint_from_request( 'rest.assist' );
		$query_id = Caidel_Analytics_Recorder::new_query_id();

		Caidel_Analytics_Recorder::record_tool_call( $endpoint, array(), $query_id );
		// The turn used to be recorded with no query id at all, which orphaned it
		// from the question it was part of.
		Caidel_Analytics_Recorder::record( 'chat_turn', $endpoint, array( 'query_id' => $query_id ) );

		// A chat turn may be a shop question rather than a product request, so an
		// answer with no products is not a failed search. /advice is different:
		// asking it for a recommendation and getting none is exactly that.
		$this->record_advice( $endpoint, $message, $payload, true, $query_id );

		if ( is_wp_error( $payload ) && 'chat' === $endpoint ) {
			$fallback = $this->search_fallback( $message );
			$payload  = null === $fallback ? $payload : $fallback;
		}

		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$response = new WP_REST_Response(
			Caidel_Analytics_Attribution::tag_payload( $payload, $query_id, $endpoint ),
			200
		);

		// A conversation is one shopper's, and no two turns are alike.
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * What a shopper in the chat is shown when the assistant is refused.
	 *
	 * The service promises that a shopper never sees a refusal, because the
	 * plugin falls back to the shop's own search. Search did; the chat did not.
	 * When the demo shop's trial ran out on 2026-10-11, every visitor who asked
	 * anything for three days was told "That did not go through", while the
	 * search box on the same page kept working.
	 *
	 * Only the chat. An agent gets the 503, whose message names the search
	 * endpoint: it can read that and decide. A person in a chat panel cannot,
	 * and an error is the one answer that is never useful to them.
	 *
	 * A sentence is a poor keyword query: WooCommerce wants every word in the
	 * product, so "do you have any moisturiser?" finds nothing. When the whole
	 * message finds nothing its longest words are tried alone, longest first:
	 * the thing being asked about is usually the longest word, and when it is
	 * not ("anything like Summit") it is rarely more than a word or two down.
	 *
	 * @param string $message The shopper's message.
	 * @return array|null Null when there is no search to fall back on.
	 */
	private function search_fallback( $message ) {
		if ( null === $this->search ) {
			return null;
		}

		$options = array(
			'limit'  => self::FALLBACK_LIMIT,
			'detail' => 'full',
			'hints'  => false,
		);

		$query = trim( (string) $message );
		$found = $this->search->search_payload( $query, $options );

		foreach ( self::longest_words( $query ) as $word ) {
			if ( ! empty( $found['products'] ) ) {
				break;
			}

			// A one-word message has already been searched whole.
			if ( $word === $query ) {
				continue;
			}

			$query = $word;
			$found = $this->search->search_payload( $query, $options );
		}

		$products = isset( $found['products'] ) && is_array( $found['products'] ) ? $found['products'] : array();

		return array(
			'query'        => trim( (string) $message ),
			'summary'      => '',
			'fallback'     => 'search',
			'count'        => count( $products ),
			'products'     => $products,
			'search_query' => $query,
			'search_url'   => add_query_arg(
				array(
					's'         => rawurlencode( $query ),
					'post_type' => 'product',
				),
				home_url( '/' )
			),
		);
	}

	/**
	 * The words of a message worth searching for alone, longest first.
	 *
	 * Three at most: each is a search, and past the third the words left are the
	 * ones that were never the point of the question.
	 *
	 * @param string $message Message.
	 * @return string[]
	 */
	private static function longest_words( $message ) {
		$words = preg_split( '/[^\p{L}\p{N}]+/u', (string) $message, -1, PREG_SPLIT_NO_EMPTY );
		$words = array_unique(
			array_filter(
				(array) $words,
				function ( $word ) {
					return mb_strlen( $word ) >= 4;
				}
			)
		);

		usort(
			$words,
			function ( $a, $b ) {
				return mb_strlen( $b ) - mb_strlen( $a );
			}
		);

		return array_slice( $words, 0, 3 );
	}

	/**
	 * Record what a recommendation returned.
	 *
	 * `fallback` is the interesting field. Past its generation deadline the
	 * service answers with the catalogue text that matched instead of a written
	 * recommendation, which arrives here as an empty summary and a `note`. That
	 * is a normal outcome rather than an error — but its *rate* is how a merchant
	 * sees what a long instruction costs them, so it has to be counted.
	 *
	 * @param string $endpoint        Endpoint the request arrived on.
	 * @param string $message         What the shopper said.
	 * @param mixed  $payload         Assistant payload, or a WP_Error.
	 * @param bool   $conversational  Whether an answer without products is normal here.
	 * @param string $query_id        Id shared with the rest of this interaction.
	 * @return string The query id, for tagging the links in the answer.
	 */
	private function record_advice( $endpoint, $message, $payload, $conversational = false, $query_id = '' ) {
		if ( is_wp_error( $payload ) ) {
			return Caidel_Analytics_Recorder::record_response(
				$endpoint,
				$message,
				array(),
				array(
					'query_id'       => $query_id,
					'unavailable'    => true,
					'conversational' => $conversational,
				)
			);
		}

		/*
		 * The written answer itself is deliberately not stored. The products it
		 * recommended already are, as impression rows, and that is what the Data
		 * Viewer needs to show what came back — keeping a paragraph of generated
		 * prose per answer as well would multiply the size of this table for
		 * something nobody reads twice.
		 */
		return Caidel_Analytics_Recorder::record_response(
			$endpoint,
			$message,
			Caidel_Analytics_Recorder::product_ids( $payload ),
			array(
				'query_id'       => $query_id,
				'fallback'       => empty( $payload['summary'] ),
				'conversational' => $conversational,
				// A ranking preference was eligible; and it changed the order.
				// Their ratio is the preference effect on the Dashboard.
				'preferred'      => ! empty( $payload['steering'] ),
				'steered'        => ! empty( $payload['steering']['changed'] ),
			)
		);
	}

	/**
	 * Conversation turns from an untrusted client.
	 *
	 * Roles are whitelisted rather than passed through. This arrives from a
	 * browser, and a turn labelled "system" would be an instruction the shop never
	 * wrote, arriving inside the prompt as though it had.
	 *
	 * @param mixed $history Raw history parameter.
	 * @return array
	 */
	private function clean_history( $history ) {
		if ( ! is_array( $history ) ) {
			return array();
		}

		$turns = array();

		foreach ( $history as $turn ) {
			if ( ! is_array( $turn ) ) {
				continue;
			}

			$role    = isset( $turn['role'] ) ? strtolower( sanitize_text_field( $turn['role'] ) ) : '';
			$content = isset( $turn['content'] ) ? Caidel_Agent_Formatter::text( $turn['content'], self::TURN_CHARS ) : '';

			if ( ! in_array( $role, array( 'user', 'assistant' ), true ) || '' === $content ) {
				continue;
			}

			$turns[] = array(
				'role'    => $role,
				'content' => $content,
			);
		}

		// Newest kept: the service trims again, but sending an unbounded history
		// makes the request itself the denial of service.
		return array_slice( $turns, -self::MAX_TURNS );
	}

	/**
	 * The page the shopper is on, as the service understands it.
	 *
	 * The product id is re-read from WooCommerce rather than trusted: it decides
	 * which product the word "this" refers to, and it arrives from a browser.
	 *
	 * @param mixed $page Raw page parameter.
	 * @return array
	 */
	private function clean_page( $page ) {
		if ( ! is_array( $page ) ) {
			return array();
		}

		$clean = array();

		if ( ! empty( $page['product_id'] ) && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( (int) $page['product_id'] );

			if ( $product instanceof WC_Product && 'publish' === $product->get_status() ) {
				$clean['productId'] = $product->get_id();
				$clean['title']     = Caidel_Agent_Formatter::text( $product->get_name() );
				$clean['url']       = get_permalink( $product->get_id() );
			}
		}

		if ( empty( $clean['title'] ) && ! empty( $page['title'] ) ) {
			$clean['title'] = Caidel_Agent_Formatter::text( $page['title'], 160 );
		}

		if ( empty( $clean['url'] ) && ! empty( $page['url'] ) ) {
			$clean['url'] = esc_url_raw( (string) $page['url'] );
		}

		return $clean;
	}

	/**
	 * Shop knowledge as the payload both protocols return.
	 *
	 * @param string $question   Shopper question.
	 * @param int    $limit      Maximum passages.
	 * @param bool   $with_hints Whether to append API pointers.
	 * @return array|WP_Error
	 */
	public function ask_payload( $question, $limit, $with_hints = true ) {
		$body = $this->client->retrieve( trim( (string) $question ), $limit );

		if ( is_wp_error( $body ) ) {
			return $this->unavailable( $body );
		}

		$passages = array();

		foreach ( $this->rows( $body, 'passages' ) as $passage ) {
			$text = Caidel_Agent_Formatter::text( isset( $passage['text'] ) ? $passage['text'] : '' );

			if ( '' === $text ) {
				continue;
			}

			$row = array(
				'text' => $text,
				'url'  => isset( $passage['url'] ) ? (string) $passage['url'] : '',
			);

			foreach ( array( 'title', 'heading', 'kind' ) as $key ) {
				if ( ! empty( $passage[ $key ] ) ) {
					$row[ $key ] = Caidel_Agent_Formatter::text( $passage[ $key ] );
				}
			}

			$passages[] = $row;
		}

		$sources = array();

		foreach ( $this->rows( $body, 'sources' ) as $source ) {
			if ( empty( $source['url'] ) ) {
				continue;
			}

			$sources[] = array(
				'title' => isset( $source['title'] ) ? Caidel_Agent_Formatter::text( $source['title'] ) : '',
				'url'   => (string) $source['url'],
			);
		}

		/*
		 * The service's ranking diagnostics are dropped. They carry no meaning across
		 * queries — its own documentation says never to threshold on them — so in an
		 * agent's context they are noise priced at real tokens.
		 */
		$payload = array(
			'query'    => trim( (string) $question ),
			'count'    => count( $passages ),
			'passages' => $passages,
			'sources'  => $sources,
		);

		return $this->with_hints( $payload, $with_hints );
	}

	/**
	 * A recommendation as the payload both protocols return.
	 *
	 * @param string $message    Shopper message.
	 * @param int    $limit      Maximum products.
	 * @param bool   $with_hints Whether to append API pointers.
	 * @return array|WP_Error
	 */
	public function advice_payload( $message, $limit, $with_hints = true ) {
		$body = $this->client->advice( trim( (string) $message ), $limit );

		if ( is_wp_error( $body ) ) {
			return $this->unavailable( $body );
		}

		return $this->compose( $body, $message, $with_hints );
	}

	/**
	 * Service product rows as live WooCommerce records.
	 *
	 * Shared by the recommendation and the chat because they are the same answer
	 * to different audiences, and because a price that is live in one and stale in
	 * the other is the kind of difference nobody notices until a shopper does.
	 *
	 * @param array $rows Product rows from the service.
	 * @return array
	 */
	private function hydrate( array $rows ) {
		$products = array();

		foreach ( $rows as $row ) {

			$id      = isset( $row['productId'] ) ? (int) $row['productId'] : 0;
			$product = $id && function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;

			// Indexed but since deleted, unpublished or hidden. Recommending it would
			// send a shopper to a 404.
			if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() ) {
				continue;
			}

			$record = $this->formatter->format_detail( $product );

			if ( ! empty( $row['reason'] ) ) {
				$record['reason'] = Caidel_Agent_Formatter::text( $row['reason'] );
			}

			if ( ! empty( $row['reasonSource'] ) ) {
				$record['reason_source'] = (string) $row['reasonSource'];
			}

			/*
			 * The provenance travels with the claim, or the claim is worth less than
			 * it looks. A shopping agent that read this endpoint called it "the most
			 * impressive and the least trustworthy" and gave the reason: the reasons
			 * are model-written, and nothing in the response said what they were
			 * written from — so it re-derived everything from the product pages,
			 * which is the work this exists to save.
			 *
			 * `contains` is the most important of the three and the one it caught by
			 * hand: this product holds something the shopper said to avoid.
			 */
			if ( ! empty( $row['contains'] ) && is_array( $row['contains'] ) ) {
				$record['contains'] = array_values( array_map( 'strval', $row['contains'] ) );
			}

			if ( ! empty( $row['evidence'] ) ) {
				$record['evidence'] = Caidel_Agent_Formatter::text( $row['evidence'] );
			}

			if ( ! empty( $row['matchedOn'] ) && is_array( $row['matchedOn'] ) ) {
				$matched = array();

				foreach ( array( 'kind', 'heading', 'text' ) as $key ) {
					if ( ! empty( $row['matchedOn'][ $key ] ) ) {
						$matched[ $key ] = Caidel_Agent_Formatter::text( $row['matchedOn'][ $key ] );
					}
				}

				if ( $matched ) {
					$record['matched_on'] = $matched;
				}
			}

			$products[] = $record;
		}

		return $products;
	}

	/**
	 * One turn of a conversation with the shop assistant.
	 *
	 * Distinct from advice_payload rather than a mode of it, mirroring the service:
	 * advice answers what to buy, this answers whatever was asked. They share the
	 * composition below because a chat answer and a recommendation are the same
	 * thing rendered for different readers.
	 *
	 * @param string $message    Latest shopper message.
	 * @param array  $history    Prior turns, oldest first.
	 * @param array  $page       Where the shopper is standing.
	 * @param int    $limit      Maximum products.
	 * @param bool   $with_hints Whether to append API pointers.
	 * @return array|WP_Error
	 */
	public function assist_payload( $message, array $history, array $page, $limit, $with_hints = true ) {
		$body = $this->client->assist( trim( (string) $message ), $history, $page, $limit );

		if ( is_wp_error( $body ) ) {
			return $this->unavailable( $body );
		}

		return $this->compose( $body, $message, $with_hints );
	}

	/**
	 * A service response as this plugin's payload.
	 *
	 * Shared by the recommendation and the chat: they are the same answer said to
	 * different audiences, and a field that appears in one and not the other is a
	 * field somebody will find missing at the worst moment.
	 *
	 * @param array  $body       Service response.
	 * @param string $message    The shopper's message.
	 * @param bool   $with_hints Whether to append API pointers.
	 * @return array
	 */
	private function compose( array $body, $message, $with_hints ) {
		$products = $this->hydrate( $this->rows( $body, 'products' ) );

		$summary = isset( $body['summary'] ) ? Caidel_Agent_Formatter::text( $body['summary'] ) : '';

		$payload = array(
			'query'    => trim( (string) $message ),
			'summary'  => $summary,
			'count'    => count( $products ),
			'products' => $products,
		);

		// What the shopper said to avoid, as the service understood it. Echoed so a
		// caller can tell "nothing here contains coconut" from "nobody looked".
		if ( ! empty( $body['avoiding'] ) && is_array( $body['avoiding'] ) ) {
			$payload['avoiding'] = array_values( array_map( 'strval', $body['avoiding'] ) );
		}

		/*
		 * The shop's ranking preferences, disclosed. Present whenever one was
		 * eligible for this answer, with whether it changed the order and what
		 * it favours. An agent that can see the bound on the steering — a few
		 * places, never past a clearly better match, nothing added — can keep
		 * trusting the source; one left to infer it will assume the worst.
		 */
		if ( ! empty( $body['steering'] ) && is_array( $body['steering'] ) ) {
			$steering = $body['steering'];
			$favours  = array();

			foreach ( isset( $steering['applied'] ) && is_array( $steering['applied'] ) ? $steering['applied'] : array() as $applied ) {
				if ( ! empty( $applied['title'] ) ) {
					$favours[] = Caidel_Agent_Formatter::text( $applied['title'] );
				}
			}

			$payload['steering'] = array(
				'changed' => ! empty( $steering['changed'] ),
				'favours' => $favours,
				'note'    => isset( $steering['note'] ) ? Caidel_Agent_Formatter::text( $steering['note'] ) : '',
			);
		}

		// The shop pages behind any policy claim in the summary, with URLs to cite.
		$sources = array();

		foreach ( $this->rows( $body, 'sources' ) as $source ) {
			if ( ! empty( $source['url'] ) ) {
				$sources[] = array(
					'title' => isset( $source['title'] ) ? Caidel_Agent_Formatter::text( $source['title'] ) : '',
					'url'   => (string) $source['url'],
				);
			}
		}

		if ( $sources ) {
			$payload['sources'] = $sources;
		}

		/*
		 * An empty summary is a normal outcome, not a failure: past its generation
		 * deadline the service returns the catalogue text that matched instead of a
		 * written answer. That text is evidence, not advice — it arrives as raw
		 * attribute dumps, sometimes cut mid-word — so an agent has to be told which
		 * it is holding rather than left to quote a truncated field as a reason.
		 */
		if ( '' === $summary ) {
			$payload['note'] = 'No written answer was produced in time. Each product\'s reason is the catalogue text that matched the question, not a written recommendation: treat it as evidence and phrase the advice yourself.';
		}

		return $this->with_hints( $payload, $with_hints );
	}

	/**
	 * Rows of one key of a service response.
	 *
	 * @param array  $body Service response.
	 * @param string $key  Key to read.
	 * @return array
	 */
	private function rows( array $body, $key ) {
		return isset( $body[ $key ] ) && is_array( $body[ $key ] ) ? $body[ $key ] : array();
	}

	/**
	 * Turn a client failure into an answer an agent can act on.
	 *
	 * @param WP_Error $error Client error.
	 * @return WP_Error
	 */
	private function unavailable( WP_Error $error ) {
		return new WP_Error(
			'caidel_assistant_unavailable',
			$error->get_error_message() . ' Product search at ' . Caidel_Agent_Endpoints::search() . ' does not depend on this service and still works.',
			array( 'status' => 503 )
		);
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
	 * @param array $payload Response payload.
	 * @return WP_REST_Response
	 */
	private function respond( array $payload ) {
		$response = new WP_REST_Response( $payload, 200 );

		$response->header( 'Cache-Control', 'public, max-age=' . self::CACHE_TTL );

		return $response;
	}

	/**
	 * Schema for a shop knowledge answer.
	 *
	 * @return array
	 */
	public function get_ask_schema() {
		return array(
			'$schema'     => 'http://json-schema.org/draft-04/schema#',
			'title'       => 'caidel-agent-ask',
			'type'        => 'object',
			'description' => 'Quotable passages of the shop\'s own text, each with the page it came from.',
			'properties'  => array(
				'query'    => array( 'type' => 'string' ),
				'count'    => array( 'type' => 'integer' ),
				'passages' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'text'    => array(
								'description' => 'The passage, in ranked order. Safe to quote.',
								'type'        => 'string',
							),
							'url'     => array(
								'description' => 'Public page the passage came from. Cite this.',
								'type'        => 'string',
							),
							'title'   => array( 'type' => 'string' ),
							'heading' => array( 'type' => 'string' ),
							'kind'    => array(
								'description' => 'section, faq, store, coupon, brand or category.',
								'type'        => 'string',
							),
						),
					),
				),
				'sources'  => array(
					'description' => 'Deduplicated citation list, one entry per page.',
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'title' => array( 'type' => 'string' ),
							'url'   => array( 'type' => 'string' ),
						),
					),
				),
			),
		);
	}

	/**
	 * Schema for a recommendation.
	 *
	 * @return array
	 */
	public function get_advice_schema() {
		$product               = Caidel_Agent_Formatter::schema( true );
		$product['properties'] = array_merge(
			$product['properties'],
			array(
				'reason'        => array(
					'description' => 'Why this product fits. Read reason_source before quoting it.',
					'type'        => 'string',
				),
				'reason_source' => array(
					'description' => 'model: written for this question and safe to quote. matched_on: the raw catalogue text that matched, often a truncated attribute list — use it as evidence and write the recommendation yourself.',
					'type'        => 'string',
				),
				'contains'      => array(
					'description' => 'Terms the shopper asked to avoid that this product actually contains, bundled items included. Present only when it applies, and then it is the most important field here.',
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
				),
				'evidence'      => array(
					'description' => 'The catalogue text the recommendation was written from, verbatim. Check the reason against it rather than trusting it.',
					'type'        => 'string',
				),
				'matched_on'    => array(
					'description' => 'The passage that put this product in the results: its kind, heading and text.',
					'type'        => 'object',
				),
			)
		);

		return array(
			'$schema'     => 'http://json-schema.org/draft-04/schema#',
			'title'       => 'caidel-agent-advice',
			'type'        => 'object',
			'description' => 'A written recommendation with products, each carrying a reason.',
			'properties'  => array(
				'query'    => array( 'type' => 'string' ),
				'summary'  => array(
					'description' => 'The written answer. Empty when none was generated, which is normal.',
					'type'        => 'string',
				),
				'count'    => array( 'type' => 'integer' ),
				'products' => array(
					'description' => 'Recommended products with live price and stock. Often fewer than requested, and an empty list is a valid answer.',
					'type'        => 'array',
					'items'       => $product,
				),
				'note'     => array( 'type' => 'string' ),
				'avoiding' => array(
					'description' => 'What the shopper asked to avoid, as the shop understood it from their own words. Present when they named something.',
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
				),
				'sources'  => array(
					'description' => 'The shop pages the answer drew on, with URLs to cite. A claim about how to use a product, who it suits, or a policy should be checkable here.',
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'title' => array( 'type' => 'string' ),
							'url'   => array( 'type' => 'string' ),
						),
					),
				),
			),
		);
	}
}
