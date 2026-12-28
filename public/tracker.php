<?php
/**
 * Front-end tracker enqueue: loads LAST, non-blocking.
 *
 *   - Registered in the footer with the `defer` attribute, so it never blocks
 *     parsing or rendering. The script kicks its heavy work off inside
 *     requestIdleCallback so collection never competes with LCP/INP (0 CLS).
 *   - The full config (REST url, nonce, funnel map, consent settings) is passed
 *     via wp_localize_script. No external requests are ever made.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Should the tracker load for the current request?
 *
 * @return bool
 */
function lynbro_analytics_tracker_should_load() {
	if ( is_admin() || ! lynbro_analytics_enabled() ) {
		return false;
	}
	// Skip the WordPress login/register screens and feeds.
	if ( ( function_exists( 'is_feed' ) && is_feed() ) || is_preview() || is_customize_preview() ) {
		return false;
	}
	// Owner exclusion (also enforced server-side in the REST layer).
	if ( lynbro_analytics_user_excluded() ) {
		return false;
	}

	/**
	 * Filter whether the tracker loads for this request.
	 *
	 * @param bool $load Whether to load.
	 */
	return (bool) apply_filters( 'lynbro_analytics_tracker_should_load', true );
}

/**
 * Build the config object shared with tracker.js.
 *
 * @return array<string,mixed>
 */
function lynbro_analytics_tracker_config() {
	$config = array(
		'restUrl'         => esc_url_raw( rest_url( 'lynbro-analytics/v1/collect' ) ),
		// Only for a logged-in visitor (cookie auth needs it). A visitor who is not
		// logged in needs none, and a nonce baked into a cached page expires after
		// 12-24 h while the page lives on (core then refuses the beacon with 403).
		'nonce'           => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
		// Consent-gated journey layer: enabled by owner + WP Consent API present.
		'journeyEnabled'  => lynbro_analytics_journey_enabled(),
		'consentCategory' => lynbro_analytics_consent_category(),
		'consentApi'      => lynbro_analytics_wpca_available(),
		// Client journey sampling (percent). Aggregate is always 100%.
		'sample'          => (int) lynbro_analytics_get_option( 'journey_sample', 100 ),
		// Funnel step matchers for client-side detection.
		'funnels'         => lynbro_analytics_funnels_for_js(),
		// Batch flush cadence.
		'flushEvery'      => 15,
		'flushMs'         => 10000,
		'cookieless'      => true,
		// localStorage key the site owner sets on their own device ("Don't count
		// this browser" in Settings). The tracker only reads it; it never writes.
		'optOutKey'       => 'lynbro_analytics_ignore',
	);

	/**
	 * Filter the tracker config.
	 *
	 * @param array $config Config array.
	 */
	return apply_filters( 'lynbro_analytics_tracker_config', $config );
}

/**
 * Enqueue the tracker in the footer (loaded after everything else).
 *
 * @return void
 */
function lynbro_analytics_tracker_enqueue() {
	if ( ! lynbro_analytics_tracker_should_load() ) {
		return;
	}

	wp_enqueue_script(
		'lynbro-analytics',
		LYNBRO_ANALYTICS_URL . 'public/tracker.js',
		array(),
		lynbro_analytics_asset_ver( 'public/tracker.js' ),
		true
	);

	wp_localize_script( 'lynbro-analytics', 'lynbroAnalyticsConfig', lynbro_analytics_tracker_config() );
}
add_action( 'wp_enqueue_scripts', 'lynbro_analytics_tracker_enqueue', 99 );

/**
 * Add `defer` to the tracker tag so it never blocks rendering.
 *
 * @param string $tag    The full <script> tag.
 * @param string $handle The script handle.
 * @return string
 */
function lynbro_analytics_tracker_defer( $tag, $handle ) {
	if ( 'lynbro-analytics' === $handle && false === strpos( $tag, ' defer' ) ) {
		$tag = str_replace( ' src=', ' defer src=', $tag );
	}
	return $tag;
}
add_filter( 'script_loader_tag', 'lynbro_analytics_tracker_defer', 10, 2 );
