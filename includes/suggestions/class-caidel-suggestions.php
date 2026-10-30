<?php
/**
 * Product copy suggestions: the plugin side of a loop that runs at the backend.
 *
 * The backend holds the events, the encoder and the model, so it is where a
 * draft is detected and written. This class is what a merchant touches: it asks
 * the backend to look, shows what it found, and — on Accept — writes the text
 * into the product the way an editor would, with a revision, a provenance note
 * and a queued delta so the index learns the new wording. The loop is not
 * closed when the merchant clicks; it is closed when the index has it
 * (docs/suggestions/README.md §5).
 *
 * Draft state lives at the backend. This side keeps two things only: the
 * provenance of what it applied, on the product, and a count for the menu badge.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads drafts, applies decisions, writes product text.
 */
final class Caidel_Suggestions {

	/**
	 * Nonce action for the Suggestions screen.
	 */
	const NONCE = 'caidel_suggestions';

	/**
	 * Post meta holding what was applied and what it replaced.
	 */
	const META = '_caidel_suggestion';

	/**
	 * Transient: how many drafts wait, for the menu badge.
	 */
	const PENDING_TRANSIENT = 'caidel_suggestions_pending';

	/**
	 * Transient: the last listing, so a page refresh is not a backend call.
	 */
	const LIST_TRANSIENT = 'caidel_suggestions_list';

	/**
	 * How long a listing is reused, in seconds.
	 */
	const LIST_TTL = 60;

	/**
	 * Register hooks.
	 */
	public static function register() {
		// WooCommerce products do not keep revisions. An applied suggestion is a
		// text change a merchant may want back, so they do from here on — the
		// native undo, in the place a WordPress user already knows to look.
		add_action( 'init', array( __CLASS__, 'support_revisions' ), 20 );
		add_action( 'wp_ajax_caidel_suggestions_run', array( __CLASS__, 'ajax_run' ) );
		add_action( 'wp_ajax_caidel_suggestions_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_caidel_suggestions_decide', array( __CLASS__, 'ajax_decide' ) );
	}

	/**
	 * Products keep revisions.
	 */
	public static function support_revisions() {
		if ( post_type_exists( 'product' ) ) {
			add_post_type_support( 'product', 'revisions' );
		}
	}

	/**
	 * Whether the screen can work at all, and if not, why.
	 *
	 * Suggestions are drafted from events at the backend, so they need both the
	 * connection and the switch that ships events there.
	 *
	 * @return string Empty when available; otherwise the reason, in the merchant's terms.
	 */
	public static function unavailable_reason() {
		if ( ! Caidel_Sync_Signup::is_connected() ) {
			return __( 'This shop is not connected to CAIDEL. Connect it in Settings and suggestions can be drafted from what shoppers type.', 'caidel' );
		}

		$settings = get_option( Caidel_Plugin::OPTION_NAME, array() );

		if ( empty( $settings['analytics_enabled'] ) ) {
			return __( 'Recording is switched off, so there is nothing to draft from. Switch on "Record Analytics" in Settings.', 'caidel' );
		}

		if ( empty( $settings['analytics_backend'] ) ) {
			return __( 'Suggestions are drafted at the backend from the searches this shop records, and those searches are not being sent there. Switch on "Send to CAIDEL" under Measurement in Settings.', 'caidel' );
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

		$listing = self::client()->call( 'GET', '/v1/suggestions' );

		if ( is_wp_error( $listing ) ) {
			return $listing;
		}

		$pending = isset( $listing['pending'] ) && is_array( $listing['pending'] ) ? $listing['pending'] : array();

		set_transient( self::LIST_TRANSIENT, $listing, self::LIST_TTL );
		set_transient( self::PENDING_TRANSIENT, count( $pending ), DAY_IN_SECONDS );

		return $listing;
	}

	/**
	 * Drafts waiting, for the menu badge. A transient read, never a request.
	 *
	 * @return int
	 */
	public static function pending_count() {
		return (int) get_transient( self::PENDING_TRANSIENT );
	}

	/**
	 * Forget the cached listing; the next read asks the backend.
	 */
	private static function forget() {
		delete_transient( self::LIST_TRANSIENT );
	}

	/**
	 * Ask the backend to look for suggestions now.
	 */
	public static function ajax_run() {
		self::guard();

		$state = self::client()->call( 'POST', '/v1/suggestions/run', array() );
		self::forget();

		if ( is_wp_error( $state ) ) {
			wp_send_json_error( array( 'message' => $state->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'run'     => $state,
				'message' => self::run_sentence( $state ),
			)
		);
	}

	/**
	 * Where a run stands, for the screen to poll while drafting.
	 */
	public static function ajax_status() {
		self::guard();

		$listing = self::listing( true );

		if ( is_wp_error( $listing ) ) {
			wp_send_json_error( array( 'message' => $listing->get_error_message() ) );
		}

		$run = isset( $listing['run'] ) && is_array( $listing['run'] ) ? $listing['run'] : array();

		wp_send_json_success(
			array(
				'run'     => $run,
				'pending' => isset( $listing['pending'] ) ? count( (array) $listing['pending'] ) : 0,
				'message' => self::run_sentence( $run ),
			)
		);
	}

	/**
	 * A decision on one draft.
	 *
	 * Accept and Modify write the product first and tell the backend second, so
	 * a backend that is unreachable at that moment leaves the shop changed and
	 * the draft still pending — visible, and safe to decide again — rather than
	 * the backend believing a change happened that did not.
	 */
	public static function ajax_decide() {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$id       = isset( $_POST['suggestion_id'] ) ? sanitize_text_field( wp_unslash( $_POST['suggestion_id'] ) ) : '';
		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$reason   = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
		$text     = isset( $_POST['text'] ) ? trim( wp_strip_all_tags( wp_unslash( $_POST['text'] ), false ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Stripped and trimmed here.
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$result = self::decide( $id, $decision, $text, $reason );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * One decision, from the screen or the admin REST route.
	 *
	 * @param string $id       Suggestion id.
	 * @param string $decision `accept`, `modify`, `deny` or `undo`.
	 * @param string $text     The merchant's text, for modify. Already stripped.
	 * @param string $reason   Why, for deny.
	 * @return array|WP_Error
	 */
	public static function decide( $id, $decision, $text = '', $reason = '' ) {
		if ( '' === $id || ! preg_match( '/^[0-9a-f]{8,32}$/', $id ) ) {
			return new WP_Error( 'caidel_suggestion_missing', __( 'That suggestion no longer exists.', 'caidel' ) );
		}

		switch ( $decision ) {
			case 'accept':
			case 'modify':
				$result = self::apply_decision( $id, $decision, $text );
				break;

			case 'deny':
				$result = self::send_decision( $id, 'denied', array( 'reason' => $reason ) );
				break;

			case 'undo':
				$result = self::undo( $id );
				break;

			default:
				$result = new WP_Error( 'caidel_suggestion_decision', __( 'Unknown decision.', 'caidel' ) );
		}

		self::forget();

		return $result;
	}

	/**
	 * Accept or modify: write the product, then record the decision.
	 *
	 * @param string $id       Suggestion id.
	 * @param string $decision `accept` or `modify`.
	 * @param string $text     The merchant's text, for modify.
	 * @return array|WP_Error
	 */
	private static function apply_decision( $id, $decision, $text ) {
		$suggestion = self::find( $id );

		if ( is_wp_error( $suggestion ) ) {
			return $suggestion;
		}

		$product_id = (int) $suggestion['productId'];
		$field      = 'short_description' === $suggestion['field'] ? 'short_description' : 'description';
		$product    = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

		if ( ! $product ) {
			return new WP_Error( 'caidel_suggestion_product', __( 'That product no longer exists.', 'caidel' ) );
		}

		// The draft was written against the text the backend had. If the text has
		// changed since — the merchant edited it, an import landed — applying
		// would overwrite work the draft never saw. Hashed over the same stripped
		// bytes both sides hold, so a formatting change alone does not trip it.
		$current = self::current_text( $product, $field );

		if ( hash( 'sha256', $current ) !== (string) $suggestion['baselineHash'] ) {
			return new WP_Error( 'caidel_suggestion_stale', __( 'This product\'s text has changed since the suggestion was written. Press "Look for suggestions" to have it drafted again against the current text.', 'caidel' ) );
		}

		$new = 'modify' === $decision ? $text : (string) $suggestion['proposedText'];

		if ( '' === trim( $new ) ) {
			return new WP_Error( 'caidel_suggestion_empty', __( 'There is no text to apply.', 'caidel' ) );
		}

		$written = self::write( $product, $field, $new );

		if ( is_wp_error( $written ) ) {
			return $written;
		}

		update_post_meta(
			$product_id,
			self::META,
			array(
				'id'            => $id,
				'field'         => $field,
				'applied_at'    => gmdate( 'c' ),
				'applied_by'    => get_current_user_id(),
				'previous_text' => $current,
				'decision'      => $decision,
				'evidence'      => self::evidence_summary( $suggestion ),
			)
		);

		$recorded = self::send_decision(
			$id,
			'modify' === $decision ? 'modified' : 'accepted',
			array(
				'text'      => 'modify' === $decision ? $new : '',
				'appliedAt' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			)
		);

		if ( is_wp_error( $recorded ) ) {
			return new WP_Error(
				'caidel_suggestion_recorded',
				sprintf(
					/* translators: %s: error message. */
					__( 'The product was updated, but the backend could not be told: %s. The draft stays listed; deciding it again is safe.', 'caidel' ),
					$recorded->get_error_message()
				)
			);
		}

		return array(
			'message'   => 'modify' === $decision
				? __( 'Applied your text. A revision was kept, and the new wording reaches the index on the next sync run.', 'caidel' )
				: __( 'Applied. A revision was kept, and the new wording reaches the index on the next sync run.', 'caidel' ),
			'productId' => $product_id,
		);
	}

	/**
	 * Put back what an applied suggestion replaced.
	 *
	 * @param string $id Suggestion id.
	 * @return array|WP_Error
	 */
	private static function undo( $id ) {
		$suggestion = self::find( $id, array( 'applied' ) );

		if ( is_wp_error( $suggestion ) ) {
			return $suggestion;
		}

		$product_id = (int) $suggestion['productId'];
		$product    = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		$meta       = get_post_meta( $product_id, self::META, true );

		if ( ! $product || ! is_array( $meta ) || $id !== (string) $meta['id'] ) {
			return new WP_Error( 'caidel_suggestion_undo', __( 'Nothing to undo: this product\'s text was changed by something else since. The revision history on the product still has every version.', 'caidel' ) );
		}

		$written = self::write( $product, $meta['field'], (string) $meta['previous_text'] );

		if ( is_wp_error( $written ) ) {
			return $written;
		}

		delete_post_meta( $product_id, self::META );

		$recorded = self::send_decision( $id, 'reverted', array() );

		if ( is_wp_error( $recorded ) ) {
			return $recorded;
		}

		return array(
			'message'   => __( 'Put back. The previous wording reaches the index on the next sync run.', 'caidel' ),
			'productId' => $product_id,
		);
	}

	/**
	 * Write one field the way an editor would.
	 *
	 * `wp_update_post()` rather than the WC setters: it is what writes a
	 * revision. It also does not fire `woocommerce_update_product`, so the
	 * sync delta is queued here by hand, and WooCommerce's own caches are
	 * cleared the way its data store would.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $field   `description` or `short_description`.
	 * @param string     $text    Plain text, paragraphs separated by blank lines.
	 * @return true|WP_Error
	 */
	private static function write( $product, $field, $text ) {
		$column = 'short_description' === $field ? 'post_excerpt' : 'post_content';
		$saved  = wp_update_post(
			wp_slash(
				array(
					'ID'    => $product->get_id(),
					$column => wpautop( $text ),
				)
			),
			true
		);

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $product->get_id() );
		}

		clean_post_cache( $product->get_id() );
		Caidel_Sync_Outbox::queue( 'product', $product->get_id() );

		return true;
	}

	/**
	 * The text the backend hashed: stripped and trimmed, as the sync record sends it.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $field   Field.
	 * @return string
	 */
	public static function current_text( $product, $field ) {
		$html = 'short_description' === $field ? $product->get_short_description() : $product->get_description();

		return trim( wp_strip_all_tags( (string) $html ) );
	}

	/**
	 * Record a decision at the backend.
	 *
	 * @param string $id     Suggestion id.
	 * @param string $status Backend status word.
	 * @param array  $extra  reason / text / appliedAt.
	 * @return array|WP_Error
	 */
	private static function send_decision( $id, $status, array $extra ) {
		$result = self::client()->call(
			'POST',
			'/v1/suggestions/' . rawurlencode( $id ) . '/decision',
			array_merge( array( 'status' => $status ), $extra )
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( 'denied' === $status ) {
			return array( 'message' => __( 'Declined. That claim will not be proposed for this product again, in any wording.', 'caidel' ) );
		}

		return $result;
	}

	/**
	 * One draft from the latest listing.
	 *
	 * @param string $id    Suggestion id.
	 * @param array  $lists Which lists to search.
	 * @return array|WP_Error
	 */
	private static function find( $id, array $lists = array( 'pending' ) ) {
		$listing = self::listing( true );

		if ( is_wp_error( $listing ) ) {
			return $listing;
		}

		foreach ( $lists as $list ) {
			foreach ( isset( $listing[ $list ] ) ? (array) $listing[ $list ] : array() as $row ) {
				if ( is_array( $row ) && isset( $row['id'] ) && $id === (string) $row['id'] ) {
					return $row;
				}
			}
		}

		return new WP_Error( 'caidel_suggestion_missing', __( 'That suggestion is no longer pending. Reload the page.', 'caidel' ) );
	}

	/**
	 * Evidence as a short record for the provenance meta.
	 *
	 * @param array $suggestion Draft.
	 * @return array
	 */
	private static function evidence_summary( array $suggestion ) {
		$out = array();

		foreach ( isset( $suggestion['evidence'] ) ? (array) $suggestion['evidence'] : array() as $cluster ) {
			if ( ! is_array( $cluster ) ) {
				continue;
			}

			$out[] = array(
				'label'    => isset( $cluster['label'] ) ? (string) $cluster['label'] : '',
				'sessions' => isset( $cluster['sessions'] ) ? (int) $cluster['sessions'] : 0,
				'outcome'  => isset( $cluster['outcome'] ) ? (string) $cluster['outcome'] : '',
				'first'    => isset( $cluster['first'] ) ? (string) $cluster['first'] : '',
				'last'     => isset( $cluster['last'] ) ? (string) $cluster['last'] : '',
			);
		}

		return array_slice( $out, 0, 10 );
	}

	/**
	 * A run state as one sentence for the screen.
	 *
	 * @param array $run Run state from the backend.
	 * @return string
	 */
	public static function run_sentence( array $run ) {
		$status = isset( $run['status'] ) ? (string) $run['status'] : '';

		switch ( $status ) {
			case 'drafting':
				return sprintf(
					/* translators: 1: drafts written, 2: drafts to write. */
					__( 'Drafting %1$d of %2$d…', 'caidel' ),
					isset( $run['drafted'] ) ? (int) $run['drafted'] : 0,
					isset( $run['toDraft'] ) ? (int) $run['toDraft'] : 0
				);

			case 'done':
				$findings = isset( $run['findings'] ) ? (int) $run['findings'] : 0;

				if ( ! empty( $run['message'] ) ) {
					return sprintf(
						/* translators: 1: products with findings, 2: backend message. */
						__( 'Looked: %1$d products with something to say. %2$s', 'caidel' ),
						$findings,
						(string) $run['message']
					);
				}

				return sprintf(
					/* translators: 1: phrases, 2: products with findings, 3: drafts written. */
					__( 'Looked at %1$d distinct searches: %2$d products with something to say, %3$d drafts written.', 'caidel' ),
					isset( $run['phrases'] ) ? (int) $run['phrases'] : 0,
					$findings,
					isset( $run['drafted'] ) ? (int) $run['drafted'] : 0
				);

			case 'refused':
				return sprintf(
					/* translators: %s: reason. */
					__( 'Drafting stopped: %s.', 'caidel' ),
					Caidel_Sync_Signup::reason_sentence( isset( $run['message'] ) ? (string) $run['message'] : '' )
				);

			case 'error':
				return sprintf(
					/* translators: %s: error. */
					__( 'Drafting failed: %s', 'caidel' ),
					isset( $run['message'] ) ? (string) $run['message'] : ''
				);
		}

		return '';
	}

	/**
	 * Nonce and capability, or stop.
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
