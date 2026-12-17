<?php
/**
 * File Upload Manager for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_uploads_settings
 * @cleanup-cron bld_uploads_retention
 * @cleanup-on delete
 *
 * GOAL:
 * Manage the files people upload through Gravity Forms: rename them, zip them, attach them to
 * notifications, limit how many and how large, copy their names into fields, show them in
 * emails and posts, and delete them on a schedule.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - The PHP zip extension (ZipArchive) for the zip link, which most hosts include.
 *
 * CONFIGURATION:
 * - `BLD_UPLOADS_CAPABILITY`: the capability needed to open Forms then Uploads. Default
 *   'gravityforms_edit_forms'.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Go to Forms then Uploads. Switch modules on or off, then pick a form to set its rules.
 * - Each module can be switched off on its own; the per-form settings below it only apply
 *   while it is on.
 *
 * FEATURES:
 * - Rename (rename): a name template per File Upload field with merge tags plus {filename} and
 *   {i}, for example "{form_title}-{entry_id}-{filename}". Names are made safe, keep their
 *   extension, and never overwrite another file. Runs before notifications go out.
 * - Zip link (zip): {bld_uploads_zip_url} in a notification or confirmation gives a signed,
 *   expiring link that builds a zip of the entry's files when opened, sends it, then deletes it.
 * - Attachments (attach): choose which upload fields each notification attaches, with a size
 *   limit; over the limit the files are left out and a note is added to the entry.
 * - Merge tag options (merge_tag): {Files:5:bld_links} gives a list of links, :bld_images shows
 *   images (for post content), :bld_list gives the file names.
 * - File rules (file_rules): minimum and maximum number of files and a total size limit per
 *   field, checked on the server, plus an optional check that each new file's contents match
 *   its extension. The maximum is also given to the uploader.
 * - Capture names (capture): copy file names and extensions into other fields of the entry.
 * - Retention (retention): delete a form's uploaded files N days after submission, or soon
 *   after its notifications go out, with a preview of what would be deleted. Starred entries
 *   are kept. The entry keeps a note of what was deleted.
 * - Inline images (inline_images): {Files:5:bld_inline} puts image uploads inside the email
 *   itself instead of linking to them.
 *
 * FILTERS:
 * - `bld_uploads_filename` ( string $name, string $url, array $entry, array $form ): the new name
 *   without extension, before it is made safe.
 * - `bld_uploads_retention_skip` ( bool $skip, array $entry, array $form ): return true to keep
 *   an entry's files.
 *
 * NOTES:
 * - Replaces three lite singles, which stand down while their module is on here: "Rename
 *   Uploaded Files with Merge Tags in Gravity Forms" (rename), "Zip All Uploaded Files of a
 *   Gravity Forms Entry" (zip) and "Require a Minimum and Maximum Number of Uploaded Files"
 *   (file_rules). Zip links sent by the lite keep working until they expire.
 * - Zips are built in the server's temporary folder and deleted after sending, because Kinsta's
 *   web server ignores .htaccess rules that would protect them in a public folder.
 * - Retention deletes files for good. Use the preview first. Workflows that still need the files
 *   (for example a Gravity Flow step days later) should use a longer retention.
 * - GravityOps Multi-Media video fields store no uploads, so these rules do not apply to them.
 */

// === BEGIN CONFIG ===
/**
 * Who can manage uploads.
 *
 * @config string Capability needed to open Forms then Uploads
 */
const BLD_UPLOADS_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else.
if ( isset( $snippet_id, $reason ) ) {
	global $wpdb;
	if ( class_exists( 'GFFormsModel' ) ) {
		$wpdb->delete( GFFormsModel::get_entry_meta_table_name(), [ 'meta_key' => 'bld_uploads_purged' ] );
	}
	foreach ( glob( trailingslashit( get_temp_dir() ) . 'bld-uploads-*', GLOB_ONLYDIR ) ?: [] as $bld_uploads_dir ) {
		array_map( 'unlink', glob( $bld_uploads_dir . '/*' ) ?: [] );
		rmdir( $bld_uploads_dir );
	}
}
// END GOCSM DELETE

if ( ! defined( 'BLD_UPLOADS_ACTIVE' ) ) {
	define( 'BLD_UPLOADS_ACTIVE', true );
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_action( 'admin_menu', 'bld_uploads_menu', 20 );
		add_action( 'admin_post_bld_uploads_save', 'bld_uploads_save' );
		add_action( 'admin_init', 'bld_uploads_schedule' );
		add_action( 'bld_uploads_retention', 'bld_uploads_retention' );
		$on = 'bld_uploads_module_enabled';
		if ( $on( 'rename' ) ) {
			add_filter( 'gform_entry_post_save', 'bld_uploads_rename_entry', 9, 2 );
		}
		if ( $on( 'capture' ) ) {
			add_filter( 'gform_entry_post_save', 'bld_uploads_capture', 10, 2 );
		}
		if ( $on( 'zip' ) ) {
			add_filter( 'gform_replace_merge_tags', 'bld_uploads_zip_tag', 10, 7 );
			add_filter( 'gform_custom_merge_tags', static fn( $tags ) => array_merge( (array) $tags, [ [ 'label' => 'Download all files (zip link)', 'tag' => '{bld_uploads_zip_url}' ] ] ) );
			foreach ( [ 'bld_uploads_zip', 'bld_uploadslite_2_zip' ] as $action ) {
				add_action( 'admin_post_' . $action, 'bld_uploads_zip_download' );
				add_action( 'admin_post_nopriv_' . $action, 'bld_uploads_zip_download' );
			}
		}
		if ( $on( 'attach' ) ) {
			add_filter( 'gform_notification', 'bld_uploads_attach', 10, 3 );
		}
		if ( $on( 'merge_tag' ) || $on( 'inline_images' ) ) {
			add_filter( 'gform_merge_tag_filter', 'bld_uploads_merge_tag', 10, 6 );
		}
		if ( $on( 'inline_images' ) ) {
			add_action( 'phpmailer_init', 'bld_uploads_embed' );
			add_action( 'wp_mail_succeeded', static fn() => bld_uploads_cids( false ) );
			add_action( 'wp_mail_failed', static fn() => bld_uploads_cids( false ) );
		}
		if ( $on( 'file_rules' ) ) {
			add_filter( 'gform_field_validation', 'bld_uploads_validate', 10, 4 );
			add_filter( 'gform_pre_render', 'bld_uploads_uploader_max', 10, 1 );
		}
		if ( $on( 'retention' ) ) {
			add_action( 'gform_after_submission', 'bld_uploads_after_submission', 100, 2 );
		}
	},
	1
);

/** Module slugs and names. */
function bld_uploads_modules() {
	return [
		'rename'        => 'Rename uploads from a template',
		'zip'           => 'Zip download link',
		'attach'        => 'Attach uploads to notifications',
		'merge_tag'     => 'Merge tag options for links, images and names',
		'file_rules'    => 'File count, total size and content checks',
		'capture'       => 'Copy file names and extensions into fields',
		'retention'     => 'Delete uploads on a schedule',
		'inline_images' => 'Images inside emails',
	];
}

/** Whether a module is on (lite singles ask this). All modules start on. */
function bld_uploads_module_enabled( $slug ) {
	return ! empty( bld_uploads_settings()['modules'][ $slug ] );
}

/** All settings with defaults. */
function bld_uploads_settings() {
	$saved   = get_option( 'bld_uploads_settings', [] );
	$saved   = is_array( $saved ) ? $saved : [];
	$modules = [];
	foreach ( array_keys( bld_uploads_modules() ) as $slug ) {
		$modules[ $slug ] = isset( $saved['modules'][ $slug ] ) ? ! empty( $saved['modules'][ $slug ] ) : true;
	}
	return [
		'modules'   => $modules,
		'zip_hours' => max( 1, absint( $saved['zip_hours'] ?? 72 ) ),
		'attach_mb' => max( 1, absint( $saved['attach_mb'] ?? 20 ) ),
		'inline_mb' => max( 1, absint( $saved['inline_mb'] ?? 5 ) ),
		'forms'     => is_array( $saved['forms'] ?? null ) ? $saved['forms'] : [],
	];
}

/** One form's settings with defaults. */
function bld_uploads_form( $form_id ) {
	$f = bld_uploads_settings()['forms'][ (int) $form_id ] ?? [];
	return [
		'fields'       => is_array( $f['fields'] ?? null ) ? $f['fields'] : [],
		'attach'       => is_array( $f['attach'] ?? null ) ? $f['attach'] : [],
		'zip'          => ! empty( $f['zip'] ),
		'days'         => absint( $f['days'] ?? 0 ),
		'after_notify' => ! empty( $f['after_notify'] ),
	];
}

/** One upload field's rules with defaults. */
function bld_uploads_field( $form_id, $field_id ) {
	$r = bld_uploads_form( $form_id )['fields'][ (int) $field_id ] ?? [];
	return [
		'template'   => (string) ( $r['template'] ?? '' ),
		'min'        => absint( $r['min'] ?? 0 ),
		'max'        => absint( $r['max'] ?? 0 ),
		'total'      => absint( $r['total'] ?? 0 ),
		'check'      => ! empty( $r['check'] ),
		'name_field' => absint( $r['name_field'] ?? 0 ),
		'ext_field'  => absint( $r['ext_field'] ?? 0 ),
	];
}

/** The file URLs stored in an upload field of an entry. */
function bld_uploads_urls( $entry, $field ) {
	$value = trim( (string) rgar( $entry, (string) $field->id ) );
	$urls  = str_starts_with( $value, '[' ) ? json_decode( $value, true ) : [ $value ];
	return array_values( array_filter( array_map( 'strval', is_array( $urls ) ? $urls : [] ), 'strlen' ) );
}

/** The real path of an uploaded file, only when it is inside the uploads folder; else ''. */
function bld_uploads_path( $url, $entry_id = 0 ) {
	$uploads = realpath( (string) rgar( wp_upload_dir( null, false ), 'basedir' ) );
	$real    = realpath( (string) GFFormsModel::get_physical_file_path( (string) $url, (int) $entry_id ) );
	return ( $uploads && $real && is_file( $real ) && str_starts_with( $real, rtrim( $uploads, '/' ) . '/' ) ) ? $real : '';
}

/** A file's name from its URL. */
function bld_uploads_name( $url ) {
	return sanitize_file_name( rawurldecode( wp_basename( (string) wp_parse_url( (string) $url, PHP_URL_PATH ) ) ) );
}

/**
 * Rename: renames the files of fields with a template (gform_entry_post_save 9).
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_uploads_rename_entry( $entry, $form ) {
	if ( ! is_array( $entry ) || empty( $entry['id'] ) || ! is_array( $form ) ) {
		return $entry;
	}
	foreach ( GFAPI::get_fields_by_type( $form, [ 'fileupload' ], true ) as $field ) {
		$template = bld_uploads_field( $form['id'], $field->id )['template'];
		$urls     = '' === trim( $template ) ? [] : bld_uploads_urls( $entry, $field );
		if ( ! $urls ) {
			continue;
		}
		$new = [];
		foreach ( $urls as $i => $url ) {
			$new[] = bld_uploads_rename_file( $url, $template, $i + 1, $form, $entry );
		}
		if ( $new === $urls ) {
			continue;
		}
		$saved                       = $field->multipleFiles ? wp_json_encode( $new ) : $new[0];
		$entry[ (string) $field->id ] = $saved;
		GFAPI::update_entry_field( (int) $entry['id'], $field->id, $saved );
		// Gravity Forms reuses this request's upload list if it saves the field again.
		global $_gf_uploaded_files;
		if ( is_array( $_gf_uploaded_files ) && isset( $_gf_uploaded_files[ 'input_' . $field->id ] ) ) {
			$_gf_uploaded_files[ 'input_' . $field->id ] = $saved;
		}
	}
	return $entry;
}

/** Renames one file; returns its new URL, or the old one when it is left as it is. */
function bld_uploads_rename_file( $url, $template, $index, $form, $entry ) {
	$path = bld_uploads_path( $url, (int) $entry['id'] );
	if ( '' === $path ) {
		return $url;
	}
	$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
	$name = (string) GFCommon::replace_variables( $template, $form, $entry, false, false, false, 'text' );
	$name = str_replace( [ '{filename}', '{i}' ], [ pathinfo( $path, PATHINFO_FILENAME ), (string) $index ], $name );
	$name = (string) apply_filters( 'bld_uploads_filename', $name, $url, $entry, $form );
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

/**
 * Capture names: writes file names and extensions into the chosen fields (gform_entry_post_save 10).
 * The target fields are always set on the server, so a value posted into them is replaced.
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_uploads_capture( $entry, $form ) {
	if ( ! is_array( $entry ) || empty( $entry['id'] ) || ! is_array( $form ) ) {
		return $entry;
	}
	foreach ( GFAPI::get_fields_by_type( $form, [ 'fileupload' ], true ) as $field ) {
		$rules = bld_uploads_field( $form['id'], $field->id );
		if ( ! $rules['name_field'] && ! $rules['ext_field'] ) {
			continue;
		}
		$names = array_map( 'bld_uploads_name', bld_uploads_urls( $entry, $field ) );
		$exts  = array_values( array_unique( array_filter( array_map( static fn( $n ) => strtolower( pathinfo( $n, PATHINFO_EXTENSION ) ), $names ) ) ) );
		foreach ( [ $rules['name_field'] => implode( ', ', $names ), $rules['ext_field'] => implode( ', ', $exts ) ] as $target => $value ) {
			if ( $target && $target !== (int) $field->id && GFAPI::get_field( $form, $target ) ) {
				$entry[ (string) $target ] = $value;
				GFAPI::update_entry_field( (int) $entry['id'], $target, $value );
			}
		}
	}
	return $entry;
}

/** Signature for a zip link. The lite single's links use their own purpose string. */
function bld_uploads_sign( $purpose, $entry_id, $form_id, $expires ) {
	return hash_hmac( 'sha256', $purpose . '|zip|' . (int) $entry_id . '|' . (int) $form_id . '|' . (int) $expires, wp_salt( 'auth' ) );
}

/**
 * Zip link: replaces {bld_uploads_zip_url} on forms with the zip link on (gform_replace_merge_tags).
 *
 * @param mixed $text       Text.
 * @param mixed $form       Form.
 * @param mixed $entry      Entry.
 * @param mixed $url_encode URL-encode values.
 * @param mixed $esc_html   Escape HTML.
 * @param mixed $nl2br      Newlines to breaks.
 * @param mixed $format     Format.
 * @return mixed
 */
function bld_uploads_zip_tag( $text, $form, $entry, $url_encode, $esc_html, $nl2br, $format ) {
	if ( ! is_string( $text ) || ! str_contains( $text, '{bld_uploads_zip_url}' ) ) {
		return $text;
	}
	$url = '';
	if ( is_array( $entry ) && ! empty( $entry['id'] ) && bld_uploads_form( rgar( $form, 'id' ) )['zip'] ) {
		$expires = time() + bld_uploads_settings()['zip_hours'] * HOUR_IN_SECONDS;
		$url     = add_query_arg(
			[
				'action'  => 'bld_uploads_zip',
				'entry'   => (int) $entry['id'],
				'expires' => $expires,
				'sig'     => bld_uploads_sign( 'bld_uploads', $entry['id'], rgar( $entry, 'form_id' ), $expires ),
			],
			admin_url( 'admin-post.php' )
		);
		$url     = $url_encode ? rawurlencode( $url ) : ( $esc_html ? esc_url( $url ) : $url );
	}
	return str_replace( '{bld_uploads_zip_url}', $url, $text );
}

/** Opens a zip link: checks it, builds the zip, sends it, deletes it. */
function bld_uploads_zip_download() {
	nocache_headers();
	header( 'Cache-Control: no-store, private' );
	// phpcs:disable WordPress.Security.NonceVerification -- signed link.
	$purpose  = 'bld_uploadslite_2_zip' === ( $_GET['action'] ?? '' ) ? 'bld_uploadslite_2' : 'bld_uploads';
	$entry_id = absint( $_GET['entry'] ?? 0 );
	$expires  = absint( $_GET['expires'] ?? 0 );
	$sig      = sanitize_key( wp_unslash( (string) ( $_GET['sig'] ?? '' ) ) );
	// phpcs:enable
	$entry = $entry_id ? GFAPI::get_entry( $entry_id ) : null;
	if ( ! is_array( $entry ) || 'active' !== rgar( $entry, 'status' ) || $expires < time() || ! hash_equals( bld_uploads_sign( $purpose, $entry_id, rgar( $entry, 'form_id' ), $expires ), $sig ) ) {
		wp_die( 'This download link is not valid or has expired.', 'Download', [ 'response' => 403 ] );
	}
	$form  = GFAPI::get_form( (int) $entry['form_id'] );
	$files = [];
	foreach ( is_array( $form ) ? GFAPI::get_fields_by_type( $form, [ 'fileupload' ], true ) : [] as $field ) {
		foreach ( bld_uploads_urls( $entry, $field ) as $url ) {
			$path = bld_uploads_path( $url, $entry_id );
			if ( '' === $path ) {
				continue;
			}
			$name = basename( $path );
			for ( $n = 2; isset( $files[ $name ] ); $n++ ) {
				$ext  = pathinfo( $path, PATHINFO_EXTENSION );
				$name = pathinfo( $path, PATHINFO_FILENAME ) . '-' . $n . ( '' === $ext ? '' : '.' . $ext );
			}
			$files[ $name ] = $path;
		}
	}
	if ( ! $files || ! class_exists( 'ZipArchive' ) ) {
		wp_die( $files ? 'Zip downloads are not available on this server.' : 'This entry has no files to download.', 'Download', [ 'response' => 404 ] );
	}
	$dir = trailingslashit( get_temp_dir() ) . 'bld-uploads-' . strtolower( wp_generate_password( 32, false ) );
	$zip = $dir . '/entry-' . $entry_id . '-files.zip';
	if ( ! mkdir( $dir, 0700 ) ) {
		wp_die( 'The zip could not be built.', 'Download', [ 'response' => 500 ] );
	}
	$cleanup = static function () use ( $dir, $zip ) {
		if ( is_file( $zip ) ) {
			unlink( $zip );
		}
		if ( is_dir( $dir ) ) {
			rmdir( $dir );
		}
	};
	// Deletes the zip even if the visitor stops the download part way.
	register_shutdown_function( $cleanup );
	$archive = new ZipArchive();
	$ok      = true === $archive->open( $zip, ZipArchive::CREATE | ZipArchive::EXCL );
	foreach ( $ok ? $files : [] as $name => $path ) {
		// addFile only records the path; the file is read in chunks when the zip closes.
		$ok = $ok && $archive->addFile( $path, $name );
	}
	if ( ! $ok || ! $archive->close() || ! is_file( $zip ) ) {
		$cleanup();
		wp_die( 'The zip could not be built.', 'Download', [ 'response' => 500 ] );
	}
	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}
	header( 'Content-Type: application/zip' );
	header( 'Content-Disposition: attachment; filename="' . basename( $zip ) . '"' );
	header( 'Content-Length: ' . filesize( $zip ) );
	header( 'X-Content-Type-Options: nosniff' );
	readfile( $zip );
	$cleanup();
	exit;
}

/**
 * Attachments: adds the chosen fields' files to a notification (gform_notification).
 *
 * @param mixed $notification Notification.
 * @param mixed $form         Form.
 * @param mixed $entry        Entry.
 * @return mixed
 */
function bld_uploads_attach( $notification, $form, $entry ) {
	$ids = bld_uploads_form( rgar( $form, 'id' ) )['attach'][ (string) rgar( $notification, 'id' ) ] ?? [];
	if ( ! $ids || ! is_array( $entry ) || empty( $entry['id'] ) ) {
		return $notification;
	}
	$paths = [];
	foreach ( (array) $ids as $field_id ) {
		$field = GFAPI::get_field( $form, absint( $field_id ) );
		foreach ( $field && 'fileupload' === $field->get_input_type() ? bld_uploads_urls( $entry, $field ) : [] as $url ) {
			$path = bld_uploads_path( $url, (int) $entry['id'] );
			if ( '' !== $path ) {
				$paths[] = $path;
			}
		}
	}
	$paths = array_values( array_unique( $paths ) );
	$bytes = array_sum( array_map( 'filesize', $paths ) );
	$max   = bld_uploads_settings()['attach_mb'] * MB_IN_BYTES;
	if ( $bytes > $max ) {
		GFFormsModel::add_note( (int) $entry['id'], 0, 'File Upload Manager', sprintf( 'Attachments for the notification "%s" were left out: the files total %s, over the %s limit.', sanitize_text_field( (string) rgar( $notification, 'name' ) ), size_format( $bytes, 1 ), size_format( $max ) ), 'notification' );
		return $notification;
	}
	if ( $paths ) {
		$current                     = rgar( $notification, 'attachments' );
		$current                     = is_array( $current ) ? $current : array_filter( [ (string) $current ] );
		$notification['attachments'] = array_values( array_unique( array_merge( $current, $paths ) ) );
	}
	return $notification;
}

/**
 * Merge tag options and inline images for upload fields (gform_merge_tag_filter).
 *
 * @param mixed $value     Value Gravity Forms made.
 * @param mixed $merge_tag Field ID or tag.
 * @param mixed $modifier  Modifiers.
 * @param mixed $field     Field.
 * @param mixed $raw       Raw value.
 * @param mixed $format    html or text.
 * @return mixed
 */
function bld_uploads_merge_tag( $value, $merge_tag, $modifier, $field, $raw, $format = 'html' ) {
	$mods = array_map( 'trim', explode( ',', (string) $modifier ) );
	$mode = array_values( array_intersect( [ 'bld_links', 'bld_images', 'bld_list', 'bld_inline' ], $mods ) )[0] ?? '';
	if ( '' === $mode || ! is_object( $field ) || 'fileupload' !== $field->get_input_type() ) {
		return $value;
	}
	if ( ( 'bld_inline' === $mode && ! bld_uploads_module_enabled( 'inline_images' ) ) || ( 'bld_inline' !== $mode && ! bld_uploads_module_enabled( 'merge_tag' ) ) ) {
		return $value;
	}
	$urls = bld_uploads_urls( [ (string) $field->id => is_string( $raw ) ? $raw : '' ], $field );
	if ( 'bld_list' === $mode ) {
		$names = implode( ', ', array_map( 'bld_uploads_name', $urls ) );
		return 'html' === $format ? esc_html( $names ) : $names;
	}
	if ( 'html' !== $format ) {
		return implode( "\n", $urls );
	}
	$image = static fn( $url ) => in_array( strtolower( pathinfo( bld_uploads_name( $url ), PATHINFO_EXTENSION ) ), [ 'jpg', 'jpeg', 'png', 'gif', 'webp' ], true );
	$link  = static fn( $url ) => sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( bld_uploads_name( $url ) ) );
	$out   = [];
	foreach ( $urls as $url ) {
		if ( 'bld_links' === $mode || ! $image( $url ) ) {
			$out[] = $link( $url );
			continue;
		}
		$src  = $url;
		$path = 'bld_inline' === $mode ? bld_uploads_path( $url ) : '';
		if ( 'bld_inline' === $mode ) {
			if ( '' === $path || filesize( $path ) > bld_uploads_settings()['inline_mb'] * MB_IN_BYTES ) {
				$out[] = $link( $url );
				continue;
			}
			$src = 'cid:' . bld_uploads_cids( $path );
		}
		$out[] = sprintf( '<img src="%s" alt="%s" style="max-width:100%%;height:auto;" />', 'bld_inline' === $mode ? esc_attr( $src ) : esc_url( $src ), esc_attr( bld_uploads_name( $url ) ) );
	}
	return 'bld_links' === $mode ? '<ul><li>' . implode( '</li><li>', $out ) . '</li></ul>' : implode( "\n", $out );
}

/**
 * Inline images waiting for the next email: adds one (returns its content ID), lists them
 * (no argument) or forgets them (false).
 *
 * @param string|false|null $path File path to add, false to clear, null to list.
 * @return mixed
 */
function bld_uploads_cids( $path = null ) {
	static $cids = [];
	if ( false === $path ) {
		$cids = [];
		return [];
	}
	if ( null === $path ) {
		return $cids;
	}
	$cid          = 'bld-' . substr( md5( $path ), 0, 16 ) . '@uploads';
	$cids[ $cid ] = $path;
	return $cid;
}

/** Puts the images that the email's HTML refers to inside the email (phpmailer_init). */
function bld_uploads_embed( $phpmailer ) {
	foreach ( bld_uploads_cids() as $cid => $path ) {
		if ( str_contains( (string) $phpmailer->Body, 'cid:' . $cid ) && is_file( $path ) ) {
			$phpmailer->addEmbeddedImage( $path, $cid, basename( $path ) );
		}
	}
}

/**
 * The files a submission holds for an upload field: kept from earlier pages, new in this
 * request, and saved with the entry when it is being edited.
 *
 * @param GF_Field $field   Field.
 * @param mixed    $value   Field value (saved files when editing).
 * @param int      $form_id Form ID.
 * @return array[] Each [ 'name' => string, 'path' => string, 'size' => int, 'new' => bool ]
 */
function bld_uploads_submitted( $field, $value, $form_id ) {
	$out = [];
	$tmp = (string) rgar( GFFormsModel::get_tmp_upload_location( $form_id ), 'path' );
	$sub = method_exists( $field, 'get_submission_files' ) ? $field->get_submission_files() : [ 'existing' => (array) rgars( GFFormsModel::$uploaded_files, $form_id . '/input_' . $field->id ), 'new' => [] ];
	foreach ( (array) rgar( $sub, 'existing' ) as $file ) {
		$temp = sanitize_file_name( wp_basename( (string) rgar( $file, 'temp_filename' ) ) );
		$path = '' !== $temp && is_file( $tmp . $temp ) ? $tmp . $temp : '';
		$out[] = [ 'name' => sanitize_file_name( (string) rgar( $file, 'uploaded_filename' ) ), 'path' => $path, 'size' => $path ? (int) filesize( $path ) : 0, 'new' => '' !== $path ];
	}
	foreach ( (array) rgar( $sub, 'new' ) as $file ) {
		$path  = (string) rgar( $file, 'tmp_name' );
		$out[] = [ 'name' => sanitize_file_name( (string) rgar( $file, 'name' ) ), 'path' => is_file( $path ) ? $path : '', 'size' => (int) rgar( $file, 'size' ), 'new' => true ];
	}
	$saved = is_array( $value ) ? $value : json_decode( (string) $value, true );
	foreach ( is_array( $saved ) ? $saved : [] as $url ) {
		$path  = bld_uploads_path( (string) $url );
		$out[] = [ 'name' => bld_uploads_name( $url ), 'path' => $path, 'size' => $path ? (int) filesize( $path ) : 0, 'new' => false ];
	}
	return $out;
}

/**
 * File rules: count, total size and content checks (gform_field_validation).
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_uploads_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) || 'fileupload' !== $field->get_input_type() ) {
		return $result;
	}
	$rules = bld_uploads_field( (int) rgar( $form, 'id' ), (int) $field->id );
	if ( ! $rules['min'] && ! $rules['max'] && ! $rules['total'] && ! $rules['check'] ) {
		return $result;
	}
	$files   = bld_uploads_submitted( $field, $value, (int) $form['id'] );
	$count   = count( $files );
	$bytes   = array_sum( array_column( $files, 'size' ) );
	$message = '';
	foreach ( $rules['check'] ? $files : [] as $file ) {
		$type = $file['new'] && '' !== $file['path'] ? wp_check_filetype_and_ext( $file['path'], $file['name'] ) : null;
		if ( $type && ( empty( $type['ext'] ) || empty( $type['type'] ) ) ) {
			$message = sprintf( '%s does not look like a real %s file.', esc_html( $file['name'] ), esc_html( strtoupper( (string) pathinfo( $file['name'], PATHINFO_EXTENSION ) ) ) );
			break;
		}
	}
	if ( '' !== $message ) {
		$result['message'] = $message;
	} elseif ( $rules['max'] && $count > $rules['max'] ) {
		$result['message'] = sprintf( 'Upload no more than %d files.', $rules['max'] );
	} elseif ( $rules['min'] && $count < $rules['min'] && ( $count > 0 || ! empty( $field->isRequired ) ) ) {
		$result['message'] = sprintf( 'Upload at least %d files.', $rules['min'] );
	} elseif ( $rules['total'] && $bytes > $rules['total'] * MB_IN_BYTES ) {
		$result['message'] = sprintf( 'The files total %s; the limit is %d MB.', size_format( $bytes, 1 ), $rules['total'] );
	} else {
		return $result;
	}
	$result['is_valid'] = false;
	return $result;
}

/** Gives the maximum to the uploader so it refuses extra files in the browser (gform_pre_render). */
function bld_uploads_uploader_max( $form ) {
	foreach ( is_array( $form ) ? (array) rgar( $form, 'fields' ) : [] as $field ) {
		$max = is_object( $field ) && ! empty( $field->multipleFiles ) ? bld_uploads_field( (int) $form['id'], (int) $field->id )['max'] : 0;
		if ( $max && ( 0 === absint( $field->maxFiles ) || absint( $field->maxFiles ) > $max ) ) {
			$field->maxFiles = $max;
		}
	}
	return $form;
}

/** Retention: queues deletion soon after the notifications of a new entry (gform_after_submission). */
function bld_uploads_after_submission( $entry, $form ) {
	if ( is_array( $entry ) && ! empty( $entry['id'] ) && bld_uploads_form( rgar( $form, 'id' ) )['after_notify'] ) {
		// A short wait lets notifications that Gravity Forms sends in the background go out first.
		wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, 'bld_uploads_retention', [ (int) $entry['id'] ] );
	}
}

/** Keeps the daily retention run scheduled only while a form uses it (admin_init and save). */
function bld_uploads_schedule() {
	$needed = bld_uploads_module_enabled( 'retention' ) && array_filter( array_map( static fn( $f ) => absint( $f['days'] ?? 0 ), bld_uploads_settings()['forms'] ) );
	$next   = wp_next_scheduled( 'bld_uploads_retention' );
	if ( $needed && ! $next ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'bld_uploads_retention' );
	} elseif ( ! $needed && $next ) {
		wp_clear_scheduled_hook( 'bld_uploads_retention' );
	}
}

/**
 * Retention run: one entry (queued after its notifications) or, daily, the entries of every form
 * that are older than its number of days (200 per form per run).
 *
 * @param int $entry_id Entry ID for a queued run, 0 for the daily run.
 */
function bld_uploads_retention( $entry_id = 0 ) {
	if ( ! bld_uploads_module_enabled( 'retention' ) ) {
		return;
	}
	if ( $entry_id ) {
		$entry = GFAPI::get_entry( (int) $entry_id );
		$form  = is_array( $entry ) ? GFAPI::get_form( (int) $entry['form_id'] ) : null;
		if ( is_array( $form ) && bld_uploads_form( $form['id'] )['after_notify'] ) {
			bld_uploads_purge( $entry, $form, false );
		}
		return;
	}
	foreach ( bld_uploads_settings()['forms'] as $form_id => $f ) {
		$days = absint( $f['days'] ?? 0 );
		$form = $days ? GFAPI::get_form( (int) $form_id ) : null;
		foreach ( is_array( $form ) ? bld_uploads_due( (int) $form_id, $days, 200 ) : [] as $id ) {
			$entry = GFAPI::get_entry( (int) $id );
			if ( is_array( $entry ) ) {
				bld_uploads_purge( $entry, $form, false );
			}
		}
	}
}

/** Entries of a form older than N days, not starred and not purged yet (one bounded query). */
function bld_uploads_due( $form_id, $days, $limit ) {
	global $wpdb;
	$table = GFFormsModel::get_entry_table_name();
	$meta  = GFFormsModel::get_entry_meta_table_name();
	$cut   = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	return array_map(
		'intval',
		(array) $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from Gravity Forms.
				"SELECT e.id FROM {$table} e LEFT JOIN {$meta} p ON p.entry_id = e.id AND p.meta_key = 'bld_uploads_purged' WHERE e.form_id = %d AND e.date_created < %s AND e.is_starred = 0 AND p.entry_id IS NULL ORDER BY e.id LIMIT %d",
				$form_id,
				$cut,
				$limit
			)
		)
	);
}

/**
 * Deletes (or, as a dry run, lists) an entry's uploaded files and empties its upload fields.
 *
 * @param array $entry Entry.
 * @param array $form  Form.
 * @param bool  $dry   List only.
 * @return array[] Each [ 'entry' => int, 'date' => string, 'file' => string, 'size' => int ]
 */
function bld_uploads_purge( $entry, $form, $dry ) {
	if ( apply_filters( 'bld_uploads_retention_skip', false, $entry, $form ) ) {
		return [];
	}
	$rows = [];
	foreach ( GFAPI::get_fields_by_type( $form, [ 'fileupload' ], true ) as $field ) {
		$urls = bld_uploads_urls( $entry, $field );
		foreach ( $urls as $url ) {
			$path   = bld_uploads_path( $url, (int) $entry['id'] );
			$rows[] = [ 'entry' => (int) $entry['id'], 'date' => (string) $entry['date_created'], 'file' => bld_uploads_name( $url ), 'size' => $path ? (int) filesize( $path ) : 0 ];
			if ( ! $dry && '' !== $path ) {
				unlink( $path );
			}
		}
		if ( ! $dry && $urls ) {
			GFAPI::update_entry_field( (int) $entry['id'], $field->id, '' );
		}
	}
	if ( ! $dry ) {
		gform_update_meta( (int) $entry['id'], 'bld_uploads_purged', time() );
		if ( $rows ) {
			GFFormsModel::add_note( (int) $entry['id'], 0, 'File Upload Manager', sprintf( 'Retention: deleted %d uploaded %s (%s).', count( $rows ), 1 === count( $rows ) ? 'file' : 'files', implode( ', ', array_column( $rows, 'file' ) ) ) );
		}
	}
	return $rows;
}

/** Forms then Uploads. */
function bld_uploads_menu() {
	// Gravity Forms gives administrators its capabilities through gform_full_access.
	$cap = current_user_can( 'gform_full_access' ) ? 'gform_full_access' : BLD_UPLOADS_CAPABILITY;
	add_submenu_page( 'gf_edit_forms', 'File Upload Manager', 'Uploads', $cap, 'bld-uploads', 'bld_uploads_page' );
}

/** A select of a form's fields, by type. */
function bld_uploads_field_select( $name, $id, $form, $types, $selected, $label ) {
	$html = sprintf( '<label class="screen-reader-text" for="%1$s">%2$s</label><select id="%1$s" name="%3$s"><option value="0">None</option>', esc_attr( $id ), esc_html( $label ), esc_attr( $name ) );
	foreach ( $form['fields'] as $field ) {
		if ( in_array( $field->get_input_type(), $types, true ) ) {
			$html .= sprintf( '<option value="%d"%s>%s</option>', (int) $field->id, selected( (int) $selected, (int) $field->id, false ), esc_html( GFCommon::get_label( $field ) . ' (' . $field->id . ')' ) );
		}
	}
	return $html . '</select>';
}

/** The admin screen. */
function bld_uploads_page() {
	if ( ! GFCommon::current_user_can_any( BLD_UPLOADS_CAPABILITY ) ) {
		wp_die( 'You do not have permission to manage uploads.', 403 );
	}
	$s       = bld_uploads_settings();
	$form_id = absint( $_GET['form'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- view only.
	$forms   = array_filter( GFAPI::get_forms(), static fn( $f ) => (bool) GFAPI::get_fields_by_type( $f, [ 'fileupload' ], true ) );
	echo '<div class="wrap"><h1>File Upload Manager</h1>';
	if ( isset( $_GET['bld_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="notice notice-success"><p>Settings saved.</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_uploads_save' );
	echo '<input type="hidden" name="action" value="bld_uploads_save" /><input type="hidden" name="scope" value="global" />';
	echo '<h2>Modules</h2><fieldset><legend class="screen-reader-text">Modules</legend>';
	foreach ( bld_uploads_modules() as $slug => $label ) {
		printf( '<p><label><input type="checkbox" name="modules[%1$s]" value="1"%2$s /> %3$s</label></p>', esc_attr( $slug ), checked( $s['modules'][ $slug ], true, false ), esc_html( $label ) );
	}
	echo '</fieldset><table class="form-table" role="presentation"><tbody>';
	foreach ( [ 'zip_hours' => 'Zip links work for (hours)', 'attach_mb' => 'Attachment limit per email (MB)', 'inline_mb' => 'Largest image inside an email (MB)' ] as $key => $label ) {
		printf( '<tr><th scope="row"><label for="bld_uploads_%1$s">%2$s</label></th><td><input type="number" min="1" id="bld_uploads_%1$s" name="%1$s" value="%3$d" class="small-text" /></td></tr>', esc_attr( $key ), esc_html( $label ), (int) $s[ $key ] );
	}
	echo '</tbody></table>';
	submit_button( 'Save modules' );
	echo '</form><h2>Form settings</h2>';
	if ( ! $forms ) {
		echo '<p>No form has a File Upload field yet. Add one to a form, then come back here.</p>';
	} else {
		echo '<form method="get"><input type="hidden" name="page" value="bld-uploads" /><label for="bld_uploads_form">Form</label> <select id="bld_uploads_form" name="form"><option value="0">Choose a form</option>';
		foreach ( $forms as $f ) {
			printf( '<option value="%d"%s>%s</option>', (int) $f['id'], selected( $form_id, (int) $f['id'], false ), esc_html( $f['title'] ) );
		}
		echo '</select> <button type="submit" class="button">Show</button></form>';
	}
	$form = $form_id ? GFAPI::get_form( $form_id ) : null;
	if ( is_array( $form ) && in_array( $form_id, array_map( 'intval', array_column( $forms, 'id' ) ), true ) ) {
		bld_uploads_form_panel( $form );
	}
	echo '<p><a href="https://brightleafdigital.io/code/">Help</a></p></div>';
}

/** The settings of one form, and the retention preview. */
function bld_uploads_form_panel( $form ) {
	$cfg    = bld_uploads_form( $form['id'] );
	$fields = GFAPI::get_fields_by_type( $form, [ 'fileupload' ], true );
	$text   = [ 'hidden', 'text', 'textarea' ];
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_uploads_save' );
	printf( '<input type="hidden" name="action" value="bld_uploads_save" /><input type="hidden" name="scope" value="form" /><input type="hidden" name="form" value="%d" />', (int) $form['id'] );
	echo '<table class="widefat striped"><caption class="screen-reader-text">Rules per upload field</caption><thead><tr><th scope="col">Field</th><th scope="col">Rename template</th><th scope="col">Min files</th><th scope="col">Max files</th><th scope="col">Total MB</th><th scope="col">Check contents</th><th scope="col">Names into</th><th scope="col">Extensions into</th></tr></thead><tbody>';
	foreach ( $fields as $field ) {
		$r  = bld_uploads_field( $form['id'], $field->id );
		$id = (int) $field->id;
		printf(
			'<tr><th scope="row">%1$s</th><td><label class="screen-reader-text" for="bld_t%2$d">Rename template</label><input type="text" id="bld_t%2$d" name="f[%2$d][template]" value="%3$s" placeholder="{form_title}-{entry_id}-{filename}" class="regular-text" /></td><td><label class="screen-reader-text" for="bld_n%2$d">Minimum files</label><input type="number" min="0" id="bld_n%2$d" name="f[%2$d][min]" value="%4$d" class="small-text" /></td><td><label class="screen-reader-text" for="bld_x%2$d">Maximum files</label><input type="number" min="0" id="bld_x%2$d" name="f[%2$d][max]" value="%5$d" class="small-text" /></td><td><label class="screen-reader-text" for="bld_s%2$d">Total size in MB</label><input type="number" min="0" id="bld_s%2$d" name="f[%2$d][total]" value="%6$d" class="small-text" /></td><td><label><input type="checkbox" name="f[%2$d][check]" value="1"%7$s /> <span class="screen-reader-text">Check contents</span></label></td><td>%8$s</td><td>%9$s</td></tr>',
			esc_html( GFCommon::get_label( $field ) . ' (' . $id . ')' ),
			$id,
			esc_attr( $r['template'] ),
			$r['min'],
			$r['max'],
			$r['total'],
			checked( $r['check'], true, false ),
			bld_uploads_field_select( 'f[' . $id . '][name_field]', 'bld_nf' . $id, $form, $text, $r['name_field'], 'Field for file names' ), // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped.
			bld_uploads_field_select( 'f[' . $id . '][ext_field]', 'bld_ef' . $id, $form, $text, $r['ext_field'], 'Field for extensions' ) // phpcs:ignore WordPress.Security.EscapeOutput
		);
	}
	echo '</tbody></table><p class="description">Merge tags work in templates, plus {filename} (the uploaded name) and {i} (position in a multi-file field). Leave empty to keep uploaded names. 0 means no limit.</p>';
	printf( '<h3>Zip link</h3><p><label><input type="checkbox" name="zip" value="1"%s /> Fill {bld_uploads_zip_url} for this form</label></p>', checked( $cfg['zip'], true, false ) );
	echo '<h3>Attachments</h3>';
	$notifications = (array) rgar( $form, 'notifications' );
	if ( ! $notifications ) {
		echo '<p>This form has no notifications.</p>';
	}
	foreach ( $notifications as $nid => $n ) {
		$nid = (string) ( $n['id'] ?? $nid );
		printf( '<fieldset><legend>%s</legend>', esc_html( (string) rgar( $n, 'name' ) ) );
		foreach ( $fields as $field ) {
			printf( '<label><input type="checkbox" name="n[%1$s][]" value="%2$d"%3$s /> %4$s</label> ', esc_attr( $nid ), (int) $field->id, checked( in_array( (int) $field->id, array_map( 'intval', (array) ( $cfg['attach'][ $nid ] ?? [] ) ), true ), true, false ), esc_html( GFCommon::get_label( $field ) ) );
		}
		echo '</fieldset>';
	}
	printf(
		'<h3>Retention</h3><p><label for="bld_uploads_days">Delete uploaded files after (days, 0 = never)</label> <input type="number" min="0" id="bld_uploads_days" name="days" value="%1$d" class="small-text" /></p><p><label><input type="checkbox" name="after_notify" value="1"%2$s /> Delete each entry\'s files about 10 minutes after its notifications</label></p>',
		(int) $cfg['days'],
		checked( $cfg['after_notify'], true, false )
	);
	submit_button( 'Save form settings' );
	echo '</form>';
	if ( $cfg['days'] ) {
		printf( '<p><a href="%s">Preview what the next daily run would delete</a></p>', esc_url( admin_url( 'admin.php?page=bld-uploads&form=' . (int) $form['id'] . '&dryrun=1' ) ) );
	}
	if ( $cfg['days'] && isset( $_GET['dryrun'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- read only.
		$rows = [];
		foreach ( bld_uploads_due( (int) $form['id'], $cfg['days'], 200 ) as $id ) {
			$entry = GFAPI::get_entry( $id );
			$rows  = is_array( $entry ) ? array_merge( $rows, bld_uploads_purge( $entry, $form, true ) ) : $rows;
		}
		printf( '<h3>Preview</h3><p>%s</p>', $rows ? esc_html( sprintf( '%d files (%s) from entries older than %d days would be deleted. Nothing has been deleted.', count( $rows ), size_format( array_sum( array_column( $rows, 'size' ) ), 1 ), $cfg['days'] ) ) : 'Nothing would be deleted.' );
		if ( $rows ) {
			echo '<table class="widefat striped"><thead><tr><th scope="col">Entry</th><th scope="col">Submitted</th><th scope="col">File</th><th scope="col">Size</th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				printf( '<tr><td><a href="%s">%d</a></td><td>%s</td><td>%s</td><td>%s</td></tr>', esc_url( admin_url( 'admin.php?page=gf_entries&view=entry&id=' . (int) $form['id'] . '&lid=' . $row['entry'] ) ), (int) $row['entry'], esc_html( $row['date'] ), esc_html( $row['file'] ), esc_html( size_format( $row['size'] ) ) );
			}
			echo '</tbody></table>';
		}
	}
}

/** Saves the modules or one form's settings. */
function bld_uploads_save() {
	check_admin_referer( 'bld_uploads_save' );
	if ( ! GFCommon::current_user_can_any( BLD_UPLOADS_CAPABILITY ) ) {
		wp_die( 'You do not have permission to manage uploads.', 403 );
	}
	$s    = bld_uploads_settings();
	$back = admin_url( 'admin.php?page=bld-uploads&bld_saved=1' );
	if ( 'form' === sanitize_key( (string) ( $_POST['scope'] ?? '' ) ) ) {
		$form = GFAPI::get_form( absint( $_POST['form'] ?? 0 ) );
		if ( ! is_array( $form ) ) {
			wp_die( 'That form does not exist.', 400 );
		}
		$uploads = array_map( static fn( $f ) => (int) $f->id, GFAPI::get_fields_by_type( $form, [ 'fileupload' ], true ) );
		$targets = [];
		foreach ( $form['fields'] as $field ) {
			if ( in_array( $field->get_input_type(), [ 'hidden', 'text', 'textarea' ], true ) ) {
				$targets[] = (int) $field->id;
			}
		}
		$posted = wp_unslash( (array) ( $_POST['f'] ?? [] ) );
		$fields = [];
		foreach ( $uploads as $id ) {
			$r             = (array) ( $posted[ $id ] ?? [] );
			$fields[ $id ] = [
				'template'   => mb_substr( sanitize_text_field( (string) ( $r['template'] ?? '' ) ), 0, 200 ),
				'min'        => absint( $r['min'] ?? 0 ),
				'max'        => absint( $r['max'] ?? 0 ),
				'total'      => absint( $r['total'] ?? 0 ),
				'check'      => ! empty( $r['check'] ),
				'name_field' => in_array( absint( $r['name_field'] ?? 0 ), $targets, true ) ? absint( $r['name_field'] ) : 0,
				'ext_field'  => in_array( absint( $r['ext_field'] ?? 0 ), $targets, true ) ? absint( $r['ext_field'] ) : 0,
			];
		}
		$attach = [];
		$nids   = array_map( static fn( $n ) => (string) rgar( $n, 'id' ), (array) rgar( $form, 'notifications' ) );
		foreach ( (array) ( $_POST['n'] ?? [] ) as $nid => $ids ) {
			$nid = sanitize_text_field( wp_unslash( (string) $nid ) );
			$ids = array_values( array_intersect( array_map( 'absint', (array) $ids ), $uploads ) );
			if ( in_array( $nid, $nids, true ) && $ids ) {
				$attach[ $nid ] = $ids;
			}
		}
		$s['forms'][ (int) $form['id'] ] = [
			'fields'       => $fields,
			'attach'       => $attach,
			'zip'          => ! empty( $_POST['zip'] ),
			'days'         => absint( $_POST['days'] ?? 0 ),
			'after_notify' => ! empty( $_POST['after_notify'] ),
		];
		$back = add_query_arg( 'form', (int) $form['id'], $back );
	} else {
		$posted = (array) ( $_POST['modules'] ?? [] );
		foreach ( array_keys( bld_uploads_modules() ) as $slug ) {
			$s['modules'][ $slug ] = ! empty( $posted[ $slug ] );
		}
		foreach ( [ 'zip_hours', 'attach_mb', 'inline_mb' ] as $key ) {
			$s[ $key ] = max( 1, absint( $_POST[ $key ] ?? 1 ) );
		}
	}
	update_option( 'bld_uploads_settings', $s, false );
	bld_uploads_schedule();
	wp_safe_redirect( $back );
	exit;
}
