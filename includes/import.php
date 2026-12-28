<?php
/**
 * Bring your history along: import daily totals, pages and referrers from
 * Koko Analytics (1.x and 2.x tables) when you switch.
 *
 * Only days before the first day this plugin counted itself are imported, so a
 * day is never counted twice; running it again adds nothing (INSERT IGNORE on
 * the same keys). The other plugin's tables are only read, never changed. Runs
 * inside the database (INSERT … SELECT), so years of history take one request.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether a table exists.
 *
 * @param string $table Full table name.
 * @return bool
 */
function lynbro_analytics_table_exists( $table ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check.
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

/**
 * Whether a table has a column.
 *
 * @param string $table  Full table name.
 * @param string $column Column.
 * @return bool
 */
function lynbro_analytics_column_exists( $table, $column ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- schema check; table name from $wpdb->prefix.
	return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
}

/**
 * What Koko Analytics left in this database.
 *
 * @return array{found:bool,days:int,from:string,to:string,version:int}
 */
function lynbro_analytics_koko_source() {
	global $wpdb;
	$site = $wpdb->prefix . 'koko_analytics_site_stats';
	$out  = array(
		'found'   => false,
		'days'    => 0,
		'from'    => '',
		'to'      => '',
		'version' => 0,
	);
	if ( ! lynbro_analytics_table_exists( $site ) ) {
		return $out;
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- read-only summary; table from $wpdb->prefix.
	$row            = $wpdb->get_row( "SELECT COUNT(*) AS days, MIN(date) AS first_day, MAX(date) AS last_day FROM {$site} WHERE pageviews > 0" );
	$out['found']   = $row && (int) $row->days > 0;
	$out['days']    = $row ? (int) $row->days : 0;
	$out['from']    = $row ? (string) $row->first_day : '';
	$out['to']      = $row ? (string) $row->last_day : '';
	$out['version'] = lynbro_analytics_table_exists( $wpdb->prefix . 'koko_analytics_paths' ) ? 2 : 1;
	return $out;
}

/**
 * The first day this plugin counted by itself (imports stop before it).
 *
 * @return string Y-m-d; tomorrow when nothing is stored yet, so everything up to today may be imported.
 */
function lynbro_analytics_import_cutoff() {
	$saved = get_option( 'lynbro_analytics_import_cutoff', '' );
	if ( is_string( $saved ) && lynbro_analytics_is_date( $saved ) ) {
		return $saved;
	}
	global $wpdb;
	$table = lynbro_analytics_table( 'daily' );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- primary-key MIN; table from $wpdb->prefix.
	$first = (string) $wpdb->get_var( "SELECT MIN(stat_date) FROM {$table} WHERE pageviews > 0" );
	return lynbro_analytics_is_date( $first ) ? $first : gmdate( 'Y-m-d', time() + DAY_IN_SECONDS );
}

/**
 * Import Koko Analytics history.
 *
 * @return array{days:int,pages:int,referrers:int,cutoff:string}|WP_Error
 */
function lynbro_analytics_import_koko() {
	global $wpdb;

	$src = lynbro_analytics_koko_source();
	if ( ! $src['found'] ) {
		return new WP_Error( 'lynbro_analytics_no_koko', __( 'No Koko Analytics statistics found in this database.', 'lynbro-web-analytics' ) );
	}
	$cutoff = lynbro_analytics_import_cutoff();
	// Fix the cutoff at the first import, so a later run cannot slide into days we count ourselves.
	update_option( 'lynbro_analytics_import_cutoff', $cutoff, false );

	$p     = $wpdb->prefix;
	$daily = lynbro_analytics_table( 'daily' );
	$pages = lynbro_analytics_table( 'pages' );
	$dims  = lynbro_analytics_table( 'dims' );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- one-off import; every table name from $wpdb->prefix, the cutoff bound via prepare().
	$days = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$daily} (stat_date, visits, pageviews, sessions, data) SELECT date, visitors, pageviews, visitors, '[]' FROM {$p}koko_analytics_site_stats WHERE date < %s AND pageviews > 0", $cutoff ) );

	if ( 2 === $src['version'] ) {
		$page_rows = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$pages} (stat_date, page_hash, page_url, pageviews) SELECT s.date, MD5(LEFT(p.path, 190)), LEFT(p.path, 190), SUM(s.pageviews) FROM {$p}koko_analytics_post_stats s JOIN {$p}koko_analytics_paths p ON p.id = s.path_id WHERE s.date < %s GROUP BY s.date, LEFT(p.path, 190)", $cutoff ) );
	} else {
		// 1.x keyed pages by post ID: turn each into its address now.
		$page_rows = 0;
		$ids       = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT id FROM {$p}koko_analytics_post_stats WHERE date < %s", $cutoff ) );
		foreach ( $ids as $id ) {
			$path = (int) $id > 0 ? lynbro_analytics_post_path( (int) $id ) : lynbro_analytics_normalize_path( home_url( '/' ) );
			if ( '' === $path ) {
				continue;
			}
			$page_rows += (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$pages} (stat_date, page_hash, page_url, pageviews) SELECT date, %s, %s, pageviews FROM {$p}koko_analytics_post_stats WHERE id = %d AND date < %s", md5( $path ), $path, (int) $id, $cutoff ) );
		}
	}

	// Referrers: 2.x labels/unique_hits, 1.x urls/visitors. Host only, without www., like ours.
	$ref_rows = 0;
	if ( lynbro_analytics_table_exists( $p . 'koko_analytics_referrer_labels' ) ) {
		$labels = "{$p}koko_analytics_referrer_labels";
		$value  = 'l.value';
	} elseif ( lynbro_analytics_table_exists( $p . 'koko_analytics_referrer_urls' ) ) {
		$labels = "{$p}koko_analytics_referrer_urls";
		$value  = 'l.url';
	} else {
		$labels = '';
	}
	if ( '' !== $labels ) {
		$hits = lynbro_analytics_column_exists( "{$p}koko_analytics_referrer_stats", 'unique_hits' ) ? 's.unique_hits' : 's.visitors';
		$host = "LEFT(TRIM(LEADING 'www.' FROM SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX({$value}, '://', -1), '/', 1), ':', 1)), 100)";
		$ref_rows = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$dims} (stat_date, dim, dkey, hits) SELECT s.date, 'referrer', LOWER({$host}), SUM({$hits}) FROM {$p}koko_analytics_referrer_stats s JOIN {$labels} l ON l.id = s.id WHERE s.date < %s GROUP BY s.date, LOWER({$host})", $cutoff ) );
	}
	// phpcs:enable

	lynbro_analytics_flush_report_cache();
	$result = array(
		'days'      => $days,
		'pages'     => $page_rows,
		'referrers' => $ref_rows,
		'cutoff'    => $cutoff,
	);
	update_option( 'lynbro_analytics_imported', array( 'koko' => $result + array( 'at' => time() ) ), false );
	return $result;
}

/**
 * Forget cached dashboard numbers (after an import).
 *
 * @return void
 */
function lynbro_analytics_flush_report_cache() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- delete our own report transients by prefix.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_lynbro\\_an\\_agg%' OR option_name LIKE '\\_transient\\_timeout\\_lynbro\\_an\\_agg%'" );
	if ( function_exists( 'wp_cache_flush_group' ) ) {
		wp_cache_flush_group( 'transient' );
	}
}

/**
 * admin-post: run the import from the Settings screen.
 *
 * @return void
 */
function lynbro_analytics_import_post() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to import statistics.', 'lynbro-web-analytics' ), 403 );
	}
	check_admin_referer( 'lynbro_analytics_import' );
	$result = lynbro_analytics_import_koko();
	$args   = is_wp_error( $result )
		? array( 'lan_import' => 'none' )
		: array(
			'lan_import' => 'done',
			'lan_days'   => $result['days'],
			'lan_pages'  => $result['pages'],
		);
	wp_safe_redirect( add_query_arg( array_merge( array( 'page' => 'lynbro-analytics-settings' ), $args ), admin_url( 'admin.php' ) ) . '#lan-import' );
	exit;
}
add_action( 'admin_post_lynbro_analytics_import', 'lynbro_analytics_import_post' );

/**
 * The "Import history" box on the Settings screen.
 *
 * @return void
 */
function lynbro_analytics_render_import() {
	$src = lynbro_analytics_koko_source();
	echo '<h2 id="lan-import">' . esc_html__( 'Import history', 'lynbro-web-analytics' ) . '</h2>';
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display of the redirect result only.
	if ( isset( $_GET['lan_import'] ) && 'done' === $_GET['lan_import'] ) {
		$n_days  = isset( $_GET['lan_days'] ) ? absint( $_GET['lan_days'] ) : 0;
		$n_pages = isset( $_GET['lan_pages'] ) ? absint( $_GET['lan_pages'] ) : 0;
		if ( $n_days || $n_pages ) {
			/* translators: 1: number of days, 2: number of page rows. */
			$msg = sprintf( __( 'Imported from Koko Analytics: days %1$s, page rows %2$s. See them under Dashboard → All time.', 'lynbro-web-analytics' ), number_format_i18n( $n_days ), number_format_i18n( $n_pages ) );
		} else {
			$msg = __( 'Nothing new to import: those days are already here.', 'lynbro-web-analytics' );
		}
		echo '<div class="notice notice-success inline"><p>' . esc_html( $msg ) . '</p></div>';
	}
	// phpcs:enable
	if ( ! $src['found'] ) {
		echo '<p class="description">' . esc_html__( 'Switching from Koko Analytics? Its daily visitors, page views, pages and referrers can be brought over here. No Koko Analytics statistics were found in this database.', 'lynbro-web-analytics' ) . '</p>';
		return;
	}
	$cutoff = lynbro_analytics_import_cutoff();
	/* translators: 1: number of days, 2: first date, 3: last date, 4: date before which days are imported. */
	echo '<p>' . esc_html( sprintf( __( 'Koko Analytics statistics found, days: %1$s (%2$s – %3$s). Days before %4$s, the first day this plugin counted, can be imported: visitors, page views, pages and referrers. Koko Analytics is only read, nothing in it changes, and importing again adds nothing twice.', 'lynbro-web-analytics' ), number_format_i18n( $src['days'] ), $src['from'], $src['to'], $cutoff ) ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="lynbro_analytics_import">';
	wp_nonce_field( 'lynbro_analytics_import' );
	submit_button( __( 'Import from Koko Analytics', 'lynbro-web-analytics' ), 'secondary', 'submit', false );
	echo '</form>';
}
