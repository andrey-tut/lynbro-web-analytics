<?php
/**
 * Plugin bootstrap: shared shell, activation hooks and module loading.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

// The shared Lynbro admin shell. Required at file scope, not inside the
// bootstrap below: every vendored copy has to announce itself before
// plugins_loaded priority 1, which is where the newest one is chosen.
require_once LYNBRO_ANALYTICS_DIR . 'includes/lynbro-core/lynbro-shell.php';
require_once LYNBRO_ANALYTICS_DIR . 'includes/legacy-guard.php';

/*
 * Translations are loaded automatically. Since WordPress 4.6 the bundled .mo
 * files in /languages are loaded just-in-time for plugins hosted on
 * WordPress.org, so no explicit load_plugin_textdomain() call is required
 * (and that function is discouraged by Plugin Check).
 */

/**
 * Cache-busting asset version: plugin version plus the file's modification time.
 *
 * @param string $relative_path Path relative to the plugin root, e.g. 'public/tracker.js'.
 * @return string Version string for wp_enqueue_*.
 */
function lynbro_analytics_asset_ver( $relative_path ) {
	$file  = LYNBRO_ANALYTICS_DIR . ltrim( $relative_path, '/' );
	$mtime = is_readable( $file ) ? (int) filemtime( $file ) : 0;
	return $mtime ? LYNBRO_ANALYTICS_VERSION . '.' . $mtime : LYNBRO_ANALYTICS_VERSION;
}

/**
 * Activation: create the aggregated + journey tables and seed defaults.
 *
 * All visitor data lives in dedicated tables created here via dbDelta. The
 * always-on aggregate (daily counters) is GDPR-safe and cookieless; the
 * per-session journey table only ever receives data after the visitor grants
 * the WP Consent API `statistics` category.
 *
 * @return void
 */
function lynbro_analytics_activate() {
	require_once LYNBRO_ANALYTICS_DIR . 'includes/options.php';
	require_once LYNBRO_ANALYTICS_DIR . 'includes/db.php';
	require_once LYNBRO_ANALYTICS_DIR . 'includes/cron.php';

	add_option( 'lynbro_analytics_version', LYNBRO_ANALYTICS_VERSION );

	if ( false === get_option( LYNBRO_ANALYTICS_OPTION, false ) ) {
		add_option( LYNBRO_ANALYTICS_OPTION, lynbro_analytics_default_options() );
	}

	lynbro_analytics_db_install();
	lynbro_analytics_cron_schedule();
}
register_activation_hook( LYNBRO_ANALYTICS_FILE, 'lynbro_analytics_activate' );

/**
 * Deactivation: clear our scheduled cron events; keep collected data intact.
 *
 * @return void
 */
function lynbro_analytics_deactivate() {
	require_once LYNBRO_ANALYTICS_DIR . 'includes/cron.php';
	lynbro_analytics_cron_clear();
	wp_clear_scheduled_hook( 'lynbro_analytics_weekly_report' );
}
register_deactivation_hook( LYNBRO_ANALYTICS_FILE, 'lynbro_analytics_deactivate' );

/**
 * Bootstrap the plugin: load modules.
 *
 * @return void
 */
function lynbro_analytics_init() {
	// Shared logic + storage.
	require_once LYNBRO_ANALYTICS_DIR . 'includes/options.php';
	require_once LYNBRO_ANALYTICS_DIR . 'includes/db.php';
	require_once LYNBRO_ANALYTICS_DIR . 'includes/funnels.php';
	require_once LYNBRO_ANALYTICS_DIR . 'includes/journeys.php';
	require_once LYNBRO_ANALYTICS_DIR . 'includes/privacy.php';
	require_once LYNBRO_ANALYTICS_DIR . 'includes/wp-consent-api.php';
	require_once LYNBRO_ANALYTICS_DIR . 'includes/rest.php';
	require_once LYNBRO_ANALYTICS_DIR . 'includes/cron.php';
	require_once LYNBRO_ANALYTICS_DIR . 'includes/integrations.php';
	require_once LYNBRO_ANALYTICS_DIR . 'includes/views.php';
	require_once LYNBRO_ANALYTICS_DIR . 'includes/report-mail.php';
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once LYNBRO_ANALYTICS_DIR . 'includes/import.php';
		require_once LYNBRO_ANALYTICS_DIR . 'includes/cli.php';
	}

	// Front-end tracker enqueue (non-blocking, footer + defer).
	require_once LYNBRO_ANALYTICS_DIR . 'public/tracker.php';

	// Admin dashboard + settings.
	if ( is_admin() ) {
		require_once LYNBRO_ANALYTICS_DIR . 'includes/export.php';
		require_once LYNBRO_ANALYTICS_DIR . 'includes/import.php';
		require_once LYNBRO_ANALYTICS_DIR . 'admin/dashboard.php';
		require_once LYNBRO_ANALYTICS_DIR . 'admin/settings.php';
		require_once LYNBRO_ANALYTICS_DIR . 'admin/journeys.php';
	}

	/**
	 * Extension point: a companion add-on may hook here to forward aggregated
	 * data to an external collector. All reporting in this plugin is local and
	 * fully functional without it.
	 */
	do_action( 'lynbro_analytics_loaded' );
}
add_action( 'plugins_loaded', 'lynbro_analytics_init' );
