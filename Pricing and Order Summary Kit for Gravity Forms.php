<?php
/**
 * Pricing and Order Summary Kit for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_pricing_currency
 *
 * GOAL:
 * Everything a Gravity Forms order form usually needs a snippet for, as switches in each form's
 * settings: part quantities, a minimum order, calculated shipping, tax and discounts by field
 * value, a card fee, deposits, a cleaner order summary and currency format fixes. Every amount
 * is worked out again on the server, so the page cannot change what is charged.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later, and a form with product fields.
 *
 * CONFIGURATION:
 * - `BLD_PRICING_CAPABILITY`: who can change a form's Pricing settings. Default
 *   `gravityforms_edit_forms`. The site-wide currency format needs Gravity Forms' own
 *   `gravityforms_edit_settings`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Open a form, then Settings > Pricing. Switch on the modules the form needs, fill in their
 *   values and save. Settings are saved in the form, so they export and import with it.
 * - Currency format (decimals, symbol position, separators) is in Forms > Settings > Pricing
 *   Kit, because Gravity Forms has one currency for the whole site.
 * - Merge tags for notifications and confirmations: {bld_pricing_subtotal} (products only),
 *   {bld_pricing_order_total} (everything, before any deposit) and {bld_pricing_balance} (what
 *   is still owed after a deposit).
 *
 * FEATURES:
 * - Decimal quantities: up to 1 to 4 decimals, such as 2.5 metres. Payment add-ons count whole
 *   items only, so a part-quantity line becomes one line for its full amount, "Fabric (2.5 x
 *   $10.00)".
 * - Minimum order: a total number of paid items, checked on the final submit.
 * - Calculated shipping: flat amount, plus an amount per paid item, plus a % of the subtotal,
 *   free above a set subtotal. It replaces the price of the form's Shipping field, or adds a
 *   shipping line when the form has none.
 * - Tax and discount rules: "when Country is US, add 8% tax", "when Member is yes, take 10%
 *   off", "when Coupon is SPRING, take $5 off". Discounts come off the subtotal first; tax is
 *   worked out on what is left.
 * - Card fee: a % plus a fixed amount, always or only when the payment method field has a
 *   chosen value.
 * - Deposit: only a % of the order is charged now; the rest shows as a "Balance due later"
 *   line taken off the total.
 * - Hide $0 products from the order summary, notifications and payment lines.
 * - Option labels: options read "Size: Large (+$5.00)" in HTML and plain-text summaries.
 * - The order is worked out in this sequence: subtotal, discounts, tax, shipping, card fee,
 *   deposit. Each line is rounded to the currency.
 * - The lines are added on the server through Gravity Forms' order lines (the same route the
 *   Gravity Forms Coupons add-on uses), so the Total field, the entry's payment amount and the
 *   gateway get the same figures. The total the page posts is never read. The page shows the
 *   same lines under the Total field while the visitor fills in the form.
 *
 * FILTERS:
 * Change the extra lines before they are added (amounts are numbers, negative for money off):
 *
 *     add_filter( 'bld_pricing_lines', function ( $lines, $form, $entry ) {
 *         return $lines;
 *     }, 10, 3 );
 *
 * Change the amount charged now. The difference is added as an "Adjustment" line:
 *
 *     add_filter( 'bld_pricing_total', function ( $due_now, $form, $entry ) {
 *         return $due_now;
 *     }, 10, 3 );
 *
 * NOTES:
 * - Both filters run on the server only; the page keeps showing the standard figures.
 * - Do not combine the deposit or rules modules with the Gravity Forms Coupons add-on on the
 *   same form: both change the total and the page shows only one of them.
 * - Lite singles that stand down on forms where this suite runs their module: Require a
 *   Minimum Order Quantity in Gravity Forms (min_qty), Hide Zero-Price Products from the
 *   Gravity Forms Order Summary (hide_zero) and Allow Decimal Quantities in Gravity Forms
 *   Product Fields (decimal_qty).
 * - Each form's Pricing settings are saved in the form. Deleting the snippet leaves them there,
 *   where they do nothing; installing it again brings them back.
 */

// === BEGIN CONFIG ===
/**
 * Who can change a form's Pricing settings.
 *
 * @config string Capability needed to change a form's Pricing settings
 */
const BLD_PRICING_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

if ( ! defined( 'BLD_PRICING_ACTIVE' ) ) {
	define( 'BLD_PRICING_ACTIVE', true );
}

/**
 * The modules, with their labels.
 *
 * @return array<string, string>
 */
function bld_pricing_modules() {
	return [
		'decimal_qty'   => 'Decimal quantities',
		'min_qty'       => 'Minimum order quantity',
		'shipping'      => 'Calculated shipping',
		'rules'         => 'Tax and discount rules',
		'card_fee'      => 'Card fee',
		'deposit'       => 'Deposit',
		'hide_zero'     => 'Hide $0 products',
		'option_labels' => 'Option labels with prices',
		'merge_tags'    => 'Subtotal and balance merge tags',
	];
}

/**
 * Whether the suite runs a module. The lite singles ask, with their form, and stand down.
 *
 * @param string $slug    Module key.
 * @param int    $form_id Form ID; 0 asks whether the suite has the module at all.
 * @return bool
 */
function bld_pricing_module_enabled( $slug, $form_id = 0 ) {
	if ( ! isset( bld_pricing_modules()[ $slug ] ) ) {
		return false;
	}
	if ( ! $form_id ) {
		return true;
	}
	$form = class_exists( 'GFAPI' ) ? GFAPI::get_form( (int) $form_id ) : null;
	return is_array( $form ) && ! empty( bld_pricing_config( $form )['modules'][ $slug ] );
}

/**
 * A form's Pricing settings, cleaned and with defaults.
 *
 * @param mixed $form Form.
 * @return array
 */
function bld_pricing_config( $form ) {
	$raw   = is_array( $form ) && is_array( $form['bld_pricing'] ?? null ) ? $form['bld_pricing'] : [];
	$num   = static fn( $v, $max = PHP_INT_MAX ) => min( $max, max( 0, (float) ( is_scalar( $v ) ? $v : 0 ) ) );
	$text  = static fn( $v, $default ) => '' !== trim( (string) ( is_scalar( $v ) ? $v : '' ) ) ? sanitize_text_field( (string) $v ) : $default;
	$rules = [];
	foreach ( (array) ( $raw['rules'] ?? [] ) as $rule ) {
		$field = preg_replace( '/[^0-9.]/', '', (string) ( $rule['field'] ?? '' ) );
		$kind  = (string) ( $rule['kind'] ?? '' );
		$op    = (string) ( $rule['op'] ?? 'is' );
		if ( '' === $field || ! in_array( $kind, [ 'tax', 'discount_pct', 'discount_fixed' ], true ) || ! in_array( $op, [ 'is', 'isnot', 'contains', '>', '<', 'any' ], true ) ) {
			continue;
		}
		$rules[] = [
			'field'  => $field,
			'op'     => $op,
			'value'  => sanitize_text_field( (string) ( $rule['value'] ?? '' ) ),
			'kind'   => $kind,
			'amount' => $num( $rule['amount'] ?? 0, 'discount_fixed' === $kind ? PHP_INT_MAX : 100 ),
			'label'  => $text( $rule['label'] ?? '', 'tax' === $kind ? 'Tax' : 'Discount' ),
		];
	}
	$modules = [];
	foreach ( array_keys( bld_pricing_modules() ) as $slug ) {
		$modules[ $slug ] = ! empty( $raw['modules'][ $slug ] );
	}
	return [
		'modules'  => $modules,
		'decimals' => max( 1, min( 4, absint( $raw['decimals'] ?? 2 ) ) ),
		'min_qty'  => absint( $raw['min_qty'] ?? 0 ),
		'min_msg'  => $text( $raw['min_msg'] ?? '', 'Order at least {min} items in total. You have {count}.' ),
		'shipping' => [
			'label'     => $text( $raw['shipping']['label'] ?? '', 'Shipping' ),
			'flat'      => $num( $raw['shipping']['flat'] ?? 0 ),
			'per_item'  => $num( $raw['shipping']['per_item'] ?? 0 ),
			'percent'   => $num( $raw['shipping']['percent'] ?? 0, 100 ),
			'free_over' => $num( $raw['shipping']['free_over'] ?? 0 ),
		],
		'rules'    => $rules,
		'card_fee' => [
			'label'   => $text( $raw['card_fee']['label'] ?? '', 'Card fee' ),
			'percent' => $num( $raw['card_fee']['percent'] ?? 0, 100 ),
			'fixed'   => $num( $raw['card_fee']['fixed'] ?? 0 ),
			'field'   => preg_replace( '/[^0-9.]/', '', (string) ( $raw['card_fee']['field'] ?? '' ) ),
			'value'   => sanitize_text_field( (string) ( $raw['card_fee']['value'] ?? '' ) ),
		],
		'deposit'  => [
			'percent' => max( 1, min( 100, (float) ( $raw['deposit']['percent'] ?? 100 ) ) ),
			'label'   => $text( $raw['deposit']['label'] ?? '', 'Balance due later' ),
		],
	];
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gform_form_settings_menu', 'bld_pricing_menu', 10, 2 );
		add_action( 'gform_form_settings_page_bld_pricing', 'bld_pricing_page' );
		add_action( 'admin_post_bld_pricing_save', 'bld_pricing_save' );
		add_filter( 'gform_settings_menu', 'bld_pricing_currency_menu', 10, 1 );
		add_action( 'gform_settings_bld_pricing_currency', 'bld_pricing_currency_page' );
		add_action( 'admin_post_bld_pricing_currency_save', 'bld_pricing_currency_save' );
		add_filter( 'gform_currencies', 'bld_pricing_currencies', 20, 1 );
		add_filter( 'gform_field_validation', 'bld_pricing_validate_quantity', 1, 4 );
		add_filter( 'gform_field_content', 'bld_pricing_quantity_input_markup', 10, 2 );
		add_filter( 'gform_validation', 'bld_pricing_validate_minimum', 10, 1 );
		add_filter( 'gform_product_info', 'bld_pricing_product_info', 10, 3 );
		add_filter( 'gform_replace_merge_tags', 'bld_pricing_merge_tags', 10, 3 );
		add_filter( 'gform_custom_merge_tags', 'bld_pricing_custom_merge_tags', 10, 2 );
		add_action( 'gform_enqueue_scripts', 'bld_pricing_enqueue', 10, 1 );
		add_action( 'gform_register_init_scripts', 'bld_pricing_script', 10, 1 );
	},
	1
);

// ---------------------------------------------------------------- Order lines (server).

/**
 * Number of decimals of a currency.
 *
 * @param string $currency Currency code.
 * @return int
 */
function bld_pricing_decimals( $currency ) {
	return (int) rgar( (array) RGCurrency::get_currency( $currency ), 'decimals', 2 );
}

/**
 * Price of one item of an order line, options included.
 *
 * @param array  $product  Order line.
 * @param string $currency Currency code.
 * @return float
 */
function bld_pricing_unit( $product, $currency ) {
	$unit = (float) GFCommon::to_number( rgar( $product, 'price' ), $currency );
	foreach ( (array) ( $product['options'] ?? [] ) as $option ) {
		$unit += (float) GFCommon::to_number( rgar( (array) $option, 'price' ), $currency );
	}
	return $unit;
}

/**
 * Whether a condition on a field holds for this submission or entry. Hidden fields never match.
 *
 * @param array  $form  Form.
 * @param array  $entry Entry or submission.
 * @param string $field Field ID (or input ID).
 * @param string $op    is, isnot, contains, >, < or any.
 * @param string $value Value to compare with.
 * @return bool
 */
function bld_pricing_matches( $form, $entry, $field, $op, $value ) {
	$source = GFFormsModel::get_field( $form, $field );
	if ( ! $source || GFFormsModel::is_field_hidden( $form, $source, [], $entry ) ) {
		return false;
	}
	$rule = 'any' === $op ? [ 'fieldId' => $field, 'operator' => 'isnot', 'value' => '' ] : [ 'fieldId' => $field, 'operator' => $op, 'value' => $value ];
	return GFCommon::evaluate_conditional_logic( [ 'logicType' => 'all', 'rules' => [ $rule ] ], $form, $entry );
}

/**
 * Works out the extra lines for a form and submission.
 *
 * @param array $cfg      Pricing settings.
 * @param array $form     Form.
 * @param array $entry    Entry or submission.
 * @param float $subtotal Products total.
 * @param float $items    Number of paid items.
 * @param float $shipping Price of the form's own Shipping field.
 * @param int   $places   Currency decimals.
 * @return array{lines: array, shipping: float|null}
 */
function bld_pricing_compute( $cfg, $form, $entry, $subtotal, $items, $shipping, $places ) {
	$on    = $cfg['modules'];
	$round = static fn( $n ) => round( (float) $n, $places );
	$lines = [];
	$off   = 0.0;
	if ( $on['rules'] ) {
		foreach ( $cfg['rules'] as $i => $rule ) {
			if ( 'tax' === $rule['kind'] || ! bld_pricing_matches( $form, $entry, $rule['field'], $rule['op'], $rule['value'] ) ) {
				continue;
			}
			$amount = 'discount_pct' === $rule['kind'] ? $subtotal * $rule['amount'] / 100 : $rule['amount'];
			$amount = min( $round( $amount ), $round( $subtotal - $off ) ); // Never below zero.
			if ( $amount > 0 ) {
				$off                                   += $amount;
				$lines[ 'bld_pricing_discount_' . $i ] = [ 'label' => $rule['label'], 'amount' => -$amount ];
			}
		}
		foreach ( $cfg['rules'] as $i => $rule ) {
			if ( 'tax' === $rule['kind'] && bld_pricing_matches( $form, $entry, $rule['field'], $rule['op'], $rule['value'] ) ) {
				$tax = $round( ( $subtotal - $off ) * $rule['amount'] / 100 );
				if ( $tax > 0 ) {
					$lines[ 'bld_pricing_tax_' . $i ] = [ 'label' => $rule['label'], 'amount' => $tax ];
				}
			}
		}
	}
	$ship = null;
	if ( $on['shipping'] && $subtotal > 0 ) {
		$s    = $cfg['shipping'];
		$ship = ( $s['free_over'] > 0 && $subtotal >= $s['free_over'] ) ? 0.0 : $round( $s['flat'] + $s['per_item'] * $items + $subtotal * $s['percent'] / 100 );
	}
	$running = $subtotal + array_sum( array_column( $lines, 'amount' ) ) + ( null === $ship ? $shipping : $ship );
	if ( $on['card_fee'] && $subtotal > 0 ) {
		$c = $cfg['card_fee'];
		if ( '' === $c['field'] || bld_pricing_matches( $form, $entry, $c['field'], 'is', $c['value'] ) ) {
			$fee = $round( $running * $c['percent'] / 100 + $c['fixed'] );
			if ( $fee > 0 ) {
				$lines['bld_pricing_fee'] = [ 'label' => $c['label'], 'amount' => $fee ];
				$running                 += $fee;
			}
		}
	}
	if ( $on['deposit'] && $cfg['deposit']['percent'] < 100 && $running > 0 ) {
		$due                          = $round( $running * $cfg['deposit']['percent'] / 100 );
		$lines['bld_pricing_balance'] = [ 'label' => $cfg['deposit']['label'], 'amount' => $round( $due - $running ) ];
	}
	return [ 'lines' => $lines, 'shipping' => $ship ];
}

/**
 * Applies the form's modules to its order lines (gform_product_info).
 *
 * @param mixed $info  Order lines: products and shipping.
 * @param mixed $form  Form.
 * @param mixed $entry Entry or submission.
 * @return mixed
 */
function bld_pricing_product_info( $info, $form, $entry ) {
	if ( ! is_array( $info ) || ! is_array( $form ) ) {
		return $info;
	}
	$cfg = bld_pricing_config( $form );
	$on  = $cfg['modules'];
	if ( ! in_array( true, $on, true ) ) {
		return $info;
	}
	$entry    = (array) $entry;
	$currency = (string) rgar( $entry, 'currency' ) ?: GFCommon::get_currency();
	$places   = bld_pricing_decimals( $currency );
	$subtotal = 0.0;
	$items    = 0.0;
	foreach ( (array) rgar( $info, 'products' ) as $key => $product ) {
		$unit     = bld_pricing_unit( $product, $currency );
		$quantity = (float) GFCommon::to_number( rgar( $product, 'quantity' ), $currency );
		$subtotal += $unit * $quantity;
		$items    += 0.0 !== round( $unit, 4 ) ? $quantity : 0;
		if ( $on['hide_zero'] && 0.0 === round( $unit, 4 ) ) {
			unset( $info['products'][ $key ] );
			continue;
		}
		if ( $on['option_labels'] ) {
			foreach ( (array) ( $product['options'] ?? [] ) as $i => $option ) {
				$price = (float) GFCommon::to_number( rgar( (array) $option, 'price' ), $currency );
				$label = (string) rgar( (array) $option, 'option_label' ) . ( 0.0 !== round( $price, 4 ) ? ' (' . ( $price > 0 ? '+' : '' ) . GFCommon::to_money( $price, $currency ) . ')' : '' );
				$info['products'][ $key ]['options'][ $i ]['option_label'] = $label;
				$info['products'][ $key ]['options'][ $i ]['option_name']  = $label;
			}
		}
		if ( $on['decimal_qty'] && $quantity > 0 && floor( $quantity ) !== $quantity ) {
			foreach ( array_keys( (array) ( $info['products'][ $key ]['options'] ?? [] ) ) as $i ) {
				$info['products'][ $key ]['options'][ $i ]['price'] = 0; // Now inside the line amount.
			}
			$info['products'][ $key ]['name']     = sprintf( '%s (%s x %s)', rgar( $product, 'name' ), 0 + $quantity, GFCommon::to_money( $unit, $currency ) );
			$info['products'][ $key ]['price']    = GFCommon::to_money( round( $unit * $quantity, $places ), $currency );
			$info['products'][ $key ]['quantity'] = 1;
		}
	}
	$subtotal  = round( $subtotal, $places );
	$own_ship  = (float) GFCommon::to_number( rgars( $info, 'shipping/price' ), $currency );
	$result    = bld_pricing_compute( $cfg, $form, $entry, $subtotal, $items, $own_ship, $places );
	$lines     = apply_filters( 'bld_pricing_lines', $result['lines'], $form, $entry );
	$lines     = is_array( $lines ) ? $lines : $result['lines'];
	$ship      = null === $result['shipping'] ? $own_ship : $result['shipping'];
	$due       = round( $subtotal + $ship + array_sum( array_map( static fn( $l ) => (float) rgar( (array) $l, 'amount' ), $lines ) ), $places );
	$want      = apply_filters( 'bld_pricing_total', $due, $form, $entry );
	if ( is_numeric( $want ) && round( (float) $want, $places ) !== $due ) {
		$lines['bld_pricing_adjust'] = [ 'label' => 'Adjustment', 'amount' => round( (float) $want - $due, $places ) ];
		$due                         = round( (float) $want, $places );
	}
	if ( null !== $result['shipping'] ) {
		$info['shipping'] = [
			'id'    => rgars( $info, 'shipping/id' ),
			'name'  => $ship > 0 ? $cfg['shipping']['label'] : '',
			'price' => $ship,
		];
	}
	foreach ( $lines as $key => $line ) {
		$amount = round( (float) rgar( (array) $line, 'amount' ), $places );
		if ( 0.0 !== $amount ) {
			$info['products'][ sanitize_key( (string) $key ) ] = [ 'name' => sanitize_text_field( (string) rgar( (array) $line, 'label' ) ), 'price' => GFCommon::to_money( $amount, $currency ), 'quantity' => 1, 'options' => [] ];
		}
	}
	$balance             = isset( $lines['bld_pricing_balance'] ) ? -(float) $lines['bld_pricing_balance']['amount'] : 0.0;
	$info['bld_pricing'] = [ 'subtotal' => $subtotal, 'order_total' => round( $due + $balance, $places ), 'balance' => round( $balance, $places ) ];
	return $info;
}

// ---------------------------------------------------------------- Quantities and minimum.

/**
 * Accepts a quantity with the form's allowed decimals when that is its only problem
 * (gform_field_validation, priority 1 so the error seen is Gravity Forms' own).
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_pricing_validate_quantity( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || ! empty( $result['is_valid'] ) || ! is_object( $field ) || ! is_array( $form ) ) {
		return $result;
	}
	$cfg      = bld_pricing_config( $form );
	$input_id = bld_pricing_quantity_input( $field );
	if ( ! $cfg['modules']['decimal_qty'] || ! $input_id ) {
		return $result;
	}
	$quantity = is_array( $value ) ? rgar( $value, $input_id ) : $value;
	$quantity = trim( (string) ( is_scalar( $quantity ) ? $quantity : '' ) );
	if ( ! preg_match( '/^\d*\.\d{1,' . $cfg['decimals'] . '}$/', $quantity ) || 0 >= (float) $quantity ) {
		return $result;
	}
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
 * Where a field keeps its quantity, or null.
 *
 * @param GF_Field $field Field.
 * @return string|null
 */
function bld_pricing_quantity_input( $field ) {
	if ( 'product' === $field->type && in_array( $field->get_input_type(), [ 'singleproduct', 'calculation', 'hiddenproduct' ], true ) && empty( $field->disableQuantity ) ) {
		return $field->id . '.3';
	}
	return 'quantity' === $field->type && 'number' === $field->get_input_type() ? (string) $field->id : null;
}

/**
 * Lets quantity boxes take decimals (gform_field_content).
 *
 * @param mixed $content Field markup.
 * @param mixed $field   Field.
 * @return mixed
 */
function bld_pricing_quantity_input_markup( $content, $field ) {
	if ( ! is_string( $content ) || ! is_object( $field ) || is_admin() || ! bld_pricing_quantity_input( $field ) ) {
		return $content;
	}
	$form = GFAPI::get_form( (int) $field->formId );
	if ( ! is_array( $form ) || ! bld_pricing_config( $form )['modules']['decimal_qty'] ) {
		return $content;
	}
	return preg_replace_callback(
		"/<input\\b[^>]*\\bname='input_{$field->id}(?:\\.3)?'[^>]*>/",
		static fn( $m ) => preg_replace( '/^<input\b/', "<input step='any' inputmode='decimal'", preg_replace( "/\\s(step|inputmode)='[^']*'/", '', $m[0] ) ),
		$content
	);
}

/**
 * Refuses an order below the minimum number of paid items, on the final submit (gform_validation).
 *
 * @param mixed $validation Validation result.
 * @return mixed
 */
function bld_pricing_validate_minimum( $validation ) {
	$form = is_array( $validation ) ? rgar( $validation, 'form' ) : null;
	if ( ! is_array( $form ) ) {
		return $validation;
	}
	$cfg = bld_pricing_config( $form );
	if ( ! $cfg['modules']['min_qty'] || ! $cfg['min_qty'] || 0 !== absint( rgpost( 'gform_target_page_number_' . $form['id'] ) ) ) {
		return $validation;
	}
	$count = 0.0;
	foreach ( (array) rgar( bld_pricing_raw_products( $form ), 'products' ) as $product ) {
		if ( 0.0 !== round( bld_pricing_unit( $product, GFCommon::get_currency() ), 4 ) ) {
			$count += (float) GFCommon::to_number( rgar( $product, 'quantity' ) );
		}
	}
	if ( $count >= $cfg['min_qty'] ) {
		return $validation;
	}
	foreach ( $form['fields'] as $field ) {
		if ( 'product' === $field->type && ! GFFormsModel::is_field_hidden( $form, $field, [] ) ) {
			if ( ! $field->failed_validation ) {
				$field->failed_validation  = true;
				$field->validation_message = strtr( $cfg['min_msg'], [ '{min}' => $cfg['min_qty'], '{count}' => 0 + round( $count, 4 ) ] );
			}
			$validation['is_valid']               = false;
			$validation['form']                   = $form;
			$validation['failed_validation_page'] = max( 1, (int) $field->pageNumber );
			break;
		}
	}
	return $validation;
}

/**
 * The order lines as Gravity Forms builds them from the submission, without any
 * gform_product_info filter (this suite's own lines included).
 *
 * @param array $form Form.
 * @return array
 */
function bld_pricing_raw_products( $form ) {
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

// ---------------------------------------------------------------- Merge tags.

/**
 * Replaces the subtotal, order total and balance merge tags (gform_replace_merge_tags).
 *
 * @param mixed $text  Text.
 * @param mixed $form  Form.
 * @param mixed $entry Entry.
 * @return mixed
 */
function bld_pricing_merge_tags( $text, $form, $entry ) {
	if ( ! is_string( $text ) || false === strpos( $text, '{bld_pricing_' ) || ! is_array( $form ) || ! is_array( $entry ) || empty( $entry['id'] ) ) {
		return $text;
	}
	if ( ! bld_pricing_config( $form )['modules']['merge_tags'] ) {
		return $text;
	}
	$info    = GFCommon::get_product_fields( $form, $entry );
	$summary = (array) rgar( $info, 'bld_pricing' );
	if ( ! $summary ) { // No other module ran: the products total alone.
		$sub     = 0.0;
		$cur     = (string) rgar( $entry, 'currency' );
		$summary = [ 'subtotal' => 0.0, 'order_total' => 0.0, 'balance' => 0.0 ];
		foreach ( (array) rgar( $info, 'products' ) as $product ) {
			$sub += bld_pricing_unit( $product, $cur ) * (float) GFCommon::to_number( rgar( $product, 'quantity' ), $cur );
		}
		$summary['subtotal']    = $sub;
		$summary['order_total'] = $sub + (float) GFCommon::to_number( rgars( $info, 'shipping/price' ), $cur );
	}
	foreach ( [ 'subtotal', 'order_total', 'balance' ] as $key ) {
		$text = str_replace( '{bld_pricing_' . $key . '}', esc_html( GFCommon::to_money( (float) $summary[ $key ], (string) rgar( $entry, 'currency' ) ) ), $text );
	}
	return $text;
}

/**
 * Lists the merge tags in the form editor (gform_custom_merge_tags).
 *
 * @param mixed $tags    Custom merge tags.
 * @param mixed $form_id Form ID.
 * @return mixed
 */
function bld_pricing_custom_merge_tags( $tags, $form_id ) {
	$form = GFAPI::get_form( (int) $form_id );
	if ( is_array( $tags ) && is_array( $form ) && bld_pricing_config( $form )['modules']['merge_tags'] ) {
		$tags[] = [ 'label' => 'Order subtotal (products)', 'tag' => '{bld_pricing_subtotal}' ];
		$tags[] = [ 'label' => 'Order total before deposit', 'tag' => '{bld_pricing_order_total}' ];
		$tags[] = [ 'label' => 'Balance due later', 'tag' => '{bld_pricing_balance}' ];
	}
	return $tags;
}

// ---------------------------------------------------------------- Browser.

/**
 * Loads Gravity Forms' rule matcher on forms with rules or a card fee (gform_enqueue_scripts).
 *
 * @param mixed $form Form.
 */
function bld_pricing_enqueue( $form ) {
	$on = is_array( $form ) ? bld_pricing_config( $form )['modules'] : [];
	if ( ! empty( $on['rules'] ) || ! empty( $on['card_fee'] ) ) {
		wp_enqueue_script( 'gform_conditional_logic' );
	}
}

/**
 * Shows the same lines under the Total field while the visitor fills in the form
 * (gform_register_init_scripts). Display only: the server works out the charge.
 *
 * @param mixed $form Form.
 */
function bld_pricing_script( $form ) {
	if ( ! is_array( $form ) ) {
		return;
	}
	$cfg = bld_pricing_config( $form );
	$on  = $cfg['modules'];
	if ( ! $on['rules'] && ! $on['shipping'] && ! $on['card_fee'] && ! $on['deposit'] ) {
		return;
	}
	$data = [
		'on'       => $on,
		'rules'    => $on['rules'] ? $cfg['rules'] : [],
		'shipping' => $cfg['shipping'],
		'fee'      => $cfg['card_fee'],
		'deposit'  => $cfg['deposit'],
		'places'   => bld_pricing_decimals( GFCommon::get_currency() ),
	];
	$script = '(() => {
		const formId = ' . (int) $form['id'] . ', c = ' . wp_json_encode( $data ) . ';
		const form = document.getElementById(`gform_${formId}`);
		if (!form || !window.gform || !gform.addFilter) { return; }
		const round = (n) => Number(Math.round(Number(n + "e" + c.places)) + "e-" + c.places);
		const money = (n) => typeof gformFormatMoney === "function" ? gformFormatMoney(n, true) : n.toFixed(c.places);
		const match = (field, op, value) => {
			if (typeof gf_is_match !== "function") { return false; }
			const box = document.getElementById(`field_${formId}_${String(field).split(".")[0]}`);
			if (!box || box.style.display === "none") { return false; }
			return op === "any" ? gf_is_match(formId, { fieldId: field, operator: "isnot", value: "" }) : gf_is_match(formId, { fieldId: field, operator: op, value: value });
		};
		const lines = (total) => {
			const st = gform.state && gform.state.get ? gform.state.get(formId, "products") : null;
			let sub = 0, items = 0, own = 0;
			if (st && st.products) {
				st.products.forEach((p) => {
					const unit = Number(p.price) + (p.options || []).reduce((a, o) => a + Number(o.price), 0);
					sub += unit * Number(p.quantity);
					if (unit !== 0) { items += Number(p.quantity); }
				});
				own = st.shipping ? Number(st.shipping.price) : 0;
			} else {
				own = typeof gformGetShippingPrice === "function" ? gformGetShippingPrice(formId) : 0;
				sub = total - own;
			}
			sub = round(sub);
			const out = [];
			let off = 0, extra = 0;
			if (c.on.rules) {
				c.rules.forEach((r) => {
					if (r.kind === "tax" || !match(r.field, r.op, r.value)) { return; }
					let a = r.kind === "discount_pct" ? sub * r.amount / 100 : r.amount;
					a = Math.min(round(a), round(sub - off));
					if (a > 0) { off += a; extra -= a; out.push([r.label, -a]); }
				});
				c.rules.forEach((r) => {
					if (r.kind !== "tax" || !match(r.field, r.op, r.value)) { return; }
					const t = round((sub - off) * r.amount / 100);
					if (t > 0) { extra += t; out.push([r.label, t]); }
				});
			}
			let ship = own;
			if (c.on.shipping && sub > 0) {
				const s = c.shipping;
				ship = s.free_over > 0 && sub >= s.free_over ? 0 : round(s.flat + s.per_item * items + sub * s.percent / 100);
				out.push([s.label, ship]);
			}
			let running = sub + extra + ship;
			if (c.on.card_fee && sub > 0 && (c.fee.field === "" || match(c.fee.field, "is", c.fee.value))) {
				const f = round(running * c.fee.percent / 100 + c.fee.fixed);
				if (f > 0) { out.push([c.fee.label, f]); running += f; }
			}
			if (c.on.deposit && c.deposit.percent < 100 && running > 0) {
				const due = round(running * c.deposit.percent / 100);
				out.push([c.deposit.label, round(due - running)]);
				running = due;
			}
			return { out, due: round(running) };
		};
		window.bldPricing = window.bldPricing || {};
		if (!Object.keys(window.bldPricing).length) {
			gform.addFilter("gform_product_total", (total, id) => {
				const run = window.bldPricing[Number(id)];
				return run ? run(total) : total;
			}, 50);
			// Gravity Forms 3 only recounts the total when its products change, so the order carries
			// the values the rules read: a changed rule field is then a changed order.
			if (gform.utils && gform.utils.addFilter) {
				gform.utils.addFilter("gform/products/pre_product_change", (data) => {
					const sig = window.bldPricingSig && window.bldPricingSig[Number(data.formId)];
					if (sig && data.products) { data.products.bldPricing = sig(); }
					return data;
				});
			}
		}
		window.bldPricingSig = window.bldPricingSig || {};
		window.bldPricingSig[formId] = () => [...form.querySelectorAll("input, select, textarea")]
			.filter((el) => !el.closest(".gfield--type-product, .gfield--type-option, .gfield--type-quantity, .gfield--type-total"))
			.map((el) => (el.type === "checkbox" || el.type === "radio") ? (el.checked ? el.value : "") : el.value).join("|");
		if (!form.dataset.bldPricing) {
			form.dataset.bldPricing = "1";
			form.addEventListener("change", () => {
				if (gform.products && gform.products.updateProducts) { gform.products.updateProducts(formId); }
				else if (typeof gformCalculateTotalPrice === "function") { gformCalculateTotalPrice(formId); }
			});
		}
		window.bldPricing[formId] = (total) => {
			const r = lines(total);
			const box = form.querySelector(".ginput_container_total");
			if (box) {
				let list = box.parentNode.querySelector(".bld-pricing-lines");
				if (!list) {
					list = document.createElement("ul");
					list.className = "bld-pricing-lines";
					list.setAttribute("aria-live", "polite");
					box.after(list);
				}
				const html = r.out.filter((l) => l[1] !== 0 || l[0] === c.shipping.label).map((l) => `<li><span>${l[0].replace(/[<>&"]/g, "")}</span> <span>${money(l[1])}</span></li>`).join("");
				if (list.innerHTML !== html) { list.innerHTML = html; }
			}
			return r.due;
		};
	})();';
	GFFormDisplay::add_init_script( (int) $form['id'], 'bld_pricing', GFFormDisplay::ON_PAGE_RENDER, $script );
}

// ---------------------------------------------------------------- Form settings > Pricing.

/**
 * Adds the Pricing tab to form settings (gform_form_settings_menu).
 *
 * @param mixed $tabs    Tabs.
 * @param mixed $form_id Form ID.
 * @return mixed
 */
function bld_pricing_menu( $tabs, $form_id ) {
	if ( is_array( $tabs ) && GFCommon::current_user_can_any( BLD_PRICING_CAPABILITY ) ) {
		$tabs[] = [ 'name' => 'bld_pricing', 'label' => 'Pricing', 'icon' => 'gform-icon--cog' ];
	}
	return $tabs;
}

/**
 * The Pricing screen of a form.
 */
function bld_pricing_page() {
	if ( ! GFCommon::current_user_can_any( BLD_PRICING_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change pricing settings.', 403 );
	}
	$form_id = absint( rgget( 'id' ) );
	$form    = GFAPI::get_form( $form_id );
	if ( ! is_array( $form ) ) {
		wp_die( 'That form does not exist.', 404 );
	}
	$cfg     = bld_pricing_config( $form );
	$fields  = [ '' => 'Choose a field' ];
	$has_pro = false;
	foreach ( (array) $form['fields'] as $f ) {
		$has_pro = $has_pro || in_array( $f->type, [ 'product', 'option', 'shipping' ], true );
		if ( ! $f->displayOnly && 'total' !== $f->type ) {
			$fields[ (string) $f->id ] = GFCommon::get_label( $f ) . ' (ID ' . $f->id . ')';
		}
	}
	$select = static function ( $name, $value, $id, $options ) {
		$out = '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '">';
		foreach ( $options as $k => $label ) {
			$out .= '<option value="' . esc_attr( (string) $k ) . '"' . selected( (string) $value, (string) $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $out . '</select>';
	};
	$num = static fn( $name, $value, $id, $step = '0.01' ) => '<input type="number" min="0" step="' . esc_attr( $step ) . '" class="small-text" name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '" value="' . esc_attr( (string) ( 0 + $value ) ) . '" />';
	$txt = static fn( $name, $value, $id ) => '<input type="text" class="regular-text" name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '" value="' . esc_attr( (string) $value ) . '" />';
	GFFormSettings::page_header( 'Pricing' );
	echo '<div class="bld-pricing">';
	if ( isset( $_GET['bld_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- display only.
		echo '<div class="notice notice-success" role="status"><p>Pricing settings saved. Values out of range were set to the nearest allowed value.</p></div>';
	}
	if ( ! $has_pro ) {
		echo '<div class="notice notice-info"><p>This form has no product fields yet. Add a product field in the form editor first; these settings work on the order it builds.</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_pricing_save_' . $form_id );
	echo '<input type="hidden" name="action" value="bld_pricing_save" /><input type="hidden" name="form_id" value="' . (int) $form_id . '" />';
	echo '<h3>Modules</h3><fieldset><legend class="screen-reader-text">Modules</legend>';
	foreach ( bld_pricing_modules() as $slug => $label ) {
		echo '<p><label><input type="checkbox" name="cfg[modules][' . esc_attr( $slug ) . ']" value="1" ' . checked( $cfg['modules'][ $slug ], true, false ) . ' /> ' . esc_html( $label ) . '</label></p>';
	}
	echo '</fieldset><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="bld_pricing_decimals">Decimals in quantities</label></th><td>' . $select( 'cfg[decimals]', $cfg['decimals'], 'bld_pricing_decimals', [ 1 => '1 (2.5)', 2 => '2 (2.25)', 3 => '3', 4 => '4' ] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_min">Minimum paid items</label></th><td>' . $num( 'cfg[min_qty]', $cfg['min_qty'], 'bld_pricing_min', '1' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_min_msg">Minimum error</label></th><td>' . $txt( 'cfg[min_msg]', $cfg['min_msg'], 'bld_pricing_min_msg' ) . '<p class="description">{min} is the minimum, {count} the items ordered.</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '</tbody></table><h3>Calculated shipping</h3><table class="form-table" role="presentation"><tbody>';
	$s = $cfg['shipping'];
	echo '<tr><th scope="row"><label for="bld_pricing_s_label">Label</label></th><td>' . $txt( 'cfg[shipping][label]', $s['label'], 'bld_pricing_s_label' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_s_flat">Flat amount</label></th><td>' . $num( 'cfg[shipping][flat]', $s['flat'], 'bld_pricing_s_flat' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_s_item">Per paid item</label></th><td>' . $num( 'cfg[shipping][per_item]', $s['per_item'], 'bld_pricing_s_item' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_s_pct">% of subtotal</label></th><td>' . $num( 'cfg[shipping][percent]', $s['percent'], 'bld_pricing_s_pct' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_s_free">Free from subtotal</label></th><td>' . $num( 'cfg[shipping][free_over]', $s['free_over'], 'bld_pricing_s_free' ) . '<p class="description">0 means never free.</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '</tbody></table><h3>Tax and discount rules</h3><table class="widefat striped" style="max-width:1100px"><thead><tr><th scope="col">When field</th><th scope="col">Condition</th><th scope="col">Value</th><th scope="col">Then</th><th scope="col">Amount</th><th scope="col">Line label</th></tr></thead><tbody>';
	$rules = $cfg['rules'];
	for ( $i = 0; $i < 3; $i++ ) {
		$rules[] = [ 'field' => '', 'op' => 'is', 'value' => '', 'kind' => 'tax', 'amount' => 0, 'label' => '' ];
	}
	$ops   = [ 'is' => 'is', 'isnot' => 'is not', 'contains' => 'contains', '>' => 'greater than', '<' => 'less than', 'any' => 'has any value' ];
	$kinds = [ 'tax' => 'add tax (%)', 'discount_pct' => 'take off (%)', 'discount_fixed' => 'take off (amount)' ];
	foreach ( array_values( $rules ) as $i => $r ) {
		echo '<tr><td><label class="screen-reader-text" for="bld_pricing_rf' . (int) $i . '">When field</label>' . $select( 'rules[' . $i . '][field]', $r['field'], 'bld_pricing_rf' . $i, $fields ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
		echo '<td><label class="screen-reader-text" for="bld_pricing_ro' . (int) $i . '">Condition</label>' . $select( 'rules[' . $i . '][op]', $r['op'], 'bld_pricing_ro' . $i, $ops ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
		echo '<td><label class="screen-reader-text" for="bld_pricing_rv' . (int) $i . '">Value</label><input type="text" name="rules[' . (int) $i . '][value]" id="bld_pricing_rv' . (int) $i . '" value="' . esc_attr( $r['value'] ) . '" /></td>';
		echo '<td><label class="screen-reader-text" for="bld_pricing_rk' . (int) $i . '">Then</label>' . $select( 'rules[' . $i . '][kind]', $r['kind'], 'bld_pricing_rk' . $i, $kinds ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
		echo '<td><label class="screen-reader-text" for="bld_pricing_ra' . (int) $i . '">Amount</label>' . $num( 'rules[' . $i . '][amount]', $r['amount'], 'bld_pricing_ra' . $i ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
		echo '<td><label class="screen-reader-text" for="bld_pricing_rl' . (int) $i . '">Line label</label><input type="text" name="rules[' . (int) $i . '][label]" id="bld_pricing_rl' . (int) $i . '" value="' . esc_attr( $r['label'] ) . '" placeholder="Tax" /></td></tr>';
	}
	echo '</tbody></table><p class="description">Save to get three more empty rows. A row without a field is removed.</p>';
	$c = $cfg['card_fee'];
	echo '<h3>Card fee</h3><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="bld_pricing_c_label">Label</label></th><td>' . $txt( 'cfg[card_fee][label]', $c['label'], 'bld_pricing_c_label' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_c_pct">Percent</label></th><td>' . $num( 'cfg[card_fee][percent]', $c['percent'], 'bld_pricing_c_pct' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_c_fixed">Fixed amount</label></th><td>' . $num( 'cfg[card_fee][fixed]', $c['fixed'], 'bld_pricing_c_fixed' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_c_field">Only when field</label></th><td>' . $select( 'cfg[card_fee][field]', $c['field'], 'bld_pricing_c_field', [ '' => 'Always add the fee' ] + array_slice( $fields, 1, null, true ) ) . ' <label for="bld_pricing_c_value">is</label> <input type="text" id="bld_pricing_c_value" name="cfg[card_fee][value]" value="' . esc_attr( $c['value'] ) . '" placeholder="card" /></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '</tbody></table><h3>Deposit</h3><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="bld_pricing_d_pct">Charge now (%)</label></th><td>' . $num( 'cfg[deposit][percent]', $cfg['deposit']['percent'], 'bld_pricing_d_pct' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_d_label">Balance line label</label></th><td>' . $txt( 'cfg[deposit][label]', $cfg['deposit']['label'], 'bld_pricing_d_label' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '</tbody></table>';
	submit_button( 'Save Pricing' );
	echo '<p>Help: switch on a module, fill in its values and save; a module that is off ignores its values. More snippets in the <a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">snippet library</a>.</p></form></div>';
	GFFormSettings::page_footer();
}

/**
 * Saves a form's Pricing settings (admin-post).
 */
function bld_pricing_save() {
	$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked next.
	check_admin_referer( 'bld_pricing_save_' . $form_id );
	if ( ! GFCommon::current_user_can_any( BLD_PRICING_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change pricing settings.', 403 );
	}
	$form = GFAPI::get_form( $form_id );
	if ( ! is_array( $form ) ) {
		wp_die( 'That form does not exist.', 404 );
	}
	$raw          = isset( $_POST['cfg'] ) && is_array( $_POST['cfg'] ) ? wp_unslash( $_POST['cfg'] ) : [];
	$raw['rules'] = isset( $_POST['rules'] ) && is_array( $_POST['rules'] ) ? array_values( wp_unslash( $_POST['rules'] ) ) : [];
	$form['bld_pricing'] = bld_pricing_config( [ 'bld_pricing' => $raw ] );
	GFAPI::update_form( $form );
	wp_safe_redirect( admin_url( 'admin.php?page=gf_edit_forms&view=settings&subview=bld_pricing&id=' . $form_id . '&bld_saved=1' ) );
	exit;
}

// ---------------------------------------------------------------- Forms > Settings > Pricing Kit.

/**
 * The site currency format, cleaned.
 *
 * @return array
 */
function bld_pricing_currency_config() {
	$raw = get_option( 'bld_pricing_currency', [] );
	$raw = is_array( $raw ) ? $raw : [];
	$sep = static fn( $v ) => in_array( $v, [ ',', '.', ' ', "'", '' ], true ) ? $v : null;
	return [
		'decimals' => isset( $raw['decimals'] ) && '' !== $raw['decimals'] ? max( 0, min( 3, (int) $raw['decimals'] ) ) : null,
		'position' => in_array( $raw['position'] ?? '', [ 'left', 'right' ], true ) ? $raw['position'] : '',
		'thousand' => isset( $raw['thousand'] ) ? $sep( $raw['thousand'] ) : null,
		'decimal'  => in_array( $raw['decimal'] ?? '', [ '.', ',' ], true ) ? $raw['decimal'] : '',
	];
}

/**
 * Applies the site currency format (gform_currencies).
 *
 * @param mixed $currencies Currencies.
 * @return mixed
 */
function bld_pricing_currencies( $currencies ) {
	$code = (string) get_option( 'rg_gforms_currency', 'USD' ) ?: 'USD';
	if ( ! is_array( $currencies ) || ! isset( $currencies[ $code ] ) ) {
		return $currencies;
	}
	$cfg = bld_pricing_currency_config();
	$cur = &$currencies[ $code ];
	if ( null !== $cfg['decimals'] ) {
		$cur['decimals'] = $cfg['decimals'];
	}
	if ( '' !== $cfg['position'] ) {
		$symbol              = (string) ( '' !== (string) $cur['symbol_left'] ? $cur['symbol_left'] : $cur['symbol_right'] );
		$cur['symbol_left']  = 'left' === $cfg['position'] ? $symbol : '';
		$cur['symbol_right'] = 'right' === $cfg['position'] ? $symbol : '';
		$cur['symbol_padding'] = 'right' === $cfg['position'] ? ' ' : '';
	}
	if ( null !== $cfg['thousand'] ) {
		$cur['thousand_separator'] = $cfg['thousand'];
	}
	if ( '' !== $cfg['decimal'] ) {
		$cur['decimal_separator'] = $cfg['decimal'];
	}
	return $currencies;
}

/**
 * Adds the Pricing Kit tab to Forms > Settings (gform_settings_menu).
 *
 * @param mixed $tabs Tabs.
 * @return mixed
 */
function bld_pricing_currency_menu( $tabs ) {
	if ( is_array( $tabs ) && GFCommon::current_user_can_any( 'gravityforms_edit_settings' ) ) {
		$tabs[60] = [ 'name' => 'bld_pricing_currency', 'label' => 'Pricing Kit', 'icon' => 'gform-icon--cog' ];
	}
	return $tabs;
}

/**
 * The site currency format screen.
 */
function bld_pricing_currency_page() {
	if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_settings' ) ) {
		wp_die( 'You do not have permission to change the currency format.', 403 );
	}
	$cfg  = bld_pricing_currency_config();
	$code = (string) get_option( 'rg_gforms_currency', 'USD' ) ?: 'USD';
	$opt  = static function ( $name, $value, $id, $options ) {
		$out = '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '">';
		foreach ( $options as $k => $label ) {
			$out .= '<option value="' . esc_attr( (string) $k ) . '"' . selected( (string) $value, (string) $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $out . '</select>';
	};
	echo '<div class="bld-pricing"><h2>Currency format</h2>';
	if ( isset( $_GET['bld_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- display only.
		echo '<div class="notice notice-success" role="status"><p>Currency format saved.</p></div>';
	}
	echo '<p>Changes how ' . esc_html( $code ) . ' amounts look on every form, in entries and in notifications. Leave a setting on "Gravity Forms default" to keep it. Example now: <strong>' . esc_html( GFCommon::to_money( 1234.567, $code ) ) . '</strong></p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_pricing_currency_save' );
	echo '<input type="hidden" name="action" value="bld_pricing_currency_save" /><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="bld_pricing_cd">Decimals</label></th><td>' . $opt( 'cur[decimals]', $cfg['decimals'] ?? '', 'bld_pricing_cd', [ '' => 'Gravity Forms default', 0 => '0', 1 => '1', 2 => '2', 3 => '3' ] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_cp">Symbol position</label></th><td>' . $opt( 'cur[position]', $cfg['position'], 'bld_pricing_cp', [ '' => 'Gravity Forms default', 'left' => 'Before the amount', 'right' => 'After the amount' ] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_ct">Thousands separator</label></th><td>' . $opt( 'cur[thousand]', $cfg['thousand'] ?? 'default', 'bld_pricing_ct', [ 'default' => 'Gravity Forms default', ',' => 'Comma', '.' => 'Point', ' ' => 'Space', "'" => 'Apostrophe', '' => 'None' ] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_pricing_cs">Decimal separator</label></th><td>' . $opt( 'cur[decimal]', $cfg['decimal'], 'bld_pricing_cs', [ '' => 'Gravity Forms default', '.' => 'Point', ',' => 'Comma' ] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '</tbody></table>';
	submit_button( 'Save currency format' );
	echo '</form></div>';
}

/**
 * Saves the site currency format (admin-post).
 */
function bld_pricing_currency_save() {
	check_admin_referer( 'bld_pricing_currency_save' );
	if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_settings' ) ) {
		wp_die( 'You do not have permission to change the currency format.', 403 );
	}
	$raw = isset( $_POST['cur'] ) && is_array( $_POST['cur'] ) ? wp_unslash( $_POST['cur'] ) : [];
	$val = [
		'decimals' => isset( $raw['decimals'] ) && '' !== $raw['decimals'] ? max( 0, min( 3, (int) $raw['decimals'] ) ) : '',
		'position' => in_array( $raw['position'] ?? '', [ 'left', 'right' ], true ) ? $raw['position'] : '',
		'decimal'  => in_array( $raw['decimal'] ?? '', [ '.', ',' ], true ) ? $raw['decimal'] : '',
	];
	if ( in_array( $raw['thousand'] ?? 'default', [ ',', '.', ' ', "'", '' ], true ) ) {
		$val['thousand'] = $raw['thousand'];
	}
	update_option( 'bld_pricing_currency', $val, false );
	wp_safe_redirect( admin_url( 'admin.php?page=gf_settings&subview=bld_pricing_currency&bld_saved=1' ) );
	exit;
}
