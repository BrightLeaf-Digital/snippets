<?php
/**
 * Block Weekends and Holidays in the Gravity Forms Date Picker
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Stop visitors from picking weekend days, holidays, or dates outside a window such as "from
 * tomorrow to 60 days ahead" in a Date Picker field, in the calendar and on the server.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_DATESLITE_4_FIELDS`: Date fields keyed "form ID.field ID", each mapped to
 *   `[ blocked weekdays, first day, last day ]`. Weekdays are numbers, 0 = Sunday to
 *   6 = Saturday. First and last day are counted from today (0 = today); null means no limit.
 *   For example `[ '5.3' => [ [ 5, 6 ], 1, 60 ] ]` blocks Fridays and Saturdays and allows
 *   tomorrow up to 60 days ahead.
 * - `BLD_DATESLITE_4_HOLIDAYS`: dates blocked in every listed field, as "YYYY-MM-DD".
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Blocked days show as unavailable in the calendar. A blocked date typed into the field, or
 *   sent by a crafted submission, fails validation with a clear message.
 *
 * FEATURES:
 * - The server check uses the site's today, in its time zone, and the field's own date format.
 * - Works with Gravity Forms' accessible date picker.
 *
 * NOTES:
 * - The calendar counts "today" on the visitor's device; around midnight it can differ by a day
 *   from the site, and the server check decides.
 * - Part of "Populate and Calculate Dates in Gravity Forms". It stands down while that suite
 *   runs its "picker_limits" module.
 */

// === BEGIN CONFIG ===
/**
 * Date Picker fields to limit.
 *
 * @config array "Form ID.field ID" mapped to [ blocked weekdays, first day, last day ]
 */
const BLD_DATESLITE_4_FIELDS = [];

/**
 * Holidays.
 *
 * @config array Dates as "YYYY-MM-DD" blocked in every listed field
 */
const BLD_DATESLITE_4_HOLIDAYS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_DATES_ACTIVE' ) && function_exists( 'bld_dates_module_enabled' ) && bld_dates_module_enabled( 'picker_limits' ) ) {
			return;
		}
		add_filter( 'gform_field_validation', 'bld_dateslite_4_validate', 10, 4 );
		add_action( 'gform_register_init_scripts', 'bld_dateslite_4_script', 10, 1 );
	},
	6
);

/**
 * The rule for a field: [ weekdays, first, last ], or null.
 *
 * @param int    $form_id Form ID.
 * @param object $field   Field.
 * @return array|null
 */
function bld_dateslite_4_rule( $form_id, $field ) {
	if ( ! is_object( $field ) || 'date' !== $field->get_input_type() ) {
		return null;
	}
	$rules = (array) BLD_DATESLITE_4_FIELDS;
	$rule  = $rules[ (int) $form_id . '.' . (int) $field->id ] ?? null;
	if ( ! is_array( $rule ) ) {
		return null;
	}
	return [
		array_map( 'intval', (array) ( $rule[0] ?? [] ) ),
		isset( $rule[1] ) && is_numeric( $rule[1] ) ? (int) $rule[1] : null,
		isset( $rule[2] ) && is_numeric( $rule[2] ) ? (int) $rule[2] : null,
	];
}

/**
 * Why a Y-m-d date is blocked, or '' when it is allowed.
 *
 * @param string $ymd  Date.
 * @param array  $rule Rule.
 * @return string
 */
function bld_dateslite_4_reason( $ymd, $rule ) {
	$tz    = wp_timezone();
	$date  = DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, $tz );
	$today = new DateTimeImmutable( 'today', $tz );
	if ( ! $date ) {
		return 'Please enter a valid date.';
	}
	if ( in_array( (int) $date->format( 'w' ), $rule[0], true ) ) {
		return 'That day of the week is not available. Please choose another date.';
	}
	if ( in_array( $ymd, array_map( 'strval', (array) BLD_DATESLITE_4_HOLIDAYS ), true ) ) {
		return 'That date is not available. Please choose another date.';
	}
	if ( null !== $rule[1] && $date < $today->modify( sprintf( '%+d day', $rule[1] ) ) ) {
		return 'Please choose a later date.';
	}
	if ( null !== $rule[2] && $date > $today->modify( sprintf( '%+d day', $rule[2] ) ) ) {
		return 'Please choose an earlier date.';
	}
	return '';
}

/**
 * Rejects blocked dates on the server.
 *
 * @param array  $result Validation result (filter value).
 * @param mixed  $value  Submitted value.
 * @param array  $form   Form.
 * @param object $field  Field.
 * @return array
 */
function bld_dateslite_4_validate( $result, $value, $form, $field ) {
	$rule = bld_dateslite_4_rule( rgar( $form, 'id' ), $field );
	if ( ! $rule || ! rgar( $result, 'is_valid' ) || '' === $value || ( is_array( $value ) && ! array_filter( $value ) ) ) {
		return $result;
	}
	$date = GFCommon::parse_date( $value, $field->dateFormat ? $field->dateFormat : 'mdy' );
	$ymd  = empty( $date['year'] ) ? '' : sprintf( '%04d-%02d-%02d', $date['year'], $date['month'], $date['day'] );
	$why  = bld_dateslite_4_reason( $ymd, $rule );
	if ( '' !== $why ) {
		$result['is_valid'] = false;
		$result['message']  = $why;
	}
	return $result;
}

/**
 * Passes the limits to Gravity Forms' date picker.
 *
 * @param array $form Form.
 * @return void
 */
function bld_dateslite_4_script( $form ) {
	$rules = [];
	foreach ( (array) rgar( $form, 'fields' ) as $field ) {
		$rule = bld_dateslite_4_rule( $form['id'], $field );
		if ( $rule ) {
			$rules[ (int) $field->id ] = $rule;
		}
	}
	if ( ! $rules || ! class_exists( 'GFFormDisplay' ) ) {
		return;
	}
	$data   = wp_json_encode( [ 'form' => (int) $form['id'], 'rules' => $rules, 'holidays' => array_values( array_map( 'strval', (array) BLD_DATESLITE_4_HOLIDAYS ) ) ], JSON_HEX_TAG | JSON_HEX_AMP );
	$script = '(function(){const cfg=' . $data . ';' . <<<'JS'
window.bldDateslite4 = window.bldDateslite4 || {};
window.bldDateslite4[cfg.form] = cfg;
if (window.bldDateslite4Hooked) { return; }
window.bldDateslite4Hooked = true;
gform.addFilter('gform_datepicker_options_pre_init', (options, formId, fieldId) => {
	const form = window.bldDateslite4[Number(formId)];
	const rule = form ? form.rules[Number(fieldId)] : null;
	if (!rule) { return options; }
	const [weekdays, first, last] = rule;
	if (first !== null) { options.minDate = first; }
	if (last !== null) { options.maxDate = last; }
	// The date picker cancels its first render when a configure callback exists and renders again
	// only when the callback returns true.
	const configure = options.configure;
	options.configure = function (dc) {
		dc.range.disabledWDays = weekdays.slice();
		form.holidays.forEach((ymd) => {
			const [y, m, d] = ymd.split('-').map(Number);
			if (y && m && d) { dc.setDayDisabled(dc, new Date(y, m - 1, d), true); }
		});
		if (typeof configure === 'function') { configure.apply(this, [dc]); }
		return true;
	};
	return options;
});
})();
JS;
	GFFormDisplay::add_init_script( $form['id'], 'bld_dateslite_4', GFFormDisplay::ON_PAGE_RENDER, $script );
}
