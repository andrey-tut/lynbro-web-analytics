<?php
/**
 * Funnel / goal data model + aggregate drop-off reporting.
 *
 * A funnel is an ordered list of steps. Each step matches by URL path or by a
 * custom event label. The front-end tracker fires a `step` event when a match is
 * detected; the server increments the aggregate reached-counter for that
 * (funnel, step, day). Drop-off for step i = reached(i) - reached(i+1).
 *
 * The aggregate drop-off rate is ALWAYS available (cookieless, no consent). The
 * consent-gated journey tables additionally hold the per-session ordered path,
 * stored locally; add-ons can read them via the extension hook to build a
 * per-session "who dropped where" view or to forward data to an external
 * collector.
 *
 *   Funnel = { id, name, steps: Step[] }
 *   Step   = { match: 'url'|'event', value, label }
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Get all defined funnels (sanitised), keyed by funnel id.
 *
 * @return array<string,array<string,mixed>>
 */
function lynbro_analytics_get_funnels() {
	$raw = get_option( LYNBRO_ANALYTICS_FUNNELS_OPTION, array() );
	if ( ! is_array( $raw ) ) {
		return array();
	}
	$out = array();
	foreach ( $raw as $id => $funnel ) {
		$id = sanitize_key( (string) $id );
		if ( '' === $id || ! is_array( $funnel ) ) {
			continue;
		}
		$steps = array();
		if ( ! empty( $funnel['steps'] ) && is_array( $funnel['steps'] ) ) {
			foreach ( $funnel['steps'] as $step ) {
				if ( ! is_array( $step ) ) {
					continue;
				}
				$match = isset( $step['match'] ) && 'event' === $step['match'] ? 'event' : 'url';
				$steps[] = array(
					'match' => $match,
					'value' => substr( sanitize_text_field( (string) ( $step['value'] ?? '' ) ), 0, 190 ),
					'label' => substr( sanitize_text_field( (string) ( $step['label'] ?? '' ) ), 0, 120 ),
				);
			}
		}
		if ( empty( $steps ) ) {
			continue;
		}
		$out[ $id ] = array(
			'id'    => $id,
			'name'  => substr( sanitize_text_field( (string) ( $funnel['name'] ?? $id ) ), 0, 120 ),
			'steps' => $steps,
		);
	}
	return $out;
}

/**
 * Persist the funnel definitions (after sanitising).
 *
 * @param array<string,mixed> $funnels Raw funnels array from the admin form.
 * @return void
 */
function lynbro_analytics_save_funnels( $funnels ) {
	$clean = array();
	if ( is_array( $funnels ) ) {
		foreach ( $funnels as $funnel ) {
			if ( ! is_array( $funnel ) || empty( $funnel['name'] ) ) {
				continue;
			}
			$id = sanitize_key( (string) ( $funnel['id'] ?? '' ) );
			if ( '' === $id ) {
				$id = sanitize_key( (string) $funnel['name'] );
			}
			if ( '' === $id ) {
				continue;
			}
			$steps = array();

			// Steps can arrive either as a structured array or as a "lines"
			// textarea ("match|value|label" per line, from the admin editor).
			if ( ! empty( $funnel['steps'] ) && is_array( $funnel['steps'] ) ) {
				foreach ( $funnel['steps'] as $step ) {
					if ( ! is_array( $step ) || empty( $step['value'] ) ) {
						continue;
					}
					$match   = isset( $step['match'] ) && 'event' === $step['match'] ? 'event' : 'url';
					$steps[] = array(
						'match' => $match,
						'value' => substr( sanitize_text_field( (string) $step['value'] ), 0, 190 ),
						'label' => substr( sanitize_text_field( (string) ( $step['label'] ?? $step['value'] ) ), 0, 120 ),
					);
				}
			} elseif ( isset( $funnel['lines'] ) && is_string( $funnel['lines'] ) ) {
				$lines = preg_split( '/\r\n|\r|\n/', $funnel['lines'] );
				foreach ( (array) $lines as $line ) {
					$line = trim( (string) $line );
					if ( '' === $line ) {
						continue;
					}
					$parts = array_map( 'trim', explode( '|', $line ) );
					$value = isset( $parts[1] ) ? $parts[1] : '';
					if ( '' === $value ) {
						continue;
					}
					$match   = ( isset( $parts[0] ) && 'event' === strtolower( $parts[0] ) ) ? 'event' : 'url';
					$label   = isset( $parts[2] ) && '' !== $parts[2] ? $parts[2] : $value;
					$steps[] = array(
						'match' => $match,
						'value' => substr( sanitize_text_field( $value ), 0, 190 ),
						'label' => substr( sanitize_text_field( $label ), 0, 120 ),
					);
				}
			}
			if ( empty( $steps ) ) {
				continue;
			}
			$clean[ $id ] = array(
				'id'    => $id,
				'name'  => substr( sanitize_text_field( (string) $funnel['name'] ), 0, 120 ),
				'steps' => $steps,
			);
		}
	}
	update_option( LYNBRO_ANALYTICS_FUNNELS_OPTION, $clean, false );
}

/**
 * The lightweight funnel map shipped to the tracker so it can detect step
 * matches client-side: [ funnelId => [ { match, value } ] ].
 *
 * @return array<string,array<int,array<string,string>>>
 */
function lynbro_analytics_funnels_for_js() {
	$out = array();
	foreach ( lynbro_analytics_get_funnels() as $id => $funnel ) {
		$steps = array();
		foreach ( $funnel['steps'] as $step ) {
			$steps[] = array(
				'match' => $step['match'],
				'value' => $step['value'],
			);
		}
		$out[ $id ] = $steps;
	}
	return $out;
}

/**
 * Whether a funnel id + step index is valid (used to validate beacon input).
 *
 * @param string $funnel_id Funnel id.
 * @param int    $step_idx  Step index.
 * @return bool
 */
function lynbro_analytics_funnel_step_valid( $funnel_id, $step_idx ) {
	$funnels = lynbro_analytics_get_funnels();
	if ( ! isset( $funnels[ $funnel_id ] ) ) {
		return false;
	}
	$count = count( $funnels[ $funnel_id ]['steps'] );
	return $step_idx >= 0 && $step_idx < $count;
}

/**
 * Build the aggregate drop-off report for one funnel over a window.
 *
 * @param string $funnel_id Funnel id.
 * @param int|array<string,string> $days Trailing days, or a from/to period.
 * @return array<string,mixed>|null Null if the funnel is unknown.
 */
function lynbro_analytics_funnel_report( $funnel_id, $days ) {
	global $wpdb;

	$funnels = lynbro_analytics_get_funnels();
	if ( ! isset( $funnels[ $funnel_id ] ) ) {
		return null;
	}
	$funnel = $funnels[ $funnel_id ];
	$table  = lynbro_analytics_table( 'funnel' );
	list( $from, $to ) = lynbro_analytics_range( $days );

	// Table name comes from $wpdb->prefix (lynbro_analytics_table), never user input; values are bound via prepare().
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT step_idx, SUM(reached) AS reached, SUM(time_sum) AS time_sum, SUM(time_count) AS time_count FROM {$table} WHERE funnel_id = %s AND stat_date >= %s AND stat_date <= %s GROUP BY step_idx", $funnel_id, $from, $to ) );

	$reached = array();
	$time    = array();
	foreach ( $rows as $r ) {
		$idx             = (int) $r->step_idx;
		$reached[ $idx ] = (int) $r->reached;
		$tc              = (int) $r->time_count;
		$time[ $idx ]    = $tc > 0 ? (int) round( (int) $r->time_sum / $tc ) : 0;
	}

	$steps   = array();
	$entry   = isset( $reached[0] ) ? $reached[0] : 0;
	$count   = count( $funnel['steps'] );
	$worst   = -1;
	$worst_v = -1;

	for ( $i = 0; $i < $count; $i++ ) {
		$r      = isset( $reached[ $i ] ) ? $reached[ $i ] : 0;
		$next   = isset( $reached[ $i + 1 ] ) ? $reached[ $i + 1 ] : 0;
		$drop   = ( $i < $count - 1 ) ? max( 0, $r - $next ) : 0;
		$rate   = ( $i < $count - 1 && $r > 0 ) ? (int) round( $drop / $r * 100 ) : 0;
		$conv   = $entry > 0 ? (int) round( $r / $entry * 100 ) : 0;

		if ( $i < $count - 1 && $rate > $worst_v ) {
			$worst_v = $rate;
			$worst   = $i;
		}

		$steps[] = array(
			'idx'       => $i,
			'label'     => $funnel['steps'][ $i ]['label'],
			'reached'   => $r,
			'drop'      => $drop,
			'drop_rate' => $rate,
			'conv_rate' => $conv,
			'avg_time'  => isset( $time[ $i ] ) ? $time[ $i ] : 0,
		);
	}

	return array(
		'id'         => $funnel_id,
		'name'       => $funnel['name'],
		'entries'    => $entry,
		'completed'  => isset( $reached[ $count - 1 ] ) ? $reached[ $count - 1 ] : 0,
		'worst_step' => $worst,
		'steps'      => $steps,
	);
}
