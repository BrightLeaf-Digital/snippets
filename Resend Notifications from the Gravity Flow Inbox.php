<?php
/**
 * Resend Notifications from the Gravity Flow Inbox
 *
 * @gravityforms
 * @gravityflow
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Let the people a Gravity Flow step is waiting on resend chosen form notifications from the
 * entry's workflow page, for example a receipt the customer lost, without giving them access to
 * the Gravity Forms entry screen.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Flow 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_GF_RESEND_WAIT`: seconds before the same notification can be resent on the same entry.
 *   Default 60.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - In a step's settings, under "Notifications assignees can resend", tick the notifications
 *   that step's assignees may send again.
 * - On the workflow page of an entry waiting in that step, assignees see a "Resend notifications"
 *   box: tick and press Resend.
 *
 * FEATURES:
 * - Only assignees still waiting on the step see the box, including email assignees using their
 *   signed link; only the notifications ticked for that step are offered or sent.
 * - Each resend adds a timeline note saying who sent which notifications.
 * - Every request is checked again on the server: the nonce, the assignee and the step's list.
 *
 * NOTES:
 * - The notification is sent the way Gravity Forms sends it, to its usual recipients.
 * - The settings are stored on the step (bld_gf_resend_n_ followed by the notification ID). The
 *   wait between resends uses short-lived transients that expire by themselves.
 */

// === BEGIN CONFIG ===
/**
 * Wait between resends.
 *
 * @config int Seconds before the same notification can be resent on the same entry
 */
const BLD_GF_RESEND_WAIT = 60;
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! function_exists( 'gravity_flow' ) || ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gravityflow_step_settings_fields', 'bld_gf_resend_settings', 10, 2 );
		add_action( 'gravityflow_workflow_detail_sidebar', 'bld_gf_resend_box', 10, 2 );
		add_action( 'wp_loaded', 'bld_gf_resend_handle' );
	}
);

/**
 * The setting name for a notification.
 *
 * @param string $notification_id Notification ID.
 * @return string
 */
function bld_gf_resend_key( $notification_id ) {
	return 'bld_gf_resend_n_' . sanitize_key( (string) $notification_id );
}

/**
 * The step setting: one checkbox per notification of the form (gravityflow_step_settings_fields).
 *
 * @param mixed $settings Settings sections.
 * @param mixed $step_id  Step ID.
 * @return mixed
 */
function bld_gf_resend_settings( $settings, $step_id ) {
	if ( ! is_array( $settings ) || empty( $settings[0]['fields'] ) || ! is_array( $settings[0]['fields'] ) ) {
		return $settings;
	}
	$form    = GFAPI::get_form( absint( rgget( 'id' ) ) );
	$choices = [];
	foreach ( (array) rgar( (array) $form, 'notifications' ) as $notification ) {
		$choices[] = [
			'label' => (string) $notification['name'],
			'name'  => bld_gf_resend_key( (string) $notification['id'] ),
		];
	}
	if ( $choices ) {
		$settings[0]['fields'][] = [
			'name'    => 'bld_gf_resend',
			'label'   => 'Notifications assignees can resend',
			'type'    => 'checkbox',
			'tooltip' => "The step's assignees can send these again from the entry's workflow page.",
			'choices' => $choices,
		];
	}
	return $settings;
}

/**
 * The notifications the current step lets its assignees resend: ID => notification.
 *
 * @param array             $form Form.
 * @param Gravity_Flow_Step $step Step.
 * @return array
 */
function bld_gf_resend_allowed( $form, $step ) {
	$out = [];
	foreach ( (array) rgar( $form, 'notifications' ) as $id => $notification ) {
		$key = bld_gf_resend_key( (string) ( $notification['id'] ?? $id ) );
		if ( ! empty( $step->{$key} ) && false !== rgar( $notification, 'isActive', true ) ) {
			$out[ (string) ( $notification['id'] ?? $id ) ] = $notification;
		}
	}
	return $out;
}

/**
 * The current step when the visitor is an assignee it is still waiting on, else null.
 *
 * @param array $form  Form.
 * @param array $entry Entry.
 * @return Gravity_Flow_Step|null
 */
function bld_gf_resend_step( $form, $entry ) {
	$step = gravity_flow()->get_current_step( $form, $entry );
	if ( ! $step instanceof Gravity_Flow_Step ) {
		return null;
	}
	$assignee = method_exists( $step, 'get_current_assignee' ) ? $step->get_current_assignee() : null;
	if ( ! $assignee ) {
		$key      = (string) gravity_flow()->get_current_user_assignee_key();
		$assignee = '' !== $key && $step->is_assignee( $key ) ? $step->get_assignee( $key ) : null;
	}
	return $assignee && 'pending' === $assignee->get_status() ? $step : null;
}

/**
 * The "Resend notifications" box on the workflow page (gravityflow_workflow_detail_sidebar).
 *
 * @param mixed $form  Form.
 * @param mixed $entry Entry.
 * @return void
 */
function bld_gf_resend_box( $form, $entry ) {
	if ( ! is_array( $form ) || ! is_array( $entry ) ) {
		return;
	}
	$step    = bld_gf_resend_step( $form, $entry );
	$allowed = $step ? bld_gf_resend_allowed( $form, $step ) : [];
	if ( ! $allowed ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification -- a notice after the redirect.
	$sent = isset( $_GET['bld_gf_resent'] ) ? absint( $_GET['bld_gf_resent'] ) : null;
	echo '<div class="postbox bld-gf-resend"><h3 class="hndle" style="padding:8px 12px">Resend notifications</h3><div class="inside">';
	if ( null !== $sent ) {
		echo '<p class="bld-gf-resend-notice">' . esc_html( $sent ? $sent . ' sent.' : 'Nothing sent. A notification can be resent once every ' . (int) BLD_GF_RESEND_WAIT . ' seconds.' ) . '</p>';
	}
	echo '<form method="post"><fieldset><legend class="screen-reader-text">Notifications</legend>';
	foreach ( $allowed as $id => $notification ) {
		printf( '<label style="display:block"><input type="checkbox" name="bld_gf_resend_ids[]" value="%1$s" /> %2$s</label>', esc_attr( (string) $id ), esc_html( (string) $notification['name'] ) );
	}
	echo '</fieldset>';
	wp_nonce_field( 'bld_gf_resend_' . (int) $entry['id'], 'bld_gf_resend_nonce' );
	echo '<input type="hidden" name="bld_gf_resend_entry" value="' . (int) $entry['id'] . '" /><p><button type="submit" class="button" name="bld_gf_resend" value="1">Resend</button></p></form></div></div>';
}

/** Sends the ticked notifications (wp_loaded, before the workflow page is drawn). */
function bld_gf_resend_handle() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is checked right below.
	if ( empty( $_POST['bld_gf_resend'] ) ) {
		return;
	}
	$entry_id = absint( $_POST['bld_gf_resend_entry'] ?? 0 );
	$ids      = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['bld_gf_resend_ids'] ?? [] ) );
	$nonce    = sanitize_text_field( wp_unslash( (string) ( $_POST['bld_gf_resend_nonce'] ?? '' ) ) );
	// phpcs:enable
	if ( ! wp_verify_nonce( $nonce, 'bld_gf_resend_' . $entry_id ) ) {
		wp_die( 'Please open the entry again and retry.', 403 );
	}
	$entry = GFAPI::get_entry( $entry_id );
	$form  = is_wp_error( $entry ) ? null : GFAPI::get_form( (int) $entry['form_id'] );
	$step  = $form ? bld_gf_resend_step( $form, $entry ) : null;
	if ( ! $step ) {
		wp_die( 'You cannot resend notifications for this entry.', 403 );
	}
	$allowed = bld_gf_resend_allowed( $form, $step );
	$names   = [];
	foreach ( array_unique( $ids ) as $id ) {
		if ( ! isset( $allowed[ $id ] ) ) {
			continue;
		}
		$wait = 'bld_gf_resend_' . $entry_id . '_' . md5( $id );
		if ( false !== get_transient( $wait ) ) {
			continue;
		}
		set_transient( $wait, 1, max( 1, (int) BLD_GF_RESEND_WAIT ) );
		GFCommon::send_notification( $allowed[ $id ], $form, $entry );
		$names[] = '"' . (string) $allowed[ $id ]['name'] . '"';
	}
	if ( $names ) {
		$step->add_note( 'Resent ' . implode( ', ', $names ) . '.', true );
	}
	$back = wp_get_raw_referer();
	$back = $back ? $back : home_url( '/' );
	wp_safe_redirect( add_query_arg( 'bld_gf_resent', count( $names ), remove_query_arg( 'bld_gf_resent', $back ) ) );
	exit;
}
