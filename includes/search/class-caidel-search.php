<?php
/**
 * Per-request state for a CAIDEL-served product search.
 *
 * The candidate set is resolved once, when the query is intercepted, and read
 * again later by the layered-nav and price-filter hooks, which run against
 * separate queries of their own.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holds the candidate set for the current request.
 */
final class Caidel_Search {

	/**
	 * Whether the current request is being served by CAIDEL.
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * Ordered candidate product IDs.
	 *
	 * @var array
	 */
	private static $ids = array();

	/**
	 * The search phrase that produced the candidate set.
	 *
	 * @var string
	 */
	private static $phrase = '';

	/**
	 * Analytics query id for this request, if anything is being recorded.
	 *
	 * The query is recorded when it is intercepted, but what a shopper actually
	 * sees is decided later — after filters, pagination and sorting have run. The
	 * id is held here so the impressions written at that point belong to the same
	 * query rather than to a second one invented for them.
	 *
	 * @var string
	 */
	private static $query_id = '';

	/**
	 * Record a resolved candidate set for this request.
	 *
	 * @param string $phrase Search phrase.
	 * @param array  $ids    Ordered product IDs.
	 */
	public static function activate( $phrase, array $ids ) {
		self::$active = true;
		self::$phrase = (string) $phrase;
		self::$ids    = $ids;
	}

	/**
	 * Remember the analytics query id for this request.
	 *
	 * @param string $query_id Query id.
	 */
	public static function set_query_id( $query_id ) {
		self::$query_id = (string) $query_id;
	}

	/**
	 * The analytics query id for this request.
	 *
	 * @return string
	 */
	public static function query_id() {
		return self::$query_id;
	}

	/**
	 * Whether CAIDEL is serving the current search.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return self::$active;
	}

	/**
	 * The ordered candidate set.
	 *
	 * @return array
	 */
	public static function candidate_ids() {
		return self::$ids;
	}

	/**
	 * The phrase behind the candidate set.
	 *
	 * @return string
	 */
	public static function phrase() {
		return self::$phrase;
	}

	/**
	 * Forget the candidate set. Used by tests.
	 */
	public static function reset() {
		self::$active   = false;
		self::$ids      = array();
		self::$phrase   = '';
		self::$query_id = '';
	}
}
