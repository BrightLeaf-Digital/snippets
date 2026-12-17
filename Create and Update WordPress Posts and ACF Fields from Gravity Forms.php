<?php
/**
 * Create and Update WordPress Posts and ACF Fields from Gravity Forms
 *
 * @wordpress
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-on delete
 *
 * GOAL:
 * Map form fields to posts: update an existing post from a form, or finish the posts that
 * Gravity Forms Post Fields or Advanced Post Creation make. Title, content, excerpt, date,
 * featured image, taxonomies, custom fields and ACF fields (repeaters and galleries included),
 * plus status, schedule, closed comments and a "your post is live" email.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Advanced Custom Fields or Secure Custom Fields for ACF targets (optional).
 *
 * CONFIGURATION:
 * - `BLD_POSTS_CAPABILITY`: who can edit the mapping. Default `gravityforms_edit_forms`.
 * - `BLD_POSTS_PRIVATE_META`: custom field keys starting with an underscore that a mapping may
 *   write. The default lists WP Job Manager's listing details; every other underscore key, such
 *   as featured, filled or expiry, is refused.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Open a form's Settings > Post Mapping.
 * - To update existing posts, choose the field that holds the post ID and the post types.
 * - To finish created posts, tick "Apply to posts this form creates". Status, schedule, closed
 *   comments and the email apply to created posts only.
 * - Add rows: a form field and its target, such as post_title, post_content, post_excerpt,
 *   post_date, featured_image, tax:category, meta:price or acf:gallery. Tick "Clear if empty"
 *   to let an empty field clear the target; tick "Add" on a taxonomy row to keep existing terms.
 * - "Load WP Job Manager rows" adds the job listing targets for you to match to fields.
 *
 * FEATURES:
 * - Updates need the person submitting to be allowed to edit that exact post; otherwise the post
 *   ID field shows an error. Posts are never matched by title.
 * - The post date is kept unless you map one.
 * - ACF writers know the field type: repeater rows from a List field, gallery, image and file from
 *   File Upload fields, true/false, checkbox and date.
 * - Title, content, excerpt and custom fields get the text people see; terms and ACF choices use
 *   the choice values.
 * - Created posts: status from a field value, scheduling from a Date field (a future date
 *   schedules the post unless the status field chose draft, pending or private), closed
 *   comments, and one email to the author or the person who submitted when the post goes live.
 * - The settings are saved in the form, so they export and import with it.
 * - Each update or finished post adds an entry note.
 *
 * FILTERS:
 * - `bld_posts_mapping` ( array $rows, array $form, array $entry ): change the rows used.
 * - `bld_posts_before_update` ( array $postarr, int $post_id, array $form, array $entry ): change
 *   the post data just before it is saved.
 *
 * NOTES:
 * - Terms must already exist; values that match no term are skipped (by ID, slug or name).
 * - Images and files come only from File Upload or Post Image fields of the same form.
 * - Visitors can change hidden and administrative fields, so map those only to targets a visitor
 *   may set.
 * - With this suite installed, the lite snippets "Update an Existing WordPress Post from a Gravity
 *   Form" and "Set Post Status from a Field Value in Gravity Forms" stand down. Set up their forms
 *   here instead.
 */

// === BEGIN CONFIG ===
/**
 * Who can edit the mapping.
 *
 * @config string Capability needed to edit Post Mapping
 */
const BLD_POSTS_CAPABILITY = 'gravityforms_edit_forms';

/**
 * Underscore custom field keys a mapping may write.
 *
 * @config array Custom field keys starting with an underscore that mappings may write
 */
const BLD_POSTS_PRIVATE_META = [ '_job_location', '_company_name', '_application', '_company_website', '_company_tagline', '_company_twitter', '_job_salary', '_remote_position' ];
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else.
if ( isset( $snippet_id, $reason ) ) {
	delete_post_meta_by_key( '_bld_posts_entry' );
	delete_post_meta_by_key( '_bld_posts_notified' );
}
// END GOCSM DELETE

if ( ! defined( 'BLD_POSTS_ACTIVE' ) ) {
	define( 'BLD_POSTS_ACTIVE', true );
}

/**
 * Whether this suite provides a module. The lite snippets ask and stand down when it does.
 *
 * @param string $slug update_post or post_status.
 * @return bool
 */
function bld_posts_module_enabled( $slug ) {
	return in_array( $slug, [ 'update_post', 'post_status' ], true );
}

/** A form's Post Mapping settings, cleaned. */
function bld_posts_config( $form ) {
	$raw  = is_array( $form ) && is_array( $form['bld_posts'] ?? null ) ? $form['bld_posts'] : [];
	$rows = [];
	foreach ( (array) ( $raw['rows'] ?? [] ) as $row ) {
		$target = preg_replace( '/[^A-Za-z0-9_:\-]/', '', (string) ( $row['target'] ?? '' ) );
		if ( absint( $row['field'] ?? 0 ) && '' !== $target ) {
			$rows[] = [ 'field' => (string) $row['field'], 'target' => $target, 'clear' => ! empty( $row['clear'] ), 'append' => ! empty( $row['append'] ) ];
		}
	}
	$statuses = [];
	foreach ( preg_split( '/\R/', (string) ( $raw['statuses'] ?? '' ) ) as $line ) {
		$pair = array_map( 'trim', explode( '=', $line, 2 ) );
		if ( 2 === count( $pair ) && '' !== $pair[0] && in_array( $pair[1], [ 'publish', 'draft', 'pending', 'private' ], true ) ) {
			$statuses[ $pair[0] ] = $pair[1];
		}
	}
	return [
		'post_id_field'  => absint( $raw['post_id_field'] ?? 0 ),
		'post_types'     => array_filter( array_map( 'sanitize_key', explode( ',', (string) ( $raw['post_types'] ?? 'post' ) ) ) ),
		'apply_created'  => ! empty( $raw['apply_created'] ),
		'rows'           => $rows,
		'status_field'   => absint( $raw['status_field'] ?? 0 ),
		'statuses'       => $statuses,
		'schedule_field' => absint( $raw['schedule_field'] ?? 0 ),
		'close_comments' => ! empty( $raw['close_comments'] ),
		'notify'         => in_array( $raw['notify'] ?? '', [ 'author', 'submitter' ], true ) ? $raw['notify'] : '',
		'notify_field'   => absint( $raw['notify_field'] ?? 0 ),
	];
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gform_form_settings_menu', 'bld_posts_menu', 10, 2 );
		add_action( 'gform_form_settings_page_bld_posts', 'bld_posts_page' );
		add_action( 'admin_post_bld_posts_save', 'bld_posts_save' );
		add_filter( 'gform_validation', 'bld_posts_validate', 10, 1 );
		add_action( 'gform_after_submission', 'bld_posts_after_submission', 10, 2 );
		add_filter( 'gform_post_data', 'bld_posts_created_data', 10, 3 );
		add_filter( 'gform_advancedpostcreation_post', static fn( $post, $feed, $entry, $form ) => bld_posts_created_data( $post, $form, $entry ), 10, 4 );
		add_action( 'gform_after_create_post', static fn( $post_id, $entry, $form ) => bld_posts_finish_created( $post_id, $form, $entry ), 10, 3 );
		add_action( 'gform_advancedpostcreation_post_after_creation', static fn( $post_id, $feed, $entry, $form ) => bld_posts_finish_created( $post_id, $form, $entry ), 10, 4 );
		add_action( 'transition_post_status', 'bld_posts_notify', 10, 3 );
	}
);

/** Form Settings > Post Mapping tab. */
function bld_posts_menu( $tabs, $form_id ) {
	if ( GFCommon::current_user_can_any( BLD_POSTS_CAPABILITY ) ) {
		$tabs[] = [ 'name' => 'bld_posts', 'label' => 'Post Mapping', 'icon' => 'gform-icon--cog' ];
	}
	return $tabs;
}

/** The Post Mapping screen. */
function bld_posts_page() {
	if ( ! GFCommon::current_user_can_any( BLD_POSTS_CAPABILITY ) ) {
		wp_die( 'You do not have permission to edit post mapping.', 403 );
	}
	$form_id = absint( rgget( 'id' ) );
	$form    = GFAPI::get_form( $form_id );
	$cfg     = bld_posts_config( $form );
	$raw     = (array) ( $form['bld_posts'] ?? [] );
	$fields  = [ '' => 'Choose a field' ];
	foreach ( (array) $form['fields'] as $f ) {
		if ( ! $f->displayOnly ) {
			$fields[ (string) $f->id ] = GFCommon::get_label( $f ) . ' (ID ' . $f->id . ')';
		}
	}
	$select = static function ( $name, $value, $id ) use ( $fields ) {
		$out = '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '">';
		foreach ( $fields as $k => $label ) {
			$out .= '<option value="' . esc_attr( $k ) . '"' . selected( (string) $value, (string) $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $out . '</select>';
	};
	GFFormSettings::page_header( 'Post Mapping' );
	if ( isset( $_GET['bld_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- display only.
		echo '<div class="notice notice-success"><p>Post Mapping saved.</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_posts_save_' . $form_id );
	echo '<input type="hidden" name="action" value="bld_posts_save" /><input type="hidden" name="form_id" value="' . (int) $form_id . '" />';
	echo '<h3>Update an existing post</h3><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="bld_posts_post_id_field">Post ID field</label></th><td>' . $select( 'cfg[post_id_field]', $cfg['post_id_field'] ?: '', 'bld_posts_post_id_field' ) . '<p class="description">Leave empty unless the form updates a post.</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_posts_types">Post types</label></th><td><input type="text" class="regular-text" id="bld_posts_types" name="cfg[post_types]" value="' . esc_attr( implode( ',', $cfg['post_types'] ) ) . '" /><p class="description">Post types the form may update, comma separated.</p></td></tr>';
	echo '<tr><th scope="row">Posts this form creates</th><td><label><input type="checkbox" name="cfg[apply_created]" value="1" ' . checked( $cfg['apply_created'], true, false ) . ' /> Apply to posts this form creates (Post Fields or Advanced Post Creation)</label></td></tr>';
	echo '</tbody></table><h3>Fields to post</h3><table class="widefat striped" style="max-width:900px"><thead><tr><th scope="col">Form field</th><th scope="col">Target</th><th scope="col">Clear if empty</th><th scope="col">Add terms</th></tr></thead><tbody>';
	$rows = $cfg['rows'];
	for ( $i = 0; $i < 3; $i++ ) {
		$rows[] = [ 'field' => '', 'target' => '', 'clear' => false, 'append' => false ];
	}
	if ( isset( $_GET['bld_preset'] ) && 'wpjm' === $_GET['bld_preset'] ) { // phpcs:ignore WordPress.Security.NonceVerification -- fills the screen only; saving checks the nonce.
		foreach ( [ 'post_title', 'post_content', 'meta:_job_location', 'meta:_company_name', 'meta:_application', 'meta:_company_website', 'tax:job_listing_type' ] as $t ) {
			array_unshift( $rows, [ 'field' => '', 'target' => $t, 'clear' => false, 'append' => false ] );
		}
	}
	foreach ( array_values( $rows ) as $i => $row ) {
		printf(
			'<tr><td>%1$s</td><td><label class="screen-reader-text" for="bld_posts_t%2$d">Target</label><input type="text" id="bld_posts_t%2$d" name="rows[%2$d][target]" value="%3$s" list="bld_posts_targets" placeholder="post_title" /></td><td><label><input type="checkbox" name="rows[%2$d][clear]" value="1" %4$s /> <span class="screen-reader-text">Clear if empty</span></label></td><td><label><input type="checkbox" name="rows[%2$d][append]" value="1" %5$s /> <span class="screen-reader-text">Add terms</span></label></td></tr>',
			$select( 'rows[' . $i . '][field]', $row['field'], 'bld_posts_f' . $i ), // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
			(int) $i,
			esc_attr( $row['target'] ),
			checked( $row['clear'], true, false ),
			checked( $row['append'], true, false )
		);
	}
	echo '</tbody></table><datalist id="bld_posts_targets">';
	foreach ( [ 'post_title', 'post_content', 'post_excerpt', 'post_date', 'featured_image', 'tax:category', 'tax:post_tag', 'meta:', 'acf:' ] as $t ) {
		echo '<option value="' . esc_attr( $t ) . '"></option>';
	}
	echo '</datalist><p><a class="button" href="' . esc_url( add_query_arg( 'bld_preset', 'wpjm' ) ) . '">Load WP Job Manager rows</a></p>';
	echo '<h3>Status, schedule and notices</h3><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="bld_posts_status_field">Status field</label></th><td>' . $select( 'cfg[status_field]', $cfg['status_field'] ?: '', 'bld_posts_status_field' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_posts_statuses">Status by value</label></th><td><textarea id="bld_posts_statuses" name="cfg[statuses]" rows="3" cols="40" aria-describedby="bld_posts_statuses_help">' . esc_textarea( (string) ( $raw['statuses'] ?? '' ) ) . '</textarea><p class="description" id="bld_posts_statuses_help">One per line: field value = publish, draft, pending or private.</p></td></tr>';
	echo '<tr><th scope="row"><label for="bld_posts_schedule_field">Schedule from date field</label></th><td>' . $select( 'cfg[schedule_field]', $cfg['schedule_field'] ?: '', 'bld_posts_schedule_field' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row">Comments</th><td><label><input type="checkbox" name="cfg[close_comments]" value="1" ' . checked( $cfg['close_comments'], true, false ) . ' /> Close comments on created posts</label></td></tr>';
	echo '<tr><th scope="row"><label for="bld_posts_notify">Email when published</label></th><td><select id="bld_posts_notify" name="cfg[notify]"><option value="">Nobody</option><option value="author"' . selected( $cfg['notify'], 'author', false ) . '>The post author</option><option value="submitter"' . selected( $cfg['notify'], 'submitter', false ) . '>The person who submitted</option></select> <label for="bld_posts_notify_field">Email field</label> ' . $select( 'cfg[notify_field]', $cfg['notify_field'] ?: '', 'bld_posts_notify_field' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '</tbody></table>';
	submit_button( 'Save Post Mapping' );
	echo '<p><a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">Help</a></p></form>';
	GFFormSettings::page_footer();
}

/** Saves Post Mapping into the form. */
function bld_posts_save() {
	$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked next.
	check_admin_referer( 'bld_posts_save_' . $form_id );
	if ( ! GFCommon::current_user_can_any( BLD_POSTS_CAPABILITY ) ) {
		wp_die( 'You do not have permission to edit post mapping.', 403 );
	}
	$form = GFAPI::get_form( $form_id );
	if ( ! $form ) {
		wp_die( 'That form does not exist.', 404 );
	}
	$cfg  = isset( $_POST['cfg'] ) && is_array( $_POST['cfg'] ) ? wp_unslash( $_POST['cfg'] ) : [];
	$rows = [];
	foreach ( isset( $_POST['rows'] ) && is_array( $_POST['rows'] ) ? wp_unslash( $_POST['rows'] ) : [] as $row ) {
		$rows[] = [ 'field' => absint( $row['field'] ?? 0 ), 'target' => sanitize_text_field( (string) ( $row['target'] ?? '' ) ), 'clear' => ! empty( $row['clear'] ), 'append' => ! empty( $row['append'] ) ];
	}
	$form['bld_posts'] = [
		'post_id_field'  => absint( $cfg['post_id_field'] ?? 0 ),
		'post_types'     => sanitize_text_field( (string) ( $cfg['post_types'] ?? 'post' ) ),
		'apply_created'  => ! empty( $cfg['apply_created'] ),
		'rows'           => $rows,
		'status_field'   => absint( $cfg['status_field'] ?? 0 ),
		'statuses'       => sanitize_textarea_field( (string) ( $cfg['statuses'] ?? '' ) ),
		'schedule_field' => absint( $cfg['schedule_field'] ?? 0 ),
		'close_comments' => ! empty( $cfg['close_comments'] ),
		'notify'         => sanitize_key( (string) ( $cfg['notify'] ?? '' ) ),
		'notify_field'   => absint( $cfg['notify_field'] ?? 0 ),
	];
	$form['bld_posts']['rows'] = bld_posts_config( $form )['rows'];
	GFAPI::update_form( $form );
	wp_safe_redirect( admin_url( 'admin.php?page=gf_edit_forms&view=settings&subview=bld_posts&id=' . $form_id . '&bld_saved=1' ) );
	exit;
}

/** The post the current person may update for a form, or null. */
function bld_posts_target( $raw, $cfg ) {
	$post_id = is_scalar( $raw ) && preg_match( '/^\s*\d+\s*$/', (string) $raw ) ? absint( $raw ) : 0;
	$post    = $post_id ? get_post( $post_id ) : null;
	if ( ! $post || 'trash' === $post->post_status || ! in_array( $post->post_type, $cfg['post_types'], true ) ) {
		return null;
	}
	return current_user_can( 'edit_post', $post->ID ) ? $post : null;
}

/**
 * Update mode: refuses a post the person may not edit, with an error on the post ID field.
 *
 * @param mixed $result Validation result.
 * @return mixed
 */
function bld_posts_validate( $result ) {
	$cfg = is_array( $result ) && ! empty( $result['form'] ) ? bld_posts_config( $result['form'] ) : null;
	if ( ! $cfg || ! $cfg['post_id_field'] || ! GFFormDisplay::is_last_page( $result['form'] ) || bld_posts_target( rgpost( 'input_' . $cfg['post_id_field'] ), $cfg ) ) {
		return $result;
	}
	foreach ( $result['form']['fields'] as $field ) {
		if ( (int) $field->id === $cfg['post_id_field'] ) {
			$field->failed_validation  = true;
			$field->validation_message = 'This post cannot be updated, or you do not have permission to edit it.';
			$result['is_valid']        = false;
			// A hidden field cannot show the message, so it also goes at the top of the form.
			add_filter( 'gform_validation_message_' . $result['form']['id'], static fn( $message ) => $message . '<p class="bld-posts-error">This post cannot be updated, or you do not have permission to edit it.</p>' );
		}
	}
	return $result;
}

/**
 * Writes the mapped rows to a post.
 *
 * @param int   $post_id Post ID.
 * @param array $form    Form.
 * @param array $entry   Entry.
 * @param array $postarr Core post fields already decided (status, dates).
 * @return string[] What changed, for the entry note.
 */
function bld_posts_apply( $post_id, $form, $entry, $postarr = [] ) {
	$cfg     = bld_posts_config( $form );
	$rows    = (array) apply_filters( 'bld_posts_mapping', $cfg['rows'], $form, $entry );
	$done    = [];
	$taxes   = [];
	$postarr = array_merge( [ 'ID' => (int) $post_id ], $postarr );
	foreach ( $rows as $row ) {
		$field = GFAPI::get_field( $form, absint( $row['field'] ?? 0 ) );
		if ( ! $field ) {
			continue;
		}
		$value  = (string) $field->get_value_export( $entry, (string) $field->id, true );
		$raw    = rgar( $entry, (string) $field->id );
		$empty  = '' === trim( $value );
		$target = (string) ( $row['target'] ?? '' );
		if ( $empty && empty( $row['clear'] ) ) {
			continue;
		}
		if ( in_array( $target, [ 'post_title', 'post_content', 'post_excerpt' ], true ) ) {
			$postarr[ $target ] = $value;
		} elseif ( 'post_date' === $target ) {
			$time = $empty ? false : strtotime( is_scalar( $raw ) ? (string) $raw : '' );
			if ( ! $time ) {
				continue;
			}
			$postarr['post_date']     = gmdate( 'Y-m-d H:i:s', $time );
			$postarr['post_date_gmt'] = get_gmt_from_date( $postarr['post_date'] );
			$postarr['edit_date']     = true;
		} elseif ( 'featured_image' === $target ) {
			$ids = bld_posts_attachments( $field, $raw, $form, $post_id );
			if ( $ids ) {
				set_post_thumbnail( $post_id, $ids[0] );
			} elseif ( $empty ) {
				delete_post_thumbnail( $post_id );
			} else {
				continue;
			}
		} elseif ( str_starts_with( $target, 'tax:' ) && taxonomy_exists( substr( $target, 4 ) ) ) {
			// Rows for the same taxonomy are gathered and saved once, so two fields can feed one taxonomy.
			$tax           = substr( $target, 4 );
			$taxes[ $tax ] = $taxes[ $tax ] ?? [ 'ids' => [], 'append' => true ];
			$taxes[ $tax ]['append'] = $taxes[ $tax ]['append'] && ! empty( $row['append'] );
			foreach ( bld_posts_list( $field, $entry ) as $t ) {
				$term = ctype_digit( $t ) ? get_term( (int) $t, $tax ) : ( get_term_by( 'slug', sanitize_title( $t ), $tax ) ?: get_term_by( 'name', $t, $tax ) );
				if ( $term instanceof WP_Term ) {
					$taxes[ $tax ]['ids'][] = (int) $term->term_id;
				}
			}
		} elseif ( str_starts_with( $target, 'meta:' ) ) {
			$key = substr( $target, 5 );
			if ( '' === $key || ( is_protected_meta( $key, 'post' ) && ! in_array( $key, (array) BLD_POSTS_PRIVATE_META, true ) ) ) {
				continue;
			}
			$empty ? delete_post_meta( $post_id, $key ) : update_post_meta( $post_id, $key, wp_slash( $value ) );
		} elseif ( str_starts_with( $target, 'acf:' ) && function_exists( 'update_field' ) ) {
			bld_posts_acf( substr( $target, 4 ), $field, $entry, $form, $value, $post_id );
		} else {
			continue;
		}
		$done[] = $target;
	}
	foreach ( $taxes as $tax => $set ) {
		wp_set_object_terms( $post_id, array_values( array_unique( $set['ids'] ) ), $tax, $set['append'] );
	}
	$postarr = (array) apply_filters( 'bld_posts_before_update', $postarr, (int) $post_id, $form, $entry );
	if ( count( $postarr ) > 1 ) {
		$saved = wp_update_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $saved ) ) {
			$done[] = 'error: ' . $saved->get_error_message();
		}
	}
	return $done;
}

/**
 * Attachment IDs for a File Upload or Post Image field. Only files in this form's upload folder
 * count, so a typed address cannot turn someone else's file into an attachment.
 */
function bld_posts_attachments( $field, $raw, $form, $post_id ) {
	if ( ! is_object( $field ) || ! in_array( $field->get_input_type(), [ 'fileupload', 'post_image' ], true ) || ! is_string( $raw ) || '' === $raw ) {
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

/** A field's chosen values as a list: checkbox inputs one by one, otherwise comma separated. */
function bld_posts_list( $field, $entry ) {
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

/** Writes an ACF field according to its type. */
function bld_posts_acf( $selector, $field, $entry, $form, $value, $post_id ) {
	$raw = rgar( $entry, (string) $field->id );
	$acf = function_exists( 'acf_get_field' ) ? acf_get_field( $selector ) : null;
	if ( ! is_array( $acf ) ) {
		return;
	}
	switch ( $acf['type'] ) {
		case 'repeater':
			// A List field stores rows serialized. Never build objects from an entry value.
			$list = is_array( $raw ) ? $raw : ( is_serialized( (string) $raw ) ? unserialize( trim( (string) $raw ), [ 'allowed_classes' => false ] ) : $raw ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			$subs = wp_list_pluck( (array) ( $acf['sub_fields'] ?? [] ), 'key' );
			$rows = [];
			foreach ( is_array( $list ) ? $list : [] as $item ) {
				$cells = array_values( is_array( $item ) ? $item : [ $item ] );
				$row   = [];
				foreach ( $subs as $i => $key ) {
					$row[ $key ] = sanitize_text_field( (string) ( $cells[ $i ] ?? '' ) );
				}
				$rows[] = $row;
			}
			update_field( $acf['key'], $rows, $post_id );
			return;
		case 'gallery':
			update_field( $acf['key'], bld_posts_attachments( $field, $raw, $form, $post_id ), $post_id );
			return;
		case 'image':
		case 'file':
			$ids = bld_posts_attachments( $field, $raw, $form, $post_id );
			update_field( $acf['key'], $ids ? $ids[0] : '', $post_id );
			return;
		case 'true_false':
			// A consent field exports "Not Checked" when unticked, so read its checkbox input instead.
			if ( 'consent' === $field->get_input_type() ) {
				$on = '' !== (string) rgar( $entry, $field->id . '.1' );
			} elseif ( 'checkbox' === $field->get_input_type() ) {
				$on = [] !== bld_posts_list( $field, $entry );
			} else {
				$on = in_array( strtolower( trim( $value ) ), [ '1', 'yes', 'true', 'on', 'checked' ], true );
			}
			update_field( $acf['key'], $on ? 1 : 0, $post_id );
			return;
		case 'checkbox':
			update_field( $acf['key'], bld_posts_list( $field, $entry ), $post_id );
			return;
		case 'date_picker':
			$time = strtotime( (string) $raw );
			update_field( $acf['key'], $time ? gmdate( 'Ymd', $time ) : '', $post_id );
			return;
	}
	update_field( $acf['key'], $value, $post_id );
}

/** Status, schedule and comments decided from the entry. */
function bld_posts_decide( $cfg, $form, $entry ) {
	$out = [];
	if ( $cfg['status_field'] ) {
		$value = trim( (string) rgar( $entry, (string) $cfg['status_field'] ) );
		$value = trim( explode( '|', $value )[0] );
		if ( isset( $cfg['statuses'][ $value ] ) ) {
			$out['post_status'] = $cfg['statuses'][ $value ];
		}
	}
	if ( $cfg['schedule_field'] ) {
		$time = strtotime( (string) rgar( $entry, (string) $cfg['schedule_field'] ) . ' 00:00:00 ' . wp_timezone_string() );
		if ( $time && $time > time() && ( $out['post_status'] ?? 'publish' ) === 'publish' ) {
			$out['post_status']   = 'future';
			$out['post_date']     = wp_date( 'Y-m-d H:i:s', $time );
			$out['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $time );
			$out['edit_date']     = true;
		}
	}
	return $out;
}

/**
 * Posts that Gravity Forms or Advanced Post Creation create: status, schedule, comments.
 *
 * @param mixed $post  Post data.
 * @param mixed $form  Form.
 * @param mixed $entry Entry.
 * @return mixed
 */
function bld_posts_created_data( $post, $form, $entry ) {
	$cfg = is_array( $post ) ? bld_posts_config( $form ) : null;
	if ( ! $cfg || ! $cfg['apply_created'] ) {
		return $post;
	}
	$post = array_merge( $post, bld_posts_decide( $cfg, $form, $entry ) );
	if ( $cfg['close_comments'] ) {
		$post['comment_status'] = 'closed';
	}
	return $post;
}

/** After a post is created: the mapped rows, the link to the entry, and a note. */
function bld_posts_finish_created( $post_id, $form, $entry ) {
	$cfg = bld_posts_config( $form );
	if ( ! $cfg['apply_created'] || ! is_array( $entry ) || ! get_post( $post_id ) ) {
		return;
	}
	update_post_meta( $post_id, '_bld_posts_entry', (int) $entry['id'] );
	$done = bld_posts_apply( $post_id, $form, $entry );
	GFAPI::add_note( $entry['id'], 0, 'Post Mapping', 'Post ' . (int) $post_id . ' finished: ' . ( $done ? implode( ', ', $done ) : 'no mapped fields' ) . '.', 'bld_posts', 'success' );
	// A post published at creation went live before it was linked to the entry.
	if ( 'publish' === get_post_status( $post_id ) ) {
		bld_posts_announce( get_post( $post_id ) );
	}
}

/**
 * Update mode: writes the mapping to the post named in the entry.
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return void
 */
function bld_posts_after_submission( $entry, $form ) {
	$cfg = is_array( $form ) ? bld_posts_config( $form ) : null;
	if ( ! $cfg || ! $cfg['post_id_field'] || ! is_array( $entry ) || 'spam' === rgar( $entry, 'status' ) ) {
		return;
	}
	// Checked again: permissions can change between validation and saving.
	$post = bld_posts_target( rgar( $entry, (string) $cfg['post_id_field'] ), $cfg );
	if ( ! $post ) {
		return;
	}
	$done = bld_posts_apply( $post->ID, $form, $entry );
	GFAPI::add_note( $entry['id'], 0, 'Post Mapping', 'Updated post ' . $post->ID . ': ' . ( $done ? implode( ', ', $done ) : 'no mapped fields' ) . '.', 'bld_posts', 'success' );
}

/** A created post going live later (a pending post approved, a scheduled post reaching its date). */
function bld_posts_notify( $new, $old, $post ) {
	if ( 'publish' === $new && 'publish' !== $old && $post instanceof WP_Post ) {
		bld_posts_announce( $post );
	}
}

/** One email per created post when it is published. */
function bld_posts_announce( $post ) {
	global $wpdb;
	if ( ! $post instanceof WP_Post ) {
		return;
	}
	$entry_id = (int) get_post_meta( $post->ID, '_bld_posts_entry', true );
	$entry    = $entry_id ? GFAPI::get_entry( $entry_id ) : null;
	if ( ! is_array( $entry ) ) {
		return;
	}
	$cfg = bld_posts_config( GFAPI::get_form( (int) $entry['form_id'] ) );
	$to  = 'author' === $cfg['notify'] ? (string) get_the_author_meta( 'user_email', $post->post_author ) : ( 'submitter' === $cfg['notify'] ? sanitize_email( (string) rgar( $entry, (string) $cfg['notify_field'] ) ) : '' );
	if ( ! is_email( $to ) ) {
		return;
	}
	// Flag under a database lock, read fresh, so two requests cannot both send.
	$lock = 'bld_posts_n' . $post->ID;
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
		return;
	}
	$sent = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_bld_posts_notified' LIMIT 1", $post->ID ) );
	if ( ! $sent ) {
		add_post_meta( $post->ID, '_bld_posts_notified', time() );
	}
	$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	if ( ! $sent ) {
		wp_mail( $to, 'Published: ' . wp_strip_all_tags( get_the_title( $post ) ), 'Your post is now live: ' . get_permalink( $post ) );
	}
}
