<?php
/**
 * Admin functionality for CAIDEL plugin.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Caidel_Admin_Trait {

	/**
	 * Render install notice on CAIDEL-related admin screens.
	 */
	public function render_install_notice() {
		$notice_token = (string) get_option( self::INSTALL_NOTICE_OPTION, '' );

		if ( '' === $notice_token || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$user_id         = get_current_user_id();
		$dismissed_token = (string) get_user_meta( $user_id, 'caidel_install_notice_dismissed_token', true );

		if ( hash_equals( $notice_token, $dismissed_token ) ) {
			return;
		}

		$screen = get_current_screen();

		if ( ! $screen ) {
			return;
		}

		$is_allowed_screen = in_array( $screen->id, array( 'plugins', 'settings_page_caidel' ), true );

		if ( ! $is_allowed_screen ) {
			return;
		}

		$app_url = 'https://app.caidel.com?utm_source=wordpress&utm_medium=plugin';
		$nonce   = wp_create_nonce( 'caidel_dismiss_install_notice' );
		?>
		<div class="notice notice-info is-dismissible caidel-install-notice" data-caidel-dismiss-nonce="<?php echo esc_attr( $nonce ); ?>">
			<p>
				<strong><?php esc_html_e( 'CAIDEL:', 'caidel' ); ?></strong>
				<?php esc_html_e( 'Start your 30-days free trial by submitting your request at', 'caidel' ); ?>
				<a href="<?php echo esc_url( $app_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'CAIDEL App', 'caidel' ); ?></a>.
			</p>
		</div>
		<script>
			jQuery( document ).on( 'click', '.caidel-install-notice .notice-dismiss', function () {
				var $notice = jQuery( this ).closest( '.caidel-install-notice' );
				jQuery.post(
					ajaxurl,
					{
						action: 'caidel_dismiss_install_notice',
						nonce: $notice.data( 'caidel-dismiss-nonce' )
					}
				);
			} );
		</script>
		<?php
	}

	/**
	 * Persist install notice dismissal for the current user.
	 */
	public function ajax_dismiss_install_notice() {
		check_ajax_referer( 'caidel_dismiss_install_notice', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'caidel' ) ), 403 );
		}

		$notice_token = (string) get_option( self::INSTALL_NOTICE_OPTION, '' );

		if ( '' !== $notice_token ) {
			update_user_meta( get_current_user_id(), 'caidel_install_notice_dismissed_token', $notice_token );
		}

		wp_send_json_success();
	}

	/**
	 * Add top-level menu entry.
	 */
	public function register_admin_menu() {
		add_options_page(
			__( 'CAIDEL', 'caidel' ),
			__( 'CAIDEL', 'caidel' ),
			'manage_options',
			'caidel',
			array( $this, 'render_admin_page' )
		);
	}

	/**
	 * Enqueue admin assets.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_admin_assets( $hook ) {
		if ( 'settings_page_caidel' !== $hook ) {
			return;
		}

		$plugin_base_url  = trailingslashit( dirname( plugin_dir_url( __FILE__ ) ) );
		$plugin_base_path = trailingslashit( dirname( plugin_dir_path( __FILE__ ) ) );

		wp_enqueue_script(
			'caidel-admin',
			$plugin_base_url . 'js/admin.js',
			array( 'jquery' ),
			'0.1.0',
			true
		);

		wp_set_script_translations( 'caidel-admin', 'caidel' );

		wp_enqueue_style(
			'caidel-admin',
			$plugin_base_url . 'css/admin.css',
			array(),
			filemtime( $plugin_base_path . 'css/admin.css' )
		);

		wp_localize_script(
			'caidel-admin',
			'caidelAdmin',
			array(
				'nonce'   => wp_create_nonce( 'caidel_export_csv' ),
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			)
		);
	}

	/**
	 * Render the settings page.
	 */
	public function render_admin_page() {
		$settings         = $this->get_settings();
		$is_custom_origin = self::DEFAULT_REMOTE_ORIGIN !== $settings['remote_origin'];
		$custom_origin    = $is_custom_origin ? $settings['remote_origin'] : '';
		$panel_url        = $settings['remote_origin'];
		?>
		<div class="wrap caidel-wrap">
			<div class="caidel-header">
				<h1><?php esc_html_e( 'CAIDEL', 'caidel' ); ?></h1>
			</div>

			<?php settings_errors( self::OPTION_NAME ); ?>

			<form action="options.php" method="post">
				<?php settings_fields( 'caidel' ); ?>

				<div class="caidel-card caidel-editable-card" data-card-key="settings">
					<h2><?php esc_html_e( 'Settings', 'caidel' ); ?></h2>
					<div class="caidel-card-body">
						<div class="caidel-row">
							<label class="caidel-row-label"><?php esc_html_e( 'CAIDEL Server', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<div class="caidel-input-group">
									<label>
										<input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[remote_origin]" value="<?php echo esc_attr( self::DEFAULT_REMOTE_ORIGIN ); ?>" <?php checked( ! $is_custom_origin ); ?>>
										<?php esc_html_e( 'Auto (app.caidel.com)', 'caidel' ); ?>
									</label>
								</div>
								<div class="caidel-input-group">
									<label>
										<input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[remote_origin]" value="custom" <?php checked( $is_custom_origin ); ?>>
										<?php esc_html_e( 'Custom:', 'caidel' ); ?>
										<input type="url" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[remote_origin_custom]" value="<?php echo esc_attr( $custom_origin ); ?>" class="regular-text caidel-text-input" placeholder="https://">
									</label>
								</div>
								<a href="<?php echo esc_url( $panel_url ); ?>" target="_blank" rel="noopener noreferrer" class="caidel-helper-link"><?php esc_html_e( 'Open CAIDEL Admin Panel', 'caidel' ); ?></a>
								<div class="caidel-helper-text"><?php esc_html_e( 'Edit your AI assistant, review submissions, and evaluate response quality.', 'caidel' ); ?></div>
							</div>
						</div>

						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-enable-search"><?php esc_html_e( 'Enable Search Integration', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<label class="caidel-toggle" title="<?php esc_attr_e( 'Show the CAIDEL form on search pages.', 'caidel' ); ?>">
									<input type="checkbox" id="caidel-enable-search" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[enable_search]" value="1" <?php checked( $settings['enable_search'] ); ?>>
									<span class="caidel-toggle-slider"></span>
									<span class="screen-reader-text"><?php esc_html_e( 'Enable Search Integration', 'caidel' ); ?></span>
								</label>
							</div>
						</div>

						<div class="caidel-row caidel-search-dependent-row">
							<label class="caidel-row-label" for="caidel-provider-id"><?php esc_html_e( 'Provider ID', 'caidel' ); ?></label>
							<div class="caidel-row-content caidel-search-dependent">
								<input type="text" id="caidel-provider-id" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[provider_id]" value="<?php echo esc_attr( $settings['provider_id'] ); ?>" class="regular-text caidel-text-input">
							</div>
						</div>

						<div class="caidel-row caidel-search-dependent-row">
							<label class="caidel-row-label" for="caidel-project-id"><?php esc_html_e( 'Project ID', 'caidel' ); ?></label>
							<div class="caidel-row-content caidel-search-dependent">
								<input type="text" id="caidel-project-id" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[project_id]" value="<?php echo esc_attr( $settings['project_id'] ); ?>" class="regular-text caidel-text-input">
							</div>
						</div>

						<div class="caidel-row caidel-search-dependent-row">
							<label class="caidel-row-label">
								<?php esc_html_e( 'Operating Mode', 'caidel' ); ?>
								<span class="dashicons dashicons-editor-help caidel-help-tooltip" title="<?php echo esc_attr( "AI Only: shows only CAIDEL results.\n\nHybrid: shows WooCommerce + CAIDEL.\n\nRescue: shows WooCommerce first and CAIDEL only when no products are found." ); ?>" aria-label="<?php esc_attr_e( 'Operating mode help', 'caidel' ); ?>"></span>
							</label>
							<div class="caidel-row-content caidel-search-dependent">
								<div class="caidel-input-group">
									<label><input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[operating_mode]" value="ai_only" <?php checked( $settings['operating_mode'], 'ai_only' ); ?>> <?php esc_html_e( 'AI Only', 'caidel' ); ?></label>
								</div>
								<div class="caidel-input-group">
									<label><input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[operating_mode]" value="hybrid" <?php checked( $settings['operating_mode'], 'hybrid' ); ?>> <?php esc_html_e( 'Hybrid', 'caidel' ); ?></label>
								</div>
								<div class="caidel-input-group">
									<label><input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[operating_mode]" value="rescue" <?php checked( $settings['operating_mode'], 'rescue' ); ?>> <?php esc_html_e( 'Rescue', 'caidel' ); ?></label>
								</div>
							</div>
						</div>

						<div class="caidel-row caidel-search-dependent-row">
							<label class="caidel-row-label" for="caidel-min-height"><?php esc_html_e( 'AI Panel Min Height (px)', 'caidel' ); ?></label>
							<div class="caidel-row-content caidel-search-dependent">
								<input type="text" id="caidel-min-height" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[search_min_height]" value="<?php echo esc_attr( $settings['search_min_height'] ); ?>" class="small-text caidel-text-input small" placeholder="320" inputmode="numeric" pattern="[0-9]*">
							</div>
						</div>

						<div class="caidel-row caidel-search-dependent-row">
							<label class="caidel-row-label" for="caidel-max-height"><?php esc_html_e( 'AI Panel Max Height (px)', 'caidel' ); ?></label>
							<div class="caidel-row-content caidel-search-dependent">
								<input type="text" id="caidel-max-height" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[search_max_height]" value="<?php echo esc_attr( $settings['search_max_height'] ); ?>" class="small-text caidel-text-input small" placeholder="600" inputmode="numeric" pattern="[0-9]*">
							</div>
						</div>

						<div class="caidel-card-actions">
							<button type="button" class="button button-secondary caidel-discard-changes" disabled><?php esc_html_e( 'Discard Changes', 'caidel' ); ?></button>
							<button type="button" class="button button-primary caidel-save-changes" disabled><?php esc_html_e( 'Save Changes', 'caidel' ); ?></button>
						</div>

					</div>
				</div>

				<?php if ( $this->is_woocommerce_available() ) : ?>
				<div class="caidel-card caidel-editable-card" data-card-key="woocommerce-tools">
					<h2><?php esc_html_e( 'WooCommerce Tools', 'caidel' ); ?></h2>
					<div class="caidel-card-body">
						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-redirect-search"><?php esc_html_e( 'Redirect Search to Products', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<label class="caidel-toggle" title="<?php esc_attr_e( 'Redirect general WordPress search to WooCommerce product search.', 'caidel' ); ?>">
									<input type="checkbox" id="caidel-redirect-search" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[redirect_search_to_products]" value="1" <?php checked( $settings['redirect_search_to_products'] ); ?>>
									<span class="caidel-toggle-slider"></span>
									<span class="screen-reader-text"><?php esc_html_e( 'Redirect Search to Products', 'caidel' ); ?></span>
								</label>
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'Some themes send search queries to the generic WordPress search instead of WooCommerce product search. Enable this to automatically redirect those searches to WooCommerce.', 'caidel' ); ?></p>
							</div>
						</div>

						<div class="caidel-row caidel-mt-16">
							<label class="caidel-row-label"><?php esc_html_e( 'Product Export', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Download a CSV file with all product data including permalinks.', 'caidel' ); ?></p>
								<button type="button" class="button button-primary" id="caidel-export-button"><?php esc_html_e( 'Export Products', 'caidel' ); ?></button>
								<p id="caidel-export-status" aria-live="polite"></p>
							</div>
						</div>

						<div class="caidel-card-actions">
							<button type="button" class="button button-secondary caidel-discard-changes" disabled><?php esc_html_e( 'Discard Changes', 'caidel' ); ?></button>
							<button type="button" class="button button-primary caidel-save-changes" disabled><?php esc_html_e( 'Save Changes', 'caidel' ); ?></button>
						</div>
					</div>
				</div>
				<?php endif; ?>
			</form>

			<div class="caidel-card">
				<h2><?php esc_html_e( 'Setup Tutorial', 'caidel' ); ?></h2>
				<div class="caidel-card-body">
					<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Learn how to set up CAIDEL:', 'caidel' ); ?> <a href="https://www.caidel.com/kb/wordpress" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Tutorial Link', 'caidel' ); ?></a></p>
				</div>
			</div>
		</div>
		<?php
	}
}
