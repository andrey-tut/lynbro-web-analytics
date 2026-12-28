<?php
/**
 * Scheduled maintenance: nightly purge of raw journey data past retention, and
 * trimming of stale sessions. Keeps the consent-gated tables sane in volume.
 *
 * The aggregate tables are never purged here (they are compact daily rows);
 * retention only applies to the raw per-session journey events/sessions.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cron hook name for the nightly purge.
 */
if ( ! defined( 'LYNBRO_ANALYTICS_PURGE_HOOK' ) ) {
	define( 'LYNBRO_ANALYTICS_PURGE_HOOK', 'lynbro_analytics_purge_event' );
}

/**
 * Schedule the daily purge if not already scheduled.
 *
 * @return void
 */
function lynbro_analytics_cron_schedule() {
	if ( ! wp_next_scheduled( LYNBRO_ANALYTICS_PURGE_HOOK ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', LYNBRO_ANALYTICS_PURGE_HOOK );
	}
}
add_action( 'init', 'lynbro_analytics_cron_schedule' );

/**
 * Clear our scheduled events (deactivation).
 *
 * @return void
 */
function lynbro_analytics_cron_clear() {
	$timestamp = wp_next_scheduled( LYNBRO_ANALYTICS_PURGE_HOOK );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, LYNBRO_ANALYTICS_PURGE_HOOK );
	}
	wp_clear_scheduled_hook( LYNBRO_ANALYTICS_PURGE_HOOK );
}

/**
 * Purge raw journey events + sessions older than the configured retention.
 *
 * @return void
 */
function lynbro_analytics_cron_purge() {
	global $wpdb;

	$retention = (int) lynbro_analytics_get_option( 'retention_days', 30 );
	$retention = max( 1, min( 365, $retention ) );
	$cutoff    = gmdate( 'Y-m-d H:i:s', time() - $retention * DAY_IN_SECONDS );

	$events   = lynbro_analytics_table( 'events' );
	$sessions = lynbro_analytics_table( 'sessions' );

	// Delete old events first, then sessions with no remaining recent activity.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- scheduled retention purge; table from $wpdb->prefix; cutoff bound via prepare().
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$events} WHERE created_at < %s", $cutoff ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- scheduled retention purge; table from $wpdb->prefix; cutoff bound via prepare().
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$sessions} WHERE last_seen < %s", $cutoff ) );

	if ( function_exists( 'lynbro_analytics_rl_cleanup' ) ) {
		lynbro_analytics_rl_cleanup();
	}
}
add_action( LYNBRO_ANALYTICS_PURGE_HOOK, 'lynbro_analytics_cron_purge' );
