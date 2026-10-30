<?php
/**
 * One description of the agent surface, read by everything that advertises it.
 *
 * The endpoint set is written down once here so the head tags, the Link headers,
 * llms.txt, the OpenSearch document, the OpenAPI description and the MCP server
 * cannot drift apart. Every renderer is a view of this class.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Canonical addresses and limits of the agent-facing API.
 */
final class Caidel_Agent_Endpoints {

	/**
	 * REST namespace.
	 */
	const NAMESPACE_V1 = 'caidel/v1';

	/**
	 * Largest result set an agent may request.
	 */
	const MAX_LIMIT = 50;

	/**
	 * Largest result set when full records are asked for.
	 */
	const DETAIL_LIMIT = 20;

	/**
	 * Largest batch of products fetched by reference.
	 */
	const BATCH_LIMIT = 20;

	/**
	 * Placeholder used where a document describes a URL template rather than a URL.
	 */
	const REF_PLACEHOLDER = '{id_or_sku}';

	/**
	 * Path of the OpenSearch description document, relative to the site root.
	 */
	const OPENSEARCH_SLUG = 'caidel-opensearch.xml';

	/**
	 * Path of the agent guide, relative to the site root.
	 */
	const LLMS_SLUG = 'llms.txt';

	/**
	 * Base URL of the namespace, without a trailing slash.
	 *
	 * @return string
	 */
	public static function base() {
		return untrailingslashit( rest_url( self::NAMESPACE_V1 ) );
	}

	/**
	 * Product search endpoint.
	 *
	 * @return string
	 */
	public static function search() {
		return self::base() . '/search';
	}

	/**
	 * Product search endpoint for a specific phrase.
	 *
	 * @param string $phrase Search phrase.
	 * @param int    $limit  Result limit, 0 to leave it at the default.
	 * @return string
	 */
	public static function search_for( $phrase, $limit = 0 ) {
		$args = array( 'q' => rawurlencode( (string) $phrase ) );

		if ( $limit > 0 ) {
			$args['limit'] = (int) $limit;
		}

		return add_query_arg( $args, self::search() );
	}

	/**
	 * Product detail endpoint.
	 *
	 * @param string $reference Product ID or SKU, or the template placeholder.
	 * @return string
	 */
	public static function product( $reference = self::REF_PLACEHOLDER ) {
		return self::base() . '/product/' . $reference;
	}

	/**
	 * Batch product detail endpoint.
	 *
	 * @param string $ids Comma separated references, or the template placeholder.
	 * @return string
	 */
	public static function products( $ids = '{id_or_sku},{id_or_sku}' ) {
		return self::base() . '/products?ids=' . $ids;
	}

	/**
	 * Shop knowledge endpoint.
	 *
	 * @return string
	 */
	public static function ask() {
		return self::base() . '/ask';
	}

	/**
	 * Recommendation endpoint.
	 *
	 * @return string
	 */
	public static function advice() {
		return self::base() . '/advice';
	}

	/**
	 * Conversational assistant endpoint.
	 *
	 * @return string
	 */
	public static function assist() {
		return self::base() . '/assist';
	}

	/**
	 * OpenAPI description document.
	 *
	 * @return string
	 */
	public static function openapi() {
		return self::base() . '/openapi.json';
	}

	/**
	 * MCP server endpoint.
	 *
	 * @return string
	 */
	public static function mcp() {
		return self::base() . '/mcp';
	}

	/**
	 * OpenSearch description document.
	 *
	 * @return string
	 */
	public static function opensearch() {
		return home_url( '/' . self::OPENSEARCH_SLUG );
	}

	/**
	 * Agent guide at the site root.
	 *
	 * @return string
	 */
	public static function llms() {
		return home_url( '/' . self::LLMS_SLUG );
	}

	/**
	 * The storefront search a human would land on.
	 *
	 * @param string $phrase Search phrase, or a template placeholder.
	 * @return string
	 */
	public static function html_search( $phrase = '{search_term_string}' ) {
		return home_url( '/?s=' . $phrase . '&post_type=product' );
	}

	/**
	 * The pointers carried in every agent response.
	 *
	 * An agent that stumbles onto one endpoint learns the rest of the surface from
	 * the answer it already asked for, without a second discovery round trip.
	 *
	 * @return array
	 */
	public static function hints() {
		return array(
			'docs'      => self::openapi(),
			'mcp'       => self::mcp(),
			'products'  => self::products(),
			'ask'       => self::ask() . '?q={question about delivery, returns or payment}',
			'advice'    => self::advice() . '?q={what the shopper said}',
			'max_limit' => self::MAX_LIMIT,
		);
	}

	/**
	 * A one line description of the store, reused across the documents.
	 *
	 * @return string
	 */
	public static function store_summary() {
		$name    = Caidel_Agent_Formatter::text( get_bloginfo( 'name' ) );
		$tagline = Caidel_Agent_Formatter::text( get_bloginfo( 'description' ) );

		$summary = '' === $tagline ? $name : $name . ' — ' . $tagline;

		// Callers put this inside a sentence of their own, so it must not arrive
		// with punctuation already attached.
		return rtrim( $summary, ' .' );
	}
}
