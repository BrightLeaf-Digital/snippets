<?php
/**
 * Edit Products and Payment Details on Gravity Flow User Input Steps
 *
 * @gravityforms
 * @gravityflow
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Let an assignee change the products on an order during a Gravity Flow User Input step, safely:
 * prices only where the step allows it, nothing once the order is paid, a note of every change,
 * and the payment amount kept in step with the new total until payment.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Flow 2.9 or later, with product fields marked editable on the step.
 *
 * CONFIGURATION:
 * - `BLD_GF_PAYEDIT_LOCKED_STATUSES`: payment statuses that lock the products, comma separated.
 *   Default: Authorized, Paid, Processing, Active, Refunded, Voided, Cancelled.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - In the step's settings, under Editable fields:
 *   - "Products whose price can be changed": product field IDs, for example "5, 7". Those show a
 *     price box to the assignee. Leave it empty to keep every price as it is.
 *   - "Update the payment amount": the entry's payment amount follows the new total while the
 *     order is unpaid.
 *
 * FEATURES:
 * - A price sent for any other product is replaced with the saved price on the server, so a
 *   changed form cannot lower or raise it.
 * - Once the order is paid, changes to products are refused with a message on the field.
 * - Each save adds an entry note with every changed product line and the old and new total.
 * - The payment amount is updated under a lock, and only after checking again that the order is
 *   still unpaid. If that fails, the site admin gets an email.
 *
 * NOTES:
 * - Never contacts the payment gateway. Charging the new amount is up to your payment process.
 * - Gravity Flow already saves editable product fields and works out the total again on the server.
 * - Drop down, radio and user-defined price products are checked by Gravity Forms itself and are
 *   left as Gravity Flow saves them.
 */

// === BEGIN CONFIG ===
/**
 * Payment statuses that lock the products.
 *
 * @config string Payment statuses that lock the products, comma separated
 */
const BLD_GF_PAYEDIT_LOCKED_STATUSES = 'Authorized,Paid,Processing,Active,Refunded,Voided,Cancelled';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! function_exists( 'gravity_flow' ) || ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gravityflow_step_settings_fields', 'bld_gf_payedit_settings', 10, 2 );
		add_filter( 'gform_pre_validation', 'bld_gf_payedit_guard', 20, 1 );
		add_filter( 'gform_field_validation', 'bld_gf_payedit_validate', 20, 4 );
		add_action( 'gform_after_update_entry', 'bld_gf_payedit_after_save', 10, 3 );
		add_filter( 'gform_field_content', 'bld_gf_payedit_price_box', 20, 2 );
	}
);

/**
 * Adds the two step settings after "Editable fields" on steps that have it.
 *
 * @param mixed $settings Step settings sections.
 * @param mixed $step_id  Step ID.
 * @return mixed
 */
function bld_gf_payedit_settings( $settings, $step_id ) {
	if ( ! is_array( $settings ) ) {
		return $settings;
	}
	$ours = [
		[
			'name'    => 'bld_gf_payedit_price_fields',
			'label'   => 'Products whose price can be changed',
			'type'    => 'text',
			'class'   => 'medium',
			'tooltip' => 'Product field IDs, comma separated. Other product prices stay as saved.',
		],
		[
			'name'    => 'bld_gf_payedit_sync_setting',
			'label'   => 'Payment amount',
			'type'    => 'checkbox',
			'choices' => [ [ 'label' => 'Update the payment amount to the new total while the order is unpaid', 'name' => 'bld_gf_payedit_sync' ] ],
		],
	];
	foreach ( $settings as $s => $section ) {
		foreach ( (array) rgar( $section, 'fields' ) as $i => $field ) {
			if ( 'editable_fields[]' === rgar( $field, 'name' ) ) {
				array_splice( $settings[ $s ]['fields'], $i + 1, 0, $ours );
				break;
			}
		}
	}
	return $settings;
}

/** Whether a payment status locks the products. */
function bld_gf_payedit_locked( $entry ) {
	$locked = array_map( 'strtolower', array_map( 'trim', explode( ',', (string) BLD_GF_PAYEDIT_LOCKED_STATUSES ) ) );
	return in_array( strtolower( (string) rgar( $entry, 'payment_status' ) ), $locked, true );
}

/**
 * The step and entry being saved from the workflow detail page, or null elsewhere.
 *
 * @param array $form  Form.
 * @param bool  $saving True when a save is posted, false when the page renders.
 * @return array|null [ step, entry ]
 */
function bld_gf_payedit_context( $form, $saving ) {
	$entry_id = absint( rgget( 'lid' ) );
	if ( ! $entry_id || ! is_array( $form ) || ( $saving && ( empty( $_POST['gforms_save_entry'] ) || ! rgpost( 'step_id' ) ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- Gravity Flow verifies the nonce before saving.
		return null;
	}
	$entry = GFAPI::get_entry( $entry_id );
	if ( is_wp_error( $entry ) || (int) $entry['form_id'] !== (int) rgar( $form, 'id' ) ) {
		return null;
	}
	$step = gravity_flow()->get_current_step( $form, $entry );
	if ( ! $step || ! method_exists( $step, 'get_editable_fields' ) || ( $saving && (int) $step->get_id() !== absint( rgpost( 'step_id' ) ) ) ) {
		return null;
	}
	return [ $step, $entry ];
}

/** Product field IDs the step allows a new price for. */
function bld_gf_payedit_price_ids( $step ) {
	return array_map( 'absint', array_filter( array_map( 'trim', explode( ',', (string) $step->bld_gf_payedit_price_fields ) ) ) );
}

/** Whether a field is a product with its own price input (.2). */
function bld_gf_payedit_has_price_input( $field ) {
	return is_object( $field ) && 'product' === $field->type && in_array( $field->get_input_type(), [ 'singleproduct', 'hiddenproduct' ], true );
}

/**
 * Before Gravity Flow validates and saves: puts back saved prices and, on paid orders, saved
 * products, in the posted data Gravity Flow saves from.
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_gf_payedit_guard( $form ) {
	$context = bld_gf_payedit_context( $form, true );
	if ( ! $context ) {
		return $form;
	}
	[ $step, $entry ] = $context;
	$editable         = array_map( 'absint', (array) $step->get_editable_fields() );
	$locked           = bld_gf_payedit_locked( $entry );
	$allowed          = bld_gf_payedit_price_ids( $step );
	foreach ( $form['fields'] as $field ) {
		if ( 'product' !== $field->type || ! in_array( (int) $field->id, $editable, true ) ) {
			continue;
		}
		$inputs = $field->get_entry_inputs();
		$ids    = is_array( $inputs ) ? wp_list_pluck( $inputs, 'id' ) : [ $field->id ];
		if ( $locked ) {
			$changed = false;
			foreach ( $ids as $input_id ) {
				$name = 'input_' . str_replace( '.', '_', (string) $input_id );
				if ( isset( $_POST[ $name ] ) && (string) wp_unslash( $_POST[ $name ] ) !== (string) rgar( $entry, (string) $input_id ) ) { // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- compared only, then replaced with the saved value.
					$changed = true;
				}
				$_POST[ $name ] = wp_slash( (string) rgar( $entry, (string) $input_id ) );
			}
			if ( $changed ) {
				$GLOBALS['bld_gf_payedit_refused'][ (int) $field->id ] = true;
			}
		} elseif ( bld_gf_payedit_has_price_input( $field ) && ! in_array( (int) $field->id, $allowed, true ) ) {
			$_POST[ 'input_' . $field->id . '_2' ] = wp_slash( (string) rgar( $entry, $field->id . '.2' ) );
		}
	}
	return $form;
}

/**
 * Refuses a product field that was changed on a paid order.
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_gf_payedit_validate( $result, $value, $form, $field ) {
	if ( is_array( $result ) && is_object( $field ) && ! empty( $GLOBALS['bld_gf_payedit_refused'][ (int) $field->id ] ) ) {
		$result['is_valid'] = false;
		$result['message']  = 'This order is already paid, so its products cannot be changed.';
	}
	return $result;
}

/** Product lines and total of an entry, worked out fresh (not from Gravity Forms' cache). */
function bld_gf_payedit_order( $form, $entry ) {
	unset( $entry['id'] );
	$lines = [];
	foreach ( (array) rgar( GFCommon::get_product_fields( $form, $entry ), 'products' ) as $id => $p ) {
		$lines[ $id ] = sprintf( '%s x %s at %s', (string) rgar( $p, 'quantity' ), wp_strip_all_tags( (string) rgar( $p, 'name' ) ), GFCommon::to_money( GFCommon::to_number( rgar( $p, 'price' ), rgar( $entry, 'currency' ) ), rgar( $entry, 'currency' ) ) );
	}
	return [ $lines, (float) GFCommon::get_order_total( $form, $entry ) ];
}

/**
 * After Gravity Flow saves: notes the changes and keeps the payment amount in step.
 *
 * @param mixed $form           Form.
 * @param mixed $entry_id       Entry ID.
 * @param mixed $original_entry Entry before the save.
 * @return void
 */
function bld_gf_payedit_after_save( $form, $entry_id, $original_entry ) {
	$context = bld_gf_payedit_context( $form, true );
	if ( ! $context || ! is_array( $original_entry ) || (int) $entry_id !== (int) $context[1]['id'] ) {
		return;
	}
	$step  = $context[0];
	$entry = GFAPI::get_entry( $entry_id );
	[ $before, $old_total ] = bld_gf_payedit_order( $form, $original_entry );
	[ $after, $new_total ]  = bld_gf_payedit_order( $form, $entry );
	$changes                = [];
	foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $id ) {
		if ( ( $before[ $id ] ?? '' ) !== ( $after[ $id ] ?? '' ) ) {
			$changes[] = sprintf( 'Field %d: was %s, now %s', $id, $before[ $id ] ?? 'none', $after[ $id ] ?? 'none' );
		}
	}
	if ( ! $changes && abs( $old_total - $new_total ) < 0.005 ) {
		return;
	}
	$currency  = rgar( $entry, 'currency' );
	$changes[] = 'Total: was ' . GFCommon::to_money( $old_total, $currency ) . ', now ' . GFCommon::to_money( $new_total, $currency );
	$user      = wp_get_current_user();
	GFAPI::add_note( $entry_id, $user->ID, $user->display_name ?: 'Workflow', 'Products changed on step "' . $step->get_name() . "\":\n" . implode( "\n", $changes ), 'bld_gf_payedit', 'success' );
	if ( $step->bld_gf_payedit_sync ) {
		bld_gf_payedit_sync_amount( (int) $entry_id, $new_total );
	}
}

/** Sets payment_amount to the new total under a lock, if the order is still unpaid. */
function bld_gf_payedit_sync_amount( $entry_id, $total ) {
	global $wpdb;
	$lock = 'bld_gf_payedit_' . $entry_id;
	if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
		bld_gf_payedit_alert( $entry_id, 'The payment amount was not updated because another save was running. Please check it by hand.' );
		return;
	}
	try {
		$entry = GFAPI::get_entry( $entry_id );
		if ( is_wp_error( $entry ) || bld_gf_payedit_locked( $entry ) ) {
			// Paid in the meantime: the gateway's amount stands.
			return;
		}
		$saved = GFAPI::update_entry_property( $entry_id, 'payment_amount', round( $total, 2 ) );
		if ( false === $saved || is_wp_error( $saved ) ) {
			bld_gf_payedit_alert( $entry_id, 'The payment amount could not be saved. Please set it to ' . GFCommon::to_money( $total, rgar( $entry, 'currency' ) ) . ' by hand.' );
		}
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

/** Emails the site admin and notes the entry. */
function bld_gf_payedit_alert( $entry_id, $message ) {
	GFAPI::add_note( $entry_id, 0, 'Workflow', $message, 'bld_gf_payedit', 'error' );
	wp_mail( get_option( 'admin_email' ), 'Payment amount needs a check: entry ' . $entry_id, $message . "\n\n" . admin_url( 'admin.php?page=gf_entries&view=entry&lid=' . $entry_id ) );
}

/**
 * Shows a price box for products the step allows a new price for, on the workflow detail page.
 *
 * @param mixed $content Field markup.
 * @param mixed $field   Field.
 * @return mixed
 */
function bld_gf_payedit_price_box( $content, $field ) {
	if ( ! is_string( $content ) || ! bld_gf_payedit_has_price_input( $field ) || is_admin() && ! wp_doing_ajax() && 'gravityflow-inbox' !== rgget( 'page' ) ) {
		return $content;
	}
	$context = bld_gf_payedit_context( GFAPI::get_form( (int) $field->formId ), false );
	if ( ! $context || bld_gf_payedit_locked( $context[1] ) || ! in_array( (int) $field->id, bld_gf_payedit_price_ids( $context[0] ), true ) || ! in_array( (int) $field->id, array_map( 'absint', (array) $context[0]->get_editable_fields() ), true ) ) {
		return $content;
	}
	// Make the price input editable: Gravity Forms renders it read-only, or hidden next to a price text.
	$was_hidden = false;
	$content    = preg_replace_callback(
		"/<input\\b[^>]*name=(['\"])input_" . absint( $field->id ) . "\\.2\\1[^>]*>/",
		static function ( $m ) use ( &$was_hidden ) {
			$tag        = $m[0];
			$was_hidden = (bool) preg_match( "/type=(['\"])hidden\\1/", $tag );
			$tag        = preg_replace( "/\\sreadonly(=(['\"])readonly\\2)?/", '', $tag );
			$tag        = preg_replace( "/type=(['\"])hidden\\1/", "type='text'", $tag );
			$tag        = str_replace( [ ' gform-text-input-reset', 'gform-text-input-reset', ' gform_hidden', 'gform_hidden' ], '', $tag );
			return preg_replace( '/^<input\\b/', "<input inputmode='decimal' data-bld-gf-payedit='price'" . ( false === strpos( $tag, 'aria-label' ) ? " aria-label='Price'" : '' ), $tag );
		},
		$content,
		1
	);
	if ( $was_hidden ) {
		// The price was shown as text; the input now shows it, so hide the text.
		$content = preg_replace( "/(<span[^>]*class=(['\"])[^'\"]*\\bginput_product_price\\b[^'\"]*\\2)/", '$1 hidden', $content, 1 );
	}
	return $content;
}
