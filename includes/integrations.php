<?php
/**
 * Counts that only the server can see: a lead accepted by Lynbro Forms.
 *
 * The browser reports CTA clicks and form starts; a submission is counted here,
 * when the form plugin has accepted it, so it works without JavaScript and
 * cannot be faked from the browser. Counts only: no field value, no entry id.
 *
 * @package LynbroAnalytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lynbro Forms accepted a submission (lynbro-forms >= 0.7.3).
 *
 * @param int    $form_id Form ID.
 * @param string $verdict 'ok' (sent on) or 'review' (held as possible spam).
 * @return void
 */
function lynbro_analytics_count_form_submit( $form_id, $verdict = 'ok' ) {
	if ( ! lynbro_analytics_enabled() ) {
		return;
	}
	lynbro_analytics_record_goal( 'review' === $verdict ? 'form_held' : 'form_submit', 'lynbro-' . absint( $form_id ) );
}
add_action( 'lynbro_forms_submitted', 'lynbro_analytics_count_form_submit', 10, 2 );
