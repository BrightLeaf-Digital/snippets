<?php
/**
 * Validation Rules Builder for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_rules_index
 * @cleanup-on delete
 *
 * GOAL:
 * Add validation rules to Gravity Forms fields without code: unique values (in the form, in past
 * entries, across forms), a value that must exist in another form, length limits, allowed or
 * blocked email domains, matching fields, conditional required fields, complete list rows, and
 * 36 ready-made formats such as IBAN, VAT numbers, postcodes and national ID numbers.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_RULES_CAPABILITY`: the capability needed to open Forms then Validation Rules. Default
 *   'gravityforms_edit_forms'.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - In the form editor, select a field and open its Validation Rules tab. Add a rule, choose its
 *   type and settings, and optionally type your own error message.
 * - Rules run on the server when the form is submitted, in order; the first rule that fails shows
 *   its message under the field. Empty fields are left to the field's Required setting, except
 *   for "Required when another field has a value" and "List: every column filled".
 * - Forms then Validation Rules lists every rule on the site and switches rule types on or off.
 *
 * FEATURES:
 * - Format presets (presets): 36 formats with their own messages: IBAN, EU VAT, SWIFT/BIC, ABA
 *   routing, US EIN, ZIP and phone, UK postcode, sort code, NI and company numbers, Canadian
 *   postcode, Australian ABN, TFN and postcode, New Zealand IRD, Israeli ID and phone, Indian
 *   PAN, GSTIN and PIN, Brazilian CPF and CNPJ, and more.
 * - Unique against past entries (unique): the value must not appear in earlier entries of this
 *   field or of fields in other forms, optionally only together with other fields (for example
 *   name, number and date all matching) and only within the last N days.
 * - Different from other fields (unique_fields): no two of the chosen fields share a value.
 * - Must exist in another form (exists): for example a member number or invitation code.
 * - Character and word limits (length).
 * - Email domains (email_domain): only allow some domains, or block some, and block throwaway
 *   address services.
 * - Must match another field (matches): for example a second "confirm" field.
 * - Required when another field has a value (required_if), or a given value.
 * - List fields: every column filled (list_columns) in each row that has any value.
 * - Lookups in past entries use one indexed database query per rule, however many entries there
 *   are; only active entries count. Fields hidden by conditional logic are not checked.
 *
 * FILTERS:
 * - `bld_rules_types` ( array $types ): add or change rule types. Each type has a label, a
 *   module, its settings (params) and a check callable that returns true or a message.
 * - `bld_rules_result` ( true|string $result, array $rule, mixed $value, GF_Field $field, array
 *   $form ): change a rule's outcome; return true to pass, or a message to fail.
 *
 * NOTES:
 * - Replaces three lite singles, which stand down while their module is on here: "Require a
 *   Value That Is Unique Across Several Forms" (unique), "Require a Value That Exists in Another
 *   Form" (exists) and "Minimum and Maximum Character Limits for Gravity Forms Fields" (length).
 *   Their settings are not moved: add the same rules in the form editor.
 * - Replaces the BLD snippets "Validate form for no duplicate values across X, Y, Z fields" and
 *   "Prevent duplicate submission if multiple fields match existing entries", and offers every
 *   BLD "Validate ..." snippet as a preset with the same check and message.
 * - Rules are saved with the form. The overview's list is rebuilt whenever a form is saved, and
 *   can be rebuilt by hand.
 * - Editing an existing entry (Gravity Flow, GravityView) finds the entry's own value in
 *   uniqueness rules; use those rules on new submissions.
 * - A value that must exist tells visitors whether it exists. For secret codes, add reCAPTCHA.
 * - With GravityOps Live Field Validation, the same rules can run as visitors type (see its
 *   settings).
 */

// === BEGIN CONFIG ===
/**
 * Who can see the overview.
 *
 * @config string Capability needed to open Forms then Validation Rules
 */
const BLD_RULES_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

if ( ! defined( 'BLD_RULES_ACTIVE' ) ) {
	define( 'BLD_RULES_ACTIVE', true );
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_filter( 'gform_field_validation', 'bld_rules_validate', 10, 4 );
		add_filter( 'gform_form_update_meta', 'bld_rules_on_save', 10, 3 );
		add_action( 'gform_after_delete_form', 'bld_rules_on_delete' );
		add_filter( 'gform_field_settings_tabs', 'bld_rules_tab', 10, 2 );
		add_action( 'gform_field_settings_tab_content_bld_rules', 'bld_rules_tab_content' );
		add_action( 'gform_editor_js', 'bld_rules_editor_js' );
		add_action( 'admin_menu', 'bld_rules_menu', 20 );
		add_action( 'admin_post_bld_rules_save', 'bld_rules_save' );
	},
	1
);

/** Module slugs and names. */
function bld_rules_modules() {
	return [
		'presets'       => 'Format presets (IBAN, VAT, postcodes, ID numbers...)',
		'unique'        => 'Unique against past entries and other forms',
		'unique_fields' => 'Different from other fields',
		'exists'        => 'Must exist in another form',
		'length'        => 'Character and word limits',
		'email_domain'  => 'Allowed and blocked email domains',
		'matches'       => 'Must match another field',
		'required_if'   => 'Required when another field has a value',
		'list_columns'  => 'List fields: every column filled',
	];
}

/** The site list: module switches and every rule, for the overview. */
function bld_rules_index() {
	$index = get_option( 'bld_rules_index', [] );
	$index = is_array( $index ) ? $index : [];
	$mods  = [];
	foreach ( array_keys( bld_rules_modules() ) as $slug ) {
		$mods[ $slug ] = isset( $index['modules'][ $slug ] ) ? ! empty( $index['modules'][ $slug ] ) : true;
	}
	return [
		'modules' => $mods,
		'rules'   => is_array( $index['rules'] ?? null ) ? $index['rules'] : [],
	];
}

/** Whether a rule type's module is on (lite singles ask this). All modules start on. */
function bld_rules_module_enabled( $slug ) {
	return ! empty( bld_rules_index()['modules'][ $slug ] );
}

/** Rule types: label, module, settings and check. */
function bld_rules_types() {
	$presets = [];
	foreach ( bld_rules_presets() as $key => $preset ) {
		$presets[ $key ] = $preset['label'];
	}
	$field = static fn( $key, $label ) => [ 'key' => $key, 'label' => $label, 'kind' => 'text' ];
	$types = [
		'preset'         => [ 'label' => 'Format preset', 'module' => 'presets', 'check' => 'bld_rules_check_preset', 'params' => [ [ 'key' => 'preset', 'label' => 'Format', 'kind' => 'select', 'choices' => $presets ] ] ],
		'unique_entries' => [
			'label'  => 'Unique against past entries',
			'module' => 'unique',
			'check'  => 'bld_rules_check_unique_entries',
			'params' => [
				$field( 'sources', 'Also look in other forms (form:field, comma separated)' ),
				$field( 'with', 'Only when these fields of this form also match (field IDs)' ),
				[ 'key' => 'days', 'label' => 'Only entries from the last N days (0 = all)', 'kind' => 'number' ],
			],
		],
		'unique_fields'  => [ 'label' => 'Different from other fields', 'module' => 'unique_fields', 'check' => 'bld_rules_check_unique_fields', 'params' => [ $field( 'fields', 'Field IDs it must differ from (comma separated)' ) ] ],
		'exists'         => [ 'label' => 'Must exist in another form', 'module' => 'exists', 'check' => 'bld_rules_check_exists', 'params' => [ [ 'key' => 'form', 'label' => 'Form ID', 'kind' => 'number' ], $field( 'field', 'Field ID in that form' ) ] ],
		'length'         => [
			'label'  => 'Character and word limits',
			'module' => 'length',
			'check'  => 'bld_rules_check_length',
			'params' => [
				[ 'key' => 'min_chars', 'label' => 'Minimum characters (0 = none)', 'kind' => 'number' ],
				[ 'key' => 'max_chars', 'label' => 'Maximum characters (0 = none)', 'kind' => 'number' ],
				[ 'key' => 'min_words', 'label' => 'Minimum words (0 = none)', 'kind' => 'number' ],
				[ 'key' => 'max_words', 'label' => 'Maximum words (0 = none)', 'kind' => 'number' ],
			],
		],
		'email_domain'   => [
			'label'  => 'Email domains',
			'module' => 'email_domain',
			'check'  => 'bld_rules_check_email_domain',
			'params' => [
				[ 'key' => 'mode', 'label' => 'The domains below are', 'kind' => 'select', 'choices' => [ 'block' => 'Blocked', 'allow' => 'The only ones allowed' ] ],
				[ 'key' => 'domains', 'label' => 'Domains (one per line or comma separated)', 'kind' => 'textarea' ],
				[ 'key' => 'disposable', 'label' => 'Also block throwaway address services', 'kind' => 'checkbox' ],
			],
		],
		'matches'        => [ 'label' => 'Must match another field', 'module' => 'matches', 'check' => 'bld_rules_check_matches', 'params' => [ $field( 'field', 'Field ID to match' ) ] ],
		'required_if'    => [ 'label' => 'Required when another field has a value', 'module' => 'required_if', 'check' => 'bld_rules_check_required_if', 'params' => [ $field( 'field', 'Field ID' ), $field( 'value', 'Only when it is this value (empty = any value)' ) ] ],
		'list_columns'   => [ 'label' => 'List: every column filled', 'module' => 'list_columns', 'check' => 'bld_rules_check_list_columns', 'params' => [ $field( 'columns', 'Column numbers (comma separated, empty = all)' ) ] ],
	];
	return (array) apply_filters( 'bld_rules_types', $types );
}

/**
 * Runs a field's rules (gform_field_validation).
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_rules_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) || empty( $field->bldRules ) || ! is_array( $field->bldRules ) ) {
		return $result;
	}
	$types = bld_rules_types();
	foreach ( $field->bldRules as $rule ) {
		$type = is_array( $rule ) ? (string) ( $rule['type'] ?? '' ) : '';
		if ( ! isset( $types[ $type ] ) || ! bld_rules_module_enabled( (string) ( $types[ $type ]['module'] ?? '' ) ) || ! is_callable( $types[ $type ]['check'] ) ) {
			continue;
		}
		$params  = is_array( $rule['params'] ?? null ) ? $rule['params'] : [];
		$outcome = call_user_func( $types[ $type ]['check'], $value, $params, $field, $form );
		$outcome = apply_filters( 'bld_rules_result', $outcome, $rule, $value, $field, $form );
		if ( true !== $outcome ) {
			$custom             = trim( (string) ( $rule['message'] ?? '' ) );
			$result['is_valid'] = false;
			$result['message']  = '' !== $custom ? wp_kses_post( $custom ) : (string) $outcome;
			return $result;
		}
	}
	return $result;
}

/** A field's value as one trimmed string, or null when the field holds several values. */
function bld_rules_scalar( $value, $field ) {
	if ( is_array( $value ) ) {
		// An email field with a confirmation input sends [ email, confirmation ].
		if ( 'email' !== $field->get_input_type() ) {
			return null;
		}
		$value = reset( $value );
	}
	if ( ! is_scalar( $value ) ) {
		return null;
	}
	// Pasted values often carry non-breaking spaces.
	return trim( str_replace( [ "\u{00A0}", "\u{202F}" ], ' ', (string) $value ) );
}

/** A value as Gravity Forms stores it, for entry lookups (dates become Y-m-d). */
function bld_rules_db_value( $value, $field ) {
	$value = bld_rules_scalar( $value, $field );
	if ( null !== $value && '' !== $value && 'date' === $field->get_input_type() ) {
		$date  = GFCommon::parse_date( $value, $field->dateFormat ? $field->dateFormat : 'mdy' );
		$value = empty( $date['year'] ) ? $value : sprintf( '%04d-%02d-%02d', $date['year'], $date['month'], $date['day'] );
	}
	return $value;
}

/** A value for comparing fields: several inputs are joined with "|", case is ignored. */
function bld_rules_compare_value( $value, $field ) {
	$parts = is_array( $value ) ? $value : [ $value ];
	$parts = array_map( static fn( $v ) => is_scalar( $v ) ? trim( (string) $v ) : '', $parts );
	return mb_strtolower( implode( '|', array_filter( $parts, 'strlen' ) ) );
}

/** IDs from a comma-separated setting, keeping input IDs such as 3.2. */
function bld_rules_ids( $text ) {
	return array_values( array_filter( array_map( 'trim', preg_split( '/[\s,]+/', (string) $text ) ), static fn( $id ) => 1 === preg_match( '/^\d+(\.\d+)?$/', $id ) ) );
}

/** Another field of the form and whether it is shown; null when missing. */
function bld_rules_other( $form, $id ) {
	$other = GFAPI::get_field( $form, (int) $id );
	if ( ! $other ) {
		return null;
	}
	return [ 'field' => $other, 'value' => GFFormsModel::get_field_value( $other ), 'hidden' => GFFormsModel::is_field_hidden( $form, $other, [] ) ];
}

/** Preset check. */
function bld_rules_check_preset( $value, $p, $field ) {
	$value  = bld_rules_scalar( $value, $field );
	$preset = bld_rules_presets()[ (string) ( $p['preset'] ?? '' ) ] ?? null;
	if ( null === $value || '' === $value || ! $preset ) {
		return true;
	}
	return call_user_func( $preset['check'], $value ) ? true : $preset['message'];
}

/** Unique against past entries: one indexed query, alone or together with other fields. */
function bld_rules_check_unique_entries( $value, $p, $field, $form ) {
	global $wpdb;
	$value = bld_rules_db_value( $value, $field );
	if ( null === $value || '' === $value ) {
		return true;
	}
	$table = GFFormsModel::get_entry_table_name();
	$meta  = GFFormsModel::get_entry_meta_table_name();
	$days  = absint( $p['days'] ?? 0 );
	$since = $days ? gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) : '';
	$with  = bld_rules_ids( $p['with'] ?? '' );
	if ( $with ) {
		$joins = " INNER JOIN {$meta} m0 ON m0.entry_id = e.id AND m0.meta_key = %s AND m0.meta_value = %s";
		$args  = [ (string) $field->id, $value ];
		foreach ( $with as $i => $id ) {
			$other = bld_rules_other( $form, $id );
			$ov    = $other ? bld_rules_db_value( $other['value'], $other['field'] ) : null;
			if ( null === $ov || '' === $ov ) {
				return true;
			}
			$n      = $i + 1;
			$joins .= " INNER JOIN {$meta} m{$n} ON m{$n}.entry_id = e.id AND m{$n}.meta_key = %s AND m{$n}.meta_value = %s";
			array_push( $args, (string) (int) $id, $ov );
		}
		$sql    = "SELECT 1 FROM {$table} e{$joins} WHERE e.form_id = %d AND e.status = 'active'";
		$args[] = (int) $form['id'];
	} else {
		$where = [ '( m.form_id = %d AND m.meta_key = %s )' ];
		$args  = [ (int) $form['id'], (string) $field->id ];
		foreach ( preg_split( '/[\s,]+/', (string) ( $p['sources'] ?? '' ) ) as $pair ) {
			if ( 1 === preg_match( '/^(\d+):(\d+(?:\.\d+)?)$/', trim( $pair ), $m ) ) {
				$where[] = '( m.form_id = %d AND m.meta_key = %s )';
				array_push( $args, (int) $m[1], $m[2] );
			}
		}
		$sql    = "SELECT 1 FROM {$meta} m INNER JOIN {$table} e ON e.id = m.entry_id WHERE ( " . implode( ' OR ', $where ) . " ) AND m.meta_value = %s AND e.status = 'active'";
		$args[] = $value;
	}
	if ( $since ) {
		$sql   .= ' AND e.date_created >= %s';
		$args[] = $since;
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from placeholders above.
	return $wpdb->get_var( $wpdb->prepare( $sql . ' LIMIT 1', $args ) ) ? 'This value has already been used.' : true;
}

/** Different from other fields of the same submission. */
function bld_rules_check_unique_fields( $value, $p, $field, $form ) {
	$mine = bld_rules_compare_value( $value, $field );
	if ( '' === $mine ) {
		return true;
	}
	foreach ( bld_rules_ids( $p['fields'] ?? '' ) as $id ) {
		$other = (int) $id === (int) $field->id ? null : bld_rules_other( $form, $id );
		if ( $other && ! $other['hidden'] && $mine === bld_rules_compare_value( $other['value'], $other['field'] ) ) {
			return sprintf( 'This must be different from "%s".', esc_html( GFCommon::get_label( $other['field'] ) ) );
		}
	}
	return true;
}

/** Must exist in another form: one indexed query. */
function bld_rules_check_exists( $value, $p, $field ) {
	global $wpdb;
	$value   = bld_rules_db_value( $value, $field );
	$form_id = absint( $p['form'] ?? 0 );
	$key     = trim( (string) ( $p['field'] ?? '' ) );
	if ( null === $value || '' === $value || ! $form_id || 1 !== preg_match( '/^\d+(\.\d+)?$/', $key ) ) {
		return true;
	}
	$meta  = GFFormsModel::get_entry_meta_table_name();
	$table = GFFormsModel::get_entry_table_name();
	$found = $wpdb->get_var(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from Gravity Forms.
			"SELECT 1 FROM {$meta} m INNER JOIN {$table} e ON e.id = m.entry_id WHERE m.form_id = %d AND m.meta_key = %s AND m.meta_value = %s AND e.status = 'active' LIMIT 1",
			$form_id,
			$key,
			$value
		)
	);
	return $found ? true : 'We could not find this value. Check it and try again.';
}

/** Character and word limits; letters are counted, not bytes. */
function bld_rules_check_length( $value, $p, $field ) {
	$text = bld_rules_scalar( $value, $field );
	if ( null === $text ) {
		return true;
	}
	$text = str_replace( "\r\n", "\n", $text );
	if ( 'textarea' === $field->get_input_type() && ! empty( $field->useRichTextEditor ) ) {
		$text = trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) );
	}
	if ( '' === $text ) {
		return true;
	}
	$chars = mb_strlen( $text, 'UTF-8' );
	$words = count( preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) );
	$lim   = array_map( 'absint', [ $p['min_chars'] ?? 0, $p['max_chars'] ?? 0, $p['min_words'] ?? 0, $p['max_words'] ?? 0 ] );
	if ( $lim[1] && $chars > $lim[1] ) {
		return sprintf( 'Enter no more than %d characters (now %d).', $lim[1], $chars );
	}
	if ( $lim[0] && $chars < $lim[0] ) {
		return sprintf( 'Enter at least %d characters (now %d).', $lim[0], $chars );
	}
	if ( $lim[3] && $words > $lim[3] ) {
		return sprintf( 'Use no more than %d words (now %d).', $lim[3], $words );
	}
	if ( $lim[2] && $words < $lim[2] ) {
		return sprintf( 'Use at least %d words (now %d).', $lim[2], $words );
	}
	return true;
}

/** Allowed or blocked email domains, plus throwaway address services. */
function bld_rules_check_email_domain( $value, $p, $field ) {
	$email  = (string) bld_rules_scalar( $value, $field );
	$domain = strtolower( trim( (string) substr( (string) strrchr( $email, '@' ), 1 ) ) );
	if ( '' === $domain ) {
		return true;
	}
	$in   = static fn( $list ) => (bool) array_filter( $list, static fn( $d ) => $domain === $d || str_ends_with( $domain, '.' . $d ) );
	$list = array_values( array_filter( array_map( static fn( $d ) => strtolower( trim( $d, " \t\n\r.@" ) ), preg_split( '/[\s,]+/', (string) ( $p['domains'] ?? '' ) ) ) ) );
	if ( ! empty( $p['disposable'] ) && $in( bld_rules_disposable() ) ) {
		return 'Please use a permanent email address, not a throwaway one.';
	}
	if ( 'allow' === ( $p['mode'] ?? 'block' ) ? ( $list && ! $in( $list ) ) : $in( $list ) ) {
		return 'Please use an email address from a different domain.';
	}
	return true;
}

/** Common throwaway address services. */
function bld_rules_disposable() {
	return [ '10minutemail.com', '33mail.com', 'burnermail.io', 'discard.email', 'dispostable.com', 'emailfake.com', 'emailondeck.com', 'fakeinbox.com', 'getnada.com', 'grr.la', 'guerrillamail.com', 'guerrillamailblock.com', 'inboxkitten.com', 'mailcatch.com', 'maildrop.cc', 'mailinator.com', 'mailnesia.com', 'mintemail.com', 'moakt.com', 'mohmal.com', 'mytemp.email', 'sharklasers.com', 'spamgourmet.com', 'temp-mail.org', 'tempmail.net', 'tempmailo.com', 'tempr.email', 'throwawaymail.com', 'trashmail.com', 'yopmail.com' ];
}

/** Must match another field (emails ignore letter case). */
function bld_rules_check_matches( $value, $p, $field, $form ) {
	$mine  = bld_rules_scalar( $value, $field );
	$other = bld_rules_other( $form, $p['field'] ?? 0 );
	if ( null === $mine || '' === $mine || ! $other || $other['hidden'] ) {
		return true;
	}
	$theirs = (string) bld_rules_scalar( $other['value'], $other['field'] );
	$same   = 'email' === $field->get_input_type() ? 0 === strcasecmp( $mine, $theirs ) : $mine === $theirs;
	return $same ? true : sprintf( 'This does not match "%s".', esc_html( GFCommon::get_label( $other['field'] ) ) );
}

/** Required when another (shown) field has a value, or a given value. */
function bld_rules_check_required_if( $value, $p, $field, $form ) {
	$other = bld_rules_other( $form, $p['field'] ?? 0 );
	if ( ! $other || $other['hidden'] ) {
		return true;
	}
	$want   = mb_strtolower( trim( (string) ( $p['value'] ?? '' ) ) );
	$values = array_map( static fn( $v ) => mb_strtolower( trim( (string) $v ) ), is_array( $other['value'] ) ? $other['value'] : [ $other['value'] ] );
	$values = array_filter( $values, 'strlen' );
	$met    = '' === $want ? (bool) $values : in_array( $want, $values, true );
	return ( $met && '' === bld_rules_compare_value( $value, $field ) ) ? 'This field is required.' : true;
}

/** List fields: in every row with any value, the chosen columns are filled. */
function bld_rules_check_list_columns( $value, $p, $field ) {
	if ( ! is_array( $value ) || 'list' !== $field->get_input_type() ) {
		return true;
	}
	$want = array_map( 'intval', bld_rules_ids( $p['columns'] ?? '' ) );
	foreach ( $value as $row ) {
		$cells = array_values( array_map( static fn( $c ) => is_scalar( $c ) ? trim( (string) $c ) : '', is_array( $row ) ? $row : [ $row ] ) );
		if ( ! array_filter( $cells, 'strlen' ) ) {
			continue;
		}
		foreach ( $cells as $i => $cell ) {
			if ( '' === $cell && ( ! $want || in_array( $i + 1, $want, true ) ) ) {
				return 'Fill in every column of each row.';
			}
		}
	}
	return true;
}

/**
 * Cleans the rules when a form is saved and updates the overview list (gform_form_update_meta).
 *
 * @param mixed $meta      Form meta.
 * @param mixed $form_id   Form ID.
 * @param mixed $meta_name Meta column.
 * @return mixed
 */
function bld_rules_on_save( $meta, $form_id, $meta_name ) {
	if ( 'display_meta' !== $meta_name || ! is_array( $meta ) || empty( $meta['fields'] ) || ! is_array( $meta['fields'] ) ) {
		return $meta;
	}
	$types = bld_rules_types();
	$found = [];
	foreach ( $meta['fields'] as $i => $field ) {
		$rules = is_object( $field ) ? ( $field->bldRules ?? null ) : ( $field['bldRules'] ?? null );
		if ( null === $rules ) {
			continue;
		}
		$clean = [];
		foreach ( array_slice( is_array( $rules ) ? $rules : [], 0, 20 ) as $rule ) {
			$type = is_array( $rule ) ? sanitize_key( (string) ( $rule['type'] ?? '' ) ) : '';
			if ( ! isset( $types[ $type ] ) ) {
				continue;
			}
			$params = [];
			foreach ( (array) ( $types[ $type ]['params'] ?? [] ) as $param ) {
				$v = $rule['params'][ $param['key'] ] ?? '';
				if ( 'number' === $param['kind'] ) {
					$v = absint( $v );
				} elseif ( 'checkbox' === $param['kind'] ) {
					$v = ! empty( $v ) && 'false' !== $v;
				} elseif ( 'select' === $param['kind'] ) {
					$v = isset( $param['choices'][ (string) $v ] ) ? (string) $v : (string) array_key_first( $param['choices'] );
				} else {
					$v = mb_substr( sanitize_textarea_field( (string) $v ), 0, 2000 );
				}
				$params[ $param['key'] ] = $v;
			}
			$clean[] = [ 'type' => $type, 'params' => $params, 'message' => wp_kses_post( mb_substr( (string) ( $rule['message'] ?? '' ), 0, 300 ) ) ];
			$found[] = [ 'field' => (int) ( is_object( $field ) ? $field->id : ( $field['id'] ?? 0 ) ), 'label' => wp_strip_all_tags( (string) ( is_object( $field ) ? $field->label : ( $field['label'] ?? '' ) ) ), 'type' => $type, 'params' => $params ];
		}
		if ( is_object( $field ) ) {
			$field->bldRules = $clean;
		} else {
			$meta['fields'][ $i ]['bldRules'] = $clean;
		}
	}
	bld_rules_index_form( (int) $form_id, $found, (string) ( $meta['title'] ?? '' ) );
	return $meta;
}

/** Stores one form's rules in the overview list. */
function bld_rules_index_form( $form_id, $rules, $title ) {
	$index = bld_rules_index();
	if ( $rules ) {
		$index['rules'][ $form_id ] = [ 'title' => wp_strip_all_tags( $title ), 'rules' => $rules ];
	} else {
		unset( $index['rules'][ $form_id ] );
	}
	update_option( 'bld_rules_index', $index, false );
}

/** Drops a deleted form from the overview list (gform_after_delete_form). */
function bld_rules_on_delete( $form_id ) {
	bld_rules_index_form( (int) $form_id, [], '' );
}

/** Adds the Validation Rules tab to field settings (gform_field_settings_tabs). */
function bld_rules_tab( $tabs, $form ) {
	$tabs[] = [ 'id' => 'bld_rules', 'title' => 'Validation Rules', 'toggle_classes' => [], 'body_classes' => [] ];
	return $tabs;
}

/** The tab's content; the editor script fills the list. */
function bld_rules_tab_content() {
	echo '<li class="bld_rules_setting field_setting"><p>Rules run when the form is submitted, in order. The first one that fails shows its message. Empty fields are left to Required.</p><div id="bld_rules_list" aria-live="polite"></div><button type="button" class="button" id="bld_rules_add">Add rule</button></li>';
}

/** Editor script: shows the tab for most field types and edits the field's bldRules property. */
function bld_rules_editor_js() {
	$types = [];
	foreach ( bld_rules_types() as $key => $type ) {
		if ( bld_rules_module_enabled( (string) ( $type['module'] ?? '' ) ) ) {
			$types[ $key ] = [ 'label' => (string) $type['label'], 'params' => array_values( (array) ( $type['params'] ?? [] ) ) ];
		}
	}
	$cfg = [
		'types' => $types,
		'skip'  => [ 'page', 'section', 'html', 'captcha', 'form' ],
	];
	?>
	<script>
	(function ($) {
		const cfg = <?php echo wp_json_encode( $cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
		const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
		const first = Object.keys(cfg.types)[0] || '';
		let rules = [];
		Object.keys(window.fieldSettings || {}).forEach((type) => {
			if (!cfg.skip.includes(type)) {
				window.fieldSettings[type] += ', .bld_rules_setting';
			}
		});
		const save = () => SetFieldProperty('bldRules', JSON.parse(JSON.stringify(rules)));
		const param = (i, p, value) => {
			const id = `bld_rule_${i}_${p.key}`;
			const data = `data-i="${i}" data-p="${esc(p.key)}"`;
			if (p.kind === 'checkbox') {
				return `<p><label><input type="checkbox" id="${id}" ${data}${value ? ' checked' : ''}> ${esc(p.label)}</label></p>`;
			}
			let input;
			if (p.kind === 'select') {
				input = `<select id="${id}" ${data}>` + Object.entries(p.choices).map(([k, label]) => `<option value="${esc(k)}"${String(value) === k ? ' selected' : ''}>${esc(label)}</option>`).join('') + '</select>';
			} else if (p.kind === 'textarea') {
				input = `<textarea id="${id}" ${data} rows="3" class="fieldwidth-3">${esc(value)}</textarea>`;
			} else {
				input = `<input type="${p.kind === 'number' ? 'number' : 'text'}" min="0" id="${id}" ${data} value="${esc(value)}" class="fieldwidth-3">`;
			}
			return `<p><label for="${id}">${esc(p.label)}</label>${input}</p>`;
		};
		const render = () => {
			const list = document.getElementById('bld_rules_list');
			if (!list) {
				return;
			}
			list.innerHTML = rules.length ? '' : '<p class="bld-rules-empty">No rules on this field yet.</p>';
			rules.forEach((rule, i) => {
				const type = cfg.types[rule.type];
				const box = document.createElement('fieldset');
				box.className = 'bld-rule';
				const options = Object.entries(cfg.types).map(([k, t]) => `<option value="${esc(k)}"${k === rule.type ? ' selected' : ''}>${esc(t.label)}</option>`).join('');
				box.innerHTML = `<legend>Rule ${i + 1}</legend>`
					+ `<p><label for="bld_rule_${i}_type">Rule type</label><select id="bld_rule_${i}_type" data-i="${i}" data-k="type">${type ? '' : '<option value="">(switched off)</option>'}${options}</select></p>`
					+ (type ? type.params.map((p) => param(i, p, (rule.params || {})[p.key])).join('') : '')
					+ `<p><label for="bld_rule_${i}_message">Error message (optional)</label><input type="text" id="bld_rule_${i}_message" data-i="${i}" data-k="message" value="${esc(rule.message)}" class="fieldwidth-3"></p>`
					+ `<p><button type="button" class="button bld-rule-remove" data-i="${i}">Remove rule ${i + 1}</button></p>`;
				list.appendChild(box);
			});
		};
		const update = (el) => {
			const i = Number(el.dataset.i);
			if (!rules[i]) {
				return;
			}
			if (el.dataset.k === 'type') {
				rules[i] = { type: el.value, params: {}, message: rules[i].message || '' };
				save();
				render();
				document.getElementById(`bld_rule_${i}_type`)?.focus();
				return;
			}
			if (el.dataset.k === 'message') {
				rules[i].message = el.value;
			} else if (el.dataset.p) {
				rules[i].params = rules[i].params || {};
				rules[i].params[el.dataset.p] = el.type === 'checkbox' ? el.checked : el.value;
			}
			save();
		};
		$(document).on('gform_load_field_settings', (event, field) => {
			rules = Array.isArray(field.bldRules) ? JSON.parse(JSON.stringify(field.bldRules)) : [];
			render();
		});
		// The editor stops some events inside the settings panel, so listen on the tab itself.
		$(() => {
			$('#bld_rules_list').on('change input', '[data-i]', (event) => update(event.currentTarget));
			$('#bld_rules_list').on('click', '.bld-rule-remove', (event) => {
				event.preventDefault();
				rules.splice(Number(event.currentTarget.dataset.i), 1);
				save();
				render();
				document.getElementById('bld_rules_add')?.focus();
			});
			$('#bld_rules_add').on('click', (event) => {
				event.preventDefault();
				rules.push({ type: first, params: {}, message: '' });
				save();
				render();
				document.getElementById(`bld_rule_${rules.length - 1}_type`)?.focus();
			});
		});
	})(jQuery);
	</script>
	<?php
}

/** Forms then Validation Rules. */
function bld_rules_menu() {
	// Gravity Forms gives administrators its capabilities through gform_full_access.
	$cap = current_user_can( 'gform_full_access' ) ? 'gform_full_access' : BLD_RULES_CAPABILITY;
	add_submenu_page( 'gf_edit_forms', 'Validation Rules', 'Validation Rules', $cap, 'bld-rules', 'bld_rules_page' );
}

/** A rule's settings in a few words, for the overview. */
function bld_rules_summary( $type, $params ) {
	if ( 'preset' === $type ) {
		return (string) ( bld_rules_presets()[ $params['preset'] ?? '' ]['label'] ?? '' );
	}
	$parts = [];
	foreach ( (array) $params as $key => $value ) {
		if ( '' !== (string) $value && false !== $value && 0 !== $value ) {
			$parts[] = $key . ': ' . ( true === $value ? 'yes' : preg_replace( '/\s+/', ' ', (string) $value ) );
		}
	}
	return implode( '; ', $parts );
}

/** The overview screen. */
function bld_rules_page() {
	if ( ! GFCommon::current_user_can_any( BLD_RULES_CAPABILITY ) ) {
		wp_die( 'You do not have permission to see validation rules.', 403 );
	}
	$index = bld_rules_index();
	$types = bld_rules_types();
	echo '<div class="wrap"><h1>Validation Rules</h1>';
	if ( isset( $_GET['bld_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- notice only.
		echo '<div class="notice notice-success"><p>Saved.</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_rules_save' );
	echo '<input type="hidden" name="action" value="bld_rules_save" /><input type="hidden" name="do" value="modules" /><h2>Rule types</h2><fieldset><legend class="screen-reader-text">Rule types</legend>';
	foreach ( bld_rules_modules() as $slug => $label ) {
		printf( '<p><label><input type="checkbox" name="modules[%1$s]" value="1"%2$s /> %3$s</label></p>', esc_attr( $slug ), checked( $index['modules'][ $slug ], true, false ), esc_html( $label ) );
	}
	echo '</fieldset><p class="description">A rule type that is switched off is skipped everywhere; its rules stay on the fields.</p>';
	submit_button( 'Save rule types' );
	echo '</form><h2>Rules on this site</h2>';
	if ( ! $index['rules'] ) {
		echo '<p>No field has a rule yet. Add one in the form editor: select a field, then open its Validation Rules tab.</p>';
	} else {
		echo '<table class="widefat striped"><thead><tr><th scope="col">Form</th><th scope="col">Field</th><th scope="col">Rule</th><th scope="col">Settings</th></tr></thead><tbody>';
		foreach ( $index['rules'] as $form_id => $form ) {
			foreach ( (array) ( $form['rules'] ?? [] ) as $rule ) {
				$type = (string) ( $rule['type'] ?? '' );
				$off  = isset( $types[ $type ] ) && ! bld_rules_module_enabled( (string) $types[ $type ]['module'] ) ? ' (switched off)' : '';
				printf(
					'<tr><td><a href="%1$s">%2$s</a></td><td>%3$s</td><td>%4$s</td><td>%5$s</td></tr>',
					esc_url( admin_url( 'admin.php?page=gf_edit_forms&id=' . (int) $form_id ) ),
					esc_html( (string) ( $form['title'] ?? '' ) . ' (' . (int) $form_id . ')' ),
					esc_html( (string) ( $rule['label'] ?? '' ) . ' (' . (int) ( $rule['field'] ?? 0 ) . ')' ),
					esc_html( (string) ( $types[ $type ]['label'] ?? $type ) . $off ),
					esc_html( bld_rules_summary( $type, (array) ( $rule['params'] ?? [] ) ) )
				);
			}
		}
		echo '</tbody></table>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_rules_save' );
	echo '<input type="hidden" name="action" value="bld_rules_save" /><input type="hidden" name="do" value="rebuild" />';
	submit_button( 'Rebuild the list from all forms', 'secondary' );
	echo '</form><p><a href="https://brightleafdigital.io/code/">Help</a></p></div>';
}

/** Saves the rule types, or rebuilds the list from every form. */
function bld_rules_save() {
	check_admin_referer( 'bld_rules_save' );
	if ( ! GFCommon::current_user_can_any( BLD_RULES_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change validation rules.', 403 );
	}
	$index = bld_rules_index();
	if ( 'rebuild' === sanitize_key( (string) ( $_POST['do'] ?? '' ) ) ) {
		$index['rules'] = [];
		update_option( 'bld_rules_index', $index, false );
		foreach ( GFAPI::get_forms( null ) as $form ) {
			$found = [];
			foreach ( (array) $form['fields'] as $field ) {
				foreach ( is_array( $field->bldRules ?? null ) ? $field->bldRules : [] as $rule ) {
					$found[] = [ 'field' => (int) $field->id, 'label' => wp_strip_all_tags( (string) $field->label ), 'type' => sanitize_key( (string) ( $rule['type'] ?? '' ) ), 'params' => (array) ( $rule['params'] ?? [] ) ];
				}
			}
			bld_rules_index_form( (int) $form['id'], $found, (string) $form['title'] );
		}
	} else {
		$posted = (array) ( $_POST['modules'] ?? [] );
		foreach ( array_keys( bld_rules_modules() ) as $slug ) {
			$index['modules'][ $slug ] = ! empty( $posted[ $slug ] );
		}
		update_option( 'bld_rules_index', $index, false );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=bld-rules&bld_saved=1' ) );
	exit;
}

/**
 * Format presets from the BrightLeaf validator library: key => label, message and check. Each
 * check takes a trimmed, non-empty string and returns true when it is valid. Generated from the
 * BLD "Validate ..." snippets; the checks are theirs, unchanged.
 *
 * @return array
 */
function bld_rules_presets() {
	static $presets = null;
	if ( null !== $presets ) {
		return $presets;
	}
	$presets = [
		'aba_routing' => [
			'label'   => 'ABA Routing Number',
			'message' => 'Please enter a valid 9-digit routing number.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/[ -]+/', '', $value );
				if ( ! preg_match( '/^[0-9]{9}$/', $d ) ) {
					return false; }
				$sum = 3 * ( $d[0] + $d[3] + $d[6] ) + 7 * ( $d[1] + $d[4] + $d[7] ) + ( $d[2] + $d[5] + $d[8] );
				return 0 === $sum % 10 && '000000000' !== $d;
			},
		],
		'au_abn' => [
			'label'   => 'Australian ABN',
			'message' => 'Please enter a valid 11-digit ABN.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/ +/', '', $value );
				if ( ! preg_match( '/^[1-9][0-9]{10}$/', $d ) ) {
					return false; }
				$w   = [ 10, 1, 3, 5, 7, 9, 11, 13, 15, 17, 19 ];
				$sum = 0;
				for ( $i = 0; $i < 11; $i++ ) {
					$sum += ( (int) $d[ $i ] - ( 0 === $i ? 1 : 0 ) ) * $w[ $i ]; }
				return 0 === $sum % 89;
			},
		],
		'au_postcode' => [
			'label'   => 'Australian Postcode',
			'message' => 'Please enter a valid 4-digit Australian postcode.',
			'check'   => static function ( $value ) {
				return 1 === preg_match( '/^(0[289][0-9]{2}|[1-9][0-9]{3})$/', $value );
			},
		],
		'au_tfn' => [
			'label'   => 'Australian TFN',
			'message' => 'Please enter a valid TFN.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/ +/', '', $value );
				if ( ! preg_match( '/^[0-9]{8,9}$/', $d ) ) {
					return false; }
				$w   = 9 === strlen( $d ) ? [ 1, 4, 3, 7, 5, 8, 6, 9, 10 ] : [ 10, 7, 8, 4, 6, 3, 5, 1 ];
				$sum = 0;
				foreach ( $w as $i => $weight ) {
					$sum += (int) $d[ $i ] * $weight; }
				return 0 === $sum % 11 && 0 !== (int) $d;
			},
		],
		'br_cnpj' => [
			'label'   => 'Brazilian CNPJ',
			'message' => 'Please enter a valid CNPJ.',
			'check'   => static function ( $value ) {
				$d = strtoupper( preg_replace( '/[\s.\/-]+/', '', $value ) );
				if ( ! preg_match( '/^[0-9A-Z]{12}[0-9]{2}$/', $d ) || preg_match( '/^([0-9])\1{13}$/', $d ) ) {
					return false;
				}
				$weights = [ 6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2 ];
				for ( $t = 12; $t < 14; $t++ ) {
					$sum = 0;
					$w   = array_slice( $weights, 13 - $t );
					for ( $i = 0; $i < $t; $i++ ) {
						// Each character counts as its ASCII code minus 48: digits keep their value, A is 17.
						$sum += ( ord( $d[ $i ] ) - 48 ) * $w[ $i ];
					}
					$r = $sum % 11;
					if ( ( $r < 2 ? 0 : 11 - $r ) !== (int) $d[ $t ] ) {
						return false;
					}
				}
				return true;
			},
		],
		'br_cpf' => [
			'label'   => 'Brazilian CPF',
			'message' => 'Please enter a valid CPF.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/[ .-]+/', '', $value );
				if ( ! preg_match( '/^[0-9]{11}$/', $d ) || preg_match( '/^([0-9])\1{10}$/', $d ) ) {
					return false; }
				for ( $t = 9; $t < 11; $t++ ) {
					$sum = 0;
					for ( $i = 0; $i < $t; $i++ ) {
						$sum += (int) $d[ $i ] * ( $t + 1 - $i ); }
					$check = ( ( 10 * $sum ) % 11 ) % 10;
					if ( (int) $d[ $t ] !== $check ) {
						return false; }
				}
				return true;
			},
		],
		'ca_postal' => [
			'label'   => 'Canadian Postal Code',
			'message' => 'Please enter a valid Canadian postal code, for example K1A 0B1.',
			'check'   => static function ( $value ) {
				$v = strtoupper( trim( $value ) );
				return 1 === preg_match( '/^[ABCEGHJ-NPRSTVXY][0-9][ABCEGHJ-NPRSTV-Z] ?[0-9][ABCEGHJ-NPRSTV-Z][0-9]$/', $v );
			},
		],
		'nl_bsn' => [
			'label'   => 'Dutch BSN',
			'message' => 'Please enter a valid BSN.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/[ .]+/', '', $value );
				if ( ! preg_match( '/^[0-9]{8,9}$/', $d ) ) {
					return false; }
				$d   = str_pad( $d, 9, '0', STR_PAD_LEFT );
				$sum = 0;
				for ( $i = 0; $i < 8; $i++ ) {
					$sum += (int) $d[ $i ] * ( 9 - $i ); }
				$sum -= (int) $d[8];
				return 0 === $sum % 11 && '000000000' !== $d;
			},
		],
		'eu_vat' => [
			'label'   => 'EU VAT number',
			'message' => 'Please enter a VAT number in the right format for its country, starting with the country code.',
			'check'   => static function ( $value ) {
				$v  = strtoupper( preg_replace( '/[\s.-]+/', '', $value ) );
				$p  = [
					'AT' => 'U[0-9]{8}',
					'BE' => '[01][0-9]{9}',
					'BG' => '[0-9]{9,10}',
					'CY' => '[0-9]{8}[A-Z]',
					'CZ' => '[0-9]{8,10}',
					'DE' => '[0-9]{9}',
					'DK' => '[0-9]{8}',
					'EE' => '[0-9]{9}',
					'EL' => '[0-9]{9}',
					'ES' => '[A-Z0-9][0-9]{7}[A-Z0-9]',
					'FI' => '[0-9]{8}',
					'FR' => '[A-HJ-NP-Z0-9]{2}[0-9]{9}',
					'HR' => '[0-9]{11}',
					'HU' => '[0-9]{8}',
					'IE' => '([0-9]{7}[A-W][A-I]?|[0-9][A-Z][0-9]{5}[A-W])',
					'IT' => '[0-9]{11}',
					'LT' => '([0-9]{9}|[0-9]{12})',
					'LU' => '[0-9]{8}',
					'LV' => '[0-9]{11}',
					'MT' => '[0-9]{8}',
					'NL' => '[0-9]{9}B[0-9]{2}',
					'PL' => '[0-9]{10}',
					'PT' => '[0-9]{9}',
					'RO' => '[0-9]{2,10}',
					'SE' => '[0-9]{10}01',
					'SI' => '[0-9]{8}',
					'SK' => '[0-9]{10}',
					'XI' => '([0-9]{9}|[0-9]{12}|GD[0-9]{3}|HA[0-9]{3})',
				];
				$cc = substr( $v, 0, 2 );
				if ( 'GR' === $cc ) {
					$cc = 'EL';
				}
				return isset( $p[ $cc ] ) && 1 === preg_match( '/^' . $p[ $cc ] . '$/', substr( $v, 2 ) );
			},
		],
		'fr_siret' => [
			'label'   => 'French SIREN or SIRET',
			'message' => 'Please enter a valid SIREN (9 digits) or SIRET (14 digits).',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/ +/', '', $value );
				if ( ! preg_match( '/^([0-9]{9}|[0-9]{14})$/', $d ) ) {
					return false; }

				$sum = 0;
				$alt = false;
				for ( $i = strlen( $d ) - 1; $i >= 0; $i-- ) {
					$n = (int) $d[ $i ];
					if ( $alt ) {
						$n *= 2;
						if ( $n > 9 ) {
							$n -= 9; }
					}
					$sum += $n;
					$alt  = ! $alt;
				}

				if ( 0 === $sum % 10 ) {
					return true; }
				return 14 === strlen( $d ) && str_starts_with( $d, '356000000' ) && 0 === array_sum( str_split( $d ) ) % 5;
			},
		],
		'de_postcode' => [
			'label'   => 'German Postcode',
			'message' => 'Please enter a valid 5-digit German postcode.',
			'check'   => static function ( $value ) {
				return 1 === preg_match( '/^(0[1-9]|[1-9][0-9])[0-9]{3}$/', $value );
			},
		],
		'gtin' => [
			'label'   => 'GTIN Barcode Number',
			'message' => 'Please enter a valid barcode number.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/[ -]+/', '', $value );
				if ( ! preg_match( '/^([0-9]{8}|[0-9]{12,14})$/', $d ) ) {
					return false; }
				$sum = 0;
				$len = strlen( $d );
				for ( $i = 0; $i < $len - 1; $i++ ) {
					$sum += (int) $d[ $i ] * ( ( $len - $i ) % 2 === 0 ? 3 : 1 ); }
				return ( 10 - $sum % 10 ) % 10 === (int) $d[ $len - 1 ];
			},
		],
		'hex_color' => [
			'label'   => 'Hex Color Code',
			'message' => 'Please enter a hex colour such as #1a2b3c.',
			'check'   => static function ( $value ) {
				return 1 === preg_match( '/^#?([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value );
			},
		],
		'iban' => [
			'label'   => 'IBAN',
			'message' => 'Please enter a valid IBAN.',
			'check'   => static function ( $value ) {
				$lengths = [
					'AD' => 24, 'AE' => 23, 'AL' => 28, 'AT' => 20, 'AZ' => 28, 'BA' => 20, 'BE' => 16, 'BG' => 22,
					'BH' => 22, 'BI' => 27, 'BR' => 29, 'BY' => 28, 'CH' => 21, 'CR' => 22, 'CY' => 28, 'CZ' => 24,
					'DE' => 22, 'DJ' => 27, 'DK' => 18, 'DO' => 28, 'EE' => 20, 'EG' => 29, 'ES' => 24, 'FI' => 18,
					'FK' => 18, 'FO' => 18, 'FR' => 27, 'GB' => 22, 'GE' => 22, 'GI' => 23, 'GL' => 18, 'GR' => 27,
					'GT' => 28, 'HN' => 28, 'HR' => 21, 'HU' => 28, 'IE' => 22, 'IL' => 23, 'IQ' => 23, 'IS' => 26,
					'IT' => 27, 'JO' => 30, 'KW' => 30, 'KZ' => 20, 'LB' => 28, 'LC' => 32, 'LI' => 21, 'LT' => 20,
					'LU' => 20, 'LV' => 21, 'LY' => 25, 'MC' => 27, 'MD' => 24, 'ME' => 22, 'MK' => 19, 'MN' => 20,
					'MR' => 27, 'MT' => 31, 'MU' => 30, 'NI' => 28, 'NL' => 18, 'NO' => 15, 'OM' => 23, 'PK' => 24,
					'PL' => 28, 'PS' => 29, 'PT' => 25, 'QA' => 29, 'RO' => 24, 'RS' => 22, 'RU' => 33, 'SA' => 24,
					'SC' => 31, 'SD' => 18, 'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27, 'SO' => 23, 'ST' => 25,
					'SV' => 28, 'TL' => 23, 'TN' => 24, 'TR' => 26, 'UA' => 29, 'VA' => 22, 'VG' => 24, 'XK' => 20,
					'YE' => 30,
				];
				$v       = strtoupper( preg_replace( '/[\s-]+/', '', $value ) );
				if ( ! preg_match( '/^([A-Z]{2})[0-9]{2}[A-Z0-9]+$/', $v, $m ) || ! isset( $lengths[ $m[1] ] ) || strlen( $v ) !== $lengths[ $m[1] ] ) {
					return false;
				}
				$moved = substr( $v, 4 ) . substr( $v, 0, 4 );
				$rem   = 0;
				foreach ( str_split( $moved ) as $ch ) {
					$num = preg_match( '/[A-Z]/', $ch ) ? (string) ( ord( $ch ) - 55 ) : $ch;
					foreach ( str_split( $num ) as $digit ) {
						$rem = ( $rem * 10 + (int) $digit ) % 97;
					}
				}
				return 1 === $rem;
			},
		],
		'imei' => [
			'label'   => 'IMEI Number',
			'message' => 'Please enter a valid 15-digit IMEI.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/[ \/-]+/', '', $value );
				if ( ! preg_match( '/^[0-9]{15}$/', $d ) ) {
					return false; }

				$sum = 0;
				$alt = false;
				for ( $i = strlen( $d ) - 1; $i >= 0; $i-- ) {
					$n = (int) $d[ $i ];
					if ( $alt ) {
						$n *= 2;
						if ( $n > 9 ) {
							$n -= 9; }
					}
					$sum += $n;
					$alt  = ! $alt;
				}

				return 0 === $sum % 10;
			},
		],
		'in_gstin' => [
			'label'   => 'Indian GSTIN',
			'message' => 'Please enter a valid GSTIN.',
			'check'   => static function ( $value ) {
				$v = strtoupper( preg_replace( '/ +/', '', $value ) );
				// Foreign online service providers (OIDAR) have their own layout and are checked by format only.
				if ( preg_match( '/^9917[A-Z]{3}[0-9]{5}OS[0-9A-Z]$/', $v ) ) {
					return true;
				}
				if ( ! preg_match( '/^(0[1-9]|[12][0-9]|3[0-8]|9[79])[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $v ) ) {
					return false; }
				$chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
				$sum   = 0;
				for ( $i = 0; $i < 14; $i++ ) {
					$p    = strpos( $chars, $v[ $i ] ) * ( ( $i % 2 ) + 1 );
					$sum += intdiv( $p, 36 ) + $p % 36;
				}
				return $chars[ ( 36 - $sum % 36 ) % 36 ] === $v[14];
			},
		],
		'in_pan' => [
			'label'   => 'Indian PAN',
			'message' => 'Please enter a valid PAN, for example ABCPE1234F.',
			'check'   => static function ( $value ) {
				$v = strtoupper( trim( $value ) );
				return 1 === preg_match( '/^[A-Z]{3}[ABCFGHLJPT][A-Z][0-9]{4}[A-Z]$/', $v );
			},
		],
		'in_pin' => [
			'label'   => 'Indian PIN Code',
			'message' => 'Please enter a valid 6-digit PIN code.',
			'check'   => static function ( $value ) {
				return 1 === preg_match( '/^[1-9][0-9]{2} ?[0-9]{3}$/', $value );
			},
		],
		'isbn' => [
			'label'   => 'ISBN',
			'message' => 'Please enter a valid ISBN.',
			'check'   => static function ( $value ) {
				$v = strtoupper( preg_replace( '/[ -]+/', '', $value ) );
				if ( preg_match( '/^[0-9]{9}[0-9X]$/', $v ) ) {
					$sum = 0;
					for ( $i = 0; $i < 10; $i++ ) {
						$sum += ( 'X' === $v[ $i ] ? 10 : (int) $v[ $i ] ) * ( 10 - $i ); }
					return 0 === $sum % 11;
				}
				if ( preg_match( '/^97[89][0-9]{10}$/', $v ) ) {
					$sum = 0;
					for ( $i = 0; $i < 13; $i++ ) {
						$sum += (int) $v[ $i ] * ( 0 === $i % 2 ? 1 : 3 ); }
					return 0 === $sum % 10;
				}
				return false;
			},
		],
		'il_id' => [
			'label'   => 'Israeli ID Number',
			'message' => 'Please enter a valid Israeli ID number.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/[ -]+/', '', $value );
				if ( ! preg_match( '/^[0-9]+$/', $d ) || strlen( $d ) > 9 || strlen( $d ) < 5 ) {
					return false; }
				$d   = str_pad( $d, 9, '0', STR_PAD_LEFT );
				$sum = 0;
				for ( $i = 0; $i < 9; $i++ ) {
					$n    = (int) $d[ $i ] * ( ( $i % 2 ) + 1 );
					$sum += $n > 9 ? $n - 9 : $n;
				}
				return 0 === $sum % 10 && '000000000' !== $d;
			},
		],
		'il_phone' => [
			'label'   => 'Israeli Phone Number',
			'message' => 'Please enter a valid Israeli phone number.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/[ ()-]+/', '', $value );
				// +972, 00972 or 972 instead of the leading 0, with or without a 0 after it.
				$d = preg_replace( '/^(?:\+|00)?972(?=0?[0-9]{8,9}$)0?/', '0', $d );
				return 1 === preg_match( '/^0(5[0-9]{8}|[23489][0-9]{7}|7[0-9]{8})$/', $d );
			},
		],
		'it_cf' => [
			'label'   => 'Italian Codice Fiscale',
			'message' => 'Please enter a valid codice fiscale.',
			'check'   => static function ( $value ) {
				$v = strtoupper( preg_replace( '/[ ]+/', '', $value ) );
				if ( ! preg_match( '/^[A-Z]{6}[0-9LMNPQRSTUV]{2}[ABCDEHLMPRST][0-9LMNPQRSTUV]{2}[A-Z][0-9LMNPQRSTUV]{3}[A-Z]$/', $v ) ) {
					return false; }
				$odd = [ 1, 0, 5, 7, 9, 13, 15, 17, 19, 21, 2, 4, 18, 20, 11, 3, 6, 8, 12, 14, 16, 10, 22, 25, 24, 23 ];
				$sum = 0;
				for ( $i = 0; $i < 15; $i++ ) {
					$c    = $v[ $i ];
					$k    = preg_match( '/[0-9]/', $c ) ? (int) $c : ord( $c ) - 65;
					$sum += ( 0 === $i % 2 ) ? $odd[ $k ] : $k;
				}
				return chr( 65 + $sum % 26 ) === $v[15];
			},
		],
		'nz_ird' => [
			'label'   => 'New Zealand IRD Number',
			'message' => 'Please enter a valid IRD number.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/[ -]+/', '', $value );
				if ( ! preg_match( '/^[0-9]{8,9}$/', $d ) ) {
					return false; }
				$d = str_pad( $d, 9, '0', STR_PAD_LEFT );
				$n = (int) $d;
				if ( $n < 10000000 || $n > 150000000 ) {
					return false; }
				$calc  = static function ( $digits, $w ) {
					$sum = 0;
					for ( $i = 0; $i < 8; $i++ ) {
						$sum += (int) $digits[ $i ] * $w[ $i ]; }
					$r = $sum % 11;
					return 0 === $r ? 0 : 11 - $r;
				};
				$check = $calc( $d, [ 3, 2, 7, 6, 5, 4, 3, 2 ] );
				if ( 10 === $check ) {
					$check = $calc( $d, [ 7, 4, 3, 2, 5, 2, 7, 6 ] ); }
				return 10 !== $check && (int) $d[8] === $check;
			},
		],
		'pt_nif' => [
			'label'   => 'Portuguese NIF',
			'message' => 'Please enter a valid 9-digit NIF.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/ +/', '', $value );
				if ( ! preg_match( '/^([1-35689][0-9]|45|7[0-9])[0-9]{7}$/', $d ) ) {
					return false; }
				$sum = 0;
				for ( $i = 0; $i < 8; $i++ ) {
					$sum += (int) $d[ $i ] * ( 9 - $i ); }
				$check = 11 - ( $sum % 11 );
				if ( $check >= 10 ) {
					$check = 0; }
				return (int) $d[8] === $check;
			},
		],
		'sg_nric' => [
			'label'   => 'Singapore NRIC or FIN',
			'message' => 'Please enter a valid NRIC or FIN.',
			'check'   => static function ( $value ) {
				$v = strtoupper( $value );
				if ( ! preg_match( '/^([STFGM])([0-9]{7})([A-Z])$/', $v, $m ) ) {
					return false;
				}
				// ICA has not published the M-series checksum, so M numbers are checked by format only.
				if ( 'M' === $m[1] ) {
					return true;
				}
				$w   = [ 2, 7, 6, 5, 4, 3, 2 ];
				$sum = ( 'T' === $m[1] || 'G' === $m[1] ) ? 4 : 0;
				for ( $i = 0; $i < 7; $i++ ) {
					$sum += (int) $m[2][ $i ] * $w[ $i ]; }
				$table = ( 'S' === $m[1] || 'T' === $m[1] ) ? 'JZIHGFEDCBA' : 'XWUTRQPNMLK';
				return $table[ $sum % 11 ] === $m[3];
			},
		],
		'za_id' => [
			'label'   => 'South African ID Number',
			'message' => 'Please enter a valid South African ID number.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/[ ]+/', '', $value );
				if ( ! preg_match( '/^[0-9]{13}$/', $d ) || ! in_array( $d[10], [ '0', '1', '2' ], true ) ) {
					return false; }
				if ( ! checkdate( (int) substr( $d, 2, 2 ), (int) substr( $d, 4, 2 ), 2000 + (int) substr( $d, 0, 2 ) ) && ! checkdate( (int) substr( $d, 2, 2 ), (int) substr( $d, 4, 2 ), 1900 + (int) substr( $d, 0, 2 ) ) ) {
					return false; }

				$sum = 0;
				$alt = false;
				for ( $i = strlen( $d ) - 1; $i >= 0; $i-- ) {
					$n = (int) $d[ $i ];
					if ( $alt ) {
						$n *= 2;
						if ( $n > 9 ) {
							$n -= 9; }
					}
					$sum += $n;
					$alt  = ! $alt;
				}

				return 0 === $sum % 10;
			},
		],
		'es_dni' => [
			'label'   => 'Spanish DNI or NIE',
			'message' => 'Please enter a valid DNI or NIE.',
			'check'   => static function ( $value ) {
				$v = strtoupper( preg_replace( '/[ -]+/', '', $value ) );
				if ( ! preg_match( '/^([XYZ]?)([0-9]{7,8})([A-Z])$/', $v, $m ) ) {
					return false; }
				if ( '' !== $m[1] && 7 !== strlen( $m[2] ) ) {
					return false; }
				if ( '' === $m[1] && 8 !== strlen( $m[2] ) ) {
					return false; }
				$num = (int) ( ( '' === $m[1] ? '' : strpos( 'XYZ', $m[1] ) ) . $m[2] );
				return substr( 'TRWAGMYFPDXBNJZSQVHLCKE', $num % 23, 1 ) === $m[3];
			},
		],
		'swift_bic' => [
			'label'   => 'SWIFT BIC Code',
			'message' => 'Please enter a valid SWIFT/BIC code (8 or 11 characters).',
			'check'   => static function ( $value ) {
				$v = strtoupper( preg_replace( '/ +/', '', $value ) );
				return 1 === preg_match( '/^[A-Z]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $v );
			},
		],
		'uk_company' => [
			'label'   => 'UK Company Number',
			'message' => 'Please enter a valid Companies House number.',
			'check'   => static function ( $value ) {
				$v = strtoupper( preg_replace( '/ +/', '', $value ) );
				if ( preg_match( '/^[0-9]+$/', $v ) && strlen( $v ) >= 6 && strlen( $v ) < 8 ) {
					$v = str_pad( $v, 8, '0', STR_PAD_LEFT ); }
				return 1 === preg_match( '/^([0-9]{2}|SC|NI|OC|SO|NC|LP|SL|NL|FC|SF|NF|GE|GN|GS|SE|ES|IP|SP|RC|SR|NO|NP|CE|CS|SA|SZ|R0)[0-9]{6}$/', $v );
			},
		],
		'uk_nino' => [
			'label'   => 'UK National Insurance Number',
			'message' => 'Please enter a valid National Insurance number, for example AB 12 34 56 C.',
			'check'   => static function ( $value ) {
				$v = strtoupper( preg_replace( '/ +/', '', $value ) );
				if ( preg_match( '/^(BG|GB|KN|NK|NT|TN|ZZ)/', $v ) ) {
					return false; }
				return 1 === preg_match( '/^[A-CEGHJ-PR-TW-Z][A-CEGHJ-NPR-TW-Z][0-9]{6}[A-D]$/', $v );
			},
		],
		'uk_postcode' => [
			'label'   => 'UK Postcode',
			'message' => 'Please enter a valid UK postcode.',
			'check'   => static function ( $value ) {
				$v = strtoupper( preg_replace( '/\s+/', ' ', $value ) );
				return 1 === preg_match( '/^(GIR ?0AA|[A-PR-UWYZ]([0-9]{1,2}|[A-HK-Y][0-9]{1,2}|[0-9][A-HJKPSTUW]|[A-HK-Y][0-9][ABEHMNPRVWXY]) ?[0-9][ABD-HJLNP-UW-Z]{2})$/', $v );
			},
		],
		'uk_sort_code' => [
			'label'   => 'UK Sort Code',
			'message' => 'Please enter a sort code like 12-34-56.',
			'check'   => static function ( $value ) {
				return 1 === preg_match( '/^[0-9]{2}([ -]?)[0-9]{2}\1[0-9]{2}$/', $value );
			},
		],
		'us_ein' => [
			'label'   => 'US EIN',
			'message' => 'Please enter a valid EIN, for example 12-3456789.',
			'check'   => static function ( $value ) {
				if ( ! preg_match( '/^([0-9]{2})[ -]?[0-9]{7}$/', $value, $m ) ) {
					return false; }
				$prefix = (int) $m[1];
				$ranges = [ [ 1, 6 ], [ 10, 16 ], [ 20, 27 ], [ 30, 48 ], [ 50, 68 ], [ 71, 77 ], [ 80, 88 ], [ 90, 95 ], [ 98, 99 ] ];
				foreach ( $ranges as $r ) {
					if ( $prefix >= $r[0] && $prefix <= $r[1] ) {
						return true; }
				}
				return false;
			},
		],
		'nanp_phone' => [
			'label'   => 'US or Canadian Phone Number',
			'message' => 'Please enter a valid 10-digit phone number.',
			'check'   => static function ( $value ) {
				$d = preg_replace( '/[ ().+-]+/', '', $value );
				if ( 11 === strlen( $d ) && '1' === $d[0] ) {
					$d = substr( $d, 1 ); }
				return 1 === preg_match( '/^[2-9][0-9]{2}[2-9][0-9]{6}$/', $d );
			},
		],
		'us_zip' => [
			'label'   => 'US ZIP Code',
			'message' => 'Please enter a 5-digit ZIP code or ZIP+4.',
			'check'   => static function ( $value ) {
				return 1 === preg_match( '/^[0-9]{5}(-[0-9]{4})?$/', $value );
			},
		],
		'vin' => [
			'label'   => 'Vehicle Identification Number (VIN)',
			'message' => 'Please enter a valid 17-character VIN.',
			'check'   => static function ( $value ) {
				$v = strtoupper( preg_replace( '/[ -]+/', '', $value ) );
				if ( ! preg_match( '/^[A-HJ-NPR-Z0-9]{17}$/', $v ) ) {
					return false; }
				$map = [
					'A' => 1,
					'B' => 2,
					'C' => 3,
					'D' => 4,
					'E' => 5,
					'F' => 6,
					'G' => 7,
					'H' => 8,
					'J' => 1,
					'K' => 2,
					'L' => 3,
					'M' => 4,
					'N' => 5,
					'P' => 7,
					'R' => 9,
					'S' => 2,
					'T' => 3,
					'U' => 4,
					'V' => 5,
					'W' => 6,
					'X' => 7,
					'Y' => 8,
					'Z' => 9,
				];
				$w   = [ 8, 7, 6, 5, 4, 3, 2, 10, 0, 9, 8, 7, 6, 5, 4, 3, 2 ];
				$sum = 0;
				for ( $i = 0; $i < 17; $i++ ) {
					$c    = $v[ $i ];
					$sum += ( preg_match( '/[0-9]/', $c ) ? (int) $c : $map[ $c ] ) * $w[ $i ]; }
				$r = $sum % 11;
				return ( 10 === $r ? 'X' : (string) $r ) === $v[8];
			},
		],
	];
	return $presets;
}
