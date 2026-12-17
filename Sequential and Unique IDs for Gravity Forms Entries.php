<?php
/**
 * Sequential and Unique IDs for Gravity Forms Entries
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Give each entry a number such as INV-2026-00042: counting per field or shared by several forms,
 * with a prefix, padding, a start number and a step, restarting every year if wanted, or a random
 * code that is checked against earlier entries.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - MySQL or MariaDB (the counter table uses LAST_INSERT_ID).
 *
 * USAGE:
 * - Add a Single Line Text or Hidden field, open its Advanced tab and tick "Unique ID".
 * - ID format: text with {seq} where the number goes, for example INV-{Y}-{seq}. Also {y} (two-digit
 *   year), {m}, {d} and {form_id}. Plain {seq} by default.
 * - Counter: "This field" counts per field; "Shared counter" counts across every field that uses
 *   the same counter name, on any form of this site; "Random" makes a code of the chosen length.
 * - Start at, Step and Pad to (digits, filled with zeros) shape the number. Raising Start at later
 *   makes the next number jump to it.
 * - Restart: never, or every year (the number goes back to Start at on 1 January, site time).
 *
 * FEATURES:
 * - Numbers are taken from a counter table in one atomic statement, so entries submitted at the
 *   same moment never share a number.
 * - The ID is set when the entry is saved, before notifications and confirmations, so {Field:1}
 *   merge tags show it. Whatever the browser posts for the field is thrown away.
 * - Spam entries get no number; an entry marked as not spam gets one then.
 * - Random codes are checked against the field's earlier entries and drawn again on a clash.
 * - Code can change the result: add_filter( 'bld_seqid_format', fn( $id, $field, $form, $entry, $seq ) => $id, 10, 5 ).
 *
 * NOTES:
 * - Numbers are never reused, so deleted entries and failed payments leave gaps.
 * - Entries added by code (GFAPI::add_entry) or saved as drafts get no number.
 * - The settings are stored on the field. The counters are in the table {base_prefix}bld_seqid,
 *   one row per counter; deleting the snippet removes this site's rows and the table once empty.
 */

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else.
if ( isset( $snippet_id, $reason ) ) {
	global $wpdb;
	$bld_seqid_table = $wpdb->base_prefix . 'bld_seqid';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $bld_seqid_table ) ) === $bld_seqid_table ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$bld_seqid_table} WHERE blog_id = %d", get_current_blog_id() ) );
		if ( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$bld_seqid_table}" ) ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$bld_seqid_table}" );
		}
	}
}
// END GOCSM DELETE

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_action( 'gform_field_advanced_settings', 'bld_seqid_setting', 10, 2 );
		add_action( 'gform_editor_js', 'bld_seqid_editor_js' );
		add_filter( 'gform_pre_process', 'bld_seqid_strip', 1 );
		add_filter( 'gform_entry_post_save', 'bld_seqid_assign', 5, 2 );
		add_action( 'gform_update_status', 'bld_seqid_unspam', 10, 3 );
		add_filter( 'gform_field_content', 'bld_seqid_readonly', 20, 5 );
	}
);

/**
 * The field's settings with defaults filled in.
 *
 * @param GF_Field $field Field.
 * @return array
 */
function bld_seqid_settings( $field ) {
	return [
		'format'  => '' !== trim( (string) $field->bldSeqidFormat ) ? (string) $field->bldSeqidFormat : '{seq}',
		'counter' => in_array( $field->bldSeqidCounter, [ 'form', 'shared', 'random' ], true ) ? $field->bldSeqidCounter : 'form',
		'name'    => sanitize_key( (string) $field->bldSeqidName ),
		'start'   => max( 0, (int) ( '' === (string) $field->bldSeqidStart ? 1 : $field->bldSeqidStart ) ),
		'step'    => max( 1, (int) $field->bldSeqidStep ),
		'pad'     => min( 20, max( 0, (int) $field->bldSeqidPad ) ),
		'reset'   => 'yearly' === $field->bldSeqidReset ? 'yearly' : 'never',
		'length'  => min( 32, max( 4, (int) ( $field->bldSeqidLength ?: 8 ) ) ),
		'chars'   => 'digits' === $field->bldSeqidChars ? 'digits' : 'alnum',
	];
}

/**
 * The fields of a form that get IDs.
 *
 * @param array $form Form.
 * @return GF_Field[]
 */
function bld_seqid_fields( $form ) {
	$fields = [];
	foreach ( (array) rgar( (array) $form, 'fields' ) as $field ) {
		if ( is_object( $field ) && ! empty( $field->bldSeqid ) && in_array( $field->get_input_type(), [ 'text', 'hidden' ], true ) ) {
			$fields[] = $field;
		}
	}
	return $fields;
}

/**
 * Throws away what the browser posts for ID fields and keeps them from being required, since they
 * are filled after saving (gform_pre_process).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_seqid_strip( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return $form;
	}
	$ids = bld_seqid_fields( $form );
	foreach ( $form['fields'] as $i => $field ) {
		if ( ! in_array( $field, $ids, true ) ) {
			continue;
		}
		unset( $_POST[ 'input_' . $field->id ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- removes a posted value.
		if ( $field->isRequired ) {
			$copy                 = clone $field;
			$copy->isRequired     = false;
			$form['fields'][ $i ] = $copy;
		}
	}
	return $form;
}

/**
 * Takes the next number of a counter, atomically.
 *
 * @param string $key   Counter key.
 * @param int    $start First number.
 * @param int    $step  Step.
 * @return int|null Null when the table can't be written.
 */
function bld_seqid_next( $key, $start, $step ) {
	global $wpdb;
	$table = $wpdb->base_prefix . 'bld_seqid';
	// A new row starts at $start; an existing row moves on by $step, or jumps to a raised $start.
	// LAST_INSERT_ID(expr) keeps the result for this connection, read back on the same connection.
	$sql = $wpdb->prepare(
		"INSERT INTO {$table} (blog_id, counter_key, value) VALUES (%d, %s, LAST_INSERT_ID(%d)) ON DUPLICATE KEY UPDATE value = LAST_INSERT_ID(GREATEST(value + %d, %d))", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name.
		get_current_blog_id(),
		$key,
		$start,
		$step,
		$start
	);
	// The table is made on first use; a missing table is not an error worth showing.
	$quiet = $wpdb->suppress_errors( true );
	$ok    = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
	$wpdb->suppress_errors( $quiet );
	if ( false === $ok && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} ( blog_id bigint(20) unsigned NOT NULL DEFAULT 0, counter_key varchar(191) NOT NULL, value bigint(20) unsigned NOT NULL DEFAULT 0, PRIMARY KEY  (blog_id, counter_key) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- own table.
		$ok = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
	}
	if ( false === $ok ) {
		error_log( 'BLD Sequential IDs: could not take a number for ' . $key . ': ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return null;
	}
	return (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
}

/**
 * Builds the ID for one field of an entry.
 *
 * @param GF_Field $field Field.
 * @param array    $form  Form.
 * @param array    $entry Entry.
 * @return string Empty when no number could be taken.
 */
function bld_seqid_make( $field, $form, $entry ) {
	global $wpdb;
	$s      = bld_seqid_settings( $field );
	$now    = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- tokens use the site's date.
	$tokens = [
		'{Y}'       => gmdate( 'Y', $now ),
		'{y}'       => gmdate( 'y', $now ),
		'{m}'       => gmdate( 'm', $now ),
		'{d}'       => gmdate( 'd', $now ),
		'{form_id}' => (string) $form['id'],
	];
	$format = str_contains( $s['format'], '{seq}' ) ? $s['format'] : $s['format'] . '{seq}';
	if ( 'random' === $s['counter'] ) {
		$chars = 'digits' === $s['chars'] ? '0123456789' : 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$table = GFFormsModel::get_entry_meta_table_name();
		for ( $try = 0; $try < 20; $try++ ) {
			$seq = '';
			for ( $i = 0; $i < $s['length'] + intdiv( $try, 10 ); $i++ ) {
				$seq .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
			}
			$id = strtr( $format, $tokens + [ '{seq}' => $seq ] );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name.
			if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE form_id = %d AND meta_key = %s AND meta_value = %s LIMIT 1", $form['id'], (string) $field->id, $id ) ) ) {
				return (string) apply_filters( 'bld_seqid_format', $id, $field, $form, $entry, $seq );
			}
		}
		error_log( 'BLD Sequential IDs: no free random code for form ' . $form['id'] . ' field ' . $field->id ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return '';
	}
	$key = 'shared' === $s['counter'] && '' !== $s['name'] ? 'n:' . $s['name'] : 'f:' . $form['id'] . ':' . $field->id;
	if ( 'yearly' === $s['reset'] ) {
		$key .= ':' . $tokens['{Y}'];
	}
	$number = bld_seqid_next( $key, $s['start'], $s['step'] );
	if ( null === $number ) {
		return '';
	}
	$seq = str_pad( (string) $number, $s['pad'], '0', STR_PAD_LEFT );
	return (string) apply_filters( 'bld_seqid_format', strtr( $format, $tokens + [ '{seq}' => $seq ] ), $field, $form, $entry, $seq );
}

/**
 * Sets the IDs on a saved entry that has none yet.
 *
 * @param array $entry Entry.
 * @param array $form  Form.
 * @return array
 */
function bld_seqid_fill( $entry, $form ) {
	if ( 'spam' === rgar( $entry, 'status' ) || empty( $entry['id'] ) ) {
		return $entry;
	}
	foreach ( bld_seqid_fields( $form ) as $field ) {
		if ( '' !== (string) rgar( $entry, (string) $field->id ) ) {
			continue;
		}
		$id = bld_seqid_make( $field, $form, $entry );
		if ( '' !== $id ) {
			GFAPI::update_entry_field( (int) $entry['id'], (string) $field->id, $id );
			$entry[ (string) $field->id ] = $id;
		}
	}
	return $entry;
}

/**
 * Gives a new entry its IDs before notifications go out (gform_entry_post_save).
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_seqid_assign( $entry, $form ) {
	return is_array( $entry ) && is_array( $form ) ? bld_seqid_fill( $entry, $form ) : $entry;
}

/**
 * Gives an entry its IDs when it is marked as not spam (gform_update_status).
 *
 * @param mixed $entry_id Entry ID.
 * @param mixed $status   New status.
 * @param mixed $previous Old status.
 * @return void
 */
function bld_seqid_unspam( $entry_id, $status = '', $previous = '' ) {
	if ( 'active' !== $status || 'spam' !== $previous ) {
		return;
	}
	$entry = GFAPI::get_entry( (int) $entry_id );
	if ( is_array( $entry ) ) {
		$entry['status'] = 'active';
		bld_seqid_fill( $entry, GFAPI::get_form( (int) $entry['form_id'] ) );
	}
}

/**
 * Shows a text ID field read-only on the form (gform_field_content).
 *
 * @param mixed $content  Field markup.
 * @param mixed $field    Field.
 * @param mixed $value    Value.
 * @param mixed $entry_id Entry ID (set when an entry is edited).
 * @param mixed $form_id  Form ID.
 * @return mixed
 */
function bld_seqid_readonly( $content, $field = null, $value = '', $entry_id = 0, $form_id = 0 ) {
	if ( ! is_object( $field ) || empty( $field->bldSeqid ) || 'text' !== $field->get_input_type() || ! is_string( $content ) || $entry_id || GFCommon::is_form_editor() || GFCommon::is_entry_detail() ) {
		return $content;
	}
	return (string) preg_replace( '/(<input\b[^>]*\sname=[\'"]input_' . (int) $field->id . '[\'"][^>]*?)\s*\/?>/i', '$1 readonly aria-readonly="true" placeholder="Set when you submit">', $content, 1 );
}

/**
 * The settings on the field's Advanced tab.
 *
 * @param mixed $position Settings position.
 * @param mixed $form_id  Form ID.
 * @return void
 */
function bld_seqid_setting( $position, $form_id ) {
	if ( 50 !== (int) $position ) {
		return;
	}
	$row = static function ( $id, $label, $control ) {
		echo '<div style="margin-top:10px;"><label for="' . esc_attr( $id ) . '" class="section_label">' . esc_html( $label ) . '</label>' . $control . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup.
	};
	?>
	<li class="bld_seqid_setting field_setting">
		<input type="checkbox" id="bld_seqid" onclick="SetFieldProperty('bldSeqid', this.checked); window.bldSeqidShow && window.bldSeqidShow();">
		<label for="bld_seqid" class="inline">Unique ID</label>
		<div id="bld_seqid_options" style="display:none;">
			<?php
			$row( 'bld_seqid_format', 'ID format', '<input type="text" id="bld_seqid_format" data-prop="bldSeqidFormat" placeholder="{seq}" aria-describedby="bld_seqid_format_help"><p class="description" id="bld_seqid_format_help">{seq} is the number. {Y} year, {y} two-digit year, {m} month, {d} day, {form_id}. Example: INV-{Y}-{seq}</p>' );
			$row( 'bld_seqid_counter', 'Counter', '<select id="bld_seqid_counter" data-prop="bldSeqidCounter"><option value="form">This field</option><option value="shared">Shared counter</option><option value="random">Random code</option></select>' );
			$row( 'bld_seqid_name', 'Counter name', '<input type="text" id="bld_seqid_name" data-prop="bldSeqidName" data-show="shared" placeholder="invoices">' );
			$row( 'bld_seqid_start', 'Start at', '<input type="number" min="0" id="bld_seqid_start" data-prop="bldSeqidStart" data-show="form shared" placeholder="1">' );
			$row( 'bld_seqid_step', 'Step', '<input type="number" min="1" id="bld_seqid_step" data-prop="bldSeqidStep" data-show="form shared" placeholder="1">' );
			$row( 'bld_seqid_pad', 'Pad to (digits)', '<input type="number" min="0" max="20" id="bld_seqid_pad" data-prop="bldSeqidPad" data-show="form shared" placeholder="0">' );
			$row( 'bld_seqid_reset', 'Restart', '<select id="bld_seqid_reset" data-prop="bldSeqidReset" data-show="form shared"><option value="never">Never</option><option value="yearly">Every year</option></select>' );
			$row( 'bld_seqid_length', 'Code length', '<input type="number" min="4" max="32" id="bld_seqid_length" data-prop="bldSeqidLength" data-show="random" placeholder="8">' );
			$row( 'bld_seqid_chars', 'Characters', '<select id="bld_seqid_chars" data-prop="bldSeqidChars" data-show="random"><option value="alnum">Letters and digits</option><option value="digits">Digits only</option></select>' );
			?>
		</div>
	</li>
	<?php
}

/**
 * Offers the settings on text and hidden fields and keeps them in step with the field.
 *
 * @return void
 */
function bld_seqid_editor_js() {
	?>
	<script>
	(function ($) {
		['text', 'hidden'].forEach((type) => {
			if (typeof fieldSettings !== 'undefined' && fieldSettings[type] && !/bld_seqid_setting/.test(fieldSettings[type])) {
				fieldSettings[type] += ', .bld_seqid_setting';
			}
		});
		window.bldSeqidShow = () => {
			const field = GetSelectedField();
			const counter = field.bldSeqidCounter || 'form';
			$('#bld_seqid_options').toggle(!!field.bldSeqid);
			$('#bld_seqid_options [data-show]').each(function () {
				$(this).closest('div').toggle(this.getAttribute('data-show').split(' ').includes(counter));
			});
		};
		$(document).on('input change', '#bld_seqid_options [data-prop]', function () {
			SetFieldProperty(this.getAttribute('data-prop'), this.value);
			window.bldSeqidShow();
		});
		$(document).on('gform_load_field_settings', (event, field) => {
			$('#bld_seqid').prop('checked', !!field.bldSeqid);
			$('#bld_seqid_options [data-prop]').each(function () {
				const value = field[this.getAttribute('data-prop')];
				$(this).val(value === undefined || value === null ? (this.tagName === 'SELECT' ? this.options[0].value : '') : value);
			});
			window.bldSeqidShow();
		});
	})(jQuery);
	</script>
	<?php
}
