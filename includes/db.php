<?php
/**
 * Storage layer: custom tables, schema (dbDelta), and writers/readers.
 *
 * Two privacy tiers, two storage shapes (this mirrors the cookie plugin's
 * stats.php pattern of aggregated daily counters):
 *
 *   ALWAYS-ON AGGREGATE (cookieless, no consent required — aggregated audience
 *   measurement). Never a per-visitor row, never an IP, never personal data:
 *     - {prefix}lynbro_analytics_daily   one row per UTC day: visit/pageview/...
 *       counters + JSON distributions (referrers, devices, OS, lang, screen).
 *     - {prefix}lynbro_analytics_pages   one row per (day, page) with pageviews,
 *       scroll-depth sum/count, active-time sum/count, clicks.
 *     - {prefix}lynbro_analytics_funnel  one row per (day, funnel, step) with the
 *       reached count + drop count + time-on-step sum/count → drop-off %.
 *     - {prefix}lynbro_analytics_forms   one row per (day, form, field) with the
 *       focus/abandon counts (NEVER any field VALUES).
 *
 *   CONSENT-GATED JOURNEY (only written after WP Consent API `statistics` is
 *   granted; sampled + purged):
 *     - {prefix}lynbro_analytics_sessions  id, salted hash (de-dup only, NO IP),
 *       first/last seen, device/os/lang, exit url.
 *     - {prefix}lynbro_analytics_events    session_id, ordered step in the path,
 *       type, url, label, value (bounded int), ts.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

// This storage layer builds every query with $wpdb->prepare(); the only
// interpolated tokens are table names derived from $wpdb->prefix (never user
// input). The InterpolatedNotPrepared sniff cannot see through the helper, so
// it is disabled file-wide here with that justification.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Current schema version (bump to trigger a dbDelta upgrade).
 */
if ( ! defined( 'LYNBRO_ANALYTICS_DB_VERSION' ) ) {
	define( 'LYNBRO_ANALYTICS_DB_VERSION', '5' );
}

/**
 * Fully-qualified table names.
 *
 * @param string $which One of: daily, pages, funnel, forms, goals, sessions, events.
 * @return string
 */
function lynbro_analytics_table( $which ) {
	global $wpdb;
	$map = array(
		'daily'    => 'lynbro_analytics_daily',
		'pages'    => 'lynbro_analytics_pages',
		'funnel'   => 'lynbro_analytics_funnel',
		'forms'    => 'lynbro_analytics_forms',
		'goals'    => 'lynbro_analytics_goals',
		'sessions' => 'lynbro_analytics_sessions',
		'events'   => 'lynbro_analytics_events',
		'dims'     => 'lynbro_analytics_dims',
		'live'     => 'lynbro_analytics_live',
	);
	$name = isset( $map[ $which ] ) ? $map[ $which ] : 'lynbro_analytics_daily';
	return $wpdb->prefix . $name;
}

/**
 * Create / upgrade all tables via dbDelta.
 *
 * @return void
 */
function lynbro_analytics_db_install() {
	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset_collate = $wpdb->get_charset_collate();
	$daily           = lynbro_analytics_table( 'daily' );
	$pages           = lynbro_analytics_table( 'pages' );
	$funnel          = lynbro_analytics_table( 'funnel' );
	$forms           = lynbro_analytics_table( 'forms' );
	$sessions        = lynbro_analytics_table( 'sessions' );
	$events          = lynbro_analytics_table( 'events' );

	// dbDelta requires two spaces before PRIMARY KEY and a specific layout.
	$sql = array();

	// Aggregate daily counters + JSON distributions.
	$sql[] = "CREATE TABLE {$daily} (
		stat_date DATE NOT NULL,
		visits BIGINT UNSIGNED NOT NULL DEFAULT 0,
		pageviews BIGINT UNSIGNED NOT NULL DEFAULT 0,
		sessions BIGINT UNSIGNED NOT NULL DEFAULT 0,
		clicks BIGINT UNSIGNED NOT NULL DEFAULT 0,
		scroll_sum BIGINT UNSIGNED NOT NULL DEFAULT 0,
		scroll_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
		active_sum BIGINT UNSIGNED NOT NULL DEFAULT 0,
		active_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
		bots BIGINT UNSIGNED NOT NULL DEFAULT 0,
		data LONGTEXT NOT NULL,
		PRIMARY KEY  (stat_date)
	) {$charset_collate};";

	// Per-page aggregate (top pages, scroll, time-on-page).
	$sql[] = "CREATE TABLE {$pages} (
		stat_date DATE NOT NULL,
		page_hash CHAR(32) NOT NULL,
		page_url VARCHAR(190) NOT NULL DEFAULT '',
		pageviews BIGINT UNSIGNED NOT NULL DEFAULT 0,
		clicks BIGINT UNSIGNED NOT NULL DEFAULT 0,
		scroll_sum BIGINT UNSIGNED NOT NULL DEFAULT 0,
		scroll_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
		active_sum BIGINT UNSIGNED NOT NULL DEFAULT 0,
		active_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (stat_date,page_hash)
	) {$charset_collate};";

	// Funnel step counts (drop-off rate).
	$sql[] = "CREATE TABLE {$funnel} (
		stat_date DATE NOT NULL,
		funnel_id VARCHAR(64) NOT NULL,
		step_idx SMALLINT UNSIGNED NOT NULL DEFAULT 0,
		reached BIGINT UNSIGNED NOT NULL DEFAULT 0,
		time_sum BIGINT UNSIGNED NOT NULL DEFAULT 0,
		time_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (stat_date,funnel_id,step_idx)
	) {$charset_collate};";

	// Form-field abandonment aggregate (NO field values, only counts).
	$sql[] = "CREATE TABLE {$forms} (
		stat_date DATE NOT NULL,
		form_id VARCHAR(64) NOT NULL,
		field_id VARCHAR(64) NOT NULL,
		focused BIGINT UNSIGNED NOT NULL DEFAULT 0,
		abandoned BIGINT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (stat_date,form_id,field_id)
	) {$charset_collate};";

	// Lead funnel goals: CTA clicks by placement, phone/mail clicks, form starts and
	// accepted form submissions. Counts only.
	$goals = lynbro_analytics_table( 'goals' );
	$sql[] = "CREATE TABLE {$goals} (
		stat_date DATE NOT NULL,
		goal VARCHAR(24) NOT NULL,
		label VARCHAR(80) NOT NULL DEFAULT '',
		hits BIGINT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (stat_date,goal,label)
	) {$charset_collate};";

	// Audience mix per day (device, OS, language, screen, referrer), one row per
	// value so every hit is one atomic increment. Until DB version 4 this lived in
	// the daily row's JSON `data`, rewritten on every new visit: two visits at the
	// same moment lost one of them, and every visit locked that one row.
	$dims  = lynbro_analytics_table( 'dims' );
	$sql[] = "CREATE TABLE {$dims} (
		stat_date DATE NOT NULL,
		dim VARCHAR(12) NOT NULL,
		dkey VARCHAR(100) NOT NULL DEFAULT '',
		hits BIGINT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (stat_date,dim,dkey)
	) {$charset_collate};";

	// "Right now": page views and visits per minute and page, kept for an hour.
	$live  = lynbro_analytics_table( 'live' );
	$sql[] = "CREATE TABLE {$live} (
		minute INT UNSIGNED NOT NULL,
		page_hash CHAR(32) NOT NULL,
		page_url VARCHAR(190) NOT NULL DEFAULT '',
		views INT UNSIGNED NOT NULL DEFAULT 0,
		visits INT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (minute,page_hash)
	) {$charset_collate};";

	// Consent-gated sessions (salted hash for de-dup only, NO IP stored).
	$sql[] = "CREATE TABLE {$sessions} (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		sid_hash CHAR(40) NOT NULL,
		first_seen DATETIME NOT NULL,
		last_seen DATETIME NOT NULL,
		device VARCHAR(16) NOT NULL DEFAULT '',
		os VARCHAR(16) NOT NULL DEFAULT '',
		lang VARCHAR(8) NOT NULL DEFAULT '',
		exit_url VARCHAR(190) NOT NULL DEFAULT '',
		PRIMARY KEY  (id),
		UNIQUE KEY sid_hash (sid_hash),
		KEY last_seen (last_seen)
	) {$charset_collate};";

	// Consent-gated ordered journey events.
	$sql[] = "CREATE TABLE {$events} (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		session_id BIGINT UNSIGNED NOT NULL,
		seq SMALLINT UNSIGNED NOT NULL DEFAULT 0,
		event_type VARCHAR(24) NOT NULL,
		url VARCHAR(190) NOT NULL DEFAULT '',
		label VARCHAR(120) NOT NULL DEFAULT '',
		val INT NOT NULL DEFAULT 0,
		created_at DATETIME NOT NULL,
		PRIMARY KEY  (id),
		KEY session_id (session_id),
		KEY created_at (created_at)
	) {$charset_collate};";

	foreach ( $sql as $statement ) {
		dbDelta( $statement );
	}

	update_option( 'lynbro_analytics_db_version', LYNBRO_ANALYTICS_DB_VERSION );
}

/**
 * Cheap guard run on admin_init: ensure the schema is current.
 *
 * @return void
 */
function lynbro_analytics_db_maybe_upgrade() {
	if ( get_option( 'lynbro_analytics_db_version' ) !== LYNBRO_ANALYTICS_DB_VERSION ) {
		lynbro_analytics_db_install();
	}
}
// init, not admin_init: on a network the plugin may be network-activated, which
// runs no activation on subsites, and a subsite's tables would only appear once
// someone opened its admin — every write before that failed. One autoloaded
// option read per request; the install runs once per site.
add_action( 'init', 'lynbro_analytics_db_maybe_upgrade' );

/* -------------------------------------------------------------------------
 * User-Agent classification (server-side; no UA is ever stored).
 * Mirrors the cookie plugin's stats.php classifiers.
 * ---------------------------------------------------------------------- */

/**
 * Classify a User-Agent into desktop|tablet|mobile.
 *
 * @param string $ua User-Agent header.
 * @return string
 */
function lynbro_analytics_device_class( $ua ) {
	$ua = strtolower( (string) $ua );
	if ( '' === $ua ) {
		return 'desktop';
	}
	if ( false !== strpos( $ua, 'ipad' ) || false !== strpos( $ua, 'tablet' ) || ( false !== strpos( $ua, 'android' ) && false === strpos( $ua, 'mobile' ) ) ) {
		return 'tablet';
	}
	if ( false !== strpos( $ua, 'mobi' ) || false !== strpos( $ua, 'iphone' ) || false !== strpos( $ua, 'ipod' ) ) {
		return 'mobile';
	}
	return 'desktop';
}

/**
 * Classify a User-Agent into an OS family.
 *
 * @param string $ua User-Agent header.
 * @return string
 */
function lynbro_analytics_os_family( $ua ) {
	$ua = strtolower( (string) $ua );
	if ( false !== strpos( $ua, 'android' ) ) {
		return 'android';
	}
	if ( false !== strpos( $ua, 'iphone' ) || false !== strpos( $ua, 'ipad' ) || false !== strpos( $ua, 'ipod' ) ) {
		return 'ios';
	}
	if ( false !== strpos( $ua, 'windows' ) ) {
		return 'windows';
	}
	if ( false !== strpos( $ua, 'mac os' ) || false !== strpos( $ua, 'macintosh' ) ) {
		return 'macos';
	}
	if ( false !== strpos( $ua, 'linux' ) || false !== strpos( $ua, 'cros' ) || false !== strpos( $ua, 'x11' ) ) {
		return 'linux';
	}
	return 'other';
}

/**
 * Normalise a path to a short, storable key (bounded length; from the query
 * string only what plain permalinks need: numeric WordPress ids, and a post type
 * or tag that exists on this site). A path segment that carries an e-mail address
 * or an access token (/unsubscribe/jane@example.com/) is replaced by "_removed_".
 *
 * @param string $url Raw URL or path from the beacon.
 * @return string Path beginning with '/', max 190 chars.
 */
function lynbro_analytics_normalize_path( $url ) {
	$url  = (string) $url;
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( '' === $path ) {
		$path = '/';
	}
	$path = '/' . ltrim( $path, '/' );
	$path = implode(
		'/',
		array_map(
			static function ( $segment ) {
				return lynbro_analytics_segment_is_private( $segment ) ? '_removed_' : $segment;
			},
			explode( '/', $path )
		)
	);
	// Sites on plain permalinks tell their pages apart only by the query
	// (/?p=12, /?page_id=7). Keep those WordPress ids, never anything else.
	$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
	if ( '' !== $query ) {
		$args = array();
		wp_parse_str( $query, $args );
		$keep = array();
		foreach ( array( 'p', 'page_id', 'attachment_id', 'cat', 'author', 'm', 'paged' ) as $key ) {
			if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && preg_match( '/^\d{1,20}$/', (string) $args[ $key ] ) ) {
				$keep[ $key ] = (string) $args[ $key ];
			}
		}
		// Words are kept only when they name something this site has.
		$post_type = isset( $args['post_type'] ) && is_string( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : '';
		if ( '' !== $post_type && post_type_exists( $post_type ) ) {
			$keep['post_type'] = $post_type;
		}
		$tag = isset( $args['tag'] ) && is_string( $args['tag'] ) ? sanitize_title( $args['tag'] ) : '';
		if ( '' !== $tag && term_exists( $tag, 'post_tag' ) ) {
			$keep['tag'] = substr( $tag, 0, 40 );
		}
		if ( $keep ) {
			$path .= '?' . http_build_query( $keep, '', '&' );
		}
	}
	if ( strlen( $path ) > 190 ) {
		$path = substr( $path, 0, 190 );
	}
	return $path;
}

/**
 * Whether one segment of a page path carries an e-mail address or an access token
 * (UUID, or a long word that keeps switching between letters and digits).
 *
 * @param string $segment Path segment, URL-encoded or not.
 * @return bool
 */
function lynbro_analytics_segment_is_private( $segment ) {
	$segment = strtolower( rawurldecode( (string) $segment ) );
	if ( false !== strpos( $segment, '@' ) || preg_match( '/[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}/', $segment ) ) {
		return true;
	}
	foreach ( preg_split( '/[^a-z0-9]+/', $segment ) as $word ) {
		if ( strlen( $word ) >= 20 && preg_match_all( '/[a-z](?=\d)|\d(?=[a-z])/', $word ) >= 4 ) {
			return true;
		}
	}
	return false;
}

/**
 * Bring a campaign name to the form names are compared in: lower case, safe
 * characters, at most 32.
 *
 * @param string $raw Name from the settings or from a URL.
 * @return string
 */
function lynbro_analytics_campaign_slug( $raw ) {
	$v = strtolower( remove_accents( trim( (string) $raw ) ) );
	$v = trim( (string) preg_replace( '/[^a-z0-9._+\-]+/', '-', $v ), '-' );
	return substr( $v, 0, 32 );
}

/**
 * Channel names that are counted on every site: sources and media in common use.
 *
 * @return array<int,string>
 */
function lynbro_analytics_campaign_channels() {
	return array(
		// Sources.
		'newsletter', 'google', 'bing', 'duckduckgo', 'yahoo', 'ecosia', 'yandex', 'chatgpt.com', 'perplexity', 'facebook', 'fb', 'instagram',
		'ig', 'threads', 'messenger', 'whatsapp', 'telegram', 'linkedin', 'x', 'twitter', 'youtube', 'tiktok', 'pinterest', 'reddit',
		'snapchat', 'mastodon', 'bluesky', 'producthunt', 'hackernews', 'github', 'mailchimp', 'brevo', 'klaviyo', 'mailerlite', 'hubspot',
		'website', 'app', 'flyer', 'poster', 'partner',
		// Media.
		'email', 'e-mail', 'mail', 'cpc', 'ppc', 'cpm', 'paid', 'paidsearch', 'paid-search', 'paid_search', 'paidsocial', 'paid-social', 'paid_social',
		'organic', 'social', 'referral', 'affiliate', 'display', 'banner', 'video', 'push', 'sms', 'qr', 'qrcode', 'print', 'post', 'story', 'bio', 'link',
	);
}

/**
 * The only names a campaign can be counted under: the common channels above and
 * the names the site owner wrote in Settings → "Campaign names".
 *
 * @return array<string,string> Comparison form => the same name, taken from the list.
 */
function lynbro_analytics_campaign_names() {
	$own = lynbro_analytics_parse_campaign_names( (string) lynbro_analytics_get_option( 'campaign_names', '' ) );
	/**
	 * Filter the campaign names this site counts. Names of channels and campaigns
	 * only; whatever is not in this list is counted as "other".
	 *
	 * @param array<int,string> $names Names.
	 */
	$names = (array) apply_filters( 'lynbro_analytics_campaign_names', array_merge( lynbro_analytics_campaign_channels(), $own ) );
	$out   = array();
	foreach ( $names as $name ) {
		$slug = is_scalar( $name ) ? lynbro_analytics_campaign_slug( (string) $name ) : '';
		if ( '' !== $slug ) {
			$out[ $slug ] = $slug;
		}
	}
	return $out;
}

/**
 * The campaign a visit came from, matched against the site's list of names.
 *
 * `utm_source` (or `ref`, which many newsletters and directories add) names the
 * source; `utm_medium` and `utm_campaign` are optional. The text in the URL is only
 * compared with lynbro_analytics_campaign_names(): what is returned, and therefore
 * stored, is the name from that list, or the word "other". Text a sender or a
 * visitor puts into the URL never reaches the database.
 *
 * @param string $url Landing URL or path with its query string.
 * @return string "source|medium|campaign", or '' when the URL has no source tag.
 */
function lynbro_analytics_campaign_from_url( $url ) {
	if ( ! lynbro_analytics_get_option( 'campaign_tags', 1 ) ) {
		return '';
	}
	$query = (string) wp_parse_url( (string) $url, PHP_URL_QUERY );
	if ( '' === $query ) {
		return '';
	}
	$args = array();
	wp_parse_str( $query, $args );
	$names = lynbro_analytics_campaign_names();
	$match = static function ( $key ) use ( $args, $names ) {
		$sent = isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) ? trim( (string) $args[ $key ] ) : '';
		if ( '' === $sent ) {
			return '';
		}
		$slug = lynbro_analytics_campaign_slug( $sent );
		return isset( $names[ $slug ] ) ? $names[ $slug ] : 'other';
	};
	$source = $match( 'utm_source' );
	if ( '' === $source ) {
		$source = $match( 'ref' );
	}
	if ( '' === $source ) {
		return '';
	}
	return $source . '|' . $match( 'utm_medium' ) . '|' . $match( 'utm_campaign' );
}

/* -------------------------------------------------------------------------
 * Aggregate writers (always-on layer).
 * ---------------------------------------------------------------------- */

/**
 * Record one aggregated pageview hit and its signals into the daily + page rows.
 *
 * All inputs are pre-sanitised by the REST layer. Uses INSERT ... ON DUPLICATE
 * KEY UPDATE like the cookie plugin, plus a read-modify-write of the JSON
 * distributions on the daily row.
 *
 * @param array<string,mixed> $hit {
 *     @type string $path     Normalised path.
 *     @type string $referrer Referrer host bucket ('' if none/internal).
 *     @type string $device   desktop|tablet|mobile.
 *     @type string $os       OS family.
 *     @type string $lang     Primary language subtag.
 *     @type string $screen   Screen width bucket (e.g. 'w1280').
 *     @type string $campaign "source|medium|campaign", names from the site's list ('' if none).
 *     @type string $country  Two-letter country from a proxy header ('' if none).
 *     @type bool   $is_new   Whether this is a new session (counts visits/sessions).
 * }
 * @return void
 */
function lynbro_analytics_record_pageview( $hit ) {
	global $wpdb;

	$daily = lynbro_analytics_table( 'daily' );
	$pages = lynbro_analytics_table( 'pages' );
	$date  = gmdate( 'Y-m-d' );
	$is_new = ! empty( $hit['is_new'] ) ? 1 : 0;

	// Daily scalar counters upsert.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table from $wpdb->prefix; values bound via prepare().
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$daily} (stat_date, visits, pageviews, sessions, data)
				VALUES (%s, %d, 1, %d, %s)
				ON DUPLICATE KEY UPDATE
					visits = visits + %d,
					pageviews = pageviews + 1,
					sessions = sessions + %d",
			$date,
			$is_new,
			$is_new,
			wp_json_encode( array() ),
			$is_new,
			$is_new
		)
	);

	// Audience mix, counted once per new visit.
	if ( $is_new ) {
		$device = in_array( $hit['device'], array( 'desktop', 'tablet', 'mobile' ), true ) ? $hit['device'] : 'desktop';
		$os     = in_array( $hit['os'], array( 'windows', 'macos', 'linux', 'android', 'ios', 'other' ), true ) ? $hit['os'] : 'other';
		lynbro_analytics_count_dim( $date, 'device', $device );
		lynbro_analytics_count_dim( $date, 'os', $os );
		foreach ( array( 'lang', 'screen', 'referrer', 'campaign', 'country' ) as $dist ) {
			if ( isset( $hit[ $dist ] ) && '' !== (string) $hit[ $dist ] ) {
				lynbro_analytics_count_dim( $date, $dist, (string) $hit[ $dist ] );
			}
		}
	}

	lynbro_analytics_record_live( $hit['path'], $is_new );

	// Per-page row.
	$path = $hit['path'];
	$hash = md5( $path );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table from $wpdb->prefix; values bound via prepare().
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$pages} (stat_date, page_hash, page_url, pageviews)
				VALUES (%s, %s, %s, 1)
				ON DUPLICATE KEY UPDATE pageviews = pageviews + 1",
			$date,
			$hash,
			$path
		)
	);
}

/**
 * Most distinct values one dimension keeps per day. Language and screen are
 * bucketed already; the cap is for referrer hosts, so a spam run of made-up
 * hosts cannot grow the table without end. Hosts already counted that day
 * keep counting.
 */
if ( ! defined( 'LYNBRO_ANALYTICS_DIM_CAP' ) ) {
	define( 'LYNBRO_ANALYTICS_DIM_CAP', 500 );
}

/**
 * Add one to a day's audience-mix value (one atomic statement for a known value).
 *
 * @param string $date  Y-m-d.
 * @param string $dim   device|os|lang|screen|referrer|campaign|country.
 * @param string $value Value, cut to 100 characters.
 * @return void
 */
function lynbro_analytics_count_dim( $date, $dim, $value ) {
	global $wpdb;

	$table = lynbro_analytics_table( 'dims' );
	$value = substr( (string) $value, 0, 100 );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- atomic counter; table from $wpdb->prefix; values bound via prepare().
	$known = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET hits = hits + 1 WHERE stat_date = %s AND dim = %s AND dkey = %s", $date, $dim, $value ) );
	if ( $known ) {
		return;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- primary-key range count; table from $wpdb->prefix.
	$distinct = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE stat_date = %s AND dim = %s", $date, $dim ) );
	if ( $distinct >= (int) LYNBRO_ANALYTICS_DIM_CAP ) {
		return;
	}
	// Two first hits of the same new value at once: the second one adds to the first.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- atomic upsert; table from $wpdb->prefix; values bound via prepare().
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (stat_date, dim, dkey, hits) VALUES (%s, %s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1", $date, $dim, $value ) );
}

/**
 * Count a page view in the current minute (the "Right now" panel). Rows older
 * than an hour are removed now and then, by the same request, in one indexed delete.
 *
 * @param string $path   Normalised path.
 * @param int    $is_new 1 when the page view starts a visit.
 * @return void
 */
function lynbro_analytics_record_live( $path, $is_new ) {
	global $wpdb;
	$table  = lynbro_analytics_table( 'live' );
	$minute = (int) floor( time() / 60 );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- atomic upsert; table from $wpdb->prefix; values bound via prepare().
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (minute, page_hash, page_url, views, visits) VALUES (%d, %s, %s, 1, %d) ON DUPLICATE KEY UPDATE views = views + 1, visits = visits + %d", $minute, md5( (string) $path ), (string) $path, (int) $is_new, (int) $is_new ) );
	if ( 0 === wp_rand( 0, 49 ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- bounded clean-up on the primary key; table from $wpdb->prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE minute < %d", $minute - 60 ) );
	}
}

/**
 * The last minutes: page views, visits and the pages being read.
 *
 * @param int $minutes How far back (1–60).
 * @return array{views:int,visits:int,pages:array<string,int>}
 */
function lynbro_analytics_live( $minutes = 30 ) {
	global $wpdb;
	$table   = lynbro_analytics_table( 'live' );
	$minutes = max( 1, min( 60, (int) $minutes ) );
	$since   = (int) floor( time() / 60 ) - $minutes + 1;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- small live table; table from $wpdb->prefix.
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT page_url, SUM(views) AS views, SUM(visits) AS visits FROM {$table} WHERE minute >= %d GROUP BY page_url ORDER BY views DESC", $since ) );
	$out  = array(
		'views'  => 0,
		'visits' => 0,
		'pages'  => array(),
	);
	foreach ( $rows as $r ) {
		$out['views']  += (int) $r->views;
		$out['visits'] += (int) $r->visits;
		$out['pages'][ (string) $r->page_url ] = (int) $r->views;
	}
	return $out;
}

/**
 * Record page-level engagement (scroll depth %, active time, click count) for a
 * page. Bounded values from the REST layer.
 *
 * @param string $path     Normalised path.
 * @param int    $scroll   Max scroll depth 0..100, or -1 to skip.
 * @param int    $active   Active time-on-page in seconds (0..3600), or -1 to skip.
 * @param int    $clicks   Click count on this page (0..1000).
 * @param bool   $more     A later report of the same page view: adds to the sums, is not another sample.
 * @return void
 */
function lynbro_analytics_record_engagement( $path, $scroll, $active, $clicks, $more = false ) {
	global $wpdb;

	$daily = lynbro_analytics_table( 'daily' );
	$pages = lynbro_analytics_table( 'pages' );
	$date  = gmdate( 'Y-m-d' );
	$hash  = md5( $path );

	$has_scroll = ( $scroll >= 0 ) ? 1 : 0;
	$scroll_v   = $has_scroll ? $scroll : 0;
	$has_active = ( $active >= 0 ) ? 1 : 0;
	$active_v   = $has_active ? $active : 0;
	$clicks     = max( 0, $clicks );
	if ( $more ) {
		$has_scroll = 0;
		$has_active = 0;
	}

	// Daily engagement sums.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table from $wpdb->prefix; values bound via prepare().
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$daily} (stat_date, clicks, scroll_sum, scroll_count, active_sum, active_count, data)
				VALUES (%s, %d, %d, %d, %d, %d, %s)
				ON DUPLICATE KEY UPDATE
					clicks = clicks + %d,
					scroll_sum = scroll_sum + %d,
					scroll_count = scroll_count + %d,
					active_sum = active_sum + %d,
					active_count = active_count + %d",
			$date,
			$clicks,
			$scroll_v,
			$has_scroll,
			$active_v,
			$has_active,
			wp_json_encode( array() ),
			$clicks,
			$scroll_v,
			$has_scroll,
			$active_v,
			$has_active
		)
	);

	// Per-page engagement sums.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table from $wpdb->prefix; values bound via prepare().
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$pages} (stat_date, page_hash, page_url, clicks, scroll_sum, scroll_count, active_sum, active_count)
				VALUES (%s, %s, %s, %d, %d, %d, %d, %d)
				ON DUPLICATE KEY UPDATE
					clicks = clicks + %d,
					scroll_sum = scroll_sum + %d,
					scroll_count = scroll_count + %d,
					active_sum = active_sum + %d,
					active_count = active_count + %d",
			$date,
			$hash,
			$path,
			$clicks,
			$scroll_v,
			$has_scroll,
			$active_v,
			$has_active,
			$clicks,
			$scroll_v,
			$has_scroll,
			$active_v,
			$has_active
		)
	);
}

/**
 * Increment a funnel step's reached counter (and optional time-on-step).
 *
 * @param string $funnel_id Funnel id (sanitised key).
 * @param int    $step_idx  Zero-based step index.
 * @param int    $time      Time on step in seconds (0..3600), 0 to skip.
 * @return void
 */
function lynbro_analytics_record_funnel_step( $funnel_id, $step_idx, $time ) {
	global $wpdb;

	$table   = lynbro_analytics_table( 'funnel' );
	$date    = gmdate( 'Y-m-d' );
	$time    = ( $time > 0 && $time <= 3600 ) ? $time : 0;
	$has_t   = $time > 0 ? 1 : 0;

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table from $wpdb->prefix; values bound via prepare().
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table} (stat_date, funnel_id, step_idx, reached, time_sum, time_count)
				VALUES (%s, %s, %d, 1, %d, %d)
				ON DUPLICATE KEY UPDATE
					reached = reached + 1,
					time_sum = time_sum + %d,
					time_count = time_count + %d",
			$date,
			$funnel_id,
			$step_idx,
			$time,
			$has_t,
			$time,
			$has_t
		)
	);
}

/**
 * Record an aggregated form-field event (focus or abandon). NEVER stores values.
 *
 * @param string $form_id  Form id (sanitised key).
 * @param string $field_id Field id (sanitised key).
 * @param string $kind     'focus' or 'abandon'.
 * @return void
 */
function lynbro_analytics_record_form_field( $form_id, $field_id, $kind ) {
	global $wpdb;

	$table = lynbro_analytics_table( 'forms' );
	$date  = gmdate( 'Y-m-d' );
	$foc   = ( 'focus' === $kind ) ? 1 : 0;
	$aba   = ( 'abandon' === $kind ) ? 1 : 0;

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table from $wpdb->prefix; values bound via prepare().
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table} (stat_date, form_id, field_id, focused, abandoned)
				VALUES (%s, %s, %s, %d, %d)
				ON DUPLICATE KEY UPDATE
					focused = focused + %d,
					abandoned = abandoned + %d",
			$date,
			$form_id,
			$field_id,
			$foc,
			$aba,
			$foc,
			$aba
		)
	);
}

/**
 * Add page views that were filtered as bots (crawler or headless user-agent,
 * navigator.webdriver, referrer spam) to today's count. Nothing else about the
 * request is kept.
 *
 * @param int $n Page views filtered.
 * @return void
 */
function lynbro_analytics_record_bots( $n ) {
	global $wpdb;
	$n = max( 0, min( 100, (int) $n ) );
	if ( $n < 1 ) {
		return;
	}
	$daily = lynbro_analytics_table( 'daily' );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table from $wpdb->prefix; values bound via prepare().
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$daily} (stat_date, bots, data) VALUES (%s, %d, %s)
				ON DUPLICATE KEY UPDATE bots = bots + %d",
			gmdate( 'Y-m-d' ),
			$n,
			wp_json_encode( array() ),
			$n
		)
	);
}

/* -------------------------------------------------------------------------
 * Consent-gated journey writers.
 * ---------------------------------------------------------------------- */

/**
 * Resolve (or create) a session row from a salted hash. The hash is the only
 * link to a visitor and is derived from a random client session token + salt;
 * NO IP is ever stored.
 *
 * @param string $sid_hash 40-char salted hash.
 * @param string $device   Device class.
 * @param string $os       OS family.
 * @param string $lang     Language subtag.
 * @return int Session row id (0 on failure).
 */
function lynbro_analytics_journey_session( $sid_hash, $device, $os, $lang ) {
	global $wpdb;

	$table = lynbro_analytics_table( 'sessions' );
	$now   = gmdate( 'Y-m-d H:i:s' );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table from $wpdb->prefix; bound via prepare().
	$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE sid_hash = %s", $sid_hash ) );
	if ( $id ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- touch last_seen.
		$wpdb->update( $table, array( 'last_seen' => $now ), array( 'id' => (int) $id ), array( '%s' ), array( '%d' ) );
		return (int) $id;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- insert session.
	$wpdb->insert(
		$table,
		array(
			'sid_hash'   => $sid_hash,
			'first_seen' => $now,
			'last_seen'  => $now,
			'device'     => $device,
			'os'         => $os,
			'lang'       => $lang,
		),
		array( '%s', '%s', '%s', '%s', '%s', '%s' )
	);
	return (int) $wpdb->insert_id;
}

/**
 * Append one ordered journey event to a session.
 *
 * @param int    $session_id Session row id.
 * @param int    $seq        Sequence number within the session.
 * @param string $type       Event type (sanitised key).
 * @param string $url        Normalised path.
 * @param string $label      Short label (bounded).
 * @param int    $val        Bounded numeric payload.
 * @return void
 */
function lynbro_analytics_journey_event( $session_id, $seq, $type, $url, $label, $val ) {
	global $wpdb;

	$table = lynbro_analytics_table( 'events' );
	$label = substr( (string) $label, 0, 120 );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- insert journey event.
	$wpdb->insert(
		$table,
		array(
			'session_id' => $session_id,
			'seq'        => $seq,
			'event_type' => $type,
			'url'        => $url,
			'label'      => $label,
			'val'        => $val,
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		),
		array( '%d', '%d', '%s', '%s', '%s', '%d', '%s' )
	);

	// 'exit' updates the session's exit url.
	if ( 'exit' === $type && '' !== $url ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- update exit url.
		$wpdb->update( lynbro_analytics_table( 'sessions' ), array( 'exit_url' => $url ), array( 'id' => $session_id ), array( '%s' ), array( '%d' ) );
	}
}

/**
 * The dates a report covers.
 *
 * @param int|array<string,string> $period Trailing days (today counts as one), or
 *                                         array( 'from' => 'Y-m-d', 'to' => 'Y-m-d' ).
 * @return array{0:string,1:string} From and to, inclusive, UTC dates.
 */
function lynbro_analytics_range( $period ) {
	if ( is_array( $period ) ) {
		$from = isset( $period['from'] ) ? (string) $period['from'] : '';
		$to   = isset( $period['to'] ) ? (string) $period['to'] : '';
		if ( lynbro_analytics_is_date( $from ) && lynbro_analytics_is_date( $to ) ) {
			return $from <= $to ? array( $from, $to ) : array( $to, $from );
		}
		$period = 7;
	}
	$days = max( 1, (int) $period );
	return array( gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS ), gmdate( 'Y-m-d' ) );
}

/**
 * The period a request asks for: ?range=1|7|30|90|365|all, or
 * ?range=custom&from=Y-m-d&to=Y-m-d. Shared by the dashboard and the CSV export.
 *
 * @param array<string,mixed> $q Query arguments (unslashed or not).
 * @return int|array<string,string> Trailing days, or a from/to period ('all' => '1' for All time).
 */
function lynbro_analytics_parse_period( $q ) {
	$range = isset( $q['range'] ) && is_scalar( $q['range'] ) ? sanitize_key( (string) wp_unslash( $q['range'] ) ) : '7';
	if ( 'custom' === $range && isset( $q['from'], $q['to'] ) && is_scalar( $q['from'] ) && is_scalar( $q['to'] ) ) {
		$from = sanitize_text_field( (string) wp_unslash( $q['from'] ) );
		$to   = sanitize_text_field( (string) wp_unslash( $q['to'] ) );
		if ( lynbro_analytics_is_date( $from ) && lynbro_analytics_is_date( $to ) ) {
			list( $from, $to ) = lynbro_analytics_range( array( 'from' => $from, 'to' => $to ) );
			return array( 'from' => $from, 'to' => $to );
		}
	}
	if ( 'all' === $range ) {
		return array( 'from' => lynbro_analytics_first_day(), 'to' => gmdate( 'Y-m-d' ), 'all' => '1' );
	}
	$days = (int) $range;
	return in_array( $days, array( 1, 7, 30, 90, 365 ), true ) ? $days : 7;
}

/**
 * Query arguments that ask for a period again (links, the CSV button).
 *
 * @param int|array<string,string> $period Period.
 * @return array<string,string|int>
 */
function lynbro_analytics_period_args( $period ) {
	if ( is_array( $period ) ) {
		if ( ! empty( $period['all'] ) ) {
			return array( 'range' => 'all' );
		}
		return array( 'range' => 'custom', 'from' => $period['from'], 'to' => $period['to'] );
	}
	return array( 'range' => (int) $period );
}

/**
 * The period of the same length just before this one, for "vs previous".
 *
 * @param int|array<string,string> $period Period.
 * @return array<string,string>
 */
function lynbro_analytics_previous_period( $period ) {
	list( $from, $to ) = lynbro_analytics_range( $period );
	$len   = (int) round( ( strtotime( $to . ' 00:00:00 UTC' ) - strtotime( $from . ' 00:00:00 UTC' ) ) / DAY_IN_SECONDS ) + 1;
	$p_to  = gmdate( 'Y-m-d', strtotime( $from . ' 00:00:00 UTC' ) - DAY_IN_SECONDS );
	$p_fr  = gmdate( 'Y-m-d', strtotime( $p_to . ' 00:00:00 UTC' ) - ( $len - 1 ) * DAY_IN_SECONDS );
	return array( 'from' => $p_fr, 'to' => $p_to );
}

/**
 * A real calendar date in Y-m-d.
 *
 * @param string $d Candidate.
 * @return bool
 */
function lynbro_analytics_is_date( $d ) {
	$d = (string) $d;
	return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) && checkdate( (int) substr( $d, 5, 2 ), (int) substr( $d, 8, 2 ), (int) substr( $d, 0, 4 ) );
}

/**
 * Transient key of the dashboard aggregate for a period.
 *
 * @param int|array<string,string> $period See lynbro_analytics_range().
 * @return string
 */
function lynbro_analytics_agg_cache_key( $period ) {
	if ( is_array( $period ) ) {
		list( $from, $to ) = lynbro_analytics_range( $period );
		return 'lynbro_an_agg4_' . md5( $from . '|' . $to );
	}
	return 'lynbro_an_agg4_' . max( 1, (int) $period );
}

/**
 * The first day anything was counted, for "All time".
 *
 * @return string Y-m-d, today when nothing is stored yet.
 */
function lynbro_analytics_first_day() {
	global $wpdb;
	$table = lynbro_analytics_table( 'daily' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- primary-key MIN; table from $wpdb->prefix.
	$first = (string) $wpdb->get_var( "SELECT MIN(stat_date) FROM {$table}" );
	return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $first ) ? $first : gmdate( 'Y-m-d' );
}

/* -------------------------------------------------------------------------
 * Aggregate readers (admin dashboard).
 * ---------------------------------------------------------------------- */

/**
 * Aggregate the daily counters + distributions over a trailing window.
 *
 * @param int|array<string,string> $days Trailing days, or a from/to period (lynbro_analytics_range()).
 * @return array<string,mixed>
 */
function lynbro_analytics_aggregate( $days ) {
	global $wpdb;

	$table = lynbro_analytics_table( 'daily' );
	list( $from, $to ) = lynbro_analytics_range( $days );

	$cache_key = lynbro_analytics_agg_cache_key( $days ); // Bumped with DB version 4 (dims table).
	$cached    = get_transient( $cache_key );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- aggregated read, cached below; table from $wpdb->prefix.
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE stat_date >= %s AND stat_date <= %s ORDER BY stat_date ASC", $from, $to ) );

	$out = array(
		'visits'     => 0,
		'pageviews'  => 0,
		'sessions'   => 0,
		'clicks'     => 0,
		'scroll_avg' => 0,
		'active_avg' => 0,
		'device'     => array(),
		'os'         => array(),
		'lang'       => array(),
		'screen'     => array(),
		'referrer'   => array(),
		'campaign'   => array(),
		'country'    => array(),
		'series'     => array(),
		'bots'       => 0,
	);

	$scroll_sum = 0;
	$scroll_cnt = 0;
	$active_sum = 0;
	$active_cnt = 0;

	foreach ( $rows as $row ) {
		$out['visits']    += (int) $row->visits;
		$out['pageviews'] += (int) $row->pageviews;
		$out['sessions']  += (int) $row->sessions;
		$out['clicks']    += (int) $row->clicks;
		$out['bots']      += isset( $row->bots ) ? (int) $row->bots : 0;
		$scroll_sum       += (int) $row->scroll_sum;
		$scroll_cnt       += (int) $row->scroll_count;
		$active_sum       += (int) $row->active_sum;
		$active_cnt       += (int) $row->active_count;

		$out['series'][] = array(
			'date'      => (string) $row->stat_date,
			'visits'    => (int) $row->visits,
			'pageviews' => (int) $row->pageviews,
			'bots'      => isset( $row->bots ) ? (int) $row->bots : 0,
		);

		$data = json_decode( (string) $row->data, true );
		if ( ! is_array( $data ) ) {
			continue;
		}
		foreach ( array( 'device', 'os', 'lang', 'screen', 'referrer' ) as $dist ) {
			if ( empty( $data[ $dist ] ) || ! is_array( $data[ $dist ] ) ) {
				continue;
			}
			foreach ( $data[ $dist ] as $k => $v ) {
				// Referrers are host names: keep the dots (sanitize_key made google.com "googlecom").
				$k                    = 'referrer' === $dist ? (string) preg_replace( '/[^a-z0-9.\-]/', '', strtolower( (string) $k ) ) : sanitize_key( (string) $k );
				$out[ $dist ][ $k ]   = isset( $out[ $dist ][ $k ] ) ? $out[ $dist ][ $k ] + (int) $v : (int) $v;
			}
		}
	}

	// Days since DB version 4: one row per value.
	$dims_table = lynbro_analytics_table( 'dims' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- aggregated read, cached below; table from $wpdb->prefix.
	$dim_rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT dim, dkey, SUM(hits) AS hits FROM {$dims_table} WHERE stat_date >= %s AND stat_date <= %s GROUP BY dim, dkey", $from, $to ) );
	foreach ( $dim_rows as $d ) {
		$dist = (string) $d->dim;
		if ( ! isset( $out[ $dist ] ) || ! is_array( $out[ $dist ] ) || 'series' === $dist ) {
			continue;
		}
		if ( 'campaign' === $dist ) {
			$k = (string) preg_replace( '/[^a-z0-9._+|\-]/', '', strtolower( (string) $d->dkey ) );
		} elseif ( 'referrer' === $dist ) {
			$k = (string) preg_replace( '/[^a-z0-9.\-]/', '', strtolower( (string) $d->dkey ) );
		} else {
			$k = sanitize_key( (string) $d->dkey );
		}
		$out[ $dist ][ $k ] = isset( $out[ $dist ][ $k ] ) ? $out[ $dist ][ $k ] + (int) $d->hits : (int) $d->hits;
	}

	$out['scroll_avg'] = $scroll_cnt > 0 ? (int) round( $scroll_sum / $scroll_cnt ) : 0;
	$out['active_avg'] = $active_cnt > 0 ? (int) round( $active_sum / $active_cnt ) : 0;

	foreach ( array( 'device', 'os', 'lang', 'screen', 'referrer', 'campaign', 'country' ) as $dist ) {
		arsort( $out[ $dist ] );
	}

	set_transient( $cache_key, $out, 5 * MINUTE_IN_SECONDS );
	return $out;
}

/**
 * Top pages by pageviews over a window, with avg scroll / active time.
 *
 * @param int|array<string,string> $days  Trailing days, or a from/to period.
 * @param int $limit Max rows.
 * @return array<int,array<string,mixed>>
 */
function lynbro_analytics_top_pages( $days, $limit = 15 ) {
	global $wpdb;

	$limit = max( 1, min( 100, (int) $limit ) );
	$table = lynbro_analytics_table( 'pages' );
	list( $from, $to ) = lynbro_analytics_range( $days );

	// Table name comes from $wpdb->prefix (lynbro_analytics_table), never user input; values are bound via prepare().
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT page_url, SUM(pageviews) AS pageviews, SUM(clicks) AS clicks, SUM(scroll_sum) AS scroll_sum, SUM(scroll_count) AS scroll_count, SUM(active_sum) AS active_sum, SUM(active_count) AS active_count FROM {$table} WHERE stat_date >= %s AND stat_date <= %s GROUP BY page_url ORDER BY pageviews DESC LIMIT %d", $from, $to, $limit ) );

	$out = array();
	foreach ( $rows as $r ) {
		$sc = (int) $r->scroll_count;
		$ac = (int) $r->active_count;
		$out[] = array(
			'url'        => (string) $r->page_url,
			'pageviews'  => (int) $r->pageviews,
			'clicks'     => (int) $r->clicks,
			'scroll_avg' => $sc > 0 ? (int) round( (int) $r->scroll_sum / $sc ) : 0,
			'active_avg' => $ac > 0 ? (int) round( (int) $r->active_sum / $ac ) : 0,
		);
	}
	return $out;
}

/**
 * Form-field abandonment over a window (aggregate % per field).
 *
 * @param int|array<string,string> $days  Trailing days, or a from/to period.
 * @param int $limit Max rows.
 * @return array<int,array<string,mixed>>
 */
function lynbro_analytics_form_abandonment( $days, $limit = 30 ) {
	global $wpdb;

	$limit = max( 1, min( 200, (int) $limit ) );
	$table = lynbro_analytics_table( 'forms' );
	list( $from, $to ) = lynbro_analytics_range( $days );

	// Table name comes from $wpdb->prefix (lynbro_analytics_table), never user input; values are bound via prepare().
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT form_id, field_id, SUM(focused) AS focused, SUM(abandoned) AS abandoned FROM {$table} WHERE stat_date >= %s AND stat_date <= %s GROUP BY form_id, field_id ORDER BY abandoned DESC LIMIT %d", $from, $to, $limit ) );

	$out = array();
	foreach ( $rows as $r ) {
		$foc = (int) $r->focused;
		$aba = (int) $r->abandoned;
		$out[] = array(
			'form'    => (string) $r->form_id,
			'field'   => (string) $r->field_id,
			'focused' => $foc,
			'abandon' => $aba,
			'rate'    => $foc > 0 ? (int) round( $aba / $foc * 100 ) : 0,
		);
	}
	return $out;
}

/* -------------------------------------------------------------------------
 * Lead funnel goals.
 * ---------------------------------------------------------------------- */

/**
 * Count one goal: cta (label = placement, optionally |target), contact
 * (phone|mail), form_start / form_submit / form_held (label = form key).
 *
 * @param string $goal  Goal name.
 * @param string $label Label (sanitised by the caller).
 * @return void
 */
function lynbro_analytics_record_goal( $goal, $label ) {
	global $wpdb;

	$table = lynbro_analytics_table( 'goals' );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table from $wpdb->prefix; values bound via prepare().
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table} (stat_date, goal, label, hits) VALUES (%s, %s, %s, 1)
				ON DUPLICATE KEY UPDATE hits = hits + 1",
			gmdate( 'Y-m-d' ),
			substr( (string) $goal, 0, 24 ),
			substr( (string) $label, 0, 80 )
		)
	);
}

/**
 * Goals over a trailing window: goal => [ label => hits ], plus goal => total.
 *
 * @param int|array<string,string> $days Trailing days, or a from/to period.
 * @return array{by_label: array<string,array<string,int>>, totals: array<string,int>}
 */
function lynbro_analytics_goals( $days ) {
	global $wpdb;

	$table = lynbro_analytics_table( 'goals' );
	list( $from, $to ) = lynbro_analytics_range( $days );
	$out   = array(
		'by_label' => array(),
		'totals'   => array(),
	);
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table from $wpdb->prefix; values bound via prepare().
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT goal, label, SUM(hits) AS hits FROM {$table} WHERE stat_date >= %s AND stat_date <= %s GROUP BY goal, label ORDER BY hits DESC", $from, $to ) );
	foreach ( $rows as $r ) {
		$g = (string) $r->goal;
		$out['by_label'][ $g ][ (string) $r->label ] = (int) $r->hits;
		$out['totals'][ $g ]                         = ( $out['totals'][ $g ] ?? 0 ) + (int) $r->hits;
	}
	return $out;
}
