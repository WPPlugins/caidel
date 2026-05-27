<?php
/**
 * Settings functionality for CAIDEL plugin.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Caidel_Settings_Trait {

	/**
	 * Register settings fields.
	 */
	public function register_settings() {
		register_setting( 'caidel', self::OPTION_NAME, array( $this, 'sanitize_settings' ) );

		add_settings_section(
			'caidel_general',
			__( 'CAIDEL Settings', 'caidel' ),
			'__return_false',
			'caidel'
		);

		add_settings_field(
			'remote_origin',
			__( 'CAIDEL Server', 'caidel' ),
			array( $this, 'render_remote_origin_field' ),
			'caidel',
			'caidel_general'
		);

		add_settings_field(
			'enable_search',
			__( 'Enable Search Integration', 'caidel' ),
			array( $this, 'render_enable_search_field' ),
			'caidel',
			'caidel_general'
		);

		add_settings_field(
			'provider_id',
			__( 'Provider ID', 'caidel' ),
			array( $this, 'render_provider_field' ),
			'caidel',
			'caidel_general'
		);

		add_settings_field(
			'project_id',
			__( 'Project ID', 'caidel' ),
			array( $this, 'render_project_field' ),
			'caidel',
			'caidel_general'
		);

		add_settings_field(
			'operating_mode',
			sprintf(
				'%s <span class="dashicons dashicons-editor-help caidel-help-tooltip" title="%s" aria-label="%s"></span>',
				esc_html__( 'Operating Mode', 'caidel' ),
				esc_attr( "AI Only: shows only CAIDEL results.\n\nHybrid: shows WooCommerce + CAIDEL.\n\nRescue: shows WooCommerce first and CAIDEL only when no products are found." ),
				esc_attr__( 'Operating mode help', 'caidel' )
			),
			array( $this, 'render_operating_mode_field' ),
			'caidel',
			'caidel_general'
		);

		add_settings_field(
			'search_min_height',
			__( 'AI Panel Min Height (px)', 'caidel' ),
			array( $this, 'render_search_min_height_field' ),
			'caidel',
			'caidel_general'
		);

		add_settings_field(
			'search_max_height',
			__( 'AI Panel Max Height (px)', 'caidel' ),
			array( $this, 'render_search_max_height_field' ),
			'caidel',
			'caidel_general'
		);
	}

	/**
	 * Sanitize submitted settings.
	 *
	 * @param array $input Raw settings payload.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$output = $this->get_settings();

		if ( isset( $input['remote_origin'] ) && self::DEFAULT_REMOTE_ORIGIN === $input['remote_origin'] ) {
			$output['remote_origin'] = self::DEFAULT_REMOTE_ORIGIN;
		} elseif ( isset( $input['remote_origin_custom'] ) && ! empty( $input['remote_origin_custom'] ) ) {
			$custom_origin = esc_url_raw( $input['remote_origin_custom'] );
			if ( $this->is_allowed_remote_origin( $custom_origin ) ) {
				$output['remote_origin'] = $custom_origin;
			} else {
				$output['remote_origin'] = self::DEFAULT_REMOTE_ORIGIN;
				add_settings_error(
					self::OPTION_NAME,
					'caidel_invalid_remote_origin',
					__( 'Custom CAIDEL Server must use a caidel.com domain over HTTPS.', 'caidel' ),
					'error'
				);
			}
		} else {
			$output['remote_origin'] = self::DEFAULT_REMOTE_ORIGIN;
		}

		$output['project_id']  = isset( $input['project_id'] ) ? sanitize_text_field( $input['project_id'] ) : '';
		$output['provider_id'] = isset( $input['provider_id'] ) ? sanitize_text_field( $input['provider_id'] ) : '';

		$requested_enable_search = isset( $input['enable_search'] ) ? (bool) $input['enable_search'] : false;
		$output['enable_search'] = $requested_enable_search;

		$allowed_modes            = array( 'ai_only', 'hybrid', 'rescue' );
		$submitted_mode           = isset( $input['operating_mode'] ) ? sanitize_text_field( $input['operating_mode'] ) : '';
		$output['operating_mode'] = in_array( $submitted_mode, $allowed_modes, true ) ? $submitted_mode : 'hybrid';

		$min_height_raw = isset( $input['search_min_height'] ) ? preg_replace( '/[^0-9]/', '', (string) $input['search_min_height'] ) : '';
		$max_height_raw = isset( $input['search_max_height'] ) ? preg_replace( '/[^0-9]/', '', (string) $input['search_max_height'] ) : '';

		$min_height = '';
		$max_height = '';

		if ( '' !== $min_height_raw ) {
			$min_height = (int) $min_height_raw;
			$min_height = max( 120, min( 2000, $min_height ) );
		}

		if ( '' !== $max_height_raw ) {
			$max_height = (int) $max_height_raw;
			$max_height = max( 120, min( 2000, $max_height ) );
		}

		if ( '' !== $min_height && '' !== $max_height && $max_height < $min_height ) {
			$max_height = $min_height;
			add_settings_error(
				self::OPTION_NAME,
				'caidel_search_height_order',
				__( 'AI Panel Max Height was adjusted to match Min Height.', 'caidel' ),
				'warning'
			);
		}

		$output['search_min_height'] = ( '' === $min_height ) ? '' : (string) $min_height;
		$output['search_max_height'] = ( '' === $max_height ) ? '' : (string) $max_height;

		$output['redirect_search_to_products'] = isset( $input['redirect_search_to_products'] ) ? (bool) $input['redirect_search_to_products'] : false;

		return $output;
	}

	/**
	 * Remote origin field callback.
	 */
	public function render_remote_origin_field() {
		$settings  = $this->get_settings();
		$value     = self::DEFAULT_REMOTE_ORIGIN === $settings['remote_origin'] ? '' : $settings['remote_origin'];
		$panel_url = $settings['remote_origin'];
		?>
		<label>
			<input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[remote_origin]" value="<?php echo esc_attr( self::DEFAULT_REMOTE_ORIGIN ); ?>" <?php checked( $settings['remote_origin'], self::DEFAULT_REMOTE_ORIGIN ); ?>>
			<?php esc_html_e( 'Auto', 'caidel' ); ?>
		</label>
		<br>
		<label>
			<input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[remote_origin]" value="custom" <?php checked( self::DEFAULT_REMOTE_ORIGIN !== $settings['remote_origin'] ); ?>>
			<?php esc_html_e( 'Custom:', 'caidel' ); ?>
			<input type="url" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[remote_origin_custom]" value="<?php echo esc_attr( $value ); ?>" class="regular-text">
		</label>
		<p class="description caidel-mt-8">
			<a href="<?php echo esc_url( $panel_url ); ?>" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'Open CAIDEL Admin Panel', 'caidel' ); ?>
			</a>
			— <?php esc_html_e( 'Edit your AI assistant, review submissions, and evaluate response quality.', 'caidel' ); ?>
		</p>
		<?php
	}

	/**
	 * Render project ID field.
	 */
	public function render_project_field() {
		$settings = $this->get_settings();
		?>
		<span class="caidel-search-dependent caidel-compact-row-id">
			<input type="text" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[project_id]" value="<?php echo esc_attr( $settings['project_id'] ); ?>" class="regular-text" placeholder="Enter your Project ID">
		</span>
		<?php
	}

	/**
	 * Render provider ID field.
	 */
	public function render_provider_field() {
		$settings = $this->get_settings();
		?>
		<span class="caidel-search-dependent caidel-compact-row-id">
			<input type="text" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[provider_id]" value="<?php echo esc_attr( $settings['provider_id'] ); ?>" class="regular-text" placeholder="Enter your Provider ID">
		</span>
		<?php
	}

	/**
	 * Render enable search field.
	 */
	public function render_enable_search_field() {
		$settings = $this->get_settings();
		?>
		<label class="caidel-toggle" title="<?php esc_attr_e( 'Show the CAIDEL form on search pages.', 'caidel' ); ?>">
			<input type="checkbox" id="caidel-enable-search" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[enable_search]" value="1" <?php checked( $settings['enable_search'] ); ?>>
			<span class="caidel-toggle-slider"></span>
			<span class="screen-reader-text"><?php esc_html_e( 'Enable Search Integration', 'caidel' ); ?></span>
		</label>
		<?php
	}

	/**
	 * Render operating mode field.
	 */
	public function render_operating_mode_field() {
		$settings = $this->get_settings();
		?>
		<span class="caidel-search-dependent">
			<label>
				<input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[operating_mode]" value="ai_only" <?php checked( $settings['operating_mode'], 'ai_only' ); ?>>
				<?php esc_html_e( 'AI Only', 'caidel' ); ?>
			</label>
			<br>
			<label>
				<input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[operating_mode]" value="hybrid" <?php checked( $settings['operating_mode'], 'hybrid' ); ?>>
				<?php esc_html_e( 'Hybrid', 'caidel' ); ?>
			</label>
			<br>
			<label>
				<input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[operating_mode]" value="rescue" <?php checked( $settings['operating_mode'], 'rescue' ); ?>>
				<?php esc_html_e( 'Rescue', 'caidel' ); ?>
			</label>
		</span>
		<?php
	}

	/**
	 * Render search minimum height field.
	 */
	public function render_search_min_height_field() {
		$settings = $this->get_settings();
		?>
		<span class="caidel-search-dependent caidel-compact-row-height">
			<input type="text" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[search_min_height]" value="<?php echo esc_attr( $settings['search_min_height'] ); ?>" class="small-text" placeholder="320" inputmode="numeric" pattern="[0-9]*">
		</span>
		<?php
	}

	/**
	 * Render search maximum height field.
	 */
	public function render_search_max_height_field() {
		$settings = $this->get_settings();
		?>
		<span class="caidel-search-dependent caidel-compact-row-height">
			<input type="text" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[search_max_height]" value="<?php echo esc_attr( $settings['search_max_height'] ); ?>" class="small-text" placeholder="600" inputmode="numeric" pattern="[0-9]*">
		</span>
		<?php
	}

	/**
	 * Convenience helper to access saved settings.
	 */
	private function get_settings() {
		$defaults = array(
			'remote_origin'               => self::DEFAULT_REMOTE_ORIGIN,
			'project_id'                  => '',
			'provider_id'                 => '',
			'enable_search'               => true,
			'operating_mode'              => 'hybrid',
			'search_min_height'           => '',
			'search_max_height'           => '',
			'redirect_search_to_products' => false,
		);

		$options  = get_option( self::OPTION_NAME, array() );
		$settings = wp_parse_args( $options, $defaults );

		return $settings;
	}

	/**
	 * Check if WooCommerce is active.
	 */
	private function is_woocommerce_available() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Render redirect search to products field.
	 */
	public function render_redirect_search_field() {
		$settings = $this->get_settings();
		?>
		<label class="caidel-toggle" title="<?php esc_attr_e( 'Redirect general WordPress search to WooCommerce product search.', 'caidel' ); ?>">
			<input type="checkbox" id="caidel-redirect-search" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[redirect_search_to_products]" value="1" <?php checked( $settings['redirect_search_to_products'] ); ?> <?php disabled( ! $this->is_woocommerce_available() ); ?>>
			<span class="caidel-toggle-slider"></span>
			<span class="screen-reader-text"><?php esc_html_e( 'Redirect Search to Products', 'caidel' ); ?></span>
		</label>
		<?php if ( ! $this->is_woocommerce_available() ) : ?>
			<p class="description caidel-mt-8-reset"><?php esc_html_e( 'Requires WooCommerce to be installed and active.', 'caidel' ); ?></p>
		<?php endif; ?>
		<p class="description caidel-mt-8-reset"><?php esc_html_e( 'Some themes send search queries to the generic WordPress search instead of WooCommerce product search. Enable this to automatically redirect those searches to WooCommerce.', 'caidel' ); ?></p>
		<?php
	}

	/**
	 * Validate allowed CAIDEL remote origin hostnames.
	 *
	 * @param string $origin Candidate origin URL.
	 * @return bool
	 */
	private function is_allowed_remote_origin( $origin ) {
		if ( empty( $origin ) || ! is_string( $origin ) ) {
			return false;
		}

		$parts = wp_parse_url( $origin );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		if ( 'https' !== strtolower( $parts['scheme'] ) ) {
			return false;
		}

		$host = strtolower( $parts['host'] );

		if ( 'caidel.com' === $host ) {
			return true;
		}

		return (bool) preg_match( '/\.caidel\.com$/', $host );
	}
}
