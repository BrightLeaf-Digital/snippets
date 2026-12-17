<?php
/**
 * Limit Gravity Forms Submissions per User per Day Week or Month
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Let each person submit a form only so many times per day, week or month: signed-in users by
 * account, signed-out visitors by IP address.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_LIMITSLITE_1_RULES`: form ID mapped to its limit, for example
 *   `[ 3 => [ 'limit' => 1, 'period' => 'week' ], 7 => [ 'limit' => 5, 'period' => 'day', 'by' => 'ip' ] ]`.
 *   period is day, week, month or ever; by is user (default) or ip.
 * - `BLD_LIMITSLITE_1_MESSAGE`: the message shown instead of the form once the limit is reached.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - With `[ 3 => [ 'limit' => 1, 'period' => 'week' ] ]`, a signed-in user who already sent
 *   form 3 this week sees the message instead of the form, and a second submission is refused.
 *
 * FEATURES:
 * - Checked when the form is shown and again on the server when it is submitted, under a
 *   database lock with a fresh count, so two quick submissions cannot both get through.
 * - One indexed count query. Only active entries count; spam and trashed entries do not.
 * - Days, weeks (starting on the site's "Week Starts On" day) and months follow the site's
 *   timezone.
 *
 * FILTERS:
 * - `bld_limitslite_1_message` ( string $message, array $form ): the message shown.
 *
 * NOTES:
 * - Part of Submission Limits and Form Schedules for Gravity Forms, which adds roles, field
 *   values, groups of forms, schedules and a settings screen. It stands down while that suite
 *   runs its "limits" module.
 * - Gravity Forms' own entry limit counts everyone together; this file counts each person.
 */

// === BEGIN CONFIG ===
/**
 * Limits per form.
 *
 * @config array Form ID mapped to [ 'limit' => number, 'period' => day|week|month|ever, 'by' => user|ip ]
 */
const BLD_LIMITSLITE_1_RULES = [];

/**
 * Message.
 *
 * @config string Message shown once the limit is reached
 */
const BLD_LIMITSLITE_1_MESSAGE = 'You have already submitted this form. Please come back later.';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) || ( defined( 'BLD_LIMITS_ACTIVE' ) && function_exists( 'bld_limits_module_enabled' ) && bld_limits_module_enabled( 'limits' ) ) ) {
			return; // The suite runs this module.
		}
		add_filter( 'gform_get_form_filter', 'bld_limitslite_1_form_html', 20, 2 );
		add_filter( 'gform_validation', 'bld_limitslite_1_validate', 100 );
		add_action( 'gform_entry_created', 'bld_limitslite_1_release', 1 );
		add_action( 'shutdown', 'bld_limitslite_1_release' );
	},
	1
);

/**
 * The rule for a form, and who it counts: [ rule, by, key ], or null.
 *
 * @param int $form_id Form ID.
 * @return array|null
 */
function bld_limitslite_1_subject( $form_id ) {
	$rules = (array) BLD_LIMITSLITE_1_RULES;
	$rule  = $rules[ (int) $form_id ] ?? null;
	if ( ! is_array( $rule ) || (int) ( $rule['limit'] ?? 0 ) < 1 ) {
		return null;
	}
	if ( 'ip' !== ( $rule['by'] ?? 'user' ) && is_user_logged_in() ) {
		return [ $rule, 'user', (string) get_current_user_id() ];
	}
	$ip = (string) GFFormsModel::get_ip();
	return '' === $ip ? null : [ $rule, 'ip', $ip ];
}

/**
 * Active entries of the form by this person in the current period.
 *
 * @param int    $form_id Form ID.
 * @param array  $rule    Rule.
 * @param string $by      user or ip.
 * @param string $key     User ID or address.
 * @return int
 */
function bld_limitslite_1_count( $form_id, $rule, $by, $key ) {
	global $wpdb;
	$table = GFFormsModel::get_entry_table_name();
	$sql   = "SELECT COUNT(*) FROM {$table} WHERE form_id = %d AND status = 'active' AND " . ( 'user' === $by ? 'created_by = %d' : 'ip = %s' );
	$args  = [ (int) $form_id, 'user' === $by ? (int) $key : $key ];
	$now   = new DateTimeImmutable( 'now', wp_timezone() );
	$start = null;
	switch ( (string) ( $rule['period'] ?? 'day' ) ) {
		case 'ever':
			break;
		case 'week':
			$start = $now->setTime( 0, 0 )->modify( '-' . ( ( (int) $now->format( 'w' ) - (int) get_option( 'start_of_week', 1 ) + 7 ) % 7 ) . ' days' );
			break;
		case 'month':
			$start = $now->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), 1 )->setTime( 0, 0 );
			break;
		default:
			$start = $now->setTime( 0, 0 );
	}
	if ( $start ) {
		$sql   .= ' AND date_created >= %s';
		$args[] = $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Gravity Forms; values are placeholders.
	return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
}

/**
 * The message, filtered and limited to post content.
 *
 * @param array $form Form.
 * @return string
 */
function bld_limitslite_1_message( $form ) {
	return wp_kses_post( (string) apply_filters( 'bld_limitslite_1_message', BLD_LIMITSLITE_1_MESSAGE, $form ) );
}

/**
 * Shows the message instead of the form once the limit is reached (gform_get_form_filter).
 *
 * @param mixed $html Form markup.
 * @param mixed $form Form.
 * @return mixed
 */
function bld_limitslite_1_form_html( $html, $form ) {
	if ( ! is_array( $form ) || empty( $form['id'] ) || is_admin() || ! empty( GFFormDisplay::$submission[ (int) $form['id'] ] ) ) {
		return $html;
	}
	$subject = bld_limitslite_1_subject( (int) $form['id'] );
	if ( ! $subject || bld_limitslite_1_count( (int) $form['id'], $subject[0], $subject[1], $subject[2] ) < (int) $subject[0]['limit'] ) {
		return $html;
	}
	return '<div class="bld-limitslite-1-closed"><p>' . bld_limitslite_1_message( $form ) . '</p></div>';
}

/** Lock held by this request, if any. */
function &bld_limitslite_1_held() {
	static $held = '';
	return $held;
}

/** Releases the lock once the entry is saved, or when the request ends. */
function bld_limitslite_1_release() {
	global $wpdb;
	$held = &bld_limitslite_1_held();
	if ( '' !== $held ) {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $held ) );
		$held = '';
	}
}

/**
 * Refuses a submission over the limit, counting again under a lock (gform_validation).
 *
 * @param mixed $result Validation result.
 * @return mixed
 */
function bld_limitslite_1_validate( $result ) {
	$form = is_array( $result ) ? ( $result['form'] ?? null ) : null;
	if ( ! is_array( $form ) || empty( $result['is_valid'] ) ) {
		return $result;
	}
	$form_id = (int) $form['id'];
	$target  = rgpost( 'gform_target_page_number_' . $form_id );
	$subject = bld_limitslite_1_subject( $form_id );
	if ( ! $subject || ( null !== $target && '' !== $target && '0' !== (string) $target ) ) {
		return $result;
	}
	global $wpdb;
	$name = 'bld_limitslite_1_' . md5( $form_id . '|' . $subject[1] . '|' . $subject[2] );
	$held = &bld_limitslite_1_held();
	$ok   = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) );
	if ( $ok ) {
		$held = $name;
	}
	if ( $ok && bld_limitslite_1_count( $form_id, $subject[0], $subject[1], $subject[2] ) < (int) $subject[0]['limit'] ) {
		return $result;
	}
	bld_limitslite_1_release();
	$result['is_valid'] = false;
	$message            = $ok ? bld_limitslite_1_message( $form ) : 'This form is busy. Please try again in a moment.';
	add_filter( 'gform_validation_message_' . $form_id, static fn() => '<div class="gform_validation_errors" role="alert"><p>' . $message . '</p></div>' );
	return $result;
}
