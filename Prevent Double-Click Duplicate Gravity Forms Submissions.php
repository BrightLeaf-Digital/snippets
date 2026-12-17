<?php
/**
 * Prevent Double-Click Duplicate Gravity Forms Submissions
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Save one entry when someone double-clicks Submit, presses it twice on a slow connection, or
 * their browser sends the same form twice.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_SPAMLITE_1_SECONDS`: how long a repeat of the same submission is ignored. Default 10.
 * - `BLD_SPAMLITE_1_FORMS`: form IDs to guard, for example `[ 3, 7 ]`. Empty guards every form.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Install and activate. Nothing to set up for the default of every form and 10 seconds.
 *
 * FEATURES:
 * - Gravity Forms already ignores a second click while the page is waiting. This adds the check
 *   on the server for the copies that still get through (a slow connection, a double tap before
 *   the page has loaded its scripts, a browser that sends the form again): the same values from
 *   the same person (signed-in user, or IP address) within the window show the confirmation
 *   again and save nothing.
 * - The check runs under a database lock, so two requests that arrive together cannot both
 *   save.
 * - A submission with different values, or one sent after the window, is saved as usual.
 *
 * NOTES:
 * - Part of Spam and Abuse Shield for Gravity Forms, which adds a reCAPTCHA report, blocklists,
 *   an Enter key guard and a daily spam digest. It stands down while that suite runs its
 *   "doubleclick" module.
 * - Each saved submission leaves a transient that expires after the window.
 */

// === BEGIN CONFIG ===
/**
 * Repeat window.
 *
 * @config int Seconds during which a repeat of the same submission is ignored
 */
const BLD_SPAMLITE_1_SECONDS = 10;

/**
 * Forms to guard.
 *
 * @config gf_form[] Forms to guard; none checked guards every form
 */
const BLD_SPAMLITE_1_FORMS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) || ( defined( 'BLD_SPAM_ACTIVE' ) && function_exists( 'bld_spam_module_enabled' ) && bld_spam_module_enabled( 'doubleclick' ) ) ) {
			return; // The suite runs this module.
		}
		add_filter( 'gform_abort_submission_with_confirmation', 'bld_spamlite_1_abort', 20, 2 );
		add_action( 'gform_entry_created', 'bld_spamlite_1_created', 5, 2 );
		add_action( 'shutdown', 'bld_spamlite_1_release' );
	},
	1
);

/**
 * Whether a form is guarded.
 *
 * @param int $form_id Form ID.
 * @return bool
 */
function bld_spamlite_1_guarded( $form_id ) {
	$forms = array_map( 'intval', (array) BLD_SPAMLITE_1_FORMS );
	return ! $forms || in_array( (int) $form_id, $forms, true );
}

/** This request's key and whether it holds the lock. */
function &bld_spamlite_1_state() {
	static $state = [];
	return $state;
}

/**
 * Shows the confirmation without saving when the same submission was just saved
 * (gform_abort_submission_with_confirmation, runs only on a valid final submission).
 *
 * @param mixed $abort Abort.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_spamlite_1_abort( $abort, $form ) {
	if ( $abort || ! is_array( $form ) || ! bld_spamlite_1_guarded( (int) $form['id'] ) ) {
		return $abort;
	}
	global $wpdb;
	$values = [];
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- hashed to recognise a repeat; nothing is stored.
	foreach ( (array) $_POST as $name => $value ) {
		if ( preg_match( '/^input_\d+(_\d+)*$/', (string) $name ) ) {
			$values[ $name ] = $value;
		}
	}
	ksort( $values );
	$who   = is_user_logged_in() ? 'u' . get_current_user_id() : 'ip' . GFFormsModel::get_ip();
	$key   = 'bld_spamlite_1_' . sha1( (int) $form['id'] . '|' . $who . '|' . wp_json_encode( $values ) . '|' . wp_json_encode( rgpost( 'gform_uploaded_files' ) ) );
	$state = &bld_spamlite_1_state();
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $key ) ) ) {
		return true; // Another copy of this submission is still being saved.
	}
	$state = [
		'key'    => $key,
		'locked' => true,
	];
	if ( false !== get_transient( $key ) ) {
		bld_spamlite_1_release();
		return true;
	}
	return $abort;
}

/**
 * Remembers the saved submission for the window (gform_entry_created 5).
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return void
 */
function bld_spamlite_1_created( $entry, $form ) {
	$state = bld_spamlite_1_state();
	if ( empty( $state['key'] ) || ! is_array( $entry ) ) {
		return;
	}
	set_transient( $state['key'], (int) $entry['id'], max( 1, (int) BLD_SPAMLITE_1_SECONDS ) );
	bld_spamlite_1_release();
}

/** Releases this request's lock. */
function bld_spamlite_1_release() {
	global $wpdb;
	$state = &bld_spamlite_1_state();
	if ( ! empty( $state['locked'] ) ) {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $state['key'] ) );
	}
	$state = [];
}
