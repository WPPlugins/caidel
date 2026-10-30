<?php
/**
 * The shop's own analytics tables.
 *
 * Events are written here first and stay here. The backend receives a copy only
 * when a merchant enables the analytics tier, so a shop that never subscribes
 * still owns and can read every number the dashboard shows.
 *
 * Three tables, and the reason there are three rather than one:
 *
 *   events   raw, one row per thing that happened. High volume — impressions are
 *            recorded for every product shown, not only the clicked ones, because
 *            the products a shopper passed over are what make the data worth
 *            anything to a reranker later.
 *   daily    the rollup the dashboard actually reads. Thousands of rows rather
 *            than millions, which is what keeps the free tier fast on shared
 *            hosting regardless of how large `events` grows.
 *   outbox   work waiting to be shipped to the backend. Writing here rather than
 *            making an HTTP request inline is what stops a slow or dead backend
 *            from turning into a slow or failed page load.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and upgrades the analytics tables.
 */
final class Caidel_Analytics_Store {

	/**
	 * Schema version. Bump when a table definition changes.
	 */
	const DB_VERSION = '4';

	/**
	 * Option holding the installed schema version.
	 */
	const VERSION_OPTION = 'caidel_db_version';

	/**
	 * Fully qualified name of the raw event table.
	 *
	 * @return string
	 */
	public static function events_table() {
		global $wpdb;

		return $wpdb->prefix . 'caidel_events';
	}

	/**
	 * Fully qualified name of the daily rollup table.
	 *
	 * @return string
	 */
	public static function daily_table() {
		global $wpdb;

		return $wpdb->prefix . 'caidel_daily';
	}

	/**
	 * Fully qualified name of the outbox table.
	 *
	 * @return string
	 */
	public static function outbox_table() {
		global $wpdb;

		return $wpdb->prefix . 'caidel_outbox';
	}

	/**
	 * Every table this plugin owns.
	 *
	 * @return array
	 */
	public static function tables() {
		return array( self::events_table(), self::daily_table(), self::outbox_table() );
	}

	/**
	 * Rebuild the tables when the schema version has moved.
	 *
	 * Cheap enough to call on every admin request: it compares one option and
	 * returns. The work only happens after an update that changed the schema,
	 * which is the case activation hooks miss — a plugin updated in place never
	 * fires one.
	 *
	 * ## A schema change drops the data
	 *
	 * There is no migration path here, deliberately. While this is pre-release
	 * the recorded events are test traffic that takes minutes to regenerate, and
	 * the migration that used to live in this file — backfilling one renamed
	 * column, rebuilding an index dbDelta could not alter, truncating a rollup
	 * whose grouping had changed — was more code, and more risk, than the data
	 * it preserved was worth.
	 *
	 * That trade stops holding the moment a real merchant has real analytics in
	 * these tables. This is recorded as a pre-release blocker in
	 * docs/known-issues.md; it has to become genuine migrations, or an explicit
	 * opt-in reset, before any release that reaches one.
	 *
	 * The version option is written *after* the rebuild rather than inside
	 * install(), so a fatal part-way through leaves the old version in place and
	 * the rebuild runs again on the next request. Recording success before doing
	 * the work means a half-built schema is never retried.
	 */
	public static function maybe_install() {
		$installed = (string) get_option( self::VERSION_OPTION, '' );

		if ( self::DB_VERSION === $installed ) {
			return;
		}

		if ( '' !== $installed ) {
			self::drop();
		}

		self::install();

		update_option( self::VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Create the tables, or bring them up to date.
	 *
	 * Formatting matters here: dbDelta wants two spaces after PRIMARY KEY, one
	 * definition per line and no backticks around the table name, and it reports
	 * no error when it silently does nothing. The SQL below is written to its
	 * rules rather than to taste.
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$events  = self::events_table();
		$daily   = self::daily_table();
		$outbox  = self::outbox_table();

		/*
		 * `occurred_ms` is a separate column rather than a fractional DATETIME:
		 * sub-second precision needs MySQL 5.6, and WordPress still supports
		 * older servers. Ordering within a millisecond is not something any
		 * metric here depends on, but ordering within a second is — a query and
		 * the impressions it produced land in the same second constantly.
		 *
		 * `product_id` defaults to 0 rather than NULL because the rollup table
		 * uniques on it, and MySQL treats every NULL in a unique index as
		 * distinct, which would let the same rollup row be inserted forever.
		 *
		 * `visitor` and `visitor_name` are two columns rather than one because
		 * they carry different amounts of certainty. `visitor` is always set and
		 * is a best guess; `visitor_name` is set only when a caller declared
		 * itself in its user agent, and holds our own canonical token for it —
		 * never a slice of the header, which is attacker-controlled text this
		 * plugin renders into wp-admin. It stays empty for ordinary browsers, so
		 * no fingerprint is stored for a person.
		 *
		 * The rollup carries `visitor` too, and its rows are no longer filtered
		 * down to non-crawlers on the way in. Discarding crawler traffic at write
		 * time meant the dashboard could not report it even to say how much of it
		 * there was — and "AI systems are reading your catalogue" is a thing a
		 * merchant wants to see, not noise to suppress. It is a dimension now, so
		 * a reader chooses; `Rollup::totals()` still excludes crawlers by default
		 * so no existing caller silently starts counting bots.
		 *
		 * A rollup row with an empty `endpoint` is deliberate and means "the whole
		 * shop, for this visitor type": session counts cannot be attributed to one
		 * endpoint without double-counting every visit that used two.
		 */
		dbDelta(
			"CREATE TABLE {$events} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				event_uid char(32) NOT NULL,
				occurred_at datetime NOT NULL,
				occurred_ms smallint(4) unsigned NOT NULL DEFAULT 0,
				session_id char(32) NOT NULL DEFAULT '',
				surface varchar(16) NOT NULL DEFAULT '',
				endpoint varchar(48) NOT NULL DEFAULT '',
				event varchar(32) NOT NULL DEFAULT '',
				query_id char(32) NOT NULL DEFAULT '',
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				position smallint(5) unsigned NOT NULL DEFAULT 0,
				bucket varchar(16) NOT NULL DEFAULT '',
				visitor varchar(16) NOT NULL DEFAULT '',
				visitor_name varchar(32) NOT NULL DEFAULT '',
				shipped tinyint(1) unsigned NOT NULL DEFAULT 0,
				payload longtext NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY event_uid (event_uid),
				KEY occurred_at (occurred_at),
				KEY query_id (query_id),
				KEY session_id (session_id),
				KEY event_time (event,occurred_at),
				KEY product_event (product_id,event),
				KEY shipped (shipped,id),
				KEY surface_endpoint (surface,endpoint,occurred_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$daily} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				day date NOT NULL,
				surface varchar(16) NOT NULL DEFAULT '',
				endpoint varchar(48) NOT NULL DEFAULT '',
				bucket varchar(16) NOT NULL DEFAULT '',
				visitor varchar(16) NOT NULL DEFAULT '',
				metric varchar(48) NOT NULL DEFAULT '',
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				value bigint(20) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY rollup (day,surface,endpoint,bucket,visitor,metric,product_id),
				KEY day_metric (day,metric)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$outbox} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				kind varchar(32) NOT NULL DEFAULT '',
				payload longtext NULL,
				created_at datetime NOT NULL,
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				next_attempt_at datetime NOT NULL,
				last_error text NULL,
				PRIMARY KEY  (id),
				KEY due (next_attempt_at,id),
				KEY kind (kind)
			) {$charset};"
		);
	}

	/**
	 * Whether the tables exist.
	 *
	 * Consulted before reading, so a dashboard on an install whose tables failed
	 * to create says so instead of emitting a database error.
	 *
	 * @return bool
	 */
	public static function is_installed() {
		global $wpdb;

		$events = self::events_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check, run once per admin request and not worth a cache entry.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $events ) );

		return $events === $found;
	}

	/**
	 * Drop every table.
	 *
	 * Used by uninstall, and by maybe_install() when the schema version has
	 * moved. The version option is deliberately left alone: a rebuild deletes it
	 * and then immediately writes it again, and a `drop()` that cleared it would
	 * make a failure mid-rebuild indistinguishable from a fresh install.
	 * Uninstall removes the option itself.
	 */
	public static function drop() {
		global $wpdb;

		/*
		 * The rollup's "rolled up through" marker has to go with the tables. It
		 * records which days are final and therefore never need rebuilding, and a
		 * marker that outlived the rows it describes would tell the dashboard that
		 * an empty table was already up to date — a blank screen that refuses to
		 * refill itself.
		 */
		delete_option( Caidel_Analytics_Rollup::THROUGH_OPTION );

		foreach ( self::tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A table name cannot be a placeholder, and it is built from $wpdb->prefix.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}
	}
}
