<?php
/**
 * Require a Value That Is Unique Across Several Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Refuse a value that was already submitted in any of several forms, for example an email
 * address that must register only once across a set of event forms.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_RULESLITE_1_RULES`: the field to check, keyed "form ID.field ID", mapped to a list of
 *   `[ form ID, field ID ]` pairs to look in. Include the field itself to count its own form,
 *   for example `[ '3.2' => [ [ 3, 2 ], [ 7, 4 ] ] ]`.
 * - `BLD_RULESLITE_1_MESSAGE`: the message shown when the value was already used.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Submit form 3 with an email already in form 7's field 4: the field shows the message.
 *
 * FEATURES:
 * - One indexed database lookup per check, however many forms and entries are listed.
 * - Only active entries count; trashed and spam entries do not.
 * - Empty values are left to the field's Required setting.
 *
 * FILTERS:
 * - `bld_ruleslite_1_message` ( string $message, GF_Field $field ): the message shown.
 *
 * NOTES:
 * - Gravity Forms' own "No Duplicates" checks one form only; this file checks several.
 * - Part of the Validation Rules Builder for Gravity Forms, which adds lengths, domains and
 *   format presets. It stands down while that suite runs its "unique" module.
 * - Editing an existing entry (Gravity Flow, GravityView) would find the entry's own value;
 *   use the rule on new submissions.
 * - Matching follows the database collation, which usually ignores letter case.
 * - The check runs when the form is submitted, so two submissions in the same moment could
 *   both pass, as with Gravity Forms' own "No Duplicates".
 */

// === BEGIN CONFIG ===
/**
 * Fields to check.
 *
 * @config array Form ID.field ID mapped to a list of [ form ID, field ID ] to look in
 */
const BLD_RULESLITE_1_RULES = [];

/**
 * Message.
 *
 * @config string Message shown when the value was already used
 */
const BLD_RULESLITE_1_MESSAGE = 'This value has already been used.';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_RULES_ACTIVE' ) && function_exists( 'bld_rules_module_enabled' ) && bld_rules_module_enabled( 'unique' ) ) {
			return; // The suite runs this module.
		}
		add_filter( 'gform_field_validation', 'bld_ruleslite_1_validate', 10, 4 );
	},
	1
);

/**
 * Rejects a value found in any listed form (gform_field_validation).
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_ruleslite_1_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) ) {
		return $result;
	}
	$rules   = (array) BLD_RULESLITE_1_RULES;
	$sources = $rules[ (int) rgar( $form, 'id' ) . '.' . (int) $field->id ] ?? null;
	// An email field with a confirmation input sends [ email, confirmation ].
	$value = is_array( $value ) && 'email' === $field->get_input_type() ? reset( $value ) : $value;
	$value = is_scalar( $value ) ? trim( (string) $value ) : '';
	if ( ! is_array( $sources ) || '' === $value ) {
		return $result;
	}
	global $wpdb;
	$where = [];
	$args  = [];
	foreach ( $sources as $pair ) {
		$source_form  = is_array( $pair ) ? absint( rgar( $pair, 0 ) ) : 0;
		$source_field = is_array( $pair ) ? (string) rgar( $pair, 1 ) : '';
		if ( $source_form && 1 === preg_match( '/^\d+(\.\d+)?$/', $source_field ) ) {
			$where[] = '( m.form_id = %d AND m.meta_key = %s )';
			array_push( $args, $source_form, $source_field );
		}
	}
	if ( ! $where ) {
		return $result;
	}
	$meta   = GFFormsModel::get_entry_meta_table_name();
	$table  = GFFormsModel::get_entry_table_name();
	$args[] = $value;
	$found  = $wpdb->get_var(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from Gravity Forms, placeholders built above.
			"SELECT 1 FROM {$meta} m INNER JOIN {$table} e ON e.id = m.entry_id WHERE ( " . implode( ' OR ', $where ) . " ) AND m.meta_value = %s AND e.status = 'active' LIMIT 1",
			$args
		)
	);
	if ( ! $found ) {
		return $result;
	}
	$result['is_valid'] = false;
	$result['message']  = (string) apply_filters( 'bld_ruleslite_1_message', (string) BLD_RULESLITE_1_MESSAGE, $field );
	return $result;
}
