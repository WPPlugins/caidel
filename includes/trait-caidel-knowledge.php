<?php
/**
 * Public knowledge export endpoint for the CAIDEL plugin.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Caidel_Knowledge_Trait {

	/**
	 * Handle the knowledge export request and stream the archive back.
	 */
	public function ajax_export_knowledge() {
		check_ajax_referer( 'caidel_export_knowledge', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'Insufficient permissions.', 'caidel' ),
				esc_html__( 'CAIDEL knowledge export', 'caidel' ),
				array( 'response' => 403 )
			);
		}

		$this->load_knowledge_classes();

		$options = array(
			'include_private_coupons' => isset( $_POST['include_private_coupons'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['include_private_coupons'] ) ),
		);

		$exporter = new Caidel_Knowledge_Exporter( $options );

		try {
			$archive = $exporter->run();
		} catch ( Throwable $error ) {
			wp_die(
				esc_html( $error->getMessage() ),
				esc_html__( 'CAIDEL knowledge export failed', 'caidel' ),
				array(
					'response'  => 500,
					'back_link' => true,
				)
			);
		}

		$this->stream_knowledge_archive( $archive['path'], $archive['filename'] );

		$exporter->cleanup();

		exit;
	}

	/**
	 * Send the archive to the browser as a download.
	 *
	 * @param string $path     Absolute path to the archive.
	 * @param string $filename Download file name.
	 */
	private function stream_knowledge_archive( $path, $filename ) {
		nocache_headers();

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		readfile( $path );

		wp_delete_file( $path );
	}

	/**
	 * Load the knowledge export classes on demand.
	 */
	private function load_knowledge_classes() {
		$directory = __DIR__ . '/knowledge/';

		require_once $directory . 'class-caidel-html-to-markdown.php';
		require_once $directory . 'class-caidel-knowledge-writer.php';
		require_once $directory . 'class-caidel-knowledge-site.php';
		require_once $directory . 'class-caidel-knowledge-content.php';
		require_once $directory . 'class-caidel-knowledge-products.php';
		require_once $directory . 'class-caidel-knowledge-store.php';
		require_once $directory . 'class-caidel-knowledge-readme.php';
		require_once $directory . 'class-caidel-knowledge-exporter.php';
	}
}
