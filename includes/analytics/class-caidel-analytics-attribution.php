<?php
/**
 * Connecting a link we handed out to the visit that followed it.
 *
 * An agent asks this shop for products, gets a list, and hands a link to a
 * person. That person may open it hours later, on another device, in a browser
 * that has never seen this shop. There is no cookie to read, no referrer worth
 * trusting and no session to join: the only thing that can carry the connection
 * is the link itself.
 *
 * So product URLs leave here carrying a short signed token, and the landing page
 * spends it: it records the click against the query that produced the link, and
 * puts the same token into the page's add-to-cart form, so the basket — and the
 * order after it — can be joined to the same answer. Nothing is stored on the
 * shopper's device at any point; the token travels in the link, then in the
 * page, then in the cart. A line of script takes it back out of the address bar
 * so what a shopper copies or bookmarks is the page, not the token.
 *
 * ## What the token deliberately does not contain
 *
 * Not the session. Both agent endpoints answer with `Cache-Control: public`, so a
 * proxy may serve one response to many callers — and a session id inside a shared
 * response would attribute a dozen strangers' clicks to whoever happened to ask
 * first. The query id has the same exposure and does not have the same problem:
 * those callers really did make the same query, so collapsing them onto one query
 * event is a loss of precision rather than a false statement about a person.
 *
 * That caching has a second consequence worth writing down: a request answered by
 * a CDN never reaches PHP, so it is not recorded at all and carries the first
 * caller's token. Agent-channel figures are a floor, and this is one of the
 * reasons why.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Signs, tags, and spends attribution tokens.
 */
final class Caidel_Analytics_Attribution {

	/**
	 * Query parameter carrying the token.
	 */
	const PARAM = 'cd';

	/**
	 * Form field and button attribute carrying the token into add-to-cart.
	 *
	 * As `data-caidel_cd` on a results-page button, which WooCommerce's own
	 * add-to-cart script posts along with the product id; as a hidden field in
	 * the product page's form. Both arrive as the same POST key.
	 */
	const FIELD = 'caidel_cd';

	/**
	 * The token this page landed with, kept for the add-to-cart form.
	 *
	 * @var string
	 */
	private static $landed = '';

	/**
	 * How long a token stays valid, in seconds.
	 *
	 * Thirty days, because the journey this exists to measure is exactly the slow
	 * one: an agent gives someone a link and they buy on the weekend. Shorter
	 * would discard the cases that motivated the mechanism.
	 */
	const MAX_AGE = 2592000;

	/**
	 * Endpoints a token can name, by wire code.
	 *
	 * Derived from Caidel_Analytics_Recorder::ENDPOINT_SURFACE rather than kept
	 * as a second list: that array is already append-only and already excludes
	 * `unattributed`, which never mints a link, and duplicating its order here by
	 * hand is exactly the kind of drift that made `channel` too coarse in the
	 * first place. Computed once, not per call — this runs on every product URL
	 * a response hands out.
	 *
	 * @var array
	 */
	private static $codes = null;

	/**
	 * The codec, computed once.
	 *
	 * @return array
	 */
	private static function codes() {
		if ( null === self::$codes ) {
			self::$codes = array_values(
				array_diff( array_keys( Caidel_Analytics_Recorder::ENDPOINT_SURFACE ), array( 'unattributed' ) )
			);
		}

		return self::$codes;
	}

	/**
	 * A signed token naming a query and the endpoint that answered it.
	 *
	 * @param string $query_id Query id.
	 * @param string $endpoint Endpoint.
	 * @return string Token, or an empty string when there is nothing to sign.
	 */
	public static function token( $query_id, $endpoint ) {
		$query_id = strtolower( (string) $query_id );
		$code     = array_search( $endpoint, self::codes(), true );

		if ( ! preg_match( '/^[0-9a-f]{32}$/', $query_id ) || false === $code ) {
			// Said out loud under WP_DEBUG: a refused token and a working one used
			// to produce the same untagged URL, and a broken caller was invisible
			// by construction (known issue #4).
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug builds only.
				error_log( sprintf( 'CAIDEL: no attribution token for query_id=%s endpoint=%s (%s)', $query_id, $endpoint, false === $code ? 'unknown endpoint' : 'query id is not 32 hex characters' ) );
			}

			return '';
		}

		// Packed rather than delimited: 16 bytes of query id, one of endpoint, four
		// of timestamp, eight of signature. 29 bytes is 39 characters of base64url,
		// against about 120 for the readable spelling of the same thing — and this
		// rides on every product URL the shop hands out.
		$raw = hex2bin( $query_id ) . chr( (int) $code ) . pack( 'N', time() );

		return self::encode( $raw . self::sign( $raw ) );
	}

	/**
	 * What a token says, if it is one of ours and still current.
	 *
	 * @param string $token Untrusted token.
	 * @return array|false `query_id`, `endpoint`, `issued_at`, or false.
	 */
	public static function read( $token ) {
		$decoded = self::decode( (string) $token );

		if ( 29 !== strlen( $decoded ) ) {
			return false;
		}

		$raw       = substr( $decoded, 0, 21 );
		$signature = substr( $decoded, 21 );

		if ( ! hash_equals( self::sign( $raw ), $signature ) ) {
			return false;
		}

		$issued = unpack( 'N', substr( $raw, 17, 4 ) );
		$issued = is_array( $issued ) ? (int) reset( $issued ) : 0;

		if ( $issued <= 0 || ( time() - $issued ) > self::MAX_AGE ) {
			return false;
		}

		$code  = ord( substr( $raw, 16, 1 ) );
		$codes = self::codes();

		if ( ! isset( $codes[ $code ] ) ) {
			return false;
		}

		return array(
			'query_id'  => bin2hex( substr( $raw, 0, 16 ) ),
			'endpoint'  => $codes[ $code ],
			'issued_at' => $issued,
		);
	}

	/**
	 * A product URL with the token attached.
	 *
	 * @param string $url      Product URL.
	 * @param string $query_id Query id.
	 * @param string $endpoint Endpoint.
	 * @return string
	 */
	public static function tag_url( $url, $query_id, $endpoint ) {
		$token = self::token( $query_id, $endpoint );

		if ( '' === $token || '' === (string) $url ) {
			return (string) $url;
		}

		return add_query_arg( self::PARAM, $token, (string) $url );
	}

	/**
	 * Every product URL in a response payload, tagged.
	 *
	 * @param array  $payload  Payload with a `products` list.
	 * @param string $query_id Query id.
	 * @param string $endpoint Endpoint.
	 * @return array
	 */
	public static function tag_payload( $payload, $query_id, $endpoint ) {
		if ( ! is_array( $payload ) || empty( $payload['products'] ) || ! is_array( $payload['products'] ) ) {
			return $payload;
		}

		foreach ( $payload['products'] as $index => $product ) {
			if ( is_array( $product ) && ! empty( $product['url'] ) ) {
				$payload['products'][ $index ]['url'] = self::tag_url( $product['url'], $query_id, $endpoint );
			}
		}

		return $payload;
	}

	/**
	 * Spend a token that arrived on a page request.
	 *
	 * Records the click, then lets the page render as itself with the token
	 * carried into its add-to-cart form. It used to redirect to the clean URL
	 * and set a cookie for the basket to find; without a cookie the page is the
	 * only place the token can wait, so the page keeps it. The canonical link
	 * already names the clean URL, a script tidies the address bar, and the
	 * response is marked no-cache so a full-page cache never serves one
	 * shopper's token to the next.
	 */
	public static function handle_landing() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A signed token on a public link, verified below; there is no state change to protect.
		$token = isset( $_GET[ self::PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ) : '';

		if ( '' === $token ) {
			return;
		}

		// Whatever the token turns out to be, the address bar is cleaned: a
		// stale or foreign token is not worth a redirect, and not worth sharing.
		add_action( 'wp_head', array( __CLASS__, 'render_clean_address' ), 0 );

		$claim = self::read( $token );

		if ( ! $claim ) {
			return;
		}

		// The endpoint says which door produced the link; it does not say who
		// walked through it. A person clicking an agent's link is a browser,
		// and counting them as an agent would make every api-endpoint click
		// look automated — so the visitor is judged on this request's own user
		// agent, with the surface deliberately left out of it.
		$visitor = Caidel_Analytics_Session::visitor( '' );

		Caidel_Analytics_Recorder::record(
			'click',
			$claim['endpoint'],
			array(
				'query_id'     => $claim['query_id'],
				'product_id'   => is_singular( 'product' ) ? get_queried_object_id() : 0,
				'visitor'      => $visitor['visitor'],
				'visitor_name' => $visitor['visitor_name'],
				'payload'      => array( 'age' => time() - $claim['issued_at'] ),
			)
		);

		self::$landed = $token;

		nocache_headers();
		add_action( 'woocommerce_before_add_to_cart_button', array( __CLASS__, 'render_carry' ) );
	}

	/**
	 * The hidden field that carries the landing token into the basket.
	 */
	public static function render_carry() {
		if ( '' === self::$landed ) {
			return;
		}

		echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( self::$landed ) . '">';
	}

	/**
	 * Take the token out of the address bar once the page has it.
	 */
	public static function render_clean_address() {
		$requested = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

		if ( '' === $requested ) {
			return;
		}

		$clean = remove_query_arg( self::PARAM, $requested );

		wp_print_inline_script_tag(
			'if(window.history&&window.history.replaceState){try{window.history.replaceState(null,"",' . wp_json_encode( $clean ) . ');}catch(e){}}'
		);
	}

	/**
	 * The attribution an add-to-cart request carries, if it carries one.
	 *
	 * Read from the POST body — the product page's hidden field, or the
	 * attribute a results-page button posts — and verified like any other
	 * token. A request without one, or with one that does not verify, is a
	 * basket addition CAIDEL cannot claim.
	 *
	 * @return array|null `query_id` and `endpoint`, or null.
	 */
	public static function claim_from_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- A signed token, verified by read(); it changes nothing and only says which answer this basket followed.
		$token = isset( $_POST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) : '';

		if ( '' === $token ) {
			return null;
		}

		$claim = self::read( $token );

		return $claim ? array(
			'query_id' => $claim['query_id'],
			'endpoint' => $claim['endpoint'],
		) : null;
	}

	/**
	 * Signature over the packed claim.
	 *
	 * @param string $raw Packed claim.
	 * @return string Eight raw bytes.
	 */
	private static function sign( $raw ) {
		return substr( hash_hmac( 'sha256', $raw, wp_salt( 'caidel_attribution' ), true ), 0, 8 );
	}

	/**
	 * URL-safe base64 without padding.
	 *
	 * @param string $binary Raw bytes.
	 * @return string
	 */
	private static function encode( $binary ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding 29 bytes of signed binary for a URL, not obfuscating code.
		return rtrim( strtr( base64_encode( $binary ), '+/', '-_' ), '=' );
	}

	/**
	 * Inverse of encode().
	 *
	 * @param string $token Token.
	 * @return string Raw bytes, empty when it is not decodable.
	 */
	private static function decode( $token ) {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $token ) ) {
			return '';
		}

		$padded = strtr( $token, '-_', '+/' ) . str_repeat( '=', ( 4 - ( strlen( $token ) % 4 ) ) % 4 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding our own token; the signature is checked before anything in it is used.
		$decoded = base64_decode( $padded, true );

		return is_string( $decoded ) ? $decoded : '';
	}
}
