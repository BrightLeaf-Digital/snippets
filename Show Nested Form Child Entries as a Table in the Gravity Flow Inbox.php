<?php
/**
 * Show Nested Form Child Entries as a Table in the Gravity Flow Inbox
 *
 * @gravityforms
 * @gravityflow
 * @gravityperks
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Show the child entries of a Nested Forms field as a compact table on the Gravity Flow
 * workflow detail page (inbox and status views), so approvers and assignees can read every
 * child entry at a glance instead of opening each one.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Flow.
 * - Gravity Perks Nested Forms.
 *
 * CONFIGURATION:
 * - `BLD_GF_CHILDREN_TABLES`: which Nested Form fields get a table and which child fields
 *   become columns. Leave it empty to show every Nested Form field with the child fields chosen
 *   in its own "Summary Fields" setting. Each rule is
 *   `[ 'form' => 12, 'field' => 5, 'columns' => [ 1, 3, 4 ], 'steps' => [ 34 => [ 1, 3 ] ] ]`:
 *   `columns` overrides the summary fields, and `steps` sets the columns shown while the entry
 *   is on a given workflow step (step ID => child field IDs).
 * - `BLD_GF_CHILDREN_MAX_ROWS`: the most child entries one table shows.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Open an entry from the Gravity Flow inbox: each Nested Form field shows its child entries as
 *   rows, one column per chosen child field.
 * - A Nested Form field that the current step does not display stays hidden, as before.
 *
 * FEATURES:
 * - Only child entries that belong to the parent entry are listed, and only active ones.
 * - Child fields set to Hidden or Administrative visibility appear only for people who can view
 *   Gravity Forms entries.
 * - Gravity Forms' own value display is used for every cell (dates, files, choices, prices).
 *
 * FILTERS:
 * Change the columns for one table:
 *
 *     add_filter( 'bld_gf_children_columns', function ( $column_ids, $field, $entry, $step ) {
 *         return $column_ids;
 *     }, 10, 4 );
 *
 * NOTES:
 * - The table replaces the Nested Forms display on the workflow detail page only. The Gravity
 *   Forms entry screen, notifications and printouts are unchanged.
 * - Pairs with the Nested Forms balance snippets in the BrightLeaf Digital library.
 */

// === BEGIN CONFIG ===
/**
 * Tables to show.
 *
 * @config array Rules of form, field, columns and per-step columns; empty shows every Nested Form field
 */
const BLD_GF_CHILDREN_TABLES = [];

/**
 * Rows per table.
 *
 * @config int Most child entries shown in one table
 */
const BLD_GF_CHILDREN_MAX_ROWS = 50;
// === END CONFIG ===

add_action( 'gravityflow_entry_detail_content_before', 'bld_gf_children_open', 10, 0 );
add_action( 'gravityflow_entry_detail', 'bld_gf_children_close', 10, 0 );
add_filter( 'gform_entry_field_value', 'bld_gf_children_render', 20, 4 );

/**
 * Tracks whether the Gravity Flow detail grid is being rendered.
 *
 * @param bool|null $set New state, or null to read.
 * @return bool
 */
function bld_gf_children_in_grid( $set = null ) {
	static $in_grid = false;
	if ( null !== $set ) {
		$in_grid = (bool) $set;
	}
	return $in_grid;
}

/**
 * Starts the workflow detail grid: tables apply until it ends.
 *
 * @return void
 */
function bld_gf_children_open() {
	bld_gf_children_in_grid( true );
	if ( ! wp_style_is( 'bld-gf-children', 'registered' ) ) {
		wp_register_style( 'bld-gf-children', false, [], '1.0.0' );
		wp_add_inline_style(
			'bld-gf-children',
			'.bld-gf-children{border-collapse:collapse;width:100%;margin:0}'
			. '.bld-gf-children th,.bld-gf-children td{border:1px solid #dcdcde;padding:4px 8px;text-align:left;vertical-align:top}'
			. '.bld-gf-children thead th{background:#f6f7f7}'
			. '.bld-gf-children-more{margin:4px 0 0;font-style:italic}'
		);
	}
	wp_enqueue_style( 'bld-gf-children' );
}

/**
 * Ends the workflow detail grid.
 *
 * @return void
 */
function bld_gf_children_close() {
	bld_gf_children_in_grid( false );
}

/**
 * Finds the rule for a Nested Form field.
 *
 * @param int $form_id  Parent form ID.
 * @param int $field_id Nested Form field ID.
 * @return array|null Rule, or null when the field gets no table.
 */
function bld_gf_children_rule( $form_id, $field_id ) {
	if ( ! is_array( BLD_GF_CHILDREN_TABLES ) || [] === BLD_GF_CHILDREN_TABLES ) {
		return [];
	}
	foreach ( BLD_GF_CHILDREN_TABLES as $rule ) {
		if ( is_array( $rule ) && (int) rgar( $rule, 'form' ) === $form_id && (int) rgar( $rule, 'field' ) === $field_id ) {
			return $rule;
		}
	}
	return null;
}

/**
 * Replaces a Nested Form field's display value with a child entry table.
 *
 * @param string   $display_value Value Gravity Flow is about to show (filter value).
 * @param GF_Field $field         Field being shown.
 * @param array    $entry         Parent entry.
 * @param array    $form          Parent form.
 * @return string
 */
function bld_gf_children_render( $display_value, $field, $entry, $form ) {
	if ( ! bld_gf_children_in_grid() || ! is_object( $field ) || 'form' !== $field->type || ! is_array( $entry ) || ! is_array( $form ) ) {
		return $display_value;
	}
	if ( ! function_exists( 'gp_nested_forms' ) || ! function_exists( 'gravity_flow' ) ) {
		error_log( '[bld-gf-children] Gravity Flow or Nested Forms is not active; table skipped.' );
		return $display_value;
	}

	$rule = bld_gf_children_rule( (int) rgar( $form, 'id' ), (int) $field->id );
	if ( null === $rule ) {
		return $display_value;
	}

	$child_form = GFAPI::get_form( (int) $field->gpnfForm );
	if ( ! is_array( $child_form ) || empty( $child_form['fields'] ) ) {
		return $display_value;
	}

	$step    = gravity_flow()->get_current_step( $form, $entry );
	$columns = ! empty( $rule['columns'] ) && is_array( $rule['columns'] ) ? $rule['columns'] : (array) $field->gpnfFields;
	if ( $step && isset( $rule['steps'] ) && is_array( $rule['steps'] ) && isset( $rule['steps'][ $step->get_id() ] ) ) {
		$columns = (array) $rule['steps'][ $step->get_id() ];
	}
	$columns = apply_filters( 'bld_gf_children_columns', array_map( 'absint', $columns ), $field, $entry, $step );

	$fields = bld_gf_children_columns( $child_form, is_array( $columns ) ? $columns : [] );
	if ( [] === $fields ) {
		return $display_value;
	}

	$ids   = (array) gp_nested_forms()->get_child_entry_ids_from_value( rgar( $entry, (string) $field->id ) );
	$ids   = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	$limit = max( 1, (int) BLD_GF_CHILDREN_MAX_ROWS );
	$rows  = [];
	foreach ( array_slice( $ids, 0, $limit ) as $child_id ) {
		$child = GFAPI::get_entry( $child_id );
		if ( is_wp_error( $child ) || ! is_array( $child ) ) {
			continue;
		}
		// Only entries of the child form, linked to this parent, and not trashed or spam.
		if ( (int) rgar( $child, 'form_id' ) !== (int) $child_form['id'] || 'active' !== rgar( $child, 'status' ) ) {
			continue;
		}
		if ( (string) gform_get_meta( $child_id, 'gpnf_entry_parent' ) !== (string) rgar( $entry, 'id' ) ) {
			continue;
		}
		$rows[] = $child;
	}

	return bld_gf_children_table( $fields, $rows, count( $ids ) > $limit ? count( $ids ) : 0 );
}

/**
 * Resolves the child fields to show, dropping fields the viewer may not see.
 *
 * @param array $child_form Child form.
 * @param array $column_ids Child field IDs in display order.
 * @return GF_Field[]
 */
function bld_gf_children_columns( $child_form, $column_ids ) {
	$can_view_all = GFCommon::current_user_can_any( 'gravityforms_view_entries' );
	$fields       = [];
	foreach ( $column_ids as $column_id ) {
		$child_field = GFAPI::get_field( $child_form, $column_id );
		if ( ! $child_field || in_array( $child_field->type, [ 'password', 'captcha', 'page', 'section', 'html' ], true ) ) {
			continue;
		}
		if ( ! $can_view_all && in_array( $child_field->visibility, [ 'hidden', 'administrative' ], true ) ) {
			continue;
		}
		$fields[] = $child_field;
	}
	return $fields;
}

/**
 * Builds the table markup.
 *
 * @param GF_Field[] $fields Columns.
 * @param array[]    $rows   Child entries.
 * @param int        $total  Child entries on the parent entry when more than the row limit, else 0.
 * @return string
 */
function bld_gf_children_table( $fields, $rows, $total ) {
	if ( [] === $rows ) {
		return '<p class="bld-gf-children-empty">' . esc_html( 'No entries.' ) . '</p>';
	}

	$html = '<table class="bld-gf-children"><thead><tr>';
	foreach ( $fields as $child_field ) {
		$label = '' !== (string) $child_field->label ? $child_field->label : $child_field->adminLabel;
		$html .= '<th scope="col">' . esc_html( wp_strip_all_tags( (string) $label ) ) . '</th>';
	}
	$html .= '</tr></thead><tbody>';

	$new_api = class_exists( 'GFForms' ) && version_compare( (string) GFForms::$version, '2.9.31', '>=' );
	foreach ( $rows as $child ) {
		$html .= '<tr>';
		foreach ( $fields as $child_field ) {
			$value = GFFormsModel::get_lead_field_value( $child, $child_field );
			$cell  = $new_api
				? $child_field->get_value_entry_detail( $value, $child )
				: GFCommon::get_lead_field_display( $child_field, $value, rgar( $child, 'currency' ) );
			$html .= '<td>' . wp_kses_post( (string) $cell ) . '</td>';
		}
		$html .= '</tr>';
	}
	$html .= '</tbody></table>';

	if ( $total > 0 ) {
		$html .= '<p class="bld-gf-children-more">' . esc_html( sprintf( 'Showing the first %1$d of %2$d entries.', count( $rows ), $total ) ) . '</p>';
	}
	return $html;
}
