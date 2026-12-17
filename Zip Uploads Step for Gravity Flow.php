<?php
/**
 * Zip Uploads Step for Gravity Flow
 *
 * @gravityforms
 * @gravityflow
 * @install GravityOps Code Snippet Manager
 * @cleanup-cron bld_gf_zip_cleanup
 * @cleanup-on delete
 *
 * GOAL:
 * Add a "Zip Uploads" step to Gravity Flow. It bundles every file uploaded to the entry into one
 * zip, attaches the zip to the next email sent for that entry, then deletes it.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Flow 2.8 or later.
 * - The PHP zip extension (ZipArchive), which most hosts include.
 *
 * CONFIGURATION:
 * - `BLD_GF_ZIP_MAX_MB`: the largest zip to attach, in MB. Default 20, because most mail servers
 *   refuse messages over 25 MB. 0 means no limit.
 * - `BLD_GF_ZIP_KEEP_HOURS`: how long a zip waits for an email before it is deleted unsent.
 *   Default 24.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - In the form's Workflow settings, add a step and choose "Zip Uploads".
 * - Optionally change the zip file name. Merge tags work, for example {entry_id} or a field.
 * - Put a Notification step (or any step that sends an email) right after it. The first email
 *   sent for the entry after the zip step carries the zip.
 *
 * FEATURES:
 * - Zips the files of every File Upload field, single and multiple, under their own names.
 *   Files with the same name are numbered.
 * - Files are added straight from disk, so large uploads are not loaded into memory.
 * - Only files inside the site's uploads folder are added. Missing files are listed in the
 *   timeline note.
 * - Writes a timeline note with the file count and size, and another when the zip is sent.
 * - A zip whose email fails stays for the next email. Unsent zips are deleted after the keep
 *   time by an hourly cleanup that stops itself when nothing is waiting.
 * - Over the size limit, or without the zip extension, the step ends as "Failed" with a note.
 *   Choose where a failed step goes in the step settings, as with the Webhook step.
 *
 * FILTERS:
 * - `bld_gf_zip_files` ( array $files, array $entry, array $form ): the files to zip, as name
 *   in the zip => full path. For trusted code: paths added here are not checked against the
 *   uploads folder.
 *
 * NOTES:
 * - The zip goes to whoever gets the next email for the entry, so put the email you mean right
 *   after this step.
 * - If a Notification step sends several emails, the first one carries the zip.
 * - The zip is written to the server's temporary folder under a random folder name, never to a
 *   public folder.
 * - Uploads stored outside the WordPress uploads folder (a custom upload path) are skipped; add
 *   them with the filter if you need them.
 * - By default a failed step ends the workflow, so the failure shows in the workflow status. To
 *   send the email without the zip instead, set "Next step if the zip fails" to that step.
 */

// === BEGIN CONFIG ===
/**
 * Largest zip to attach.
 *
 * @config int Largest zip to attach, in MB (0 = no limit)
 */
const BLD_GF_ZIP_MAX_MB = 20;

/**
 * How long an unsent zip is kept.
 *
 * @config int Hours an unsent zip waits for an email before it is deleted
 */
const BLD_GF_ZIP_KEEP_HOURS = 24;
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else.
if ( isset( $snippet_id, $reason ) ) {
	global $wpdb;
	if ( class_exists( 'GFFormsModel' ) ) {
		$wpdb->delete( GFFormsModel::get_entry_meta_table_name(), [ 'meta_key' => 'bld_gf_zip_pending' ] );
	}
	$bld_gf_zip_base = trailingslashit( get_temp_dir() ) . 'bld-gf-zip';
	foreach ( glob( $bld_gf_zip_base . '/*', GLOB_ONLYDIR ) ?: [] as $bld_gf_zip_dir ) {
		if ( 1 !== preg_match( '/^[a-z0-9]{32}$/', basename( $bld_gf_zip_dir ) ) ) {
			continue;
		}
		foreach ( glob( $bld_gf_zip_dir . '/*' ) ?: [] as $bld_gf_zip_file ) {
			if ( is_file( $bld_gf_zip_file ) ) {
				unlink( $bld_gf_zip_file );
			}
		}
		if ( count( scandir( $bld_gf_zip_dir ) ?: [] ) <= 2 ) {
			rmdir( $bld_gf_zip_dir );
		}
	}
	if ( is_dir( $bld_gf_zip_base ) && count( scandir( $bld_gf_zip_base ) ?: [] ) <= 2 ) {
		rmdir( $bld_gf_zip_base );
	}
}
// END GOCSM DELETE

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gform_pre_send_email', 'bld_gf_zip_attach', 50, 4 );
		add_action( 'gform_after_email', 'bld_gf_zip_after_email', 10, 12 );
		add_action( 'bld_gf_zip_cleanup', 'bld_gf_zip_cleanup' );
	},
	1
);

/**
 * Declares and registers the step type. Runs once Gravity Flow has loaded its step classes.
 */
function bld_gf_zip_register() {
	if ( ! class_exists( 'Gravity_Flow_Step' ) || ! class_exists( 'Gravity_Flow_Steps' ) || Gravity_Flow_Steps::exists( 'bld_zip_uploads' ) ) {
		return;
	}
	if ( ! class_exists( 'Bld_GF_Zip_Step', false ) ) {
		/**
		 * The Zip Uploads step. The work is done by the bld_gf_zip_* functions below.
		 */
		class Bld_GF_Zip_Step extends Gravity_Flow_Step {

			/**
			 * Step type key.
			 *
			 * @var string
			 */
			public $_step_type = 'bld_zip_uploads';

			/**
			 * Name in the step list.
			 *
			 * @return string
			 */
			public function get_label() {
				return 'Zip Uploads';
			}

			/**
			 * Icon in the step list (HTML, not a URL).
			 *
			 * @return string
			 */
			public function get_icon_url() {
				return '<span class="dashicons dashicons-media-archive" aria-hidden="true"></span>';
			}

			/**
			 * Step settings.
			 *
			 * @return array
			 */
			public function get_settings() {
				return [
					'title'  => 'Zip Uploads',
					'fields' => [
						[
							'name' => 'bld_gf_zip_about',
							'type' => 'html',
							'html' => '<p>All files uploaded to the entry go into one zip. The next email sent for the entry carries it, then the zip is deleted. Put the email you mean right after this step.</p>',
						],
						[
							'name'          => 'bld_gf_zip_name',
							'label'         => 'Zip file name',
							'type'          => 'text',
							'class'         => 'medium merge-tag-support mt-position-right mt-hide_all_fields',
							'default_value' => 'entry-{entry_id}-uploads',
							'tooltip'       => 'Merge tags work. .zip is added to the end.',
						],
					],
				];
			}

			/**
			 * Two outcomes, each with its own next step.
			 *
			 * @return array
			 */
			public function get_status_config() {
				return [
					[
						'status'                    => 'complete',
						'status_label'              => 'Zipped',
						'destination_setting_label' => 'Next step',
						'default_destination'       => 'next',
					],
					[
						'status'                    => 'error',
						'status_label'              => 'Failed',
						'destination_setting_label' => 'Next step if the zip fails',
						'default_destination'       => 'complete',
					],
				];
			}

			/**
			 * The stored status decides the next step (the default always says complete).
			 *
			 * @return string
			 */
			public function status_evaluation() {
				return (string) $this->get_status();
			}

			/**
			 * Done once the zip either worked or failed.
			 *
			 * @return bool
			 */
			public function is_complete() {
				return ! in_array( $this->evaluate_status(), [ 'pending', 'queued' ], true );
			}

			/**
			 * Builds the zip and records the outcome.
			 *
			 * @return bool Always true: the step never waits.
			 */
			public function process() {
				$result = bld_gf_zip_build( $this->get_entry(), $this->get_form(), (string) $this->bld_gf_zip_name );
				$this->add_note( $result['note'] );
				$this->update_step_status( $result['ok'] ? 'complete' : 'error' );
				return true;
			}
		}
	}
	Gravity_Flow_Steps::register( new Bld_GF_Zip_Step() );
}

/**
 * Builds the zip for an entry and stores it as pending for the next email.
 *
 * @param mixed  $entry    Entry.
 * @param mixed  $form     Form.
 * @param string $template Zip file name template.
 * @return array [ 'ok' => bool, 'note' => string ]
 */
function bld_gf_zip_build( $entry, $form, $template ) {
	$entry_id = is_array( $entry ) ? (int) rgar( $entry, 'id' ) : 0;
	if ( ! $entry_id || ! is_array( $form ) ) {
		return [ 'ok' => false, 'note' => 'Zip Uploads failed: the entry could not be loaded.' ];
	}
	// A zip from an earlier run of this step is replaced.
	bld_gf_zip_discard( $entry_id );

	[ $found, $skipped ] = bld_gf_zip_collect( $entry, $form );
	$found = apply_filters( 'bld_gf_zip_files', $found, $entry, $form );
	$files = [];
	$total = 0;
	foreach ( is_array( $found ) ? $found : [] as $name => $path ) {
		$path = (string) $path;
		$name = sanitize_file_name( wp_basename( (string) $name ) );
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			$skipped[] = '' === $name ? 'a file' : $name;
			continue;
		}
		$files[ bld_gf_zip_unique_name( '' === $name ? wp_basename( $path ) : $name, $files ) ] = $path;
		$total += (int) filesize( $path );
	}
	$skip_note = $skipped ? ' Skipped (missing or outside the uploads folder): ' . implode( ', ', array_slice( $skipped, 0, 20 ) ) . '.' : '';
	if ( ! $files ) {
		return [ 'ok' => true, 'note' => 'Zip Uploads: there were no uploaded files to zip.' . $skip_note ];
	}

	$max = max( 0, (int) BLD_GF_ZIP_MAX_MB ) * MB_IN_BYTES;
	if ( $max && $total > 10 * $max ) {
		return [ 'ok' => false, 'note' => sprintf( 'Zip Uploads failed: the uploads total %s, far over the %s limit for an attachment.', size_format( $total, 1 ), size_format( $max ) ) ];
	}
	if ( ! class_exists( 'ZipArchive' ) ) {
		return [ 'ok' => false, 'note' => 'Zip Uploads failed: the PHP zip extension is not installed on this server.' ];
	}
	$dir = bld_gf_zip_new_dir();
	if ( '' === $dir ) {
		return [ 'ok' => false, 'note' => 'Zip Uploads failed: the server temporary folder is not writable.' ];
	}
	$path = $dir . '/' . bld_gf_zip_file_name( $template, $form, $entry );
	$zip  = new ZipArchive();
	if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::EXCL ) ) {
		bld_gf_zip_remove_dir( $dir );
		return [ 'ok' => false, 'note' => 'Zip Uploads failed: the zip file could not be created.' ];
	}
	$added = true;
	foreach ( $files as $name => $file ) {
		// addFile only records the path; the file is read from disk in chunks when the zip closes.
		$added = $added && $zip->addFile( $file, $name );
	}
	$closed = $zip->close();
	if ( ! $added || ! $closed || ! is_file( $path ) ) {
		bld_gf_zip_remove_dir( $dir );
		return [ 'ok' => false, 'note' => 'Zip Uploads failed: the files could not be written to the zip.' ];
	}
	$size = (int) filesize( $path );
	if ( $max && $size > $max ) {
		bld_gf_zip_remove_dir( $dir );
		return [ 'ok' => false, 'note' => sprintf( 'Zip Uploads failed: the zip is %s, over the %s limit for an attachment.', size_format( $size, 1 ), size_format( $max ) ) ];
	}
	gform_update_meta(
		$entry_id,
		'bld_gf_zip_pending',
		[
			'path'    => $path,
			'expires' => time() + max( 1, (int) BLD_GF_ZIP_KEEP_HOURS ) * HOUR_IN_SECONDS,
		]
	);
	if ( ! wp_next_scheduled( 'bld_gf_zip_cleanup' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'bld_gf_zip_cleanup' );
	}
	$count = count( $files );
	return [
		'ok'   => true,
		'note' => sprintf( 'Zip Uploads: zipped %d %s (%s) into %s. The next email sent for this entry carries it.', $count, 1 === $count ? 'file' : 'files', size_format( $size, 1 ), wp_basename( $path ) ) . $skip_note,
	];
}

/**
 * Finds the entry's uploaded files on disk.
 *
 * @param array $entry Entry.
 * @param array $form  Form.
 * @return array [ name => path, list of skipped names ]
 */
function bld_gf_zip_collect( $entry, $form ) {
	$entry_id = (int) $entry['id'];
	$uploads  = realpath( (string) rgar( wp_upload_dir( null, false ), 'basedir' ) );
	$files    = [];
	$skipped  = [];
	foreach ( GFAPI::get_fields_by_type( $form, [ 'fileupload' ], true ) as $field ) {
		$value = trim( (string) rgar( $entry, (string) $field->id ) );
		if ( '' === $value ) {
			continue;
		}
		$urls = str_starts_with( $value, '[' ) ? json_decode( $value, true ) : [ $value ];
		foreach ( is_array( $urls ) ? $urls : [] as $url ) {
			$url = trim( (string) $url );
			if ( '' === $url ) {
				continue;
			}
			$name = sanitize_file_name( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
			$path = $uploads ? bld_gf_zip_local_path( $url, $entry_id, $uploads ) : '';
			if ( '' === $path ) {
				$skipped[] = '' === $name ? 'a file' : $name;
				continue;
			}
			$files[ bld_gf_zip_unique_name( '' === $name ? wp_basename( $path ) : $name, $files ) ] = $path;
		}
	}
	return [ $files, $skipped ];
}

/**
 * The file on disk for an upload URL, only when it is inside both the form's upload root and the
 * WordPress uploads folder.
 *
 * @param string $url      File URL from the entry.
 * @param int    $entry_id Entry ID.
 * @param string $uploads  Real path of the uploads folder.
 * @return string Real path, or '' when missing or outside.
 */
function bld_gf_zip_local_path( $url, $entry_id, $uploads ) {
	$info = method_exists( 'GF_Field_FileUpload', 'get_file_upload_path_info' ) ? GF_Field_FileUpload::get_file_upload_path_info( $url, $entry_id ) : [ 'path' => GFFormsModel::get_upload_root() ];
	$root = realpath( (string) rgar( $info, 'path' ) );
	$real = realpath( (string) GFFormsModel::get_physical_file_path( $url, $entry_id ) );
	if ( ! $root || ! $real || ! is_file( $real ) || ! is_readable( $real ) ) {
		return '';
	}
	$inside = static fn( $path, $dir ) => str_starts_with( $path, rtrim( $dir, '/' ) . '/' );
	return ( $inside( $real, $uploads ) && $inside( $real, $root ) ) ? $real : '';
}

/**
 * Makes a name unique among the keys of $taken by numbering it (photo.jpg, photo-2.jpg, ...).
 *
 * @param string $name  Wanted name.
 * @param array  $taken Names in use (as keys).
 * @return string
 */
function bld_gf_zip_unique_name( $name, $taken ) {
	$name = '' === $name ? 'file' : $name;
	if ( ! isset( $taken[ $name ] ) ) {
		return $name;
	}
	$ext  = pathinfo( $name, PATHINFO_EXTENSION );
	$stem = '' === $ext ? $name : substr( $name, 0, -strlen( $ext ) - 1 );
	for ( $i = 2; ; $i++ ) {
		$try = $stem . '-' . $i . ( '' === $ext ? '' : '.' . $ext );
		if ( ! isset( $taken[ $try ] ) ) {
			return $try;
		}
	}
}

/**
 * The zip file name from the step setting, with merge tags filled in.
 *
 * @param string $template Setting value.
 * @param array  $form     Form.
 * @param array  $entry    Entry.
 * @return string Name ending in .zip.
 */
function bld_gf_zip_file_name( $template, $form, $entry ) {
	$template = '' === trim( $template ) ? 'entry-{entry_id}-uploads' : $template;
	$name     = GFCommon::replace_variables( $template, $form, $entry, false, false, false, 'text' );
	$name     = sanitize_file_name( (string) preg_replace( '/\.zip$/i', '', trim( wp_strip_all_tags( (string) $name ) ) ) );
	$name     = mb_substr( $name, 0, 100 );
	if ( '' === trim( $name, '.-_ ' ) ) {
		$name = 'entry-' . (int) $entry['id'] . '-uploads';
	}
	return $name . '.zip';
}

/**
 * Folder that holds the zips, in the server's temporary folder.
 *
 * @return string
 */
function bld_gf_zip_base_dir() {
	return trailingslashit( get_temp_dir() ) . 'bld-gf-zip';
}

/**
 * Creates a private folder with a random name for one zip.
 *
 * @return string Folder path, or '' on failure.
 */
function bld_gf_zip_new_dir() {
	$base = bld_gf_zip_base_dir();
	if ( ! is_dir( $base ) ) {
		if ( ! wp_mkdir_p( $base ) ) {
			return '';
		}
		chmod( $base, 0700 );
	}
	$dir = $base . '/' . strtolower( wp_generate_password( 32, false ) );
	return ( ! is_dir( $dir ) && mkdir( $dir, 0700 ) ) ? $dir : '';
}

/**
 * True for a zip folder this snippet made.
 *
 * @param string $dir Folder path.
 * @return bool
 */
function bld_gf_zip_is_ours( $dir ) {
	return 1 === preg_match( '/^[a-z0-9]{32}$/', basename( $dir ) ) && dirname( $dir ) === bld_gf_zip_base_dir();
}

/**
 * Deletes a zip folder and the files in it.
 *
 * @param string $dir Folder path.
 */
function bld_gf_zip_remove_dir( $dir ) {
	$dir = (string) $dir;
	if ( ! bld_gf_zip_is_ours( $dir ) || ! is_dir( $dir ) ) {
		return;
	}
	foreach ( scandir( $dir ) ?: [] as $file ) {
		if ( is_file( $dir . '/' . $file ) ) {
			unlink( $dir . '/' . $file );
		}
	}
	if ( count( scandir( $dir ) ?: [] ) <= 2 ) {
		rmdir( $dir );
	}
}

/**
 * Deletes an entry's pending zip, if any.
 *
 * @param int $entry_id Entry ID.
 */
function bld_gf_zip_discard( $entry_id ) {
	$pending = gform_get_meta( $entry_id, 'bld_gf_zip_pending' );
	if ( is_array( $pending ) ) {
		bld_gf_zip_remove_dir( dirname( (string) rgar( $pending, 'path' ) ) );
	}
	gform_delete_meta( $entry_id, 'bld_gf_zip_pending' );
}

/**
 * Remembers, for this request, which zip an email took (pending data by entry ID).
 *
 * @param int        $entry_id Entry ID.
 * @param array|null $pending  Data to store; null takes and forgets the stored data.
 * @return array|null
 */
function bld_gf_zip_claim( $entry_id, $pending = null ) {
	static $claims = [];
	if ( null !== $pending ) {
		$claims[ $entry_id ] = $pending;
		return $pending;
	}
	$taken = $claims[ $entry_id ] ?? null;
	unset( $claims[ $entry_id ] );
	return $taken;
}

/**
 * Attaches the entry's pending zip to the email being sent (gform_pre_send_email).
 *
 * @param mixed $email          Email parts.
 * @param mixed $message_format Format.
 * @param mixed $notification   Notification.
 * @param mixed $entry          Entry.
 * @return mixed
 */
function bld_gf_zip_attach( $email, $message_format, $notification, $entry ) {
	if ( ! is_array( $email ) || ! is_array( $entry ) || empty( $entry['id'] ) || ! empty( $email['abort_email'] ) ) {
		return $email;
	}
	$entry_id = (int) $entry['id'];
	$pending  = gform_get_meta( $entry_id, 'bld_gf_zip_pending' );
	if ( ! is_array( $pending ) ) {
		return $email;
	}
	$path = (string) rgar( $pending, 'path' );
	if ( (int) rgar( $pending, 'expires' ) < time() || ! is_file( $path ) ) {
		bld_gf_zip_discard( $entry_id );
		return $email;
	}
	// Take it with one delete, so two emails sent at the same moment cannot both carry it.
	global $wpdb;
	$taken = $wpdb->delete(
		GFFormsModel::get_entry_meta_table_name(),
		[
			'entry_id' => $entry_id,
			'meta_key' => 'bld_gf_zip_pending',
		]
	);
	gform_delete_meta( $entry_id, 'bld_gf_zip_pending' );
	if ( ! $taken ) {
		return $email;
	}
	$attachments          = $email['attachments'] ?? [];
	$attachments          = is_array( $attachments ) ? $attachments : ( '' === (string) $attachments ? [] : [ (string) $attachments ] );
	$attachments[]        = $path;
	$email['attachments'] = $attachments;
	bld_gf_zip_claim( $entry_id, $pending );
	return $email;
}

/**
 * After the email: deletes the zip if it went out, otherwise keeps it for the next email
 * (gform_after_email).
 *
 * @param mixed $is_success     Result of wp_mail.
 * @param mixed $to             Recipients.
 * @param mixed $subject        Subject.
 * @param mixed $message        Message.
 * @param mixed $headers        Headers.
 * @param mixed $attachments    Attachments sent.
 * @param mixed $message_format Format.
 * @param mixed $from           From address.
 * @param mixed $from_name      From name.
 * @param mixed $bcc            BCC.
 * @param mixed $reply_to       Reply-to.
 * @param mixed $entry          Entry.
 */
function bld_gf_zip_after_email( $is_success, $to, $subject, $message, $headers, $attachments, $message_format, $from, $from_name, $bcc, $reply_to, $entry ) {
	$entry_id = is_array( $entry ) ? (int) rgar( $entry, 'id' ) : 0;
	$pending  = $entry_id ? bld_gf_zip_claim( $entry_id ) : null;
	if ( ! is_array( $pending ) ) {
		return;
	}
	$path = (string) rgar( $pending, 'path' );
	$sent = true === $is_success && in_array( $path, is_array( $attachments ) ? $attachments : [ $attachments ], true );
	if ( $sent ) {
		bld_gf_zip_remove_dir( dirname( $path ) );
		GFFormsModel::add_note( $entry_id, 0, 'Zip Uploads', 'Zip Uploads: ' . wp_basename( $path ) . ' was sent by email and deleted from the server.', 'gravityflow' );
		return;
	}
	gform_update_meta( $entry_id, 'bld_gf_zip_pending', $pending );
	GFFormsModel::add_note( $entry_id, 0, 'Zip Uploads', 'Zip Uploads: the email that was to carry ' . wp_basename( $path ) . ' was not sent. The next email for this entry will carry it.', 'gravityflow' );
}

/**
 * Hourly: deletes zips that waited too long, and folders left by an interrupted request. Stops
 * its own schedule when nothing is waiting.
 */
function bld_gf_zip_cleanup() {
	global $wpdb;
	$now     = time();
	$waiting = 0;
	if ( class_exists( 'GFFormsModel' ) ) {
		$table = GFFormsModel::get_entry_meta_table_name();
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT entry_id FROM {$table} WHERE meta_key = %s LIMIT 500", 'bld_gf_zip_pending' ) );
		$ids   = is_array( $ids ) ? $ids : [];
		if ( 500 === count( $ids ) ) {
			// More than one run's worth; keep the schedule for the rest.
			++$waiting;
		}
		foreach ( $ids as $entry_id ) {
			$entry_id = (int) $entry_id;
			$pending  = gform_get_meta( $entry_id, 'bld_gf_zip_pending' );
			if ( is_array( $pending ) && (int) rgar( $pending, 'expires' ) > $now && is_file( (string) rgar( $pending, 'path' ) ) ) {
				++$waiting;
				continue;
			}
			bld_gf_zip_discard( $entry_id );
			GFFormsModel::add_note( $entry_id, 0, 'Zip Uploads', 'Zip Uploads: no email was sent for this entry in time, so the zip was deleted unsent.', 'gravityflow' );
		}
	}
	$base   = bld_gf_zip_base_dir();
	$stale  = $now - ( max( 1, (int) BLD_GF_ZIP_KEEP_HOURS ) + 1 ) * HOUR_IN_SECONDS;
	$left   = 0;
	foreach ( glob( $base . '/*', GLOB_ONLYDIR ) ?: [] as $dir ) {
		if ( ! bld_gf_zip_is_ours( $dir ) ) {
			continue;
		}
		if ( (int) filemtime( $dir ) < $stale ) {
			bld_gf_zip_remove_dir( $dir );
		}
		if ( is_dir( $dir ) ) {
			++$left;
		}
	}
	if ( 0 === $waiting && 0 === $left ) {
		wp_clear_scheduled_hook( 'bld_gf_zip_cleanup' );
		if ( is_dir( $base ) && count( scandir( $base ) ?: [] ) <= 2 ) {
			rmdir( $base );
		}
	}
}

// Register the step once Gravity Flow has loaded its step classes (now, if it already has).
if ( did_action( 'gravityflow_loaded' ) ) {
	bld_gf_zip_register();
} else {
	add_action( 'gravityflow_loaded', 'bld_gf_zip_register' );
}
