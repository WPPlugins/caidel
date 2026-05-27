<?php
/**
 * Export functionality for CAIDEL plugin.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Caidel_Export_Trait {

	/**
	 * Handle CSV export AJAX requests.
	 */
	public function ajax_export_csv() {
		check_ajax_referer( 'caidel_export_csv', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'caidel' ) );
		}

		if ( ! class_exists( 'WooCommerce' ) ) {
			wp_send_json_error( __( 'WooCommerce must be active to export products.', 'caidel' ) );
		}

		if ( ! class_exists( 'WC_Product_CSV_Exporter' ) ) {
			if ( ! defined( 'WC_ABSPATH' ) ) {
				wp_send_json_error( __( 'WooCommerce exporter is unavailable.', 'caidel' ) );
			}

			include_once WC_ABSPATH . 'includes/export/class-wc-product-csv-exporter.php';
		}

		if ( ! class_exists( 'WC_Product_CSV_Exporter' ) ) {
			wp_send_json_error( __( 'WooCommerce exporter is unavailable.', 'caidel' ) );
		}

		$exporter                  = new WC_Product_CSV_Exporter();
		$column_names              = $exporter->get_column_names();
		$column_names['permalink'] = __( 'Permalink', 'caidel' );

		$exporter->set_column_names( $column_names );
		$exporter->set_columns_to_export( array_keys( $column_names ) );
		$exporter->prepare_data_to_export();

		$rows = method_exists( $exporter, 'get_rows' ) ? $exporter->get_rows() : $this->get_export_rows_via_reflection( $exporter );

		$filename = 'products-' . gmdate( 'Y-m-d' ) . '.csv';
		header( 'Content-Type: text/csv' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$output = fopen( 'php://output', 'w' );

		fputcsv( $output, array_keys( $column_names ) );

		foreach ( $rows as $row ) {
			fputcsv( $output, $row );
		}

		exit;
	}

	/**
	 * Export rows fallback.
	 *
	 * @param WC_Product_CSV_Exporter $exporter Exporter instance.
	 * @return array
	 */
	private function get_export_rows_via_reflection( $exporter ) {
		if ( method_exists( $exporter, 'get_rows' ) ) {
			return $exporter->get_rows();
		}

		$property = new ReflectionProperty( $exporter, 'row_data' );
		$property->setAccessible( true );

		return (array) $property->getValue( $exporter );
	}

	/**
	 * Add permalink column to CSV export.
	 *
	 * @param array $columns Export columns.
	 * @return array
	 */
	public function register_permalink_export_column( $columns ) {
		$columns['permalink'] = __( 'Permalink', 'caidel' );

		return $columns;
	}

	/**
	 * Populate the permalink column.
	 *
	 * @param string     $value   Existing column value.
	 * @param WC_Product $product Product instance.
	 * @return string
	 */
	public function add_permalink_export_value( $value, $product ) {
		return get_permalink( $product->get_id() );
	}
}
