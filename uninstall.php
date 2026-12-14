<?php
/**
 * Uninstall handler for CAIDEL plugin.
 *
 * @package Caidel
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/*
 * Erase the shop on CAIDEL too, before its key is deleted below. Removing the
 * plugin removes the shop's data here; it must not leave CAIDEL's copy of the
 * catalogue and of what shoppers asked behind, held by a key nobody has any
 * more. The account, the subscription and the usage stay on CAIDEL's side, as
 * they do for "Disconnect and erase", so reinstalling and connecting again
 * finds the same customer.
 *
 * Best effort and short: an unreachable server must not stall the uninstall,
 * and support can erase a shop the call did not reach.
 */
$caidel_settings = get_option( 'caidel_settings', array() );

if ( is_array( $caidel_settings ) && ! empty( $caidel_settings['site_key'] ) ) {
	require_once __DIR__ . '/includes/sync/class-caidel-sync-signup.php';
	require_once __DIR__ . '/includes/sync/class-caidel-sync-client.php';

	$caidel_client = new Caidel_Sync_Client(
		wp_parse_args(
			$caidel_settings,
			array(
				// Caidel_Plugin::DEFAULT_REMOTE_ORIGIN; the plugin class is not loaded here.
				'remote_origin' => 'https://woo.caidel.com',
			)
		)
	);
	$caidel_client->unpair( 5 );
}

delete_option( 'caidel_settings' );
delete_site_option( 'caidel_settings' );
delete_option( 'caidel_show_install_notice' );
delete_site_option( 'caidel_show_install_notice' );
delete_option( 'caidel_install_notice_token' );
delete_site_option( 'caidel_install_notice_token' );
delete_option( 'caidel_agent_rewrites' );
delete_site_option( 'caidel_agent_rewrites' );

/*
 * The analytics tables hold the merchant's own measurements, so removing the
 * plugin removes them. Anything worth keeping is exported before uninstalling,
 * and leaving orphaned tables behind in someone's database is not a courtesy.
 */
require_once __DIR__ . '/includes/analytics/class-caidel-analytics-store.php';

// Store::drop() clears the rollup's freshness marker, and names it through the
// class that owns it rather than repeating the option string. Nothing else in
// this file needs the rollup, but dropping without it is a fatal.
require_once __DIR__ . '/includes/analytics/class-caidel-analytics-rollup.php';

Caidel_Analytics_Store::drop();
Caidel_Analytics_Rollup::unschedule();

// The merchant's instructions and private policies live in their own post type.
require_once __DIR__ . '/includes/agents/class-caidel-agent-rules.php';

Caidel_Agent_Rules::uninstall();

delete_transient( 'caidel_rules_global' );
delete_transient( 'caidel_policy_lines' );

// Provenance of applied copy suggestions. The text itself stays: it is the
// merchant's product description now, and the revision history keeps the old one.
delete_post_meta_by_key( '_caidel_suggestion' );
delete_transient( 'caidel_suggestions_pending' );
delete_transient( 'caidel_suggestions_list' );
delete_transient( 'caidel_support_unread' );
delete_transient( 'caidel_vocabulary_pending' );
delete_transient( 'caidel_vocabulary_list' );
delete_transient( 'caidel_vocabulary_public' );

// The Trends tab's few-minute copy of the backend's panels, one per range.
foreach ( array( 7, 14, 30, 90, 365 ) as $caidel_days ) {
	delete_transient( 'caidel_remote_panels_' . $caidel_days );
}
delete_option( 'caidel_db_version' );
delete_site_option( 'caidel_db_version' );
delete_option( 'caidel_signup' );

// The operator's application password is a core credential on a user's
// profile. Removing the plugin must not leave a working key behind.
require_once __DIR__ . '/includes/operator/class-caidel-operator.php';

$caidel_operator_state = get_option( 'caidel_operator', array() );

if ( is_array( $caidel_operator_state ) && ! empty( $caidel_operator_state['uuid'] ) && ! empty( $caidel_operator_state['user_id'] ) && class_exists( 'WP_Application_Passwords' ) ) {
	WP_Application_Passwords::delete_application_password( (int) $caidel_operator_state['user_id'], (string) $caidel_operator_state['uuid'] );
}

// The dedicated account and its role go too. Anything it authored — replies
// to reviews, order notes — is reassigned to the first administrator rather
// than deleted with it.
$caidel_operator_user = get_user_by( 'login', Caidel_Operator::USER_LOGIN );

if ( $caidel_operator_user instanceof WP_User ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	$caidel_admins = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	wp_delete_user( $caidel_operator_user->ID, $caidel_admins ? (int) $caidel_admins[0] : null );
}

$caidel_admin_role = get_role( 'administrator' );

if ( $caidel_admin_role ) {
	$caidel_admin_role->remove_cap( Caidel_Operator::CAP );
}

remove_role( Caidel_Operator::ROLE );
delete_option( 'caidel_operator_role_version' );
delete_option( 'caidel_operator' );
delete_option( 'caidel_sync_status' );
delete_option( 'caidel_sync_snapshot' );
delete_option( 'caidel_sync_run' );
delete_option( 'caidel_sync_history' );
delete_option( 'caidel_sync_lock' );
delete_option( 'caidel_sync_kick' );
