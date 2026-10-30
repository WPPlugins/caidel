<?php
/**
 * The shop's vocabulary: the words shoppers and agents use, curated by the merchant.
 *
 * The backend builds it from the searches this shop shares — clustered by
 * meaning and mapped to the catalogue; nothing from any other shop is shown.
 * This class is the screen's side of it: a cached listing,
 * a build on request, and the merchant's decisions, each proxied over the
 * signed connection. Confirming an entry makes search understand those words
 * at once; the backend swaps its synonyms live.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Vocabulary screen handlers.
 */
class Caidel_Vocabulary {

	/**
	 * Nonce action for the Vocabulary screen.
	 */
	const NONCE = 'caidel_vocabulary';

	/**
	 * Transient: the last listing, so a page refresh is not a backend call.
	 */
	const LIST_TRANSIENT = 'caidel_vocabulary_list';

	/**
	 * Transient: how many entries wait for a decision, for the menu badge.
	 */
	const PENDING_TRANSIENT = 'caidel_vocabulary_pending';

	/**
	 * Transient: the confirmed pairs llms.txt and the MCP description carry.
	 */
	const PUBLIC_TRANSIENT = 'caidel_vocabulary_public';

	/**
	 * How long a listing is reused, in seconds.
	 */
	const LIST_TTL = 60;

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_action( 'wp_ajax_caidel_vocabulary_build', array( __CLASS__, 'ajax_build' ) );
		add_action( 'wp_ajax_caidel_vocabulary_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_caidel_vocabulary_decide', array( __CLASS__, 'ajax_decide' ) );
	}

	/**
	 * Why the screen cannot work yet, or an empty string.
	 *
	 * @return string
	 */
	public static function unavailable_reason() {
		if ( ! Caidel_Sync_Signup::is_connected() ) {
			return __( 'This shop is not connected to CAIDEL. Connect it in Settings and the vocabulary is built from what shoppers and agents search for.', 'caidel' );
		}

		$settings = get_option( Caidel_Plugin::OPTION_NAME, array() );

		if ( empty( $settings['analytics_enabled'] ) || empty( $settings['analytics_backend'] ) ) {
			return __( 'The vocabulary is built at the backend from the searches this shop records and sends there. Switch on both measurement permissions in Settings.', 'caidel' );
		}

		return '';
	}

	/**
	 * The signed client.
	 *
	 * @return Caidel_Sync_Client
	 */
	private static function client() {
		return new Caidel_Sync_Client( Caidel_Plugin::instance()->settings_for_sync() );
	}

	/**
	 * Everything the screen shows, from the backend or from the last minute's copy.
	 *
	 * @param bool $fresh Ask the backend regardless of the cached copy.
	 * @return array|WP_Error
	 */
	public static function listing( $fresh = false ) {
		if ( ! $fresh ) {
			$cached = get_transient( self::LIST_TRANSIENT );

			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$listing = self::client()->call( 'GET', '/v1/vocabulary' );

		if ( is_wp_error( $listing ) ) {
			return $listing;
		}

		$counts = isset( $listing['counts'] ) && is_array( $listing['counts'] ) ? $listing['counts'] : array();

		set_transient( self::LIST_TRANSIENT, $listing, self::LIST_TTL );
		set_transient( self::PENDING_TRANSIENT, isset( $counts['proposed'] ) ? (int) $counts['proposed'] : 0, DAY_IN_SECONDS );

		return $listing;
	}

	/**
	 * Entries waiting for a decision, for the menu badge. A transient read, never a request.
	 *
	 * @return int
	 */
	public static function pending_count() {
		return (int) get_transient( self::PENDING_TRANSIENT );
	}

	/**
	 * The confirmed pairs, for llms.txt and the MCP description.
	 *
	 * Cached for an hour like the rest of the discovery document, and empty —
	 * silently — when the shop is not connected or nothing is confirmed yet.
	 *
	 * @return array `[{term, variants}]`.
	 */
	public static function public_pairs() {
		$cached = get_transient( self::PUBLIC_TRANSIENT );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$pairs = array();

		if ( Caidel_Sync_Signup::is_connected() ) {
			$reply = self::client()->call( 'GET', '/v1/vocabulary/public' );

			if ( ! is_wp_error( $reply ) && isset( $reply['pairs'] ) && is_array( $reply['pairs'] ) ) {
				$pairs = $reply['pairs'];
			}
		}

		set_transient( self::PUBLIC_TRANSIENT, $pairs, HOUR_IN_SECONDS );

		return $pairs;
	}

	/**
	 * Forget the cached copies; the next read asks the backend.
	 */
	private static function forget() {
		delete_transient( self::LIST_TRANSIENT );
		delete_transient( self::PUBLIC_TRANSIENT );
	}

	/**
	 * Rebuild the vocabulary from the last window of searches.
	 */
	public static function ajax_build() {
		self::guard();

		$reply = self::client()->call( 'POST', '/v1/vocabulary/build', array() );
		self::forget();

		if ( is_wp_error( $reply ) ) {
			wp_send_json_error( array( 'message' => $reply->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'run'     => $reply,
				'message' => isset( $reply['message'] ) ? (string) $reply['message'] : __( 'Built.', 'caidel' ),
			)
		);
	}

	/**
	 * The current state, for the screen's poll.
	 */
	public static function ajax_status() {
		self::guard();

		$listing = self::listing( true );

		if ( is_wp_error( $listing ) ) {
			wp_send_json_error( array( 'message' => $listing->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'run'    => isset( $listing['run'] ) ? $listing['run'] : array(),
				'counts' => isset( $listing['counts'] ) ? $listing['counts'] : array(),
			)
		);
	}

	/**
	 * The merchant's word on one entry: confirm, ignore, set the shop's term, or merge.
	 */
	public static function ajax_decide() {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$id     = isset( $_POST['entry'] ) ? sanitize_text_field( wp_unslash( $_POST['entry'] ) ) : '';
		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$term   = isset( $_POST['term'] ) ? sanitize_text_field( wp_unslash( $_POST['term'] ) ) : null;
		$into   = isset( $_POST['into'] ) ? sanitize_text_field( wp_unslash( $_POST['into'] ) ) : '';
		$drop   = isset( $_POST['drop'] ) ? sanitize_text_field( wp_unslash( $_POST['drop'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! preg_match( '/^g-[0-9a-f]{8}$/', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'That entry no longer exists.', 'caidel' ) ) );
		}

		$body = array();

		if ( in_array( $status, array( 'proposed', 'confirmed', 'ignored' ), true ) ) {
			$body['status'] = $status;
		}
		if ( null !== $term ) {
			$body['shopTerm'] = mb_substr( $term, 0, 80 );
		}
		if ( '' !== $into && preg_match( '/^g-[0-9a-f]{8}$/', $into ) ) {
			$body['mergeInto'] = $into;
		}
		if ( '' !== $drop ) {
			// A phrase taken out of the group. The backend remembers it so the
			// next build does not put it straight back.
			$body['dropVariant'] = mb_substr( $drop, 0, 200 );
		}

		if ( ! $body ) {
			wp_send_json_error( array( 'message' => __( 'Nothing to change.', 'caidel' ) ) );
		}

		$reply = self::client()->call( 'POST', '/v1/vocabulary/' . rawurlencode( $id ), $body );
		self::forget();

		if ( is_wp_error( $reply ) ) {
			wp_send_json_error( array( 'message' => $reply->get_error_message() ) );
		}

		$message = __( 'Saved.', 'caidel' );

		if ( 'confirmed' === $status ) {
			$message = __( 'Confirmed. Search understands these words from now on, and the assistant answers with your term.', 'caidel' );
		} elseif ( 'ignored' === $status ) {
			$message = __( 'Ignored. It stays listed under Ignored in case you change your mind.', 'caidel' );
		} elseif ( ! empty( $body['mergeInto'] ) ) {
			$message = __( 'Merged.', 'caidel' );
		}

		wp_send_json_success(
			array(
				'entry'   => $reply,
				'message' => $message,
			)
		);
	}

	/**
	 * Nonce, capability, availability — or a JSON error and exit.
	 */
	private static function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'caidel' ) ), 403 );
		}

		$reason = self::unavailable_reason();

		if ( '' !== $reason ) {
			wp_send_json_error( array( 'message' => $reason ) );
		}
	}
}
