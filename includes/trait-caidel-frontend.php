<?php
/**
 * Frontend functionality for CAIDEL plugin.
 *
 * The hosted embed and its Gutenberg block were removed in 1.2.0. Search results
 * are now rendered by the merchant's own theme from the CAIDEL retrieval API, so
 * nothing is loaded into the browser from the CAIDEL server.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Caidel_Frontend_Trait {

	/**
	 * Redirect generic WordPress search to WooCommerce product search.
	 *
	 * Some themes send search queries to the generic WordPress search rather than
	 * the WooCommerce product search, which leaves product results unreachable.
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
