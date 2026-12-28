<?php
/**
 * Admin dashboard: visits, referrers, devices, scroll, time-on-page, top pages,
 * funnel drop-off and form abandonment. Rendered with inline CSS/SVG — no
 * external chart CDN is loaded.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register the Analytics dashboard page under the shared "Lynbro" menu.
 *
 * Runs at the default admin_menu priority (10) so the shared 'lynbro' parent,
 * registered by the shell at priority 9, already exists.
 *
 * @return void
 */
function lynbro_analytics_admin_menu() {
	Lynbro_Admin_Menu::add(
		array(
			'slug'       => 'lynbro-analytics',
			'page_title' => __( 'Analytics', 'lynbro-web-analytics' ),
			'menu_title' => __( 'Analytics', 'lynbro-web-analytics' ),
			'capability' => 'manage_options',
			'callback'   => 'lynbro_analytics_render_dashboard',
		)
	);
}
add_action( 'admin_menu', 'lynbro_analytics_admin_menu' );

/**
 * Enqueue the small dashboard stylesheet (admin only, on our page).
 *
 * @param string $hook Current admin page hook.
 * @return void
 */
function lynbro_analytics_admin_assets( $hook ) {
	if ( false === strpos( (string) $hook, 'lynbro-analytics' ) ) {
		return;
	}
	wp_enqueue_style(
		'lynbro-analytics-admin',
		LYNBRO_ANALYTICS_URL . 'admin/dashboard.css',
		array(),
		lynbro_analytics_asset_ver( 'admin/dashboard.css' )
	);
}
add_action( 'admin_enqueue_scripts', 'lynbro_analytics_admin_assets' );

/**
 * Tabs shared by the plugin's screens: Dashboard, Journeys, Settings.
 *
 * @param string $current Current page slug.
 * @return void
 */
function lynbro_analytics_render_tabs( $current ) {
	$tabs = array(
		'lynbro-analytics'          => __( 'Dashboard', 'lynbro-web-analytics' ),
		'lynbro-analytics-journeys' => __( 'Journeys', 'lynbro-web-analytics' ),
		'lynbro-analytics-settings' => __( 'Settings', 'lynbro-web-analytics' ),
	);
	echo '<nav class="nav-tab-wrapper lan-tabs" aria-label="' . esc_attr__( 'Analytics screens', 'lynbro-web-analytics' ) . '">';
	foreach ( $tabs as $slug => $label ) {
		$active = $slug === $current;
		echo '<a class="nav-tab' . ( $active ? ' nav-tab-active' : '' ) . '" href="' . esc_url( add_query_arg( array( 'page' => $slug ), admin_url( 'admin.php' ) ) ) . '"' . ( $active ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
	}
	echo '</nav>';
}

/**
 * Resolve the selected period from the query, whitelisted.
 *
 * @return int|array<string,string> Trailing days, or a from/to period.
 */
function lynbro_analytics_selected_days() {
	// Read-only period switch; no state change, nonce not required for GET nav.
	return lynbro_analytics_parse_period( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
}

/**
 * "+12% vs previous period" under a number.
 *
 * @param int $now  This period.
 * @param int $prev The period before.
 * @return string Plain text, '' when there is nothing to compare with.
 */
function lynbro_analytics_delta_text( $now, $prev ) {
	if ( $prev <= 0 ) {
		return '';
	}
	$pct = (int) round( ( $now - $prev ) / $prev * 100 );
	/* translators: %s: signed percentage, e.g. +12% or −8%. */
	return sprintf( __( '%s vs the previous period', 'lynbro-web-analytics' ), ( $pct > 0 ? '+' : ( $pct < 0 ? '−' : '±' ) ) . abs( $pct ) . '%' );
}

/**
 * Render a tiny inline SVG sparkline/bar chart for a daily series.
 *
 * @param array<int,array<string,mixed>> $series Daily series.
 * @param string                         $key    Metric key.
 * @return string Escaped-safe SVG markup.
 */
function lynbro_analytics_render_chart( $series, $key ) {
	if ( empty( $series ) ) {
		return '<p class="lan-empty">' . esc_html__( 'No data for this period yet.', 'lynbro-web-analytics' ) . '</p>';
	}
	$max = 1;
	foreach ( $series as $row ) {
		$max = max( $max, (int) $row[ $key ] );
	}
	$w     = 600;
	$h     = 120;
	$n     = count( $series );
	$bw    = $n > 0 ? ( $w / $n ) : $w;
	$bars  = '';
	$i     = 0;
	foreach ( $series as $row ) {
		$v   = (int) $row[ $key ];
		$bh  = (int) round( ( $v / $max ) * ( $h - 20 ) );
		$x   = (int) round( $i * $bw );
		$y   = $h - $bh;
		$bw2 = (int) max( 1, round( $bw - 2 ) );
		$bars .= sprintf(
			'<rect x="%d" y="%d" width="%d" height="%d" rx="2"><title>%s: %d</title></rect>',
			$x,
			$y,
			$bw2,
			$bh,
			esc_attr( $row['date'] ),
			$v
		);
		$i++;
	}
	return '<svg class="lan-chart" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" role="img">' . $bars . '</svg>';
}

/**
 * Render a horizontal distribution bar list.
 *
 * @param array<string,int> $map   Distribution.
 * @param int               $limit Max rows.
 * @return string
 */
function lynbro_analytics_render_dist( $map, $limit = 8 ) {
	if ( empty( $map ) ) {
		return '<p class="lan-empty">' . esc_html__( 'No data.', 'lynbro-web-analytics' ) . '</p>';
	}
	$total = array_sum( $map );
	$total = $total > 0 ? $total : 1;
	$out   = '<ul class="lan-dist">';
	$i     = 0;
	foreach ( $map as $k => $v ) {
		if ( $i++ >= $limit ) {
			break;
		}
		$pct = (int) round( $v / $total * 100 );
		$out .= '<li><span class="lan-dist-k">' . esc_html( $k ) . '</span>'
			. '<span class="lan-dist-bar"><span style="width:' . esc_attr( $pct ) . '%"></span></span>'
			. '<span class="lan-dist-v">' . esc_html( number_format_i18n( $v ) ) . ' (' . esc_html( $pct ) . '%)</span></li>';
	}
	return $out . '</ul>';
}

/**
 * Visits by campaign (UTM tags of the landing page).
 *
 * @param array<string,int> $map "source|medium|campaign" => visits.
 * @return void
 */
function lynbro_analytics_render_campaigns( $map ) {
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Campaigns', 'lynbro-web-analytics' ) . '</h2>';
	if ( empty( $map ) ) {
		echo '<p class="lan-empty">' . esc_html__( 'No visits from tagged links in this period.', 'lynbro-web-analytics' ) . '</p>';
		/* translators: %s: example link with UTM tags. */
		echo '<p class="lan-note">' . sprintf( esc_html__( 'Add UTM tags to the links you share in newsletters, ads and posts, and each one shows up here: %s', 'lynbro-web-analytics' ), '<code>' . esc_html( home_url( '/?utm_source=newsletter&utm_medium=email&utm_campaign=december' ) ) . '</code>' ) . '</p>';
		echo '</div>';
		return;
	}
	echo '<p class="lan-note">' . esc_html__( 'Visits that started on a link with utm_source (or ref). Only the campaign is counted, not who clicked.', 'lynbro-web-analytics' ) . '</p>';
	echo '<table class="widefat striped"><thead><tr>'
		. '<th>' . esc_html__( 'Source', 'lynbro-web-analytics' ) . '</th>'
		. '<th>' . esc_html__( 'Medium', 'lynbro-web-analytics' ) . '</th>'
		. '<th>' . esc_html__( 'Campaign', 'lynbro-web-analytics' ) . '</th>'
		. '<th>' . esc_html__( 'Visits', 'lynbro-web-analytics' ) . '</th></tr></thead><tbody>';
	$i      = 0;
	$others = 0;
	foreach ( $map as $key => $visits ) {
		$parts = array_pad( explode( '|', (string) $key ), 3, '' );
		if ( in_array( 'other', $parts, true ) ) {
			$others += (int) $visits;
		}
		if ( $i++ >= 20 ) {
			continue;
		}
		echo '<tr><td>' . esc_html( $parts[0] ) . '</td>'
			. '<td>' . esc_html( '' !== $parts[1] ? $parts[1] : '—' ) . '</td>'
			. '<td>' . esc_html( '' !== $parts[2] ? $parts[2] : '—' ) . '</td>'
			. '<td>' . esc_html( number_format_i18n( (int) $visits ) ) . '</td></tr>';
	}
	echo '</tbody></table>';
	if ( $others > 0 ) {
		echo '<p class="lan-note">' . esc_html__( '"other": the link used a name that is not in your list, so its text was not stored.', 'lynbro-web-analytics' )
			. ' <a href="' . esc_url( admin_url( 'admin.php?page=lynbro-analytics-settings#lan-camp-names' ) ) . '">' . esc_html__( 'Add your campaign names', 'lynbro-web-analytics' ) . '</a></p>';
	}
	echo '</div>';
}

/**
 * Links to other websites and file downloads, side by side.
 *
 * @param int|array<string,string> $days Period.
 * @return void
 */
function lynbro_analytics_render_links( $days ) {
	$goals = lynbro_analytics_goals( $days );
	$out   = (array) ( $goals['by_label']['outbound'] ?? array() );
	$down  = (array) ( $goals['by_label']['download'] ?? array() );
	arsort( $out );
	arsort( $down );
	echo '<div class="lan-grid lan-grid-2">';
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Links to other websites', 'lynbro-web-analytics' ) . '</h2>';
	echo $out ? lynbro_analytics_render_dist( $out, 10 ) : '<p class="lan-empty">' . esc_html__( 'No clicks on links to other websites in this period.', 'lynbro-web-analytics' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
	echo '</div>';
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Downloads', 'lynbro-web-analytics' ) . '</h2>';
	echo $down ? lynbro_analytics_render_dist( $down, 10 ) : '<p class="lan-empty">' . esc_html__( 'No file downloads in this period (PDF, Word, Excel, ZIP, audio, video…).', 'lynbro-web-analytics' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
	echo '</div></div>';
}

/**
 * "Right now": the last 30 minutes.
 *
 * @return void
 */
function lynbro_analytics_render_live() {
	$live = lynbro_analytics_live( 30 );
	echo '<div class="lan-panel lan-live"><h2>' . esc_html__( 'Right now', 'lynbro-web-analytics' ) . ' <span class="lan-live-dot" aria-hidden="true"></span></h2>';
	/* translators: 1: page views, 2: visits, in the last 30 minutes. */
	echo '<p class="lan-live-n">' . esc_html( sprintf( __( 'Last 30 minutes: page views %1$s, visits %2$s.', 'lynbro-web-analytics' ), number_format_i18n( $live['views'] ), number_format_i18n( $live['visits'] ) ) ) . '</p>';
	if ( $live['pages'] ) {
		echo lynbro_analytics_render_dist( $live['pages'], 5 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
	}
	echo '</div>';
}

/**
 * Render the dashboard page.
 *
 * @return void
 */
function lynbro_analytics_render_dashboard() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$days  = lynbro_analytics_selected_days();
	$agg   = lynbro_analytics_aggregate( $days );
	$pages = lynbro_analytics_top_pages( $days, 15 );
	$forms = lynbro_analytics_form_abandonment( $days, 20 );

	$ranges = array(
		'1'   => __( 'Today', 'lynbro-web-analytics' ),
		'7'   => __( '7 days', 'lynbro-web-analytics' ),
		'30'  => __( '30 days', 'lynbro-web-analytics' ),
		'90'  => __( '90 days', 'lynbro-web-analytics' ),
		'365' => __( '12 months', 'lynbro-web-analytics' ),
		'all' => __( 'All time', 'lynbro-web-analytics' ),
	);
	$current = lynbro_analytics_period_args( $days );
	list( $p_from, $p_to ) = lynbro_analytics_range( $days );
	$compare = ! ( is_array( $days ) && ! empty( $days['all'] ) ) ? lynbro_analytics_aggregate( lynbro_analytics_previous_period( $days ) ) : null;

	echo '<div class="wrap lan-wrap">';
	echo '<h1>' . esc_html__( 'Lynbro Web Analytics', 'lynbro-web-analytics' ) . '</h1>';
	lynbro_analytics_render_tabs( 'lynbro-analytics' );
	echo '<p class="lan-sub">' . esc_html__( 'Privacy-first, self-hosted. Your data stays in your database.', 'lynbro-web-analytics' ) . '</p>';

	// Period switch.
	echo '<div class="lan-ranges">';
	foreach ( $ranges as $r => $label ) {
		$url = esc_url( add_query_arg( array( 'page' => 'lynbro-analytics', 'range' => $r ), admin_url( 'admin.php' ) ) );
		$cls = ( (string) $current['range'] === (string) $r ) ? ' class="lan-range lan-active"' : ' class="lan-range"';
		echo '<a' . $cls . ' href="' . $url . '">' . esc_html( $label ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $cls/$url are literal/escaped above.
	}
	echo '<form class="lan-custom" method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">'
		. '<input type="hidden" name="page" value="lynbro-analytics"><input type="hidden" name="range" value="custom">'
		. '<label><span class="screen-reader-text">' . esc_html__( 'From', 'lynbro-web-analytics' ) . '</span><input type="date" name="from" value="' . esc_attr( $p_from ) . '" max="' . esc_attr( gmdate( 'Y-m-d' ) ) . '" required></label>'
		. '<span aria-hidden="true">–</span>'
		. '<label><span class="screen-reader-text">' . esc_html__( 'To', 'lynbro-web-analytics' ) . '</span><input type="date" name="to" value="' . esc_attr( $p_to ) . '" max="' . esc_attr( gmdate( 'Y-m-d' ) ) . '" required></label>'
		. '<button type="submit" class="button' . ( 'custom' === $current['range'] ? ' button-primary' : '' ) . '">' . esc_html__( 'Show', 'lynbro-web-analytics' ) . '</button>'
		. '</form>';
	echo '<span class="lan-export">' . esc_html__( 'Download CSV:', 'lynbro-web-analytics' );
	foreach ( lynbro_analytics_export_kinds() as $kind => $label ) {
		echo ' <a href="' . esc_url( lynbro_analytics_export_url( $kind, $days ) ) . '">' . esc_html( $label ) . '</a>';
	}
	echo '</span>';
	echo '</div>';
	/* translators: 1: first date, 2: last date of the period shown. */
	echo '<p class="lan-period">' . esc_html( sprintf( __( 'Showing %1$s – %2$s (UTC days).', 'lynbro-web-analytics' ), date_i18n( get_option( 'date_format' ), strtotime( $p_from . ' 12:00:00 UTC' ) ), date_i18n( get_option( 'date_format' ), strtotime( $p_to . ' 12:00:00 UTC' ) ) ) ) . '</p>';

	// KPI cards.
	$avg_active = $agg['active_avg'];
	$mins       = floor( $avg_active / 60 );
	$secs       = $avg_active % 60;
	echo '<div class="lan-cards">';
	lynbro_analytics_kpi( __( 'Visits', 'lynbro-web-analytics' ), number_format_i18n( $agg['visits'] ), __( 'Page views that start a visit: no referrer, or a link from another website.', 'lynbro-web-analytics' ), $compare ? lynbro_analytics_delta_text( (int) $agg['visits'], (int) $compare['visits'] ) : '', $compare ? (int) $agg['visits'] <=> (int) $compare['visits'] : 0 );
	lynbro_analytics_kpi( __( 'Pageviews', 'lynbro-web-analytics' ), number_format_i18n( $agg['pageviews'] ), __( 'Every page opened in a browser that ran the tracker, bots not included.', 'lynbro-web-analytics' ), $compare ? lynbro_analytics_delta_text( (int) $agg['pageviews'], (int) $compare['pageviews'] ) : '', $compare ? (int) $agg['pageviews'] <=> (int) $compare['pageviews'] : 0 );
	lynbro_analytics_kpi( __( 'Sessions', 'lynbro-web-analytics' ), number_format_i18n( $agg['sessions'] ), __( 'Counted without cookies, so a session is the same as a visit.', 'lynbro-web-analytics' ) );
	lynbro_analytics_kpi( __( 'Avg. scroll depth', 'lynbro-web-analytics' ), $agg['scroll_avg'] . '%', __( 'How far down the page readers got, on average, in quarters of the page.', 'lynbro-web-analytics' ) );
	lynbro_analytics_kpi( __( 'Avg. time on page', 'lynbro-web-analytics' ), sprintf( '%dm %02ds', $mins, $secs ), __( 'Time the tab was visible and in front, not time it stayed open.', 'lynbro-web-analytics' ) );
	lynbro_analytics_kpi( __( 'Bots filtered', 'lynbro-web-analytics' ), number_format_i18n( (int) ( $agg['bots'] ?? 0 ) ), __( 'Page views from crawlers, automated browsers and referrer spam that were not counted.', 'lynbro-web-analytics' ) );
	echo '</div>';

	lynbro_analytics_render_live();

	lynbro_analytics_render_lead_funnel( $days, (int) $agg['visits'] );

	// Visits chart.
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Visits over time', 'lynbro-web-analytics' ) . '</h2>';
	echo lynbro_analytics_render_chart( $agg['series'], 'visits' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG built from escaped ints in helper.
	echo '</div>';

	lynbro_analytics_render_how_we_count();

	// Distributions.
	echo '<div class="lan-grid">';
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Top referrers', 'lynbro-web-analytics' ) . '</h2>' . lynbro_analytics_render_dist( $agg['referrer'] ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Devices', 'lynbro-web-analytics' ) . '</h2>' . lynbro_analytics_render_dist( $agg['device'] ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Operating systems', 'lynbro-web-analytics' ) . '</h2>' . lynbro_analytics_render_dist( $agg['os'] ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Languages', 'lynbro-web-analytics' ) . '</h2>' . lynbro_analytics_render_dist( $agg['lang'] ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
	$countries = array();
	foreach ( (array) ( $agg['country'] ?? array() ) as $code => $n ) {
		$countries[ strtoupper( (string) $code ) ] = $n;
	}
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Countries', 'lynbro-web-analytics' ) . '</h2>';
	if ( $countries ) {
		echo lynbro_analytics_render_dist( $countries ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
	} else {
		echo '<p class="lan-empty">' . esc_html__( 'No country yet.', 'lynbro-web-analytics' ) . '</p>';
		echo '<p class="lan-note">' . esc_html__( 'Shown when your host or proxy tells the site the visitor\'s country, as Cloudflare does with its free "IP geolocation" setting. No GeoIP database and no IP address are used.', 'lynbro-web-analytics' ) . '</p>';
	}
	echo '</div>';
	echo '</div>';

	lynbro_analytics_render_campaigns( $agg['campaign'] ?? array() );
	lynbro_analytics_render_links( $days );

	// Top pages.
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Top pages', 'lynbro-web-analytics' ) . '</h2>';
	if ( empty( $pages ) ) {
		echo '<p class="lan-empty">' . esc_html__( 'No data for this period yet.', 'lynbro-web-analytics' ) . '</p>';
	} else {
		echo '<table class="widefat striped"><thead><tr>'
			. '<th>' . esc_html__( 'Page', 'lynbro-web-analytics' ) . '</th>'
			. '<th>' . esc_html__( 'Pageviews', 'lynbro-web-analytics' ) . '</th>'
			. '<th>' . esc_html__( 'Avg. scroll', 'lynbro-web-analytics' ) . '</th>'
			. '<th>' . esc_html__( 'Avg. time', 'lynbro-web-analytics' ) . '</th>'
			. '<th>' . esc_html__( 'Clicks', 'lynbro-web-analytics' ) . '</th></tr></thead><tbody>';
		foreach ( $pages as $p ) {
			echo '<tr><td>' . esc_html( $p['url'] ) . '</td>'
				. '<td>' . esc_html( number_format_i18n( $p['pageviews'] ) ) . '</td>'
				. '<td>' . esc_html( $p['scroll_avg'] ) . '%</td>'
				. '<td>' . esc_html( sprintf( '%dm %02ds', floor( $p['active_avg'] / 60 ), $p['active_avg'] % 60 ) ) . '</td>'
				. '<td>' . esc_html( number_format_i18n( $p['clicks'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
	echo '</div>';

	// Funnels (aggregate drop-off, always available).
	lynbro_analytics_render_funnels( $days );

	// Form abandonment.
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Form-field abandonment', 'lynbro-web-analytics' ) . '</h2>';
	echo '<p class="lan-note">' . esc_html__( 'Aggregated focus/abandon counts only. Field values are never collected.', 'lynbro-web-analytics' ) . '</p>';
	if ( empty( $forms ) ) {
		echo '<p class="lan-empty">' . esc_html__( 'No form interactions recorded yet.', 'lynbro-web-analytics' ) . '</p>';
	} else {
		echo '<table class="widefat striped"><thead><tr>'
			. '<th>' . esc_html__( 'Form', 'lynbro-web-analytics' ) . '</th>'
			. '<th>' . esc_html__( 'Field', 'lynbro-web-analytics' ) . '</th>'
			. '<th>' . esc_html__( 'Focused', 'lynbro-web-analytics' ) . '</th>'
			. '<th>' . esc_html__( 'Abandoned', 'lynbro-web-analytics' ) . '</th>'
			. '<th>' . esc_html__( 'Abandon rate', 'lynbro-web-analytics' ) . '</th></tr></thead><tbody>';
		foreach ( $forms as $f ) {
			echo '<tr><td>' . esc_html( $f['form'] ) . '</td>'
				. '<td>' . esc_html( $f['field'] ) . '</td>'
				. '<td>' . esc_html( number_format_i18n( $f['focused'] ) ) . '</td>'
				. '<td>' . esc_html( number_format_i18n( $f['abandon'] ) ) . '</td>'
				. '<td>' . esc_html( $f['rate'] ) . '%</td></tr>';
		}
		echo '</tbody></table>';
	}
	echo '</div>';

	echo '</div>'; // .wrap
}

/**
 * The lead funnel: visits → CTA clicks → form starts → submissions, then the
 * CTA placements and the phone/mail links that were clicked.
 *
 * @param int $days   Period.
 * @param int $visits Visits in the period.
 * @return void
 */
function lynbro_analytics_render_lead_funnel( $days, $visits ) {
	$goals = lynbro_analytics_goals( $days );
	$t     = $goals['totals'];
	$steps = array(
		__( 'Visits', 'lynbro-web-analytics' )              => $visits,
		__( 'Call-to-action clicks', 'lynbro-web-analytics' ) => (int) ( $t['cta'] ?? 0 ),
		__( 'Forms started', 'lynbro-web-analytics' )        => (int) ( $t['form_start'] ?? 0 ),
		__( 'Forms sent', 'lynbro-web-analytics' )           => (int) ( $t['form_submit'] ?? 0 ),
	);
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Lead funnel', 'lynbro-web-analytics' ) . '</h2>';
	echo '<table class="widefat striped lan-leads"><tbody>';
	foreach ( $steps as $label => $n ) {
		$pct = $visits > 0 ? round( $n / $visits * 100, 1 ) : 0;
		echo '<tr><td>' . esc_html( $label ) . '</td><td>' . esc_html( number_format_i18n( $n ) ) . '</td><td>' . esc_html( number_format_i18n( $pct, 1 ) ) . '%</td></tr>';
	}
	echo '<tr><td>' . esc_html__( 'Phone and e-mail links clicked', 'lynbro-web-analytics' ) . '</td><td>' . esc_html( number_format_i18n( (int) ( $t['contact'] ?? 0 ) ) ) . '</td><td></td></tr>';
	if ( ! empty( $t['booking_open'] ) ) {
		echo '<tr><td>' . esc_html__( 'Booking window opened', 'lynbro-web-analytics' ) . '</td><td>' . esc_html( number_format_i18n( (int) $t['booking_open'] ) ) . '</td><td>' . esc_html( number_format_i18n( $visits > 0 ? round( (int) $t['booking_open'] / $visits * 100, 1 ) : 0, 1 ) ) . '%</td></tr>';
	}
	if ( ! empty( $t['booking_booked'] ) ) {
		echo '<tr><td>' . esc_html__( 'Bookings made', 'lynbro-web-analytics' ) . '</td><td>' . esc_html( number_format_i18n( (int) $t['booking_booked'] ) ) . '</td><td>' . esc_html( number_format_i18n( $visits > 0 ? round( (int) $t['booking_booked'] / $visits * 100, 1 ) : 0, 1 ) ) . '%</td></tr>';
	}
	if ( ! empty( $t['form_held'] ) ) {
		echo '<tr><td>' . esc_html__( 'Forms held for review (possible spam)', 'lynbro-web-analytics' ) . '</td><td>' . esc_html( number_format_i18n( (int) $t['form_held'] ) ) . '</td><td></td></tr>';
	}
	echo '</tbody></table>';
	if ( ! empty( $goals['by_label']['cta'] ) ) {
		echo '<h3>' . esc_html__( 'Call-to-action clicks by placement', 'lynbro-web-analytics' ) . '</h3>';
		$by_place = array();
		foreach ( $goals['by_label']['cta'] as $label => $n ) {
			// Stored as "placement|target"; shown as "placement → target".
			$by_place[ str_replace( '|', ' → ', (string) $label ) ] = $n;
		}
		echo lynbro_analytics_render_dist( $by_place ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
	}
	// Goals other plugins report through window.lynbroAnalytics.goal(), e.g.
	// booking_close with the outcome first: "booked|95" → "booking_close → booked".
	$other = array();
	foreach ( $goals['by_label'] as $goal => $labels ) {
		if ( in_array( $goal, array( 'cta', 'contact', 'form_start', 'form_submit', 'form_held', 'booking_open', 'booking_booked', 'outbound', 'download' ), true ) ) {
			continue;
		}
		foreach ( $labels as $label => $n ) {
			$key           = $goal . ' → ' . strtok( (string) $label, '|' );
			$other[ $key ] = ( $other[ $key ] ?? 0 ) + (int) $n;
		}
	}
	if ( $other ) {
		arsort( $other );
		echo '<h3>' . esc_html__( 'Other goals', 'lynbro-web-analytics' ) . '</h3>';
		echo lynbro_analytics_render_dist( $other ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in helper.
	}
	echo '</div>';
}

/**
 * Render a single KPI card.
 *
 * @param string $label Label.
 * @param string $value Pre-formatted value.
 * @param string $help  One line on what the number means.
 * @param string $delta Comparison with the previous period ('' for none).
 * @param int    $trend 1 up, -1 down, 0 flat (colours the comparison).
 * @return void
 */
function lynbro_analytics_kpi( $label, $value, $help = '', $delta = '', $trend = 0 ) {
	$dir = $trend > 0 ? ' lan-up' : ( $trend < 0 ? ' lan-down' : '' );
	echo '<div class="lan-card"><div class="lan-card-v">' . esc_html( $value ) . '</div>'
		. '<div class="lan-card-l">' . esc_html( $label ) . '</div>'
		. ( '' !== $delta ? '<div class="lan-card-d' . esc_attr( $dir ) . '">' . esc_html( $delta ) . '</div>' : '' )
		. ( '' !== $help ? '<div class="lan-card-h">' . esc_html( $help ) . '</div>' : '' )
		. '</div>';
}

/**
 * "How we count": the definitions behind the numbers, folded by default.
 *
 * @return void
 */
function lynbro_analytics_render_how_we_count() {
	$items = array(
		__( 'A page view is counted when a page opens in a browser that runs JavaScript. Visitors who block scripts, and crawlers that only download the HTML, are not seen at all.', 'lynbro-web-analytics' ),
		__( 'A visit starts with a page view that has no referrer (typed address, bookmark, app) or a referrer from another website. Moving between pages of this site does not start a new visit.', 'lynbro-web-analytics' ),
		__( 'The counter stores nothing on the visitor\'s device, so a visitor who comes back later, or opens the site in two browsers, is counted again. There is no "unique visitors" number for that reason.', 'lynbro-web-analytics' ),
		__( 'Crawlers, headless and automated browsers, HTTP libraries and known referrer-spam sites are filtered on the server and only shown as "Bots filtered". Logged-in users of the roles chosen in Settings are not counted.', 'lynbro-web-analytics' ),
		__( 'Why other tools show other numbers: Google Analytics needs consent and a cookie, so it misses everyone who declines and counts returning visitors as one user; server logs count every request, bots included. Expect this dashboard to sit between the two.', 'lynbro-web-analytics' ),
	);
	echo '<details class="lan-panel lan-how"><summary>' . esc_html__( 'How we count', 'lynbro-web-analytics' ) . '</summary><ul>';
	foreach ( $items as $item ) {
		echo '<li>' . esc_html( $item ) . '</li>';
	}
	echo '</ul></details>';
}

/**
 * Render the funnel drop-off panels.
 *
 * @param int $days Period.
 * @return void
 */
function lynbro_analytics_render_funnels( $days ) {
	$funnels = lynbro_analytics_get_funnels();
	echo '<div class="lan-panel"><h2>' . esc_html__( 'Funnels & drop-off', 'lynbro-web-analytics' ) . '</h2>';

	if ( empty( $funnels ) ) {
		$url = esc_url( add_query_arg( array( 'page' => 'lynbro-analytics-settings' ), admin_url( 'admin.php' ) ) );
		echo '<p class="lan-empty">' . esc_html__( 'No funnels defined yet.', 'lynbro-web-analytics' )
			. ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Create one in Settings →', 'lynbro-web-analytics' ) . '</a></p>';
		echo '</div>';
		return;
	}

	foreach ( $funnels as $id => $funnel ) {
		$report = lynbro_analytics_funnel_report( $id, $days );
		if ( ! $report ) {
			continue;
		}
		echo '<div class="lan-funnel"><h3>' . esc_html( $report['name'] ) . '</h3>';
		echo '<p class="lan-note">'
			. esc_html(
				sprintf(
					/* translators: 1: entries count, 2: completed count. */
					__( '%1$s entered, %2$s completed.', 'lynbro-web-analytics' ),
					number_format_i18n( $report['entries'] ),
					number_format_i18n( $report['completed'] )
				)
			) . '</p>';
		echo '<ul class="lan-steps">';
		foreach ( $report['steps'] as $step ) {
			$worst = ( $step['idx'] === $report['worst_step'] && $step['drop'] > 0 ) ? ' lan-worst' : '';
			echo '<li class="lan-step' . esc_attr( $worst ) . '">';
			echo '<span class="lan-step-label">' . esc_html( $step['label'] ) . '</span>';
			echo '<span class="lan-step-bar"><span style="width:' . esc_attr( $step['conv_rate'] ) . '%"></span></span>';
			echo '<span class="lan-step-meta">'
				. esc_html( number_format_i18n( $step['reached'] ) ) . ' · '
				. esc_html( $step['conv_rate'] ) . '%';
			if ( $step['drop'] > 0 ) {
				echo ' · <span class="lan-drop">-' . esc_html( $step['drop_rate'] ) . '% '
					. esc_html__( 'drop', 'lynbro-web-analytics' ) . '</span>';
			}
			echo '</span></li>';
		}
		echo '</ul>';
		echo '<p class="lan-note"><a href="' . esc_url( add_query_arg( array( 'page' => 'lynbro-analytics-journeys' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'See the visits behind these numbers step by step under Journeys (visitors who allowed statistics).', 'lynbro-web-analytics' ) . '</a></p>';
		echo '</div>';
	}
	echo '</div>';
}
