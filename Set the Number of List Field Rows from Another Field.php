<?php
/**
 * Set the Number of List Field Rows from Another Field
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Make a List field show as many rows as another field says, for example one row per guest when
 * a Number field asks "How many guests?".
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_LISTFIELDLITE_1_FIELDS`: List fields keyed "form ID.field ID", each mapped to the field
 *   that holds the number of rows, for example `[ '3.5' => '4' ]`. For a product's quantity use
 *   its input ID, such as '4.3'.
 * - `BLD_LISTFIELDLITE_1_MAX_ROWS`: most rows a List field gets when it has no maximum of its own.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and survive
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Add a Number field (or a Drop Down or Radio Buttons field with numbers as values) and a List
 *   field to the form, then map them here.
 *
 * FEATURES:
 * - Rows are added or removed as soon as the number changes. Removed rows lose what was typed in
 *   them, so rows are always taken from the end.
 * - The List field's add and remove buttons are hidden, because the number decides the rows.
 * - On submit the server refuses more filled rows than the number, so an entry never has extra
 *   rows even when the page's script did not run.
 * - The List field's own "Maximum Rows" setting still applies.
 * - While the number is empty, or its field is hidden by conditional logic, the rows are left as
 *   they are. A number of 0 leaves one empty row on screen and saves no rows.
 *
 * NOTES:
 * - Part of "List Field Toolkit for Gravity Forms". It stands down while that suite runs its
 *   "rows_from_field" module, where the same rule is a List field setting in the form editor.
 */

// === BEGIN CONFIG ===
/**
 * List fields and the field that sets their rows.
 *
 * @config array "Form ID.list field ID" mapped to the ID of the field that holds the number of rows
 */
const BLD_LISTFIELDLITE_1_FIELDS = [];

/**
 * Upper limit on rows.
 *
 * @config int Most rows a List field gets when it has no Maximum Rows setting
 */
const BLD_LISTFIELDLITE_1_MAX_ROWS = 50;
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_LISTFIELD_ACTIVE' ) && function_exists( 'bld_listfield_module_enabled' ) && bld_listfield_module_enabled( 'rows_from_field' ) ) {
			return;
		}
		add_filter( 'gform_field_validation', 'bld_listfieldlite_1_validate', 10, 4 );
		add_action( 'gform_register_init_scripts', 'bld_listfieldlite_1_script', 10, 1 );
	},
	1
);

/**
 * The rules for one form: list field ID => [ source input ID, row cap, columns ].
 *
 * @param mixed $form Form.
 * @return array
 */
function bld_listfieldlite_1_rules( $form ) {
	$rules = [];
	if ( ! is_array( $form ) || empty( $form['id'] ) ) {
		return $rules;
	}
	foreach ( (array) BLD_LISTFIELDLITE_1_FIELDS as $key => $source ) {
		$parts = explode( '.', (string) $key );
		$field = 2 === count( $parts ) && (int) $parts[0] === (int) $form['id'] ? GFAPI::get_field( $form, (int) $parts[1] ) : null;
		if ( ! $field || 'list' !== $field->get_input_type() || ! preg_match( '/^\d+(\.\d+)?$/', (string) $source ) ) {
			continue;
		}
		$cap                       = (int) $field->maxRows > 0 ? (int) $field->maxRows : max( 1, (int) BLD_LISTFIELDLITE_1_MAX_ROWS );
		$rules[ (int) $field->id ] = [ (string) $source, $cap, $field->enableColumns && is_array( $field->choices ) ? max( 1, count( $field->choices ) ) : 1 ];
	}
	return $rules;
}

/**
 * Reads a whole number of rows from a submitted value: the first run of digits, 0 or more.
 *
 * @param mixed $value Submitted value.
 * @return int|null Null when there is no number.
 */
function bld_listfieldlite_1_number( $value ) {
	return is_scalar( $value ) && preg_match( '/-?\d+/', (string) $value, $m ) ? max( 0, (int) $m[0] ) : null;
}

/**
 * Refuses more filled rows than the number allows, naming the field that holds the number.
 *
 * @param mixed $result Validation result (filter value).
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_listfieldlite_1_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) || 'list' !== $field->get_input_type() ) {
		return $result;
	}
	$rule   = bld_listfieldlite_1_rules( $form )[ (int) $field->id ] ?? null;
	$source = $rule ? GFAPI::get_field( $form, (int) $rule[0] ) : null;
	$rows   = $rule ? bld_listfieldlite_1_number( rgpost( 'input_' . str_replace( '.', '_', $rule[0] ) ) ) : null;
	$cells  = rgpost( 'input_' . $field->id );
	if ( null === $rows || ! $source || ! is_array( $cells ) || GFFormsModel::is_field_hidden( $form, $source, [] ) ) {
		return $result;
	}
	$filled  = count( array_filter( array_chunk( array_values( $cells ), $rule[2] ), static fn( $row ) => '' !== trim( implode( '', array_map( 'strval', $row ) ) ) ) );
	$allowed = min( $rows, $rule[1] );
	if ( $filled > $allowed ) {
		$result['is_valid'] = false;
		$result['message']  = sprintf( 'Please fill in no more than %d %s, the number in %s.', $allowed, 1 === $allowed ? 'row' : 'rows', esc_html( GFCommon::get_label( $source ) ) );
	}
	return $result;
}

/**
 * Adds the browser side for forms with a rule.
 *
 * @param mixed $form Form.
 * @return void
 */
function bld_listfieldlite_1_script( $form ) {
	$rules = bld_listfieldlite_1_rules( $form );
	if ( ! $rules ) {
		return;
	}
	$css = [];
	foreach ( array_keys( $rules ) as $list_id ) {
		$css[] = '#field_' . (int) $form['id'] . '_' . $list_id . ' :is(.gfield_list_icons,.gfield_header_item--icons){display:none}';
	}
	$script = 'window.bldListRows=window.bldListRows||{};(function(formId,rules,css){'
		. 'if(!document.getElementById("bld-listrows-css-"+formId)){const s=document.createElement("style");s.id="bld-listrows-css-"+formId;s.textContent=css;document.head.appendChild(s);}'
		. 'const form=()=>document.getElementById("gform_"+formId);'
		. 'const count=(f,name)=>{let v="",c=null;f.querySelectorAll("[name=\""+name+"\"]").forEach((el)=>{if(!/^(radio|checkbox)$/.test(el.type)||el.checked){v=el.value;c=el;}});'
		. 'if(!c)return null;const box=c.closest(".gfield");if(box&&box.getAttribute("data-conditional-logic")==="hidden")return null;const m=String(v).match(/-?\d+/);return m?Math.max(0,parseInt(m[0],10)):null;};'
		. 'const sync=()=>{const f=form();if(!f)return;Object.keys(rules).forEach((id)=>{const r=rules[id],n=count(f,"input_"+r[0]);const box=f.querySelector("#field_"+formId+"_"+id+" .gfield_list_container");'
		. 'if(n===null||!box)return;const want=Math.min(n,r[1]),max=r[1];let groups=box.querySelectorAll(".gfield_list_group");'
		. 'while(groups.length<Math.max(1,want)){const add=groups[groups.length-1].querySelector(".add_list_item");if(!add||add.classList.contains("gfield_icon_disabled"))break;gformAddListItem(add,max);groups=box.querySelectorAll(".gfield_list_group");}'
		. 'while(groups.length>Math.max(1,want)){const del=groups[groups.length-1].querySelector(".delete_list_item");if(!del)break;gformDeleteListItem(del,max);groups=box.querySelectorAll(".gfield_list_group");}'
		. 'if(want===0){groups[0].querySelectorAll("input,select,textarea").forEach((el)=>{if(/^(radio|checkbox)$/.test(el.type)){el.checked=false;}else{el.value="";}});}});};'
		. 'if(!window.bldListRows[formId]){window.bldListRows[formId]=sync;const names=Object.values(rules).map((r)=>"input_"+r[0]);'
		// jQuery listener: calculated fields announce new results with jQuery's trigger, which native listeners miss.
		. 'jQuery(document).on("input change","#gform_"+formId+" :input",(e)=>{if(names.includes(e.target.name)){window.bldListRows[formId]();}});'
		. 'jQuery(document).on("gform_post_conditional_logic",(e,id)=>{if(parseInt(id,10)===formId){window.bldListRows[formId]();}});}'
		. 'sync();})(' . (int) $form['id'] . ',' . wp_json_encode( $rules ) . ',' . wp_json_encode( implode( '', $css ) ) . ');';
	GFFormDisplay::add_init_script( $form['id'], 'bld_listfieldlite_1', GFFormDisplay::ON_PAGE_RENDER, $script );
}
