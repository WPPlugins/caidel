<?php
/**
 * Collapsing the event log into numbers a dashboard can read.
 *
 * The raw table answers everything and answers it slowly. A shop doing a
 * thousand searches a day writes tens of thousands of rows a day — impressions
 * dominate — and a dashboard that scans them is a dashboard that times out on the
 * hosting most WooCommerce shops actually run on.
 *
 * So every metric the Overview tab shows is pre-computed per day, per endpoint,
 * per bucket. Rows in the thousands rather than the millions, and the raw table
 * stays free to be the archive the Query Viewer tab reads unaggregated.
 *
 * ## Rates are stored as their parts
 *
 * `clicked_responses` and `responses` are stored; click-through is not. Storing
 * the ratio would make the numbers unaggregatable — the average of daily rates is
 * not the rate over the period, and every "last 30 days" figure would be subtly
 * wrong in a way nobody would catch by looking.
 *
 * ## The unit is the answer
 *
 * Every rate here is per answer: answers that got a click, answers that led to
 * a basket, orders per answer. Not per visit, because there are no visits — the
 * plugin sets no cookie and never counts people, only what it was asked and
 * what came of it. One person who asks three times is three answers, and the
 * dashboard says so. (Until 2026-09-14 the shop-wide denominators were distinct
 * sessions from a cookie; the `shop_sessions` and `basket_sessions` rows that
 * older days may still hold are read by nothing.)
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds and reads the daily rollups.
 */
final class Caidel_Analytics_Rollup {

	/**
	 * Cron hook name.
	 */
	const CRON_HOOK = 'caidel_analytics_rollup';

	/**
	 * Deepest rank that gets its own click-through row.
	 *
	 * Ten, because that is the most any surface shows in one answer, and a rank
	 * with no impressions has no rate. Deeper ranks are not stored at all rather
	 * than lumped into an "11+" row that would mix denominators.
	 */
	const RANK_CAP = 10;

	/**
	 * Metric name for each event.
	 *
	 * Spelled out rather than pluralised by appending an "s", which produced
	 * `querys` and `no_resultss` — and, less visibly, wrote the per-event count of
	 * `order` under the same name as the count of distinct orders. Those two are
	 * different numbers, and the unique key on the rollup table meant the second
	 * one silently lost.
	 *
	 * @var array
	 */
	private static $metrics = array(
		'query'       => 'queries',
		'response'    => 'responses',
		'no_results'  => 'zero_result_queries',
		'impression'  => 'impressions',
		'click'       => 'clicks',
		'add_to_cart' => 'add_to_carts',
		'order'       => 'order_lines',
		'refine'      => 'refinements',
		'chat_turn'   => 'chat_turns',
		'tool_call'   => 'tool_calls',
	);

	/**
	 * Option holding the last day whose rollup is final.
	 */
	const THROUGH_OPTION = 'caidel_rollup_through';

	/**
	 * Days that are never final and are rebuilt on every dashboard load.
	 *
	 * Today is still being written to. Yesterday can still change, because an
	 * order is attributed to a query up to seven days old and lands on the day
	 * the order arrived.
	 */
	const VOLATILE_DAYS = 2;

	/**
	 * Most days one page load will catch up on.
	 *
	 * A bound, not a policy. Rebuilding is quick per day and a merchant who has
	 * not opened the dashboard in months should not discover that by watching a
	 * page time out; the rest arrives on the next load or from cron.
	 */
	const MAX_CATCHUP_DAYS = 14;

	/**
	 * Register the schedule and its handler.
	 *
	 * Daily, and only as insurance. The dashboard freshens itself when somebody
	 * opens it — see ensure_fresh() — so cron is no longer what makes the numbers
	 * current. It exists so that a shop with traffic keeps its older days rolled
	 * up even when nobody looks at the dashboard for weeks, which keeps the
	 * catch-up on the next visit small.
	 */
	public static function register() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );

		$event = function_exists( 'wp_get_scheduled_event' ) ? wp_get_scheduled_event( self::CRON_HOOK ) : false;

		// Installs from before this changed are still on the hourly schedule, and
		// wp_next_scheduled() would happily report that as "already scheduled".
		if ( $event && isset( $event->schedule ) && 'daily' !== $event->schedule ) {
			wp_unschedule_event( $event->timestamp, self::CRON_HOOK );
			$event = false;
		}

		if ( ! $event && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Bring the rollup up to date, now, because somebody is looking at it.
	 *
	 * The dashboard used to be compiled hourly and say so, which meant a merchant
	 * who had just tested a search saw a screen that did not contain it and had no
	 * way to tell whether that was a delay or a bug. Waiting an hour to read your
	 * own shop is the wrong trade when the work is this cheap.
	 *
	 * And it is cheap: one day is seven `GROUP BY` queries over a date range that
	 * is indexed, against a table holding one day of events. A normal visit
	 * rebuilds two of those. The expensive thing was never the arithmetic, it was
	 * scanning the raw event table on every dashboard render — which is what the
	 * rollup exists to avoid and still avoids.
	 *
	 * Days older than yesterday are already final, so they are rebuilt once and
	 * then left alone. That is what keeps this from being "recompute everything on
	 * every page load" as the shop's history grows.
	 */
	public static function ensure_fresh() {
		if ( ! Caidel_Analytics_Store::is_installed() ) {
			return;
		}

		// Best effort, and only to stop two overlapping rebuilds of the same day
		// racing between the DELETE and the re-INSERT. Whoever loses simply reads
		// numbers that are a page load old.
		if ( get_transient( self::CRON_HOOK . '_lock' ) ) {
			return;
		}

		set_transient( self::CRON_HOOK . '_lock', 1, 30 );

		$today   = gmdate( 'Y-m-d' );
		$through = (string) get_option( self::THROUGH_OPTION, '' );
		$days    = self::VOLATILE_DAYS;

		if ( '' !== $through ) {
			// Everything from the last final day to now, so a gap since the last
			// visit is filled rather than left as a hole in the middle of a range.
			$gap  = (int) floor( ( strtotime( $today ) - strtotime( $through ) ) / DAY_IN_SECONDS );
			$days = max( self::VOLATILE_DAYS, min( self::MAX_CATCHUP_DAYS, $gap + 1 ) );
		} else {
			$days = self::MAX_CATCHUP_DAYS;
		}

		self::run( $days );

		// Yesterday, not today: today is still being written to and is never final.
		update_option( self::THROUGH_OPTION, gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ), false );

		delete_transient( self::CRON_HOOK . '_lock' );
	}

	/**
	 * Clear the schedule. Used on deactivation.
	 */
	public static function unschedule() {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );

		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * Roll up the days that may still be changing.
	 *
	 * Today and yesterday, every run. Today because it is still being written to,
	 * and yesterday because an order can be attributed to a query from days
	 * earlier — the attribution window is seven days, so a day's numbers are not
	 * final the moment it ends.
	 *
	 * @param int $days How many days back to rebuild.
	 */
	public static function run( $days = 2 ) {
		if ( ! Caidel_Analytics_Store::is_installed() ) {
			return;
		}

		$days = max( 1, min( 400, (int) $days ) );

		for ( $offset = 0; $offset < $days; $offset++ ) {
			self::rebuild_day( gmdate( 'Y-m-d', time() - ( $offset * DAY_IN_SECONDS ) ) );
		}
	}

	/**
	 * Recompute one day from the raw events.
	 *
	 * Deleting the day first makes this idempotent: running it twice, or running
	 * it again after late events arrive, produces the same answer rather than
	 * doubling it.
	 *
	 * @param string $day Y-m-d, UTC.
	 */
	public static function rebuild_day( $day ) {
		global $wpdb;

		$events = Caidel_Analytics_Store::events_table();
		$daily  = Caidel_Analytics_Store::daily_table();
		$from   = $day . ' 00:00:00';
		$to     = $day . ' 23:59:59';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own rollup table.
		$wpdb->delete( $daily, array( 'day' => $day ), array( '%s' ) );

		/*
		 * Every query below interpolates two things and only two: the names of
		 * this plugin's own tables, built from $wpdb->prefix. A table name cannot
		 * be a bound parameter in MySQL, so there is no placeholder form of this.
		 * All values are bound.
		 */
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$rows = array();

		/*
		 * Crawlers are grouped, not dropped. They used to be filtered out of five
		 * of the six passes below, which meant the dashboard could not report
		 * crawler traffic even to say how much of it there was — and a shop being
		 * read by AI systems is something a merchant wants to see. It is a
		 * dimension now, and a reader decides: Rollup::totals() still leaves them
		 * out by default so no existing caller starts counting bots by surprise.
		 *
		 * The old filter was also applied inconsistently. The orders pass never
		 * had it, so crawler orders were already being counted while crawler
		 * queries were not — a discrepancy that could only ever have shown up as
		 * an impossible conversion rate.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own tables, and a rollup must read live rows rather than a cache.
		$counts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT endpoint, bucket, visitor, event, COUNT(*) AS n
				FROM {$events}
				WHERE occurred_at BETWEEN %s AND %s
				GROUP BY endpoint, bucket, visitor, event",
				$from,
				$to
			)
		);

		foreach ( $counts as $row ) {
			if ( ! isset( self::$metrics[ $row->event ] ) ) {
				continue;
			}

			$rows[] = array( $row->endpoint, $row->bucket, $row->visitor, self::$metrics[ $row->event ], 0, (int) $row->n );
		}

		// Responses that earned at least one click, which is the numerator of
		// click-through. Counted per response rather than per product shown: a
		// response listing ten products is one opportunity to be useful.
		//
		// A click reports back only while the link still carries the tag, so the
		// rate built on this is a floor and the dashboard says so beside it. It
		// was left off the screen while nothing tagged the storefront's own
		// results (docs/known-issues.md #4, resolved 2026-09-12): a rate with an
		// empty numerator reads as a bad answer rather than an untaken measurement.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
		$clicked = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.endpoint, r.bucket, r.visitor, COUNT(DISTINCT r.query_id) AS n
				FROM {$events} r
				JOIN {$events} c ON c.query_id = r.query_id AND c.event = 'click'
				WHERE r.event = 'response' AND r.occurred_at BETWEEN %s AND %s
				AND r.query_id <> ''
				GROUP BY r.endpoint, r.bucket, r.visitor",
				$from,
				$to
			)
		);

		foreach ( $clicked as $row ) {
			$rows[] = array( $row->endpoint, $row->bucket, $row->visitor, 'clicked_responses', 0, (int) $row->n );
		}

		$rows = array_merge( $rows, self::positions( $from, $to ) );

		// Distinct orders, and their value. One order with three attributed lines
		// is one order; summing the line rows would count it three times.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
		$orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT endpoint, bucket, visitor,
					COUNT(DISTINCT JSON_UNQUOTE(JSON_EXTRACT(payload, '$.order_id'))) AS orders,
					ROUND(SUM(JSON_EXTRACT(payload, '$.line'))) AS revenue
				FROM {$events}
				WHERE event = 'order' AND occurred_at BETWEEN %s AND %s
				GROUP BY endpoint, bucket, visitor",
				$from,
				$to
			)
		);

		foreach ( $orders as $row ) {
			$rows[] = array( $row->endpoint, $row->bucket, $row->visitor, 'orders', 0, (int) $row->orders );
			$rows[] = array( $row->endpoint, $row->bucket, $row->visitor, 'revenue', 0, (int) $row->revenue );
		}

		/*
		 * Answers where the written recommendation did not arrive in time and the
		 * matched catalogue text went out instead. A normal outcome, and its rate
		 * is how a merchant sees what a long instruction costs them once
		 * instructions exist.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
		$fallbacks = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT endpoint, bucket, visitor, COUNT(*) AS n
				FROM {$events}
				WHERE event = 'response' AND occurred_at BETWEEN %s AND %s
				AND JSON_EXTRACT( payload, '$.fallback' ) = TRUE
				GROUP BY endpoint, bucket, visitor",
				$from,
				$to
			)
		);

		foreach ( $fallbacks as $row ) {
			$rows[] = array( $row->endpoint, $row->bucket, $row->visitor, 'fallback_responses', 0, (int) $row->n );
		}

		/*
		 * The preference effect: answers where a ranking preference was
		 * eligible, and answers where it actually changed the order. A
		 * preference is deterministic, so unlike a prompt sentence its effect
		 * can be counted — and a merchant should see how often "bundles first"
		 * did anything at all (docs/agents/ranking-preferences.md §6).
		 */
		foreach ( array(
			'preferred' => 'preference_eligible_responses',
			'steered'   => 'steered_responses',
		) as $flag => $metric ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
			$flagged = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT endpoint, bucket, visitor, COUNT(*) AS n
					FROM {$events}
					WHERE event = 'response' AND occurred_at BETWEEN %s AND %s
					AND JSON_EXTRACT( payload, %s ) = TRUE
					GROUP BY endpoint, bucket, visitor",
					$from,
					$to,
					'$.' . $flag
				)
			);

			foreach ( $flagged as $row ) {
				$rows[] = array( $row->endpoint, $row->bucket, $row->visitor, $metric, 0, (int) $row->n );
			}
		}

		$rows = array_merge( $rows, self::basketed_responses( $from, $to ) );

		// Per product, what was shown and what was bought. This is what the
		// Products tab reads, and what the suggestions work will read first.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
		$products = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT endpoint, bucket, visitor, event, product_id, COUNT(*) AS n
				FROM {$events}
				WHERE occurred_at BETWEEN %s AND %s AND product_id > 0
				AND event IN ( 'impression', 'click', 'add_to_cart', 'order' )
				GROUP BY endpoint, bucket, visitor, event, product_id",
				$from,
				$to
			)
		);

		foreach ( $products as $row ) {
			$rows[] = array( $row->endpoint, $row->bucket, $row->visitor, 'product_' . $row->event, (int) $row->product_id, (int) $row->n );
		}

		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		self::store( $day, $rows );
	}

	/**
	 * How often each rank was shown, and how often it was the one clicked.
	 *
	 * The one place a per-slot question is the right question. Click-through
	 * is counted per answer everywhere else, because an answer listing ten
	 * products is one chance to be useful; but "how often is the third result
	 * opened when there is a third result" is genuinely about the slot, and it
	 * is what ranking work needs — a rank that is shown often and never opened
	 * is the strongest evidence the order is wrong.
	 *
	 * Stored as metric names rather than a rank column: `rank_3_shown` and
	 * `rank_3_clicks`, at product_id 0, one pair per rank up to RANK_CAP. The
	 * daily table was designed with a free-text metric so a new dimension could
	 * arrive without a schema change, and this is that arriving.
	 *
	 * The denominator is impressions at that rank, which is exactly "answers
	 * with at least that many results": the recorder writes one impression per
	 * product per answer. The numerator joins a click to the impression that
	 * showed the same product for the same query and takes its rank, and it is
	 * grouped by the *answer's* endpoint, bucket and visitor, not the click's —
	 * a person opening an agent's link is a browser on the landing request, and
	 * counting them there would put clicks under a denominator that never held
	 * the impression.
	 *
	 * Both sides are bounded by the impression's day, as `clicked_responses` is
	 * by the response's: a click that arrives days after the answer is credited
	 * to the day the answer was given, so numerator and denominator always
	 * describe the same set of answers. The rollup rebuilds recent days on every
	 * visit, so a late click still lands.
	 *
	 * @param string $from Start of the day, UTC.
	 * @param string $to   End of the day, UTC.
	 * @return array Rows for store().
	 */
	private static function positions( $from, $to ) {
		global $wpdb;

		$events = Caidel_Analytics_Store::events_table();
		$rows   = array();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only the table name is interpolated, from $wpdb->prefix, and a rollup reads live rows.
		$shown = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT endpoint, bucket, visitor, position, COUNT(*) AS n
				FROM {$events}
				WHERE event = 'impression' AND occurred_at BETWEEN %s AND %s
				AND position BETWEEN 1 AND %d
				GROUP BY endpoint, bucket, visitor, position",
				$from,
				$to,
				self::RANK_CAP
			)
		);

		foreach ( $shown as $row ) {
			$rows[] = array( $row->endpoint, $row->bucket, $row->visitor, 'rank_' . (int) $row->position . '_shown', 0, (int) $row->n );
		}

		// One rank per click. A product can be shown twice under one query id —
		// a chat that lists it in two turns — and without the inner MIN() such a
		// click would be counted at both ranks.
		$clicked = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT x.endpoint, x.bucket, x.visitor, x.position, COUNT(*) AS n
				FROM (
					SELECT c.id, i.endpoint, i.bucket, i.visitor, MIN(i.position) AS position
					FROM {$events} c
					JOIN {$events} i ON i.query_id = c.query_id AND i.product_id = c.product_id
						AND i.event = 'impression' AND i.position BETWEEN 1 AND %d
					WHERE c.event = 'click' AND c.query_id <> '' AND c.product_id > 0
					AND i.occurred_at BETWEEN %s AND %s
					GROUP BY c.id, i.endpoint, i.bucket, i.visitor
				) x
				GROUP BY x.endpoint, x.bucket, x.visitor, x.position",
				self::RANK_CAP,
				$from,
				$to
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( $clicked as $row ) {
			$rows[] = array( $row->endpoint, $row->bucket, $row->visitor, 'rank_' . (int) $row->position . '_clicks', 0, (int) $row->n );
		}

		return $rows;
	}

	/**
	 * Answers that led to a basket, per endpoint.
	 *
	 * An answer counts once however many products from it were added: a
	 * response listing ten products is one chance to be useful, the same
	 * reading `clicked_responses` takes. `add_to_cart` is recorded for every
	 * addition in the shop, and only the ones carrying an answer's token have a
	 * query id — so the join on `query_id` is what separates "CAIDEL showed it
	 * and they took it" from the rest of the shop's trade.
	 *
	 * @param string $from Start of the day, UTC.
	 * @param string $to   End of the day, UTC.
	 * @return array Rows for store().
	 */
	private static function basketed_responses( $from, $to ) {
		global $wpdb;

		$events = Caidel_Analytics_Store::events_table();
		$rows   = array();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only the table name is interpolated, from $wpdb->prefix; every value is bound.
		$basketed = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.endpoint, r.bucket, r.visitor, COUNT(DISTINCT r.query_id) AS n
				FROM {$events} r
				JOIN {$events} b ON b.query_id = r.query_id AND b.event = 'add_to_cart'
				WHERE r.event = 'response' AND r.occurred_at BETWEEN %s AND %s
				AND r.query_id <> ''
				GROUP BY r.endpoint, r.bucket, r.visitor",
				$from,
				$to
			)
		);

		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( $basketed as $row ) {
			$rows[] = array( $row->endpoint, $row->bucket, $row->visitor, 'basketed_responses', 0, (int) $row->n );
		}

		return $rows;
	}

	/**
	 * Write rollup rows.
	 *
	 * Upserted rather than inserted, because two rollups can be rebuilding the
	 * same day at the same moment: WordPress spawns cron on a page load, so a
	 * scheduled run and a manual one overlap easily, and each begins by clearing
	 * the day. Plain inserts turned that race into a wall of duplicate-key errors
	 * in the debug log — harmless to the numbers, since both runs compute the same
	 * answer from the same rows, and alarming to whoever reads the log.
	 *
	 * @param string $day  Y-m-d.
	 * @param array  $rows Tuples of endpoint, bucket, visitor, metric, product id, value.
	 */
	private static function store( $day, array $rows ) {
		global $wpdb;

		$daily = Caidel_Analytics_Store::daily_table();

		foreach ( $rows as $row ) {
			list( $endpoint, $bucket, $visitor, $metric, $product_id, $value ) = $row;

			if ( 0 === (int) $value ) {
				continue;
			}

			/*
			 * The rollup table stores surface alongside endpoint so a query that
			 * wants "all api traffic" never has to recompute the map row by row.
			 *
			 * An empty endpoint is not a lookup miss: it is a shop-wide row, and it
			 * gets an empty surface on purpose. Nothing writes one today; the
			 * branch stays because older days may still hold them.
			 */
			$surface = '';

			if ( '' !== $endpoint && isset( Caidel_Analytics_Recorder::ENDPOINT_SURFACE[ $endpoint ] ) ) {
				$surface = Caidel_Analytics_Recorder::ENDPOINT_SURFACE[ $endpoint ];
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own rollup table.
			$wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only the table name is interpolated, from $wpdb->prefix.
					"INSERT INTO {$daily} ( day, surface, endpoint, bucket, visitor, metric, product_id, value )
					VALUES ( %s, %s, %s, %s, %s, %s, %d, %d )
					ON DUPLICATE KEY UPDATE value = VALUES( value )",
					$day,
					$surface,
					(string) $endpoint,
					(string) $bucket,
					(string) $visitor,
					(string) $metric,
					(int) $product_id,
					(int) $value
				)
			);
		}
	}

	/**
	 * Totals per endpoint and metric over a date range.
	 *
	 * Keyed by endpoint rather than surface: the Overview tab groups endpoints
	 * under their surface using Caidel_Analytics_Recorder::ENDPOINT_SURFACE, so
	 * the grouping lives in one place instead of being baked into this query too.
	 *
	 * Crawlers are left out unless asked for by name. They are kept in the table
	 * now rather than discarded on the way in, but a crawler has never bought
	 * anything, and folding them into a shop's performance figures would make a
	 * well-indexed shop look like a failing one.
	 *
	 * @param string      $from    Y-m-d.
	 * @param string      $to      Y-m-d.
	 * @param string|null $visitor One of browser/agent/crawler, or null for
	 *                             everything except crawlers.
	 * @return array endpoint => metric => value.
	 */
	public static function totals( $from, $to, $visitor = null ) {
		global $wpdb;

		if ( ! Caidel_Analytics_Store::is_installed() ) {
			return array();
		}

		$daily  = Caidel_Analytics_Store::daily_table();
		$params = array( $from, $to );

		if ( null === $visitor ) {
			$clause = "visitor <> 'crawler'";
		} else {
			$clause   = 'visitor = %s';
			$params[] = (string) $visitor;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The table name and a fixed clause are the only interpolations; every value is bound. The placeholder count is variable because the visitor clause is optional, which the sniff cannot see through an array of arguments.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// An empty endpoint is a shop-wide row from before 2026-09-14, not an endpoint,
				// and summing it in here would put a session count beside a query
				// count under a blank label.
				"SELECT endpoint, metric, SUM(value) AS total
				FROM {$daily}
				WHERE day BETWEEN %s AND %s AND product_id = 0 AND endpoint <> ''
				AND {$clause}
				GROUP BY endpoint, metric",
				$params
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$totals = array();

		foreach ( (array) $rows as $row ) {
			$totals[ $row->endpoint ][ $row->metric ] = (int) $row->total;
		}

		return $totals;
	}

	/**
	 * Click-through by rank, for one kind of visitor.
	 *
	 * Read from the `rank_N_shown` / `rank_N_clicks` rows that positions()
	 * writes. Ranks beyond the last one with any impressions are omitted, so a
	 * shop whose search shows six products gets six rows, not ten with dashes.
	 *
	 * @param string $from    Y-m-d.
	 * @param string $to      Y-m-d.
	 * @param string $visitor Visitor kind, e.g. `browser`.
	 * @return array rank => array( 'shown' => int, 'clicks' => int ), ordered by rank.
	 */
	public static function positions_for( $from, $to, $visitor ) {
		global $wpdb;

		if ( ! Caidel_Analytics_Store::is_installed() ) {
			return array();
		}

		$daily = Caidel_Analytics_Store::daily_table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table name from $wpdb->prefix; every value is bound.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT metric, SUM(value) AS total
				FROM {$daily}
				WHERE day BETWEEN %s AND %s AND visitor = %s AND product_id = 0
				AND metric LIKE %s
				GROUP BY metric",
				$from,
				$to,
				$visitor,
				$wpdb->esc_like( 'rank_' ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$ranks = array();

		foreach ( (array) $rows as $row ) {
			if ( ! preg_match( '/^rank_(\d+)_(shown|clicks)$/', $row->metric, $m ) ) {
				continue;
			}

			$rank = (int) $m[1];

			if ( ! isset( $ranks[ $rank ] ) ) {
				$ranks[ $rank ] = array(
					'shown'  => 0,
					'clicks' => 0,
				);
			}

			$ranks[ $rank ][ $m[2] ] = (int) $row->total;
		}

		ksort( $ranks );

		$last = 0;

		foreach ( $ranks as $rank => $counts ) {
			if ( $counts['shown'] > 0 ) {
				$last = $rank;
			}
		}

		return array_filter(
			$ranks,
			static function ( $rank ) use ( $last ) {
				return $rank <= $last;
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Everything, split by who was asking.
	 *
	 * The Overview's spine. Session metrics come from the shop-wide rows and are
	 * therefore already de-duplicated across endpoints; count metrics are summed.
	 * Both are summed across *days*, which does double-count a visit that spans
	 * midnight — an artefact of any daily rollup, and one the "How to read this"
	 * tab states rather than hides.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array visitor => metric => value.
	 */
	public static function by_visitor( $from, $to ) {
		global $wpdb;

		if ( ! Caidel_Analytics_Store::is_installed() ) {
			return array();
		}

		$daily = Caidel_Analytics_Store::daily_table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table name from $wpdb->prefix; every value bound.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT visitor, metric, SUM(value) AS total
				FROM {$daily}
				WHERE day BETWEEN %s AND %s AND product_id = 0
				GROUP BY visitor, metric",
				$from,
				$to
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$by_visitor = array();

		foreach ( (array) $rows as $row ) {
			$by_visitor[ $row->visitor ][ $row->metric ] = (int) $row->total;
		}

		return $by_visitor;
	}

	/**
	 * What happened to each product, over a date range.
	 *
	 * Read from the rollup rather than the events table on purpose. `caidel_daily`
	 * has an index on (day, metric) and holds one row per product per day, while
	 * the same question asked of `caidel_events` means grouping millions of
	 * impression rows with no index that is both time-leading and
	 * product-covering.
	 *
	 * Basket additions come back split, and the split is not optional: WooCommerce
	 * fires the same hook for every addition in the shop, and those rows carry
	 * `unattributed` as their endpoint when CAIDEL had nothing to do with them.
	 * Folding the two together would make `basket` mean "this product sold" rather
	 * than "our recommendation worked", which is the whole question the Products
	 * tab exists to answer.
	 *
	 * `basket_elsewhere` — the other half — is returned but deliberately **not**
	 * shown on the dashboard. How a shop sells its stock through category pages
	 * and direct links is the merchant's business and not something this plugin
	 * has any claim on; putting it beside our own numbers invites reading it as a
	 * score we are keeping. It stays in the return value because ranking work
	 * needs it and because computing it is free.
	 *
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d.
	 * @param string $endpoint Restrict to one endpoint, or '' for all.
	 * @return array product_id => shown/basket/basket_elsewhere/ordered/clicked.
	 */
	public static function products( $from, $to, $endpoint = '' ) {
		global $wpdb;

		if ( ! Caidel_Analytics_Store::is_installed() ) {
			return array();
		}

		$daily  = Caidel_Analytics_Store::daily_table();
		$params = array( $from, $to );
		$clause = '';

		if ( '' !== $endpoint ) {
			$clause   = 'AND endpoint = %s';
			$params[] = $endpoint;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table name and a fixed clause; every value bound. The endpoint clause is optional, so the placeholder count varies and the sniff cannot count through an argument array.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT product_id, metric, endpoint, SUM(value) AS total
				FROM {$daily}
				WHERE day BETWEEN %s AND %s AND product_id > 0 AND visitor <> 'crawler'
				AND metric IN ( 'product_impression', 'product_click', 'product_add_to_cart', 'product_order' )
				{$clause}
				GROUP BY product_id, metric, endpoint",
				$params
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$products = array();

		foreach ( (array) $rows as $row ) {
			$id    = (int) $row->product_id;
			$total = (int) $row->total;

			if ( ! isset( $products[ $id ] ) ) {
				$products[ $id ] = array(
					'shown'            => 0,
					'clicked'          => 0,
					'basket'           => 0,
					'basket_elsewhere' => 0,
					'ordered'          => 0,
				);
			}

			switch ( $row->metric ) {
				case 'product_impression':
					$products[ $id ]['shown'] += $total;
					break;

				case 'product_click':
					$products[ $id ]['clicked'] += $total;
					break;

				case 'product_add_to_cart':
					if ( 'unattributed' === $row->endpoint ) {
						$products[ $id ]['basket_elsewhere'] += $total;
					} else {
						$products[ $id ]['basket'] += $total;
					}
					break;

				case 'product_order':
					$products[ $id ]['ordered'] += $total;
					break;
			}
		}

		return $products;
	}
}
