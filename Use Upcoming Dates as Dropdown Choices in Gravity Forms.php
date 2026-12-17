<?php
/**
 * Use Upcoming Dates as Dropdown Choices in Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Fill a Drop Down or Radio Buttons field with the next few dates that fall on chosen weekdays,
 * such as "the next 6 Tuesdays and Thursdays", so visitors pick a real upcoming date.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_DATESLITE_3_FIELDS`: Drop Down or Radio Buttons fields keyed "form ID.field ID", each
 *   mapped to `[ how many, weekdays, label format, days from today to start ]`. Weekdays are
 *   numbers, 0 = Sunday to 6 = Saturday. For example `[ '3.4' => [ 6, [ 2, 4 ], 'l, F j', 1 ] ]`.
 * - `BLD_DATESLITE_3_SKIP`: dates never offered, as "YYYY-MM-DD" (holidays, closures).
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - With the example, a form opened on Monday offers Tuesday, Thursday, the next Tuesday and so
 *   on, six dates in all. Choice labels follow the format ("Tuesday, March 2"); the saved value
 *   is the date as YYYY-MM-DD.
 *
 * FEATURES:
 * - Dates are counted from the site's today, in its time zone.
 * - The server only accepts one of the offered dates, so a crafted or out-of-date choice is
 *   rejected with a message asking to pick again.
 * - Labels use the site language for day and month names.
 *
 * NOTES:
 * - Part of "Populate and Calculate Dates in Gravity Forms". It stands down while that suite
 *   runs its "date_choices" module.
 */

// === BEGIN CONFIG ===
/**
 * Fields to fill with dates.
 *
 * @config array "Form ID.field ID" mapped to [ how many, weekdays, label format, days to start ]
 */
const BLD_DATESLITE_3_FIELDS = [];

/**
 * Dates to leave out.
 *
 * @config array Dates as "YYYY-MM-DD" never offered
 */
const BLD_DATESLITE_3_SKIP = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_DATES_ACTIVE' ) && function_exists( 'bld_dates_module_enabled' ) && bld_dates_module_enabled( 'date_choices' ) ) {
			return;
		}
		foreach ( [ 'gform_pre_render', 'gform_pre_validation', 'gform_pre_submission_filter', 'gform_admin_pre_render' ] as $hook ) {
			add_filter( $hook, 'bld_dateslite_3_choices' );
		}
		add_filter( 'gform_field_validation', 'bld_dateslite_3_validate', 10, 4 );
	},
	6
);

/**
 * The upcoming dates for a rule: Y-m-d => label.
 *
 * @param array $rule [ count, weekdays, format, start offset ].
 * @return array
 */
function bld_dateslite_3_dates( $rule ) {
	$count    = max( 1, min( 60, (int) ( $rule[0] ?? 5 ) ) );
	$weekdays = array_map( 'intval', (array) ( $rule[1] ?? [] ) );
	$format   = (string) ( $rule[2] ?? '' );
	$format   = '' === $format ? (string) get_option( 'date_format' ) : $format;
	$skip     = array_map( 'strval', (array) BLD_DATESLITE_3_SKIP );
	$day      = ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( sprintf( '%+d day', (int) ( $rule[3] ?? 0 ) ) );
	$out      = [];
	for ( $guard = 0; count( $out ) < $count && $guard < 800; $guard++, $day = $day->modify( '+1 day' ) ) {
		if ( ( ! $weekdays || in_array( (int) $day->format( 'w' ), $weekdays, true ) ) && ! in_array( $day->format( 'Y-m-d' ), $skip, true ) ) {
			$out[ $day->format( 'Y-m-d' ) ] = (string) wp_date( $format, $day->getTimestamp(), wp_timezone() );
		}
	}
	return $out;
}

/**
 * The rule for a field, or null.
 *
 * @param int    $form_id Form ID.
 * @param object $field   Field.
 * @return array|null
 */
function bld_dateslite_3_rule( $form_id, $field ) {
	if ( ! is_object( $field ) || ! in_array( $field->get_input_type(), [ 'select', 'radio' ], true ) ) {
		return null;
	}
	$rules = (array) BLD_DATESLITE_3_FIELDS;
	$rule  = $rules[ (int) $form_id . '.' . (int) $field->id ] ?? null;
	return is_array( $rule ) ? $rule : null;
}

/**
 * Replaces the field's choices with the upcoming dates.
 *
 * @param array $form Form (filter value).
 * @return array
 */
function bld_dateslite_3_choices( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return $form;
	}
	foreach ( $form['fields'] as $field ) {
		$rule = bld_dateslite_3_rule( $form['id'], $field );
		if ( ! $rule ) {
			continue;
		}
		$choices = [];
		foreach ( bld_dateslite_3_dates( $rule ) as $value => $label ) {
			$choices[] = [ 'text' => $label, 'value' => $value, 'isSelected' => false ];
		}
		$field->choices = $choices;
	}
	return $form;
}

/**
 * Accepts only one of the offered dates.
 *
 * @param array  $result Validation result (filter value).
 * @param mixed  $value  Submitted value.
 * @param array  $form   Form.
 * @param object $field  Field.
 * @return array
 */
function bld_dateslite_3_validate( $result, $value, $form, $field ) {
	$rule = bld_dateslite_3_rule( rgar( $form, 'id' ), $field );
	if ( ! $rule || ! is_string( $value ) || '' === $value || ! rgar( $result, 'is_valid' ) ) {
		return $result;
	}
	if ( ! array_key_exists( $value, bld_dateslite_3_dates( $rule ) ) ) {
		$result['is_valid'] = false;
		$result['message']  = 'That date is no longer available. Please choose one of the dates shown.';
	}
	return $result;
}
