<?php
/**
 * The Dashboard panels that read CAIDEL's copy of the shop's events.
 *
 * The Overview, Products and Query Viewer tabs read the shop's own tables, and
 * always will: a merchant who never subscribes still owns their data and can
 * read it with no backend in reach. This class is the other half — what the
 * copy at CAIDEL can say that the local rollup cannot, or cannot cheaply.
 * A day-by-day series, the agents by name, the phrases people and agents
 * typed most and the ones that found nothing, and how complete the copy is
 * against the shop's own count.
 *
 * Aggregates only, through the signed client, cached for a few minutes so a
 * dashboard refresh is not a load test, and never rendered unless the shop
 * shares its analytics — the merchant chose that in Settings, and this is
 * what they get for it.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the backend's analytics routes for the Trends tab.
 */
final class Caidel_Analytics_Remote {

	/**
	 * Transient prefix; the range in days is appended.
	 */
	const TRANSIENT = 'caidel_remote_panels_';

	/**
	 * How long a fetched panel set is reused, in seconds.
	 */
	const TTL = 300;

	/**
	 * Why the tab cannot show anything, or an empty string when it can.
	 *
	 * @return string
	 */
	public static function unavailable_reason() {
		$settings = get_option( Caidel_Plugin::OPTION_NAME, array() );

		if ( empty( $settings['analytics_enabled'] ) ) {
			return __( 'Recording is switched off, so there is nothing to send. Switch on "Record Analytics" in Settings.', 'caidel' );
		}

		if ( ! Caidel_Sync_Signup::is_connected() ) {
			return __( 'This shop is not connected to CAIDEL. Connect it in Settings, then switch on "CAIDEL Analytics".', 'caidel' );
		}

		if ( empty( $settings['analytics_backend'] ) ) {
			return __( 'This shop keeps its analytics to itself. Switch on "CAIDEL Analytics" in Settings and a copy of each event goes to CAIDEL, where these panels are computed.', 'caidel' );
		}

		return '';
	}

	/**
	 * Both panels for a range, from the backend or from the last few minutes' copy.
	 *
	 * @param int  $days  Days back from today, inclusive.
	 * @param bool $fresh Ask the backend regardless of the cached copy.
	 * @return array|WP_Error `overview`, `traffic`, `since`, `until`, `fetched_at`.
	 */
	public static function panels( $days, $fresh = false ) {
		$days = max( 1, min( 365, (int) $days ) );
		$key  = self::TRANSIENT . $days;

		if ( ! $fresh ) {
			$cached = get_transient( $key );

			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$since  = gmdate( 'Y-m-d', time() - ( ( $days - 1 ) * DAY_IN_SECONDS ) );
		$until  = gmdate( 'Y-m-d' );
		$client = new Caidel_Sync_Client( Caidel_Plugin::instance()->settings_for_sync() );
		$query  = '?since=' . rawurlencode( $since ) . '&until=' . rawurlencode( $until );

		$overview = $client->call( 'GET', '/v1/analytics/overview' . $query );

		if ( is_wp_error( $overview ) ) {
			return $overview;
		}

		$traffic = $client->call( 'GET', '/v1/analytics/traffic' . $query );

		if ( is_wp_error( $traffic ) ) {
			return $traffic;
		}

		$panels = array(
			'since'      => $since,
			'until'      => $until,
			'fetched_at' => time(),
			'overview'   => $overview,
			'traffic'    => $traffic,
		);

		set_transient( $key, $panels, self::TTL );

		return $panels;
	}

	/**
	 * Events this shop recorded in the same range, for the completeness line.
	 *
	 * One indexed COUNT. Crawlers are left in on both sides, so the two
	 * numbers count the same thing.
	 *
	 * @param string $since Y-m-d.
	 * @param string $until Y-m-d.
	 * @return int
	 */
	public static function local_events( $since, $until ) {
		global $wpdb;

		if ( ! Caidel_Analytics_Store::is_installed() ) {
			return 0;
		}

		$events = Caidel_Analytics_Store::events_table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table name from $wpdb->prefix; the range is bound; a completeness check reads live rows.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$events} WHERE occurred_at BETWEEN %s AND %s",
				$since . ' 00:00:00',
				$until . ' 23:59:59'
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return (int) $count;
	}

	/**
	 * Forget the cached panels, for every range.
	 */
	public static function forget() {
		foreach ( array( 7, 14, 30, 90, 365 ) as $days ) {
			delete_transient( self::TRANSIENT . $days );
		}
	}
}
