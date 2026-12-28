<?php
/**
 * Moving over from the previous folder, `lynbro-analytics/`.
 *
 * Up to 0.3.x this plugin was installed as `lynbro-analytics/lynbro-analytics.php`.
 * The renamed plugin keeps every option, table, REST route, script handle and
 * WP-CLI command, so a site that swaps the folders keeps its data. Two things
 * could still go wrong, and this file stops both:
 *
 * - Both copies active at once. They declare the same functions, so the second
 *   one would be a fatal error. The old copy is hidden from the site's list of
 *   active plugins when this one loaded first; when the old one loaded first,
 *   this one steps aside for that request and switches the old one off on the
 *   next admin page (silently: its deactivation hook would only clear a cron
 *   event that we schedule again anyway).
 * - Deleting the old copy. Its uninstall.php drops the statistics tables and
 *   deletes the settings, which are ours too now. While that uninstall runs and
 *   this plugin is active, those queries are skipped.
 *
 * Our own uninstall.php runs with this plugin inactive, so nothing here stops
 * the owner from removing the data on purpose.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'LYNBRO_WEB_ANALYTICS_LEGACY_PLUGIN' ) ) {
	define( 'LYNBRO_WEB_ANALYTICS_LEGACY_PLUGIN', 'lynbro-analytics/lynbro-analytics.php' );
}

/**
 * Drop the old copy from the site's active plugins before WordPress loads it.
 *
 * Network-activated plugins load before the site list is read, so this also
 * covers "new one network-active, old one active on a site".
 *
 * @param mixed $plugins Value of the active_plugins option.
 * @return mixed
 */
function lynbro_web_analytics_hide_legacy( $plugins ) {
	if ( ! is_array( $plugins ) ) {
		return $plugins;
	}
	$key = array_search( LYNBRO_WEB_ANALYTICS_LEGACY_PLUGIN, $plugins, true );
	if ( false !== $key ) {
		unset( $plugins[ $key ] );
		$plugins = array_values( $plugins );
	}
	return $plugins;
}

/**
 * Whether the SQL is one of the old copy's uninstall queries that erase our data.
 *
 * @param string $query SQL about to run.
 * @return bool
 */
function lynbro_web_analytics_is_legacy_wipe( $query ) {
	global $wpdb;
	$prefix = preg_quote( $wpdb->base_prefix, '/' );
	if ( preg_match( '/^\s*DROP\s+TABLE\s+(IF\s+EXISTS\s+)?`?' . $prefix . '(\d+_)?lynbro_analytics_/i', $query ) ) {
		return true;
	}
	return (bool) preg_match( '/^\s*DELETE\s+FROM\s+`?' . $prefix . '(\d+_)?options`?\s+WHERE\s+`?option_name`?\s*=\s*\'lynbro_analytics_/i', $query );
}

/**
 * While the old copy's uninstall.php runs, skip the queries that would drop our
 * tables or delete our settings.
 *
 * @param string $query SQL about to run.
 * @return string The query, or '' to skip it.
 */
function lynbro_web_analytics_guard_query( $query ) {
	if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) || LYNBRO_WEB_ANALYTICS_LEGACY_PLUGIN !== WP_UNINSTALL_PLUGIN ) {
		return $query;
	}
	if ( ! lynbro_web_analytics_is_legacy_wipe( (string) $query ) ) {
		return $query;
	}
	if ( preg_match( "/option_name`?\\s*=\\s*'([a-z0-9_]+)'/i", (string) $query, $m ) ) {
		lynbro_web_analytics_kept_options( $m[1] );
	}
	return '';
}

/**
 * Options whose deletion was skipped in this request.
 *
 * delete_option() updates the option cache (alloptions, notoptions) even when
 * its query did not run. Without a persistent object cache that is gone with
 * the request; with Redis or Memcached the settings would look deleted until
 * the cache is flushed. So the names are kept and the cache put right at the end.
 *
 * @param string $add Option name to add, '' to only read.
 * @return array<int,string>
 */
function lynbro_web_analytics_kept_options( $add = '' ) {
	static $kept = array();
	if ( '' !== $add && ! in_array( $add, $kept, true ) ) {
		$kept[] = $add;
		if ( 1 === count( $kept ) ) {
			add_action( 'shutdown', 'lynbro_web_analytics_fix_option_cache', 0 );
		}
	}
	return $kept;
}

/**
 * Forget the cache's idea that the kept options were deleted.
 *
 * @return void
 */
function lynbro_web_analytics_fix_option_cache() {
	$kept = lynbro_web_analytics_kept_options();
	if ( ! $kept ) {
		return;
	}
	$not = wp_cache_get( 'notoptions', 'options' );
	if ( is_array( $not ) ) {
		foreach ( $kept as $option ) {
			unset( $not[ $option ] );
		}
		wp_cache_set( 'notoptions', $not, 'options' );
	}
	wp_cache_delete( 'alloptions', 'options' );
	foreach ( $kept as $option ) {
		wp_cache_delete( $option, 'options' );
	}
}

/**
 * Whether the plugin file is active on this site or network-wide.
 *
 * @param string $file Plugin basename.
 * @return bool
 */
function lynbro_web_analytics_plugin_active( $file ) {
	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	return is_plugin_active( $file );
}

/**
 * The old copy loaded first in this request: keep quiet now, switch it off on
 * the next admin page or WP-CLI run, and say what happened.
 *
 * @param string $file This plugin's main file.
 * @return void
 */
function lynbro_web_analytics_legacy_takeover( $file ) {
	$switch = static function () use ( $file ) {
		$new = plugin_basename( $file );
		if ( ! lynbro_web_analytics_plugin_active( $new ) || ! lynbro_web_analytics_plugin_active( LYNBRO_WEB_ANALYTICS_LEGACY_PLUGIN ) ) {
			return;
		}
		$network = is_multisite() && is_plugin_active_for_network( LYNBRO_WEB_ANALYTICS_LEGACY_PLUGIN );
		$can     = ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( $network ? 'manage_network_plugins' : 'activate_plugins' );
		if ( ! $can ) {
			return;
		}
		deactivate_plugins( LYNBRO_WEB_ANALYTICS_LEGACY_PLUGIN, true, $network );
	};
	add_action( 'admin_init', $switch, 1 );
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		add_action( 'init', $switch, 1 );
	}
}

/**
 * A line under the old copy on the Plugins screen: what it is, and that removing it is safe.
 *
 * @return void
 */
function lynbro_web_analytics_legacy_row() {
	if ( ! current_user_can( 'delete_plugins' ) ) {
		return;
	}
	printf(
		'<tr class="plugin-update-tr lynbro-analytics-legacy-row"><td colspan="4" class="plugin-update colspanchange"><div class="notice inline notice-info notice-alt"><p>%s</p></div></td></tr>',
		esc_html__( 'This is the previous folder of Lynbro Web Analytics. The new plugin already uses its settings and statistics, so you can delete this copy: your data stays.', 'lynbro-web-analytics' )
	);
}

if ( defined( 'LYNBRO_ANALYTICS_FILE' ) && 'lynbro-web-analytics.php' === basename( LYNBRO_ANALYTICS_FILE ) ) {
	add_filter( 'option_active_plugins', 'lynbro_web_analytics_hide_legacy', 1 );
	add_filter( 'query', 'lynbro_web_analytics_guard_query', 1 );
	add_action( 'after_plugin_row_' . LYNBRO_WEB_ANALYTICS_LEGACY_PLUGIN, 'lynbro_web_analytics_legacy_row', 10, 0 );
}
