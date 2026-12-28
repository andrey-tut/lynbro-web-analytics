<?php
/**
 * Page views next to the content: a "Views" column in the post and page lists,
 * a count in the admin bar on the page you are looking at, and a small widget
 * on the WordPress Dashboard. Last 30 days, from the same per-page counters as
 * the analytics dashboard. Only for users who can see the analytics dashboard;
 * nothing is added for visitors.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether to show views around wp-admin for the current user.
 *
 * @return bool
 */
function lynbro_analytics_views_enabled() {
	return (int) lynbro_analytics_get_option( 'show_views', 1 ) && current_user_can( 'manage_options' );
}

/**
 * The page key of a post, as the tracker stores it.
 *
 * @param int|WP_Post $post Post.
 * @return string Normalised path, '' when the post has no public address.
 */
function lynbro_analytics_post_path( $post ) {
	$link = get_permalink( $post );
	return $link ? lynbro_analytics_normalize_path( $link ) : '';
}

/**
 * Page views of some paths over the last 30 days, in one query.
 *
 * @param array<int,string> $paths Normalised paths.
 * @return array<string,int> path => page views (missing = 0).
 */
function lynbro_analytics_views_for_paths( $paths ) {
	global $wpdb;

	$paths = array_values( array_unique( array_filter( array_map( 'strval', (array) $paths ) ) ) );
	if ( ! $paths ) {
		return array();
	}
	$hashes = array();
	foreach ( $paths as $p ) {
		$hashes[ md5( $p ) ] = $p;
	}
	list( $from, $to ) = lynbro_analytics_range( 30 );
	$table  = lynbro_analytics_table( 'pages' );
	$holder = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table from $wpdb->prefix; one %s per hash, all bound via prepare().
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT page_hash, SUM(pageviews) AS views FROM {$table} WHERE stat_date >= %s AND stat_date <= %s AND page_hash IN ({$holder}) GROUP BY page_hash", array_merge( array( $from, $to ), array_keys( $hashes ) ) ) );

	$out = array();
	foreach ( $rows as $r ) {
		if ( isset( $hashes[ $r->page_hash ] ) ) {
			$out[ $hashes[ $r->page_hash ] ] = (int) $r->views;
		}
	}
	return $out;
}

/**
 * Add the "Views" column to every public post type's list.
 *
 * @return void
 */
function lynbro_analytics_views_columns_init() {
	if ( ! lynbro_analytics_views_enabled() ) {
		return;
	}
	foreach ( get_post_types( array( 'public' => true ), 'names' ) as $type ) {
		if ( 'attachment' === $type ) {
			continue;
		}
		add_filter( "manage_{$type}_posts_columns", 'lynbro_analytics_views_column' );
		add_action( "manage_{$type}_posts_custom_column", 'lynbro_analytics_views_cell', 10, 2 );
	}
}
add_action( 'admin_init', 'lynbro_analytics_views_columns_init' );

/**
 * Column header.
 *
 * @param array<string,string> $columns Columns.
 * @return array<string,string>
 */
function lynbro_analytics_views_column( $columns ) {
	$columns['lynbro_views'] = '<span title="' . esc_attr__( 'Page views in the last 30 days (Lynbro Web Analytics)', 'lynbro-web-analytics' ) . '">' . esc_html__( 'Views', 'lynbro-web-analytics' ) . '</span>';
	return $columns;
}

/**
 * Column cell. The first cell fetches the whole screen's numbers in one query.
 *
 * @param string $column  Column key.
 * @param int    $post_id Post ID.
 * @return void
 */
function lynbro_analytics_views_cell( $column, $post_id ) {
	static $views = null;
	if ( 'lynbro_views' !== $column ) {
		return;
	}
	if ( null === $views ) {
		global $wp_query;
		$paths = array();
		// Page lists load only ID and parent ('fields' => 'id=>parent'): go by the ID.
		foreach ( (array) ( $wp_query->posts ?? array() ) as $p ) {
			$id = is_object( $p ) ? (int) $p->ID : (int) $p;
			if ( $id && 'publish' === get_post_status( $id ) ) {
				$paths[] = lynbro_analytics_post_path( $id );
			}
		}
		$views = lynbro_analytics_views_for_paths( $paths );
	}
	if ( 'publish' !== get_post_status( $post_id ) ) {
		echo '<span aria-hidden="true">—</span>';
		return;
	}
	$path = lynbro_analytics_post_path( $post_id );
	echo esc_html( number_format_i18n( (int) ( $views[ $path ] ?? 0 ) ) );
}

/**
 * The admin bar on a public page: "Views: 123" for the last 30 days.
 *
 * @param WP_Admin_Bar $bar Admin bar.
 * @return void
 */
function lynbro_analytics_views_admin_bar( $bar ) {
	if ( is_admin() || ! lynbro_analytics_views_enabled() ) {
		return;
	}
	$path = '';
	if ( is_singular() ) {
		$path = lynbro_analytics_post_path( get_queried_object_id() );
	} elseif ( is_front_page() || is_home() ) {
		$path = lynbro_analytics_normalize_path( home_url( '/' ) );
	}
	if ( '' === $path ) {
		return;
	}
	$views = lynbro_analytics_views_for_paths( array( $path ) );
	$bar->add_node(
		array(
			'id'    => 'lynbro-analytics-views',
			/* translators: %s: number of page views. */
			'title' => esc_html( sprintf( __( 'Views: %s', 'lynbro-web-analytics' ), number_format_i18n( (int) ( $views[ $path ] ?? 0 ) ) ) ),
			'href'  => admin_url( 'admin.php?page=lynbro-analytics&range=30' ),
			'meta'  => array( 'title' => __( 'Page views of this page in the last 30 days (Lynbro Web Analytics)', 'lynbro-web-analytics' ) ),
		)
	);
}
add_action( 'admin_bar_menu', 'lynbro_analytics_views_admin_bar', 90 );

/**
 * WordPress Dashboard widget: visits today and this week, top pages.
 *
 * @return void
 */
function lynbro_analytics_dashboard_widget_init() {
	if ( ! lynbro_analytics_views_enabled() ) {
		return;
	}
	wp_add_dashboard_widget( 'lynbro_analytics_widget', __( 'Web Analytics', 'lynbro-web-analytics' ), 'lynbro_analytics_dashboard_widget' );
}
add_action( 'wp_dashboard_setup', 'lynbro_analytics_dashboard_widget_init' );

/**
 * Widget body.
 *
 * @return void
 */
function lynbro_analytics_dashboard_widget() {
	$today = lynbro_analytics_aggregate( 1 );
	$week  = lynbro_analytics_aggregate( 7 );
	$prev  = lynbro_analytics_aggregate( lynbro_analytics_previous_period( 7 ) );
	echo '<ul class="lan-widget-kpis" style="display:flex;gap:24px;margin:0 0 12px;padding:0;list-style:none">';
	echo '<li><strong style="font-size:20px;display:block">' . esc_html( number_format_i18n( (int) $today['visits'] ) ) . '</strong>' . esc_html__( 'Visits today', 'lynbro-web-analytics' ) . '</li>';
	echo '<li><strong style="font-size:20px;display:block">' . esc_html( number_format_i18n( (int) $week['visits'] ) ) . '</strong>' . esc_html__( 'Visits, 7 days', 'lynbro-web-analytics' );
	if ( function_exists( 'lynbro_analytics_delta_text' ) ) {
		$delta = lynbro_analytics_delta_text( (int) $week['visits'], (int) $prev['visits'] );
		if ( '' !== $delta ) {
			echo '<br><small>' . esc_html( $delta ) . '</small>';
		}
	}
	echo '</li></ul>';
	$pages = lynbro_analytics_top_pages( 7, 5 );
	if ( $pages ) {
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Top pages, 7 days', 'lynbro-web-analytics' ) . '</th><th style="text-align:right">' . esc_html__( 'Views', 'lynbro-web-analytics' ) . '</th></tr></thead><tbody>';
		foreach ( $pages as $p ) {
			echo '<tr><td style="word-break:break-all">' . esc_html( $p['url'] ) . '</td><td style="text-align:right">' . esc_html( number_format_i18n( $p['pageviews'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	} else {
		echo '<p>' . esc_html__( 'No page views yet. They appear here as soon as visitors arrive.', 'lynbro-web-analytics' ) . '</p>';
	}
	echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=lynbro-analytics' ) ) . '">' . esc_html__( 'Open Web Analytics', 'lynbro-web-analytics' ) . ' →</a></p>';
}
