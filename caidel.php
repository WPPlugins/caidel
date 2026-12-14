<?php
/**
 * Plugin Name: CAIDEL: Agentic Commerce Intelligence for WooCommerce
 * Description: Sell to customers who shop with AI. CAIDEL represents your store to your customers and the AI agents they shop with, helping them find, choose, and buy your products, and brings the customer data back to you.
 * Version: 2.0.2
 * Author: CAIDEL
 * Author URI: https://www.caidel.com
 * Text Domain: caidel
 * Domain Path: /languages
 * Requires at least: 6.0
 * Tested up to: 7.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/caidel-icons.php';
require_once __DIR__ . '/includes/trait-caidel-admin.php';
require_once __DIR__ . '/includes/trait-caidel-settings.php';
require_once __DIR__ . '/includes/trait-caidel-frontend.php';
require_once __DIR__ . '/includes/trait-caidel-export.php';
require_once __DIR__ . '/includes/trait-caidel-knowledge.php';
require_once __DIR__ . '/includes/trait-caidel-search.php';
require_once __DIR__ . '/includes/trait-caidel-blocks.php';
require_once __DIR__ . '/includes/analytics/class-caidel-analytics-store.php';
require_once __DIR__ . '/includes/analytics/class-caidel-analytics-session.php';
require_once __DIR__ . '/includes/analytics/class-caidel-analytics-recorder.php';
require_once __DIR__ . '/includes/analytics/class-caidel-analytics-attribution.php';
require_once __DIR__ . '/includes/analytics/class-caidel-analytics-commerce.php';
require_once __DIR__ . '/includes/analytics/class-caidel-analytics-rollup.php';
require_once __DIR__ . '/includes/analytics/class-caidel-analytics-explorer.php';
require_once __DIR__ . '/includes/analytics/class-caidel-analytics-remote.php';
require_once __DIR__ . '/includes/sync/class-caidel-sync-records.php';
require_once __DIR__ . '/includes/sync/class-caidel-sync-client.php';
require_once __DIR__ . '/includes/sync/class-caidel-sync-outbox.php';
require_once __DIR__ . '/includes/sync/class-caidel-sync-signup.php';
require_once __DIR__ . '/includes/agents/class-caidel-agent-rules.php';
require_once __DIR__ . '/includes/suggestions/class-caidel-suggestions.php';
require_once __DIR__ . '/includes/vocabulary/class-caidel-vocabulary.php';
require_once __DIR__ . '/includes/operator/class-caidel-operator.php';
require_once __DIR__ . '/includes/operator/class-caidel-admin-rest.php';
require_once __DIR__ . '/includes/support/class-caidel-support.php';

/**
 * Main plugin bootstrap class.
 */
final class Caidel_Plugin {

	use Caidel_Admin_Trait;
	use Caidel_Settings_Trait;
	use Caidel_Frontend_Trait;
	use Caidel_Export_Trait;
	use Caidel_Knowledge_Trait;
	use Caidel_Search_Trait;
	use Caidel_Blocks_Trait;

	/**
	 * Option name used to store plugin settings.
	 */
	const OPTION_NAME = 'caidel_settings';

	/**
	 * Option used to store install notice token.
	 */
	const INSTALL_NOTICE_OPTION = 'caidel_install_notice_token';

	/**
	 * Default remote CAIDEL origin.
	 */
	const DEFAULT_REMOTE_ORIGIN = 'https://woo.caidel.com';

	/**
	 * The default before 2.0.0.
	 *
	 * Stored by every save and every connect while it was the default, so a
	 * stored copy means "Auto", not a choice of server. Read as the current
	 * default; no request is ever sent to it.
	 */
	const LEGACY_REMOTE_ORIGIN = 'https://app.caidel.com';

	/**
	 * Plugin version.
	 */
	const VERSION = '2.0.2';

	/**
	 * Instance of the plugin.
	 *
	 * @var Caidel_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Return a singleton instance.
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * The storefront text in the languages shipped in /languages (Dutch, for now).
	 *
	 * A language pack from translate.wordpress.org, once there is one, is
	 * found first and wins; this is what a shop sees until then.
	 *
	 * @return void
	 */
	public function load_bundled_translations() {
		load_plugin_textdomain( 'caidel', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- bundled storefront translations until a language pack exists.
	}

	/**
	 * Register plugin hooks.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'load_bundled_translations' ) );
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_init', array( 'Caidel_Analytics_Store', 'maybe_install' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'redirect_legacy_settings_page' ) );
		add_action( 'admin_notices', array( $this, 'render_install_notice' ) );
		add_action( 'wp_ajax_caidel_dismiss_install_notice', array( $this, 'ajax_dismiss_install_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_filter( 'admin_body_class', array( $this, 'admin_body_class' ) );
		add_filter( 'update_footer', array( $this, 'filter_footer_version' ), 20 );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'filter_plugin_action_links' ) );

		/*
		 * Ahead of everything else on this hook: the token has to be spent and
		 * stripped before another redirect sends the visitor somewhere carrying
		 * it, which would leave a token in a URL that is not the one it was
		 * minted for.
		 */
		add_action( 'template_redirect', array( 'Caidel_Analytics_Attribution', 'handle_landing' ), 1 );
		add_action( 'template_redirect', array( $this, 'maybe_redirect_search_to_products' ) );
		add_action( 'wp_ajax_caidel_export_csv', array( $this, 'ajax_export_csv' ) );
		add_action( 'wp_ajax_caidel_export_knowledge', array( $this, 'ajax_export_knowledge' ) );

		$this->init_search();
		$this->init_blocks();

		Caidel_Analytics_Commerce::register();
		Caidel_Analytics_Rollup::register();
		Caidel_Sync_Outbox::register();
		Caidel_Sync_Signup::register();
		Caidel_Agent_Rules::register();
		Caidel_Suggestions::register();
		Caidel_Vocabulary::register();
		Caidel_Operator::register();
		Caidel_Admin_Rest::register();
		Caidel_Support::register();

		add_filter( 'woocommerce_product_export_column_names', array( $this, 'register_permalink_export_column' ) );
		add_filter( 'woocommerce_product_export_product_default_columns', array( $this, 'register_permalink_export_column' ) );
		add_filter( 'woocommerce_product_export_product_column_permalink', array( $this, 'add_permalink_export_value' ), 10, 2 );
	}

	/**
	 * Activation callback for install notice visibility.
	 */
	public static function activate() {
		update_option( self::INSTALL_NOTICE_OPTION, (string) time(), false );

		// maybe_install() rather than install(): it is the one path that also
		// records the schema version, and on a reactivation it correctly does
		// nothing rather than rebuilding tables that are already current.
		Caidel_Analytics_Store::maybe_install();
	}

	/**
	 * Deactivation callback.
	 */
	public static function deactivate() {
		// The data stays; only the schedule goes. A merchant who deactivates to
		// debug a theme and reactivates an hour later should not come back to an
		// empty dashboard.
		Caidel_Analytics_Rollup::unschedule();
		Caidel_Sync_Outbox::unschedule();
	}

	/**
	 * Customize plugin action links on the Plugins screen.
	 *
	 * @param array $actions Existing action links.
	 * @return array
	 */
	public function filter_plugin_action_links( $actions ) {
		$dashboard_url = admin_url( 'admin.php?page=caidel' );
		$settings_url  = admin_url( 'admin.php?page=caidel-settings' );

		$custom_actions = array(
			'caidel_dashboard' => sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $dashboard_url ),
				esc_html__( 'Dashboard', 'caidel' )
			),
			'settings'         => sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $settings_url ),
				esc_html__( 'Settings', 'caidel' )
			),
		);

		if ( isset( $actions['deactivate'] ) ) {
			$custom_actions['deactivate'] = $actions['deactivate'];

			return $custom_actions;
		}

		if ( isset( $actions['activate'] ) ) {
			$custom_actions['activate'] = $actions['activate'];
		}

		if ( isset( $actions['delete'] ) ) {
			$custom_actions['delete'] = $actions['delete'];
		}

		return $custom_actions;
	}
}

register_activation_hook( __FILE__, array( 'Caidel_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Caidel_Plugin', 'deactivate' ) );

Caidel_Plugin::instance();
