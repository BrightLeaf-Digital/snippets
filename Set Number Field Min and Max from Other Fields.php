<?php
/**
 * Set Number Field Min and Max from Other Fields
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Take a number field's minimum and maximum from other fields on the same form, for example
 * "nights to book" can be no more than the "nights available" field, or a bid must be at least
 * the "current bid" field.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_RANGE_FIELDS`: the number field, keyed "form ID.field ID", mapped to
 *   `[ minimum field ID, maximum field ID ]`. Use 0 for a side without a limit. For example
 *   `[ '4.7' => [ 5, 6 ] ]` takes field 7's minimum from field 5 and its maximum from field 6.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Type 10 into field 6: field 7 now says "Enter a number no more than 10." and a submission
 *   of 12 is refused with the same message.
 *
 * FEATURES:
 * - The limits update while the visitor types, on the field's min and max and in a note under
 *   it that screen readers announce.
 * - The server reads the other fields again on submission, so changing the page cannot get
 *   past the limits.
 * - A limit field that is empty or hidden by conditional logic sets no limit.
 * - Works with the field's number format, including 9.999,99.
 *
 * NOTES:
 * - The field's own range settings still apply as well.
 */

// === BEGIN CONFIG ===
/**
 * Number fields with limits from other fields.
 *
 * @config array "Form ID.field ID" mapped to [ minimum field ID, maximum field ID ] (0 = no limit)
 */
const BLD_RANGE_FIELDS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		add_filter( 'gform_field_validation', 'bld_range_validate', 10, 4 );
		add_action( 'gform_register_init_scripts', 'bld_range_script', 10, 1 );
	},
	1
);

/**
 * Rules of one form: target field ID => [ min field ID, max field ID ].
 *
 * @param int $form_id Form ID.
 * @return array<int, int[]>
 */
function bld_range_rules( $form_id ) {
	$rules = [];
	foreach ( (array) BLD_RANGE_FIELDS as $key => $pair ) {
		$parts = explode( '.', (string) $key );
		if ( 2 === count( $parts ) && (int) $parts[0] === (int) $form_id && is_array( $pair ) ) {
			$rules[ absint( $parts[1] ) ] = [ absint( rgar( $pair, 0 ) ), absint( rgar( $pair, 1 ) ) ];
		}
	}
	return $rules;
}

/**
 * Value of a limit field in this submission, or null when it sets no limit.
 *
 * @param array $form     Form.
 * @param int   $field_id Limit field ID.
 * @return float|null
 */
function bld_range_bound( $form, $field_id ) {
	$field = $field_id ? GFAPI::get_field( $form, $field_id ) : null;
	if ( ! $field || GFFormsModel::is_field_hidden( $form, $field, [] ) ) {
		return null;
	}
	$raw = GFFormsModel::get_field_value( $field, [] );
	$raw = is_scalar( $raw ) ? bld_range_number( (string) $raw, $field ) : '';
	return is_numeric( $raw ) ? (float) $raw : null;
}

/**
 * A submitted value as a plain number string. Number fields arrive already converted to
 * 9999.99 by Gravity Forms; other fields are converted from their format here.
 *
 * @param string   $raw   Submitted value.
 * @param GF_Field $field Field it came from.
 * @return string
 */
function bld_range_number( $raw, $field ) {
	$raw = trim( $raw );
	return 'number' === $field->get_input_type() ? $raw : (string) GFCommon::clean_number( $raw, (string) $field->numberFormat );
}

/**
 * Refuses a value outside the limits read from the other fields (gform_field_validation).
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_range_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) || ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
		return $result;
	}
	$rule = rgar( bld_range_rules( (int) rgar( $form, 'id' ) ), (int) $field->id );
	if ( ! $rule ) {
		return $result;
	}
	$number = bld_range_number( (string) $value, $field );
	if ( ! is_numeric( $number ) ) {
		return $result; // Gravity Forms reports a value that is not a number.
	}
	$min    = bld_range_bound( $form, $rule[0] );
	$max    = bld_range_bound( $form, $rule[1] );
	$number = (float) $number;
	if ( ( null === $min || $number >= $min ) && ( null === $max || $number <= $max ) ) {
		return $result;
	}
	$result['is_valid'] = false;
	$result['message']  = bld_range_message( $min, $max, (string) $field->numberFormat );
	return $result;
}

/**
 * The note shown under the field and as its error.
 *
 * @param float|null $min    Minimum.
 * @param float|null $max    Maximum.
 * @param string     $format Number format of the field.
 * @return string
 */
function bld_range_message( $min, $max, $format ) {
	$show = static fn( $n ) => 'decimal_comma' === $format ? str_replace( '.', ',', (string) $n ) : (string) $n;
	if ( null !== $min && null !== $max ) {
		return sprintf( 'Enter a number from %s to %s.', $show( $min ), $show( $max ) );
	}
	return null !== $min ? sprintf( 'Enter a number of at least %s.', $show( $min ) ) : sprintf( 'Enter a number no more than %s.', $show( $max ) );
}

/**
 * Adds the live limits script to forms that have rules (gform_register_init_scripts).
 *
 * @param mixed $form Form.
 * @return void
 */
function bld_range_script( $form ) {
	$rules = is_array( $form ) ? bld_range_rules( (int) rgar( $form, 'id' ) ) : [];
	$data  = [];
	foreach ( $rules as $target => $pair ) {
		$field = GFAPI::get_field( $form, $target );
		if ( $field ) {
			$comma  = static fn( $id ) => $id && 'decimal_comma' === rgobj( GFAPI::get_field( $form, $id ), 'numberFormat' );
			$data[] = [ 't' => $target, 'min' => $pair[0], 'max' => $pair[1], 'comma' => $comma( $target ), 'minComma' => $comma( $pair[0] ), 'maxComma' => $comma( $pair[1] ) ];
		}
	}
	if ( ! $data ) {
		return;
	}
	$script = '(() => {
		const formId = ' . (int) $form['id'] . ', rules = ' . wp_json_encode( $data ) . ';
		const form = document.getElementById(`gform_${formId}`);
		if (!form) { return; }
		const num = (id, comma) => {
			const el = form.querySelector(`#input_${formId}_${id}`);
			const box = el ? el.closest(".gfield") : null;
			if (!el || (box && box.style.display === "none")) { return null; }
			let v = String(el.value || "").replace(/[^0-9,.-]/g, "");
			v = comma ? v.replace(/\./g, "").replace(",", ".") : v.replace(/,/g, "");
			return v === "" || isNaN(Number(v)) ? null : Number(v);
		};
		const show = (n, comma) => comma ? String(n).replace(".", ",") : String(n);
		const update = () => rules.forEach((r) => {
			const input = form.querySelector(`#input_${formId}_${r.t}`);
			if (!input) { return; }
			const min = r.min ? num(r.min, r.minComma) : null, max = r.max ? num(r.max, r.maxComma) : null;
			let note = document.getElementById(`bld_range_note_${formId}_${r.t}`);
			if (!note) {
				note = document.createElement("div");
				note.id = `bld_range_note_${formId}_${r.t}`;
				note.className = "gfield_description bld-range-note";
				note.setAttribute("aria-live", "polite");
				input.closest(".ginput_container").after(note);
				input.setAttribute("aria-describedby", `${input.getAttribute("aria-describedby") || ""} ${note.id}`.trim());
			}
			min === null ? input.removeAttribute("min") : input.setAttribute("min", min);
			max === null ? input.removeAttribute("max") : input.setAttribute("max", max);
			let text = "";
			if (min !== null && max !== null) { text = `Enter a number from ${show(min, r.comma)} to ${show(max, r.comma)}.`; }
			else if (min !== null) { text = `Enter a number of at least ${show(min, r.comma)}.`; }
			else if (max !== null) { text = `Enter a number no more than ${show(max, r.comma)}.`; }
			if (note.textContent !== text) { note.textContent = text; }
		});
		if (!form.dataset.bldRange) {
			form.dataset.bldRange = "1";
			form.addEventListener("input", update);
			form.addEventListener("change", update);
		}
		update();
	})();';
	GFFormDisplay::add_init_script( (int) $form['id'], 'bld_range', GFFormDisplay::ON_PAGE_RENDER, $script );
}
