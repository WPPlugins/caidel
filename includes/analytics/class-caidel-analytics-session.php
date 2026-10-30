<?php
/**
 * Who is asking, and which bucket they are in.
 *
 * There is no cookie. The plugin counts what it was asked and what came of
 * it, never who was browsing: a person in a browser is recorded with no
 * session at all, and everything the dashboard reports about them is per
 * answer. That is a deliberate ceiling, and since 2026-09-14 it is also what
 * lets the plugin run on a European storefront without a consent banner —
 * nothing is stored on or read from the shopper's device for measurement.
 *
 * A session id exists only where the caller brought one. An API caller may
 * carry a correlation id of its own — `Mcp-Session-Id`, or `X-Caidel-Session`
 * — and the shop's own chat sends the conversation id it already keeps for
 * itself, in the tab's own memory, so that the turns of one conversation
 * group. Either way the value is kept only as a salted hash, so it groups
 * without telling us anything, and a caller that offers nothing is recorded
 * with no session rather than a freshly minted one: see `id()` for why the
 * invented alternative was worse than the gap.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Session identity, bucket assignment and client classification.
 */
final class Caidel_Analytics_Session {

	/**
	 * Session id for this request, resolved once.
	 *
	 * @var string|null
	 */
	private static $current = null;

	/**
	 * The holdout draw for a request that carries no session, made once.
	 *
	 * @var int|null
	 */
	private static $request_slot = null;

	/**
	 * Whether the merchant is recording at all.
	 *
	 * The filter is a seam for a merchant who wants to gate recording on
	 * something of their own. Nothing here needs consent — no cookie is set
	 * and nothing is read from the device — so the filter's default is simply
	 * the merchant's own switch.
	 *
	 * @return bool
	 */
	public static function is_recording() {
		$settings = get_option( 'caidel_settings', array() );
		$enabled  = ! empty( $settings['analytics_enabled'] );

		/**
		 * Filters whether analytics may be recorded for this request.
		 *
		 * @param bool $enabled Whether the merchant switched recording on.
		 */
		return (bool) apply_filters( 'caidel_analytics_consent', $enabled );
	}

	/**
	 * The session id for this request, if the caller brought one.
	 *
	 * Returns an empty string when recording is off, so callers cannot
	 * accidentally start grouping requests on a shop that said no.
	 *
	 * It also returns an empty string for any caller that offered no way to
	 * group its calls — every person in a browser, and an API caller without a
	 * session header — and that is the point rather than a gap. Minting one
	 * per request once produced a fresh id per call, so an agent asking six
	 * questions looked like six visits, and every per-visit rate was a fraction
	 * of the truth. An unknown session is recorded as unknown, and nothing
	 * divides by sessions any more: the rollup counts per answer.
	 *
	 * @return string
	 */
	public static function id() {
		if ( null !== self::$current ) {
			return self::$current;
		}

		self::$current = self::is_recording() ? self::from_header() : '';

		return self::$current;
	}

	/**
	 * A session id derived from a header the caller chose to send.
	 *
	 * Two headers say the same thing. `Mcp-Session-Id` is the one the Model
	 * Context Protocol already defines, so an MCP client sends it without being
	 * asked; `X-Caidel-Session` is for everything else — it is advertised in
	 * llms.txt, and the shop's own chat sends its conversation id in it.
	 *
	 * The value is hashed rather than stored. A caller's own conversation id is
	 * theirs and may well be meaningful — a thread id, a user reference, a
	 * customer's ticket number — and none of that belongs in a column the
	 * merchant's dashboard renders. Hashing keeps exactly the property we need,
	 * that equal inputs group, and discards the rest. Salting with the site's own
	 * key means the same client talking to two shops does not look like one
	 * visitor across both.
	 *
	 * @return string
	 */
	private static function from_header() {
		foreach ( array( 'HTTP_MCP_SESSION_ID', 'HTTP_X_CAIDEL_SESSION' ) as $key ) {
			if ( empty( $_SERVER[ $key ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Hashed below; the raw value is never stored or echoed.
			$raw = trim( (string) wp_unslash( $_SERVER[ $key ] ) );

			// A generous ceiling that still refuses to hash a megabyte of header.
			if ( '' === $raw || strlen( $raw ) > 512 ) {
				continue;
			}

			return substr( hash_hmac( 'sha256', $raw, wp_salt( 'caidel-analytics-session' ) ), 0, 32 );
		}

		return '';
	}

	/**
	 * A new session id.
	 *
	 * @return string
	 */
	public static function mint() {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * A session id, or an empty string if it is not one.
	 *
	 * @param string $candidate Untrusted value.
	 * @return string
	 */
	public static function normalise( $candidate ) {
		$candidate = strtolower( trim( (string) $candidate ) );

		return preg_match( '/^[0-9a-f]{32}$/', $candidate ) ? $candidate : '';
	}

	/**
	 * Which experiment bucket this request is in.
	 *
	 * Where the caller carries a session, assignment is a hash of it, so one
	 * conversation stays in one bucket without anything being stored. Where it
	 * does not — every person in a browser — the draw is made once per request,
	 * which is once per answer, and per answer is the unit every rate is
	 * computed in. The share is a filter and defaults to zero: no shopper is
	 * served the worse experience unless somebody deliberately asks for that,
	 * and the seam exists now because adding it later would mean every
	 * historical comparison had been computed without it.
	 *
	 * @param string $session_id Session id, or empty.
	 * @return string `control` or `treatment`.
	 */
	public static function bucket( $session_id ) {
		/**
		 * Filters the percentage of answers served native WooCommerce search.
		 *
		 * @param int $percent Whole percent, 0-100.
		 */
		$percent = (int) apply_filters( 'caidel_analytics_holdout_percent', 0 );
		$percent = max( 0, min( 100, $percent ) );

		if ( 0 === $percent ) {
			return 'treatment';
		}

		if ( '' !== $session_id ) {
			$slot = hexdec( substr( hash( 'sha256', 'caidel-holdout|' . $session_id ), 0, 4 ) ) % 100;
		} else {
			if ( null === self::$request_slot ) {
				self::$request_slot = random_int( 0, 99 );
			}

			$slot = self::$request_slot;
		}

		return $slot < $percent ? 'control' : 'treatment';
	}

	/**
	 * Callers that say what they are, and what they say they are for.
	 *
	 * The AI vendors converged on a convention worth relying on: a plain bot name
	 * means indexing or training, a `-User` suffix means a person asked for this
	 * right now. OpenAI publishes GPTBot (training), OAI-SearchBot (search) and
	 * ChatGPT-User ("certain user actions… not used for crawling the web in an
	 * automatic fashion"); Anthropic publishes ClaudeBot, Claude-SearchBot and
	 * Claude-User. They declare honestly because they want site owners to block
	 * training crawls *without* blocking user-initiated fetches, so the incentive
	 * runs our way.
	 *
	 * That convention is the agent/crawler split. Matching is on a lowercased
	 * substring of the user agent; the value stored is the canonical token on the
	 * right, never anything taken from the header itself.
	 *
	 * @return array Lowercased needle => array( canonical name, visitor type ).
	 */
	private static function signatures() {
		$signatures = array(
			// Someone asked a question and the assistant went to look.
			'chatgpt-user'       => array( 'ChatGPT-User', 'agent' ),
			'oai-adsbot'         => array( 'OAI-AdsBot', 'agent' ),
			'claude-user'        => array( 'Claude-User', 'agent' ),
			'perplexity-user'    => array( 'Perplexity-User', 'agent' ),
			'amzn-user'          => array( 'Amzn-User', 'agent' ),
			'mistralai-user'     => array( 'MistralAI-User', 'agent' ),
			'duckassistbot'      => array( 'DuckAssistBot', 'agent' ),

			// Indexing and training crawls. Nobody is waiting on these.
			'gptbot'             => array( 'GPTBot', 'crawler' ),
			'oai-searchbot'      => array( 'OAI-SearchBot', 'crawler' ),
			'claude-searchbot'   => array( 'Claude-SearchBot', 'crawler' ),
			'claudebot'          => array( 'ClaudeBot', 'crawler' ),
			'anthropic-ai'       => array( 'ClaudeBot', 'crawler' ),
			'perplexitybot'      => array( 'PerplexityBot', 'crawler' ),
			'amzn-searchbot'     => array( 'Amzn-SearchBot', 'crawler' ),
			'googlebot'          => array( 'Googlebot', 'crawler' ),
			'google-extended'    => array( 'Google-Extended', 'crawler' ),
			'bingbot'            => array( 'bingbot', 'crawler' ),
			'applebot'           => array( 'Applebot', 'crawler' ),
			'amazonbot'          => array( 'Amazonbot', 'crawler' ),
			'bytespider'         => array( 'Bytespider', 'crawler' ),
			'ccbot'              => array( 'CCBot', 'crawler' ),
			'meta-externalagent' => array( 'meta-externalagent', 'crawler' ),
			'facebookbot'        => array( 'FacebookBot', 'crawler' ),
			'yandexbot'          => array( 'YandexBot', 'crawler' ),
			'baiduspider'        => array( 'Baiduspider', 'crawler' ),
			'duckduckbot'        => array( 'DuckDuckBot', 'crawler' ),

			/*
			 * xAI is the exception to everything above, and the entry that should
			 * be trusted least. It publishes no crawler documentation, no user
			 * agent and no IP range, so unlike every other line here these come
			 * from third-party crawler directories rather than the vendor. Reports
			 * are consistent that Grok's retrieval traffic arrives with ordinary
			 * Chrome and Safari user agents from rotating residential addresses,
			 * which is indistinguishable from a person at this layer.
			 *
			 * They are listed anyway because they cost nothing and catch the
			 * honest case. What matters is the inverse: no Grok in the data is not
			 * evidence that Grok is absent, and the dashboard must never be read
			 * that way.
			 */
			'grokbot'            => array( 'GrokBot', 'crawler' ),
			'xai-grok'           => array( 'xAI-Grok', 'agent' ),
			'grok-deepsearch'    => array( 'Grok-DeepSearch', 'agent' ),
		);

		/**
		 * Filters the callers this shop recognises by name.
		 *
		 * New agents appear faster than plugin releases do, so the list is a
		 * starting point rather than a fixed truth.
		 *
		 * @param array $signatures Lowercased needle => array( name, type ).
		 */
		return (array) apply_filters( 'caidel_analytics_bot_signatures', $signatures );
	}

	/**
	 * Who is asking, as far as we can tell.
	 *
	 * Three populations that must never be added together: a browser session, a
	 * crawler indexing the shop, and an agent acting for someone. A
	 * click-through rate that quietly includes Googlebot is not a click-through
	 * rate.
	 *
	 * ## `browser` does not mean human
	 *
	 * It means a real browser, which is a person or an agent driving a
	 * browser, and nothing here can tell those apart. An extension-driven agent
	 * has a real user agent, real cookies and real JavaScript, and
	 * `navigator.webdriver` is false for it — that flag catches Playwright and
	 * Puppeteer, not extensions. The only signals that would discriminate are
	 * behavioural biometrics, which are an arms race, need instrumentation this
	 * plugin does not do, and contradict its own promise not to fingerprint
	 * anyone. So the column is honest about being a guess and the interface says
	 * so.
	 *
	 * The user agent is read *before* the surface is considered. Doing it the
	 * other way — the API surface short-circuiting straight to `agent` — meant a
	 * crawler hitting the API was filed as an agent, and the declared name was
	 * never captured on the one surface where it matters most.
	 *
	 * Classification is for measurement only. Nothing served ever varies by it;
	 * serving bots different content is cloaking.
	 *
	 * @param string $surface `api`, `on_site`, `none`, or empty to judge on the
	 *                        user agent alone — which is what a landing click
	 *                        needs, since the link came from an agent but the
	 *                        click did not.
	 * @return array `visitor` and `visitor_name`; the name is empty unless the
	 *               caller declared itself.
	 */
	public static function visitor( $surface ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Lowercased and matched against the closed list above; the raw value is never stored or printed.
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		foreach ( self::signatures() as $needle => $signature ) {
			if ( '' !== $agent && false !== strpos( $agent, (string) $needle ) ) {
				return array(
					// Sanitised even though it comes from our own list, because the
					// list is filterable and this ends up rendered in wp-admin.
					'visitor'      => 'agent' === $signature[1] ? 'agent' : 'crawler',
					'visitor_name' => substr( sanitize_text_field( (string) $signature[0] ), 0, 32 ),
				);
			}
		}

		/*
		 * The convention, for the vendors this list has not caught up with. Every
		 * documented user-initiated agent so far is `<vendor>-User`, so a user
		 * agent carrying that shape is read as an agent even when the name is not
		 * recognised. Without this, each new assistant is filed as a person until
		 * somebody notices and ships a release — which is exactly what had been
		 * happening to ChatGPT-User and Perplexity-User.
		 *
		 * The name is deliberately left empty rather than captured from the
		 * header. Putting a slice of an attacker-controlled string into a column
		 * wp-admin renders is the one thing this column must never do, and "an
		 * agent, unnamed" is already the useful half of the answer.
		 */
		if ( '' !== $agent && preg_match( '/[a-z0-9]-user\b/', $agent ) ) {
			return array(
				'visitor'      => 'agent',
				'visitor_name' => '',
			);
		}

		$undeclared = array(
			'visitor'      => 'browser',
			'visitor_name' => '',
		);

		if ( 'api' === $surface ) {
			// Nothing reaches the agent API by accident, so an undeclared caller
			// there is a program even though it did not say which.
			$undeclared['visitor'] = 'agent';

			return $undeclared;
		}

		if ( '' === $agent ) {
			$undeclared['visitor'] = 'crawler';

			return $undeclared;
		}

		// Generic markers, checked last so a declared name always wins: ClaudeBot
		// contains "bot" and would otherwise be filed as an anonymous crawler.
		$markers = array( 'bot', 'crawler', 'spider', 'slurp', 'facebookexternalhit', 'python-requests', 'curl/', 'wget', 'headlesschrome' );

		foreach ( $markers as $marker ) {
			if ( false !== strpos( $agent, $marker ) ) {
				$undeclared['visitor'] = 'crawler';

				return $undeclared;
			}
		}

		return $undeclared;
	}
}
