<?php
/**
 * Plugin options: a single option array with safe defaults and accessors.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Option key under which all settings live.
 */
if ( ! defined( 'LYNBRO_ANALYTICS_OPTION' ) ) {
	define( 'LYNBRO_ANALYTICS_OPTION', 'lynbro_analytics_options' );
}

/**
 * Option key under which the funnel definitions live (kept separate so a large,
 * frequently-read settings blob doesn't grow unbounded).
 */
if ( ! defined( 'LYNBRO_ANALYTICS_FUNNELS_OPTION' ) ) {
	define( 'LYNBRO_ANALYTICS_FUNNELS_OPTION', 'lynbro_analytics_funnels' );
}

/**
 * Default settings.
 *
 * @return array<string,mixed>
 */
function lynbro_analytics_default_options() {
	return array(
		// Master switch for the always-on aggregate layer (cookieless, no consent
		// needed — aggregated audience measurement).
		'enabled'            => 1,
		// Enable the consent-gated per-session journey layer (only collects after
		// the WP Consent API `statistics` category is granted).
		'journey_enabled'    => 1,
		// Sampling rate (percent) for the consent-gated journey layer. The aggregate
		// layer is always 100%. Keeps high-traffic event volume sane.
		'journey_sample'     => 100,
		// Retention in days for raw journey events before the nightly purge.
		'retention_days'     => 30,
		// Respect the browser Do Not Track header for the journey layer.
		'honor_dnt'          => 1,
		// Do not count logged-in users of the roles below (exclude_roles).
		'exclude_admins'     => 1,
		// Roles not counted while logged in. null = not chosen yet: everybody who
		// can edit posts (the behaviour before 0.3.0).
		'exclude_roles'      => null,
		// Referrer hosts the owner wants ignored, one per line (treated like an
		// internal link: no referrer, not a new visit).
		'ignore_referrers'   => '',
		// Count visits per UTM / ref= campaign. Only names of common channels and
		// the names listed here (one per line) are counted; the rest is "other".
		'campaign_tags'      => 1,
		'campaign_names'     => '',
		// Delete the statistics tables and settings when the plugin is deleted.
		// Off: deleting the plugin (or reinstalling it) never loses the history.
		'delete_data'        => 0,
		// Views column in post lists, admin-bar count and Dashboard widget.
		'show_views'         => 1,
		// Weekly summary by e-mail (opt-in) and where it goes ('' = site admin e-mail).
		'weekly_email'       => 0,
		'weekly_email_to'    => '',
	);
}

/**
 * Get all options merged over the defaults.
 *
 * @return array<string,mixed>
 */
function lynbro_analytics_get_options() {
	$saved = get_option( LYNBRO_ANALYTICS_OPTION, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return array_merge( lynbro_analytics_default_options(), $saved );
}

/**
 * Get a single option value.
 *
 * @param string $key     Option key.
 * @param mixed  $default Default value if unset.
 * @return mixed
 */
function lynbro_analytics_get_option( $key, $default = null ) {
	$options = lynbro_analytics_get_options();
	return array_key_exists( $key, $options ) ? $options[ $key ] : $default;
}

/**
 * Whether the always-on aggregate layer is enabled.
 *
 * @return bool
 */
function lynbro_analytics_enabled() {
	return ! empty( lynbro_analytics_get_option( 'enabled', 1 ) );
}

/**
 * Whether the consent-gated journey layer is enabled (by the site owner).
 *
 * @return bool
 */
function lynbro_analytics_journey_enabled() {
	return ! empty( lynbro_analytics_get_option( 'journey_enabled', 1 ) );
}

/**
 * Sanitize a raw settings array coming from the admin form.
 *
 * @param array<string,mixed> $input Raw input.
 * @return array<string,mixed>
 */
function lynbro_analytics_sanitize_options( $input ) {
	$defaults = lynbro_analytics_default_options();
	$out      = array();

	$out['enabled']         = empty( $input['enabled'] ) ? 0 : 1;
	$out['journey_enabled'] = empty( $input['journey_enabled'] ) ? 0 : 1;
	$out['honor_dnt']       = empty( $input['honor_dnt'] ) ? 0 : 1;
	$out['exclude_admins']  = empty( $input['exclude_admins'] ) ? 0 : 1;
	$out['delete_data']     = empty( $input['delete_data'] ) ? 0 : 1;
	$out['show_views']      = empty( $input['show_views'] ) ? 0 : 1;
	$out['campaign_tags']   = empty( $input['campaign_tags'] ) ? 0 : 1;
	$out['weekly_email']    = empty( $input['weekly_email'] ) ? 0 : 1;
	$to                     = isset( $input['weekly_email_to'] ) ? sanitize_email( (string) $input['weekly_email_to'] ) : '';
	$out['weekly_email_to'] = is_email( $to ) ? $to : '';

	$sample = isset( $input['journey_sample'] ) ? (int) $input['journey_sample'] : $defaults['journey_sample'];
	$out['journey_sample'] = max( 1, min( 100, $sample ) );

	$retention = isset( $input['retention_days'] ) ? (int) $input['retention_days'] : $defaults['retention_days'];
	$out['retention_days'] = max( 1, min( 365, $retention ) );

	// Roles: only real role slugs. The form sends a marker so "none ticked" is
	// told apart from "the form had no role list" (keep the previous choice).
	if ( ! empty( $input['exclude_roles_sent'] ) ) {
		$known = function_exists( 'wp_roles' ) ? array_keys( wp_roles()->get_names() ) : array();
		$roles = isset( $input['exclude_roles'] ) && is_array( $input['exclude_roles'] ) ? array_map( 'sanitize_key', array_map( 'strval', $input['exclude_roles'] ) ) : array();
		$out['exclude_roles'] = array_values( array_intersect( $roles, $known ) );
	} else {
		$out['exclude_roles'] = lynbro_analytics_get_option( 'exclude_roles', null );
	}

	$out['ignore_referrers'] = implode( "\n", lynbro_analytics_parse_hosts( isset( $input['ignore_referrers'] ) ? (string) $input['ignore_referrers'] : '' ) );

	$out['campaign_names'] = implode( "\n", lynbro_analytics_parse_campaign_names( isset( $input['campaign_names'] ) ? (string) $input['campaign_names'] : '' ) );

	return $out;
}

/**
 * Turn "one campaign name per line" text into a clean list (at most 300 names).
 *
 * @param string $text Raw text.
 * @return array<int,string>
 */
function lynbro_analytics_parse_campaign_names( $text ) {
	$names = array();
	foreach ( preg_split( '/[\r\n,]+/', (string) $text ) as $line ) {
		$slug = lynbro_analytics_campaign_slug( sanitize_text_field( $line ) );
		if ( '' !== $slug ) {
			$names[ $slug ] = true;
		}
		if ( count( $names ) >= 300 ) {
			break;
		}
	}
	return array_map( 'strval', array_keys( $names ) );
}

/**
 * Turn "one host per line" text into a clean list of host names.
 *
 * Accepts full URLs too (https://spam.example/path → spam.example); drops
 * "www.", anything that is not a host name, duplicates; at most 200 hosts.
 *
 * @param string $text Raw text.
 * @return array<int,string>
 */
function lynbro_analytics_parse_hosts( $text ) {
	$hosts = array();
	foreach ( preg_split( '/[\r\n,]+/', (string) $text ) as $line ) {
		$line = strtolower( trim( sanitize_text_field( $line ) ) );
		if ( '' === $line ) {
			continue;
		}
		if ( false !== strpos( $line, '/' ) ) {
			$parsed = wp_parse_url( false === strpos( $line, '://' ) ? 'http://' . $line : $line, PHP_URL_HOST );
			$line   = is_string( $parsed ) ? strtolower( $parsed ) : '';
		}
		$line = preg_replace( '/^www\./', '', $line );
		if ( '' === $line || strlen( $line ) > 120 || ! preg_match( '/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/', $line ) ) {
			continue;
		}
		$hosts[ $line ] = true;
		if ( count( $hosts ) >= 200 ) {
			break;
		}
	}
	return array_keys( $hosts );
}

/**
 * Roles that can edit posts: the default "not counted" set.
 *
 * @return array<int,string>
 */
function lynbro_analytics_editor_roles() {
	$out = array();
	if ( ! function_exists( 'wp_roles' ) ) {
		return $out;
	}
	foreach ( wp_roles()->roles as $slug => $role ) {
		if ( ! empty( $role['capabilities']['edit_posts'] ) ) {
			$out[] = (string) $slug;
		}
	}
	return $out;
}

/**
 * Whether the current logged-in user is one the owner chose not to count.
 *
 * Before 0.3.0 this was "can edit posts"; that stays the default until the
 * owner picks roles in Settings.
 *
 * @return bool
 */
function lynbro_analytics_user_excluded() {
	if ( empty( lynbro_analytics_get_option( 'exclude_admins', 1 ) ) || ! is_user_logged_in() ) {
		return false;
	}
	$roles = lynbro_analytics_get_option( 'exclude_roles', null );
	if ( ! is_array( $roles ) ) {
		return current_user_can( 'edit_posts' );
	}
	$user = wp_get_current_user();
	return (bool) array_intersect( (array) $user->roles, $roles );
}
