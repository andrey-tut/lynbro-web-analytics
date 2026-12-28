<?php
/**
 * Admin settings: general options + funnel editor.
 *
 * All writes are nonce + capability protected and sanitised; all output escaped.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register the Settings subpage under the shared "Lynbro" menu.
 *
 * @return void
 */
function lynbro_analytics_settings_menu() {
	Lynbro_Admin_Menu::add(
		array(
			'slug'       => 'lynbro-analytics-settings',
			'page_title' => __( 'Analytics Settings', 'lynbro-web-analytics' ),
			'menu_title' => __( 'Analytics Settings', 'lynbro-web-analytics' ),
			'capability' => 'manage_options',
			'callback'   => 'lynbro_analytics_render_settings',
			'hidden'     => true,
		)
	);
}
add_action( 'admin_menu', 'lynbro_analytics_settings_menu' );

/**
 * Handle settings + funnel form submissions.
 *
 * @return void
 */
function lynbro_analytics_settings_save() {
	if ( ! isset( $_POST['lynbro_analytics_save'] ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	check_admin_referer( 'lynbro_analytics_settings', 'lynbro_analytics_nonce' );

	// General options.
	$raw = isset( $_POST['lynbro_analytics'] ) ? (array) wp_unslash( $_POST['lynbro_analytics'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised field-by-field in sanitize_options().
	update_option( LYNBRO_ANALYTICS_OPTION, lynbro_analytics_sanitize_options( $raw ) );

	// Funnels.
	$funnels = isset( $_POST['lynbro_funnels'] ) ? (array) wp_unslash( $_POST['lynbro_funnels'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised in save_funnels().
	lynbro_analytics_save_funnels( $funnels );

	add_settings_error( 'lynbro_analytics', 'saved', __( 'Settings saved.', 'lynbro-web-analytics' ), 'updated' );
}
add_action( 'admin_init', 'lynbro_analytics_settings_save' );

/**
 * Render the settings page.
 *
 * @return void
 */
function lynbro_analytics_render_settings() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$o       = lynbro_analytics_get_options();
	$funnels = lynbro_analytics_get_funnels();

	echo '<div class="wrap lan-wrap"><h1>' . esc_html__( 'Lynbro Web Analytics', 'lynbro-web-analytics' ) . '</h1>';
	lynbro_analytics_render_tabs( 'lynbro-analytics-settings' );
	settings_errors( 'lynbro_analytics' );

	echo '<form method="post" action="">';
	wp_nonce_field( 'lynbro_analytics_settings', 'lynbro_analytics_nonce' );

	echo '<h2>' . esc_html__( 'Collection', 'lynbro-web-analytics' ) . '</h2>';
	echo '<table class="form-table" role="presentation"><tbody>';

	lynbro_analytics_checkbox_row(
		'enabled',
		! empty( $o['enabled'] ),
		__( 'Enable analytics', 'lynbro-web-analytics' ),
		__( 'Always-on aggregate layer (cookieless, no consent required — aggregated audience measurement).', 'lynbro-web-analytics' )
	);
	lynbro_analytics_checkbox_row(
		'journey_enabled',
		! empty( $o['journey_enabled'] ),
		__( 'Enable per-session journey (consent-gated)', 'lynbro-web-analytics' ),
		__( 'Only collects after the visitor grants the WP Consent API "statistics" category. Requires a consent plugin (e.g. Lynbro Cookie Consent).', 'lynbro-web-analytics' )
	);
	lynbro_analytics_checkbox_row(
		'honor_dnt',
		! empty( $o['honor_dnt'] ),
		__( 'Honor Do Not Track', 'lynbro-web-analytics' ),
		__( 'Skip the consent-gated journey layer when the browser sends a DNT signal.', 'lynbro-web-analytics' )
	);
	lynbro_analytics_checkbox_row(
		'exclude_admins',
		! empty( $o['exclude_admins'] ),
		__( 'Don\'t count logged-in users', 'lynbro-web-analytics' ),
		__( 'Visits of logged-in users with the roles ticked below are not counted.', 'lynbro-web-analytics' )
	);

	// Roles not counted.
	$chosen = is_array( $o['exclude_roles'] ) ? $o['exclude_roles'] : lynbro_analytics_editor_roles();
	echo '<tr><th scope="row">' . esc_html__( 'Roles not counted', 'lynbro-web-analytics' ) . '</th><td><fieldset class="lan-roles"><legend class="screen-reader-text">' . esc_html__( 'Roles not counted', 'lynbro-web-analytics' ) . '</legend>';
	echo '<input type="hidden" name="lynbro_analytics[exclude_roles_sent]" value="1">';
	foreach ( wp_roles()->get_names() as $slug => $name ) {
		echo '<label><input type="checkbox" name="lynbro_analytics[exclude_roles][]" value="' . esc_attr( $slug ) . '" ' . checked( in_array( $slug, $chosen, true ), true, false ) . '> ' . esc_html( translate_user_role( $name ) ) . '</label><br>';
	}
	echo '<p class="description">' . esc_html__( 'Default: every role that can edit posts (administrators, editors, authors, contributors).', 'lynbro-web-analytics' ) . '</p></fieldset></td></tr>';

	// Referrers to ignore.
	echo '<tr><th scope="row"><label for="lan-ignore-ref">' . esc_html__( 'Ignore these referrers', 'lynbro-web-analytics' ) . '</label></th><td>';
	echo '<textarea id="lan-ignore-ref" name="lynbro_analytics[ignore_referrers]" rows="4" class="large-text code" placeholder="checkout.stripe.com&#10;spam-site.example">' . esc_textarea( (string) $o['ignore_referrers'] ) . '</textarea>';
	echo '<p class="description">' . esc_html__( 'One host name per line; its subdomains match too. A visitor coming from one of these is treated like a visitor moving inside your site: not shown as a referrer and not counted as a new visit. Use it for payment pages that send people back, or for spam the built-in list misses. Known referrer-spam sites are already filtered as bots.', 'lynbro-web-analytics' ) . '</p></td></tr>';

	lynbro_analytics_checkbox_row(
		'campaign_tags',
		! empty( $o['campaign_tags'] ),
		__( 'Count campaigns (UTM tags)', 'lynbro-web-analytics' ),
		__( 'Visits that start on a link with utm_source, utm_medium, utm_campaign or ref= are added up per campaign name. Only names of common channels (newsletter, google, facebook, email, cpc …) and the names you list below are counted; anything else in the link is counted as "other" and its text is never stored.', 'lynbro-web-analytics' )
	);

	// Campaign names the owner uses.
	echo '<tr><th scope="row"><label for="lan-camp-names">' . esc_html__( 'Campaign names', 'lynbro-web-analytics' ) . '</label></th><td>';
	echo '<textarea id="lan-camp-names" name="lynbro_analytics[campaign_names]" rows="4" class="large-text code" placeholder="december-sale&#10;spring-2027">' . esc_textarea( (string) $o['campaign_names'] ) . '</textarea>';
	echo '<p class="description">' . esc_html__( 'The names you use in your own links, one per line, in Latin letters and digits. Add a name before you share the link: visits are counted under it from then on. Use names of campaigns and partners, not of people.', 'lynbro-web-analytics' ) . '</p></td></tr>';


	// Journey sampling.
	echo '<tr><th scope="row"><label for="lan-sample">' . esc_html__( 'Journey sampling', 'lynbro-web-analytics' ) . '</label></th><td>';
	echo '<input type="number" min="1" max="100" id="lan-sample" name="lynbro_analytics[journey_sample]" value="' . esc_attr( (int) $o['journey_sample'] ) . '" class="small-text"> %';
	echo '<p class="description">' . esc_html__( 'Percent of consented sessions whose journey is recorded. Aggregate is always 100%.', 'lynbro-web-analytics' ) . '</p></td></tr>';

	// Retention.
	echo '<tr><th scope="row"><label for="lan-ret">' . esc_html__( 'Journey retention', 'lynbro-web-analytics' ) . '</label></th><td>';
	echo '<input type="number" min="1" max="365" id="lan-ret" name="lynbro_analytics[retention_days]" value="' . esc_attr( (int) $o['retention_days'] ) . '" class="small-text"> ' . esc_html__( 'days', 'lynbro-web-analytics' );
	echo '<p class="description">' . esc_html__( 'Raw journey events are purged nightly past this age. Aggregate counters are kept.', 'lynbro-web-analytics' ) . '</p></td></tr>';

	lynbro_analytics_checkbox_row(
		'weekly_email',
		! empty( $o['weekly_email'] ),
		__( 'Weekly e-mail', 'lynbro-web-analytics' ),
		__( 'A short summary every Monday morning: visits and page views against the week before, leads, top pages, referrers and campaigns. Sent by your site, to the address below.', 'lynbro-web-analytics' )
	);
	echo '<tr><th scope="row"><label for="lan-mail-to">' . esc_html__( 'Send the weekly e-mail to', 'lynbro-web-analytics' ) . '</label></th><td>';
	echo '<input type="email" id="lan-mail-to" name="lynbro_analytics[weekly_email_to]" value="' . esc_attr( (string) $o['weekly_email_to'] ) . '" class="regular-text" placeholder="' . esc_attr( (string) get_option( 'admin_email' ) ) . '">';
	echo '<p class="description">' . esc_html__( 'Empty: the site administration e-mail address (Settings → General).', 'lynbro-web-analytics' ) . '</p></td></tr>';
	lynbro_analytics_checkbox_row(
		'show_views',
		! empty( $o['show_views'] ),
		__( 'Views next to your content', 'lynbro-web-analytics' ),
		__( 'A Views column in the post and page lists, the count of the page you are on in the admin bar, and a Web Analytics widget on the WordPress Dashboard (last 30 days, administrators only).', 'lynbro-web-analytics' )
	);
	lynbro_analytics_checkbox_row(
		'delete_data',
		! empty( $o['delete_data'] ),
		__( 'Delete statistics with the plugin', 'lynbro-web-analytics' ),
		__( 'When ticked, deleting the plugin on the Plugins screen also removes every statistic and these settings. Left unticked, they stay in the database, so a reinstall or an update by hand starts where you left off. Download a CSV from the dashboard first if you want a copy.', 'lynbro-web-analytics' )
	);

	echo '</tbody></table>';

	// Funnel editor.
	lynbro_analytics_render_funnel_editor( $funnels );

	submit_button( __( 'Save settings', 'lynbro-web-analytics' ), 'primary', 'lynbro_analytics_save' );
	echo '</form>';

	lynbro_analytics_render_optout();

	lynbro_analytics_render_import();

	// Shared Lynbro Tools section (export / reset this plugin's settings — local only).
	if ( function_exists( 'lynbro_render_tools_section' ) ) {
		lynbro_render_tools_section( array( LYNBRO_ANALYTICS_OPTION ), 'lynbro-analytics-settings' );
	}

	echo '</div>';
}

/**
 * "Don't count this browser": a switch for the site owner's own device.
 *
 * Pressing it stores a first-party localStorage flag (lynbro_analytics_ignore)
 * in this browser, on this site's address, and only because the owner asked
 * for it. The tracker reads the flag and sends nothing, also when the owner
 * is logged out. Nothing is stored on any visitor's device.
 *
 * @return void
 */
function lynbro_analytics_render_optout() {
	echo '<h2>' . esc_html__( 'This browser', 'lynbro-web-analytics' ) . '</h2>';
	echo '<div class="lan-optout" data-key="lynbro_analytics_ignore" hidden>';
	echo '<p class="lan-optout-state" aria-live="polite" data-on="' . esc_attr__( 'This browser is not counted, also when you are logged out.', 'lynbro-web-analytics' ) . '" data-off="' . esc_attr__( 'This browser is counted when you are logged out.', 'lynbro-web-analytics' ) . '"></p>';
	echo '<button type="button" class="button lan-optout-btn" data-on="' . esc_attr__( 'Count this browser again', 'lynbro-web-analytics' ) . '" data-off="' . esc_attr__( 'Don\'t count this browser', 'lynbro-web-analytics' ) . '"></button>';
	echo '<p class="description">' . esc_html__( 'For your own phone or computer: the switch stores a small flag (lynbro_analytics_ignore) in this browser\'s local storage for this site, only when you press it. Do it once on each device and browser you use. Clearing the browser data removes it.', 'lynbro-web-analytics' ) . '</p>';
	echo '</div>';
	echo '<noscript><p>' . esc_html__( 'The switch needs JavaScript.', 'lynbro-web-analytics' ) . '</p></noscript>';
}

/**
 * Script for the "Don't count this browser" switch (Settings screen only).
 *
 * @param string $hook Current admin page hook.
 * @return void
 */
function lynbro_analytics_settings_assets( $hook ) {
	if ( false === strpos( (string) $hook, 'lynbro-analytics-settings' ) ) {
		return;
	}
	wp_enqueue_script( 'lynbro-analytics-optout', LYNBRO_ANALYTICS_URL . 'admin/optout.js', array(), lynbro_analytics_asset_ver( 'admin/optout.js' ), true );
}
add_action( 'admin_enqueue_scripts', 'lynbro_analytics_settings_assets' );

/**
 * Render a checkbox settings row.
 *
 * @param string $key   Option key.
 * @param bool   $on    Whether checked.
 * @param string $label Field label.
 * @param string $desc  Description.
 * @return void
 */
function lynbro_analytics_checkbox_row( $key, $on, $label, $desc ) {
	echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
	echo '<label><input type="checkbox" name="lynbro_analytics[' . esc_attr( $key ) . ']" value="1" ' . checked( $on, true, false ) . '> ';
	echo esc_html__( 'Enabled', 'lynbro-web-analytics' ) . '</label>';
	echo '<p class="description">' . esc_html( $desc ) . '</p></td></tr>';
}

/**
 * Render the funnel editor (textarea-per-funnel, simple and robust).
 *
 * Each funnel is defined as: a name, then one step per line as
 * "match|value|label" where match is url or event.
 *
 * @param array<string,array<string,mixed>> $funnels Existing funnels.
 * @return void
 */
function lynbro_analytics_render_funnel_editor( $funnels ) {
	echo '<h2>' . esc_html__( 'Funnels', 'lynbro-web-analytics' ) . '</h2>';
	echo '<p class="description">' . esc_html__( 'Define an ordered list of steps; the dashboard shows the drop-off between them. Steps match by URL path (contains) or by a custom click event.', 'lynbro-web-analytics' ) . '</p>';

	// Render up to 3 funnel slots (existing first, then blanks).
	$slots = array_values( $funnels );
	while ( count( $slots ) < 3 ) {
		$slots[] = array( 'name' => '', 'steps' => array() );
	}

	$i = 0;
	foreach ( $slots as $funnel ) {
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label>' . esc_html( sprintf( /* translators: %d: funnel number. */ __( 'Funnel %d name', 'lynbro-web-analytics' ), $i + 1 ) ) . '</label></th><td>';
		echo '<input type="text" name="lynbro_funnels[' . esc_attr( $i ) . '][name]" value="' . esc_attr( $funnel['name'] ) . '" class="regular-text" placeholder="' . esc_attr__( 'e.g. Booking', 'lynbro-web-analytics' ) . '">';
		echo '</td></tr>';

		// Steps as lines.
		$lines = array();
		if ( ! empty( $funnel['steps'] ) ) {
			foreach ( $funnel['steps'] as $step ) {
				$lines[] = $step['match'] . '|' . $step['value'] . '|' . $step['label'];
			}
		}
		echo '<tr><th scope="row"><label>' . esc_html__( 'Steps', 'lynbro-web-analytics' ) . '</label></th><td>';
		echo '<textarea name="lynbro_funnels[' . esc_attr( $i ) . '][lines]" rows="5" class="large-text code" placeholder="url|/cart|Add to cart&#10;url|/checkout|Checkout&#10;event|.book-now|Booking">' . esc_textarea( implode( "\n", $lines ) ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One step per line: match|value|label  (match = url or event).', 'lynbro-web-analytics' ) . '</p>';
		echo '</td></tr>';
		echo '</tbody></table><hr>';
		$i++;
	}
}

/**
 * Declare which options this screen owns, at load time.
 *
 * The Tools export/reset handlers run on admin-post.php, where this settings
 * page never renders — so the declaration cannot wait for render. It also must
 * not travel in the request: every Lynbro plugin shares the option prefix, so a
 * request-supplied list would let one plugin's Tools form read or delete
 * another's settings.
 *
 * @param array<int,string> $keys Already-declared option names.
 * @param string            $page Page slug being acted on.
 * @return array<int,string>
 */
function lynbro_analytics_tools_option_keys( $keys, $page ) {
	if ( 'lynbro-analytics-settings' !== $page ) {
		return $keys;
	}
	return array_merge( (array) $keys, array( LYNBRO_ANALYTICS_OPTION ) );
}
add_filter( 'lynbro_tools_option_keys', 'lynbro_analytics_tools_option_keys', 10, 2 );
