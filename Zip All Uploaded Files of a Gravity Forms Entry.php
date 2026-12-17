<?php
/**
 * Zip All Uploaded Files of a Gravity Forms Entry
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Give notifications and confirmations a link that downloads all of an entry's uploaded files
 * as one zip.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - The PHP zip extension (ZipArchive), which most hosts include.
 *
 * CONFIGURATION:
 * - `BLD_UPLOADSLITE_2_HOURS`: how long a link works after it is sent, in hours. Default 72.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Put {bld_uploads_zip_url} in a notification or confirmation, for example
 *   <a href="{bld_uploads_zip_url}">Download all files</a>.
 *
 * FEATURES:
 * - The zip is built when the link is opened, sent, then deleted from the server.
 * - The link is signed for its entry and expires; a changed or expired link is refused.
 * - Files are added straight from disk, so large uploads are not loaded into memory.
 * - Only files inside the site's uploads folder are added.
 *
 * NOTES:
 * - Part of "File Upload Manager for Gravity Forms", which also renames, attaches, limits and
 *   deletes uploads on a schedule. It stands down while that suite runs its "zip" module.
 * - Anyone holding a link can use it until it expires, so links are not single-use: mail
 *   scanners open links before people do, which would use up a single-use link.
 * - Downloads go through wp-admin/admin-post.php, which page caches (Kinsta included) skip.
 */

// === BEGIN CONFIG ===
/**
 * Link lifetime.
 *
 * @config int Hours a download link works after it is sent
 */
const BLD_UPLOADSLITE_2_HOURS = 72;
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_UPLOADS_ACTIVE' ) && function_exists( 'bld_uploads_module_enabled' ) && bld_uploads_module_enabled( 'zip' ) ) {
			return;
		}
		add_filter( 'gform_replace_merge_tags', 'bld_uploadslite_2_merge_tag', 10, 7 );
		add_filter( 'gform_custom_merge_tags', static fn( $tags ) => array_merge( (array) $tags, [ [ 'label' => 'Download all files (zip link)', 'tag' => '{bld_uploads_zip_url}' ] ] ) );
		add_action( 'admin_post_bld_uploadslite_2_zip', 'bld_uploadslite_2_download' );
		add_action( 'admin_post_nopriv_bld_uploadslite_2_zip', 'bld_uploadslite_2_download' );
	},
	1
);

/** Signature binding the action, entry, form and expiry. */
function bld_uploadslite_2_sign( $entry_id, $form_id, $expires ) {
	return hash_hmac( 'sha256', 'bld_uploadslite_2|zip|' . (int) $entry_id . '|' . (int) $form_id . '|' . (int) $expires, wp_salt( 'auth' ) );
}

/**
 * Replaces {bld_uploads_zip_url} with a signed link (gform_replace_merge_tags).
 *
 * @param mixed $text Text.
 * @param mixed $form Form.
 * @param mixed $entry Entry.
 * @param mixed $url_encode URL-encode values.
 * @param mixed $esc_html Escape HTML.
 * @param mixed $nl2br Newlines to breaks.
 * @param mixed $format Format.
 * @return mixed
 */
function bld_uploadslite_2_merge_tag( $text, $form, $entry, $url_encode, $esc_html, $nl2br, $format ) {
	if ( ! is_string( $text ) || ! str_contains( $text, '{bld_uploads_zip_url}' ) ) {
		return $text;
	}
	$url = '';
	if ( is_array( $entry ) && ! empty( $entry['id'] ) ) {
		$expires = time() + max( 1, (int) BLD_UPLOADSLITE_2_HOURS ) * HOUR_IN_SECONDS;
		$args    = [
			'action'  => 'bld_uploadslite_2_zip',
			'entry'   => (int) $entry['id'],
			'expires' => $expires,
			'sig'     => bld_uploadslite_2_sign( $entry['id'], rgar( $entry, 'form_id' ), $expires ),
		];
		$url     = add_query_arg( $args, admin_url( 'admin-post.php' ) );
		$url     = $url_encode ? rawurlencode( $url ) : ( $esc_html ? esc_url( $url ) : $url );
	}
	return str_replace( '{bld_uploads_zip_url}', $url, $text );
}

/** Opens a link: checks it, builds the zip, sends it, deletes it. */
function bld_uploadslite_2_download() {
	nocache_headers();
	header( 'Cache-Control: no-store, private' );
	$entry_id = absint( $_GET['entry'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- signed link.
	$expires  = absint( $_GET['expires'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
	$sig      = sanitize_key( wp_unslash( (string) ( $_GET['sig'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	$entry    = $entry_id ? GFAPI::get_entry( $entry_id ) : null;
	if ( ! is_array( $entry ) || 'active' !== rgar( $entry, 'status' ) || $expires < time() || ! hash_equals( bld_uploadslite_2_sign( $entry_id, rgar( $entry, 'form_id' ), $expires ), $sig ) ) {
		wp_die( 'This download link is not valid or has expired.', 'Download', [ 'response' => 403 ] );
	}
	$form    = GFAPI::get_form( (int) $entry['form_id'] );
	$uploads = realpath( (string) rgar( wp_upload_dir( null, false ), 'basedir' ) );
	$files   = [];
	foreach ( is_array( $form ) && $uploads ? GFAPI::get_fields_by_type( $form, [ 'fileupload' ], true ) : [] as $field ) {
		$value = trim( (string) rgar( $entry, (string) $field->id ) );
		$urls  = str_starts_with( $value, '[' ) ? json_decode( $value, true ) : [ $value ];
		foreach ( is_array( $urls ) ? $urls : [] as $url ) {
			$real = '' === (string) $url ? false : realpath( (string) GFFormsModel::get_physical_file_path( (string) $url, $entry_id ) );
			if ( $real && is_file( $real ) && str_starts_with( $real, rtrim( $uploads, '/' ) . '/' ) ) {
				$name = basename( $real );
				for ( $n = 2; isset( $files[ $name ] ); $n++ ) {
					$ext  = pathinfo( $real, PATHINFO_EXTENSION );
					$name = pathinfo( $real, PATHINFO_FILENAME ) . '-' . $n . ( '' === $ext ? '' : '.' . $ext );
				}
				$files[ $name ] = $real;
			}
		}
	}
	if ( ! $files || ! class_exists( 'ZipArchive' ) ) {
		wp_die( $files ? 'Zip downloads are not available on this server.' : 'This entry has no files to download.', 'Download', [ 'response' => 404 ] );
	}
	$dir = trailingslashit( get_temp_dir() ) . 'bld-uploadslite-2-' . strtolower( wp_generate_password( 32, false ) );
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
