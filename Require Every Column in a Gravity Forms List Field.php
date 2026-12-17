<?php
/**
 * Require Every Column in a Gravity Forms List Field
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Make sure each row someone starts in a List field is complete, and tell them which column is
 * missing in which row.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_LISTFIELDLITE_2_FIELDS`: List fields keyed "form ID.field ID". Map a field to true to
 *   require every column, or to a list of column labels to require only those, for example
 *   `[ '3.5' => true, '3.6' => [ 'Name', 'Email' ] ]`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Turn on "Enable multiple columns" for the List field and map it here.
 *
 * FEATURES:
 * - The message names the rows and the columns, for example "Row 2 is missing Email."
 * - Rows left completely empty are ignored. To require at least one row, also tick the field's
 *   Required setting.
 * - Checked on the server, so it cannot be skipped. With live field validation installed, the
 *   message also shows as the person types.
 *
 * NOTES:
 * - Single-column List fields and List fields inside a Repeater are left alone.
 * - Part of "List Field Toolkit for Gravity Forms". It stands down while that suite runs its
 *   "required_columns" module, where required columns are ticked in the List field's settings.
 */

// === BEGIN CONFIG ===
/**
 * List fields whose columns are required.
 *
 * @config array "Form ID.field ID" mapped to true for every column, or to a list of column labels
 */
const BLD_LISTFIELDLITE_2_FIELDS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_LISTFIELD_ACTIVE' ) && function_exists( 'bld_listfield_module_enabled' ) && bld_listfield_module_enabled( 'required_columns' ) ) {
			return;
		}
		add_filter( 'gform_field_validation', 'bld_listfieldlite_2_validate', 10, 4 );
	},
	1
);

/**
 * Refuses rows that leave a required column empty, naming the row and the column.
 *
 * @param mixed $result Validation result (filter value).
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_listfieldlite_2_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) || 'list' !== $field->get_input_type() || empty( $field->enableColumns ) || ! is_array( $field->choices ) ) {
		return $result;
	}
	$fields = (array) BLD_LISTFIELDLITE_2_FIELDS;
	$key    = (int) rgar( (array) $form, 'id' ) . '.' . (int) $field->id;
	if ( empty( $fields[ $key ] ) ) {
		return $result;
	}
	$labels   = array_map( static fn( $c ) => (string) rgar( (array) $c, 'text' ), $field->choices );
	$required = true === $fields[ $key ] ? array_keys( $labels ) : array_keys( array_intersect( $labels, array_map( 'strval', (array) $fields[ $key ] ) ) );
	$cells    = rgpost( 'input_' . $field->id );
	if ( ! is_array( $cells ) ) {
		// No posted cells (an API call): rebuild them from the rows Gravity Forms passed in.
		$cells = [];
		foreach ( (array) $value as $row ) {
			if ( ! is_array( $row ) ) {
				return $result;
			}
			foreach ( $labels as $label ) {
				$cells[] = $row[ $label ] ?? '';
			}
		}
	}
	$problems = [];
	foreach ( array_chunk( array_values( $cells ), count( $labels ) ) as $index => $row ) {
		if ( is_array( $row[0] ?? null ) ) {
			return $result; // Inside a Repeater.
		}
		$filled  = array_map( static fn( $cell ) => is_scalar( $cell ) && '' !== trim( (string) $cell ), $row );
		$missing = array_filter( $required, static fn( $col ) => empty( $filled[ $col ] ) );
		if ( $missing && in_array( true, $filled, true ) ) {
			$names      = array_map( static fn( $col ) => esc_html( $labels[ $col ] ), array_values( $missing ) );
			$problems[] = sprintf( 'Row %d is missing %s.', $index + 1, bld_listfieldlite_2_join( $names ) );
		}
	}
	if ( $problems ) {
		$extra              = count( $problems ) - 3;
		$more               = $extra > 0 ? ( 1 === $extra ? ' 1 more row is incomplete.' : sprintf( ' %d more rows are incomplete.', $extra ) ) : '';
		$result['is_valid'] = false;
		$result['message']  = 'Please fill in every column. ' . implode( ' ', array_slice( $problems, 0, 3 ) ) . $more;
	}
	return $result;
}

/**
 * Joins names as "A", "A and B" or "A, B and C".
 *
 * @param string[] $names Names.
 * @return string
 */
function bld_listfieldlite_2_join( $names ) {
	$last = array_pop( $names );
	return $names ? implode( ', ', $names ) . ' and ' . $last : (string) $last;
}
