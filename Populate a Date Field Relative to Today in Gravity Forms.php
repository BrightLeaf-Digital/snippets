<?php
/**
 * Populate a Date Field Relative to Today in Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Fill a Date field with a date counted from today, such as "today + 3 business days" or
 * "today - 1 month", optionally locked so the visitor cannot change it.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_DATESLITE_1_FIELDS`: Date fields keyed "form ID.field ID", each mapped to
 *   `[ amount, unit, locked ]`. Unit is `days`, `business_days`, `weeks`, `months` or `years`;
 *   amount can be negative; locked is true or false. For example
 *   `[ '4.2' => [ 3, 'business_days', true ] ]`.
 * - `BLD_DATESLITE_1_WEEKEND`: weekday numbers that are not business days, 0 = Sunday to
 *   6 = Saturday. Default Saturday and Sunday.
 * - `BLD_DATESLITE_1_HOLIDAYS`: dates that are not business days, as "YYYY-MM-DD".
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - With `[ 3, 'business_days', true ]` a form opened on Thursday shows the next Tuesday, and
 *   the visitor cannot change it.
 *
 * FEATURES:
 * - "Today" is the site's date, from Settings > General time zone, not the visitor's or server's.
 * - Locked dates are read-only in the browser and recomputed on the server when the form is
 *   submitted, so the saved date is always right.
 * - Unlocked dates are only a starting value the visitor can change.
 * - The date is shown in the field's own date format.
 *
 * NOTES:
 * - Locking works on Date Picker fields; Date Field and Date Drop Down fields get the starting
 *   value only.
 * - On pages served from a full-page cache the shown date can be the day the page was cached.
 *   Use "Load Fresh Gravity Forms on Cached Pages" there; locked dates are still saved right.
 * - Part of "Populate and Calculate Dates in Gravity Forms". It stands down while that suite
 *   runs its "relative_date" module.
 */

// === BEGIN CONFIG ===
/**
 * Date fields to fill.
 *
 * @config array "Form ID.field ID" mapped to [ amount, unit, locked ]
 */
const BLD_DATESLITE_1_FIELDS = [];

/**
 * Days that are not business days.
 *
 * @config array Weekday numbers, 0 = Sunday ... 6 = Saturday
 */
const BLD_DATESLITE_1_WEEKEND = [ 0, 6 ];

/**
 * Holidays.
 *
 * @config array Dates as "YYYY-MM-DD" that are not business days
 */
const BLD_DATESLITE_1_HOLIDAYS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_DATES_ACTIVE' ) && function_exists( 'bld_dates_module_enabled' ) && bld_dates_module_enabled( 'relative_date' ) ) {
			return;
		}
		add_filter( 'gform_pre_render', 'bld_dateslite_1_render' );
		add_filter( 'gform_pre_validation', 'bld_dateslite_1_force' );
		add_action( 'gform_pre_submission', 'bld_dateslite_1_force' );
	},
	6
);

/**
 * Adds an amount of a unit to a Y-m-d date.
 *
 * @param string $ymd    Start date, Y-m-d.
 * @param int    $amount Amount, may be negative.
 * @param string $unit   days, business_days, weeks, months or years.
 * @return string Y-m-d.
 */
function bld_dateslite_1_add( $ymd, $amount, $unit ) {
	$date = new DateTimeImmutable( $ymd, wp_timezone() );
	if ( 'business_days' !== $unit ) {
		$map = [ 'days' => 'day', 'weeks' => 'week', 'months' => 'month', 'years' => 'year' ];
		return $date->modify( sprintf( '%+d %s', $amount, $map[ $unit ] ?? 'day' ) )->format( 'Y-m-d' );
	}
	$weekend  = array_map( 'intval', (array) BLD_DATESLITE_1_WEEKEND );
	$holidays = array_map( 'strval', (array) BLD_DATESLITE_1_HOLIDAYS );
	$step     = $amount < 0 ? -1 : 1;
	$left     = abs( (int) $amount );
	// Guard against a configuration where no day is a business day.
	for ( $guard = 0; $left > 0 && $guard < 3700; $guard++ ) {
		$date = $date->modify( sprintf( '%+d day', $step ) );
		if ( ! in_array( (int) $date->format( 'w' ), $weekend, true ) && ! in_array( $date->format( 'Y-m-d' ), $holidays, true ) ) {
			--$left;
		}
	}
	return $date->format( 'Y-m-d' );
}

/**
 * The rule for a field, or null.
 *
 * @param int $form_id  Form ID.
 * @param int $field_id Field ID.
 * @return array|null [ amount, unit, locked ]
 */
function bld_dateslite_1_rule( $form_id, $field_id ) {
	$rules = (array) BLD_DATESLITE_1_FIELDS;
	$rule  = $rules[ (int) $form_id . '.' . (int) $field_id ] ?? null;
	if ( ! is_array( $rule ) || ! is_numeric( $rule[0] ?? null ) ) {
		return null;
	}
	$unit = in_array( $rule[1] ?? '', [ 'days', 'business_days', 'weeks', 'months', 'years' ], true ) ? $rule[1] : 'days';
	return [ (int) $rule[0], $unit, ! empty( $rule[2] ) ];
}

/**
 * Today's computed date for a field in the field's display format.
 *
 * @param object $field Date field.
 * @param array  $rule  Rule.
 * @return string
 */
function bld_dateslite_1_value( $field, $rule ) {
	$ymd = bld_dateslite_1_add( wp_date( 'Y-m-d' ), $rule[0], $rule[1] );
	return GFCommon::date_display( $ymd, 'ymd_dash', $field->dateFormat ? $field->dateFormat : 'mdy' );
}

/**
 * Sets the starting value and locks Date Picker fields marked locked.
 *
 * @param array $form Form (filter value).
 * @return array
 */
function bld_dateslite_1_render( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return $form;
	}
	foreach ( $form['fields'] as $field ) {
		$rule = 'date' === $field->get_input_type() ? bld_dateslite_1_rule( $form['id'], $field->id ) : null;
		if ( ! $rule ) {
			continue;
		}
		$field->defaultValue = bld_dateslite_1_value( $field, $rule );
		if ( is_array( $field->inputs ) && in_array( $field->dateType, [ 'datefield', 'datedropdown' ], true ) ) {
			// Three-input dates take their starting values per input: .1 month, .2 day, .3 year.
			$parts  = explode( '-', bld_dateslite_1_add( wp_date( 'Y-m-d' ), $rule[0], $rule[1] ) );
			$by_sub = [ '1' => $parts[1], '2' => $parts[2], '3' => $parts[0] ];
			$inputs = $field->inputs;
			foreach ( $inputs as $i => $input ) {
				$sub                          = substr( strrchr( (string) $input['id'], '.' ), 1 );
				$inputs[ $i ]['defaultValue'] = $by_sub[ $sub ] ?? '';
			}
			$field->inputs = $inputs;
		}
		if ( $rule[2] && 'datepicker' === ( $field->dateType ? $field->dateType : 'datepicker' ) ) {
			$field->cssClass = trim( $field->cssClass . ' bld-dateslite-1-locked' );
			$selector        = '#input_' . (int) $form['id'] . '_' . (int) $field->id;
			// Read-only input with no calendar button. A configure callback that returns false also
			// keeps Gravity Forms' date picker from rendering its calendar for this field.
			$toggle = 'datepicker_toggle_input_' . (int) $form['id'] . '_' . (int) $field->id;
			$script = 'document.querySelectorAll(' . wp_json_encode( $selector ) . ').forEach((el) => { el.readOnly = true; el.setAttribute("aria-readonly", "true"); });'
				. '(() => { const t = document.getElementById(' . wp_json_encode( $toggle ) . '); if (t) { t.hidden = true; t.disabled = true; } })();'
				. 'if (!window.bldDateslite1Locked) { window.bldDateslite1Locked = {}; gform.addFilter("gform_datepicker_options_pre_init", (o, formId, fieldId) => { if (window.bldDateslite1Locked[formId + "_" + fieldId]) { o.configure = () => false; o.openOnFocus = false; } return o; }); }'
				. 'window.bldDateslite1Locked[' . wp_json_encode( (int) $form['id'] . '_' . (int) $field->id ) . '] = true;';
			if ( class_exists( 'GFFormDisplay' ) ) {
				GFFormDisplay::add_init_script( $form['id'], 'bld_dateslite_1_' . (int) $field->id, GFFormDisplay::ON_PAGE_RENDER, $script );
			}
		}
	}
	return $form;
}

/**
 * Overwrites locked Date Picker values with the server's date before validation and saving.
 *
 * @param array $form Form (filter value on gform_pre_validation, argument on gform_pre_submission).
 * @return array
 */
function bld_dateslite_1_force( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return $form;
	}
	foreach ( $form['fields'] as $field ) {
		$rule = 'date' === $field->get_input_type() ? bld_dateslite_1_rule( $form['id'], $field->id ) : null;
		if ( $rule && $rule[2] && 'datepicker' === ( $field->dateType ? $field->dateType : 'datepicker' ) ) {
			$_POST[ 'input_' . (int) $field->id ] = bld_dateslite_1_value( $field, $rule );
		}
	}
	return $form;
}
