<?php
/**
 * Plugin Name: CAIDEL: Agentic Commerce Platform - AI Shopping Assistant & AI Search
 * Description: Agentic commerce platform - AI shopping assistant and AI product search plugin for WordPress and WooCommerce that helps customers discover products faster and improves ecommerce conversions.
 * Version: 1.0.0
 * Author: CAIDEL
 * Author URI: https://www.caidel.com
 * Text Domain: caidel
 * Domain Path: /languages
 * Requires at least: 6.0
 * Tested up to: 6.9
 * Requires PHP: 7.4
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/trait-caidel-admin.php';
require_once __DIR__ . '/includes/trait-caidel-settings.php';
require_once __DIR__ . '/includes/trait-caidel-frontend.php';
require_once __DIR__ . '/includes/trait-caidel-export.php';

/**
 * Main plugin bootstrap class.
 */
final class Caidel_Plugin {

	use Caidel_Admin_Trait;
	use Caidel_Settings_Trait;
	use Caidel_Frontend_Trait;
	use Caidel_Export_Trait;

	/**
	 * Option name used to store plugin settings.
	 */
	const OPTION_NAME = 'caidel_settings';

	/**
	 * Default remote CAIDEL origin.
	 */
	const DEFAULT_REMOTE_ORIGIN = 'https://app.caidel.com';

	/**
	 * Plugin version.
	 */
	const VERSION = '1.0.0';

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
	 * Register plugin hooks.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'filter_plugin_action_links' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
		add_filter( 'script_loader_tag', array( $this, 'filter_embed_script_tag' ), 10, 3 );
		add_action( 'woocommerce_archive_description', array( $this, 'render_search_form_div' ), 20 );
		add_action( 'wp_footer', array( $this, 'render_search_form_div' ), 5 );
		add_action( 'init', array( $this, 'maybe_remove_no_products_found' ) );
		add_action( 'template_redirect', array( $this, 'maybe_redirect_search_to_products' ) );
		add_action( 'wp_ajax_caidel_export_csv', array( $this, 'ajax_export_csv' ) );
		add_action( 'init', array( $this, 'register_block' ) );

		add_filter( 'woocommerce_product_export_column_names', array( $this, 'register_permalink_export_column' ) );
		add_filter( 'woocommerce_product_export_product_default_columns', array( $this, 'register_permalink_export_column' ) );
		add_filter( 'woocommerce_product_export_product_column_permalink', array( $this, 'add_permalink_export_value' ), 10, 2 );
	}

	/**
	 * Customize plugin action links on the Plugins screen.
	 *
	 * @param array $actions Existing action links.
	 * @return array
	 */
	public function filter_plugin_action_links( $actions ) {
		$settings      = $this->get_settings();
		$dashboard_url = ! empty( $settings['remote_origin'] ) ? $settings['remote_origin'] : self::DEFAULT_REMOTE_ORIGIN;
		$settings_url  = admin_url( 'options-general.php?page=caidel' );

		$custom_actions = array(
			'caidel_dashboard' => sprintf(
				'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
				esc_url( $dashboard_url ),
				esc_html__( 'Admin Dashboard', 'caidel' )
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

Caidel_Plugin::instance();
