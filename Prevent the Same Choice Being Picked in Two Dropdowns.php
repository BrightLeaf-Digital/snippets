<?php
/**
 * Prevent the Same Choice Being Picked in Two Dropdowns
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Stop a visitor from picking the same option in two or more dropdowns, for example the same
 * person for two roles or the same seat twice.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_CHOICESLITE_4_GROUPS`: groups of dropdown fields on one form, each a list of
 *   "form ID.field ID", for example `[ [ '3.5', '3.6', '3.7' ] ]`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Picking "Room 2" in field 5 disables "Room 2" in fields 6 and 7 straight away, and frees it
 *   again when field 5 changes.
 *
 * FEATURES:
 * - The server refuses a submission that picks one option twice, so a crafted POST cannot get
 *   past it.
 * - A dropdown hidden by conditional logic does not block the others.
 *
 * NOTES:
 * - Part of "Choice Controls for Gravity Forms". It stands down while that suite runs its
 *   "no_duplicates" module, and the suite names any field here that has no matching setting.
 *   The suite also covers radio buttons, checkboxes and multi-selects.
 */

// === BEGIN CONFIG ===
/**
 * Dropdown groups.
 *
 * @config array Lists of "form ID.field ID" whose dropdowns may not share a pick
 */
const BLD_CHOICESLITE_4_GROUPS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_CHOICES_ACTIVE' ) && function_exists( 'bld_choices_module_enabled' ) && bld_choices_module_enabled( 'no_duplicates' ) ) {
			return;
		}
		add_filter( 'gform_field_validation', 'bld_choiceslite_4_validate', 10, 4 );
		add_action( 'gform_register_init_scripts', 'bld_choiceslite_4_script', 10, 1 );
	},
	1
);

/**
 * Groups of a form, as lists of field IDs.
 *
 * @param int $form_id Form ID.
 * @return int[][]
 */
function bld_choiceslite_4_groups( $form_id ) {
	$out = [];
	foreach ( (array) BLD_CHOICESLITE_4_GROUPS as $group ) {
		$ids = [];
		foreach ( (array) $group as $key ) {
			$parts = explode( '.', (string) $key );
			if ( 2 === count( $parts ) && (int) $parts[0] === (int) $form_id ) {
				$ids[] = (int) $parts[1];
			}
		}
		if ( count( $ids ) > 1 ) {
			$out[] = $ids;
		}
	}
	return $out;
}

/**
 * Refuses an option already picked in another visible dropdown of the group.
 *
 * @param array    $result Validation result (filter value).
 * @param mixed    $value  Submitted value.
 * @param array    $form   Form.
 * @param GF_Field $field  Field.
 * @return array
 */
function bld_choiceslite_4_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) ) {
		return $result;
	}
	$mine = (string) rgpost( 'input_' . (int) $field->id );
	if ( '' === $mine ) {
		return $result;
	}
	foreach ( bld_choiceslite_4_groups( (int) rgar( $form, 'id' ) ) as $ids ) {
		if ( ! in_array( (int) $field->id, $ids, true ) ) {
			continue;
		}
		foreach ( $ids as $other_id ) {
			$other = GFAPI::get_field( $form, $other_id );
			if ( $other_id === (int) $field->id || ! $other || GFFormsModel::is_field_hidden( $form, $other, [] ) ) {
				continue;
			}
			if ( $mine === (string) rgpost( 'input_' . $other_id ) ) {
				$result['is_valid'] = false;
				$result['message']  = 'This option is already picked in another field.';
				return $result;
			}
		}
	}
	return $result;
}

/**
 * Starts the browser part on every render of a form with a group.
 *
 * @param array $form Form.
 * @return void
 */
function bld_choiceslite_4_script( $form ) {
	$groups = bld_choiceslite_4_groups( (int) rgar( $form, 'id' ) );
	if ( ! $groups || ! class_exists( 'GFFormDisplay' ) ) {
		return;
	}
	$script = <<<'JS'
((formId, groups) => {
	const form = document.getElementById(`gform_${formId}`);
	if (!form) {
		return;
	}
	const select = (id) => document.querySelector(`#field_${formId}_${id} select`);
	const visible = (id) => {
		const el = document.getElementById(`field_${formId}_${id}`);
		return el && el.style.display !== 'none';
	};
	const refresh = () => groups.forEach((ids) => ids.forEach((id) => {
		const mine = select(id);
		if (!mine) {
			return;
		}
		const taken = ids.filter((other) => other !== id && visible(other) && select(other)).map((other) => select(other).value).filter((v) => v !== '');
		Array.from(mine.options).forEach((option) => {
			if (option.dataset.bldOrig === undefined) {
				option.dataset.bldOrig = option.disabled ? '1' : '';
			}
			option.disabled = option.dataset.bldOrig === '1' || (!option.selected && taken.includes(option.value));
		});
		if (window.jQuery) {
			window.jQuery(mine).trigger('chosen:updated');
		}
	}));
	refresh();
	if (form.dataset.bldDup !== '1') {
		form.dataset.bldDup = '1';
		form.addEventListener('change', refresh);
	}
	if (window.jQuery && !window[`bldDupLogic${formId}`]) {
		window[`bldDupLogic${formId}`] = true;
		window.jQuery(document).on('gform_post_conditional_logic', refresh);
	}
})
JS;
	$script .= '(' . (int) $form['id'] . ',' . wp_json_encode( $groups ) . ');';
	GFFormDisplay::add_init_script( (int) $form['id'], 'bld_choiceslite_4', GFFormDisplay::ON_PAGE_RENDER, $script );
}
