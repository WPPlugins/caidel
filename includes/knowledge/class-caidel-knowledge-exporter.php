<?php
/**
 * Orchestrates the full public knowledge export.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs every extractor and packs the result into a single archive.
 */
final class Caidel_Knowledge_Exporter {

	/**
	 * Format version of the archive layout. Bump when the layout changes.
	 */
	const SCHEMA_VERSION = '1.0';

	/**
	 * Export options.
	 *
	 * @var array
	 */
	private $options;

	/**
	 * Export writer.
	 *
	 * @var Caidel_Knowledge_Writer
	 */
	private $writer;

	/**
	 * Constructor.
	 *
	 * @param array $options Export options.
	 */
	public function __construct( array $options = array() ) {
		$this->options = wp_parse_args(
			$options,
			array(
				'include_private_coupons' => false,
			)
		);
	}

	/**
	 * Build the archive.
	 *
	 * @return array {
	 *     @type string $path     Absolute path to the archive.
	 *     @type string $filename Suggested download file name.
	 * }
	 * @throws RuntimeException When the archive cannot be produced.
	 */
	public function run() {
		$this->raise_limits();

		$this->writer = new Caidel_Knowledge_Writer();

		try {
			$site = new Caidel_Knowledge_Site();
			$site->export( $this->writer );

			$content = new Caidel_Knowledge_Content();
			$content->export( $this->writer );

			if ( $this->is_woocommerce_active() ) {
				$products = new Caidel_Knowledge_Products();
				$products->export( $this->writer );

				$store = new Caidel_Knowledge_Store( $this->options['include_private_coupons'] );
				$store->export( $this->writer );
			}

			$manifest = $this->build_manifest();

			$this->writer->add_string( 'README.md', Caidel_Knowledge_Readme::render( $manifest ) );
			$this->writer->add_json( 'manifest.json', $manifest );

			$filename = $this->filename();
			$path     = $this->writer->build_archive( $filename );
		} catch ( Throwable $error ) {
			$this->cleanup();

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new RuntimeException( $error->getMessage(), 0 );
		}

		return array(
			'path'     => $path,
			'filename' => $filename,
		);
	}

	/**
	 * Remove the staging directory once the archive has been sent.
	 */
	public function cleanup() {
		if ( $this->writer instanceof Caidel_Knowledge_Writer ) {
			$this->writer->cleanup();
		}
	}

	/**
	 * Describe the archive contents and the environment that produced them.
	 *
	 * @return array
	 */
	private function build_manifest() {
		$files  = $this->writer->get_file_index();
		$counts = $this->writer->get_counts();

		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'generated_at'   => gmdate( DATE_ATOM ),
			'generator'      => array(
				'plugin'  => 'CAIDEL',
				'version' => Caidel_Plugin::VERSION,
			),
			'site'           => array(
				'name'     => Caidel_Html_To_Markdown::decode( get_bloginfo( 'name' ) ),
				'url'      => home_url( '/' ),
				'locale'   => get_locale(),
				'timezone' => wp_timezone_string(),
				'currency' => $this->is_woocommerce_active() ? get_woocommerce_currency() : '',
			),
			'environment'    => array(
				'wordpress'      => get_bloginfo( 'version' ),
				'woocommerce'    => defined( 'WC_VERSION' ) ? WC_VERSION : '',
				'php'            => PHP_VERSION,
				'theme'          => wp_get_theme()->get( 'Name' ),
				'active_plugins' => $this->active_plugins(),
			),
			'options'        => array(
				'include_private_coupons' => (bool) $this->options['include_private_coupons'],
				'media_binaries'          => false,
				'languages'               => array( get_locale() ),
			),
			'counts'         => $counts,
			'files'          => $files,
			'limitations'    => $this->limitations(),
		);
	}

	/**
	 * Known limitations of this export, recorded so consumers can plan around them.
	 *
	 * @return array
	 */
	private function limitations() {
		$limitations = array(
			'Single language only: content is exported in the site default locale (' . get_locale() . '). Translations from WPML, Polylang or TranslatePress are not followed.',
			'Media is exported as URLs and alt text only. No image, video or document binaries are included.',
			'The export runs synchronously in one request. Very large catalogues may exceed the PHP time or memory limit.',
			'Only published, non password protected content is included. Drafts, private posts, orders and customer data are never exported.',
		);

		if ( ! $this->options['include_private_coupons'] ) {
			$limitations[] = 'Coupons are only included when their code appears in public site content. Non-advertised coupons were skipped.';
		}

		if ( ! $this->is_woocommerce_active() ) {
			$limitations[] = 'WooCommerce is not active, so no catalogue, shipping, payment or tax data was exported.';
		}

		return $limitations;
	}

	/**
	 * Active plugin names and versions. These are already visible to any
	 * visitor through asset URLs and markup, and they tell a consumer which
	 * extra data sources to expect.
	 *
	 * @return array
	 */
	private function active_plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$all    = get_plugins();
		$active = array();

		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$active[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}

		return $active;
	}

	/**
	 * Suggested archive file name.
	 *
	 * @return string
	 */
	private function filename() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = $host ? sanitize_file_name( $host ) : 'site';

		return 'caidel-knowledge-' . $host . '-' . gmdate( 'Y-m-d' ) . '.zip';
	}

	/**
	 * Whether the catalogue extractors can run.
	 *
	 * @return bool
	 */
	private function is_woocommerce_active() {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_products' );
	}

	/**
	 * Give the export as much time and memory as the host allows.
	 */
	private function raise_limits() {
		wp_raise_memory_limit( 'admin' );

		if ( function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged
			@set_time_limit( 0 );
		}
	}
}
