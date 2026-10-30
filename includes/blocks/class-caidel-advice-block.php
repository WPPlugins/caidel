<?php
/**
 * A product finder block, answered by the shop's own assistant.
 *
 * Rendered on the server and enhanced in the browser, in that order and for a
 * reason. The server render means the block works with JavaScript switched off,
 * that a result has a URL somebody can share, and that a shopper who arrives on
 * one sees products in the first paint rather than a spinner. The enhancement
 * means the second question does not cost a page load.
 *
 * The search box is never replaced by its own results. A shopper who describes
 * what they want and does not see it is one keystroke from asking differently,
 * which is the whole point: this is a search box that understands sentences, not
 * a conversation to be conducted.
 *
 * Nothing is loaded from a CAIDEL server. The markup is the merchant's theme, the
 * data comes from the merchant's own REST endpoint, and the only third party is
 * the retrieval service the merchant already configured.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and renders the product finder block.
 */
final class Caidel_Advice_Block {

	/**
	 * Query variable carrying the shopper's question.
	 *
	 * Prefixed because it lands on whatever page holds the block, next to whatever
	 * else that page reads from the query string.
	 */
	const QUERY_VAR = 'caidel_q';

	/**
	 * Largest number of products the block will ask for.
	 */
	const MAX_LIMIT = 10;

	/**
	 * Assistant payload builder.
	 *
	 * @var Caidel_Agent_Assistant
	 */
	private $assistant;

	/**
	 * Catalogue payload builder, used when the assistant is unavailable.
	 *
	 * @var Caidel_Agent_Rest
	 */
	private $rest;

	/**
	 * Constructor.
	 *
	 * @param Caidel_Agent_Assistant $assistant Assistant payload builder.
	 * @param Caidel_Agent_Rest      $rest      Catalogue payload builder.
	 */
	public function __construct( Caidel_Agent_Assistant $assistant, Caidel_Agent_Rest $rest ) {
		$this->assistant = $assistant;
		$this->rest      = $rest;
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * Register the block type from its metadata.
	 */
	public function register_block() {
		if ( ! function_exists( 'register_block_type' ) || ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		register_block_type(
			dirname( __DIR__, 2 ) . '/blocks/advice',
			array( 'render_callback' => array( $this, 'render' ) )
		);
	}

	/**
	 * Render the block.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public function render( $attributes ) {
		$attributes = wp_parse_args(
			is_array( $attributes ) ? $attributes : array(),
			array(
				'heading'     => '',
				'placeholder' => '',
				'buttonLabel' => '',
				'limit'       => 3,
				'suggestions' => '',
			)
		);

		$limit = max( 1, min( self::MAX_LIMIT, (int) $attributes['limit'] ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A search, not a state change.
		$question = isset( $_GET[ self::QUERY_VAR ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ) : '';

		$this->enqueue_view_script( $limit );

		$heading     = '' !== $attributes['heading'] ? $attributes['heading'] : __( 'Describe what you need, in your own words', 'caidel' );
		$placeholder = '' !== $attributes['placeholder'] ? $attributes['placeholder'] : __( 'e.g. a gentle cleanser that will not make my skin red', 'caidel' );
		$button      = '' !== $attributes['buttonLabel'] ? $attributes['buttonLabel'] : __( 'Ask', 'caidel' );

		ob_start();
		?>
		<div <?php echo wp_kses_data( get_block_wrapper_attributes( array( 'class' => 'caidel-finder' ) ) ); ?>
			data-caidel-finder="1" data-limit="<?php echo esc_attr( (string) $limit ); ?>">
			<?php if ( '' !== $heading ) : ?>
				<h2 class="caidel-finder__title"><?php echo esc_html( $heading ); ?></h2>
			<?php endif; ?>

			<?php /* GET, and to the current page: a result keeps a URL, and no JavaScript is required to reach one. */ ?>
			<form class="caidel-finder__form" role="search" method="get" action="<?php echo esc_url( $this->current_url() ); ?>">
				<label class="screen-reader-text" for="caidel-finder-q"><?php esc_html_e( 'Describe the product you are looking for', 'caidel' ); ?></label>
				<input
					type="search"
					id="caidel-finder-q"
					name="<?php echo esc_attr( self::QUERY_VAR ); ?>"
					value="<?php echo esc_attr( $question ); ?>"
					placeholder="<?php echo esc_attr( $placeholder ); ?>"
					autocomplete="off"
					class="caidel-finder__input">
				<?php $this->render_hidden_query_args(); ?>
				<button type="submit" class="caidel-finder__submit"><?php echo esc_html( $button ); ?></button>
			</form>

			<?php $this->render_suggestions( $attributes['suggestions'] ); ?>

			<div class="caidel-finder__results" data-caidel-results aria-live="polite" aria-busy="false">
				<?php
				if ( '' !== $question ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in results_html().
					echo $this->results_html( $question, $limit );
				}
				?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The results for one question, as markup.
	 *
	 * @param string $question Shopper question.
	 * @param int    $limit    Maximum products.
	 * @return string
	 */
	public function results_html( $question, $limit ) {
		$payload = $this->assistant->is_enabled()
			? $this->assistant->advice_payload( $question, $limit, false )
			: null;

		/*
		 * The block answers twice over: this path renders on the server when a
		 * shopper arrives with ?caidel_q= in the URL — a shared link, a
		 * bookmark, or a browser with no JavaScript — while the usual path is
		 * view.js calling the REST endpoint, which records itself. Both are the
		 * block, and only this one is invisible to the endpoint.
		 */
		$query_id = Caidel_Analytics_Recorder::record_response(
			'advice_block',
			$question,
			is_array( $payload ) ? Caidel_Analytics_Recorder::product_ids( $payload ) : array(),
			array(
				'via'       => 'server_render',
				'fallback'  => ! is_array( $payload ) || empty( $payload['summary'] ),
				'preferred' => is_array( $payload ) && ! empty( $payload['steering'] ),
				'steered'   => is_array( $payload ) && ! empty( $payload['steering']['changed'] ),
			)
		);

		if ( is_array( $payload ) ) {
			$payload = Caidel_Analytics_Attribution::tag_payload( $payload, $query_id, 'advice_block' );
		}

		$summary = '';

		if ( is_array( $payload ) ) {
			$summary  = isset( $payload['summary'] ) ? (string) $payload['summary'] : '';
			$products = isset( $payload['products'] ) ? $payload['products'] : array();
		} else {
			/*
			 * The assistant is off, or its service did not answer. Ranked search
			 * needs neither, so the shopper still gets products — without the
			 * written answer, which is the part that was unavailable.
			 */
			$fallback = $this->rest->search_payload(
				$question,
				array(
					'limit'  => $limit,
					'detail' => 'full',
					'hints'  => false,
				)
			);

			$products = isset( $fallback['products'] ) ? $fallback['products'] : array();
		}

		ob_start();

		if ( ! $products ) {
			?>
			<p class="caidel-finder__empty">
				<?php esc_html_e( 'Nothing in the shop matches that yet. Try describing it differently — what it is for, or what it must avoid.', 'caidel' ); ?>
			</p>
			<?php
			return (string) ob_get_clean();
		}

		if ( '' !== $summary ) {
			?>
			<p class="caidel-finder__summary"><?php echo esc_html( $summary ); ?></p>
			<?php
		}

		// The shop's own preference moved something: disclosed in one line, as
		// view.js does for the same answer fetched in the browser.
		if ( is_array( $payload ) && ! empty( $payload['steering']['changed'] ) ) {
			$favours = isset( $payload['steering']['favours'] ) && is_array( $payload['steering']['favours'] ) ? $payload['steering']['favours'] : array();
			?>
			<p class="caidel-finder__steering">
				<?php
				printf(
					/* translators: %s: what the shop's ranking preference favours, e.g. "bundles and sets first". */
					esc_html__( 'Ordered with the shop\'s preference: %s.', 'caidel' ),
					esc_html( implode( ', ', array_map( 'strval', $favours ) ) )
				);
				?>
			</p>
			<?php
		}
		?>
		<ul class="caidel-finder__list">
			<?php foreach ( $products as $product ) : ?>
				<?php $this->render_card( $product ); ?>
			<?php endforeach; ?>
		</ul>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * One product card.
	 *
	 * @param array $product Product record.
	 */
	private function render_card( array $product ) {
		$name  = isset( $product['name'] ) ? (string) $product['name'] : '';
		$url   = isset( $product['url'] ) ? (string) $product['url'] : '';
		$price = $this->price_label( $product );

		if ( '' === $name || '' === $url ) {
			return;
		}
		?>
		<li class="caidel-finder__card">
			<?php if ( ! empty( $product['image'] ) ) : ?>
				<a class="caidel-finder__thumb" href="<?php echo esc_url( $url ); ?>" tabindex="-1" aria-hidden="true">
					<img src="<?php echo esc_url( $product['image'] ); ?>" alt="" loading="lazy" decoding="async">
				</a>
			<?php endif; ?>
			<div class="caidel-finder__body">
				<a class="caidel-finder__name" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $name ); ?></a>
				<p class="caidel-finder__meta">
					<?php if ( '' !== $price ) : ?>
						<span class="caidel-finder__price"><?php echo esc_html( $price ); ?></span>
					<?php endif; ?>
					<?php if ( isset( $product['in_stock'] ) && ! $product['in_stock'] ) : ?>
						<span class="caidel-finder__stock"><?php esc_html_e( 'Out of stock', 'caidel' ); ?></span>
					<?php endif; ?>
				</p>
				<?php
				/*
				 * The warning comes before the reason, and it is the only thing here
				 * rendered in the theme's own alert colouring rather than muted: this
				 * product contains something the shopper said they react to, and a
				 * caution shown after the sales copy has been read too late.
				 */
				if ( ! empty( $product['contains'] ) && is_array( $product['contains'] ) ) :
					?>
					<p class="caidel-finder__warning">
						<?php
						printf(
							/* translators: %s: comma separated list of ingredients the shopper asked to avoid. */
							esc_html__( 'Contains %s, which you asked to avoid.', 'caidel' ),
							esc_html( implode( ', ', array_map( 'strval', $product['contains'] ) ) )
						);
						?>
					</p>
					<?php
				endif;

				$reason = ! empty( $product['reason'] ) ? (string) $product['reason'] : ( ! empty( $product['summary'] ) ? (string) $product['summary'] : '' );

				/*
				 * A reason the model wrote is shown as a reason. Catalogue text that
				 * merely matched is not: it arrives as a raw attribute list and
				 * reads as a claim the shop never made.
				 */
				if ( '' !== $reason && ( ! isset( $product['reason_source'] ) || 'model' === $product['reason_source'] ) ) :
					?>
					<p class="caidel-finder__reason"><?php echo esc_html( $reason ); ?></p>
					<?php
				endif;
				?>
			</div>
		</li>
		<?php
	}

	/**
	 * A displayable price for a record, which may be a range.
	 *
	 * @param array $product Product record.
	 * @return string
	 */
	private function price_label( array $product ) {
		$currency = isset( $product['currency'] ) ? (string) $product['currency'] : '';

		if ( isset( $product['price_from'], $product['price_to'] ) ) {
			return trim( $product['price_from'] . '–' . $product['price_to'] . ' ' . $currency );
		}

		if ( isset( $product['price'] ) ) {
			return trim( $product['price'] . ' ' . $currency );
		}

		return '';
	}

	/**
	 * Clickable example questions.
	 *
	 * They are the fastest way to teach a shopper that this box takes sentences.
	 * Rendered as links so they work without JavaScript, and intercepted by the
	 * script so they cost nothing when it is there.
	 *
	 * @param string $suggestions Newline separated examples.
	 */
	private function render_suggestions( $suggestions ) {
		$items = array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) $suggestions ) ) ) );

		if ( ! $items ) {
			return;
		}
		?>
		<p class="caidel-finder__chips">
			<span class="caidel-finder__chips-label"><?php esc_html_e( 'Try:', 'caidel' ); ?></span>
			<?php foreach ( $items as $item ) : ?>
				<a class="caidel-finder__chip" data-caidel-suggestion href="<?php echo esc_url( add_query_arg( self::QUERY_VAR, rawurlencode( $item ), $this->current_url() ) ); ?>"><?php echo esc_html( $item ); ?></a>
			<?php endforeach; ?>
		</p>
		<?php
	}

	/**
	 * Preserve the rest of the query string across a submission.
	 *
	 * Without this, asking a question on a filtered or paged URL silently drops
	 * whatever else that URL was carrying.
	 */
	private function render_hidden_query_args() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading the current URL, not acting on it.
		foreach ( (array) $_GET as $key => $value ) {
			$key = sanitize_key( $key );

			if ( '' === $key || self::QUERY_VAR === $key || is_array( $value ) ) {
				continue;
			}

			printf(
				'<input type="hidden" name="%1$s" value="%2$s">',
				esc_attr( $key ),
				esc_attr( sanitize_text_field( wp_unslash( $value ) ) )
			);
		}
	}

	/**
	 * The URL of the page holding the block, without the question.
	 *
	 * @return string
	 */
	private function current_url() {
		$permalink = is_singular() ? get_permalink() : home_url( add_query_arg( array() ) );

		return remove_query_arg( self::QUERY_VAR, (string) $permalink );
	}

	/**
	 * Enqueue the front-end script, only on a page that renders the block.
	 *
	 * @param int $limit Configured result limit.
	 */
	private function enqueue_view_script( $limit ) {
		$handle = 'caidel-advice-block';

		if ( wp_script_is( $handle, 'enqueued' ) ) {
			return;
		}

		// Two levels up from includes/blocks is the plugin root. One level was wrong
		// and silently so: the script 404s, the server-rendered results still show,
		// and the only thing lost is the part that makes it answer without a reload.
		$root = dirname( __DIR__, 2 );
		$base = plugin_dir_url( $root . '/caidel.php' );
		$path = $root . '/blocks/advice/view.js';

		wp_enqueue_script(
			$handle,
			$base . 'blocks/advice/view.js',
			array(),
			file_exists( $path ) ? (string) filemtime( $path ) : Caidel_Plugin::VERSION,
			true
		);

		wp_localize_script(
			$handle,
			'caidelFinder',
			array(
				'advice'   => Caidel_Agent_Endpoints::advice(),
				'search'   => Caidel_Agent_Endpoints::search(),
				'queryVar' => self::QUERY_VAR,
				'limit'    => $limit,
				'strings'  => array(
					'thinking' => __( 'Looking through the shop…', 'caidel' ),
					'failed'   => __( 'That search could not be completed. Please try again.', 'caidel' ),
					'empty'    => __( 'Nothing in the shop matches that yet. Try describing it differently — what it is for, or what it must avoid.', 'caidel' ),
					'outOf'    => __( 'Out of stock', 'caidel' ),
					/* translators: %s: comma separated list of ingredients the shopper asked to avoid. */
					'contains' => __( 'Contains %s, which you asked to avoid.', 'caidel' ),
					/* translators: %s: what the shop's ranking preference favours, e.g. "bundles and sets first". */
					'steered'  => __( 'Ordered with the shop\'s preference: %s.', 'caidel' ),
				),
			)
		);
	}
}
