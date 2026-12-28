<?php
/**
 * Readers for the consent-gated journey tables: the list of recent sessions and
 * the ordered steps of one session (admin "Journeys" screen, WP-CLI, tests).
 *
 * Everything here reads what the collect endpoint already wrote after the
 * visitor granted the WP Consent API `statistics` category; nothing new is
 * collected. Rows older than the retention setting are purged nightly.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

// Every query is built with $wpdb->prepare(); the only interpolated tokens are
// table names from lynbro_analytics_table() ($wpdb->prefix, never user input).
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * One page of recent journey sessions, newest activity first. Only sessions
 * with at least one recorded step are listed.
 *
 * @param int $page     1-based page number.
 * @param int $per_page Rows per page (1..100).
 * @return array{rows:array<int,array<string,mixed>>,total:int,pages:int,page:int}
 */
function lynbro_analytics_journey_sessions( $page = 1, $per_page = 20 ) {
	global $wpdb;

	$per_page = max( 1, min( 100, (int) $per_page ) );
	$sessions = lynbro_analytics_table( 'sessions' );
	$events   = lynbro_analytics_table( 'events' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- admin read of our own table; table from $wpdb->prefix.
	$total = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT session_id) FROM {$events}" );
	$pages = max( 1, (int) ceil( $total / $per_page ) );
	$page  = max( 1, min( $pages, (int) $page ) );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- admin read of our own tables; values bound via prepare().
	$rows = (array) $wpdb->get_results(
		$wpdb->prepare(
			"SELECT s.id, s.first_seen, s.last_seen, s.device, s.os, s.lang, s.exit_url,
				COUNT(e.id) AS steps,
				SUM(CASE WHEN e.event_type = 'view' THEN 1 ELSE 0 END) AS views,
				MIN(e.created_at) AS started,
				MAX(e.created_at) AS ended,
				(SELECT v.url FROM {$events} v WHERE v.session_id = s.id AND v.event_type = 'view' ORDER BY v.id ASC LIMIT 1) AS entry_url,
				(SELECT x.url FROM {$events} x WHERE x.session_id = s.id ORDER BY x.id DESC LIMIT 1) AS last_url
			FROM {$sessions} s
			INNER JOIN {$events} e ON e.session_id = s.id
			GROUP BY s.id, s.first_seen, s.last_seen, s.device, s.os, s.lang, s.exit_url
			ORDER BY s.last_seen DESC, s.id DESC
			LIMIT %d OFFSET %d",
			$per_page,
			( $page - 1 ) * $per_page
		),
		ARRAY_A
	);

	$out = array();
	foreach ( $rows as $r ) {
		$started = (string) ( $r['started'] ? $r['started'] : $r['first_seen'] );
		$ended   = (string) ( $r['ended'] ? $r['ended'] : $r['last_seen'] );
		$out[]   = array(
			'id'       => (int) $r['id'],
			'started'  => $started,
			'ended'    => $ended,
			'duration' => max( 0, (int) strtotime( $ended . ' UTC' ) - (int) strtotime( $started . ' UTC' ) ),
			'steps'    => (int) $r['steps'],
			'views'    => (int) $r['views'],
			'device'   => (string) $r['device'],
			'os'       => (string) $r['os'],
			'lang'     => (string) $r['lang'],
			'entry'    => (string) $r['entry_url'],
			'exit'     => '' !== (string) $r['exit_url'] ? (string) $r['exit_url'] : (string) $r['last_url'],
		);
	}

	return array(
		'rows'  => $out,
		'total' => $total,
		'pages' => $pages,
		'page'  => $page,
	);
}

/**
 * One session with its steps in the order they happened.
 *
 * @param int $session_id Session row id.
 * @param int $limit      Max steps (1..2000).
 * @return array<string,mixed>|null Null when the session does not exist.
 */
function lynbro_analytics_journey_detail( $session_id, $limit = 500 ) {
	global $wpdb;

	$session_id = (int) $session_id;
	$limit      = max( 1, min( 2000, (int) $limit ) );
	if ( $session_id < 1 ) {
		return null;
	}
	$sessions = lynbro_analytics_table( 'sessions' );
	$events   = lynbro_analytics_table( 'events' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- admin read of our own table; id bound via prepare().
	$session = $wpdb->get_row( $wpdb->prepare( "SELECT id, first_seen, last_seen, device, os, lang, exit_url FROM {$sessions} WHERE id = %d", $session_id ), ARRAY_A );
	if ( ! $session ) {
		return null;
	}
	// Ordered by insert id: every page load starts its own sequence numbers, the
	// row id is the order the steps reached the server.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- admin read of our own table; values bound via prepare().
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, seq, event_type, url, label, val, created_at FROM {$events} WHERE session_id = %d ORDER BY id ASC LIMIT %d", $session_id, $limit ), ARRAY_A );

	$steps = array();
	$first = null;
	$last  = '';
	foreach ( $rows as $r ) {
		$ts = (int) strtotime( (string) $r['created_at'] . ' UTC' );
		if ( null === $first ) {
			$first = $ts;
		}
		$steps[] = array(
			'type'   => sanitize_key( (string) $r['event_type'] ),
			'url'    => (string) $r['url'],
			'label'  => (string) $r['label'],
			'value'  => (int) $r['val'],
			'time'   => $ts,
			'offset' => max( 0, $ts - (int) $first ),
		);
		if ( '' !== (string) $r['url'] ) {
			$last = (string) $r['url'];
		}
	}

	return array(
		'id'     => (int) $session['id'],
		'device' => (string) $session['device'],
		'os'     => (string) $session['os'],
		'lang'   => (string) $session['lang'],
		'exit'   => '' !== (string) $session['exit_url'] ? (string) $session['exit_url'] : $last,
		'steps'  => $steps,
	);
}
