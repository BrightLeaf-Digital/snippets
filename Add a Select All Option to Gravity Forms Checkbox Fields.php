<?php
/**
 * Add a Select All Option to Gravity Forms Checkbox Fields
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Pick every choice in one go: a "Select all" checkbox above a multi-select field, and fields
 * that start with every choice ticked.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_CHOICESLITE_2_FIELDS`: fields keyed "form ID.field ID", each mapped to
 *   `[ 'toggle' => true|false, 'default' => true|false ]`. `toggle` adds "Select all" to a
 *   multi-select; `default` ticks every choice of a checkbox or multi-select field when the form
 *   first shows.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - `[ '3.5' => [ 'toggle' => true ], '3.6' => [ 'default' => true ] ]`: field 5 (a
 *   multi-select) gets a "Select all" checkbox; field 6 starts fully ticked.
 * - For a "Select all" on a checkbox field, use the field's own Gravity Forms setting
 *   ("Enable Select All" under the field's choices).
 *
 * FEATURES:
 * - "Select all" is a real labelled checkbox, so it works with the keyboard and screen readers,
 *   and it follows the field: it turns off when one choice is deselected.
 * - Disabled options are left alone.
 * - "Check all by default" only applies before the first submit, so a visitor's choices are
 *   never overwritten.
 *
 * NOTES:
 * - Part of "Choice Controls for Gravity Forms". It stands down while that suite runs its
 *   "select_all" module, and the suite names any field here that has no matching setting.
 */

// === BEGIN CONFIG ===
/**
 * Select-all fields.
 *
 * @config array "Form ID.field ID" mapped to [ 'toggle' => bool, 'default' => bool ]
 */
const BLD_CHOICESLITE_2_FIELDS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_CHOICES_ACTIVE' ) && function_exists( 'bld_choices_module_enabled' ) && bld_choices_module_enabled( 'select_all' ) ) {
			return;
		}
		add_filter( 'gform_pre_render', 'bld_choiceslite_2_defaults', 20, 1 );
		add_action( 'gform_register_init_scripts', 'bld_choiceslite_2_script', 10, 1 );
	},
	1
);

/**
 * Settings of a field.
 *
 * @param int $form_id  Form ID.
 * @param int $field_id Field ID.
 * @return array toggle, default.
 */
function bld_choiceslite_2_settings( $form_id, $field_id ) {
	$fields = (array) BLD_CHOICESLITE_2_FIELDS;
	$row    = $fields[ (int) $form_id . '.' . (int) $field_id ] ?? [];
	return [
		'toggle'  => is_array( $row ) && ! empty( $row['toggle'] ),
		'default' => is_array( $row ) && ! empty( $row['default'] ),
	];
}

/**
 * Ticks every choice on the first display.
 *
 * @param array $form Form (filter value).
 * @return array
 */
function bld_choiceslite_2_defaults( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) || (int) rgpost( 'gform_submit' ) === (int) $form['id'] ) {
		return $form;
	}
	foreach ( $form['fields'] as $field ) {
		$type = $field->get_input_type();
		if ( ! in_array( $type, [ 'checkbox', 'multiselect' ], true ) || ! is_array( $field->choices ) || ! bld_choiceslite_2_settings( (int) $form['id'], (int) $field->id )['default'] ) {
			continue;
		}
		$field->choices = array_map(
			static function ( $choice ) {
				$choice['isSelected'] = true;
				return $choice;
			},
			$field->choices
		);
	}
	return $form;
}

/**
 * Adds "Select all" to multi-selects on every render.
 *
 * @param array $form Form.
 * @return void
 */
function bld_choiceslite_2_script( $form ) {
	$ids = [];
	foreach ( (array) rgar( $form, 'fields' ) as $field ) {
		if ( 'multiselect' === $field->get_input_type() && bld_choiceslite_2_settings( (int) $form['id'], (int) $field->id )['toggle'] ) {
			$ids[] = (int) $field->id;
		}
	}
	if ( ! $ids || ! class_exists( 'GFFormDisplay' ) ) {
		return;
	}
	$script = <<<'JS'
((formId, ids) => {
	ids.forEach((id) => {
		const select = document.querySelector(`#field_${formId}_${id} select`);
		if (!select || select.parentNode.querySelector('.bld-choiceslite-all')) {
			return;
		}
		const options = () => Array.from(select.options).filter((o) => o.value !== '' && !o.disabled);
		const wrap = document.createElement('div');
		const box = document.createElement('input');
		const label = document.createElement('label');
		box.type = 'checkbox';
		box.className = 'bld-choiceslite-all';
		box.id = `${select.id}_select_all`;
		label.htmlFor = box.id;
		label.textContent = 'Select all';
		wrap.append(box, label);
		select.parentNode.insertBefore(wrap, select);
		const sync = () => {
			box.checked = options().length > 0 && options().every((o) => o.selected);
		};
		box.addEventListener('change', () => {
			options().forEach((o) => {
				o.selected = box.checked;
			});
			select.dispatchEvent(new Event('change', { bubbles: true }));
			if (window.jQuery) {
				window.jQuery(select).trigger('chosen:updated');
			}
		});
		select.addEventListener('change', sync);
		sync();
	});
})
JS;
	$script .= '(' . (int) $form['id'] . ',' . wp_json_encode( $ids ) . ');';
	GFFormDisplay::add_init_script( (int) $form['id'], 'bld_choiceslite_2', GFFormDisplay::ON_PAGE_RENDER, $script );
}
