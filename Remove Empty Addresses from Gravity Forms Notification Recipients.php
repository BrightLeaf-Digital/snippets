<?php
/**
 * Remove Empty Addresses from Gravity Forms Notification Recipients
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Send a notification to the addresses that are valid instead of losing it because one recipient
 * is empty or not an email address.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_NOTIFYLITE_1_FORMS`: form IDs to clean, for example `[ 3, 7 ]`. Empty cleans every form.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Nothing to set up. Notifications sent to merge tags such as {Email:3},{Manager email:5} keep
 *   working when one of them is empty or holds something that is not an address.
 *
 * FEATURES:
 * - Cleans To (an address list, a field or each routing rule), CC, BCC and Reply To.
 * - Drops empty items, stray commas and spaces, anything that is not a valid address, and
 *   repeats. "Name <name@example.com>" keeps the address.
 * - Gravity Forms refuses the whole To list, and leaves out the whole CC or BCC list, when one item
 *   is not an address. After cleaning, the valid addresses still get the email.
 *
 * NOTES:
 * - Recipients with field merge tags, {admin_email} or {user:...} are resolved first, then
 *   cleaned. A recipient with any other merge tag is left as it is, so add-ons that fill their
 *   own merge tags keep doing so.
 * - Gravity Flow's own step emails do not go through Gravity Forms notifications and are not
 *   changed.
 */

// === BEGIN CONFIG ===
/**
 * Forms to clean.
 *
 * @config gf_form[] Forms; none checked = every form
 */
const BLD_NOTIFYLITE_1_FORMS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		add_filter( 'gform_notification', 'bld_notifylite_1_clean', 999, 3 );
	},
	1
);

/**
 * Cleans the recipients of a notification (gform_notification, late).
 *
 * @param mixed $notification Notification (filter value).
 * @param mixed $form         Form.
 * @param mixed $entry        Entry.
 * @return mixed
 */
function bld_notifylite_1_clean( $notification, $form, $entry ) {
	$forms = array_map( 'absint', (array) BLD_NOTIFYLITE_1_FORMS );
	if ( ! is_array( $notification ) || ! is_array( $form ) || ! is_array( $entry ) || ( $forms && ! in_array( (int) rgar( $form, 'id' ), $forms, true ) ) ) {
		return $notification;
	}
	$type = (string) rgar( $notification, 'toType' );
	if ( 'field' === $type ) {
		$field_id = rgar( $notification, 'toField' ) ? rgar( $notification, 'toField' ) : rgar( $notification, 'to' );
		$field    = GFAPI::get_field( $form, $field_id );
		$value    = $field ? GFFormsModel::get_lead_field_value( $entry, $field ) : '';
		$value    = is_array( $value ) ? implode( ',', array_map( 'strval', $value ) ) : (string) $value;
		// An address list is now known, so it is sent as one.
		$notification['toType'] = 'email';
		$notification['to']     = bld_notifylite_1_list( $value );
	} elseif ( 'routing' === $type && is_array( rgar( $notification, 'routing' ) ) ) {
		foreach ( $notification['routing'] as $i => $rule ) {
			$notification['routing'][ $i ]['email'] = bld_notifylite_1_resolve( (string) rgar( (array) $rule, 'email' ), $form, $entry );
		}
	} else {
		$notification['to'] = bld_notifylite_1_resolve( (string) rgar( $notification, 'to' ), $form, $entry );
	}
	foreach ( [ 'cc', 'bcc', 'replyTo' ] as $key ) {
		if ( '' !== (string) rgar( $notification, $key ) ) {
			$notification[ $key ] = bld_notifylite_1_resolve( (string) $notification[ $key ], $form, $entry );
		}
	}
	return $notification;
}

/**
 * Resolves a recipient setting's merge tags when they are safe to resolve here, then cleans it.
 *
 * @param string $text  Recipient setting.
 * @param array  $form  Form.
 * @param array  $entry Entry.
 * @return string
 */
function bld_notifylite_1_resolve( $text, $form, $entry ) {
	if ( preg_match_all( '/\{[^{}]+\}/', $text, $tags ) ) {
		foreach ( $tags[0] as $tag ) {
			if ( ! preg_match( '/^\{(?:[^{}:]*:\d+(?:\.\d+)?(?::[^{}]*)?|admin_email|user:[a-z_]+)\}$/i', $tag ) ) {
				return $text; // Another add-on's merge tag: leave the setting to Gravity Forms.
			}
		}
		$text = GFCommon::replace_variables( $text, $form, $entry, false, false, false, 'text' );
	}
	return bld_notifylite_1_list( $text );
}

/**
 * A clean, comma-separated list of the valid, distinct addresses in a text.
 *
 * @param string $text Addresses separated by commas, semicolons, spaces or new lines.
 * @return string
 */
function bld_notifylite_1_list( $text ) {
	$out = [];
	foreach ( preg_split( '/[,;\s]+/', preg_replace( '/[^<>,;]*<([^<>]+)>/', '$1', (string) $text ), -1, PREG_SPLIT_NO_EMPTY ) as $address ) {
		$address = trim( $address, " \t\"'" );
		if ( GFCommon::is_valid_email( $address ) && ! str_contains( $address, '{' ) && ! isset( $out[ strtolower( $address ) ] ) ) {
			$out[ strtolower( $address ) ] = $address;
		}
	}
	return implode( ',', $out );
}
