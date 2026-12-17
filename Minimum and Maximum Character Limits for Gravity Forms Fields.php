<?php
/**
 * Minimum and Maximum Character Limits for Gravity Forms Fields
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Require a minimum number of characters in a text or paragraph field, and a maximum, for
 * example a 50-character minimum on a "Tell us about your project" field.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_RULESLITE_3_LIMITS`: fields keyed "form ID.field ID", each mapped to
 *   `[ minimum, maximum ]`; 0 means no limit. For example `[ '4.6' => [ 50, 500 ] ]`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - With `[ 50, 500 ]`, an answer of 20 characters is refused with "Enter at least 50
 *   characters." An empty optional field is still allowed.
 *
 * FEATURES:
 * - The server counts the characters, so a crafted submission cannot get past the limits.
 * - The maximum also turns on Gravity Forms' own character counter under the field.
 * - Counts letters, not bytes, so accented and non-Latin text counts correctly. Spaces at the
 *   ends are ignored, and HTML tags in a rich text paragraph are not counted.
 *
 * NOTES:
 * - Part of the Validation Rules Builder for Gravity Forms, which adds word counts, uniqueness,
 *   domains and format presets. It stands down while that suite runs its "length" module.
 */

// === BEGIN CONFIG ===
/**
 * Character limits.
 *
 * @config array "Form ID.field ID" mapped to [ minimum, maximum ] (0 = no limit)
 */
const BLD_RULESLITE_3_LIMITS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_RULES_ACTIVE' ) && function_exists( 'bld_rules_module_enabled' ) && bld_rules_module_enabled( 'length' ) ) {
			return; // The suite runs this module.
		}
		add_filter( 'gform_field_validation', 'bld_ruleslite_3_validate', 10, 4 );
		add_filter( 'gform_pre_render', 'bld_ruleslite_3_counter', 10, 1 );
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
function bld_ruleslite_3_limits( $form_id, $field_id ) {
	$limits = (array) BLD_RULESLITE_3_LIMITS;
	$key    = (int) $form_id . '.' . (int) $field_id;
	if ( ! isset( $limits[ $key ] ) || ! is_array( $limits[ $key ] ) ) {
		return null;
	}
	return [ absint( rgar( $limits[ $key ], 0 ) ), absint( rgar( $limits[ $key ], 1 ) ) ];
}

/**
 * Enforces both limits (gform_field_validation).
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_ruleslite_3_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) || ! is_scalar( $value ) ) {
		return $result;
	}
	$limits = bld_ruleslite_3_limits( (int) rgar( $form, 'id' ), (int) $field->id );
	if ( ! $limits ) {
		return $result;
	}
	$text = str_replace( "\r\n", "\n", (string) $value );
	if ( 'textarea' === $field->get_input_type() && ! empty( $field->useRichTextEditor ) ) {
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
	}
	$text  = trim( $text );
	$count = mb_strlen( $text, 'UTF-8' );
	if ( 0 === $count ) {
		return $result;
	}
	if ( $limits[1] && $count > $limits[1] ) {
		$result['message'] = sprintf( 'Enter no more than %d characters (now %d).', $limits[1], $count );
	} elseif ( $limits[0] && $count < $limits[0] ) {
		$result['message'] = sprintf( 'Enter at least %d characters (now %d).', $limits[0], $count );
	} else {
		return $result;
	}
	$result['is_valid'] = false;
	return $result;
}

/**
 * Gives text and paragraph fields the maximum so Gravity Forms shows its counter (gform_pre_render).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_ruleslite_3_counter( $form ) {
	foreach ( is_array( $form ) ? (array) rgar( $form, 'fields' ) : [] as $field ) {
		if ( ! is_object( $field ) || ! in_array( $field->get_input_type(), [ 'text', 'textarea' ], true ) ) {
			continue;
		}
		$limits = bld_ruleslite_3_limits( (int) $form['id'], (int) $field->id );
		if ( $limits && $limits[1] && ( 0 === absint( $field->maxLength ) || absint( $field->maxLength ) > $limits[1] ) ) {
			$field->maxLength = $limits[1];
		}
	}
	return $form;
}
