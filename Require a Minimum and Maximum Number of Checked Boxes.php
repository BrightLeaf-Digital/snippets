<?php
/**
 * Require a Minimum and Maximum Number of Checked Boxes
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Make visitors tick at least and at most a set number of boxes in a checkbox field.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_CHOICESLITE_3_LIMITS`: checkbox fields keyed "form ID.field ID", each mapped to
 *   `[ minimum, maximum ]`; 0 means no limit. For example `[ '3.5' => [ 2, 3 ] ]`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - With `[ 2, 3 ]`, a visitor must tick two or three boxes. Once three are ticked the others
 *   are disabled until one is unticked.
 *
 * FEATURES:
 * - The server enforces both limits, so a crafted submission cannot get past them.
 * - The minimum applies when the field is required or anything is ticked; an optional field
 *   can stay empty.
 * - Screen readers hear when the maximum is reached.
 *
 * NOTES:
 * - Part of "Choice Controls for Gravity Forms". It stands down while that suite runs its
 *   "min_max" module, and the suite names any field here that has no matching setting.
 */

// === BEGIN CONFIG ===
/**
 * Checked-box limits.
 *
 * @config array "Form ID.field ID" mapped to [ minimum, maximum ] (0 = no limit)
 */
const BLD_CHOICESLITE_3_LIMITS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_CHOICES_ACTIVE' ) && function_exists( 'bld_choices_module_enabled' ) && bld_choices_module_enabled( 'min_max' ) ) {
			return;
		}
		add_filter( 'gform_field_validation', 'bld_choiceslite_3_validate', 10, 4 );
		add_action( 'gform_register_init_scripts', 'bld_choiceslite_3_script', 10, 1 );
	},
	1
);

/**
 * Limits of a field: [ min, max ], or null.
 *
 * @param int $form_id  Form ID.
 * @param int $field_id Field ID.
 * @return int[]|null
 */
function bld_choiceslite_3_limits( $form_id, $field_id ) {
	$limits = (array) BLD_CHOICESLITE_3_LIMITS;
	$key    = (int) $form_id . '.' . (int) $field_id;
	if ( ! isset( $limits[ $key ] ) || ! is_array( $limits[ $key ] ) ) {
		return null;
	}
	return [ absint( rgar( $limits[ $key ], 0 ) ), absint( rgar( $limits[ $key ], 1 ) ) ];
}

/**
 * Enforces both limits.
 *
 * @param array    $result Validation result (filter value).
 * @param mixed    $value  Submitted value.
 * @param array    $form   Form.
 * @param GF_Field $field  Field.
 * @return array
 */
function bld_choiceslite_3_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) || 'checkbox' !== $field->get_input_type() ) {
		return $result;
	}
	$limits = bld_choiceslite_3_limits( (int) rgar( $form, 'id' ), (int) $field->id );
	if ( ! $limits ) {
		return $result;
	}
	$count = 0;
	foreach ( (array) $field->inputs as $input ) {
		$posted = rgpost( 'input_' . str_replace( '.', '_', (string) $input['id'] ) );
		$count += is_scalar( $posted ) && '' !== (string) $posted ? 1 : 0;
	}
	if ( $limits[1] && $count > $limits[1] ) {
		$result['message'] = sprintf( 'Choose no more than %d.', $limits[1] );
	} elseif ( $limits[0] && $count < $limits[0] && ( $count > 0 || ! empty( $field->isRequired ) ) ) {
		$result['message'] = sprintf( 'Choose at least %d.', $limits[0] );
	} else {
		return $result;
	}
	$result['is_valid'] = false;
	return $result;
}

/**
 * Starts the browser part (disables boxes at the maximum) on every render.
 *
 * @param array $form Form.
 * @return void
 */
function bld_choiceslite_3_script( $form ) {
	$max = [];
	foreach ( (array) rgar( $form, 'fields' ) as $field ) {
		$limits = bld_choiceslite_3_limits( (int) $form['id'], (int) $field->id );
		if ( $limits && $limits[1] ) {
			$max[ (string) $field->id ] = $limits[1];
		}
	}
	if ( ! $max || ! class_exists( 'GFFormDisplay' ) ) {
		return;
	}
	$script = <<<'JS'
((formId, max) => {
	const form = document.getElementById(`gform_${formId}`);
	if (!form) {
		return;
	}
	const apply = (id, announce) => {
		const el = document.getElementById(`field_${formId}_${id}`);
		if (!el) {
			return;
		}
		const boxes = Array.from(el.querySelectorAll('.gchoice input[type="checkbox"]'));
		const full = boxes.filter((b) => b.checked).length >= max[id];
		boxes.forEach((box) => {
			if (box.dataset.bldOrig === undefined) {
				box.dataset.bldOrig = box.disabled ? '1' : '';
			}
			box.disabled = box.dataset.bldOrig === '1' || (full && !box.checked);
		});
		if (full && announce && window.wp && window.wp.a11y && window.wp.a11y.speak) {
			window.wp.a11y.speak(`You have chosen ${max[id]}, the most allowed.`);
		}
	};
	Object.keys(max).forEach((id) => apply(id, false));
	if (form.dataset.bldMax !== '1') {
		form.dataset.bldMax = '1';
		form.addEventListener('change', (event) => {
			const el = event.target.type === 'checkbox' ? event.target.closest('.gfield') : null;
			const id = el ? el.id.split('_').pop() : '';
			if (max[id]) {
				apply(id, event.target.checked);
			}
		});
	}
})
JS;
	$script .= '(' . (int) $form['id'] . ',' . wp_json_encode( $max ) . ');';
	GFFormDisplay::add_init_script( (int) $form['id'], 'bld_choiceslite_3', GFFormDisplay::ON_PAGE_RENDER, $script );
}
