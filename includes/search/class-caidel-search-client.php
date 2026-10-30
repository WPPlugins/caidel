<?php
/**
 * HTTP client for the CAIDEL retrieval API.
 *
 * Returns an ordered list of product IDs, or a WP_Error. A WP_Error always means
 * "fall back to native WooCommerce search"; an empty array is a valid answer
 * meaning "nothing matched".
 *
 * Requests are GET: search is a read, which keeps the call idempotent, visible in
 * logs and cacheable by any proxy or CDN in front of the API.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Talks to the retrieval API, with caching and a circuit breaker.
 */
final class Caidel_Search_Client {

	/**
	 * Transient holding circuit breaker state.
	 */
	const CIRCUIT_TRANSIENT = 'caidel_search_circuit';

	/**
	 * Consecutive failures before the circuit opens.
	 */
	const FAILURE_THRESHOLD = 3;

	/**
	 * How long the circuit stays open, in seconds.
	 */
	const CIRCUIT_COOLDOWN = 300;

	/**
	 * How long a successful response is cached, in seconds.
	 */
	const CACHE_TTL = 120;

	/**
	 * Request timeout in seconds.
	 *
	 * Not configurable: the call blocks page rendering, and anything longer turns a
	 * slow search service into a slow storefront. Past this the request is abandoned
	 * and native WooCommerce search runs instead.
	 */
	const TIMEOUT = 1.0;

	/**
	 * Path appended to the CAIDEL Server origin.
	 */
	const ENDPOINT_PATH = 'v1/search';

	/**
	 * Plugin settings.
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param array $settings Plugin settings.
	 */
	public function __construct( array $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Whether the integration is configured and switched on.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return ! empty( $this->settings['enable_api_search'] ) && '' !== $this->endpoint();
	}

	/**
	 * The service origin.
	 *
	 * Exposed so the assistant endpoints reach the same deployment without a second
	 * copy of the origin rules, which would drift the first time one moved.
	 *
	 * @return string
	 */
	public function origin() {
		return trim( (string) $this->settings['remote_origin'] );
	}

	/**
	 * The search endpoint, derived from the configured CAIDEL Server.
	 *
	 * @return string
	 */
	public function endpoint() {
		$origin = $this->origin();
		$url    = '' === $origin ? '' : trailingslashit( $origin ) . self::ENDPOINT_PATH;

		/**
		 * Filters the search endpoint URL.
		 *
		 * The CAIDEL Server setting is restricted to HTTPS on a caidel.com host,
		 * because it also drives the dashboard link and the front-end embed origin.
		 * Override here to point at a service on another scheme, port or a loopback
		 * address, which is faster when the API runs on the same machine.
		 *
		 * @param string $url    Endpoint derived from the CAIDEL Server setting.
		 * @param string $origin The configured origin.
		 */
		return (string) apply_filters( 'caidel_search_api_url', $url, $origin );
	}

	/**
	 * Retrieve an ordered candidate set for a phrase.
	 *
	 * @param string $phrase  Search phrase.
	 * @param array  $filters Constraints for the service to apply before it ranks
	 *                        and cuts. Empty for the storefront, which filters with
	 *                        WooCommerce's own layered navigation.
	 * @return array|WP_Error Ordered product IDs, or WP_Error to fall back.
	 */
	public function search( $phrase, array $filters = array() ) {
		$phrase = trim( (string) $phrase );

		if ( '' === $phrase ) {
			return new WP_Error( 'caidel_search_empty_phrase', 'No search phrase.' );
		}

		if ( ! $this->is_enabled() ) {
			return new WP_Error( 'caidel_search_disabled', 'CAIDEL search is not configured.' );
		}

		$endpoint = $this->endpoint();

		if ( $this->circuit_is_open() ) {
			return new WP_Error( 'caidel_search_circuit_open', 'Circuit breaker is open.' );
		}

		$cache_key = $this->cache_key( $phrase, $filters );
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$url = add_query_arg(
			array_merge(
				array(
					'site'  => rawurlencode( $this->site_id() ),
					'query' => rawurlencode( $phrase ),
					'limit' => $this->limit(),
				),
				array_map( 'rawurlencode', array_map( 'strval', $filters ) )
			),
			$endpoint
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => $this->headers( self::target_of( $url ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->record_failure();

			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code < 200 || $code >= 300 ) {
			$this->record_failure();

			return new WP_Error( 'caidel_search_http_' . $code, 'Unexpected status from the search API.' );
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $decoded ) || ! array_key_exists( 'product_ids', $decoded ) || ! is_array( $decoded['product_ids'] ) ) {
			$this->record_failure();

			return new WP_Error( 'caidel_search_malformed', 'Malformed response from the search API.' );
		}

		$ids = $this->sanitize_ids( $decoded['product_ids'] );

		$this->record_success();
		set_transient( $cache_key, $ids, self::CACHE_TTL );

		return $ids;
	}

	/**
	 * Reduce a raw payload to trustworthy product IDs.
	 *
	 * The API is a network boundary. Order is preserved because it carries the
	 * ranking; duplicates keep their first position.
	 *
	 * @param array $raw Raw ID list.
	 * @return array
	 */
	private function sanitize_ids( array $raw ) {
		$ids = array();

		foreach ( $raw as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$id = (int) $value;

			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		return array_slice( $ids, 0, $this->limit() );
	}

	/**
	 * Request headers, signed when this shop holds a secret.
	 *
	 * @param string $target Request target — path and query — as it will be sent.
	 * @return array
	 */
	private function headers( $target = '' ) {
		return array_merge( array( 'Accept' => 'application/json' ), $this->signing( $target, '' ) );
	}

	/**
	 * The signature headers for a read, or nothing for a shop with no secret.
	 *
	 * Reads used to go unsigned on the argument that a catalogue is public.
	 * Once the backend served more than one shop that stopped being enough: two
	 * of the read routes ask the model, and an open read let anyone who knew the
	 * domain spend this shop's answers. Public because the assistant client
	 * signs through it rather than keeping a second copy of the secret.
	 *
	 * @param string $target  Request target — path and query — as it will be sent.
	 * @param string $payload Encoded body, or empty for a GET.
	 * @return array
	 */
	public function signing( $target, $payload ) {
		return Caidel_Sync_Client::signature_headers(
			$target,
			$payload,
			isset( $this->settings['site_key'] ) ? $this->settings['site_key'] : '',
			$this->site_id()
		);
	}

	/**
	 * The request target the backend will see for a URL: path, plus the query
	 * string exactly as this side is about to send it.
	 *
	 * @param string $url Full URL.
	 * @return string
	 */
	public static function target_of( $url ) {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		return '' === $query ? $path : $path . '?' . $query;
	}

	/**
	 * Identifier for this store, used by the API to select an index.
	 *
	 * @return string
	 */
	private function site_id() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$port = wp_parse_url( home_url(), PHP_URL_PORT );
		$site = $port ? $host . ':' . $port : (string) $host;

		/**
		 * Filters the site identifier sent to the search API.
		 *
		 * The API is scoped to one site and rejects anything else, so a staging or
		 * local copy pointed at a production index needs to override this.
		 *
		 * @param string $site Identifier derived from home_url().
		 */
		return (string) apply_filters( 'caidel_search_site_id', $site );
	}

	/**
	 * Maximum candidates to request.
	 *
	 * @return int
	 */
	private function limit() {
		$limit = (int) $this->settings['search_api_limit'];

		return max( 1, min( 200, $limit ? $limit : 60 ) );
	}

	/**
	 * Cache key for a phrase and its constraints.
	 *
	 * The filters are part of the key. Without them a search for boots under thirty
	 * euros would be served the cached answer to a search for boots, which is a
	 * wrong answer that looks entirely plausible.
	 *
	 * @param string $phrase  Search phrase.
	 * @param array  $filters Constraints sent to the service.
	 * @return string
	 */
	private function cache_key( $phrase, array $filters = array() ) {
		ksort( $filters );

		return 'caidel_search_' . md5(
			wp_json_encode(
				array(
					strtolower( $phrase ),
					$this->endpoint(),
					$this->limit(),
					$filters,
				)
			)
		);
	}

	/**
	 * Whether the breaker is currently open.
	 *
	 * @return bool
	 */
	private function circuit_is_open() {
		$state = get_transient( self::CIRCUIT_TRANSIENT );

		return is_array( $state ) && ! empty( $state['open_until'] ) && $state['open_until'] > time();
	}

	/**
	 * Count a failure, opening the breaker once the threshold is reached.
	 */
	private function record_failure() {
		$state = get_transient( self::CIRCUIT_TRANSIENT );
		$state = is_array( $state ) ? $state : array(
			'failures'   => 0,
			'open_until' => 0,
		);

		++$state['failures'];

		if ( $state['failures'] >= self::FAILURE_THRESHOLD ) {
			$state['open_until'] = time() + self::CIRCUIT_COOLDOWN;
			$state['failures']   = 0;
		}

		set_transient( self::CIRCUIT_TRANSIENT, $state, self::CIRCUIT_COOLDOWN * 2 );
	}

	/**
	 * Clear the failure count after a good response.
	 */
	private function record_success() {
		$state = get_transient( self::CIRCUIT_TRANSIENT );

		if ( is_array( $state ) && ! empty( $state['failures'] ) ) {
			delete_transient( self::CIRCUIT_TRANSIENT );
		}
	}
}
