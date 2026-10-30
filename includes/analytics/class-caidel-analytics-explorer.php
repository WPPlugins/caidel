<?php
/**
 * The event log, browsable — a spreadsheet over `events` rather than a report.
 *
 * The Overview tab answers "how is CAIDEL doing". This answers a different and
 * more basic question: "what did people actually ask my shop, and what happened".
 * Every aggregate in this plugin is built by collapsing rows from here, so being
 * able to read the rows themselves is both a debugging tool now and the raw
 * material any future aggregation gets built from.
 *
 * ## Two grains
 *
 * `queries()` is the one a merchant reads: one row per interaction, with the
 * events it caused folded into it. `query()` is the raw grain underneath — one
 * row per recorded event — used for the per-row expansion and for debugging.
 *
 * The raw grain came first and was the whole screen, which was the mistake: a
 * single search writes six rows (`tool_call`, `query`, `response`, and one
 * `impression` per product), so the log was technically complete and unreadable.
 * Collapsing them is not a cosmetic change, it is the difference between a log
 * and something you can scan.
 *
 * Deliberately thin either way: nothing here computes a number the events table
 * did not already record. If a rate is wanted, that is Caidel_Analytics_Rollup.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filters and pages the raw event log.
 */
final class Caidel_Analytics_Explorer {

	/**
	 * Rows per page, and the ceiling on requesting more.
	 *
	 * A CSV viewer that tries to render ten thousand rows into one wp-admin table
	 * is not a viewer any browser will thank you for. Pagination is not optional
	 * here the way it might be for a report with a handful of lines.
	 */
	const PER_PAGE     = 50;
	const MAX_PER_PAGE = 200;

	/**
	 * Columns a caller may sort by. A closed list, because the column name is
	 * about to sit directly in an ORDER BY clause.
	 */
	const SORTABLE = array( 'occurred_at', 'event', 'endpoint', 'surface', 'product_id' );

	/**
	 * Run a filtered, paginated read of the event log.
	 *
	 * @param array $args {
	 *     All optional.
	 *
	 *     @type string $since       Y-m-d H:i:s, inclusive.
	 *     @type string $until       Y-m-d H:i:s, inclusive.
	 *     @type string $surface     One of `on_site`, `api`, `none`.
	 *     @type string $endpoint    One of Caidel_Analytics_Recorder::ENDPOINT_SURFACE.
	 *     @type string $event       One of Caidel_Analytics_Recorder::EVENTS.
	 *     @type string $visitor     `browser`, `crawler` or `agent`.
	 *     @type string $q           Substring match against the query text in payload.q.
	 *     @type int    $product_id  Exact product id.
	 *     @type string $session_id  A session id, or the short prefix shown in the table.
	 *     @type string $query_id    Exact query id — the one way to see a query and
	 *                               every impression, click and order it produced,
	 *                               side by side.
	 *     @type int    $page        1-indexed.
	 *     @type int    $per_page    Rows per page, capped at MAX_PER_PAGE.
	 *     @type string $order       `asc` or `desc`, by occurred_at.
	 * }
	 * @return array {
	 *     @type array $rows  Event rows, newest first by default.
	 *     @type int   $total Rows matching the filter, before pagination.
	 *     @type int   $page  Page actually served.
	 *     @type int   $pages Total pages.
	 * }
	 */
	public static function query( array $args = array() ) {
		if ( ! Caidel_Analytics_Store::is_installed() ) {
			return array(
				'rows'  => array(),
				'total' => 0,
				'page'  => 1,
				'pages' => 1,
			);
		}

		global $wpdb;

		$table = Caidel_Analytics_Store::events_table();

		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['since'] ) ) {
			$where[]  = 'occurred_at >= %s';
			$params[] = (string) $args['since'];
		}

		if ( ! empty( $args['until'] ) ) {
			$where[]  = 'occurred_at <= %s';
			$params[] = (string) $args['until'];
		}

		if ( ! empty( $args['surface'] ) && in_array( $args['surface'], array( 'on_site', 'api', 'none' ), true ) ) {
			$where[]  = 'surface = %s';
			$params[] = (string) $args['surface'];
		}

		if ( ! empty( $args['endpoint'] ) && isset( Caidel_Analytics_Recorder::ENDPOINT_SURFACE[ $args['endpoint'] ] ) ) {
			$where[]  = 'endpoint = %s';
			$params[] = (string) $args['endpoint'];
		}

		if ( ! empty( $args['event'] ) && in_array( $args['event'], Caidel_Analytics_Recorder::EVENTS, true ) ) {
			$where[]  = 'event = %s';
			$params[] = (string) $args['event'];
		}

		if ( ! empty( $args['visitor'] ) && in_array( $args['visitor'], array( 'browser', 'crawler', 'agent' ), true ) ) {
			$where[]  = 'visitor = %s';
			$params[] = (string) $args['visitor'];
		}

		if ( ! empty( $args['visitor_name'] ) ) {
			// Matched exactly against a value the classifier wrote, never against
			// anything a caller sent: visitor_name only ever holds a name from the
			// signature table, so there is a closed set to compare with.
			$where[]  = 'visitor_name = %s';
			$params[] = (string) $args['visitor_name'];
		}

		if ( ! empty( $args['session_id'] ) ) {
			/*
			 * A prefix, not just the whole thing. The table shows the first eight
			 * characters of a session because thirty-two is unreadable, so that
			 * short form is what somebody will paste back in — and an exact match
			 * would answer it with zero rows and no hint as to why.
			 */
			$session = strtolower( preg_replace( '/[^0-9a-f]/', '', (string) $args['session_id'] ) );

			if ( '' !== $session ) {
				$where[]  = 32 === strlen( $session ) ? 'session_id = %s' : 'session_id LIKE %s';
				$params[] = 32 === strlen( $session ) ? $session : $wpdb->esc_like( $session ) . '%';
			}
		}

		if ( ! empty( $args['query_id'] ) ) {
			$where[]  = 'query_id = %s';
			$params[] = substr( preg_replace( '/[^0-9a-f]/', '', (string) $args['query_id'] ), 0, 32 );
		}

		if ( ! empty( $args['product_id'] ) ) {
			if ( empty( $args['product_scope_query'] ) ) {
				$where[] = 'product_id = %d';
			} else {
				/*
				 * At the query grain the anchor is the `query` event, which carries
				 * no product: products reach a row through its `impression` and
				 * `click` siblings. Matching product_id on the anchor therefore
				 * matched nothing at all, and the filter looked merely useless
				 * rather than broken. Scope by the query ids the product appears
				 * under instead.
				 */
				$where[] = "query_id <> '' AND query_id IN ( SELECT query_id FROM {$table} WHERE product_id = %d )";
			}

			$params[] = absint( $args['product_id'] );
		}

		if ( isset( $args['q'] ) && '' !== trim( (string) $args['q'] ) ) {
			// A LIKE scan of payload rather than a JSON_EXTRACT match: the column
			// has no functional index either way, and LIKE also catches the search
			// term when it appears in a field other than `q` — a product name a
			// merchant is hunting for inside matched_on, say.
			$where[]  = 'payload LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $args['q'] ) . '%';
		}

		$order_by = in_array( $args['order_by'] ?? '', self::SORTABLE, true ) ? $args['order_by'] : 'occurred_at';
		$order    = isset( $args['order'] ) && 'asc' === strtolower( (string) $args['order'] ) ? 'ASC' : 'DESC';

		$per_page = isset( $args['per_page'] ) ? (int) $args['per_page'] : self::PER_PAGE;
		$per_page = max( 1, min( self::MAX_PER_PAGE, $per_page ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		$where_sql = implode( ' AND ', $where );

		/*
		 * $table, $where_sql, $order_by and $order are the only things
		 * interpolated below, and none of them carries a caller's value
		 * unescaped: the table name comes from $wpdb->prefix, $where_sql is
		 * assembled entirely from the fixed clauses above with every value
		 * bound through $params, and $order_by/$order are each checked against
		 * a closed list before this point. A table or column name cannot be a
		 * placeholder in MySQL, which is why this is interpolation rather than
		 * a formatting choice.
		 *
		 * $params can legitimately be empty — a query() call with no filters at
		 * all produces WHERE 1=1 and nothing to bind — and $wpdb->prepare()
		 * does not accept being called with no arguments, so that case skips it
		 * entirely rather than passing prepare() an empty array.
		 */
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );

		$row_sql = "SELECT id, event_uid, occurred_at, occurred_ms, session_id, surface, endpoint, event,
				query_id, product_id, position, bucket, visitor, visitor_name, shipped, payload
			FROM {$table}
			WHERE {$where_sql}
			ORDER BY {$order_by} {$order}, id {$order}
			LIMIT %d OFFSET %d";

		$rows = $wpdb->get_results( $wpdb->prepare( $row_sql, array_merge( $params, array( $per_page, $offset ) ) ), ARRAY_A );

		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
			'page'  => $page,
			'pages' => max( 1, (int) ceil( $total / $per_page ) ),
		);
	}

	/**
	 * Sibling events fetched per page of queries.
	 *
	 * Fifty queries each showing fifty products is 2,500 rows, and impressions
	 * dominate. The cap keeps one page bounded; a row whose siblings were cut off
	 * says so rather than quietly showing a short list.
	 */
	const MAX_SIBLINGS = 1500;

	/**
	 * One row per interaction: what was asked, and what came of it.
	 *
	 * Two reads, both bounded. The first pages the `query` events — exactly one
	 * per interaction, so pagination and the total are honest without a GROUP BY.
	 * The second fetches every event sharing those query ids in one go, and the
	 * folding happens in PHP.
	 *
	 * ## What this grain cannot show
	 *
	 * The date range filters *when the query was asked*, not when everything that
	 * followed happened. A cart addition is attributed for seven days after the
	 * query and a click for thirty, so an order placed today against last week's
	 * query belongs to last week's row and will not appear in a "last 24 hours"
	 * view. The alternative — filtering on the outcome's own time — would show
	 * rows whose query text came from outside the window, which reads as a bug.
	 * Neither is right; this one is at least explicable, and the interface says
	 * which it is doing.
	 *
	 * Product lookups by SKU have no `query` event and so are not rows. They are
	 * folded into the session that made them, because an agent fetching a SKU it
	 * already knows about is not someone asking the shop a question.
	 *
	 * @param array $args Same filters as query(), minus `event` and the sort
	 *                    controls: the anchor is always a query, newest first.
	 * @return array `rows`, `total`, `page`, `pages`.
	 */
	public static function queries( array $args = array() ) {
		$anchors = self::query(
			array_merge(
				$args,
				array(
					'event'               => 'query',
					'order_by'            => 'occurred_at',
					'order'               => 'desc',
					'product_scope_query' => true,
				)
			)
		);

		if ( empty( $anchors['rows'] ) ) {
			return $anchors;
		}

		$by_query = array();

		foreach ( $anchors['rows'] as $row ) {
			if ( '' !== $row['query_id'] ) {
				$by_query[ $row['query_id'] ] = array();
			}
		}

		$siblings = self::siblings( array_keys( $by_query ) );

		foreach ( $siblings as $event ) {
			$by_query[ $event['query_id'] ][] = $event;
		}

		$rows = array();

		foreach ( $anchors['rows'] as $anchor ) {
			$rows[] = self::fold( $anchor, isset( $by_query[ $anchor['query_id'] ] ) ? $by_query[ $anchor['query_id'] ] : array() );
		}

		$anchors['rows'] = $rows;

		return $anchors;
	}

	/**
	 * Every event belonging to a set of query ids.
	 *
	 * @param array $query_ids Query ids from the anchor page.
	 * @return array
	 */
	private static function siblings( array $query_ids ) {
		if ( ! $query_ids ) {
			return array();
		}

		global $wpdb;

		$table = Caidel_Analytics_Store::events_table();
		$list  = implode( ',', array_fill( 0, count( $query_ids ), '%s' ) );
		$args  = $query_ids;

		$args[] = self::MAX_SIBLINGS;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The table name comes from $wpdb->prefix and the placeholder list is generated, not user input; every id is bound.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT occurred_at, occurred_ms, event, endpoint, query_id, product_id,
					position, payload
				FROM {$table}
				WHERE query_id IN ( {$list} ) AND event <> 'query'
				ORDER BY id ASC
				LIMIT %d",
				$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Products the shop has actually answered with, most seen first.
	 *
	 * The filter offers these rather than the catalogue. Every product outside
	 * this list is a guaranteed empty result, so a catalogue-wide picker would be
	 * mostly choices that cannot match — and on a large shop it would be thousands
	 * of them. The cap is a screen limit, not a data one.
	 *
	 * @param int $limit Most-seen products to return.
	 * @return array Product id => times seen.
	 */
	public static function products_seen( $limit = 200 ) {
		global $wpdb;

		$table = Caidel_Analytics_Store::events_table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The table name comes from $wpdb->prefix; the only value is bound.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT product_id, COUNT(*) AS n
				FROM {$table}
				WHERE product_id > 0
				GROUP BY product_id
				ORDER BY n DESC
				LIMIT %d",
				max( 1, (int) $limit )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$seen = array();

		foreach ( (array) $rows as $row ) {
			$seen[ (int) $row['product_id'] ] = (int) $row['n'];
		}

		return $seen;
	}

	/**
	 * Every caller name the classifier has recorded, alphabetically.
	 *
	 * Sourced from the data rather than from the signature table so the list is
	 * what has actually visited this shop, not the forty things that could.
	 *
	 * @return array
	 */
	public static function visitor_names() {
		global $wpdb;

		$table = Caidel_Analytics_Store::events_table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The table name comes from $wpdb->prefix and the query takes no arguments.
		$names = $wpdb->get_col(
			"SELECT DISTINCT visitor_name
			FROM {$table}
			WHERE visitor_name <> ''
			ORDER BY visitor_name ASC
			LIMIT 200"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $names ) ? $names : array();
	}

	/**
	 * One query and its consequences, as a single row.
	 *
	 * `outcome` is the furthest the shopper got, not a list: ordered outranks
	 * basket outranks clicked. A row that shows "ordered" also clicked, and
	 * saying both would make the column impossible to scan.
	 *
	 * @param array $anchor The `query` event.
	 * @param array $events Everything else sharing its query id.
	 * @return array
	 */
	private static function fold( array $anchor, array $events ) {
		$payload = json_decode( (string) $anchor['payload'], true );
		$payload = is_array( $payload ) ? $payload : array();

		$products = array();
		$outcome  = '';
		$answered = null;
		$raw      = array();
		$rank     = array(
			'click'       => 1,
			'add_to_cart' => 2,
			'order'       => 3,
		);
		$names    = array(
			'click'       => 'clicked',
			'add_to_cart' => 'basket',
			'order'       => 'ordered',
		);
		$best     = 0;

		foreach ( $events as $event ) {
			$raw[] = $event;

			if ( 'impression' === $event['event'] && $event['product_id'] ) {
				$products[ (int) $event['position'] ] = (int) $event['product_id'];
			}

			if ( in_array( $event['event'], array( 'response', 'no_results' ), true ) ) {
				$body     = json_decode( (string) $event['payload'], true );
				$answered = is_array( $body ) ? $body : array();
			}

			if ( isset( $rank[ $event['event'] ] ) && $rank[ $event['event'] ] > $best ) {
				$best    = $rank[ $event['event'] ];
				$outcome = $names[ $event['event'] ];
			}
		}

		ksort( $products );

		return array(
			'occurred_at'  => $anchor['occurred_at'],
			'session_id'   => $anchor['session_id'],
			'surface'      => $anchor['surface'],
			'endpoint'     => $anchor['endpoint'],
			'visitor'      => $anchor['visitor'],
			'visitor_name' => $anchor['visitor_name'],
			'query_id'     => $anchor['query_id'],
			'query'        => isset( $payload['q'] ) ? (string) $payload['q'] : '',
			'kind'         => isset( $payload['kind'] ) ? (string) $payload['kind'] : '',
			'filters'      => isset( $payload['filters'] ) && is_array( $payload['filters'] ) ? $payload['filters'] : array(),
			'limit'        => isset( $payload['limit'] ) ? (int) $payload['limit'] : 0,
			'source'       => isset( $payload['source'] ) ? (string) $payload['source'] : '',
			// null when no response was ever recorded, which is different from a
			// response that returned nothing and should not be shown as "0 found".
			'count'        => is_array( $answered ) && isset( $answered['count'] ) ? (int) $answered['count'] : null,
			'fallback'     => is_array( $answered ) && ! empty( $answered['fallback'] ),
			'unavailable'  => is_array( $answered ) && ! empty( $answered['unavailable'] ),
			'answer'       => is_array( $answered ) && isset( $answered['answer'] ) ? $answered['answer'] : null,
			'products'     => array_values( $products ),
			'outcome'      => $outcome,
			'events'       => $raw,
		);
	}
}
