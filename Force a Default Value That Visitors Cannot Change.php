<?php
/**
 * Force a Default Value That Visitors Cannot Change
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Keep a field's default value even if the browser sends something else: a price code, a source,
 * a fixed choice, or a value filled from the signed-in user.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * USAGE:
 * - In the form editor, open a field's Advanced tab and tick "Always save the default value".
 *   It is offered on fields with a Default Value (one or more inputs) and on Drop Down, Radio
 *   Buttons, Checkboxes and Multi Select fields, where the default is the choices ticked as
 *   selected.
 *
 * FEATURES:
 * - Before Gravity Forms checks and saves a submission, the posted value is replaced with the
 *   default, merge tags filled in the same way as when the form is shown.
 * - The field is shown read-only: text can't be typed over, other choices can't be picked, and
 *   date pickers don't open.
 *
 * NOTES:
 * - The default wins over dynamic population (query string, shortcode field_values) for these
 *   fields, because that also comes from the browser.
 * - A field hidden by conditional logic is still not saved, as usual.
 * - The setting is stored on the field (bldForceDefault). Nothing else is stored.
 */

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_action( 'gform_field_advanced_settings', 'bld_forcedefault_setting', 10, 2 );
		add_action( 'gform_editor_js', 'bld_forcedefault_editor_js' );
		add_filter( 'gform_pre_process', 'bld_forcedefault_enforce', 1 );
		add_filter( 'gform_field_content', 'bld_forcedefault_readonly', 20, 5 );
	}
);

/**
 * The checkbox on the Advanced tab, under Default Value.
 *
 * @param mixed $position Settings position.
 * @param mixed $form_id  Form ID.
 * @return void
 */
function bld_forcedefault_setting( $position, $form_id ) {
	if ( 150 !== (int) $position ) {
		return;
	}
	?>
	<li class="bld_forcedefault_setting field_setting">
		<input type="checkbox" id="bld_forcedefault" onclick="SetFieldProperty('bldForceDefault', this.checked);">
		<label for="bld_forcedefault" class="inline">Always save the default value</label>
		<p class="description" style="margin:4px 0 0;">Visitors see the field read-only, and whatever their browser sends is replaced with the default.</p>
	</li>
	<?php
}

/**
 * Offers the setting on fields with a default value or default choices, and loads its state.
 *
 * @return void
 */
function bld_forcedefault_editor_js() {
	?>
	<script>
	(function ($) {
		if (typeof fieldSettings !== 'undefined') {
			Object.keys(fieldSettings).forEach((type) => {
				const has = fieldSettings[type];
				const choice = ['select', 'radio', 'checkbox', 'multiselect'].includes(type) && /\.choices_setting/.test(has);
				if ((choice || /\.default_(value|input_values|value_textarea)_setting/.test(has)) && !/bld_forcedefault_setting/.test(has)) {
					fieldSettings[type] += ', .bld_forcedefault_setting';
				}
			});
		}
		$(document).on('gform_load_field_settings', (event, field) => {
			$('#bld_forcedefault').prop('checked', !!(field && field.bldForceDefault));
		});
	})(jQuery);
	</script>
	<?php
}

/**
 * Whether the field is a choice field whose default is its selected choices.
 *
 * @param GF_Field $field Field.
 * @return bool
 */
function bld_forcedefault_is_choice( $field ) {
	return is_array( $field->choices ) && in_array( $field->get_input_type(), [ 'select', 'radio', 'checkbox', 'multiselect' ], true );
}

/**
 * Replaces posted values with the defaults before validation (gform_pre_process).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_forcedefault_enforce( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return $form;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- this replaces posted values; it reads none.
	foreach ( $form['fields'] as $field ) {
		if ( ! is_object( $field ) || empty( $field->bldForceDefault ) ) {
			continue;
		}
		$key = 'input_' . $field->id;
		if ( bld_forcedefault_is_choice( $field ) ) {
			$selected = [];
			foreach ( $field->choices as $i => $choice ) {
				if ( ! empty( $choice['isSelected'] ) ) {
					$selected[ $i ] = method_exists( $field, 'get_choice_option_value' ) ? (string) $field->get_choice_option_value( $choice ) : (string) rgar( $choice, 'value' );
				}
			}
			$type = $field->get_input_type();
			if ( 'checkbox' === $type ) {
				foreach ( (array) $field->inputs as $i => $input ) {
					$name = 'input_' . str_replace( '.', '_', (string) $input['id'] );
					if ( isset( $selected[ $i ] ) ) {
						$_POST[ $name ] = wp_slash( $selected[ $i ] );
					} else {
						unset( $_POST[ $name ] );
					}
				}
			} elseif ( 'multiselect' === $type ) {
				$_POST[ $key ] = wp_slash( array_values( $selected ) );
			} else {
				$_POST[ $key ] = wp_slash( (string) ( reset( $selected ) ?: '' ) );
			}
			continue;
		}
		$default = $field->get_value_default();
		if ( is_array( $default ) ) {
			foreach ( $default as $input_id => $value ) {
				$_POST[ 'input_' . str_replace( '.', '_', (string) $input_id ) ] = wp_slash( (string) $value );
			}
		} else {
			$_POST[ $key ] = wp_slash( (string) $default );
		}
	}
	// phpcs:enable
	return $form;
}

/**
 * Shows the field read-only on the form (gform_field_content).
 *
 * @param mixed $content  Field markup.
 * @param mixed $field    Field.
 * @param mixed $value    Value.
 * @param mixed $entry_id Entry ID (set when an entry is edited).
 * @param mixed $form_id  Form ID.
 * @return mixed
 */
function bld_forcedefault_readonly( $content, $field = null, $value = '', $entry_id = 0, $form_id = 0 ) {
	if ( ! is_object( $field ) || empty( $field->bldForceDefault ) || ! is_string( $content ) || $entry_id || GFCommon::is_form_editor() || GFCommon::is_entry_detail() ) {
		return $content;
	}
	return (string) preg_replace_callback(
		'/<(input|textarea|option)\b[^>]*>/i',
		static function ( $m ) {
			$tag = $m[0];
			if ( 'option' === strtolower( $m[1] ) ) {
				// Only the default choice can be picked.
				return preg_match( '/\sselected\b/i', $tag ) || preg_match( '/\sdisabled\b/i', $tag ) ? $tag : substr( $tag, 0, -1 ) . ' disabled>';
			}
			if ( ! preg_match( '/\sname=[\'"]input_/i', $tag ) || preg_match( '/\stype=[\'"]hidden[\'"]/i', $tag ) ) {
				return $tag;
			}
			if ( preg_match( '/\stype=[\'"](radio|checkbox)[\'"]/i', $tag ) ) {
				return substr( $tag, 0, -1 ) . ' onclick="return false;" aria-readonly="true">';
			}
			// Date pickers start on the datepicker class; without it the box stays plain text.
			$tag = (string) preg_replace_callback( '/\sclass=([\'"])([^\'"]*)\1/i', static fn( $c ) => ' class=' . $c[1] . trim( (string) preg_replace( '/(^|\s)(gform-)?datepicker(?=\s|$)/', ' ', $c[2] ) ) . $c[1], $tag );
			return preg_match( '/\sreadonly\b/i', $tag ) ? $tag : rtrim( substr( $tag, 0, -1 ), '/ ' ) . ' readonly aria-readonly="true">';
		},
		$content
	);
}
