<?php
/**
 * Hide Zero-Price Products from the Gravity Forms Order Summary
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Leave products that cost nothing out of the order summary, notifications and entry details,
 * for example a free gift or a "no thanks" choice that would otherwise show as a $0.00 line.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_PRICINGLITE_2_FORMS`: IDs of the forms to apply it to, for example `[ 5, 9 ]`. Leave it
 *   empty to apply it to every form.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Order a $20 book and the free bookmark: the notification's order summary lists the book
 *   only, with the same $20 total.
 *
 * FEATURES:
 * - A product counts as free when its price plus its options is 0. A free product with a paid
 *   option stays in, and so does shipping.
 * - Works everywhere Gravity Forms lists the order: {all_fields}, {pricing_fields}, the entry
 *   screen and the lines sent to payment add-ons. The total does not change.
 *
 * NOTES:
 * - Gravity Forms saves an entry's order lines when it is created, so entries made before this
 *   snippet was active keep their $0 lines.
 * - Part of the Pricing and Order Summary Kit for Gravity Forms. It stands down on forms where
 *   that suite runs its "hide_zero" module.
 */

// === BEGIN CONFIG ===
/**
 * Forms to apply it to.
 *
 * @config gf_form[] Forms to apply it to; none checked means every form
 */
const BLD_PRICINGLITE_2_FORMS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		add_filter( 'gform_product_info', 'bld_pricinglite_2_filter', 20, 3 );
	},
	1
);

/**
 * Removes free products from the order lines (gform_product_info).
 *
 * @param mixed $info  Order lines: products and shipping.
 * @param mixed $form  Form.
 * @param mixed $entry Entry.
 * @return mixed
 */
function bld_pricinglite_2_filter( $info, $form, $entry ) {
	$form_id = (int) rgar( (array) $form, 'id' );
	$forms   = array_map( 'absint', (array) BLD_PRICINGLITE_2_FORMS );
	if ( ! is_array( $info ) || ( $forms && ! in_array( $form_id, $forms, true ) ) ) {
		return $info;
	}
	if ( defined( 'BLD_PRICING_ACTIVE' ) && function_exists( 'bld_pricing_module_enabled' ) && bld_pricing_module_enabled( 'hide_zero', $form_id ) ) {
		return $info; // The suite runs this module on this form.
	}
	$currency = (string) rgar( (array) $entry, 'currency' );
	foreach ( (array) rgar( $info, 'products' ) as $key => $product ) {
		$unit = (float) GFCommon::to_number( rgar( $product, 'price' ), $currency );
		foreach ( (array) ( $product['options'] ?? [] ) as $option ) {
			$unit += (float) GFCommon::to_number( rgar( $option, 'price' ), $currency );
		}
		if ( 0.0 === round( $unit, 4 ) ) {
			unset( $info['products'][ $key ] );
		}
	}
	return $info;
}
