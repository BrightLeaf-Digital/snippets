<?php
/**
 * Read-Only Fields in Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Show a field's value without letting visitors change it: always, only when the form arrives
 * with the field already filled in, only while another field has a certain answer, or only when
 * an entry is being edited in GravityView. The lock is kept on the server, not just in the
 * browser.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - GravityView, for the "Only when editing an entry" choice.
 *
 * USAGE:
 * - In the form editor, open a field's Advanced tab and choose "Read-only":
 *   - Always.
 *   - When it already has a value: the field is locked when the form is shown with a value in it
 *     (a default value, or a value filled in from the link or the shortcode), and stays open when
 *     it is empty.
 *   - When another field matches: pick the field ID, a test (is, is not, contains, is empty, is
 *     not empty) and a value. The field locks and unlocks as the visitor answers.
 *   - Only when editing an entry: open on the form, locked in GravityView's Edit Entry.
 *
 * FEATURES:
 * - When the form is shown, the values of the read-only fields are signed and sent with it.
 *   Whatever the browser sends back for a locked field is replaced with the signed value before
 *   Gravity Forms checks or saves anything.
 * - A submission without a valid signature, for example through the REST API, keeps the field's
 *   default value for locked fields instead. A field with no default (one filled in only from the
 *   link) has nothing to fall back to, so such a submission keeps the value it sent.
 * - In GravityView's Edit Entry, every read-only field keeps its saved value.
 * - Text boxes are read-only, other choices of a drop down cannot be picked, radio buttons and
 *   checkboxes cannot be changed, and date pickers do not open.
 *
 * NOTES:
 * - In a Gravity Flow user input step, leave the field out of the step's editable fields; Gravity
 *   Flow then shows it without letting the assignee change it.
 * - On the Gravity Forms entry screen, people who manage entries can still change every field.
 * - With "When another field matches", the field keeps the value it had when the form was shown.
 * - "Force a Default Value That Visitors Cannot Change" always saves the default; this file keeps
 *   whatever value the field showed.
 * - The settings are stored on the field (bldReadonly, bldReadonlyIfField, bldReadonlyIfOp,
 *   bldReadonlyIfValue). Nothing else is stored.
 */

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_action( 'gform_field_advanced_settings', 'bld_readonly_setting', 10, 2 );
		add_action( 'gform_editor_js', 'bld_readonly_editor_js' );
		add_filter( 'gform_field_content', 'bld_readonly_content', 20, 5 );
		add_filter( 'gform_get_form_filter', 'bld_readonly_sign', 20, 2 );
		add_action( 'gform_register_init_scripts', 'bld_readonly_init_script', 10, 1 );
		add_filter( 'gform_pre_process', 'bld_readonly_enforce', 2 );
		add_filter( 'gform_save_field_value', 'bld_readonly_keep_saved', 20, 5 );
	}
);

/**
 * The setting on the Advanced tab.
 *
 * @param mixed $position Settings position.
 * @param mixed $form_id  Form ID.
 * @return void
 */
function bld_readonly_setting( $position, $form_id ) {
	if ( 150 !== (int) $position ) {
		return;
	}
	?>
	<li class="bld_readonly_setting field_setting">
		<label for="bld_readonly_mode" class="section_label">Read-only</label>
		<select id="bld_readonly_mode" onchange="SetFieldProperty('bldReadonly', this.value); jQuery('.bld_readonly_if').toggle(this.value === 'condition');">
			<option value="">Never</option>
			<option value="always">Always</option>
			<option value="filled">When it already has a value</option>
			<option value="condition">When another field matches</option>
			<option value="edit">Only when editing an entry (GravityView)</option>
		</select>
		<div class="bld_readonly_if" style="display:none;margin-top:6px">
			<label for="bld_readonly_if_field">Field ID</label>
			<input type="text" id="bld_readonly_if_field" size="5" onchange="SetFieldProperty('bldReadonlyIfField', this.value);">
			<label for="bld_readonly_if_op" class="screen-reader-text">Test</label>
			<select id="bld_readonly_if_op" onchange="SetFieldProperty('bldReadonlyIfOp', this.value);">
				<option value="is">is</option>
				<option value="isnot">is not</option>
				<option value="contains">contains</option>
				<option value="empty">is empty</option>
				<option value="notempty">is not empty</option>
			</select>
			<label for="bld_readonly_if_value" class="screen-reader-text">Value</label>
			<input type="text" id="bld_readonly_if_value" placeholder="Value" onchange="SetFieldProperty('bldReadonlyIfValue', this.value);">
		</div>
	</li>
	<?php
}

/**
 * Offers the setting on fields that can be filled in advance, and loads its state.
 *
 * @return void
 */
function bld_readonly_editor_js() {
	?>
	<script>
	(function ($) {
		if (typeof fieldSettings !== 'undefined') {
			Object.keys(fieldSettings).forEach((type) => {
				if (/\.prepopulate_field_setting/.test(fieldSettings[type]) && !['hidden', 'fileupload', 'list'].includes(type) && !/bld_readonly_setting/.test(fieldSettings[type])) {
					fieldSettings[type] += ', .bld_readonly_setting';
				}
			});
		}
		$(document).on('gform_load_field_settings', (event, field) => {
			const mode = (field && field.bldReadonly) || '';
			$('#bld_readonly_mode').val(mode);
			$('#bld_readonly_if_field').val((field && field.bldReadonlyIfField) || '');
			$('#bld_readonly_if_op').val((field && field.bldReadonlyIfOp) || 'is');
			$('#bld_readonly_if_value').val((field && field.bldReadonlyIfValue) || '');
			$('.bld_readonly_if').toggle(mode === 'condition');
		});
	})(jQuery);
	</script>
	<?php
}

/**
 * Whether GravityView's Edit Entry is being shown or saved in this request: the entry ID it
 * edits, true when GravityView does not say which, or 0.
 *
 * @return int|bool
 */
function bld_readonly_gv_editing() {
	if ( ! function_exists( 'gravityview' ) || ! isset( gravityview()->request ) || ! method_exists( gravityview()->request, 'is_edit_entry' ) ) {
		return 0;
	}
	$edit = gravityview()->request->is_edit_entry(); // The \GV\Entry being edited, or false.
	if ( is_object( $edit ) ) {
		$id = isset( $edit->ID ) ? (int) $edit->ID : ( $edit instanceof ArrayAccess && isset( $edit['id'] ) ? (int) $edit['id'] : 0 );
		return $id ? $id : true;
	}
	return $edit ? true : 0;
}

/**
 * Whether a value is empty (a string, or every input of a multi-input value).
 *
 * @param mixed $value Value.
 * @return bool
 */
function bld_readonly_empty( $value ) {
	if ( is_array( $value ) ) {
		return ! array_filter( $value, static fn( $v ) => '' !== trim( (string) $v ) );
	}
	return '' === trim( (string) $value );
}

/** Field values signed when the form is shown, per form. */
function &bld_readonly_shown() {
	static $shown = [];
	return $shown;
}

/**
 * Makes locked fields read-only and remembers what they show (gform_field_content).
 *
 * @param mixed $content  Field markup.
 * @param mixed $field    Field.
 * @param mixed $value    Value shown.
 * @param mixed $entry_id Entry ID (set on entry screens).
 * @param mixed $form_id  Form ID.
 * @return mixed
 */
function bld_readonly_content( $content, $field = null, $value = '', $entry_id = 0, $form_id = 0 ) {
	if ( ! is_object( $field ) || empty( $field->bldReadonly ) || ! is_string( $content ) || GFCommon::is_form_editor() || GFCommon::is_entry_detail() || ( is_admin() && ! wp_doing_ajax() ) ) {
		return $content;
	}
	$mode    = (string) $field->bldReadonly;
	$editing = bld_readonly_gv_editing();
	if ( bld_readonly_empty( $value ) && is_array( $field->choices ) ) {
		$value = bld_readonly_default( $field ); // Gravity Forms marks default choices on the choices, not in the value.
	}
	$shown = &bld_readonly_shown();
	if ( ! $editing && 'edit' !== $mode ) {
		$shown[ (int) $field->formId ][ (string) $field->id ] = $value;
	}
	$lock = $editing || 'always' === $mode || ( 'filled' === $mode && ! bld_readonly_empty( $value ) );
	if ( 'condition' === $mode && ! $editing ) {
		return str_replace( '<input ', '<input data-bld-readonly-if="1" ', $content );
	}
	return $lock ? bld_readonly_markup( $content ) : $content;
}

/**
 * Adds read-only attributes to a field's inputs.
 *
 * @param string $content Field markup.
 * @return string
 */
function bld_readonly_markup( $content ) {
	return (string) preg_replace_callback(
		'/<(input|textarea|option)\b[^>]*>/i',
		static function ( $m ) {
			$tag = $m[0];
			if ( 'option' === strtolower( $m[1] ) ) {
				return preg_match( '/\sselected\b/i', $tag ) || preg_match( '/\sdisabled\b/i', $tag ) ? $tag : substr( $tag, 0, -1 ) . ' disabled>';
			}
			if ( ! preg_match( '/\sname=[\'"]input_/i', $tag ) || preg_match( '/\stype=[\'"]hidden[\'"]/i', $tag ) ) {
				return $tag;
			}
			if ( preg_match( '/\stype=[\'"](radio|checkbox)[\'"]/i', $tag ) ) {
				return substr( $tag, 0, -1 ) . ' onclick="return false;" aria-readonly="true">';
			}
			$tag = (string) preg_replace_callback( '/\sclass=([\'"])([^\'"]*)\1/i', static fn( $c ) => ' class=' . $c[1] . trim( (string) preg_replace( '/(^|\s)(gform-)?datepicker(?=\s|$)/', ' ', $c[2] ) ) . $c[1], $tag );
			return preg_match( '/\sreadonly\b/i', $tag ) ? $tag : rtrim( substr( $tag, 0, -1 ), '/ ' ) . ' readonly aria-readonly="true">';
		},
		$content
	);
}

/**
 * The signed state for a form: field ID => value shown.
 *
 * @param int   $form_id Form ID.
 * @param array $values  Values.
 * @return string
 */
function bld_readonly_token( $form_id, $values ) {
	$payload = base64_encode(
        (string) wp_json_encode(
        [
			'f' => (int) $form_id,
			'v' => $values,
		]
        )
        );
	return $payload . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
}

/**
 * Sends the signed values with the form (gform_get_form_filter).
 *
 * @param mixed $html Form markup.
 * @param mixed $form Form.
 * @return mixed
 */
function bld_readonly_sign( $html, $form ) {
	$shown = &bld_readonly_shown();
	if ( ! is_string( $html ) || ! is_array( $form ) || empty( $shown[ (int) $form['id'] ] ) ) {
		return $html;
	}
	$input = '<input type="hidden" name="bld_readonly_state" value="' . esc_attr( bld_readonly_token( (int) $form['id'], $shown[ (int) $form['id'] ] ) ) . '" />';
	unset( $shown[ (int) $form['id'] ] );
	$pos = strripos( $html, '</form>' );
	return false === $pos ? $html : substr_replace( $html, $input, $pos, 0 );
}

/**
 * Locks and unlocks "when another field matches" fields as the visitor answers
 * (gform_register_init_scripts).
 *
 * @param mixed $form Form.
 * @return void
 */
function bld_readonly_init_script( $form ) {
	if ( ! is_array( $form ) || bld_readonly_gv_editing() ) {
		return;
	}
	$rules = [];
	foreach ( (array) $form['fields'] as $field ) {
		if ( 'condition' === (string) $field->bldReadonly && '' !== (string) $field->bldReadonlyIfField ) {
			$rules[] = [ (string) $field->id, (string) $field->bldReadonlyIfField, (string) ( $field->bldReadonlyIfOp ?: 'is' ), (string) $field->bldReadonlyIfValue ];
		}
	}
	if ( ! $rules ) {
		return;
	}
	$id     = (int) $form['id'];
	$script = '(function(){const id=' . $id . ',rules=' . wp_json_encode( $rules ) . ';'
		. 'const values=(f)=>{const box=document.getElementById("field_"+id+"_"+String(f).split(".")[0]);if(!box){return[];}'
		. 'const sel=String(f).includes(".")?"[name=\'input_"+String(f).replace(".","_")+"\']":"[name^=\'input_"+f+"\']";'
		. 'return Array.from(box.querySelectorAll(sel)).filter((el)=>!["radio","checkbox"].includes(el.type)||el.checked).map((el)=>el.value);};'
		. 'const test=(vals,op,want)=>{const has=vals.some((v)=>v.trim()!=="");'
		. 'if(op==="empty"){return!has;}if(op==="notempty"){return has;}'
		. 'const low=want.toLowerCase();if(op==="contains"){return vals.some((v)=>v.toLowerCase().includes(low));}'
		. 'const eq=vals.some((v)=>v.toLowerCase()===low);return op==="isnot"?!eq:eq;};'
		. 'const apply=()=>{rules.forEach(([target,trigger,op,want])=>{const box=document.getElementById("field_"+id+"_"+target);if(!box){return;}'
		. 'const lock=test(values(trigger),op,want);box.querySelectorAll("input[data-bld-readonly-if],textarea,select").forEach((el)=>{'
		. 'if(el.type==="hidden"){return;}if(["radio","checkbox"].includes(el.type)){el.onclick=lock?()=>false:null;}'
		. 'else if(el.tagName==="SELECT"){Array.from(el.options).forEach((o)=>{o.disabled=lock&&!o.selected;});}'
		. 'else{el.readOnly=lock;}el.setAttribute("aria-readonly",lock?"true":"false");});});};'
		. 'const form=document.getElementById("gform_"+id);if(form){form.addEventListener("input",apply);form.addEventListener("change",apply);}apply();})();';
	GFFormDisplay::add_init_script( $id, 'bld_readonly', GFFormDisplay::ON_PAGE_RENDER, $script );
}

/**
 * The value a field gets when no signed value came back: its default.
 *
 * @param GF_Field $field Field.
 * @return mixed
 */
function bld_readonly_default( $field ) {
	if ( is_array( $field->choices ) && in_array( $field->get_input_type(), [ 'select', 'radio', 'checkbox', 'multiselect' ], true ) ) {
		$selected = [];
		foreach ( $field->choices as $i => $choice ) {
			if ( ! empty( $choice['isSelected'] ) ) {
				$selected[ $i ] = (string) rgar( $choice, 'value' );
			}
		}
		if ( 'checkbox' === $field->get_input_type() ) {
			$out = [];
			foreach ( (array) $field->inputs as $i => $input ) {
				$out[ (string) $input['id'] ] = $selected[ $i ] ?? '';
			}
			return $out;
		}
		return 'multiselect' === $field->get_input_type() ? array_values( $selected ) : (string) ( reset( $selected ) ?: '' );
	}
	return $field->get_value_default();
}

/**
 * Writes a value back into the submission.
 *
 * @param GF_Field $field Field.
 * @param mixed    $value Value (string, input ID => value, or list for multi-select).
 * @return void
 */
function bld_readonly_put( $field, $value ) {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- this replaces posted values; it reads none.
	if ( is_array( $value ) && is_array( $field->inputs ) && $field->inputs ) {
		foreach ( (array) $field->inputs as $input ) {
			$name = 'input_' . str_replace( '.', '_', (string) $input['id'] );
			$v    = (string) ( $value[ (string) $input['id'] ] ?? '' );
			if ( '' === $v && 'checkbox' === $field->get_input_type() ) {
				unset( $_POST[ $name ] );
			} else {
				$_POST[ $name ] = wp_slash( $v );
			}
		}
	} elseif ( is_array( $value ) ) {
		$_POST[ 'input_' . $field->id ] = wp_slash( array_values( array_map( 'strval', $value ) ) );
	} else {
		$_POST[ 'input_' . $field->id ] = wp_slash( (string) $value );
	}
	// phpcs:enable
}

/**
 * Whether a "when another field matches" rule holds for the submitted values.
 *
 * @param GF_Field $field Locked field.
 * @return bool
 */
function bld_readonly_rule_holds( $field ) {
	$trigger = (string) $field->bldReadonlyIfField;
	$values  = [];
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- reading the submission being checked.
	foreach ( (array) $_POST as $name => $value ) {
		$base = 'input_' . str_replace( '.', '_', $trigger );
		if ( $name === $base || ( ! str_contains( $trigger, '.' ) && str_starts_with( (string) $name, $base . '_' ) ) ) {
			$values = array_merge( $values, array_map( 'strval', (array) wp_unslash( $value ) ) );
		}
	}
	// phpcs:enable
	$has  = (bool) array_filter( $values, static fn( $v ) => '' !== trim( $v ) );
	$op   = (string) ( $field->bldReadonlyIfOp ?: 'is' );
	$want = strtolower( (string) $field->bldReadonlyIfValue );
	if ( 'empty' === $op || 'notempty' === $op ) {
		return 'empty' === $op ? ! $has : $has;
	}
	if ( 'contains' === $op ) {
		return (bool) array_filter( $values, static fn( $v ) => '' !== $want && str_contains( strtolower( $v ), $want ) );
	}
	$eq = in_array( $want, array_map( 'strtolower', $values ), true );
	return 'isnot' === $op ? ! $eq : $eq;
}

/**
 * Puts back the values locked fields showed, before Gravity Forms checks the submission
 * (gform_pre_process 2).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_readonly_enforce( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) || bld_readonly_gv_editing() ) {
		return $form;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the value is checked with its HMAC below.
	$token = isset( $_POST['bld_readonly_state'] ) ? (string) wp_unslash( $_POST['bld_readonly_state'] ) : '';
	$state = null;
	$parts = explode( '.', $token );
	if ( 2 === count( $parts ) && hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) {
		$data  = json_decode( (string) base64_decode( $parts[0], true ), true );
		$state = is_array( $data ) && (int) ( $data['f'] ?? 0 ) === (int) $form['id'] ? (array) ( $data['v'] ?? [] ) : null;
	}
	foreach ( $form['fields'] as $field ) {
		$mode = is_object( $field ) ? (string) $field->bldReadonly : '';
		if ( ! in_array( $mode, [ 'always', 'filled', 'condition' ], true ) ) {
			continue;
		}
		$has_signed = null !== $state && array_key_exists( (string) $field->id, $state );
		$value      = $has_signed ? $state[ (string) $field->id ] : bld_readonly_default( $field );
		if ( 'filled' === $mode && bld_readonly_empty( $value ) ) {
			continue; // Shown empty, so the visitor fills it in.
		}
		if ( 'condition' === $mode && ! bld_readonly_rule_holds( $field ) ) {
			continue;
		}
		if ( ! $has_signed && bld_readonly_empty( $value ) && 'always' !== $mode ) {
			continue; // No signed value and no default to keep.
		}
		bld_readonly_put( $field, $value );
	}
	return $form;
}

/**
 * Keeps the saved value of read-only fields when GravityView's Edit Entry saves (gform_save_field_value).
 *
 * @param mixed $value    Value being saved.
 * @param mixed $entry    Entry.
 * @param mixed $field    Field.
 * @param mixed $form     Form.
 * @param mixed $input_id Input ID.
 * @return mixed
 */
function bld_readonly_keep_saved( $value, $entry, $field, $form, $input_id = '' ) {
	static $saved = [];
	$editing      = is_object( $field ) && ! empty( $field->bldReadonly ) ? bld_readonly_gv_editing() : 0;
	if ( ! $editing || ! is_array( $entry ) || empty( $entry['id'] ) || ( true !== $editing && (int) $entry['id'] !== $editing ) ) {
		return $value; // Only the entry GravityView is editing.
	}
	$id = (int) $entry['id'];
	if ( ! isset( $saved[ $id ] ) ) {
		$stored       = GFAPI::get_entry( $id );
		$saved[ $id ] = is_wp_error( $stored ) ? [] : $stored;
	}
	$key = '' !== (string) $input_id ? (string) $input_id : (string) $field->id;
	return array_key_exists( $key, $saved[ $id ] ) ? $saved[ $id ][ $key ] : $value;
}
