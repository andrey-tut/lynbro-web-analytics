<?php
/**
 * REST beacon: the single public endpoint the tracker sends batches to.
 *
 * Security model (mirrors the cookie plugin's stats.php):
 *   - Public permission_callback (visitors are anonymous) but protected by the
 *     wp_rest nonce (CSRF) and a coarse, IP-salted-hash rate limit. The raw IP is
 *     NEVER stored — only hashed in-memory to throttle abuse.
 *   - Every event type is whitelisted; every numeric value is bounded; every
 *     string is sanitised and length-capped; nothing is interpolated into SQL.
 *   - The consent-gated journey portion of a batch is only written when the
 *     request asserts `consent=1` AND the journey layer is enabled by the owner.
 *     No personal data and no IP is stored even then — only a salted session hash.
 *
 * Batch payload (JSON body):
 *   {
 *     "consent": 0|1,            // statistics consent granted client-side
 *     "sid": "<random token>",   // client session token (hashed server-side; journey only)
 *     "events": [ { "t": "<type>", ...fields } ]
 *   }
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Allowed always-on aggregate event types.
 *
 * @return string[]
 */
function lynbro_analytics_rest_aggregate_types() {
	return array( 'pageview', 'engagement', 'funnel', 'form', 'goal' );
}

/**
 * Allowed consent-gated journey event types.
 *
 * @return string[]
 */
function lynbro_analytics_rest_journey_types() {
	return array( 'view', 'click', 'section', 'step', 'form', 'exit' );
}

/**
 * The visitor's country, when the server or the proxy in front of it already
 * knows it (Cloudflare, mod_geoip, CloudFront, an X-Country-Code header). No
 * GeoIP database, no lookup, no IP kept: a header that is not there means no
 * country. Filter `lynbro_analytics_country_headers` to add the server key of
 * another proxy.
 *
 * @return string Two-letter code in capitals, or ''.
 */
function lynbro_analytics_country() {
	$keys = (array) apply_filters( 'lynbro_analytics_country_headers', array( 'HTTP_CF_IPCOUNTRY', 'GEOIP_COUNTRY_CODE', 'HTTP_CLOUDFRONT_VIEWER_COUNTRY', 'HTTP_X_COUNTRY_CODE', 'HTTP_X_GEOIP_COUNTRY' ) );
	foreach ( $keys as $key ) {
		$key = (string) $key;
		if ( empty( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
			continue;
		}
		$value = (string) preg_replace( '/[^A-Z]/', '', strtoupper( sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) ) );
		// XX = unknown, T1 = Tor (Cloudflare), A1/A2 = anonymous proxy / satellite (GeoIP).
		if ( 2 === strlen( $value ) && ! in_array( $value, array( 'XX', 'T1', 'A1', 'A2', 'ZZ' ), true ) ) {
			return $value;
		}
	}
	return '';
}

/**
 * Register the beacon route.
 *
 * @return void
 */
function lynbro_analytics_rest_register() {
	register_rest_route(
		'lynbro-analytics/v1',
		'/collect',
		array(
			'methods'             => 'POST',
			'callback'            => 'lynbro_analytics_rest_collect',
			'permission_callback' => 'lynbro_analytics_rest_permission',
		)
	);
}
add_action( 'rest_api_init', 'lynbro_analytics_rest_register' );

/**
 * Let a beacon from a visitor who is not logged in through when it carries an
 * expired REST nonce.
 *
 * Core refuses an invalid nonce with rest_cookie_invalid_nonce before the route's
 * own (soft) check runs, so a page served from cache for longer than a nonce
 * lives (12-24 h) lost every page view. Pages cached before 0.2.2 still send the
 * nonce. Only for /lynbro-analytics/v1/ and only when nobody is logged in: the
 * request then runs as user 0 either way, and the rate limit still applies.
 *
 * @param WP_Error|null|true $result Authentication result so far.
 * @return WP_Error|null|true
 */
function lynbro_analytics_rest_stale_nonce( $result ) {
	if ( ! is_wp_error( $result ) || 'rest_cookie_invalid_nonce' !== $result->get_error_code() || is_user_logged_in() ) {
		return $result;
	}
	$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
	return 0 === strpos( $route, '/lynbro-analytics/v1/' ) ? null : $result;
}
add_filter( 'rest_authentication_errors', 'lynbro_analytics_rest_stale_nonce', 110 );

/**
 * Permission callback: enabled + (soft) nonce + within rate limit.
 *
 * The primary abuse protections for this anonymous public beacon are the per-IP
 * rate limit, the strict event-type whitelist and the absence of any PII — NOT
 * the nonce. For anonymous visitors the wp_rest nonce is identical for everyone
 * and, crucially, gets baked into full-page caches where it eventually goes
 * stale. Hard-403'ing on a stale/absent nonce would silently kill data
 * collection on cached sites. We therefore treat the nonce as a *soft* signal:
 * the request is accepted regardless, but a failed/absent nonce flags the batch
 * as "untrusted" so it can be down-weighted downstream. The rate limit always
 * applies and remains the real gate against flooding.
 *
 * @param WP_REST_Request $request Request.
 * @return bool|WP_Error
 */
function lynbro_analytics_rest_permission( $request ) {
	// WordPress runs the permission callback a second time for the same request while
	// building the Allow header (rest_send_allow_header); counting the rate limit on both
	// calls charged every request twice. One verdict per request object, kept with it so
	// its id cannot be reused by a later request in the same process.
	static $verdicts = array();
	if ( ! is_object( $request ) ) {
		return lynbro_analytics_rest_permission_verdict( $request );
	}
	$id = spl_object_hash( $request );
	if ( isset( $verdicts[ $id ] ) && $verdicts[ $id ][0] === $request ) {
		return $verdicts[ $id ][1];
	}
	if ( count( $verdicts ) > 50 ) {
		$verdicts = array();
	}
	$verdicts[ $id ] = array( $request, lynbro_analytics_rest_permission_verdict( $request ) );
	return $verdicts[ $id ][1];
}

/**
 * The permission decision itself.
 *
 * @param WP_REST_Request $request Request.
 * @return true|WP_Error
 */
function lynbro_analytics_rest_permission_verdict( $request ) {
	if ( ! lynbro_analytics_enabled() ) {
		return new WP_Error( 'lynbro_an_disabled', __( 'Analytics are disabled.', 'lynbro-web-analytics' ), array( 'status' => 403 ) );
	}

	// sendBeacon cannot set custom headers, so accept the nonce from the header
	// or the _wpnonce parameter (both the wp_rest nonce).
	$nonce = $request->get_header( 'X-WP-Nonce' );
	if ( ! $nonce ) {
		$nonce = sanitize_text_field( (string) $request->get_param( '_wpnonce' ) );
	}
	// Soft verification: record trust, but never reject solely on the nonce so a
	// stale cached nonce cannot break collection. Stored on the request for the
	// collect callback to read.
	// No nonce at all is the normal case for a visitor who is not logged in (0.2.2+:
	// none is handed out); only a nonce that was sent and fails marks the batch.
	$trusted = ( ! $nonce || wp_verify_nonce( $nonce, 'wp_rest' ) ) ? 1 : 0;
	$request->set_param( '_lynbro_an_trusted', $trusted );

	// The rate limit is the real abuse gate and always applies. Over the limit the
	// batch is dropped quietly (204 from the collect callback), not refused with a
	// 429: a refused beacon shows as a red error in the visitor's console.
	$request->set_param( '_lynbro_an_over', lynbro_analytics_rest_rate_ok() ? 0 : 1 );

	return true;
}

/**
 * The salt used for hashing (IP for rate-limit, session token for de-dup). The
 * raw IP / token are never stored; only this salted hash is.
 *
 * @return string
 */
function lynbro_analytics_salt() {
	$salt = get_option( 'lynbro_analytics_salt' );
	if ( ! $salt ) {
		$salt = wp_generate_password( 64, true, true );
		add_option( 'lynbro_analytics_salt', $salt, '', false );
	}
	return (string) $salt;
}

/**
 * Coarse, privacy-preserving rate limit keyed by a salted hash of the IP.
 *
 * The IP itself is never written anywhere. The counter key is a hash of the IP
 * with the site salt and today's date, so it changes every day and cannot be
 * linked across days or back to statistics. Without an object cache the counter
 * is a transient: it lives for the current minute, the previous minute's counter
 * is deleted when the next one starts, and expired counters are swept regularly.
 *
 * @return bool True when within the allowed rate.
 */
function lynbro_analytics_rest_rate_ok() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	/**
	 * Filter the client IP used as the rate-limit key.
	 *
	 * Defaults to REMOTE_ADDR (which cannot be spoofed like X-Forwarded-*). Sites
	 * behind a trusted reverse proxy / CDN (e.g. Cloudflare) — where REMOTE_ADDR
	 * is the proxy and identical for every visitor — can opt in to supplying the
	 * real client IP here. Do NOT trust X-Forwarded-* unless your infrastructure
	 * guarantees it; otherwise the rate limit becomes spoofable.
	 *
	 * @param string $ip The client IP (REMOTE_ADDR by default).
	 */
	$ip   = (string) apply_filters( 'lynbro_analytics_client_ip', $ip );
	// A fixed one-minute window in the key: the counter never needs its expiry rewritten. set_transient() on every
	// beacon rewrote the value AND the _transient_timeout_ row, and two beacons at once deadlocked on that row
	// (best-choice.dk prod 04.12, InnoDB "Deadlock found when trying to get lock"); it also slid the window forward
	// on every hit, so a steady visitor was never let back in.
	$base   = 'lynbro_an_rl_' . substr( hash( 'sha256', lynbro_analytics_salt() . '|rl|' . gmdate( 'Y-m-d' ) . '|' . $ip ), 0, 24 ) . '_';
	$window = (int) floor( time() / MINUTE_IN_SECONDS );
	$key    = $base . $window;

	if ( wp_using_ext_object_cache() ) {
		wp_cache_add( $key, 0, 'lynbro_analytics_rl', 2 * MINUTE_IN_SECONDS );
		$count = wp_cache_incr( $key, 1, 'lynbro_analytics_rl' );
		return false === $count || (int) $count <= 120;
	}

	global $wpdb;
	$count = (int) get_transient( $key );
	if ( $count >= 120 ) {
		return false;
	}
	// A lost write under contention only loses one count of a coarse limit: never an error for the visitor or the log.
	$quiet = $wpdb->suppress_errors( true );
	if ( 0 === $count ) {
		set_transient( $key, 1, 2 * MINUTE_IN_SECONDS ); // Value + timeout rows, once per window.
		delete_transient( $base . ( $window - 1 ) ); // The finished window of this visitor.
		if ( 0 === wp_rand( 0, 49 ) ) {
			lynbro_analytics_rl_cleanup(); // Windows of visitors who left.
		}
	} else {
		update_option( '_transient_' . $key, $count + 1, false ); // The value row only.
	}
	$wpdb->suppress_errors( $quiet );
	return true;
}

/**
 * Delete expired rate-limit counters (only used without an object cache).
 *
 * @return void
 */
function lynbro_analytics_rl_cleanup() {
	global $wpdb;
	$like = $wpdb->esc_like( '_transient_timeout_lynbro_an_rl_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- sweep of our own expired transients, like core's delete_expired_transients().
	$wpdb->query(
		$wpdb->prepare(
			"DELETE a, b FROM {$wpdb->options} a, {$wpdb->options} b
			WHERE a.option_name LIKE %s
			AND b.option_name = CONCAT( '_transient_', SUBSTRING( a.option_name, 20 ) )
			AND a.option_value < %d",
			$like,
			time()
		)
	);
}

/**
 * Whether the current request should be tracked at all (owner's role exclusion).
 *
 * Do Not Track only suppresses the consent-gated journey layer; that is decided
 * in the collect callback.
 *
 * @param bool $consent_claimed Whether the batch asserts statistics consent (unused, kept for extensions).
 * @return bool
 */
function lynbro_analytics_rest_should_track( $consent_claimed = false ) {
	unset( $consent_claimed );
	return ! lynbro_analytics_user_excluded();
}

/**
 * User-agent fragments of crawlers, headless browsers, monitors and HTTP
 * libraries. Matched case-insensitively as plain substrings.
 *
 * @return array<int,string>
 */
function lynbro_analytics_bot_patterns() {
	$patterns = array(
		// Generic words every well-behaved crawler carries.
		'bot', 'crawl', 'spider', 'slurp', 'archiver', 'scraper', 'fetcher', 'preview',
		// Headless and automated browsers.
		'headlesschrome', 'headless', 'phantomjs', 'puppeteer', 'playwright', 'selenium', 'webdriver', 'electron/', 'cypress',
		// Speed tests and uptime monitors.
		'lighthouse', 'pagespeed', 'gtmetrix', 'pingdom', 'uptime', 'monitor', 'statuscake', 'site24x7',
		// HTTP libraries and command-line tools.
		'curl/', 'wget/', 'python-requests', 'python-urllib', 'python-httpx', 'aiohttp', 'httpx', 'go-http-client', 'java/',
		'okhttp', 'axios/', 'node-fetch', 'undici', 'libwww-perl', 'guzzlehttp', 'scrapy', 'httpclient', 'http_request', 'wordpress/',
		// Social and link previews, SEO and AI crawlers without "bot" in the name.
		'facebookexternalhit', 'embedly', 'quora link preview', 'whatsapp', 'ahrefs', 'semrush', 'mj12', 'yandex', 'baiduspider',
		'bytespider', 'petalsearch', 'ccbot', 'gptbot', 'claude-web', 'perplexity', 'chatgpt-user', 'google-inspectiontool',
		'google-extended', 'dataprovider', 'feedfetcher', 'mediapartners-google', 'adsbot', 'apis-google',
	);
	/**
	 * Filter the user-agent fragments that mark a request as a bot.
	 *
	 * @param array<int,string> $patterns Lower-case substrings.
	 */
	return array_values( array_filter( array_map( 'strtolower', array_map( 'strval', (array) apply_filters( 'lynbro_analytics_bot_patterns', $patterns ) ) ) ) );
}

/**
 * Whether a user-agent belongs to a bot, crawler, headless browser or HTTP
 * library. An empty user-agent counts as a bot: every real browser sends one.
 *
 * @param string $ua User-Agent header.
 * @return bool
 */
function lynbro_analytics_is_bot_ua( $ua ) {
	$ua = strtolower( trim( (string) $ua ) );
	if ( '' === $ua || strlen( $ua ) < 12 ) {
		return true;
	}
	foreach ( lynbro_analytics_bot_patterns() as $needle ) {
		if ( false !== strpos( $ua, $needle ) ) {
			return true;
		}
	}
	// A browser UA always starts with a product token like "Mozilla/5.0" or "Opera/".
	return ! preg_match( '#^(mozilla|opera)/#', $ua );
}

/**
 * Known referrer-spam hosts (ghost/crawler spam that shows up in every small
 * site's referrer list). A subdomain of a listed host matches too.
 *
 * @return array<int,string>
 */
function lynbro_analytics_referrer_blocklist() {
	$hosts = array(
		'semalt.com', 'semalt.semalt.com', 'buttons-for-website.com', 'buttons-for-your-website.com', 'darodar.com',
		'ilovevitaly.com', 'ilovevitaly.ru', 'priceg.com', 'blackhatworth.com', 'hulfingtonpost.com', 'best-seo-offer.com',
		'best-seo-solution.com', '4webmasters.org', 'trafficmonetize.com', 'aocr.org', 'free-social-buttons.com',
		'get-free-traffic-now.com', 'simple-share-buttons.com', 'social-buttons.com', 'success-seo.com',
		'videos-for-your-business.com', 'o-o-6-o-o.com', 'floating-share-buttons.com', 'event-tracking.com',
		'7makemoneyonline.com', 'site-auditor.online', 'rank-checker.online', 'traffic2money.com', 'free-share-buttons.com',
		'seo-platform.com', 'webmonetizer.net', 'make-money-online.com', 'econom.co', 'kambasoft.com', 'savetubevideo.com',
		'screentoolkit.com', 'fix-website-errors.com', 'erot.co', 'bestwebsitesawards.com', 'law-enforcement-bot-ff.xyz',
	);
	/**
	 * Filter the built-in referrer-spam host list.
	 *
	 * @param array<int,string> $hosts Host names (lower case, no www.).
	 */
	return array_values( array_filter( array_map( 'strtolower', array_map( 'strval', (array) apply_filters( 'lynbro_analytics_referrer_blocklist', $hosts ) ) ) ) );
}

/**
 * Whether $host is $listed or a subdomain of it.
 *
 * @param string            $host  Host name.
 * @param array<int,string> $hosts List.
 * @return bool
 */
function lynbro_analytics_host_in( $host, $hosts ) {
	foreach ( $hosts as $listed ) {
		if ( '' !== $listed && ( $host === $listed || substr( $host, -strlen( '.' . $listed ) ) === '.' . $listed ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Classify a raw referrer.
 *
 * @param mixed $raw Raw referrer URL.
 * @return array{0:string,1:string} [ verdict, host ]: verdict is 'none' (no or
 *     unusable referrer), 'internal' (this site), 'spam' (built-in referrer-spam
 *     list), 'ignored' (the owner's "Ignore these referrers") or 'external'.
 */
function lynbro_analytics_referrer_verdict( $raw ) {
	$ref = esc_url_raw( (string) $raw );
	if ( '' === $ref ) {
		return array( 'none', '' );
	}
	$host = strtolower( (string) wp_parse_url( $ref, PHP_URL_HOST ) );
	if ( '' === $host ) {
		return array( 'none', '' );
	}
	if ( lynbro_analytics_is_own_host( $host ) ) {
		return array( 'internal', '' );
	}
	$host = (string) preg_replace( '/^www\./', '', $host );
	if ( lynbro_analytics_host_in( $host, lynbro_analytics_referrer_blocklist() ) ) {
		return array( 'spam', $host );
	}
	if ( lynbro_analytics_host_in( $host, lynbro_analytics_parse_hosts( (string) lynbro_analytics_get_option( 'ignore_referrers', '' ) ) ) ) {
		return array( 'ignored', $host );
	}
	return array( 'external', substr( $host, 0, 120 ) );
}

/**
 * Host names of this site: the home host, its language domains in Polylang or
 * WPML, and whatever the filter `lynbro_analytics_own_hosts` adds. Without "www.".
 *
 * @return array<int,string>
 */
function lynbro_analytics_own_hosts() {
	$urls = array( home_url() );
	$pll  = get_option( 'polylang' );
	if ( is_array( $pll ) && ! empty( $pll['domains'] ) && is_array( $pll['domains'] ) ) {
		$urls = array_merge( $urls, array_values( $pll['domains'] ) );
	}
	$wpml = get_option( 'icl_sitepress_settings' );
	if ( is_array( $wpml ) && ! empty( $wpml['language_domains'] ) && is_array( $wpml['language_domains'] ) ) {
		$urls = array_merge( $urls, array_values( $wpml['language_domains'] ) );
	}
	$hosts = array();
	foreach ( $urls as $u ) {
		$u    = (string) $u;
		$host = strtolower( (string) wp_parse_url( false === strpos( $u, '//' ) ? 'https://' . $u : $u, PHP_URL_HOST ) );
		$host = (string) preg_replace( '/^www\./', '', $host );
		if ( '' !== $host ) {
			$hosts[] = $host;
		}
	}
	$hosts = array_values( array_unique( array_merge( $hosts, array_map( 'strtolower', (array) apply_filters( 'lynbro_analytics_own_hosts', array() ) ) ) ) );
	return $hosts;
}

/**
 * Whether a referrer host is this site: the same host, a subdomain of it
 * (en.example.dk for example.dk), the parent of it, or a language domain.
 *
 * @param string $host Referrer host.
 * @return bool
 */
function lynbro_analytics_is_own_host( $host ) {
	$host = (string) preg_replace( '/^www\./', '', strtolower( (string) $host ) );
	if ( '' === $host ) {
		return false;
	}
	foreach ( lynbro_analytics_own_hosts() as $own ) {
		if ( $host === $own || lynbro_analytics_ends_with( $host, '.' . $own ) || lynbro_analytics_ends_with( $own, '.' . $host ) ) {
			return true;
		}
	}
	return false;
}

/**
 * PHP 7.4-safe str_ends_with().
 *
 * @param string $haystack Text.
 * @param string $needle   Ending.
 * @return bool
 */
function lynbro_analytics_ends_with( $haystack, $needle ) {
	return '' !== $needle && substr( $haystack, -strlen( $needle ) ) === $needle;
}

/**
 * Collect a batch of events.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function lynbro_analytics_rest_collect( $request ) {
	if ( $request->get_param( '_lynbro_an_over' ) ) {
		return new WP_REST_Response( null, 204 );
	}
	$body = $request->get_json_params();
	if ( ! is_array( $body ) ) {
		$body = (array) $request->get_params();
	}

	$consent_claimed = ! empty( $body['consent'] );

	if ( ! lynbro_analytics_rest_should_track( $consent_claimed ) ) {
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	// Soft-nonce trust (set in the permission callback). An untrusted batch — a
	// stale/absent nonce, typically from a full-page cache — still contributes to
	// the anonymous aggregate, but is down-weighted by suppressing the
	// higher-value consent-gated journey layer.
	$trusted = ! empty( $request->get_param( '_lynbro_an_trusted' ) );

	// DNT suppresses the journey layer (but keeps anonymous aggregate).
	$dnt = isset( $_SERVER['HTTP_DNT'] ) && '1' === sanitize_text_field( wp_unslash( $_SERVER['HTTP_DNT'] ) );
	$journey_ok = $trusted
		&& $consent_claimed
		&& lynbro_analytics_journey_enabled()
		&& ! ( $dnt && ! empty( lynbro_analytics_get_option( 'honor_dnt', 1 ) ) );

	$events = isset( $body['events'] ) && is_array( $body['events'] ) ? $body['events'] : array();
	if ( count( $events ) > 100 ) {
		$events = array_slice( $events, 0, 100 );
	}

	// Server-side UA classification (UA is never stored).
	$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

	// Bots: a crawler/headless/HTTP-library user-agent, or the tracker saw
	// navigator.webdriver. Nothing is recorded; only the page views it carried
	// are added to the day's "bots filtered" count.
	if ( ! empty( $body['wd'] ) || lynbro_analytics_is_bot_ua( $ua ) ) {
		lynbro_analytics_record_bots( lynbro_analytics_count_pageviews( $events ) );
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	$device = lynbro_analytics_device_class( $ua );
	$os     = lynbro_analytics_os_family( $ua );

	// Resolve a journey session id only if we have consent + a session token.
	$session_id = 0;
	if ( $journey_ok && ! empty( $body['sid'] ) ) {
		$sid      = sanitize_text_field( (string) $body['sid'] );
		$sid_hash = substr( hash( 'sha256', lynbro_analytics_salt() . '|sid|' . $sid ), 0, 40 );
		$lang0    = lynbro_analytics_clean_lang( $body['lang'] ?? '' );
		$session_id = lynbro_analytics_journey_session( $sid_hash, $device, $os, $lang0 );
	}

	foreach ( $events as $event ) {
		if ( ! is_array( $event ) ) {
			continue;
		}
		$type = sanitize_key( (string) ( $event['t'] ?? '' ) );

		// Always-on aggregate events.
		if ( in_array( $type, lynbro_analytics_rest_aggregate_types(), true ) ) {
			lynbro_analytics_handle_aggregate( $type, $event, $device, $os );
		}

		// Consent-gated journey events (only when consent + session resolved).
		if ( $journey_ok && $session_id > 0 && in_array( $type, lynbro_analytics_rest_journey_types(), true ) ) {
			lynbro_analytics_handle_journey( $session_id, $event );
		}
	}

	// Visits are being counted: the shared review request may ask later.
	// Writes once per site, ever; afterwards it is an in-memory check.
	if ( function_exists( 'lynbro_core_note_success' ) ) {
		lynbro_core_note_success( LYNBRO_ANALYTICS_SLUG );
	}

	return new WP_REST_Response( array( 'ok' => true ), 200 );
}

/**
 * Clean a browser language to a short primary subtag.
 *
 * @param mixed $raw Raw value.
 * @return string
 */
function lynbro_analytics_clean_lang( $raw ) {
	$lang = strtolower( sanitize_text_field( (string) $raw ) );
	$lang = preg_replace( '/[^a-z\-]/', '', $lang );
	$lang = (string) strtok( (string) $lang, '-' );
	if ( '' === $lang || strlen( $lang ) > 8 ) {
		return '';
	}
	return $lang;
}

/**
 * Clean a referrer into a host bucket; drops same-host referrers and any path.
 *
 * Referrer spam (built-in list) and the hosts the owner listed under "Ignore
 * these referrers" come back as '' too, like an internal link.
 *
 * @param mixed $raw Raw referrer URL.
 * @return string Host (max 120 chars) or '' for none/internal/spam/ignored.
 */
function lynbro_analytics_clean_referrer( $raw ) {
	list( $verdict, $host ) = lynbro_analytics_referrer_verdict( $raw );
	return 'external' === $verdict ? $host : '';
}

/**
 * Number of page views in a batch.
 *
 * @param array<int,mixed> $events Raw events.
 * @return int
 */
function lynbro_analytics_count_pageviews( $events ) {
	$n = 0;
	foreach ( (array) $events as $event ) {
		if ( is_array( $event ) && 'pageview' === ( $event['t'] ?? '' ) ) {
			++$n;
		}
	}
	return $n;
}

/**
 * Handle one aggregate event.
 *
 * @param string              $type   Event type.
 * @param array<string,mixed> $event  Raw event.
 * @param string              $device Device class.
 * @param string              $os     OS family.
 * @return void
 */
function lynbro_analytics_handle_aggregate( $type, $event, $device, $os ) {
	switch ( $type ) {
		case 'pageview':
			list( $verdict, $host ) = lynbro_analytics_referrer_verdict( $event['r'] ?? '' );
			if ( 'spam' === $verdict ) {
				// Referrer spam comes from bots: not a visit, counted as filtered.
				lynbro_analytics_record_bots( 1 );
				break;
			}
			lynbro_analytics_record_pageview(
				array(
					'path'     => lynbro_analytics_normalize_path( (string) ( $event['u'] ?? '' ) ),
					'referrer' => 'external' === $verdict ? $host : '',
					'device'   => $device,
					'os'       => $os,
					'lang'     => lynbro_analytics_clean_lang( $event['lang'] ?? '' ),
					'screen'   => lynbro_analytics_clean_screen( $event['s'] ?? '' ),
					'campaign' => lynbro_analytics_campaign_from_url( (string) ( $event['u'] ?? '' ) ),
					'country'  => lynbro_analytics_country(),
					// An ignored referrer, or another host of this site (a language
					// subdomain), is treated like an internal link: not a new visit.
					'is_new'   => ! empty( $event['new'] ) && ! in_array( $verdict, array( 'ignored', 'internal' ), true ),
				)
			);
			break;

		case 'engagement':
			$scroll = isset( $event['sd'] ) ? max( -1, min( 100, (int) $event['sd'] ) ) : -1;
			$active = isset( $event['at'] ) ? max( -1, min( 3600, (int) $event['at'] ) ) : -1;
			$clicks = isset( $event['c'] ) ? max( 0, min( 1000, (int) $event['c'] ) ) : 0;
			lynbro_analytics_record_engagement(
				lynbro_analytics_normalize_path( (string) ( $event['u'] ?? '' ) ),
				$scroll,
				$active,
				$clicks,
				! empty( $event['m'] )
			);
			break;

		case 'funnel':
			$fid  = sanitize_key( (string) ( $event['f'] ?? '' ) );
			$step = isset( $event['st'] ) ? (int) $event['st'] : -1;
			$time = isset( $event['ts'] ) ? max( 0, min( 3600, (int) $event['ts'] ) ) : 0;
			if ( '' !== $fid && lynbro_analytics_funnel_step_valid( $fid, $step ) ) {
				lynbro_analytics_record_funnel_step( $fid, $step, $time );
			}
			break;

		case 'goal':
			// Lead funnel goals the browser may report. A form submission is counted
			// by the server when Lynbro Forms accepts it, never from the browser.
			$goal  = sanitize_key( (string) ( $event['g'] ?? '' ) );
			// Dots are kept for host names (outbound) and file names (download).
			$label = strtolower( (string) preg_replace( '/[^a-zA-Z0-9_|.\-]/', '', (string) ( $event['l'] ?? '' ) ) );
			if ( 'outbound' === $goal && lynbro_analytics_is_own_host( $label ) ) {
				break;
			}
			if ( in_array( $goal, lynbro_analytics_client_goals(), true ) && '' !== $label ) {
				lynbro_analytics_record_goal( $goal, substr( $label, 0, 64 ) );
			}
			break;

		case 'form':
			$form  = sanitize_key( (string) ( $event['fm'] ?? '' ) );
			$field = sanitize_key( (string) ( $event['fd'] ?? '' ) );
			$kind  = ( isset( $event['k'] ) && 'abandon' === $event['k'] ) ? 'abandon' : 'focus';
			if ( '' !== $form && '' !== $field ) {
				lynbro_analytics_record_form_field( $form, $field, $kind );
			}
			break;
	}
}

/**
 * Goal names the browser may report.
 *
 * cta / contact / form_start come from the tracker itself; booking_open,
 * booking_close and booking_booked from Lynbro Booking Embed through
 * window.lynbroAnalytics.goal(). booking_booked is sent once, when the booking
 * page posts a whitelisted success message; like every browser goal it is a
 * count, not proof (submissions of our own forms stay server-side).
 * Add your own with the `lynbro_analytics_client_goals` filter. Submissions
 * (form_submit, form_held) are counted by the server only and can never be added.
 *
 * @return array<int,string>
 */
function lynbro_analytics_client_goals() {
	$goals = (array) apply_filters( 'lynbro_analytics_client_goals', array( 'cta', 'contact', 'form_start', 'booking_open', 'booking_close', 'booking_booked', 'outbound', 'download' ) );
	$goals = array_map( 'sanitize_key', array_map( 'strval', $goals ) );
	return array_values( array_diff( array_filter( $goals ), array( 'form_submit', 'form_held' ) ) );
}

/**
 * Handle one consent-gated journey event.
 *
 * @param int                 $session_id Session row id.
 * @param array<string,mixed> $event      Raw event.
 * @return void
 */
function lynbro_analytics_handle_journey( $session_id, $event ) {
	$type  = sanitize_key( (string) ( $event['t'] ?? '' ) );
	$seq   = isset( $event['seq'] ) ? max( 0, min( 60000, (int) $event['seq'] ) ) : 0;
	$url   = lynbro_analytics_normalize_path( (string) ( $event['u'] ?? '' ) );
	$label = substr( sanitize_text_field( (string) ( $event['l'] ?? '' ) ), 0, 120 );
	$val   = isset( $event['v'] ) ? max( -100000, min( 100000, (int) $event['v'] ) ) : 0;

	lynbro_analytics_journey_event( $session_id, $seq, $type, $url, $label, $val );
}

/**
 * Clean a screen-size into a coarse width bucket (e.g. 'w1280').
 *
 * @param mixed $raw Raw screen width (int) or 'WxH' string.
 * @return string
 */
function lynbro_analytics_clean_screen( $raw ) {
	$w = 0;
	if ( is_numeric( $raw ) ) {
		$w = (int) $raw;
	} else {
		$parts = explode( 'x', strtolower( (string) $raw ) );
		$w     = isset( $parts[0] ) ? (int) $parts[0] : 0;
	}
	if ( $w <= 0 || $w > 10000 ) {
		return '';
	}
	// Bucket to common breakpoints.
	$buckets = array( 360, 414, 768, 1024, 1280, 1440, 1920, 2560 );
	$pick    = $buckets[0];
	foreach ( $buckets as $b ) {
		if ( $w >= $b ) {
			$pick = $b;
		}
	}
	return 'w' . $pick;
}
