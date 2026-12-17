<?php
/**
 * Add a None of the Above Option to Gravity Forms Checkboxes
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Make one checkbox choice exclusive: ticking "None of the above" clears the other choices, and
 * ticking any other choice clears "None of the above".
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_CHOICESLITE_1_FIELDS`: checkbox fields keyed "form ID.field ID", each mapped to the
 *   value of its exclusive choice, for example `[ '3.5' => 'None of the above' ]`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Add a last choice "None of the above" to the checkbox field and set its value here.
 *
 * FEATURES:
 * - Works with the mouse and the keyboard (Space on a checkbox), and announces what it cleared
 *   to screen readers.
 * - The server refuses a submission that ticks the exclusive choice together with another one.
 *
 * NOTES:
 * - Part of "Choice Controls for Gravity Forms". It stands down while that suite runs its
 *   "none_above" module, and the suite names any field here that has no matching setting.
 */

// === BEGIN CONFIG ===
/**
 * Exclusive choices.
 *
 * @config array "Form ID.field ID" mapped to the value of the exclusive choice
 */
const BLD_CHOICESLITE_1_FIELDS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_CHOICES_ACTIVE' ) && function_exists( 'bld_choices_module_enabled' ) && bld_choices_module_enabled( 'none_above' ) ) {
			return;
		}
		add_filter( 'gform_field_validation', 'bld_choiceslite_1_validate', 10, 4 );
		add_action( 'gform_register_init_scripts', 'bld_choiceslite_1_script', 10, 1 );
	},
	1
);

/**
 * Exclusive choice value of a field, or ''.
 *
 * @param int $form_id  Form ID.
 * @param int $field_id Field ID.
 * @return string
 */
function bld_choiceslite_1_value( $form_id, $field_id ) {
	$fields = (array) BLD_CHOICESLITE_1_FIELDS;
	$key    = (int) $form_id . '.' . (int) $field_id;
	return isset( $fields[ $key ] ) ? (string) $fields[ $key ] : '';
}

/**
 * Refuses the exclusive choice together with any other.
 *
 * @param array    $result Validation result (filter value).
 * @param mixed    $value  Submitted value.
 * @param array    $form   Form.
 * @param GF_Field $field  Field.
 * @return array
 */
function bld_choiceslite_1_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) || 'checkbox' !== $field->get_input_type() ) {
		return $result;
	}
	$none = bld_choiceslite_1_value( (int) rgar( $form, 'id' ), (int) $field->id );
	if ( '' === $none ) {
		return $result;
	}
	$picked = [];
	foreach ( (array) $field->inputs as $input ) {
		$posted = rgpost( 'input_' . str_replace( '.', '_', (string) $input['id'] ) );
		if ( is_scalar( $posted ) && '' !== (string) $posted ) {
			$picked[] = wp_unslash( (string) $posted );
		}
	}
	if ( count( $picked ) > 1 && in_array( $none, $picked, true ) ) {
		$result['is_valid'] = false;
		$result['message']  = '"None of the above" cannot be combined with other choices.';
	}
	return $result;
}

/**
 * Starts the browser part on every render of a form that uses it.
 *
 * @param array $form Form.
 * @return void
 */
function bld_choiceslite_1_script( $form ) {
	$fields = [];
	foreach ( (array) rgar( $form, 'fields' ) as $field ) {
		$none = bld_choiceslite_1_value( (int) $form['id'], (int) $field->id );
		if ( '' !== $none ) {
			$fields[ (string) $field->id ] = $none;
		}
	}
	if ( ! $fields || ! class_exists( 'GFFormDisplay' ) ) {
		return;
	}
	$script = <<<'JS'
((formId, fields) => {
	const form = document.getElementById(`gform_${formId}`);
	if (!form || form.dataset.bldNone === '1') {
		return;
	}
	form.dataset.bldNone = '1';
	const say = (msg) => window.wp && window.wp.a11y && window.wp.a11y.speak && window.wp.a11y.speak(msg);
	form.addEventListener('change', (event) => {
		const input = event.target;
		const el = input.type === 'checkbox' ? input.closest('.gfield') : null;
		const none = el ? fields[el.id.split('_').pop()] : undefined;
		if (none === undefined || !input.checked) {
			return;
		}
		const isNone = input.value === none;
		let cleared = false;
		el.querySelectorAll('.gchoice input[type="checkbox"]').forEach((box) => {
			if (box !== input && box.checked && (isNone || box.value === none)) {
				box.checked = false;
				cleared = true;
			}
		});
		if (cleared) {
			say(isNone ? 'Other choices cleared.' : '"None of the above" cleared.');
		}
	});
})
JS;
	$script .= '(' . (int) $form['id'] . ',' . wp_json_encode( $fields ) . ');';
	GFFormDisplay::add_init_script( (int) $form['id'], 'bld_choiceslite_1', GFFormDisplay::ON_PAGE_RENDER, $script );
}
