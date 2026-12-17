<?php
/**
 * Edit Your Gravity Forms Entry from a Secure Link
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-on delete
 *
 * GOAL:
 * Email people a signed link that reopens the form filled in with their entry. Saving changes
 * updates the same entry instead of creating a new one.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_EDITLINK_FORMS`: form IDs that offer edit links, for example `[ 3, 8 ]`.
 * - `BLD_EDITLINK_TTL_DAYS`: days a link stays valid. Default 14.
 * - `BLD_EDITLINK_SINGLE_USE`: true makes a link stop working after one save. A new email with
 *   the merge tag carries a new link.
 * - `BLD_EDITLINK_NOTIFY`: true sends the form's notifications again after an edit. Default false.
 * - `BLD_EDITLINK_RUN_FEEDS`: true runs the form's feeds again after an edit. Default false.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Put {bld_edit_link} in a notification or confirmation of a listed form. It becomes the link
 *   to the page the form was sent from, with a token for that entry.
 * - The link opens the form filled in. Saving updates the entry and adds a note listing every
 *   field that changed.
 *
 * FEATURES:
 * - The token is signed with a key from the site's salts and binds the entry, the form, the
 *   purpose (edit), the expiry and a random version kept on the entry. A changed or expired
 *   token fails.
 * - Single use: a save replaces the version, under a lock, so the old link stops working. Old
 *   links also stay dead if this snippet is deleted and installed again.
 * - Payment, product, file upload, list and signature fields stay as they were; their saved values
 *   are put back on the server whatever is sent.
 * - Pages opened from a link are never cached and do not pass the link on as a referrer.
 *
 * FILTERS:
 * - `bld_editlink_editable_fields` ( int[] $field_ids, array $form, array $entry ): the field IDs
 *   that may change. Remove an ID to lock that field too.
 *
 * NOTES:
 * - Anyone holding the link can edit the entry until it expires or is used, so send it only to
 *   the person who submitted.
 * - Fields hidden by conditional logic are saved the way Gravity Forms saves them.
 */

// === BEGIN CONFIG ===
/**
 * Forms that offer edit links.
 *
 * @config gf_form[] Forms that offer edit links
 */
const BLD_EDITLINK_FORMS = [];

/**
 * Days a link stays valid.
 *
 * @config int Days a link stays valid
 */
const BLD_EDITLINK_TTL_DAYS = 14;

/**
 * One save per link.
 *
 * @config bool Links stop working after one save
 */
const BLD_EDITLINK_SINGLE_USE = true;

/**
 * Send notifications after an edit.
 *
 * @config bool Send the form's notifications again after an edit
 */
const BLD_EDITLINK_NOTIFY = false;

/**
 * Run feeds after an edit.
 *
 * @config bool Run the form's feeds again after an edit
 */
const BLD_EDITLINK_RUN_FEEDS = false;
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else.
if ( isset( $snippet_id, $reason ) && class_exists( 'GFFormsModel' ) ) {
	global $wpdb;
	$wpdb->delete( GFFormsModel::get_entry_meta_table_name(), [ 'meta_key' => 'bld_editlink_v' ] );
}
// END GOCSM DELETE

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) || ! BLD_EDITLINK_FORMS ) {
			return;
		}
		add_filter( 'gform_replace_merge_tags', 'bld_editlink_merge_tag', 10, 7 );
		add_filter( 'gform_custom_merge_tags', 'bld_editlink_merge_tag_list', 10, 2 );
		add_action( 'send_headers', 'bld_editlink_headers' );
		add_filter( 'gform_pre_render', 'bld_editlink_prefill', 5, 1 );
		add_filter( 'gform_get_form_filter', 'bld_editlink_form_html', 10, 2 );
		add_filter( 'gform_pre_validation', 'bld_editlink_lock_posted', 5, 1 );
		add_filter( 'gform_validation', 'bld_editlink_validation', 5, 1 );
		add_filter( 'gform_entry_id_pre_save_lead', 'bld_editlink_entry_id', 10, 2 );
		add_filter( 'gform_entry_post_save', 'bld_editlink_after_save', 5, 2 );
		add_filter( 'gform_disable_notification', 'bld_editlink_mute_notifications', 10, 4 );
		add_filter( 'gform_addon_pre_process_feeds', 'bld_editlink_mute_feeds', 10, 3 );
		add_action( 'shutdown', 'bld_editlink_release' );
	}
);

/** Whether a form offers edit links. */
function bld_editlink_form_on( $form_id ) {
	return in_array( absint( $form_id ), array_map( 'absint', (array) BLD_EDITLINK_FORMS ), true );
}

/**
 * The entry's edit version, made the first time a link is made. It is random rather than a
 * counter, so a version removed with the snippet can never come back and revive an old link.
 */
function bld_editlink_version( $entry_id, $create = false ) {
	$version = (string) gform_get_meta( $entry_id, 'bld_editlink_v' );
	if ( '' === $version && $create ) {
		$version = wp_generate_password( 16, false );
		gform_update_meta( $entry_id, 'bld_editlink_v', $version );
	}
	return $version;
}

/** Signature over everything the token stands for. */
function bld_editlink_sign( $entry_id, $form_id, $expires, $version ) {
	return hash_hmac( 'sha256', implode( '|', [ 'bld_editlink', 'edit', (int) $entry_id, (int) $form_id, (int) $expires, (string) $version ] ), wp_salt( 'auth' ) );
}

/** A token for an entry: "entry.expiry.signature". */
function bld_editlink_token( $entry ) {
	$expires = time() + max( 1, (int) BLD_EDITLINK_TTL_DAYS ) * DAY_IN_SECONDS;
	$version = bld_editlink_version( (int) $entry['id'], true );
	return (int) $entry['id'] . '.' . $expires . '.' . bld_editlink_sign( $entry['id'], $entry['form_id'], $expires, $version );
}

/**
 * The entry a token opens for a form, or null if the token is not valid now.
 *
 * @param mixed $token   Token.
 * @param int   $form_id Form being shown or saved.
 * @return array|null
 */
function bld_editlink_check( $token, $form_id ) {
	if ( ! is_string( $token ) || ! preg_match( '/^(\d+)\.(\d+)\.([a-f0-9]{64})$/', $token, $m ) || (int) $m[2] < time() || ! bld_editlink_form_on( $form_id ) ) {
		return null;
	}
	$entry = GFAPI::get_entry( (int) $m[1] );
	if ( is_wp_error( $entry ) || (int) $entry['form_id'] !== (int) $form_id || 'active' !== $entry['status'] ) {
		return null;
	}
	$version = bld_editlink_version( (int) $entry['id'] );
	if ( '' === $version || ! hash_equals( bld_editlink_sign( $entry['id'], $form_id, (int) $m[2], $version ), $m[3] ) ) {
		return null;
	}
	return $entry;
}

/** The token on this request, from the link or the form. */
function bld_editlink_request_token() {
	// phpcs:disable WordPress.Security.NonceVerification -- the signed token is the credential.
	$raw = isset( $_POST['bld_editlink_token'] ) ? wp_unslash( $_POST['bld_editlink_token'] ) : ( isset( $_GET['bld_edit'] ) ? wp_unslash( $_GET['bld_edit'] ) : '' );
	// phpcs:enable
	return is_string( $raw ) ? sanitize_text_field( $raw ) : '';
}

/**
 * Replaces {bld_edit_link} with the signed link.
 *
 * @param mixed $text       Text.
 * @param mixed $form       Form.
 * @param mixed $entry      Entry.
 * @param mixed $url_encode URL-encode values.
 * @param mixed $esc_html   Escape HTML.
 * @param mixed $nl2br      Convert new lines.
 * @param mixed $format     html or text.
 * @return mixed
 */
function bld_editlink_merge_tag( $text, $form, $entry, $url_encode = false, $esc_html = false, $nl2br = false, $format = 'html' ) {
	if ( ! is_string( $text ) || ! str_contains( $text, '{bld_edit_link}' ) ) {
		return $text;
	}
	if ( ! is_array( $entry ) || empty( $entry['id'] ) || ! bld_editlink_form_on( rgar( (array) $form, 'id' ) ) ) {
		return str_replace( '{bld_edit_link}', '', $text );
	}
	$page = wp_validate_redirect( (string) rgar( $entry, 'source_url' ), home_url( '/' ) );
	$page = remove_query_arg( 'bld_edit', $page );
	$url = add_query_arg( 'bld_edit', rawurlencode( bld_editlink_token( $entry ) ), $page );
	return str_replace( '{bld_edit_link}', 'text' === $format ? esc_url_raw( $url ) : esc_url( $url ), $text );
}

/** Lists the merge tag in the editor. */
function bld_editlink_merge_tag_list( $tags, $form_id ) {
	if ( is_array( $tags ) && bld_editlink_form_on( $form_id ) ) {
		$tags[] = [ 'label' => 'Edit entry link', 'tag' => '{bld_edit_link}' ];
	}
	return $tags;
}

/** Pages opened from a link: never cached, no referrer. */
function bld_editlink_headers() {
	if ( '' !== bld_editlink_request_token() && ! headers_sent() ) {
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		header( 'Referrer-Policy: no-referrer' );
	}
}

/** Field IDs that may change in an edit. */
function bld_editlink_editable( $form, $entry ) {
	$locked = [ 'product', 'option', 'shipping', 'total', 'creditcard', 'coupon', 'fileupload', 'post_image', 'list', 'signature', 'calculation', 'donation' ];
	$ids    = [];
	foreach ( $form['fields'] as $field ) {
		if ( ! $field->displayOnly && ! in_array( $field->type, $locked, true ) && ! in_array( $field->get_input_type(), $locked, true ) && ! GFCommon::is_pricing_field( $field->type ) ) {
			$ids[] = (int) $field->id;
		}
	}
	return array_map( 'intval', (array) apply_filters( 'bld_editlink_editable_fields', $ids, $form, $entry ) );
}

/**
 * Fills the form with the entry when a valid link is open.
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_editlink_prefill( $form ) {
	if ( ! is_array( $form ) || ! empty( $_POST[ 'is_submit_' . rgar( $form, 'id' ) ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- render only.
		return $form;
	}
	$entry = bld_editlink_check( bld_editlink_request_token(), rgar( $form, 'id' ) );
	if ( ! $entry ) {
		return $form;
	}
	$editable = bld_editlink_editable( $form, $entry );
	foreach ( $form['fields'] as $field ) {
		if ( $field->displayOnly ) {
			continue;
		}
		if ( ! in_array( (int) $field->id, $editable, true ) ) {
			$field->cssClass = trim( $field->cssClass . ' bld-editlink-locked' );
		}
		$inputs = $field->get_entry_inputs();
		if ( is_array( $field->choices ) && $field->choices && in_array( $field->get_input_type(), [ 'checkbox', 'radio', 'select', 'multiselect' ], true ) ) {
			if ( is_array( $inputs ) ) {
				$saved = array_filter( array_map( static fn( $i ) => (string) rgar( $entry, (string) $i['id'] ), $inputs ), 'strlen' );
			} else {
				$raw   = rgar( $entry, (string) $field->id );
				$saved = method_exists( $field, 'to_array' ) ? $field->to_array( $raw ) : [ $raw ];
			}
			$saved = array_map( 'strval', array_values( (array) $saved ) );
			foreach ( $field->choices as $i => $choice ) {
				$field->choices[ $i ]['isSelected'] = in_array( (string) $choice['value'], $saved, true );
			}
			continue;
		}
		if ( is_array( $inputs ) ) {
			foreach ( $field->inputs as $i => $input ) {
				$field->inputs[ $i ]['defaultValue'] = (string) rgar( $entry, (string) $input['id'] );
			}
		} else {
			$field->defaultValue = (string) rgar( $entry, (string) $field->id );
		}
	}
	return $form;
}

/**
 * Carries the token in the form, or shows a notice instead of the form when the link is bad.
 *
 * @param mixed $html Form markup.
 * @param mixed $form Form.
 * @return mixed
 */
function bld_editlink_form_html( $html, $form ) {
	$token = bld_editlink_request_token();
	if ( ! is_string( $html ) || '' === $token || ! bld_editlink_form_on( rgar( (array) $form, 'id' ) ) ) {
		return $html;
	}
	if ( ! bld_editlink_check( $token, rgar( $form, 'id' ) ) ) {
		// A bad link must not look like an edit: a fresh submission here would create a new entry.
		return '<div class="bld-editlink-notice gform_validation_errors" role="alert"><p>This edit link has expired or was already used. Ask for a new link to change your entry.</p></div>';
	}
	$field = '<input type="hidden" name="bld_editlink_token" value="' . esc_attr( $token ) . '" />';
	return preg_replace( '#(<form\b[^>]*>)#', '$1' . $field, $html, 1 );
}

/**
 * Before Gravity Forms checks an edit submission: posted values of locked fields are replaced with
 * the saved ones, so a changed price or quantity is never even considered.
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_editlink_lock_posted( $form ) {
	$token = bld_editlink_request_token();
	if ( ! is_array( $form ) || '' === $token || ! isset( $_POST['bld_editlink_token'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return $form;
	}
	$entry = bld_editlink_check( $token, rgar( $form, 'id' ) );
	if ( ! $entry ) {
		return $form;
	}
	$editable = bld_editlink_editable( $form, $entry );
	foreach ( $form['fields'] as $field ) {
		if ( $field->displayOnly || in_array( (int) $field->id, $editable, true ) || in_array( $field->get_input_type(), [ 'fileupload', 'post_image' ], true ) ) {
			continue;
		}
		$inputs = $field->get_entry_inputs();
		foreach ( is_array( $inputs ) ? wp_list_pluck( $inputs, 'id' ) : [ $field->id ] as $id ) {
			$_POST[ 'input_' . str_replace( '.', '_', (string) $id ) ] = wp_slash( (string) rgar( $entry, (string) $id ) );
		}
	}
	return $form;
}

/**
 * On an edit submission: the token must still be valid and the entry free; takes the entry lock.
 *
 * @param mixed $result Validation result.
 * @return mixed
 */
function bld_editlink_validation( $result ) {
	$token = bld_editlink_request_token();
	if ( ! is_array( $result ) || '' === $token || ! isset( $_POST['bld_editlink_token'] ) || ! bld_editlink_form_on( rgars( $result, 'form/id' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return $result;
	}
	global $wpdb;
	$entry = bld_editlink_check( $token, rgars( $result, 'form/id' ) );
	$ok    = $entry && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', 'bld_editlink_' . (int) $entry['id'] ) );
	if ( $ok ) {
		// Checked again now that the lock is held: another save may have just used the link.
		$entry = bld_editlink_check( $token, rgars( $result, 'form/id' ) );
		$ok    = (bool) $entry;
	}
	if ( ! $ok ) {
		$result['is_valid']          = false;
		$GLOBALS['bld_editlink_ctx'] = null;
		add_filter( 'gform_validation_message_' . rgars( $result, 'form/id' ), static fn() => '<div class="gform_validation_errors" role="alert"><p>This edit link has expired, was already used, or the entry is being saved right now. Ask for a new link.</p></div>' );
		return $result;
	}
	$GLOBALS['bld_editlink_ctx'] = [ 'entry' => $entry, 'token' => $token ];
	return $result;
}

/**
 * Saves into the linked entry instead of a new one.
 *
 * @param mixed $entry_id Entry ID chosen so far.
 * @param mixed $form     Form.
 * @return mixed
 */
function bld_editlink_entry_id( $entry_id, $form ) {
	$ctx = $GLOBALS['bld_editlink_ctx'] ?? null;
	if ( $ctx && (int) $ctx['entry']['form_id'] === (int) rgar( (array) $form, 'id' ) ) {
		return (int) $ctx['entry']['id'];
	}
	return $entry_id;
}

/**
 * After the update: puts locked fields back, notes the changes, and uses up the link.
 *
 * @param mixed $entry Saved entry.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_editlink_after_save( $entry, $form ) {
	$ctx = $GLOBALS['bld_editlink_ctx'] ?? null;
	if ( ! $ctx || ! is_array( $entry ) || (int) $entry['id'] !== (int) $ctx['entry']['id'] ) {
		return $entry;
	}
	$before   = $ctx['entry'];
	$editable = bld_editlink_editable( $form, $before );
	$changes  = [];
	foreach ( $form['fields'] as $field ) {
		if ( $field->displayOnly ) {
			continue;
		}
		$inputs = $field->get_entry_inputs();
		$ids    = is_array( $inputs ) ? array_map( static fn( $i ) => (string) $i['id'], $inputs ) : [ (string) $field->id ];
		if ( ! in_array( (int) $field->id, $editable, true ) ) {
			foreach ( $ids as $id ) {
				if ( (string) rgar( $entry, $id ) !== (string) rgar( $before, $id ) ) {
					GFAPI::update_entry_field( $entry['id'], $id, (string) rgar( $before, $id ) );
					$entry[ $id ] = rgar( $before, $id );
				}
			}
			continue;
		}
		$old = trim( wp_strip_all_tags( (string) GFCommon::get_lead_field_display( $field, GFFormsModel::get_lead_field_value( $before, $field ), $before, true, 'text' ) ) );
		$new = trim( wp_strip_all_tags( (string) GFCommon::get_lead_field_display( $field, GFFormsModel::get_lead_field_value( $entry, $field ), $entry, true, 'text' ) ) );
		if ( $old !== $new ) {
			$changes[] = sprintf( '%s: was "%s", now "%s"', GFCommon::get_label( $field ), $old, $new );
		}
	}
	GFAPI::add_note( $entry['id'], 0, 'Edit link', $changes ? "Edited from a secure link:\n" . implode( "\n", $changes ) : 'Saved from a secure link with no changes.', 'bld_editlink', 'success' );
	if ( BLD_EDITLINK_SINGLE_USE ) {
		gform_update_meta( $entry['id'], 'bld_editlink_v', wp_generate_password( 16, false ) );
	}
	return $entry;
}

/** Releases the entry lock at the end of the request. */
function bld_editlink_release() {
	$ctx = $GLOBALS['bld_editlink_ctx'] ?? null;
	if ( $ctx ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'bld_editlink_' . (int) $ctx['entry']['id'] ) );
	}
}

/** Mutes notifications during an edit unless the config sends them. */
function bld_editlink_mute_notifications( $disabled, $notification, $form, $entry ) {
	$ctx = $GLOBALS['bld_editlink_ctx'] ?? null;
	return ( $ctx && ! BLD_EDITLINK_NOTIFY && is_array( $entry ) && (int) rgar( $entry, 'id' ) === (int) $ctx['entry']['id'] ) ? true : $disabled;
}

/** Skips feeds during an edit unless the config runs them. */
function bld_editlink_mute_feeds( $feeds, $entry, $form ) {
	$ctx = $GLOBALS['bld_editlink_ctx'] ?? null;
	return ( $ctx && ! BLD_EDITLINK_RUN_FEEDS && is_array( $entry ) && (int) rgar( $entry, 'id' ) === (int) $ctx['entry']['id'] ) ? [] : $feeds;
}
