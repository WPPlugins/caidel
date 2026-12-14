<?php
/**
 * Signed HTTP to the CAIDEL service.
 *
 * Everything here writes: the corpus that answers every shopper, and the events
 * that later become suggested product copy. That is a different kind of request
 * from a search, so it is signed rather than merely sent.
 *
 * The signature covers the path, a timestamp and the exact bytes of the body.
 * Each of the three earns its place: the body so a proxy cannot alter a payload
 * without invalidating it, the path so a captured request cannot be replayed
 * against a different endpoint, and the timestamp so a captured request stops
 * working within minutes. A bearer token gives none of the three.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Talks to the sync and ingest endpoints.
 */
final class Caidel_Sync_Client {

	/**
	 * Request timeout, in seconds.
	 *
	 * Longer than the search client's, and deliberately: a commit rebuilds both
	 * indices before it answers. Nothing a shopper is waiting for happens here.
	 */
	const TIMEOUT = 30;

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
	 * Whether sync is configured well enough to attempt.
	 *
	 * Connected is enough. This used to also require the analytics switch, which
	 * gated the *catalogue* — the thing that answers every search — behind the
	 * merchant's consent to share *shopper* data. Those are different decisions,
	 * and a shop that declines the second still wants its products found. The
	 * analytics switch is checked where analytics are sent, in drain_events().
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return '' !== trim( (string) $this->settings['site_key'] );
	}

	/**
	 * Open a sync session.
	 *
	 * @param string $mode  `full` or `delta`.
	 * @param array  $kinds Record kinds a full snapshot enumerated.
	 * @return array|WP_Error
	 */
	public function open( $mode = 'delta', array $kinds = array() ) {
		// `kinds` names what a full snapshot enumerated, so a kind it sends none
		// of is replaced with nothing rather than left as it was. `environment`
		// rides along so CAIDEL can tell which versions a shop runs without an
		// endpoint of its own: the call already happens on every sync run.
		return $this->send(
			'POST',
			'/v1/sync/session',
			array(
				'mode'        => $mode,
				'kinds'       => array_values( $kinds ),
				'environment' => self::environment(),
				'syncReport'  => self::sync_report(),
			)
		);
	}

	/**
	 * The shop's own view of its sync, for the staff console.
	 *
	 * Only the shop knows what is still queued, whether its scheduled tasks
	 * run, and which runs failed before reaching CAIDEL. Rides along with the
	 * session like `environment`; a server that does not read it ignores it.
	 *
	 * @return array
	 */
	public static function sync_report() {
		if ( ! class_exists( 'Caidel_Sync_Outbox' ) ) {
			return array();
		}

		$status = Caidel_Sync_Outbox::status();
		$next   = wp_next_scheduled( Caidel_Sync_Outbox::CRON_HOOK );

		return array(
			'queued'       => isset( $status['queued'] ) ? (int) $status['queued'] : 0,
			'parked'       => isset( $status['parked'] ) ? (int) $status['parked'] : 0,
			'lastOk'       => ! empty( $status['last_ok'] ) ? gmdate( 'c', (int) $status['last_ok'] ) : '',
			'lastError'    => isset( $status['last_error'] ) ? (string) $status['last_error'] : '',
			'cronDisabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'cronNext'     => $next ? gmdate( 'c', (int) $next ) : '',
			'fullSync'     => Caidel_Sync_Outbox::progress(),
			'recent'       => array_slice( Caidel_Sync_Outbox::history(), 0, 10 ),
		);
	}

	/**
	 * The shop's name and the versions it runs.
	 *
	 * Sent at registration and with every sync session, and shown in a support
	 * request's diagnostics. Nothing here is secret or about a shopper.
	 *
	 * @return array
	 */
	public static function environment() {
		return array(
			// Stored entity-encoded by WordPress; sent as the merchant typed it.
			'site_name'      => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'plugin_version' => Caidel_Plugin::VERSION,
			'wp_version'     => (string) get_bloginfo( 'version' ),
			'wc_version'     => function_exists( 'WC' ) && is_object( WC() ) && isset( WC()->version ) ? (string) WC()->version : '',
			'php_version'    => PHP_VERSION,
		);
	}

	/**
	 * Send a batch of records.
	 *
	 * @param string $sync_id Session id.
	 * @param array  $records Records.
	 * @return array|WP_Error
	 */
	public function records( $sync_id, array $records ) {
		return $this->send(
			'PUT',
			'/v1/sync/records',
			array(
				'syncId'  => $sync_id,
				'records' => $records,
			)
		);
	}

	/**
	 * Apply a session and rebuild.
	 *
	 * @param string $sync_id Session id.
	 * @return array|WP_Error
	 */
	public function commit( $sync_id ) {
		return $this->send( 'POST', '/v1/sync/commit', array( 'syncId' => $sync_id ) );
	}

	/**
	 * What the service believes it holds.
	 *
	 * @return array|WP_Error
	 */
	public function state() {
		return $this->send( 'GET', '/v1/sync/state', null );
	}

	/**
	 * Ship analytics events.
	 *
	 * @param array $events Events.
	 * @return array|WP_Error
	 */
	public function events( array $events ) {
		return $this->send( 'POST', '/v1/events', array( 'events' => $events ) );
	}

	/**
	 * One signed call to any backend route, for the screens that read and write
	 * the shop's own state there — suggestions and support today.
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $path    Request target, path and query.
	 * @param array|null $body    JSON body, or null for none.
	 * @param int        $timeout Seconds; shorter for a read a page load waits on.
	 * @return array|WP_Error
	 */
	public function call( $method, $path, $body = null, $timeout = self::TIMEOUT ) {
		return $this->send( $method, $path, $body, $timeout );
	}

	/**
	 * Sign and perform one request.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Request target — the path and any query string.
	 *                           All of it is signed; the backend signs the same,
	 *                           so a GET with a query cannot verify unless it is.
	 * @param array|null $body    JSON body, or null for none.
	 * @param int        $timeout Seconds.
	 * @return array|WP_Error
	 */
	private function send( $method, $path, $body, $timeout = self::TIMEOUT ) {
		$key = trim( (string) $this->settings['site_key'] );

		if ( '' === $key ) {
			return new WP_Error( 'caidel_sync_no_key', __( 'This shop is not connected to CAIDEL.', 'caidel' ) );
		}

		$payload   = null === $body ? '' : (string) wp_json_encode( $body );
		$timestamp = (string) time();

		return $this->request(
			$method,
			$path,
			$payload,
			array(
				'X-Caidel-Site'      => $this->site_id(),
				'X-Caidel-Timestamp' => $timestamp,
				'X-Caidel-Signature' => hash_hmac( 'sha256', $path . "\n" . $timestamp . "\n" . $payload, $key ),
			),
			$timeout
		);
	}

	/**
	 * An unsigned request, for the two calls made before a secret exists.
	 *
	 * @param string $path Request target.
	 * @param array  $body JSON body.
	 * @return array|WP_Error
	 */
	private function send_unsigned( $path, array $body ) {
		return $this->request( 'POST', $path, (string) wp_json_encode( $body ), array() );
	}

	/**
	 * The HTTP call itself, and the one place a refusal on terms is noticed.
	 *
	 * A 402 means the backend still knows us and will not serve us: the trial
	 * ended, by date or by answers. That is recorded here, on the way past, so
	 * the merchant is told even if the only thing that ever talks to the backend
	 * is an hourly cron job nobody watches.
	 *
	 * @param string $method  HTTP method.
	 * @param string $path    Request target.
	 * @param string $payload Encoded body, or empty.
	 * @param array  $headers Extra headers.
	 * @param int    $timeout Seconds.
	 * @return array|WP_Error
	 */
	private function request( $method, $path, $payload, array $headers, $timeout = self::TIMEOUT ) {
		$origin = $this->origin();

		if ( '' === $origin ) {
			return new WP_Error( 'caidel_sync_unconfigured', __( 'No CAIDEL server is configured.', 'caidel' ) );
		}

		$response = wp_remote_request(
			$origin . $path,
			array(
				'method'  => $method,
				'timeout' => max( 1, (int) $timeout ),
				'headers' => array_merge(
					array(
						'Content-Type' => 'application/json',
						'Accept'       => 'application/json',
					),
					$headers
				),
				'body'    => '' === $payload ? null : $payload,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$detail = is_array( $json ) && isset( $json['detail'] ) ? (string) $json['detail'] : 'HTTP ' . $code;

			if ( 402 === $code ) {
				Caidel_Sync_Signup::note_refusal( $detail );
			}

			return new WP_Error( 'caidel_sync_http_' . $code, $detail );
		}

		return is_array( $json ) ? $json : array();
	}

	/**
	 * The three headers that prove a request came from this shop.
	 *
	 * Shared with the search and assistant clients, which sign their reads with
	 * the same secret since the backend started serving more than one shop: a
	 * read of a shop's catalogue is public, but a read that asks the model costs
	 * that shop an answer, and an open read let anyone who knew the domain spend
	 * them.
	 *
	 * @param string $target  Request target: path plus query string, as sent.
	 * @param string $payload Encoded body, or empty for a GET.
	 * @param string $secret  The shop's secret.
	 * @param string $site    The canonical host being signed for.
	 * @return array Headers, or an empty array when there is no secret.
	 */
	public static function signature_headers( $target, $payload, $secret, $site ) {
		$secret = trim( (string) $secret );

		if ( '' === $secret ) {
			return array();
		}

		$timestamp = (string) time();

		return array(
			'X-Caidel-Site'      => (string) $site,
			'X-Caidel-Timestamp' => $timestamp,
			'X-Caidel-Signature' => hash_hmac( 'sha256', $target . "\n" . $timestamp . "\n" . $payload, $secret ),
		);
	}

	// --- signup ------------------------------------------------------------------

	/**
	 * Ask for a challenge. Unsigned: there is no secret yet.
	 *
	 * Carries who to talk to about this shop — the site's name, its admin
	 * email, the person pressing Connect — and the versions it runs, so CAIDEL
	 * can open an account for it and support it. The Connect button says so
	 * before it is pressed.
	 *
	 * @param string $host    The canonical host to register.
	 * @param array  $contact `email` and `contact_name`.
	 * @return array|WP_Error `host`, `challenge`, `paths`, `expiresAt`.
	 */
	public function register( $host, array $contact = array() ) {
		$environment = self::environment();

		return $this->send_unsigned(
			'/v1/register',
			array(
				'host'           => (string) $host,
				'site_name'      => $environment['site_name'],
				'email'          => isset( $contact['email'] ) ? (string) $contact['email'] : '',
				'contact_name'   => isset( $contact['contact_name'] ) ? (string) $contact['contact_name'] : '',
				'plugin_version' => $environment['plugin_version'],
				'wp_version'     => $environment['wp_version'],
				'wc_version'     => $environment['wc_version'],
				'php_version'    => $environment['php_version'],
			)
		);
	}

	/**
	 * Ask the backend to fetch the challenge and, if it matches, issue a secret.
	 *
	 * @param string $host The canonical host.
	 * @return array|WP_Error `host`, `secret`, `trialEndsAt`, `credits`.
	 */
	public function verify( $host ) {
		return $this->send_unsigned( '/v1/register/verify', array( 'host' => (string) $host ) );
	}

	/**
	 * Credits and days. The backend never includes what an answer costs it.
	 *
	 * @return array|WP_Error
	 */
	public function account() {
		return $this->send( 'GET', '/v1/account', null );
	}

	/**
	 * Erase this shop's content and its shoppers' data from the backend.
	 *
	 * The backend keeps the account, the subscription and the usage meters.
	 *
	 * @param int $timeout Seconds. Short when nobody can act on a failure.
	 * @return array|WP_Error
	 */
	public function unpair( $timeout = self::TIMEOUT ) {
		return $this->send( 'POST', '/v1/unpair', null, $timeout );
	}

	/**
	 * The service origin.
	 *
	 * @return string
	 */
	private function origin() {
		return untrailingslashit( trim( (string) $this->settings['remote_origin'] ) );
	}

	/**
	 * How this shop identifies itself, matching the search client exactly.
	 *
	 * The canonical host — and, once connected, the host it connected as, which
	 * `Caidel_Sync_Signup` substitutes through the filter. Three clients used to
	 * derive this separately from `home_url()`; they now agree by construction.
	 *
	 * @return string
	 */
	private function site_id() {
		/** This filter is documented in includes/search/class-caidel-search-client.php */
		return (string) apply_filters( 'caidel_search_site_id', Caidel_Sync_Signup::canonical_host() );
	}
}
