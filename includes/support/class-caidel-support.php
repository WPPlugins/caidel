<?php
/**
 * Support requests, from wp-admin to the people at CAIDEL.
 *
 * The merchant never leaves WordPress: a request is opened, followed and
 * answered on the Support screen, through the same signed client every other
 * call uses. These routes keep working after the trial ends — a merchant
 * whose trial ended is exactly the person who needs to reach us — so nothing
 * here looks at the trial, only at whether the shop is connected.
 *
 * The forms post to admin-post.php and come back to the screen, carrying the
 * outcome in a short-lived per-user transient. No script is needed to send a
 * request, and a refresh after sending does not send it twice.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tickets, replies, the unread count and the diagnostics a request can carry.
 */
final class Caidel_Support {

	/**
	 * Nonce action for opening a request.
	 */
	const NONCE_CREATE = 'caidel_support_create';

	/**
	 * Nonce action for replying.
	 */
	const NONCE_REPLY = 'caidel_support_reply';

	/**
	 * Transient holding the unread count for the menu badge.
	 */
	const UNREAD_TRANSIENT = 'caidel_support_unread';

	/**
	 * How long the unread count is believed, in seconds.
	 */
	const UNREAD_TTL = 300;

	/**
	 * Prefix of the per-user transient that carries a form's outcome back.
	 */
	const FLASH_PREFIX = 'caidel_support_flash_';

	/**
	 * Longest subject accepted, in characters.
	 */
	const SUBJECT_MAX = 150;

	/**
	 * Longest message accepted, in characters.
	 */
	const BODY_MAX = 10000;

	/**
	 * Seconds the menu badge waits for the backend before showing nothing.
	 */
	const BADGE_TIMEOUT = 5;

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_action( 'admin_post_caidel_support_create', array( __CLASS__, 'handle_create' ) );
		add_action( 'admin_post_caidel_support_reply', array( __CLASS__, 'handle_reply' ) );
		add_action( 'admin_post_caidel_support_attachment', array( __CLASS__, 'handle_attachment' ) );
	}

	/**
	 * Image types a support reply may carry; the backend accepts only these.
	 */
	const PICTURE_TYPES = array( 'image/png', 'image/jpeg', 'image/gif', 'image/webp' );

	/**
	 * Where wp-admin loads a picture on a support message from.
	 *
	 * Through this site rather than straight from CAIDEL: the backend serves a
	 * picture only to a request signed with this shop's secret, which a
	 * browser does not have.
	 *
	 * @param string $ticket     Ticket id.
	 * @param int    $attachment Attachment id.
	 * @return string
	 */
	public static function attachment_url( $ticket, $attachment ) {
		$ticket     = self::clean_id( $ticket );
		$attachment = absint( $attachment );

		return wp_nonce_url(
			add_query_arg(
				array(
					'action'     => 'caidel_support_attachment',
					'ticket'     => $ticket,
					'attachment' => $attachment,
				),
				admin_url( 'admin-post.php' )
			),
			'caidel_support_attachment_' . $ticket . '_' . $attachment
		);
	}

	/**
	 * Stream one picture from a support message to the browser.
	 */
	public static function handle_attachment() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'caidel' ), '', array( 'response' => 403 ) );
		}

		$ticket     = isset( $_GET['ticket'] ) ? self::clean_id( sanitize_text_field( wp_unslash( $_GET['ticket'] ) ) ) : '';
		$attachment = isset( $_GET['attachment'] ) ? absint( $_GET['attachment'] ) : 0;
		$nonce      = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( '' === $ticket || ! $attachment || ! wp_verify_nonce( $nonce, 'caidel_support_attachment_' . $ticket . '_' . $attachment ) ) {
			wp_die( esc_html__( 'That picture could not be found.', 'caidel' ), '', array( 'response' => 404 ) );
		}

		$found = self::client()->call( 'GET', '/v1/support/tickets/' . rawurlencode( $ticket ) . '/attachments/' . $attachment, null, 20 );
		$type  = is_array( $found ) && isset( $found['content_type'] ) ? (string) $found['content_type'] : '';
		$data  = is_array( $found ) && isset( $found['data'] ) ? base64_decode( (string) $found['data'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the picture travels as base64 in the signed JSON response.

		if ( false === $data || ! in_array( $type, self::PICTURE_TYPES, true ) ) {
			wp_die( esc_html__( 'That picture could not be found.', 'caidel' ), '', array( 'response' => 404 ) );
		}

		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'Content-Length: ' . strlen( $data ) );
		header( 'Content-Disposition: inline' );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- image bytes, of a type checked above, served as that type with nosniff.
		exit;
	}

	// --- vocabulary --------------------------------------------------------------

	/**
	 * Request categories, as the backend names them, with their labels.
	 *
	 * @return array
	 */
	public static function categories() {
		return array(
			'question' => __( 'Question', 'caidel' ),
			'bug'      => __( 'Something is not working', 'caidel' ),
			'billing'  => __( 'Billing or trial', 'caidel' ),
			'feature'  => __( 'Feature request', 'caidel' ),
		);
	}

	/**
	 * A ticket status as the merchant reads it, with its pill tone.
	 *
	 * Told from the merchant's side: "open" means the next move is ours.
	 *
	 * @param string $status Backend status.
	 * @return array Label and tone.
	 */
	public static function status_label( $status ) {
		$labels = array(
			'open'     => array( __( 'Waiting on CAIDEL', 'caidel' ), 'accent' ),
			'waiting'  => array( __( 'Waiting on you', 'caidel' ), 'warning' ),
			'resolved' => array( __( 'Resolved', 'caidel' ), 'success' ),
			'closed'   => array( __( 'Closed', 'caidel' ), 'neutral' ),
		);

		return isset( $labels[ $status ] ) ? $labels[ $status ] : array( (string) $status, 'neutral' );
	}

	/**
	 * The Support screen's address.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	public static function screen_url( array $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=caidel-support' ) );
	}

	/**
	 * A ticket id as it may appear in a URL path, or empty.
	 *
	 * @param mixed $id Raw id.
	 * @return string
	 */
	public static function clean_id( $id ) {
		$id = is_scalar( $id ) ? (string) $id : '';

		return preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $id ) ? $id : '';
	}

	// --- backend -------------------------------------------------------------------

	/**
	 * The signed client.
	 *
	 * @return Caidel_Sync_Client
	 */
	private static function client() {
		return new Caidel_Sync_Client( Caidel_Plugin::instance()->settings_for_sync() );
	}

	/**
	 * This shop's tickets, newest activity first, and the unread count.
	 *
	 * Also refreshes the menu badge, since the answer is in hand.
	 *
	 * @param int $timeout Seconds to wait.
	 * @return array|WP_Error `tickets` and `unread`.
	 */
	public static function tickets( $timeout = Caidel_Sync_Client::TIMEOUT ) {
		$listing = self::client()->call( 'GET', '/v1/support/tickets', null, $timeout );

		if ( is_wp_error( $listing ) ) {
			return $listing;
		}

		$tickets = isset( $listing['tickets'] ) && is_array( $listing['tickets'] ) ? array_values( array_filter( $listing['tickets'], 'is_array' ) ) : array();
		$unread  = isset( $listing['unread'] ) ? absint( $listing['unread'] ) : count( array_filter( wp_list_pluck( $tickets, 'unread' ) ) );

		usort(
			$tickets,
			static function ( $a, $b ) {
				return strcmp( isset( $b['updated_at'] ) ? (string) $b['updated_at'] : '', isset( $a['updated_at'] ) ? (string) $a['updated_at'] : '' );
			}
		);

		set_transient( self::UNREAD_TRANSIENT, $unread, self::UNREAD_TTL );

		return array(
			'tickets' => $tickets,
			'unread'  => $unread,
		);
	}

	/**
	 * One ticket and its thread. The backend marks it read.
	 *
	 * @param string $id Ticket id.
	 * @return array|WP_Error `ticket` and `messages`.
	 */
	public static function ticket( $id ) {
		$id = self::clean_id( $id );

		if ( '' === $id ) {
			return new WP_Error( 'caidel_support_bad_id', __( 'That request could not be found.', 'caidel' ) );
		}

		$thread = self::client()->call( 'GET', '/v1/support/tickets/' . rawurlencode( $id ) );

		if ( is_wp_error( $thread ) ) {
			return $thread;
		}

		return array(
			'ticket'   => isset( $thread['ticket'] ) && is_array( $thread['ticket'] ) ? $thread['ticket'] : array(),
			'messages' => isset( $thread['messages'] ) && is_array( $thread['messages'] ) ? array_values( array_filter( $thread['messages'], 'is_array' ) ) : array(),
		);
	}

	/**
	 * Requests with a reply the merchant has not read, for the menu badge.
	 *
	 * A transient read on almost every page load. When it has lapsed, one
	 * short request refills it for five minutes — failed or not, so a backend
	 * that is down costs one slow page in five minutes rather than every page.
	 *
	 * @return int
	 */
	public static function unread_count() {
		$cached = get_transient( self::UNREAD_TRANSIENT );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		if ( ! current_user_can( 'manage_options' ) || ! Caidel_Sync_Signup::is_connected() ) {
			return 0;
		}

		$listing = self::tickets( self::BADGE_TIMEOUT );

		if ( is_wp_error( $listing ) ) {
			set_transient( self::UNREAD_TRANSIENT, 0, self::UNREAD_TTL );

			return 0;
		}

		return (int) $listing['unread'];
	}

	// --- diagnostics ---------------------------------------------------------------

	/**
	 * What a request carries when "Include diagnostics" is ticked.
	 *
	 * Versions, theme, permalinks, a summary of CAIDEL's settings and the sync
	 * state. Never the site secret, the operator's key, or anything about a
	 * shopper. The merchant sees exactly this before sending.
	 *
	 * @return array
	 */
	public static function diagnostics() {
		$settings    = Caidel_Plugin::instance()->settings_for_sync();
		$environment = Caidel_Sync_Client::environment();
		$theme       = wp_get_theme();
		$sync        = Caidel_Sync_Outbox::status();
		$permalinks  = (string) get_option( 'permalink_structure' );

		return array(
			'plugin_version'      => $environment['plugin_version'],
			'wp_version'          => $environment['wp_version'],
			'wc_version'          => $environment['wc_version'],
			'php_version'         => $environment['php_version'],
			'theme'               => array(
				'name'    => (string) $theme->get( 'Name' ),
				'version' => (string) $theme->get( 'Version' ),
				'parent'  => $theme->parent() ? (string) $theme->parent()->get( 'Name' ) : '',
			),
			'permalink_structure' => '' === $permalinks ? 'plain' : $permalinks,
			'settings'            => array(
				'remote_origin'            => (string) $settings['remote_origin'],
				'ai_search'                => ! empty( $settings['enable_api_search'] ),
				'all_searches_to_products' => ! empty( $settings['redirect_search_to_products'] ),
				'search_max_results'       => (int) $settings['search_api_limit'],
				'shop_assistant'           => ! empty( $settings['chat_enabled'] ) ? (string) $settings['chat_mode'] . ' · ' . (string) $settings['chat_side'] . ' · ' . (string) $settings['chat_size'] : 'off',
				'agent_discovery'          => ! empty( $settings['agent_discovery'] ),
				'agent_notice'             => ! empty( $settings['agent_notice'] ),
				'analytics_recording'      => ! empty( $settings['analytics_enabled'] ),
				'analytics_sent_to_caidel' => ! empty( $settings['analytics_backend'] ),
			),
			'sync'                => array(
				'last_success'     => ! empty( $sync['last_ok'] ) ? gmdate( 'c', (int) $sync['last_ok'] ) : '',
				'pending'          => isset( $sync['queued'] ) ? (int) $sync['queued'] : 0,
				'parked'           => isset( $sync['parked'] ) ? (int) $sync['parked'] : 0,
				'snapshot_pending' => ! empty( $sync['snapshot_pending'] ),
				'failing_since'    => ! empty( $sync['failing_since'] ) ? gmdate( 'c', (int) $sync['failing_since'] ) : '',
				'last_error'       => isset( $sync['last_error'] ) ? (string) $sync['last_error'] : '',
				'cron_disabled'    => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'cron_next'        => wp_next_scheduled( Caidel_Sync_Outbox::CRON_HOOK ) ? gmdate( 'c', (int) wp_next_scheduled( Caidel_Sync_Outbox::CRON_HOOK ) ) : '',
				'full_sync'        => Caidel_Sync_Outbox::progress(),
				'recent'           => array_slice( Caidel_Sync_Outbox::history(), 0, 5 ),
			),
			'operator_enabled'    => Caidel_Operator::is_enabled(),
		);
	}

	/**
	 * The diagnostics the merchant was shown, as they came back with the form.
	 *
	 * The preview is sent rather than recomputed, so what leaves is exactly
	 * what was read — a sync can finish between the two. It is held to the
	 * shape diagnostics() produces: unknown keys are dropped, every value is
	 * cast to the type it has there, and a preview that does not parse is
	 * replaced with a fresh one.
	 *
	 * @param string $posted JSON from the form.
	 * @return array
	 */
	private static function posted_diagnostics( $posted ) {
		$fresh   = self::diagnostics();
		$decoded = json_decode( (string) $posted, true );

		return is_array( $decoded ) ? self::shape_like( $decoded, $fresh ) : $fresh;
	}

	/**
	 * Hold an array to a template's keys and value types.
	 *
	 * @param array $values   Untrusted values.
	 * @param array $template The shape, with a value of each type.
	 * @return array
	 */
	private static function shape_like( array $values, array $template ) {
		$out = array();

		foreach ( $template as $key => $model ) {
			$value = array_key_exists( $key, $values ) ? $values[ $key ] : $model;

			if ( is_array( $model ) ) {
				$out[ $key ] = self::shape_like( is_array( $value ) ? $value : array(), $model );
			} elseif ( is_bool( $model ) ) {
				$out[ $key ] = (bool) $value;
			} elseif ( is_int( $model ) ) {
				$out[ $key ] = is_scalar( $value ) ? (int) $value : $model;
			} else {
				$out[ $key ] = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : (string) $model;
			}
		}

		return $out;
	}

	// --- form handlers ---------------------------------------------------------------

	/**
	 * Open a request.
	 */
	public static function handle_create() {
		check_admin_referer( self::NONCE_CREATE );
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified above by check_admin_referer().
		$category = isset( $_POST['category'] ) ? sanitize_key( wp_unslash( $_POST['category'] ) ) : '';
		$subject  = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : '';
		$body     = isset( $_POST['body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) : '';
		$email    = isset( $_POST['contact_email'] ) ? sanitize_email( wp_unslash( $_POST['contact_email'] ) ) : '';
		$include  = ! empty( $_POST['include_diagnostics'] );
		// Decoded and held to the known shape in posted_diagnostics(); sanitising
		// the JSON text as a string here would corrupt it.
		$posted = isset( $_POST['diagnostics'] ) ? wp_unslash( $_POST['diagnostics'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$category = array_key_exists( $category, self::categories() ) ? $category : 'question';
		$subject  = self::clip( $subject, self::SUBJECT_MAX );
		$body     = self::clip( $body, self::BODY_MAX );
		$fields   = array(
			'category'            => $category,
			'subject'             => $subject,
			'body'                => $body,
			'contact_email'       => $email,
			'include_diagnostics' => $include,
		);

		if ( '' === $subject || '' === trim( $body ) ) {
			self::back( 'error', __( 'A request needs a subject and a message.', 'caidel' ), array( 'view' => 'new' ), $fields );
		}

		if ( ! is_email( $email ) ) {
			self::back( 'error', __( 'Enter an email address CAIDEL can answer at.', 'caidel' ), array( 'view' => 'new' ), $fields );
		}

		$user   = wp_get_current_user();
		$result = self::client()->call(
			'POST',
			'/v1/support/tickets',
			array(
				'subject'       => $subject,
				'category'      => $category,
				'body'          => $body,
				'contact_email' => $email,
				'contact_name'  => (string) $user->display_name,
				'diagnostics'   => $include ? self::posted_diagnostics( $posted ) : null,
			)
		);

		if ( is_wp_error( $result ) ) {
			self::back(
				'error',
				/* translators: %s: the backend's error. */
				sprintf( __( 'The request was not sent: %s', 'caidel' ), $result->get_error_message() ),
				array( 'view' => 'new' ),
				$fields
			);
		}

		delete_transient( self::UNREAD_TRANSIENT );

		$id = isset( $result['ticket']['id'] ) ? self::clean_id( $result['ticket']['id'] ) : '';

		self::back(
			'success',
			/* translators: %s: the email address replies go to. */
			sprintf( __( 'Sent. CAIDEL will answer here and at %s.', 'caidel' ), $email ),
			'' !== $id ? array( 'ticket' => $id ) : array()
		);
	}

	/**
	 * Reply to a request.
	 */
	public static function handle_reply() {
		check_admin_referer( self::NONCE_REPLY );
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified above by check_admin_referer().
		$id   = isset( $_POST['ticket'] ) ? self::clean_id( sanitize_text_field( wp_unslash( $_POST['ticket'] ) ) ) : '';
		$body = isset( $_POST['body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$body = self::clip( $body, self::BODY_MAX );

		if ( '' === $id ) {
			self::back( 'error', __( 'That request could not be found.', 'caidel' ) );
		}

		if ( '' === trim( $body ) ) {
			self::back( 'error', __( 'Write a reply before sending it.', 'caidel' ), array( 'ticket' => $id ) );
		}

		$user   = wp_get_current_user();
		$result = self::client()->call(
			'POST',
			'/v1/support/tickets/' . rawurlencode( $id ) . '/messages',
			array(
				'body'         => $body,
				'author_name'  => (string) $user->display_name,
				'author_email' => (string) $user->user_email,
			)
		);

		if ( is_wp_error( $result ) ) {
			$message = 'caidel_sync_http_409' === $result->get_error_code()
				/* translators: %s: the backend's reason. */
				? sprintf( __( 'This request is closed, so the reply was not sent: %s Open a new request to follow up.', 'caidel' ), $result->get_error_message() )
				/* translators: %s: the backend's error. */
				: sprintf( __( 'The reply was not sent: %s', 'caidel' ), $result->get_error_message() );

			self::back( 'error', $message, array( 'ticket' => $id ), array( 'body' => $body ) );
		}

		delete_transient( self::UNREAD_TRANSIENT );

		self::back( 'success', __( 'Reply sent.', 'caidel' ), array( 'ticket' => $id ) );
	}

	/**
	 * Stop unless the current user may use this screen and the shop is connected.
	 */
	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'caidel' ), '', array( 'response' => 403 ) );
		}

		if ( ! Caidel_Sync_Signup::is_connected() ) {
			self::back( 'error', __( 'This shop is not connected to CAIDEL.', 'caidel' ) );
		}
	}

	/**
	 * Return to the Support screen with an outcome to show.
	 *
	 * @param string $type    `success` or `error`.
	 * @param string $message What happened.
	 * @param array  $args    Query arguments for the screen.
	 * @param array  $fields  What the merchant typed, to put back in the form.
	 */
	private static function back( $type, $message, array $args = array(), array $fields = array() ) {
		set_transient(
			self::FLASH_PREFIX . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
				'fields'  => $fields,
			),
			120
		);

		wp_safe_redirect( self::screen_url( $args ) );
		exit;
	}

	/**
	 * The outcome of the last form post, once.
	 *
	 * @return array `type`, `message`, `fields`; empty when there is none.
	 */
	public static function take_flash() {
		$key   = self::FLASH_PREFIX . get_current_user_id();
		$flash = get_transient( $key );

		if ( ! is_array( $flash ) ) {
			return array();
		}

		delete_transient( $key );

		return $flash;
	}

	/**
	 * Cut a string to a length, by characters.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Characters.
	 * @return string
	 */
	private static function clip( $text, $limit ) {
		$text = trim( (string) $text );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
	}
}
