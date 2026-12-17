<?php
/**
 * Business-Day Due Dates and Schedules for Gravity Flow
 *
 * @gravityforms
 * @gravityflow
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Count Gravity Flow step schedules, due dates, expirations and repeat reminders in business days,
 * so "3 days" skips weekends and holidays.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Flow 2.8.6 or later.
 *
 * CONFIGURATION:
 * - `BLD_GF_BIZDAYS_WEEKEND`: days that are not business days, as numbers from 0 (Sunday) to
 *   6 (Saturday). Default `[ 0, 6 ]`. Use `[ 5, 6 ]` for a Friday and Saturday weekend.
 * - `BLD_GF_BIZDAYS_HOLIDAYS`: holidays as "YYYY-MM-DD", for example `[ '2027-01-01' ]`.
 * - `BLD_GF_BIZDAYS_USE_DATES_SUITE`: true uses the holidays and weekend of the Populate and
 *   Calculate Dates suite when that snippet is active. Its holidays are added to the list above.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Open a step's settings in Gravity Flow. Under the schedule, tick "Business days" for the
 *   schedule, due date, expiration or repeat reminders.
 * - Set the delay in days as usual. "3 days" now means 3 business days.
 *
 * FEATURES:
 * - Counts from the same starting point as Gravity Flow (the step start, or the date field) and
 *   keeps the time of day, in the site's time zone.
 * - "Days before" a date field counts business days backwards.
 * - Delays in weeks, hours or minutes stay as set, but move to the next business day when they
 *   would land on a weekend or holiday.
 * - Repeat reminders wait the same number of business days between sends.
 *
 * NOTES:
 * - Gravity Flow sends the first reminder from its own setting in calendar days; there is no hook
 *   for it. Repeat reminders follow the business-day calendar.
 * - Fixed-date schedules ("on this date") are left as set.
 * - Shares the business-day design of the Populate and Calculate Dates suite but does not need it.
 */

// === BEGIN CONFIG ===
/**
 * Days that are not business days.
 *
 * @config array Weekday numbers that are not business days, 0 = Sunday
 */
const BLD_GF_BIZDAYS_WEEKEND = [ 0, 6 ];

/**
 * Holidays.
 *
 * @config array Holidays as YYYY-MM-DD
 */
const BLD_GF_BIZDAYS_HOLIDAYS = [];

/**
 * Use the dates suite calendar.
 *
 * @config bool Use the holidays and weekend of the Populate and Calculate Dates suite when it is active
 */
const BLD_GF_BIZDAYS_USE_DATES_SUITE = true;
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'Gravity_Flow_Step' ) && ! function_exists( 'gravity_flow' ) ) {
			return;
		}
		add_filter( 'gravityflow_step_settings_fields', 'bld_gf_bizdays_settings', 10, 2 );
		add_filter( 'gravityflow_step_schedule_timestamp', static fn( $ts, $type, $step ) => bld_gf_bizdays_adjust( $ts, $type, $step, 'schedule' ), 10, 3 );
		add_filter( 'gravityflow_step_due_date_timestamp', static fn( $ts, $type, $step ) => bld_gf_bizdays_adjust( $ts, $type, $step, 'due_date' ), 10, 3 );
		add_filter( 'gravityflow_step_expiration_timestamp', static fn( $ts, $type, $step ) => bld_gf_bizdays_adjust( $ts, $type, $step, 'expiration' ), 10, 3 );
		add_filter( 'gravityflow_assignee_email_reminder_repeat_days', 'bld_gf_bizdays_reminder_days', 10, 5 );
	}
);

/**
 * Adds the "Business days" checkboxes under the step's schedule setting.
 *
 * @param mixed $settings Step settings sections.
 * @param mixed $step_id  Step ID.
 * @return mixed
 */
function bld_gf_bizdays_settings( $settings, $step_id ) {
	if ( ! is_array( $settings ) || empty( $settings[0]['fields'] ) || ! is_array( $settings[0]['fields'] ) ) {
		return $settings;
	}
	$field = [
		'name'    => 'bld_gf_bizdays',
		'label'   => 'Business days',
		'type'    => 'checkbox',
		'tooltip' => 'Count days in these settings as business days, skipping weekends and holidays.',
		'choices' => [
			[ 'label' => 'Schedule', 'name' => 'bld_gf_bizdays_schedule' ],
			[ 'label' => 'Due date', 'name' => 'bld_gf_bizdays_due_date' ],
			[ 'label' => 'Expiration', 'name' => 'bld_gf_bizdays_expiration' ],
			[ 'label' => 'Repeat reminders', 'name' => 'bld_gf_bizdays_reminders' ],
		],
	];
	$fields = $settings[0]['fields'];
	$at     = count( $fields );
	foreach ( $fields as $i => $existing ) {
		if ( 'scheduled' === rgar( $existing, 'name' ) && 'hidden' !== rgar( $existing, 'type' ) ) {
			$at = $i + 1;
			break;
		}
	}
	array_splice( $fields, $at, 0, [ $field ] );
	$settings[0]['fields'] = $fields;
	return $settings;
}

/** Holidays (Y-m-d => true) and weekend days for a form. */
function bld_gf_bizdays_calendar( $form_id ) {
	$holidays = array_map( 'strval', (array) BLD_GF_BIZDAYS_HOLIDAYS );
	$weekend  = array_map( 'intval', (array) BLD_GF_BIZDAYS_WEEKEND );
	if ( BLD_GF_BIZDAYS_USE_DATES_SUITE && defined( 'BLD_DATES_ACTIVE' ) && class_exists( 'BLD_Dates_Store' ) ) {
		$holidays = array_merge( $holidays, (array) BLD_Dates_Store::holidays( (int) $form_id ) );
		$weekend  = array_map( 'intval', (array) BLD_Dates_Store::weekend() );
	}
	$weekend = array_values( array_unique( array_filter( $weekend, static fn( $d ) => $d >= 0 && $d <= 6 ) ) );
	if ( count( $weekend ) >= 7 ) {
		// Every day off would never end; ignore the weekend instead.
		$weekend = [];
	}
	$set = [];
	foreach ( $holidays as $day ) {
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
			$set[ $day ] = true;
		}
	}
	return [ $set, $weekend ];
}

/** Whether a local date is a business day. */
function bld_gf_bizdays_is_open( DateTimeImmutable $day, array $calendar ) {
	return ! isset( $calendar[0][ $day->format( 'Y-m-d' ) ] ) && ! in_array( (int) $day->format( 'w' ), $calendar[1], true );
}

/**
 * Moves a UTC timestamp by business days in the site's time zone, keeping the time of day.
 * $days 0 moves forward to the next business day only when the moment is not one.
 */
function bld_gf_bizdays_move( $timestamp, $days, array $calendar ) {
	$day  = ( new DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( wp_timezone() );
	$step = $days < 0 ? '-1 day' : '+1 day';
	$left = abs( (int) $days );
	$cap  = 3660;
	if ( 0 === $left ) {
		while ( ! bld_gf_bizdays_is_open( $day, $calendar ) && $cap-- > 0 ) {
			$day = $day->modify( '+1 day' );
		}
		return $day->getTimestamp();
	}
	while ( $left > 0 && $cap-- > 0 ) {
		$day = $day->modify( $step );
		if ( bld_gf_bizdays_is_open( $day, $calendar ) ) {
			--$left;
		}
	}
	return $day->getTimestamp();
}

/**
 * Recomputes a step timestamp in business days when the step asks for it.
 *
 * @param mixed  $timestamp Gravity Flow's timestamp (UTC).
 * @param mixed  $type      delay, date_field or date.
 * @param mixed  $step      Step.
 * @param string $setting   schedule, due_date or expiration.
 * @return mixed
 */
function bld_gf_bizdays_adjust( $timestamp, $type, $step, $setting ) {
	if ( ! $timestamp || ! is_object( $step ) || ! $step->{'bld_gf_bizdays_' . $setting} || ! in_array( $type, [ 'delay', 'date_field' ], true ) ) {
		return $timestamp;
	}
	$calendar = bld_gf_bizdays_calendar( method_exists( $step, 'get_form_id' ) ? $step->get_form_id() : 0 );
	if ( 'delay' === $type ) {
		$base   = (int) $step->get_step_timestamp();
		$offset = trim( (string) $step->{$setting . '_delay_offset'} );
		$unit   = (string) $step->{$setting . '_delay_unit'};
		$sign   = 1;
	} else {
		$offset = trim( (string) $step->{$setting . '_date_field_offset'} );
		$unit   = (string) $step->{$setting . '_date_field_offset_unit'};
		$sign   = 'before' === $step->{$setting . '_date_field_before_after'} ? -1 : 1;
		// Back to the field's own moment: Gravity Flow added or took away the calendar offset.
		$base = (int) $timestamp - $sign * ( 'days' === $unit && is_numeric( $offset ) ? (int) round( (float) $offset * DAY_IN_SECONDS ) : 0 );
	}
	if ( 'days' === $unit && preg_match( '/^\d+$/', $offset ) && $base > 0 ) {
		return bld_gf_bizdays_move( $base, $sign * (int) $offset, $calendar );
	}
	// Weeks, hours, minutes or part days: keep Gravity Flow's moment, off a weekend or holiday.
	return bld_gf_bizdays_move( (int) $timestamp, 0, $calendar );
}

/**
 * Turns the repeat-reminder gap into the calendar days that span the same business days.
 *
 * @param mixed $days     Days between reminders.
 * @param mixed $form     Form.
 * @param mixed $entry    Entry.
 * @param mixed $step     Step.
 * @param mixed $assignee Assignee.
 * @return mixed
 */
function bld_gf_bizdays_reminder_days( $days, $form, $entry, $step, $assignee ) {
	if ( ! is_numeric( $days ) || (int) $days <= 0 || ! is_object( $step ) || ! $step->bld_gf_bizdays_reminders || ! is_object( $assignee ) || ! method_exists( $assignee, 'get_reminder_timestamp' ) ) {
		return $days;
	}
	$last = (int) $assignee->get_reminder_timestamp();
	if ( $last <= 0 ) {
		return $days;
	}
	$next = bld_gf_bizdays_move( $last, (int) $days, bld_gf_bizdays_calendar( (int) rgar( (array) $form, 'id' ) ) );
	return (int) ceil( ( $next - $last ) / DAY_IN_SECONDS );
}
