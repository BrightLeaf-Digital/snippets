<?php
/**
 * Split One Submission into Multiple Entries
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Turn one submission into one entry per person or item: a group registration with a List field
 * of attendees becomes one entry per attendee, or a checkbox of chosen workshops becomes one entry
 * per workshop. Each new entry links back to the submission it came from.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_SPLIT_RULES`: one rule per field to split. Each rule is an array with:
 *   - `form`: the form that is submitted.
 *   - `source`: the List field or Checkboxes field to split.
 *   - `target_form`: the form that gets the new entries; leave out or 0 for the same form.
 *   - `map`: where each part of a row goes in the new entry. For a List field with columns use
 *     the column labels, for a single-column List field or Checkboxes use 'value' (and 'text'
 *     for the choice label): `[ 'Name' => 1, 'Email' => 2 ]`.
 *   - `copy`: fields copied from the submission into every new entry, source => target:
 *     `[ 7 => 3 ]`. A whole Name or Address field is copied input by input.
 *   - `notify`: true sends the target form's "Form is submitted" notifications for each new
 *     entry. Off by default.
 *   Example: `[ [ 'form' => 4, 'source' => 5, 'target_form' => 9, 'map' => [ 'Name' => 1, 'Email' => 2 ], 'copy' => [ 3 => 4 ] ] ]`
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Build the target form with the fields the new entries need (it can be a hidden, inactive
 *   form), then add a rule.
 *
 * FEATURES:
 * - Runs once per submission and field, even if two requests race, and at most 100 rows.
 * - Values are saved the way Gravity Forms stores them: dates as YYYY-MM-DD, numbers with a dot.
 * - Empty rows are skipped. Spam submissions are not split.
 * - The submission gets a note listing the new entries and a box on its entry screen linking to
 *   them; each new entry links back.
 * - Each new entry stores `bld_split_parent` (the submission's entry ID), `bld_split_source` and
 *   `bld_split_row`. Code can react with
 *   add_action( 'bld_split_created', fn( $entry_id, $parent_id, $row ) => null, 10, 3 ).
 *
 * NOTES:
 * - Feeds (Mailchimp, Asana and the like) and Gravity Flow do not run on the new entries.
 * - Rows only come from new submissions; entries submitted before the rule are not split.
 * - "List Field Toolkit for Gravity Forms" can split List rows from a field setting. For a List
 *   field it splits, this snippet stands down, and both mark the submission so it is never split
 *   twice.
 */

// === BEGIN CONFIG ===
/**
 * Split rules.
 *
 * @config array Rules: form, source field, target_form (0 = same), map, copy, notify
 */
const BLD_SPLIT_RULES = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_action( 'gform_after_submission', 'bld_split_after_submission', 20, 2 );
		add_filter( 'gform_entry_detail_meta_boxes', 'bld_split_meta_boxes', 10, 3 );
	}
);

/**
 * Splits each configured field of a new submission.
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return void
 */
function bld_split_after_submission( $entry, $form ) {
	if ( ! is_array( $entry ) || empty( $entry['id'] ) || 'active' !== rgar( $entry, 'status' ) ) {
		return;
	}
	foreach ( (array) BLD_SPLIT_RULES as $index => $rule ) {
		if ( is_array( $rule ) && (int) rgar( $rule, 'form' ) === (int) rgar( (array) $form, 'id' ) ) {
			bld_split_run( $entry, $form, $rule, $index );
		}
	}
}

/**
 * The rows to split: one array per row, keyed by column label, or by 'value' and 'text'.
 *
 * @param GF_Field $field Source field.
 * @param array    $entry Entry.
 * @return array
 */
function bld_split_rows( $field, $entry ) {
	$rows = [];
	if ( 'list' === $field->get_input_type() ) {
		foreach ( (array) maybe_unserialize( rgar( $entry, (string) $field->id ) ) as $row ) {
			$row = is_array( $row ) ? $row : [ 'value' => $row ];
			if ( '' !== trim( implode( '', array_map( 'strval', $row ) ) ) ) {
				$rows[] = $row;
			}
		}
	} elseif ( 'checkbox' === $field->get_input_type() ) {
		foreach ( (array) $field->inputs as $i => $input ) {
			$value = (string) rgar( $entry, (string) $input['id'] );
			if ( '' !== $value ) {
				$rows[] = [
					'value' => $value,
					'text'  => (string) rgars( (array) $field->choices, $i . '/text' ),
				];
			}
		}
	}
	return $rows;
}

/**
 * A value in the form Gravity Forms stores for the target field.
 *
 * @param mixed  $field Target field or null.
 * @param string $value Value.
 * @return string
 */
function bld_split_canonical( $field, $value ) {
	$value = trim( (string) $value );
	if ( '' === $value || ! is_object( $field ) ) {
		return $value;
	}
	if ( 'date' === $field->get_input_type() && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
		$d = GFCommon::parse_date( $value, $field->dateFormat ? $field->dateFormat : 'mdy' );
		return ! empty( $d['year'] ) && checkdate( (int) $d['month'], (int) $d['day'], (int) $d['year'] ) ? sprintf( '%04d-%02d-%02d', $d['year'], $d['month'], $d['day'] ) : '';
	}
	if ( 'number' === $field->get_input_type() ) {
		$number = GFCommon::clean_number( $value, $field->numberFormat );
		return is_numeric( $number ) ? (string) $number : '';
	}
	return $value;
}

/**
 * Splits one field of one submission, once.
 *
 * @param array $entry Parent entry.
 * @param array $form  Parent form.
 * @param array $rule  Rule.
 * @param int   $index Rule number, for log lines.
 * @return int[] New entry IDs.
 */
function bld_split_run( $entry, $form, $rule, $index ) {
	global $wpdb;
	$source = GFAPI::get_field( $form, (int) rgar( $rule, 'source' ) );
	$target = (int) rgar( $rule, 'target_form' ) ? GFAPI::get_form( (int) $rule['target_form'] ) : $form;
	if ( ! $source || ! $target || ! in_array( $source->get_input_type(), [ 'list', 'checkbox' ], true ) ) {
		error_log( 'BLD split: rule ' . $index . ' names a missing form or a field that is not a List or Checkboxes field.' );
		return [];
	}
	if ( 'list' === $source->get_input_type() && defined( 'BLD_LISTFIELD_ACTIVE' ) && function_exists( 'bld_listfield_module_enabled' ) && bld_listfield_module_enabled( 'split_rows' ) && ! empty( $source->bldListfieldSplit ) ) {
		return []; // List Field Toolkit splits this field.
	}
	$done = 'bld_split_done_' . (int) $source->id;
	$lock = 'bld_split_' . (int) $entry['id'];
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
		error_log( 'BLD split: entry ' . (int) $entry['id'] . ' is locked by another request; not split.' );
		return [];
	}
	$created = [];
	try {
		if ( '' !== (string) gform_get_meta( $entry['id'], $done ) ) {
			return [];
		}
		gform_update_meta( $entry['id'], $done, '1', $form['id'] );
		$rows  = bld_split_rows( $source, $entry );
		$extra = max( 0, count( $rows ) - 100 );
		$error = '';
		foreach ( array_slice( $rows, 0, 100 ) as $n => $row ) {
			$child = [ 'form_id' => (int) $target['id'] ];
			foreach ( [ 'created_by', 'ip', 'source_url', 'user_agent', 'currency', 'date_created' ] as $key ) {
				$child[ $key ] = rgar( $entry, $key );
			}
			foreach ( (array) rgar( $rule, 'copy' ) as $from => $to ) {
				$from_field = GFAPI::get_field( $form, (int) $from );
				$inputs     = $from_field ? $from_field->get_entry_inputs() : null;
				if ( is_array( $inputs ) && (string) (int) $from === (string) $from ) {
					foreach ( $inputs as $input ) {
						$suffix                                = substr( (string) $input['id'], strlen( (string) (int) $from ) );
						$child[ (string) (int) $to . $suffix ] = (string) rgar( $entry, (string) $input['id'] );
					}
				} else {
					// The submission's values are already stored the canonical way.
					$child[ (string) $to ] = (string) rgar( $entry, (string) $from );
				}
			}
			foreach ( (array) rgar( $rule, 'map' ) as $part => $to ) {
				$child[ (string) $to ] = bld_split_canonical( GFAPI::get_field( $target, (int) $to ), (string) rgar( $row, (string) $part ) );
			}
			$child_id = GFAPI::add_entry( $child );
			if ( is_wp_error( $child_id ) ) {
				$error = sprintf( ' Row %d failed: %s', $n + 1, $child_id->get_error_message() );
				break;
			}
			gform_update_meta( $child_id, 'bld_split_parent', (string) $entry['id'], $target['id'] );
			gform_update_meta( $child_id, 'bld_split_source', (string) $source->id, $target['id'] );
			gform_update_meta( $child_id, 'bld_split_row', (string) ( $n + 1 ), $target['id'] );
			GFAPI::add_note( $child_id, 0, 'Split entries', sprintf( 'Created from entry #%d, row %d of %s.', $entry['id'], $n + 1, GFCommon::get_label( $source ) ), 'bld_split', 'success' );
			$created[] = (int) $child_id;
			if ( rgar( $rule, 'notify' ) ) {
				GFAPI::send_notifications( $target, GFAPI::get_entry( $child_id ), 'form_submission' );
			}
			do_action( 'bld_split_created', (int) $child_id, (int) $entry['id'], $n + 1 );
		}
		if ( $created || $error ) {
			gform_update_meta( $entry['id'], 'bld_split_children', implode( ',', array_merge( array_filter( explode( ',', (string) gform_get_meta( $entry['id'], 'bld_split_children' ) ) ), $created ) ), $form['id'] );
			$list = $created ? '#' . implode( ', #', $created ) : 'none';
			GFAPI::add_note( $entry['id'], 0, 'Split entries', sprintf( 'Created %d %s from %s: %s.', count( $created ), 1 === count( $created ) ? 'entry' : 'entries', GFCommon::get_label( $source ), $list ) . ( $extra ? sprintf( ' Only the first 100 rows were split; %d more were not.', $extra ) : '' ) . $error, 'bld_split', $error ? 'error' : 'success' );
		}
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
	return $created;
}

/**
 * Adds a "Split entries" box to the entry screen of a split submission or one of its entries.
 *
 * @param mixed $boxes Meta boxes (filter value).
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_split_meta_boxes( $boxes, $entry, $form ) {
	if ( is_array( $boxes ) && is_array( $entry ) && ( gform_get_meta( $entry['id'], 'bld_split_children' ) || gform_get_meta( $entry['id'], 'bld_split_parent' ) ) ) {
		$boxes['bld_split'] = [
			'title'    => 'Split entries',
			'callback' => 'bld_split_meta_box',
			'context'  => 'side',
		];
	}
	return $boxes;
}

/**
 * Prints the links in the "Split entries" box.
 *
 * @param mixed $args Box arguments; 'entry' is the entry.
 * @return void
 */
function bld_split_meta_box( $args ) {
	$entry  = (array) rgar( (array) $args, 'entry' );
	$link   = static function ( $id ) {
		$child = GFAPI::get_entry( (int) $id );
		return is_array( $child ) ? '<a href="' . esc_url( admin_url( 'admin.php?page=gf_entries&view=entry&id=' . (int) $child['form_id'] . '&lid=' . (int) $child['id'] ) ) . '">#' . (int) $child['id'] . '</a>' : '#' . (int) $id . ' (deleted)';
	};
	$parent = (int) gform_get_meta( rgar( $entry, 'id' ), 'bld_split_parent' );
	if ( $parent ) {
		echo '<p>Created from ' . $link( $parent ) . ', row ' . (int) gform_get_meta( $entry['id'], 'bld_split_row' ) . '.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
	}
	$children = array_filter( array_map( 'absint', explode( ',', (string) gform_get_meta( rgar( $entry, 'id' ), 'bld_split_children' ) ) ) );
	if ( $children ) {
		echo '<p>Entries created from this one: ' . implode( ', ', array_map( $link, $children ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
	}
}
