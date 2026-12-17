<?php
/**
 * Exclude Fields from the Gravity Forms All Fields Merge Tag
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Keep chosen fields out of {all_fields} in notifications and confirmations, either for good with
 * a field setting or for one email with a modifier.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - None. The setting is on each field.
 *
 * USAGE:
 * - Field setting: in the form editor, open a field's Advanced tab and tick "Hide from {all_fields}".
 * - Modifier: {all_fields:exclude[3,5]} leaves out fields 3 and 5 in that one place.
 * - {all_fields:include[3]} shows field 3 in that one place even when its setting hides it, for
 *   example in the office notification.
 * - The modifiers combine with Gravity Forms' own: {all_fields:admin,noadmin,exclude[3]}.
 *
 * FEATURES:
 * - Works on sections too: hiding a section field hides its heading row.
 * - The setting is saved on the field, so it is exported and imported with the form.
 * - The setting also applies to {all_fields_display_empty}.
 * - Only {all_fields} changes. Single-field merge tags such as {Email:3}, the entry screen and
 *   exports still show the field.
 *
 * NOTES:
 * - Product fields are listed in the order summary at the end of {all_fields}, which this does
 *   not change.
 * - Part of "All Fields Designer for Gravity Forms". It stands down while that suite runs its
 *   "exclude" module, which reads the same field setting, and the suite adds personal-data flags,
 *   HTML fields, collapsible sections, before-and-after edits and per-notification layouts.
 * - Deleting the snippet leaves the setting on the fields, where it does nothing; installing it
 *   again brings it back.
 */

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_ALLFIELDS_ACTIVE' ) && function_exists( 'bld_allfields_module_enabled' ) && bld_allfields_module_enabled( 'exclude' ) ) {
			return;
		}
		add_filter( 'gform_merge_tag_filter', 'bld_allfieldslite_1_filter', 10, 6 );
		add_action( 'gform_field_advanced_settings', 'bld_allfieldslite_1_setting', 10, 2 );
		add_action( 'gform_editor_js', 'bld_allfieldslite_1_editor_js' );
	},
	1
);

/**
 * Hides a field's {all_fields} row when its setting or an exclude modifier says so.
 *
 * @param mixed $value     Row value; false hides the row.
 * @param mixed $merge_tag Merge tag name (all_fields or all_fields_display_empty here).
 * @param mixed $modifiers Modifiers as written, for example "admin,exclude[3,5]".
 * @param mixed $field     Field.
 * @param mixed $raw       Raw value.
 * @param mixed $format    html or text.
 * @return mixed
 */
function bld_allfieldslite_1_filter( $value, $merge_tag, $modifiers, $field, $raw = null, $format = 'html' ) {
	if ( ! in_array( $merge_tag, [ 'all_fields', 'all_fields_display_empty' ], true ) || false === $value || ! is_object( $field ) || ! isset( $field->id ) ) {
		return $value;
	}
	$id      = (int) $field->id;
	$exclude = bld_allfieldslite_1_ids( $modifiers, 'exclude' );
	if ( in_array( $id, $exclude, true ) ) {
		return false;
	}
	if ( ! empty( $field->bldAllfieldsHide ) && ! in_array( $id, bld_allfieldslite_1_ids( $modifiers, 'include' ), true ) ) {
		return false;
	}
	return $value;
}

/**
 * Field IDs listed in an exclude[...] or include[...] modifier.
 *
 * @param mixed  $modifiers Modifiers as written.
 * @param string $name      exclude or include.
 * @return int[]
 */
function bld_allfieldslite_1_ids( $modifiers, $name ) {
	if ( ! is_string( $modifiers ) || ! preg_match( '/(?:^|,)\s*' . $name . '\[([^\]]*)\]/', $modifiers, $m ) ) {
		return [];
	}
	$ids = array_map( 'intval', preg_split( '/[\s,]+/', $m[1], -1, PREG_SPLIT_NO_EMPTY ) );
	return array_values( array_filter( $ids ) );
}

/**
 * The "Hide from {all_fields}" checkbox on the field's Advanced tab.
 *
 * @param mixed $position Settings position.
 * @param mixed $form_id  Form ID.
 * @return void
 */
function bld_allfieldslite_1_setting( $position, $form_id ) {
	if ( 50 !== (int) $position ) {
		return;
	}
	?>
	<li class="bld_allfields_hide_setting field_setting">
		<input type="checkbox" id="bld_allfields_hide" onclick="SetFieldProperty('bldAllfieldsHide', this.checked);">
		<label for="bld_allfields_hide" class="inline">Hide from {all_fields}</label>
	</li>
	<?php
}

/**
 * Shows the checkbox for every field type and loads its state.
 *
 * @return void
 */
function bld_allfieldslite_1_editor_js() {
	?>
	<script>
	(function ($) {
		if (typeof fieldSettings !== 'undefined') {
			Object.keys(fieldSettings).forEach((type) => {
				if (!/(^|,\s*)\.bld_allfields_hide_setting/.test(fieldSettings[type])) {
					fieldSettings[type] += ', .bld_allfields_hide_setting';
				}
			});
		}
		$(document).on('gform_load_field_settings', (event, field) => {
			$('#bld_allfields_hide').prop('checked', !!(field && field.bldAllfieldsHide));
		});
	})(jQuery);
	</script>
	<?php
}
