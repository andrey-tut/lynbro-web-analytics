<?php
/**
 * Weekly summary by e-mail, opt-in: visits and page views of the last 7 days
 * against the 7 before, the lead funnel, top pages, referrers and campaigns.
 * Sent through wp_mail() (so through whatever mailer the site uses) to the
 * address in Settings, every Monday morning in the site's time zone.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'LYNBRO_ANALYTICS_REPORT_HOOK' ) ) {
	define( 'LYNBRO_ANALYTICS_REPORT_HOOK', 'lynbro_analytics_weekly_report' );
}

/**
 * Keep the weekly event in step with the setting: scheduled when on, gone when off.
 *
 * @return void
 */
function lynbro_analytics_report_schedule() {
	$on   = (int) lynbro_analytics_get_option( 'weekly_email', 0 );
	$next = wp_next_scheduled( LYNBRO_ANALYTICS_REPORT_HOOK );
	if ( $on && ! $next ) {
		wp_schedule_event( lynbro_analytics_next_monday_morning(), 'weekly', LYNBRO_ANALYTICS_REPORT_HOOK );
	} elseif ( ! $on && $next ) {
		wp_clear_scheduled_hook( LYNBRO_ANALYTICS_REPORT_HOOK );
	}
}
add_action( 'init', 'lynbro_analytics_report_schedule' );

/**
 * Next Monday 07:00 in the site's time zone, as a Unix time.
 *
 * @return int
 */
function lynbro_analytics_next_monday_morning() {
	$tz   = wp_timezone();
	$next = new DateTimeImmutable( 'next monday 07:00', $tz );
	return $next->getTimestamp();
}

/**
 * Where the summary goes.
 *
 * @return string E-mail address, '' when none is valid.
 */
function lynbro_analytics_report_recipient() {
	$to = (string) lynbro_analytics_get_option( 'weekly_email_to', '' );
	$to = is_email( $to ) ? $to : (string) get_option( 'admin_email' );
	return is_email( $to ) ? $to : '';
}

/**
 * Subject and plain-text body of the summary.
 *
 * @return array{subject:string,body:string}
 */
function lynbro_analytics_report_content() {
	$now   = lynbro_analytics_aggregate( 7 );
	$prev  = lynbro_analytics_aggregate( lynbro_analytics_previous_period( 7 ) );
	$goals = lynbro_analytics_goals( 7 );
	$site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	$diff  = static function ( $a, $b ) {
		if ( $b <= 0 ) {
			return '';
		}
		$pct = (int) round( ( $a - $b ) / $b * 100 );
		return ' (' . ( $pct > 0 ? '+' : ( $pct < 0 ? '−' : '±' ) ) . abs( $pct ) . '%)';
	};

	/* translators: 1: site name, 2: number of visits. */
	$subject = sprintf( __( '%1$s: visits in the last 7 days — %2$s', 'lynbro-web-analytics' ), $site, number_format_i18n( (int) $now['visits'] ) );

	$lines   = array();
	$lines[] = sprintf( '%s — %s', $site, home_url( '/' ) );
	/* translators: %s: date range. */
	$lines[] = sprintf( __( 'Last 7 days (%s), compared with the 7 days before.', 'lynbro-web-analytics' ), implode( ' – ', lynbro_analytics_range( 7 ) ) );
	$lines[] = '';
	$lines[] = __( 'Visits', 'lynbro-web-analytics' ) . ': ' . number_format_i18n( (int) $now['visits'] ) . $diff( (int) $now['visits'], (int) $prev['visits'] );
	$lines[] = __( 'Pageviews', 'lynbro-web-analytics' ) . ': ' . number_format_i18n( (int) $now['pageviews'] ) . $diff( (int) $now['pageviews'], (int) $prev['pageviews'] );
	$t       = (array) ( $goals['totals'] ?? array() );
	foreach (
		array(
			'cta'         => __( 'Call-to-action clicks', 'lynbro-web-analytics' ),
			'form_submit' => __( 'Forms sent', 'lynbro-web-analytics' ),
			'contact'     => __( 'Phone and e-mail links clicked', 'lynbro-web-analytics' ),
		) as $key => $label
	) {
		if ( ! empty( $t[ $key ] ) ) {
			$lines[] = $label . ': ' . number_format_i18n( (int) $t[ $key ] );
		}
	}
	$lists = array(
		__( 'Top pages', 'lynbro-web-analytics' )     => array(),
		__( 'Top referrers', 'lynbro-web-analytics' ) => array_slice( (array) $now['referrer'], 0, 5, true ),
		__( 'Campaigns', 'lynbro-web-analytics' )     => array_slice( (array) ( $now['campaign'] ?? array() ), 0, 5, true ),
	);
	foreach ( lynbro_analytics_top_pages( 7, 5 ) as $p ) {
		$lists[ __( 'Top pages', 'lynbro-web-analytics' ) ][ $p['url'] ] = $p['pageviews'];
	}
	foreach ( $lists as $title => $rows ) {
		if ( ! $rows ) {
			continue;
		}
		$lines[] = '';
		$lines[] = $title;
		foreach ( $rows as $k => $n ) {
			$lines[] = '  ' . implode( ' / ', array_filter( explode( '|', (string) $k ), 'strlen' ) ) . ': ' . number_format_i18n( (int) $n );
		}
	}
	$lines[] = '';
	$lines[] = __( 'Full report:', 'lynbro-web-analytics' ) . ' ' . admin_url( 'admin.php?page=lynbro-analytics&range=7' );
	$lines[] = __( 'You get this because the weekly e-mail is switched on in Lynbro Web Analytics → Settings. Untick it there to stop it.', 'lynbro-web-analytics' );

	return array(
		'subject' => $subject,
		'body'    => implode( "\n", $lines ),
	);
}

/**
 * Cron: send the summary.
 *
 * @return bool Whether wp_mail() accepted it.
 */
function lynbro_analytics_send_weekly_report() {
	if ( ! (int) lynbro_analytics_get_option( 'weekly_email', 0 ) ) {
		return false;
	}
	$to = lynbro_analytics_report_recipient();
	if ( '' === $to ) {
		return false;
	}
	$mail = lynbro_analytics_report_content();
	return (bool) wp_mail( $to, $mail['subject'], $mail['body'] );
}
add_action( LYNBRO_ANALYTICS_REPORT_HOOK, 'lynbro_analytics_send_weekly_report' );
