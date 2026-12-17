<?php
/**
 * Count Days or Business Days Between Two Dates in Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Fill a field with the number of days, or business days, between two Date fields, as the
 * visitor picks the dates and again on the server when the form is submitted.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_DATESLITE_2_COUNTS`: target fields keyed "form ID.field ID", each mapped to
 *   `[ start field ID, end field ID, unit, include both ends ]`. Unit is `days` or
 *   `business_days`. For example `[ '6.9' => [ 7, 8, 'business_days', true ] ]`.
 * - `BLD_DATESLITE_2_WEEKEND`: weekday numbers that are not business days, 0 = Sunday to
 *   6 = Saturday. Default Saturday and Sunday.
 * - `BLD_DATESLITE_2_HOLIDAYS`: dates that are not business days, as "YYYY-MM-DD".
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Use a Number field as the target. With start Monday, end Friday and "include both ends",
 *   days gives 5 and business days gives 5; without it, 4.
 *
 * FEATURES:
 * - The saved count is always worked out again on the server from the submitted dates, so it
 *   cannot be typed or crafted.
 * - The count is empty until both dates are filled, and when the end is before the start.
 * - Works with each Date field's own date format.
 *
 * NOTES:
 * - The live count in the browser works with Date Picker fields; other date types are counted
 *   on the server only.
 * - Part of "Populate and Calculate Dates in Gravity Forms". It stands down while that suite
 *   runs its "date_diff" module.
 */

// === BEGIN CONFIG ===
/**
 * Count fields.
 *
 * @config array "Form ID.field ID" mapped to [ start field ID, end field ID, unit, include both ends ]
 */
const BLD_DATESLITE_2_COUNTS = [];

/**
 * Days that are not business days.
 *
 * @config array Weekday numbers, 0 = Sunday ... 6 = Saturday
 */
const BLD_DATESLITE_2_WEEKEND = [ 0, 6 ];

/**
 * Holidays.
 *
 * @config array Dates as "YYYY-MM-DD" that are not business days
 */
const BLD_DATESLITE_2_HOLIDAYS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_DATES_ACTIVE' ) && function_exists( 'bld_dates_module_enabled' ) && bld_dates_module_enabled( 'date_diff' ) ) {
			return;
		}
		add_filter( 'gform_pre_validation', 'bld_dateslite_2_force' );
		add_action( 'gform_pre_submission', 'bld_dateslite_2_force' );
		add_action( 'gform_register_init_scripts', 'bld_dateslite_2_script', 10, 1 );
	},
	6
);

/**
 * Rules for a form: target field ID => [ start, end, unit, inclusive ].
 *
 * @param int $form_id Form ID.
 * @return array
 */
function bld_dateslite_2_rules( $form_id ) {
	$out = [];
	foreach ( (array) BLD_DATESLITE_2_COUNTS as $key => $rule ) {
		$parts = explode( '.', (string) $key );
		if ( 2 === count( $parts ) && (int) $parts[0] === (int) $form_id && is_array( $rule ) && count( $rule ) >= 2 ) {
			$out[ (int) $parts[1] ] = [ (int) $rule[0], (int) $rule[1], 'business_days' === ( $rule[2] ?? '' ) ? 'business_days' : 'days', ! empty( $rule[3] ) ];
		}
	}
	return $out;
}

/**
 * Counts days or business days from $start to $end (Y-m-d). Null when the end is earlier.
 *
 * @param string $start     Start date.
 * @param string $end       End date.
 * @param string $unit      days or business_days.
 * @param bool   $inclusive Count both ends.
 * @return int|null
 */
function bld_dateslite_2_count( $start, $end, $unit, $inclusive ) {
	$a = DateTimeImmutable::createFromFormat( '!Y-m-d', $start, new DateTimeZone( 'UTC' ) );
	$b = DateTimeImmutable::createFromFormat( '!Y-m-d', $end, new DateTimeZone( 'UTC' ) );
	if ( ! $a || ! $b || $b < $a ) {
		return null;
	}
	if ( 'days' === $unit ) {
		return (int) $a->diff( $b )->days + ( $inclusive ? 1 : 0 );
	}
	$weekend  = array_map( 'intval', (array) BLD_DATESLITE_2_WEEKEND );
	$holidays = array_map( 'strval', (array) BLD_DATESLITE_2_HOLIDAYS );
	$count    = 0;
	for ( $d = $inclusive ? $a : $a->modify( '+1 day' ); $d <= $b; $d = $d->modify( '+1 day' ) ) {
		if ( ! in_array( (int) $d->format( 'w' ), $weekend, true ) && ! in_array( $d->format( 'Y-m-d' ), $holidays, true ) ) {
			++$count;
		}
	}
	return $count;
}

/**
 * A submitted Date field as Y-m-d, or ''.
 *
 * @param array $form     Form.
 * @param int   $field_id Date field ID.
 * @return string
 */
function bld_dateslite_2_posted( $form, $field_id ) {
	$field = GFAPI::get_field( $form, $field_id );
	if ( ! $field || 'date' !== $field->get_input_type() ) {
		return '';
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read during Gravity Forms' own submission handling.
	$raw  = isset( $_POST[ 'input_' . $field_id ] ) ? wp_unslash( $_POST[ 'input_' . $field_id ] ) : '';
	$raw  = is_array( $raw ) ? array_map( 'sanitize_text_field', $raw ) : sanitize_text_field( (string) $raw );
	$date = GFCommon::parse_date( $raw, $field->dateFormat ? $field->dateFormat : 'mdy' );
	if ( empty( $date['year'] ) || ! checkdate( (int) $date['month'], (int) $date['day'], (int) $date['year'] ) ) {
		return '';
	}
	return sprintf( '%04d-%02d-%02d', $date['year'], $date['month'], $date['day'] );
}

/**
 * Sets every count field from the submitted dates, before validation and before saving.
 *
 * @param array $form Form (filter value on gform_pre_validation, argument on gform_pre_submission).
 * @return array
 */
function bld_dateslite_2_force( $form ) {
	if ( ! is_array( $form ) || empty( $form['id'] ) ) {
		return $form;
	}
	foreach ( bld_dateslite_2_rules( $form['id'] ) as $target => $rule ) {
		$start                         = bld_dateslite_2_posted( $form, $rule[0] );
		$end                           = bld_dateslite_2_posted( $form, $rule[1] );
		$count                         = ( '' === $start || '' === $end ) ? null : bld_dateslite_2_count( $start, $end, $rule[2], $rule[3] );
		$_POST[ 'input_' . $target ] = null === $count ? '' : (string) $count;
	}
	return $form;
}

/**
 * Adds the live count for Date Picker fields.
 *
 * @param array $form Form.
 * @return void
 */
function bld_dateslite_2_script( $form ) {
	$rules = bld_dateslite_2_rules( rgar( $form, 'id' ) );
	if ( ! $rules || ! class_exists( 'GFFormDisplay' ) ) {
		return;
	}
	$fields = [];
	foreach ( $rules as $rule ) {
		foreach ( [ $rule[0], $rule[1] ] as $id ) {
			$field         = GFAPI::get_field( $form, $id );
			$fields[ $id ] = $field && $field->dateFormat ? $field->dateFormat : 'mdy';
		}
	}
	$data   = wp_json_encode( [ 'form' => (int) $form['id'], 'rules' => $rules, 'formats' => $fields, 'weekend' => array_map( 'intval', (array) BLD_DATESLITE_2_WEEKEND ), 'holidays' => array_values( array_map( 'strval', (array) BLD_DATESLITE_2_HOLIDAYS ) ) ], JSON_HEX_TAG | JSON_HEX_AMP );
	$script = '(function(){const cfg=' . $data . ';' . <<<'JS'
const parse = (value, format) => {
	const parts = String(value || '').trim().split(/[\/.\-]/);
	if (parts.length !== 3) { return null; }
	const pos = format.slice(0, 3);
	const [y, m, d] = pos === 'ymd' ? [parts[0], parts[1], parts[2]] : (pos === 'dmy' ? [parts[2], parts[1], parts[0]] : [parts[2], parts[0], parts[1]]);
	const date = new Date(Date.UTC(Number(y), Number(m) - 1, Number(d)));
	return y.length === 4 && date.getUTCMonth() === Number(m) - 1 && date.getUTCDate() === Number(d) ? date : null;
};
const ymd = (date) => date.toISOString().slice(0, 10);
const count = (a, b, unit, inclusive) => {
	if (!a || !b || b < a) { return ''; }
	if (unit === 'days') { return String(Math.round((b - a) / 86400000) + (inclusive ? 1 : 0)); }
	let n = 0;
	const d = new Date(a.getTime());
	if (!inclusive) { d.setUTCDate(d.getUTCDate() + 1); }
	for (; d <= b; d.setUTCDate(d.getUTCDate() + 1)) {
		if (!cfg.weekend.includes(d.getUTCDay()) && !cfg.holidays.includes(ymd(d))) { n++; }
	}
	return String(n);
};
const input = (id) => document.getElementById('input_' + cfg.form + '_' + id);
const update = () => {
	Object.keys(cfg.rules).forEach((target) => {
		const [start, end, unit, inclusive] = cfg.rules[target];
		const out = input(target);
		const a = input(start);
		const b = input(end);
		if (!out || !a || !b) { return; }
		const value = count(parse(a.value, cfg.formats[start]), parse(b.value, cfg.formats[end]), unit, inclusive);
		if (out.value !== value) {
			out.value = value;
			out.dispatchEvent(new Event('change', { bubbles: true }));
		}
	});
};
Object.keys(cfg.formats).forEach((id) => {
	const el = input(id);
	if (el && !el.dataset.bldDateslite2) {
		el.dataset.bldDateslite2 = '1';
		el.addEventListener('change', update);
		el.addEventListener('input', update);
	}
});
update();
})();
JS;
	GFFormDisplay::add_init_script( $form['id'], 'bld_dateslite_2', GFFormDisplay::ON_PAGE_RENDER, $script );
}
