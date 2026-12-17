<?php
/**
 * Allow Decimal Quantities in Gravity Forms Product Fields
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Let customers order part quantities, such as 2.5 metres of fabric or 0.75 kg of coffee.
 * Gravity Forms normally refuses any quantity with decimals.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_PRICINGLITE_3_FORMS`: form ID mapped to the number of decimals allowed (1 to 4). For
 *   example `[ 5 => 2 ]` accepts 2.25 on form 5 and refuses 2.255.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Enter 2.5 in a product's quantity: the total shows 2.5 times the price, and the entry,
 *   the order summary and the payment use 2.5.
 *
 * FEATURES:
 * - Works on quantity boxes of single, calculated and hidden products and on Quantity fields.
 * - The server checks every quantity again: up to the allowed decimals, never negative. All
 *   other quantity checks of Gravity Forms still apply.
 * - Gravity Forms works out the total on the server from the quantities, so a changed total
 *   in the page cannot change the amount charged.
 * - Payment add-ons count whole items only (they would charge 2 for 2.5), so an order line
 *   with a part quantity becomes one line for the full amount, named "Fabric (2.5 x $10.00)".
 *   Card payments, the order summary and notifications then all show the amount charged.
 * - Phones show a keypad with a decimal point.
 *
 * NOTES:
 * - Part of the Pricing and Order Summary Kit for Gravity Forms, which adds minimum orders,
 *   shipping, tax, discounts, card fees and deposits. It stands down on forms where that suite
 *   runs its "decimal_qty" module.
 */

// === BEGIN CONFIG ===
/**
 * Forms that accept decimal quantities.
 *
 * @config array Form ID mapped to the number of decimals allowed, for example [ 5 => 2 ]
 */
const BLD_PRICINGLITE_3_FORMS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		add_filter( 'gform_field_validation', 'bld_pricinglite_3_validate', 1, 4 );
		add_filter( 'gform_field_content', 'bld_pricinglite_3_input', 10, 2 );
		add_filter( 'gform_product_info', 'bld_pricinglite_3_lines', 5, 3 );
	},
	1
);

/**
 * Decimals allowed on a form, 0 when the lite does not run there.
 *
 * @param int $form_id Form ID.
 * @return int
 */
function bld_pricinglite_3_decimals( $form_id ) {
	if ( defined( 'BLD_PRICING_ACTIVE' ) && function_exists( 'bld_pricing_module_enabled' ) && bld_pricing_module_enabled( 'decimal_qty', $form_id ) ) {
		return 0; // The suite runs this module on this form.
	}
	return min( 4, absint( rgar( (array) BLD_PRICINGLITE_3_FORMS, (int) $form_id ) ) );
}

/**
 * Where a field keeps its quantity: the input ID for product fields, the field ID for Quantity
 * fields, or null.
 *
 * @param GF_Field $field Field.
 * @return string|null
 */
function bld_pricinglite_3_input_id( $field ) {
	if ( 'product' === $field->type && in_array( $field->get_input_type(), [ 'singleproduct', 'calculation', 'hiddenproduct' ], true ) && empty( $field->disableQuantity ) ) {
		return $field->id . '.3';
	}
	return 'quantity' === $field->type && 'number' === $field->get_input_type() ? (string) $field->id : null;
}

/**
 * Accepts a quantity with allowed decimals when that is the only problem (gform_field_validation).
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_pricinglite_3_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || ! empty( $result['is_valid'] ) || ! is_object( $field ) ) {
		return $result;
	}
	$decimals = bld_pricinglite_3_decimals( (int) rgar( $form, 'id' ) );
	$input_id = bld_pricinglite_3_input_id( $field );
	if ( ! $decimals || ! $input_id ) {
		return $result;
	}
	$quantity = is_array( $value ) ? rgar( $value, $input_id ) : $value;
	$quantity = trim( (string) ( is_scalar( $quantity ) ? $quantity : '' ) );
	if ( ! preg_match( '/^\d*\.\d{1,' . $decimals . '}$/', $quantity ) || 0 >= (float) $quantity ) {
		return $result; // Not a decimal Gravity Forms refused for being one.
	}
	// Runs first (priority 1), so the error is Gravity Forms' own. Check that it is the one for this
	// value, then ask again with the quantity rounded up: if that passes, decimals were the only problem.
	$probe = static function ( $try ) use ( $field, $form ) {
		$copy                     = clone $field;
		$copy->failed_validation  = false;
		$copy->validation_message = '';
		$copy->validate( $try, $form );
		return $copy;
	};
	$whole = (string) (int) ceil( (float) $quantity );
	$same  = $probe( $value );
	$round = $probe( is_array( $value ) ? array_merge( $value, [ $input_id => $whole ] ) : $whole );
	if ( $same->failed_validation && $same->validation_message === rgar( $result, 'message' ) && ! $round->failed_validation ) {
		$result = [ 'is_valid' => true, 'message' => '' ];
	}
	return $result;
}

/**
 * Lets quantity boxes take decimals and show a decimal keypad (gform_field_content).
 *
 * @param mixed $content Field markup.
 * @param mixed $field   Field.
 * @return mixed
 */
function bld_pricinglite_3_input( $content, $field ) {
	if ( ! is_string( $content ) || ! is_object( $field ) || is_admin() || ! bld_pricinglite_3_decimals( (int) $field->formId ) || ! bld_pricinglite_3_input_id( $field ) ) {
		return $content;
	}
	return preg_replace_callback(
		"/<input\\b[^>]*\\bname='input_{$field->id}(?:\\.3)?'[^>]*>/",
		static function ( $m ) {
			$tag = preg_replace( "/\\s(step|inputmode)='[^']*'/", '', $m[0] );
			return preg_replace( '/^<input\b/', "<input step='any' inputmode='decimal'", $tag );
		},
		$content
	);
}

/**
 * Turns each part-quantity order line into one line for its full amount (gform_product_info).
 *
 * @param mixed $info  Order lines: products and shipping.
 * @param mixed $form  Form.
 * @param mixed $entry Entry.
 * @return mixed
 */
function bld_pricinglite_3_lines( $info, $form, $entry ) {
	if ( ! is_array( $info ) || ! bld_pricinglite_3_decimals( (int) rgar( (array) $form, 'id' ) ) ) {
		return $info;
	}
	$currency = (string) rgar( (array) $entry, 'currency' ) ?: GFCommon::get_currency();
	$decimals = (int) rgar( (array) RGCurrency::get_currency( $currency ), 'decimals', 2 );
	foreach ( (array) rgar( $info, 'products' ) as $key => $product ) {
		$quantity = (float) GFCommon::to_number( rgar( $product, 'quantity' ), $currency );
		if ( $quantity <= 0 || floor( $quantity ) === $quantity ) {
			continue;
		}
		$unit = (float) GFCommon::to_number( rgar( $product, 'price' ), $currency );
		foreach ( (array) ( $product['options'] ?? [] ) as $i => $option ) {
			$unit += (float) GFCommon::to_number( rgar( $option, 'price' ), $currency );
			$info['products'][ $key ]['options'][ $i ]['price'] = 0; // Now inside the line amount.
		}
		$info['products'][ $key ]['name']     = sprintf( '%s (%s x %s)', rgar( $product, 'name' ), 0 + $quantity, GFCommon::to_money( $unit, $currency ) );
		$info['products'][ $key ]['price']    = GFCommon::to_money( round( $quantity * $unit, $decimals ), $currency );
		$info['products'][ $key ]['quantity'] = 1;
	}
	return $info;
}
