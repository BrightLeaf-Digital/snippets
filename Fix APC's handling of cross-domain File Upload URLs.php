<?php
/**
 * Fix APC's handling of cross-domain File Upload URLs
 *
 * @gravityforms
 * @gravityview
 *
 * @cleanup-option bld_apc_localizer_log
 *
 * GOAL:
 * This snippet fixes APC's handling of remote URL's in a file upload field. This snippet downloads
 * the remote file and updates the local entry with the new local URL so that APC can access it and
 * add it to the media library and post. This snippet can also be useful without APC when dealing
 * with remote entry creation or updates to download the files and have them hosted on the current
 * site.
 *
 * APC can only copy files that already live under the form's upload folder. Given a remote URL,
 * `GFFormsModel::copy_post_image()` returns false, and APC replaces the merge tag with an empty
 * string, so the post ends up with `<img src="" />`.
 *
 * CONFIGURATION:
 * Optional diagnostics, all off by default. Installed through GOCSM, these values are fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 * - `BLD_APC_LOCALIZER_ALERT_TO`: one or more email addresses, comma-separated, alerted when a
 *   remote file cannot be localized or APC creates a post with an empty image. Empty sends no
 *   email. The same entry, field, URL and outcome alerts at most once an hour.
 * - `BLD_APC_LOCALIZER_LOG`: keep the last 60 localization attempts in the
 *   `bld_apc_localizer_log` option.
 * - `BLD_APC_LOCALIZER_TRACE_FORMS`: forms whose every localization pass is logged, even when
 *   there is nothing to download, so "the hook never ran" can be told apart from "the download
 *   failed". Needs the log on.
 *
 * FILTERS:
 * - `bld_apc_localizer_failure_context` ( array $context, string $event ): add or change the
 *   details logged and emailed for a failure, such as a link back to the source site.
 *
 * NOTES:
 * - A single-file field can arrive in the multi-file JSON shape, `["https://..."]`, when the
 *   entry is created through the REST API. The URL is unwrapped, localized and stored as a plain
 *   string.
 * - A Gravity Flow Form Connector step re-saves the whole entry, so a URL that cannot be
 *   downloaded is retried on every later update. When an update leaves that field unchanged, the
 *   failure is logged but not emailed.
 */

// === BEGIN CONFIG ===
/**
 * Alert recipients.
 *
 * @config string Email address(es) to alert, comma-separated. Leave empty to send no email
 */
const BLD_APC_LOCALIZER_ALERT_TO = '';

/**
 * Diagnostic log.
 *
 * @config bool Keep a rolling log of the last 60 attempts in the bld_apc_localizer_log option
 */
const BLD_APC_LOCALIZER_LOG = false;

/**
 * Traced forms.
 *
 * @config gf_form[] Forms whose every localization pass is logged. Needs the log on
 */
const BLD_APC_LOCALIZER_TRACE_FORMS = [];
// === END CONFIG ===

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'BLD_APC_Remote_Upload_Localizer' ) ) {
	/**
	 * Localizes remote file upload URLs before APC processes the entry.
	 */
	final class BLD_APC_Remote_Upload_Localizer {

		/**
		 * Option holding the rolling diagnostic log.
		 */
		private const LOG_OPTION = 'bld_apc_localizer_log';

		/**
		 * How many log rows to keep.
		 */
		private const LOG_LIMIT = 60;

		/**
		 * Cache downloaded URLs per request.
		 *
		 * @var array<string, string>
		 */
		private static $download_cache = [];

		/**
		 * The hook currently driving a localization pass, for the log.
		 *
		 * @var string
		 */
		private static $current_hook = '';

		/**
		 * Detail of the most recent download failure.
		 *
		 * @var string
		 */
		private static $last_error = '';

		/**
		 * File upload fields the current GFAPI::update_entry() call left unchanged.
		 *
		 * A Gravity Flow Form Connector step re-saves the whole entry, so a stale
		 * remote URL is retried on every unrelated edit. Failures on those values
		 * are still logged but not emailed; new or changed URLs still alert.
		 *
		 * @var array<string, bool>
		 */
		private static $unchanged_fields = [];

		/**
		 * Register hooks.
		 *
		 * @return void
		 */
		public static function init() {
			add_filter( 'gform_entry_post_save', [ __CLASS__, 'localize_submission_entry' ], 9, 2 );
			add_action( 'gform_post_add_entry', [ __CLASS__, 'handle_api_added_entry' ], 5, 2 );
			add_action( 'gform_post_update_entry', [ __CLASS__, 'handle_update_entry' ], 5, 2 );
			add_action( 'gform_post_update_entry_property', [ __CLASS__, 'handle_update_entry_property' ], 5, 1 );
			add_action( 'gform_after_update_entry', [ __CLASS__, 'handle_after_update_entry' ], 5, 2 );
			add_action( 'gravityview/edit_entry/after_update', [ __CLASS__, 'handle_gravityview_after_update' ], 5, 2 );
			add_action( 'gform_entry_updated', [ __CLASS__, 'handle_entry_updated' ], 5, 2 );

			if ( self::diagnostics_enabled() ) {
				add_action( 'gform_advancedpostcreation_post_after_creation', [ __CLASS__, 'audit_created_post' ], 10, 4 );
			}
		}

		/**
		 * Normalize remote file upload URLs before standard feed processing.
		 *
		 * @param array $entry The saved entry.
		 * @param array $form  The current form.
		 *
		 * @return array
		 */
		public static function localize_submission_entry( $entry, $form ) {
			self::$current_hook = 'gform_entry_post_save';

			$did_change = false;
			$entry      = self::localize_entry( $entry, $form, $did_change );

			if ( $did_change ) {
				self::store_upload_path_meta_for_entry( $entry, $form );
			}

			return $entry;
		}

		/**
		 * Persist localized entry values after entries created via GFAPI::add_entry().
		 *
		 * @param array $entry The saved entry.
		 * @param array $form  The current form.
		 *
		 * @return void
		 */
		public static function handle_api_added_entry( $entry, $form ) {
			self::$current_hook = 'gform_post_add_entry';

			$did_change = false;
			$entry      = self::localize_entry( $entry, $form, $did_change );

			if ( $did_change ) {
				self::store_upload_path_meta_for_entry( $entry, $form );
			}
		}

		/**
		 * Normalize remote file upload URLs after GFAPI::update_entry().
		 *
		 * @param array      $entry          The updated entry.
		 * @param array|null $original_entry The entry before the update.
		 *
		 * @return void
		 */
		public static function handle_update_entry( $entry, $original_entry = null ) {
			self::$current_hook = 'gform_post_update_entry';

			$entry_id = (int) rgar( $entry, 'id' );
			$form_id  = (int) rgar( $entry, 'form_id' );

			if ( ! $form_id ) {
				return;
			}

			$form = GFAPI::get_form( $form_id );
			if ( ! $form ) {
				return;
			}

			self::$unchanged_fields = self::get_unchanged_fields( $entry, $original_entry, $form );

			$did_change = false;
			try {
				self::localize_entry( $entry, $form, $did_change );
			} finally {
				self::$unchanged_fields = [];
			}

			if ( $did_change ) {
				$entry = GFAPI::get_entry( $entry_id );
				if ( ! is_wp_error( $entry ) ) {
					self::store_upload_path_meta_for_entry( $entry, $form );
				}
			}
		}

		/**
		 * File upload field IDs whose value an update did not change.
		 *
		 * @param array      $entry          The updated entry.
		 * @param array|null $original_entry The entry before the update.
		 * @param array      $form           The form.
		 *
		 * @return array<string, bool>
		 */
		private static function get_unchanged_fields( $entry, $original_entry, $form ) {
			if ( ! is_array( $entry ) || ! is_array( $original_entry ) ) {
				return [];
			}

			$unchanged = [];
			foreach ( GFAPI::get_fields_by_type( $form, [ 'fileupload' ], true ) as $field ) {
				$field_id = (string) $field->id;
				if ( rgar( $entry, $field_id ) === rgar( $original_entry, $field_id ) ) {
					$unchanged[ $field_id ] = true;
				}
			}

			return $unchanged;
		}

		/**
		 * Normalize remote file upload URLs after admin entry edits.
		 *
		 * @param array $form     The current form.
		 * @param int   $entry_id The entry ID.
		 *
		 * @return void
		 */
		public static function handle_after_update_entry( $form, $entry_id ) {
			self::$current_hook = 'gform_after_update_entry';

			self::localize_entry_by_id( (int) $entry_id, $form );
		}

		/**
		 * Normalize remote file upload URLs after GravityView frontend edits.
		 *
		 * @param array $form     The current form.
		 * @param int   $entry_id The entry ID.
		 *
		 * @return void
		 */
		public static function handle_gravityview_after_update( $form, $entry_id ) {
			self::$current_hook = 'gravityview/edit_entry/after_update';

			self::localize_entry_by_id( (int) $entry_id, $form );
		}

		/**
		 * Normalize remote file upload URLs after addon-specific entry updates.
		 *
		 * @param array $form     The current form.
		 * @param int   $entry_id The entry ID.
		 *
		 * @return void
		 */
		public static function handle_entry_updated( $form, $entry_id ) {
			self::$current_hook = 'gform_entry_updated';

			self::localize_entry_by_id( (int) $entry_id, $form );
		}

		/**
		 * Normalize remote file upload URLs when individual entry properties are updated.
		 *
		 * Runs at priority 5, before the resync's priority 20, so APC always gets
		 * localized URLs regardless of which update hook fires first.
		 *
		 * @param int $entry_id The entry ID.
		 *
		 * @return void
		 */
		public static function handle_update_entry_property( $entry_id ) {
			self::$current_hook = 'gform_post_update_entry_property';

			$entry_id = (int) $entry_id;

			if ( ! $entry_id ) {
				return;
			}

			$entry = GFAPI::get_entry( $entry_id );
			if ( is_wp_error( $entry ) ) {
				return;
			}

			$form_id = (int) rgar( $entry, 'form_id' );
			if ( ! $form_id ) {
				return;
			}

			$form = GFAPI::get_form( $form_id );
			if ( ! $form ) {
				return;
			}

			$did_change = false;
			self::localize_entry( $entry, $form, $did_change );

			if ( $did_change ) {
				$entry = GFAPI::get_entry( $entry_id );
				if ( ! is_wp_error( $entry ) ) {
					self::store_upload_path_meta_for_entry( $entry, $form );
				}
			}
		}

		/**
		 * Report a post APC created with an empty image.
		 *
		 * Independent of the localizer: it checks the finished post, so it still
		 * reports when none of the entry hooks ran.
		 *
		 * @param int   $post_id The created post.
		 * @param array $feed    The APC feed.
		 * @param array $entry   The entry.
		 * @param array $form    The form.
		 *
		 * @return void
		 */
		public static function audit_created_post( $post_id, $feed, $entry, $form ) {
			if ( ! is_scalar( $post_id ) || ! is_array( $entry ) || ! is_array( $form ) ) {
				return;
			}

			$post = get_post( (int) $post_id );
			if ( ! $post || ! is_string( $post->post_content ) ) {
				return;
			}

			if ( ! preg_match( '#<img\\b[^>]*?\\bsrc=(["\'])\\s*\\1#i', $post->post_content ) ) {
				return;
			}

			$source_values = [];
			foreach ( GFAPI::get_fields_by_type( $form, [ 'fileupload' ], true ) as $field ) {
				$value = rgar( $entry, (string) $field->id );
				if ( is_string( $value ) && '' !== trim( $value ) && '[]' !== trim( $value ) ) {
					$source_values[ (string) $field->id ] = trim( $value );
				}
			}

			$missing = empty( $source_values );

			self::record_failure(
				$missing ? 'image_source_missing' : 'apc_rendered_empty_image',
				[
					'hook'           => 'gform_advancedpostcreation_post_after_creation',
					'post_id'        => (int) $post_id,
					'post_title'     => $post->post_title,
					'post_status'    => $post->post_status,
					'post_link'      => get_permalink( $post_id ),
					'post_edit_link' => admin_url( 'post.php?post=' . (int) $post_id . '&action=edit' ),
					'entry_id'       => (int) rgar( $entry, 'id' ),
					'form_id'        => (int) rgar( $form, 'id' ),
					'source_values'  => $source_values,
					'detail'         => $missing
						? 'APC created a post with an empty image because every file upload field on the entry was empty. There was no URL to localize.'
						: 'APC created a post with an empty image although the entry has file upload values. Check the localization log and APC media processing.',
				]
			);
		}

		/**
		 * Fetch a fresh entry from DB and localize it.
		 *
		 * @param int   $entry_id The entry ID.
		 * @param array $form     The current form.
		 *
		 * @return void
		 */
		private static function localize_entry_by_id( $entry_id, $form ) {
			if ( ! $entry_id ) {
				return;
			}

			$entry = GFAPI::get_entry( $entry_id );
			if ( is_wp_error( $entry ) ) {
				return;
			}

			$did_change = false;
			self::localize_entry( $entry, $form, $did_change );

			if ( $did_change ) {
				$entry = GFAPI::get_entry( $entry_id );
				if ( ! is_wp_error( $entry ) ) {
					self::store_upload_path_meta_for_entry( $entry, $form );
				}
			}
		}

		/**
		 * Localize remote file upload URLs for all file upload fields on an entry.
		 *
		 * @param array $entry      The entry to normalize.
		 * @param array $form       The form for the entry.
		 * @param bool  $did_change Whether any file upload value was updated.
		 *
		 * @return array
		 */
		private static function localize_entry( $entry, $form, &$did_change = false ) {
			$entry_id   = (int) rgar( $entry, 'id' );
			$form_id    = (int) rgar( $form, 'id' );
			$did_change = false;

			if ( ! $form_id ) {
				return $entry;
			}

			$fields = GFAPI::get_fields_by_type( $form, [ 'fileupload' ], true );

			if ( in_array( $form_id, array_map( 'intval', (array) BLD_APC_LOCALIZER_TRACE_FORMS ), true ) ) {
				self::log_event(
					'pass',
					[
						'hook'     => self::$current_hook,
						'entry_id' => $entry_id,
						'form_id'  => $form_id,
						'detail'   => 'file upload fields: ' . count( $fields ),
					]
				);
			}

			if ( empty( $fields ) ) {
				return $entry;
			}

			foreach ( $fields as $field ) {
				$field_id    = (string) $field->id;
				$field_value = rgar( $entry, $field_id );

				if ( empty( $field_value ) ) {
					continue;
				}

				$normalized_value = self::localize_field_value( $field_value, $field, $form, $entry_id );
				if ( $normalized_value === $field_value ) {
					continue;
				}

				$entry[ $field_id ] = $normalized_value;
				$did_change         = true;

				if ( $entry_id ) {
					GFAPI::update_entry_field( $entry_id, $field_id, $normalized_value );
				}
			}

			return $entry;
		}

		/**
		 * Normalize the value for one file upload field.
		 *
		 * @param string $field_value The stored entry value.
		 * @param object $field       The GF file upload field object.
		 * @param array  $form        The current form.
		 * @param int    $entry_id    The entry the value belongs to.
		 *
		 * @return string
		 */
		private static function localize_field_value( $field_value, $field, $form, $entry_id = 0 ) {
			if ( $field->multipleFiles ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$urls = json_decode( $field_value, true );
				if ( ! is_array( $urls ) ) {
					return $field_value;
				}

				// Detect and flatten double-encoded elements. This happens when a workflow
				// stores the GF JSON array string as an array element instead of extracting
				// individual URLs, e.g. ["[\"https://...\"]"] instead of ["https://..."].
				$flattened = [];
				$unwrapped = false;
				foreach ( $urls as $element ) {
					if ( is_string( $element ) ) {
						$inner = json_decode( $element, true );
						if ( is_array( $inner ) ) {
							foreach ( $inner as $inner_url ) {
								$flattened[] = $inner_url;
							}
							$unwrapped = true;
							continue;
						}
					}
					$flattened[] = $element;
				}

				if ( $unwrapped ) {
					$urls = $flattened;
				}

				$changed = $unwrapped;

				foreach ( $urls as $index => $url ) {
					$localized = self::localize_file_url( $url, $field, $form, $entry_id );
					if ( $localized === $url ) {
						continue;
					}

					$urls[ $index ] = $localized;
					$changed        = true;
				}

				return $changed ? wp_json_encode( array_values( $urls ) ) : $field_value;
			}

			// A single-file field can still arrive in the multi-file JSON shape,
			// e.g. ["https://..."], when the entry is created through the REST API.
			// Unwrap it so the URL itself is localized and stored as a plain string.
			if ( is_string( $field_value ) && str_starts_with( ltrim( $field_value ), '[' ) ) {
				$urls = json_decode( $field_value, true );
				if ( is_array( $urls ) && 1 === count( $urls ) && is_string( reset( $urls ) ) ) {
					return self::localize_file_url( reset( $urls ), $field, $form, $entry_id );
				}
			}

			return self::localize_file_url( $field_value, $field, $form, $entry_id );
		}

		/**
		 * Download a remote file URL into the current form upload root.
		 *
		 * @param string $file_url The file URL stored in the entry.
		 * @param object $field    The GF file upload field object.
		 * @param array  $form     The current form.
		 * @param int    $entry_id The entry the value belongs to.
		 *
		 * @return string
		 */
		private static function localize_file_url( $file_url, $field, $form, $entry_id = 0 ) {
			if ( ! is_string( $file_url ) ) {
				return $file_url;
			}

			$file_url = trim( $file_url );
			if ( '' === $file_url ) {
				return $file_url;
			}

			$form_id = (int) rgar( $form, 'id' );

			// Already under this form's upload root, which is the only thing APC can copy.
			if ( self::is_gf_upload_url( $file_url, $form_id ) ) {
				return $file_url;
			}

			$context = [
				'hook'     => self::$current_hook,
				'entry_id' => (int) $entry_id,
				'form_id'  => $form_id,
				'field_id' => (string) $field->id,
				'url'      => $file_url,
			];

			if ( ! self::is_allowed_remote_upload_url( $file_url ) ) {
				self::record_failure( 'url_rejected', $context + [ 'detail' => self::describe_url( $file_url ) ] );

				return $file_url;
			}

			$cache_key = md5( $form_id . '|' . $file_url );
			if ( isset( self::$download_cache[ $cache_key ] ) ) {
				return self::$download_cache[ $cache_key ];
			}

			$max_bytes        = 25 * MB_IN_BYTES;
			self::$last_error = '';

			if ( ! self::is_remote_upload_size_allowed( $file_url, $max_bytes ) ) {
				self::record_failure( 'too_large', $context + [ 'detail' => self::$last_error ] );
				self::$download_cache[ $cache_key ] = $file_url;

				return $file_url;
			}

			self::$last_error = '';
			$local_url        = self::download_remote_upload_to_gf_root( $file_url, $form_id, $max_bytes );

			if ( '' === $local_url ) {
				self::record_failure( 'download_failed', $context + [ 'detail' => self::$last_error ] );
				self::$download_cache[ $cache_key ] = $file_url;

				return $file_url;
			}

			self::log_event( 'localized', $context + [ 'detail' => $local_url ] );
			self::$download_cache[ $cache_key ] = $local_url;

			return $local_url;
		}

		/**
		 * Determine whether a URL already points at the current form upload root.
		 *
		 * @param string $file_url The URL to inspect.
		 * @param int    $form_id  The form ID.
		 *
		 * @return bool
		 */
		private static function is_gf_upload_url( $file_url, $form_id ) {
			$upload_root_info = GF_Field_FileUpload::get_upload_root_info( $form_id );
			$root_url         = trailingslashit( rgar( $upload_root_info, 'url' ) );

			return ! empty( $root_url ) && str_starts_with( $file_url, $root_url );
		}

		/**
		 * Validate whether a remote file URL is safe to fetch.
		 *
		 * @param string $file_url The URL to validate.
		 *
		 * @return bool
		 */
		private static function is_allowed_remote_upload_url( $file_url ) {
			if ( ! wp_http_validate_url( $file_url ) ) {
				return false;
			}

			$parts  = wp_parse_url( $file_url );
			$scheme = strtolower( rgar( $parts, 'scheme' ) );
			$host   = strtolower( rgar( $parts, 'host' ) );

			if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || '' === $host ) {
				return false;
			}

			if ( 'localhost' === $host || str_ends_with( $host, '.local' ) ) {
				return false;
			}

			if ( ! self::is_public_remote_host( $host ) ) {
				return false;
			}

			return true;
		}

		/**
		 * Describe why a URL failed the gate, for the log and the alert.
		 *
		 * Records what each individual check saw rather than the combined verdict,
		 * because the interesting case is a host that resolves somewhere unexpected
		 * from inside this server.
		 *
		 * @param string $file_url The URL that was rejected.
		 *
		 * @return string
		 */
		private static function describe_url( $file_url ) {
			$parts  = wp_parse_url( $file_url );
			$scheme = strtolower( (string) rgar( $parts, 'scheme' ) );
			$host   = strtolower( (string) rgar( $parts, 'host' ) );
			$ips    = '' === $host ? [] : gethostbynamel( $host );

			return sprintf(
				'wp_http_validate_url=%s scheme=%s host=%s resolved=%s',
				wp_http_validate_url( $file_url ) ? 'pass' : 'fail',
				'' === $scheme ? '(none)' : $scheme,
				'' === $host ? '(none)' : $host,
				empty( $ips ) || ! is_array( $ips ) ? '(unresolved)' : implode( ',', $ips )
			);
		}

		/**
		 * Ensure a remote host resolves only to public IPs.
		 *
		 * @param string $host The host to validate.
		 *
		 * @return bool
		 */
		private static function is_public_remote_host( $host ) {
			if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
				return self::is_public_ip( $host );
			}

			$resolved_ips = gethostbynamel( $host );
			if ( empty( $resolved_ips ) || ! is_array( $resolved_ips ) ) {
				return false;
			}

			foreach ( $resolved_ips as $ip ) {
				if ( ! self::is_public_ip( $ip ) ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Determine whether an IP address is public.
		 *
		 * @param string $ip The IP address.
		 *
		 * @return bool
		 */
		private static function is_public_ip( $ip ) {
			return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) !== false;
		}

		/**
		 * Check the remote file size, when available, before downloading.
		 *
		 * @param string $file_url  The URL to inspect.
		 * @param int    $max_bytes The maximum allowed size in bytes.
		 *
		 * @return bool
		 */
		private static function is_remote_upload_size_allowed( $file_url, $max_bytes ) {
			if ( $max_bytes <= 0 ) {
				return true;
			}

			$response = wp_safe_remote_head(
				$file_url,
				[
					'timeout'            => 15,
					'redirection'        => 3,
					'reject_unsafe_urls' => true,
				]
			);

			if ( is_wp_error( $response ) ) {
				return true;
			}

			$status_code = (int) wp_remote_retrieve_response_code( $response );
			if ( $status_code < 200 || $status_code >= 400 ) {
				return true;
			}

			$content_length = (int) wp_remote_retrieve_header( $response, 'content-length' );

			if ( $content_length > 0 && $content_length > $max_bytes ) {
				self::$last_error = sprintf( 'HEAD reported %d bytes, limit is %d', $content_length, $max_bytes );

				return false;
			}

			return true;
		}

		/**
		 * Download a remote file into the GF upload root and return the new local URL.
		 *
		 * @param string $file_url  The remote URL.
		 * @param int    $form_id   The form ID.
		 * @param int    $max_bytes The maximum allowed size in bytes.
		 *
		 * @return string
		 */
		private static function download_remote_upload_to_gf_root( $file_url, $form_id, $max_bytes ) {
			/* @noinspection PhpIncludeInspection */
			require_once ABSPATH . 'wp-admin/includes/file.php';

			$temp_file = download_url( $file_url, 30 );
			if ( is_wp_error( $temp_file ) ) {
				self::$last_error = 'download_url(): ' . $temp_file->get_error_message();

				return '';
			}

			$temp_size = filesize( $temp_file );
			if ( $max_bytes > 0 && false !== $temp_size && $temp_size > $max_bytes ) {
				wp_delete_file( $temp_file );
				self::$last_error = sprintf( 'downloaded %d bytes, limit is %d', $temp_size, $max_bytes );

				return '';
			}

			$file_name = self::get_remote_file_name( $file_url, $temp_file );
			$target    = GFFormsModel::get_file_upload_path( $form_id, $file_name );

			if ( ! is_array( $target ) || empty( $target['path'] ) || empty( $target['url'] ) ) {
				wp_delete_file( $temp_file );
				self::$last_error = 'GFFormsModel::get_file_upload_path() returned no usable path for form ' . $form_id;

				return '';
			}

			$copied = copy( $temp_file, $target['path'] );
			wp_delete_file( $temp_file );

			if ( ! $copied ) {
				self::$last_error = 'copy() to ' . $target['path'] . ' failed';

				return '';
			}

			return $target['url'];
		}

		/**
		 * Derive a safe filename from the remote file URL.
		 *
		 * @param string $file_url  The remote URL.
		 * @param string $temp_file The downloaded temporary file path.
		 *
		 * @return string
		 */
		private static function get_remote_file_name( $file_url, $temp_file = '' ) {
			$path      = (string) wp_parse_url( $file_url, PHP_URL_PATH );
			$file_name = wp_basename( rawurldecode( $path ) );
			$file_name = sanitize_file_name( $file_name );

			if ( '' === $file_name ) {
				$file_name = 'remote-upload';
			}

			if ( '' === pathinfo( $file_name, PATHINFO_EXTENSION ) && '' !== $temp_file ) {
				$mime_type = function_exists( 'mime_content_type' ) ? mime_content_type( $temp_file ) : '';
				if ( ! empty( $mime_type ) ) {
					foreach ( get_allowed_mime_types() as $extensions => $allowed_mime_type ) {
						if ( $allowed_mime_type !== $mime_type ) {
							continue;
						}

						$extension = strtok( $extensions, '|' );
						if ( $extension ) {
							$file_name .= '.' . $extension;
						}

						break;
					}
				}
			}

			return $file_name;
		}

		/**
		 * Persist the extra entry metadata GF uses to map file URLs back to local paths.
		 *
		 * @param array $entry The current entry.
		 * @param array $form  The current form.
		 *
		 * @return void
		 */
		private static function store_upload_path_meta_for_entry( $entry, $form ) {
			$entry_id = (int) rgar( $entry, 'id' );
			$form_id  = (int) rgar( $form, 'id' );

			if ( ! $entry_id || ! $form_id ) {
				return;
			}

			$fields = GFAPI::get_fields_by_type( $form, [ 'fileupload' ], true );
			if ( empty( $fields ) ) {
				return;
			}

			foreach ( $fields as $field ) {
				$extra_meta = $field->get_extra_entry_metadata( $form, $entry );
				if ( empty( $extra_meta ) || ! is_array( $extra_meta ) ) {
					continue;
				}

				foreach ( $extra_meta as $meta_key => $meta_value ) {
					gform_update_meta( $entry_id, $meta_key, $meta_value, $form_id );
				}
			}
		}

		/**
		 * Whether the log or alert emails are switched on.
		 *
		 * @return bool
		 */
		private static function diagnostics_enabled() {
			return BLD_APC_LOCALIZER_LOG || '' !== self::alert_recipients();
		}

		/**
		 * The configured alert addresses that are valid, comma-separated.
		 *
		 * @return string
		 */
		private static function alert_recipients() {
			$recipients = array_filter( array_map( 'trim', explode( ',', (string) BLD_APC_LOCALIZER_ALERT_TO ) ), 'is_email' );

			return implode( ',', $recipients );
		}

		/**
		 * Append a row to the diagnostic log, when the log is on.
		 *
		 * @param string $event   Short machine-readable outcome.
		 * @param array  $context Everything worth knowing about the attempt.
		 *
		 * @return array The row.
		 */
		private static function log_event( $event, $context = [] ) {
			$row = array_merge(
				[
					'time'  => gmdate( 'c' ),
					'event' => $event,
				],
				(array) $context
			);

			if ( ! BLD_APC_LOCALIZER_LOG ) {
				return $row;
			}

			$log = get_option( self::LOG_OPTION, [] );
			if ( ! is_array( $log ) ) {
				$log = [];
			}

			$log[] = $row;
			if ( count( $log ) > self::LOG_LIMIT ) {
				$log = array_slice( $log, - self::LOG_LIMIT );
			}

			update_option( self::LOG_OPTION, $log, false );

			return $row;
		}

		/**
		 * Log a failure and email it, at most once an hour per entry, field, URL and outcome.
		 *
		 * @param string $event   Short machine-readable outcome.
		 * @param array  $context Everything worth knowing about the attempt.
		 *
		 * @return void
		 */
		private static function record_failure( $event, $context = [] ) {
			if ( ! self::diagnostics_enabled() ) {
				return;
			}

			/**
			 * Filter the details logged and emailed for a localization failure.
			 *
			 * @param array  $context The failure details.
			 * @param string $event   The outcome, such as download_failed.
			 */
			$filtered = apply_filters( 'bld_apc_localizer_failure_context', $context, $event );
			if ( is_array( $filtered ) ) {
				$context = $filtered;
			}

			$quiet = isset( self::$unchanged_fields[ (string) rgar( $context, 'field_id' ) ] );
			if ( $quiet ) {
				$context['alert'] = 'not emailed: this update did not change the value';
			}

			$row        = self::log_event( $event, $context );
			$recipients = self::alert_recipients();
			if ( $quiet || '' === $recipients ) {
				return;
			}

			$throttle_key = 'bld_apc_loc_alert_' . md5( $event . '|' . rgar( $row, 'url' ) . '|' . rgar( $row, 'form_id' ) . '|' . rgar( $row, 'entry_id' ) . '|' . rgar( $row, 'field_id' ) );
			if ( get_transient( $throttle_key ) ) {
				return;
			}

			set_transient( $throttle_key, 1, HOUR_IN_SECONDS );

			$entry_id = (int) rgar( $row, 'entry_id' );
			$form_id  = (int) rgar( $row, 'form_id' );
			if ( $entry_id && $form_id ) {
				$row['entry_link'] = admin_url( 'admin.php?page=gf_entries&view=entry&id=' . $form_id . '&lid=' . $entry_id );
			}

			$site    = wp_parse_url( home_url(), PHP_URL_HOST );
			$subject = "File upload localization failed on $site";
			$summary = 'A file URL could not be copied to this site. Review the event and detail below.';
			$action  = 'Check the source URL and the rejection or download error, then the affected entry and any post it feeds, before retrying.';

			if ( 'image_source_missing' === $event ) {
				$subject = "Post created without a source image on $site";
				$summary = 'Advanced Post Creation created a post with an empty image. Every file upload field on the entry was empty, so there was no image URL to localize.';
				$action  = 'Confirm whether the post is needed. If it is, supply the image in the source entry, update the post, and check the image before publishing.';
			} elseif ( 'apc_rendered_empty_image' === $event ) {
				$subject = "Post created with an empty image on $site";
				$summary = 'Advanced Post Creation created a post with an empty image although the entry has file upload values. This check alone does not show whether localization or APC media processing failed.';
				$action  = 'Check the source values and the localization log. Correct the file or APC media error, update the post, and check the image.';
			}

			$title = rgar( $row, 'post_title' );
			if ( is_string( $title ) && '' !== trim( $title ) ) {
				$subject .= ' - ' . sanitize_text_field( $title );
			}

			$lines = [];
			foreach ( $row as $label => $value ) {
				$lines[] = str_pad( $label . ':', 18 ) . ( is_scalar( $value ) ? $value : wp_json_encode( $value ) );
			}

			$body = $summary . "\n\n"
				. implode( "\n", $lines ) . "\n\n"
				. 'Next action: ' . $action . "\n\n"
				. "Post status, when present, is the status at detection time.\n"
				. ( BLD_APC_LOCALIZER_LOG ? "Full log: the '" . self::LOG_OPTION . "' option on $site\n" : '' )
				. "Further alerts for this same entry, field, URL and outcome are suppressed for one hour.\n";

			wp_mail( $recipients, $subject . " ($event)", $body );
		}
	}
}

BLD_APC_Remote_Upload_Localizer::init();
