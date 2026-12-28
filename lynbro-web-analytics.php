<?php
/**
 * Plugin Name:       Lynbro Web Analytics
 * Plugin URI:        https://plugins.lynbro.dk/lynbro-web-analytics
 * Description:       Free, cookieless website analytics in your own database: visits, campaigns, countries, funnels, journeys and who is on the site right now. No cloud, no Pro tier.
 * Version:           0.3.6
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            LynBro ApS
 * Author URI:        https://lynbro.dk
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lynbro-web-analytics
 * Domain Path:       /languages
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

// Until 0.3.x this plugin lived in wp-content/plugins/lynbro-analytics/. When
// that copy is still active it has loaded first (same functions, same tables):
// step aside for this request and let the guard switch the old one off.
if ( defined( 'LYNBRO_ANALYTICS_VERSION' ) ) {
	require_once __DIR__ . '/includes/legacy-guard.php';
	lynbro_web_analytics_legacy_takeover( __FILE__ );
	return;
}

define( 'LYNBRO_ANALYTICS_VERSION', '0.3.6' );
define( 'LYNBRO_ANALYTICS_FILE', __FILE__ );
define( 'LYNBRO_ANALYTICS_DIR', plugin_dir_path( __FILE__ ) );
define( 'LYNBRO_ANALYTICS_URL', plugin_dir_url( __FILE__ ) );
define( 'LYNBRO_ANALYTICS_SLUG', 'lynbro-web-analytics' );

// Everything else lives in an included file, so that none of its functions is
// declared when the guard above returns early.
require_once LYNBRO_ANALYTICS_DIR . 'includes/plugin.php';
