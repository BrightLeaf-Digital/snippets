<?php
/**
 * Update WordPress Post Step for Gravity Flow
 *
 * @gravityforms
 * @gravityflow
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Add an "Update Post" step to Gravity Flow that writes mapped form fields to an existing post,
 * so a change someone asks for through a form reaches the post only after it is approved.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Flow 2.8 or later.
 * - Advanced Custom Fields or Secure Custom Fields for ACF targets (optional).
 *
 * CONFIGURATION:
 * - `BLD_GF_POST_TYPES`: post types the step may update. Default `[ 'post' ]`.
 * - `BLD_GF_POST_PRIVATE_META`: protected custom field keys (starting with an underscore) the
 *   step may still write, for example `[ '_price' ]`. Others are refused.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - In the form's Workflow settings, add a step and choose "Update Post".
 * - Choose the field that holds the post ID, then map fields to post values: title, content,
 *   excerpt, date, status, featured image, a taxonomy, an ACF field (custom key acf:name) or a
 *   custom field (any other custom key). A custom value can use merge tags.
 * - Put it after an Approval step, so nothing changes until someone approves.
 *
 * FEATURES:
 * - The post changes only when the step runs, never on submission.
 * - By default the person who submitted the entry must be allowed to edit that exact post (and
 *   to publish, if the step sets it to published). Choose "No check" in the step to let the
 *   approval decide instead.
 * - Any failure (post missing, wrong type, no permission, save error) ends the step as "Failed"
 *   with a timeline note saying why; it never passes silently. Choose where a failed step goes.
 * - Content, excerpt and title are cleaned as untrusted input even when an administrator's
 *   approval runs the step, so a submitter cannot slip scripts into a post.
 * - Optional: clear a post value when its field is empty.
 * - A timeline note lists what was written and anything skipped.
 *
 * FILTERS:
 * - `bld_gf_post_rows` ( array $rows, array $entry, array $form ): the mapping rows, each
 *   [ 'target' => key, 'field' => field ID or '', 'custom' => text with merge tags ].
 * - `bld_gf_post_before_update` ( array $postarr, int $post_id, array $entry, array $form ): the
 *   core post fields just before they are saved.
 *
 * NOTES:
 * - Gravity Flow's own Update Post step only updates posts that an Advanced Post Creation feed
 *   made from the same entry. This step updates any allowed post by ID.
 * - Same mapping design as "Create and Update WordPress Posts and ACF Fields from Gravity Forms";
 *   this file does not need it.
 * - The post ID field is usually filled by the form (a query string or a Populate Anything
 *   choice); the permission check is what keeps a typed ID from reaching someone else's post.
 */

// === BEGIN CONFIG ===
/**
 * Post types.
 *
 * @config array Post types the step may update
 */
const BLD_GF_POST_TYPES = [ 'post' ];

/**
 * Protected custom fields.
 *
 * @config array Protected custom field keys the step may still write
 */
const BLD_GF_POST_PRIVATE_META = [];
// === END CONFIG ===

/**
 * Declares and registers the step type. Runs once Gravity Flow has loaded its step classes.
 */
function bld_gf_post_register() {
	if ( ! class_exists( 'Gravity_Flow_Step' ) || ! class_exists( 'Gravity_Flow_Steps' ) || Gravity_Flow_Steps::exists( 'bld_update_post' ) ) {
		return;
	}
	if ( ! class_exists( 'Bld_GF_Post_Step', false ) ) {
		/**
		 * The Update Post step. The work is done by the bld_gf_post_* functions below.
		 */
		class Bld_GF_Post_Step extends Gravity_Flow_Step {

			/**
			 * Step type key.
			 *
			 * @var string
			 */
			public $_step_type = 'bld_update_post';

			/**
			 * Name in the step list.
			 *
			 * @return string
			 */
			public function get_label() {
				return 'Update Post';
			}

			/**
			 * Icon in the step list (HTML, not a URL).
			 *
			 * @return string
			 */
			public function get_icon_url() {
				return '<span class="dashicons dashicons-edit-page" aria-hidden="true"></span>';
			}

			/**
			 * Step settings.
			 *
			 * @return array
			 */
			public function get_settings() {
				return [
					'title'  => 'Update Post',
					'fields' => [
						[
							'name'     => 'bld_gf_post_id_field',
							'label'    => 'Post ID field',
							'type'     => 'field_select',
							'required' => true,
							'tooltip'  => 'The field that holds the ID of the post to update.',
						],
						[
							'name'        => 'bld_gf_post_map',
							'label'       => 'Post values',
							'type'        => 'generic_map',
							'key_field'   => [
								'title'        => 'Post value',
								'choices'      => bld_gf_post_target_choices(),
								'allow_custom' => true,
							],
							'value_field' => [
								'title'             => 'Field',
								'choices'           => 'form_fields',
								'allow_custom'      => true,
								'custom_value_type' => 'textarea',
							],
							'tooltip'     => 'A custom key is a custom field name, or acf:name for an ACF field.',
						],
						[
							'name'    => 'bld_gf_post_options',
							'label'   => 'Empty fields',
							'type'    => 'checkbox',
							'choices' => [
								[
									'label' => 'Clear the post value when its field is empty',
									'name'  => 'bld_gf_post_clear',
								],
							],
						],
						[
							'name'          => 'bld_gf_post_check',
							'label'         => 'Permission check',
							'type'          => 'radio',
							'default_value' => 'submitter',
							'choices'       => [
								[
									'label' => 'The person who submitted the entry must be able to edit the post',
									'value' => 'submitter',
								],
								[
									'label' => 'No check: the approval before this step decides',
									'value' => 'none',
								],
							],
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
						'status_label'              => 'Updated',
						'destination_setting_label' => 'Next step',
						'default_destination'       => 'next',
					],
					[
						'status'                    => 'error',
						'status_label'              => 'Failed',
						'destination_setting_label' => 'Next step if the update fails',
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
			 * Done once the update either worked or failed.
			 *
			 * @return bool
			 */
			public function is_complete() {
				return ! in_array( $this->evaluate_status(), [ 'pending', 'queued' ], true );
			}

			/**
			 * Updates the post and records the outcome.
			 *
			 * @return bool Always true: the step never waits.
			 */
			public function process() {
				$settings = [
					'id_field' => (string) $this->bld_gf_post_id_field,
					'map'      => (array) $this->bld_gf_post_map,
					'clear'    => ! empty( $this->bld_gf_post_clear ),
					'check'    => 'none' === $this->bld_gf_post_check ? 'none' : 'submitter',
				];
				try {
					$result = bld_gf_post_run( $this->get_entry(), $this->get_form(), $settings );
				} catch ( \Throwable $e ) {
					$result = [ 'ok' => false, 'note' => 'Update Post failed: ' . sanitize_text_field( $e->getMessage() ) ];
				}
				$this->add_note( $result['note'] );
				$this->update_step_status( $result['ok'] ? 'complete' : 'error' );
				return true;
			}
		}
	}
	Gravity_Flow_Steps::register( new Bld_GF_Post_Step() );
}

/**
 * Post values offered in the mapping, taxonomies of the allowed post types included.
 *
 * @return array
 */
function bld_gf_post_target_choices() {
	$choices = [
		[ 'label' => 'Title', 'value' => 'post_title' ],
		[ 'label' => 'Content', 'value' => 'post_content' ],
		[ 'label' => 'Excerpt', 'value' => 'post_excerpt' ],
		[ 'label' => 'Date', 'value' => 'post_date' ],
		[ 'label' => 'Status (publish, draft, pending, private)', 'value' => 'post_status' ],
		[ 'label' => 'Featured image', 'value' => 'featured_image' ],
	];
	foreach ( get_object_taxonomies( (array) BLD_GF_POST_TYPES, 'objects' ) as $tax ) {
		$choices[] = [ 'label' => 'Taxonomy: ' . $tax->label, 'value' => 'tax:' . $tax->name ];
	}
	return $choices;
}

/**
 * Checks the post and the permission, then writes the mapped values.
 *
 * @param mixed $entry    Entry.
 * @param mixed $form     Form.
 * @param array $settings id_field, map, clear, check.
 * @return array [ 'ok' => bool, 'note' => string ]
 */
function bld_gf_post_run( $entry, $form, $settings ) {
	$fail = static fn( $why ) => [ 'ok' => false, 'note' => 'Update Post failed: ' . $why ];
	if ( ! is_array( $entry ) || ! is_array( $form ) ) {
		return $fail( 'the entry could not be loaded.' );
	}
	$raw_id  = trim( (string) rgar( $entry, $settings['id_field'] ) );
	$post_id = preg_match( '/^\d+$/', $raw_id ) ? absint( $raw_id ) : 0;
	$post    = $post_id ? get_post( $post_id ) : null;
	if ( ! $post || 'trash' === $post->post_status || ! in_array( $post->post_type, (array) BLD_GF_POST_TYPES, true ) ) {
		return $fail( sprintf( 'there is no post "%s" this step may update.', sanitize_text_field( $raw_id ) ) );
	}
	$user_id = (int) rgar( $entry, 'created_by' );
	if ( 'submitter' === $settings['check'] && ( ! $user_id || ! user_can( $user_id, 'edit_post', $post_id ) ) ) {
		return $fail( $user_id ? sprintf( 'the person who submitted this entry may not edit post #%d.', $post_id ) : 'the entry was submitted by a visitor who was not logged in, so nobody can be checked against the post.' );
	}

	$rows = [];
	foreach ( $settings['map'] as $row ) {
		$target = 'gf_custom' === rgar( $row, 'key' ) ? (string) rgar( $row, 'custom_key' ) : (string) rgar( $row, 'key' );
		$rows[] = [
			'target' => trim( $target ),
			'field'  => 'gf_custom' === rgar( $row, 'value' ) ? '' : (string) rgar( $row, 'value' ),
			'custom' => 'gf_custom' === rgar( $row, 'value' ) ? (string) rgar( $row, 'custom_value' ) : '',
		];
	}
	$rows = (array) apply_filters( 'bld_gf_post_rows', $rows, $entry, $form );

	$postarr = [ 'ID' => $post_id ];
	$done    = [];
	$skipped = [];
	$taxes   = [];
	$after   = []; // Writes that wait until the permission checks below have passed.
	foreach ( $rows as $row ) {
		$target = (string) ( $row['target'] ?? '' );
		$field  = '' === (string) ( $row['field'] ?? '' ) ? null : GFFormsModel::get_field( $form, (string) $row['field'] );
		if ( $field ) {
			$raw   = rgar( $entry, (string) $row['field'] );
			$value = (string) $field->get_value_export( $entry, (string) $row['field'], true );
		} else {
			$raw   = null;
			$value = (string) GFCommon::replace_variables( (string) ( $row['custom'] ?? '' ), $form, $entry, false, false, false, 'text' );
		}
		$empty = '' === trim( $value );
		if ( '' === $target || ( $empty && ! $settings['clear'] ) ) {
			continue;
		}
		if ( 'post_title' === $target ) {
			$postarr['post_title'] = wp_strip_all_tags( $value );
		} elseif ( in_array( $target, [ 'post_content', 'post_excerpt' ], true ) ) {
			$postarr[ $target ] = wp_kses_post( $value );
		} elseif ( 'post_date' === $target ) {
			$time = $empty ? false : strtotime( $value );
			if ( ! $time ) {
				$skipped[] = $target;
				continue;
			}
			$postarr['post_date']     = gmdate( 'Y-m-d H:i:s', $time );
			$postarr['post_date_gmt'] = get_gmt_from_date( $postarr['post_date'] );
			$postarr['edit_date']     = true;
		} elseif ( 'post_status' === $target ) {
			$status = strtolower( trim( explode( '|', $value )[0] ) );
			$status = 'published' === $status ? 'publish' : $status;
			if ( ! in_array( $status, [ 'publish', 'draft', 'pending', 'private' ], true ) ) {
				$skipped[] = $target;
				continue;
			}
			$postarr['post_status'] = $status;
		} elseif ( 'featured_image' === $target ) {
			$after[] = static function () use ( $field, $raw, $form, $post_id, $empty ) {
				$ids = $field ? bld_gf_post_attachments( $field, $raw, $form, $post_id ) : [];
				if ( $ids ) {
					set_post_thumbnail( $post_id, $ids[0] );
				} elseif ( $empty ) {
					delete_post_thumbnail( $post_id );
				}
			};
		} elseif ( str_starts_with( $target, 'tax:' ) && is_object_in_taxonomy( $post->post_type, substr( $target, 4 ) ) ) {
			$tax           = substr( $target, 4 );
			$names         = $field ? bld_gf_post_list( $field, $entry ) : array_map( 'trim', explode( ',', $value ) );
			$taxes[ $tax ] = array_merge( $taxes[ $tax ] ?? [], bld_gf_post_term_ids( $names, $tax ) );
		} elseif ( str_starts_with( $target, 'acf:' ) ) {
			if ( ! function_exists( 'update_field' ) ) {
				$skipped[] = $target;
				continue;
			}
			$after[] = static fn() => bld_gf_post_acf( substr( $target, 4 ), $field, $entry, $form, $value, $post_id );
		} else {
			$key = str_starts_with( $target, 'meta:' ) ? substr( $target, 5 ) : $target;
			if ( '' === $key || ( is_protected_meta( $key, 'post' ) && ! in_array( $key, (array) BLD_GF_POST_PRIVATE_META, true ) ) ) {
				$skipped[] = $key . ' (protected)';
				continue;
			}
			$after[] = static fn() => $empty ? delete_post_meta( $post_id, $key ) : update_post_meta( $post_id, $key, wp_slash( $value ) );
		}
		$done[] = $target;
	}

	// Publishing needs the publish right, not only the edit right.
	if ( 'submitter' === $settings['check'] && 'publish' === ( $postarr['post_status'] ?? '' ) && 'publish' !== $post->post_status ) {
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! user_can( $user_id, $type->cap->publish_posts ) ) {
			return $fail( sprintf( 'the person who submitted this entry may not publish post #%d.', $post_id ) );
		}
	}
	$postarr = (array) apply_filters( 'bld_gf_post_before_update', $postarr, $post_id, $entry, $form );
	if ( count( $postarr ) > 1 ) {
		$saved = wp_update_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $saved ) ) {
			return $fail( 'WordPress refused the update: ' . $saved->get_error_message() );
		}
	}
	foreach ( $after as $write ) {
		$write();
	}
	foreach ( $taxes as $tax => $ids ) {
		wp_set_object_terms( $post_id, array_values( array_unique( $ids ) ), $tax, false );
	}
	$note = sprintf( 'Update Post: updated post #%d "%s"', $post_id, wp_strip_all_tags( get_the_title( $post_id ) ) );
	$note .= $done ? ': ' . implode( ', ', array_unique( $done ) ) . '.' : ', but no mapped field had a value.';
	$note .= $skipped ? ' Skipped: ' . implode( ', ', $skipped ) . '.' : '';
	return [ 'ok' => true, 'note' => $note ];
}

/**
 * Term IDs for names, slugs or IDs that already exist in a taxonomy.
 *
 * @param string[] $names Values from the entry.
 * @param string   $tax   Taxonomy.
 * @return int[]
 */
function bld_gf_post_term_ids( $names, $tax ) {
	$ids = [];
	foreach ( $names as $name ) {
		$name = trim( (string) $name );
		$term = ctype_digit( $name ) ? get_term( (int) $name, $tax ) : ( get_term_by( 'slug', sanitize_title( $name ), $tax ) ?: get_term_by( 'name', $name, $tax ) );
		if ( $term instanceof WP_Term ) {
			$ids[] = (int) $term->term_id;
		}
	}
	return $ids;
}

/**
 * A field's chosen values as a list: checkbox inputs one by one, otherwise comma separated.
 *
 * @param GF_Field $field Field.
 * @param array    $entry Entry.
 * @return string[]
 */
function bld_gf_post_list( $field, $entry ) {
	$out = [];
	if ( is_array( $field->inputs ) && 'checkbox' === $field->get_input_type() ) {
		foreach ( $field->inputs as $input ) {
			$out[] = (string) rgar( $entry, (string) $input['id'] );
		}
	} else {
		$raw = (string) rgar( $entry, (string) $field->id );
		$out = method_exists( $field, 'to_array' ) ? (array) $field->to_array( $raw ) : explode( ',', $raw );
	}
	return array_values( array_filter( array_map( static fn( $v ) => trim( explode( '|', (string) $v )[0] ), $out ), 'strlen' ) );
}

/**
 * Attachment IDs for a File Upload or Post Image field. Only files in this form's upload folder
 * count, so a typed address cannot turn someone else's file into an attachment.
 *
 * @param GF_Field $field   Field.
 * @param mixed    $raw     Entry value.
 * @param array    $form    Form.
 * @param int      $post_id Post to attach new files to.
 * @return int[]
 */
function bld_gf_post_attachments( $field, $raw, $form, $post_id ) {
	if ( ! in_array( $field->get_input_type(), [ 'fileupload', 'post_image' ], true ) || ! is_string( $raw ) || '' === $raw ) {
		return [];
	}
	$urls = str_starts_with( trim( $raw ), '[' ) ? (array) json_decode( $raw, true ) : [ explode( '|:|', $raw )[0] ];
	$base = trailingslashit( GFFormsModel::get_upload_url( $form['id'] ) );
	$root = realpath( GFFormsModel::get_upload_path( $form['id'] ) );
	$ids  = [];
	foreach ( $urls as $url ) {
		$url = (string) $url;
		if ( ! $root || ! str_starts_with( $url, $base ) ) {
			continue;
		}
		$id = attachment_url_to_postid( $url );
		if ( ! $id ) {
			$file = realpath( $root . '/' . rawurldecode( substr( $url, strlen( $base ) ) ) );
			$type = $file ? wp_check_filetype( $file ) : [ 'type' => '' ];
			if ( ! $file || ! str_starts_with( $file, trailingslashit( $root ) ) || ! is_file( $file ) || ! $type['type'] ) {
				continue;
			}
			$id = wp_insert_attachment( [ 'post_mime_type' => $type['type'], 'post_title' => sanitize_file_name( pathinfo( $file, PATHINFO_FILENAME ) ), 'post_status' => 'inherit', 'guid' => $url ], $file, $post_id );
			if ( $id && ! is_wp_error( $id ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
				wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
			}
		}
		if ( $id && ! is_wp_error( $id ) ) {
			$ids[] = (int) $id;
		}
	}
	return $ids;
}

/**
 * Writes an ACF field according to its type.
 *
 * @param string        $selector ACF field name or key.
 * @param GF_Field|null $field    Source field, or null for a custom value.
 * @param array         $entry    Entry.
 * @param array         $form     Form.
 * @param string        $value    Text value.
 * @param int           $post_id  Post ID.
 */
function bld_gf_post_acf( $selector, $field, $entry, $form, $value, $post_id ) {
	$acf = function_exists( 'acf_get_field' ) ? acf_get_field( $selector ) : null;
	$key = is_array( $acf ) ? $acf['key'] : $selector;
	$raw = $field ? rgar( $entry, (string) $field->id ) : $value;
	switch ( is_array( $acf ) ? $acf['type'] : '' ) {
		case 'image':
		case 'file':
		case 'gallery':
			$ids = $field ? bld_gf_post_attachments( $field, $raw, $form, $post_id ) : [];
			update_field( $key, 'gallery' === $acf['type'] ? $ids : ( $ids[0] ?? '' ), $post_id );
			return;
		case 'true_false':
			// A consent field exports "Not Checked" when unticked, so read its checkbox input instead.
			if ( $field && 'consent' === $field->get_input_type() ) {
				$on = '' !== (string) rgar( $entry, $field->id . '.1' );
			} elseif ( $field && 'checkbox' === $field->get_input_type() ) {
				$on = [] !== bld_gf_post_list( $field, $entry );
			} else {
				$on = in_array( strtolower( trim( $value ) ), [ '1', 'yes', 'true', 'on', 'checked' ], true );
			}
			update_field( $key, $on ? 1 : 0, $post_id );
			return;
		case 'checkbox':
		case 'select':
			$list = $field ? bld_gf_post_list( $field, $entry ) : array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' ) );
			update_field( $key, ( 'checkbox' === $acf['type'] || ! empty( $acf['multiple'] ) ) ? $list : ( $list[0] ?? '' ), $post_id );
			return;
		case 'date_picker':
			$time = strtotime( (string) $raw );
			update_field( $key, $time ? gmdate( 'Ymd', $time ) : '', $post_id );
			return;
		case 'wysiwyg':
		case 'textarea':
			update_field( $key, wp_kses_post( $value ), $post_id );
			return;
	}
	update_field( $key, sanitize_text_field( $value ), $post_id );
}

// Register the step once Gravity Flow has loaded its step classes (now, if it already has).
if ( did_action( 'gravityflow_loaded' ) ) {
	bld_gf_post_register();
} else {
	add_action( 'gravityflow_loaded', 'bld_gf_post_register' );
}
