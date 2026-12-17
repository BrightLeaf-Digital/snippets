<?php
/**
 * Show Spots Left and Disable Full Choices in Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Give single choices a limit, show "(N left)" next to them, and disable a choice once it is
 * full, checked again on submit so nobody gets past it.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - MySQL 5.7 or MariaDB 10.0 or later (named locks).
 *
 * CONFIGURATION:
 * - `BLD_INVENTORYLITE_2_LIMITS`: choice limits per field, keyed "form ID.field ID", then choice
 *   value, for example `[ '3.6' => [ 'Morning' => 10, 'Evening' => 5 ] ]`. Works with Drop Down,
 *   Radio Buttons and Checkboxes.
 * - `BLD_INVENTORYLITE_2_LABEL` and `BLD_INVENTORYLITE_2_FULL`: text after a choice while it has
 *   room ({remaining} is the number left) and once it is full.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - With `[ '3.6' => [ 'Morning' => 10 ] ]`, field 6 of form 3 shows "Morning (10 left)". After
 *   ten active entries picked it, Morning is disabled and labelled "(full)".
 *
 * FEATURES:
 * - Each choice is one spot per entry. The submission locks the choice in the database and
 *   counts again inside the lock, so the last spot goes to one person only.
 * - Trashed, spam and deleted entries stop counting straight away.
 *
 * NOTES:
 * - Part of "Inventory Spots Left and Waiting Lists for Gravity Forms". It stands down while that
 *   suite runs its "Choice limits" module, and the suite names any limit here that none of its
 *   pools covers. The suite adds shared pools, resets, quantities, a waiting list and time slots.
 */

// === BEGIN CONFIG ===
/**
 * Choice limits.
 *
 * @config array Form ID.field ID mapped to choice value => spots
 */
const BLD_INVENTORYLITE_2_LIMITS = [];

/**
 * Spots label.
 *
 * @config string Text after a choice with room; {remaining} is the number left
 */
const BLD_INVENTORYLITE_2_LABEL = '({remaining} left)';

/**
 * Full label.
 *
 * @config string Text after a full choice
 */
const BLD_INVENTORYLITE_2_FULL = '(full)';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_INVENTORY_ACTIVE' ) && function_exists( 'bld_inventory_module_enabled' ) && bld_inventory_module_enabled( 'choice_limits' ) ) {
			return;
		}
		add_filter( 'gform_pre_render', 'bld_inventorylite_2_label', 20, 1 );
		add_filter( 'gform_field_choice_markup_pre_render', 'bld_inventorylite_2_markup', 20, 2 );
		add_filter( 'gform_validation', 'bld_inventorylite_2_validate', 15, 2 );
		add_action( 'gform_entry_created', 'bld_inventorylite_2_unlock', 10, 0 );
		add_action( 'shutdown', 'bld_inventorylite_2_unlock', 10, 0 );
	},
	1
);

/**
 * Choice limits of a form: field ID => choice value => spots.
 *
 * @param int $form_id Form ID.
 * @return array
 */
function bld_inventorylite_2_limits( $form_id ) {
	$out = [];
	foreach ( (array) BLD_INVENTORYLITE_2_LIMITS as $key => $choices ) {
		$parts = explode( '.', (string) $key );
		if ( (int) $parts[0] === (int) $form_id && isset( $parts[1] ) && is_array( $choices ) ) {
			$out[ (int) $parts[1] ] = $choices;
		}
	}
	return $out;
}

/**
 * Active entries that picked a choice (select, radio, or any checkbox input; priced or not).
 *
 * @param int    $form_id  Form ID.
 * @param int    $field_id Field ID.
 * @param string $value    Choice value.
 * @return int
 */
function bld_inventorylite_2_used( $form_id, $field_id, $value ) {
	global $wpdb;
	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(DISTINCT m.entry_id) FROM {$wpdb->prefix}gf_entry_meta m
			INNER JOIN {$wpdb->prefix}gf_entry e ON e.id = m.entry_id
			WHERE m.form_id = %d AND ( m.meta_key = %s OR m.meta_key LIKE %s )
			AND ( m.meta_value = %s OR m.meta_value LIKE %s ) AND e.status = 'active'",
			$form_id,
			(string) $field_id,
			$wpdb->esc_like( $field_id . '.' ) . '%',
			$value,
			$wpdb->esc_like( $value . '|' ) . '%'
		)
	);
}

/**
 * Labels limited choices and marks full ones.
 *
 * @param array $form Form (filter value).
 * @return array
 */
function bld_inventorylite_2_label( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return $form;
	}
	foreach ( bld_inventorylite_2_limits( (int) $form['id'] ) as $field_id => $limits ) {
		$field = GFAPI::get_field( $form, $field_id );
		if ( ! $field || ! is_array( $field->choices ) ) {
			continue;
		}
		$choices = $field->choices;
		foreach ( $choices as $i => $choice ) {
			$value = (string) rgar( $choice, 'value' );
			if ( ! isset( $limits[ $value ] ) ) {
				continue;
			}
			$left = max( 0, (int) $limits[ $value ] - bld_inventorylite_2_used( (int) $form['id'], $field_id, $value ) );
			$text = $left > 0 ? str_replace( '{remaining}', (string) $left, BLD_INVENTORYLITE_2_LABEL ) : BLD_INVENTORYLITE_2_FULL;
			if ( 0 === $left ) {
				$choices[ $i ]['bldInventoryliteFull'] = true;
			}
			if ( '' !== trim( $text ) ) {
				$choices[ $i ]['text'] = rgar( $choice, 'text' ) . ' ' . esc_html( trim( $text ) );
			}
		}
		$field->choices = $choices;
	}
	return $form;
}

/**
 * Disables full choices.
 *
 * @param string $markup Choice markup (filter value).
 * @param array  $choice Choice.
 * @return string
 */
function bld_inventorylite_2_markup( $markup, $choice ) {
	if ( ! is_array( $choice ) || empty( $choice['bldInventoryliteFull'] ) ) {
		return $markup;
	}
	return false !== strpos( (string) $markup, '<option' )
		? preg_replace( '/<option\b/', "<option disabled='disabled'", (string) $markup, 1 )
		: preg_replace( '/<input\b/', "<input disabled='disabled' aria-disabled='true'", (string) $markup, 1 );
}

/**
 * Refuses full choices; on the final submit, locks the picked choices until the entry is saved.
 *
 * @param array  $result  Validation result (filter value).
 * @param string $context form-submit, api-submit or api-validate.
 * @return array
 */
function bld_inventorylite_2_validate( $result, $context = 'form-submit' ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) ) {
		return $result;
	}
	global $wpdb;
	$form   = $result['form'];
	$final  = 'api-validate' !== $context && '0' === (string) rgpost( 'gform_target_page_number_' . (int) $form['id'] );
	$values = GFFormsModel::get_current_lead( $form );
	$values = is_array( $values ) ? $values : GFFormsModel::create_lead( $form );
	foreach ( bld_inventorylite_2_limits( (int) $form['id'] ) as $field_id => $limits ) {
		$field = GFAPI::get_field( $form, $field_id );
		if ( ! $field ) {
			continue;
		}
		$picked = [];
		foreach ( $values as $key => $value ) {
			if ( ( (string) $key === (string) $field_id || 0 === strpos( (string) $key, $field_id . '.' ) ) && is_scalar( $value ) && '' !== (string) $value ) {
				$picked[] = in_array( $field->type, [ 'product', 'option' ], true ) ? preg_replace( '/\|[^|]*$/', '', (string) $value ) : (string) $value;
			}
		}
		foreach ( array_intersect( $picked, array_map( 'strval', array_keys( $limits ) ) ) as $value ) {
			if ( $final ) {
				$name = 'bld_invlite2_' . md5( get_current_blog_id() . '|' . $form['id'] . '|' . $field_id . '|' . $value );
				if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $name ) ) ) {
					$field->failed_validation  = true;
					$field->validation_message = 'Many people are booking right now. Please submit again.';
					$result['is_valid']        = false;
					continue;
				}
				bld_inventorylite_2_locks( $name );
			}
			if ( bld_inventorylite_2_used( (int) $form['id'], $field_id, $value ) >= (int) $limits[ $value ] ) {
				$field->failed_validation  = true;
				$field->validation_message = 'That choice is full. Please pick another.';
				$result['is_valid']        = false;
			}
		}
	}
	if ( ! $result['is_valid'] ) {
		bld_inventorylite_2_unlock();
	}
	$result['form'] = $form;
	return $result;
}

/**
 * Locks held by this request.
 *
 * @param string|null $add   Lock name to remember, or null to read.
 * @param bool        $clear Forget all.
 * @return string[]
 */
function bld_inventorylite_2_locks( $add = null, $clear = false ) {
	static $locks = [];
	if ( null !== $add ) {
		$locks[] = $add;
	}
	$held = $locks;
	if ( $clear ) {
		$locks = [];
	}
	return $held;
}

/**
 * Releases the locks once the entry is saved (or the request ends).
 *
 * @return void
 */
function bld_inventorylite_2_unlock() {
	global $wpdb;
	foreach ( bld_inventorylite_2_locks( null, true ) as $name ) {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}
}
