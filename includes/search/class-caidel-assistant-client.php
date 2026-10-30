<?php
/**
 * HTTP client for the CAIDEL assistant endpoints.
 *
 * Two corpora sit behind the same deployment as product retrieval. /v1/retrieve
 * answers questions about the shop itself — delivery, returns, payment, guides —
 * and returns quotable passages with the page each came from. /v1/ai-advice reads
 * products as well and writes a recommendation with a reason per product.
 *
 * Neither is reachable by an agent on its own: both require the site host and the
 * deployment origin, which only the plugin knows. Proxying them also lets stale
 * catalogue snapshots be replaced with live WooCommerce data before an agent ever
 * sees a price.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Talks to the assistant endpoints.
 */
final class Caidel_Assistant_Client {

	/**
	 * Path of the shop knowledge retriever.
	 */
	const RETRIEVE_PATH = 'v1/retrieve';

	/**
	 * Path of the written recommendation endpoint.
	 */
	const ADVICE_PATH = 'v1/ai-advice';

	/**
	 * Path of the conversational endpoint.
	 */
	const ASSIST_PATH = 'v1/assist';

	/**
	 * Timeout for a retrieval, in seconds.
	 */
	const RETRIEVE_TIMEOUT = 2.0;

	/**
	 * Timeout for a written recommendation, in seconds.
	 *
	 * The service caps generation at its own deadline and returns matched catalogue
	 * text past it, so a timeout at or below that deadline abandons answers that
	 * were already on their way — and abandons exactly the slow ones, which are the
	 * considered ones. This sits above the 2500ms server deadline with room for the
	 * network rather than racing it.
	 */
	const ADVICE_TIMEOUT = 5.0;

	/**
	 * Largest number of passages a caller may ask for.
	 */
	const MAX_PASSAGES = 20;

	/**
	 * Largest number of products the advice endpoint returns.
	 */
	const MAX_PRODUCTS = 10;

	/**
	 * Search client, which owns the origin rules.
	 *
	 * @var Caidel_Search_Client
	 */
	private $search;

	/**
	 * Constructor.
	 *
	 * @param Caidel_Search_Client $search Search client.
	 */
	public function __construct( Caidel_Search_Client $search ) {
		$this->search = $search;
	}

	/**
	 * Whether the assistant service is configured for this store.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->search->is_enabled();
	}

	/**
	 * Ranked passages of the shop's own text.
	 *
	 * @param string $query Shopper question, verbatim.
	 * @param int    $limit Maximum passages.
	 * @return array|WP_Error
	 */
	public function retrieve( $query, $limit ) {
		return $this->call(
			self::RETRIEVE_PATH,
			array(
				'query' => $query,
				'limit' => max( 1, min( self::MAX_PASSAGES, (int) $limit ) ),
			),
			self::RETRIEVE_TIMEOUT
		);
	}

	/**
	 * A written recommendation with products and reasons.
	 *
	 * @param string $query Shopper message, in their own words and language.
	 * @param int    $limit Maximum products.
	 * @return array|WP_Error
	 */
	public function advice( $query, $limit ) {
		return $this->call(
			self::ADVICE_PATH,
			array(
				'query' => $query,
				'limit' => max( 1, min( self::MAX_PRODUCTS, (int) $limit ) ),
			),
			self::ADVICE_TIMEOUT
		);
	}

	/**
	 * One turn of a conversation with the shop assistant.
	 *
	 * A separate service endpoint from the recommendation, not a mode of it: this
	 * one answers whatever a shopper says next, including delivery and returns,
	 * and reads more of the shop's own pages to do it.
	 *
	 * POST, alone among these: the history does not fit in a query string and a
	 * conversation is not cacheable by anything, so both reasons the other calls
	 * are GETs fail here. Nothing is stored at either end — the history arrives
	 * from the shopper's own browser and leaves with the response.
	 *
	 * @param string $message Latest shopper message.
	 * @param array  $history Prior turns, oldest first.
	 * @param array  $page    Where the shopper is standing.
	 * @param int    $limit   Maximum products.
	 * @return array|WP_Error
	 */
	public function assist( $message, array $history, array $page, $limit ) {
		$message = trim( (string) $message );

		if ( '' === $message ) {
			return new WP_Error( 'caidel_assistant_empty_query', 'No message was sent.' );
		}

		if ( ! $this->is_enabled() ) {
			return new WP_Error( 'caidel_assistant_disabled', 'The CAIDEL assistant service is not configured for this store.' );
		}

		$url = $this->endpoint( self::ASSIST_PATH );

		if ( '' === $url ) {
			return new WP_Error( 'caidel_assistant_no_endpoint', 'The CAIDEL assistant service is not configured for this store.' );
		}

		$body = array(
			'site'    => $this->site_id(),
			'message' => $message,
			'history' => array_values( $history ),
			'limit'   => max( 1, min( self::MAX_PRODUCTS, (int) $limit ) ),
		);

		if ( $page ) {
			$body['page'] = $page;
		}

		// Encoded once: the bytes signed must be the bytes sent.
		$payload = (string) wp_json_encode( $body );

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => self::ADVICE_TIMEOUT,
				'redirection' => 0,
				'headers'     => array_merge(
					array(
						'Accept'       => 'application/json',
						'Content-Type' => 'application/json',
					),
					$this->search->signing( Caidel_Search_Client::target_of( $url ), $payload )
				),
				'body'        => $payload,
			)
		);

		return $this->read( $response );
	}

	/**
	 * Perform a request.
	 *
	 * @param string $path    Service path.
	 * @param array  $args    Query arguments, without the site.
	 * @param float  $timeout Timeout in seconds.
	 * @return array|WP_Error
	 */
	private function call( $path, array $args, $timeout ) {
		if ( '' === trim( (string) $args['query'] ) ) {
			return new WP_Error( 'caidel_assistant_empty_query', 'No question was asked.' );
		}

		if ( ! $this->is_enabled() ) {
			return new WP_Error( 'caidel_assistant_disabled', 'The CAIDEL assistant service is not configured for this store.' );
		}

		$url = $this->endpoint( $path );

		if ( '' === $url ) {
			return new WP_Error( 'caidel_assistant_no_endpoint', 'The CAIDEL assistant service is not configured for this store.' );
		}

		$args['site'] = $this->site_id();
		$full         = add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $args ) ), $url );

		$response = wp_remote_get(
			$full,
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
				'headers'     => array_merge(
					array( 'Accept' => 'application/json' ),
					$this->search->signing( Caidel_Search_Client::target_of( $full ), '' )
				),
			)
		);

		return $this->read( $response );
	}

	/**
	 * Turn a transport result into a decoded body or a WP_Error.
	 *
	 * @param array|WP_Error $response Result of wp_remote_get or wp_remote_post.
	 * @return array|WP_Error
	 */
	private function read( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code ) {
			// A 404 means this deployment serves another shop, which is a
			// configuration fault worth naming rather than reporting as "no results".
			$detail = is_array( $body ) && isset( $body['detail'] ) && is_string( $body['detail'] )
				? $body['detail']
				: 'The assistant service returned status ' . $code . '.';

			return new WP_Error( 'caidel_assistant_http_' . $code, $detail );
		}

		if ( ! is_array( $body ) ) {
			return new WP_Error( 'caidel_assistant_malformed', 'Malformed response from the assistant service.' );
		}

		return $body;
	}

	/**
	 * Full URL of a service path.
	 *
	 * @param string $path Service path.
	 * @return string
	 */
	private function endpoint( $path ) {
		$origin = $this->search->origin();
		$url    = '' === $origin ? '' : trailingslashit( $origin ) . $path;

		/**
		 * Filters an assistant endpoint URL.
		 *
		 * @param string $url    Endpoint derived from the CAIDEL Server setting.
		 * @param string $path   Service path.
		 * @param string $origin The configured origin.
		 */
		return (string) apply_filters( 'caidel_assistant_api_url', $url, $path, $origin );
	}

	/**
	 * Identifier for this store, which the service checks against its catalogue.
	 *
	 * @return string
	 */
	private function site_id() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$port = wp_parse_url( home_url(), PHP_URL_PORT );
		$site = $port ? $host . ':' . $port : (string) $host;

		/** This filter is documented in includes/search/class-caidel-search-client.php */
		return (string) apply_filters( 'caidel_search_site_id', $site );
	}
}
