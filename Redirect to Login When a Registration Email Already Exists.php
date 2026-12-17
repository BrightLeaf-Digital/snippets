<?php
/**
 * Redirect to Login When a Registration Email Already Exists
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * When someone fills in a registration form with an email address that already has an account,
 * send them to the login page (and back to the form afterwards) instead of showing "This email
 * address is already registered".
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Forms User Registration Add-On 5.0 or later, with a feed that creates users.
 *
 * CONFIGURATION:
 * - `BLD_URLITE_1_FORMS`: the form IDs to handle, for example `[ 3, 7 ]`. Empty: every form whose
 *   User Registration feed creates users.
 * - `BLD_URLITE_1_MESSAGE`: the note shown on the login page.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Register on form 3 with an address that has an account: nothing is saved, and the browser
 *   goes to the login page with the note. After logging in, the visitor returns to the form.
 *
 * FEATURES:
 * - Nothing is saved for that submission and no account is created or changed.
 * - The note names no account details.
 * - Addresses that are still waiting for activation keep User Registration's own message.
 *
 * FILTERS:
 * - `bld_urlite_1_login_url` ( string $url, array $form ): where to send the visitor.
 *
 * NOTES:
 * - Part of User Registration Helpers for Gravity Forms, which can also skip registration or
 *   update the account once the visitor proves the email is theirs. It stands down while that
 *   suite runs its "existing" module.
 * - On a multisite network, users who belong to another site keep the usual error.
 */

// === BEGIN CONFIG ===
/**
 * Forms.
 *
 * @config gf_form[] Forms to handle; none checked for every form with a user-creating feed
 */
const BLD_URLITE_1_FORMS = [];

/**
 * Login page note.
 *
 * @config string Note shown on the login page
 */
const BLD_URLITE_1_MESSAGE = 'That email address already has an account. Log in to continue, or reset your password if you forgot it.';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! function_exists( 'gf_user_registration' ) || ( defined( 'BLD_UR_ACTIVE' ) && function_exists( 'bld_ur_module_enabled' ) && bld_ur_module_enabled( 'existing' ) ) ) {
			return; // The suite runs this module, or User Registration is not active.
		}
		add_filter( 'gform_validation', 'bld_urlite_1_validate', 20 );
		add_filter( 'gform_abort_submission_with_confirmation', 'bld_urlite_1_abort', 10, 2 );
		add_filter( 'gform_confirmation', 'bld_urlite_1_confirmation', 20, 2 );
		add_filter( 'login_message', 'bld_urlite_1_login_message' );
	},
	1
);

/** The form ID this request sends to login, or 0. */
function &bld_urlite_1_flag() {
	static $flag = 0;
	return $flag;
}

/**
 * Clears User Registration's "already registered" error and marks the submission
 * (gform_validation, after User Registration).
 *
 * @param mixed $result Validation result.
 * @return mixed
 */
function bld_urlite_1_validate( $result ) {
	$flag = &bld_urlite_1_flag();
	$flag = 0;
	$form = is_array( $result ) ? ( $result['form'] ?? null ) : null;
	if ( ! is_array( $form ) || ( BLD_URLITE_1_FORMS && ! in_array( (int) $form['id'], array_map( 'intval', (array) BLD_URLITE_1_FORMS ), true ) ) ) {
		return $result;
	}
	$target = rgpost( 'gform_target_page_number_' . (int) $form['id'] );
	if ( null !== $target && '' !== $target && '0' !== (string) $target ) {
		return $result;
	}
	$addon = gf_user_registration();
	$entry = GFFormsModel::get_current_lead();
	$feed  = $entry ? $addon->get_filtered_single_submission_feed( $entry, $form ) : null;
	if ( ! $feed || $addon->is_update_feed( $feed ) ) {
		return $result;
	}
	$email = trim( (string) $addon->get_meta_value( 'email', $feed, $form, $entry ) );
	$user  = is_email( $email ) ? get_user_by( 'email', $email ) : false;
	if ( ! $user || $addon->pending_activation_exists( 'user_email', $email ) ) {
		return $result;
	}
	if ( is_multisite() ) {
		foreach ( array_keys( get_blogs_of_user( $user->ID ) ) as $blog_id ) {
			if ( (int) $blog_id !== get_current_blog_id() ) {
				return $result;
			}
		}
	}
	$clear    = [ (string) rgars( $feed, 'meta/email' ) ];
	$username = trim( (string) $addon->get_meta_value( 'username', $feed, $form, $entry ) );
	if ( '' !== $username && (int) username_exists( $username ) === (int) $user->ID ) {
		$clear[] = (string) rgars( $feed, 'meta/username' );
	}
	$failed  = [];
	$cleared = [];
	foreach ( $form['fields'] as $field ) {
		if ( empty( $field->failed_validation ) ) {
			continue;
		}
		$failed[] = (string) $field->id;
		if ( in_array( (string) $field->id, $clear, true ) ) {
			$field->failed_validation  = false;
			$field->validation_message = '';
			$cleared[]                 = (string) $field->id;
		}
	}
	if ( $cleared && ! array_diff( $failed, $cleared ) ) {
		$result['is_valid'] = true; // Only the errors cleared above had failed.
		$flag               = (int) $form['id'];
	}
	$result['form'] = $form;
	return $result;
}

/**
 * Saves nothing for a marked submission (gform_abort_submission_with_confirmation).
 *
 * @param mixed $abort Abort.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_urlite_1_abort( $abort, $form ) {
	return bld_urlite_1_flag() && (int) rgar( (array) $form, 'id' ) === bld_urlite_1_flag() ? true : $abort;
}

/**
 * Sends a marked submission to the login page (gform_confirmation).
 *
 * @param mixed $confirmation Confirmation.
 * @param mixed $form         Form.
 * @return mixed
 */
function bld_urlite_1_confirmation( $confirmation, $form ) {
	if ( ! bld_urlite_1_flag() || (int) rgar( (array) $form, 'id' ) !== bld_urlite_1_flag() ) {
		return $confirmation;
	}
	// The form page: the raw referer, as wp_get_referer() drops it when the form posts to its own page.
	$back = wp_validate_redirect( (string) ( wp_get_raw_referer() ?: home_url( add_query_arg( [] ) ) ), home_url( '/' ) );
	$url  = add_query_arg( 'bld_urlite_1', '1', wp_login_url( $back ) );
	return [ 'redirect' => (string) apply_filters( 'bld_urlite_1_login_url', $url, $form ) ];
}

/**
 * The note on the login page (login_message).
 *
 * @param mixed $message Message (filter value).
 * @return mixed
 */
function bld_urlite_1_login_message( $message ) {
	// phpcs:ignore WordPress.Security.NonceVerification -- a fixed notice, nothing is changed.
	if ( isset( $_GET['bld_urlite_1'] ) ) {
		$message .= '<p class="message">' . esc_html( BLD_URLITE_1_MESSAGE ) . '</p>';
	}
	return $message;
}
