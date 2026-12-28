<?php
/**
 * WP-CLI: the numbers, per site or for the whole network, as a table or JSON.
 *
 *   wp lynbro-analytics report --days=28
 *   wp lynbro-analytics report --network --days=28 --format=json > fleet.json
 *
 * Per site: visits, page views, top referrers, top pages, the lead funnel
 * (visits → CTA clicks → form starts → accepted submissions), CTA clicks by
 * placement, phone/mail clicks and the form fields people leave. Read-only.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * Lynbro Web Analytics on the command line.
 */
class Lynbro_Analytics_CLI {

	/**
	 * Import history from another statistics plugin: days before the first day
	 * this plugin counted. Running it again adds nothing twice.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Where from.
	 * ---
	 * options:
	 *   - koko
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp lynbro-analytics import koko
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Named.
	 * @return void
	 */
	public function import( $args, $assoc ) {
		unset( $assoc );
		if ( 'koko' !== ( $args[0] ?? '' ) ) {
			WP_CLI::error( 'Only koko is supported.' );
		}
		$result = lynbro_analytics_import_koko();
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Imported days before %s: %d days, %d page rows, %d referrer rows.', $result['cutoff'], $result['days'], $result['pages'], $result['referrers'] ) );
	}

	/**
	 * Report the numbers of this site, or of every site in the network.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Trailing days, today included.
	 * ---
	 * default: 28
	 * ---
	 *
	 * [--network]
	 * : Every site of the network (archived, deleted and spam ones left out), plus a total.
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Named.
	 * @return void
	 */
	public function report( $args, $assoc ) {
		$days   = max( 1, min( 400, (int) ( $assoc['days'] ?? 28 ) ) );
		$format = 'json' === ( $assoc['format'] ?? 'table' ) ? 'json' : 'table';
		$sites  = array();
		if ( isset( $assoc['network'] ) && is_multisite() ) {
			foreach ( get_sites( array( 'number' => 0, 'archived' => 0, 'deleted' => 0, 'spam' => 0 ) ) as $site ) {
				switch_to_blog( (int) $site->blog_id );
				$sites[] = self::site( $days );
				restore_current_blog();
			}
		} else {
			$sites[] = self::site( $days );
		}

		$total = array( 'sites' => count( $sites ), 'visits' => 0, 'pageviews' => 0, 'bots' => 0, 'cta' => 0, 'contact' => 0, 'form_start' => 0, 'form_submit' => 0, 'form_held' => 0 );
		foreach ( $sites as $s ) {
			foreach ( array( 'visits', 'pageviews', 'bots' ) as $k ) {
				$total[ $k ] += $s[ $k ];
			}
			foreach ( array( 'cta', 'contact', 'form_start', 'form_submit', 'form_held' ) as $k ) {
				$total[ $k ] += $s['funnel'][ $k ];
			}
		}

		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( array( 'days' => $days, 'generated' => gmdate( 'c' ), 'total' => $total, 'sites' => $sites ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			return;
		}
		$rows = array();
		foreach ( $sites as $s ) {
			$rows[] = array(
				'host'        => $s['host'],
				'visits'      => $s['visits'],
				'pageviews'   => $s['pageviews'],
				'bots'        => $s['bots'],
				'cta'         => $s['funnel']['cta'],
				'contact'     => $s['funnel']['contact'],
				'form_start'  => $s['funnel']['form_start'],
				'form_submit' => $s['funnel']['form_submit'],
				'top_ref'     => (string) key( $s['referrers'] ),
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'host', 'visits', 'pageviews', 'bots', 'cta', 'contact', 'form_start', 'form_submit', 'top_ref' ) );
		WP_CLI::log( sprintf( 'total (%d days, %d sites): visits %d, page views %d, CTA clicks %d, phone/mail %d, form starts %d, submissions %d (+%d held)', $days, $total['sites'], $total['visits'], $total['pageviews'], $total['cta'], $total['contact'], $total['form_start'], $total['form_submit'], $total['form_held'] ) );
	}

	/**
	 * One site's numbers.
	 *
	 * @param int $days Trailing days.
	 * @return array<string,mixed>
	 */
	private static function site( $days ) {
		global $wpdb;
		$host   = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$public = (bool) get_option( 'blog_public' );
		$active = function_exists( 'lynbro_analytics_enabled' ) && lynbro_analytics_enabled();
		$ready  = lynbro_analytics_table( 'goals' ) === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( lynbro_analytics_table( 'goals' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one schema check per site in a CLI report.
		$empty  = array( 'cta' => 0, 'contact' => 0, 'form_start' => 0, 'form_submit' => 0, 'form_held' => 0 );
		if ( ! $ready ) {
			return array( 'host' => $host, 'public' => $public, 'enabled' => $active, 'collecting' => false, 'visits' => 0, 'pageviews' => 0, 'bots' => 0, 'funnel' => $empty, 'cta_by_placement' => array(), 'contact' => array(), 'forms' => array(), 'referrers' => array(), 'campaigns' => array(), 'countries' => array(), 'top_pages' => array(), 'abandon' => array() );
		}
		delete_transient( 'lynbro_an_agg4_' . $days ); // Fresh numbers, not the dashboard's 5-minute cache.
		$agg   = lynbro_analytics_aggregate( $days );
		$goals = lynbro_analytics_goals( $days );
		$forms = array();
		foreach ( array( 'form_start', 'form_submit', 'form_held' ) as $g ) {
			foreach ( $goals['by_label'][ $g ] ?? array() as $form => $n ) {
				$forms[ $form ][ $g ] = $n;
			}
		}
		return array(
			'host'             => $host,
			'public'           => $public,
			'enabled'          => $active,
			'collecting'       => true,
			'visits'           => (int) $agg['visits'],
			'pageviews'        => (int) $agg['pageviews'],
			'bots'             => (int) ( $agg['bots'] ?? 0 ),
			'funnel'           => array_merge( $empty, array_intersect_key( $goals['totals'], $empty ) ),
			'cta_by_placement' => $goals['by_label']['cta'] ?? array(),
			'contact'          => $goals['by_label']['contact'] ?? array(),
			'forms'            => $forms,
			'referrers'        => array_slice( (array) $agg['referrer'], 0, 10, true ),
			'campaigns'        => array_slice( (array) ( $agg['campaign'] ?? array() ), 0, 10, true ),
			'countries'        => array_slice( (array) ( $agg['country'] ?? array() ), 0, 10, true ),
			'devices'          => (array) $agg['device'],
			'top_pages'        => lynbro_analytics_top_pages( $days, 10 ),
			'abandon'          => lynbro_analytics_form_abandonment( $days, 10 ),
		);
	}
}

WP_CLI::add_command( 'lynbro-analytics', 'Lynbro_Analytics_CLI' );
