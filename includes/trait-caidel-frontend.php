<?php
/**
 * Frontend functionality for CAIDEL plugin.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Caidel_Frontend_Trait {

	/**
	 * Whether the search frame has already been rendered.
	 *
	 * @var bool
	 */
	private $search_frame_rendered = false;

	/**
	 * Register the CAIDEL block.
	 */
	public function register_block() {
		$settings         = $this->get_settings();
		$plugin_base_url  = trailingslashit( dirname( plugin_dir_url( __FILE__ ) ) );
		$plugin_base_path = trailingslashit( dirname( plugin_dir_path( __FILE__ ) ) );

		wp_register_script(
			'caidel-block',
			$plugin_base_url . 'js/block.js',
			array( 'wp-blocks', 'wp-element', 'wp-editor', 'wp-components', 'wp-block-editor' ),
			filemtime( $plugin_base_path . 'js/block.js' ),
			true
		);

		wp_set_script_translations( 'caidel-block', 'caidel' );

		wp_localize_script(
			'caidel-block',
			'caidelBlockDefaults',
			array(
				'projectId'  => $settings['project_id'],
				'providerId' => $settings['provider_id'],
				'minHeight'  => '',
				'maxHeight'  => '',
			)
		);

		register_block_type(
			'caidel/caidel-block',
			array(
				'editor_script' => 'caidel-block',
			)
		);
	}

	/**
	 * Enqueue frontend assets.
	 */
	public function enqueue_frontend_assets() {
		$settings = $this->get_settings();

		wp_enqueue_script(
			'caidel-embed',
			$settings['remote_origin'] . '/embed.js',
			array(),
			Caidel_Plugin::VERSION,
			false
		);

		if ( ! is_search() ) {
			return;
		}

		if ( empty( $settings['enable_search'] ) || empty( $settings['project_id'] ) || empty( $settings['provider_id'] ) ) {
			return;
		}

		$mode = $settings['operating_mode'];

		if ( 'rescue' === $mode ) {
			global $wp_query;
			$has_products = ( $wp_query instanceof WP_Query ) && (int) $wp_query->found_posts > 0;
			if ( $has_products ) {
				return;
			}
		}

		$plugin_base_url  = trailingslashit( dirname( plugin_dir_url( __FILE__ ) ) );
		$plugin_base_path = trailingslashit( dirname( plugin_dir_path( __FILE__ ) ) );

		wp_enqueue_style(
			'caidel-search-common',
			$plugin_base_url . 'css/search-common.css',
			array(),
			filemtime( $plugin_base_path . 'css/search-common.css' )
		);

		if ( 'ai_only' === $mode ) {
			wp_enqueue_style(
				'caidel-search-ai-only',
				$plugin_base_url . 'css/search-ai-only.css',
				array( 'caidel-search-common' ),
				filemtime( $plugin_base_path . 'css/search-ai-only.css' )
			);
		}
	}

	/**
	 * Add custom attributes to the CAIDEL embed script tag.
	 *
	 * @param string $tag    Script tag HTML.
	 * @param string $handle Script handle.
	 * @param string $src    Script source URL.
	 * @return string
	 */
	public function filter_embed_script_tag( $tag, $handle, $src ) {
		if ( 'caidel-embed' !== $handle ) {
			return $tag;
		}

		if ( '' === $src ) {
			return $tag;
		}

		$settings               = $this->get_settings();
		$search_data_attributes = '';

		if ( ! empty( $settings['enable_search'] ) && $settings['project_id'] && $settings['provider_id'] ) {
			$search_data_attributes = sprintf(
				' data-search-project-id="%s" data-search-provider-id="%s"',
				esc_attr( $settings['project_id'] ),
				esc_attr( $settings['provider_id'] )
			);
		}

		$updated_tag = $tag;

		if ( false === strpos( $updated_tag, ' defer' ) ) {
			$updated_tag = str_replace( ' src=', ' defer src=', $updated_tag );
		}

		if ( false === strpos( $updated_tag, ' async' ) ) {
			$updated_tag = str_replace( ' src=', ' async src=', $updated_tag );
		}

		if ( '' !== $search_data_attributes ) {
			$updated_tag = str_replace( ' src=', $search_data_attributes . ' src=', $updated_tag );
		}

		return $updated_tag;
	}

	/**
	 * Render search frame on product search archive.
	 */
	public function render_search_form_div() {
		if ( $this->search_frame_rendered ) {
			return;
		}

		if ( ! is_search() ) {
			return;
		}

		$settings = $this->get_settings();

		if ( empty( $settings['enable_search'] ) || empty( $settings['project_id'] ) || empty( $settings['provider_id'] ) ) {
			return;
		}

		$mode = $settings['operating_mode'];

		if ( 'rescue' === $mode ) {
			global $wp_query;
			$has_products = ( $wp_query instanceof WP_Query ) && (int) $wp_query->found_posts > 0;
			if ( $has_products ) {
				return;
			}
		}

		$this->search_frame_rendered = true;

		$is_footer = ( 'wp_footer' === current_action() );

		if ( $is_footer ) {
			$this->enqueue_footer_search_relocator_script();
		}
		?>
<div class="caidel-form-frame"
data-project-id="<?php echo esc_attr( $settings['project_id'] ); ?>"
data-provider-id="<?php echo esc_attr( $settings['provider_id'] ); ?>"
data-use-external="true"
		<?php if ( ! empty( $settings['search_min_height'] ) ) : ?>
data-min-height="<?php echo esc_attr( $settings['search_min_height'] ); ?>"
<?php endif; ?>
		<?php if ( ! empty( $settings['search_max_height'] ) ) : ?>
data-height="<?php echo esc_attr( $settings['search_max_height'] ); ?>"
<?php endif; ?>
></div>
		<?php
	}

	/**
	 * Enqueue relocation script for search frame rendered from wp_footer.
	 */
	private function enqueue_footer_search_relocator_script() {
		$handle           = 'caidel-search-relocator';
		$plugin_base_url  = trailingslashit( dirname( plugin_dir_url( __FILE__ ) ) );
		$plugin_base_path = trailingslashit( dirname( plugin_dir_path( __FILE__ ) ) );

		if ( wp_script_is( $handle, 'enqueued' ) ) {
			return;
		}

		wp_register_script(
			$handle,
			$plugin_base_url . 'js/search-relocator.js',
			array(),
			filemtime( $plugin_base_path . 'js/search-relocator.js' ),
			true
		);
		wp_enqueue_script( $handle );
	}

	/**
	 * Remove WooCommerce no-products notice when configured.
	 */
	public function maybe_remove_no_products_found() {
		$settings = $this->get_settings();

		if ( empty( $settings['enable_search'] ) ) {
			return;
		}

		remove_action( 'woocommerce_no_products_found', 'wc_no_products_found' );
	}

	/**
	 * Redirect generic WordPress search to WooCommerce product search.
	 */
	public function maybe_redirect_search_to_products() {
		if ( is_admin() || ! is_search() ) {
			return;
		}

		$settings = $this->get_settings();

		if ( empty( $settings['redirect_search_to_products'] ) ) {
			return;
		}

		if ( ! $this->is_woocommerce_available() ) {
			return;
		}

		// Already a product search - nothing to redirect.
		if ( isset( $_GET['post_type'] ) && 'product' === sanitize_text_field( wp_unslash( $_GET['post_type'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$search_query = get_search_query( false );
		if ( '' === $search_query ) {
			return;
		}

		$redirect_url = add_query_arg(
			array(
				's'         => rawurlencode( $search_query ),
				'post_type' => 'product',
			),
			home_url( '/' )
		);

		wp_safe_redirect( $redirect_url, 302 );
		exit;
	}
}
