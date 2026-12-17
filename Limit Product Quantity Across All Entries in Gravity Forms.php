<?php
/**
 * Limit Product Quantity Across All Entries in Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Stop selling a product once a set quantity has been taken across all entries, and show how
 * many are left next to it.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - MySQL 5.7 or MariaDB 10.0 or later (named locks).
 *
 * CONFIGURATION:
 * - `BLD_INVENTORYLITE_1_LIMITS`: product fields and their stock, keyed "form ID.field ID",
 *   for example `[ '3.5' => 20 ]`. Works with Single Product, Calculation and Hidden product
 *   fields: counts the product's own quantity, a Quantity field that targets it, or one per entry
 *   when its quantity is disabled.
 * - `BLD_INVENTORYLITE_1_LABEL`: text added to the product label; `{remaining}` is the number
 *   left. Leave empty for no label.
 * - `BLD_INVENTORYLITE_1_SOLD_OUT`: text added to the label once nothing is left.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Set `[ '3.5' => 20 ]` and the product in field 5 of form 3 takes at most 20 units across all
 *   active entries. A visitor asking for more than is left gets "Only N left." on submit.
 *
 * FEATURES:
 * - The last unit goes to one person only: the submission takes a database lock on the product
 *   and counts again inside it, so two people submitting together never both get it.
 * - Trashed, spam and deleted entries stop counting straight away.
 *
 * NOTES:
 * - Part of "Inventory Spots Left and Waiting Lists for Gravity Forms". It stands down while that
 *   suite runs its "Product quantity limits" module, and the suite names any limit here that none
 *   of its pools covers. The suite adds shared pools, daily, weekly and per-date resets, paid-only
 *   counting, release by refunded quantity, and a waiting list.
 * - Refunded entries keep counting until they are trashed.
 */

// === BEGIN CONFIG ===
/**
 * Product stock.
 *
 * @config array Form ID.field ID mapped to the units available
 */
const BLD_INVENTORYLITE_1_LIMITS = [];

/**
 * Stock label.
 *
 * @config string Text after the product label; {remaining} is the number left
 */
const BLD_INVENTORYLITE_1_LABEL = '({remaining} left)';

/**
 * Sold-out label.
 *
 * @config string Text after the product label once nothing is left
 */
const BLD_INVENTORYLITE_1_SOLD_OUT = '(sold out)';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_INVENTORY_ACTIVE' ) && function_exists( 'bld_inventory_module_enabled' ) && bld_inventory_module_enabled( 'product_limits' ) ) {
			return;
		}
		add_filter( 'gform_pre_render', 'bld_inventorylite_1_label', 20, 1 );
		add_filter( 'gform_validation', 'bld_inventorylite_1_validate', 15, 2 );
		add_action( 'gform_entry_created', 'bld_inventorylite_1_unlock', 10, 0 );
		add_action( 'shutdown', 'bld_inventorylite_1_unlock', 10, 0 );
	},
	1
);

/**
 * Limited product fields of a form.
 *
 * @param int $form_id Form ID.
 * @return array Field ID => units.
 */
function bld_inventorylite_1_limits( $form_id ) {
	$out = [];
	foreach ( (array) BLD_INVENTORYLITE_1_LIMITS as $key => $units ) {
		$parts = explode( '.', (string) $key );
		if ( (int) $parts[0] === (int) $form_id && isset( $parts[1] ) ) {
			$out[ (int) $parts[1] ] = max( 0, (int) $units );
		}
	}
	return $out;
}

/**
 * Units taken by active entries, counted the way Gravity Forms prices the product: a Quantity
 * field that targets it, one per entry when its quantity is disabled, or its own quantity.
 *
 * @param array $form     Form.
 * @param int   $field_id Product field ID.
 * @return int
 */
function bld_inventorylite_1_used( $form, $field_id ) {
	global $wpdb;
	$form_id  = (int) rgar( $form, 'id' );
	$field    = GFAPI::get_field( $form, $field_id );
	$quantity = rgar( GFCommon::get_product_fields_by_type( $form, [ 'quantity' ], $field_id ), 0 );
	if ( ! $quantity && $field && $field->disableQuantity ) {
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.entry_id) FROM {$wpdb->prefix}gf_entry_meta p
				INNER JOIN {$wpdb->prefix}gf_entry e ON e.id = p.entry_id
				WHERE p.form_id = %d AND p.meta_key = %s AND p.meta_value <> '' AND e.status = 'active'",
				$form_id,
				$field_id . '.1'
			)
		);
	}
	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COALESCE(SUM(CAST(q.meta_value AS DECIMAL(12,2))),0) FROM {$wpdb->prefix}gf_entry_meta p
			INNER JOIN {$wpdb->prefix}gf_entry e ON e.id = p.entry_id
			INNER JOIN {$wpdb->prefix}gf_entry_meta q ON q.entry_id = p.entry_id AND q.meta_key = %s
			WHERE p.form_id = %d AND p.meta_key = %s AND p.meta_value <> '' AND e.status = 'active'",
			$quantity ? (string) $quantity->id : $field_id . '.3',
			$form_id,
			$field_id . '.1'
		)
	);
}

/**
 * Adds "(N left)" or "(sold out)" to limited products.
 *
 * @param array $form Form (filter value).
 * @return array
 */
function bld_inventorylite_1_label( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return $form;
	}
	foreach ( bld_inventorylite_1_limits( (int) $form['id'] ) as $field_id => $units ) {
		$field = GFAPI::get_field( $form, $field_id );
		$left  = max( 0, $units - bld_inventorylite_1_used( $form, $field_id ) );
		$text  = $left > 0 ? str_replace( '{remaining}', (string) $left, BLD_INVENTORYLITE_1_LABEL ) : BLD_INVENTORYLITE_1_SOLD_OUT;
		if ( $field && '' !== trim( $text ) ) {
			$field->label = $field->label . ' ' . trim( $text );
		}
	}
	return $form;
}

/**
 * Locks each limited product on the final submit and refuses more than is left.
 *
 * @param array  $result  Validation result (filter value).
 * @param string $context form-submit, api-submit or api-validate.
 * @return array
 */
function bld_inventorylite_1_validate( $result, $context = 'form-submit' ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || 'api-validate' === $context ) {
		return $result;
	}
	global $wpdb;
	$form   = $result['form'];
	$limits = bld_inventorylite_1_limits( (int) $form['id'] );
	$target = rgpost( 'gform_target_page_number_' . (int) $form['id'] );
	if ( ! $limits || '0' !== (string) $target ) {
		return $result; // Checked once, on the page that submits.
	}
	$values   = GFFormsModel::get_current_lead( $form );
	$values   = is_array( $values ) ? $values : GFFormsModel::create_lead( $form );
	$products = GFCommon::get_product_fields( $form, $values );
	foreach ( $limits as $field_id => $units ) {
		$wanted = (int) rgars( $products, 'products/' . $field_id . '/quantity' );
		if ( $wanted <= 0 ) {
			continue;
		}
		$name = 'bld_invlite1_' . md5( get_current_blog_id() . '|' . $form['id'] . '|' . $field_id );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $name ) ) ) {
			$message = 'Many people are buying right now. Please submit again.';
		} else {
			bld_inventorylite_1_locks( $name );
			$left    = max( 0, $units - bld_inventorylite_1_used( $form, $field_id ) );
			$message = $wanted > $left ? ( $left > 0 ? sprintf( 'Only %d left.', $left ) : 'Sold out.' ) : '';
		}
		if ( '' !== $message ) {
			$field = GFAPI::get_field( $form, $field_id );
			if ( $field ) {
				$field->failed_validation  = true;
				$field->validation_message = $message;
			}
			$result['is_valid'] = false;
		}
	}
	if ( ! $result['is_valid'] ) {
		bld_inventorylite_1_unlock();
	}
	$result['form'] = $form;
	return $result;
}

/**
 * Locks held by this request.
 *
 * @param string|null $add Lock name to remember, or null to read.
 * @param bool        $clear Forget all.
 * @return string[]
 */
function bld_inventorylite_1_locks( $add = null, $clear = false ) {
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
function bld_inventorylite_1_unlock() {
	global $wpdb;
	foreach ( bld_inventorylite_1_locks( null, true ) as $name ) {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}
}
