<?php
/**
 * Resend Selected Gravity Forms Notifications from the Entry Screen
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Keep notifications that are only ever sent by hand, such as a payment reminder or an
 * "application approved" email, and record who sent which notification from the entry screen.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_ENTRYTOOLSLITE_2_NOTES`: add an entry note naming who sent each notification by hand.
 *   Default true.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - In a notification's settings, set Event to "Send by hand only". It never goes out on its own.
 * - On the entry screen, tick it in Gravity Forms' Resend Notifications box and press Resend. Only
 *   the ticked notifications are sent.
 *
 * FEATURES:
 * - Works for the Resend Notifications box on the entry screen and the Resend Notifications bulk
 *   action on the entries list.
 * - Each notification sent this way adds a note such as: Notification "Reminder" sent by hand by
 *   Jane to its usual recipients.
 *
 * NOTES:
 * - Part of Entry Admin Tools for Gravity Forms, which adds manual entries, an order and payment
 *   box, note emails, one-column exports, HTML fields on the entry screen and total paid. It
 *   stands down while that suite runs its "resend" module.
 * - Runs in admin and AJAX requests only (install it with that scope).
 */

// === BEGIN CONFIG ===
/**
 * Audit notes.
 *
 * @config bool Add an entry note naming who sent each notification by hand
 */
const BLD_ENTRYTOOLSLITE_2_NOTES = true;
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) || ( defined( 'BLD_ENTRYTOOLS_ACTIVE' ) && function_exists( 'bld_entrytools_module_enabled' ) && bld_entrytools_module_enabled( 'resend' ) ) ) {
			return; // The suite runs this module.
		}
		add_filter( 'gform_notification_events', 'bld_entrytoolslite_2_events' );
		add_filter( 'gform_disable_resend_notification', 'bld_entrytoolslite_2_note', 99, 4 );
	},
	1
);

/**
 * The "Send by hand only" event (gform_notification_events).
 *
 * @param mixed $events Events.
 * @return mixed
 */
function bld_entrytoolslite_2_events( $events ) {
	if ( is_array( $events ) ) {
		$events['bld_manual'] = 'Send by hand only';
	}
	return $events;
}

/**
 * Notes who sent a notification from the Resend Notifications box (gform_disable_resend_notification 99).
 *
 * @param mixed $abort        Skip this email.
 * @param mixed $notification Notification.
 * @param mixed $form         Form.
 * @param mixed $entry        Entry.
 * @return mixed
 */
function bld_entrytoolslite_2_note( $abort, $notification, $form, $entry ) {
	if ( $abort || ! BLD_ENTRYTOOLSLITE_2_NOTES || ! is_array( $entry ) || empty( $entry['id'] ) || ! is_array( $notification ) ) {
		return $abort;
	}
	$user = wp_get_current_user();
	$to   = 'email' === ( $notification['toType'] ?? '' ) ? (string) ( $notification['to'] ?? '' ) : '';
	$to   = '' !== $to && ! str_contains( $to, '{' ) ? $to : 'its usual recipients';
	GFAPI::add_note( (int) $entry['id'], (int) $user->ID, (string) $user->display_name, sprintf( 'Notification "%s" sent by hand by %s to %s.', (string) ( $notification['name'] ?? '' ), $user->display_name, $to ) );
	return $abort;
}
