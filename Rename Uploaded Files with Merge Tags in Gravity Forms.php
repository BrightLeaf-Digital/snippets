<?php
/**
 * Rename Uploaded Files with Merge Tags in Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Rename files uploaded through a File Upload field from a template, for example
 * "{form_title}-{entry_id}-{filename}", so every file says which entry it belongs to.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_UPLOADSLITE_1_TEMPLATES`: File Upload fields keyed "form ID.field ID", each mapped to a
 *   name template, for example `[ '3.5' => '{form_title}-{entry_id}-{filename}' ]`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Any merge tag works in the template, plus {filename} (the uploaded name without its
 *   extension) and {i} (the file's position in a multi-file field).
 * - The extension is kept, so "{entry_id}-contract" turns "Scan 4.PDF" into "152-contract.pdf".
 *
 * FEATURES:
 * - Renames after the entry is saved and before notifications go out, so emails, the entry
 *   and every merge tag show the new names.
 * - Names are made safe for any server: no folders, tags or extra extensions.
 * - Never overwrites a file: a name already in use gets -1, -2 and so on.
 *
 * FILTERS:
 * - `bld_uploadslite_1_filename` ( string $name, string $url, array $entry, array $form ):
 *   the new name without extension, before it is made safe.
 *
 * NOTES:
 * - Part of "File Upload Manager for Gravity Forms", which also zips, attaches, limits and
 *   deletes uploads on a schedule. It stands down while that suite runs its "rename" module.
 * - Files added later by editing the entry keep the name they were uploaded with.
 */

// === BEGIN CONFIG ===
/**
 * Name templates.
 *
 * @config array "Form ID.field ID" mapped to a name template
 */
const BLD_UPLOADSLITE_1_TEMPLATES = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_UPLOADS_ACTIVE' ) && function_exists( 'bld_uploads_module_enabled' ) && bld_uploads_module_enabled( 'rename' ) ) {
			return;
		}
		add_filter( 'gform_entry_post_save', 'bld_uploadslite_1_rename', 9, 2 );
	},
	1
);

/**
 * Renames the configured fields' files and saves the new URLs (gform_entry_post_save).
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_uploadslite_1_rename( $entry, $form ) {
	$uploads = realpath( (string) rgar( wp_upload_dir( null, false ), 'basedir' ) );
	if ( ! is_array( $entry ) || empty( $entry['id'] ) || ! is_array( $form ) || ! $uploads ) {
		return $entry;
	}
	foreach ( (array) BLD_UPLOADSLITE_1_TEMPLATES as $key => $template ) {
		[ $form_id, $field_id ] = array_map( 'absint', explode( '.', (string) $key ) + [ 0, 0 ] );
		$field                  = $form_id === (int) $form['id'] ? GFAPI::get_field( $form, $field_id ) : null;
		$value                  = $field ? (string) rgar( $entry, (string) $field_id ) : '';
		if ( '' === $value || 'fileupload' !== $field->get_input_type() ) {
			continue;
		}
		$urls = $field->multipleFiles ? json_decode( $value, true ) : [ $value ];
		$new  = [];
		foreach ( is_array( $urls ) ? $urls : [] as $i => $url ) {
			$new[] = bld_uploadslite_1_file( (string) $url, (string) $template, $i + 1, $form, $entry, $uploads );
		}
		$saved = $field->multipleFiles ? wp_json_encode( $new ) : (string) reset( $new );
		if ( $new && $new !== $urls ) {
			$entry[ (string) $field_id ] = $saved;
			GFAPI::update_entry_field( (int) $entry['id'], $field_id, $saved );
			// Gravity Forms reuses this request's upload list if it saves the field again.
			global $_gf_uploaded_files;
			if ( is_array( $_gf_uploaded_files ) && isset( $_gf_uploaded_files[ 'input_' . $field_id ] ) ) {
				$_gf_uploaded_files[ 'input_' . $field_id ] = $saved;
			}
		}
	}
	return $entry;
}

/**
 * Renames one file on disk.
 *
 * @param string $url      File URL from the entry.
 * @param string $template Name template.
 * @param int    $index    Position in the field (1-based).
 * @param array  $form     Form.
 * @param array  $entry    Entry.
 * @param string $uploads  Real path of the uploads folder.
 * @return string The new URL, or the old one when the file is left as it is.
 */
function bld_uploadslite_1_file( $url, $template, $index, $form, $entry, $uploads ) {
	$path = realpath( (string) GFFormsModel::get_physical_file_path( $url, (int) $entry['id'] ) );
	if ( ! $path || ! is_file( $path ) || ! str_starts_with( $path, rtrim( $uploads, '/' ) . '/' ) ) {
		return $url;
	}
	$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
	$name = GFCommon::replace_variables( $template, $form, $entry, false, false, false, 'text' );
	$name = str_replace( [ '{filename}', '{i}' ], [ pathinfo( $path, PATHINFO_FILENAME ), (string) $index ], (string) $name );
	$name = (string) apply_filters( 'bld_uploadslite_1_filename', $name, $url, $entry, $form );
	// Dots become dashes so the name cannot carry a second extension.
	$name = trim( mb_substr( sanitize_file_name( str_replace( '.', '-', wp_strip_all_tags( $name ) ) ), 0, 120 ), '-_ ' );
	$want = $name . ( '' === $ext ? '' : '.' . $ext );
	$dir  = dirname( $path );
	if ( '' === $name || basename( $path ) === $want ) {
		return $url;
	}
	// Claim the name with an exclusive create, so two submissions at once cannot take the same one.
	$target = '';
	for ( $try = 0; $try < 5 && '' === $target; $try++ ) {
		$candidate = $dir . '/' . wp_unique_filename( $dir, $want );
		$handle    = file_exists( $candidate ) ? false : fopen( $candidate, 'x' );
		if ( $handle ) {
			fclose( $handle );
			$target = $candidate;
		}
	}
	if ( '' === $target || ! rename( $path, $target ) ) {
		return $url;
	}
	$new_url = trailingslashit( dirname( $url ) ) . basename( $target );
	// Gravity Forms keeps where each file is stored under a key made from its URL; move it along.
	if ( method_exists( 'GF_Field_FileUpload', 'get_file_upload_path_meta_key_hash' ) ) {
		$old_key = GF_Field_FileUpload::get_file_upload_path_meta_key_hash( $url );
		$info    = gform_get_meta( (int) $entry['id'], $old_key );
		if ( $info ) {
			gform_update_meta( (int) $entry['id'], GF_Field_FileUpload::get_file_upload_path_meta_key_hash( $new_url ), $info );
			gform_delete_meta( (int) $entry['id'], $old_key );
		}
	}
	return $new_url;
}
