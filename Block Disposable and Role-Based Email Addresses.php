<?php
/**
 * Block Disposable and Role-Based Email Addresses
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Turn away throwaway email services (mailinator.com, yopmail.com and the like) and shared
 * mailboxes such as info@ or admin@ on Gravity Forms Email fields where a real person's address
 * is needed.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_EMAILTYPE_DISPOSABLE_MESSAGE`: the error shown for a throwaway address.
 * - `BLD_EMAILTYPE_ROLE_MESSAGE`: the error shown for a shared mailbox such as info@.
 * - `BLD_EMAILTYPE_EXTRA_DOMAINS`: more throwaway domains to block, for example
 *   `[ 'example-temp.com' ]`.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - In the form editor, open an Email field's Advanced tab and tick "Block throwaway email
 *   services", "Block shared mailboxes such as info@ and admin@", or both.
 *
 * FEATURES:
 * - Checked on the server when the form is submitted, so it cannot be skipped in the browser.
 * - Subdomains count: anything.mailinator.com is blocked with mailinator.com.
 * - Shared mailboxes are matched on the part before the @, ignoring a +tag (info+web@ is info@).
 * - Works with the Email field's "Enable Email Confirmation" option.
 *
 * FILTERS:
 * - `bld_emailtype_disposable` ( string[] $domains, GF_Field $field, array $form ): the
 *   throwaway domains blocked on this field.
 * - `bld_emailtype_roles` ( string[] $names, GF_Field $field, array $form ): the mailbox names
 *   (the part before the @) blocked on this field.
 *
 * NOTES:
 * - The throwaway list is the same as the one in Validation Rules Builder for Gravity Forms. No
 *   list is complete; add domains with the config value or the filter.
 * - The settings are stored on the field (bldBlockDisposable, bldBlockRole). Nothing else is
 *   stored.
 */

// === BEGIN CONFIG ===
/**
 * Error for a throwaway address.
 *
 * @config string Message shown when the address belongs to a throwaway email service
 */
const BLD_EMAILTYPE_DISPOSABLE_MESSAGE = 'Please use a permanent email address.';

/**
 * Error for a shared mailbox.
 *
 * @config string Message shown when the address is a shared mailbox such as info@
 */
const BLD_EMAILTYPE_ROLE_MESSAGE = 'Please use your own email address, not a shared mailbox such as info@.';

/**
 * Extra throwaway domains.
 *
 * @config array More throwaway domains to block, for example [ 'example-temp.com' ]
 */
const BLD_EMAILTYPE_EXTRA_DOMAINS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_action( 'gform_field_advanced_settings', 'bld_emailtype_settings', 10, 2 );
		add_action( 'gform_editor_js', 'bld_emailtype_editor_js' );
		add_filter( 'gform_field_validation', 'bld_emailtype_validate', 10, 4 );
	}
);

/**
 * Throwaway email domains.
 *
 * @return string[]
 */
function bld_emailtype_disposable_domains() {
	return [ '10minutemail.com', '33mail.com', 'burnermail.io', 'discard.email', 'dispostable.com', 'emailfake.com', 'emailondeck.com', 'fakeinbox.com', 'getnada.com', 'grr.la', 'guerrillamail.com', 'guerrillamailblock.com', 'inboxkitten.com', 'mailcatch.com', 'maildrop.cc', 'mailinator.com', 'mailnesia.com', 'mintemail.com', 'moakt.com', 'mohmal.com', 'mytemp.email', 'sharklasers.com', 'spamgourmet.com', 'temp-mail.org', 'tempmail.net', 'tempmailo.com', 'tempr.email', 'throwawaymail.com', 'trashmail.com', 'yopmail.com' ];
}

/**
 * Mailbox names that belong to a role rather than a person.
 *
 * @return string[]
 */
function bld_emailtype_role_names() {
	return [ 'abuse', 'accounts', 'admin', 'administrator', 'billing', 'careers', 'contact', 'enquiries', 'help', 'hello', 'hostmaster', 'hr', 'info', 'inquiries', 'jobs', 'mail', 'marketing', 'media', 'no-reply', 'noreply', 'office', 'postmaster', 'press', 'sales', 'security', 'service', 'staff', 'support', 'team', 'webmaster' ];
}

/**
 * The checkboxes on an Email field's Advanced tab.
 *
 * @param mixed $position Settings position.
 * @param mixed $form_id  Form ID.
 * @return void
 */
function bld_emailtype_settings( $position, $form_id ) {
	if ( 150 !== (int) $position ) {
		return;
	}
	?>
	<li class="bld_emailtype_setting field_setting">
		<input type="checkbox" id="bld_emailtype_disposable" onclick="SetFieldProperty('bldBlockDisposable', this.checked);">
		<label for="bld_emailtype_disposable" class="inline">Block throwaway email services</label>
		<br>
		<input type="checkbox" id="bld_emailtype_role" onclick="SetFieldProperty('bldBlockRole', this.checked);">
		<label for="bld_emailtype_role" class="inline">Block shared mailboxes such as info@ and admin@</label>
	</li>
	<?php
}

/**
 * Offers the checkboxes on Email fields and loads their state.
 *
 * @return void
 */
function bld_emailtype_editor_js() {
	?>
	<script>
	(function ($) {
		if (typeof fieldSettings !== 'undefined' && typeof fieldSettings.email === 'string' && !/bld_emailtype_setting/.test(fieldSettings.email)) {
			fieldSettings.email += ', .bld_emailtype_setting';
		}
		$(document).on('gform_load_field_settings', (event, field) => {
			$('#bld_emailtype_disposable').prop('checked', !!(field && field.bldBlockDisposable));
			$('#bld_emailtype_role').prop('checked', !!(field && field.bldBlockRole));
		});
	})(jQuery);
	</script>
	<?php
}

/**
 * Why an address is refused: 'disposable', 'role' or ''.
 *
 * @param string   $email Address.
 * @param GF_Field $field Email field.
 * @param array    $form  Form.
 * @return string
 */
function bld_emailtype_check( $email, $field, $form ) {
	$email = strtolower( trim( $email ) );
	$at    = strrpos( $email, '@' );
	if ( false === $at ) {
		return '';
	}
	$local  = substr( $email, 0, $at );
	$domain = rtrim( substr( $email, $at + 1 ), '.' );
	if ( ! empty( $field->bldBlockDisposable ) ) {
		$domains = array_merge( bld_emailtype_disposable_domains(), (array) BLD_EMAILTYPE_EXTRA_DOMAINS );
		$domains = (array) apply_filters( 'bld_emailtype_disposable', $domains, $field, $form );
		foreach ( $domains as $blocked ) {
			$blocked = strtolower( trim( (string) $blocked, " .\t" ) );
			if ( '' !== $blocked && ( $domain === $blocked || str_ends_with( $domain, '.' . $blocked ) ) ) {
				return 'disposable';
			}
		}
	}
	if ( ! empty( $field->bldBlockRole ) ) {
		$plus  = strpos( $local, '+' );
		$name  = false === $plus ? $local : substr( $local, 0, $plus );
		$names = array_map( 'strtolower', (array) apply_filters( 'bld_emailtype_roles', bld_emailtype_role_names(), $field, $form ) );
		if ( in_array( $name, $names, true ) ) {
			return 'role';
		}
	}
	return '';
}

/**
 * Refuses throwaway and shared addresses on fields that ask for it (gform_field_validation).
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Submitted value (an array when email confirmation is on).
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_emailtype_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) || 'email' !== $field->get_input_type() ) {
		return $result;
	}
	if ( empty( $field->bldBlockDisposable ) && empty( $field->bldBlockRole ) ) {
		return $result;
	}
	$email = is_array( $value ) ? (string) reset( $value ) : (string) $value;
	if ( '' === trim( $email ) ) {
		return $result;
	}
	$why = bld_emailtype_check( $email, $field, (array) $form );
	if ( '' !== $why ) {
		$result['is_valid'] = false;
		$result['message']  = 'disposable' === $why ? BLD_EMAILTYPE_DISPOSABLE_MESSAGE : BLD_EMAILTYPE_ROLE_MESSAGE;
	}
	return $result;
}
