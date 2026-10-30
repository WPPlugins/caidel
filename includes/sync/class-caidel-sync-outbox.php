<?php
/**
 * The queue between a change in WordPress and the service that indexes it.
 *
 * Nothing here runs inline with a save. A merchant editing a product must not
 * wait on our network, and a service that is down must degrade into a growing
 * queue rather than a failed save — an editor that throws an error because an
 * analytics backend is unreachable is a plugin that gets deactivated.
 *
 * ## Hooks are the mechanism and not the only one
 *
 * `save_post_product` and friends catch what a person does in wp-admin. They do
 * not catch a bulk CSV import that writes rows directly, a WP-CLI command, or a
 * migration. So the queue is paired with a reconciliation pass that compares what
 * the service holds against what the shop holds and resyncs on disagreement.
 * Without it, a divergence is invisible: retrieval keeps working and quietly
 * answers from a catalogue that no longer exists.
 *
 * ## A stale queue is worse than no queue
 *
 * Past a certain age the backlog is discarded in favour of a full resync.
 * Replaying a week of deltas is slower than sending current state and arrives at
 * a worse answer, because the intermediate states were never interesting — only
 * the current one is.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queues changes and ships them.
 */
final class Caidel_Sync_Outbox {

	/**
	 * Cron hook draining the queue.
	 */
	const CRON_HOOK = 'caidel_sync_drain';

	/**
	 * Cron hook for the daily reconciliation against the backend.
	 */
	const RECONCILE_HOOK = 'caidel_sync_reconcile';

	/**
	 * Records sent per request.
	 */
	const BATCH = 200;

	/**
	 * Analytics events sent per request.
	 */
	const EVENT_BATCH = 500;

	/**
	 * Seconds one drain may spend sending analytics batches.
	 */
	const EVENT_BUDGET = 20;

	/**
	 * Past this age, the queue is abandoned for a full resync, in seconds.
	 */
	const MAX_QUEUE_AGE = 604800;

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'drain' ) );
		add_action( self::RECONCILE_HOOK, array( __CLASS__, 'reconcile' ) );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 120, 'hourly', self::CRON_HOOK );
		}

		if ( ! wp_next_scheduled( self::RECONCILE_HOOK ) ) {
			// Once a day, at a quiet hour for most shops: the check itself is one
			// signed GET and a handful of COUNTs, but the resync it can trigger is
			// the whole catalogue.
			wp_schedule_event( strtotime( 'tomorrow 03:40 UTC' ), 'daily', self::RECONCILE_HOOK );
		}

		// A queue that backed off against the wrong server should not keep
		// waiting after the merchant points the plugin at the right one.
		add_action( 'update_option_' . Caidel_Plugin::OPTION_NAME, array( __CLASS__, 'on_settings_changed' ), 10, 2 );

		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product' ), 10, 1 );
		add_action( 'woocommerce_new_product', array( __CLASS__, 'on_product' ), 10, 1 );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'on_variation' ), 10, 1 );
		add_action( 'save_post_page', array( __CLASS__, 'on_post' ), 10, 2 );
		add_action( 'save_post_post', array( __CLASS__, 'on_post' ), 10, 2 );
		add_action( 'trashed_post', array( __CLASS__, 'on_trashed' ) );
		add_action( 'edited_product_cat', array( __CLASS__, 'on_term' ), 10, 1 );
		add_action( 'created_product_cat', array( __CLASS__, 'on_term' ), 10, 1 );
		add_action( 'delete_product_cat', array( __CLASS__, 'on_term_deleted' ), 10, 1 );
		add_action( 'comment_post', array( __CLASS__, 'on_comment' ), 10, 1 );
		add_action( 'edit_comment', array( __CLASS__, 'on_comment' ), 10, 1 );

		// Events the automations run on. Queued as ids only; the agent reads
		// the object through the shop's own API when it runs.
		add_action( 'comment_post', array( __CLASS__, 'on_review_event' ), 20, 1 );
		add_action( 'woocommerce_new_order', array( __CLASS__, 'on_order_event' ), 10, 1 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_order_status_event' ), 10, 1 );
		add_action( 'woocommerce_low_stock', array( __CLASS__, 'on_stock_event' ), 10, 1 );
		add_action( 'woocommerce_no_stock', array( __CLASS__, 'on_stock_event' ), 10, 1 );
		add_action( 'woocommerce_created_customer', array( __CLASS__, 'on_customer_event' ), 10, 1 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product_edited_event' ), 20, 1 );
	}

	/**
	 * An order moved status.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_order_status_event( $order_id ) {
		self::queue_event( 'order_status_changed', absint( $order_id ) );
	}

	/**
	 * A product ran low or out. WooCommerce passes the product.
	 *
	 * @param WC_Product $product Product.
	 */
	public static function on_stock_event( $product ) {
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			self::queue_event( 'low_stock', absint( $product->get_id() ) );
		}
	}

	/**
	 * A customer account was created.
	 *
	 * @param int $customer_id User id.
	 */
	public static function on_customer_event( $customer_id ) {
		self::queue_event( 'customer_registered', absint( $customer_id ) );
	}

	/**
	 * The shop edited a product.
	 *
	 * Published products only, and once per product per ten minutes: a save
	 * from the edit screen fires this hook several times, and an import fires
	 * it per row. The loop guard in queue_event() keeps an agent's own edit
	 * from arriving here as a new event.
	 *
	 * @param int $product_id Product id.
	 */
	public static function on_product_edited_event( $product_id ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

		if ( ! $product || 'publish' !== $product->get_status() ) {
			return;
		}

		$key = 'caidel_edited_' . absint( $product_id );

		if ( get_transient( $key ) ) {
			return;
		}

		set_transient( $key, 1, 10 * MINUTE_IN_SECONDS );
		self::queue_event( 'product_updated', absint( $product_id ) );
	}

	/**
	 * A product review arrived: an event for the automations.
	 *
	 * @param int $comment_id Comment.
	 */
	public static function on_review_event( $comment_id ) {
		$comment = get_comment( $comment_id );

		if ( $comment instanceof WP_Comment && 'product' === get_post_type( $comment->comment_post_ID ) ) {
			self::queue_event( 'product_review', absint( $comment_id ) );
		}
	}

	/**
	 * An order was placed: an event for the automations.
	 *
	 * @param int $order_id Order.
	 */
	public static function on_order_event( $order_id ) {
		self::queue_event( 'order_created', absint( $order_id ) );
	}

	/**
	 * Queue one event for the backend's automations.
	 *
	 * Only when the operator is enabled: without its credential nothing at the
	 * backend can act on the event, and a queue of events nobody will read is
	 * the outbox growing for no reason.
	 *
	 * @param string $name      Event name the catalogue knows.
	 * @param int    $object_id The review or order id.
	 */
	public static function queue_event( $name, $object_id ) {
		if ( ! Caidel_Analytics_Store::is_installed() || ! Caidel_Sync_Signup::is_connected() ) {
			return;
		}

		// The loop guard. Everything an agent or the AI Operator writes arrives
		// as a REST request authenticated as the operator's own account, so an
		// event that account caused is an agent's doing, not the shop's — a
		// proof-reader's own edit must never summon the proof-reader again.
		if ( class_exists( 'Caidel_Operator' ) && Caidel_Operator::is_operator_user( get_current_user_id() ) ) {
			return;
		}

		if ( ! class_exists( 'Caidel_Operator' ) || ! Caidel_Operator::is_enabled() ) {
			return;
		}

		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own queue table.
		$wpdb->insert(
			Caidel_Analytics_Store::outbox_table(),
			array(
				'kind'            => 'event',
				'payload'         => (string) wp_json_encode(
					array(
						'name'     => (string) $name,
						'objectId' => (string) $object_id,
						'at'       => $now,
					)
				),
				'created_at'      => $now,
				'next_attempt_at' => $now,
			),
			array( '%s', '%s', '%s', '%s' )
		);

		// An automation on a new review should run within the minute, not the hour.
		if ( ! wp_next_scheduled( self::CRON_HOOK ) || wp_next_scheduled( self::CRON_HOOK ) > time() + 60 ) {
			wp_schedule_single_event( time() + 30, self::CRON_HOOK );
		}
	}

	/**
	 * The server address changed: retry everything now.
	 *
	 * Rows back off exponentially per failure, up to a day, and park after
	 * eight. Every one of those failures may have been against a server that
	 * no longer applies, so the backoff is reset, parked rows are queued again,
	 * and a drain runs in seconds rather than whenever the last backoff ends.
	 *
	 * @param mixed $previous Previous settings.
	 * @param mixed $current  New settings.
	 */
	public static function on_settings_changed( $previous, $current ) {
		$previous = is_array( $previous ) ? $previous : array();
		$current  = is_array( $current ) ? $current : array();

		$before = isset( $previous['remote_origin'] ) ? (string) $previous['remote_origin'] : '';
		$after  = isset( $current['remote_origin'] ) ? (string) $current['remote_origin'] : '';

		if ( $before !== $after ) {
			self::retry_now();
		}
	}

	/**
	 * Forget every backoff and drain at once.
	 */
	public static function retry_now() {
		global $wpdb;

		if ( Caidel_Analytics_Store::is_installed() ) {
			$table = Caidel_Analytics_Store::outbox_table();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own queue table; the name comes from $wpdb->prefix.
			$wpdb->query( "UPDATE {$table} SET kind = 'record', attempts = 0, next_attempt_at = UTC_TIMESTAMP() WHERE kind IN ( 'record', 'parked' )" );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		if ( ! wp_next_scheduled( self::CRON_HOOK ) || wp_next_scheduled( self::CRON_HOOK ) > time() + 60 ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK );
		}
	}

	/**
	 * Clear the schedule.
	 */
	public static function unschedule() {
		foreach ( array( self::CRON_HOOK, self::RECONCILE_HOOK ) as $hook ) {
			$timestamp = wp_next_scheduled( $hook );

			if ( $timestamp ) {
				wp_unschedule_event( $timestamp, $hook );
			}
		}
	}

	/**
	 * Compare what the backend holds with what this shop has, and resync on drift.
	 *
	 * Change hooks are the mechanism and not the guarantee: a bulk import, a
	 * WP-CLI edit or direct SQL never fires them, and a delta lost while the
	 * backend was down is gone from the queue. So once a day the plugin asks
	 * the backend what it holds — a count and a hash of the ids per kind — and
	 * computes the same two numbers from its own tables. A mismatch queues a
	 * full snapshot, which replaces every kind wholesale.
	 *
	 * Ids, not content. The backend also hashes record content, but the plugin
	 * would have to render every record and match the backend's JSON spelling
	 * byte for byte to compare it; the id hash catches the two failures that
	 * happen in practice — never sent, and deleted while unreachable — and a
	 * product edited without a hook is caught by the next snapshot anyway.
	 *
	 * Three guards against the check making things worse. It does nothing
	 * while a snapshot is pending or the queue is non-empty, because a shop in
	 * the middle of sending is expected to disagree with itself. It stops
	 * resyncing after three consecutive drifts — if a snapshot did not fix it,
	 * the cause is not a missing delta and another snapshot will not help — and
	 * says so on the Settings screen instead. And it is a single GET plus a
	 * few COUNT queries, so it can run on the shared hosting most shops use.
	 *
	 * @param bool $force Check even when the queue is busy; for "Check now".
	 * @return array What was compared and what was done, for the screen.
	 */
	public static function reconcile( $force = false ) {
		$status = self::status();

		if ( ! Caidel_Analytics_Store::is_installed() || ! Caidel_Sync_Signup::is_connected() ) {
			return array( 'skipped' => 'not connected' );
		}

		$busy = ! empty( $status['snapshot_pending'] ) || ! empty( $status['queued'] );

		if ( $busy && ! $force ) {
			return array( 'skipped' => 'queue busy' );
		}

		$client = new Caidel_Sync_Client( Caidel_Plugin::instance()->settings_for_sync() );
		$remote = $client->state();

		if ( is_wp_error( $remote ) ) {
			$status['reconciled_at']    = time();
			$status['reconcile_error']  = $remote->get_error_message();
			$status['reconcile_action'] = 'error';
			update_option( self::STATUS_OPTION, self::persisted( $status ), false );

			return array( 'error' => $remote->get_error_message() );
		}

		$theirs = isset( $remote['kinds'] ) && is_array( $remote['kinds'] ) ? $remote['kinds'] : array();
		$ours   = self::local_state();
		$drift  = array();

		foreach ( $ours as $kind => $local ) {
			$backend = isset( $theirs[ $kind ] ) && is_array( $theirs[ $kind ] ) ? $theirs[ $kind ] : array(
				'count'   => 0,
				'idsHash' => '',
			);

			$their_count = isset( $backend['count'] ) ? (int) $backend['count'] : 0;
			$their_hash  = isset( $backend['idsHash'] ) ? (string) $backend['idsHash'] : '';

			// A backend without idsHash predates this check; counts alone then.
			$same = $their_count === $local['count'] && ( '' === $their_hash || $their_hash === $local['idsHash'] );

			if ( ! $same ) {
				$drift[ $kind ] = array(
					'ours'   => $local['count'],
					'theirs' => $their_count,
				);
			}
		}

		$streak = isset( $status['drift_streak'] ) ? (int) $status['drift_streak'] : 0;
		$action = 'in step';

		if ( $drift ) {
			++$streak;

			if ( $busy ) {
				$action = 'drift, queue busy';
			} elseif ( $streak > 3 ) {
				$action = 'drift, gave up';
			} else {
				self::snapshot();
				$action = 'resynced';
			}
		} else {
			$streak = 0;
		}

		$status['reconciled_at']    = time();
		$status['reconcile_error']  = '';
		$status['reconcile_action'] = $action;
		$status['drift']            = $drift;
		$status['drift_streak']     = $streak;
		update_option( self::STATUS_OPTION, self::persisted( $status ), false );

		return array(
			'action' => $action,
			'drift'  => $drift,
			'ours'   => $ours,
			'theirs' => $theirs,
		);
	}

	/**
	 * What this shop would send in a snapshot: count and id hash per kind.
	 *
	 * The hash is SHA-256 over the ids as strings, sorted bytewise and joined
	 * by newlines, first sixteen hex characters — the backend's `idsHash`
	 * exactly, so the two can be compared without either side rendering a
	 * record. Enumerated the way snapshot() enumerates, or the comparison
	 * would drift on its own: published products of the sellable types,
	 * their variations, category and brand terms, approved reviews,
	 * published pages and posts, and the published rules of each kind.
	 *
	 * @return array kind => array( 'count' => int, 'idsHash' => string ).
	 */
	public static function local_state() {
		$ids = array_fill_keys( self::SNAPSHOT_KINDS, array() );

		if ( function_exists( 'wc_get_products' ) ) {
			$page = 1;

			do {
				$found = wc_get_products(
					array(
						'status' => 'publish',
						'type'   => array( 'simple', 'variable', 'grouped', 'external' ),
						'limit'  => 500,
						'page'   => $page,
						'return' => 'ids',
					)
				);

				foreach ( $found as $product_id ) {
					$ids['product'][] = (int) $product_id;
				}

				++$page;
				$batch = count( $found );
			} while ( 500 === $batch );

			if ( $ids['product'] ) {
				global $wpdb;

				// Variations of published variable products, in one query rather
				// than one wc_get_product() per parent: this runs on a cron and
				// on "Check now", and a shop with thousands of parents should not
				// load each to learn its children's ids.
				$parents = implode( ',', array_map( 'intval', $ids['product'] ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ids cast to int above; a reconciliation reads live rows.
				$variations = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_status = 'publish' AND post_parent IN ( {$parents} )" );

				foreach ( is_array( $variations ) ? $variations : array() as $variation_id ) {
					$ids['variation'][] = (int) $variation_id;
				}
			}

			if ( ! class_exists( 'Caidel_Knowledge_Products' ) ) {
				require_once __DIR__ . '/../knowledge/class-caidel-knowledge-products.php';
			}

			foreach ( array_merge( array( 'product_cat' ), Caidel_Knowledge_Products::brand_taxonomies() ) as $taxonomy ) {
				$terms = get_terms(
					array(
						'taxonomy'   => $taxonomy,
						'hide_empty' => false,
						'fields'     => 'ids',
					)
				);

				foreach ( is_array( $terms ) ? $terms : array() as $term_id ) {
					$ids['term'][] = (int) $term_id;
				}
			}

			$reviews = get_comments(
				array(
					'post_type' => 'product',
					'status'    => 'approve',
					'fields'    => 'ids',
					'number'    => 0,
				)
			);

			foreach ( is_array( $reviews ) ? $reviews : array() as $comment_id ) {
				$ids['review'][] = (int) $comment_id;
			}
		}

		$documents = get_posts(
			array(
				'post_type'      => array( 'page', 'post' ),
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		foreach ( $documents as $post_id ) {
			$ids['document'][] = (int) $post_id;
		}

		if ( class_exists( 'Caidel_Agent_Rules' ) ) {
			foreach ( array( 'instruction', 'policy', 'preference' ) as $kind ) {
				foreach ( Caidel_Agent_Rules::all( $kind ) as $rule ) {
					$ids[ $kind ][] = (int) $rule->ID;
				}
			}
		}

		$state = array();

		foreach ( $ids as $kind => $list ) {
			$list = array_values( array_unique( array_map( 'strval', $list ) ) );
			sort( $list, SORT_STRING );

			$state[ $kind ] = array(
				'count'   => count( $list ),
				'idsHash' => substr( hash( 'sha256', implode( "\n", $list ) ), 0, 16 ),
			);
		}

		return $state;
	}

	/**
	 * The status array without the fields status() computes on every read.
	 *
	 * @param array $status Status with live counts.
	 * @return array
	 */
	private static function persisted( array $status ) {
		unset( $status['queued'], $status['parked'], $status['snapshot_pending'] );

		return $status;
	}

	/**
	 * Queue one change.
	 *
	 * @param string $kind Record kind.
	 * @param mixed  $id   Record id.
	 * @param string $op   `upsert` or `delete`.
	 */
	public static function queue( $kind, $id, $op = 'upsert' ) {
		if ( ! Caidel_Analytics_Store::is_installed() ) {
			return;
		}

		// A shop that is not connected has nowhere to send this. Queuing anyway
		// grew the outbox without bound on every product save, forever, on shops
		// that had never heard of the backend — and a full snapshot at connect
		// time sends everything regardless, so nothing is lost by not queuing.
		if ( ! Caidel_Sync_Signup::is_connected() ) {
			return;
		}

		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own queue table.
		$wpdb->insert(
			Caidel_Analytics_Store::outbox_table(),
			array(
				'kind'            => 'record',
				'payload'         => (string) wp_json_encode(
					array(
						'kind' => (string) $kind,
						'id'   => $id,
						'op'   => 'delete' === $op ? 'delete' : 'upsert',
					)
				),
				'created_at'      => $now,
				'next_attempt_at' => $now,
			),
			array( '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * A product changed.
	 *
	 * @param int $product_id Product.
	 */
	public static function on_product( $product_id ) {
		self::queue( 'product', absint( $product_id ) );
	}

	/**
	 * A variation changed.
	 *
	 * @param int $variation_id Variation.
	 */
	public static function on_variation( $variation_id ) {
		self::queue( 'variation', absint( $variation_id ) );
	}

	/**
	 * A page or post was saved.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    Post.
	 */
	public static function on_post( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		// llms.txt lists the shop's policy pages; a renamed or new one should
		// show within the request, not within the hour.
		delete_transient( 'caidel_policy_lines' );

		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			self::queue( 'document', absint( $post_id ), 'delete' );

			return;
		}

		self::queue( 'document', absint( $post_id ) );
	}

	/**
	 * Something was trashed.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_trashed( $post_id ) {
		$type = get_post_type( $post_id );

		if ( 'product' === $type ) {
			self::queue( 'product', absint( $post_id ), 'delete' );

			return;
		}

		if ( in_array( $type, array( 'page', 'post' ), true ) ) {
			self::queue( 'document', absint( $post_id ), 'delete' );

			return;
		}

		// A rule trashed from anywhere but our own screen — WP-CLI, a cleanup
		// plugin. Meta survives the trash, so the kind is still readable.
		if ( class_exists( 'Caidel_Agent_Rules' ) && Caidel_Agent_Rules::POST_TYPE === $type ) {
			$kind = Caidel_Agent_Rules::type_of( $post_id );

			if ( '' !== $kind ) {
				self::queue( $kind, absint( $post_id ), 'delete' );
			}
		}
	}

	/**
	 * A category was edited.
	 *
	 * @param int $term_id Term.
	 */
	public static function on_term( $term_id ) {
		self::queue( 'term', absint( $term_id ) );
	}

	/**
	 * A category was deleted.
	 *
	 * @param int $term_id Term.
	 */
	public static function on_term_deleted( $term_id ) {
		self::queue( 'term', absint( $term_id ), 'delete' );
	}

	/**
	 * A review was posted or edited.
	 *
	 * @param int $comment_id Comment.
	 */
	public static function on_comment( $comment_id ) {
		$comment = get_comment( $comment_id );

		if ( $comment instanceof WP_Comment && 'product' === get_post_type( $comment->comment_post_ID ) ) {
			self::queue( 'review', absint( $comment_id ) );
		}
	}

	/**
	 * Option holding what the last drain did, for the Settings screen and notices.
	 */
	const STATUS_OPTION = 'caidel_sync_status';

	/**
	 * Option set when the whole catalogue should go in one full session.
	 */
	const SNAPSHOT_OPTION = 'caidel_sync_snapshot';

	/**
	 * Attempts before a queue row is parked rather than retried.
	 */
	const MAX_ATTEMPTS = 8;

	/**
	 * Ship whatever is waiting: records first, then analytics events.
	 *
	 * Records what happened. The return value used to go straight into wp-cron,
	 * which discards it, so a shop whose sync had been failing for a month had
	 * nothing anywhere that said so.
	 *
	 * @return array What happened, for logging and for tests.
	 */
	public static function drain() {
		$plugin   = Caidel_Plugin::instance();
		$settings = $plugin->settings_for_sync();
		$client   = new Caidel_Sync_Client( $settings );

		if ( ! $client->is_enabled() ) {
			return array( 'skipped' => 'not enabled' );
		}

		$result = array(
			'records'     => self::drain_records( $client ),
			'events'      => self::drain_events( $client, $settings ),
			'automations' => self::drain_automation_events( $client ),
		);

		self::record_status( $result );

		return $result;
	}

	/**
	 * Ship the events the automations run on.
	 *
	 * Sent whole and deleted on success; a batch the backend refused is retried
	 * on the next run. An event older than a day is dropped rather than sent:
	 * an automation that moderates a review from yesterday is not moderating,
	 * it is surprising.
	 *
	 * @param Caidel_Sync_Client $client Client.
	 * @return array
	 */
	private static function drain_automation_events( Caidel_Sync_Client $client ) {
		global $wpdb;

		if ( ! class_exists( 'Caidel_Operator' ) || ! Caidel_Operator::is_enabled() ) {
			return array( 'sent' => 0 );
		}

		$table = Caidel_Analytics_Store::outbox_table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table name from $wpdb->prefix; values bound.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, payload, created_at FROM {$table} WHERE kind = 'event' ORDER BY id LIMIT %d", 100 ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $rows ) {
			return array( 'sent' => 0 );
		}

		$events = array();
		$ids    = array();
		$stale  = array();

		foreach ( $rows as $row ) {
			$entry = json_decode( (string) $row['payload'], true );
			$age   = time() - (int) strtotime( $row['created_at'] . ' UTC' );

			if ( ! is_array( $entry ) || $age > DAY_IN_SECONDS ) {
				$stale[] = (int) $row['id'];
				continue;
			}

			$ids[]    = (int) $row['id'];
			$events[] = array(
				'name'     => (string) $entry['name'],
				'objectId' => (string) $entry['objectId'],
			);
		}

		self::forget( $stale );

		if ( ! $events ) {
			return array( 'sent' => 0 );
		}

		$reply = $client->call( 'POST', '/v1/automations/events', array( 'events' => $events ) );

		if ( is_wp_error( $reply ) ) {
			self::defer( $ids, $reply->get_error_message() );

			return array( 'error' => $reply->get_error_message() );
		}

		self::forget( $ids );

		return array(
			'sent'    => count( $events ),
			'started' => isset( $reply['started'] ) ? count( (array) $reply['started'] ) : 0,
		);
	}

	/**
	 * Note the outcome of a drain.
	 *
	 * @param array $result What drain() produced.
	 */
	private static function record_status( array $result ) {
		$status = self::status();
		$errors = array();

		foreach ( array( 'records', 'events', 'automations' ) as $part ) {
			if ( isset( $result[ $part ]['error'] ) ) {
				$errors[] = $part . ': ' . $result[ $part ]['error'];
			}
		}

		$status['last_run'] = time();

		if ( $errors ) {
			$status['last_error']    = implode( '; ', $errors );
			$status['failing_since'] = isset( $status['failing_since'] ) && $status['failing_since'] ? $status['failing_since'] : time();
		} else {
			$status['last_ok']       = time();
			$status['last_error']    = '';
			$status['failing_since'] = 0;

			if ( ! empty( $result['records']['indexVersion'] ) ) {
				$status['index_version'] = (string) $result['records']['indexVersion'];
			}
		}

		update_option( self::STATUS_OPTION, $status, false );
	}

	/**
	 * What the last drain did, plus what is still waiting.
	 *
	 * @return array
	 */
	public static function status() {
		global $wpdb;

		$status = get_option( self::STATUS_OPTION, array() );
		$status = is_array( $status ) ? $status : array();

		if ( Caidel_Analytics_Store::is_installed() ) {
			$table = Caidel_Analytics_Store::outbox_table();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own queue table; the name comes from $wpdb->prefix.
			$status['queued'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE kind = 'record'" );
			$status['parked'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE kind = 'parked'" );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		$status['snapshot_pending'] = (bool) get_option( self::SNAPSHOT_OPTION, false );

		return $status;
	}

	/**
	 * Every kind a snapshot enumerates.
	 *
	 * Sent with the session so the backend can tell "none of these were sent"
	 * from "these were not mentioned": the last policy deleted while the
	 * backend was unreachable, followed by "Send everything again", used to
	 * survive forever because the snapshot cleared the queued delete first.
	 */
	const SNAPSHOT_KINDS = array( 'product', 'variation', 'term', 'review', 'document', 'instruction', 'policy', 'preference' );

	/**
	 * Queue the whole catalogue, to go in one full session.
	 *
	 * Everything the backend accepts and this plugin can produce: published
	 * products and their variations, published pages and posts, product
	 * categories and brands, approved reviews, and the merchant's own rules for
	 * the assistant. Queued as references only — a few bytes a row — so a large
	 * shop is a large queue and not a large table.
	 *
	 * A full session replaces each kind it carries, which is the point: a
	 * product deleted while the backend was unreachable, or before the shop was
	 * connected, is not in this list and so disappears. That also means the
	 * whole snapshot must travel in one session, however many batches it takes,
	 * and drain_records() honours the flag this sets by doing exactly that.
	 *
	 * @return int Rows queued.
	 */
	public static function snapshot() {
		if ( ! Caidel_Analytics_Store::is_installed() || ! Caidel_Sync_Signup::is_connected() ) {
			return 0;
		}

		self::clear();

		$queued = 0;

		if ( function_exists( 'wc_get_products' ) ) {
			$page = 1;

			do {
				$ids = wc_get_products(
					array(
						'status' => 'publish',
						'type'   => array( 'simple', 'variable', 'grouped', 'external' ),
						'limit'  => 500,
						'page'   => $page,
						'return' => 'ids',
					)
				);

				foreach ( $ids as $product_id ) {
					self::queue( 'product', (int) $product_id );
					++$queued;

					$product = wc_get_product( $product_id );

					if ( $product && $product->is_type( 'variable' ) ) {
						foreach ( $product->get_children() as $variation_id ) {
							self::queue( 'variation', (int) $variation_id );
							++$queued;
						}
					}
				}

				++$page;
				$found = count( $ids );
			} while ( 500 === $found );

			// Loaded on demand like the exporter that owns it; the sync records
			// builder does the same for the one helper the two share.
			if ( ! class_exists( 'Caidel_Knowledge_Products' ) ) {
				require_once __DIR__ . '/../knowledge/class-caidel-knowledge-products.php';
			}

			foreach ( array_merge( array( 'product_cat' ), Caidel_Knowledge_Products::brand_taxonomies() ) as $taxonomy ) {
				$terms = get_terms(
					array(
						'taxonomy'   => $taxonomy,
						'hide_empty' => false,
						'fields'     => 'ids',
					)
				);

				foreach ( is_array( $terms ) ? $terms : array() as $term_id ) {
					self::queue( 'term', (int) $term_id );
					++$queued;
				}
			}

			$reviews = get_comments(
				array(
					'post_type' => 'product',
					'status'    => 'approve',
					'fields'    => 'ids',
					'number'    => 0,
				)
			);

			foreach ( is_array( $reviews ) ? $reviews : array() as $comment_id ) {
				self::queue( 'review', (int) $comment_id );
				++$queued;
			}
		}

		$documents = get_posts(
			array(
				'post_type'      => array( 'page', 'post' ),
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		foreach ( $documents as $post_id ) {
			self::queue( 'document', (int) $post_id );
			++$queued;
		}

		// The kind is resolved now rather than at send time because a rule that
		// is trashed between the two becomes a delete, and a delete never reads
		// the post.
		if ( class_exists( 'Caidel_Agent_Rules' ) ) {
			foreach ( array( 'instruction', 'policy', 'preference' ) as $kind ) {
				foreach ( Caidel_Agent_Rules::all( $kind ) as $rule ) {
					self::queue( $kind, (int) $rule->ID );
					++$queued;
				}
			}
		}

		update_option( self::SNAPSHOT_OPTION, true, false );

		// Do not make a merchant who just clicked "Connect" wait an hour to see
		// whether it worked.
		if ( ! wp_next_scheduled( self::CRON_HOOK ) || wp_next_scheduled( self::CRON_HOOK ) > time() + 60 ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK );
		}

		return $queued;
	}

	/**
	 * Empty the queue and forget what was pending. Used on unpair and before a snapshot.
	 */
	public static function clear() {
		global $wpdb;

		if ( Caidel_Analytics_Store::is_installed() ) {
			$table = Caidel_Analytics_Store::outbox_table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own queue table.
			$wpdb->query( "DELETE FROM {$table} WHERE kind IN ( 'record', 'parked', 'event' )" );
		}

		delete_option( self::SNAPSHOT_OPTION );
	}

	/**
	 * Send queued corpus changes.
	 *
	 * @param Caidel_Sync_Client $client Client.
	 * @return array
	 */
	private static function drain_records( Caidel_Sync_Client $client ) {
		global $wpdb;

		$table    = Caidel_Analytics_Store::outbox_table();
		$snapshot = (bool) get_option( self::SNAPSHOT_OPTION, false );
		$now      = gmdate( 'Y-m-d H:i:s' );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The table name is the only interpolation and comes from $wpdb->prefix; every value is bound.

		/*
		 * Due rows only. `next_attempt_at` existed and was never read, so a row
		 * the backend refused was retried on every run forever and — because
		 * the select is ordered by id — sat at the head of the window blocking
		 * the two hundred behind it. A snapshot ignores due times: it is sent
		 * whole or not at all.
		 */
		$queued = $snapshot
			? $wpdb->get_results( "SELECT id, payload, created_at FROM {$table} WHERE kind = 'record' ORDER BY id", ARRAY_A )
			: $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, payload, created_at FROM {$table}
					WHERE kind = 'record' AND next_attempt_at <= %s ORDER BY id LIMIT %d",
					$now,
					self::BATCH
				),
				ARRAY_A
			);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $queued ) {
			if ( $snapshot ) {
				delete_option( self::SNAPSHOT_OPTION );
			}

			return array( 'sent' => 0 );
		}

		$oldest = strtotime( $queued[0]['created_at'] . ' UTC' );
		$full   = $snapshot || ( $oldest && ( time() - $oldest ) > self::MAX_QUEUE_AGE );
		$ids    = array_map( 'intval', wp_list_pluck( $queued, 'id' ) );

		$session = $client->open( $full ? 'full' : 'delta', $snapshot ? self::SNAPSHOT_KINDS : array() );

		if ( is_wp_error( $session ) ) {
			self::defer( $ids, $session->get_error_message() );

			return array( 'error' => $session->get_error_message() );
		}

		$sent = 0;

		// A snapshot is every row, in as many requests as it takes, inside the
		// one session — because commit replaces each kind with what the session
		// carried, and a session holding two hundred of five thousand products
		// would make the other forty-eight hundred vanish.
		foreach ( array_chunk( $queued, self::BATCH ) as $chunk ) {
			$records = array();

			foreach ( $chunk as $row ) {
				$entry = json_decode( (string) $row['payload'], true );

				if ( ! is_array( $entry ) ) {
					continue;
				}

				// One row that cannot be built must not take the run down with it:
				// a fatal here used to leave the session open, the queue full, and
				// the status frozen on whatever the previous run had said.
				try {
					$record = self::build( $entry );
				} catch ( \Throwable $error ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The one place a skipped row is recorded.
					error_log( sprintf( 'CAIDEL: could not build %s #%s for sync, skipped: %s', isset( $entry['kind'] ) ? $entry['kind'] : '?', isset( $entry['id'] ) ? $entry['id'] : '?', $error->getMessage() ) );
					$record = null;
				}

				if ( null !== $record ) {
					$records[] = $record;
				}
			}

			$result = $client->records( $session['syncId'], $records );

			if ( is_wp_error( $result ) ) {
				self::defer( $ids, $result->get_error_message() );

				return array( 'error' => $result->get_error_message() );
			}

			$sent += count( $records );
		}

		// The shop's own identity travels with every session. It is two fields,
		// and without it a service that has only ever seen deltas cannot name
		// the shop it is answering for.
		$identity = $client->records(
			$session['syncId'],
			array(
				array(
					'kind'   => 'site',
					'id'     => 'self',
					'op'     => 'upsert',
					'record' => Caidel_Sync_Records::site(),
				),
			)
		);

		if ( is_wp_error( $identity ) ) {
			self::defer( $ids, $identity->get_error_message() );

			return array( 'error' => $identity->get_error_message() );
		}

		$committed = $client->commit( $session['syncId'] );

		if ( is_wp_error( $committed ) ) {
			self::defer( $ids, $committed->get_error_message() );

			return array( 'error' => $committed->get_error_message() );
		}

		// Only now: a row removed before the commit succeeded is a change the
		// service never saw and nothing will ever send again.
		self::forget( $ids );

		if ( $snapshot ) {
			delete_option( self::SNAPSHOT_OPTION );
		}

		return array(
			'sent'         => $sent,
			'mode'         => $full ? 'full' : 'delta',
			'indexVersion' => isset( $committed['indexVersion'] ) ? $committed['indexVersion'] : '',
		);
	}

	/**
	 * A batch failed: back off, remember why, and park what keeps failing.
	 *
	 * Exponential from two minutes, so a backend that is down for an afternoon
	 * is asked a handful of times rather than every hour on the hour with the
	 * same result. A row that has failed MAX_ATTEMPTS times is parked — its kind
	 * changes so the drain no longer selects it — rather than deleted, because a
	 * change the backend never saw is worth a human looking at, and the next
	 * full snapshot clears it anyway.
	 *
	 * @param array  $ids   Queue row ids in the failed batch.
	 * @param string $error What went wrong.
	 */
	private static function defer( array $ids, $error ) {
		global $wpdb;

		if ( ! $ids ) {
			return;
		}

		$table = Caidel_Analytics_Store::outbox_table();
		$list  = implode( ',', array_map( 'absint', $ids ) );
		$error = substr( (string) $error, 0, 500 );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table name from $wpdb->prefix; ids are absint()ed; the error is bound.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				SET attempts = attempts + 1,
					last_error = %s,
					next_attempt_at = DATE_ADD( UTC_TIMESTAMP(), INTERVAL LEAST( 120 * POW( 2, attempts ), 86400 ) SECOND )
				WHERE id IN ( {$list} )",
				$error
			)
		);

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET kind = 'parked' WHERE id IN ( {$list} ) AND attempts >= %d",
				self::MAX_ATTEMPTS
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Turn a queued entry into a record, reading the current state of the object.
	 *
	 * Read at send time rather than at queue time on purpose: a product edited
	 * five times before the queue drains should be sent once, as it is now, not
	 * five times as it was. It also means the queue row stays small.
	 *
	 * @param array $entry Queue entry.
	 * @return array|null
	 */
	private static function build( array $entry ) {
		$kind = isset( $entry['kind'] ) ? (string) $entry['kind'] : '';
		$id   = isset( $entry['id'] ) ? $entry['id'] : 0;
		$op   = isset( $entry['op'] ) ? (string) $entry['op'] : 'upsert';

		if ( 'delete' === $op ) {
			return array(
				'kind' => $kind,
				'id'   => $id,
				'op'   => 'delete',
			);
		}

		$record = null;

		switch ( $kind ) {
			case 'product':
				$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;

				if ( $product && 'publish' === $product->get_status() ) {
					$record = Caidel_Sync_Records::product( $product );
				}
				break;

			case 'variation':
				$variation = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;

				if ( $variation instanceof WC_Product_Variation ) {
					$record = Caidel_Sync_Records::variation( $variation );
				}
				break;

			case 'document':
				$post = get_post( $id );

				if ( $post instanceof WP_Post && 'publish' === $post->post_status ) {
					$record = Caidel_Sync_Records::document( $post );
				}
				break;

			case 'term':
				$term = get_term( $id );

				if ( $term instanceof WP_Term ) {
					// The kind was hardcoded to 'category', so a brand term — when
					// one was ever queued — arrived labelled as a category and was
					// written to the wrong file.
					$record = Caidel_Sync_Records::term( $term, 'product_cat' === $term->taxonomy ? 'category' : 'brand' );
				}
				break;

			case 'review':
				$comment = get_comment( $id );

				if ( $comment instanceof WP_Comment && '1' === (string) $comment->comment_approved ) {
					$record = Caidel_Sync_Records::review( $comment );
				}
				break;

			case 'instruction':
			case 'policy':
			case 'preference':
				$rule = get_post( $id );

				// The type check matters: a policy re-labelled as an instruction
				// would otherwise be sent under both kinds, and the stale one
				// would never be deleted.
				if ( $rule instanceof WP_Post && class_exists( 'Caidel_Agent_Rules' ) && Caidel_Agent_Rules::type_of( $rule->ID ) === $kind ) {
					$record = Caidel_Sync_Records::$kind( $rule );
				}
				break;
		}

		// An object that has since been unpublished or deleted becomes a delete
		// rather than being dropped: the service is still holding the old copy, and
		// silently doing nothing would leave it answering with it.
		if ( null === $record ) {
			return array(
				'kind' => $kind,
				'id'   => $id,
				'op'   => 'delete',
			);
		}

		return array(
			'kind'   => $kind,
			'id'     => $id,
			'op'     => 'upsert',
			'record' => $record,
		);
	}

	/**
	 * Ship analytics events that have not been sent yet.
	 *
	 * Batch after batch until the queue is empty or the time budget is spent.
	 * One batch per run was enough while the backend was always there, and
	 * nowhere near enough once it was not: after a nine-day outage in October
	 * 2026 the demo shop had a backlog that one hourly batch of 500 would take
	 * hours to clear, and a busy shop's week of events would take days — every
	 * report reading as though that week had not happened. Unshipped rows are
	 * never deleted, so nothing was lost; it was only late.
	 *
	 * @param Caidel_Sync_Client $client   Client.
	 * @param array              $settings Plugin settings.
	 * @return array
	 */
	private static function drain_events( Caidel_Sync_Client $client, array $settings ) {
		if ( empty( $settings['analytics_backend'] ) ) {
			return array( 'sent' => 0 );
		}

		$started = microtime( true );
		$sent    = 0;

		do {
			$batch = self::ship_event_batch( $client );

			if ( isset( $batch['error'] ) ) {
				// What was sent before the failure stays sent: each batch is marked
				// shipped on its own success, so the next run resumes after it.
				return array(
					'sent'  => $sent,
					'error' => $batch['error'],
				);
			}

			$sent += $batch['sent'];
		} while ( self::EVENT_BATCH === $batch['sent'] && microtime( true ) - $started < self::EVENT_BUDGET );

		return array( 'sent' => $sent );
	}

	/**
	 * Ship one batch of unsent analytics events.
	 *
	 * @param Caidel_Sync_Client $client Client.
	 * @return array `sent`, or `error`.
	 */
	private static function ship_event_batch( Caidel_Sync_Client $client ) {
		global $wpdb;

		$table = Caidel_Analytics_Store::events_table();

		/*
		 * This column list has to track the events table exactly, and it did not:
		 * it still asked for `channel` after a schema change removed it. The query
		 * errored, $rows came back null, and this function reported "sent: 0" on
		 * every run — the shop shipped nothing at all, every row stayed at
		 * shipped = 0, and nothing said so anywhere a person would look.
		 */
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is the only interpolation and comes from $wpdb->prefix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, event_uid, occurred_at, occurred_ms, session_id, surface, endpoint,
					event, query_id, product_id, position, bucket, visitor, visitor_name, payload
				FROM {$table} WHERE shipped = 0 ORDER BY id LIMIT %d",
				self::EVENT_BATCH
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $rows ) {
			return array( 'sent' => 0 );
		}

		$events = array();
		$ids    = array();

		foreach ( $rows as $row ) {
			$ids[] = (int) $row['id'];
			unset( $row['id'] );
			$events[] = $row;
		}

		$sent = $client->events( $events );

		if ( is_wp_error( $sent ) ) {
			return array( 'error' => $sent->get_error_message() );
		}

		self::mark_shipped( $ids );

		return array( 'sent' => count( $events ) );
	}

	/**
	 * Mark events as sent.
	 *
	 * Ids rather than a range: the batch is ordered by id but a concurrent write
	 * can land inside that range, and marking a row shipped that was never sent
	 * loses it silently and permanently.
	 *
	 * @param array $ids Event row ids.
	 */
	private static function mark_shipped( array $ids ) {
		if ( ! $ids ) {
			return;
		}

		global $wpdb;

		$table = Caidel_Analytics_Store::events_table();
		$list  = implode( ',', array_map( 'absint', $ids ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table; the id list is built from absint() and the table name from $wpdb->prefix, neither of which can be a placeholder.
		$wpdb->query( "UPDATE {$table} SET shipped = 1 WHERE id IN ({$list})" );
	}

	/**
	 * Remove queue rows that have been applied.
	 *
	 * @param array $ids Row ids.
	 */
	private static function forget( array $ids ) {
		if ( ! $ids ) {
			return;
		}

		global $wpdb;

		$table = Caidel_Analytics_Store::outbox_table();
		$list  = implode( ',', array_map( 'absint', $ids ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own queue table; the id list is built from absint() and the table name from $wpdb->prefix, neither of which can be a placeholder.
		$wpdb->query( "DELETE FROM {$table} WHERE id IN ({$list})" );
	}
}
