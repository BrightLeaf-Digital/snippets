<?php
/**
 * List Field Toolkit for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Everything people keep asking a Gravity Forms List field to do, as settings on the field:
 * rows that follow a number, a minimum number of rows, required columns, numbered rows,
 * placeholders, text buttons, a new row as soon as the last one is filled, a column as a comma
 * list, several List fields merged into one, and one entry per row.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - None. Everything is set on each List field.
 *
 * USAGE:
 * - Open the form editor, select a List field and open its Advanced tab. The "List Field
 *   Toolkit" settings are at the bottom. Settings are saved in the form, so they export and
 *   import with it.
 *
 * FEATURES:
 * - Rows from a field: the rows follow a Number, Drop Down, Radio Buttons, Hidden or product
 *   quantity field as it changes, also when the number comes from a calculation. The add and
 *   remove buttons are hidden, and the server refuses more filled rows than the number.
 * - Minimum rows: that many rows show from the start, the remove button stops there, and the
 *   server asks for at least that many filled rows.
 * - Required columns: each row someone starts must fill the ticked columns. The message names
 *   the row and the column, for example "Row 2 is missing Email."
 * - Row numbers, with an optional label such as "Guest 1", "Guest 2".
 * - A placeholder for each column.
 * - Add and Remove buttons with your own words instead of icons.
 * - A new empty row appears as soon as the last row gets a value (up to Maximum Rows).
 * - A column copied into another field as a comma list when the form is sent, and a merge tag
 *   modifier for the same list: {Guests:5:column[Name]} gives "Ada, Bo, Cy" (column names are
 *   matched without regard to case).
 * - Merge: the rows of other List fields are added to this one when the form is sent. Columns
 *   are matched by label.
 * - One entry per row: each row becomes an entry in this form or another one. Columns go to the
 *   fields with the same label, and fields of the submission can be copied the same way. Each new
 *   entry links back to the submission and gets the same meta as "Split One Submission into
 *   Multiple Entries" (bld_split_parent, bld_split_source, bld_split_row).
 * - Code can change the most rows a field gets when its rows follow a number:
 *   add_filter( 'bld_listfield_rows', fn( $max, $field, $form ) => $max, 10, 3 ).
 *
 * NOTES:
 * - Lite singles that stand down while this runs, with their settings still honoured here:
 *   "Set the Number of List Field Rows from Another Field" (rows_from_field) and "Require Every
 *   Column in a Gravity Forms List Field" (required_columns).
 * - "Split One Submission into Multiple Entries" stands down for a List field that splits here.
 * - New entries made from rows do not run feeds or Gravity Flow. At most 100 rows are split.
 * - The settings are saved in the form (field properties bldListfield and bldListfieldSplit).
 *   Deleting the snippet leaves them there, where they do nothing; installing it again brings
 *   them back.
 */

if ( ! defined( 'BLD_LISTFIELD_ACTIVE' ) ) {
	define( 'BLD_LISTFIELD_ACTIVE', true );
}

/**
 * The modules, with their labels.
 *
 * @return array<string, string>
 */
function bld_listfield_modules() {
	return [
		'rows_from_field'  => 'Rows from a field',
		'min_rows'         => 'Minimum rows',
		'required_columns' => 'Required columns',
		'numbering'        => 'Row numbers and labels',
		'placeholders'     => 'Column placeholders',
		'text_buttons'     => 'Text add and remove buttons',
		'auto_add'         => 'Add a row when the last is filled',
		'column_list'      => 'Column as a comma list',
		'merge_lists'      => 'Merge List fields',
		'split_rows'       => 'One entry per row',
	];
}

/**
 * Whether the suite runs a module. Lite singles ask and stand down.
 *
 * @param string $slug Module key.
 * @return bool
 */
function bld_listfield_module_enabled( $slug ) {
	return isset( bld_listfield_modules()[ (string) $slug ] );
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_action( 'gform_field_advanced_settings', 'bld_listfield_setting_markup', 10, 2 );
		add_action( 'gform_editor_js', 'bld_listfield_editor_js' );
		add_filter( 'gform_field_validation', 'bld_listfield_validate', 10, 4 );
		add_action( 'gform_pre_submission', 'bld_listfield_pre_submission', 10, 1 );
		add_action( 'gform_after_submission', 'bld_listfield_after_submission', 20, 2 );
		add_filter( 'gform_merge_tag_filter', 'bld_listfield_merge_tag', 10, 6 );
		add_filter( 'gform_column_input_content', 'bld_listfield_placeholder', 10, 6 );
		add_filter( 'gform_field_content', 'bld_listfield_button_text', 10, 5 );
		add_action( 'gform_register_init_scripts', 'bld_listfield_script', 10, 1 );
		if ( ! function_exists( 'bld_split_meta_boxes' ) ) {
			add_filter( 'gform_entry_detail_meta_boxes', 'bld_listfield_meta_boxes', 10, 3 );
		}
	}
);

/**
 * Column labels of a List field; [ '' ] for a single-column List field.
 *
 * @param mixed $field Field.
 * @return string[]
 */
function bld_listfield_labels( $field ) {
	if ( is_object( $field ) && ! empty( $field->enableColumns ) && is_array( $field->choices ) ) {
		return array_map( static fn( $c ) => (string) rgar( (array) $c, 'text' ), $field->choices );
	}
	return [ '' ];
}

/**
 * A List field's settings, cleaned, with what the lite singles' config adds.
 *
 * @param mixed $field Field.
 * @param mixed $form  Form.
 * @return array
 */
function bld_listfield_config( $field, $form = null ) {
	$raw    = is_object( $field ) && is_array( $field->bldListfield ?? null ) ? $field->bldListfield : [];
	$labels = bld_listfield_labels( $field );
	$text   = static fn( $key ) => sanitize_text_field( (string) ( $raw[ $key ] ?? '' ) );
	$cfg    = [
		'rows_from'    => preg_match( '/^\d+(\.\d+)?$/', (string) ( $raw['rows_from'] ?? '' ) ) ? (string) $raw['rows_from'] : '',
		'min'          => absint( $raw['min'] ?? 0 ),
		'required'     => array_values( array_intersect( $labels, array_map( 'strval', (array) ( $raw['required'] ?? [] ) ) ) ),
		'numbered'     => ! empty( $raw['numbered'] ),
		'row_label'    => $text( 'row_label' ),
		'placeholders' => array_filter( array_intersect_key( array_map( 'sanitize_text_field', array_map( 'strval', (array) ( $raw['placeholders'] ?? [] ) ) ), array_flip( $labels ) ), 'strlen' ),
		'add_text'     => $text( 'add_text' ),
		'remove_text'  => $text( 'remove_text' ),
		'auto_add'     => ! empty( $raw['auto_add'] ),
		'copy_column'  => in_array( (string) ( $raw['copy_column'] ?? '' ), $labels, true ) ? (string) ( $raw['copy_column'] ?? '' ) : '',
		'copy_to'      => absint( $raw['copy_to'] ?? 0 ),
		'merge'        => array_values( array_filter( array_map( 'absint', (array) ( $raw['merge'] ?? [] ) ) ) ),
	];
	$key    = is_array( $form ) && is_object( $field ) ? (int) rgar( $form, 'id' ) . '.' . (int) $field->id : '';
	if ( '' === $cfg['rows_from'] && defined( 'BLD_LISTFIELDLITE_1_FIELDS' ) && preg_match( '/^\d+(\.\d+)?$/', (string) ( constant( 'BLD_LISTFIELDLITE_1_FIELDS' )[ $key ] ?? '' ) ) ) {
		$cfg['rows_from'] = (string) constant( 'BLD_LISTFIELDLITE_1_FIELDS' )[ $key ];
	}
	if ( ! $cfg['required'] && defined( 'BLD_LISTFIELDLITE_2_FIELDS' ) && ! empty( constant( 'BLD_LISTFIELDLITE_2_FIELDS' )[ $key ] ) && '' !== $labels[0] ) {
		$lite            = constant( 'BLD_LISTFIELDLITE_2_FIELDS' )[ $key ];
		$cfg['required'] = true === $lite ? $labels : array_values( array_intersect( $labels, array_map( 'strval', (array) $lite ) ) );
	}
	return $cfg;
}

/**
 * The most rows a List field may have when they follow a number.
 *
 * @param GF_Field $field Field.
 * @param array    $form  Form.
 * @return int
 */
function bld_listfield_cap( $field, $form ) {
	$cap = (int) $field->maxRows > 0 ? (int) $field->maxRows : 50;
	return max( 1, (int) apply_filters( 'bld_listfield_rows', $cap, $field, $form ) );
}

/**
 * A whole number from a submitted value: the first run of digits, 0 or more; null when none.
 *
 * @param mixed $value Value.
 * @return int|null
 */
function bld_listfield_number( $value ) {
	return is_scalar( $value ) && preg_match( '/-?\d+/', (string) $value, $m ) ? max( 0, (int) $m[0] ) : null;
}

/**
 * The posted rows of a List field: arrays of cells, in column order.
 *
 * @param GF_Field $field Field.
 * @return array[]
 */
function bld_listfield_posted_rows( $field ) {
	$cells = rgpost( 'input_' . $field->id );
	return is_array( $cells ) ? array_chunk( array_values( $cells ), count( bld_listfield_labels( $field ) ) ) : [];
}

/**
 * Whether a row has any value.
 *
 * @param array $row Cells.
 * @return bool
 */
function bld_listfield_filled( $row ) {
	return '' !== trim( implode( '', array_map( static fn( $c ) => is_scalar( $c ) ? (string) $c : '', (array) $row ) ) );
}

/**
 * Joins names as "A", "A and B" or "A, B and C".
 *
 * @param string[] $names Names.
 * @return string
 */
function bld_listfield_join( $names ) {
	$last = array_pop( $names );
	return $names ? implode( ', ', $names ) . ' and ' . $last : (string) $last;
}

/**
 * Server checks: rows from a field, minimum rows, required columns.
 *
 * @param mixed $result Validation result (filter value).
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_listfield_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) || 'list' !== $field->get_input_type() ) {
		return $result;
	}
	$cfg    = bld_listfield_config( $field, $form );
	$rows   = bld_listfield_posted_rows( $field );
	$filled = array_filter( $rows, 'bld_listfield_filled' );
	$fail   = static function ( $message ) use ( $result ) {
		$result['is_valid'] = false;
		$result['message']  = $message;
		return $result;
	};
	if ( '' !== $cfg['rows_from'] ) {
		$source = GFAPI::get_field( $form, (int) $cfg['rows_from'] );
		$number = bld_listfield_number( rgpost( 'input_' . str_replace( '.', '_', $cfg['rows_from'] ) ) );
		if ( $source && null !== $number && ! GFFormsModel::is_field_hidden( $form, $source, [] ) ) {
			$allowed = min( $number, bld_listfield_cap( $field, $form ) );
			if ( count( $filled ) > $allowed ) {
				return $fail( sprintf( 'Please fill in no more than %d %s, the number in %s.', $allowed, 1 === $allowed ? 'row' : 'rows', esc_html( GFCommon::get_label( $source ) ) ) );
			}
		}
	}
	if ( $cfg['min'] > 0 && '' === $cfg['rows_from'] && count( $filled ) < $cfg['min'] ) {
		return $fail( sprintf( 'Please fill in at least %d %s.', $cfg['min'], 1 === $cfg['min'] ? 'row' : 'rows' ) );
	}
	if ( $cfg['required'] && is_array( $field->choices ) ) {
		$labels   = bld_listfield_labels( $field );
		$problems = [];
		foreach ( $rows as $index => $row ) {
			if ( ! bld_listfield_filled( $row ) ) {
				continue;
			}
			$missing = array_filter( $cfg['required'], static fn( $label ) => '' === trim( (string) ( $row[ array_search( $label, $labels, true ) ] ?? '' ) ) );
			if ( $missing ) {
				$problems[] = sprintf( 'Row %d is missing %s.', $index + 1, bld_listfield_join( array_map( 'esc_html', array_values( $missing ) ) ) );
			}
		}
		if ( $problems ) {
			$extra = count( $problems ) - 3;
			$more  = $extra > 0 ? ( 1 === $extra ? ' 1 more row is incomplete.' : sprintf( ' %d more rows are incomplete.', $extra ) ) : '';
			return $fail( 'Please fill in every required column. ' . implode( ' ', array_slice( $problems, 0, 3 ) ) . $more );
		}
	}
	return $result;
}

/**
 * On submit: adds the rows of merged List fields, then copies columns into their fields.
 *
 * @param mixed $form Form.
 * @return void
 */
function bld_listfield_pre_submission( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return;
	}
	foreach ( $form['fields'] as $field ) {
		if ( 'list' !== $field->get_input_type() || GFFormsModel::is_field_hidden( $form, $field, [] ) ) {
			continue;
		}
		$cfg = bld_listfield_config( $field, $form );
		if ( $cfg['merge'] ) {
			$labels = bld_listfield_labels( $field );
			$cells  = [];
			foreach ( array_filter( bld_listfield_posted_rows( $field ), 'bld_listfield_filled' ) as $row ) {
				$cells = array_merge( $cells, array_pad( $row, count( $labels ), '' ) );
			}
			foreach ( $cfg['merge'] as $other_id ) {
				$other = GFAPI::get_field( $form, $other_id );
				if ( ! $other || (int) $other->id === (int) $field->id || 'list' !== $other->get_input_type() || GFFormsModel::is_field_hidden( $form, $other, [] ) ) {
					continue;
				}
				$other_labels = bld_listfield_labels( $other );
				foreach ( array_filter( bld_listfield_posted_rows( $other ), 'bld_listfield_filled' ) as $row ) {
					foreach ( $labels as $i => $label ) {
						if ( '' === $other_labels[0] || '' === $label ) {
							$at = 0 === $i ? 0 : false; // A single column goes to, or comes from, the first column.
						} else {
							$at = array_search( $label, $other_labels, true );
						}
						$cells[] = false === $at ? '' : (string) ( $row[ $at ] ?? '' );
					}
				}
			}
			// rgpost() unslashes what it reads, so what goes back must be slashed like the rest of $_POST.
			$_POST[ 'input_' . $field->id ] = wp_slash( $cells );
		}
		if ( $cfg['copy_to'] && GFAPI::get_field( $form, $cfg['copy_to'] ) ) {
			$at     = array_search( $cfg['copy_column'], bld_listfield_labels( $field ), true );
			$values = [];
			foreach ( bld_listfield_posted_rows( $field ) as $row ) {
				$cell = trim( (string) ( $row[ false === $at ? 0 : $at ] ?? '' ) );
				if ( '' !== $cell ) {
					$values[] = $cell;
				}
			}
			$_POST[ 'input_' . $cfg['copy_to'] ] = wp_slash( implode( ', ', $values ) );
		}
	}
}

/**
 * Merge tag modifier column[Label]: a column as a comma list.
 *
 * @param mixed $value     Value (filter value).
 * @param mixed $merge_tag Merge tag (field ID or name).
 * @param mixed $modifier  Modifier as written.
 * @param mixed $field     Field.
 * @param mixed $raw       Raw value.
 * @param mixed $format    html or text.
 * @return mixed
 */
function bld_listfield_merge_tag( $value, $merge_tag, $modifier, $field, $raw = null, $format = 'html' ) {
	if ( ! is_object( $field ) || 'list' !== $field->get_input_type() || ! is_string( $modifier ) || ! preg_match( '/(?:^|,)column\[([^\]]+)\]/', $modifier, $m ) ) {
		return $value;
	}
	$rows   = is_array( $raw ) ? $raw : maybe_unserialize( (string) $raw );
	$values = [];
	foreach ( (array) $rows as $row ) {
		// Gravity Forms lowercases modifiers, so columns are matched without regard to case.
		$cell = is_array( $row ) ? (string) ( array_change_key_case( $row, CASE_LOWER )[ strtolower( $m[1] ) ] ?? '' ) : (string) $row;
		if ( '' !== trim( $cell ) ) {
			$values[] = trim( $cell );
		}
	}
	$list = implode( ', ', $values );
	return 'html' === $format ? esc_html( $list ) : $list;
}

/**
 * Adds a column's placeholder to its input.
 *
 * @param mixed $input      Input markup (filter value).
 * @param mixed $input_info Input settings.
 * @param mixed $field      Field.
 * @param mixed $text       Column label.
 * @param mixed $value      Value.
 * @param mixed $form_id    Form ID.
 * @return mixed
 */
function bld_listfield_placeholder( $input, $input_info, $field, $text, $value = '', $form_id = 0 ) {
	if ( ! is_string( $input ) || ! is_object( $field ) || str_contains( $input, ' placeholder=' ) ) {
		return $input;
	}
	$text = empty( $field->enableColumns ) ? '' : (string) $text;
	$ph   = bld_listfield_config( $field )['placeholders'][ $text ] ?? '';
	if ( '' === $ph ) {
		return $input;
	}
	return preg_replace_callback( '/^(\s*<(?:input|textarea)\b)/', static fn( $m ) => $m[1] . ' placeholder="' . esc_attr( $ph ) . '"', $input, 1 );
}

/**
 * Puts the chosen words on the Add and Remove buttons (front end only).
 *
 * @param mixed $content  Field markup (filter value).
 * @param mixed $field    Field.
 * @param mixed $value    Value.
 * @param mixed $entry_id Entry ID.
 * @param mixed $form_id  Form ID.
 * @return mixed
 */
function bld_listfield_button_text( $content, $field, $value = '', $entry_id = 0, $form_id = 0 ) {
	if ( ! is_string( $content ) || ! is_object( $field ) || 'list' !== $field->get_input_type() || GFCommon::is_form_editor() || GFCommon::is_entry_detail() ) {
		return $content;
	}
	$cfg = bld_listfield_config( $field );
	foreach ( [
		'add'    => $cfg['add_text'],
		'delete' => $cfg['remove_text'],
	] as $kind => $words ) {
		if ( '' !== $words ) {
			$content = preg_replace_callback( "/(<button\b[^>]*class='" . $kind . "_list_item[^']*'[^>]*>)[^<]*(<\/button>)/", static fn( $m ) => $m[1] . esc_html( $words ) . $m[2], $content );
		}
	}
	return $content;
}

/**
 * Browser side: rows from a field, minimum rows, auto-add, and the styles for numbers and text
 * buttons. One script per form, safe to run again after each AJAX render.
 *
 * @param mixed $form Form.
 * @return void
 */
function bld_listfield_script( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return;
	}
	$form_id = (int) $form['id'];
	$rules   = [];
	$css     = '';
	foreach ( $form['fields'] as $field ) {
		if ( 'list' !== $field->get_input_type() ) {
			continue;
		}
		$cfg  = bld_listfield_config( $field, $form );
		$sel  = '#field_' . $form_id . '_' . (int) $field->id;
		$rule = [];
		if ( '' !== $cfg['rows_from'] ) {
			$rule['rows'] = [ $cfg['rows_from'], bld_listfield_cap( $field, $form ) ];
			$css         .= $sel . ' :is(.gfield_list_icons,.gfield_header_item--icons){display:none}';
		}
		if ( $cfg['min'] > 0 && '' === $cfg['rows_from'] ) {
			$rule['min'] = $cfg['min'];
		}
		if ( $cfg['auto_add'] && '' === $cfg['rows_from'] ) {
			$rule['auto'] = true;
		}
		if ( $rule ) {
			$rule['max']               = (int) $field->maxRows;
			$rules[ (int) $field->id ] = $rule;
		}
		if ( $cfg['numbered'] ) {
			$label = '' === $cfg['row_label'] ? '' : str_replace( [ '\\', '"', '<', "\n" ], [ '\\\\', '\\"', '\\3C ', ' ' ], $cfg['row_label'] ) . ' ';
			$css  .= $sel . ' .gfield_list_groups{counter-reset:bldrow}' . $sel . ' .gfield_list_group{counter-increment:bldrow}'
				. $sel . ' .gfield_list_group::before{content:"' . $label . '" counter(bldrow);flex:none;min-inline-size:' . ( '' === $label ? '2em' : '6em' ) . ';padding-inline:calc(var(--gf-field-gap-x,16px)/2);align-self:center;font-size:var(--gf-ctrl-label-font-size-primary,.875rem);font-weight:600}'
				. $sel . ' .gfield_list_header::before{content:"";flex:none;min-inline-size:' . ( '' === $label ? '2em' : '6em' ) . ';padding-inline:calc(var(--gf-field-gap-x,16px)/2)}';
		}
		if ( '' !== $cfg['add_text'] || '' !== $cfg['remove_text'] ) {
			$css .= $sel . '{--gf-field-list-btn-font-size:.875rem;--gf-field-list-btn-size:auto;--gf-field-list-btns-width:auto;--gf-field-list-btn-padding-x:.75em;--gf-field-list-btn-padding-y:.4em}'
				. $sel . ' .gfield_list_icons button::before{display:none}' . $sel . ' .gfield_list_icons button{font-size:.875rem;inline-size:auto;block-size:auto;white-space:nowrap}';
		}
	}
	if ( ! $rules && '' === $css ) {
		return;
	}
	$script = 'window.bldListfield=window.bldListfield||{};(function(formId,rules,css){'
		. 'if(css&&!document.getElementById("bld-listfield-css-"+formId)){const s=document.createElement("style");s.id="bld-listfield-css-"+formId;s.textContent=css;document.head.appendChild(s);}'
		. 'const form=()=>document.getElementById("gform_"+formId);'
		. 'const box=(id)=>{const f=form();return f?f.querySelector("#field_"+formId+"_"+id+" .gfield_list_container"):null;};'
		. 'const groups=(b)=>b.querySelectorAll(".gfield_list_group");'
		. 'const add=(b,max)=>{const g=groups(b),btn=g[g.length-1].querySelector(".add_list_item");if(!btn||btn.classList.contains("gfield_icon_disabled"))return false;gformAddListItem(btn,max);return true;};'
		. 'const del=(b,max)=>{const g=groups(b),btn=g[g.length-1].querySelector(".delete_list_item");if(!btn)return false;gformDeleteListItem(btn,max);return true;};'
		. 'const number=(name)=>{const f=form();let v="",c=null;if(!f)return null;f.querySelectorAll("[name=\""+name+"\"]").forEach((el)=>{if(!/^(radio|checkbox)$/.test(el.type)||el.checked){v=el.value;c=el;}});'
		. 'if(!c)return null;const g=c.closest(".gfield");if(g&&g.getAttribute("data-conditional-logic")==="hidden")return null;const m=String(v).match(/-?\d+/);return m?Math.max(0,parseInt(m[0],10)):null;};'
		. 'const minGuard=(b,r)=>{const g=groups(b);g.forEach((row)=>{const d=row.querySelector(".delete_list_item");if(d){d.style.visibility=g.length<=Math.max(1,r.min||1)?"hidden":"";}});};'
		. 'const sync=()=>{Object.keys(rules).forEach((id)=>{const r=rules[id],b=box(id);if(!b)return;'
		. 'if(r.rows){const n=number("input_"+r.rows[0]);if(n===null)return;const want=Math.min(n,r.rows[1]);'
		. 'while(groups(b).length<Math.max(1,want)){if(!add(b,r.max))break;}while(groups(b).length>Math.max(1,want)){if(!del(b,r.max))break;}'
		. 'if(want===0){groups(b)[0].querySelectorAll("input,select,textarea").forEach((el)=>{if(/^(radio|checkbox)$/.test(el.type)){el.checked=false;}else{el.value="";}});}return;}'
		. 'if(r.min){while(groups(b).length<r.min){if(!add(b,r.max))break;}minGuard(b,r);}});};'
		. 'if(!window.bldListfield[formId]){window.bldListfield[formId]=sync;'
		. 'const names=Object.values(rules).filter((r)=>r.rows).map((r)=>"input_"+r.rows[0]);'
		// jQuery listener: calculated fields announce new results with jQuery's trigger, which native listeners miss.
		. 'jQuery(document).on("input change","#gform_"+formId+" :input",(e)=>{const t=e.target;if(names.includes(t.name)){window.bldListfield[formId]();return;}'
		. 'const cell=t.closest(".gfield_list_group");if(!cell||e.type!=="input")return;const fld=t.closest(".gfield"),id=fld?fld.id.split("_").pop():"";const r=rules[id];'
		. 'if(!r||!r.auto)return;const b=box(id),g=groups(b);if(cell===g[g.length-1]&&String(t.value).trim()!==""){add(b,r.max);}});'
		. 'jQuery(document).on("gform_post_conditional_logic",(e,id)=>{if(parseInt(id,10)===formId){window.bldListfield[formId]();}});'
		. 'if(window.gform&&gform.addAction){const after=(c)=>{const el=c&&c.jquery?c[0]:c;if(!el||!el.closest)return;const g=el.closest(".gfield"),id=g?g.id.split("_").pop():"",r=rules[id];if(r&&r.min&&g.id==="field_"+formId+"_"+id){minGuard(el.closest(".gfield_list_container")||el,r);}};'
		. 'gform.addAction("gform_list_post_item_add",(clone,container)=>after(container));gform.addAction("gform_list_post_item_delete",(container)=>after(container));}}'
		. 'sync();})(' . $form_id . ',' . wp_json_encode( (object) $rules ) . ',' . wp_json_encode( $css ) . ');';
	GFFormDisplay::add_init_script( $form_id, 'bld_listfield', GFFormDisplay::ON_PAGE_RENDER, $script );
}

/**
 * One entry per row, after the submission is saved.
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return void
 */
function bld_listfield_after_submission( $entry, $form ) {
	if ( ! is_array( $entry ) || empty( $entry['id'] ) || 'active' !== rgar( $entry, 'status' ) || ! is_array( $form ) ) {
		return;
	}
	foreach ( (array) rgar( $form, 'fields' ) as $field ) {
		if ( 'list' === $field->get_input_type() && is_array( $field->bldListfieldSplit ?? null ) && ! GFFormsModel::is_field_hidden( $form, $field, [], $entry ) ) {
			bld_listfield_split( $entry, $form, $field );
		}
	}
}

/**
 * A value in the form Gravity Forms stores for the target field (dates YYYY-MM-DD, numbers with a dot).
 *
 * @param mixed  $field Target field.
 * @param string $value Value as typed.
 * @return string
 */
function bld_listfield_canonical( $field, $value ) {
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
 * Creates one entry per filled row, once per submission and field. Columns go to the target
 * form's fields with the same label; with "copy", the submission's fields with the same label
 * as a target field are copied too.
 *
 * @param array    $entry Submission.
 * @param array    $form  Its form.
 * @param GF_Field $field List field.
 * @return int[] New entry IDs.
 */
function bld_listfield_split( $entry, $form, $field ) {
	global $wpdb;
	$split  = $field->bldListfieldSplit;
	$target = absint( $split['form'] ?? 0 ) ? GFAPI::get_form( absint( $split['form'] ) ) : $form;
	if ( ! is_array( $target ) || empty( $target['fields'] ) ) {
		error_log( 'BLD List Field Toolkit: field ' . (int) $field->id . ' of form ' . (int) $form['id'] . ' splits into a form that does not exist.' );
		return [];
	}
	$norm = static fn( $s ) => strtolower( trim( wp_strip_all_tags( (string) $s ) ) );
	$by   = [];
	foreach ( $target['fields'] as $t ) {
		if ( ! in_array( $t->type, [ 'list', 'section', 'page', 'html', 'captcha' ], true ) && '' !== $norm( $t->label ) && ! isset( $by[ $norm( $t->label ) ] ) ) {
			$by[ $norm( $t->label ) ] = $t;
		}
	}
	$labels = bld_listfield_labels( $field );
	$lock   = 'bld_split_' . (int) $entry['id'];
	$done   = 'bld_split_done_' . (int) $field->id;
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
		error_log( 'BLD List Field Toolkit: entry ' . (int) $entry['id'] . ' is locked by another request; rows not split.' );
		return [];
	}
	$created = [];
	try {
		if ( '' !== (string) gform_get_meta( $entry['id'], $done ) ) {
			return [];
		}
		gform_update_meta( $entry['id'], $done, '1', $form['id'] );
		$rows  = array_values( array_filter( array_map( static fn( $r ) => is_array( $r ) ? array_values( $r ) : [ $r ], (array) maybe_unserialize( rgar( $entry, (string) $field->id ) ) ), 'bld_listfield_filled' ) );
		$extra = max( 0, count( $rows ) - 100 );
		$error = '';
		foreach ( array_slice( $rows, 0, 100 ) as $n => $row ) {
			$child = [ 'form_id' => (int) $target['id'] ];
			foreach ( [ 'created_by', 'ip', 'source_url', 'user_agent', 'currency', 'date_created' ] as $key ) {
				$child[ $key ] = rgar( $entry, $key );
			}
			if ( ! empty( $split['copy'] ) ) {
				foreach ( $form['fields'] as $from ) {
					$to = $by[ $norm( $from->label ) ] ?? null;
					if ( ! $to || (int) $from->id === (int) $field->id || 'list' === $from->type || ( (int) $target['id'] === (int) $form['id'] && (int) $to->id !== (int) $from->id ) ) {
						continue;
					}
					$inputs = $from->get_entry_inputs();
					if ( is_array( $inputs ) ) {
						foreach ( $inputs as $input ) {
							$child[ (int) $to->id . substr( (string) $input['id'], strlen( (string) (int) $from->id ) ) ] = (string) rgar( $entry, (string) $input['id'] );
						}
					} else {
						$child[ (string) $to->id ] = (string) rgar( $entry, (string) $from->id );
					}
				}
			}
			foreach ( $labels as $i => $label ) {
				$to = $by[ $norm( '' === $label ? $field->label : $label ) ] ?? null;
				if ( $to ) {
					$child[ (string) $to->id ] = bld_listfield_canonical( $to, (string) ( $row[ $i ] ?? '' ) );
				}
			}
			$child_id = GFAPI::add_entry( $child );
			if ( is_wp_error( $child_id ) ) {
				$error = sprintf( ' Row %d failed: %s', $n + 1, $child_id->get_error_message() );
				break;
			}
			gform_update_meta( $child_id, 'bld_split_parent', (string) $entry['id'], $target['id'] );
			gform_update_meta( $child_id, 'bld_split_source', (string) $field->id, $target['id'] );
			gform_update_meta( $child_id, 'bld_split_row', (string) ( $n + 1 ), $target['id'] );
			GFAPI::add_note( $child_id, 0, 'Split entries', sprintf( 'Created from entry #%d, row %d of %s.', $entry['id'], $n + 1, GFCommon::get_label( $field ) ), 'bld_split', 'success' );
			$created[] = (int) $child_id;
			if ( ! empty( $split['notify'] ) ) {
				GFAPI::send_notifications( $target, GFAPI::get_entry( $child_id ), 'form_submission' );
			}
			do_action( 'bld_split_created', (int) $child_id, (int) $entry['id'], $n + 1 );
		}
		if ( $created || $error ) {
			gform_update_meta( $entry['id'], 'bld_split_children', implode( ',', array_merge( array_filter( explode( ',', (string) gform_get_meta( $entry['id'], 'bld_split_children' ) ) ), $created ) ), $form['id'] );
			GFAPI::add_note( $entry['id'], 0, 'Split entries', sprintf( 'Created %d %s from %s: %s.', count( $created ), 1 === count( $created ) ? 'entry' : 'entries', GFCommon::get_label( $field ), $created ? '#' . implode( ', #', $created ) : 'none' ) . ( $extra ? sprintf( ' Only the first 100 rows were split; %d more were not.', $extra ) : '' ) . $error, 'bld_split', $error ? 'error' : 'success' );
		}
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
	return $created;
}

/**
 * Adds a "Split entries" box to the entry screen (when the Split snippet is not running).
 *
 * @param mixed $boxes Meta boxes (filter value).
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_listfield_meta_boxes( $boxes, $entry, $form ) {
	if ( is_array( $boxes ) && is_array( $entry ) && ( gform_get_meta( $entry['id'], 'bld_split_children' ) || gform_get_meta( $entry['id'], 'bld_split_parent' ) ) ) {
		$boxes['bld_split'] = [
			'title'    => 'Split entries',
			'callback' => 'bld_listfield_meta_box',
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
function bld_listfield_meta_box( $args ) {
	$entry  = (array) rgar( (array) $args, 'entry' );
	$link   = static function ( $id ) {
		$e = GFAPI::get_entry( (int) $id );
		return is_array( $e ) ? '<a href="' . esc_url( admin_url( 'admin.php?page=gf_entries&view=entry&id=' . (int) $e['form_id'] . '&lid=' . (int) $e['id'] ) ) . '">#' . (int) $e['id'] . '</a>' : '#' . (int) $id . ' (deleted)';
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

/**
 * The settings on the List field's Advanced tab. The lists are filled in by the editor script.
 *
 * @param mixed $position Settings position.
 * @param mixed $form_id  Form ID.
 * @return void
 */
function bld_listfield_setting_markup( $position, $form_id ) {
	if ( 50 !== (int) $position ) {
		return;
	}
	?>
	<li class="bld_listfield_setting field_setting">
		<fieldset id="bld_lf">
			<legend class="section_label">List Field Toolkit</legend>
			<p><a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">Help</a></p>
			<label for="bld_lf_rows_from">Number of rows comes from</label>
			<select id="bld_lf_rows_from" class="bld-lf-save"></select>
			<label for="bld_lf_min">Minimum filled rows (0 = none)</label>
			<input type="number" id="bld_lf_min" class="bld-lf-save" min="0" step="1">
			<fieldset id="bld_lf_required_box"><legend>Required columns</legend><div id="bld_lf_required"></div></fieldset>
			<div><input type="checkbox" id="bld_lf_numbered" class="bld-lf-save"> <label for="bld_lf_numbered" class="inline">Number the rows</label></div>
			<label for="bld_lf_row_label">Word before the number (optional, for example Guest)</label>
			<input type="text" id="bld_lf_row_label" class="bld-lf-save">
			<fieldset><legend>Placeholders</legend><div id="bld_lf_placeholders"></div></fieldset>
			<label for="bld_lf_add_text">Add button text (empty keeps the icon)</label>
			<input type="text" id="bld_lf_add_text" class="bld-lf-save">
			<label for="bld_lf_remove_text">Remove button text (empty keeps the icon)</label>
			<input type="text" id="bld_lf_remove_text" class="bld-lf-save">
			<div><input type="checkbox" id="bld_lf_auto_add" class="bld-lf-save"> <label for="bld_lf_auto_add" class="inline">Add a new row when the last one is filled</label></div>
			<label for="bld_lf_copy_column">Copy this column as a comma list</label>
			<select id="bld_lf_copy_column" class="bld-lf-save"></select>
			<label for="bld_lf_copy_to">into this field when the form is sent</label>
			<select id="bld_lf_copy_to" class="bld-lf-save"></select>
			<fieldset><legend>Add the rows of these List fields when the form is sent</legend><div id="bld_lf_merge"></div></fieldset>
			<div><input type="checkbox" id="bld_lf_split" class="bld-lf-save"> <label for="bld_lf_split" class="inline">Create one entry per row</label></div>
			<label for="bld_lf_split_form">in this form (columns go to fields with the same label)</label>
			<select id="bld_lf_split_form" class="bld-lf-save"></select>
			<div><input type="checkbox" id="bld_lf_split_copy" class="bld-lf-save"> <label for="bld_lf_split_copy" class="inline">Also copy this form's fields into fields with the same label</label></div>
			<div><input type="checkbox" id="bld_lf_split_notify" class="bld-lf-save"> <label for="bld_lf_split_notify" class="inline">Send that form's notifications for each new entry</label></div>
		</fieldset>
	</li>
	<?php
}

/**
 * Editor script: builds the column-dependent controls, loads and saves the settings.
 *
 * @return void
 */
function bld_listfield_editor_js() {
	$forms = [];
	foreach ( GFAPI::get_forms( null, false ) as $f ) {
		$forms[] = [ (int) $f['id'], (string) $f['title'] ];
	}
	?>
	<script>
	(function ($) {
		const bldForms = <?php echo wp_json_encode( $forms ); ?>;
		if (typeof fieldSettings !== 'undefined' && typeof fieldSettings.list === 'string') {
			fieldSettings.list += ', .bld_listfield_setting';
		}
		const label = (f) => (f.adminLabel || f.label || ('Field ' + f.id));
		const option = (sel, value, text) => { const o = document.createElement('option'); o.value = value; o.textContent = text; sel.appendChild(o); };
		const check = (box, id, value, text, on) => {
			const d = document.createElement('div'), c = document.createElement('input'), l = document.createElement('label');
			c.type = 'checkbox'; c.id = id; c.value = value; c.checked = on; c.className = 'bld-lf-save';
			l.htmlFor = id; l.className = 'inline'; l.textContent = ' ' + text;
			d.appendChild(c); d.appendChild(l); box.appendChild(d);
		};
		const columns = (f) => (f.enableColumns && Array.isArray(f.choices) ? f.choices.map((c) => c.text) : ['']);
		window.bldListfieldSave = function () {
			const f = GetSelectedField();
			if (!f || f.type !== 'list') { return; }
			const cfg = {
				rows_from: $('#bld_lf_rows_from').val() || '',
				min: parseInt($('#bld_lf_min').val(), 10) || 0,
				required: $('#bld_lf_required input:checked').map((i, el) => el.value).get(),
				numbered: $('#bld_lf_numbered').is(':checked'),
				row_label: $('#bld_lf_row_label').val() || '',
				placeholders: {},
				add_text: $('#bld_lf_add_text').val() || '',
				remove_text: $('#bld_lf_remove_text').val() || '',
				auto_add: $('#bld_lf_auto_add').is(':checked'),
				copy_column: $('#bld_lf_copy_column').val() || '',
				copy_to: parseInt($('#bld_lf_copy_to').val(), 10) || 0,
				merge: $('#bld_lf_merge input:checked').map((i, el) => parseInt(el.value, 10)).get(),
			};
			$('#bld_lf_placeholders input').each((i, el) => { if (el.value) { cfg.placeholders[el.dataset.column] = el.value; } });
			SetFieldProperty('bldListfield', cfg);
			SetFieldProperty('bldListfieldSplit', $('#bld_lf_split').is(':checked') ? { form: parseInt($('#bld_lf_split_form').val(), 10) || 0, copy: $('#bld_lf_split_copy').is(':checked'), notify: $('#bld_lf_split_notify').is(':checked') } : '');
			$('#bld_lf_split_form, #bld_lf_split_copy, #bld_lf_split_notify').prop('disabled', !$('#bld_lf_split').is(':checked'));
		};
		$(document).on('change input', '#bld_lf .bld-lf-save, #bld_lf_placeholders input', () => window.bldListfieldSave());
		$(document).on('gform_load_field_settings', (event, f) => {
			if (!f || f.type !== 'list') { return; }
			const cfg = (f.bldListfield && typeof f.bldListfield === 'object') ? f.bldListfield : {};
			const split = (f.bldListfieldSplit && typeof f.bldListfieldSplit === 'object') ? f.bldListfieldSplit : null;
			const cols = columns(f);
			const rows = document.getElementById('bld_lf_rows_from');
			rows.innerHTML = '';
			option(rows, '', 'No field (rows are added by hand)');
			form.fields.forEach((x) => {
				const t = x.inputType || x.type;
				if (['number', 'select', 'radio', 'hidden', 'quantity'].includes(t) || (x.type === 'quantity')) { option(rows, String(x.id), label(x)); }
				if (x.type === 'product' && t === 'singleproduct' && !x.disableQuantity) { option(rows, x.id + '.3', label(x) + ' (quantity)'); }
			});
			rows.value = cfg.rows_from || '';
			$('#bld_lf_min').val(cfg.min || 0);
			const req = document.getElementById('bld_lf_required');
			req.innerHTML = '';
			$('#bld_lf_required_box').toggle(cols[0] !== '');
			cols.forEach((c, i) => { if (c !== '') { check(req, 'bld_lf_req_' + i, c, c, (cfg.required || []).includes(c)); } });
			$('#bld_lf_numbered').prop('checked', !!cfg.numbered);
			$('#bld_lf_row_label').val(cfg.row_label || '');
			const ph = document.getElementById('bld_lf_placeholders');
			ph.innerHTML = '';
			cols.forEach((c, i) => {
				const l = document.createElement('label'), inp = document.createElement('input');
				l.htmlFor = 'bld_lf_ph_' + i; l.textContent = c === '' ? 'Placeholder' : c;
				inp.type = 'text'; inp.id = 'bld_lf_ph_' + i; inp.dataset.column = c; inp.value = (cfg.placeholders || {})[c] || '';
				ph.appendChild(l); ph.appendChild(inp);
			});
			$('#bld_lf_add_text').val(cfg.add_text || '');
			$('#bld_lf_remove_text').val(cfg.remove_text || '');
			$('#bld_lf_auto_add').prop('checked', !!cfg.auto_add);
			const cc = document.getElementById('bld_lf_copy_column');
			cc.innerHTML = '';
			cols.forEach((c) => option(cc, c, c === '' ? label(f) : c));
			cc.value = cfg.copy_column || cols[0];
			const ct = document.getElementById('bld_lf_copy_to');
			ct.innerHTML = '';
			option(ct, '0', 'Do not copy');
			form.fields.forEach((x) => { if (['text', 'hidden', 'textarea'].includes(x.inputType || x.type)) { option(ct, String(x.id), label(x)); } });
			ct.value = String(cfg.copy_to || 0);
			const mg = document.getElementById('bld_lf_merge');
			mg.innerHTML = '';
			form.fields.forEach((x) => { if (x.type === 'list' && x.id !== f.id) { check(mg, 'bld_lf_merge_' + x.id, x.id, label(x), (cfg.merge || []).map(Number).includes(Number(x.id))); } });
			if (!mg.children.length) { mg.textContent = 'There are no other List fields on this form.'; }
			$('#bld_lf_split').prop('checked', !!split);
			const sf = document.getElementById('bld_lf_split_form');
			sf.innerHTML = '';
			option(sf, '0', 'This form');
			bldForms.forEach((x) => { if (x[0] !== Number(form.id)) { option(sf, String(x[0]), x[1]); } });
			sf.value = String(split ? (split.form || 0) : 0);
			$('#bld_lf_split_copy').prop('checked', !!(split && split.copy));
			$('#bld_lf_split_notify').prop('checked', !!(split && split.notify));
			$('#bld_lf_split_form, #bld_lf_split_copy, #bld_lf_split_notify').prop('disabled', !split);
		});
	})(jQuery);
	</script>
	<?php
}
