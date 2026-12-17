<?php
/**
 * Require a Value That Exists in Another Form
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Reject a submission unless the value typed into a field already exists in another
 * form's entries, for example a member number or an invitation code.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_RULESLITE_2_MAP`: the field to check, keyed "form ID.field ID", mapped to the form and
 *   field to look in, for example `[ '4.3' => [ 12, 5 ] ]`.
 * - `BLD_RULESLITE_2_MESSAGE`: the message shown when the value is not found.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Submit a value that is not in form 12: the field shows the error message.
 *
 * FEATURES:
 * - One indexed database lookup per check, however many entries the other form has.
 * - Only active entries count; trashed and spam entries do not.
 * - Empty values are left to the field's Required setting.
 *
 * FILTERS:
 * Change the message:
 *
 *     add_filter( 'bld_ruleslite_2_message', function ( $message, $field ) {
 *         return $message;
 *     }, 10, 2 );
 *
 * NOTES:
 * - Need more rules on one screen? The Validation Rules Builder for Gravity Forms adds
 *   uniqueness, lengths, domains and format presets. This file stands down while that suite
 *   runs its "exists" module.
 * - The form tells visitors whether a value exists. For secret codes, add reCAPTCHA so the
 *   form cannot be used to guess them.
 * - Matching follows the database collation, which usually ignores letter case.
 */

// === BEGIN CONFIG ===
/**
 * Fields to check.
 *
 * @config array Form ID.field ID mapped to [ source form ID, source field ID ]
 */
const BLD_RULESLITE_2_MAP = [];

/**
 * Message.
 *
 * @config string Message shown when the value is not found
 */
const BLD_RULESLITE_2_MESSAGE = 'We could not find this value. Check it and try again.';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_RULES_ACTIVE' ) && function_exists( 'bld_rules_module_enabled' ) && bld_rules_module_enabled( 'exists' ) ) {
			return; // The suite runs this module.
		}
		add_filter( 'gform_field_validation', 'bld_ruleslite_2_validate', 10, 4 );
	},
	1
);

/**
 * Rejects a value missing from the source form (gform_field_validation).
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_ruleslite_2_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) ) {
		return $result;
	}
	$map    = (array) BLD_RULESLITE_2_MAP;
	$source = $map[ (int) rgar( $form, 'id' ) . '.' . (int) $field->id ] ?? null;
	// An email field with a confirmation input sends [ email, confirmation ].
	$value = is_array( $value ) && 'email' === $field->get_input_type() ? reset( $value ) : $value;
	$value = is_scalar( $value ) ? trim( (string) $value ) : '';
	if ( ! is_array( $source ) || '' === $value ) {
		return $result;
	}
	$source_form  = absint( rgar( $source, 0 ) );
	$source_field = (string) rgar( $source, 1 );
	if ( ! $source_form || 1 !== preg_match( '/^\d+(\.\d+)?$/', $source_field ) ) {
		return $result;
	}
	global $wpdb;
	$meta  = GFFormsModel::get_entry_meta_table_name();
	$table = GFFormsModel::get_entry_table_name();
	$found = $wpdb->get_var(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from Gravity Forms.
			"SELECT 1 FROM {$meta} m INNER JOIN {$table} e ON e.id = m.entry_id WHERE m.form_id = %d AND m.meta_key = %s AND m.meta_value = %s AND e.status = 'active' LIMIT 1",
			$source_form,
			$source_field,
			$value
		)
	);
	if ( $found ) {
		return $result;
	}
	$result['is_valid'] = false;
	$result['message']  = (string) apply_filters( 'bld_ruleslite_2_message', (string) BLD_RULESLITE_2_MESSAGE, $field );
	return $result;
}
