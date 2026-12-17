<?php
/**
 * Require a Minimum and Maximum Number of Uploaded Files
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Make visitors upload at least, and at most, a set number of files in a multi-file upload
 * field. Gravity Forms has a maximum but no minimum.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_UPLOADSLITE_3_LIMITS`: multi-file upload fields keyed "form ID.field ID", each mapped
 *   to `[ minimum, maximum ]`; 0 means no limit. For example `[ '3.5' => [ 2, 4 ] ]`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - With `[ 2, 4 ]`, a submission with one file or five files is refused with a message on the
 *   field. Files already uploaded on an earlier page, or saved with the entry, count too.
 *
 * FEATURES:
 * - The server counts the files, so a crafted submission cannot get past the limits.
 * - The maximum is also given to the uploader, so it stops a visitor adding too many.
 * - The minimum applies when the field is required or has any file; an optional field can stay
 *   empty.
 *
 * NOTES:
 * - Part of "File Upload Manager for Gravity Forms", which also limits total size and renames,
 *   zips and deletes uploads. It stands down while that suite runs its "file_rules" module.
 * - Single-file upload fields hold one file at most, so they are skipped.
 */

// === BEGIN CONFIG ===
/**
 * File count limits.
 *
 * @config array "Form ID.field ID" mapped to [ minimum, maximum ] (0 = no limit)
 */
const BLD_UPLOADSLITE_3_LIMITS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_UPLOADS_ACTIVE' ) && function_exists( 'bld_uploads_module_enabled' ) && bld_uploads_module_enabled( 'file_rules' ) ) {
			return;
		}
		add_filter( 'gform_field_validation', 'bld_uploadslite_3_validate', 10, 4 );
		add_filter( 'gform_pre_render', 'bld_uploadslite_3_uploader_max', 10, 1 );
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
function bld_uploadslite_3_limits( $form_id, $field_id ) {
	$limits = (array) BLD_UPLOADSLITE_3_LIMITS;
	$key    = (int) $form_id . '.' . (int) $field_id;
	if ( ! isset( $limits[ $key ] ) || ! is_array( $limits[ $key ] ) ) {
		return null;
	}
	return [ absint( rgar( $limits[ $key ], 0 ) ), absint( rgar( $limits[ $key ], 1 ) ) ];
}

/**
 * Counts the field's files: kept from earlier pages, new in this request, and saved with the
 * entry when it is being edited.
 *
 * @param GF_Field $field Field.
 * @param mixed    $value Field value (saved files as JSON when editing).
 * @return int
 */
function bld_uploadslite_3_count( $field, $value ) {
	if ( method_exists( $field, 'get_submission_files' ) ) {
		$files = $field->get_submission_files();
		$count = count( (array) rgar( $files, 'existing' ) ) + count( (array) rgar( $files, 'new' ) );
	} else {
		$count = count( (array) rgars( GFFormsModel::$uploaded_files, (int) $field->formId . '/input_' . (int) $field->id ) );
	}
	$saved = is_array( $value ) ? $value : json_decode( (string) $value, true );
	return $count + ( is_array( $saved ) ? count( $saved ) : 0 );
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
function bld_uploadslite_3_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) || 'fileupload' !== $field->get_input_type() || empty( $field->multipleFiles ) ) {
		return $result;
	}
	$limits = bld_uploadslite_3_limits( (int) rgar( $form, 'id' ), (int) $field->id );
	if ( ! $limits ) {
		return $result;
	}
	$count = bld_uploadslite_3_count( $field, $value );
	if ( $limits[1] && $count > $limits[1] ) {
		$result['message'] = sprintf( 'Upload no more than %d files.', $limits[1] );
	} elseif ( $limits[0] && $count < $limits[0] && ( $count > 0 || ! empty( $field->isRequired ) ) ) {
		$result['message'] = sprintf( 'Upload at least %d files.', $limits[0] );
	} else {
		return $result;
	}
	$result['is_valid'] = false;
	return $result;
}

/**
 * Gives the maximum to the uploader so it refuses extra files in the browser (gform_pre_render).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_uploadslite_3_uploader_max( $form ) {
	foreach ( is_array( $form ) ? (array) rgar( $form, 'fields' ) : [] as $field ) {
		$limits = is_object( $field ) && ! empty( $field->multipleFiles ) ? bld_uploadslite_3_limits( (int) $form['id'], (int) $field->id ) : null;
		if ( $limits && $limits[1] && ( 0 === absint( $field->maxFiles ) || absint( $field->maxFiles ) > $limits[1] ) ) {
			$field->maxFiles = $limits[1];
		}
	}
	return $form;
}
