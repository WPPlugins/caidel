<?php
/**
 * Becoming a CAIDEL customer from the Settings screen, with nobody in between.
 *
 * Connecting used to mean asking us for a key by email, pasting it in, and
 * hoping. Now the plugin registers the shop itself: it asks the backend for a
 * challenge, serves that challenge at a public URL on this very domain, and asks
 * the backend to come and look. The backend fetches it, sees the shop really is
 * the domain it claims to be, and hands back a secret and a trial. One click.
 *
 * ## The domain is the account
 *
 * There is no account id. The shop is its canonical host — lowercased, without
 * `www.`, without a default port — and that is what the trial is bound to. A
 * domain costs money and carries the shop's search standing, so nobody discards
 * one to get a second trial; an issued id would cost nothing to discard. The
 * canonical host is stored once at connect time rather than derived on every
 * request, so a change of `home_url` cannot silently move the shop to an empty
 * corpus — it stays connected as what it connected as, until it is unpaired.
 *
 * ## What "unpair and erase" keeps
 *
 * Everything about the shop's shoppers goes: the corpus, the analytics, the
 * synced records. What stays, on the backend, is one row saying this domain had
 * a trial and when. Without it, uninstall-and-reinstall would be an unlimited
 * free tier. The Settings copy says so in as many words.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registration, the challenge route, account status and unpairing.
 */
final class Caidel_Sync_Signup {

	/**
	 * Option holding the registration and trial state this shop knows about.
	 */
	const OPTION = 'caidel_signup';

	/**
	 * Nonce action shared by the connect, unpair and resync buttons.
	 */
	const NONCE = 'caidel_signup';

	/**
	 * How long a fetched account status is believed before asking again.
	 */
	const STATUS_TTL = 300;

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'wp_ajax_caidel_connect', array( __CLASS__, 'ajax_connect' ) );
		add_action( 'wp_ajax_caidel_unpair', array( __CLASS__, 'ajax_unpair' ) );
		add_action( 'wp_ajax_caidel_resync', array( __CLASS__, 'ajax_resync' ) );
		add_action( 'wp_ajax_caidel_reconcile', array( __CLASS__, 'ajax_reconcile' ) );
		add_action( 'wp_ajax_caidel_sync_step', array( __CLASS__, 'ajax_sync_step' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notices' ) );

		// Every client derives the shop's identity through this filter. Once a
		// shop has connected, the identity is the host it connected as.
		add_filter( 'caidel_search_site_id', array( __CLASS__, 'filter_site_id' ) );
	}

	// --- identity ------------------------------------------------------------

	/**
	 * The host this shop is, or would be, to the backend.
	 *
	 * Lowercased, without a leading `www.`, without a default port — the same
	 * rule the backend applies, so the two cannot disagree about which shop this
	 * is. Empty when `home_url()` is not a hostname at all.
	 *
	 * @param string $url A URL or host; defaults to this site's home URL.
	 * @return string
	 */
	public static function canonical_host( $url = '' ) {
		$url  = '' === $url ? home_url() : $url;
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$port = (int) wp_parse_url( $url, PHP_URL_PORT );

		if ( '' === $host ) {
			return '';
		}

		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		if ( $port > 0 && 80 !== $port && 443 !== $port ) {
			$host .= ':' . $port;
		}

		return preg_match( '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*(:[0-9]{1,5})?$/', $host ) ? $host : '';
	}

	/**
	 * The stored identity, when connected; the derived one otherwise.
	 *
	 * @param string $derived What the client worked out from home_url().
	 * @return string
	 */
	public static function filter_site_id( $derived ) {
		$settings = get_option( Caidel_Plugin::OPTION_NAME, array() );
		$stored   = isset( $settings['site_host'] ) ? (string) $settings['site_host'] : '';

		return '' !== $stored ? $stored : self::canonical_host( (string) $derived );
	}

	// --- the challenge route --------------------------------------------------

	/**
	 * Register the public route the backend fetches during verification.
	 */
	public static function register_routes() {
		register_rest_route(
			'caidel/v1',
			'/challenge',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'handle_challenge' ),
					// Public by design: the value it serves is a random string that
					// proves nothing on its own. It only means something to the one
					// backend that minted it, and only for a few minutes.
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Serve the pending challenge, if there is one.
	 *
	 * @return WP_REST_Response
	 */
	public static function handle_challenge() {
		$state     = self::state();
		$challenge = isset( $state['challenge'] ) ? (string) $state['challenge'] : '';
		$expires   = isset( $state['challenge_expires'] ) ? (int) $state['challenge_expires'] : 0;

		if ( '' === $challenge || $expires < time() ) {
			return new WP_REST_Response( array( 'challenge' => '' ), 404 );
		}

		$response = new WP_REST_Response( array( 'challenge' => $challenge ) );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	// --- connect ----------------------------------------------------------------

	/**
	 * Register, verify, store the secret. All of it, from one button.
	 */
	public static function ajax_connect() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'caidel' ) ), 403 );
		}

		$host = self::canonical_host();

		if ( '' === $host ) {
			wp_send_json_error( array( 'message' => __( 'This site\'s address is not a hostname the backend can register.', 'caidel' ) ) );
		}

		$plugin = Caidel_Plugin::instance();
		$client = new Caidel_Sync_Client( $plugin->settings_for_sync() );

		$user  = wp_get_current_user();
		$begun = $client->register(
			$host,
			array(
				'email'        => sanitize_email( (string) get_option( 'admin_email' ) ),
				'contact_name' => $user instanceof WP_User ? (string) $user->display_name : '',
			)
		);

		if ( is_wp_error( $begun ) ) {
			wp_send_json_error( array( 'message' => $begun->get_error_message() ) );
		}

		// Serve the challenge before asking anyone to fetch it. The option is
		// what handle_challenge() reads, so this write is the whole "serve".
		self::update_state(
			array(
				'challenge'         => isset( $begun['challenge'] ) ? (string) $begun['challenge'] : '',
				'challenge_expires' => time() + 600,
			)
		);

		$verified = $client->verify( $host );

		// Spent or not, the challenge is single-use.
		self::update_state(
			array(
				'challenge'         => '',
				'challenge_expires' => 0,
			)
		);

		if ( is_wp_error( $verified ) ) {
			wp_send_json_error( array( 'message' => $verified->get_error_message() ) );
		}

		$settings                      = $plugin->settings_for_sync();
		$settings['site_key']          = isset( $verified['secret'] ) ? (string) $verified['secret'] : '';
		$settings['site_host']         = $host;
		$settings['analytics_backend'] = ! empty( $settings['analytics_enabled'] );
		update_option( Caidel_Plugin::OPTION_NAME, $settings );

		self::update_state(
			array(
				'connected_at'    => time(),
				'trial_ends_at'   => isset( $verified['trialEndsAt'] ) ? (string) $verified['trialEndsAt'] : '',
				'credits_granted' => isset( $verified['credits'] ) ? (int) $verified['credits'] : 0,
				// A returning shop resumes its trial, so what is left is not the grant.
				'credits_left'    => isset( $verified['creditsLeft'] ) ? (int) $verified['creditsLeft'] : ( isset( $verified['credits'] ) ? (int) $verified['credits'] : 0 ),
				'status_checked'  => time(),
				'allowed'         => true,
				'reason'          => '',
			)
		);

		// A connected shop has a corpus to send. Everything, once, so the backend
		// has what the shop has rather than only what changes from now on.
		Caidel_Sync_Outbox::snapshot();

		wp_send_json_success( self::status_for_screen() );
	}

	/**
	 * Erase this shop from the backend, and forget the connection here.
	 */
	public static function ajax_unpair() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'caidel' ) ), 403 );
		}

		$plugin = Caidel_Plugin::instance();
		$client = new Caidel_Sync_Client( $plugin->settings_for_sync() );

		// The backend forgets its copy of the operator's password as part of the
		// erase; the password itself lives on a user's profile here and must go
		// too, or a revoked shop keeps a working key.
		Caidel_Operator::revoke( false );

		$result = $client->unpair();

		// A backend that cannot be reached is not a reason to keep pretending to
		// be connected. Forget locally either way, and say what happened.
		$settings                      = $plugin->settings_for_sync();
		$settings['site_key']          = '';
		$settings['site_host']         = '';
		$settings['analytics_backend'] = false;
		update_option( Caidel_Plugin::OPTION_NAME, $settings );

		delete_option( self::OPTION );
		Caidel_Sync_Outbox::clear();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: the backend's error. */
						__( 'This shop is disconnected here, but the backend could not be told to erase it: %s. Ask us to remove it.', 'caidel' ),
						$result->get_error_message()
					),
				)
			);
		}

		wp_send_json_success( self::status_for_screen() );
	}

	/**
	 * Queue the whole catalogue again.
	 */
	public static function ajax_resync() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'caidel' ) ), 403 );
		}

		$queued = Caidel_Sync_Outbox::snapshot();

		wp_send_json_success(
			array(
				'queued'  => $queued,
				/* translators: %s: number of records. */
				'message' => sprintf( __( '%s records queued. Sending them now.', 'caidel' ), number_format_i18n( $queued ) ),
			)
		);
	}

	/**
	 * Send the next part of what is waiting, for the Settings screen.
	 *
	 * The screen calls this in a loop while it is open, so a shop whose
	 * scheduled tasks never run still gets its catalogue sent, and the
	 * merchant sees how far it is rather than a promise of "the next run".
	 */
	public static function ajax_sync_step() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'caidel' ) ), 403 );
		}

		if ( ! self::is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'This shop is not connected to CAIDEL.', 'caidel' ) ) );
		}

		$manual = ! empty( $_POST['manual'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.

		// A merchant pressing "Send now" means now: forget every backoff.
		if ( $manual ) {
			Caidel_Sync_Outbox::retry_now();
		}

		// One batch per request, so the progress bar moves as the work does.
		$result  = Caidel_Sync_Outbox::run( $manual ? 'manual' : 'screen', 1 );
		$records = isset( $result['records'] ) && is_array( $result['records'] ) ? $result['records'] : array();
		$busy    = isset( $result['skipped'] ) && 'busy' === $result['skipped'];
		$status  = Caidel_Sync_Outbox::status();

		wp_send_json_success(
			array(
				'progress' => Caidel_Sync_Outbox::progress(),
				'queued'   => isset( $status['queued'] ) ? (int) $status['queued'] : 0,
				'busy'     => $busy,
				'more'     => $busy || ! empty( $records['more'] ),
				'done'     => ! empty( $records['done'] ),
				'sent'     => isset( $records['sent'] ) ? (int) $records['sent'] : 0,
				'error'    => isset( $records['error'] ) ? (string) $records['error'] : '',
				'waiting'  => isset( $records['waiting'] ) ? (int) $records['waiting'] : 0,
			)
		);
	}

	/**
	 * Compare the shop with what CAIDEL holds, now, and resync if they differ.
	 */
	public static function ajax_reconcile() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'caidel' ) ), 403 );
		}

		$result = Caidel_Sync_Outbox::reconcile( true );

		if ( isset( $result['error'] ) ) {
			wp_send_json_error( array( 'message' => $result['error'] ) );
		}

		if ( isset( $result['skipped'] ) ) {
			wp_send_json_error( array( 'message' => __( 'This shop is not connected to CAIDEL.', 'caidel' ) ) );
		}

		wp_send_json_success(
			array(
				'action'  => $result['action'],
				'drift'   => $result['drift'],
				'message' => self::reconcile_sentence( $result['action'], $result['drift'] ),
			)
		);
	}

	/**
	 * One line on what a reconciliation found, for the screen.
	 *
	 * @param string $action What reconcile() did.
	 * @param array  $drift  kind => ours/theirs counts, for the kinds that differ.
	 * @return string
	 */
	public static function reconcile_sentence( $action, array $drift ) {
		if ( ! $drift ) {
			return __( 'In step: CAIDEL holds exactly what this shop has.', 'caidel' );
		}

		$parts = array();

		foreach ( $drift as $kind => $counts ) {
			$parts[] = sprintf(
				/* translators: 1: record kind, 2: count here, 3: count at CAIDEL. */
				__( '%1$s: %2$s here, %3$s at CAIDEL', 'caidel' ),
				$kind,
				number_format_i18n( $counts['ours'] ),
				number_format_i18n( $counts['theirs'] )
			);
		}

		$detail = implode( '; ', $parts );

		if ( 'resynced' === $action ) {
			/* translators: %s: what differed. */
			return sprintf( __( 'Out of step (%s). The whole catalogue has been queued to be sent again.', 'caidel' ), $detail );
		}

		if ( 'drift, gave up' === $action ) {
			/* translators: %s: what differed. */
			return sprintf( __( 'Still out of step after three resyncs (%s). Something is being refused; check the sync error above.', 'caidel' ), $detail );
		}

		/* translators: %s: what differed. */
		return sprintf( __( 'Out of step (%s), but changes are still being sent; checked again tomorrow.', 'caidel' ), $detail );
	}

	// --- status -------------------------------------------------------------------

	/**
	 * What the plugin knows about its registration and trial.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );

		return is_array( $state ) ? $state : array();
	}

	/**
	 * Merge into the stored state.
	 *
	 * @param array $changes Keys to set.
	 */
	private static function update_state( array $changes ) {
		update_option( self::OPTION, array_merge( self::state(), $changes ), false );
	}

	/**
	 * Whether this shop holds a secret.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$settings = get_option( Caidel_Plugin::OPTION_NAME, array() );

		return ! empty( $settings['site_key'] ) && ! empty( $settings['site_host'] );
	}

	/**
	 * Fresh account status from the backend, at most once per STATUS_TTL.
	 *
	 * Credits and days. The backend never sends what an answer costs it, and
	 * this never asks.
	 *
	 * @param bool $force Ask now regardless of when we last did.
	 * @return array
	 */
	public static function refresh_status( $force = false ) {
		$state = self::state();

		if ( ! self::is_connected() ) {
			return $state;
		}

		$checked = isset( $state['status_checked'] ) ? (int) $state['status_checked'] : 0;

		if ( ! $force && ( time() - $checked ) < self::STATUS_TTL ) {
			return $state;
		}

		$client  = new Caidel_Sync_Client( Caidel_Plugin::instance()->settings_for_sync() );
		$account = $client->account();

		if ( is_wp_error( $account ) ) {
			self::update_state( array( 'status_checked' => time() ) );

			return self::state();
		}

		self::update_state(
			array(
				'status_checked'  => time(),
				'allowed'         => ! empty( $account['allowed'] ),
				'reason'          => isset( $account['reason'] ) ? (string) $account['reason'] : '',
				'credits_granted' => isset( $account['creditsGranted'] ) ? (int) $account['creditsGranted'] : 0,
				'credits_left'    => isset( $account['creditsLeft'] ) ? (int) $account['creditsLeft'] : 0,
				'trial_ends_at'   => isset( $account['trialEndsAt'] ) ? (string) $account['trialEndsAt'] : '',
				'days_left'       => isset( $account['daysLeft'] ) ? (int) $account['daysLeft'] : null,
				'trial'           => ! empty( $account['trial'] ),
			)
		);

		return self::state();
	}

	/**
	 * Record that the backend refused us on terms, from wherever that was seen.
	 *
	 * The sync client calls this on a 402 so a merchant who never opens Settings
	 * still gets the notice: the shop has been falling back to its own search,
	 * and that is invisible unless somebody says so.
	 *
	 * @param string $reason The backend's stated reason.
	 */
	public static function note_refusal( $reason ) {
		self::update_state(
			array(
				'allowed'        => false,
				'reason'         => (string) $reason,
				'status_checked' => time(),
			)
		);
	}

	/**
	 * The status block for the Settings screen and the AJAX replies.
	 *
	 * @return array
	 */
	public static function status_for_screen() {
		$state = self::refresh_status();

		return array(
			'connected'      => self::is_connected(),
			'host'           => self::is_connected() ? self::filter_site_id( '' ) : self::canonical_host(),
			'allowed'        => ! isset( $state['allowed'] ) || ! empty( $state['allowed'] ),
			'reason'         => isset( $state['reason'] ) ? (string) $state['reason'] : '',
			'trial'          => ! empty( $state['trial'] ) || ! empty( $state['trial_ends_at'] ),
			'creditsGranted' => isset( $state['credits_granted'] ) ? (int) $state['credits_granted'] : 0,
			'creditsLeft'    => isset( $state['credits_left'] ) ? (int) $state['credits_left'] : 0,
			'daysLeft'       => isset( $state['days_left'] ) ? $state['days_left'] : self::days_until( isset( $state['trial_ends_at'] ) ? $state['trial_ends_at'] : '' ),
			'sync'           => Caidel_Sync_Outbox::status(),
		);
	}

	/**
	 * Whole days from now until an ISO timestamp, or null.
	 *
	 * @param string $iso Timestamp.
	 * @return int|null
	 */
	private static function days_until( $iso ) {
		$at = '' !== $iso ? strtotime( $iso ) : false;

		return false === $at ? null : max( 0, (int) floor( ( $at - time() ) / DAY_IN_SECONDS ) );
	}

	// --- notices ------------------------------------------------------------------

	/**
	 * Tell the merchant when the trial is ending, has ended, or sync is broken.
	 *
	 * On every admin screen, not only ours: a shop that has quietly fallen back
	 * to its own search for a fortnight is exactly the shop whose owner has not
	 * opened our Settings page.
	 */
	public static function render_notices() {
		if ( ! current_user_can( 'manage_options' ) || ! self::is_connected() ) {
			return;
		}

		$status   = self::status_for_screen();
		$settings = admin_url( 'admin.php?page=caidel-settings' );

		if ( ! $status['allowed'] ) {
			// Support keeps working when the trial is spent, and a merchant whose
			// trial ended is exactly the person who needs to reach us.
			printf(
				'<div class="notice notice-error"><p><strong>%s</strong> %s <a href="%s">%s</a> · <a href="%s">%s</a></p></div>',
				esc_html__( 'CAIDEL has stopped answering for this shop.', 'caidel' ),
				esc_html( self::reason_sentence( $status['reason'] ) ),
				esc_url( $settings ),
				esc_html__( 'Settings', 'caidel' ),
				esc_url( admin_url( 'admin.php?page=caidel-support' ) ),
				esc_html__( 'Contact support', 'caidel' )
			);

			return;
		}

		$days    = $status['daysLeft'];
		$credits = $status['creditsGranted'] > 0 ? $status['creditsLeft'] / $status['creditsGranted'] : 1;

		if ( $status['trial'] && null !== $days && $days <= 7 ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html(
					1 === (int) $days
						? __( 'Your CAIDEL trial ends tomorrow. After that, search and advice fall back to WooCommerce\'s own until the shop is on a plan.', 'caidel' )
						/* translators: %d: days left. */
						: sprintf( __( 'Your CAIDEL trial ends in %d days.', 'caidel' ), (int) $days )
				),
				esc_url( $settings ),
				esc_html__( 'Settings', 'caidel' )
			);
		} elseif ( $status['trial'] && $credits <= 0.25 ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html(
					sprintf(
						/* translators: %s: answers left. */
						__( 'Your CAIDEL trial has %s AI answers left.', 'caidel' ),
						number_format_i18n( $status['creditsLeft'] )
					)
				),
				esc_url( $settings ),
				esc_html__( 'Settings', 'caidel' )
			);
		}

		$sync = $status['sync'];

		if ( ! empty( $sync['failing_since'] ) && ( time() - (int) $sync['failing_since'] ) > 6 * HOUR_IN_SECONDS ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
				esc_html__( 'CAIDEL sync has been failing.', 'caidel' ),
				esc_html(
					sprintf(
						/* translators: %s: the last error. */
						__( 'Product changes are not reaching the search index. Last error: %s', 'caidel' ),
						isset( $sync['last_error'] ) ? $sync['last_error'] : ''
					)
				),
				esc_url( $settings ),
				esc_html__( 'Settings', 'caidel' )
			);
		}
	}

	/**
	 * A backend refusal reason as a sentence a merchant can act on.
	 *
	 * @param string $reason Reason from the backend.
	 * @return string
	 */
	public static function reason_sentence( $reason ) {
		$sentences = array(
			'trial expired'         => __( 'Your free trial has ended. Shoppers are getting WooCommerce\'s own search and no AI advice.', 'caidel' ),
			'trial credits used up' => __( 'The trial\'s AI answers have all been used. Shoppers are getting WooCommerce\'s own search and no AI advice.', 'caidel' ),
			'trial limit reached'   => __( 'The trial has reached its limit. Shoppers are getting WooCommerce\'s own search and no AI advice.', 'caidel' ),
			'unpaired'              => __( 'This shop was unpaired. Connect it again to resume.', 'caidel' ),
			'not verified'          => __( 'This shop is not verified. Connect it again.', 'caidel' ),
		);

		return isset( $sentences[ $reason ] ) ? $sentences[ $reason ] : (string) $reason;
	}
}
