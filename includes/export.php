<?php
/**
 * CSV export of the period shown on the dashboard: days, pages, sources.
 *
 * A copy of your own numbers in a file you keep: for a spreadsheet, a report, or
 * before deleting the plugin. Built from the same readers as the dashboard.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * The kinds of file the dashboard offers.
 *
 * @return array<string,string> kind => button label.
 */
function lynbro_analytics_export_kinds() {
	return array(
		'days'    => __( 'Days', 'lynbro-web-analytics' ),
		'pages'   => __( 'Pages', 'lynbro-web-analytics' ),
		'sources' => __( 'Sources', 'lynbro-web-analytics' ),
	);
}

/**
 * Download link for one kind and period.
 *
 * @param string $kind days|pages|sources.
 * @param int|array<string,string> $days Period (lynbro_analytics_parse_period()).
 * @return string URL (not escaped).
 */
function lynbro_analytics_export_url( $kind, $days ) {
	return wp_nonce_url(
		add_query_arg(
			array_merge(
				array(
					'action' => 'lynbro_analytics_export',
					'kind'   => $kind,
				),
				lynbro_analytics_period_args( $days )
			),
			admin_url( 'admin-post.php' )
		),
		'lynbro_analytics_export'
	);
}

/**
 * The rows of one export, header first.
 *
 * @param string $kind days|pages|sources.
 * @param int|array<string,string> $days Period (lynbro_analytics_parse_period()).
 * @return array<int,array<int,string|int>>
 */
function lynbro_analytics_export_rows( $kind, $days ) {
	if ( 'pages' === $kind ) {
		$rows = array( array( 'page', 'pageviews', 'avg_scroll_percent', 'avg_time_seconds', 'clicks' ) );
		foreach ( lynbro_analytics_top_pages( $days, 100 ) as $p ) {
			$rows[] = array( $p['url'], $p['pageviews'], $p['scroll_avg'], $p['active_avg'], $p['clicks'] );
		}
		return $rows;
	}
	$agg = lynbro_analytics_aggregate( $days );
	if ( 'sources' === $kind ) {
		$rows = array( array( 'dimension', 'value', 'visits' ) );
		foreach ( array( 'referrer', 'campaign', 'country', 'device', 'os', 'lang', 'screen' ) as $dim ) {
			foreach ( (array) ( $agg[ $dim ] ?? array() ) as $value => $n ) {
				$rows[] = array( $dim, 'country' === $dim ? strtoupper( (string) $value ) : (string) $value, (int) $n );
			}
		}
		return $rows;
	}
	$rows = array( array( 'date', 'visits', 'pageviews', 'bots_filtered' ) );
	foreach ( (array) $agg['series'] as $day ) {
		$rows[] = array( $day['date'], $day['visits'], $day['pageviews'], $day['bots'] ?? 0 );
	}
	return $rows;
}

/**
 * A cell a spreadsheet will not run as a formula (page paths and campaign tags
 * come from visitors).
 *
 * @param string|int $value Cell.
 * @return string|int
 */
function lynbro_analytics_csv_cell( $value ) {
	if ( is_string( $value ) && '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ) {
		return "'" . $value;
	}
	return $value;
}

/**
 * The CSV text of rows.
 *
 * @param array<int,array<int,string|int>> $rows Rows.
 * @return string
 */
function lynbro_analytics_csv( $rows ) {
	$out = '';
	foreach ( $rows as $row ) {
		$cells = array();
		foreach ( $row as $cell ) {
			$cell    = (string) lynbro_analytics_csv_cell( $cell );
			$cells[] = preg_match( '/[",\r\n]/', $cell ) ? '"' . str_replace( '"', '""', $cell ) . '"' : $cell;
		}
		$out .= implode( ',', $cells ) . "\r\n";
	}
	return $out;
}

/**
 * admin-post handler: send the file.
 *
 * @return void
 */
function lynbro_analytics_export_download() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to export statistics.', 'lynbro-web-analytics' ), 403 );
	}
	check_admin_referer( 'lynbro_analytics_export' );
	$kind = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : 'days';
	$kind = array_key_exists( $kind, lynbro_analytics_export_kinds() ) ? $kind : 'days';
	$days = lynbro_analytics_parse_period( $_GET );
	list( $from, $to ) = lynbro_analytics_range( $days );

	$host = (string) preg_replace( '/[^a-z0-9.\-]/', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	$name = sprintf( '%s-analytics-%s-%s-to-%s.csv', $host, $kind, $from, $to );

	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $name . '"' );
	header( 'X-Content-Type-Options: nosniff' );
	// UTF-8 mark so spreadsheet programs read æøå correctly.
	echo "\xEF\xBB\xBF" . lynbro_analytics_csv( lynbro_analytics_export_rows( $kind, $days ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, not HTML; cells guarded against formulas.
	exit;
}
add_action( 'admin_post_lynbro_analytics_export', 'lynbro_analytics_export_download' );
