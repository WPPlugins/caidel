<?php
/**
 * Constrains WooCommerce's filter widgets to the CAIDEL candidate set.
 *
 * The layered-nav and price-filter widgets do not count from the main WP_Query.
 * They build their own SQL from WC_Query's stored tax and meta queries, which
 * never contain post__in, so without this the widget counts would describe the
 * whole catalogue while the grid showed a handful of products.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Injects the candidate set into WooCommerce's filter count queries.
 */
final class Caidel_Search_Filters {

	/**
	 * Register hooks.
	 */
	public function register() {
		add_filter( 'woocommerce_get_filtered_term_product_counts_query', array( $this, 'constrain_term_counts' ) );
		add_filter( 'woocommerce_price_filter_sql', array( $this, 'constrain_price_range' ) );
		add_filter( 'woocommerce_layered_nav_count_maybe_cache', array( $this, 'skip_count_cache' ) );
	}

	/**
	 * Limit layered-nav term counts to the candidate set.
	 *
	 * Both the lookup-table and legacy count queries join the posts table and
	 * already reference it in their WHERE, so the column is unambiguous in either.
	 *
	 * @param array $query Query fragments: select, from, join, where, group_by.
	 * @return array
	 */
	public function constrain_term_counts( $query ) {
		global $wpdb;

		if ( ! Caidel_Search::is_active() || ! is_array( $query ) || ! isset( $query['where'] ) ) {
			return $query;
		}

		$ids = Caidel_Search::candidate_ids();

		$query['where'] .= $ids
			? " AND {$wpdb->posts}.ID IN (" . implode( ',', array_map( 'absint', $ids ) ) . ')'
			: ' AND 1=0';

		return $query;
	}

	/**
	 * Report the price range of the candidate set rather than the catalogue.
	 *
	 * The whole statement is replaced rather than patched, because the candidate
	 * IDs are already known and string surgery on someone else's SQL is brittle.
	 *
	 * @param string $sql Original range query.
	 * @return string
	 */
	public function constrain_price_range( $sql ) {
		global $wpdb;

		if ( ! Caidel_Search::is_active() ) {
			return $sql;
		}

		$ids = Caidel_Search::candidate_ids();

		if ( ! $ids ) {
			return $sql;
		}

		return "SELECT MIN(min_price) AS min_price, MAX(max_price) AS max_price
			FROM {$wpdb->wc_product_meta_lookup}
			WHERE product_id IN (" . implode( ',', array_map( 'absint', $ids ) ) . ')';
	}

	/**
	 * Do not cache counts for CAIDEL searches.
	 *
	 * Counts are cached in a per-taxonomy transient keyed by a hash of the SQL, and
	 * capped at a fixed number of entries. Our injected IDs change the hash on every
	 * distinct search, so caching would churn the transient and evict entries that
	 * genuinely repeat.
	 *
	 * @param bool $cache Whether to cache.
	 * @return bool
	 */
	public function skip_count_cache( $cache ) {
		return Caidel_Search::is_active() ? false : $cache;
	}
}
