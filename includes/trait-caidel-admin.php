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

		if ( 'plugins' !== $screen->id && ! $this->is_caidel_screen( $screen->id ) ) {
			return;
		}

		// Once the shop is connected the trial has started and the notice has
		// nothing left to say.
		if ( class_exists( 'Caidel_Sync_Signup' ) && Caidel_Sync_Signup::is_connected() ) {
			return;
		}

		$nonce = wp_create_nonce( 'caidel_dismiss_install_notice' );
		?>
		<div class="notice notice-info is-dismissible caidel-install-notice" data-caidel-dismiss-nonce="<?php echo esc_attr( $nonce ); ?>">
			<p>
				<strong><?php esc_html_e( 'CAIDEL:', 'caidel' ); ?></strong>
				<?php esc_html_e( 'your free trial starts the moment you connect this shop and runs until 15 January 2027, at least 30 days.', 'caidel' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=caidel-settings' ) ); ?>"><?php esc_html_e( 'Connect it in Settings', 'caidel' ); ?></a>.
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
	 * The menu icon: a robot, inline, so WordPress can recolour it with the
	 * admin scheme the way it does its own icons.
	 *
	 * A magnifying glass said "search"; CAIDEL is the agents. Falls back to a
	 * dashicon if the file is ever missing, so the menu never loses its icon.
	 *
	 * @return string
	 */
	private function menu_icon() {
		// The CAIDEL mark from ico.svg, with the literal grey WordPress's menu
		// painter expects: it recolours the icon by rewriting this fill, and
		// `currentColor` would paint black before it runs.
		return 'data:image/svg+xml;base64,' . base64_encode( caidel_icon_svg( 'caidel', array( 'fill' => '#a7aaad' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- How WordPress takes an inline SVG menu icon.
	}

	/**
	 * One small picture before each entry of the CAIDEL menu, on every admin
	 * page, since the menu is on every admin page.
	 *
	 * WordPress gives submenu entries no icon slot, so each is a mask on the
	 * link's ::before, painted in the link's own colour, which is how it
	 * follows the admin colour scheme and the hover state without a rule per
	 * scheme. A few hundred bytes of inline style; no image request.
	 */
	private function enqueue_menu_icons() {
		$rules = array(
			'#adminmenu #toplevel_page_caidel .wp-submenu a::before{content:"";display:inline-block;width:14px;height:14px;margin:-2px 7px 0 0;vertical-align:middle;background-color:currentColor;-webkit-mask:var(--caidel-menu-icon) center/contain no-repeat;mask:var(--caidel-menu-icon) center/contain no-repeat;opacity:.85}',
			'#adminmenu #toplevel_page_caidel .wp-submenu a.current::before,#adminmenu #toplevel_page_caidel .wp-submenu a:hover::before{opacity:1}',
		);

		foreach ( $this->admin_screens() as $slug => $screen ) {
			$rules[] = sprintf(
				'#adminmenu #toplevel_page_caidel .wp-submenu a[href$="page=%1$s"]{--caidel-menu-icon:url("data:image/svg+xml;base64,%2$s")}',
				$slug,
				base64_encode( caidel_icon_svg( $screen['icon'] ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- An inline SVG in a CSS url().
			);
		}

		wp_register_style( 'caidel-menu', false, array(), Caidel_Plugin::VERSION );
		wp_enqueue_style( 'caidel-menu' );
		wp_add_inline_style( 'caidel-menu', implode( '', $rules ) );
	}

	/**
	 * Add the top-level menu and its screens.
	 *
	 * Dashboard is the landing screen rather than Settings: after the first
	 * configuration, the reason to open CAIDEL is to see what it did. WordPress
	 * makes the first submenu the parent's target, so this is only ordering.
	 */
	public function register_admin_menu() {
		add_menu_page(
			__( 'CAIDEL', 'caidel' ),
			__( 'CAIDEL', 'caidel' ),
			'manage_options',
			'caidel',
			array( $this, 'render_dashboard_page' ),
			$this->menu_icon(),
			56
		);

		foreach ( $this->admin_screens() as $slug => $screen ) {
			$menu = $screen['menu'];

			// The screens with work waiting on the merchant — drafts and proposed
			// words do not expire, and a support reply waits to be read — so
			// without a badge they are invisible until someone remembers to look.
			// Transient reads; only Support's, once it lapses, asks the backend,
			// at most every five minutes and briefly.
			if ( in_array( $slug, array( 'caidel-suggestions', 'caidel-vocabulary', 'caidel-support' ), true ) ) {
				if ( 'caidel-support' === $slug ) {
					$waiting = Caidel_Support::unread_count();
				} else {
					$waiting = 'caidel-vocabulary' === $slug ? Caidel_Vocabulary::pending_count() : Caidel_Suggestions::pending_count();
				}

				if ( $waiting > 0 ) {
					$menu .= sprintf(
						' <span class="update-plugins count-%1$d"><span class="plugin-count">%1$d</span></span>',
						$waiting
					);
				}
			}

			add_submenu_page(
				'caidel',
				$screen['title'],
				$menu,
				'manage_options',
				$slug,
				$screen['callback']
			);
		}
	}

	/**
	 * The screens under the CAIDEL menu, in menu order.
	 *
	 * One list so the menu, the hook suffixes and the asset loader cannot
	 * disagree — which is the bug this replaces, where two separate places each
	 * hardcoded 'settings_page_caidel'.
	 *
	 * @return array
	 */
	private function admin_screens() {
		return array(
			'caidel'             => array(
				'title'    => __( 'CAIDEL Dashboard', 'caidel' ),
				'icon'     => 'gauge',
				'menu'     => __( 'Dashboard', 'caidel' ),
				'callback' => array( $this, 'render_dashboard_page' ),
			),
			'caidel-operator'    => array(
				'icon'     => 'bubble',
				'title'    => __( 'CAIDEL AI Operator', 'caidel' ),
				'menu'     => __( 'AI Operator', 'caidel' ),
				'callback' => array( $this, 'render_operator_page' ),
			),
			'caidel-vocabulary'  => array(
				'icon'     => 'tag',
				'title'    => __( 'CAIDEL Vocabulary', 'caidel' ),
				'menu'     => __( 'Vocabulary', 'caidel' ),
				'callback' => array( $this, 'render_vocabulary_page' ),
			),
			'caidel-suggestions' => array(
				'icon'     => 'bulb',
				'title'    => __( 'CAIDEL Suggestions', 'caidel' ),
				'menu'     => __( 'Suggestions', 'caidel' ),
				'callback' => array( $this, 'render_suggestions_page' ),
			),
			'caidel-agents'      => array(
				'icon'     => 'robot',
				'title'    => __( 'CAIDEL Agents', 'caidel' ),
				'menu'     => __( 'Agents', 'caidel' ),
				'callback' => array( $this, 'render_agents_page' ),
			),
			'caidel-support'     => array(
				'icon'     => 'buoy',
				'title'    => __( 'CAIDEL Support', 'caidel' ),
				'menu'     => __( 'Support', 'caidel' ),
				'callback' => array( $this, 'render_support_page' ),
			),
			'caidel-settings'    => array(
				'icon'     => 'cog',
				'title'    => __( 'CAIDEL Settings', 'caidel' ),
				'menu'     => __( 'Settings', 'caidel' ),
				'callback' => array( $this, 'render_settings_page' ),
			),
		);
	}

	/**
	 * Hook suffixes of the CAIDEL screens.
	 *
	 * These double as `WP_Screen::$id`, which is what the admin notice checks.
	 *
	 * @return array
	 */
	private function caidel_screen_hooks() {
		$hooks = array();

		foreach ( array_keys( $this->admin_screens() ) as $slug ) {
			$hooks[] = 'caidel' === $slug ? 'toplevel_page_caidel' : 'caidel_page_' . $slug;
		}

		return $hooks;
	}

	/**
	 * Name the plugin's version in the footer of CAIDEL's screens.
	 *
	 * Support starts with "which version are you on?"; the answer should be on
	 * the screen the merchant is already looking at.
	 *
	 * @param string $text The footer's right-hand text (WordPress's version).
	 * @return string
	 */
	public function filter_footer_version( $text ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || ! $this->is_caidel_screen( $screen->id ) ) {
			return $text;
		}

		/* translators: %s: plugin version. */
		return esc_html( sprintf( __( 'CAIDEL %s', 'caidel' ), self::VERSION ) ) . ' · ' . $text;
	}

	/**
	 * Whether a hook suffix or screen id belongs to CAIDEL.
	 *
	 * @param string $hook Hook suffix or screen id.
	 * @return bool
	 */
	private function is_caidel_screen( $hook ) {
		return in_array( (string) $hook, $this->caidel_screen_hooks(), true );
	}

	/**
	 * Send the old Settings URL to the new Settings screen.
	 *
	 * `options-general.php?page=caidel` was the plugin's address for two releases.
	 * Merchants bookmark it and support threads reference it, and without this it
	 * silently renders WordPress's own General Settings — which reads as a broken
	 * plugin rather than as a moved menu.
	 *
	 * Runs on admin_init because a page callback executes after the admin header
	 * has already been sent, which is too late to redirect.
	 */
	public function redirect_legacy_settings_page() {
		global $pagenow;

		if ( 'options-general.php' !== $pagenow ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading a menu slug to redirect a GET request.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( 'caidel' !== $page ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=caidel-settings' ) );
		exit;
	}

	/**
	 * Enqueue admin assets.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_admin_assets( $hook ) {
		$this->enqueue_menu_icons();

		if ( ! $this->is_caidel_screen( $hook ) ) {
			return;
		}

		$plugin_base_url  = trailingslashit( dirname( plugin_dir_url( __FILE__ ) ) );
		$plugin_base_path = trailingslashit( dirname( plugin_dir_path( __FILE__ ) ) );

		// The agents write markdown; the Dashboard's reports and the Operator's
		// transcript render it with the same script, into elements, never HTML.
		wp_enqueue_script(
			'caidel-markdown',
			$plugin_base_url . 'js/caidel-markdown.js',
			array(),
			filemtime( $plugin_base_path . 'js/caidel-markdown.js' ),
			true
		);

		wp_enqueue_script(
			'caidel-admin',
			$plugin_base_url . 'js/admin.js',
			array( 'jquery', 'caidel-markdown' ),
			filemtime( $plugin_base_path . 'js/admin.js' ),
			true
		);

		wp_set_script_translations( 'caidel-admin', 'caidel' );

		wp_enqueue_style(
			'caidel-admin',
			$plugin_base_url . 'css/admin.css',
			array(),
			filemtime( $plugin_base_path . 'css/admin.css' )
		);

		// The Operator screen is its own small application: a transcript, a
		// change set to review, and a poll while the agent works. Its script and
		// styles load only there.
		if ( 'caidel_page_caidel-operator' === $hook ) {
			wp_enqueue_script(
				'caidel-operator',
				$plugin_base_url . 'js/operator.js',
				array( 'jquery', 'caidel-markdown' ),
				filemtime( $plugin_base_path . 'js/operator.js' ),
				true
			);
			wp_enqueue_style(
				'caidel-operator',
				$plugin_base_url . 'css/operator.css',
				array( 'caidel-admin' ),
				filemtime( $plugin_base_path . 'css/operator.css' )
			);
			wp_localize_script(
				'caidel-operator',
				'caidelOperator',
				array(
					'nonce'   => wp_create_nonce( Caidel_Operator::NONCE ),
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'baseUrl' => admin_url( 'admin.php?page=caidel-operator' ),
					'i18n'    => array(
						'thinking'          => __( 'Working…', 'caidel' ),
						'looking'           => __( 'Looked at:', 'caidel' ),
						'failed'            => __( 'That did not go through:', 'caidel' ),
						'review'            => __( 'The agent proposes these changes. Nothing has been changed yet.', 'caidel' ),
						'approve'           => __( 'Approve', 'caidel' ),
						'reject'            => __( 'Reject', 'caidel' ),
						/* translators: %1$s: number of changes that can be undone. */
						'approveAll'        => __( 'Approve all %1$s that can be undone', 'caidel' ),
						/* translators: %1$s: number of changes. */
						'confirmApproveAll' => __( 'Approve %1$s changes without reading each one? Each can be undone from Activity, but a shopper may act on a price or a coupon before you do.', 'caidel' ),
						'rejectAll'         => __( 'Reject all', 'caidel' ),
						'apply'             => __( 'Apply my decisions', 'caidel' ),
						'notePlace'         => __( 'A note for the agent (optional)', 'caidel' ),
						'showRequest'       => __( 'what it will send', 'caidel' ),
						'destructive'       => __( 'cannot be undone', 'caidel' ),
						'sensitive'         => __( 'needs you', 'caidel' ),
						'write'             => __( 'can be undone', 'caidel' ),
						'noUndo'            => __( 'This cannot be undone.', 'caidel' ),
						'canUndo'           => __( 'Can be put back from the Activity tab.', 'caidel' ),
						'noUndoQuiet'       => __( 'No undo for this one; check it before approving.', 'caidel' ),
						'undoing'           => __( 'Putting it back…', 'caidel' ),
						'confirmUndo'       => __( 'Put this change back the way it was? That is recorded too.', 'caidel' ),
						'done'              => __( 'done', 'caidel' ),
						'failedChange'      => __( 'failed', 'caidel' ),
						'rejected'          => __( 'rejected', 'caidel' ),
						/* translators: 1: ticked items, 2: all items. */
						'selected'          => __( '%1$s of %2$s ticked', 'caidel' ),
						'tickAll'           => __( 'Tick all', 'caidel' ),
						'untickAll'         => __( 'Untick all', 'caidel' ),
						'itemsIntro'        => __( 'Only ticked items are sent.', 'caidel' ),
						'refused'           => __( 'The agent stopped:', 'caidel' ),
						'expired'           => __( 'This run waited too long for a decision and was closed. Ask again.', 'caidel' ),
						'credits'           => __( 'credits used', 'caidel' ),
					),
				)
			);
		}

		wp_localize_script(
			'caidel-admin',
			'caidelAdmin',
			array(
				'nonce'          => wp_create_nonce( 'caidel_export_csv' ),
				'knowledgeNonce' => wp_create_nonce( 'caidel_export_knowledge' ),
				'signupNonce'    => wp_create_nonce( Caidel_Sync_Signup::NONCE ),
				'rulesNonce'     => wp_create_nonce( Caidel_Agent_Rules::NONCE ),
				'suggestNonce'   => wp_create_nonce( Caidel_Suggestions::NONCE ),
				'vocabNonce'     => wp_create_nonce( Caidel_Vocabulary::NONCE ),
				'operatorNonce'  => wp_create_nonce( Caidel_Operator::NONCE ),
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'i18n'           => array(
					'enabling'           => __( 'Setting up the operator\'s own access…', 'caidel' ),
					'enabled'            => __( 'Operator access is on.', 'caidel' ),
					'revoking'           => __( 'Revoking…', 'caidel' ),
					'confirmDeleteAgent' => __( 'Delete this agent? Its past runs stay in the log.', 'caidel' ),
					'confirmRevoke'      => __( 'Revoke operator access? The agent can no longer act on this shop. Conversations are kept.', 'caidel' ),
					'looking'            => __( 'Looking through what shoppers searched for…', 'caidel' ),
					'applying'           => __( 'Applying…', 'caidel' ),
					'declining'          => __( 'Declining…', 'caidel' ),
					'undoing'            => __( 'Putting the old text back…', 'caidel' ),
					'confirmBulk'        => __( 'Apply every draft shown, as proposed? Each writes a product description. A revision is kept for each.', 'caidel' ),
					'confirmUndo'        => __( 'Put the previous text back on this product?', 'caidel' ),
					/* translators: 1: drafts applied so far, 2: drafts to apply. */
					'bulkProgress'       => __( 'Applied %1$d of %2$d…', 'caidel' ),
					'saving'             => __( 'Saving…', 'caidel' ),
					'deleting'           => __( 'Deleting…', 'caidel' ),
					'confirmDelete'      => __( 'Delete this rule? The assistant stops using it shortly.', 'caidel' ),
					'editing'            => __( 'Editing', 'caidel' ),
					'connecting'         => __( 'Connecting… CAIDEL is checking this domain.', 'caidel' ),
					'connected'          => __( 'Connected. Your catalogue is being sent now.', 'caidel' ),
					'unpairing'          => __( 'Erasing this shop from CAIDEL…', 'caidel' ),
					'unpaired'           => __( 'Disconnected and erased. Kept: your account, subscription and usage, this domain\'s trial dates, and your support conversations.', 'caidel' ),
					'confirmErase'       => __( 'This removes CAIDEL\'s copy of this shop\'s catalogue, the questions shoppers asked, the analytics, the AI Operator\'s data and the vocabulary. Kept: your account, subscription and usage; this domain\'s trial dates, so connecting again resumes the same trial rather than starting a new one; and your support conversations. Continue?', 'caidel' ),
					'resyncing'          => __( 'Sending the whole catalogue again…', 'caidel' ),
					/* translators: 1: records sent, 2: records in total. */
					'syncProgress'       => __( 'Sending your catalogue to CAIDEL: %1$s of %2$s.', 'caidel' ),
					'syncChanges'        => __( 'Sending changes to CAIDEL…', 'caidel' ),
					'syncBusy'           => __( 'Another sync is running; following its progress…', 'caidel' ),
					'syncDone'           => __( 'Sync complete. Everything is with CAIDEL.', 'caidel' ),
					/* translators: %s: time of the next attempt. */
					'syncWaiting'        => __( 'Paused after an error; next try at %s. Press "Send now" to try again now.', 'caidel' ),
					'syncFailed'         => __( 'Sync failed:', 'caidel' ),
					'noChanges'          => __( 'No unsaved changes.', 'caidel' ),
					/* translators: %s: the cards with unsaved changes, comma separated. */
					'unsavedIn'          => __( 'Unsaved changes in: %s', 'caidel' ),
					'leaveUnsaved'       => __( 'You have unsaved settings.', 'caidel' ),
					'checking'           => __( 'Comparing this shop with what CAIDEL holds…', 'caidel' ),
					'vocabBuilding'      => __( 'Reading the last 90 days of searches…', 'caidel' ),
					'failed'             => __( 'That did not work:', 'caidel' ),
				),
			)
		);
	}

	/**
	 * The agent-facing addresses this site publishes.
	 *
	 * Shown in the admin so a merchant can see exactly what an agent is told, rather
	 * than taking a toggle's word for it.
	 *
	 * @return array
	 */
	private function agent_endpoint_list() {
		if ( ! class_exists( 'Caidel_Agent_Endpoints' ) ) {
			return array();
		}

		return array(
			__( 'Agent guide', 'caidel' )      => Caidel_Agent_Endpoints::llms(),
			__( 'Product search', 'caidel' )   => Caidel_Agent_Endpoints::search_for( 'example query', 5 ),
			__( 'Product detail', 'caidel' )   => Caidel_Agent_Endpoints::product(),
			__( 'Several products', 'caidel' ) => Caidel_Agent_Endpoints::products(),
			__( 'Shop questions', 'caidel' )   => Caidel_Agent_Endpoints::ask() . '?q=how+long+does+delivery+take',
			__( 'Recommendation', 'caidel' )   => Caidel_Agent_Endpoints::advice() . '?q=something+for+sensitive+skin',
			__( 'OpenAPI', 'caidel' )          => Caidel_Agent_Endpoints::openapi(),
			__( 'MCP server', 'caidel' )       => Caidel_Agent_Endpoints::mcp(),
			__( 'OpenSearch', 'caidel' )       => Caidel_Agent_Endpoints::opensearch(),
		);
	}

	/**
	 * One disclosure under a field: the longer explanation, closed by default.
	 *
	 * The visible line beside every control says why it matters to the
	 * merchant, in one sentence. Anything longer — what exactly leaves the
	 * shop, what a switch does not change — lives here, a native <details>
	 * that keyboards, touch and screen readers all handle without a script.
	 * Nothing on this screen describes how CAIDEL works inside; a merchant
	 * needs the value and the guarantee, and a competitor needs nothing.
	 *
	 * @param string $summary The clickable line.
	 * @param string $body    The explanation, plain text.
	 * @param array  $link    Optional `url` and `text` appended as a link.
	 */
	private function render_more( $summary, $body, array $link = array() ) {
		?>
		<details class="caidel-more">
			<summary><?php caidel_icon( 'chevron', array( 'class' => 'caidel-more__chevron' ) ); ?><?php echo esc_html( $summary ); ?></summary>
			<p>
				<?php echo esc_html( $body ); ?>
				<?php if ( ! empty( $link['url'] ) && ! empty( $link['text'] ) ) : ?>
					<a href="<?php echo esc_url( $link['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $link['text'] ); ?></a>
				<?php endif; ?>
			</p>
		</details>
		<?php
	}

	/**
	 * The body class that lets the stylesheet paint the canvas behind our screens only.
	 *
	 * @param string $classes Space-separated classes.
	 * @return string
	 */
	public function admin_body_class( $classes ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( $screen && $this->is_caidel_screen( $screen->id ) ) {
			$classes .= ' caidel-admin';
		}

		return $classes;
	}

	/**
	 * The icon of the screen being rendered: the one its menu entry carries.
	 *
	 * @return string An icon name; the CAIDEL mark when the screen is not one of ours.
	 */
	private function screen_icon() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading which admin page is being rendered; nothing changes.
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$screens = $this->admin_screens();

		return isset( $screens[ $page ]['icon'] ) ? $screens[ $page ]['icon'] : 'caidel';
	}

	/**
	 * Every screen's header: the screen's own icon — the one beside its menu
	 * entry, so the two match — the title, what the screen is for, and the
	 * one action that belongs at the top.
	 *
	 * Followed by WordPress's `wp-header-end` marker so core moves its
	 * notices below the header rather than into the middle of it.
	 *
	 * @param string        $title   Screen title.
	 * @param string        $purpose One sentence, or empty.
	 * @param callable|null $actions Echoes the header's buttons, or null.
	 */
	private function render_page_header( $title, $purpose = '', $actions = null ) {
		?>
		<header class="caidel-header">
			<span class="caidel-header__mark"><?php caidel_icon( $this->screen_icon() ); ?></span>
			<div class="caidel-header__text">
				<h1><?php echo esc_html( $title ); ?></h1>
				<?php if ( '' !== $purpose ) : ?>
					<p class="caidel-header__purpose"><?php echo esc_html( $purpose ); ?></p>
				<?php endif; ?>
			</div>
			<?php if ( is_callable( $actions ) ) : ?>
				<div class="caidel-header__actions"><?php call_user_func( $actions ); ?></div>
			<?php endif; ?>
		</header>
		<hr class="wp-header-end">
		<?php
	}

	/**
	 * Open a collapsible card: a native <details> whose summary carries the
	 * title, a one-line state and its pills.
	 *
	 * The heading stays an h2 inside the summary so the Settings save bar can
	 * still name the card, and the element itself carries `caidel-card`, so a
	 * rule row still reaches its form through the card. One open at a time is
	 * the script's job; the server opens the card that needs attention, else
	 * the first, and the browser remembers the merchant's choice after that.
	 *
	 * @param array $args Card options.
	 *     @type string $id        Element id, also the deep-link target.
	 *     @type string $title     Card title.
	 *     @type string $meta      One-line state, or empty.
	 *     @type array  $pills     Rows of array( label, tone ), tone one of neutral, accent, success, warning, danger, warm.
	 *     @type string $key       Editable card key for the save bar, or empty.
	 *     @type bool   $open      Whether it starts open.
	 *     @type bool   $attention Whether it holds something needing the merchant.
	 * }
	 */
	private function render_acc_open( array $args ) {
		$args  = array_merge(
			array(
				'id'        => '',
				'title'     => '',
				'meta'      => '',
				'pills'     => array(),
				'key'       => '',
				'open'      => false,
				'attention' => false,
			),
			$args
		);
		$class = 'caidel-card caidel-acc' . ( '' !== $args['key'] ? ' caidel-editable-card' : '' );
		?>
		<details class="<?php echo esc_attr( $class ); ?>" id="<?php echo esc_attr( $args['id'] ); ?>"<?php echo '' !== $args['key'] ? ' data-card-key="' . esc_attr( $args['key'] ) . '"' : ''; ?><?php echo $args['attention'] ? ' data-acc-attention="1"' : ''; ?><?php echo $args['open'] ? ' open' : ''; ?>>
			<summary class="caidel-acc__summary">
				<span class="caidel-acc__chevron"><?php caidel_icon( 'chevron' ); ?></span>
				<h2 class="caidel-acc__title"><?php echo esc_html( $args['title'] ); ?>
				<?php
				if ( '' !== $args['key'] ) :
					?>
					<span class="caidel-card__dirty" hidden><?php esc_html_e( 'Unsaved changes', 'caidel' ); ?></span><?php endif; ?></h2>
				<?php if ( '' !== $args['meta'] ) : ?>
					<span class="caidel-acc__meta"><?php echo esc_html( $args['meta'] ); ?></span>
				<?php endif; ?>
				<?php foreach ( (array) $args['pills'] as $pill ) : ?>
					<span class="caidel-pill caidel-pill--<?php echo esc_attr( isset( $pill[1] ) ? $pill[1] : 'neutral' ); ?>"><?php echo esc_html( $pill[0] ); ?></span>
				<?php endforeach; ?>
			</summary>
		<?php
	}

	/**
	 * Close a collapsible card.
	 */
	private function render_acc_close() {
		echo "\t\t</details>\n";
	}

	/**
	 * The four numbers a merchant looks for first, above the Dashboard's tabs.
	 *
	 * The same figures and the same cautions the Overview used to keep in its
	 * "What happened on the shop" card, lifted to where every tab can see them.
	 */
	private function render_kpi_strip() {
		Caidel_Analytics_Rollup::ensure_fresh();

		$days       = $this->overview_range();
		$from       = gmdate( 'Y-m-d', time() - ( ( $days - 1 ) * DAY_IN_SECONDS ) );
		$to         = gmdate( 'Y-m-d' );
		$by_visitor = Caidel_Analytics_Rollup::by_visitor( $from, $to );
		$browser    = isset( $by_visitor['browser'] ) ? $by_visitor['browser'] : array();
		$responses  = $this->metric( $browser, 'responses' );
		$clicked    = $this->metric( $browser, 'clicked_responses' );
		$basketed   = $this->metric( $browser, 'basketed_responses' );
		$revenue    = $this->metric( $browser, 'revenue' );
		?>
		<ul class="caidel-stats caidel-kpis">
			<?php
			$this->render_stat(
				__( 'Answers given', 'caidel' ),
				number_format_i18n( $responses ),
				__( 'Every time CAIDEL answered a visitor on your site: a search, a question, the advice panel. Nobody is counted, only what they asked.', 'caidel' )
			);

			$this->render_stat(
				__( 'Answers that got a click', 'caidel' ),
				$this->rate( $clicked, $responses ),
				sprintf(
					/* translators: 1: answers with a click, 2: answers given. */
					__( '%1$s of the %2$s answers had a product opened from them. Counted per answer, not per product shown.', 'caidel' ),
					number_format_i18n( $clicked ),
					number_format_i18n( $responses )
				)
			);

			$this->render_stat(
				__( 'Answers that led to a basket', 'caidel' ),
				$this->rate( $basketed, $responses ),
				sprintf(
					/* translators: %s: number of answers. */
					__( '%s of them had a product they showed put into the basket. Counted per answer, not per product.', 'caidel' ),
					number_format_i18n( $basketed )
				)
			);

			$this->render_stat(
				__( 'Orders', 'caidel' ),
				number_format_i18n( $this->metric( $browser, 'orders' ) ),
				__( 'Orders containing at least one product CAIDEL surfaced. A floor: an order we could not connect to a query is not counted here at all.', 'caidel' )
			);

			if ( $revenue > 0 ) {
				$this->render_stat(
					__( 'Value of those lines', 'caidel' ),
					function_exists( 'wc_price' ) ? wp_strip_all_tags( wc_price( $revenue ) ) : number_format_i18n( $revenue ),
					__( 'Only the lines CAIDEL is connected to, not the whole order.', 'caidel' )
				);
			}
			?>
		</ul>
		<?php
	}

	/**
	 * Render the Settings screen.
	 *
	 * Ordered by dependency: the connection first, because search, the
	 * assistant and the operator all need it; then the three shopper-facing
	 * features; then the two permission cards that refer to each other; then,
	 * outside the form, the exports and the help links. Every card is a
	 * collapsible section whose summary says its state, so the screen reads at
	 * a glance; one save bar for the whole form.
	 */
	public function render_settings_page() {
		$settings         = $this->get_settings();
		$is_custom_origin = self::DEFAULT_REMOTE_ORIGIN !== $settings['remote_origin'];
		$custom_origin    = $is_custom_origin ? $settings['remote_origin'] : '';
		$guide_url        = 'https://www.caidel.com/kb/wordpress';
		$operator_lock    = Caidel_Operator::is_enabled();
		$signup           = Caidel_Sync_Signup::status_for_screen();
		$sync             = isset( $signup['sync'] ) && is_array( $signup['sync'] ) ? $signup['sync'] : array();

		// The connection's state, for its summary line and pills.
		$connection_attention = ! $signup['connected'] || ! $signup['allowed'] || ! empty( $sync['last_error'] );
		$connection_meta      = $signup['connected']
			/* translators: %s: the shop's host. */
			? sprintf( __( 'Connected as %s', 'caidel' ), $signup['host'] )
			/* translators: %s: the shop's host. */
			: sprintf( __( 'Not connected — would connect as %s', 'caidel' ), $signup['host'] );

		if ( $signup['connected'] && $signup['allowed'] && $signup['trial'] ) {
			/* translators: %s: AI answers left. */
			$connection_meta .= ' · ' . sprintf( __( '%s answers left', 'caidel' ), number_format_i18n( $signup['creditsLeft'] ) );
		}

		$connection_pills = array();

		if ( ! $signup['connected'] ) {
			$connection_pills[] = array( __( 'not connected', 'caidel' ), 'neutral' );
		} elseif ( ! $signup['allowed'] ) {
			$connection_pills[] = array( __( 'not allowed', 'caidel' ), 'danger' );
		} elseif ( ! empty( $sync['last_error'] ) ) {
			$connection_pills[] = array( __( 'sync failing', 'caidel' ), 'danger' );
		} else {
			$connection_pills[] = array( __( 'connected', 'caidel' ), 'success' );
		}

		// The first card opens: the one every later card depends on, and the
		// one that needs the merchant whenever the shop is not connected. The
		// browser remembers a different choice after that.
		$open = 'connection';

		$on  = array( __( 'on', 'caidel' ), 'accent' );
		$off = array( __( 'off', 'caidel' ), 'neutral' );
		?>
		<div class="wrap caidel-wrap">
			<?php $this->render_page_header( __( 'Settings', 'caidel' ) ); ?>

			<?php settings_errors( self::OPTION_NAME ); ?>

			<form action="options.php" method="post" id="caidel-settings-form">
				<?php settings_fields( 'caidel' ); ?>

				<?php
				$this->render_acc_open(
					array(
						'id'        => 'caidel-settings-connection',
						'title'     => __( 'Connection', 'caidel' ),
						'meta'      => $connection_meta,
						'pills'     => $connection_pills,
						'key'       => 'connection',
						'open'      => 'connection' === $open,
						'attention' => $connection_attention,
					)
				);
				?>
					<div class="caidel-card-body">
						<div class="caidel-row">
							<label class="caidel-row-label"><?php esc_html_e( 'CAIDEL server', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<div class="caidel-input-group">
									<label>
										<input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[remote_origin]" value="<?php echo esc_attr( self::DEFAULT_REMOTE_ORIGIN ); ?>" <?php checked( ! $is_custom_origin ); ?>>
										<?php esc_html_e( 'Auto (woo.caidel.com)', 'caidel' ); ?>
									</label>
								</div>
								<div class="caidel-input-group">
									<label>
										<input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[remote_origin]" value="custom" <?php checked( $is_custom_origin ); ?>>
										<?php esc_html_e( 'Custom:', 'caidel' ); ?>
										<input type="url" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[remote_origin_custom]" value="<?php echo esc_attr( $custom_origin ); ?>" class="regular-text caidel-text-input" placeholder="https://">
									</label>
								</div>
								<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Where your shop\'s AI runs. Leave on Auto unless CAIDEL gave you another address.', 'caidel' ); ?></p>
							</div>
						</div>

						<div class="caidel-row caidel-mt-16">
							<span class="caidel-row-label"><?php esc_html_e( 'Status', 'caidel' ); ?></span>
							<div class="caidel-row-content">
								<?php if ( $signup['connected'] ) : ?>
									<p class="caidel-mt-0">
										<?php
										printf(
											/* translators: 1: the shop's host, 2: plugin version. */
											esc_html__( 'Connected as %1$s. Plugin version %2$s.', 'caidel' ),
											'<code>' . esc_html( $signup['host'] ) . '</code>',
											esc_html( self::VERSION )
										);
										?>
									</p>
									<?php if ( ! $signup['allowed'] ) : ?>
										<p class="caidel-helper-text caidel-error"><?php echo esc_html( Caidel_Sync_Signup::reason_sentence( $signup['reason'] ) ); ?></p>
									<?php elseif ( $signup['trial'] ) : ?>
										<p class="caidel-helper-text">
											<?php
											printf(
												/* translators: 1: answers left, 2: answers granted, 3: days left. */
												esc_html__( 'Trial: %1$s of %2$s AI answers left, %3$s days remaining. Searches are not counted.', 'caidel' ),
												esc_html( number_format_i18n( $signup['creditsLeft'] ) ),
												esc_html( number_format_i18n( $signup['creditsGranted'] ) ),
												esc_html( null === $signup['daysLeft'] ? '—' : number_format_i18n( $signup['daysLeft'] ) )
											);
											?>
										</p>
									<?php endif; ?>
									<p class="caidel-helper-text">
										<?php
										if ( ! empty( $sync['last_error'] ) ) {
											printf(
												/* translators: 1: when, 2: the error. */
												esc_html__( 'Sync is failing since %1$s: %2$s', 'caidel' ),
												esc_html( ! empty( $sync['failing_since'] ) ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $sync['failing_since'] ), 'Y-m-d H:i' ) : '' ),
												esc_html( $sync['last_error'] )
											);
										} elseif ( ! empty( $sync['last_ok'] ) ) {
											printf(
												/* translators: 1: when, 2: rows still queued. */
												esc_html__( 'Last sync %1$s. %2$s changes waiting.', 'caidel' ),
												esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $sync['last_ok'] ), 'Y-m-d H:i' ) ),
												esc_html( number_format_i18n( isset( $sync['queued'] ) ? $sync['queued'] : 0 ) )
											);
										} else {
											esc_html_e( 'Nothing has been sent yet.', 'caidel' );
										}

										if ( ! empty( $sync['parked'] ) ) {
											echo ' ';
											printf(
												/* translators: %s: rows parked. */
												esc_html__( '%s changes could not be sent; "Send everything again" clears them.', 'caidel' ),
												esc_html( number_format_i18n( $sync['parked'] ) )
											);
										}

										if ( ! empty( $sync['reconciled_at'] ) ) {
											echo ' ';
											printf(
												/* translators: 1: when, 2: what the check found. */
												esc_html__( 'Checked against CAIDEL %1$s: %2$s', 'caidel' ),
												esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $sync['reconciled_at'] ), 'Y-m-d H:i' ) ),
												esc_html(
													! empty( $sync['reconcile_error'] )
														? $sync['reconcile_error']
														: Caidel_Sync_Signup::reconcile_sentence( isset( $sync['reconcile_action'] ) ? $sync['reconcile_action'] : '', isset( $sync['drift'] ) && is_array( $sync['drift'] ) ? $sync['drift'] : array() )
												)
											);
										}
										?>
									</p>
									<?php
									$caidel_progress  = Caidel_Sync_Outbox::progress();
									$caidel_history   = Caidel_Sync_Outbox::history();
									$caidel_not_sent  = Caidel_Sync_Outbox::not_sent();
									$caidel_cron_off  = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
									$caidel_next      = wp_next_scheduled( Caidel_Sync_Outbox::CRON_HOOK );
									$caidel_cron_late = ! $caidel_cron_off && $caidel_next && $caidel_next < time() - 900;
									$caidel_waiting   = ! empty( $sync['queued'] ) || $caidel_progress['running'];
									$caidel_triggers  = array(
										'manual'     => __( 'You, from this screen', 'caidel' ),
										'screen'     => __( 'This screen', 'caidel' ),
										'cron'       => __( 'Scheduled task', 'caidel' ),
										'background' => __( 'After a page visit', 'caidel' ),
									);
									?>
									<div id="caidel-sync-panel" class="caidel-sync-panel" data-autostart="<?php echo $caidel_waiting ? '1' : '0'; ?>">
										<div class="caidel-sync-progress"<?php echo $caidel_progress['running'] ? '' : ' hidden'; ?>>
											<div class="caidel-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( $caidel_progress['percent'] ); ?>">
												<span class="caidel-progress-fill" style="width: <?php echo esc_attr( $caidel_progress['percent'] ); ?>%"></span>
											</div>
											<p class="caidel-helper-text caidel-mt-0" id="caidel-sync-progress-text" aria-live="polite">
												<?php
												printf(
													/* translators: 1: records sent, 2: records in total. */
													esc_html__( 'Sending your catalogue to CAIDEL: %1$s of %2$s.', 'caidel' ),
													esc_html( number_format_i18n( $caidel_progress['done'] ) ),
													esc_html( number_format_i18n( $caidel_progress['total'] ) )
												);
												?>
											</p>
										</div>
										<?php if ( $caidel_waiting ) : ?>
											<p class="caidel-mt-8"><button type="button" class="button button-primary" id="caidel-sync-now"><?php esc_html_e( 'Send now', 'caidel' ); ?></button></p>
										<?php endif; ?>
										<?php if ( $caidel_cron_off || $caidel_cron_late ) : ?>
											<p class="caidel-helper-text">
												<?php
												if ( $caidel_cron_off ) {
													esc_html_e( 'WordPress\'s scheduled tasks are switched off on this site (DISABLE_WP_CRON). If your host does not run them for you, CAIDEL sends changes itself: while this screen is open, and after visits to your site.', 'caidel' );
												} else {
													esc_html_e( 'WordPress\'s scheduled tasks do not seem to run on this site: the hourly sync is overdue. CAIDEL sends changes itself while this screen is open and after visits to your site; your host can make scheduled tasks reliable.', 'caidel' );
												}
												?>
											</p>
										<?php endif; ?>
										<?php if ( $caidel_not_sent ) : ?>
											<p class="caidel-helper-text caidel-error"><?php esc_html_e( 'Could not be sent after several tries ("Send now" tries them again):', 'caidel' ); ?></p>
											<ul class="caidel-sync-not-sent">
												<?php foreach ( $caidel_not_sent as $caidel_item ) : ?>
													<li>
														<?php if ( '' !== $caidel_item['link'] ) : ?>
															<a href="<?php echo esc_url( $caidel_item['link'] ); ?>"><?php echo esc_html( $caidel_item['label'] ); ?></a>
														<?php else : ?>
															<?php echo esc_html( $caidel_item['label'] ); ?>
														<?php endif; ?>
														<span class="caidel-helper-text">(<?php echo esc_html( $caidel_item['kind'] ); ?>) <?php echo esc_html( $caidel_item['error'] ); ?></span>
													</li>
												<?php endforeach; ?>
											</ul>
										<?php endif; ?>
										<?php if ( $caidel_history ) : ?>
											<details class="caidel-sync-history caidel-mt-8"<?php echo ! empty( $caidel_history[0]['error'] ) ? ' open' : ''; ?>>
												<summary><?php esc_html_e( 'Recent syncs', 'caidel' ); ?></summary>
												<table class="widefat striped caidel-mt-8">
													<thead>
														<tr>
															<th><?php esc_html_e( 'When', 'caidel' ); ?></th>
															<th><?php esc_html_e( 'What', 'caidel' ); ?></th>
															<th><?php esc_html_e( 'Started by', 'caidel' ); ?></th>
															<th><?php esc_html_e( 'Sent', 'caidel' ); ?></th>
															<th><?php esc_html_e( 'Result', 'caidel' ); ?></th>
														</tr>
													</thead>
													<tbody>
														<?php foreach ( $caidel_history as $caidel_entry ) : ?>
															<tr>
																<td><?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $caidel_entry['at'] ), 'Y-m-d H:i' ) ); ?></td>
																<td><?php echo 'full' === $caidel_entry['mode'] ? esc_html__( 'Whole catalogue', 'caidel' ) : esc_html__( 'Changes', 'caidel' ); ?></td>
																<td><?php echo esc_html( isset( $caidel_triggers[ $caidel_entry['trigger'] ] ) ? $caidel_triggers[ $caidel_entry['trigger'] ] : $caidel_entry['trigger'] ); ?></td>
																<td><?php echo esc_html( number_format_i18n( (int) $caidel_entry['sent'] ) ); ?></td>
																<td>
																	<?php if ( '' === $caidel_entry['error'] ) : ?>
																		<span class="caidel-ok"><?php esc_html_e( 'Done', 'caidel' ); ?></span>
																	<?php else : ?>
																		<span class="caidel-error">
																			<?php
																			echo esc_html( $caidel_entry['error'] );

																			if ( (int) $caidel_entry['repeat'] > 1 ) {
																				/* translators: %s: how many times in a row. */
																				echo ' ' . esc_html( sprintf( __( '(%s times in a row)', 'caidel' ), number_format_i18n( (int) $caidel_entry['repeat'] ) ) );
																			}
																			?>
																		</span>
																	<?php endif; ?>
																</td>
															</tr>
														<?php endforeach; ?>
													</tbody>
												</table>
											</details>
										<?php endif; ?>
									</div>
									<p class="caidel-mt-8">
										<button type="button" class="button" id="caidel-reconcile"><?php esc_html_e( 'Check now', 'caidel' ); ?></button>
										<button type="button" class="button" id="caidel-resync"><?php esc_html_e( 'Send everything again', 'caidel' ); ?></button>
										<button type="button" class="button caidel-button-danger" id="caidel-unpair"><?php esc_html_e( 'Disconnect and erase', 'caidel' ); ?></button>
									</p>
									<p class="caidel-helper-text"><?php esc_html_e( '"Disconnect and erase" removes CAIDEL\'s copy of this shop: the catalogue, the questions and analytics, the AI Operator\'s data and the vocabulary. Kept: your account, subscription and usage, the trial dates, so reconnecting resumes the same trial, and your support conversations.', 'caidel' ); ?></p>
									<p class="caidel-helper-text">
										<?php esc_html_e( 'A question about the trial, a plan or something that is not working?', 'caidel' ); ?>
										<a href="<?php echo esc_url( Caidel_Support::screen_url() ); ?>"><?php esc_html_e( 'Contact support', 'caidel' ); ?></a>
									</p>
								<?php else : ?>
									<p class="caidel-mt-0">
										<?php
										printf(
											/* translators: %s: the shop's host. */
											esc_html__( 'Not connected. This shop would connect as %s.', 'caidel' ),
											'<code>' . esc_html( $signup['host'] ) . '</code>'
										);
										?>
									</p>
									<p class="caidel-mt-8">
										<button type="button" class="button button-primary" id="caidel-connect"><?php esc_html_e( 'Connect this shop', 'caidel' ); ?></button>
									</p>
									<p class="caidel-helper-text"><?php esc_html_e( 'Connect to start your free trial, until 15 January 2027 and at least 30 days; your catalogue goes to CAIDEL so answers can begin.', 'caidel' ); ?></p>
									<p class="caidel-helper-text caidel-connect-disclosure">
										<?php
										printf(
											/* translators: 1: privacy policy link, 2: terms link. */
											esc_html__( 'Connecting sends this site\'s name, its admin email, your name and the plugin, WordPress, WooCommerce and PHP versions to CAIDEL, so we can identify the account and support it. See the %1$s and %2$s.', 'caidel' ),
											'<a href="https://caidel.com/privacy-policy" target="_blank" rel="noopener noreferrer">' . esc_html__( 'privacy policy', 'caidel' ) . '</a>',
											'<a href="https://caidel.com/terms-and-conditions" target="_blank" rel="noopener noreferrer">' . esc_html__( 'terms', 'caidel' ) . '</a>'
										);
										?>
									</p>
									<?php $this->render_more( __( 'More about the trial', 'caidel' ), __( 'CAIDEL confirms this domain is yours and grants a fixed number of AI answers until 15 January 2027, and for at least 30 days whenever you connect. One trial per domain.', 'caidel' ) ); ?>
								<?php endif; ?>
								<p class="caidel-helper-text" id="caidel-signup-status" aria-live="polite"></p>
							</div>
						</div>
					</div>
				<?php $this->render_acc_close(); ?>

				<?php if ( $this->is_woocommerce_available() ) : ?>
					<?php
					$search_meta = $settings['enable_api_search']
					/* translators: %s: maximum results. */
					? sprintf( __( 'AI search on · up to %s results', 'caidel' ), number_format_i18n( $settings['search_api_limit'] ) )
					: __( 'AI search off', 'caidel' );

					if ( $settings['redirect_search_to_products'] ) {
						$search_meta .= ' · ' . __( 'all searches go to products', 'caidel' );
					}

					$this->render_acc_open(
						array(
							'id'    => 'caidel-settings-search',
							'title' => __( 'Search', 'caidel' ),
							'meta'  => $search_meta,
							'pills' => array( $settings['enable_api_search'] ? $on : $off ),
							'key'   => 'search',
							'open'  => 'search' === $open,
						)
					);
					?>
					<div class="caidel-card-body">
						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-redirect-search"><?php esc_html_e( 'Send all searches to products', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<label class="caidel-toggle" title="<?php esc_attr_e( 'Send the site-wide search box to product results.', 'caidel' ); ?>">
									<input type="checkbox" id="caidel-redirect-search" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[redirect_search_to_products]" value="1" <?php checked( $settings['redirect_search_to_products'] ); ?>>
									<span class="caidel-toggle-slider"></span>
									<span class="screen-reader-text"><?php esc_html_e( 'Send all searches to products', 'caidel' ); ?></span>
								</label>
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'Every search box on the site lands shoppers on products, whatever the theme does.', 'caidel' ); ?></p>
							</div>
						</div>

						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-enable-api-search"><?php esc_html_e( 'AI search (beta)', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<label class="caidel-toggle" title="<?php esc_attr_e( 'Answer product searches with CAIDEL.', 'caidel' ); ?>">
									<input type="checkbox" id="caidel-enable-api-search" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[enable_api_search]" value="1" <?php checked( $settings['enable_api_search'] ); ?>>
									<span class="caidel-toggle-slider"></span>
									<span class="screen-reader-text"><?php esc_html_e( 'AI search', 'caidel' ); ?></span>
								</label>
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'Shoppers find products by describing what they want, not by guessing your exact words.', 'caidel' ); ?></p>
								<?php $this->render_more( __( 'More about AI search', 'caidel' ), __( 'Your theme still shows, filters and sorts the results. If CAIDEL is ever unreachable, shoppers get normal WooCommerce results.', 'caidel' ) ); ?>
							</div>
						</div>

						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-search-api-limit"><?php esc_html_e( 'Maximum results', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<input type="text" id="caidel-search-api-limit" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[search_api_limit]" value="<?php echo esc_attr( $settings['search_api_limit'] ); ?>" class="small-text caidel-text-input small" inputmode="numeric" pattern="[0-9]*">
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'How many matching products one search may show; more gives your filters more to work with.', 'caidel' ); ?></p>
							</div>
						</div>
					</div>
					<?php $this->render_acc_close(); ?>

					<?php
					$this->render_acc_open(
						array(
							'id'    => 'caidel-settings-assistant',
							'title' => __( 'Shop Assistant', 'caidel' ),
							'meta'  => $settings['chat_enabled']
								? ( 'popup' === $settings['chat_mode'] ? __( 'On · popup', 'caidel' ) : __( 'On · sidebar', 'caidel' ) ) . ' · ' . ( 'left' === $settings['chat_side'] ? __( 'left', 'caidel' ) : __( 'right', 'caidel' ) )
								: __( 'Off', 'caidel' ),
							'pills' => array( $settings['chat_enabled'] ? $on : $off ),
							'key'   => 'chat',
							'open'  => 'chat' === $open,
						)
					);
					?>
					<div class="caidel-card-body">
						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-chat-enabled"><?php esc_html_e( 'Show the assistant', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<label class="caidel-toggle" title="<?php esc_attr_e( 'Show a chat panel on every page of the shop.', 'caidel' ); ?>">
									<input type="checkbox" id="caidel-chat-enabled" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[chat_enabled]" value="1" <?php checked( $settings['chat_enabled'] ); ?>>
									<span class="caidel-toggle-slider"></span>
									<span class="screen-reader-text"><?php esc_html_e( 'Show the assistant', 'caidel' ); ?></span>
								</label>
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'Answers shoppers\' questions on every page, about the product they are looking at. Each message uses one AI answer.', 'caidel' ); ?></p>
								<?php $this->render_more( __( 'More about the assistant', 'caidel' ), __( 'The conversation stays in the shopper\'s browser tab and is gone when they close it; nothing about it is stored. Try it on a staging shop first.', 'caidel' ) ); ?>
							</div>
						</div>

						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-chat-mode"><?php esc_html_e( 'Style', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<select id="caidel-chat-mode" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[chat_mode]">
									<option value="sidebar" <?php selected( $settings['chat_mode'], 'sidebar' ); ?>><?php esc_html_e( 'Sidebar — beside the page', 'caidel' ); ?></option>
									<option value="popup" <?php selected( $settings['chat_mode'], 'popup' ); ?>><?php esc_html_e( 'Popup — floats in the corner', 'caidel' ); ?></option>
								</select>
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'On a wide screen the sidebar moves the page aside instead of covering it, so it can stay open while shoppers browse. On a phone either style fills the screen.', 'caidel' ); ?></p>
							</div>
						</div>

						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-chat-side"><?php esc_html_e( 'Side', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<select id="caidel-chat-side" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[chat_side]">
									<option value="right" <?php selected( $settings['chat_side'], 'right' ); ?>><?php esc_html_e( 'Right', 'caidel' ); ?></option>
									<option value="left" <?php selected( $settings['chat_side'], 'left' ); ?>><?php esc_html_e( 'Left', 'caidel' ); ?></option>
								</select>
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'Pick the side your theme keeps free, for example away from a chat or cookie button.', 'caidel' ); ?></p>
							</div>
						</div>

						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-chat-size"><?php esc_html_e( 'Size', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<select id="caidel-chat-size" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[chat_size]">
									<option value="small" <?php selected( $settings['chat_size'], 'small' ); ?>><?php esc_html_e( 'Small', 'caidel' ); ?></option>
									<option value="medium" <?php selected( $settings['chat_size'], 'medium' ); ?>><?php esc_html_e( 'Medium', 'caidel' ); ?></option>
									<option value="large" <?php selected( $settings['chat_size'], 'large' ); ?>><?php esc_html_e( 'Large', 'caidel' ); ?></option>
								</select>
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'The sidebar\'s width (340, 400 or 520 pixels), or the popup\'s size. Never larger than the screen.', 'caidel' ); ?></p>
							</div>
						</div>

						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-chat-greeting"><?php esc_html_e( 'Opening line', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<input type="text" id="caidel-chat-greeting" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[chat_greeting]" value="<?php echo esc_attr( $settings['chat_greeting'] ); ?>" class="regular-text caidel-text-input">
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'Leave empty and the assistant greets shoppers about the page they are on.', 'caidel' ); ?></p>
							</div>
						</div>

						<?php require_once __DIR__ . '/blocks/class-caidel-chat.php'; ?>
						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-chat-placeholder"><?php esc_html_e( 'Message box hint', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<input type="text" id="caidel-chat-placeholder" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[chat_placeholder]" value="<?php echo esc_attr( $settings['chat_placeholder'] ); ?>" class="regular-text caidel-text-input" placeholder="<?php echo esc_attr( Caidel_Chat::default_placeholder() ); ?>">
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'The grey text in the empty message box. Leave empty for the default shown here.', 'caidel' ); ?></p>
							</div>
						</div>

						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-chat-title"><?php esc_html_e( 'Panel title', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<input type="text" id="caidel-chat-title" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[chat_title]" value="<?php echo esc_attr( $settings['chat_title'] ); ?>" class="regular-text caidel-text-input" placeholder="<?php echo esc_attr( Caidel_Chat::default_title() ); ?>">
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'The heading at the top of the open assistant. Leave empty for the default shown here.', 'caidel' ); ?></p>
							</div>
						</div>

						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-chat-launcher"><?php esc_html_e( 'Button text', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<input type="text" id="caidel-chat-launcher" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[chat_launcher]" value="<?php echo esc_attr( $settings['chat_launcher'] ); ?>" class="regular-text caidel-text-input" placeholder="<?php echo esc_attr( Caidel_Chat::default_launcher() ); ?>">
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'The button shoppers click to open the assistant. Leave empty for the default shown here.', 'caidel' ); ?></p>
							</div>
						</div>
					</div>
					<?php $this->render_acc_close(); ?>

					<?php
					$discovery_meta = $settings['agent_discovery'] ? __( 'Hints published', 'caidel' ) : __( 'Not published', 'caidel' );

					if ( $settings['agent_notice'] ) {
						$discovery_meta .= ' · ' . __( 'on-page notice on', 'caidel' );
					}

					$this->render_acc_open(
						array(
							'id'    => 'caidel-settings-discovery',
							'title' => __( 'AI Agent Discovery', 'caidel' ),
							'meta'  => $discovery_meta,
							'pills' => array( $settings['agent_discovery'] ? $on : $off ),
							'key'   => 'agent-discovery',
							'open'  => 'agent-discovery' === $open,
						)
					);
					?>
					<div class="caidel-card-body">
						<div class="caidel-row">
							<label class="caidel-row-label" for="caidel-agent-discovery"><?php esc_html_e( 'Publish API hints', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<label class="caidel-toggle" title="<?php esc_attr_e( 'Tell AI agents that this store has a product API.', 'caidel' ); ?>">
									<input type="checkbox" id="caidel-agent-discovery" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[agent_discovery]" value="1" <?php checked( $settings['agent_discovery'] ); ?>>
									<span class="caidel-toggle-slider"></span>
									<span class="screen-reader-text"><?php esc_html_e( 'Publish API hints', 'caidel' ); ?></span>
								</label>
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'Lets AI shopping assistants find your products directly, so they recommend you accurately.', 'caidel' ); ?></p>
								<?php $this->render_more( __( 'More about API hints', 'caidel' ), __( 'Nothing changes for shoppers. Switching off only stops the announcing; the addresses keep working for agents that already know them.', 'caidel' ) ); ?>
							</div>
						</div>

						<div class="caidel-row caidel-mt-16">
							<label class="caidel-row-label" for="caidel-agent-notice"><?php esc_html_e( 'On-page notice', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<label class="caidel-toggle" title="<?php esc_attr_e( 'One line on catalogue pages that only AI assistants can see.', 'caidel' ); ?>">
									<input type="checkbox" id="caidel-agent-notice" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[agent_notice]" value="1" <?php checked( $settings['agent_notice'] ); ?>>
									<span class="caidel-toggle-slider"></span>
									<span class="screen-reader-text"><?php esc_html_e( 'On-page notice', 'caidel' ); ?></span>
								</label>
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'One line only AI assistants reading your pages can see, pointing them to your product API.', 'caidel' ); ?></p>
								<?php $this->render_more( __( 'More about the notice', 'caidel' ), __( 'It is 99% transparent: in the page, invisible to people. Screen readers still read it, and some search engines may treat unseen text as hidden, so check your own shop after switching on.', 'caidel' ) ); ?>
							</div>
						</div>

						<div class="caidel-row caidel-mt-16">
							<span class="caidel-row-label"><?php esc_html_e( 'Published addresses', 'caidel' ); ?></span>
							<div class="caidel-row-content">
								<details class="caidel-more">
									<summary><?php caidel_icon( 'chevron', array( 'class' => 'caidel-more__chevron' ) ); ?><?php esc_html_e( 'Show what agents receive', 'caidel' ); ?></summary>
									<ul class="caidel-helper-text">
										<?php foreach ( $this->agent_endpoint_list() as $agent_label => $agent_url ) : ?>
											<li>
												<strong><?php echo esc_html( $agent_label ); ?>:</strong>
												<a href="<?php echo esc_url( $agent_url ); ?>" target="_blank" rel="noopener noreferrer"><code><?php echo esc_html( $agent_url ); ?></code></a>
											</li>
										<?php endforeach; ?>
									</ul>
									<p><?php esc_html_e( 'MCP is for agents, not a page to open.', 'caidel' ); ?></p>
								</details>
							</div>
						</div>
					</div>
					<?php $this->render_acc_close(); ?>
				<?php endif; ?>

				<?php
				if ( ! $settings['analytics_enabled'] ) {
					$measure_meta = __( 'Recording off', 'caidel' );
				} elseif ( $settings['analytics_backend'] ) {
					$measure_meta = __( 'Recording on · copy sent to CAIDEL', 'caidel' );
				} else {
					$measure_meta = __( 'Recording on · kept locally', 'caidel' );
				}

				$measure_pills = array( $settings['analytics_enabled'] ? $on : $off );

				if ( $operator_lock ) {
					$measure_pills[] = array( __( 'locked by operator', 'caidel' ), 'warm' );
				}

				$this->render_acc_open(
					array(
						'id'    => 'caidel-settings-measurement',
						'title' => __( 'Measurement & Privacy', 'caidel' ),
						'meta'  => $measure_meta,
						'pills' => $measure_pills,
						'key'   => 'measurement',
						'open'  => 'measurement' === $open,
					)
				);
				?>
					<div class="caidel-card-body">
						<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Both are off until you switch them on; the second needs the first.', 'caidel' ); ?></p>

						<div class="caidel-row caidel-mt-16">
							<label class="caidel-row-label" for="caidel-analytics-enabled"><?php esc_html_e( '1. Record analytics', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<label class="caidel-toggle" title="<?php esc_attr_e( 'Record searches, clicks and purchases in your own database.', 'caidel' ); ?>">
									<input type="checkbox" id="caidel-analytics-enabled" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[analytics_enabled]" value="1" <?php checked( $settings['analytics_enabled'] ); ?> <?php disabled( $operator_lock ); ?>>
									<span class="caidel-toggle-slider"></span>
									<span class="screen-reader-text"><?php esc_html_e( 'Record analytics', 'caidel' ); ?></span>
								</label>
								<?php if ( $operator_lock ) : ?>
									<p class="caidel-helper-text caidel-mt-8"><strong><?php esc_html_e( 'On while operator access is on. Revoke it below to switch this off.', 'caidel' ); ?></strong></p>
								<?php endif; ?>
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'See what shoppers search for, open and buy — kept in your own database, sent nowhere. No cookie is set and no shopper is recognised, so it needs no consent banner.', 'caidel' ); ?></p>
							</div>
						</div>

						<div class="caidel-row caidel-mt-16">
							<label class="caidel-row-label" for="caidel-analytics-backend"><?php esc_html_e( '2. CAIDEL analytics', 'caidel' ); ?></label>
							<div class="caidel-row-content">
								<label class="caidel-toggle" title="<?php esc_attr_e( 'Send a copy to CAIDEL for analysis.', 'caidel' ); ?>">
									<input type="checkbox" id="caidel-analytics-backend" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[analytics_backend]" value="1" <?php checked( $settings['analytics_backend'] ); ?> <?php disabled( $operator_lock ); ?>>
									<span class="caidel-toggle-slider"></span>
									<span class="screen-reader-text"><?php esc_html_e( 'CAIDEL analytics', 'caidel' ); ?></span>
								</label>
								<?php if ( $operator_lock ) : ?>
									<p class="caidel-helper-text caidel-mt-8"><strong><?php esc_html_e( 'On while operator access is on.', 'caidel' ); ?></strong></p>
								<?php endif; ?>
								<p class="caidel-helper-text caidel-mt-8"><?php esc_html_e( 'Turns those records into insight: grouped searches, what shoppers compared, suggested product wording. Needs the shop connected.', 'caidel' ); ?></p>
								<p class="caidel-helper-text"><strong><?php esc_html_e( 'Leaves your shop:', 'caidel' ); ?></strong> <?php esc_html_e( 'shoppers\' search words, your product and page text, which products were shown, basketed and ordered.', 'caidel' ); ?> <strong><?php esc_html_e( 'Never:', 'caidel' ); ?></strong> <?php esc_html_e( 'names, e-mail addresses, customer records, IP addresses.', 'caidel' ); ?></p>
								<?php
								$this->render_more(
									__( 'The full picture', 'caidel' ),
									__( 'Nothing is anonymised first, so CAIDEL is a processor of your shoppers\' data: it belongs in your agreement with us and in your privacy policy. Search phrases also help train CAIDEL\'s models, kept as words with no shop attached; nothing from another shop is ever shown to you, and nothing from yours to them.', 'caidel' ),
									array(
										'url'  => $guide_url,
										'text' => __( 'Privacy and data', 'caidel' ),
									)
								);
								?>
							</div>
						</div>
					</div>
				<?php $this->render_acc_close(); ?>

				<?php $this->render_operator_access_card( 'operator' === $open ); ?>

				<div class="caidel-save-bar">
					<span class="caidel-save-bar__status" id="caidel-save-status" aria-live="polite"></span>
					<button type="button" class="button" id="caidel-discard" disabled><?php esc_html_e( 'Discard changes', 'caidel' ); ?></button>
					<button type="submit" class="button button-primary" id="caidel-save" disabled><?php esc_html_e( 'Save changes', 'caidel' ); ?></button>
				</div>
			</form>

			<?php
			$this->render_acc_open(
				array(
					'id'    => 'caidel-settings-exports',
					'title' => __( 'Exports', 'caidel' ),
					'meta'  => __( 'Products CSV · knowledge ZIP', 'caidel' ),
				)
			);
			?>
				<div class="caidel-card-body">
					<?php if ( $this->is_woocommerce_available() ) : ?>
						<div class="caidel-row">
							<span class="caidel-row-label"><?php esc_html_e( 'Product spreadsheet', 'caidel' ); ?></span>
							<div class="caidel-row-content">
								<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Every product with its link, as a CSV — for your records or any other tool.', 'caidel' ); ?></p>
								<button type="button" class="button" id="caidel-export-button"><?php esc_html_e( 'Export products (CSV)', 'caidel' ); ?></button>
								<p id="caidel-export-status" aria-live="polite"></p>
							</div>
						</div>
					<?php endif; ?>

					<div class="caidel-row caidel-mt-16">
						<span class="caidel-row-label"><?php esc_html_e( 'Knowledge pack', 'caidel' ); ?></span>
						<div class="caidel-row-content">
							<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Everything public on your site in one ZIP, ready for any AI that answers shoppers. Nothing private: no orders, customers, drafts or credentials.', 'caidel' ); ?></p>
							<?php $this->render_more( __( 'What is inside', 'caidel' ), __( 'Catalogue with variations, pages and posts, policies, FAQs, shipping, payment and tax rules, menus, and media by URL and alt text.', 'caidel' ) ); ?>
							<div class="caidel-input-group caidel-mt-8">
								<label>
									<input type="checkbox" id="caidel-knowledge-private-coupons" value="1">
									<?php esc_html_e( 'Include coupons not advertised publicly', 'caidel' ); ?>
								</label>
							</div>
							<button type="button" class="button" id="caidel-knowledge-button"><?php esc_html_e( 'Export knowledge (ZIP)', 'caidel' ); ?></button>
							<p id="caidel-knowledge-status" aria-live="polite"></p>
						</div>
					</div>
				</div>
			<?php $this->render_acc_close(); ?>

			<?php
			$this->render_acc_open(
				array(
					'id'    => 'caidel-settings-help',
					'title' => __( 'Help', 'caidel' ),
					'meta'  => __( 'Setup guide · privacy and data', 'caidel' ),
				)
			);
			?>
				<div class="caidel-card-body">
					<p class="caidel-helper-text caidel-mt-0">
						<a href="<?php echo esc_url( $guide_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Setup guide', 'caidel' ); ?></a>
						·
						<a href="<?php echo esc_url( $guide_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy and data', 'caidel' ); ?></a>
					</p>
				</div>
			<?php $this->render_acc_close(); ?>
		</div>
		<?php
	}

	/**
	 * The Dashboard's tabs, in order.
	 *
	 * `data` keeps its slug while its label reads "Query Viewer". The slug is
	 * invisible to a merchant and appears in `data_viewer_url()`, in the deep
	 * links the Overview hands out and in anything anyone has bookmarked;
	 * renaming it would break all three to no one's benefit.
	 *
	 * @return array slug => array( label, needs_data ).
	 */
	private function dashboard_tabs() {
		$tabs = array(
			'overview' => array(
				'label' => __( 'Overview', 'caidel' ),
				'data'  => true,
			),
			'products' => array(
				'label' => __( 'Products', 'caidel' ),
				'data'  => true,
			),
			'data'     => array(
				'label' => __( 'Query Viewer', 'caidel' ),
				'data'  => true,
			),
			// Read from CAIDEL's copy of the events, not the local tables, so
			// it is not gated on them; it says for itself why it may be empty.
			'trends'   => array(
				'label' => __( 'Trends', 'caidel' ),
				'data'  => false,
			),
			'help'     => array(
				'label' => __( 'How to read this', 'caidel' ),
				'data'  => false,
			),
		);

		// What the merchant's agents wrote. It sat above every tab, which made
		// it the first thing on a Products or Query Viewer visit that had
		// nothing to do with it, and the tallest thing on the screen once a
		// few reports existed. As a tab it is one click away and costs the
		// other tabs nothing — including the backend round trip it made on
		// every one of them. Only offered while the operator is on.
		if ( Caidel_Operator::is_enabled() ) {
			$tabs = array_slice( $tabs, 0, 4, true )
				+ array(
					'reports' => array(
						'label' => __( 'From your agents', 'caidel' ),
						'data'  => false,
					),
				)
				+ array_slice( $tabs, 4, null, true );
		}

		return $tabs;
	}

	/**
	 * Render the Dashboard screen.
	 *
	 * Five tabs, three questions, a caveat and — with the operator on — what
	 * the merchant's agents wrote. **Overview** is "how is this
	 * doing", in the few numbers that can be leaned on. **Products** asks the
	 * same thing per product, because "which of my products does this actually
	 * sell" is not answerable by collapsing everything into one rate.
	 * **Query Viewer** is what actually happened, unaggregated — every number on
	 * the other two is built by folding those rows, and the day a total looks
	 * wrong, that is where the rows it came from live.
	 *
	 * **How to read this** exists because several of these numbers are floors
	 * rather than measurements, and one of them is not being collected at all.
	 * A dashboard that does not say which is which invites a merchant to act on
	 * a number that cannot support the decision.
	 *
	 * The guards are per tab rather than per screen. Analytics being switched
	 * off is exactly when somebody wants to read what *would* be recorded before
	 * switching it on, and the old shape returned before the tabs existed, so
	 * that page could not be reached at all.
	 */
	public function render_dashboard_page() {
		$settings = $this->get_settings();
		$tabs     = $this->dashboard_tabs();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Choosing a tab on a read-only screen.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'overview';

		$blocked = '';

		if ( empty( $settings['analytics_enabled'] ) ) {
			$blocked = __( 'Recording is switched off, so there is nothing to show. Switch on "Record Analytics" in Settings and this fills up as people use the shop. Everything is stored in your own database.', 'caidel' );
		} elseif ( ! Caidel_Analytics_Store::is_installed() ) {
			$blocked = __( 'Recording cannot start yet. Deactivate and reactivate CAIDEL once, and it will.', 'caidel' );
		}
		?>
		<div class="wrap caidel-wrap">
			<?php $this->render_page_header( __( 'Dashboard', 'caidel' ) ); ?>

			<h2 class="nav-tab-wrapper caidel-tabs">
				<?php foreach ( $tabs as $slug => $spec ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=caidel&tab=' . $slug ) ); ?>" class="nav-tab<?php echo $slug === $tab ? ' nav-tab-active' : ''; ?>"><?php echo esc_html( $spec['label'] ); ?></a>
				<?php endforeach; ?>
			</h2>

			<?php if ( '' !== $blocked && $tabs[ $tab ]['data'] ) : ?>
				<div class="caidel-card caidel-mt-16">
					<div class="caidel-card-body">
						<p class="caidel-mt-0"><?php echo esc_html( $blocked ); ?></p>
						<p class="caidel-helper-text">
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=caidel&tab=help' ) ); ?>"><?php esc_html_e( 'What would be recorded, and what it would mean', 'caidel' ); ?></a>
						</p>
					</div>
				</div>
			<?php elseif ( 'data' === $tab ) : ?>
				<?php $this->render_data_viewer_tab(); ?>
			<?php elseif ( 'products' === $tab ) : ?>
				<?php $this->render_products_tab(); ?>
			<?php elseif ( 'trends' === $tab ) : ?>
				<?php $this->render_trends_tab(); ?>
			<?php elseif ( 'help' === $tab ) : ?>
				<?php $this->render_help_tab(); ?>
			<?php elseif ( 'reports' === $tab ) : ?>
				<?php $this->render_reports_tab(); ?>
			<?php else : ?>
				<?php $this->render_overview_tab(); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The Overview tab: who is asking, whether it works, and what to look at next.
	 *
	 * This replaced a screen organised by endpoint, which was the wrong question
	 * twice over. A merchant does not think in endpoints — `rest.search` on one
	 * line and `chat` on the next is a map of our code, not of their shop — and
	 * its headline column was click-through at a time when no click was being
	 * recorded (docs/known-issues.md #4), so it printed a dash or a zero beside
	 * perfectly good answers. It also carried a "Not from CAIDEL" card counting
	 * unattributed orders, which `Caidel_Analytics_Commerce` never records: a
	 * number that could only ever be zero, presented as a measurement.
	 *
	 * What is left is what can be leaned on: who asked, what the shop showed
	 * them, how often a shown product was opened, and — for browsers, where the
	 * signal is captured server-side — how often that reached a basket. Clicks
	 * came back once the storefront's own results carried the tag (2026-09-12);
	 * they are a floor, because only a link still wearing the tag reports back,
	 * and are labelled as one where they appear. Everything weaker than that is
	 * explained in full on the "How to read this" tab.
	 */
	private function render_overview_tab() {
		Caidel_Analytics_Rollup::ensure_fresh();

		$days       = $this->overview_range();
		$from       = gmdate( 'Y-m-d', time() - ( ( $days - 1 ) * DAY_IN_SECONDS ) );
		$to         = gmdate( 'Y-m-d' );
		$by_visitor = Caidel_Analytics_Rollup::by_visitor( $from, $to );
		$browser    = isset( $by_visitor['browser'] ) ? $by_visitor['browser'] : array();
		$agent      = isset( $by_visitor['agent'] ) ? $by_visitor['agent'] : array();
		$crawler    = isset( $by_visitor['crawler'] ) ? $by_visitor['crawler'] : array();

		$this->render_period_bar( 'overview', $days );

		if ( ! $by_visitor ) {
			?>
			<div class="caidel-card">
				<div class="caidel-card-body">
					<p class="caidel-mt-0"><?php esc_html_e( 'Nothing recorded in this period yet.', 'caidel' ); ?></p>
					<p class="caidel-helper-text">
						<?php
						printf(
							/* translators: %s: link to the Query Viewer tab. */
							esc_html__( 'Everything in the period is already counted. %s lists the individual questions.', 'caidel' ),
							'<a href="' . esc_url( admin_url( 'admin.php?page=caidel&tab=data' ) ) . '">' . esc_html__( 'The Query Viewer', 'caidel' ) . '</a>'
						);
						?>
					</p>
				</div>
			</div>
			<?php
			return;
		}
		?>

		<div class="caidel-card">
			<h2><?php esc_html_e( 'What happened on the shop', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<?php $this->render_kpi_strip(); ?>

				<p class="caidel-helper-text">
					<?php esc_html_e( 'Visitors on your site whose answer from CAIDEL was followed by a click, a basket addition or an order. It shows CAIDEL was part of the purchase, not that it caused it: someone who opens a search box usually already has something in mind.', 'caidel' ); ?>
				</p>

				<?php
				$fallbacks = $this->metric( $browser, 'fallback_responses' ) + $this->metric( $agent, 'fallback_responses' );
				$responses = $this->metric( $browser, 'responses' ) + $this->metric( $agent, 'responses' );

				if ( $fallbacks > 0 ) :
					?>
					<p class="caidel-helper-text">
						<?php
						printf(
							/* translators: %s: percentage. */
							esc_html__( '%s of answers went out with the products only, without a written recommendation. The products were the same either way.', 'caidel' ),
							esc_html( $this->rate( $fallbacks, $responses ) )
						);
						?>
					</p>
				<?php endif; ?>

				<?php
				$eligible = $this->metric( $browser, 'preference_eligible_responses' ) + $this->metric( $agent, 'preference_eligible_responses' );
				$steered  = $this->metric( $browser, 'steered_responses' ) + $this->metric( $agent, 'steered_responses' );

				if ( $eligible > 0 ) :
					?>
					<p class="caidel-helper-text">
						<?php
						printf(
							/* translators: 1: percentage, 2: answers a preference applied to. */
							esc_html__( 'Your ranking preferences changed the order of %1$s of the %2$s answers they applied to, and those answers said so.', 'caidel' ),
							esc_html( $this->rate( $steered, $eligible ) ),
							esc_html( number_format_i18n( $eligible ) )
						);
						?>
					</p>
				<?php endif; ?>
			</div>
		</div>

		<div class="caidel-card">
			<h2><?php esc_html_e( 'Who is asking', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Visitor', 'caidel' ); ?></th>
							<th><?php esc_html_e( 'Questions asked', 'caidel' ); ?></th>
							<th><?php esc_html_e( 'Products shown', 'caidel' ); ?></th>
							<th><?php esc_html_e( 'Answers with a click', 'caidel' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php
					foreach ( array(
						'browser' => __( 'Visitors on your site', 'caidel' ),
						'agent'   => __( 'AI agents', 'caidel' ),
						'crawler' => __( 'AI crawlers, indexing', 'caidel' ),
					) as $key => $label ) :
						$metrics = isset( $by_visitor[ $key ] ) ? $by_visitor[ $key ] : array();
						?>
						<tr>
							<td>
								<strong><?php echo esc_html( $label ); ?></strong>
								<br><a class="caidel-helper-text" href="<?php echo esc_url( admin_url( 'admin.php?page=caidel&tab=data&visitor=' . rawurlencode( $key ) ) ); ?>"><?php esc_html_e( 'see the questions', 'caidel' ); ?></a>
							</td>
							<td><?php echo esc_html( number_format_i18n( $this->metric( $metrics, 'queries' ) ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $this->metric( $metrics, 'impressions' ) ) ); ?></td>
							<td>
								<?php
								// Click-through, per answer rather than per product shown:
								// an answer listing ten products is one chance to be
								// useful. A click only reports back when the link still
								// carries our tag, so this is a floor — and for agents a
								// low one, since most rewrite the link. Crawlers index;
								// nobody clicks on their behalf, so the cell stays blank.
								$responses = $this->metric( $metrics, 'responses' );
								$clicked   = $this->metric( $metrics, 'clicked_responses' );

								if ( 'crawler' === $key || $responses <= 0 ) {
									echo '<span class="caidel-helper-text">—</span>';
								} else {
									printf(
										'%s <span class="caidel-helper-text">%s</span>',
										esc_html( $this->rate( $clicked, $responses ) ),
										esc_html(
											sprintf(
												/* translators: 1: answers that earned a click, 2: answers given. */
												__( '(%1$s of %2$s)', 'caidel' ),
												number_format_i18n( $clicked ),
												number_format_i18n( $responses )
											)
										)
									);
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="caidel-helper-text">
					<?php esc_html_e( 'A click is counted only when CAIDEL can see it, so the real share of answers with a click is this figure or higher — for AI agents usually much higher, because what their users click happens in the agent\'s own app.', 'caidel' ); ?>
				</p>
			</div>
		</div>

		<?php
		// Browsers only. An agent's click reports back only when the link is
		// passed through unchanged, so its per-rank rate would be a floor on top
		// of a floor — and the question this table answers, whether the order of
		// results is right, is one the shop's own results page can settle.
		$ranks = Caidel_Analytics_Rollup::positions_for( $from, $to, 'browser' );

		if ( $ranks ) :
			?>
			<div class="caidel-card">
				<h2><?php esc_html_e( 'Which position in the results gets opened', 'caidel' ); ?></h2>
				<div class="caidel-card-body">
					<table class="widefat striped caidel-ranks">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Position', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Times shown', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Times opened', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Rate', 'caidel' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $ranks as $rank => $counts ) : ?>
							<tr>
								<td><strong><?php echo esc_html( number_format_i18n( $rank ) ); ?></strong></td>
								<td><?php echo esc_html( number_format_i18n( $counts['shown'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $counts['clicks'] ) ); ?></td>
								<td><?php echo esc_html( $this->rate( $counts['clicks'], $counts['shown'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<p class="caidel-helper-text">
						<?php esc_html_e( 'Visitors on your site only. Each row is a place in the result list, whatever product stood there: row 3 is how often a result list had a third product and how often that third product was opened. It answers whether the order is right, not which product wins — the Products tab does that. If a low position is opened as often as the first, the best match is not being put on top.', 'caidel' ); ?>
					</p>
				</div>
			</div>
		<?php endif; ?>

		<?php if ( $this->metric( $agent, 'queries' ) > 0 || $this->metric( $agent, 'tool_calls' ) > 0 ) : ?>
			<div class="caidel-card">
				<h2><?php esc_html_e( 'What AI agents did', 'caidel' ); ?></h2>
				<div class="caidel-card-body">
					<ul class="caidel-stats">
						<?php
						$this->render_stat(
							__( 'Questions asked', 'caidel' ),
							number_format_i18n( $this->metric( $agent, 'queries' ) ),
							__( 'Searches and advice requests an AI agent made on someone\'s behalf, rather than a visitor on your site.', 'caidel' )
						);

						$this->render_stat(
							__( 'Tools called', 'caidel' ),
							number_format_i18n( $this->metric( $agent, 'tool_calls' ) ),
							__( 'Including direct product lookups, which ask no question.', 'caidel' )
						);

						$this->render_stat(
							__( 'Products handed over', 'caidel' ),
							number_format_i18n( $this->metric( $agent, 'impressions' ) ),
							__( 'Products returned to an agent, which it may or may not have shown anyone.', 'caidel' )
						);
						?>
					</ul>

					<p class="caidel-helper-text">
						<?php esc_html_e( 'No baskets or orders here, on purpose. An agent answers its user in its own app — ChatGPT, Perplexity and the like — and a person who then buys usually reaches your shop later by another route, which cannot be tied back to the agent\'s question. Read these numbers as how much agents rely on your shop, not as how much they sell.', 'caidel' ); ?>
					</p>
				</div>
			</div>
		<?php endif; ?>

		<?php if ( $this->metric( $crawler, 'queries' ) > 0 || $this->metric( $crawler, 'tool_calls' ) > 0 ) : ?>
			<div class="caidel-card">
				<h2><?php esc_html_e( 'AI crawlers', 'caidel' ); ?></h2>
				<div class="caidel-card-body">
					<p class="caidel-mt-0">
						<?php
						printf(
							/* translators: 1: query count, 2: product count. */
							esc_html__( 'Indexing crawlers made %1$s requests and read %2$s products in this period. They never buy anything, so they are kept out of every rate above — but they are how your catalogue gets into an AI assistant\'s answers in the first place.', 'caidel' ),
							esc_html( number_format_i18n( $this->metric( $crawler, 'queries' ) + $this->metric( $crawler, 'tool_calls' ) ) ),
							esc_html( number_format_i18n( $this->metric( $crawler, 'impressions' ) ) )
						);
						?>
					</p>
				</div>
			</div>
		<?php endif; ?>

		<?php $this->render_product_highlights( $from, $to ); ?>
		<?php
	}

	/**
	 * The date range for a dashboard tab, in days.
	 *
	 * @return int
	 */
	private function overview_range() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Choosing a date range for a read-only screen.
		$days = isset( $_GET['range'] ) ? absint( $_GET['range'] ) : 30;

		return in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;
	}

	/**
	 * The period control: one slim bar at the top of the tab, not a card.
	 *
	 * It used to be a card of its own with a single select and a "Show
	 * results" button, which read as a panel that ought to do something and
	 * only ever reloaded the page. The period governs everything below it, so
	 * it sits above everything as a line, not beside it as a sibling, and
	 * applies as soon as it changes. The button stays for anyone without
	 * JavaScript.
	 *
	 * @param string $tab  Tab slug.
	 * @param int    $days Currently selected range.
	 * @param array  $keep Other query arguments to carry across the change.
	 */
	private function render_period_bar( $tab, $days, array $keep = array() ) {
		?>
		<form method="get" class="caidel-period-bar">
			<input type="hidden" name="page" value="caidel">
			<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
			<?php foreach ( $keep as $name => $value ) : ?>
				<?php if ( '' !== (string) $value ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
				<?php endif; ?>
			<?php endforeach; ?>
			<label>
				<?php esc_html_e( 'Showing', 'caidel' ); ?>
				<select name="range" class="caidel-autosubmit">
					<?php foreach ( array( 7, 30, 90 ) as $option ) : ?>
						<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $days, $option ); ?>>
							<?php
							printf(
								/* translators: %d: number of days. */
								esc_html__( 'the last %d days', 'caidel' ),
								(int) $option
							);
							?>
						</option>
					<?php endforeach; ?>
				</select>
			</label>
			<noscript><button type="submit" class="button"><?php esc_html_e( 'Show', 'caidel' ); ?></button></noscript>
		</form>
		<?php
	}

	/**
	 * The buttons every filter bar ends with.
	 *
	 * "Filter" named the mechanism. These name the outcome, which is what
	 * somebody is actually asking for when they press it.
	 *
	 * @param string $tab Tab slug, for the reset link.
	 */
	private function render_filter_actions( $tab ) {
		?>
		<div class="caidel-card-actions caidel-actions-left">
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Show results', 'caidel' ); ?></button>
			<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=caidel&tab=' . rawurlencode( $tab ) ) ); ?>"><?php esc_html_e( 'Reset', 'caidel' ); ?></a>
		</div>
		<?php
	}

	/**
	 * The Trends tab: what CAIDEL's copy of the events can say.
	 *
	 * The other tabs read the shop's own tables and always will. This one
	 * reads the copy the merchant chose to share, and shows the things a
	 * per-day rollup on shared hosting was never going to be asked for: a
	 * day-by-day series, the agents by name, the phrases typed most and the
	 * ones that found nothing. And one number the local side cannot know on
	 * its own — how complete the copy is against the shop's own count, which
	 * is the analytics half of the sync reconciliation.
	 */
	private function render_trends_tab() {
		$reason = Caidel_Analytics_Remote::unavailable_reason();

		if ( '' !== $reason ) {
			?>
			<div class="caidel-card caidel-mt-16">
				<div class="caidel-card-body">
					<p class="caidel-mt-0"><?php echo esc_html( $reason ); ?></p>
					<p class="caidel-helper-text">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=caidel-settings' ) ); ?>"><?php esc_html_e( 'Open Settings', 'caidel' ); ?></a>
					</p>
				</div>
			</div>
			<?php
			return;
		}

		$days   = $this->overview_range();
		$panels = Caidel_Analytics_Remote::panels( $days );

		$this->render_period_bar( 'trends', $days );

		if ( is_wp_error( $panels ) ) {
			?>
			<div class="caidel-card">
				<div class="caidel-card-body">
					<p class="caidel-mt-0 caidel-error"><?php echo esc_html( $panels->get_error_message() ); ?></p>
					<p class="caidel-helper-text"><?php esc_html_e( 'CAIDEL did not answer. The other tabs are unaffected; try this one again in a minute.', 'caidel' ); ?></p>
				</div>
			</div>
			<?php
			return;
		}

		$traffic  = isset( $panels['traffic'] ) ? (array) $panels['traffic'] : array();
		$overview = isset( $panels['overview'] ) ? (array) $panels['overview'] : array();
		$remote   = isset( $traffic['events'] ) ? (int) $traffic['events'] : 0;
		$local    = Caidel_Analytics_Remote::local_events( $panels['since'], $panels['until'] );
		$by_day   = isset( $traffic['byDay'] ) && is_array( $traffic['byDay'] ) ? $traffic['byDay'] : array();
		$agents   = isset( $traffic['byAgent'] ) && is_array( $traffic['byAgent'] ) ? $traffic['byAgent'] : array();
		$queries  = isset( $overview['queries'] ) && is_array( $overview['queries'] ) ? $overview['queries'] : array();
		$misses   = isset( $overview['zeroResults'] ) && is_array( $overview['zeroResults'] ) ? $overview['zeroResults'] : array();
		?>
		<div class="caidel-card">
			<h2><?php esc_html_e( 'Where this comes from', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<p class="caidel-mt-0">
					<?php
					printf(
						/* translators: 1: events at CAIDEL, 2: events recorded here, 3: when fetched. */
						esc_html__( 'CAIDEL holds %1$s of the %2$s events this shop recorded in the period, as of %3$s.', 'caidel' ),
						esc_html( number_format_i18n( $remote ) ),
						esc_html( number_format_i18n( $local ) ),
						esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $panels['fetched_at'] ), 'H:i' ) )
					);
					?>
				</p>
				<p class="caidel-helper-text">
					<?php
					if ( $local > $remote ) {
						esc_html_e( 'A small shortfall is the last hour still on its way. A large or growing one means sending is failing; Settings says since when.', 'caidel' );
					} else {
						esc_html_e( 'Totals only: nothing on this tab is an individual search or shopper.', 'caidel' );
					}
					?>
				</p>
			</div>
		</div>

		<?php if ( $by_day ) : ?>
			<div class="caidel-card">
				<h2><?php esc_html_e( 'Day by day', 'caidel' ); ?></h2>
				<div class="caidel-card-body">
					<table class="widefat striped caidel-trends">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Day', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Questions asked', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Found nothing', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Basket additions', 'caidel' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( array_reverse( $by_day ) as $row ) : ?>
							<tr>
								<td><?php echo esc_html( isset( $row['day'] ) ? (string) $row['day'] : '' ); ?></td>
								<td><?php echo esc_html( number_format_i18n( isset( $row['queries'] ) ? (int) $row['queries'] : 0 ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( isset( $row['noResults'] ) ? (int) $row['noResults'] : 0 ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( isset( $row['addToCart'] ) ? (int) $row['addToCart'] : 0 ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<p class="caidel-helper-text"><?php esc_html_e( 'Visitors and agents together; crawlers left out. Basket additions are the ones CAIDEL can connect to a question.', 'caidel' ); ?></p>
				</div>
			</div>
		<?php endif; ?>

		<?php if ( $agents ) : ?>
			<div class="caidel-card">
				<h2><?php esc_html_e( 'Agents and crawlers, by name', 'caidel' ); ?></h2>
				<div class="caidel-card-body">
					<table class="widefat striped caidel-trends">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Name', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Kind', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Events', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Visits', 'caidel' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $agents as $row ) : ?>
							<tr>
								<td><strong><?php echo esc_html( isset( $row['name'] ) ? (string) $row['name'] : '' ); ?></strong></td>
								<td><?php echo esc_html( isset( $row['kind'] ) ? (string) $row['kind'] : '' ); ?></td>
								<td><?php echo esc_html( number_format_i18n( isset( $row['events'] ) ? (int) $row['events'] : 0 ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( isset( $row['sessions'] ) ? (int) $row['sessions'] : 0 ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<p class="caidel-helper-text"><?php esc_html_e( 'Agents by the name they gave. A visit count exists only for agents that identify their visits; a crawler never does.', 'caidel' ); ?></p>
				</div>
			</div>
		<?php endif; ?>

		<?php
		foreach ( array(
			array(
				__( 'Asked most', 'caidel' ),
				$queries,
				sprintf(
					/* translators: %s: link to the Vocabulary screen. */
					esc_html__( 'The exact phrases, as typed, that visitors and agents used most. %s groups them by meaning.', 'caidel' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=caidel-vocabulary' ) ) . '">' . esc_html__( 'The Vocabulary screen', 'caidel' ) . '</a>'
				),
			),
			array( __( 'Found nothing', 'caidel' ), $misses, esc_html__( 'Phrases that returned no product. The first place to look for a word the shop does not use yet.', 'caidel' ) ),
		) as $panel ) :
			list( $title, $rows, $note ) = $panel;

			if ( ! $rows ) {
				continue;
			}
			?>
			<div class="caidel-card">
				<h2><?php echo esc_html( $title ); ?></h2>
				<div class="caidel-card-body">
					<table class="widefat striped caidel-trends">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Phrase', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Where', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Times', 'caidel' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( array_slice( $rows, 0, 15 ) as $row ) : ?>
							<tr>
								<td><?php echo esc_html( isset( $row['phrase'] ) ? (string) $row['phrase'] : '' ); ?></td>
								<td><?php echo esc_html( isset( $row['endpoint'] ) ? (string) $row['endpoint'] : '' ); ?></td>
								<td><?php echo esc_html( number_format_i18n( isset( $row['count'] ) ? (int) $row['count'] : 0 ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<p class="caidel-helper-text"><?php echo wp_kses( $note, array( 'a' => array( 'href' => array() ) ) ); ?></p>
				</div>
			</div>
		<?php endforeach; ?>

		<?php if ( ! $by_day && ! $agents && ! $queries && ! $misses ) : ?>
			<div class="caidel-card">
				<div class="caidel-card-body">
					<p class="caidel-mt-0"><?php esc_html_e( 'CAIDEL holds nothing for this period yet. Recent events arrive within the hour.', 'caidel' ); ?></p>
				</div>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * One labelled number with the sentence that keeps it honest.
	 *
	 * Every figure on this dashboard carries its own caveat rather than deferring
	 * to a footnote, because a footnote is read once and a number is read every
	 * week.
	 *
	 * @param string $label What it counts.
	 * @param string $value The number, already formatted.
	 * @param string $note  What it does and does not mean.
	 */
	private function render_stat( $label, $value, $note ) {
		?>
		<li class="caidel-stat">
			<span class="caidel-stat__value"><?php echo esc_html( $value ); ?></span>
			<span class="caidel-stat__label"><?php echo esc_html( $label ); ?></span>
			<span class="caidel-stat__note"><?php echo esc_html( $note ); ?></span>
		</li>
		<?php
	}

	/**
	 * The "How to read this" tab.
	 *
	 * Not a disclaimer in the legal sense and deliberately not written as one.
	 * The numbers on this dashboard carry genuinely different weights — some are
	 * captured on a WooCommerce hook and are simply true, and some are floors
	 * that can only understate — and a screen that presents both in the same
	 * typeface invites somebody to reprice their catalogue on the strength of a
	 * measurement that was only ever a lower bound.
	 *
	 * Sorted by how much weight a number can carry, because that is the order
	 * someone needs it in when they are looking at a figure and deciding whether
	 * to act on it.
	 */
	private function render_help_tab() {
		?>
		<div class="caidel-card caidel-mt-16">
			<h2><?php esc_html_e( 'Numbers you can act on', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<p class="caidel-mt-0"><?php esc_html_e( 'Recorded on your own server the moment the thing happens, so they are simply true.', 'caidel' ); ?></p>
				<ul class="caidel-facts">
					<li><strong><?php esc_html_e( 'Questions asked', 'caidel' ); ?></strong> — <?php esc_html_e( 'every search, advice request and chat message, with the words used.', 'caidel' ); ?></li>
					<li><strong><?php esc_html_e( 'Products shown', 'caidel' ); ?></strong> — <?php esc_html_e( 'what the shop answered with, and in what order.', 'caidel' ); ?></li>
					<li><strong><?php esc_html_e( 'Searches that found nothing', 'caidel' ); ?></strong> — <?php esc_html_e( 'listed in the Query Viewer; filter the Answer column for them.', 'caidel' ); ?></li>
					<li><strong><?php esc_html_e( 'Basket additions', 'caidel' ); ?></strong> — <?php esc_html_e( 'counted only when CAIDEL had just shown that product to that shopper.', 'caidel' ); ?></li>
				</ul>
			</div>
		</div>

		<div class="caidel-card">
			<h2><?php esc_html_e( 'Numbers that can only be too low', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<p class="caidel-mt-0"><?php esc_html_e( 'Real when they appear, and never the whole picture. If one of these looks small, read it as "at least this much", never "only this much".', 'caidel' ); ?></p>
				<?php $this->render_more( __( 'Orders and their value', 'caidel' ), __( 'Only orders CAIDEL can connect to a question are counted. One placed a fortnight after the search, or found again by another route, is not.', 'caidel' ) ); ?>
				<?php $this->render_more( __( 'Everything about AI agents', 'caidel' ), __( 'When ChatGPT, Perplexity or another assistant asks your shop something, CAIDEL sees the question and what it answered — those counts are exact. What CAIDEL does not see is the rest: the assistant shows the answer inside its own app, and a person who buys usually comes to your shop later by another route. So agent clicks, baskets and orders are missing or undercounted. Use agent numbers to see how much assistants rely on your shop and what they ask for; do not use them to judge whether agents sell.', 'caidel' ) ); ?>
				<?php $this->render_more( __( 'Answers with a click', 'caidel' ), __( 'A click counts when CAIDEL can see it: from the shop\'s own results, the advice panel and the chat. What an agent does with a link is usually out of sight, so agent rates read lower than the truth.', 'caidel' ) ); ?>
			</div>
		</div>

		<div class="caidel-card">
			<h2><?php esc_html_e( 'Counting rules that surprise people', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<ul class="caidel-facts">
					<li><strong><?php esc_html_e( 'Everything is counted per answer, never per person.', 'caidel' ); ?></strong> <?php esc_html_e( 'CAIDEL sets no cookie and never recognises a shopper, so someone who asks three times is three answers. "Led to a basket" is a share of the answers given, a far more demanding measure than total traffic.', 'caidel' ); ?></li>
					<li><strong><?php esc_html_e( 'The date range is about when the question was asked.', 'caidel' ); ?></strong> <?php esc_html_e( 'A basket addition or order is filed under the day of the question that led to it, not the day it happened. The link lasts while the shopper keeps the same basket, for up to seven days: asked on Monday, added to the basket, checked out on Wednesday — that order counts on Monday. Someone who leaves without adding it, comes back later and finds the product again is not linked at all.', 'caidel' ); ?></li>
					<li><strong><?php esc_html_e( 'Crawlers are separated, not deleted.', 'caidel' ); ?></strong> <?php esc_html_e( 'Indexing bots never buy, so they are kept out of every rate — and shown on their own, because being read by AI systems is how your catalogue reaches an assistant\'s answer at all.', 'caidel' ); ?></li>
					<li><strong><?php esc_html_e( 'Everything here is current.', 'caidel' ); ?></strong> <?php esc_html_e( 'Something you did on the shop a minute ago is already counted.', 'caidel' ); ?></li>
				</ul>
			</div>
		</div>

		<div class="caidel-card">
			<h2><?php esc_html_e( 'What is never recorded', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<p class="caidel-mt-0"><?php esc_html_e( 'No names, no email addresses, no customer records, no IP addresses, and nothing that identifies a shopper. A visit is a random identifier with no connection to a person, a user or an order. Everything on this dashboard can be answered without knowing who anybody is, so nothing about who they are is stored.', 'caidel' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * How often a product must have been shown before its rate means anything.
	 *
	 * Without a floor the "best converting" list is whatever was shown twice and
	 * bought once, which is a 50% rate and no information at all. The number is
	 * stated in the interface rather than applied silently, because a merchant
	 * who cannot see the threshold cannot tell an empty list from a broken one.
	 */
	const PRODUCT_MIN_SHOWN = 20;

	/**
	 * The Products tab: the same question as Overview, asked per product.
	 *
	 * Reads rollup rows that have been written since the analytics tables existed
	 * and were never displayed anywhere — `product_impression`,
	 * `product_add_to_cart` and `product_order`, one row per product per day.
	 *
	 * Every column here is about CAIDEL's own work: how often it put a product in
	 * front of somebody, and how often that landed. What the shop sells through
	 * its category pages is the merchant's own business and is deliberately not
	 * reported — `Rollup::products()` returns it, nothing displays it.
	 *
	 * Sorting and the keyword filter both run in PHP over the folded set rather
	 * than in SQL. The rate column is derived from two stored numbers and has no
	 * index to sort by, and the rows are already in memory to be rendered.
	 */
	private function render_products_tab() {
		Caidel_Analytics_Rollup::ensure_fresh();

		$days     = $this->overview_range();
		$from     = gmdate( 'Y-m-d', time() - ( ( $days - 1 ) * DAY_IN_SECONDS ) );
		$to       = gmdate( 'Y-m-d' );
		$endpoint = $this->products_endpoint_filter();
		$products = Caidel_Analytics_Rollup::products( $from, $to, $endpoint );
		$sort     = $this->products_sort();

		$this->render_period_bar(
			'products',
			$days,
			array(
				'endpoint' => $endpoint,
				'q'        => $this->products_keyword_filter(),
				'orderby'  => $sort['by'],
				'order'    => $sort['order'],
			)
		);
		?>
		<div class="caidel-card">
			<h2><?php esc_html_e( 'Every product CAIDEL has shown', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<?php // The narrowing belongs to the table, so it lives in the table's card rather than in a panel of its own. ?>
				<form method="get" class="caidel-table-filter">
					<input type="hidden" name="page" value="caidel">
					<input type="hidden" name="tab" value="products">
					<input type="hidden" name="range" value="<?php echo esc_attr( $days ); ?>">
					<?php // Narrowing the list should not silently reorder it. ?>
					<input type="hidden" name="orderby" value="<?php echo esc_attr( $sort['by'] ); ?>">
					<input type="hidden" name="order" value="<?php echo esc_attr( $sort['order'] ); ?>">

					<label>
						<?php esc_html_e( 'Shown by', 'caidel' ); ?>
						<select name="endpoint" class="caidel-autosubmit">
							<option value=""><?php esc_html_e( 'Anything', 'caidel' ); ?></option>
							<?php foreach ( Caidel_Analytics_Recorder::ENDPOINT_SURFACE as $key => $surface ) : ?>
								<?php if ( 'none' === $surface ) : ?>
									<?php continue; ?>
								<?php endif; ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $endpoint, $key ); ?>><?php echo esc_html( $this->endpoint_label( $key ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label>
						<?php esc_html_e( 'Product name contains', 'caidel' ); ?>
						<input type="search" name="q" value="<?php echo esc_attr( $this->products_keyword_filter() ); ?>">
					</label>
					<button type="submit" class="button"><?php esc_html_e( 'Apply', 'caidel' ); ?></button>
				</form>
				<p class="caidel-helper-text">
					<?php esc_html_e( 'Narrowing to advice answers asks a different question: which products the written recommendations reach for, rather than which ones search matches.', 'caidel' ); ?>
				</p>

				<?php if ( ! $products ) : ?>
					<p><?php esc_html_e( 'No products have been shown in this period.', 'caidel' ); ?></p>
				</div>
			</div>
					<?php
					return;
		endif;

				$names    = $this->product_name_map( array_keys( $products ) );
				$keyword  = $this->products_keyword_filter();
				$products = $this->filter_products_by_keyword( $products, $names, $keyword );
				$products = $this->sort_products( $products, $names, $sort['by'], $sort['order'] );
				$columns  = array(
					'name'    => __( 'Product', 'caidel' ),
					'shown'   => __( 'Shown', 'caidel' ),
					'basket'  => __( 'Into basket', 'caidel' ),
					'rate'    => __( 'Rate', 'caidel' ),
					'ordered' => __( 'Ordered', 'caidel' ),
				);
				?>
				<?php if ( ! $products ) : ?>
					<p>
						<?php
						printf(
							/* translators: %s: the words typed into the product filter. */
							esc_html__( 'No product shown in this period matches “%s”.', 'caidel' ),
							esc_html( $keyword )
						);
						?>
					</p>
				<?php else : ?>
					<div class="caidel-viewer-scroll">
						<table class="widefat striped caidel-viewer-table">
							<thead>
								<tr>
									<?php foreach ( $columns as $key => $label ) : ?>
										<?php $this->render_sortable_header( $key, $label, $sort ); ?>
									<?php endforeach; ?>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $products as $product_id => $stats ) : ?>
								<tr>
									<td>
										<strong><?php echo esc_html( isset( $names[ $product_id ] ) ? $names[ $product_id ] : sprintf( '#%d', $product_id ) ); ?></strong>
										<br>
										<a class="caidel-helper-text" href="<?php echo esc_url( admin_url( 'admin.php?page=caidel&tab=data&product_id=' . (int) $product_id ) ); ?>"><?php esc_html_e( 'which questions showed it', 'caidel' ); ?></a>
									</td>
									<td><?php echo esc_html( number_format_i18n( $stats['shown'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $stats['basket'] ) ); ?></td>
									<td><?php echo esc_html( $this->rate( $stats['basket'], $stats['shown'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( $stats['ordered'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>

					<p class="caidel-helper-text">
						<?php esc_html_e( '"Into basket" counts additions that followed CAIDEL showing that product to that shopper, so the rate reads "when we recommended this, how often did it land". Orders are a floor.', 'caidel' ); ?>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Columns the Products table can be ordered by, and how each one is read.
	 *
	 * `rate` is derived rather than stored, which is the reason this sorts in PHP
	 * rather than in SQL: the rollup holds the two parts, and dividing them in the
	 * query would mean either storing a ratio — unaggregatable across days — or a
	 * sort expression the index cannot help with anyway. The set is already in
	 * memory to be rendered.
	 *
	 * @return array Column key => callable returning its sort value.
	 */
	private function product_sort_values() {
		return array(
			'shown'   => function ( $stats ) {
				return (int) $stats['shown']; },
			'basket'  => function ( $stats ) {
				return (int) $stats['basket']; },
			'ordered' => function ( $stats ) {
				return (int) $stats['ordered']; },
			'rate'    => function ( $stats ) {
				return $stats['shown'] > 0 ? $stats['basket'] / $stats['shown'] : 0; },
		);
	}

	/**
	 * The requested sort, checked against the closed list.
	 *
	 * @return array `by` and `order`.
	 */
	private function products_sort() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Ordering a read-only screen.
		$by    = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'shown';
		$order = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'name' !== $by && ! isset( $this->product_sort_values()[ $by ] ) ) {
			$by = 'shown';
		}

		if ( 'asc' !== $order && 'desc' !== $order ) {
			// Counts are most useful largest-first; a name is not.
			$order = 'name' === $by ? 'asc' : 'desc';
		}

		return array(
			'by'    => $by,
			'order' => $order,
		);
	}

	/**
	 * Order the table.
	 *
	 * @param array  $products Product id => stats.
	 * @param array  $names    Product id => name.
	 * @param string $by       Column key.
	 * @param string $order    `asc` or `desc`.
	 * @return array
	 */
	private function sort_products( array $products, array $names, $by, $order ) {
		$direction = 'asc' === $order ? 1 : -1;

		if ( 'name' === $by ) {
			uksort(
				$products,
				function ( $left, $right ) use ( $names, $direction ) {
					$a = isset( $names[ $left ] ) ? $names[ $left ] : '#' . $left;
					$b = isset( $names[ $right ] ) ? $names[ $right ] : '#' . $right;

					return $direction * strcasecmp( $a, $b );
				}
			);

			return $products;
		}

		$value = $this->product_sort_values()[ $by ];

		uasort(
			$products,
			function ( $a, $b ) use ( $value, $direction ) {
				$left  = $value( $a );
				$right = $value( $b );

				if ( $left === $right ) {
					// A tie on rate is common — two products both at 0% — so fall
					// back to how often each was shown rather than to array order,
					// which would shuffle on every page load.
					return $b['shown'] - $a['shown'];
				}

				return $direction * ( $left < $right ? -1 : 1 );
			}
		);

		return $products;
	}

	/**
	 * A column header that sorts when clicked.
	 *
	 * Uses core's `sortable`/`sorted` classes so it behaves and looks like every
	 * other list table in wp-admin, rather than teaching a merchant a second
	 * convention on one screen.
	 *
	 * @param string $key   Column key.
	 * @param string $label Column heading.
	 * @param array  $sort  Current `by` and `order`.
	 */
	private function render_sortable_header( $key, $label, array $sort ) {
		$is_current = $key === $sort['by'];

		// Clicking the column you are already sorted by reverses it; clicking a
		// new one starts from that column's own natural direction.
		if ( $is_current ) {
			$next = 'asc' === $sort['order'] ? 'desc' : 'asc';
		} else {
			$next = 'name' === $key ? 'asc' : 'desc';
		}

		$url = $this->products_url(
			array(
				'orderby' => $key,
				'order'   => $next,
			)
		);
		?>
		<th scope="col" class="manage-column sortable <?php echo esc_attr( $is_current ? $sort['order'] : ( 'name' === $key ? 'desc' : 'asc' ) ); ?>">
			<a href="<?php echo esc_url( $url ); ?>">
				<span><?php echo esc_html( $label ); ?></span>
				<span class="sorting-indicator"></span>
			</a>
		</th>
		<?php
	}

	/**
	 * A Products tab URL keeping the current filters.
	 *
	 * @param array $overrides Arguments to set or replace.
	 * @return string
	 */
	private function products_url( array $overrides = array() ) {
		$args = array_merge(
			array(
				'page'     => 'caidel',
				'tab'      => 'products',
				'range'    => $this->overview_range(),
				'endpoint' => $this->products_endpoint_filter(),
				'q'        => $this->products_keyword_filter(),
			),
			$overrides
		);

		return add_query_arg( array_map( 'rawurlencode', array_filter( $args, 'strlen' ) ), admin_url( 'admin.php' ) );
	}

	/**
	 * The words typed into the product filter.
	 *
	 * @return string
	 */
	private function products_keyword_filter() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Filtering a read-only screen.
		return isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
	}

	/**
	 * Narrow the table to products whose name matches.
	 *
	 * Matched against the names already fetched for rendering rather than through
	 * a product query, so the filter costs nothing and cannot disagree with what
	 * the table is about to show.
	 *
	 * @param array  $products Product id => stats.
	 * @param array  $names    Product id => name.
	 * @param string $keyword  Words to match.
	 * @return array
	 */
	private function filter_products_by_keyword( array $products, array $names, $keyword ) {
		$keyword = trim( $keyword );

		if ( '' === $keyword ) {
			return $products;
		}

		$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $keyword ) : strtolower( $keyword );
		$found  = array();

		foreach ( $products as $product_id => $stats ) {
			$name = isset( $names[ $product_id ] ) ? $names[ $product_id ] : '';
			$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : strtolower( $name );

			if ( '' !== $name && false !== strpos( $name, $needle ) ) {
				$found[ $product_id ] = $stats;
			}
		}

		return $found;
	}

	/**
	 * The two lists worth acting on, for the Overview.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 */
	private function render_product_highlights( $from, $to ) {
		$products = Caidel_Analytics_Rollup::products( $from, $to );
		$eligible = array();

		foreach ( $products as $product_id => $stats ) {
			if ( $stats['shown'] >= self::PRODUCT_MIN_SHOWN ) {
				$eligible[ $product_id ] = $stats;
			}
		}

		if ( ! $eligible ) {
			return;
		}

		$names   = $this->product_name_map( array_keys( $eligible ) );
		$best    = array();
		$ignored = array();

		foreach ( $eligible as $product_id => $stats ) {
			// A zero numerator is not a low rate, it is the other list. Leaving
			// these in "working hardest" would rank never-once-wanted products
			// alongside the shop's best, all tied at nothing.
			if ( $stats['basket'] > 0 ) {
				$best[ $product_id ] = $stats;
			} else {
				$ignored[ $product_id ] = $stats;
			}
		}

		uasort(
			$best,
			function ( $a, $b ) {
				$left  = $a['basket'] / $a['shown'];
				$right = $b['basket'] / $b['shown'];

				if ( $left === $right ) {
					return $b['shown'] - $a['shown'];
				}

				return $left < $right ? 1 : -1;
			}
		);

		uasort(
			$ignored,
			function ( $a, $b ) {
				return $b['shown'] - $a['shown'];
			}
		);
		?>
		<div class="caidel-card">
			<h2><?php esc_html_e( 'Products worth a look', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<p class="caidel-helper-text caidel-mt-0">
					<?php
					printf(
						/* translators: %s: minimum number of times shown. */
						esc_html__( 'Only products CAIDEL has shown at least %s times, so that a rate means something. Two separate lists: the first ranks products that did reach a basket by how often; the second holds the ones that never did at all, most shown first — the place to check a photo, a price or a description.', 'caidel' ),
						esc_html( number_format_i18n( self::PRODUCT_MIN_SHOWN ) )
					);
					?>
				</p>

				<div class="caidel-highlights">
					<div>
						<h4><?php esc_html_e( 'Best at reaching the basket', 'caidel' ); ?></h4>
						<?php $this->render_highlight_list( array_slice( $best, 0, 5, true ), $names, __( 'Nothing shown this often has reached a basket yet.', 'caidel' ) ); ?>
					</div>
					<div>
						<h4><?php esc_html_e( 'Shown often, never added to a basket', 'caidel' ); ?></h4>
						<?php $this->render_highlight_list( array_slice( $ignored, 0, 5, true ), $names, __( 'Everything shown this often has gone into a basket at least once.', 'caidel' ) ); ?>
					</div>
				</div>

				<p class="caidel-helper-text">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=caidel&tab=products' ) ); ?>"><?php esc_html_e( 'See every product', 'caidel' ); ?></a>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * One of the two highlight lists.
	 *
	 * @param array  $products Product id => stats.
	 * @param array  $names    Product id => name.
	 * @param string $fallback What to say when the list is empty.
	 */
	private function render_highlight_list( array $products, array $names, $fallback ) {
		if ( ! $products ) {
			echo '<p class="caidel-helper-text">' . esc_html( $fallback ) . '</p>';

			return;
		}

		echo '<ol class="caidel-panel__products">';

		foreach ( $products as $product_id => $stats ) {
			printf(
				'<li><a href="%1$s">%2$s</a> <span class="caidel-helper-text">%3$s</span></li>',
				esc_url( admin_url( 'admin.php?page=caidel&tab=data&product_id=' . (int) $product_id ) ),
				esc_html( isset( $names[ $product_id ] ) ? $names[ $product_id ] : sprintf( '#%d', $product_id ) ),
				esc_html(
					sprintf(
						/* translators: 1: basket rate, 2: how many times shown. */
						__( '%1$s of %2$s shown', 'caidel' ),
						$this->rate( $stats['basket'], $stats['shown'] ),
						number_format_i18n( $stats['shown'] )
					)
				)
			);
		}

		echo '</ol>';
	}

	/**
	 * Names for a set of product ids, in one query.
	 *
	 * @param array $ids Product ids.
	 * @return array Product id => name.
	 */
	private function product_name_map( array $ids ) {
		$ids = array_filter( array_map( 'absint', $ids ) );

		if ( ! $ids || ! function_exists( 'wc_get_products' ) ) {
			return array();
		}

		$products = wc_get_products(
			array(
				'include' => $ids,
				'limit'   => -1,
				'status'  => 'any',
			)
		);

		$names = array();

		foreach ( (array) $products as $product ) {
			$names[ $product->get_id() ] = $product->get_name();
		}

		return $names;
	}

	/**
	 * The endpoint filter on the Products tab, checked against the closed list.
	 *
	 * @return string
	 */
	private function products_endpoint_filter() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Filtering a read-only screen.
		$endpoint = isset( $_GET['endpoint'] ) ? sanitize_text_field( wp_unslash( $_GET['endpoint'] ) ) : '';

		return isset( Caidel_Analytics_Recorder::ENDPOINT_SURFACE[ $endpoint ] ) ? $endpoint : '';
	}

	/**
	 * The Query Viewer tab: one row per question the shop was asked.
	 *
	 * The first version of this screen showed one row per recorded event, which
	 * was accurate and unreadable — a single search filled six rows with hex ids
	 * while the thing a merchant wanted to know, "what did somebody ask and what
	 * came of it", was spread across all of them. So a row is now an interaction,
	 * with its events folded in and available on demand.
	 */
	private function render_data_viewer_tab() {
		$filters = $this->data_viewer_filters_from_request();
		$result  = Caidel_Analytics_Explorer::queries( $filters );
		?>
		<div class="caidel-card caidel-mt-16">
			<div class="caidel-card-body">
				<form method="get" class="caidel-viewer-filters">
					<input type="hidden" name="page" value="caidel">
					<input type="hidden" name="tab" value="data">

					<div class="caidel-viewer-filter-grid">
						<label>
							<?php esc_html_e( 'Asked from', 'caidel' ); ?>
							<input type="datetime-local" name="since" value="<?php echo esc_attr( $filters['since_local'] ); ?>">
						</label>
						<label>
							<?php esc_html_e( 'Asked until', 'caidel' ); ?>
							<?php // Empty means "up to now, each time Show results is pressed"; the word sits in the field so the merchant reads it there. ?>
							<span class="caidel-datetime<?php echo '' === $filters['until_local'] ? ' is-empty' : ''; ?>">
								<input type="datetime-local" name="until" value="<?php echo esc_attr( $filters['until_local'] ); ?>" title="<?php esc_attr_e( 'Empty means up to now, each time you press Show results.', 'caidel' ); ?>">
								<span class="caidel-datetime__now" aria-hidden="true"><?php esc_html_e( 'Now', 'caidel' ); ?></span>
								<button type="button" class="button-link caidel-viewer-now" title="<?php esc_attr_e( 'Back to now', 'caidel' ); ?>">&times;</button>
							</span>
						</label>
						<label>
							<?php esc_html_e( 'Asked through', 'caidel' ); ?>
							<select name="surface">
								<option value=""><?php esc_html_e( 'Anywhere', 'caidel' ); ?></option>
								<?php
								// Where the question arrived, not who asked it: the
								// Visitor filter beside it is the who. An agent can
								// also read the shop's own pages, which lands here
								// as "Your site" and there as "AI agent".
								foreach ( array(
									'on_site' => __( 'Your site', 'caidel' ),
									'api'     => __( 'The agent connection (API)', 'caidel' ),
								) as $value => $label ) :
									?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $filters['surface'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label>
							<?php esc_html_e( 'Entry point', 'caidel' ); ?>
							<select name="endpoint">
								<option value=""><?php esc_html_e( 'All', 'caidel' ); ?></option>
								<optgroup label="<?php esc_attr_e( 'On the shop', 'caidel' ); ?>">
									<?php foreach ( Caidel_Analytics_Recorder::ENDPOINT_SURFACE as $endpoint => $surface ) : ?>
										<?php
										if ( 'on_site' !== $surface ) {
											continue; }
										?>
										<option value="<?php echo esc_attr( $endpoint ); ?>" <?php selected( $filters['endpoint'], $endpoint ); ?>><?php echo esc_html( $this->endpoint_label( $endpoint ) ); ?></option>
									<?php endforeach; ?>
								</optgroup>
								<optgroup label="<?php esc_attr_e( 'Agent connection (API)', 'caidel' ); ?>">
									<?php foreach ( Caidel_Analytics_Recorder::ENDPOINT_SURFACE as $endpoint => $surface ) : ?>
										<?php
										if ( 'api' !== $surface ) {
											continue; }
										?>
										<option value="<?php echo esc_attr( $endpoint ); ?>" <?php selected( $filters['endpoint'], $endpoint ); ?>><?php echo esc_html( $this->endpoint_label( $endpoint ) ); ?></option>
									<?php endforeach; ?>
								</optgroup>
							</select>
						</label>
						<label>
							<?php esc_html_e( 'Visitor', 'caidel' ); ?>
							<select name="visitor">
								<option value=""><?php esc_html_e( 'Anyone', 'caidel' ); ?></option>
								<?php
								foreach ( array(
									'browser' => __( 'Visitor on your site', 'caidel' ),
									'agent'   => __( 'AI agent', 'caidel' ),
									'crawler' => __( 'Crawler', 'caidel' ),
								) as $value => $label ) :
									?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $filters['visitor'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label>
							<?php esc_html_e( 'Which one', 'caidel' ); ?>
							<select name="visitor_name">
								<option value=""><?php esc_html_e( 'Any', 'caidel' ); ?></option>
								<?php foreach ( Caidel_Analytics_Explorer::visitor_names() as $name ) : ?>
									<option value="<?php echo esc_attr( $name ); ?>" <?php selected( $filters['visitor_name'], $name ); ?>><?php echo esc_html( $name ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label>
							<?php esc_html_e( 'Product', 'caidel' ); ?>
							<select name="product_id">
								<option value=""><?php esc_html_e( 'Any', 'caidel' ); ?></option>
								<?php foreach ( $this->products_seen_options( $filters['product_id'] ) as $product_id => $label ) : ?>
									<option value="<?php echo esc_attr( $product_id ); ?>" <?php selected( $filters['product_id'], $product_id ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label>
							<?php esc_html_e( 'Contains', 'caidel' ); ?>
							<input type="text" name="q" value="<?php echo esc_attr( $filters['q'] ); ?>" placeholder="<?php esc_attr_e( 'words in the question', 'caidel' ); ?>">
						</label>
					</div>

					<?php $this->render_filter_actions( 'data' ); ?>

					<p class="caidel-helper-text">
						<?php
						printf(
							/* translators: %s: the site's timezone, e.g. Europe/Amsterdam. */
							esc_html__( 'Times are your shop\'s own (%s). The date range is about when the question was asked — an order placed days later still belongs to the row for the question that led to it.', 'caidel' ),
							esc_html( wp_timezone_string() )
						);
						?>
					</p>
				</form>
			</div>
		</div>

		<div class="caidel-card">
			<div class="caidel-card-body">
				<p class="caidel-helper-text caidel-mt-0">
					<?php
					printf(
						/* translators: 1: first row number, 2: last row number, 3: total matching rows. */
						esc_html__( 'Questions %1$s–%2$s of %3$s.', 'caidel' ),
						esc_html( number_format_i18n( $result['total'] ? ( ( $result['page'] - 1 ) * Caidel_Analytics_Explorer::PER_PAGE + 1 ) : 0 ) ),
						esc_html( number_format_i18n( min( $result['total'], $result['page'] * Caidel_Analytics_Explorer::PER_PAGE ) ) ),
						esc_html( number_format_i18n( $result['total'] ) )
					);
					?>
				</p>

				<?php if ( empty( $result['rows'] ) ) : ?>
					<p class="caidel-helper-text"><?php esc_html_e( 'Nothing was asked in this period.', 'caidel' ); ?></p>
				<?php else : ?>
					<div class="caidel-viewer-scroll">
						<table class="widefat striped caidel-viewer-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'When', 'caidel' ); ?></th>
									<th><?php esc_html_e( 'Visitor', 'caidel' ); ?></th>
									<th><?php esc_html_e( 'Which one', 'caidel' ); ?></th>
									<th><?php esc_html_e( 'Entry point', 'caidel' ); ?></th>
									<th><?php esc_html_e( 'Question', 'caidel' ); ?></th>
									<th><?php esc_html_e( 'Narrowed by', 'caidel' ); ?></th>
									<th><?php esc_html_e( 'Answer', 'caidel' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php
							$names = $this->product_names( $result['rows'] );

							foreach ( $result['rows'] as $index => $row ) :
								$panel_id = 'caidel-answer-' . (int) $index;
								?>
								<tr>
									<td class="caidel-nowrap"><?php echo esc_html( $this->local_time( $row['occurred_at'] ) ); ?></td>
									<td><?php echo esc_html( $this->visitor_label( $row['visitor'] ) ); ?></td>
									<td>
										<?php if ( '' !== $row['visitor_name'] ) : ?>
											<a href="<?php echo esc_url( $this->data_viewer_url( array( 'visitor_name' => $row['visitor_name'] ) ) ); ?>"><?php echo esc_html( $row['visitor_name'] ); ?></a>
										<?php else : ?>
											<span class="caidel-helper-text">—</span>
										<?php endif; ?>
									</td>
									<td><?php echo esc_html( $this->endpoint_label( $row['endpoint'] ) ); ?></td>
									<td>
										<?php echo '' !== $row['query'] ? esc_html( $row['query'] ) : '<span class="caidel-helper-text">—</span>'; ?>
										<?php if ( 'knowledge' === $row['kind'] ) : ?>
											<span class="caidel-helper-text"><?php esc_html_e( '(about the shop)', 'caidel' ); ?></span>
										<?php endif; ?>
									</td>
									<td class="caidel-helper-text"><?php echo esc_html( $this->filters_label( $row ) ); ?></td>
									<td>
										<?php $this->render_answer_cell( $row, $panel_id ); ?>
										<?php if ( $this->has_answer_detail( $row ) ) : ?>
											<div class="caidel-answer-detail" id="<?php echo esc_attr( $panel_id ); ?>" hidden>
												<?php $this->render_answer_detail( $row, $names ); ?>
											</div>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>

					<div class="caidel-card-actions caidel-actions-left">
						<?php if ( $result['page'] > 1 ) : ?>
							<a class="button" href="<?php echo esc_url( $this->data_viewer_url( array( 'viewer_page' => $result['page'] - 1 ) ) ); ?>"><?php esc_html_e( '← Newer', 'caidel' ); ?></a>
						<?php endif; ?>
						<?php if ( $result['page'] < $result['pages'] ) : ?>
							<a class="button" href="<?php echo esc_url( $this->data_viewer_url( array( 'viewer_page' => $result['page'] + 1 ) ) ); ?>"><?php esc_html_e( 'Older →', 'caidel' ); ?></a>
						<?php endif; ?>
						<span class="caidel-helper-text">
							<?php
							printf(
								/* translators: 1: current page, 2: total pages. */
								esc_html__( 'Page %1$s of %2$s', 'caidel' ),
								esc_html( number_format_i18n( $result['page'] ) ),
								esc_html( number_format_i18n( $result['pages'] ) )
							);
							?>
						</span>
					</div>
				<?php endif; ?>
			</div>
		</div>

		<div class="caidel-panel" id="caidel-answer-panel" hidden>
			<div class="caidel-panel__header">
				<strong class="caidel-panel__title"><?php esc_html_e( 'What the shop answered', 'caidel' ); ?></strong>
				<button type="button" class="button-link caidel-panel__close" aria-label="<?php esc_attr_e( 'Close', 'caidel' ); ?>">&times;</button>
			</div>
			<div class="caidel-panel__body"></div>
		</div>
		<?php
	}

	/**
	 * Names for every product on this page, in one query.
	 *
	 * The cell used to call wc_get_product() per product per row, which on a full
	 * page of fifty answers is a few hundred round trips to render one screen.
	 * `include` takes the lot at once and warms the same caches.
	 *
	 * @param array $rows Folded query rows.
	 * @return array Product id => name.
	 */
	private function product_names( array $rows ) {
		$ids = array();

		foreach ( $rows as $row ) {
			foreach ( (array) $row['products'] as $product_id ) {
				$ids[ (int) $product_id ] = true;
			}

			foreach ( (array) $row['events'] as $event ) {
				if ( ! empty( $event['product_id'] ) ) {
					$ids[ (int) $event['product_id'] ] = true;
				}
			}
		}

		return $this->product_name_map( array_keys( $ids ) );
	}

	/**
	 * What the shop answered with, as a cell.
	 *
	 * Deliberately a count and a way in, not a list. Three names and "+4 more"
	 * fitted the column without being readable and without being complete, which
	 * is the worst of both: too little to judge the answer by, too much to scan
	 * past. The names are in the panel, where there is room for all of them.
	 *
	 * @param array  $row      A folded query row.
	 * @param string $panel_id Id of the detail block this cell opens.
	 */
	private function render_answer_cell( array $row, $panel_id ) {
		if ( $row['unavailable'] ) {
			esc_html_e( 'Service unavailable', 'caidel' );
		} elseif ( null === $row['count'] ) {
			echo '<span class="caidel-helper-text">' . esc_html__( 'no answer recorded', 'caidel' ) . '</span>';
		} elseif ( is_array( $row['answer'] ) ) {
			$sources = isset( $row['answer']['sources'] ) ? (array) $row['answer']['sources'] : array();

			if ( $sources ) {
				printf(
					/* translators: %s: how many pages the answer drew on. */
					esc_html( _n( '%s page', '%s pages', count( $sources ), 'caidel' ) ),
					esc_html( number_format_i18n( count( $sources ) ) )
				);
			} else {
				echo '<strong>' . esc_html__( 'Nothing found', 'caidel' ) . '</strong>';
			}
		} elseif ( $row['products'] ) {
			printf(
				/* translators: %s: how many products were answered with. */
				esc_html( _n( '%s product', '%s products', count( $row['products'] ), 'caidel' ) ),
				esc_html( number_format_i18n( count( $row['products'] ) ) )
			);
		} else {
			echo '<strong>' . esc_html__( 'Nothing found', 'caidel' ) . '</strong>';
		}

		// Only when the panel would have something in it: a row that found nothing
		// has nothing to show there that the table does not already say.
		if ( $this->has_answer_detail( $row ) ) {
			printf(
				' <button type="button" class="button-link caidel-answer-view" data-detail="%s">%s</button>',
				esc_attr( $panel_id ),
				esc_html__( 'view', 'caidel' )
			);
		}

		if ( $row['fallback'] ) {
			echo '<br><span class="caidel-helper-text">' . esc_html__( 'products only, no written answer', 'caidel' ) . '</span>';
		}
	}

	/**
	 * Whether a row's panel would have anything in it.
	 *
	 * @param array $row A folded query row.
	 * @return bool
	 */
	private function has_answer_detail( array $row ) {
		return ! empty( $row['products'] ) || is_array( $row['answer'] );
	}

	/**
	 * Everything behind one answer, for the side panel.
	 *
	 * Rendered into the page rather than fetched: the rows are already in memory
	 * from Explorer::queries(), so an AJAX round trip would re-run the same
	 * queries to learn what this request already knows. It also keeps every piece
	 * of escaping in PHP, next to the value being escaped.
	 *
	 * @param array $row   A folded query row.
	 * @param array $names Product id => name, from product_names().
	 */
	private function render_answer_detail( array $row, array $names ) {
		echo '<p class="caidel-helper-text">' . esc_html( $this->local_time( $row['occurred_at'] ) ) . ' · ' . esc_html( $this->endpoint_label( $row['endpoint'] ) ) . '</p>';

		if ( '' !== $row['query'] ) {
			echo '<p><strong>' . esc_html( $row['query'] ) . '</strong></p>';
		}

		$narrowed = $this->filters_label( $row );

		if ( '—' !== $narrowed ) {
			echo '<p class="caidel-helper-text">' . esc_html__( 'Narrowed by', 'caidel' ) . ' ' . esc_html( $narrowed ) . '</p>';
		}

		if ( is_array( $row['answer'] ) ) {
			$this->render_knowledge_answer( $row['answer'] );
		}

		$did = $this->product_outcomes( $row );

		if ( $row['products'] ) {
			echo '<h4>' . esc_html__( 'What the shopper was shown, in order', 'caidel' ) . '</h4>';
			echo '<ol class="caidel-panel__products">';

			foreach ( $row['products'] as $product_id ) {
				$product_id = (int) $product_id;
				$name       = isset( $names[ $product_id ] ) ? $names[ $product_id ] : sprintf( '#%d', $product_id );

				printf(
					'<li><a href="%s">%s</a> <a class="caidel-helper-text" href="%s">%s</a>%s</li>',
					esc_url( $this->data_viewer_url( array( 'product_id' => $product_id ) ) ),
					esc_html( $name ),
					esc_url( (string) get_permalink( $product_id ) ),
					esc_html__( 'open', 'caidel' ),
					isset( $did[ $product_id ] )
						? ' <strong class="caidel-panel__did">' . esc_html( $did[ $product_id ] ) . '</strong>'
						: ''
				);
			}

			echo '</ol>';
		}

		echo '<h4>' . esc_html__( 'What happened next', 'caidel' ) . '</h4>';
		echo '<p class="caidel-panel__outcome">' . esc_html( $this->outcome_sentence( $row, $did ) ) . '</p>';
	}

	/**
	 * What the shopper did to each product, keyed by product.
	 *
	 * The two signals captured server-side on a WooCommerce hook, which do not
	 * depend on a link surviving its journey and are therefore true whenever they
	 * appear — and, below them, the click, which does depend on the link and is
	 * a floor for that reason. It was excluded while no click was being recorded
	 * at all (known-issues.md #4); now that the shop's own results carry the tag
	 * it is the one outcome an agent's answer can report back, so it earns its
	 * label. The furthest thing that happened wins: a product that was opened
	 * and then basketed says "added to basket".
	 *
	 * Impressions are not in here either. An impression is the shop showing a
	 * product, which the ordered list above already says once; repeating it per
	 * product would mark every row "shown" and mean nothing.
	 *
	 * @param array $row A folded query row.
	 * @return array Product id => label for the furthest thing that happened.
	 */
	private function product_outcomes( array $row ) {
		$rank = array(
			'click'       => 1,
			'add_to_cart' => 2,
			'order'       => 3,
		);

		$labels = array(
			'click'       => __( 'opened', 'caidel' ),
			'add_to_cart' => __( 'added to basket', 'caidel' ),
			'order'       => __( 'ordered', 'caidel' ),
		);

		$best = array();
		$did  = array();

		foreach ( (array) $row['events'] as $event ) {
			$name = isset( $event['event'] ) ? (string) $event['event'] : '';

			if ( ! isset( $rank[ $name ] ) || empty( $event['product_id'] ) ) {
				continue;
			}

			$product_id = (int) $event['product_id'];

			if ( isset( $best[ $product_id ] ) && $best[ $product_id ] >= $rank[ $name ] ) {
				continue;
			}

			$best[ $product_id ] = $rank[ $name ];
			$did[ $product_id ]  = $labels[ $name ];
		}

		return $did;
	}

	/**
	 * One line on what became of this answer.
	 *
	 * Two different kinds of statement, and the distinction is the whole point.
	 * On the shop, a basket addition is captured server-side on a WooCommerce
	 * hook, so what is here is true — it is a floor, not a total. For an agent
	 * the only thing that can report back is a click on a link passed through
	 * unchanged, so when nothing did, the line says "not seen" instead of
	 * reporting a zero: an empty result and an untaken measurement look
	 * identical, and only one of them is evidence about the answer.
	 *
	 * Kept to a single sentence deliberately. Even with clicks recorded this is
	 * a thin signal — a link that lost its tag reports nothing — and giving a
	 * thin signal a large box on the screen tells a merchant it deserves more
	 * weight than it can carry.
	 *
	 * @param array $row A folded query row.
	 * @param array $did Product id => outcome label.
	 * @return string
	 */
	private function outcome_sentence( array $row, array $did ) {
		if ( 'api' === $row['surface'] && ! $did ) {
			return __( 'Nothing came back from this answer. That is normal for an agent: its user reads the answer in the agent\'s own app, and whatever they do next happens out of CAIDEL\'s sight. Read it as "not seen", not as "nothing happened".', 'caidel' );
		}

		if ( ! $did ) {
			return __( 'No clicks or basket additions recorded against this answer.', 'caidel' );
		}

		$counts = array_count_values( $did );
		$parts  = array();

		foreach ( $counts as $label => $n ) {
			/* translators: 1: how many products, 2: what happened to them, e.g. "added to basket". */
			$parts[] = sprintf( __( '%1$s %2$s', 'caidel' ), number_format_i18n( $n ), $label );
		}

		/* translators: %s: a list like "1 added to basket". */
		return sprintf( __( '%s. There may be more we cannot see.', 'caidel' ), implode( ', ', $parts ) );
	}

	/**
	 * The written answer to a question about the shop, and what it drew on.
	 *
	 * @param array $answer The recorded answer payload.
	 */
	private function render_knowledge_answer( array $answer ) {
		if ( ! empty( $answer['excerpt'] ) ) {
			echo '<blockquote>' . esc_html( (string) $answer['excerpt'] ) . '</blockquote>';
		}

		$sources = isset( $answer['sources'] ) ? (array) $answer['sources'] : array();

		if ( ! $sources ) {
			return;
		}

		echo '<h4>' . esc_html__( 'Drawn from', 'caidel' ) . '</h4><ul class="caidel-panel__products">';

		foreach ( $sources as $source ) {
			echo '<li>' . esc_html( (string) $source ) . '</li>';
		}

		echo '</ul>';
	}

	/**
	 * The products worth offering in the filter, labelled for a human.
	 *
	 * @param int $selected Product currently filtered on, kept in the list even
	 *                      if it falls outside the cap.
	 * @return array Product id => label.
	 */
	private function products_seen_options( $selected = 0 ) {
		$ids = array_keys( Caidel_Analytics_Explorer::products_seen() );

		/*
		 * The list is capped at the most-seen products, and the Products tab links
		 * straight here with a product id in the URL. Without this, arriving on a
		 * product outside the cap would filter the table while the control beside
		 * it still read "Any" — the screen contradicting itself about what it is
		 * showing.
		 */
		$selected = absint( $selected );

		if ( $selected > 0 && ! in_array( $selected, $ids, true ) ) {
			$ids[] = $selected;
		}

		if ( ! $ids ) {
			return array();
		}

		$options = $this->product_name_map( $ids );

		// A product can be in the events and deleted from the catalogue since. It
		// still has history worth filtering to, so it keeps its place under the id
		// rather than vanishing from a list of "what has been answered with".
		foreach ( $ids as $product_id ) {
			if ( ! isset( $options[ $product_id ] ) ) {
				/* translators: %d: a product id no longer in the catalogue. */
				$options[ $product_id ] = sprintf( __( '#%d (deleted)', 'caidel' ), $product_id );
			}
		}

		asort( $options );

		return $options;
	}

	/**
	 * What kind of caller this was.
	 *
	 * `Browser` is deliberately not "person": it means a real browser session,
	 * which is either somebody shopping or an agent driving a browser on their
	 * behalf, and nothing this plugin can see tells those apart.
	 *
	 * Which agent it said it was lives in its own column, because that is the
	 * question worth filtering by and a combined "Agent — ChatGPT" label could
	 * not be.
	 *
	 * @param string $visitor `browser`, `agent` or `crawler`.
	 * @return string
	 */
	private function visitor_label( $visitor ) {
		$labels = array(
			'browser' => __( 'Visitor on your site', 'caidel' ),
			'agent'   => __( 'AI agent', 'caidel' ),
			'crawler' => __( 'Crawler', 'caidel' ),
		);

		return isset( $labels[ $visitor ] ) ? $labels[ $visitor ] : $visitor;
	}

	/**
	 * What the caller asked to narrow the search by.
	 *
	 * @param array $row A folded query row.
	 * @return string
	 */
	private function filters_label( array $row ) {
		$parts = array();

		foreach ( $row['filters'] as $key => $value ) {
			if ( is_array( $value ) ) {
				$flat = array();

				foreach ( $value as $label => $entry ) {
					$flat[] = is_array( $entry )
						? $label . ': ' . implode( '/', array_map( 'strval', $entry ) )
						: (string) $entry;
				}

				$value = implode( ', ', $flat );
			}

			$parts[] = $key . ' ' . ( is_bool( $value ) ? 'yes' : (string) $value );
		}

		if ( $row['limit'] ) {
			$parts[] = 'limit ' . (int) $row['limit'];
		}

		return $parts ? implode( ' · ', $parts ) : '—';
	}

	/**
	 * A stored UTC timestamp in the shop's own timezone.
	 *
	 * Storage stays UTC — it is the only sane thing to store — but a merchant
	 * reading a timestamp wants their own clock, not ours.
	 *
	 * @param string $utc `Y-m-d H:i:s` as stored.
	 * @return string
	 */
	private function local_time( $utc ) {
		return get_date_from_gmt( (string) $utc, 'Y-m-d H:i' );
	}

	/**
	 * Query Viewer filters from the query string, sanitised and defaulted.
	 *
	 * Defaults to the last seven days: long enough to hold a day's traffic and a
	 * few before it, short enough that the first page load is not an attempt to
	 * page through everything the shop has ever recorded.
	 *
	 * @return array
	 */
	private function data_viewer_filters_from_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Filtering a read-only screen, not a state change.
		$get = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$since_local = isset( $get['since'] ) ? sanitize_text_field( $get['since'] ) : '';
		$until_local = isset( $get['until'] ) ? sanitize_text_field( $get['until'] ) : '';

		$since = self::local_datetime_to_utc( $since_local, gmdate( 'Y-m-d H:i:s', time() - ( 7 * DAY_IN_SECONDS ) ) );

		/*
		 * An empty "until" means now — now at the moment "Show results" is
		 * pressed, not when the page was drawn. It used to be prefilled with
		 * the load time, so a merchant who ran a search, came back and pressed
		 * the button got everything except the search they had just run: the
		 * upper bound had quietly frozen a few minutes in the past.
		 */
		$until = '' !== $until_local ? self::local_datetime_to_utc( $until_local, '' ) : '';

		return array(
			'since'        => $since,
			'until'        => $until,

			/*
			 * The default is rendered in the site's timezone, because the typed
			 * value is read back as site-local. Filling it from gmdate() while
			 * parsing it as local meant simply submitting the form unchanged
			 * shifted the window by the shop's own UTC offset.
			 */
			'since_local'  => '' !== $since_local ? $since_local : get_date_from_gmt( $since, 'Y-m-d\TH:i' ),
			'until_local'  => $until_local,
			'surface'      => isset( $get['surface'] ) ? sanitize_key( $get['surface'] ) : '',
			'endpoint'     => isset( $get['endpoint'] ) ? sanitize_text_field( $get['endpoint'] ) : '',
			'visitor'      => isset( $get['visitor'] ) ? sanitize_key( $get['visitor'] ) : '',
			'visitor_name' => isset( $get['visitor_name'] ) ? sanitize_text_field( $get['visitor_name'] ) : '',
			'session_id'   => isset( $get['session_id'] ) ? sanitize_text_field( $get['session_id'] ) : '',
			'product_id'   => isset( $get['product_id'] ) ? absint( $get['product_id'] ) : 0,
			'q'            => isset( $get['q'] ) ? sanitize_text_field( $get['q'] ) : '',
			'page'         => isset( $get['viewer_page'] ) ? absint( $get['viewer_page'] ) : 1,
		);
	}

	/**
	 * A `datetime-local` input value (the shop's timezone) as a UTC `Y-m-d H:i:s`.
	 *
	 * The events table stores UTC throughout, but a browser's date-time input
	 * carries no timezone of its own — it is whatever the person typing it meant
	 * locally. Reading it as UTC would silently shift every filter boundary by
	 * the shop's offset, which is a confusing way to find out a filter is wrong.
	 *
	 * @param string $local    `Y-m-d\TH:i` from the input, or empty.
	 * @param string $fallback UTC `Y-m-d H:i:s` to use when empty or unparsable.
	 * @return string
	 */
	private static function local_datetime_to_utc( $local, $fallback ) {
		if ( '' === $local ) {
			return $fallback;
		}

		try {
			$date = new DateTime( $local, wp_timezone() );
			$date->setTimezone( new DateTimeZone( 'UTC' ) );

			return $date->format( 'Y-m-d H:i:s' );
		} catch ( Exception $e ) {
			return $fallback;
		}
	}

	/**
	 * A Query Viewer URL with some arguments changed and the rest kept.
	 *
	 * @param array $overrides Arguments to set or replace.
	 * @return string
	 */
	private function data_viewer_url( array $overrides = array() ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Building a link on a read-only screen.
		$raw  = (array) wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$args = array();

		// Scalars only: a request can put an array in any query argument, and both
		// sanitize_text_field() and rawurlencode() below would emit a notice on one.
		foreach ( $raw as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$args[ sanitize_key( $key ) ] = sanitize_text_field( (string) $value );
			}
		}

		$args = array_merge(
			$args,
			$overrides,
			array(
				'page' => 'caidel',
				'tab'  => 'data',
			)
		);

		// A new filter starts at the first page; keeping the old number would show
		// page nine of a two-page result and look empty.
		if ( ! isset( $overrides['viewer_page'] ) ) {
			unset( $args['viewer_page'] );
		}

		return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * A metric value, or zero.
	 *
	 * @param array  $metrics Metrics for one endpoint.
	 * @param string $name    Metric name.
	 * @return int
	 */
	private function metric( array $metrics, $name ) {
		return isset( $metrics[ $name ] ) ? (int) $metrics[ $name ] : 0;
	}

	/**
	 * A percentage, or a dash when there is nothing to divide by.
	 *
	 * A rate with no denominator is not zero percent, it is unknown, and printing
	 * "0%" for it invites a merchant to fix a problem they do not have.
	 *
	 * @param int $part  Numerator.
	 * @param int $whole Denominator.
	 * @return string
	 */
	private function rate( $part, $whole ) {
		if ( $whole <= 0 ) {
			return '—';
		}

		return number_format_i18n( round( ( $part / $whole ) * 100 ) ) . '%';
	}

	/**
	 * An endpoint name in the merchant's terms rather than ours.
	 *
	 * @param string $endpoint Endpoint key.
	 * @return string
	 */
	private function endpoint_label( $endpoint ) {
		$labels = array(
			'storefront_search'      => __( 'Shop search', 'caidel' ),
			'advice_block'           => __( 'Advice block', 'caidel' ),
			'chat'                   => __( 'Chat assistant', 'caidel' ),
			'native_search'          => __( 'WooCommerce search (control)', 'caidel' ),
			'rest.store_api'         => __( 'Store API (intercepted)', 'caidel' ),
			'rest.wp_rest'           => __( 'WP REST (intercepted)', 'caidel' ),
			'rest.search'            => __( 'API: /search', 'caidel' ),
			'rest.product'           => __( 'API: /product', 'caidel' ),
			'rest.products'          => __( 'API: /products', 'caidel' ),
			'rest.advice'            => __( 'API: /advice', 'caidel' ),
			'rest.ask'               => __( 'API: /ask', 'caidel' ),
			'rest.assist'            => __( 'API: /assist', 'caidel' ),
			'mcp.search_products'    => __( 'MCP: search_products', 'caidel' ),
			'mcp.get_product'        => __( 'MCP: get_product', 'caidel' ),
			'mcp.get_products'       => __( 'MCP: get_products', 'caidel' ),
			'mcp.ask_shop'           => __( 'MCP: ask_shop', 'caidel' ),
			'mcp.recommend_products' => __( 'MCP: recommend_products', 'caidel' ),
			'unattributed'           => __( 'Not from CAIDEL', 'caidel' ),
		);

		return isset( $labels[ $endpoint ] ) ? $labels[ $endpoint ] : $endpoint;
	}

	/**
	 * The Settings card that switches the operator on and off.
	 *
	 * @param bool $open Whether the card starts open.
	 */
	private function render_operator_access_card( $open = false ) {
		$status = Caidel_Operator::status_for_screen();
		$pills  = array( array( $status['enabled'] ? __( 'on', 'caidel' ) : __( 'off', 'caidel' ), $status['enabled'] ? 'accent' : 'neutral' ) );

		$this->render_acc_open(
			array(
				'id'    => 'caidel-settings-operator',
				'title' => __( 'AI Operator access', 'caidel' ),
				'meta'  => $status['enabled']
					/* translators: %s: the account the operator acts as. */
					? sprintf( __( 'On · acts as %s', 'caidel' ), $status['user'] )
					: __( 'Off', 'caidel' ),
				'pills' => $pills,
				'open'  => $open,
			)
		);
		?>
			<div class="caidel-card-body">
				<div class="caidel-row">
					<span class="caidel-row-label"><?php esc_html_e( 'Status', 'caidel' ); ?></span>
					<div class="caidel-row-content">
						<?php if ( $status['enabled'] ) : ?>
							<p class="caidel-mt-0">
								<?php
								printf(
									/* translators: 1: user display name, 2: date. */
									esc_html__( 'On. The agent acts as %1$s, since %2$s.', 'caidel' ),
									'<strong>' . esc_html( $status['user'] ) . '</strong>',
									esc_html( $status['enabledAt'] ? date_i18n( get_option( 'date_format' ), $status['enabledAt'] ) : '' )
								);
								?>
							</p>
							<p class="caidel-helper-text">
								<?php
								printf(
									/* translators: %s: link to the users list. */
									esc_html__( 'Revoke here, or at any time from %s — without us.', 'caidel' ),
									'<a href="' . esc_url( admin_url( 'users.php?s=' . rawurlencode( $status['login'] ) ) ) . '">' . esc_html__( 'that account\'s profile', 'caidel' ) . '</a>'
								);
								?>
								<?php if ( empty( $status['dedicated'] ) ) : ?>
									<strong><?php esc_html_e( 'This runs on a person\'s account from an earlier version. Revoke and enable again to move it to its own account.', 'caidel' ); ?></strong>
								<?php endif; ?>
							</p>
							<p class="caidel-mt-8">
								<button type="button" class="button caidel-button-danger" id="caidel-operator-revoke"><?php esc_html_e( 'Revoke operator access', 'caidel' ); ?></button>
								<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=caidel-operator' ) ); ?>"><?php esc_html_e( 'Open the AI Operator', 'caidel' ); ?></a>
							</p>
						<?php else : ?>
							<p class="caidel-mt-0"><?php esc_html_e( 'Off.', 'caidel' ); ?></p>
							<p class="caidel-helper-text"><?php esc_html_e( 'An assistant you instruct from its screen. It proposes changes and does nothing until you approve each one.', 'caidel' ); ?></p>
							<p class="caidel-helper-text"><?php esc_html_e( 'It gets its own revocable access, limited to shop content — products, orders, coupons, reviews, pages — never users, plugins, themes or payments. Nothing irreversible happens without your approval.', 'caidel' ); ?></p>
							<?php $this->render_more( __( 'More about operator access', 'caidel' ), __( 'Enabling also switches on both measurement permissions above so it can answer questions about shoppers; they stay on until you revoke it. Its edits are recorded under its own account, so you can always tell them from yours.', 'caidel' ) ); ?>
							<?php if ( '' !== $status['cannot'] ) : ?>
								<p class="caidel-helper-text caidel-error"><?php echo esc_html( $status['cannot'] ); ?></p>
							<?php else : ?>
								<p class="caidel-mt-8">
									<button type="button" class="button button-primary" id="caidel-operator-enable"><?php esc_html_e( 'Enable operator access', 'caidel' ); ?></button>
								</p>
							<?php endif; ?>
						<?php endif; ?>
						<p class="caidel-helper-text" id="caidel-operator-status" aria-live="polite"></p>
					</div>
				</div>
			</div>
		<?php
		$this->render_acc_close();
	}

	/**
	 * Render the Operator screen.
	 */
	public function render_operator_page() {
		$purpose = __( 'Tell the operator what you want done. It looks things up itself, proposes the exact changes, and makes them only after you approve each one. Every change it makes is listed under Activity.', 'caidel' );
		$reason  = Caidel_Operator::unavailable_reason();

		if ( '' !== $reason ) {
			$this->render_screen_shell( __( 'AI Operator', 'caidel' ), $purpose, $reason );

			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Choosing what to show on a read-only screen.
		$view   = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'chat';
		$thread = isset( $_GET['thread'] ) ? sanitize_key( wp_unslash( $_GET['thread'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// Conversations and automation runs are two lists, never one: a run the
		// review moderator started is not something the merchant said, and
		// mixing them made the sidebar unreadable.
		$automations_view = 'automations' === $view;
		$overview         = Caidel_Operator::overview();
		$threads          = Caidel_Operator::threads( $automations_view ? 'automation' : 'operator' );

		if ( is_wp_error( $overview ) ) {
			$this->render_screen_shell(
				__( 'AI Operator', 'caidel' ),
				$purpose,
				sprintf(
					/* translators: %s: error. */
					__( 'CAIDEL could not be reached: %s', 'caidel' ),
					$overview->get_error_message()
				)
			);

			return;
		}

		$threads = is_wp_error( $threads ) ? array() : $threads;

		if ( '' === $thread ) {
			if ( $automations_view ) {
				$thread = $threads ? (string) $threads[0]['id'] : '';
			} else {
				$thread = $threads ? (string) $threads[0]['id'] : 't' . substr( wp_generate_uuid4(), 0, 12 );
			}
		}

		$current  = null;
		$last_run = '';

		foreach ( $threads as $row ) {
			if ( (string) $row['id'] === $thread ) {
				$current  = $row;
				$last_run = ! empty( $row['last_run'] ) ? (string) $row['last_run'] : '';
			}
		}
		?>
		<div class="wrap caidel-wrap caidel-operator">
			<?php $this->render_page_header( __( 'AI Operator', 'caidel' ), $purpose ); ?>

			<?php if ( empty( $overview['model'] ) ) : ?>
				<p class="caidel-helper-text caidel-error"><?php esc_html_e( 'CAIDEL is not set up to run the operator yet. Messages will fail until it is; contact support.', 'caidel' ); ?></p>
			<?php endif; ?>

			<nav class="nav-tab-wrapper caidel-tabs caidel-operator__tabs">
				<a class="nav-tab <?php echo 'chat' === $view ? 'nav-tab-active' : ''; ?>" href="
				<?php
				echo esc_url(
					add_query_arg(
						array(
							'page'   => 'caidel-operator',
							'thread' => $thread,
						),
						admin_url( 'admin.php' )
					)
				);
				?>
									"><?php esc_html_e( 'Conversation', 'caidel' ); ?></a>
				<a class="nav-tab <?php echo $automations_view ? 'nav-tab-active' : ''; ?>" href="
				<?php
				echo esc_url(
					add_query_arg(
						array(
							'page' => 'caidel-operator',
							'view' => 'automations',
						),
						admin_url( 'admin.php' )
					)
				);
				?>
									"><?php esc_html_e( 'Automations', 'caidel' ); ?></a>
				<a class="nav-tab <?php echo 'activity' === $view ? 'nav-tab-active' : ''; ?>" href="
				<?php
				echo esc_url(
					add_query_arg(
						array(
							'page' => 'caidel-operator',
							'view' => 'activity',
						),
						admin_url( 'admin.php' )
					)
				);
				?>
									">
					<?php esc_html_e( 'Activity', 'caidel' ); ?>
				</a>
				<?php if ( ! empty( $overview['awaitingReview'] ) ) : ?>
					<span class="caidel-operator__waiting">
						<?php
						/* translators: %d: runs waiting. */
						printf( esc_html( _n( '%d run needs your review', '%d runs need your review', (int) $overview['awaitingReview'], 'caidel' ) ), (int) $overview['awaitingReview'] );
						?>
					</span>
				<?php endif; ?>
			</nav>

			<?php if ( 'activity' === $view ) : ?>
				<?php $this->render_operator_activity(); ?>
			<?php else : ?>
				<div class="caidel-operator__layout">
					<aside class="caidel-operator__threads">
						<?php if ( $automations_view ) : ?>
							<p class="caidel-helper-text caidel-mt-0">
								<?php esc_html_e( 'One run per review, order or day, started by the automations you switched on.', 'caidel' ); ?>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=caidel-agents' ) ); ?>"><?php esc_html_e( 'Set them up under Agents.', 'caidel' ); ?></a>
							</p>
						<?php else : ?>
							<a class="button button-secondary caidel-operator__new" href="
							<?php
							echo esc_url(
								add_query_arg(
									array(
										'page'   => 'caidel-operator',
										'thread' => 't' . substr( wp_generate_uuid4(), 0, 12 ),
									),
									admin_url( 'admin.php' )
								)
							);
							?>
																							"><?php esc_html_e( 'New conversation', 'caidel' ); ?></a>
						<?php endif; ?>
						<ul>
							<?php foreach ( $threads as $row ) : ?>
								<?php $status = isset( $row['last_status'] ) ? (string) $row['last_status'] : ''; ?>
								<li class="<?php echo (string) $row['id'] === $thread ? 'is-current' : ''; ?>">
									<a href="
									<?php
									echo esc_url(
										add_query_arg(
											array_filter(
												array(
													'page' => 'caidel-operator',
													'view' => $automations_view ? 'automations' : '',
													'thread' => $row['id'],
												)
											),
											admin_url( 'admin.php' )
										)
									);
									?>
												">
										<span class="caidel-operator__thread-title"><?php echo esc_html( $row['title'] ? $row['title'] : $row['id'] ); ?></span>
										<span class="caidel-operator__thread-meta">
											<?php echo esc_html( $this->relative_time( $row['updated_at'] ) ); ?>
											<?php if ( 'awaiting_review' === $status ) : ?>
												· <strong class="caidel-operator__thread-status caidel-operator__thread-status--review"><?php esc_html_e( 'needs review', 'caidel' ); ?></strong>
											<?php elseif ( $automations_view && in_array( $status, array( 'error', 'refused', 'expired' ), true ) ) : ?>
												· <strong class="caidel-operator__thread-status caidel-operator__thread-status--error"><?php echo esc_html( $status ); ?></strong>
											<?php elseif ( $automations_view && 'running' === $status ) : ?>
												· <span class="caidel-operator__thread-status"><?php esc_html_e( 'running', 'caidel' ); ?></span>
											<?php endif; ?>
										</span>
									</a>
								</li>
							<?php endforeach; ?>
							<?php if ( $automations_view && ! $threads ) : ?>
								<li class="caidel-operator__none"><?php esc_html_e( 'No automation has run yet.', 'caidel' ); ?></li>
							<?php endif; ?>
						</ul>
					</aside>

					<section class="caidel-card caidel-operator__main" data-caidel-operator data-kind="<?php echo $automations_view ? 'automation' : 'operator'; ?>" data-thread="<?php echo esc_attr( $thread ); ?>" data-run="<?php echo esc_attr( $last_run ); ?>">
						<?php if ( $automations_view && $current ) : ?>
							<header class="caidel-operator__subject">
								<strong><?php echo esc_html( $current['title'] ? $current['title'] : $current['id'] ); ?></strong>
								<span class="caidel-helper-text"><?php echo esc_html( $this->relative_time( $current['updated_at'] ) ); ?></span>
							</header>
						<?php endif; ?>
						<div class="caidel-operator__log" data-caidel-operator-log aria-live="polite">
							<?php if ( ! $current && ! $automations_view ) : ?>
								<p class="caidel-helper-text caidel-operator__empty"><?php esc_html_e( 'Try: “which products are on sale right now”, “put the Glow Serum on sale at 18 until the end of the month”, “show me the reviews waiting for approval”, “add a private note to order 1042 that the parcel was resent”.', 'caidel' ); ?></p>
							<?php elseif ( ! $current ) : ?>
								<p class="caidel-helper-text caidel-operator__empty"><?php esc_html_e( 'When an automation runs, what it looked at, what it decided and anything it needs you to approve appear here.', 'caidel' ); ?></p>
							<?php endif; ?>
						</div>
						<div class="caidel-operator__review" data-caidel-operator-review hidden></div>
						<p class="caidel-helper-text caidel-operator__status" data-caidel-operator-status></p>
						<?php if ( ! $automations_view ) : ?>
							<form class="caidel-operator__form" data-caidel-operator-form>
								<textarea rows="2" class="caidel-operator__input" data-caidel-operator-input placeholder="<?php esc_attr_e( 'What would you like done?', 'caidel' ); ?>"></textarea>
								<button type="submit" class="button button-primary"><?php esc_html_e( 'Send', 'caidel' ); ?></button>
							</form>
						<?php endif; ?>
					</section>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Every change the operator has made, newest first.
	 */
	private function render_operator_activity() {
		$activity = Caidel_Operator::activity( 200 );
		?>
		<div class="caidel-card">
			<div class="caidel-card-body">
				<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Every change the operator made to your shop, who approved it, and whether it went through.', 'caidel' ); ?></p>
				<?php $this->render_more( __( 'What is and is not listed', 'caidel' ), __( 'Looking things up is not listed; only changes are. A change that can be put back has an Undo here, and putting it back is listed as its own entry.', 'caidel' ) ); ?>
				<?php if ( is_wp_error( $activity ) ) : ?>
					<p class="caidel-error"><?php echo esc_html( $activity->get_error_message() ); ?></p>
				<?php elseif ( ! $activity ) : ?>
					<p><?php esc_html_e( 'Nothing has been changed by the operator yet.', 'caidel' ); ?></p>
				<?php else : ?>
					<table class="widefat striped caidel-viewer-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'When', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Change', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Approved by', 'caidel' ); ?></th>
								<th><?php esc_html_e( 'Result', 'caidel' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $activity as $row ) : ?>
								<tr>
									<td><?php echo esc_html( get_date_from_gmt( str_replace( array( 'T', 'Z' ), array( ' ', '' ), (string) $row['at'] ), 'Y-m-d H:i' ) ); ?></td>
									<td>
										<?php echo esc_html( $row['summary'] ); ?>
										<?php if ( 'destructive' === $row['risk'] ) : ?>
											<span class="caidel-operator__risk caidel-operator__risk--destructive"><?php esc_html_e( 'cannot be undone', 'caidel' ); ?></span>
										<?php elseif ( 'sensitive' === $row['risk'] ) : ?>
											<span class="caidel-operator__risk caidel-operator__risk--sensitive"><?php esc_html_e( 'needed you', 'caidel' ); ?></span>
										<?php endif; ?>
										<details class="caidel-operator__request">
											<summary><?php echo esc_html( $row['method'] . ' ' . $row['path'] ); ?></summary>
											<pre><?php echo esc_html( wp_json_encode( $row['request'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); ?></pre>
										</details>
									</td>
									<td>
										<?php echo esc_html( 'automation' === $row['decided_by'] ? __( 'an automation', 'caidel' ) : __( 'you', 'caidel' ) ); ?>
										<?php
										// The way back, when there is one. `ready` means the
										// backend holds the old values or the id to bin; `done`
										// means it was used, and the reversal is its own row.
										$undo_status = isset( $row['undo_status'] ) ? (string) $row['undo_status'] : '';

										if ( 'ready' === $undo_status ) :
											?>
											<br><button type="button" class="button-link caidel-operator__undo" data-activity="<?php echo esc_attr( (int) $row['id'] ); ?>"><?php esc_html_e( 'Undo', 'caidel' ); ?></button>
										<?php elseif ( 'done' === $undo_status ) : ?>
											<br><span class="caidel-helper-text"><?php esc_html_e( 'undone', 'caidel' ); ?></span>
										<?php elseif ( 'failed' === $undo_status ) : ?>
											<br><span class="caidel-helper-text caidel-error"><?php esc_html_e( 'undo failed', 'caidel' ); ?></span>
										<?php endif; ?>
									</td>
									<td>
										<?php
										$code    = (int) $row['status_code'];
										$request = is_array( $row['request'] ) ? $row['request'] : array();
										$items   = isset( $request['items'] ) && is_array( $request['items'] ) ? $request['items'] : array();
										$ok      = $code >= 200 && $code < 300;

										if ( 'LOCAL' === $row['method'] ) {
											// A backend-local change has no HTTP status worth reading.
											echo esc_html( $ok ? __( 'done', 'caidel' ) : mb_substr( (string) $row['result'], 0, 160 ) );
										} elseif ( $items ) {
											// A batch: the per-item tally the backend wrote, e.g. "36 done, 1 failed, 0 not sent".
											echo esc_html( mb_substr( (string) $row['result'], 0, 160 ) );
										} else {
											echo esc_html( $ok ? sprintf( 'HTTP %d', $code ) : sprintf( 'HTTP %d — %s', $code, mb_substr( (string) $row['result'], 0, 160 ) ) );
										}

										if ( $items ) :
											?>
											<details class="caidel-operator__request">
												<summary>
													<?php
													/* translators: %d: number of items in the batch. */
													echo esc_html( sprintf( _n( '%d item', '%d items', count( $items ), 'caidel' ), count( $items ) ) );
													?>
												</summary>
												<ul class="caidel-operator__items caidel-operator__items--log">
													<?php foreach ( $items as $item ) : ?>
														<li class="caidel-operator__item caidel-operator__item--<?php echo esc_attr( sanitize_key( isset( $item['status'] ) ? $item['status'] : '' ) ); ?>">
															<span class="caidel-operator__item-status"><?php echo esc_html( isset( $item['status'] ) ? $item['status'] : '' ); ?></span>
															<?php echo esc_html( isset( $item['summary'] ) ? $item['summary'] : '' ); ?>
															<?php if ( ! empty( $item['result'] ) ) : ?>
																<span class="caidel-helper-text">— <?php echo esc_html( mb_substr( (string) $item['result'], 0, 120 ) ); ?></span>
															<?php endif; ?>
														</li>
													<?php endforeach; ?>
												</ul>
											</details>
											<?php
										endif;
										?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Vocabulary screen: the words shoppers and agents use, to confirm.
	 */
	public function render_vocabulary_page() {
		$purpose = __( 'The words shoppers and AI agents actually use, grouped so you can connect each group to your own term. Nothing is prefilled; the term is yours.', 'caidel' );
		$reason  = Caidel_Vocabulary::unavailable_reason();

		if ( '' !== $reason ) {
			$this->render_screen_shell( __( 'Vocabulary', 'caidel' ), $purpose, $reason );

			return;
		}

		$listing = Caidel_Vocabulary::listing();

		if ( is_wp_error( $listing ) ) {
			$this->render_screen_shell(
				__( 'Vocabulary', 'caidel' ),
				$purpose,
				sprintf(
					/* translators: %s: error. */
					__( 'CAIDEL could not be reached: %s', 'caidel' ),
					$listing->get_error_message()
				)
			);

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Choosing what to show on a read-only screen.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'proposed';
		$status = in_array( $status, array( 'proposed', 'confirmed', 'ignored' ), true ) ? $status : 'proposed';

		$run     = isset( $listing['run'] ) && is_array( $listing['run'] ) ? $listing['run'] : array();
		$counts  = isset( $listing['counts'] ) && is_array( $listing['counts'] ) ? $listing['counts'] : array();
		$entries = isset( $listing['entries'] ) && is_array( $listing['entries'] ) ? $listing['entries'] : array();
		$shown   = array_values( array_filter( $entries, static fn( $e ) => isset( $e['status'] ) && $e['status'] === $status ) );
		$confirm = array_values( array_filter( $entries, static fn( $e ) => isset( $e['status'] ) && 'confirmed' === $e['status'] ) );
		$running = ! empty( $run['running'] );
		?>
		<div class="wrap caidel-wrap">
			<?php
			$this->render_page_header(
				__( 'Vocabulary', 'caidel' ),
				$purpose,
				static function () use ( $running ) {
					?>
					<button type="button" class="button button-primary" id="caidel-vocab-build" <?php disabled( $running ); ?>><?php esc_html_e( 'Rebuild from recent searches', 'caidel' ); ?></button>
					<?php
				}
			);

			$this->render_acc_open(
				array(
					'id'    => 'caidel-vocab-howto',
					'title' => __( 'Why this is worth two minutes a week', 'caidel' ),
					'meta'  => __( 'one minute to read', 'caidel' ),
				)
			);
		?>
				<div class="caidel-card-body">
					<p class="caidel-mt-0"><?php esc_html_e( 'Shoppers and AI agents do not use your words. Someone types "roodheid" or "red patches"; your products say "sensitive skin". Until the two are connected, that search finds nothing, the assistant guesses, and the sale goes elsewhere. This screen shows the words people actually used, in groups. You connect each group to your own word. That is the whole job.', 'caidel' ); ?></p>
					<p class="caidel-helper-text"><?php esc_html_e( 'Start with the groups that found nothing: those are searches you are losing today. New groups appear as new words are typed.', 'caidel' ); ?></p>
					<?php
					$this->render_more(
						__( 'How to work through a group', 'caidel' ),
						__( 'Read the group: the chips are the exact phrases people typed, grey ones mostly by people, blue ones mostly by AI shopping agents; a phrase that does not belong comes out with its ×. "Maps to" is what your catalogue returned for them; "nothing in the catalogue matches" means they left empty-handed. Type your word for it — the name you use on your product pages — or leave the box empty to use the most-typed phrase. Press Confirm: from then on a search for any phrase in the group also finds products described with your word, the assistant answers using it, and shopping agents are told it. Not relevant? Ignore it and it stops appearing.', 'caidel' )
					);
					?>
				</div>
			<?php $this->render_acc_close(); ?>

			<div class="caidel-toolbar" id="caidel-vocab-run" data-running="<?php echo $running ? '1' : '0'; ?>">
				<ul class="caidel-segments">
					<?php
					foreach ( array(
						'proposed'  => __( 'To decide', 'caidel' ),
						'confirmed' => __( 'Confirmed', 'caidel' ),
						'ignored'   => __( 'Ignored', 'caidel' ),
					) as $key => $label ) :
						?>
						<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=caidel-vocabulary&status=' . $key ) ); ?>" class="<?php echo $key === $status ? 'is-current' : ''; ?>"><?php echo esc_html( $label ); ?> <span class="caidel-segments__count"><?php echo isset( $counts[ $key ] ) ? (int) $counts[ $key ] : 0; ?></span></a></li>
					<?php endforeach; ?>
				</ul>
				<p class="caidel-toolbar__note">
					<span class="caidel-toolbar__label"><?php esc_html_e( 'Last build', 'caidel' ); ?></span>
					<?php
					if ( empty( $run['startedAt'] ) ) {
									esc_html_e( 'Never. Press the button to build it now; it also refreshes itself regularly.', 'caidel' );
					} elseif ( $running ) {
						esc_html_e( 'Building now…', 'caidel' );
					} else {
						printf(
							/* translators: 1: relative time, 2: days, 3: searches by people, 4: searches by agents, 5: groups. */
							esc_html__( '%1$s — from %3$s searches by people and %4$s by shopping agents: %5$s groups.', 'caidel' ),
							esc_html( $this->relative_time( $run['startedAt'] ) ),
							isset( $run['windowDays'] ) ? (int) $run['windowDays'] : 90,
							esc_html( number_format_i18n( isset( $run['humanSearches'] ) ? (int) $run['humanSearches'] : 0 ) ),
							esc_html( number_format_i18n( isset( $run['agentSearches'] ) ? (int) $run['agentSearches'] : 0 ) ),
							esc_html( number_format_i18n( isset( $run['clusters'] ) ? (int) $run['clusters'] : 0 ) )
						);
					}
					?>
					<span class="caidel-toolbar__free"><?php esc_html_e( 'Free: no credits are spent. Your confirmed words and terms are kept across rebuilds.', 'caidel' ); ?></span>
				</p>
			</div>

			<p id="caidel-vocab-status" class="caidel-helper-text" aria-live="polite"></p>

			<div class="caidel-card">
				<div class="caidel-card-body">
					<?php if ( ! $shown ) : ?>
						<p class="caidel-mt-0">
							<?php
							if ( 'proposed' === $status ) {
								esc_html_e( 'Nothing waiting. Either every word has been decided, or no phrase has been searched for by enough different shoppers yet.', 'caidel' );
							} else {
								esc_html_e( 'Nothing here yet.', 'caidel' );
							}
							?>
						</p>
					<?php endif; ?>
					<?php foreach ( $shown as $entry ) : ?>
						<?php $this->render_vocabulary_row( $entry, $confirm ); ?>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * One vocabulary row: the words on the left, the merchant's decision on the right.
	 *
	 * @param array $entry     The entry from the backend's listing.
	 * @param array $confirmed Confirmed entries, for the merge select.
	 */
	private function render_vocabulary_row( array $entry, array $confirmed ) {
		$variants = isset( $entry['variants'] ) && is_array( $entry['variants'] ) ? $entry['variants'] : array();
		$mapped   = isset( $entry['mapped'] ) && is_array( $entry['mapped'] ) ? $entry['mapped'] : array();
		$human    = isset( $entry['human'] ) ? (int) $entry['human'] : 0;
		$agent    = isset( $entry['agent'] ) ? (int) $entry['agent'] : 0;
		$total    = max( 1, $human + $agent );
		$products = isset( $mapped['products'] ) && is_array( $mapped['products'] ) ? $mapped['products'] : array();
		$term     = isset( $entry['shopTerm'] ) ? (string) $entry['shopTerm'] : '';
		$status   = isset( $entry['status'] ) ? (string) $entry['status'] : 'proposed';
		?>
		<div class="caidel-vocab" data-entry="<?php echo esc_attr( $entry['id'] ); ?>">
			<div>
				<div class="caidel-vocab__head">
					<span class="caidel-vocab__label"><?php echo esc_html( $entry['label'] ); ?></span>
					<span class="caidel-pill caidel-vocab__status caidel-vocab__status--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $status ); ?></span>
				</div>
				<div class="caidel-vocab__chips">
					<?php foreach ( $variants as $variant ) : ?>
						<?php $by_agent = ! empty( $variant['agent'] ) && (int) $variant['agent'] >= (int) ( isset( $variant['human'] ) ? $variant['human'] : 0 ); ?>
						<span class="caidel-vocab__chip<?php echo $by_agent ? ' caidel-vocab__chip--agent' : ''; ?>" title="<?php echo esc_attr( sprintf( /* translators: 1: people, 2: agents. */ __( '%1$d by people, %2$d by agents', 'caidel' ), isset( $variant['human'] ) ? (int) $variant['human'] : 0, isset( $variant['agent'] ) ? (int) $variant['agent'] : 0 ) ); ?>">
							<?php echo esc_html( $variant['phrase'] ); ?>
							<?php if ( count( $variants ) > 1 ) : ?>
								<button type="button" class="caidel-vocab__act caidel-vocab__drop" data-verb="drop" data-phrase="<?php echo esc_attr( $variant['phrase'] ); ?>" title="<?php esc_attr_e( 'Not the same thing — take it out of this group', 'caidel' ); ?>" aria-label="<?php esc_attr_e( 'Take this phrase out of the group', 'caidel' ); ?>">&times;</button>
							<?php endif; ?>
						</span>
					<?php endforeach; ?>
				</div>
				<p class="caidel-vocab__meta">
					<?php
					printf(
						/* translators: %d: distinct sessions. */
						esc_html( _n( '%d shopper', '%d shoppers', (int) $entry['sessions'], 'caidel' ) ),
						(int) $entry['sessions']
					);
					?>
					· <?php esc_html_e( 'people', 'caidel' ); ?>
					<span class="caidel-vocab__split" title="<?php echo esc_attr( sprintf( /* translators: 1: people, 2: agents. */ __( '%1$d searches by people, %2$d by agents', 'caidel' ), $human, $agent ) ); ?>"><span style="width: <?php echo (int) round( 100 * $human / $total ); ?>%"></span></span>
					<?php esc_html_e( 'agents', 'caidel' ); ?>
					<?php if ( isset( $entry['foundShare'] ) && null !== $entry['foundShare'] ) : ?>
						·
						<?php
						printf(
							/* translators: %d: percentage of searches that found something. */
							esc_html__( 'found something %d%% of the time', 'caidel' ),
							(int) round( 100 * (float) $entry['foundShare'] )
						);
						?>
					<?php endif; ?>
					<?php if ( $products ) : ?>
						· <?php esc_html_e( 'maps to', 'caidel' ); ?>
						<?php echo esc_html( implode( ', ', array_map( static fn( $p ) => isset( $p['name'] ) ? $p['name'] : '', array_slice( $products, 0, 3 ) ) ) ); ?>
					<?php else : ?>
						· <strong><?php esc_html_e( 'nothing in the catalogue matches', 'caidel' ); ?></strong>
					<?php endif; ?>
				</p>
			</div>
			<div class="caidel-vocab__decide">
				<label>
					<?php esc_html_e( 'What we call it', 'caidel' ); ?>
					<input type="text" name="term" maxlength="80" value="<?php echo esc_attr( $term ); ?>" placeholder="<?php esc_attr_e( 'your word for this, e.g. sensitive skin', 'caidel' ); ?>">
					<span class="caidel-helper-text">
						<?php
						printf(
							/* translators: %s: the group's most-typed phrase. */
							esc_html__( 'Empty means “%s”.', 'caidel' ),
							esc_html( $entry['label'] )
						);
						?>
					</span>
				</label>
				<div class="caidel-vocab__actions">
					<?php if ( 'confirmed' !== $status ) : ?>
						<button type="button" class="button button-primary caidel-vocab__act" data-verb="confirmed"><?php esc_html_e( 'Confirm', 'caidel' ); ?></button>
					<?php else : ?>
						<button type="button" class="button caidel-vocab__act" data-verb="save"><?php esc_html_e( 'Save term', 'caidel' ); ?></button>
					<?php endif; ?>
					<?php if ( 'ignored' !== $status ) : ?>
						<button type="button" class="button-link caidel-vocab__act" data-verb="ignored"><?php esc_html_e( 'Ignore', 'caidel' ); ?></button>
					<?php else : ?>
						<button type="button" class="button-link caidel-vocab__act" data-verb="proposed"><?php esc_html_e( 'Reconsider', 'caidel' ); ?></button>
					<?php endif; ?>
				</div>
				<?php $targets = array_values( array_filter( $confirmed, static fn( $c ) => $c['id'] !== $entry['id'] ) ); ?>
				<?php if ( $targets ) : ?>
					<div class="caidel-vocab__actions">
						<select name="into">
							<option value=""><?php esc_html_e( 'Same thing as…', 'caidel' ); ?></option>
							<?php foreach ( $targets as $target ) : ?>
								<option value="<?php echo esc_attr( $target['id'] ); ?>"><?php echo esc_html( $target['shopTerm'] ? $target['shopTerm'] : $target['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<button type="button" class="button-link caidel-vocab__act" data-verb="merge"><?php esc_html_e( 'Merge', 'caidel' ); ?></button>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Suggestions screen.
	 */
	public function render_suggestions_page() {
		$purpose = __( 'Proposed product copy, built from the searches shoppers actually typed: the words they used that a product does not carry, whether they found nothing or found it and put it in the basket. One proposal per product, which you accept, edit or decline whenever it suits you.', 'caidel' );
		$reason  = Caidel_Suggestions::unavailable_reason();

		if ( '' !== $reason ) {
			$this->render_screen_shell( __( 'Suggestions', 'caidel' ), $purpose, $reason );

			return;
		}

		$listing = Caidel_Suggestions::listing();

		if ( is_wp_error( $listing ) ) {
			$this->render_screen_shell(
				__( 'Suggestions', 'caidel' ),
				$purpose,
				sprintf(
					/* translators: %s: error message. */
					__( 'CAIDEL could not be reached: %s', 'caidel' ),
					$listing->get_error_message()
				)
			);

			return;
		}

		$run     = isset( $listing['run'] ) && is_array( $listing['run'] ) ? $listing['run'] : array();
		$pending = isset( $listing['pending'] ) && is_array( $listing['pending'] ) ? $listing['pending'] : array();
		$applied = isset( $listing['applied'] ) && is_array( $listing['applied'] ) ? $listing['applied'] : array();
		$gaps    = isset( $listing['gaps'] ) && is_array( $listing['gaps'] ) ? $listing['gaps'] : array();
		$filter  = $this->suggestions_filter();
		$shown   = $this->filter_suggestions( $pending, $filter );
		?>
		<div class="wrap caidel-wrap">
			<?php
			$drafting = 'drafting' === ( isset( $run['status'] ) ? (string) $run['status'] : '' ) || ! empty( $run['running'] );
			$this->render_page_header(
				__( 'Suggestions', 'caidel' ),
				$purpose,
				static function () use ( $drafting ) {
					?>
					<button type="button" class="button button-primary" id="caidel-suggest-look" <?php disabled( $drafting ); ?>><?php esc_html_e( 'Look for suggestions', 'caidel' ); ?></button>
					<?php
				}
			);
		?>

			<?php $this->render_suggestions_run_card( $run, $listing ); ?>
			<?php $this->render_suggestions_filter( $filter, count( $pending ), count( $shown ) ); ?>

			<p id="caidel-suggest-status" class="caidel-helper-text" aria-live="polite"></p>

			<?php if ( ! $pending ) : ?>
				<div class="caidel-card">
					<div class="caidel-card-body">
						<p class="caidel-mt-0">
							<?php
							if ( empty( $run['startedAt'] ) ) {
								esc_html_e( 'Nothing has been looked for yet. Press "Look for suggestions" above.', 'caidel' );
							} else {
								esc_html_e( 'Nothing to suggest right now. Either shoppers find what they search for in the words your products already use, or not enough different shoppers have asked for the same thing yet.', 'caidel' );
							}
							?>
						</p>
					</div>
				</div>
			<?php elseif ( ! $shown ) : ?>
				<div class="caidel-card">
					<div class="caidel-card-body">
						<p class="caidel-mt-0"><?php esc_html_e( 'No suggestions match this filter.', 'caidel' ); ?></p>
					</div>
				</div>
			<?php else : ?>
				<?php $first = true; ?>
				<?php foreach ( $shown as $row ) : ?>
					<?php $this->render_suggestion( $row, $first ); ?>
					<?php $first = false; ?>
				<?php endforeach; ?>
			<?php endif; ?>

			<?php if ( $applied ) : ?>
				<h2 class="caidel-section-title"><?php esc_html_e( 'Applied', 'caidel' ); ?></h2>
				<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Each applied suggestion is a small before-and-after: the searches in its evidence were recorded before the change, and the same searches afterwards either find the product or do not.', 'caidel' ); ?></p>
				<?php foreach ( $applied as $row ) : ?>
					<?php $this->render_applied_suggestion( $row ); ?>
				<?php endforeach; ?>
			<?php endif; ?>

			<?php if ( $gaps ) : ?>
				<div class="caidel-card">
					<h2><?php esc_html_e( 'Asked for, not sold', 'caidel' ); ?></h2>
					<div class="caidel-card-body">
						<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Searches that found nothing and match no product. Not a wording problem — there is nothing to draft — but several shoppers asked, and that is worth knowing.', 'caidel' ); ?></p>
						<table class="widefat striped caidel-viewer-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Searched for', 'caidel' ); ?></th>
									<th><?php esc_html_e( 'Shoppers', 'caidel' ); ?></th>
									<th><?php esc_html_e( 'Between', 'caidel' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $gaps as $gap ) : ?>
									<tr>
										<td><?php echo esc_html( isset( $gap['label'] ) ? $gap['label'] : '' ); ?></td>
										<td><?php echo esc_html( isset( $gap['sessions'] ) ? (int) $gap['sessions'] : 0 ); ?></td>
										<td><?php echo esc_html( $this->date_span( $gap ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
			<?php endif; ?>

			<p class="caidel-helper-text"><?php esc_html_e( 'What this never touches: price, stock, SKU, title, attributes. A draft only adds wording, respects your private policies, and a claim you decline stays declined even if reworded.', 'caidel' ); ?></p>
		</div>
		<?php
	}

	/**
	 * The run card: what the last look found, credits, and the button.
	 *
	 * @param array $run     Run state from the backend.
	 * @param array $listing The whole listing, for credits.
	 */
	private function render_suggestions_run_card( array $run, array $listing ) {
		$status   = isset( $run['status'] ) ? (string) $run['status'] : '';
		$drafting = 'drafting' === $status || ! empty( $run['running'] );
		$credits  = isset( $listing['creditsLeft'] ) && null !== $listing['creditsLeft'] ? (int) $listing['creditsLeft'] : null;
		$max      = isset( $run['maxDrafts'] ) ? (int) $run['maxDrafts'] : 20;
		$cooldown = isset( $run['cooldownS'] ) ? (int) $run['cooldownS'] : 600;
		?>
		<div class="caidel-card" id="caidel-suggest-run" data-drafting="<?php echo $drafting ? '1' : '0'; ?>">
			<div class="caidel-card-body">
				<div class="caidel-row">
					<div class="caidel-row-label"><?php esc_html_e( 'Last look', 'caidel' ); ?></div>
					<div class="caidel-row-content">
						<p class="caidel-mt-0" id="caidel-suggest-run-sentence">
							<?php
							if ( empty( $run['startedAt'] ) ) {
								esc_html_e( 'Never.', 'caidel' );
							} else {
								echo esc_html( $this->relative_time( $run['startedAt'] ) . ' — ' . Caidel_Suggestions::run_sentence( $run ) );
							}
							?>
						</p>
						<?php if ( empty( $run['draftingAvailable'] ) ) : ?>
							<p class="caidel-helper-text caidel-error"><?php esc_html_e( 'CAIDEL is not set up to write drafts yet: it finds the evidence and the missing words but writes no text. Contact support.', 'caidel' ); ?></p>
						<?php endif; ?>
					</div>
				</div>
				<div class="caidel-row">
					<div class="caidel-row-label"><?php esc_html_e( 'Cost', 'caidel' ); ?></div>
					<div class="caidel-row-content">
						<p class="caidel-mt-0">
							<?php
							printf(
								/* translators: %d: drafts per run. */
								esc_html__( 'Looking is free. Each draft written uses one credit, the same credits as AI answers.', 'caidel' ),
								(int) $max
							);
							if ( null !== $credits ) {
								echo ' ';
								printf(
									/* translators: %s: credits left. */
									esc_html__( '%s credits left.', 'caidel' ),
									esc_html( number_format_i18n( $credits ) )
								);
							}
							?>
						</p>
					</div>
				</div>
				<p class="caidel-helper-text caidel-mt-8">
					<?php
					printf(
						/* translators: %d: minutes. */
						esc_html__( 'Can be pressed again shortly. Drafts are written in the background; this page updates as they land.', 'caidel' ),
						(int) round( $cooldown / 60 )
					);
					?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * The filter bar. Bulk accept exists only over a narrowed list.
	 *
	 * @param array $filter  Current filter.
	 * @param int   $pending Total pending.
	 * @param int   $shown   After the filter.
	 */
	private function render_suggestions_filter( array $filter, $pending, $shown ) {
		if ( $pending < 1 ) {
			return;
		}

		$narrowed = ( $filter['category'] > 0 || $filter['min_sessions'] > 0 ) && $shown > 0 && $shown < $pending;
		?>
		<div class="caidel-card">
			<div class="caidel-card-body">
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="caidel-suggestions">
					<div class="caidel-viewer-filter-grid">
						<label>
							<?php esc_html_e( 'Category', 'caidel' ); ?>
							<?php
							if ( taxonomy_exists( 'product_cat' ) ) {
								wp_dropdown_categories(
									array(
										'taxonomy'        => 'product_cat',
										'name'            => 'category',
										'selected'        => $filter['category'],
										'show_option_all' => __( 'Any', 'caidel' ),
										'hierarchical'    => true,
										'hide_empty'      => false,
										'value_field'     => 'term_id',
									)
								);
							}
							?>
						</label>
						<label>
							<?php esc_html_e( 'At least this many shoppers', 'caidel' ); ?>
							<input type="number" name="min_sessions" min="0" value="<?php echo esc_attr( $filter['min_sessions'] ); ?>" class="small-text">
						</label>
					</div>
					<div class="caidel-card-actions caidel-actions-left">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Show results', 'caidel' ); ?></button>
						<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=caidel-suggestions' ) ); ?>"><?php esc_html_e( 'Reset', 'caidel' ); ?></a>
						<?php if ( $narrowed ) : ?>
							<button type="button" class="button" id="caidel-suggest-bulk">
								<?php
								/* translators: %d: drafts shown. */
								printf( esc_html__( 'Accept all %d shown', 'caidel' ), (int) $shown );
								?>
							</button>
						<?php endif; ?>
					</div>
					<p class="caidel-helper-text">
						<?php
						printf(
							/* translators: 1: shown, 2: pending. */
							esc_html__( 'Showing %1$d of %2$d. Accepting in bulk is offered only over a narrowed list, never over everything.', 'caidel' ),
							(int) $shown,
							(int) $pending
						);
						?>
					</p>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * One pending draft: the product, its evidence, and the three decisions.
	 *
	 * @param array $row Draft from the backend.
	 * @param bool  $expanded Whether the diff starts open.
	 */
	private function render_suggestion( array $row, $expanded = false ) {
		$product_id = (int) $row['productId'];
		$field      = 'short_description' === $row['field'] ? 'short_description' : 'description';
		$product    = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		$current    = $product ? Caidel_Suggestions::current_text( $product, $field ) : '';
		$stale      = $product && hash( 'sha256', $current ) !== (string) $row['baselineHash'];
		$proposed   = isset( $row['proposedText'] ) ? (string) $row['proposedText'] : '';
		$withheld   = isset( $row['withheldReason'] ) ? (string) $row['withheldReason'] : '';
		$drafted    = ! empty( $row['drafted'] ) && '' !== $proposed;
		$sessions   = $this->suggestion_sessions( $row );
		?>
		<div class="caidel-card caidel-suggestion" data-suggestion-id="<?php echo esc_attr( $row['id'] ); ?>" data-drafted="<?php echo $drafted ? '1' : '0'; ?>">
			<div class="caidel-card-body">
				<div class="caidel-suggestion__head">
					<div>
						<strong class="caidel-suggestion__name">
							<?php if ( $product ) : ?>
								<a href="<?php echo esc_url( get_edit_post_link( $product_id ) ); ?>"><?php echo esc_html( $row['productName'] ); ?></a>
							<?php else : ?>
								<?php echo esc_html( $row['productName'] ); ?>
							<?php endif; ?>
						</strong>
						<span class="caidel-suggestion__field"><?php echo esc_html( 'short_description' === $field ? __( 'short description', 'caidel' ) : __( 'description', 'caidel' ) ); ?></span>
					</div>
					<div class="caidel-suggestion__meta">
						<?php echo esc_html( $this->evidence_sentence( $row ) ); ?>
						<span class="caidel-suggestion__impact" title="<?php esc_attr_e( 'Impact: shoppers affected, weighted by outcome. Higher first.', 'caidel' ); ?>">
							<?php
							/* translators: %s: impact score. */
							printf( esc_html__( 'impact %s', 'caidel' ), esc_html( number_format_i18n( (float) $row['impact'], 1 ) ) );
							?>
						</span>
					</div>
				</div>

				<p class="caidel-suggestion__terms">
					<?php esc_html_e( 'Words shoppers used that the text does not:', 'caidel' ); ?>
					<?php foreach ( (array) $row['missingTerms'] as $term ) : ?>
						<code><?php echo esc_html( $term ); ?></code>
					<?php endforeach; ?>
				</p>

				<?php if ( $stale ) : ?>
					<p class="caidel-helper-text caidel-error"><?php esc_html_e( 'The product\'s text has changed since this was written. It will be drafted again on the next look; it cannot be applied as it is.', 'caidel' ); ?></p>
				<?php endif; ?>

				<?php if ( '' !== $withheld ) : ?>
					<p class="caidel-suggestion__withheld">
						<?php
						/* translators: %s: reason. */
						printf( esc_html__( 'A draft was written and withheld: %s. The evidence stands; the wording needs a person.', 'caidel' ), esc_html( $withheld ) );
						?>
					</p>
				<?php elseif ( ! $drafted ) : ?>
					<p class="caidel-helper-text"><em><?php esc_html_e( 'No text has been drafted for this yet.', 'caidel' ); ?></em></p>
				<?php endif; ?>

				<details class="caidel-suggestion__details" <?php echo $drafted && $expanded ? 'open' : ''; ?>>
					<summary><?php caidel_icon( 'chevron', array( 'class' => 'caidel-more__chevron' ) ); ?><?php esc_html_e( 'Evidence and proposed text', 'caidel' ); ?></summary>

					<?php if ( $drafted ) : ?>
						<?php if ( ! empty( $row['rewrite'] ) ) : ?>
							<p class="caidel-helper-text caidel-rules-notice"><?php esc_html_e( 'This draft replaces the current text rather than adding to it. Read it as a replacement.', 'caidel' ); ?></p>
						<?php endif; ?>
						<h4><?php esc_html_e( 'Change', 'caidel' ); ?></h4>
						<?php
						$diff = wp_text_diff(
							$current,
							$proposed,
							array(
								'title_left'  => __( 'Now', 'caidel' ),
								'title_right' => __( 'Proposed', 'caidel' ),
							)
						);
						if ( $diff ) {
							echo wp_kses_post( $diff );
						} else {
							echo '<p>' . esc_html( $proposed ) . '</p>';
						}
						?>
						<?php if ( ! empty( $row['rationale'] ) ) : ?>
							<h4><?php esc_html_e( 'Why', 'caidel' ); ?></h4>
							<p><?php echo esc_html( $row['rationale'] ); ?></p>
						<?php endif; ?>
					<?php elseif ( '' !== $current ) : ?>
						<h4><?php esc_html_e( 'Current text', 'caidel' ); ?></h4>
						<p><?php echo esc_html( $current ); ?></p>
					<?php endif; ?>

					<h4><?php esc_html_e( 'What shoppers typed', 'caidel' ); ?></h4>
					<?php $this->render_evidence_table( $row ); ?>
				</details>

				<div class="caidel-suggestion__decide">
					<?php if ( $drafted && ! $stale ) : ?>
						<button type="button" class="button button-primary caidel-suggest-accept"><?php esc_html_e( 'Accept', 'caidel' ); ?></button>
						<button type="button" class="button caidel-suggest-modify"><?php esc_html_e( 'Modify', 'caidel' ); ?></button>
					<?php endif; ?>
					<button type="button" class="button caidel-suggest-deny"><?php esc_html_e( 'Decline', 'caidel' ); ?></button>
				</div>

				<div class="caidel-suggestion__modify" hidden>
					<textarea rows="8" class="large-text caidel-suggest-text"><?php echo esc_textarea( $drafted ? $proposed : $current ); ?></textarea>
					<p class="caidel-helper-text"><?php esc_html_e( 'Your text replaces the field as written. Plain paragraphs; formatting is not kept.', 'caidel' ); ?></p>
					<button type="button" class="button button-primary caidel-suggest-modify-save"><?php esc_html_e( 'Apply my text', 'caidel' ); ?></button>
					<button type="button" class="button caidel-suggest-cancel"><?php esc_html_e( 'Cancel', 'caidel' ); ?></button>
				</div>

				<div class="caidel-suggestion__deny" hidden>
					<input type="text" class="regular-text caidel-suggest-reason" maxlength="200" placeholder="<?php esc_attr_e( 'Why not? (optional — it stops this claim coming back, and it is the most useful thing you can tell us)', 'caidel' ); ?>">
					<button type="button" class="button caidel-suggest-deny-confirm"><?php esc_html_e( 'Decline this', 'caidel' ); ?></button>
					<button type="button" class="button caidel-suggest-cancel"><?php esc_html_e( 'Cancel', 'caidel' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * One applied suggestion and what happened since.
	 *
	 * @param array $row Draft from the backend.
	 */
	private function render_applied_suggestion( array $row ) {
		$product_id = (int) $row['productId'];
		$meta       = get_post_meta( $product_id, Caidel_Suggestions::META, true );
		$can_undo   = is_array( $meta ) && isset( $meta['id'] ) && (string) $row['id'] === (string) $meta['id'];
		$outcome    = isset( $row['outcome'] ) && is_array( $row['outcome'] ) ? $row['outcome'] : null;
		?>
		<div class="caidel-card caidel-suggestion caidel-suggestion--applied" data-suggestion-id="<?php echo esc_attr( $row['id'] ); ?>">
			<div class="caidel-card-body">
				<div class="caidel-suggestion__head">
					<div>
						<strong class="caidel-suggestion__name"><a href="<?php echo esc_url( get_edit_post_link( $product_id ) ); ?>"><?php echo esc_html( $row['productName'] ); ?></a></strong>
						<span class="caidel-suggestion__field">
							<?php
							echo esc_html(
								'modified' === $row['status']
									? __( 'applied with your edits', 'caidel' )
									: __( 'applied as proposed', 'caidel' )
							);
							?>
							<?php if ( ! empty( $row['appliedAt'] ) ) : ?>
								· <?php echo esc_html( $this->relative_time( $row['appliedAt'] ) ); ?>
							<?php endif; ?>
						</span>
					</div>
					<div class="caidel-suggestion__meta">
						<?php
						if ( $outcome && (int) $outcome['searchedAgain'] > 0 ) {
							printf(
								/* translators: 1: phrases now found, 2: phrases searched again. */
								esc_html__( 'Since applied: %1$d of %2$d of its search phrases have been typed again and now find the product.', 'caidel' ),
								(int) $outcome['nowFound'],
								(int) $outcome['searchedAgain']
							);
						} else {
							esc_html_e( 'Since applied: none of its search phrases have been typed again yet.', 'caidel' );
						}
						?>
					</div>
				</div>
				<?php if ( $can_undo ) : ?>
					<div class="caidel-suggestion__decide">
						<button type="button" class="button caidel-suggest-undo"><?php esc_html_e( 'Put the old text back', 'caidel' ); ?></button>
						<span class="caidel-helper-text"><?php esc_html_e( 'The product\'s revision history also has every version.', 'caidel' ); ?></span>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The evidence clusters as a table.
	 *
	 * @param array $row Draft.
	 */
	private function render_evidence_table( array $row ) {
		?>
		<table class="widefat striped caidel-viewer-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Searches', 'caidel' ); ?></th>
					<th><?php esc_html_e( 'Shoppers', 'caidel' ); ?></th>
					<th><?php esc_html_e( 'Between', 'caidel' ); ?></th>
					<th><?php esc_html_e( 'Outcome', 'caidel' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( (array) $row['evidence'] as $cluster ) : ?>
					<?php
					if ( ! is_array( $cluster ) ) {
						continue;
					}
					$phrases = array();
					foreach ( isset( $cluster['phrases'] ) ? (array) $cluster['phrases'] : array() as $phrase ) {
						if ( is_array( $phrase ) && isset( $phrase['phrase'] ) ) {
							$phrases[] = sprintf( '“%s” ×%d', $phrase['phrase'], (int) $phrase['count'] );
						}
					}
					?>
					<tr>
						<td>
							<?php echo esc_html( implode( ', ', $phrases ) ); ?>
							<?php if ( ! empty( $cluster['term'] ) ) : ?>
								<br><span class="caidel-helper-text">
									<?php
									printf(
										/* translators: %s: the shop's own term from the Vocabulary screen. */
										esc_html__( 'your term: “%s”', 'caidel' ),
										esc_html( $cluster['term'] )
									);
									?>
									<?php if ( ! empty( $cluster['agents'] ) ) : ?>
										·
										<?php
										printf(
											/* translators: %d: searches by shopping agents. */
											esc_html( _n( '%d by a shopping agent', '%d by shopping agents', (int) $cluster['agents'], 'caidel' ) ),
											(int) $cluster['agents']
										);
										?>
									<?php endif; ?>
								</span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( isset( $cluster['sessions'] ) ? (int) $cluster['sessions'] : 0 ); ?></td>
						<td><?php echo esc_html( $this->date_span( $cluster ) ); ?></td>
						<td>
							<?php
							echo esc_html(
								isset( $cluster['outcome'] ) && 'found' === $cluster['outcome']
									? __( 'found this product, though its text never uses their words', 'caidel' )
									: __( 'found nothing', 'caidel' )
							);
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * "14 searches by 9 shoppers, 5 found nothing, 4 led to a basket".
	 *
	 * @param array $row Draft.
	 * @return string
	 */
	private function evidence_sentence( array $row ) {
		$searches = 0;
		$none     = 0;
		$basket   = 0;

		foreach ( (array) $row['evidence'] as $cluster ) {
			if ( ! is_array( $cluster ) ) {
				continue;
			}

			$searches += isset( $cluster['searches'] ) ? (int) $cluster['searches'] : 0;

			if ( isset( $cluster['outcome'] ) && 'basketed' === $cluster['outcome'] ) {
				$basket += isset( $cluster['sessions'] ) ? (int) $cluster['sessions'] : 0;
			} else {
				$none += isset( $cluster['sessions'] ) ? (int) $cluster['sessions'] : 0;
			}
		}

		$parts = array(
			sprintf(
				/* translators: 1: searches, 2: shoppers. */
				__( '%1$d searches by %2$d shoppers', 'caidel' ),
				$searches,
				$this->suggestion_sessions( $row )
			),
		);

		if ( $none ) {
			/* translators: %d: shoppers. */
			$parts[] = sprintf( __( '%d found nothing', 'caidel' ), $none );
		}

		if ( $basket ) {
			/* translators: %d: shoppers. */
			$parts[] = sprintf( __( '%d put it in the basket', 'caidel' ), $basket );
		}

		return implode( ', ', $parts );
	}

	/**
	 * Distinct shoppers across a draft's clusters, as the backend counted them.
	 *
	 * @param array $row Draft.
	 * @return int
	 */
	private function suggestion_sessions( array $row ) {
		$total = 0;

		foreach ( (array) $row['evidence'] as $cluster ) {
			if ( is_array( $cluster ) && isset( $cluster['sessions'] ) ) {
				$total += (int) $cluster['sessions'];
			}
		}

		return $total;
	}

	/**
	 * "3 Sep – 9 Sep 2026" from a cluster's first and last day.
	 *
	 * @param array $cluster Cluster or gap.
	 * @return string
	 */
	private function date_span( array $cluster ) {
		$first = isset( $cluster['first'] ) ? strtotime( $cluster['first'] ) : false;
		$last  = isset( $cluster['last'] ) ? strtotime( $cluster['last'] ) : false;

		if ( ! $first || ! $last ) {
			return '';
		}

		$format = get_option( 'date_format' );

		return $first === $last
			? date_i18n( $format, $first )
			: date_i18n( $format, $first ) . ' – ' . date_i18n( $format, $last );
	}

	/**
	 * "2 hours ago" from a backend timestamp.
	 *
	 * @param string $stamp ISO-8601 UTC.
	 * @return string
	 */
	private function relative_time( $stamp ) {
		$time = strtotime( (string) $stamp );

		if ( ! $time ) {
			return '';
		}

		/* translators: %s: human time difference. */
		return sprintf( __( '%s ago', 'caidel' ), human_time_diff( $time, time() ) );
	}

	/**
	 * The filter from the query string.
	 *
	 * @return array
	 */
	private function suggestions_filter() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Narrowing a read-only list.
		return array(
			'category'     => isset( $_GET['category'] ) ? absint( $_GET['category'] ) : 0,
			'min_sessions' => isset( $_GET['min_sessions'] ) ? absint( $_GET['min_sessions'] ) : 0,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Pending drafts narrowed by category and evidence.
	 *
	 * @param array $pending Drafts.
	 * @param array $filter  Filter.
	 * @return array
	 */
	private function filter_suggestions( array $pending, array $filter ) {
		$out = array();

		foreach ( $pending as $row ) {
			if ( ! is_array( $row ) || empty( $row['productId'] ) ) {
				continue;
			}

			if ( $filter['min_sessions'] > 0 && $this->suggestion_sessions( $row ) < $filter['min_sessions'] ) {
				continue;
			}

			if ( $filter['category'] > 0 ) {
				$terms = get_the_terms( (int) $row['productId'], 'product_cat' );
				$ids   = array();

				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					$ids[] = (int) $term->term_id;
					$ids   = array_merge( $ids, array_map( 'intval', get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) ) );
				}

				if ( ! in_array( $filter['category'], $ids, true ) ) {
					continue;
				}
			}

			$out[] = $row;
		}

		return $out;
	}

	/**
	 * Render the Agents screen.
	 */
	public function render_agents_page() {
		$instructions = Caidel_Agent_Rules::all( 'instruction' );
		$policies     = Caidel_Agent_Rules::all( 'policy' );
		$preferences  = Caidel_Agent_Rules::all( 'preference' );
		$connected    = Caidel_Sync_Signup::is_connected();
		?>
		<div class="wrap caidel-wrap">
			<?php $this->render_page_header( __( 'Agents', 'caidel' ), __( 'Your instructions, private policies and ranking preferences for the assistant — for the whole shop or for chosen categories. Text shapes what it says; nothing here can make a product fit that does not.', 'caidel' ) ); ?>

			<?php if ( ! $connected ) : ?>
				<p class="caidel-helper-text caidel-error"><?php esc_html_e( 'This shop is not connected to CAIDEL yet, so nothing here reaches the assistant. Rules are kept and sent when you connect in Settings.', 'caidel' ); ?></p>
			<?php endif; ?>

			<p id="caidel-rules-status" class="caidel-helper-text" aria-live="polite"></p>

			<?php
			// One card open: the first, which is also the one flagged when the
			// categories are crowded; the browser remembers a different choice
			// after that.
			$open = 'instructions';
			$this->render_instructions_card( $instructions, 'instructions' === $open );
			$this->render_policies_card( $policies, 'policies' === $open );
			$this->render_preferences_card( $preferences, 'preferences' === $open );
			$this->render_agents_card( 'agents' === $open );
			$this->render_automations_card( 'automations' === $open );
			?>
		</div>
		<?php
	}

	/**
	 * The ranking preferences card: what the assistant should lean towards.
	 *
	 * Structured on purpose (decision D-5). "Bundles first" is a request about
	 * order, and order is decided by retrieval before the model reads
	 * anything, so a sentence in the prompt could only be obeyed, ignored, or
	 * obeyed by inventing a reason — with no way to tell which. A control with
	 * a strength is applied to the ranking itself, moves a matching product a
	 * bounded number of places, never past a clearly better match, and the
	 * answer says so (decision D-6). Because it is deterministic, the
	 * Dashboard can report how often it did anything.
	 *
	 * @param WP_Post[] $rules Published preferences.
	 * @param bool      $open Whether the card starts open.
	 */
	private function render_preferences_card( array $rules, $open = false ) {
		?>
		<?php
		$this->render_acc_open(
			array(
				'id'    => 'caidel-preferences',
				'title' => __( 'Ranking preferences', 'caidel' ),
				/* translators: 1: preferences held, 2: preferences allowed. */
				'meta'  => sprintf( __( '%1$s of %2$s preferences', 'caidel' ), number_format_i18n( count( $rules ) ), number_format_i18n( Caidel_Agent_Rules::MAX_PREFERENCES ) ),
				'open'  => $open,
			)
		);
		?>
			<div class="caidel-card-body">
				<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Lean towards bundles, sale items, a category or in-stock products when several fit. A preference reorders good matches; it never adds a product or hides a better one. Applies to advice and chat, not to the search box.', 'caidel' ); ?></p>
				<?php $this->render_more( __( 'It is disclosed', 'caidel' ), __( 'An answer whose order a preference changed says so, to shoppers and to agents. An admitted nudge keeps the assistant worth trusting; a discovered one gets everything it says discounted.', 'caidel' ) ); ?>

				<?php $this->render_rule_list( $rules, 'preference' ); ?>

				<form class="caidel-rule-form caidel-rule-form--preference" data-rule-type="preference">
					<input type="hidden" name="rule_id" value="0" />
					<h3 class="caidel-rule-form__title">
						<?php
						printf(
							/* translators: 1: preferences held, 2: preferences allowed. */
							esc_html__( 'Add a preference (%1$d of %2$d)', 'caidel' ),
							count( $rules ),
							(int) Caidel_Agent_Rules::MAX_PREFERENCES
						);
						?>
					</h3>

					<div class="caidel-row">
						<div class="caidel-row-label"><label for="caidel-preference-control"><?php esc_html_e( 'Favour', 'caidel' ); ?></label></div>
						<div class="caidel-row-content">
							<select id="caidel-preference-control" name="control">
								<?php foreach ( Caidel_Agent_Rules::CONTROLS as $control ) : ?>
									<option value="<?php echo esc_attr( $control ); ?>"><?php echo esc_html( Caidel_Agent_Rules::control_label( $control ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<fieldset class="caidel-preference__targets" id="caidel-preference-targets" disabled>
								<legend class="screen-reader-text"><?php esc_html_e( 'Category to favour', 'caidel' ); ?></legend>
								<ul class="caidel-scope__checklist">
									<?php
									// The same checklist the scope control uses. The two
									// lists in this form are told apart by their fieldset,
									// not by field name, because the JavaScript reads them
									// rather than the form being posted.
									if ( taxonomy_exists( 'product_cat' ) ) {
										wp_terms_checklist(
											0,
											array(
												'taxonomy' => 'product_cat',
												'checked_ontop' => false,
												'echo'     => true,
											)
										);
									}
									?>
								</ul>
								<p class="caidel-helper-text"><?php esc_html_e( 'Products in these categories move up when they already match.', 'caidel' ); ?></p>
							</fieldset>
						</div>
					</div>

					<div class="caidel-row">
						<div class="caidel-row-label"><?php esc_html_e( 'How strongly', 'caidel' ); ?></div>
						<div class="caidel-row-content caidel-scope">
							<?php foreach ( Caidel_Agent_Rules::STRENGTHS as $strength ) : ?>
								<label class="caidel-scope__option"><input type="radio" name="strength" value="<?php echo esc_attr( $strength ); ?>" <?php checked( 'medium' === $strength ); ?> /> <?php echo esc_html( Caidel_Agent_Rules::strength_label( $strength ) ); ?></label>
							<?php endforeach; ?>
							<p class="caidel-helper-text"><?php esc_html_e( 'How far a matching product may move up. However strong, it never passes a product that fits clearly better.', 'caidel' ); ?></p>
						</div>
					</div>

					<div class="caidel-row">
						<div class="caidel-row-label"><label for="caidel-preference-title"><?php esc_html_e( 'Label', 'caidel' ); ?></label></div>
						<div class="caidel-row-content">
							<input id="caidel-preference-title" type="text" name="title" class="regular-text" maxlength="120" placeholder="<?php esc_attr_e( 'Optional — written for you if left blank', 'caidel' ); ?>" />
							<p class="caidel-helper-text"><?php esc_html_e( 'Shown to shoppers and agents when the preference changed an answer\'s order.', 'caidel' ); ?></p>
						</div>
					</div>

					<?php $this->render_scope_control( 'preference', false ); ?>

					<div class="caidel-row">
						<div class="caidel-row-label"><label for="caidel-preference-priority"><?php esc_html_e( 'Priority', 'caidel' ); ?></label></div>
						<div class="caidel-row-content">
							<input id="caidel-preference-priority" type="number" name="priority" min="0" max="999" value="10" class="small-text" />
							<p class="caidel-helper-text"><?php esc_html_e( 'Order on this screen only.', 'caidel' ); ?></p>
						</div>
					</div>

					<div class="caidel-card-actions">
						<button type="button" class="button caidel-rule-cancel" hidden><?php esc_html_e( 'Cancel', 'caidel' ); ?></button>
						<button type="submit" class="button button-primary caidel-rule-save"><?php esc_html_e( 'Save preference', 'caidel' ); ?></button>
					</div>
				</form>
			</div>
		<?php
		$this->render_acc_close();
	}

	/**
	 * The instructions card: existing rules and the form for the next one.
	 *
	 * @param WP_Post[] $rules Published instructions.
	 * @param bool      $open Whether the card starts open.
	 */
	private function render_instructions_card( array $rules, $open = false ) {
		$has_global = false;

		foreach ( $rules as $rule ) {
			if ( 'all' === Caidel_Agent_Rules::scope_of( $rule->ID ) ) {
				$has_global = true;
			}
		}

		$crowded = $this->crowded_categories( $rules );
		?>
		<?php
		$this->render_acc_open(
			array(
				'id'        => 'caidel-instructions',
				'title'     => __( 'Instructions', 'caidel' ),
				'meta'      => $has_global
					/* translators: %s: number of instructions. */
					? sprintf( _n( '%s instruction · one everywhere', '%s instructions · one everywhere', count( $rules ), 'caidel' ), number_format_i18n( count( $rules ) ) )
					/* translators: %s: number of instructions. */
					: sprintf( _n( '%s instruction', '%s instructions', count( $rules ), 'caidel' ), number_format_i18n( count( $rules ) ) ),
				'pills'     => $crowded ? array( array( __( 'crowded', 'caidel' ), 'warning' ) ) : array(),
				'open'      => $open,
				'attention' => (bool) $crowded,
			)
		);
		?>
			<div class="caidel-card-body">
				<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'What the assistant should do when it answers: the tone to take, what to ask first, what to mention, what to leave alone. One instruction can apply everywhere; others only when the answer involves chosen categories. The everywhere one is also shared with outside AI agents as the shop\'s request.', 'caidel' ); ?></p>

				<?php if ( $crowded ) : ?>
					<p class="caidel-helper-text caidel-rules-notice">
						<?php
						printf(
							/* translators: %s: category names. */
							esc_html__( 'More than two instructions apply to: %s. Only the two with the lowest priority numbers are used for one answer.', 'caidel' ),
							esc_html( implode( ', ', $crowded ) )
						);
						?>
					</p>
				<?php endif; ?>

				<?php $this->render_rule_list( $rules, 'instruction' ); ?>

				<form class="caidel-rule-form" data-rule-type="instruction" data-global-chars="<?php echo esc_attr( Caidel_Agent_Rules::GLOBAL_CHARS ); ?>" data-category-chars="<?php echo esc_attr( Caidel_Agent_Rules::CATEGORY_CHARS ); ?>">
					<input type="hidden" name="rule_id" value="0" />
					<h3 class="caidel-rule-form__title"><?php esc_html_e( 'Add an instruction', 'caidel' ); ?></h3>

					<div class="caidel-row">
						<div class="caidel-row-label"><label for="caidel-instruction-text"><?php esc_html_e( 'Instruction', 'caidel' ); ?></label></div>
						<div class="caidel-row-content">
							<textarea id="caidel-instruction-text" name="text" rows="4" class="large-text" maxlength="<?php echo esc_attr( Caidel_Agent_Rules::GLOBAL_CHARS ); ?>" placeholder="<?php esc_attr_e( 'Ask what skin type the shopper has before recommending a serum. Never suggest more than two products for a first-time buyer.', 'caidel' ); ?>"></textarea>
							<p class="caidel-helper-text caidel-rules-counter"><span class="caidel-rules-count">0</span> / <span class="caidel-rules-cap"><?php echo esc_html( Caidel_Agent_Rules::GLOBAL_CHARS ); ?></span></p>
						</div>
					</div>

					<?php $this->render_scope_control( 'instruction', $has_global ); ?>

					<div class="caidel-row">
						<div class="caidel-row-label"><label for="caidel-instruction-priority"><?php esc_html_e( 'Priority', 'caidel' ); ?></label></div>
						<div class="caidel-row-content">
							<input id="caidel-instruction-priority" type="number" name="priority" min="0" max="999" value="10" class="small-text" />
							<p class="caidel-helper-text"><?php esc_html_e( 'Lower goes first when several category instructions apply to one answer. Ignored for the everywhere instruction.', 'caidel' ); ?></p>
						</div>
					</div>

					<div class="caidel-card-actions">
						<button type="button" class="button caidel-rule-cancel" hidden><?php esc_html_e( 'Cancel', 'caidel' ); ?></button>
						<button type="submit" class="button button-primary caidel-rule-save"><?php esc_html_e( 'Save instruction', 'caidel' ); ?></button>
					</div>
				</form>
			</div>
		<?php
		$this->render_acc_close();
	}

	/**
	 * The private policies card.
	 *
	 * @param WP_Post[] $rules Published policies.
	 * @param bool      $open Whether the card starts open.
	 */
	private function render_policies_card( array $rules, $open = false ) {
		?>
		<?php
		$this->render_acc_open(
			array(
				'id'    => 'caidel-policies',
				'title' => __( 'Private policies', 'caidel' ),
				/* translators: 1: policies held, 2: policies allowed. */
				'meta'  => sprintf( __( '%1$s of %2$s policies', 'caidel' ), number_format_i18n( count( $rules ) ), number_format_i18n( Caidel_Agent_Rules::MAX_POLICIES ) ),
				'open'  => $open,
			)
		);
		?>
			<div class="caidel-card-body">
				<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Guidance the assistant should know and shoppers should not read: the returns exception you make for opened serums, which supplier is slow this month, what to say about a discontinued line. Read when answering; never quoted, cited or shown.', 'caidel' ); ?></p>
				<?php $this->render_more( __( 'The honest limit', 'caidel' ), __( 'A private policy is a note to the assistant, not a vault. It can make the assistant say the right thing; it cannot guarantee a determined shopper never gets it to paraphrase the note. Put nothing here you could not bear a customer to hear, and nothing personal about anyone.', 'caidel' ) ); ?>

				<?php $this->render_rule_list( $rules, 'policy' ); ?>

				<form class="caidel-rule-form" data-rule-type="policy" data-global-chars="<?php echo esc_attr( Caidel_Agent_Rules::POLICY_CHARS ); ?>" data-category-chars="<?php echo esc_attr( Caidel_Agent_Rules::POLICY_CHARS ); ?>">
					<input type="hidden" name="rule_id" value="0" />
					<h3 class="caidel-rule-form__title">
						<?php
						printf(
							/* translators: 1: policies held, 2: policies allowed. */
							esc_html__( 'Add a policy (%1$d of %2$d)', 'caidel' ),
							count( $rules ),
							(int) Caidel_Agent_Rules::MAX_POLICIES
						);
						?>
					</h3>

					<div class="caidel-row">
						<div class="caidel-row-label"><label for="caidel-policy-title"><?php esc_html_e( 'Label', 'caidel' ); ?></label></div>
						<div class="caidel-row-content">
							<input id="caidel-policy-title" type="text" name="title" class="regular-text" maxlength="120" placeholder="<?php esc_attr_e( 'Serum returns exception', 'caidel' ); ?>" />
							<p class="caidel-helper-text"><?php esc_html_e( 'For you. The assistant reads the body, not the label.', 'caidel' ); ?></p>
						</div>
					</div>

					<div class="caidel-row">
						<div class="caidel-row-label"><label for="caidel-policy-text"><?php esc_html_e( 'Policy', 'caidel' ); ?></label></div>
						<div class="caidel-row-content">
							<textarea id="caidel-policy-text" name="text" rows="8" class="large-text" maxlength="<?php echo esc_attr( Caidel_Agent_Rules::POLICY_CHARS ); ?>"></textarea>
							<p class="caidel-helper-text caidel-rules-counter"><span class="caidel-rules-count">0</span> / <span class="caidel-rules-cap"><?php echo esc_html( Caidel_Agent_Rules::POLICY_CHARS ); ?></span></p>
						</div>
					</div>

					<?php $this->render_scope_control( 'policy', false ); ?>

					<div class="caidel-card-actions">
						<button type="button" class="button caidel-rule-cancel" hidden><?php esc_html_e( 'Cancel', 'caidel' ); ?></button>
						<button type="submit" class="button button-primary caidel-rule-save"><?php esc_html_e( 'Save policy', 'caidel' ); ?></button>
					</div>
				</form>
			</div>
		<?php
		$this->render_acc_close();
	}

	/**
	 * The "From your agents" tab: the reporting agents, and what they wrote.
	 *
	 * A report filed under AI Operator → Automations is a report nobody
	 * reads, so reports live on the Dashboard: the morning briefing, the
	 * restock list, what the review moderator did. They used to sit above
	 * every tab, where they pushed the tab the merchant had actually asked for
	 * below the fold, and where an empty card said only "Run one now:" and a
	 * row of names — a merchant could not tell it was a place for results.
	 *
	 * The tab leads with the agents that write reports, one card each, saying
	 * what the agent does, when it runs and when it last did, with the button
	 * to run it; the reports follow. Empty, it says what will appear and how.
	 */
	private function render_reports_tab() {
		$reason = Caidel_Operator::unavailable_reason();

		if ( '' !== $reason ) {
			?>
			<div class="caidel-card caidel-mt-16">
				<div class="caidel-card-body">
					<p class="caidel-mt-0"><?php echo esc_html( $reason ); ?></p>
				</div>
			</div>
			<?php
			return;
		}

		$reports     = Caidel_Operator::reports( 8 );
		$automations = Caidel_Operator::automations();
		$scheduled   = array();

		foreach ( is_wp_error( $automations ) ? array() : (array) $automations as $automation ) {
			if ( ! is_array( $automation ) || 0 !== strpos( (string) $automation['trigger'], 'schedule:' ) ) {
				continue;
			}

			$scheduled[] = $automation;
		}

		$settings_url = admin_url( 'admin.php?page=caidel-agents#caidel-automations' );
		?>
		<div class="caidel-card caidel-mt-16" id="caidel-reports">
			<h2><?php caidel_icon( 'spark', array( 'class' => 'caidel-h2__icon' ) ); ?><?php esc_html_e( 'Agents that report to you', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<p class="caidel-helper-text caidel-mt-0">
					<?php esc_html_e( 'Each one looks at the shop on a schedule and writes you a short report, which appears below. Running one now does not wait for its schedule; it takes a minute or two and uses credits like any run.', 'caidel' ); ?>
				</p>
				<p id="caidel-reports-status" class="caidel-helper-text" aria-live="polite"></p>

				<?php if ( is_wp_error( $automations ) ) : ?>
					<p class="caidel-helper-text caidel-error"><?php echo esc_html( $automations->get_error_message() ); ?></p>
				<?php elseif ( ! $scheduled ) : ?>
					<p><?php esc_html_e( 'No agent writes reports yet.', 'caidel' ); ?></p>
				<?php else : ?>
					<ul class="caidel-agent-cards">
						<?php foreach ( $scheduled as $automation ) : ?>
							<li class="caidel-agent-card">
								<div class="caidel-agent-card__head">
									<strong><?php echo esc_html( $automation['name'] ); ?></strong>
									<span class="caidel-pill caidel-pill--<?php echo empty( $automation['enabled'] ) ? 'neutral' : 'success'; ?>">
										<?php
										if ( empty( $automation['enabled'] ) ) {
											esc_html_e( 'only when you run it', 'caidel' );
										} elseif ( 'schedule:weekly' === $automation['trigger'] ) {
											esc_html_e( 'weekly', 'caidel' );
										} else {
											esc_html_e( 'daily', 'caidel' );
										}
										?>
									</span>
								</div>
								<p class="caidel-agent-card__does"><?php echo esc_html( isset( $automation['does'] ) ? $automation['does'] : '' ); ?></p>
								<p class="caidel-helper-text">
									<?php
									if ( ! empty( $automation['lastRunAt'] ) ) {
										/* translators: %s: relative time. */
										printf( esc_html__( 'Last ran %s.', 'caidel' ), esc_html( $this->relative_time( $automation['lastRunAt'] ) ) );
									} else {
										esc_html_e( 'Has not run yet.', 'caidel' );
									}
									?>
								</p>
								<p class="caidel-agent-card__actions">
									<button type="button" class="button caidel-run-now" data-automation="<?php echo esc_attr( $automation['id'] ); ?>" data-status="#caidel-reports-status"><?php esc_html_e( 'Run now', 'caidel' ); ?></button>
								</p>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<p class="caidel-helper-text">
					<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Switch them on, set their schedule or give them instructions under Agents → Automations', 'caidel' ); ?></a>
				</p>
			</div>
		</div>

		<div class="caidel-card">
			<h2><?php esc_html_e( 'Latest reports', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<?php if ( is_wp_error( $reports ) ) : ?>
					<p class="caidel-mt-0 caidel-error"><?php echo esc_html( $reports->get_error_message() ); ?></p>
				<?php elseif ( ! $reports ) : ?>
					<p class="caidel-mt-0"><?php esc_html_e( 'No reports yet. When one of the agents above runs — on its schedule, or because you pressed Run now — what it wrote appears here, newest first.', 'caidel' ); ?></p>
				<?php else : ?>
					<?php foreach ( $reports as $report ) : ?>
						<article class="caidel-report">
							<div class="caidel-report__head">
								<strong><?php echo esc_html( $report['title'] ); ?></strong>
								<span class="caidel-helper-text"><?php echo esc_html( $this->relative_time( $report['at'] ) ); ?></span>
								<a class="caidel-helper-text" href="<?php echo esc_url( admin_url( 'admin.php?page=caidel-operator&view=automations&thread=' . rawurlencode( $report['threadId'] ) ) ); ?>"><?php esc_html_e( 'open the run', 'caidel' ); ?></a>
							</div>
							<div class="caidel-report__body" data-caidel-markdown><?php echo esc_html( $report['text'] ); ?></div>
						</article>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The merchant's own agents: a list and a form.
	 *
	 * Groups, triggers and limits come from the backend with the list, so the
	 * form never disagrees with what the backend will accept.
	 *
	 * @param bool $open Whether the card starts open.
	 */
	private function render_agents_card( $open = false ) {
		$reason = Caidel_Operator::unavailable_reason();
		$data   = '' === $reason ? Caidel_Operator::agents() : array();
		$agents = is_array( $data ) && isset( $data['agents'] ) ? (array) $data['agents'] : array();
		$groups = is_array( $data ) && isset( $data['groups'] ) ? (array) $data['groups'] : array();
		$trigs  = is_array( $data ) && isset( $data['triggers'] ) ? (array) $data['triggers'] : array();
		$days   = is_array( $data ) && isset( $data['weekdays'] ) ? (array) $data['weekdays'] : array();
		$limits = is_array( $data ) && isset( $data['limits'] ) ? (array) $data['limits'] : array();
		$max    = isset( $limits['maxAgents'] ) ? (int) $limits['maxAgents'] : 10;
		?>
		<?php
		$enabled = count( array_filter( $agents, static fn( $a ) => ! empty( $a['enabled'] ) ) );

		$this->render_acc_open(
			array(
				'id'    => 'caidel-agents',
				'title' => __( 'Your own agents', 'caidel' ),
				'meta'  => '' === $reason
					/* translators: 1: agents, 2: agents allowed, 3: agents switched on. */
					? sprintf( __( '%1$s of %2$s agents · %3$s on', 'caidel' ), number_format_i18n( count( $agents ) ), number_format_i18n( $max ), number_format_i18n( $enabled ) )
					: '',
				'pills' => '' === $reason ? array() : array( array( __( 'unavailable', 'caidel' ), 'danger' ) ),
				'open'  => $open,
			)
		);
		?>
			<div class="caidel-card-body">
				<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Write what an agent should do, in your own words; choose when it runs and what it may look at and change. Everything it changes goes through the same approval and the same log as the operator, and it can never refund, delete, or mark anything as spam. Each run uses credits, so runs per day are capped.', 'caidel' ); ?></p>

				<?php if ( '' !== $reason ) : ?>
					<p class="caidel-helper-text caidel-error"><?php echo esc_html( $reason ); ?></p>
				<?php elseif ( is_wp_error( $data ) ) : ?>
					<p class="caidel-helper-text caidel-error"><?php echo esc_html( $data->get_error_message() ); ?></p>
				<?php else : ?>
					<p id="caidel-agent-status" class="caidel-helper-text" aria-live="polite"></p>
					<p class="caidel-helper-text">
						<?php
						/* translators: 1: agents in use, 2: the cap. */
						printf( esc_html__( '%1$d of %2$d agents.', 'caidel' ), count( $agents ), (int) $max );
						?>
					</p>

					<?php foreach ( $agents as $agent ) : ?>
						<?php $this->render_agent_form( $agent, $groups, $trigs, $days, $limits ); ?>
					<?php endforeach; ?>

					<?php if ( count( $agents ) < $max ) : ?>
						<details class="caidel-agent caidel-agent--new">
							<summary><strong><?php esc_html_e( 'Create an agent', 'caidel' ); ?></strong></summary>
							<?php $this->render_agent_form( array(), $groups, $trigs, $days, $limits ); ?>
						</details>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		<?php
		$this->render_acc_close();
	}

	/**
	 * One agent's form, filled in or blank.
	 *
	 * @param array $agent  The agent, or empty for a new one.
	 * @param array $groups Capability groups from the backend.
	 * @param array $trigs  Triggers from the backend.
	 * @param array $days   Weekday names.
	 * @param array $limits Field limits.
	 */
	private function render_agent_form( array $agent, array $groups, array $trigs, array $days, array $limits ) {
		$id       = isset( $agent['id'] ) ? (string) $agent['id'] : '';
		$trigger  = isset( $agent['trigger'] ) ? (string) $agent['trigger'] : 'event:product_review';
		$parts    = explode( ':', $trigger );
		$base     = 'schedule' === $parts[0] && 'weekly' === ( isset( $parts[1] ) ? $parts[1] : '' ) ? 'schedule:weekly' : $trigger;
		$weekday  = 'schedule:weekly' === $base && isset( $parts[2] ) ? (int) $parts[2] : 0;
		$chosen   = isset( $agent['groups'] ) ? (array) $agent['groups'] : array( 'read_products' );
		$reads    = array_filter( $groups, static fn( $g ) => empty( $g['write'] ) );
		$writes   = array_filter( $groups, static fn( $g ) => ! empty( $g['write'] ) );
		$name_max = isset( $limits['nameChars'] ) ? (int) $limits['nameChars'] : 60;
		$task_max = isset( $limits['taskChars'] ) ? (int) $limits['taskChars'] : 1500;
		?>
		<form class="caidel-agent-form<?php echo '' === $id ? '' : ' caidel-agent'; ?>" data-agent="<?php echo esc_attr( $id ); ?>">
			<?php if ( '' !== $id ) : ?>
				<div class="caidel-automation__head">
					<label class="caidel-toggle" title="<?php echo esc_attr( $agent['name'] ); ?>">
						<input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $agent['enabled'] ) ); ?>>
						<span class="caidel-toggle-slider"></span>
						<span class="screen-reader-text"><?php esc_html_e( 'On', 'caidel' ); ?></span>
					</label>
					<div>
						<strong><?php echo esc_html( $agent['name'] ); ?></strong>
						<span class="caidel-rule__scope"><?php echo esc_html( isset( $agent['triggerLabel'] ) ? $agent['triggerLabel'] : $trigger ); ?></span>
						<p class="caidel-helper-text caidel-mt-0">
							<?php
							if ( ! empty( $agent['lastRunAt'] ) ) {
								/* translators: %s: relative time. */
								printf( esc_html__( 'Last ran %s.', 'caidel' ), esc_html( $this->relative_time( $agent['lastRunAt'] ) ) );
							} else {
								esc_html_e( 'Has not run yet.', 'caidel' );
							}
							?>
						</p>
					</div>
				</div>
			<?php else : ?>
				<input type="hidden" name="enabled" value="1">
			<?php endif; ?>
			<div class="caidel-automation__body">
				<label>
					<?php esc_html_e( 'Name', 'caidel' ); ?>
					<input type="text" name="name" class="regular-text" maxlength="<?php echo (int) $name_max; ?>" value="<?php echo esc_attr( isset( $agent['name'] ) ? $agent['name'] : '' ); ?>" placeholder="<?php esc_attr_e( 'Proof-reader', 'caidel' ); ?>">
				</label>
				<label class="caidel-automation__instructions">
					<?php esc_html_e( 'What should it do?', 'caidel' ); ?>
					<textarea name="task" rows="4" maxlength="<?php echo (int) $task_max; ?>" class="large-text" placeholder="<?php esc_attr_e( 'Read the product’s description. Fix spelling and grammar without changing the meaning or adding claims, and propose the corrected text. If nothing needs fixing, say so and change nothing.', 'caidel' ); ?>"><?php echo esc_textarea( isset( $agent['task'] ) ? $agent['task'] : '' ); ?></textarea>
				</label>
				<label class="caidel-automation__mode">
					<?php esc_html_e( 'When', 'caidel' ); ?>
					<select name="trigger_base">
						<?php foreach ( $trigs as $option ) : ?>
							<option value="<?php echo esc_attr( $option['id'] ); ?>" <?php selected( $base, $option['id'] ); ?>><?php echo esc_html( $option['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
					<select name="weekday" class="caidel-agent__weekday" <?php echo 'schedule:weekly' === $base ? '' : 'hidden'; ?>>
						<?php foreach ( $days as $index => $day ) : ?>
							<option value="<?php echo (int) $index; ?>" <?php selected( $weekday, (int) $index ); ?>><?php echo esc_html( $day ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label class="caidel-automation__mode caidel-agent__at" <?php echo in_array( $base, array( 'schedule:daily', 'schedule:weekly' ), true ) ? '' : 'hidden'; ?>>
					<?php esc_html_e( 'At', 'caidel' ); ?>
					<?php $this->render_hour_select( isset( $agent['hour'] ) ? (int) $agent['hour'] : 7 ); ?>
					<span class="caidel-helper-text"><?php echo esc_html( Caidel_Operator::shop_timezone() ); ?></span>
				</label>
				<fieldset class="caidel-agent__groups">
					<legend><?php esc_html_e( 'It may look at', 'caidel' ); ?></legend>
					<?php foreach ( $reads as $group ) : ?>
						<label><input type="checkbox" name="groups[]" value="<?php echo esc_attr( $group['id'] ); ?>" <?php checked( in_array( $group['id'], $chosen, true ) ); ?>> <?php echo esc_html( $group['label'] ); ?></label>
					<?php endforeach; ?>
				</fieldset>
				<fieldset class="caidel-agent__groups">
					<legend><?php esc_html_e( 'It may change', 'caidel' ); ?></legend>
					<?php foreach ( $writes as $group ) : ?>
						<label><input type="checkbox" name="groups[]" value="<?php echo esc_attr( $group['id'] ); ?>" <?php checked( in_array( $group['id'], $chosen, true ) ); ?>> <?php echo esc_html( $group['label'] ); ?></label>
					<?php endforeach; ?>
					<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Never: refund, delete, mark as spam or trash, or touch users, settings or other agents.', 'caidel' ); ?></p>
				</fieldset>
				<label class="caidel-automation__mode">
					<?php esc_html_e( 'When it wants to change something', 'caidel' ); ?>
					<select name="mode">
						<option value="propose" <?php selected( isset( $agent['mode'] ) ? $agent['mode'] : 'propose', 'propose' ); ?>><?php esc_html_e( 'Propose it — I review under AI Operator', 'caidel' ); ?></option>
						<option value="act" <?php selected( isset( $agent['mode'] ) ? $agent['mode'] : 'propose', 'act' ); ?>><?php esc_html_e( 'Do it and log it — changes that can be undone only; prices, stock, coupons, orders, customers and settings still wait for me', 'caidel' ); ?></option>
					</select>
				</label>
				<p class="caidel-agent__actions">
					<button type="submit" class="button button-primary"><?php echo '' === $id ? esc_html__( 'Create agent', 'caidel' ) : esc_html__( 'Save', 'caidel' ); ?></button>
					<?php if ( '' !== $id && 'schedule:' === substr( $trigger, 0, 9 ) ) : ?>
						<button type="button" class="button caidel-run-now" data-automation="<?php echo esc_attr( $id ); ?>" data-status="#caidel-agent-status"><?php esc_html_e( 'Run now', 'caidel' ); ?></button>
					<?php endif; ?>
					<?php if ( '' !== $id ) : ?>
						<button type="button" class="button-link caidel-agent__delete"><?php esc_html_e( 'Delete', 'caidel' ); ?></button>
					<?php endif; ?>
				</p>
			</div>
		</form>
		<?php
	}

	/**
	 * An hour-of-day select, 00:00 to 23:00, in the shop's time zone.
	 *
	 * @param int $chosen The hour to preselect.
	 */
	private function render_hour_select( $chosen ) {
		?>
		<select name="hour">
			<?php for ( $hour = 0; $hour < 24; $hour++ ) : ?>
				<option value="<?php echo (int) $hour; ?>" <?php selected( (int) $chosen, $hour ); ?>><?php echo esc_html( sprintf( '%02d:00', $hour ) ); ?></option>
			<?php endfor; ?>
		</select>
		<?php
	}

	/**
	 * The automations card: our catalogue, the merchant's switches.
	 *
	 * @param bool $open Whether the card starts open.
	 */
	private function render_automations_card( $open = false ) {
		$reason = Caidel_Operator::unavailable_reason();
		$list   = '' === $reason ? Caidel_Operator::automations() : array();
		?>
		<?php
		$rows = is_array( $list ) ? $list : array();
		$on   = count( array_filter( $rows, static fn( $a ) => is_array( $a ) && ! empty( $a['enabled'] ) ) );

		$this->render_acc_open(
			array(
				'id'    => 'caidel-automations',
				'title' => __( 'Automations', 'caidel' ),
				'meta'  => '' === $reason && $rows
					/* translators: 1: automations switched on, 2: automations. */
					? sprintf( __( '%1$s of %2$s switched on', 'caidel' ), number_format_i18n( $on ), number_format_i18n( count( $rows ) ) )
					: '',
				'pills' => '' === $reason ? array() : array( array( __( 'unavailable', 'caidel' ), 'danger' ) ),
				'open'  => $open,
			)
		);
		?>
			<div class="caidel-card-body">
				<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Agents that run on their own — when a review arrives, when an order is placed, once a day. What each does and may touch is fixed. You switch it on, choose whether it acts by itself or proposes for your review, and add your own instructions. Everything it changes is listed under AI Operator → Activity.', 'caidel' ); ?></p>

				<?php if ( '' !== $reason ) : ?>
					<p class="caidel-helper-text caidel-error"><?php echo esc_html( $reason ); ?></p>
				<?php elseif ( is_wp_error( $list ) ) : ?>
					<p class="caidel-helper-text caidel-error"><?php echo esc_html( $list->get_error_message() ); ?></p>
				<?php else : ?>
					<p id="caidel-automation-status" class="caidel-helper-text" aria-live="polite"></p>
					<?php foreach ( $list as $automation ) : ?>
						<form class="caidel-automation" data-automation="<?php echo esc_attr( $automation['id'] ); ?>">
							<div class="caidel-automation__head">
								<label class="caidel-toggle" title="<?php echo esc_attr( $automation['name'] ); ?>">
									<input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $automation['enabled'] ) ); ?>>
									<span class="caidel-toggle-slider"></span>
									<span class="screen-reader-text"><?php echo esc_html( $automation['name'] ); ?></span>
								</label>
								<div>
									<strong><?php echo esc_html( $automation['name'] ); ?></strong>
									<span class="caidel-rule__scope">
										<?php
										echo esc_html(
											'schedule:weekly' === $automation['trigger']
												? __( 'weekly', 'caidel' )
												: ( 0 === strpos( (string) $automation['trigger'], 'schedule:' ) ? __( 'daily', 'caidel' ) : __( 'on event', 'caidel' ) )
										);
										?>
									</span>
									<p class="caidel-helper-text caidel-mt-0"><?php echo esc_html( $automation['does'] ); ?></p>
									<p class="caidel-helper-text caidel-mt-0">
										<strong><?php esc_html_e( 'Can:', 'caidel' ); ?></strong> <?php echo esc_html( $automation['can'] ); ?>.
										<strong><?php esc_html_e( 'Cannot:', 'caidel' ); ?></strong> <?php echo esc_html( $automation['cannot'] ); ?>.
									</p>
								</div>
							</div>
							<div class="caidel-automation__body">
								<?php if ( ! empty( $automation['writes'] ) ) : ?>
									<label class="caidel-automation__mode">
										<?php esc_html_e( 'When it wants to change something', 'caidel' ); ?>
										<select name="mode">
											<option value="propose" <?php selected( $automation['mode'], 'propose' ); ?>><?php esc_html_e( 'Propose it — I review under Operator', 'caidel' ); ?></option>
											<option value="act" <?php selected( $automation['mode'], 'act' ); ?>><?php esc_html_e( 'Do it and log it — changes that can be undone only; prices, stock, coupons, orders, customers and settings still wait for me', 'caidel' ); ?></option>
										</select>
									</label>
								<?php else : ?>
									<input type="hidden" name="mode" value="act">
									<p class="caidel-helper-text caidel-mt-0"><?php esc_html_e( 'Writes a report and changes nothing.', 'caidel' ); ?></p>
								<?php endif; ?>
								<?php if ( 0 === strpos( (string) $automation['trigger'], 'schedule:' ) ) : ?>
									<label class="caidel-automation__mode">
										<?php echo 'schedule:weekly' === $automation['trigger'] ? esc_html__( 'Every', 'caidel' ) : esc_html__( 'Every day at', 'caidel' ); ?>
										<?php if ( 'schedule:weekly' === $automation['trigger'] ) : ?>
											<select name="weekday">
												<?php foreach ( array( __( 'Monday', 'caidel' ), __( 'Tuesday', 'caidel' ), __( 'Wednesday', 'caidel' ), __( 'Thursday', 'caidel' ), __( 'Friday', 'caidel' ), __( 'Saturday', 'caidel' ), __( 'Sunday', 'caidel' ) ) as $index => $day ) : ?>
													<option value="<?php echo (int) $index; ?>" <?php selected( isset( $automation['weekday'] ) ? (int) $automation['weekday'] : 0, $index ); ?>><?php echo esc_html( $day ); ?></option>
												<?php endforeach; ?>
											</select>
											<?php esc_html_e( 'at', 'caidel' ); ?>
										<?php endif; ?>
										<?php $this->render_hour_select( isset( $automation['hour'] ) ? (int) $automation['hour'] : 7 ); ?>
										<span class="caidel-helper-text"><?php echo esc_html( Caidel_Operator::shop_timezone() ); ?></span>
									</label>
								<?php endif; ?>
								<label class="caidel-automation__instructions">
									<?php esc_html_e( 'Your instructions', 'caidel' ); ?>
									<textarea name="instructions" rows="2" maxlength="400" class="large-text"><?php echo esc_textarea( $automation['instructions'] ); ?></textarea>
								</label>
								<p class="caidel-helper-text">
									<?php
									if ( ! empty( $automation['lastRunAt'] ) ) {
										/* translators: %s: relative time. */
										printf( esc_html__( 'Last ran %s.', 'caidel' ), esc_html( $this->relative_time( $automation['lastRunAt'] ) ) );
									} else {
										esc_html_e( 'Has not run yet.', 'caidel' );
									}
									?>
									<?php esc_html_e( 'Instructions shape what it says and asks about; they never widen what it may do.', 'caidel' ); ?>
								</p>
								<p class="caidel-agent__actions">
									<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'caidel' ); ?></button>
									<?php if ( 0 === strpos( (string) $automation['trigger'], 'schedule:' ) ) : ?>
										<button type="button" class="button caidel-run-now" data-automation="<?php echo esc_attr( $automation['id'] ); ?>"><?php esc_html_e( 'Run now', 'caidel' ); ?></button>
									<?php endif; ?>
								</p>
							</div>
						</form>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>
		<?php
		$this->render_acc_close();
	}

	/**
	 * Existing rules of one kind, each with its audit line and actions.
	 *
	 * The rule's fields ride on the row as data attributes so Edit can fill the
	 * form without a fetch, in the same spirit as the Query Viewer panel.
	 *
	 * @param WP_Post[] $rules Rules.
	 * @param string    $type  `instruction` or `policy`.
	 */
	private function render_rule_list( array $rules, $type ) {
		if ( ! $rules ) {
			return;
		}
		?>
		<ul class="caidel-rules">
			<?php foreach ( $rules as $rule ) : ?>
				<?php
				$scope  = Caidel_Agent_Rules::scope_of( $rule->ID );
				$terms  = Caidel_Agent_Rules::terms_of( $rule->ID );
				$paths  = Caidel_Agent_Rules::term_paths( $terms );
				$editor = Caidel_Agent_Rules::editor_name( $rule );
				$text   = trim( (string) $rule->post_content );
				$pref   = 'preference' === $type ? Caidel_Agent_Rules::preference_of( $rule->ID ) : null;

				if ( $pref ) {
					// A preference has no prose; its line is what it favours and
					// how strongly, in the same words the form uses.
					$text = Caidel_Agent_Rules::control_label( $pref['control'] );

					if ( 'category' === $pref['control'] ) {
						$targets = Caidel_Agent_Rules::term_paths( $pref['targets'] );
						$text    = $targets ? implode( ', ', $targets ) : $text;
					}

					$text .= ' · ' . Caidel_Agent_Rules::strength_label( $pref['strength'] );
				}

				if ( 'all' === $scope ) {
					$where = __( 'Everywhere', 'caidel' );
				} elseif ( 'none' === $scope ) {
					$where = __( 'Paused', 'caidel' );
				} else {
					$where = $paths ? implode( ', ', $paths ) : __( 'Selected categories', 'caidel' );
				}
				?>
				<li class="caidel-rule<?php echo 'none' === $scope ? ' caidel-rule--paused' : ''; ?>"
					data-rule-id="<?php echo esc_attr( $rule->ID ); ?>"
					data-title="<?php echo esc_attr( get_the_title( $rule ) ); ?>"
					data-text="<?php echo esc_attr( $text ); ?>"
					data-scope="<?php echo esc_attr( $scope ); ?>"
					data-terms="<?php echo esc_attr( implode( ',', $terms ) ); ?>"
					data-priority="<?php echo esc_attr( $rule->menu_order ); ?>"
					<?php if ( $pref ) : ?>
						data-control="<?php echo esc_attr( $pref['control'] ); ?>"
						data-strength="<?php echo esc_attr( $pref['strength'] ); ?>"
						data-targets="<?php echo esc_attr( implode( ',', $pref['targets'] ) ); ?>"
					<?php endif; ?>
					>
					<div class="caidel-rule__head">
						<span class="caidel-rule__scope"><?php echo esc_html( $where ); ?></span>
						<?php if ( 'policy' === $type || 'preference' === $type ) : ?>
							<strong class="caidel-rule__title"><?php echo esc_html( get_the_title( $rule ) ); ?></strong>
						<?php elseif ( 'categories' === $scope ) : ?>
							<span class="caidel-rule__priority">
								<?php
								/* translators: %d: priority number. */
								printf( esc_html__( 'priority %d', 'caidel' ), (int) $rule->menu_order );
								?>
							</span>
						<?php endif; ?>
					</div>
					<p class="caidel-rule__text"><?php echo esc_html( 'policy' === $type ? mb_substr( $text, 0, 240 ) . ( mb_strlen( $text ) > 240 ? '…' : '' ) : $text ); ?></p>
					<p class="caidel-rule__audit">
						<?php
						printf(
							/* translators: 1: date, 2: person. */
							esc_html__( 'Changed %1$s by %2$s', 'caidel' ),
							esc_html( date_i18n( get_option( 'date_format' ), get_post_timestamp( $rule, 'modified' ) ) ),
							esc_html( '' !== $editor ? $editor : __( 'unknown', 'caidel' ) )
						);
						?>
						· <button type="button" class="button-link caidel-rule-edit"><?php esc_html_e( 'Edit', 'caidel' ); ?></button>
						· <button type="button" class="button-link caidel-rule-delete"><?php esc_html_e( 'Delete', 'caidel' ); ?></button>
					</p>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * The tri-state scope control with the category checklist.
	 *
	 * Core's checklist gives the hierarchy for free, and it is the widget a
	 * merchant already knows from the product editor.
	 *
	 * @param string $type       `instruction` or `policy`.
	 * @param bool   $has_global Whether an everywhere instruction already exists.
	 */
	private function render_scope_control( $type, $has_global ) {
		$id = 'caidel-' . $type . '-scope';
		?>
		<div class="caidel-row">
			<div class="caidel-row-label"><?php esc_html_e( 'Applies', 'caidel' ); ?></div>
			<div class="caidel-row-content caidel-scope">
				<label class="caidel-scope__option"><input type="radio" name="scope" value="all" <?php checked( ! $has_global || 'policy' === $type ); ?> <?php disabled( 'instruction' === $type && $has_global ); ?> /> <?php esc_html_e( 'Everywhere', 'caidel' ); ?>
				<?php
				if ( 'instruction' === $type && $has_global ) :
					?>
					<span class="caidel-helper-text">(<?php esc_html_e( 'one already exists — edit it above', 'caidel' ); ?>)</span><?php endif; ?></label>
				<label class="caidel-scope__option"><input type="radio" name="scope" value="categories" <?php checked( 'instruction' === $type && $has_global ); ?> /> <?php esc_html_e( 'Only when the answer involves these categories', 'caidel' ); ?></label>
				<label class="caidel-scope__option"><input type="radio" name="scope" value="none" /> <?php esc_html_e( 'Nowhere for now (kept, not used)', 'caidel' ); ?></label>

				<fieldset class="caidel-scope__terms" id="<?php echo esc_attr( $id ); ?>" disabled>
					<legend class="screen-reader-text"><?php esc_html_e( 'Categories', 'caidel' ); ?></legend>
					<ul class="caidel-scope__checklist">
						<?php
						if ( taxonomy_exists( 'product_cat' ) ) {
							wp_terms_checklist(
								0,
								array(
									'taxonomy'      => 'product_cat',
									'checked_ontop' => false,
									'echo'          => true,
								)
							);
						}
						?>
					</ul>
					<p class="caidel-helper-text"><?php esc_html_e( 'A category includes everything beneath it.', 'caidel' ); ?></p>
				</fieldset>
			</div>
		</div>
		<?php
	}

	/**
	 * Category names with more than two instructions pointing at them.
	 *
	 * @param WP_Post[] $rules Published instructions.
	 * @return string[]
	 */
	private function crowded_categories( array $rules ) {
		$counts = array();

		foreach ( $rules as $rule ) {
			if ( 'categories' !== Caidel_Agent_Rules::scope_of( $rule->ID ) ) {
				continue;
			}

			foreach ( Caidel_Agent_Rules::terms_of( $rule->ID ) as $term_id ) {
				$counts[ $term_id ] = isset( $counts[ $term_id ] ) ? $counts[ $term_id ] + 1 : 1;
			}
		}

		$names = array();

		foreach ( $counts as $term_id => $count ) {
			if ( $count > 2 ) {
				$term = get_term( $term_id, 'product_cat' );

				if ( $term instanceof WP_Term ) {
					$names[] = $term->name;
				}
			}
		}

		return $names;
	}

	/**
	 * Render the Support screen: the shop's requests, a new request, or one thread.
	 *
	 * Open to a connected shop whatever its trial says: a merchant whose trial
	 * ended is exactly the person who needs to reach us.
	 */
	public function render_support_page() {
		$title   = __( 'Support', 'caidel' );
		$purpose = __( 'Ask a question, report something that is not working, or follow up on a request. Replies arrive here, during the trial and after it.', 'caidel' );

		if ( ! Caidel_Sync_Signup::is_connected() ) {
			?>
			<div class="wrap caidel-wrap">
				<?php $this->render_page_header( $title, $purpose ); ?>
				<div class="caidel-card">
					<div class="caidel-card-body">
						<p class="caidel-mt-0">
							<?php
							printf(
								/* translators: 1: link to Settings, 2: link to caidel.com. */
								esc_html__( 'Requests are sent from here once this shop is connected. Connect it under %1$s, or reach us at %2$s.', 'caidel' ),
								'<a href="' . esc_url( admin_url( 'admin.php?page=caidel-settings' ) ) . '">' . esc_html__( 'Settings', 'caidel' ) . '</a>',
								'<a href="https://caidel.com" target="_blank" rel="noopener noreferrer">caidel.com</a>'
							);
							?>
						</p>
					</div>
				</div>
			</div>
			<?php

			return;
		}

		$flash = Caidel_Support::take_flash();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Choosing which part of the screen to show; nothing changes.
		$view   = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$ticket = isset( $_GET['ticket'] ) ? Caidel_Support::clean_id( sanitize_text_field( wp_unslash( $_GET['ticket'] ) ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$creating = '' === $ticket && 'new' === $view;
		?>
		<div class="wrap caidel-wrap">
			<?php
			$this->render_page_header(
				$title,
				$purpose,
				$creating ? null : static function () {
					?>
					<a class="button button-primary" href="<?php echo esc_url( Caidel_Support::screen_url( array( 'view' => 'new' ) ) ); ?>"><?php esc_html_e( 'New request', 'caidel' ); ?></a>
					<?php
				}
			);
		?>

			<?php if ( ! empty( $flash['message'] ) ) : ?>
				<div class="notice notice-<?php echo 'success' === $flash['type'] ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html( $flash['message'] ); ?></p></div>
			<?php endif; ?>

			<?php
			$fields = isset( $flash['fields'] ) && is_array( $flash['fields'] ) ? $flash['fields'] : array();

			if ( '' !== $ticket ) {
				$this->render_support_thread( $ticket, $fields );
			} elseif ( $creating ) {
				$this->render_support_form( $fields );
			} else {
				$this->render_support_list();
			}
			?>
		</div>
		<?php
	}

	/**
	 * The shop's requests, newest activity first.
	 */
	private function render_support_list() {
		$listing    = Caidel_Support::tickets();
		$categories = Caidel_Support::categories();
		?>
		<div class="caidel-card">
			<h2><?php esc_html_e( 'Your requests', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<?php if ( is_wp_error( $listing ) ) : ?>
					<p class="caidel-mt-0 caidel-error">
						<?php
						/* translators: %s: error message. */
						echo esc_html( sprintf( __( 'CAIDEL could not be reached: %s', 'caidel' ), $listing->get_error_message() ) );
						?>
					</p>
					<p class="caidel-helper-text">
						<?php
						printf(
							/* translators: %s: link to the contact page. */
							esc_html__( 'If this keeps happening, write to us through %s.', 'caidel' ),
							'<a href="https://caidel.com/contact" target="_blank" rel="noopener noreferrer">caidel.com/contact</a>'
						);
						?>
					</p>
				<?php elseif ( ! $listing['tickets'] ) : ?>
					<p class="caidel-mt-0"><?php esc_html_e( 'No requests yet. Press "New request" to ask CAIDEL anything about your shop, the trial or a plan.', 'caidel' ); ?></p>
				<?php else : ?>
					<div class="caidel-viewer-scroll">
						<table class="widefat striped caidel-viewer-table caidel-support-table">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Subject', 'caidel' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Category', 'caidel' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Status', 'caidel' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Last update', 'caidel' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $listing['tickets'] as $row ) : ?>
									<?php
									$id       = Caidel_Support::clean_id( isset( $row['id'] ) ? $row['id'] : '' );
									$unread   = ! empty( $row['unread'] );
									$status   = Caidel_Support::status_label( isset( $row['status'] ) ? (string) $row['status'] : '' );
									$category = isset( $row['category'] ) ? (string) $row['category'] : '';
									$subject  = isset( $row['subject'] ) && '' !== (string) $row['subject'] ? (string) $row['subject'] : __( '(no subject)', 'caidel' );
									$updated  = isset( $row['updated_at'] ) ? (string) $row['updated_at'] : '';
									?>
									<tr>
										<td>
											<?php if ( $unread ) : ?>
												<span class="caidel-support__dot" title="<?php esc_attr_e( 'New reply', 'caidel' ); ?>"></span><span class="screen-reader-text"><?php esc_html_e( 'New reply:', 'caidel' ); ?></span>
											<?php endif; ?>
											<?php if ( '' !== $id ) : ?>
												<a href="<?php echo esc_url( Caidel_Support::screen_url( array( 'ticket' => $id ) ) ); ?>"><?php echo $unread ? '<strong>' . esc_html( $subject ) . '</strong>' : esc_html( $subject ); ?></a>
											<?php else : ?>
												<?php echo esc_html( $subject ); ?>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html( isset( $categories[ $category ] ) ? $categories[ $category ] : $category ); ?></td>
										<td><span class="caidel-pill caidel-pill--<?php echo esc_attr( $status[1] ); ?>"><?php echo esc_html( $status[0] ); ?></span></td>
										<td title="<?php echo esc_attr( $this->support_time( $updated ) ); ?>"><?php echo esc_html( $this->relative_time( $updated ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
				<p class="caidel-helper-text"><?php esc_html_e( 'CAIDEL also sees this shop\'s account status on its side — trial, answers left and sync — so there is no need to describe it.', 'caidel' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * The new-request form, with the diagnostics it would carry shown in full.
	 *
	 * @param array $fields What the merchant typed before a failed send.
	 */
	private function render_support_form( array $fields ) {
		$user   = wp_get_current_user();
		$fields = array_merge(
			array(
				'category'            => 'question',
				'subject'             => '',
				'body'                => '',
				'contact_email'       => (string) $user->user_email,
				'include_diagnostics' => true,
			),
			$fields
		);
		$json   = (string) wp_json_encode( Caidel_Support::diagnostics(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="caidel-card caidel-support-form">
			<h2><?php esc_html_e( 'New request', 'caidel' ); ?></h2>
			<div class="caidel-card-body">
				<?php wp_nonce_field( Caidel_Support::NONCE_CREATE ); ?>
				<input type="hidden" name="action" value="caidel_support_create">
				<input type="hidden" name="diagnostics" value="<?php echo esc_attr( $json ); ?>">

				<div class="caidel-row">
					<label class="caidel-row-label" for="caidel-support-category"><?php esc_html_e( 'About', 'caidel' ); ?></label>
					<div class="caidel-row-content">
						<select id="caidel-support-category" name="category">
							<?php foreach ( Caidel_Support::categories() as $key => $label ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $fields['category'], $key ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>

				<div class="caidel-row">
					<label class="caidel-row-label" for="caidel-support-subject"><?php esc_html_e( 'Subject', 'caidel' ); ?></label>
					<div class="caidel-row-content">
						<input type="text" id="caidel-support-subject" name="subject" value="<?php echo esc_attr( $fields['subject'] ); ?>" maxlength="<?php echo esc_attr( Caidel_Support::SUBJECT_MAX ); ?>" required>
					</div>
				</div>

				<div class="caidel-row">
					<label class="caidel-row-label" for="caidel-support-body"><?php esc_html_e( 'Message', 'caidel' ); ?></label>
					<div class="caidel-row-content">
						<textarea id="caidel-support-body" name="body" rows="8" maxlength="<?php echo esc_attr( Caidel_Support::BODY_MAX ); ?>" required><?php echo esc_textarea( $fields['body'] ); ?></textarea>
						<p class="caidel-helper-text"><?php esc_html_e( 'What you expected, what happened instead, and on which page. Plain text; attachments can be sent by replying to our email.', 'caidel' ); ?></p>
					</div>
				</div>

				<div class="caidel-row">
					<label class="caidel-row-label" for="caidel-support-email"><?php esc_html_e( 'Reply to', 'caidel' ); ?></label>
					<div class="caidel-row-content">
						<input type="email" id="caidel-support-email" name="contact_email" value="<?php echo esc_attr( $fields['contact_email'] ); ?>" required>
						<p class="caidel-helper-text"><?php esc_html_e( 'Replies appear here too; this is where we also email them.', 'caidel' ); ?></p>
					</div>
				</div>

				<div class="caidel-row caidel-support-diag">
					<span class="caidel-row-label"><?php esc_html_e( 'Diagnostics', 'caidel' ); ?></span>
					<div class="caidel-row-content">
						<label>
							<input type="checkbox" name="include_diagnostics" value="1" <?php checked( ! empty( $fields['include_diagnostics'] ) ); ?>>
							<?php esc_html_e( 'Include diagnostics', 'caidel' ); ?>
						</label>
						<p class="caidel-helper-text"><?php esc_html_e( 'Versions, theme, permalink setting, a summary of CAIDEL\'s settings and the sync state. Never a password, a key or anything about a shopper.', 'caidel' ); ?></p>
						<details class="caidel-more">
							<summary><?php caidel_icon( 'chevron', array( 'class' => 'caidel-more__chevron' ) ); ?><?php esc_html_e( 'Exactly what is sent', 'caidel' ); ?></summary>
							<pre class="caidel-support__json"><?php echo esc_html( $json ); ?></pre>
						</details>
						<p class="caidel-helper-text"><?php esc_html_e( 'CAIDEL also sees this shop\'s account status on its side: trial, answers left and sync.', 'caidel' ); ?></p>
					</div>
				</div>

				<div class="caidel-card-actions">
					<a class="button" href="<?php echo esc_url( Caidel_Support::screen_url() ); ?>"><?php esc_html_e( 'Cancel', 'caidel' ); ?></a>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Send request', 'caidel' ); ?></button>
				</div>
			</div>
		</form>
		<?php
	}

	/**
	 * One request: its messages and a reply box.
	 *
	 * @param string $id     Ticket id.
	 * @param array  $fields What the merchant typed before a failed reply.
	 */
	private function render_support_thread( $id, array $fields ) {
		$thread = Caidel_Support::ticket( $id );
		$back   = Caidel_Support::screen_url();

		if ( is_wp_error( $thread ) ) {
			?>
			<p><a href="<?php echo esc_url( $back ); ?>">&larr; <?php esc_html_e( 'All requests', 'caidel' ); ?></a></p>
			<div class="caidel-card">
				<div class="caidel-card-body">
					<p class="caidel-mt-0 caidel-error">
						<?php
						/* translators: %s: error message. */
						echo esc_html( sprintf( __( 'This request could not be loaded: %s', 'caidel' ), $thread->get_error_message() ) );
						?>
					</p>
				</div>
			</div>
			<?php

			return;
		}

		// Opening the thread marked it read; the badge follows now rather than
		// in five minutes.
		Caidel_Support::tickets( Caidel_Support::BADGE_TIMEOUT );

		$ticket     = $thread['ticket'];
		$status_key = isset( $ticket['status'] ) ? (string) $ticket['status'] : '';
		$status     = Caidel_Support::status_label( $status_key );
		$categories = Caidel_Support::categories();
		$category   = isset( $ticket['category'] ) ? (string) $ticket['category'] : '';
		$subject    = isset( $ticket['subject'] ) && '' !== (string) $ticket['subject'] ? (string) $ticket['subject'] : __( '(no subject)', 'caidel' );
		$created    = isset( $ticket['created_at'] ) ? (string) $ticket['created_at'] : '';
		$authors    = array(
			'merchant' => __( 'You', 'caidel' ),
			'staff'    => __( 'CAIDEL', 'caidel' ),
			'system'   => __( 'CAIDEL', 'caidel' ),
		);
		?>
		<p><a href="<?php echo esc_url( $back ); ?>">&larr; <?php esc_html_e( 'All requests', 'caidel' ); ?></a></p>

		<div class="caidel-card">
			<h2><?php echo esc_html( $subject ); ?></h2>
			<div class="caidel-card-body">
				<p class="caidel-support__meta">
					<span class="caidel-pill caidel-pill--<?php echo esc_attr( $status[1] ); ?>"><?php echo esc_html( $status[0] ); ?></span>
					<span class="caidel-pill"><?php echo esc_html( isset( $categories[ $category ] ) ? $categories[ $category ] : $category ); ?></span>
					<?php if ( '' !== $created ) : ?>
						<span>
							<?php
							/* translators: %s: date and time. */
							echo esc_html( sprintf( __( 'Opened %s', 'caidel' ), $this->support_time( $created ) ) );
							?>
						</span>
					<?php endif; ?>
				</p>

				<?php if ( ! $thread['messages'] ) : ?>
					<p class="caidel-helper-text"><?php esc_html_e( 'No messages in this request yet.', 'caidel' ); ?></p>
				<?php else : ?>
					<ol class="caidel-support__messages">
						<?php foreach ( $thread['messages'] as $message ) : ?>
							<?php
							$kind   = isset( $message['author_kind'] ) && isset( $authors[ $message['author_kind'] ] ) ? (string) $message['author_kind'] : 'system';
							$author = isset( $message['author'] ) && '' !== trim( (string) $message['author'] ) ? (string) $message['author'] : $authors[ $kind ];
							$when   = isset( $message['created_at'] ) ? (string) $message['created_at'] : '';
							$body   = isset( $message['body'] ) ? (string) $message['body'] : '';
							?>
							<li class="caidel-support__message caidel-support__message--<?php echo esc_attr( $kind ); ?>">
								<div class="caidel-support__message-head">
									<strong><?php echo esc_html( $author ); ?></strong>
									<span title="<?php echo esc_attr( $this->support_time( $when ) ); ?>"><?php echo esc_html( $this->relative_time( $when ) ); ?></span>
								</div>
								<?php
								// Plain text with line breaks, as the staff console shows it: a reply is never markup.
								$caidel_body_tags = array(
									'p'  => array(),
									'br' => array(),
								);
								?>
								<div class="caidel-support__body"><?php echo wp_kses( wpautop( esc_html( $body ) ), $caidel_body_tags ); ?></div>
								<?php $caidel_pictures = isset( $message['attachments'] ) && is_array( $message['attachments'] ) ? array_filter( $message['attachments'], 'is_array' ) : array(); ?>
								<?php if ( $caidel_pictures ) : ?>
									<div class="caidel-support__pictures">
										<?php foreach ( $caidel_pictures as $caidel_picture ) : ?>
											<?php
											$caidel_picture_url  = Caidel_Support::attachment_url( $id, isset( $caidel_picture['id'] ) ? $caidel_picture['id'] : 0 );
											$caidel_picture_name = isset( $caidel_picture['filename'] ) ? (string) $caidel_picture['filename'] : '';
											?>
											<a href="<?php echo esc_url( $caidel_picture_url ); ?>" target="_blank" rel="noopener"><img src="<?php echo esc_url( $caidel_picture_url ); ?>" alt="<?php echo esc_attr( $caidel_picture_name ); ?>" loading="lazy"></a>
										<?php endforeach; ?>
									</div>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
			</div>
		</div>

		<?php if ( 'closed' === $status_key ) : ?>
			<div class="caidel-card">
				<div class="caidel-card-body">
					<p class="caidel-mt-0">
						<?php
						printf(
							/* translators: %s: link to a new request. */
							esc_html__( 'This request is closed and takes no more replies. To follow up, %s.', 'caidel' ),
							'<a href="' . esc_url( Caidel_Support::screen_url( array( 'view' => 'new' ) ) ) . '">' . esc_html__( 'open a new request', 'caidel' ) . '</a>'
						);
						?>
					</p>
				</div>
			</div>
		<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="caidel-card caidel-support-form">
				<h2><?php esc_html_e( 'Reply', 'caidel' ); ?></h2>
				<div class="caidel-card-body">
					<?php wp_nonce_field( Caidel_Support::NONCE_REPLY ); ?>
					<input type="hidden" name="action" value="caidel_support_reply">
					<input type="hidden" name="ticket" value="<?php echo esc_attr( $id ); ?>">
					<label class="screen-reader-text" for="caidel-support-reply"><?php esc_html_e( 'Your reply', 'caidel' ); ?></label>
					<textarea id="caidel-support-reply" name="body" rows="6" maxlength="<?php echo esc_attr( Caidel_Support::BODY_MAX ); ?>" required><?php echo esc_textarea( isset( $fields['body'] ) ? (string) $fields['body'] : '' ); ?></textarea>
					<?php if ( 'resolved' === $status_key ) : ?>
						<p class="caidel-helper-text"><?php esc_html_e( 'This request is resolved. Replying opens it again.', 'caidel' ); ?></p>
					<?php endif; ?>
					<div class="caidel-card-actions caidel-actions-left">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Send reply', 'caidel' ); ?></button>
					</div>
				</div>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * A backend timestamp as the shop's own date and time.
	 *
	 * @param string $stamp ISO-8601.
	 * @return string Empty when it does not parse.
	 */
	private function support_time( $stamp ) {
		$time = strtotime( (string) $stamp );

		return $time ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : '';
	}

	/**
	 * One screen frame, so the screens that are not built yet still look deliberate.
	 *
	 * @param string $title   Screen heading.
	 * @param string $purpose What the screen is for, in the merchant's terms.
	 * @param string $status  Why it is empty right now.
	 */
	private function render_screen_shell( $title, $purpose, $status ) {
		?>
		<div class="wrap caidel-wrap">
			<?php $this->render_page_header( $title, $purpose ); ?>

			<div class="caidel-card">
				<div class="caidel-card-body">
					<p class="caidel-helper-text caidel-mt-0"><em><?php echo esc_html( $status ); ?></em></p>
				</div>
			</div>
		</div>
		<?php
	}
}
