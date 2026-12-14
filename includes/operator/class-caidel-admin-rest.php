<?php
/**
 * CAIDEL's own admin surface over REST: what the operator agent reads and
 * proposes about the plugin itself.
 *
 * The public `caidel/v1` routes serve shoppers and shopping agents and stay
 * anonymous. Everything under `caidel/v1/admin/` needs a user who can manage
 * this site — the application password the plugin minted for the operator
 * authenticates natively, so no nonce is involved (WordPress asks for one only
 * with cookie auth).
 *
 * Every handler returns a value or a WP_Error and never exits: the AJAX
 * guards elsewhere couple nonce, capability and `wp_send_json` in one call,
 * which is exactly what a REST route cannot reuse.
 *
 * What is not here, on purpose: the connection, the site key, the operator
 * credential, the remote origin, and the plugin's on/off switches. The
 * switches are readable but not writable — flipping the wrong one breaks the
 * operator that proposed it — so a patch naming one is refused with the reason.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The `caidel/v1/admin/*` routes.
 */
class Caidel_Admin_Rest {

	/**
	 * Shared with the public agent routes; the `admin/` prefix is the boundary.
	 */
	const NAMESPACE_V1 = 'caidel/v1';

	/**
	 * The settings a PATCH may carry. Everything else in the settings view is
	 * read-only here.
	 */
	const EDITABLE = array( 'chat_mode', 'chat_greeting', 'chat_side', 'chat_size', 'chat_placeholder', 'chat_title', 'chat_launcher', 'search_api_limit' );

	/**
	 * Register the routes.
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * The routes, each with the same permission callback.
	 */
	public static function routes() {
		$routes = array(
			array( 'admin/status', 'GET', 'status' ),
			array( 'admin/settings', 'GET', 'settings' ),
			array( 'admin/settings', 'PATCH', 'patch_settings' ),
			array( 'admin/rules', 'GET', 'rules' ),
			array( 'admin/rules', 'POST', 'save_rule' ),
			array( 'admin/rules/(?P<id>\d+)', 'PUT', 'save_rule' ),
			array( 'admin/rules/(?P<id>\d+)', 'DELETE', 'delete_rule' ),
			array( 'admin/suggestions/(?P<id>[0-9a-f]{8,32})/decision', 'POST', 'decide_suggestion' ),
		);

		foreach ( $routes as $route ) {
			register_rest_route(
				self::NAMESPACE_V1,
				'/' . $route[0],
				array(
					'methods'             => $route[1],
					'callback'            => array( __CLASS__, $route[2] ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				)
			);
		}
	}

	/**
	 * Who may call these: the operator's account, or an administrator.
	 *
	 * `caidel_operate` is granted to the operator's role and to administrators
	 * by `Caidel_Operator::register_role()`; the filter lets a site widen it.
	 *
	 * @return true|WP_Error
	 */
	public static function permission() {
		$capability = apply_filters( 'caidel_admin_capability', Caidel_Operator::CAP );

		if ( current_user_can( $capability ) ) {
			return true;
		}

		return new WP_Error(
			'caidel_rest_forbidden',
			__( 'CAIDEL\'s admin routes need an account that manages this site.', 'caidel' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	// --- status and settings ------------------------------------------------------

	/**
	 * How the plugin is doing, in one read.
	 *
	 * @return WP_REST_Response
	 */
	public static function status() {
		$signup   = Caidel_Sync_Signup::status_for_screen();
		$settings = Caidel_Plugin::instance()->settings_for_sync();

		return rest_ensure_response(
			array(
				'version'            => Caidel_Plugin::VERSION,
				'connected'          => ! empty( $signup['connected'] ),
				'host'               => isset( $signup['host'] ) ? $signup['host'] : '',
				'account'            => array(
					'allowed'        => ! empty( $signup['allowed'] ),
					'reason'         => isset( $signup['reason'] ) ? $signup['reason'] : '',
					'trial'          => ! empty( $signup['trial'] ),
					'creditsGranted' => isset( $signup['creditsGranted'] ) ? (int) $signup['creditsGranted'] : 0,
					'creditsLeft'    => isset( $signup['creditsLeft'] ) ? (int) $signup['creditsLeft'] : 0,
					'daysLeft'       => isset( $signup['daysLeft'] ) ? $signup['daysLeft'] : null,
				),
				'sync'               => isset( $signup['sync'] ) && is_array( $signup['sync'] ) ? $signup['sync'] : array(),
				'operator'           => array( 'enabled' => Caidel_Operator::is_enabled() ),
				'analytics'          => array(
					'recording'        => ! empty( $settings['analytics_enabled'] ),
					'sharedWithCaidel' => ! empty( $settings['analytics_backend'] ),
				),
				'suggestionsPending' => Caidel_Suggestions::pending_count(),
			)
		);
	}

	/**
	 * The merchant-facing settings, what each means, and which may be patched.
	 *
	 * @return WP_REST_Response
	 */
	public static function settings() {
		return rest_ensure_response( Caidel_Plugin::instance()->settings_for_admin_api() );
	}

	/**
	 * Change the editable settings; refuse anything else by name.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function patch_settings( WP_REST_Request $request ) {
		$patch = self::body( $request );

		if ( empty( $patch ) ) {
			return self::fail( 'caidel_rest_empty', __( 'Nothing to change.', 'caidel' ) );
		}

		$unknown = array_diff( array_keys( $patch ), self::EDITABLE );

		if ( ! empty( $unknown ) ) {
			return self::fail(
				'caidel_rest_not_editable',
				sprintf(
					/* translators: 1: setting names, 2: the editable names. */
					__( '%1$s cannot be changed here. On/off switches are changed by the merchant in CAIDEL → Settings. Editable: %2$s.', 'caidel' ),
					implode( ', ', array_map( 'sanitize_key', $unknown ) ),
					implode( ', ', self::EDITABLE )
				)
			);
		}

		Caidel_Plugin::instance()->update_fields( $patch );
		$view = Caidel_Plugin::instance()->settings_for_admin_api();

		return rest_ensure_response(
			array(
				'changed'  => array_keys( $patch ),
				'settings' => $view['settings'],
			)
		);
	}

	// --- rules ---------------------------------------------------------------------

	/**
	 * Every published rule, all three kinds, with its id and type.
	 *
	 * @return WP_REST_Response
	 */
	public static function rules() {
		$out = array();

		foreach ( array( 'instruction', 'policy', 'preference' ) as $type ) {
			foreach ( Caidel_Agent_Rules::all( $type ) as $post ) {
				$record = Caidel_Agent_Rules::record( $post );

				if ( $record ) {
					$out[] = array_merge(
						array(
							'id'   => (int) $post->ID,
							'type' => $type,
						),
						$record
					);
				}
			}
		}

		return rest_ensure_response(
			array(
				'rules'  => $out,
				'limits' => array(
					'instructionChars'         => Caidel_Agent_Rules::GLOBAL_CHARS,
					'categoryInstructionChars' => Caidel_Agent_Rules::CATEGORY_CHARS,
					'policyChars'              => Caidel_Agent_Rules::POLICY_CHARS,
					'maxPolicies'              => Caidel_Agent_Rules::MAX_POLICIES,
					'maxPreferences'           => Caidel_Agent_Rules::MAX_PREFERENCES,
					'preferenceControls'       => Caidel_Agent_Rules::CONTROLS,
					'preferenceStrengths'      => Caidel_Agent_Rules::STRENGTHS,
				),
			)
		);
	}

	/**
	 * Add a rule, or change one. A change keeps whatever the body does not mention.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_rule( WP_REST_Request $request ) {
		$rule_id = absint( $request['id'] );
		$body    = self::body( $request );
		$base    = array(
			'title'    => '',
			'text'     => '',
			'scope'    => 'all',
			'terms'    => array(),
			'priority' => 0,
		);

		if ( $rule_id ) {
			$post = get_post( $rule_id );

			if ( ! $post || Caidel_Agent_Rules::POST_TYPE !== $post->post_type ) {
				return self::fail( 'caidel_rest_rule_missing', __( 'That rule no longer exists.', 'caidel' ), 404 );
			}

			$type     = Caidel_Agent_Rules::type_of( $rule_id );
			$existing = Caidel_Agent_Rules::record( $post );

			if ( is_array( $existing ) ) {
				$base = array(
					'title'    => $existing['title'],
					'text'     => isset( $existing['text'] ) ? $existing['text'] : ( isset( $existing['body'] ) ? $existing['body'] : '' ),
					'scope'    => $existing['scope'],
					'terms'    => $existing['category_ids'],
					'priority' => $existing['priority'],
					'control'  => isset( $existing['control'] ) ? $existing['control'] : '',
					'strength' => isset( $existing['strength'] ) ? $existing['strength'] : 'medium',
					'targets'  => isset( $existing['target_ids'] ) ? $existing['target_ids'] : array(),
				);
			}
		} else {
			$type = isset( $body['rule_type'] ) ? sanitize_key( (string) $body['rule_type'] ) : 'instruction';
			$type = in_array( $type, array( 'instruction', 'policy', 'preference' ), true ) ? $type : 'instruction';
		}

		if ( '' === $type ) {
			return self::fail( 'caidel_rest_rule_missing', __( 'That rule no longer exists.', 'caidel' ), 404 );
		}

		$input = array(
			'title'    => isset( $body['title'] ) ? (string) $body['title'] : $base['title'],
			'text'     => isset( $body['text'] ) ? (string) $body['text'] : $base['text'],
			'scope'    => isset( $body['scope'] ) ? sanitize_key( (string) $body['scope'] ) : $base['scope'],
			'terms'    => isset( $body['terms'] ) && is_array( $body['terms'] ) ? array_map( 'absint', $body['terms'] ) : $base['terms'],
			'priority' => isset( $body['priority'] ) ? (int) $body['priority'] : (int) $base['priority'],
			'control'  => isset( $body['control'] ) ? sanitize_key( (string) $body['control'] ) : ( isset( $base['control'] ) ? $base['control'] : '' ),
			'strength' => isset( $body['strength'] ) ? sanitize_key( (string) $body['strength'] ) : ( isset( $base['strength'] ) ? $base['strength'] : 'medium' ),
			'targets'  => isset( $body['targets'] ) && is_array( $body['targets'] ) ? array_map( 'absint', $body['targets'] ) : ( isset( $base['targets'] ) ? $base['targets'] : array() ),
		);

		$clean = Caidel_Agent_Rules::sanitize( $input, $type, $rule_id );

		if ( is_wp_error( $clean ) ) {
			return self::fail( $clean->get_error_code(), $clean->get_error_message() );
		}

		$saved = Caidel_Agent_Rules::persist( $rule_id, $type, $clean );

		if ( is_wp_error( $saved ) ) {
			return self::fail( $saved->get_error_code(), $saved->get_error_message(), 500 );
		}

		$record = Caidel_Agent_Rules::record( get_post( $saved ) );

		return rest_ensure_response(
			array_merge(
				array(
					'id'   => (int) $saved,
					'type' => $type,
				),
				is_array( $record ) ? $record : array()
			)
		);
	}

	/**
	 * Remove a rule (to the bin, like the screen does).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function delete_rule( WP_REST_Request $request ) {
		$removed = Caidel_Agent_Rules::remove( absint( $request['id'] ) );

		if ( is_wp_error( $removed ) ) {
			return self::fail( $removed->get_error_code(), $removed->get_error_message(), 404 );
		}

		return rest_ensure_response( array( 'deleted' => absint( $request['id'] ) ) );
	}

	// --- suggestions --------------------------------------------------------------

	/**
	 * Decide one product-copy suggestion the way the Suggestions screen does.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function decide_suggestion( WP_REST_Request $request ) {
		$body     = self::body( $request );
		$decision = isset( $body['decision'] ) ? sanitize_key( (string) $body['decision'] ) : '';
		$text     = isset( $body['text'] ) ? trim( wp_strip_all_tags( (string) $body['text'], false ) ) : '';
		$reason   = isset( $body['reason'] ) ? sanitize_text_field( (string) $body['reason'] ) : '';
		$result   = Caidel_Suggestions::decide( (string) $request['id'], $decision, $text, $reason );

		if ( is_wp_error( $result ) ) {
			return self::fail( $result->get_error_code(), $result->get_error_message() );
		}

		return rest_ensure_response( $result );
	}

	// --- helpers --------------------------------------------------------------------

	/**
	 * The JSON body, or the form body when there is no JSON.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	private static function body( WP_REST_Request $request ) {
		$json = $request->get_json_params();

		if ( is_array( $json ) ) {
			return $json;
		}

		$form = $request->get_body_params();

		return is_array( $form ) ? $form : array();
	}

	/**
	 * A WP_Error the REST layer turns into the right status.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function fail( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}
}
