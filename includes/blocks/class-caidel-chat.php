<?php
/**
 * The shop assistant, for shoppers who are not bringing an agent of their own.
 *
 * Everything else in this plugin serves software: an API for agents, a block a
 * shopper drives one question at a time. This is the case neither covers — a
 * person who wants to ask, be answered, and ask again, without leaving the page
 * they are on.
 *
 * Three decisions shape it, and all three are about not storing anything:
 *
 *   the conversation lives in the tab      sessionStorage, so it follows the
 *                                          shopper from the shop to a product to
 *                                          the basket and is gone when they
 *                                          close the tab. Nothing about them
 *                                          reaches this database or the service's.
 *   the page is context, not a filter      a question about "this" is a question
 *                                          about the product they are looking at,
 *                                          so the page travels with the message.
 *   the panel is markup, not an iframe     it is the merchant's theme, their
 *                                          fonts, their colours, and nothing is
 *                                          loaded from a CAIDEL server.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders and serves the shop assistant panel.
 */
final class Caidel_Chat {

	/**
	 * Panel sizes: the sidebar uses the width, the popup both. Fixed choices
	 * rather than a number, so no setting can produce a panel that breaks the
	 * layout; the CSS still caps each at the screen.
	 */
	const SIZES = array(
		'small'  => array( 340, 520 ),
		'medium' => array( 400, 640 ),
		'large'  => array( 520, 760 ),
	);

	/**
	 * Plugin settings.
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Assistant routes, which the panel talks to.
	 *
	 * @var Caidel_Agent_Assistant
	 */
	private $assistant;

	/**
	 * Constructor.
	 *
	 * @param array                  $settings  Plugin settings.
	 * @param Caidel_Agent_Assistant $assistant Assistant routes.
	 */
	public function __construct( array $settings, Caidel_Agent_Assistant $assistant ) {
		$this->settings  = $settings;
		$this->assistant = $assistant;
	}

	/**
	 * The message box's hint when the merchant has not written one.
	 *
	 * @return string
	 */
	public static function default_placeholder() {
		return __( 'Ask anything — what suits you, what is in it, delivery…', 'caidel' );
	}

	/**
	 * The open panel's heading when the merchant has not written one.
	 *
	 * @return string
	 */
	public static function default_title() {
		return __( 'Ask about this shop', 'caidel' );
	}

	/**
	 * The launcher button's text when the merchant has not written one.
	 *
	 * @return string
	 */
	public static function default_launcher() {
		return __( 'Ask a question', 'caidel' );
	}

	/**
	 * The panel's look, from the settings, always one of the known values.
	 *
	 * @return array{mode:string,side:string,width:int,height:int,placeholder:string,title:string,launcher:string}
	 */
	private function look() {
		$size = isset( $this->settings['chat_size'] ) && isset( self::SIZES[ $this->settings['chat_size'] ] ) ? $this->settings['chat_size'] : 'medium';

		return array(
			'mode'        => isset( $this->settings['chat_mode'] ) && 'popup' === $this->settings['chat_mode'] ? 'popup' : 'sidebar',
			'side'        => isset( $this->settings['chat_side'] ) && 'left' === $this->settings['chat_side'] ? 'left' : 'right',
			'width'       => self::SIZES[ $size ][0],
			'height'      => self::SIZES[ $size ][1],
			'placeholder' => ! empty( $this->settings['chat_placeholder'] ) ? (string) $this->settings['chat_placeholder'] : self::default_placeholder(),
			'title'       => ! empty( $this->settings['chat_title'] ) ? (string) $this->settings['chat_title'] : self::default_title(),
			'launcher'    => ! empty( $this->settings['chat_launcher'] ) ? (string) $this->settings['chat_launcher'] : self::default_launcher(),
		);
	}

	/**
	 * Whether the panel should appear at all.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return ! empty( $this->settings['chat_enabled'] )
			&& $this->assistant->is_enabled()
			&& class_exists( 'WooCommerce' );
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_footer', array( $this, 'render' ) );
	}

	/**
	 * Load the panel's assets, and tell it where the shopper is standing.
	 */
	public function enqueue() {
		if ( ! $this->is_enabled() || is_admin() ) {
			return;
		}

		$root = dirname( __DIR__, 2 );
		$base = plugin_dir_url( $root . '/caidel.php' );

		wp_enqueue_style(
			'caidel-chat',
			$base . 'css/chat.css',
			array(),
			$this->asset_version( $root . '/css/chat.css' )
		);

		wp_enqueue_script(
			'caidel-chat',
			$base . 'js/chat.js',
			array(),
			$this->asset_version( $root . '/js/chat.js' ),
			true
		);

		$look = $this->look();

		wp_localize_script(
			'caidel-chat',
			'caidelChat',
			array(
				'endpoint' => Caidel_Agent_Endpoints::base() . '/assist',
				'mode'     => $look['mode'],
				'side'     => $look['side'],
				'width'    => $look['width'],
				'page'     => $this->page_context(),
				'greeting' => $this->greeting(),
				'strings'  => array(
					'title'        => $look['title'],
					'open'         => $look['launcher'],
					'close'        => __( 'Close', 'caidel' ),
					'placeholder'  => $look['placeholder'],
					'send'         => __( 'Send', 'caidel' ),
					'thinking'     => __( 'Looking through the shop…', 'caidel' ),
					'failed'       => __( 'That did not go through. Please try again.', 'caidel' ),
					'fallback'     => __( 'I cannot answer questions right now, but these products match what you asked.', 'caidel' ),
					'fallbackNone' => __( 'I cannot answer questions right now, and the shop search found nothing for that.', 'caidel' ),
					/* translators: %s: the words the shop search was given. */
					'searchShop'   => __( 'Search the shop for “%s”', 'caidel' ),
					/* translators: %s: comma separated list of ingredients the shopper asked to avoid. */
					'contains'     => __( 'Contains %s, which you asked to avoid.', 'caidel' ),
					'outOf'        => __( 'Out of stock', 'caidel' ),
					'sources'      => __( 'Based on:', 'caidel' ),
					'restart'      => __( 'Start over', 'caidel' ),
					/* translators: %s: what the shop's ranking preference favours, e.g. "bundles and sets first". */
					'steered'      => __( 'Ordered with the shop\'s preference: %s.', 'caidel' ),
				),
			)
		);
	}

	/**
	 * Where the shopper is standing, for the assistant to answer "this" with.
	 *
	 * Read on the server rather than from the URL in the browser: the page knows
	 * which product it is, and a product id parsed out of a path is a guess.
	 *
	 * @return array
	 */
	private function page_context() {
		$context = array( 'url' => home_url( add_query_arg( array() ) ) );

		if ( function_exists( 'is_product' ) && is_product() ) {
			$context['product_id'] = get_queried_object_id();
			$context['title']      = get_the_title( $context['product_id'] );

			return $context;
		}

		if ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) {
			$term             = get_queried_object();
			$context['title'] = $term instanceof WP_Term ? $term->name : '';

			return $context;
		}

		if ( is_singular() ) {
			$context['title'] = get_the_title();
		} elseif ( function_exists( 'is_shop' ) && is_shop() ) {
			$context['title'] = __( 'Shop', 'caidel' );
		}

		return $context;
	}

	/**
	 * The line the panel opens with, which changes with the page.
	 *
	 * A shopper standing on a product has a different first question from one on
	 * the shop page, and an assistant that opens with the same sentence everywhere
	 * is one they have to start from scratch.
	 *
	 * @return string
	 */
	private function greeting() {
		if ( ! empty( $this->settings['chat_greeting'] ) ) {
			return (string) $this->settings['chat_greeting'];
		}

		if ( function_exists( 'is_product' ) && is_product() ) {
			return __( 'Ask me anything about this product — whether it suits you, what it is made of, or how to use it.', 'caidel' );
		}

		return __( 'Tell me what you are looking for, in your own words. I will find it and say why it fits.', 'caidel' );
	}

	/**
	 * The panel's markup.
	 *
	 * Rendered on every page rather than injected by script, so it is present in
	 * the first paint and readable by anything that reads the page. The transcript
	 * is restored from the tab by the script — never from the server, which does
	 * not have it.
	 */
	public function render() {
		if ( ! $this->is_enabled() || is_admin() ) {
			return;
		}

		$look  = $this->look();
		$style = sprintf( '--caidel-chat-width:%dpx;--caidel-chat-height:%dpx', $look['width'], $look['height'] );
		?>
		<div class="caidel-chat caidel-chat--<?php echo esc_attr( $look['mode'] ); ?> caidel-chat--<?php echo esc_attr( $look['side'] ); ?>" style="<?php echo esc_attr( $style ); ?>" data-caidel-chat hidden>
			<button type="button" class="caidel-chat__launcher" data-caidel-chat-open aria-expanded="false">
				<?php echo esc_html( $look['launcher'] ); ?>
			</button>

			<section class="caidel-chat__panel" data-caidel-chat-panel role="dialog" aria-label="<?php esc_attr_e( 'Shop assistant', 'caidel' ); ?>" hidden>
				<header class="caidel-chat__header">
					<h2 class="caidel-chat__title"><?php echo esc_html( $look['title'] ); ?></h2>
					<button type="button" class="caidel-chat__restart" data-caidel-chat-restart><?php esc_html_e( 'Start over', 'caidel' ); ?></button>
					<button type="button" class="caidel-chat__close" data-caidel-chat-close aria-label="<?php esc_attr_e( 'Close', 'caidel' ); ?>">&times;</button>
				</header>

				<div class="caidel-chat__log" data-caidel-chat-log aria-live="polite"></div>

				<form class="caidel-chat__form" data-caidel-chat-form>
					<label class="screen-reader-text" for="caidel-chat-input"><?php esc_html_e( 'Your message', 'caidel' ); ?></label>
					<textarea
						id="caidel-chat-input"
						class="caidel-chat__input"
						data-caidel-chat-input
						rows="1"
						autocomplete="off"
						placeholder="<?php echo esc_attr( $look['placeholder'] ); ?>"></textarea>
					<button type="submit" class="caidel-chat__send"><?php esc_html_e( 'Send', 'caidel' ); ?></button>
				</form>
			</section>
		</div>
		<?php
	}

	/**
	 * Cache-busting version for an asset.
	 *
	 * @param string $path Absolute path to the file.
	 * @return string
	 */
	private function asset_version( $path ) {
		return file_exists( $path ) ? (string) filemtime( $path ) : Caidel_Plugin::VERSION;
	}
}
