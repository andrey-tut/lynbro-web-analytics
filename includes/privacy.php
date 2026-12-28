<?php
/**
 * Suggested privacy-policy text (Settings → Privacy → Policy Guide).
 *
 * Describes what this plugin stores so the site owner can copy it into the
 * site's privacy policy. The owner decides the final wording.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * The suggested policy text (HTML, translatable).
 *
 * @return string
 */
function lynbro_analytics_privacy_text() {
	$days = (int) lynbro_analytics_get_option( 'retention_days', 30 );
	$p    = array(
		__( 'This website counts its visitors with Lynbro Web Analytics, a statistics tool that runs on this website\'s own server. No statistics are sent to another company.', 'lynbro-web-analytics' ),
		__( 'Anonymous counts (no consent needed): for every page view we count the page, the website you came from (host name only), the device type, operating system, browser language, screen-size group, how far you scrolled, how long the page was active, the number of clicks, which form fields were started or left (never what you typed) and which call-to-action, phone or e-mail links were clicked. These are added to daily totals. No cookie is set and nothing is stored on your device for this, no IP address is stored, and no profile of you is built.', 'lynbro-web-analytics' ),
		sprintf(
			/* translators: %d: number of days journey data is kept. */
			__( 'Visit journey (only with your consent): if you allow "statistics" in our cookie banner, we also record the order of the pages you open in one visit, the sections you see, your clicks and the page you leave from. To link the pages of one visit, a random token is kept in your browser\'s session storage until you close the tab; on our server it is stored only as a salted hash, never with your IP address or name. This data is deleted automatically after %d days. If your browser sends "Do Not Track", the journey is not recorded.', 'lynbro-web-analytics' ),
			$days
		),
		__( 'Campaign tags: if you arrive through a link with campaign tags (utm_source, utm_medium, utm_campaign or ref), the visit is added to the daily total of that campaign. Only campaign names we have listed ourselves are counted; any other text in the link is counted as "other" and is not stored.', 'lynbro-web-analytics' ),
		__( 'Your IP address is never stored. To limit abusive requests, a salted hash of it that changes every day is kept as a counter for about two minutes and then deleted. Requests from crawlers and automated browsers are not counted; only the number of filtered requests per day is kept.', 'lynbro-web-analytics' ),
		__( 'Legal basis: the anonymous counts rely on our legitimate interest in knowing how the website is used (GDPR art. 6(1)(f)); the visit journey relies on your consent (art. 6(1)(a)), which you can withdraw at any time in the cookie settings.', 'lynbro-web-analytics' ),
	);
	return '<p>' . implode( '</p><p>', array_map( 'esc_html', $p ) ) . '</p>';
}

/**
 * Register the suggested text with WordPress.
 *
 * @return void
 */
function lynbro_analytics_privacy_policy_content() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}
	wp_add_privacy_policy_content( __( 'Lynbro Web Analytics', 'lynbro-web-analytics' ), wp_kses_post( lynbro_analytics_privacy_text() ) );
}
add_action( 'admin_init', 'lynbro_analytics_privacy_policy_content' );
