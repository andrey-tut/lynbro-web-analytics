<?php
/**
 * Fired when the plugin is uninstalled. Removes all plugin-owned data.
 *
 * All analytics data lives in this plugin's own tables; nothing ever left the
 * site. With "Delete statistics with the plugin" ticked in Settings, uninstall
 * drops every table, deletes options + the rate-limit/session salt and clears
 * the scheduled purge cron; without it only the cron goes and the data stays.
 *
 * @package LynbroAnalytics
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Statistics are only removed when the owner asked for it in Settings ("Delete
// statistics with the plugin"). Otherwise only the scheduled purge goes.
$lynbro_analytics_settings = get_option( 'lynbro_analytics_options', array() );
if ( empty( $lynbro_analytics_settings['delete_data'] ) ) {
	wp_clear_scheduled_hook( 'lynbro_analytics_purge_event' );
	wp_clear_scheduled_hook( 'lynbro_analytics_weekly_report' );
	return;
}

// Options.
delete_option( 'lynbro_analytics_version' );
delete_option( 'lynbro_analytics_options' );
delete_option( 'lynbro_analytics_funnels' );
delete_option( 'lynbro_analytics_db_version' );
delete_option( 'lynbro_analytics_salt' );

// Drop every custom table.
$lynbro_analytics_tables = array(
	$wpdb->prefix . 'lynbro_analytics_daily',
	$wpdb->prefix . 'lynbro_analytics_pages',
	$wpdb->prefix . 'lynbro_analytics_funnel',
	$wpdb->prefix . 'lynbro_analytics_forms',
	$wpdb->prefix . 'lynbro_analytics_goals',
	$wpdb->prefix . 'lynbro_analytics_sessions',
	$wpdb->prefix . 'lynbro_analytics_events',
	$wpdb->prefix . 'lynbro_analytics_dims',
	$wpdb->prefix . 'lynbro_analytics_live',
);
foreach ( $lynbro_analytics_tables as $lynbro_analytics_table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$lynbro_analytics_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- one-time uninstall cleanup; table name from $wpdb->prefix.
}

// Clear scheduled events.
$lynbro_analytics_timestamp = wp_next_scheduled( 'lynbro_analytics_purge_event' );
if ( $lynbro_analytics_timestamp ) {
	wp_unschedule_event( $lynbro_analytics_timestamp, 'lynbro_analytics_purge_event' );
}
wp_clear_scheduled_hook( 'lynbro_analytics_purge_event' );
wp_clear_scheduled_hook( 'lynbro_analytics_weekly_report' );

// Clean up our rate-limit transients (best effort; they also expire on their own).
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_lynbro_an_%' OR option_name LIKE '_transient_timeout_lynbro_an_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- one-time uninstall cleanup; LIKE on prefixed transient option names.
