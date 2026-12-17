<?php
/**
 * Set Post Status from a Field Value in Gravity Forms
 *
 * @wordpress
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Choose whether the post a form creates is published, saved as a draft, sent for review or
 * kept private, based on what was picked in a field.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - The form creates a post with Gravity Forms Post Fields, or with an Advanced Post Creation
 *   feed.
 *
 * CONFIGURATION:
 * - `BLD_POSTSLITE_2_FORM_ID`: the form that creates the post.
 * - `BLD_POSTSLITE_2_FIELD_ID`: the field whose value picks the status, usually a Radio Buttons
 *   or Drop Down field.
 * - `BLD_POSTSLITE_2_STATUSES`: field value mapped to post status, for example
 *   `[ 'Publish now' => 'publish', 'Save for later' => 'draft' ]`. Statuses: `publish`,
 *   `draft`, `pending` and `private`.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Add a field with the choices you listed. The post gets the matching status. A value that
 *   is not listed leaves the status set on the form or feed.
 *
 * FEATURES:
 * - Works with Post Fields and with Advanced Post Creation feeds.
 * - Only the statuses you list can be chosen, whatever is sent with the form.
 *
 * NOTES:
 * - Anyone who can submit the form can pick any status you list, including publish.
 * - Advanced Post Creation saves the post once with the feed's status before this snippet sets
 *   the chosen one. Set the feed's status to Draft so the post is never public by mistake.
 * - Part of the Create and Update WordPress Posts and ACF Fields suite. When the suite is
 *   installed with its status module on, this snippet stands down. The suite adds scheduling
 *   from a date field, author notices on publish and a mapping screen.
 */

// === BEGIN CONFIG ===
/**
 * The form that creates the post.
 *
 * @config gf_form Form that creates the post
 */
const BLD_POSTSLITE_2_FORM_ID = 0;

/**
 * The field that picks the status.
 *
 * @config gf_field:BLD_POSTSLITE_2_FORM_ID Field whose value picks the post status
 */
const BLD_POSTSLITE_2_FIELD_ID = 0;

/**
 * Field value mapped to post status.
 *
 * @config array Field value mapped to publish, draft, pending or private
 */
const BLD_POSTSLITE_2_STATUSES = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_POSTS_ACTIVE' ) && function_exists( 'bld_posts_module_enabled' ) && bld_posts_module_enabled( 'post_status' ) ) {
			return;
		}
		$form_id = absint( BLD_POSTSLITE_2_FORM_ID );
		if ( ! $form_id || ! absint( BLD_POSTSLITE_2_FIELD_ID ) ) {
			return;
		}
		// Post Fields: before the post is saved.
		add_filter( 'gform_post_data_' . $form_id, 'bld_postslite_2_post_data', 10, 3 );
		// Advanced Post Creation: before the full post is saved.
		add_filter( 'gform_advancedpostcreation_post_' . $form_id, 'bld_postslite_2_apc_post', 10, 4 );
	},
	1
);

/**
 * The status picked in the entry, or null to keep the form's own.
 *
 * @param mixed $entry Entry.
 * @return string|null
 */
function bld_postslite_2_status( $entry ) {
	if ( ! is_array( $entry ) ) {
		return null;
	}
	$value = trim( (string) rgar( $entry, (string) absint( BLD_POSTSLITE_2_FIELD_ID ) ) );
	// Product option fields store "Choice|price"; the choice is what counts.
	$candidates = array_unique( [ $value, trim( explode( '|', $value )[0] ) ] );
	foreach ( (array) BLD_POSTSLITE_2_STATUSES as $choice => $status ) {
		if ( '' !== $value && in_array( (string) $choice, $candidates, true ) && in_array( $status, [ 'publish', 'draft', 'pending', 'private' ], true ) ) {
			return $status;
		}
	}
	return null;
}

/**
 * Sets the status of a post made with Post Fields.
 *
 * @param mixed $post_data Post data.
 * @param mixed $form      Form.
 * @param mixed $entry     Entry.
 * @return mixed
 */
function bld_postslite_2_post_data( $post_data, $form, $entry ) {
	$status = bld_postslite_2_status( $entry );
	if ( is_array( $post_data ) && $status ) {
		$post_data['post_status'] = $status;
	}
	return $post_data;
}

/**
 * Sets the status of a post made by an Advanced Post Creation feed.
 *
 * @param mixed $post  Post array.
 * @param mixed $feed  Feed.
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_postslite_2_apc_post( $post, $feed, $entry, $form ) {
	$status = bld_postslite_2_status( $entry );
	if ( is_array( $post ) && $status ) {
		$post['post_status'] = $status;
	}
	return $post;
}
