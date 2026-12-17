<?php
/**
 * Require a Minimum Order Quantity in Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Refuse an order unless it adds up to a minimum number of items across all product fields,
 * for example "order at least 12 bottles, mixed as you like".
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later, and a form with product fields.
 *
 * CONFIGURATION:
 * - `BLD_PRICINGLITE_1_MINIMUMS`: form ID mapped to the minimum total quantity, for example
 *   `[ 5 => 12 ]`.
 * - `BLD_PRICINGLITE_1_MESSAGE`: the error. `{min}` becomes the minimum and `{count}` the
 *   quantity ordered.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and survive
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - With a minimum of 12, an order of 4 red and 5 white is refused with "Order at least 12
 *   items in total. You have 9."
 *
 * FEATURES:
 * - Counts the quantities Gravity Forms will charge for: products hidden by conditional logic
 *   do not count, free products (price and options adding up to 0) do not count, and part
 *   quantities count as they are.
 * - Checked on the server when the form is submitted, so it cannot be skipped in the browser.
 *   On a multi-page form it is checked on the last page only.
 * - The error shows on the first product field.
 * - Counts the quantities as entered, before any snippet reshapes the order lines (for
 *   example decimal quantities turned into one line each).
 *
 * NOTES:
 * - Part of the Pricing and Order Summary Kit for Gravity Forms, which adds shipping, tax,
 *   discounts, card fees and deposits. It stands down on forms where that suite runs its
 *   "min_qty" module.
 */

// === BEGIN CONFIG ===
/**
 * Minimum total quantity per form.
 *
 * @config array Form ID mapped to the minimum total quantity, for example [ 5 => 12 ]
 */
const BLD_PRICINGLITE_1_MINIMUMS = [];

/**
 * Error message.
 *
 * @config string Error message; {min} is the minimum, {count} the quantity ordered
 */
const BLD_PRICINGLITE_1_MESSAGE = 'Order at least {min} items in total. You have {count}.';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		add_filter( 'gform_validation', 'bld_pricinglite_1_validate', 10, 1 );
	},
	1
);

/**
 * Refuses an order below the minimum (gform_validation).
 *
 * @param mixed $validation Validation result with is_valid and form.
 * @return mixed
 */
function bld_pricinglite_1_validate( $validation ) {
	$form    = is_array( $validation ) ? rgar( $validation, 'form' ) : null;
	$form_id = (int) rgar( (array) $form, 'id' );
	$min     = absint( rgar( (array) BLD_PRICINGLITE_1_MINIMUMS, $form_id ) );
	if ( ! $min || ( defined( 'BLD_PRICING_ACTIVE' ) && function_exists( 'bld_pricing_module_enabled' ) && bld_pricing_module_enabled( 'min_qty', $form_id ) ) ) {
		return $validation;
	}
	if ( 0 !== absint( rgpost( 'gform_target_page_number_' . $form_id ) ) ) {
		return $validation; // Moving between pages; check on the final submit.
	}
	$products = bld_pricinglite_1_products( $form );
	$count    = 0.0;
	foreach ( (array) rgar( $products, 'products' ) as $product ) {
		$unit = (float) GFCommon::to_number( rgar( $product, 'price' ) );
		foreach ( (array) ( $product['options'] ?? [] ) as $option ) {
			$unit += (float) GFCommon::to_number( rgar( $option, 'price' ) );
		}
		if ( 0.0 !== round( $unit, 4 ) ) {
			$count += (float) GFCommon::to_number( rgar( $product, 'quantity' ) );
		}
	}
	if ( $count >= $min ) {
		return $validation;
	}
	$target = null;
	foreach ( $form['fields'] as $field ) {
		if ( 'product' === $field->type && ! GFFormsModel::is_field_hidden( $form, $field, [] ) ) {
			$target = $field;
			break;
		}
	}
	if ( ! $target ) {
		return $validation; // No product the visitor can change.
	}
	if ( ! $target->failed_validation ) { // A field error already there (such as a bad quantity) is kept.
		$target->failed_validation  = true;
		$target->validation_message = strtr( (string) BLD_PRICINGLITE_1_MESSAGE, [ '{min}' => $min, '{count}' => 0 + round( $count, 4 ) ] );
	}
	$validation['is_valid']               = false;
	$validation['form']                   = $form;
	$validation['failed_validation_page'] = max( 1, (int) $target->pageNumber );
	return $validation;
}

/**
 * The order lines as Gravity Forms builds them from the submission, without the
 * gform_product_info filters (other snippets may merge or relabel lines there).
 *
 * @param array $form Form.
 * @return array
 */
function bld_pricinglite_1_products( $form ) {
	global $wp_filter;
	$names = [ 'gform_product_info', 'gform_product_info_' . (int) $form['id'] ];
	$saved = [];
	foreach ( $names as $name ) {
		$saved[ $name ] = $wp_filter[ $name ] ?? null;
		unset( $wp_filter[ $name ] );
	}
	try {
		return (array) GFCommon::get_product_fields( $form, GFFormsModel::create_lead( $form ) );
	} finally {
		foreach ( $saved as $name => $hook ) {
			if ( null !== $hook ) {
				$wp_filter[ $name ] = $hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- restoring the hooks saved above.
			}
		}
	}
}
