<?php
/**
 * Admin "Journeys" screen: recent consent-gated sessions → the ordered steps of
 * one session with time, page and the exit page.
 *
 * Read-only. Capability-checked (manage_options), every value escaped on
 * output, paginated. Only sessions of visitors who granted the WP Consent API
 * `statistics` category exist in these tables.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register the Journeys page (an inner page, reached by the tabs).
 *
 * @return void
 */
function lynbro_analytics_journeys_menu() {
	Lynbro_Admin_Menu::add(
		array(
			'slug'       => 'lynbro-analytics-journeys',
			'page_title' => __( 'Analytics Journeys', 'lynbro-web-analytics' ),
			'menu_title' => __( 'Journeys', 'lynbro-web-analytics' ),
			'capability' => 'manage_options',
			'callback'   => 'lynbro_analytics_render_journeys',
			'hidden'     => true,
		)
	);
}
add_action( 'admin_menu', 'lynbro_analytics_journeys_menu' );

/**
 * A readable label for a journey step type.
 *
 * @param string $type Stored event type.
 * @return string
 */
function lynbro_analytics_step_label( $type ) {
	$labels = array(
		'view'    => __( 'Opened page', 'lynbro-web-analytics' ),
		'click'   => __( 'Click', 'lynbro-web-analytics' ),
		'section' => __( 'Saw section', 'lynbro-web-analytics' ),
		'step'    => __( 'Funnel step', 'lynbro-web-analytics' ),
		'form'    => __( 'Form', 'lynbro-web-analytics' ),
		'exit'    => __( 'Left page', 'lynbro-web-analytics' ),
	);
	return isset( $labels[ $type ] ) ? $labels[ $type ] : $type;
}

/**
 * Format a duration in seconds as "1m 05s".
 *
 * @param int $seconds Seconds.
 * @return string
 */
function lynbro_analytics_duration( $seconds ) {
	$seconds = max( 0, (int) $seconds );
	if ( $seconds >= HOUR_IN_SECONDS ) {
		/* translators: 1: hours, 2: minutes. */
		return sprintf( __( '%1$dh %2$02dm', 'lynbro-web-analytics' ), floor( $seconds / HOUR_IN_SECONDS ), floor( ( $seconds % HOUR_IN_SECONDS ) / 60 ) );
	}
	/* translators: 1: minutes, 2: seconds. */
	return sprintf( __( '%1$dm %2$02ds', 'lynbro-web-analytics' ), floor( $seconds / 60 ), $seconds % 60 );
}

/**
 * A GMT "Y-m-d H:i:s" (or timestamp) shown in the site's time zone.
 *
 * @param string|int $gmt   GMT datetime or Unix timestamp.
 * @param string     $style 'datetime' or 'time'.
 * @return string
 */
function lynbro_analytics_local_time( $gmt, $style = 'datetime' ) {
	$ts = is_int( $gmt ) ? $gmt : (int) strtotime( (string) $gmt . ' UTC' );
	if ( $ts <= 0 ) {
		return '';
	}
	$fmt = 'time' === $style ? (string) get_option( 'time_format', 'H:i' ) : (string) get_option( 'date_format', 'Y-m-d' ) . ' ' . (string) get_option( 'time_format', 'H:i' );
	return (string) wp_date( $fmt, $ts );
}

/**
 * Render the Journeys screen (list or one session).
 *
 * @return void
 */
function lynbro_analytics_render_journeys() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// Read-only navigation (which session, which page of the list): no state change, no nonce needed.
	$session = isset( $_GET['session'] ) ? absint( $_GET['session'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

	echo '<div class="wrap lan-wrap">';
	echo '<h1>' . esc_html__( 'Lynbro Web Analytics', 'lynbro-web-analytics' ) . '</h1>';
	lynbro_analytics_render_tabs( 'lynbro-analytics-journeys' );

	if ( $session > 0 ) {
		lynbro_analytics_render_journey_detail( $session, $paged );
	} else {
		lynbro_analytics_render_journey_list( $paged );
	}
	echo '</div>';
}

/**
 * The list of recent sessions.
 *
 * @param int $paged Page number.
 * @return void
 */
function lynbro_analytics_render_journey_list( $paged ) {
	$data = lynbro_analytics_journey_sessions( $paged, 20 );

	echo '<p class="lan-sub">' . esc_html__( 'The order in which visitors moved through the site, one visit per row. Recorded only for visitors who allowed statistics in your consent banner, and deleted after the retention period.', 'lynbro-web-analytics' ) . '</p>';

	if ( empty( $data['rows'] ) ) {
		echo '<div class="lan-panel"><p class="lan-empty">' . esc_html__( 'No journeys yet.', 'lynbro-web-analytics' ) . '</p>';
		if ( ! lynbro_analytics_journey_enabled() ) {
			echo '<p>' . esc_html__( 'The per-session journey is switched off in Settings.', 'lynbro-web-analytics' ) . '</p>';
		} elseif ( ! lynbro_analytics_wpca_available() ) {
			echo '<p>' . esc_html__( 'Journeys need a consent banner that supports the WP Consent API (for example Lynbro Cookie Consent): a journey is only recorded after the visitor allows statistics.', 'lynbro-web-analytics' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'A journey appears here after a visitor allows statistics in your consent banner and opens a page.', 'lynbro-web-analytics' ) . '</p>';
		}
		echo '</div>';
		return;
	}

	echo '<div class="lan-panel">';
	echo '<p class="lan-note">' . esc_html(
		sprintf(
			/* translators: %s: number of visits. */
			_n( '%s visit with a recorded journey.', '%s visits with a recorded journey.', $data['total'], 'lynbro-web-analytics' ),
			number_format_i18n( $data['total'] )
		)
	) . '</p>';

	$cols = array(
		'started' => __( 'Started', 'lynbro-web-analytics' ),
		'entry'   => __( 'Entry page', 'lynbro-web-analytics' ),
		'exit'    => __( 'Exit page', 'lynbro-web-analytics' ),
		'views'   => __( 'Pages', 'lynbro-web-analytics' ),
		'steps'   => __( 'Steps', 'lynbro-web-analytics' ),
		'time'    => __( 'Duration', 'lynbro-web-analytics' ),
		'device'  => __( 'Device', 'lynbro-web-analytics' ),
	);
	echo '<table class="widefat striped lan-table lynbro-cardify"><thead><tr>';
	foreach ( $cols as $label ) {
		echo '<th scope="col">' . esc_html( $label ) . '</th>';
	}
	echo '</tr></thead><tbody>';
	foreach ( $data['rows'] as $r ) {
		$url = add_query_arg(
			array(
				'page'    => 'lynbro-analytics-journeys',
				'session' => $r['id'],
				'paged'   => $data['page'],
			),
			admin_url( 'admin.php' )
		);
		echo '<tr>';
		echo '<td data-label="' . esc_attr( $cols['started'] ) . '"><a href="' . esc_url( $url ) . '">' . esc_html( lynbro_analytics_local_time( $r['started'] ) ) . '</a></td>';
		echo '<td data-label="' . esc_attr( $cols['entry'] ) . '" class="lan-url">' . esc_html( '' !== $r['entry'] ? $r['entry'] : '—' ) . '</td>';
		echo '<td data-label="' . esc_attr( $cols['exit'] ) . '" class="lan-url">' . esc_html( '' !== $r['exit'] ? $r['exit'] : '—' ) . '</td>';
		echo '<td data-label="' . esc_attr( $cols['views'] ) . '">' . esc_html( number_format_i18n( $r['views'] ) ) . '</td>';
		echo '<td data-label="' . esc_attr( $cols['steps'] ) . '">' . esc_html( number_format_i18n( $r['steps'] ) ) . '</td>';
		echo '<td data-label="' . esc_attr( $cols['time'] ) . '">' . esc_html( lynbro_analytics_duration( $r['duration'] ) ) . '</td>';
		echo '<td data-label="' . esc_attr( $cols['device'] ) . '">' . esc_html( trim( $r['device'] . ' · ' . $r['os'], ' ·' ) ) . '</td>';
		echo '</tr>';
	}
	echo '</tbody></table>';

	if ( $data['pages'] > 1 ) {
		$links = paginate_links(
			array(
				'base'      => add_query_arg( array( 'page' => 'lynbro-analytics-journeys', 'paged' => '%#%' ), admin_url( 'admin.php' ) ),
				'format'    => '',
				'current'   => $data['page'],
				'total'     => $data['pages'],
				'prev_text' => __( '« Newer', 'lynbro-web-analytics' ),
				'next_text' => __( 'Older »', 'lynbro-web-analytics' ),
			)
		);
		echo '<nav class="lan-pager" aria-label="' . esc_attr__( 'Journey pages', 'lynbro-web-analytics' ) . '">' . wp_kses_post( (string) $links ) . '</nav>';
	}
	echo '</div>';
}

/**
 * The ordered steps of one session.
 *
 * @param int $session_id Session id.
 * @param int $paged      List page to return to.
 * @return void
 */
function lynbro_analytics_render_journey_detail( $session_id, $paged ) {
	$back = add_query_arg( array( 'page' => 'lynbro-analytics-journeys', 'paged' => $paged ), admin_url( 'admin.php' ) );
	echo '<p><a href="' . esc_url( $back ) . '">' . esc_html__( '← All journeys', 'lynbro-web-analytics' ) . '</a></p>';

	$d = lynbro_analytics_journey_detail( $session_id );
	if ( ! $d || empty( $d['steps'] ) ) {
		echo '<div class="lan-panel"><p class="lan-empty">' . esc_html__( 'This journey no longer exists (it may have been deleted after the retention period).', 'lynbro-web-analytics' ) . '</p></div>';
		return;
	}

	$first = $d['steps'][0]['time'];
	$last  = $d['steps'][ count( $d['steps'] ) - 1 ]['time'];
	$views = count(
		array_filter(
			$d['steps'],
			static function ( $s ) {
				return 'view' === $s['type'];
			}
		)
	);

	echo '<div class="lan-cards">';
	lynbro_analytics_kpi( __( 'Started', 'lynbro-web-analytics' ), lynbro_analytics_local_time( $first ) );
	lynbro_analytics_kpi( __( 'Duration', 'lynbro-web-analytics' ), lynbro_analytics_duration( $last - $first ) );
	lynbro_analytics_kpi( __( 'Pages', 'lynbro-web-analytics' ), number_format_i18n( $views ) );
	lynbro_analytics_kpi( __( 'Exit page', 'lynbro-web-analytics' ), '' !== $d['exit'] ? $d['exit'] : '—' );
	echo '</div>';

	echo '<div class="lan-panel"><h2>' . esc_html__( 'Steps in order', 'lynbro-web-analytics' ) . '</h2>';
	echo '<p class="lan-note">' . esc_html( trim( $d['device'] . ' · ' . $d['os'] . ' · ' . $d['lang'], ' ·' ) ) . '</p>';
	echo '<ol class="lan-journey">';
	foreach ( $d['steps'] as $s ) {
		$detail = $s['label'];
		if ( 'exit' === $s['type'] ) {
			/* translators: %d: scroll depth in percent. */
			$detail = sprintf( __( 'scrolled %d%%', 'lynbro-web-analytics' ), max( 0, $s['value'] ) );
		}
		echo '<li class="lan-jstep lan-jstep-' . esc_attr( $s['type'] ) . '">';
		echo '<span class="lan-jtime">' . esc_html( lynbro_analytics_local_time( $s['time'], 'time' ) ) . ' <span class="lan-joff">+' . esc_html( lynbro_analytics_duration( $s['offset'] ) ) . '</span></span>';
		echo '<span class="lan-jwhat">' . esc_html( lynbro_analytics_step_label( $s['type'] ) ) . '</span>';
		echo '<span class="lan-jpage">' . esc_html( $s['url'] ) . '</span>';
		if ( '' !== (string) $detail ) {
			echo '<span class="lan-jlabel">' . esc_html( $detail ) . '</span>';
		}
		echo '</li>';
	}
	echo '</ol>';
	echo '<p class="lan-note"><strong>' . esc_html__( 'Exit page:', 'lynbro-web-analytics' ) . '</strong> ' . esc_html( '' !== $d['exit'] ? $d['exit'] : '—' ) . '</p>';
	echo '</div>';
}
