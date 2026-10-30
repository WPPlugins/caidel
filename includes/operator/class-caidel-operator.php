<?php
/**
 * The operator agent, from the shop's side: the key it acts with, and the proxy
 * the Operator screen talks through.
 *
 * The agent runs at the backend and reaches the shop through the REST API with
 * an *application password* — a core WordPress credential, minted here for the
 * administrator who enables it, listed under their profile, and revocable there
 * without us. That is the whole reason it is an application password and not a
 * key of our own: the merchant can see it and end it in a place they already
 * know, and nothing in this plugin has to be trusted for that to be true.
 *
 * What the agent can do with the key is narrowed at the backend (a curated tool
 * catalogue and a denylist) and gated by the merchant's review of every change.
 * What the key itself can do is whatever the account can do — which is why the
 * Settings copy asks for a dedicated shop-manager account rather than the owner's.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enables, revokes and proxies the operator.
 */
final class Caidel_Operator {

	/**
	 * Nonce action for the Operator screen and the Settings card.
	 */
	const NONCE = 'caidel_operator';

	/**
	 * Option: which application password is ours, and whose.
	 */
	const OPTION = 'caidel_operator';

	/**
	 * The name the password is listed under in the user's profile.
	 */
	const PASSWORD_NAME = 'CAIDEL Operator';

	/**
	 * The dedicated account the agent acts as, its role, and the one capability
	 * of ours that the `caidel/v1/admin/*` routes check.
	 *
	 * A role rather than an administrator: what the credential can reach is
	 * then bounded at the WordPress level — no users, plugins, themes or site
	 * options — and not only refused by the tool catalogue. And a dedicated
	 * account rather than the merchant's own, so the plugin can tell an
	 * agent's edit from the merchant's: the loop guard in the outbox drops
	 * events this account causes, and only this account.
	 */
	const USER_LOGIN = 'caidel-operator';
	const ROLE       = 'caidel_operator';
	const CAP        = 'caidel_operate';

	/**
	 * Bumped when the role's capabilities change, so they are applied once per version.
	 */
	const ROLE_VERSION = '1';

	/**
	 * Register hooks.
	 */
	public static function register() {
		foreach ( array( 'enable', 'revoke', 'send', 'poll', 'review', 'threads', 'activity', 'undo', 'automation', 'agent_save', 'agent_delete', 'run_now' ) as $action ) {
			add_action( 'wp_ajax_caidel_operator_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}

		add_action( 'init', array( __CLASS__, 'register_role' ), 5 );
	}

	/**
	 * The operator's role: WooCommerce's shop manager plus our capability,
	 * and our capability on administrators, so a human admin and the agent
	 * pass the same checks. Applied once per ROLE_VERSION.
	 */
	public static function register_role() {
		if ( get_option( 'caidel_operator_role_version', '' ) === self::ROLE_VERSION && get_role( self::ROLE ) ) {
			return;
		}

		$manager = get_role( 'shop_manager' );
		$caps    = $manager ? $manager->capabilities : array();

		// Without WooCommerce's role to copy, the minimum a shop assistant needs.
		if ( ! $caps ) {
			foreach ( array( 'read', 'edit_posts', 'edit_others_posts', 'publish_posts', 'edit_pages', 'edit_others_pages', 'publish_pages', 'upload_files', 'moderate_comments', 'manage_woocommerce', 'edit_products', 'edit_others_products', 'publish_products', 'edit_shop_orders', 'edit_others_shop_orders', 'edit_shop_coupons', 'edit_others_shop_coupons', 'publish_shop_coupons' ) as $cap ) {
				$caps[ $cap ] = true;
			}
		}

		// Never these, whatever shop_manager carries on this site.
		foreach ( array( 'manage_options', 'edit_users', 'create_users', 'delete_users', 'list_users', 'promote_users', 'install_plugins', 'activate_plugins', 'edit_plugins', 'delete_plugins', 'update_plugins', 'install_themes', 'switch_themes', 'edit_themes', 'delete_themes', 'update_core', 'edit_files', 'export', 'import' ) as $cap ) {
			unset( $caps[ $cap ] );
		}

		$caps[ self::CAP ] = true;

		remove_role( self::ROLE );
		add_role( self::ROLE, __( 'CAIDEL Operator', 'caidel' ), $caps );

		$administrator = get_role( 'administrator' );

		if ( $administrator ) {
			$administrator->add_cap( self::CAP );
		}

		update_option( 'caidel_operator_role_version', self::ROLE_VERSION, false );
	}

	/**
	 * The dedicated user, created on first use.
	 *
	 * A random password nobody knows: the account exists to hold an
	 * application password and to be the author of what the agent does. Its
	 * e-mail is a placeholder on the shop's own domain and is never mailed.
	 *
	 * @return WP_User|WP_Error
	 */
	public static function account() {
		$user = get_user_by( 'login', self::USER_LOGIN );

		if ( $user instanceof WP_User ) {
			if ( ! in_array( self::ROLE, (array) $user->roles, true ) ) {
				$user->set_role( self::ROLE );
			}

			return $user;
		}

		$host    = wp_parse_url( home_url(), PHP_URL_HOST );
		$user_id = wp_insert_user(
			array(
				'user_login'           => self::USER_LOGIN,
				'user_pass'            => wp_generate_password( 48, true, true ),
				'user_email'           => self::USER_LOGIN . '@' . ( $host ? $host : 'example.invalid' ),
				'display_name'         => __( 'CAIDEL Operator', 'caidel' ),
				'role'                 => self::ROLE,
				'show_admin_bar_front' => 'false',
				'description'          => __( 'The account CAIDEL\'s AI Operator and automations act as. It holds an application password and nothing else; revoke it under CAIDEL → Settings.', 'caidel' ),
			)
		);

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$user = get_userdata( (int) $user_id );

		return $user instanceof WP_User ? $user : new WP_Error( 'caidel_operator_account', __( 'The operator account could not be created.', 'caidel' ) );
	}

	/**
	 * Whether a user id is the operator's account: the outbox's loop guard.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public static function is_operator_user( $user_id ) {
		$state = self::state();

		return ! empty( $state['user_id'] ) && (int) $state['user_id'] === (int) $user_id;
	}

	/**
	 * The automations catalogue with this shop's switches on it.
	 *
	 * @return array|WP_Error
	 */
	public static function automations() {
		$reply = self::client()->call( 'GET', '/v1/automations' );

		return is_wp_error( $reply ) ? $reply : ( isset( $reply['automations'] ) ? (array) $reply['automations'] : array() );
	}

	/**
	 * The shop's time zone as an IANA name, which is what schedules are kept in.
	 *
	 * A shop set to a plain UTC offset has no IANA name; WordPress renders
	 * that as "+02:00", which the backend cannot use, so it falls back to UTC
	 * and the screen says so.
	 *
	 * @return string
	 */
	public static function shop_timezone() {
		$name = function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : '';

		return '' !== $name && false === strpos( $name, ':' ) && '+' !== $name[0] && '-' !== $name[0] ? $name : 'UTC';
	}

	/**
	 * The latest closing reports of automations and agents, for the Dashboard.
	 *
	 * @param int $limit How many.
	 * @return array|WP_Error
	 */
	public static function reports( $limit = 10 ) {
		$reply = self::client()->call( 'GET', '/v1/operator/reports?limit=' . (int) $limit );

		return is_wp_error( $reply ) ? $reply : ( isset( $reply['reports'] ) ? (array) $reply['reports'] : array() );
	}

	/**
	 * Start a scheduled automation or agent now.
	 */
	public static function ajax_run_now() {
		self::guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$target = isset( $_POST['automation'] ) ? sanitize_text_field( wp_unslash( $_POST['automation'] ) ) : '';

		if ( ! preg_match( '/^[a-z0-9_-]{1,40}$/', $target ) ) {
			wp_send_json_error( array( 'message' => __( 'Bad automation id.', 'caidel' ) ) );
		}

		$reply = self::client()->call( 'POST', '/v1/automations/' . rawurlencode( $target ) . '/run', array() );

		if ( is_wp_error( $reply ) ) {
			wp_send_json_error( array( 'message' => $reply->get_error_message() ) );
		}

		wp_send_json_success(
			array_merge(
				(array) $reply,
				array(
					'message' => __( 'Started. Its report appears on the Dashboard under "From your agents" in a minute or two (reload to see it), and the run is listed under AI Operator → Automations.', 'caidel' ),
				)
			)
		);
	}

	/**
	 * The merchant's own agents, with the groups, triggers and limits the form is built from.
	 *
	 * @return array|WP_Error `{agents, groups, triggers, weekdays, limits}`.
	 */
	public static function agents() {
		return self::client()->call( 'GET', '/v1/agents' );
	}

	/**
	 * Create or change one of the merchant's agents.
	 */
	public static function ajax_agent_save() {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$agent_id = isset( $_POST['agent'] ) ? sanitize_text_field( wp_unslash( $_POST['agent'] ) ) : '';
		$groups   = isset( $_POST['groups'] ) && is_array( $_POST['groups'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['groups'] ) ) : array();
		$body     = array(
			'name'    => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'task'    => isset( $_POST['task'] ) ? trim( wp_strip_all_tags( wp_unslash( $_POST['task'] ) ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Stripped and trimmed here.
			'trigger' => isset( $_POST['trigger'] ) ? preg_replace( '/[^a-z0-9_:]/', '', (string) wp_unslash( $_POST['trigger'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reduced to its alphabet here.
			'groups'  => array_values( array_filter( $groups ) ),
			'mode'    => isset( $_POST['mode'] ) && 'act' === $_POST['mode'] ? 'act' : 'propose',
			'enabled' => ! empty( $_POST['enabled'] ) && '0' !== $_POST['enabled'],
		);

		if ( isset( $_POST['hour'] ) && '' !== $_POST['hour'] ) {
			$body['hour'] = max( 0, min( 23, (int) $_POST['hour'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$body['timezone'] = self::shop_timezone();

		if ( '' !== $agent_id && ! preg_match( '/^a-[0-9a-f]{8}$/', $agent_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Bad agent id.', 'caidel' ) ) );
		}

		$reply = '' === $agent_id
			? self::client()->call( 'POST', '/v1/agents', $body )
			: self::client()->call( 'PUT', '/v1/agents/' . rawurlencode( $agent_id ), $body );

		if ( is_wp_error( $reply ) ) {
			wp_send_json_error( array( 'message' => $reply->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'agent'   => $reply,
				'message' => '' === $agent_id
					? __( 'Agent created. It runs on its trigger from now on; its runs appear under AI Operator → Automations.', 'caidel' )
					: __( 'Saved.', 'caidel' ),
			)
		);
	}

	/**
	 * Remove one of the merchant's agents.
	 */
	public static function ajax_agent_delete() {
		self::guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$agent_id = isset( $_POST['agent'] ) ? sanitize_text_field( wp_unslash( $_POST['agent'] ) ) : '';

		if ( ! preg_match( '/^a-[0-9a-f]{8}$/', $agent_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Bad agent id.', 'caidel' ) ) );
		}

		self::reply( self::client()->call( 'DELETE', '/v1/agents/' . rawurlencode( $agent_id ) ) );
	}

	/**
	 * Switch, set the mode of, or instruct one automation.
	 */
	public static function ajax_automation() {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$id           = isset( $_POST['automation'] ) ? sanitize_key( wp_unslash( $_POST['automation'] ) ) : '';
		$enabled      = ! empty( $_POST['enabled'] ) && '0' !== $_POST['enabled'];
		$mode         = isset( $_POST['mode'] ) && 'act' === $_POST['mode'] ? 'act' : 'propose';
		$instructions = isset( $_POST['instructions'] ) ? trim( wp_strip_all_tags( wp_unslash( $_POST['instructions'] ), false ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Stripped here.
		$body         = array(
			'enabled'      => $enabled,
			'mode'         => $mode,
			'instructions' => $instructions,
		);

		// When a scheduled one fires: the merchant's hour and weekday, in the
		// shop's own time zone, which travels with every save so the backend
		// never has to guess it.
		if ( isset( $_POST['hour'] ) && '' !== $_POST['hour'] ) {
			$body['hour'] = max( 0, min( 23, (int) $_POST['hour'] ) );
		}
		if ( isset( $_POST['weekday'] ) && '' !== $_POST['weekday'] ) {
			$body['weekday'] = max( 0, min( 6, (int) $_POST['weekday'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$body['timezone'] = self::shop_timezone();

		if ( ! preg_match( '/^[a-z_]{1,40}$/', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown automation.', 'caidel' ) ) );
		}

		if ( mb_strlen( $instructions ) > 400 ) {
			wp_send_json_error( array( 'message' => __( 'Instructions can be at most 400 characters.', 'caidel' ) ) );
		}

		$reply = self::client()->call( 'PUT', '/v1/automations/' . rawurlencode( $id ), $body );

		if ( is_wp_error( $reply ) ) {
			wp_send_json_error( array( 'message' => $reply->get_error_message() ) );
		}

		wp_send_json_success(
			array_merge(
				$reply,
				array(
					'message' => $enabled
						? ( 'act' === $mode ? __( 'On. It acts on its own and logs every change under Operator → Activity.', 'caidel' ) : __( 'On. What it wants to change appears under Operator as a run needing your review.', 'caidel' ) )
						: __( 'Off.', 'caidel' ),
				)
			)
		);
	}

	// --- state ------------------------------------------------------------------

	/**
	 * What this shop stored when it enabled the operator.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );

		return is_array( $state ) ? $state : array();
	}

	/**
	 * Whether operator access is switched on here.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$state = self::state();

		return ! empty( $state['uuid'] ) && ! empty( $state['user_id'] );
	}

	/**
	 * Why the operator cannot be used right now, in the merchant's terms.
	 *
	 * @return string Empty when it can.
	 */
	public static function unavailable_reason() {
		if ( ! Caidel_Sync_Signup::is_connected() ) {
			return __( 'This shop is not connected to CAIDEL. Connect it in Settings first.', 'caidel' );
		}

		if ( ! self::is_enabled() ) {
			return __( 'Operator access is not enabled. Switch it on under Settings → Operator access.', 'caidel' );
		}

		return '';
	}

	/**
	 * Why enabling would fail, before trying.
	 *
	 * @return string Empty when enabling can proceed.
	 */
	public static function cannot_enable_reason() {
		if ( ! Caidel_Sync_Signup::is_connected() ) {
			return __( 'Connect this shop to CAIDEL first.', 'caidel' );
		}

		if ( ! function_exists( 'wp_is_application_passwords_available' ) || ! wp_is_application_passwords_available() ) {
			return __( 'Application passwords are not available on this site. They need HTTPS, and a plugin or host setting can switch them off; the operator cannot be enabled without them.', 'caidel' );
		}

		return '';
	}

	// --- enable / revoke ------------------------------------------------------------

	/**
	 * Mint the application password and hand it to the backend.
	 *
	 * Minted for the user pressing the button, in their name, so it appears
	 * under *their* profile. If the backend cannot take it, it is deleted again
	 * at once: a password that exists nowhere but WordPress is a loose end.
	 *
	 * @return array|WP_Error What the Settings card shows.
	 */
	public static function enable() {
		$reason = self::cannot_enable_reason();

		if ( '' !== $reason ) {
			return new WP_Error( 'caidel_operator_unavailable', $reason );
		}

		if ( self::is_enabled() ) {
			return self::status_for_screen();
		}

		self::register_role();
		$user = self::account();

		if ( is_wp_error( $user ) ) {
			return $user;
		}

		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return new WP_Error( 'caidel_operator_unavailable', __( 'Application passwords are switched off for the operator account by a plugin or host setting; the operator cannot be enabled without them.', 'caidel' ) );
		}

		$made = WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array(
				'name'   => self::PASSWORD_NAME,
				'app_id' => wp_generate_uuid4(),
			)
		);

		if ( is_wp_error( $made ) ) {
			return $made;
		}

		list( $password, $item ) = $made;

		$client = new Caidel_Sync_Client( Caidel_Plugin::instance()->settings_for_sync() );
		$stored = $client->call(
			'PUT',
			'/v1/operator/credential',
			array(
				'username' => $user->user_login,
				'password' => $password,
				'restUrl'  => untrailingslashit( rest_url() ),
				'mcpUrl'   => self::mcp_url(),
			)
		);

		if ( is_wp_error( $stored ) ) {
			WP_Application_Passwords::delete_application_password( $user->ID, $item['uuid'] );

			return $stored;
		}

		update_option(
			self::OPTION,
			array(
				'uuid'       => $item['uuid'],
				'user_id'    => $user->ID,
				'user_login' => $user->user_login,
				'enabled_at' => time(),
				'sealed'     => ! empty( $stored['sealed'] ),
			),
			false
		);

		// The operator answers questions about shoppers from what CAIDEL holds,
		// so enabling it is the moment sharing turns on. The card says so before
		// the button; both switches then stay locked on until access is revoked.
		Caidel_Plugin::instance()->update_fields(
			array(
				'analytics_enabled' => '1',
				'analytics_backend' => '1',
			)
		);

		return self::status_for_screen();
	}

	/**
	 * Delete the password here and forget it there.
	 *
	 * Local first, always: a backend that cannot be reached must not leave a
	 * working password behind, and the backend's copy is useless without it.
	 *
	 * @param bool $tell_backend False when the backend is being erased anyway.
	 * @return true|WP_Error
	 */
	public static function revoke( $tell_backend = true ) {
		$state = self::state();

		if ( ! empty( $state['uuid'] ) && ! empty( $state['user_id'] ) ) {
			WP_Application_Passwords::delete_application_password( (int) $state['user_id'], (string) $state['uuid'] );
		}

		delete_option( self::OPTION );

		if ( ! $tell_backend ) {
			return true;
		}

		$client = new Caidel_Sync_Client( Caidel_Plugin::instance()->settings_for_sync() );
		$result = $client->call( 'DELETE', '/v1/operator/credential' );

		if ( is_wp_error( $result ) ) {
			return new WP_Error(
				'caidel_operator_revoke',
				sprintf(
					/* translators: %s: backend error. */
					__( 'The password was deleted here, so the agent can no longer act. The backend could not be told to forget its copy: %s', 'caidel' ),
					$result->get_error_message()
				)
			);
		}

		return true;
	}

	/**
	 * The MCP Adapter's endpoint, when the site runs it.
	 *
	 * Optional at the backend: the REST catalogue is the floor and this is a
	 * ceiling gained when present. Detected by the plugin file rather than by
	 * calling the route, which needs the very credential being minted.
	 *
	 * @return string
	 */
	private static function mcp_url() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( is_plugin_active( 'mcp-adapter/mcp-adapter.php' ) ) {
			return untrailingslashit( rest_url( 'mcp/mcp-adapter-default-server' ) );
		}

		return '';
	}

	/**
	 * What the Settings card shows.
	 *
	 * @return array
	 */
	public static function status_for_screen() {
		$state = self::state();
		$user  = ! empty( $state['user_id'] ) ? get_userdata( (int) $state['user_id'] ) : false;

		return array(
			'enabled'   => self::is_enabled(),
			'user'      => $user ? $user->display_name : ( isset( $state['user_login'] ) ? $state['user_login'] : '' ),
			'login'     => isset( $state['user_login'] ) ? $state['user_login'] : '',
			// False for a shop that enabled on an administrator's account before
			// the dedicated account existed; re-enabling moves it.
			'dedicated' => isset( $state['user_login'] ) && self::USER_LOGIN === $state['user_login'],
			'enabledAt' => isset( $state['enabled_at'] ) ? (int) $state['enabled_at'] : 0,
			'sealed'    => ! empty( $state['sealed'] ),
			'cannot'    => self::cannot_enable_reason(),
		);
	}

	// --- proxy ----------------------------------------------------------------------

	/**
	 * The signed client.
	 *
	 * @return Caidel_Sync_Client
	 */
	private static function client() {
		return new Caidel_Sync_Client( Caidel_Plugin::instance()->settings_for_sync() );
	}

	/**
	 * What the backend says about this shop's operator.
	 *
	 * @return array|WP_Error
	 */
	public static function overview() {
		return self::client()->call( 'GET', '/v1/operator' );
	}

	/**
	 * Recent threads of one kind.
	 *
	 * @param string $kind `operator` for conversations, `automation` for every automation's runs, '' for all.
	 * @return array|WP_Error
	 */
	public static function threads( $kind = 'operator' ) {
		$kind  = in_array( $kind, array( 'operator', 'automation' ), true ) ? $kind : '';
		$reply = self::client()->call( 'GET', '/v1/operator/threads' . ( '' !== $kind ? '?kind=' . $kind : '' ) );

		return is_wp_error( $reply ) ? $reply : ( isset( $reply['threads'] ) ? (array) $reply['threads'] : array() );
	}

	/**
	 * Executed changes, newest first.
	 *
	 * @param int $limit Rows.
	 * @return array|WP_Error
	 */
	public static function activity( $limit = 100 ) {
		$reply = self::client()->call( 'GET', '/v1/operator/activity?limit=' . absint( $limit ) );

		return is_wp_error( $reply ) ? $reply : ( isset( $reply['activity'] ) ? (array) $reply['activity'] : array() );
	}

	/**
	 * Switch the operator on.
	 */
	public static function ajax_enable() {
		self::guard( false );
		self::reply( self::enable() );
	}

	/**
	 * Switch it off.
	 */
	public static function ajax_revoke() {
		self::guard( false );
		$result = self::revoke( true );
		self::reply( is_wp_error( $result ) ? $result : array( 'message' => __( 'Revoked. The agent can no longer act on this shop.', 'caidel' ) ) );
	}

	/**
	 * One message from the merchant.
	 */
	public static function ajax_send() {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$thread  = isset( $_POST['thread'] ) ? sanitize_key( wp_unslash( $_POST['thread'] ) ) : '';
		$message = isset( $_POST['message'] ) ? trim( wp_strip_all_tags( wp_unslash( $_POST['message'] ), false ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Stripped here.
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! preg_match( '/^[a-z0-9_-]{1,40}$/', $thread ) ) {
			wp_send_json_error( array( 'message' => __( 'Bad conversation id.', 'caidel' ) ) );
		}

		if ( '' === $message ) {
			wp_send_json_error( array( 'message' => __( 'Say something first.', 'caidel' ) ) );
		}

		self::reply( self::client()->call( 'POST', '/v1/operator/threads/' . rawurlencode( $thread ) . '/messages', array( 'message' => mb_substr( $message, 0, 4000 ) ) ) );
	}

	/**
	 * Where a run stands.
	 */
	public static function ajax_poll() {
		self::guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$run = isset( $_POST['run'] ) ? sanitize_key( wp_unslash( $_POST['run'] ) ) : '';

		if ( ! preg_match( '/^[a-f0-9]{8,32}$/', $run ) ) {
			wp_send_json_error( array( 'message' => __( 'Bad run id.', 'caidel' ) ) );
		}

		self::reply( self::client()->call( 'GET', '/v1/operator/runs/' . rawurlencode( $run ) ) );
	}

	/**
	 * The merchant's decisions on a run's proposed changes.
	 */
	public static function ajax_review() {
		self::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$run       = isset( $_POST['run'] ) ? sanitize_key( wp_unslash( $_POST['run'] ) ) : '';
		$note      = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '';
		$decisions = isset( $_POST['decisions'] ) && is_array( $_POST['decisions'] ) ? wp_unslash( $_POST['decisions'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each entry is validated below.
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! preg_match( '/^[a-f0-9]{8,32}$/', $run ) ) {
			wp_send_json_error( array( 'message' => __( 'Bad run id.', 'caidel' ) ) );
		}

		$clean = array();

		foreach ( $decisions as $change_id => $verdict ) {
			$change_id = sanitize_key( $change_id );

			if ( ! preg_match( '/^c[0-9]{1,4}$/', $change_id ) ) {
				continue;
			}

			// A batch: the ticked item ids, `decisions[c1][approve][]`. An empty
			// list is a rejection of every item, which the backend also reads it as.
			if ( is_array( $verdict ) ) {
				$ids                 = isset( $verdict['approve'] ) && is_array( $verdict['approve'] ) ? $verdict['approve'] : array();
				$clean[ $change_id ] = array( 'approve' => array_values( array_filter( array_map( 'sanitize_text_field', $ids ), 'strlen' ) ) );
				continue;
			}

			$clean[ $change_id ] = 'approve' === $verdict ? 'approve' : 'reject';
		}

		self::reply(
			self::client()->call(
				'POST',
				'/v1/operator/runs/' . rawurlencode( $run ) . '/review',
				array(
					'decisions' => (object) $clean,
					'note'      => mb_substr( $note, 0, 500 ),
				)
			)
		);
	}

	/**
	 * Recent conversations, for the sidebar.
	 */
	public static function ajax_threads() {
		self::guard();
		$threads = self::threads();
		self::reply( is_wp_error( $threads ) ? $threads : array( 'threads' => $threads ) );
	}

	/**
	 * Executed changes.
	 */
	public static function ajax_activity() {
		self::guard();
		$activity = self::activity();
		self::reply( is_wp_error( $activity ) ? $activity : array( 'activity' => $activity ) );
	}

	/**
	 * Put one executed change back, from the Activity tab.
	 *
	 * The backend holds the request that reverses the change — the old field
	 * values, or a move to the bin — and sends it with the operator's own
	 * credential; the reversal is logged as a write like any other.
	 */
	public static function ajax_undo() {
		self::guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$activity_id = isset( $_POST['activity'] ) ? absint( $_POST['activity'] ) : 0;

		if ( ! $activity_id ) {
			wp_send_json_error( array( 'message' => __( 'Bad activity id.', 'caidel' ) ) );
		}

		$reply = self::client()->call( 'POST', '/v1/operator/activity/' . $activity_id . '/undo', array() );

		if ( is_wp_error( $reply ) ) {
			self::reply( $reply );
		}

		self::reply(
			array(
				'status'  => isset( $reply['status'] ) ? (string) $reply['status'] : '',
				'message' => isset( $reply['status'] ) && 'done' === $reply['status']
					? __( 'Put back. The reversal is listed as its own entry.', 'caidel' )
					: sprintf(
						/* translators: %s: what the shop answered. */
						__( 'The shop refused the reversal: %s', 'caidel' ),
						isset( $reply['result'] ) ? (string) $reply['result'] : ''
					),
			)
		);
	}

	/**
	 * Nonce, capability, availability.
	 *
	 * @param bool $needs_operator Whether the operator must be enabled for this call.
	 */
	private static function guard( $needs_operator = true ) {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'caidel' ) ), 403 );
		}

		if ( $needs_operator ) {
			$reason = self::unavailable_reason();

			if ( '' !== $reason ) {
				wp_send_json_error( array( 'message' => $reason ) );
			}
		}
	}

	/**
	 * A result or an error, as JSON.
	 *
	 * @param array|WP_Error $result Outcome.
	 */
	private static function reply( $result ) {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}
}
