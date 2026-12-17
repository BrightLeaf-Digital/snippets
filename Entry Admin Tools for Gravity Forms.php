<?php
/**
 * Entry Admin Tools for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_entrytools_settings
 *
 * GOAL:
 * Give the people who manage entries the tools Gravity Forms leaves out: add an entry by hand,
 * correct an order and its payment details, keep notifications that are only ever sent by hand,
 * email new entry notes to the people who need them, export names and addresses in one column,
 * see HTML fields on the entry screen, and see what a payer has paid in total.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_ENTRYTOOLS_CAPABILITY`: who can open Forms > Entry Tools. Default
 *   'gravityforms_edit_forms'.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Forms > Entry Tools: switch each tool on or off.
 * - Add an entry by hand (manual): Forms > Add Entry, or "Add entry by hand" above a form's
 *   entries. An empty entry is created with a note naming you and opens in the editor. No
 *   notifications or feeds run.
 * - Order and payment (payment): the "Order and payment" box on the entry screen changes product
 *   prices and quantities, payment status, amount, date, transaction ID and method. Totals are
 *   worked out again, and a note lists every change and who made it. The payment gateway is never
 *   contacted.
 * - Send by hand only (resend): notifications can use the event "Send by hand only". They never
 *   go out on their own; send them from Gravity Forms' Resend Notifications box. Every notification
 *   sent from that box adds a note saying who sent it and to whom.
 * - Note emails (notes): Form Settings > Entry tools chooses who gets each new note: the person
 *   who sent the entry, the addresses in Email fields, and fixed addresses. A "Don't email this
 *   note" box next to Add Note skips one note.
 * - Export (export): Name, Address and Checkboxes fields can also be exported as one column.
 * - HTML fields (html): tick "Show HTML fields on the entry screen" in Form Settings > Entry tools.
 * - Total paid (totalpaid): the entry's Info box shows what the entry's email address has paid
 *   on all forms.
 *
 * FEATURES:
 * - Every action checks the person's Gravity Forms permission and a nonce.
 * - Only notes typed into the note box are emailed; notes written by plugins and workflows are
 *   not. The note's author is never emailed, and each address gets one email.
 * - Product prices and quantities are saved in Gravity Forms' own format, and its cached order
 *   summary is refreshed.
 *
 * FILTERS:
 * - `bld_entrytools_actions` ( array $actions, array $entry, array $form ): turn the payment,
 *   html and totalpaid tools on or off for one entry, for example
 *   `$actions['payment'] = false;`.
 * - `bld_entrytools_paid_statuses` ( string[] $statuses ): payment statuses counted as paid in
 *   the total. Default: Paid.
 *
 * NOTES:
 * - Runs in admin and AJAX requests only (install it with that scope). Notes added on the front
 *   end, for example in GravityView, are not emailed by this file.
 * - The entry creator can already be changed on the entry screen (GravityView adds that), so this
 *   file leaves it alone.
 * - The lite single "Resend Selected Gravity Forms Notifications from the Entry Screen" stands
 *   down while the resend module is on here.
 * - Settings are one option, removed when the snippet is deleted. Form settings are kept on each
 *   form (bldNoteCreator, bldNoteField*, bldNoteTo, bldShowHtml).
 */

// === BEGIN CONFIG ===
/**
 * Who can open the screen.
 *
 * @config string Capability needed to open Forms > Entry Tools
 */
const BLD_ENTRYTOOLS_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

if ( ! defined( 'BLD_ENTRYTOOLS_ACTIVE' ) ) {
	define( 'BLD_ENTRYTOOLS_ACTIVE', true );
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_action( 'admin_menu', 'bld_entrytools_menu', 20 );
		add_action( 'admin_post_bld_entrytools_save', 'bld_entrytools_save' );
		add_action( 'admin_post_bld_entrytools_add', 'bld_entrytools_add' );
		add_action( 'gform_pre_entry_list', 'bld_entrytools_add_button' );
		add_filter( 'gform_entry_detail_meta_boxes', 'bld_entrytools_meta_boxes', 10, 3 );
		add_action( 'admin_init', 'bld_entrytools_order_save' );
		add_filter( 'gform_notification_events', 'bld_entrytools_events' );
		add_filter( 'gform_disable_resend_notification', 'bld_entrytools_resend_note', 99, 4 );
		add_filter( 'gform_form_settings_fields', 'bld_entrytools_form_settings', 10, 2 );
		add_action( 'gform_post_note_added', 'bld_entrytools_note_added', 10, 7 );
		add_action( 'admin_footer', 'bld_entrytools_quiet_box' );
		add_filter( 'gform_export_fields', 'bld_entrytools_export_fields' );
		add_filter( 'gform_export_field_value', 'bld_entrytools_export_value', 10, 4 );
		add_action( 'gform_entry_info', 'bld_entrytools_total_paid', 10, 2 );
	},
	1
);

/** Module slugs and names. */
function bld_entrytools_modules() {
	return [
		'manual'    => 'Add an entry by hand',
		'payment'   => 'Order and payment box',
		'resend'    => 'Send by hand only notifications',
		'notes'     => 'Note emails',
		'export'    => 'Export in one column',
		'html'      => 'HTML fields on the entry screen',
		'totalpaid' => 'Total paid by email',
	];
}

/**
 * Whether a module is on (the lite single asks this). All modules start on.
 *
 * @param string $slug Module slug.
 * @return bool
 */
function bld_entrytools_module_enabled( $slug ) {
	$saved = get_option( 'bld_entrytools_settings', [] );
	return ! isset( $saved['modules'][ $slug ] ) || ! empty( $saved['modules'][ $slug ] );
}

/**
 * Which per-entry tools apply to this entry.
 *
 * @param array $entry Entry.
 * @param array $form  Form.
 * @return array
 */
function bld_entrytools_actions( $entry, $form ) {
	$actions = [
		'payment'   => bld_entrytools_module_enabled( 'payment' ),
		'html'      => bld_entrytools_module_enabled( 'html' ) && ! empty( $form['bldShowHtml'] ),
		'totalpaid' => bld_entrytools_module_enabled( 'totalpaid' ),
	];
	return (array) apply_filters( 'bld_entrytools_actions', $actions, $entry, $form );
}

/**
 * Adds an entry note as the current user.
 *
 * @param int    $entry_id Entry ID.
 * @param string $text     Note.
 * @return void
 */
function bld_entrytools_audit( $entry_id, $text ) {
	$user = wp_get_current_user();
	GFAPI::add_note( (int) $entry_id, (int) $user->ID, (string) $user->display_name, $text );
}

/** Forms > Entry Tools and Forms > Add Entry. */
function bld_entrytools_menu() {
	// Gravity Forms gives administrators its capabilities through gform_full_access.
	$full = current_user_can( 'gform_full_access' );
	add_submenu_page( 'gf_edit_forms', 'Entry Tools', 'Entry Tools', $full ? 'gform_full_access' : BLD_ENTRYTOOLS_CAPABILITY, 'bld-entrytools', 'bld_entrytools_page' );
	if ( bld_entrytools_module_enabled( 'manual' ) ) {
		add_submenu_page( 'gf_edit_forms', 'Add Entry', 'Add Entry', $full ? 'gform_full_access' : 'gravityforms_edit_entries', 'bld-entrytools-add', 'bld_entrytools_add_page' );
	}
}

/** The switches screen. */
function bld_entrytools_page() {
	if ( ! GFCommon::current_user_can_any( BLD_ENTRYTOOLS_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change entry tools.', 403 );
	}
	echo '<div class="wrap"><h1>Entry Tools</h1>';
	if ( isset( $_GET['bld_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- notice only.
		echo '<div class="notice notice-success"><p>Saved.</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_entrytools_save' );
	echo '<input type="hidden" name="action" value="bld_entrytools_save" /><fieldset><legend class="screen-reader-text">Tools</legend>';
	foreach ( bld_entrytools_modules() as $slug => $label ) {
		printf( '<p><label><input type="checkbox" name="modules[%1$s]" value="1"%2$s /> %3$s</label></p>', esc_attr( $slug ), checked( bld_entrytools_module_enabled( $slug ), true, false ), esc_html( $label ) );
	}
	echo '</fieldset><p class="description">Note emails and HTML fields are set per form, in Form Settings &gt; Entry tools.</p>';
	submit_button();
	echo '</form><p><a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">Help</a></p></div>';
}

/** Saves the switches. */
function bld_entrytools_save() {
	check_admin_referer( 'bld_entrytools_save' );
	if ( ! GFCommon::current_user_can_any( BLD_ENTRYTOOLS_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change entry tools.', 403 );
	}
	$posted  = (array) ( $_POST['modules'] ?? [] );
	$modules = [];
	foreach ( array_keys( bld_entrytools_modules() ) as $slug ) {
		$modules[ $slug ] = ! empty( $posted[ $slug ] );
	}
	update_option( 'bld_entrytools_settings', [ 'modules' => $modules ], false );
	wp_safe_redirect( admin_url( 'admin.php?page=bld-entrytools&bld_saved=1' ) );
	exit;
}

/**
 * The "Create entry" form for one form, or a form picker.
 *
 * @param int $form_id Form to preselect.
 * @return string
 */
function bld_entrytools_add_form( $form_id = 0 ) {
	$out = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bld-entrytools-add">' . wp_nonce_field( 'bld_entrytools_add', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="bld_entrytools_add" />';
	if ( $form_id ) {
		$out .= '<input type="hidden" name="form" value="' . (int) $form_id . '" /><button class="button">Add entry by hand</button>';
	} else {
		$out .= '<label for="bld-entrytools-form">Form </label><select id="bld-entrytools-form" name="form">';
		foreach ( GFAPI::get_forms( null ) as $form ) {
			$out .= '<option value="' . (int) $form['id'] . '">' . esc_html( $form['title'] . ' (' . $form['id'] . ')' ) . '</option>';
		}
		$out .= '</select> <button class="button button-primary">Create entry</button>';
	}
	return $out . '</form>';
}

/** Forms > Add Entry. */
function bld_entrytools_add_page() {
	if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_entries' ) ) {
		wp_die( 'You do not have permission to add entries.', 403 );
	}
	echo '<div class="wrap"><h1>Add Entry</h1><p>Creates an empty entry for the form and opens it so you can fill it in. No notifications or feeds run.</p>';
	echo bld_entrytools_add_form(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
	echo '</div>';
}

/**
 * "Add entry by hand" above a form's entries (gform_pre_entry_list).
 *
 * @param mixed $form_id Form ID.
 * @return void
 */
function bld_entrytools_add_button( $form_id ) {
	if ( bld_entrytools_module_enabled( 'manual' ) && GFCommon::current_user_can_any( 'gravityforms_edit_entries' ) ) {
		echo '<div style="margin:8px 0">' . bld_entrytools_add_form( absint( $form_id ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
	}
}

/** Creates the empty entry and opens it in the editor. */
function bld_entrytools_add() {
	check_admin_referer( 'bld_entrytools_add' );
	if ( ! bld_entrytools_module_enabled( 'manual' ) || ! GFCommon::current_user_can_any( 'gravityforms_edit_entries' ) ) {
		wp_die( 'You do not have permission to add entries.', 403 );
	}
	$form = GFAPI::get_form( absint( $_POST['form'] ?? 0 ) );
	if ( ! $form ) {
		wp_die( 'That form does not exist.', 404 );
	}
	$entry_id = GFAPI::add_entry(
		[
			'form_id'    => (int) $form['id'],
			'created_by' => get_current_user_id(),
			'source_url' => admin_url( 'admin.php?page=bld-entrytools-add' ),
			'ip'         => '',
			'user_agent' => 'Added by hand',
		]
	);
	if ( is_wp_error( $entry_id ) ) {
		wp_die( esc_html( $entry_id->get_error_message() ) );
	}
	bld_entrytools_audit( (int) $entry_id, 'Entry added by hand by ' . wp_get_current_user()->display_name . '.' );
	wp_safe_redirect( admin_url( 'admin.php?page=gf_entries&view=entry&id=' . (int) $form['id'] . '&lid=' . (int) $entry_id . '&screen_mode=edit' ) );
	exit;
}

/**
 * Adds the Order and payment box and the HTML fields box (gform_entry_detail_meta_boxes).
 *
 * @param mixed $boxes Meta boxes.
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_entrytools_meta_boxes( $boxes, $entry, $form ) {
	if ( ! is_array( $boxes ) || ! is_array( $entry ) || ! is_array( $form ) ) {
		return $boxes;
	}
	$actions = bld_entrytools_actions( $entry, $form );
	if ( ! empty( $actions['payment'] ) && GFCommon::current_user_can_any( 'gravityforms_edit_entries' ) ) {
		$boxes['bld_entrytools_order'] = [
			'title'    => 'Order and payment',
			'callback' => 'bld_entrytools_order_box',
			'context'  => 'side',
		];
	}
	if ( ! empty( $actions['html'] ) && array_filter( $form['fields'], static fn( $f ) => 'html' === $f->type ) ) {
		$boxes['bld_entrytools_html'] = [
			'title'    => 'HTML fields',
			'callback' => 'bld_entrytools_html_box',
			'context'  => 'normal',
		];
	}
	return $boxes;
}

/**
 * The product lines that can be changed: field ID => [ name, price input or '', quantity input or '' ].
 *
 * @param array $form  Form.
 * @param array $entry Entry.
 * @return array
 */
function bld_entrytools_lines( $form, $entry ) {
	$lines = [];
	foreach ( $form['fields'] as $field ) {
		if ( 'product' !== $field->type ) {
			continue;
		}
		$id       = (int) $field->id;
		$type     = $field->get_input_type();
		$quantity = rgar( GFCommon::get_product_fields_by_type( $form, [ 'quantity' ], $id ), 0 );
		$qty_in   = $quantity ? (string) $quantity->id : '';
		$line     = [
			'name'  => (string) $field->label,
			'price' => '',
			'qty'   => $qty_in,
		];
		if ( in_array( $type, [ 'singleproduct', 'calculation', 'hiddenproduct' ], true ) ) {
			$line['name']  = '' !== (string) rgar( $entry, $id . '.1' ) ? (string) rgar( $entry, $id . '.1' ) : (string) $field->label;
			$line['price'] = $id . '.2';
			if ( ! $quantity && ! $field->disableQuantity ) {
				$line['qty'] = $id . '.3';
			}
		} elseif ( 'price' === $type ) {
			$line['price'] = (string) $id;
		} else {
			$chosen = (string) rgar( $entry, (string) $id );
			if ( '' === $chosen ) {
				continue; // Nothing chosen; choices are changed in the entry editor's form, not here.
			}
			$line['name'] .= ': ' . (string) rgexplode( '|', $chosen, 2 )[0];
		}
		$lines[ $id ] = $line;
	}
	return $lines;
}

/** Payment statuses offered in the box. */
function bld_entrytools_statuses() {
	return [ '', 'Paid', 'Processing', 'Pending', 'Authorized', 'Active', 'Failed', 'Refunded', 'Voided', 'Cancelled', 'Expired' ];
}

/**
 * The Order and payment box.
 *
 * @param mixed $args Box args (form, entry, mode).
 * @return void
 */
function bld_entrytools_order_box( $args ) {
	$form     = (array) ( $args['form'] ?? [] );
	$entry    = (array) ( $args['entry'] ?? [] );
	$currency = (string) ( $entry['currency'] ?? GFCommon::get_currency() );
	$num      = static fn( $v ) => '' === (string) $v ? '' : (string) GFCommon::to_number( (string) $v, $currency );
	wp_nonce_field( 'bld_entrytools_order_' . (int) $entry['id'], 'bld_entrytools_order_nonce' );
	echo '<input type="hidden" name="bld_entrytools_entry" value="' . (int) $entry['id'] . '" />';
	$lines = bld_entrytools_lines( $form, $entry );
	if ( $lines ) {
		echo '<table class="widefat" style="margin-bottom:8px"><thead><tr><th scope="col">Product</th><th scope="col">Price</th><th scope="col">Qty</th></tr></thead><tbody>';
		foreach ( $lines as $id => $line ) {
			echo '<tr><td>' . esc_html( $line['name'] ) . '</td><td>';
			echo '' !== $line['price'] ? '<input type="text" inputmode="decimal" size="6" aria-label="' . esc_attr( 'Price of ' . $line['name'] ) . '" name="bld_entrytools_price[' . esc_attr( $line['price'] ) . ']" value="' . esc_attr( $num( rgar( $entry, $line['price'] ) ) ) . '" />' : '&mdash;';
			echo '</td><td>';
			echo '' !== $line['qty'] ? '<input type="number" min="0" step="any" style="width:5em" aria-label="' . esc_attr( 'Quantity of ' . $line['name'] ) . '" name="bld_entrytools_qty[' . esc_attr( $line['qty'] ) . ']" value="' . esc_attr( (string) rgar( $entry, $line['qty'] ) ) . '" />' : '&mdash;';
			echo '</td></tr>';
		}
		echo '</tbody></table><p><label><input type="checkbox" name="bld_entrytools_sync" value="1" /> Set the payment amount to the new total</label></p>';
	}
	echo '<p><label for="bld-et-status">Payment status</label><br /><select id="bld-et-status" name="bld_entrytools_pay[payment_status]">';
	$current = (string) ( $entry['payment_status'] ?? '' );
	$options = bld_entrytools_statuses();
	if ( ! in_array( $current, $options, true ) ) {
		$options[] = $current;
	}
	foreach ( $options as $status ) {
		printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $status ), selected( $current, $status, false ), esc_html( '' === $status ? 'None' : $status ) );
	}
	echo '</select></p>';
	$fields = [
		'payment_amount' => 'Amount',
		'payment_date'   => 'Payment date (UTC)',
		'transaction_id' => 'Transaction ID',
		'payment_method' => 'Payment method',
	];
	foreach ( $fields as $key => $label ) {
		$value = 'payment_amount' === $key ? $num( $entry[ $key ] ?? '' ) : (string) ( $entry[ $key ] ?? '' );
		echo '<p><label for="bld-et-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><br /><input type="text" class="widefat" id="bld-et-' . esc_attr( $key ) . '" name="bld_entrytools_pay[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '"' . ( 'payment_date' === $key ? ' placeholder="YYYY-MM-DD HH:MM:SS"' : '' ) . ' /></p>';
	}
	echo '<p class="description">Changes the entry only. Nothing is charged or refunded.</p><p><button type="submit" class="button" name="bld_entrytools_order_save" value="1">Save order and payment</button></p>';
}

/** Saves the Order and payment box, before the entry screen loads (admin_init). */
function bld_entrytools_order_save() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is checked right below.
	if ( empty( $_POST['bld_entrytools_order_save'] ) ) {
		return;
	}
	$entry_id = absint( $_POST['bld_entrytools_entry'] ?? 0 );
	// phpcs:enable
	check_admin_referer( 'bld_entrytools_order_' . $entry_id, 'bld_entrytools_order_nonce' );
	if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_entries' ) ) {
		wp_die( 'You do not have permission to edit entries.', 403 );
	}
	$entry = GFAPI::get_entry( $entry_id );
	$form  = is_wp_error( $entry ) ? null : GFAPI::get_form( (int) $entry['form_id'] );
	if ( ! $form || empty( bld_entrytools_actions( $entry, $form )['payment'] ) ) {
		wp_die( 'This entry cannot be changed here.', 403 );
	}
	$currency = (string) ( $entry['currency'] ?? GFCommon::get_currency() );
	$changes  = [];
	$allowed  = [];
	foreach ( bld_entrytools_lines( $form, $entry ) as $line ) {
		if ( '' !== $line['price'] ) {
			$allowed[ $line['price'] ] = [ 'price', $line['name'] ];
		}
		if ( '' !== $line['qty'] ) {
			$allowed[ $line['qty'] ] = [ 'qty', $line['name'] ];
		}
	}
	$posted  = [
		'price' => (array) wp_unslash( $_POST['bld_entrytools_price'] ?? [] ),
		'qty'   => (array) wp_unslash( $_POST['bld_entrytools_qty'] ?? [] ),
	];
	$updated = $entry;
	foreach ( [ 'price', 'qty' ] as $kind ) {
		foreach ( $posted[ $kind ] as $input_id => $raw ) {
			$input_id = (string) $input_id;
			if ( ! isset( $allowed[ $input_id ] ) || $allowed[ $input_id ][0] !== $kind ) {
				continue;
			}
			$number = GFCommon::to_number( sanitize_text_field( (string) $raw ), $currency );
			if ( false === $number || ! is_numeric( $number ) || $number < 0 ) {
				continue;
			}
			$old = (string) rgar( $entry, $input_id );
			$new = 'price' === $kind ? GFCommon::to_money( $number, $currency ) : (string) ( 0 + $number );
			if ( ( 'price' === $kind ? (float) GFCommon::to_number( $old, $currency ) : (float) $old ) === (float) $number && '' !== $old ) {
				continue;
			}
			$updated[ $input_id ] = $new;
			$changes[]            = sprintf( '%s %s %s to %s', $allowed[ $input_id ][1], 'price' === $kind ? 'price' : 'quantity', '' === $old ? '(empty)' : $old, $new );
		}
	}
	// Without an ID Gravity Forms works the totals out from the values instead of its cached order.
	$total     = static function ( $values ) use ( $form ) {
		unset( $values['id'] );
		return (float) GFCommon::get_order_total( $form, $values );
	};
	$old_total = $total( $entry );
	$new_total = $total( $updated );
	if ( $changes ) {
		foreach ( $updated as $key => $value ) {
			if ( (string) rgar( $entry, (string) $key ) !== (string) $value ) {
				GFAPI::update_entry_field( $entry_id, (string) $key, $value );
			}
		}
		foreach ( GFCommon::get_fields_by_type( $form, [ 'total' ] ) as $total_field ) {
			GFAPI::update_entry_field( $entry_id, (string) $total_field->id, (string) $new_total );
		}
		GFFormsModel::refresh_product_cache( $form, GFAPI::get_entry( $entry_id ) );
		$changes[] = 'total ' . GFCommon::to_money( $old_total, $currency ) . ' to ' . GFCommon::to_money( $new_total, $currency );
	}
	$pay = (array) wp_unslash( $_POST['bld_entrytools_pay'] ?? [] );
	if ( ! empty( $_POST['bld_entrytools_sync'] ) && $changes ) {
		$pay['payment_amount'] = (string) $new_total;
	}
	foreach ( [ 'payment_status', 'payment_amount', 'payment_date', 'transaction_id', 'payment_method' ] as $key ) {
		if ( ! array_key_exists( $key, $pay ) ) {
			continue;
		}
		$value = sanitize_text_field( (string) $pay[ $key ] );
		if ( 'payment_status' === $key && ! in_array( $value, bld_entrytools_statuses(), true ) && $value !== (string) $entry[ $key ] ) {
			continue;
		}
		if ( 'payment_amount' === $key && '' !== $value ) {
			$number = GFCommon::to_number( $value, $currency );
			if ( ! is_numeric( $number ) || $number < 0 ) {
				continue;
			}
			$value = (string) ( 0 + $number );
			if ( '' !== (string) $entry[ $key ] && (float) $entry[ $key ] === (float) $value ) {
				continue;
			}
		}
		if ( 'payment_date' === $key && '' !== $value ) {
			$date = DateTime::createFromFormat( 'Y-m-d H:i:s', $value ) ?: DateTime::createFromFormat( 'Y-m-d H:i', $value ) ?: DateTime::createFromFormat( '!Y-m-d', $value );
			if ( ! $date ) {
				continue;
			}
			$value = $date->format( 'Y-m-d H:i:s' );
		}
		if ( (string) ( $entry[ $key ] ?? '' ) === $value ) {
			continue;
		}
		GFAPI::update_entry_property( $entry_id, $key, '' === $value ? null : $value );
		$changes[] = sprintf( '%s %s to %s', str_replace( '_', ' ', $key ), '' === (string) $entry[ $key ] ? '(empty)' : (string) $entry[ $key ], '' === $value ? '(empty)' : $value );
	}
	if ( $changes ) {
		bld_entrytools_audit( $entry_id, 'Order and payment changed by ' . wp_get_current_user()->display_name . ': ' . implode( '; ', $changes ) . '. Nothing was charged or refunded.' );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=gf_entries&view=entry&id=' . (int) $form['id'] . '&lid=' . $entry_id ) );
	exit;
}

/**
 * The HTML fields box: each HTML field with the entry's values in its merge tags.
 *
 * @param mixed $args Box args.
 * @return void
 */
function bld_entrytools_html_box( $args ) {
	$form  = (array) ( $args['form'] ?? [] );
	$entry = (array) ( $args['entry'] ?? [] );
	foreach ( $form['fields'] as $field ) {
		if ( 'html' !== $field->type ) {
			continue;
		}
		$content = GFCommon::replace_variables( (string) $field->content, $form, $entry, false, true, false, 'html' );
		echo '<div class="bld-entrytools-html" style="margin-bottom:12px">' . ( '' !== trim( (string) $field->label ) ? '<h3 style="margin:0 0 4px">' . esc_html( $field->label ) . '</h3>' : '' ) . wp_kses_post( $content ) . '</div>';
	}
}

/**
 * The "Send by hand only" notification event (gform_notification_events).
 *
 * @param mixed $events Events.
 * @return mixed
 */
function bld_entrytools_events( $events ) {
	if ( is_array( $events ) && bld_entrytools_module_enabled( 'resend' ) ) {
		$events['bld_manual'] = 'Send by hand only';
	}
	return $events;
}

/**
 * Notes who sent a notification from the Resend Notifications box (gform_disable_resend_notification 99).
 *
 * @param mixed $abort        Skip this email.
 * @param mixed $notification Notification.
 * @param mixed $form         Form.
 * @param mixed $entry        Entry.
 * @return mixed
 */
function bld_entrytools_resend_note( $abort, $notification, $form, $entry ) {
	if ( $abort || ! bld_entrytools_module_enabled( 'resend' ) || ! is_array( $entry ) || empty( $entry['id'] ) || ! is_array( $notification ) ) {
		return $abort;
	}
	$to = 'email' === ( $notification['toType'] ?? '' ) ? (string) ( $notification['to'] ?? '' ) : '';
	$to = '' !== $to && ! str_contains( $to, '{' ) ? $to : 'its usual recipients';
	bld_entrytools_audit( (int) $entry['id'], sprintf( 'Notification "%s" sent by hand by %s to %s.', (string) ( $notification['name'] ?? '' ), wp_get_current_user()->display_name, $to ) );
	return $abort;
}

/**
 * The Entry tools section of Form Settings (gform_form_settings_fields).
 *
 * @param mixed $fields Sections.
 * @param mixed $form   Form.
 * @return mixed
 */
function bld_entrytools_form_settings( $fields, $form ) {
	if ( ! is_array( $fields ) || ! is_array( $form ) || ( ! bld_entrytools_module_enabled( 'notes' ) && ! bld_entrytools_module_enabled( 'html' ) ) ) {
		return $fields;
	}
	$section = [];
	if ( bld_entrytools_module_enabled( 'notes' ) ) {
		$choices = [
			[
				'label' => 'The person who sent the entry (signed-in users)',
				'name'  => 'bldNoteCreator',
			],
		];
		foreach ( (array) rgar( $form, 'fields' ) as $field ) {
			if ( 'email' === $field->type ) {
				$choices[] = [
					'label' => 'The address in ' . wp_strip_all_tags( (string) $field->label ) . ' (ID ' . $field->id . ')',
					'name'  => 'bldNoteField' . (int) $field->id,
				];
			}
		}
		$section[] = [
			'name'    => 'bldNoteWho',
			'type'    => 'checkbox',
			'label'   => 'Email each new entry note to',
			'choices' => $choices,
		];
		$section[] = [
			'name'        => 'bldNoteTo',
			'type'        => 'text',
			'label'       => 'And to these addresses',
			'description' => 'Separated by commas.',
		];
	}
	if ( bld_entrytools_module_enabled( 'html' ) ) {
		$section[] = [
			'name'    => 'bldShowHtmlChoice',
			'type'    => 'checkbox',
			'label'   => 'HTML fields',
			'choices' => [
				[
					'label' => 'Show HTML fields on the entry screen',
					'name'  => 'bldShowHtml',
				],
			],
		];
	}
	$fields['bld_entrytools'] = [
		'title'  => 'Entry tools',
		'fields' => $section,
	];
	return $fields;
}

/**
 * Addresses already emailed about a note in this request, shared with other BrightLeaf note
 * emailers so nobody gets the same note twice.
 *
 * @param int      $note_id Note ID.
 * @param string[] $add     Addresses to add.
 * @return string[]
 */
function bld_entrytools_note_sent( $note_id, $add = [] ) {
	$sent = (array) wp_cache_get( 'note_' . (int) $note_id, 'bld_note_mail' );
	if ( $add ) {
		$sent = array_values( array_unique( array_merge( $sent, array_map( 'strtolower', $add ) ) ) );
		wp_cache_set( 'note_' . (int) $note_id, $sent, 'bld_note_mail' );
	}
	return $sent;
}

/**
 * Emails a note typed into the entry screen's note box (gform_post_note_added).
 *
 * @param mixed $note_id   Note ID.
 * @param mixed $entry_id  Entry ID.
 * @param mixed $user_id   Author.
 * @param mixed $user_name Author name.
 * @param mixed $note      Note text.
 * @param mixed $note_type Note type.
 * @param mixed $sub_type  Sub type.
 * @return void
 */
function bld_entrytools_note_added( $note_id, $entry_id, $user_id, $user_name, $note, $note_type = 'user', $sub_type = null ) {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Gravity Forms checked the entry screen's nonce before adding the note.
	$typed = isset( $_POST['new_note'] ) ? trim( wp_unslash( (string) $_POST['new_note'] ) ) : '';
	$quiet = ! empty( $_POST['bld_note_quiet'] );
	// phpcs:enable
	if ( ! bld_entrytools_module_enabled( 'notes' ) || 'user' !== $note_type || ! $user_id || $quiet || '' === $typed || trim( (string) $note ) !== $typed ) {
		return;
	}
	$entry = GFAPI::get_entry( (int) $entry_id );
	$form  = is_wp_error( $entry ) ? null : GFAPI::get_form( (int) $entry['form_id'] );
	if ( ! $form ) {
		return;
	}
	$to = [];
	if ( ! empty( $form['bldNoteCreator'] ) && ! empty( $entry['created_by'] ) ) {
		$creator = get_userdata( (int) $entry['created_by'] );
		$to[]    = $creator ? $creator->user_email : '';
	}
	foreach ( $form['fields'] as $field ) {
		if ( 'email' === $field->type && ! empty( $form[ 'bldNoteField' . (int) $field->id ] ) ) {
			$to[] = (string) rgar( $entry, (string) $field->id );
		}
	}
	$to     = array_merge( $to, explode( ',', (string) ( $form['bldNoteTo'] ?? '' ) ) );
	$author = get_userdata( (int) $user_id );
	$skip   = array_merge( bld_entrytools_note_sent( (int) $note_id ), [ $author ? strtolower( $author->user_email ) : '' ] );
	$to     = array_values( array_diff( array_unique( array_map( 'strtolower', array_filter( array_map( 'trim', $to ), 'is_email' ) ) ), $skip ) );
	if ( ! $to ) {
		return;
	}
	bld_entrytools_note_sent( (int) $note_id, $to );
	$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$subject = sprintf( '[%s] New note on %s entry %d', $site, wp_strip_all_tags( (string) $form['title'] ), (int) $entry_id );
	$link    = admin_url( 'admin.php?page=gf_entries&view=entry&id=' . (int) $form['id'] . '&lid=' . (int) $entry_id );
	foreach ( $to as $address ) {
		$user = get_user_by( 'email', $address );
		$body = sprintf( "%s added a note to entry %d of %s:\n\n%s", (string) $user_name, (int) $entry_id, wp_strip_all_tags( (string) $form['title'] ), (string) $note );
		if ( $user && user_can( $user, 'gravityforms_view_entries' ) ) {
			$body .= "\n\nOpen the entry: " . $link;
		}
		wp_mail( $address, $subject, $body );
	}
}

/** The "Don't email this note" box next to Add Note on the entry screen (admin_footer). */
function bld_entrytools_quiet_box() {
	// phpcs:ignore WordPress.Security.NonceVerification -- reading which screen this is.
	if ( ! bld_entrytools_module_enabled( 'notes' ) || 'gf_entries' !== ( $_GET['page'] ?? '' ) || 'entry' !== ( $_GET['view'] ?? '' ) ) {
		return;
	}
	?>
	<script>
	(function () {
		const note = document.querySelector('textarea[name="new_note"]');
		if (!note || document.getElementById('bld-note-quiet')) {
			return;
		}
		const label = document.createElement('label');
		label.style.display = 'block';
		label.style.margin = '6px 0';
		label.innerHTML = '<input type="checkbox" id="bld-note-quiet" name="bld_note_quiet" value="1"> Don\'t email this note';
		note.insertAdjacentElement('afterend', label);
	})();
	</script>
	<?php
}

/**
 * Adds a one-column copy of Name, Address and Checkboxes fields to the export (gform_export_fields).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_entrytools_export_fields( $form ) {
	if ( ! is_array( $form ) || ! bld_entrytools_module_enabled( 'export' ) ) {
		return $form;
	}
	foreach ( (array) $form['fields'] as $field ) {
		$type = is_object( $field ) ? $field->type : (string) rgar( $field, 'type' );
		if ( in_array( $type, [ 'name', 'address', 'checkbox' ], true ) ) {
			$form['fields'][] = [
				'id'    => 'bld_joined_' . ( is_object( $field ) ? $field->id : $field['id'] ),
				'label' => ( is_object( $field ) ? $field->label : $field['label'] ) . ' (one column)',
			];
		}
	}
	return $form;
}

/**
 * Fills the one-column copies (gform_export_field_value).
 *
 * @param mixed $value    Value.
 * @param mixed $form_id  Form ID.
 * @param mixed $field_id Column.
 * @param mixed $entry    Entry.
 * @return mixed
 */
function bld_entrytools_export_value( $value, $form_id, $field_id, $entry ) {
	if ( ! is_string( $field_id ) || ! str_starts_with( $field_id, 'bld_joined_' ) || ! is_array( $entry ) ) {
		return $value;
	}
	$field = GFAPI::get_field( (int) $form_id, absint( substr( $field_id, 11 ) ) );
	if ( ! $field ) {
		return '';
	}
	$joined = $field->get_value_export( $entry, (string) $field->id, false, true );
	return is_string( $joined ) ? trim( (string) preg_replace( '/\s+/', ' ', $joined ) ) : '';
}

/**
 * Shows what this entry's email address has paid on all forms (gform_entry_info).
 *
 * @param mixed $form_id Form ID.
 * @param mixed $entry   Entry.
 * @return void
 */
function bld_entrytools_total_paid( $form_id, $entry ) {
	$form = GFAPI::get_form( (int) $form_id );
	if ( ! $form || ! is_array( $entry ) || empty( bld_entrytools_actions( $entry, $form )['totalpaid'] ) || ! GFCommon::current_user_can_any( 'gravityforms_view_entries' ) ) {
		return;
	}
	$email = '';
	foreach ( $form['fields'] as $field ) {
		if ( 'email' === $field->type && is_email( (string) rgar( $entry, (string) $field->id ) ) ) {
			$email = strtolower( (string) rgar( $entry, (string) $field->id ) );
			break;
		}
	}
	if ( '' === $email ) {
		return;
	}
	global $wpdb;
	$pairs = [];
	foreach ( GFAPI::get_forms( null ) as $any ) {
		foreach ( $any['fields'] as $field ) {
			if ( 'email' === $field->type ) {
				$pairs[] = $wpdb->prepare( '(m.form_id = %d AND m.meta_key = %s)', (int) $any['id'], (string) $field->id );
			}
		}
	}
	$statuses = array_values( array_filter( array_map( 'strval', (array) apply_filters( 'bld_entrytools_paid_statuses', [ 'Paid' ] ) ) ) );
	if ( ! $pairs || ! $statuses ) {
		return;
	}
	$entries = GFFormsModel::get_entry_table_name();
	$meta    = GFFormsModel::get_entry_meta_table_name();
	$in      = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from Gravity Forms; field pairs prepared above; values are placeholders.
	$row   = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(t.amount), 0) AS total FROM (SELECT DISTINCT e.id, e.payment_amount AS amount FROM {$entries} e INNER JOIN {$meta} m ON m.entry_id = e.id WHERE e.status = 'active' AND e.payment_status IN ({$in}) AND LOWER(m.meta_value) = %s AND (" . implode( ' OR ', $pairs ) . ')) t', array_merge( $statuses, [ $email ] ) ) );
	$total = $row ? (float) $row->total : 0.0;
	$count = $row ? (int) $row->n : 0;
	printf( '<div class="bld-entrytools-paid">Total paid by %1$s: <strong>%2$s</strong> (%3$d %4$s)</div><br />', esc_html( $email ), esc_html( GFCommon::to_money( $total ) ), (int) $count, 1 === $count ? 'entry' : 'entries' );
}
