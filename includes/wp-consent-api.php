<?php
/**
 * WP Consent API integration.
 *
 * The consent-gated journey layer only runs after the visitor grants the
 * `statistics` consent category. This is enforced both on the front end (the
 * tracker reads `wp_has_consent('statistics')` before loading the journey
 * chunk) and on the server (the REST beacon rejects journey events that claim a
 * consent the request can't be granted for the always-on layer).
 *
 * If our Lynbro Cookie Consent plugin (or any WP Consent API CMP) is active, its
 * consent state is the single source of truth — we mirror the cookie plugin's
 * approach and rely on the shared WP Consent API JS bridge.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register this plugin with WP Consent API so the consent JS bridge knows we
 * read the `statistics` category. The filter name is dynamic.
 *
 * @return void
 */
function lynbro_analytics_wpca_register() {
	$plugin = plugin_basename( LYNBRO_ANALYTICS_FILE );
	add_filter( "wp_consent_api_registered_{$plugin}", '__return_true' );
}
add_action( 'plugins_loaded', 'lynbro_analytics_wpca_register', 20 );

/**
 * Whether the WP Consent API plugin (or a compatible CMP) is available, so the
 * `wp_has_consent()` JS API exists on the front end.
 *
 * @return bool
 */
function lynbro_analytics_wpca_available() {
	return function_exists( 'wp_has_consent' ) || defined( 'WP_CONSENT_API_VERSION' );
}

/**
 * The WP Consent API category that gates the journey layer.
 *
 * @return string
 */
function lynbro_analytics_consent_category() {
	/**
	 * Filter the consent category required for the per-session journey layer.
	 *
	 * @param string $category Default 'statistics'.
	 */
	return (string) apply_filters( 'lynbro_analytics_consent_category', 'statistics' );
}
