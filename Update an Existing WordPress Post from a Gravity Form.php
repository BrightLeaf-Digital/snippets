<?php
/**
 * Update an Existing WordPress Post from a Gravity Form
 *
 * @wordpress
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Let a form update a post that already exists: its title, content, excerpt and custom fields,
 * but only for people allowed to edit that post.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - A field on the form that holds the ID of the post to update, for example a Hidden field
 *   filled from the page, or a Drop Down of posts.
 *
 * CONFIGURATION:
 * - `BLD_POSTSLITE_1_FORM_ID`: the form that updates posts.
 * - `BLD_POSTSLITE_1_POST_ID_FIELD`: the field that holds the post ID.
 * - `BLD_POSTSLITE_1_MAP`: post part mapped to field ID, for example
 *   `[ 'post_title' => 1, 'post_content' => 2, 'post_excerpt' => 3, 'meta:price' => 4 ]`.
 *   Post parts: `post_title`, `post_content`, `post_excerpt`, and `meta:` plus a custom field key.
 * - `BLD_POSTSLITE_1_CLEAR_IF_EMPTY`: true lets an empty field clear its post part. False keeps
 *   the post's current value when the field is left empty.
 * - `BLD_POSTSLITE_1_POST_TYPES`: post types the form may update, comma separated.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Pre-fill the form from the post if you like, then submit it. The post changes after the
 *   entry is saved, and the entry gets a note saying which post was updated.
 *
 * FEATURES:
 * - Checks that the person submitting may edit that exact post. If not, the form shows an error
 *   on the post ID field instead of failing quietly.
 * - Keeps the post's date, author and status. Only the mapped parts change.
 * - Content is filtered the same way as in the post editor for people who may not post raw HTML.
 *
 * NOTES:
 * - Visitors who are not signed in cannot edit posts, so they always get the error.
 * - Custom field keys that start with an underscore are WordPress's own and are never written.
 * - Part of the Create and Update WordPress Posts and ACF Fields suite. When the suite is
 *   installed with its post update module on, this snippet stands down. The suite adds a mapping
 *   screen, ACF fields, taxonomies, featured images, status and scheduling.
 */

// === BEGIN CONFIG ===
/**
 * The form that updates posts.
 *
 * @config gf_form Form that updates an existing post
 */
const BLD_POSTSLITE_1_FORM_ID = 0;

/**
 * The field that holds the post ID.
 *
 * @config gf_field:BLD_POSTSLITE_1_FORM_ID Field holding the ID of the post to update
 */
const BLD_POSTSLITE_1_POST_ID_FIELD = 0;

/**
 * Post part mapped to field ID.
 *
 * @config array Post part (post_title, post_content, post_excerpt, meta:key) mapped to a field ID
 */
const BLD_POSTSLITE_1_MAP = [];

/**
 * Empty fields clear their post part.
 *
 * @config bool Let an empty field clear the post value
 */
const BLD_POSTSLITE_1_CLEAR_IF_EMPTY = false;

/**
 * Post types the form may update.
 *
 * @config string Post types the form may update, comma separated
 */
const BLD_POSTSLITE_1_POST_TYPES = 'post';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_POSTS_ACTIVE' ) && function_exists( 'bld_posts_module_enabled' ) && bld_posts_module_enabled( 'update_post' ) ) {
			return;
		}
		$form_id = absint( BLD_POSTSLITE_1_FORM_ID );
		if ( ! $form_id || ! absint( BLD_POSTSLITE_1_POST_ID_FIELD ) || ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gform_validation_' . $form_id, 'bld_postslite_1_validate', 10, 1 );
		add_action( 'gform_after_submission_' . $form_id, 'bld_postslite_1_update', 10, 2 );
	},
	1
);

/**
 * The post the current person may update, or null.
 *
 * @param mixed $raw Post ID as submitted.
 * @return WP_Post|null
 */
function bld_postslite_1_target( $raw ) {
	$post_id = is_scalar( $raw ) && preg_match( '/^\s*\d+\s*$/', (string) $raw ) ? absint( $raw ) : 0;
	$post    = $post_id ? get_post( $post_id ) : null;
	$types   = array_filter( array_map( 'trim', explode( ',', (string) BLD_POSTSLITE_1_POST_TYPES ) ) );
	if ( ! $post || 'trash' === $post->post_status || ! in_array( $post->post_type, $types, true ) ) {
		return null;
	}
	return current_user_can( 'edit_post', $post->ID ) ? $post : null;
}

/**
 * Refuses the submission when the post cannot be updated by this person.
 *
 * @param mixed $result Validation result.
 * @return mixed
 */
function bld_postslite_1_validate( $result ) {
	// Earlier pages of a multi-page form are left alone; the check runs on the final submit.
	if ( ! is_array( $result ) || empty( $result['form'] ) || ! GFFormDisplay::is_last_page( $result['form'] ) ) {
		return $result;
	}
	$field_id = absint( BLD_POSTSLITE_1_POST_ID_FIELD );
	if ( bld_postslite_1_target( rgpost( 'input_' . $field_id ) ) ) {
		return $result;
	}
	foreach ( $result['form']['fields'] as $field ) {
		if ( (int) $field->id === $field_id ) {
			$field->failed_validation  = true;
			$field->validation_message = 'This post cannot be updated, or you do not have permission to edit it.';
			$result['is_valid']        = false;
			// A hidden field cannot show the message, so it goes at the top of the form.
			add_filter( 'gform_validation_message_' . $result['form']['id'], static fn( $message ) => $message . '<p class="bld-postslite-1-error">This post cannot be updated, or you do not have permission to edit it.</p>' );
		}
	}
	return $result;
}

/**
 * Writes the mapped fields to the post.
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return void
 */
function bld_postslite_1_update( $entry, $form ) {
	if ( ! is_array( $entry ) || ! is_array( $form ) || 'spam' === rgar( $entry, 'status' ) ) {
		return;
	}
	// Checked again: the entry is what was saved, and permissions can change between the two hooks.
	$post = bld_postslite_1_target( rgar( $entry, (string) absint( BLD_POSTSLITE_1_POST_ID_FIELD ) ) );
	if ( ! $post ) {
		return;
	}
	$args = [ 'ID' => $post->ID ];
	$meta = [];
	foreach ( (array) BLD_POSTSLITE_1_MAP as $part => $field_id ) {
		$field = GFAPI::get_field( $form, absint( $field_id ) );
		if ( ! $field ) {
			continue;
		}
		$value = (string) $field->get_value_export( $entry, (string) $field->id, true );
		if ( '' === trim( $value ) && ! BLD_POSTSLITE_1_CLEAR_IF_EMPTY ) {
			continue;
		}
		$part = (string) $part;
		if ( in_array( $part, [ 'post_title', 'post_content', 'post_excerpt' ], true ) ) {
			$args[ $part ] = $value;
		} elseif ( 0 === strpos( $part, 'meta:' ) && '' !== substr( $part, 5 ) && ! is_protected_meta( substr( $part, 5 ), 'post' ) ) {
			$meta[ substr( $part, 5 ) ] = $value;
		}
	}
	if ( count( $args ) > 1 ) {
		// wp_update_post expects slashed data.
		$saved = wp_update_post( wp_slash( $args ), true );
		if ( is_wp_error( $saved ) ) {
			GFAPI::add_note( $entry['id'], 0, 'Post update', 'Post ' . $post->ID . ' was not updated: ' . $saved->get_error_message(), 'bld_postslite_1', 'error' );
			return;
		}
	}
	foreach ( $meta as $key => $value ) {
		if ( '' === $value ) {
			delete_post_meta( $post->ID, $key );
		} else {
			update_post_meta( $post->ID, $key, wp_slash( $value ) );
		}
	}
	GFAPI::add_note( $entry['id'], 0, 'Post update', 'Updated post ' . $post->ID . ' (' . get_the_title( $post->ID ) . ').', 'bld_postslite_1', 'success' );
}
