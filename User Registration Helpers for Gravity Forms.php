<?php
/**
 * User Registration Helpers for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_ur_settings
 * @cleanup-on delete
 *
 * GOAL:
 * Make registration forms forgiving and safe: decide what happens when someone registers with an
 * email that already has an account (show the error, skip registration, send them to log in, or
 * update their account once they prove the email is theirs), let a field choose the new user's
 * role from an allow-list, use your own activation page, hold other feeds until the account
 * exists, give users a profile picture from an upload, and clean up a deleted user's entries.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Forms User Registration Add-On 5.0 or later.
 *
 * CONFIGURATION:
 * - `BLD_UR_CAPABILITY`: who can open Forms > User Registration Helpers. Default
 *   'gravityforms_edit_forms'.
 * - `BLD_UR_LINK_HOURS`: how long an "update my account" link stays valid. Default 48.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and survive
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Forms > User Registration Helpers lists every User Registration feed. For each one choose:
 *   - When the email already has an account (create feeds): show the usual error, skip
 *     registration (the entry is saved, no account is created or changed), send the visitor to
 *     the login page, or update that account. An update happens only when the visitor is signed
 *     in as that account, or after they click a single-use link emailed to the address.
 *   - Role field: the ID of a field whose value is a role name. The user gets that role only
 *     when it is on the allow-list on the same screen.
 *   - Picture field: the ID of a File Upload field; the image becomes the user's profile picture.
 *   - Activation page: a page holding [bld_ur_activation]. {activation_url} in notifications and
 *     the activation email then point to it.
 *   - Hold other feeds: other add-ons' feeds (mailing lists, CRMs) wait until the account exists.
 * - Cleanup when a user is deleted (off by default): delete their entries, or only the files
 *   they uploaded. Nothing is deleted when their content is given to another user.
 *
 * FEATURES:
 * - Existing email (existing): no account details appear in any message; the login page only
 *   says that the address already has an account.
 * - Updates never change the password or the role, never touch users who can manage the site or
 *   other users, and are refused for users who belong to another site of the network.
 * - Update links: random, single use, valid for `BLD_UR_LINK_HOURS` hours, applied only after a
 *   button press (so mail scanners cannot use them), at most one email per address every 10
 *   minutes. The page the link opens lists each detail the update will change, with its current
 *   and new value, before the button is pressed.
 * - Role field (role_field): roles that can manage the site, users, plugins or unfiltered HTML are
 *   never offered, whatever the allow-list says. A value off the list fails validation.
 * - Activation page (activation_page): activation happens when the visitor presses the button.
 * - Hold other feeds (delay_feeds), user cleanup (cleanup), profile pictures (avatar).
 *
 * FILTERS:
 * - `bld_ur_allowed_roles` ( string[] $roles, array $feed ): roles a role field may set.
 * - `bld_ur_confirm_email` ( array $mail, array $entry, WP_User $user ): the update link email
 *   (to, subject, message).
 *
 * NOTES:
 * - Replaces the lite single "Redirect to Login When a Registration Email Already Exists", which
 *   stands down while the "existing" module is on here.
 * - A matching email is not proof that the visitor owns the account, so nothing is updated on a
 *   match alone.
 * - Profile pictures are copied into the Media Library; deleting the snippet removes the users'
 *   picture settings and the entry notes it keeps, not the images.
 */

// === BEGIN CONFIG ===
/**
 * Who can open the screen.
 *
 * @config string Capability needed to open Forms > User Registration Helpers
 */
const BLD_UR_CAPABILITY = 'gravityforms_edit_forms';

/**
 * Link lifetime.
 *
 * @config int Hours an "update my account" link stays valid
 */
const BLD_UR_LINK_HOURS = 48;
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good.
if ( isset( $snippet_id, $reason ) ) {
	global $wpdb;
	delete_metadata( 'user', 0, 'bld_ur_avatar', '', true );
	if ( class_exists( 'GFFormsModel' ) ) {
		$bld_ur_meta = GFFormsModel::get_entry_meta_table_name();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$bld_ur_meta} WHERE meta_key IN (%s, %s, %s, %s, %s)", 'bld_ur_mode', 'bld_ur_user', 'bld_ur_token', 'bld_ur_token_expires', 'bld_ur_registered' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Gravity Forms.
	}
}
// END GOCSM DELETE

if ( ! defined( 'BLD_UR_ACTIVE' ) ) {
	define( 'BLD_UR_ACTIVE', true );
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_action( 'admin_menu', 'bld_ur_menu', 20 );
		add_action( 'admin_post_bld_ur_save', 'bld_ur_save' );
		if ( ! function_exists( 'gf_user_registration' ) ) {
			return;
		}
		add_filter( 'gform_validation', 'bld_ur_validate', 20 );
		add_filter( 'gform_abort_submission_with_confirmation', 'bld_ur_abort', 10, 2 );
		add_filter( 'gform_confirmation', 'bld_ur_confirmation', 20, 2 );
		add_action( 'gform_entry_created', 'bld_ur_entry_created', 10, 2 );
		add_filter( 'gform_disable_registration', 'bld_ur_disable', 10, 3 );
		add_action( 'template_redirect', 'bld_ur_confirm_page' );
		add_filter( 'login_message', 'bld_ur_login_message' );
		add_action( 'gform_user_registered', 'bld_ur_after_user', 20, 3 );
		add_action( 'gform_user_updated', 'bld_ur_after_user', 20, 3 );
		add_filter( 'gform_is_delayed_pre_process_feed', 'bld_ur_delay', 10, 4 );
		add_filter( 'gform_replace_merge_tags', 'bld_ur_activation_tag', 9, 3 );
		add_filter( 'wpmu_signup_user_notification_email', 'bld_ur_activation_email', 20, 4 );
		add_shortcode( 'bld_ur_activation', 'bld_ur_activation_shortcode' );
		add_action( 'delete_user', 'bld_ur_user_deleted', 10, 2 );
		add_filter( 'pre_get_avatar_data', 'bld_ur_avatar_data', 10, 2 );
	},
	1
);

/** Module slugs and names. */
function bld_ur_modules() {
	return [
		'existing'        => 'Existing email: skip, send to login or update',
		'role_field'      => 'Role from a field',
		'activation_page' => 'Own activation page',
		'delay_feeds'     => 'Hold other feeds until the account exists',
		'avatar'          => 'Profile picture from an upload',
		'cleanup'         => 'Clean up when a user is deleted',
	];
}

/** Saved settings with defaults. */
function bld_ur_settings() {
	$saved = get_option( 'bld_ur_settings', [] );
	$saved = is_array( $saved ) ? $saved : [];
	$mods  = [];
	foreach ( array_keys( bld_ur_modules() ) as $slug ) {
		$mods[ $slug ] = isset( $saved['modules'][ $slug ] ) ? ! empty( $saved['modules'][ $slug ] ) : true;
	}
	return [
		'modules' => $mods,
		'feeds'   => is_array( $saved['feeds'] ?? null ) ? $saved['feeds'] : [],
		'roles'   => array_values( (array) ( $saved['roles'] ?? [] ) ),
		'cleanup' => [
			'entries' => ! empty( $saved['cleanup']['entries'] ),
			'files'   => ! empty( $saved['cleanup']['files'] ),
		],
	];
}

/**
 * Whether a module is on (lite singles ask this). All modules start on.
 *
 * @param string $slug Module slug.
 * @return bool
 */
function bld_ur_module_enabled( $slug ) {
	return ! empty( bld_ur_settings()['modules'][ $slug ] );
}

/**
 * One setting of one feed.
 *
 * @param array|int $feed    Feed or feed ID.
 * @param string    $key     existing, role_field, avatar_field, page or delay.
 * @param mixed     $default Default.
 * @return mixed
 */
function bld_ur_feed_setting( $feed, $key, $default = '' ) {
	$id = is_array( $feed ) ? (int) ( $feed['id'] ?? 0 ) : (int) $feed;
	return bld_ur_settings()['feeds'][ $id ][ $key ] ?? $default;
}

/** Capabilities a role-field role must never have. */
function bld_ur_dangerous_caps() {
	return [ 'manage_options', 'promote_users', 'edit_users', 'create_users', 'delete_users', 'remove_users', 'list_users', 'unfiltered_html', 'activate_plugins', 'install_plugins', 'edit_plugins', 'update_core', 'manage_network' ];
}

/**
 * Whether a role, or a user, holds any capability from bld_ur_dangerous_caps().
 *
 * @param string|WP_User $who Role slug or user.
 * @return bool
 */
function bld_ur_is_powerful( $who ) {
	if ( $who instanceof WP_User ) {
		if ( is_multisite() && is_super_admin( $who->ID ) ) {
			return true;
		}
		$caps = $who->allcaps;
	} else {
		$role = get_role( (string) $who );
		$caps = $role ? $role->capabilities : [];
	}
	foreach ( bld_ur_dangerous_caps() as $cap ) {
		if ( ! empty( $caps[ $cap ] ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Roles a role field may set for a feed.
 *
 * @param array $feed Feed.
 * @return string[]
 */
function bld_ur_allowed_roles( $feed ) {
	$roles = (array) apply_filters( 'bld_ur_allowed_roles', bld_ur_settings()['roles'], $feed );
	return array_values( array_filter( array_map( 'strval', $roles ), static fn( $r ) => wp_roles()->is_role( $r ) && ! bld_ur_is_powerful( $r ) ) );
}

/**
 * Whether a user belongs to any other site of the network.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function bld_ur_other_site_member( $user_id ) {
	if ( ! is_multisite() ) {
		return false;
	}
	foreach ( array_keys( get_blogs_of_user( (int) $user_id ) ) as $blog_id ) {
		if ( (int) $blog_id !== get_current_blog_id() ) {
			return true;
		}
	}
	return false;
}

/** What this request decided for an existing email: mode, user, form. */
function &bld_ur_flag() {
	static $flag = [];
	return $flag;
}

/**
 * Handles an email that already has an account, and checks the role field, after User
 * Registration's own checks (gform_validation, priority 20).
 *
 * @param mixed $result Validation result.
 * @return mixed
 */
function bld_ur_validate( $result ) {
	$form = is_array( $result ) ? ( $result['form'] ?? null ) : null;
	if ( ! is_array( $form ) ) {
		return $result;
	}
	$target = rgpost( 'gform_target_page_number_' . (int) $form['id'] );
	if ( null !== $target && '' !== $target && '0' !== (string) $target ) {
		return $result;
	}
	$flag  = &bld_ur_flag();
	$flag  = []; // Decided again for every submission.
	$addon = gf_user_registration();
	$entry = GFFormsModel::get_current_lead();
	$feed  = $entry ? $addon->get_filtered_single_submission_feed( $entry, $form ) : null;
	if ( ! $feed ) {
		return $result;
	}
	$failed_before = [];
	foreach ( $form['fields'] as $field ) {
		if ( ! empty( $field->failed_validation ) ) {
			$failed_before[] = (string) $field->id;
		}
	}
	$cleared    = [];
	$role_error = false;
	$role_field = (string) bld_ur_feed_setting( $feed, 'role_field' );
	if ( '' !== $role_field && bld_ur_module_enabled( 'role_field' ) ) {
		$value = trim( (string) rgar( $entry, $role_field ) );
		if ( '' !== $value && ! in_array( $value, bld_ur_allowed_roles( $feed ), true ) ) {
			foreach ( $form['fields'] as $field ) {
				if ( (string) $field->id === $role_field ) {
					$field->failed_validation  = true;
					$field->validation_message = 'Please choose one of the listed options.';
					$role_error                = true;
				}
			}
		}
	}
	$mode = (string) bld_ur_feed_setting( $feed, 'existing', 'error' );
	if ( 'error' !== $mode && bld_ur_module_enabled( 'existing' ) && ! $addon->is_update_feed( $feed ) ) {
		$email = trim( (string) $addon->get_meta_value( 'email', $feed, $form, $entry ) );
		$user  = is_email( $email ) ? get_user_by( 'email', $email ) : false;
		if ( $user && ! $addon->pending_activation_exists( 'user_email', $email ) && ! bld_ur_other_site_member( $user->ID ) ) {
			if ( 'update' === $mode ) {
				$mode = get_current_user_id() === (int) $user->ID ? 'session' : ( bld_ur_is_powerful( $user ) ? '' : 'link' );
			}
			if ( '' !== $mode ) {
				$username = trim( (string) $addon->get_meta_value( 'username', $feed, $form, $entry ) );
				$clear    = [ (string) rgars( $feed, 'meta/email' ) ];
				$owner    = '' !== $username ? username_exists( $username ) : false;
				if ( $owner && (int) $owner === (int) $user->ID ) {
					$clear[] = (string) rgars( $feed, 'meta/username' ); // The username is the same account's.
				}
				foreach ( $form['fields'] as $field ) {
					if ( in_array( (string) $field->id, $clear, true ) && ! empty( $field->failed_validation ) ) {
						$field->failed_validation  = false;
						$field->validation_message = '';
						$cleared[]                 = (string) $field->id;
					}
				}
				$flag = [
					'mode'  => $mode,
					'user'  => (int) $user->ID,
					'form'  => (int) $form['id'],
					'email' => $email,
				];
			}
		}
	}
	if ( $role_error ) {
		$result['is_valid'] = false;
	} elseif ( empty( $result['is_valid'] ) && $cleared && $failed_before && ! array_diff( $failed_before, $cleared ) ) {
		$result['is_valid'] = true; // Only the errors cleared above had failed; form-level failures stay.
	}
	$result['form'] = $form;
	return $result;
}

/**
 * Stops a "send to login" submission before anything is saved
 * (gform_abort_submission_with_confirmation).
 *
 * @param mixed $abort Abort.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_ur_abort( $abort, $form ) {
	$flag = bld_ur_flag();
	return ( 'login' === ( $flag['mode'] ?? '' ) && (int) rgar( (array) $form, 'id' ) === $flag['form'] ) ? true : $abort;
}

/**
 * Sends a "send to login" submission to the login page (gform_confirmation).
 *
 * @param mixed $confirmation Confirmation.
 * @param mixed $form         Form.
 * @return mixed
 */
function bld_ur_confirmation( $confirmation, $form ) {
	$flag = bld_ur_flag();
	if ( 'login' !== ( $flag['mode'] ?? '' ) || (int) rgar( (array) $form, 'id' ) !== $flag['form'] ) {
		return $confirmation;
	}
	// The form page: the raw referer, as wp_get_referer() drops it when the form posts to its own page.
	$back = wp_validate_redirect( (string) ( wp_get_raw_referer() ?: home_url( add_query_arg( [] ) ) ), home_url( '/' ) );
	return [ 'redirect' => add_query_arg( 'bld_ur_exists', '1', wp_login_url( $back ) ) ];
}

/**
 * Login page note for visitors sent there by an existing email (login_message).
 *
 * @param mixed $message Message (filter value).
 * @return mixed
 */
function bld_ur_login_message( $message ) {
	// phpcs:ignore WordPress.Security.NonceVerification -- a fixed notice, nothing is changed.
	if ( isset( $_GET['bld_ur_exists'] ) ) {
		$message .= '<p class="message">That email address already has an account. Log in to continue, or reset your password if you forgot it.</p>';
	}
	return $message;
}

/**
 * Records the decision on the entry and, for an update by link, emails the link
 * (gform_entry_created).
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return void
 */
function bld_ur_entry_created( $entry, $form ) {
	$flag = bld_ur_flag();
	if ( empty( $flag['mode'] ) || (int) rgar( (array) $form, 'id' ) !== $flag['form'] || ! is_array( $entry ) ) {
		return;
	}
	$entry_id = (int) $entry['id'];
	gform_update_meta( $entry_id, 'bld_ur_mode', $flag['mode'] );
	gform_update_meta( $entry_id, 'bld_ur_user', $flag['user'] );
	if ( 'link' !== $flag['mode'] ) {
		return;
	}
	$throttle = 'bld_ur_mail_' . md5( strtolower( $flag['email'] ) );
	if ( get_transient( $throttle ) ) {
		GFAPI::add_note( $entry_id, 0, 'User Registration Helpers', 'No update link sent: one was sent to this address in the last 10 minutes.' );
		return;
	}
	set_transient( $throttle, 1, 10 * MINUTE_IN_SECONDS );
	$token = wp_generate_password( 32, false );
	gform_update_meta( $entry_id, 'bld_ur_token', hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ) );
	gform_update_meta( $entry_id, 'bld_ur_token_expires', time() + max( 1, (int) BLD_UR_LINK_HOURS ) * HOUR_IN_SECONDS );
	$user = get_user_by( 'id', $flag['user'] );
	$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$mail = (array) apply_filters(
		'bld_ur_confirm_email',
		[
			'to'      => $user->user_email,
			'subject' => sprintf( '[%s] Confirm the update to your account', $site ),
			'message' => sprintf(
				"Someone sent the form \"%s\" on %s with this email address, which already has an account.\n\nTo update your account with the details sent, open this link and press the button (valid for %d hours):\n%s\n\nIf this was not you, ignore this email; nothing changes.",
				wp_strip_all_tags( (string) $form['title'] ),
				$site,
				(int) BLD_UR_LINK_HOURS,
				add_query_arg( 'bld_ur_confirm', $token, home_url( '/' ) )
			),
		],
		$entry,
		$user
	);
	wp_mail( (string) $mail['to'], (string) $mail['subject'], (string) $mail['message'] );
	GFAPI::add_note( $entry_id, 0, 'User Registration Helpers', 'The email already has an account. An update link was emailed to that address; nothing changes until it is used.' );
}

/**
 * Stops account creation for entries decided above, and runs a proven update instead
 * (gform_disable_registration; runs where User Registration processes the feed).
 *
 * @param mixed $disable Disable.
 * @param mixed $form    Form.
 * @param mixed $entry   Entry.
 * @return mixed
 */
function bld_ur_disable( $disable, $form, $entry ) {
	$entry_id = (int) rgar( (array) $entry, 'id' );
	$mode     = $entry_id ? (string) gform_get_meta( $entry_id, 'bld_ur_mode' ) : '';
	if ( ! in_array( $mode, [ 'skip', 'link', 'session' ], true ) ) {
		return $disable;
	}
	gform_delete_meta( $entry_id, 'userregistration_password' ); // Never kept for an account that is not created.
	if ( 'session' === $mode ) {
		bld_ur_run_update( $entry, $form, (int) gform_get_meta( $entry_id, 'bld_ur_user' ) );
		gform_update_meta( $entry_id, 'bld_ur_mode', 'done' );
	} elseif ( 'skip' === $mode ) {
		GFAPI::add_note( $entry_id, 0, 'User Registration Helpers', 'The email already has an account, so no account was created or changed.' );
	}
	return true;
}

/**
 * Updates an existing account from an entry, keeping its password and role.
 *
 * @param array $entry   Entry.
 * @param array $form    Form.
 * @param int   $user_id Account to update.
 * @return bool
 */
function bld_ur_run_update( $entry, $form, $user_id ) {
	$user  = get_user_by( 'id', $user_id );
	$addon = gf_user_registration();
	$feed  = $addon->get_filtered_single_submission_feed( $entry, $form );
	if ( ! $user || ! $feed || bld_ur_is_powerful( $user ) || bld_ur_other_site_member( $user_id ) || 0 !== strcasecmp( $user->user_email, trim( (string) $addon->get_meta_value( 'email', $feed, $form, $entry ) ) ) ) {
		GFAPI::add_note( (int) $entry['id'], 0, 'User Registration Helpers', 'The account was not updated: it changed since the form was sent, or it is not allowed to be updated this way.' );
		return false;
	}
	gform_delete_meta( (int) $entry['id'], 'userregistration_password' );
	$feed['meta']['password'] = '';
	$feed['meta']['role']     = 'gfur_preserve_role';
	$pick                     = static fn() => (int) $user_id;
	add_filter( 'gform_user_registration_update_user_id', $pick, 99 );
	try {
		$result = $addon->update_user( $entry, $form, $feed );
	} finally {
		remove_filter( 'gform_user_registration_update_user_id', $pick, 99 );
	}
	return ! is_wp_error( $result );
}

/**
 * What an update would change on the account, for the confirm page: label, current value, new value.
 * Covers what the feed writes (first and last name, nickname, display name, mapped user meta) and
 * this snippet's role field and profile picture. The password and the email never change here.
 *
 * @param array $entry   Entry.
 * @param array $form    Form.
 * @param int   $user_id Account to update.
 * @return array[]
 */
function bld_ur_preview_changes( $entry, $form, $user_id ) {
	$user  = get_user_by( 'id', (int) $user_id );
	$addon = function_exists( 'gf_user_registration' ) ? gf_user_registration() : null;
	$feed  = $user && $addon && is_array( $form ) ? $addon->get_filtered_single_submission_feed( $entry, $form ) : null;
	if ( ! $feed ) {
		return [];
	}
	$text    = static fn( $value ) => is_scalar( $value ) ? wp_html_excerpt( wp_strip_all_tags( (string) $value ), 200, '...' ) : '';
	$changes = [];
	$add     = static function ( $label, $before, $after ) use ( &$changes, $text ) {
		$before = $text( $before );
		$after  = $text( $after );
		if ( $before !== $after ) {
			$changes[] = [ $label, $before, $after ];
		}
	};
	foreach ( [
		'first_name' => 'First name',
		'last_name'  => 'Last name',
		'nickname'   => 'Nickname',
	] as $key => $label ) {
		if ( $addon->is_meta_key_mapped( $key, $feed ) ) {
			$add( $label, get_user_meta( $user->ID, $key, true ), $addon->get_meta_value( $key, $feed, $form, $entry ) );
		}
	}
	$display = (string) rgars( $feed, 'meta/displayname' );
	if ( '' !== $display && 'gfur_preserve_display_name' !== $display ) {
		$changes[] = [ 'Display name', $text( $user->display_name ), 'Rebuilt from the details sent' ];
	}
	foreach ( (array) $addon->get_prepared_generic_map_values( 'userMeta', $feed, $form, $entry ) as $item ) {
		$key = (string) rgar( $item, 'meta_key' );
		if ( '' === $key || empty( $item['value_key'] ) || str_ends_with( $key, 'capabilities' ) || str_ends_with( $key, 'user_level' ) ) {
			continue;
		}
		$before = in_array( $key, [ 'user_url', 'user_nicename' ], true ) ? $user->{$key} : get_user_meta( $user->ID, $key, true );
		$add( $key, $before, rgar( $item, 'meta_value' ) );
	}
	$role_field = (string) bld_ur_feed_setting( $feed, 'role_field' );
	if ( '' !== $role_field && bld_ur_module_enabled( 'role_field' ) && ! bld_ur_is_powerful( $user ) ) {
		$role = trim( (string) rgar( $entry, $role_field ) );
		if ( '' !== $role && in_array( $role, bld_ur_allowed_roles( $feed ), true ) ) {
			$add( 'Role', implode( ', ', $user->roles ), $role );
		}
	}
	$pic = (string) bld_ur_feed_setting( $feed, 'avatar_field' );
	if ( '' !== $pic && bld_ur_module_enabled( 'avatar' ) && '' !== (string) rgar( $entry, $pic ) ) {
		$changes[] = [ 'Profile picture', '', 'Replaced with the picture sent' ];
	}
	return $changes;
}

/**
 * The update link page: the changes and a button on GET, the update on POST (template_redirect).
 *
 * @return void
 */
function bld_ur_confirm_page() {
	// phpcs:ignore WordPress.Security.NonceVerification -- the token is checked below; POST also needs a nonce.
	$token = isset( $_REQUEST['bld_ur_confirm'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['bld_ur_confirm'] ) ) : '';
	if ( '' === $token ) {
		return;
	}
	nocache_headers();
	global $wpdb;
	$table = GFFormsModel::get_entry_meta_table_name();
	$hash  = hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Gravity Forms.
	$entry_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT entry_id FROM {$table} WHERE meta_key = 'bld_ur_token' AND meta_value = %s LIMIT 1", $hash ) );
	$expires  = $entry_id ? (int) gform_get_meta( $entry_id, 'bld_ur_token_expires' ) : 0;
	$title    = 'Update your account';
	if ( ! $entry_id || $expires < time() ) {
		wp_die( '<p>This link has expired or was already used. Send the form again to get a new one.</p>', esc_html( $title ), [ 'response' => 410 ] );
	}
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		$entry   = GFAPI::get_entry( $entry_id );
		$changes = is_array( $entry ) ? bld_ur_preview_changes( $entry, GFAPI::get_form( (int) $entry['form_id'] ), (int) gform_get_meta( $entry_id, 'bld_ur_user' ) ) : [];
		if ( $changes ) {
			$html = '<p>Pressing the button makes these changes to your account. Your password and email address stay the same.</p><table class="widefat"><thead><tr><th scope="col">Detail</th><th scope="col">Now</th><th scope="col">After the update</th></tr></thead><tbody>';
			foreach ( $changes as [ $label, $before, $after ] ) {
				$html .= '<tr><td>' . esc_html( $label ) . '</td><td>' . ( '' === $before ? '<em>empty</em>' : esc_html( $before ) ) . '</td><td>' . ( '' === $after ? '<em>empty</em>' : esc_html( $after ) ) . '</td></tr>';
			}
			$html .= '</tbody></table>';
		} else {
			$html = '<p>The details you sent match your account, so the update changes nothing.</p>';
		}
		$html .= '<form method="post" action=""><input type="hidden" name="bld_ur_confirm" value="' . esc_attr( $token ) . '" />' . wp_nonce_field( 'bld_ur_confirm', '_bld_ur_nonce', true, false ) . '<p><button type="submit" class="button">Update my account</button></p></form>';
		wp_die( $html, esc_html( $title ), [ 'response' => 200 ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
	}
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) ( $_POST['_bld_ur_nonce'] ?? '' ) ) ), 'bld_ur_confirm' ) ) {
		wp_die( '<p>Please open the link from your email again.</p>', esc_html( $title ), [ 'response' => 403 ] );
	}
	// Single use: only the request that removes the token goes on.
	$used = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE entry_id = %d AND meta_key = 'bld_ur_token' AND meta_value = %s", $entry_id, $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Gravity Forms.
	if ( 1 !== (int) $used ) {
		wp_die( '<p>This link has expired or was already used.</p>', esc_html( $title ), [ 'response' => 410 ] );
	}
	wp_cache_delete( $entry_id, 'gform_entry_meta' );
	$entry = GFAPI::get_entry( $entry_id );
	$ok    = is_array( $entry ) && bld_ur_run_update( $entry, GFAPI::get_form( (int) $entry['form_id'] ), (int) gform_get_meta( $entry_id, 'bld_ur_user' ) );
	gform_update_meta( $entry_id, 'bld_ur_mode', $ok ? 'done' : 'refused' );
	wp_die( $ok ? '<p>Your account was updated. <a href="' . esc_url( wp_login_url() ) . '">Log in</a></p>' : '<p>Your account could not be updated this way. Please log in and update your profile.</p>', esc_html( $title ), [ 'response' => 200 ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed text with an escaped URL.
}

/**
 * Role from a field and profile picture, after an account is created or updated
 * (gform_user_registered, gform_user_updated).
 *
 * @param mixed $user_id User ID.
 * @param mixed $feed    Feed.
 * @param mixed $entry   Entry.
 * @return void
 */
function bld_ur_after_user( $user_id, $feed, $entry ) {
	$user = get_user_by( 'id', (int) $user_id );
	if ( ! $user || ! is_array( $feed ) || ! is_array( $entry ) ) {
		return;
	}
	if ( 'gform_user_registered' === current_action() ) {
		gform_update_meta( (int) $entry['id'], 'bld_ur_registered', (int) $user_id );
	}
	$role_field = (string) bld_ur_feed_setting( $feed, 'role_field' );
	if ( '' !== $role_field && bld_ur_module_enabled( 'role_field' ) && ! bld_ur_is_powerful( $user ) ) {
		$role = trim( (string) rgar( $entry, $role_field ) );
		if ( '' !== $role && in_array( $role, bld_ur_allowed_roles( $feed ), true ) ) {
			$user->set_role( $role );
		}
	}
	$pic = (string) bld_ur_feed_setting( $feed, 'avatar_field' );
	if ( '' !== $pic && bld_ur_module_enabled( 'avatar' ) ) {
		bld_ur_set_avatar( $user, (string) rgar( $entry, $pic ), (int) $entry['id'] );
	}
	if ( 'gform_user_registered' === current_action() && ! empty( bld_ur_feed_setting( $feed, 'delay' ) ) && bld_ur_module_enabled( 'delay_feeds' ) ) {
		$form = GFAPI::get_form( (int) $entry['form_id'] );
		foreach ( bld_ur_other_feed_addons() as $addon ) {
			$addon->maybe_process_feed( GFAPI::get_entry( (int) $entry['id'] ), $form );
		}
	}
}

/** Feed add-ons whose feeds may wait for the account (not payments, User Registration or Gravity Flow). */
function bld_ur_other_feed_addons() {
	$out = [];
	foreach ( GFAddOn::get_registered_addons() as $class ) {
		if ( ! is_subclass_of( $class, 'GFFeedAddOn' ) || is_subclass_of( $class, 'GFPaymentAddOn' ) || ! method_exists( $class, 'get_instance' ) ) {
			continue;
		}
		$addon = call_user_func( [ $class, 'get_instance' ] );
		if ( ! in_array( $addon->get_slug(), [ 'gravityformsuserregistration', 'gravityflow' ], true ) ) {
			$out[ $addon->get_slug() ] = $addon;
		}
	}
	return $out;
}

/**
 * Holds other add-ons' feeds until the account exists (gform_is_delayed_pre_process_feed).
 *
 * @param mixed $delayed Delayed.
 * @param mixed $form    Form.
 * @param mixed $entry   Entry.
 * @param mixed $slug    Add-on slug.
 * @return mixed
 */
function bld_ur_delay( $delayed, $form, $entry, $slug ) {
	if ( $delayed || ! bld_ur_module_enabled( 'delay_feeds' ) || ! isset( bld_ur_other_feed_addons()[ (string) $slug ] ) || ! is_array( $entry ) || empty( $entry['id'] ) ) {
		return $delayed;
	}
	$feed = gf_user_registration()->get_filtered_single_submission_feed( $entry, $form );
	if ( ! $feed || gf_user_registration()->is_update_feed( $feed ) || empty( bld_ur_feed_setting( $feed, 'delay' ) ) ) {
		return $delayed;
	}
	// Entries that create no account (existing email) are not held.
	return ! gform_get_meta( (int) $entry['id'], 'bld_ur_registered' ) && '' === (string) gform_get_meta( (int) $entry['id'], 'bld_ur_mode' );
}

/**
 * The activation page address for a key, or ''.
 *
 * @param array  $feed Feed.
 * @param string $key  Activation key.
 * @return string
 */
function bld_ur_activation_url( $feed, $key ) {
	$page = (int) bld_ur_feed_setting( $feed, 'page', 0 );
	if ( ! $page || '' === $key || ! bld_ur_module_enabled( 'activation_page' ) || 'publish' !== get_post_status( $page ) ) {
		return '';
	}
	return add_query_arg( 'bld_ur_key', rawurlencode( $key ), get_permalink( $page ) );
}

/**
 * {activation_url} points to the activation page (gform_replace_merge_tags, before User
 * Registration).
 *
 * @param mixed $text  Text.
 * @param mixed $form  Form.
 * @param mixed $entry Entry.
 * @return mixed
 */
function bld_ur_activation_tag( $text, $form, $entry ) {
	if ( ! is_string( $text ) || ! str_contains( $text, '{activation_url}' ) || ! is_array( $entry ) || empty( $entry['id'] ) ) {
		return $text;
	}
	$feed = gf_user_registration()->get_filtered_single_submission_feed( $entry, $form );
	$url  = $feed ? bld_ur_activation_url( $feed, (string) gform_get_meta( (int) $entry['id'], 'activation_key' ) ) : '';
	return '' === $url ? $text : str_replace( '{activation_url}', esc_url_raw( $url ), $text );
}

/**
 * The activation email points to the activation page (wpmu_signup_user_notification_email,
 * after User Registration).
 *
 * @param mixed $message    Message.
 * @param mixed $user       Login.
 * @param mixed $user_email Email.
 * @param mixed $key        Key.
 * @return mixed
 */
function bld_ur_activation_email( $message, $user, $user_email, $key ) {
	if ( ! is_string( $message ) || ! class_exists( 'GFSignup' ) ) {
		return $message;
	}
	$signup = GFSignup::get( (string) $key );
	$url    = is_wp_error( $signup ) || empty( $signup->config ) ? '' : bld_ur_activation_url( $signup->config, (string) $key );
	return '' === $url ? $message : str_replace( esc_url_raw( gf_user_registration()->get_activation_url( (string) $key ) ), esc_url_raw( $url ), $message );
}

/**
 * [bld_ur_activation]: activates the account from the email link when the visitor presses the
 * button.
 *
 * @return string
 */
function bld_ur_activation_shortcode() {
	// phpcs:ignore WordPress.Security.NonceVerification -- reading the key; activation needs the nonce below.
	$key = sanitize_text_field( wp_unslash( (string) ( $_REQUEST['bld_ur_key'] ?? '' ) ) );
	if ( '' === $key ) {
		return '<p class="bld-ur-activation">Open the link in your activation email to activate your account.</p>';
	}
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['bld_ur_activate'] ) ) {
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) ( $_POST['_bld_ur_nonce'] ?? '' ) ) ), 'bld_ur_activate' ) ) {
			return '<p class="bld-ur-activation">Please open the link from your email again.</p>';
		}
		require_once gf_user_registration()->get_base_path() . '/includes/signups.php';
		GFUserSignups::prep_signups_functionality();
		$result = GFUserSignups::activate_signup( $key );
		if ( is_wp_error( $result ) ) {
			$done = in_array( $result->get_error_code(), [ 'already_active', 'user_already_exists' ], true );
			return '<p class="bld-ur-activation">' . ( $done ? 'Your account is already active.' : 'This activation link is not valid.' ) . ' <a href="' . esc_url( wp_login_url() ) . '">Log in</a></p>';
		}
		return '<p class="bld-ur-activation">Your account is active. <a href="' . esc_url( wp_login_url() ) . '">Log in</a></p>';
	}
	return '<form method="post" class="bld-ur-activation"><input type="hidden" name="bld_ur_key" value="' . esc_attr( $key ) . '" />' . wp_nonce_field( 'bld_ur_activate', '_bld_ur_nonce', true, false ) . '<p><button type="submit" name="bld_ur_activate" value="1">Activate my account</button></p></form>';
}

/**
 * Copies an uploaded image into the Media Library and makes it the user's picture.
 *
 * @param WP_User $user     User.
 * @param string  $value    Entry value of a File Upload field.
 * @param int     $entry_id Entry ID.
 * @return void
 */
function bld_ur_set_avatar( $user, $value, $entry_id ) {
	$list = json_decode( $value, true );
	$url  = is_array( $list ) ? (string) reset( $list ) : $value;
	if ( '' === $url ) {
		return;
	}
	$path = GFFormsModel::get_physical_file_path( $url, $entry_id );
	$real = $path ? realpath( $path ) : false;
	$root = realpath( GFFormsModel::get_upload_root() );
	if ( ! $real || ! $root || ! str_starts_with( $real, trailingslashit( $root ) ) || filesize( $real ) > 5 * MB_IN_BYTES ) {
		return;
	}
	$type = wp_check_filetype_and_ext( $real, basename( $real ) );
	if ( ! in_array( $type['type'] ?? '', [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ], true ) || ! @getimagesize( $real ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a broken image just returns false.
		return;
	}
	$copy = wp_upload_bits( 'avatar-' . $user->ID . '-' . wp_generate_password( 6, false ) . '.' . $type['ext'], null, (string) file_get_contents( $real ) );
	if ( ! empty( $copy['error'] ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$attachment = wp_insert_attachment(
		[
			'post_mime_type' => $type['type'],
			'post_title'     => 'Profile picture of ' . $user->display_name,
			'post_status'    => 'inherit',
			'post_author'    => $user->ID,
		],
		$copy['file']
	);
	if ( ! $attachment || is_wp_error( $attachment ) ) {
		return;
	}
	wp_update_attachment_metadata( $attachment, wp_generate_attachment_metadata( $attachment, $copy['file'] ) );
	update_post_meta( $attachment, '_bld_ur_avatar_user', $user->ID );
	$old = (int) get_user_meta( $user->ID, 'bld_ur_avatar', true );
	update_user_meta( $user->ID, 'bld_ur_avatar', (int) $attachment );
	if ( $old && (int) get_post_meta( $old, '_bld_ur_avatar_user', true ) === (int) $user->ID ) {
		wp_delete_attachment( $old, true ); // Only pictures this snippet made for the user.
	}
}

/**
 * Uses the user's uploaded picture as their avatar (pre_get_avatar_data).
 *
 * @param mixed $args        Avatar args.
 * @param mixed $id_or_email User ID, email, WP_User, WP_Post or WP_Comment.
 * @return mixed
 */
function bld_ur_avatar_data( $args, $id_or_email ) {
	if ( ! is_array( $args ) || ! bld_ur_module_enabled( 'avatar' ) ) {
		return $args;
	}
	$user = false;
	if ( is_numeric( $id_or_email ) ) {
		$user = get_user_by( 'id', (int) $id_or_email );
	} elseif ( $id_or_email instanceof WP_User ) {
		$user = $id_or_email;
	} elseif ( $id_or_email instanceof WP_Post ) {
		$user = get_user_by( 'id', (int) $id_or_email->post_author );
	} elseif ( $id_or_email instanceof WP_Comment ) {
		$user = $id_or_email->user_id ? get_user_by( 'id', (int) $id_or_email->user_id ) : false;
	} elseif ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
		$user = get_user_by( 'email', $id_or_email );
	}
	$attachment = $user ? (int) get_user_meta( $user->ID, 'bld_ur_avatar', true ) : 0;
	$url        = $attachment ? wp_get_attachment_image_url( $attachment, [ (int) ( $args['size'] ?? 96 ), (int) ( $args['size'] ?? 96 ) ] ) : false;
	if ( $url ) {
		$args['url']          = $url;
		$args['found_avatar'] = true;
	}
	return $args;
}

/**
 * Deletes a deleted user's entries, or only their files, when switched on (delete_user).
 *
 * @param mixed $user_id  User being deleted.
 * @param mixed $reassign User their content goes to, if any.
 * @return void
 */
function bld_ur_user_deleted( $user_id, $reassign = null ) {
	$settings = bld_ur_settings();
	if ( ! bld_ur_module_enabled( 'cleanup' ) || $reassign || ( ! $settings['cleanup']['entries'] && ! $settings['cleanup']['files'] ) ) {
		return;
	}
	$criteria = [
		'field_filters' => [
			[
				'key'   => 'created_by',
				'value' => (int) $user_id,
			],
		],
	];
	$offset   = 0;
	$rounds   = 0;
	do {
		$entries = GFAPI::get_entries(
            0,
            $criteria,
            null,
            [
				'offset'    => $offset,
				'page_size' => 200,
			]
            );
		foreach ( (array) $entries as $entry ) {
			if ( $settings['cleanup']['entries'] ) {
				GFAPI::delete_entry( (int) $entry['id'] ); // Also deletes the entry's files.
			} else {
				GFFormsModel::delete_files( (int) $entry['id'] );
			}
		}
		$offset += $settings['cleanup']['entries'] ? 0 : 200; // Deleted entries leave the result set.
	} while ( is_array( $entries ) && 200 === count( $entries ) && ++$rounds < 100 );
	$picture = (int) get_user_meta( (int) $user_id, 'bld_ur_avatar', true );
	if ( $picture && (int) get_post_meta( $picture, '_bld_ur_avatar_user', true ) === (int) $user_id ) {
		wp_delete_attachment( $picture, true );
	}
}

/** Forms > User Registration Helpers. */
function bld_ur_menu() {
	// Gravity Forms gives administrators its capabilities through gform_full_access.
	$cap = current_user_can( 'gform_full_access' ) ? 'gform_full_access' : BLD_UR_CAPABILITY;
	add_submenu_page( 'gf_edit_forms', 'User Registration Helpers', 'User Registration Helpers', $cap, 'bld-ur', 'bld_ur_page' );
}

/** The screen. */
function bld_ur_page() {
	if ( ! GFCommon::current_user_can_any( BLD_UR_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change these settings.', 403 );
	}
	$settings = bld_ur_settings();
	echo '<div class="wrap"><h1>User Registration Helpers</h1>';
	if ( isset( $_GET['bld_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- notice only.
		echo '<div class="notice notice-success"><p>Saved.</p></div>';
	}
	if ( ! function_exists( 'gf_user_registration' ) ) {
		echo '<div class="notice notice-warning"><p>The Gravity Forms User Registration Add-On is not active, so these settings do nothing yet.</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_ur_save' );
	echo '<input type="hidden" name="action" value="bld_ur_save" /><h2>Modules</h2><fieldset><legend class="screen-reader-text">Modules</legend>';
	foreach ( bld_ur_modules() as $slug => $label ) {
		printf( '<p><label><input type="checkbox" name="modules[%1$s]" value="1"%2$s /> %3$s</label></p>', esc_attr( $slug ), checked( $settings['modules'][ $slug ], true, false ), esc_html( $label ) );
	}
	echo '</fieldset><h2>Feeds</h2>';
	$feeds = function_exists( 'gf_user_registration' ) ? GFAPI::get_feeds( null, null, 'gravityformsuserregistration' ) : [];
	if ( ! is_array( $feeds ) || ! $feeds ) {
		echo '<p>No User Registration feeds yet.</p>';
	} else {
		$pages = get_pages();
		echo '<table class="widefat striped bld-ur-feeds"><thead><tr><th scope="col">Form and feed</th><th scope="col">When the email has an account</th><th scope="col">Role field ID</th><th scope="col">Picture field ID</th><th scope="col">Activation page</th><th scope="col">Hold other feeds</th></tr></thead><tbody>';
		foreach ( $feeds as $feed ) {
			$id     = (int) $feed['id'];
			$form   = GFAPI::get_form( (int) $feed['form_id'] );
			$update = gf_user_registration()->is_update_feed( $feed );
			$name   = static fn( $key ) => 'feeds[' . $id . '][' . $key . ']';
			echo '<tr><td>' . esc_html( (string) rgar( (array) $form, 'title' ) . ' (' . (int) $feed['form_id'] . ') / ' . (string) rgars( $feed, 'meta/feedName' ) ) . ( $update ? ' <em>(update feed)</em>' : '' ) . '</td><td>';
			if ( $update ) {
				echo '&mdash;';
			} else {
				echo '<select name="' . esc_attr( $name( 'existing' ) ) . '" aria-label="When the email has an account">';
				foreach ( [
					'error'  => 'Show the error',
					'skip'   => 'Skip registration',
					'login'  => 'Send to the login page',
					'update' => 'Update the account once proven',
				] as $value => $label ) {
					printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( (string) bld_ur_feed_setting( $id, 'existing', 'error' ), $value, false ), esc_html( $label ) );
				}
				echo '</select>';
			}
			echo '</td><td><input type="text" class="small-text" aria-label="Role field ID" name="' . esc_attr( $name( 'role_field' ) ) . '" value="' . esc_attr( (string) bld_ur_feed_setting( $id, 'role_field' ) ) . '" /></td>';
			echo '<td><input type="text" class="small-text" aria-label="Picture field ID" name="' . esc_attr( $name( 'avatar_field' ) ) . '" value="' . esc_attr( (string) bld_ur_feed_setting( $id, 'avatar_field' ) ) . '" /></td><td>';
			if ( $update ) {
				echo '&mdash;';
			} else {
				echo '<select name="' . esc_attr( $name( 'page' ) ) . '" aria-label="Activation page"><option value="0">User Registration\'s own</option>';
				foreach ( $pages as $page ) {
					printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $page->ID, selected( (int) bld_ur_feed_setting( $id, 'page', 0 ), (int) $page->ID, false ), esc_html( $page->post_title ) );
				}
				echo '</select>';
			}
			echo '</td><td>' . ( $update ? '&mdash;' : '<label><input type="checkbox" name="' . esc_attr( $name( 'delay' ) ) . '" value="1"' . checked( ! empty( bld_ur_feed_setting( $id, 'delay' ) ), true, false ) . ' /> Hold</label>' ) . '</td></tr>';
		}
		echo '</tbody></table><p class="description">Activation pages need the shortcode [bld_ur_activation] in their content.</p>';
	}
	echo '<h2>Roles a role field may set</h2><fieldset><legend class="screen-reader-text">Roles</legend>';
	foreach ( wp_roles()->get_names() as $slug => $label ) {
		$powerful = bld_ur_is_powerful( $slug );
		printf( '<p><label><input type="checkbox" name="roles[]" value="%1$s"%2$s%3$s /> %4$s%5$s</label></p>', esc_attr( $slug ), checked( in_array( $slug, $settings['roles'], true ) && ! $powerful, true, false ), disabled( $powerful, true, false ), esc_html( $label ), $powerful ? ' <em>(can manage users or the site; never allowed)</em>' : '' );
	}
	echo '</fieldset><h2>When a user is deleted</h2><p class="description">Nothing is deleted when their content is given to another user.</p>';
	echo '<p><label><input type="checkbox" name="cleanup[entries]" value="1"' . checked( $settings['cleanup']['entries'], true, false ) . ' /> Delete their entries (and the files in them)</label></p>';
	echo '<p><label><input type="checkbox" name="cleanup[files]" value="1"' . checked( $settings['cleanup']['files'], true, false ) . ' /> Delete only the files they uploaded, keep the entries</label></p>';
	submit_button();
	echo '</form><p><a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">Help</a></p></div>';
}

/** Saves the screen. */
function bld_ur_save() {
	check_admin_referer( 'bld_ur_save' );
	if ( ! GFCommon::current_user_can_any( BLD_UR_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change these settings.', 403 );
	}
	$settings = bld_ur_settings();
	$posted   = (array) ( $_POST['modules'] ?? [] );
	foreach ( array_keys( bld_ur_modules() ) as $slug ) {
		$settings['modules'][ $slug ] = ! empty( $posted[ $slug ] );
	}
	$field = static fn( $v ) => preg_match( '/^\d+(\.\d+)?$/', trim( (string) $v ) ) ? trim( (string) $v ) : '';
	$feeds = [];
	foreach ( (array) wp_unslash( $_POST['feeds'] ?? [] ) as $id => $row ) {
		$row                    = (array) $row;
		$existing               = sanitize_key( (string) ( $row['existing'] ?? 'error' ) );
		$feeds[ absint( $id ) ] = [
			'existing'     => in_array( $existing, [ 'error', 'skip', 'login', 'update' ], true ) ? $existing : 'error',
			'role_field'   => $field( $row['role_field'] ?? '' ),
			'avatar_field' => $field( $row['avatar_field'] ?? '' ),
			'page'         => absint( $row['page'] ?? 0 ),
			'delay'        => ! empty( $row['delay'] ),
		];
	}
	$settings['feeds']   = $feeds;
	$settings['roles']   = array_values( array_filter( array_map( 'sanitize_key', (array) wp_unslash( $_POST['roles'] ?? [] ) ), static fn( $r ) => wp_roles()->is_role( $r ) && ! bld_ur_is_powerful( $r ) ) );
	$settings['cleanup'] = [
		'entries' => ! empty( $_POST['cleanup']['entries'] ),
		'files'   => ! empty( $_POST['cleanup']['files'] ),
	];
	update_option( 'bld_ur_settings', $settings, false );
	wp_safe_redirect( admin_url( 'admin.php?page=bld-ur&bld_saved=1' ) );
	exit;
}
