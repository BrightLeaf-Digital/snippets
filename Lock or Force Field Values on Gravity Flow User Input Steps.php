<?php
/**
 * Lock or Force Field Values on Gravity Flow User Input Steps
 *
 * @gravityforms
 * @gravityflow
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * On a Gravity Flow User Input step, keep chosen fields read-only for the assignee, and set
 * chosen fields to fixed values that the assignee cannot change.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later and Gravity Flow 3.0 or later.
 *
 * CONFIGURATION:
 * - None in this file. Two settings are added to every User Input step, under the step's own
 *   settings: "Locked fields" and "Forced values".
 *
 * USAGE:
 * - Locked fields: pick fields the assignee may see but never change on this step, even when
 *   "Editable fields" says otherwise.
 * - Forced values: one per line, "field ID = value", for example `5 = Approved by finance` or
 *   `7.3 = {user:display_name}`. Merge tags work. The value is written when the step starts and
 *   again when it completes, and the field is locked for the assignee.
 *
 * FEATURES:
 * - Enforced on the server through Gravity Flow's own editable-fields list, so the inbox form,
 *   the step's REST API endpoint and crafted submissions all save nothing for these fields.
 * - A submitted value for a locked field is ignored. When it differs from the stored value (a
 *   crafted change, not the hidden copy Gravity Flow posts for calculations), the entry gets a
 *   note.
 * - The workflow timeline shows which forced values were set.
 *
 * HOOKS USED (checked against the installed Gravity Flow 3.1.2 source):
 * - `gravityflow_step_settings_fields` (class-gravity-flow.php, feed_settings_fields()).
 * - `gravityflow_editable_fields_user_input` (steps/traits/trait-editable-fields.php,
 *   get_editable_fields(), applied through gf_apply_filters).
 * - `gravityflow_validation_user_input` (steps/class-step-user-input.php).
 * - `gravityflow_step_start` and `gravityflow_step_complete` (steps/class-step.php).
 *
 * NOTES:
 * - Gravity Flow recalculates calculation fields on every save of the step. A forced value on a
 *   calculation field is written again when the step completes; to keep a calculation unchanged
 *   use "Protect Hidden Calculation Fields during Approval Step".
 * - Forcing a value on a field with sub-inputs (such as 7.3) locks the whole field.
 */

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) || ! function_exists( 'gravity_flow' ) ) {
			return;
		}
		add_filter( 'gravityflow_step_settings_fields', 'bld_gf_lockui_settings', 10, 2 );
		add_filter( 'gravityflow_editable_fields_user_input', 'bld_gf_lockui_editable', 100, 2 );
		add_filter( 'gravityflow_validation_user_input', 'bld_gf_lockui_flag_attempts', 10, 3 );
		add_action( 'gravityflow_step_start', 'bld_gf_lockui_apply_forced', 10, 5 );
		add_action( 'gravityflow_step_complete', 'bld_gf_lockui_apply_forced', 10, 5 );
	},
	15
);

/**
 * Adds the two settings to the User Input step section.
 *
 * @param array $settings Step settings sections (filter value).
 * @param int   $step_id  Step ID, 0 for a new step.
 * @return array
 */
function bld_gf_lockui_settings( $settings, $step_id ) {
	if ( ! is_array( $settings ) ) {
		return $settings;
	}
	$form    = GFAPI::get_form( absint( rgget( 'id' ) ) );
	$choices = [];
	foreach ( (array) rgar( $form, 'fields' ) as $field ) {
		if ( ! $field->displayOnly && ! in_array( $field->type, [ 'html', 'section', 'page', 'captcha' ], true ) ) {
			$choices[] = [ 'label' => GFCommon::get_label( $field ) . ' (#' . (int) $field->id . ')', 'value' => (string) $field->id ];
		}
	}
	foreach ( $settings as $i => $section ) {
		if ( 'gravityflow-step-settings-user_input' !== rgar( $section, 'id' ) ) {
			continue;
		}
		$settings[ $i ]['fields'][] = [
			'name'     => 'bld_gf_lockui_locked',
			'label'    => 'Locked fields',
			'type'     => 'select',
			'multiple' => true,
			'choices'  => $choices,
			'tooltip'  => 'Fields the assignee can see but not change on this step, even if they are editable.',
		];
		$settings[ $i ]['fields'][] = [
			'name'    => 'bld_gf_lockui_forced',
			'label'   => 'Forced values',
			'type'    => 'textarea',
			'class'   => 'medium',
			'tooltip' => 'One per line: field ID = value. Merge tags work. Written when the step starts and when it completes; the field is locked.',
		];
	}
	return $settings;
}

/**
 * Locked field IDs of a step (including fields with a forced value).
 *
 * @param object $step Gravity Flow step.
 * @return int[]
 */
function bld_gf_lockui_locked_ids( $step ) {
	$meta   = is_object( $step ) && method_exists( $step, 'get_feed_meta' ) ? (array) $step->get_feed_meta() : [];
	$locked = array_map( 'absint', (array) ( $meta['bld_gf_lockui_locked'] ?? [] ) );
	foreach ( array_keys( bld_gf_lockui_forced( $step ) ) as $input_id ) {
		$locked[] = absint( $input_id );
	}
	return array_values( array_unique( array_filter( $locked ) ) );
}

/**
 * Forced values of a step: input ID => raw value (merge tags not yet replaced).
 *
 * @param object $step Gravity Flow step.
 * @return array
 */
function bld_gf_lockui_forced( $step ) {
	$meta   = is_object( $step ) && method_exists( $step, 'get_feed_meta' ) ? (array) $step->get_feed_meta() : [];
	$forced = [];
	foreach ( preg_split( '/\r\n|\r|\n/', (string) ( $meta['bld_gf_lockui_forced'] ?? '' ) ) as $line ) {
		if ( preg_match( '/^\s*(\d+(?:\.\d+)?)\s*=\s*(.*?)\s*$/', $line, $m ) ) {
			$forced[ $m[1] ] = $m[2];
		}
	}
	return $forced;
}

/**
 * Removes locked fields from what the assignee may edit (and from what Gravity Flow saves).
 *
 * @param array  $editable_fields Field IDs (filter value).
 * @param object $step            Current step.
 * @return array
 */
function bld_gf_lockui_editable( $editable_fields, $step ) {
	$locked = bld_gf_lockui_locked_ids( $step );
	if ( ! $locked || ! is_array( $editable_fields ) ) {
		return $editable_fields;
	}
	return array_values( array_filter( $editable_fields, static fn( $id ) => ! in_array( absint( $id ), $locked, true ) ) );
}

/**
 * Notes on the entry when a value was submitted for a locked field (it is not saved).
 *
 * @param mixed  $validation_result Validation result (filter value).
 * @param object $step              Current step.
 * @param string $new_status        New status.
 * @return mixed
 */
function bld_gf_lockui_flag_attempts( $validation_result, $step, $new_status ) {
	$locked = bld_gf_lockui_locked_ids( $step );
	if ( ! $locked || ! method_exists( $step, 'get_entry_id' ) ) {
		return $validation_result;
	}
	// Gravity Flow posts the stored value of locked fields other fields depend on (calculations,
	// conditional logic), so only a value that differs from the stored one counts.
	$entry = GFAPI::get_entry( (int) $step->get_entry_id() );
	$form  = GFAPI::get_form( (int) $step->get_form_id() );
	$tried = [];
	foreach ( $locked as $id ) {
		$field = is_array( $form ) ? GFAPI::get_field( $form, $id ) : null;
		foreach ( $_POST as $key => $posted ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read only; Gravity Flow verified the request.
			if ( ! is_string( $posted ) || is_wp_error( $entry ) || ! preg_match( '/^input_' . $id . '(?:_(\d+))?$/', (string) $key, $m ) ) {
				continue;
			}
			$stored = (string) rgar( $entry, isset( $m[1] ) ? $id . '.' . $m[1] : (string) $id );
			$value  = trim( wp_unslash( $posted ) );
			if ( $field && 'number' === $field->get_input_type() && '' !== $value ) {
				$value = (string) GFCommon::clean_number( $value, $field->numberFormat );
			}
			if ( $value !== $stored && ! ( is_numeric( $value ) && is_numeric( $stored ) && (float) $value === (float) $stored ) ) {
				$tried[] = $id;
				break;
			}
		}
	}
	if ( $tried ) {
		$user = wp_get_current_user();
		GFAPI::add_note(
			(int) $step->get_entry_id(),
			(int) $user->ID,
			(string) ( $user->display_name ? $user->display_name : 'Workflow' ),
			'Ignored submitted values for locked field(s) #' . implode( ', #', $tried ) . ' on step "' . $step->get_name() . '".',
			'bld_gf_lockui',
			'warning'
		);
	}
	return $validation_result;
}

/**
 * Writes the forced values when a User Input step starts and when it completes.
 *
 * @param int    $step_id  Step ID.
 * @param int    $entry_id Entry ID.
 * @param int    $form_id  Form ID.
 * @param string $status   Step status.
 * @param object $step     Step.
 * @return void
 */
function bld_gf_lockui_apply_forced( $step_id, $entry_id, $form_id, $status, $step ) {
	if ( ! is_object( $step ) || ! method_exists( $step, 'get_type' ) || 'user_input' !== $step->get_type() ) {
		return;
	}
	$forced = bld_gf_lockui_forced( $step );
	if ( ! $forced ) {
		return;
	}
	$form  = GFAPI::get_form( (int) $form_id );
	$entry = GFAPI::get_entry( (int) $entry_id );
	if ( ! $form || is_wp_error( $entry ) ) {
		return;
	}
	$set = [];
	foreach ( $forced as $input_id => $raw ) {
		$field = GFAPI::get_field( $form, absint( $input_id ) );
		if ( ! $field ) {
			continue;
		}
		$value = GFCommon::replace_variables( $raw, $form, $entry, false, false, false, 'text' );
		if ( (string) rgar( $entry, (string) $input_id ) !== $value ) {
			GFAPI::update_entry_field( (int) $entry_id, (string) $input_id, $value );
			$set[] = '#' . $input_id;
		}
	}
	if ( $set && method_exists( $step, 'add_note' ) ) {
		$step->add_note( $step->get_name() . ': set forced values for field(s) ' . implode( ', ', $set ) . '.' );
	}
}
