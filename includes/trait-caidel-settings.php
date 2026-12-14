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
	}

	/**
	 * Validate and normalise submitted settings.
	 *
	 * @param array $input Raw submitted values.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$output = $this->get_settings();

		/*
		 * Two shapes arrive here. The form sends a radio (`remote_origin` = the
		 * default, or "custom") plus the text box (`remote_origin_custom`). A
		 * programmatic update_option() — the connect flow, update_fields() —
		 * sends the stored array, where `remote_origin` already *is* the URL and
		 * there is no text box. WordPress runs this sanitiser on both, and the
		 * second shape used to fall through to the default: every connect and
		 * every operator enable silently pointed the shop back at the default server.
		 */
		$chosen = isset( $input['remote_origin'] ) ? (string) $input['remote_origin'] : '';
		$typed  = isset( $input['remote_origin_custom'] ) ? (string) $input['remote_origin_custom'] : '';

		if ( '' === $chosen && '' === $typed ) {
			$custom_origin = ''; // Neither field: leave the stored value alone.
		} elseif ( self::DEFAULT_REMOTE_ORIGIN === $chosen ) {
			$custom_origin           = '';
			$output['remote_origin'] = self::DEFAULT_REMOTE_ORIGIN;
		} elseif ( 'custom' === $chosen ) {
			$custom_origin = '' !== $typed ? esc_url_raw( $typed ) : '';

			if ( '' === $custom_origin ) {
				$output['remote_origin'] = self::DEFAULT_REMOTE_ORIGIN; // "Custom" with an empty box.
			}
		} else {
			$custom_origin = esc_url_raw( $chosen ); // The stored shape: the URL itself.
		}

		if ( '' !== $custom_origin ) {
			if ( $this->is_allowed_remote_origin( $custom_origin ) ) {
				$output['remote_origin'] = $custom_origin;
			} else {
				// Keep what was stored. Falling back to the default here used to
				// point the shop at a different server because one field was
				// refused — a save that silently changes where the data goes.
				add_settings_error(
					self::OPTION_NAME,
					'caidel_invalid_remote_origin',
					sprintf(
						/* translators: %s: the address that was refused. */
						__( '%s was not saved as the CAIDEL Server. It must be a caidel.com address, or a local or private-network one such as http://127.0.0.1:8000 or http://192.168.1.20:8000. The previous address is kept.', 'caidel' ),
						esc_html( $custom_origin )
					),
					'error'
				);
			}
		}

		$output['redirect_search_to_products'] = isset( $input['redirect_search_to_products'] ) ? (bool) $input['redirect_search_to_products'] : false;
		$output['enable_api_search']           = isset( $input['enable_api_search'] ) ? (bool) $input['enable_api_search'] : false;
		$output['agent_discovery']             = isset( $input['agent_discovery'] ) ? (bool) $input['agent_discovery'] : false;
		$output['agent_notice']                = isset( $input['agent_notice'] ) ? (bool) $input['agent_notice'] : false;
		$output['chat_enabled']                = isset( $input['chat_enabled'] ) ? (bool) $input['chat_enabled'] : false;
		$output['chat_mode']                   = isset( $input['chat_mode'] ) && 'popup' === $input['chat_mode'] ? 'popup' : 'sidebar';
		$output['chat_greeting']               = isset( $input['chat_greeting'] ) ? sanitize_text_field( $input['chat_greeting'] ) : '';
		$output['chat_side']                   = isset( $input['chat_side'] ) && 'left' === $input['chat_side'] ? 'left' : 'right';
		$output['chat_size']                   = isset( $input['chat_size'] ) && in_array( $input['chat_size'], array( 'small', 'large' ), true ) ? $input['chat_size'] : 'medium';
		$output['chat_placeholder']            = isset( $input['chat_placeholder'] ) ? sanitize_text_field( $input['chat_placeholder'] ) : '';
		$output['chat_title']                  = isset( $input['chat_title'] ) ? sanitize_text_field( $input['chat_title'] ) : '';
		$output['chat_launcher']               = isset( $input['chat_launcher'] ) ? sanitize_text_field( $input['chat_launcher'] ) : '';

		$limit                      = isset( $input['search_api_limit'] ) ? absint( $input['search_api_limit'] ) : 0;
		$output['search_api_limit'] = $limit ? max( 1, min( 200, $limit ) ) : 60;

		$output['analytics_enabled'] = isset( $input['analytics_enabled'] ) ? (bool) $input['analytics_enabled'] : false;
		$output['analytics_backend'] = isset( $input['analytics_backend'] ) ? (bool) $input['analytics_backend'] : false;

		// The secret and the host are written by the connect flow, never typed.
		// They are kept as stored whenever the form does not carry them — which
		// is always — rather than blanked, which is what treating them as ordinary
		// fields did the moment the text box came off the screen.
		if ( isset( $input['site_key'] ) ) {
			$output['site_key'] = trim( sanitize_text_field( $input['site_key'] ) );
		}
		if ( isset( $input['site_host'] ) ) {
			$output['site_host'] = trim( sanitize_text_field( $input['site_host'] ) );
		}

		/*
		 * The tiers are cumulative, and enforced here rather than in the interface
		 * alone. A checkbox left ticked while the tier beneath it is switched off
		 * would otherwise persist as consent nobody gave — and a stored `true` is
		 * what any later code will read, whether or not a screen ever showed it.
		 */
		if ( ! $output['analytics_enabled'] ) {
			$output['analytics_backend'] = false;
		}

		/*
		 * The two switches that exist are the two that do something. There were
		 * four: "cross-shop insights" and "help improve the models" (plus a chat
		 * sub-option) were stored, shown, and read by nothing — while the copy
		 * beside them told the merchant that query text and order values stayed
		 * in the shop unless they were switched on. They already left under the
		 * second switch. Rather than build gates to make the promise true, the
		 * promise is withdrawn and the second switch says what it sends.
		 */
		unset( $output['analytics_cross_shop'], $output['analytics_research'], $output['analytics_research_chat'], $output['agent_notice_style'] );

		/*
		 * The operator answers questions about shoppers from what CAIDEL holds,
		 * so while it is enabled both switches stay on. The Settings screen shows
		 * them locked and says why; revoking operator access unlocks them, and
		 * switching off is then the merchant's own click.
		 */
		if ( class_exists( 'Caidel_Operator' ) && Caidel_Operator::is_enabled() ) {
			$output['analytics_enabled'] = true;
			$output['analytics_backend'] = true;
		}

		if ( $output['analytics_backend'] && '' === $output['site_key'] ) {
			$output['analytics_backend'] = false;
			add_settings_error(
				self::OPTION_NAME,
				'caidel_missing_site_key',
				__( 'Sending to CAIDEL needs the shop to be connected first. Use "Connect this shop" below, then switch it on.', 'caidel' ),
				'error'
			);
		}

		return $output;
	}

	/**
	 * Render the CAIDEL Server field.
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
	 * Current settings, with defaults applied.
	 *
	 * @return array
	 */
	private function get_settings() {
		$defaults = array(
			'remote_origin'               => self::DEFAULT_REMOTE_ORIGIN,
			'redirect_search_to_products' => false,
			'enable_api_search'           => false,
			'agent_discovery'             => true,
			'agent_notice'                => true,
			// Off by default, and deliberately: the chat endpoint has no rate limit
			// and no abuse protection yet, so switching it on is a decision a merchant
			// should make knowingly rather than inherit from an update.
			'chat_enabled'                => false,
			'chat_mode'                   => 'sidebar',
			'chat_greeting'               => '',
			'chat_side'                   => 'right',
			'chat_size'                   => 'medium',
			'chat_placeholder'            => '',
			'chat_title'                  => '',
			'chat_launcher'               => '',
			'search_api_limit'            => 60,
			// Both measurement switches are off until a merchant turns them on,
			// and they are two separate acts: recording at all, and sending a copy
			// to CAIDEL. See docs/analytics/privacy-and-consent.md.
			'analytics_enabled'           => false,
			'analytics_backend'           => false,
			// Written by the connect flow, never by the form: the secret the
			// backend issued, and the canonical host it issued it for.
			'site_key'                    => '',
			'site_host'                   => '',
		);

		$options  = get_option( self::OPTION_NAME, array() );
		$settings = wp_parse_args( $options, $defaults );

		// The old default was written into the option by every save and every
		// connect, so it stands for "Auto" and follows the default when it moves.
		if ( self::LEGACY_REMOTE_ORIGIN === untrailingslashit( trim( (string) $settings['remote_origin'] ) ) ) {
			$settings['remote_origin'] = self::DEFAULT_REMOTE_ORIGIN;
		}

		$settings['remote_origin'] = self::fold_legacy_port( $settings );
		unset( $settings['search_api_port'] );

		return $settings;
	}

	/**
	 * The server address with a port stored by an older version folded in.
	 *
	 * Older versions kept the port in its own setting and applied it to every
	 * request. CAIDEL's own server has no port of its own, so a port next to the
	 * default address is dropped; a custom address gets it written in, unless
	 * it already names one. The next save stores the result.
	 *
	 * @param array $settings Settings as stored.
	 * @return string
	 */
	private static function fold_legacy_port( array $settings ) {
		$origin = trim( (string) $settings['remote_origin'] );
		$port   = isset( $settings['search_api_port'] ) ? (int) $settings['search_api_port'] : 0;

		if ( $port < 1 || $port > 65535 || self::DEFAULT_REMOTE_ORIGIN === $origin ) {
			return $origin;
		}

		$parts = wp_parse_url( $origin );

		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) || ! empty( $parts['port'] ) ) {
			return $origin;
		}

		$path = empty( $parts['path'] ) ? '' : untrailingslashit( $parts['path'] );

		return $parts['scheme'] . '://' . $parts['host'] . ':' . $port . $path;
	}

	/**
	 * Settings, for collaborators outside this class.
	 *
	 * The private get_settings() stays private — it is read on nearly every
	 * request and a public setter next to it would invite writes from anywhere.
	 * This is the read the sync queue needs and nothing more.
	 *
	 * @return array
	 */
	public function settings_for_sync() {
		return $this->get_settings();
	}

	/**
	 * The checkbox settings: present in a form submission when on, absent when off.
	 *
	 * @return string[]
	 */
	private static function boolean_settings() {
		return array(
			'redirect_search_to_products',
			'enable_api_search',
			'agent_discovery',
			'agent_notice',
			'chat_enabled',
			'analytics_enabled',
			'analytics_backend',
		);
	}

	/**
	 * Change some settings and keep the rest.
	 *
	 * The form sanitiser treats a missing checkbox as "off", because that is
	 * what a browser sends. A partial patch — from the admin REST route, or from
	 * enabling the operator — must not switch off everything it did not mention,
	 * so the current values are re-supplied in the form's own shape and the
	 * patch is laid over them before the one sanitiser runs.
	 *
	 * @param array $patch Setting => value; a boolean setting takes anything truthy, or '0'/'false'/'' for off.
	 * @return array The settings as stored.
	 */
	public function update_fields( array $patch ) {
		$current = $this->get_settings();
		$input   = array(
			'remote_origin'        => self::DEFAULT_REMOTE_ORIGIN === $current['remote_origin'] ? self::DEFAULT_REMOTE_ORIGIN : 'custom',
			'remote_origin_custom' => $current['remote_origin'],
			'chat_mode'            => $current['chat_mode'],
			'chat_greeting'        => $current['chat_greeting'],
			'chat_side'            => $current['chat_side'],
			'chat_size'            => $current['chat_size'],
			'chat_placeholder'     => $current['chat_placeholder'],
			'chat_title'           => $current['chat_title'],
			'chat_launcher'        => $current['chat_launcher'],
			'search_api_limit'     => $current['search_api_limit'],
		);

		foreach ( self::boolean_settings() as $key ) {
			if ( ! empty( $current[ $key ] ) ) {
				$input[ $key ] = '1';
			}
		}

		foreach ( $patch as $key => $value ) {
			if ( in_array( $key, self::boolean_settings(), true ) ) {
				$on = ! in_array( $value, array( false, 0, '0', '', 'false', 'off', null ), true );

				if ( $on ) {
					$input[ $key ] = '1';
				} else {
					unset( $input[ $key ] );
				}
			} elseif ( in_array( $key, Caidel_Admin_Rest::EDITABLE, true ) ) {
				$input[ $key ] = is_scalar( $value ) ? (string) $value : '';
			}
		}

		$clean = $this->sanitize_settings( $input );
		update_option( self::OPTION_NAME, $clean );

		return $clean;
	}

	/**
	 * The settings as the operator agent reads them: merchant-facing keys only,
	 * what each means, and which of them it may propose to change.
	 *
	 * The meanings live here, with the settings, so the agent learns them from
	 * the plugin rather than from a copy kept elsewhere.
	 *
	 * @return array
	 */
	public function settings_for_admin_api() {
		$settings = $this->get_settings();
		$schema   = array(
			'redirect_search_to_products' => array(
				'type'  => 'boolean',
				'label' => __( 'Redirect search to products', 'caidel' ),
				'help'  => __( 'Site-wide WordPress search shows WooCommerce product results.', 'caidel' ),
			),
			'enable_api_search'           => array(
				'type'  => 'boolean',
				'label' => __( 'API search', 'caidel' ),
				'help'  => __( 'The public caidel/v1 search, ask and advice routes, and the MCP endpoint shopping agents use.', 'caidel' ),
			),
			'agent_discovery'             => array(
				'type'  => 'boolean',
				'label' => __( 'Agent discovery', 'caidel' ),
				'help'  => __( 'llms.txt, the OpenAPI description and robots hints that let shopping agents find the API.', 'caidel' ),
			),
			'agent_notice'                => array(
				'type'  => 'boolean',
				'label' => __( 'Agent notice', 'caidel' ),
				'help'  => __( 'A short note in page headers pointing agents at the API.', 'caidel' ),
			),
			'chat_enabled'                => array(
				'type'  => 'boolean',
				'label' => __( 'Shopper chat', 'caidel' ),
				'help'  => __( 'The chat panel on the storefront.', 'caidel' ),
			),
			'chat_mode'                   => array(
				'type'    => 'string',
				'options' => array( 'sidebar', 'popup' ),
				'label'   => __( 'Chat mode', 'caidel' ),
				'help'    => __( 'Where the chat opens: a sidebar or a popup.', 'caidel' ),
			),
			'chat_greeting'               => array(
				'type'  => 'string',
				'label' => __( 'Chat greeting', 'caidel' ),
				'help'  => __( 'The first line the chat shows; empty uses the default.', 'caidel' ),
			),
			'chat_side'                   => array(
				'type'    => 'string',
				'options' => array( 'right', 'left' ),
				'label'   => __( 'Chat side', 'caidel' ),
				'help'    => __( 'Which edge of the screen the chat opens on.', 'caidel' ),
			),
			'chat_size'                   => array(
				'type'    => 'string',
				'options' => array( 'small', 'medium', 'large' ),
				'label'   => __( 'Chat size', 'caidel' ),
				'help'    => __( 'How wide the sidebar is, or how large the popup is.', 'caidel' ),
			),
			'chat_placeholder'            => array(
				'type'  => 'string',
				'label' => __( 'Chat placeholder', 'caidel' ),
				'help'  => __( 'The hint in the empty message box; empty uses the default.', 'caidel' ),
			),
			'chat_title'                  => array(
				'type'  => 'string',
				'label' => __( 'Chat title', 'caidel' ),
				'help'  => __( 'The heading of the open panel; empty uses the default.', 'caidel' ),
			),
			'chat_launcher'               => array(
				'type'  => 'string',
				'label' => __( 'Chat button', 'caidel' ),
				'help'  => __( 'The text on the button that opens the assistant; empty uses the default.', 'caidel' ),
			),
			'search_api_limit'            => array(
				'type'  => 'integer',
				'min'   => 1,
				'max'   => 200,
				'label' => __( 'API search limit', 'caidel' ),
				'help'  => __( 'Products per API search answer.', 'caidel' ),
			),
			'analytics_enabled'           => array(
				'type'  => 'boolean',
				'label' => __( 'Record analytics', 'caidel' ),
				'help'  => __( 'Record searches, clicks and purchases in the shop\'s own database.', 'caidel' ),
			),
			'analytics_backend'           => array(
				'type'  => 'boolean',
				'label' => __( 'CAIDEL analytics', 'caidel' ),
				'help'  => __( 'Send a copy to CAIDEL. Stays on while the operator is enabled.', 'caidel' ),
			),
		);

		$view = array();

		foreach ( $schema as $key => $meta ) {
			$view[ $key ] = isset( $settings[ $key ] ) ? $settings[ $key ] : null;
		}

		return array(
			'settings' => $view,
			'editable' => Caidel_Admin_Rest::EDITABLE,
			'schema'   => $schema,
			'note'     => __( 'On/off switches are changed by the merchant in CAIDEL → Settings, never through this route.', 'caidel' ),
		);
	}

	/**
	 * Check if WooCommerce is active.
	 *
	 * @return bool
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
		<?php
	}

	/**
	 * Validate an allowed CAIDEL origin.
	 *
	 * A caidel.com address, or a local one for development and single-box
	 * deployments where the services run alongside WordPress.
	 *
	 * @param string $origin Candidate origin.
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

		if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}

		$host    = strtolower( $parts['host'] );
		$allowed = self::is_loopback_host( $host )
			|| self::is_private_host( $host )
			|| 'caidel.com' === $host
			|| (bool) preg_match( '/\.caidel\.com$/', $host );

		/**
		 * Filters whether a custom CAIDEL server address may be stored.
		 *
		 * Allowed as shipped: caidel.com, loopback and private-network
		 * addresses. A deployment that runs the backend elsewhere widens it here.
		 *
		 * @param bool   $allowed Whether the origin passes.
		 * @param string $origin  The origin as typed, e.g. https://backend.example:8000.
		 */
		return (bool) apply_filters( 'caidel_allowed_remote_origin', $allowed, $origin );
	}

	/**
	 * Whether a host is on a private network: a LAN or VPN address, or a name
	 * that only resolves inside one. Where a self-hosted backend lives.
	 *
	 * @param string $host Lowercased host name.
	 * @return bool
	 */
	private static function is_private_host( $host ) {
		$host = trim( $host, '[]' );

		if ( preg_match( '/\.(local|internal|lan|home|intranet|ts\.net)$/', $host ) ) {
			return true;
		}

		if ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			// Private ranges, link-local, and Tailscale's carrier-grade NAT block.
			return (bool) preg_match( '/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|169\.254\.|100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.)/', $host );
		}

		if ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return (bool) preg_match( '/^(fc|fd|fe[89ab])/i', $host );
		}

		return false;
	}

	/**
	 * Whether a host refers to this machine.
	 *
	 * @param string $host Lowercased host name.
	 * @return bool
	 */
	private static function is_loopback_host( $host ) {
		$host = trim( $host, '[]' );

		if ( in_array( $host, array( 'localhost', '::1', 'host.docker.internal' ), true ) ) {
			return true;
		}

		if ( '.localhost' === substr( $host, -10 ) ) {
			return true;
		}

		return (bool) preg_match( '/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host );
	}
}
