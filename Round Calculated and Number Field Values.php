<?php
/**
 * Round Calculated and Number Field Values
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Round a Number field (typed or calculated) or a calculated product price up, down or to the
 * nearest step such as 5 or 0.25, and keep it between a minimum and a maximum.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - None in this file. Each field gets a "Rounding" setting in the form editor, on the
 *   Advanced tab of Number fields and calculated product fields.
 *
 * USAGE:
 * - Open the field, choose Up, Down or Nearest, enter the step (for example 5), and optionally a
 *   minimum and a maximum. Leave the step empty to only keep the value in range.
 * - A calculated total of 23.40 with "Up" and step 5 becomes 25. A typed 7 with maximum 5
 *   becomes 5.
 *
 * FEATURES:
 * - The visitor sees the rounded value as soon as the calculation runs or they leave the field.
 * - The server applies the same rule when the entry is saved, so the stored value is rounded
 *   even if the browser sends something else.
 * - Works with the field's Number Format (decimal dot, decimal comma, currency).
 * - Rounding happens before Gravity Forms applies the field's own decimal places setting.
 *
 * FILTERS:
 * - `bld_round_value` ( float $value, array $rule, GF_Field $field ): the value after rounding
 *   and clamping, before it is saved or shown.
 *
 * NOTES:
 * - The rule is stored on the field as `bldRound`, so it is exported and imported with the form.
 * - Steps must be greater than zero. A minimum above the maximum is ignored.
 */

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_action( 'gform_field_advanced_settings', 'bld_round_setting_markup', 10, 2 );
		add_action( 'gform_editor_js', 'bld_round_editor_js' );
		add_filter( 'gform_calculation_result', 'bld_round_calculation_result', 10, 5 );
		add_filter( 'gform_save_field_value', 'bld_round_save_value', 10, 5 );
		add_action( 'gform_register_init_scripts', 'bld_round_init_script', 10, 1 );
	},
	5
);

/**
 * The field's rounding rule, cleaned, or null when the field has none.
 *
 * @param mixed $field Field object.
 * @return array|null [ mode, step, min, max ]
 */
function bld_round_rule( $field ) {
	if ( ! is_object( $field ) || empty( $field->bldRound ) || ! is_array( $field->bldRound ) ) {
		return null;
	}
	$raw  = $field->bldRound;
	$mode = in_array( rgar( $raw, 'mode' ), [ 'up', 'down', 'nearest' ], true ) ? $raw['mode'] : 'none';
	$step = is_numeric( rgar( $raw, 'step' ) ) && (float) $raw['step'] > 0 ? (float) $raw['step'] : 0.0;
	$min  = is_numeric( rgar( $raw, 'min' ) ) ? (float) $raw['min'] : null;
	$max  = is_numeric( rgar( $raw, 'max' ) ) ? (float) $raw['max'] : null;
	if ( null !== $min && null !== $max && $min > $max ) {
		$min = null;
		$max = null;
	}
	if ( ( 'none' === $mode || 0.0 === $step ) && null === $min && null === $max ) {
		return null;
	}
	return [
		'mode' => 0.0 === $step ? 'none' : $mode,
		'step' => $step,
		'min'  => $min,
		'max'  => $max,
	];
}

/**
 * Rounds and clamps one number by a rule. Mirrored exactly by the browser script.
 *
 * @param float $value Number.
 * @param array $rule  Rule from bld_round_rule().
 * @return float
 */
function bld_round_apply( $value, $rule ) {
	$value = (float) $value;
	$step  = $rule['step'];
	if ( 'none' !== $rule['mode'] && $step > 0 ) {
		// Snap tiny float noise first so 0.1 + 0.2 counts as 0.3 when it is a whole number of steps.
		$ratio = round( $value / $step, 9 );
		if ( 'up' === $rule['mode'] ) {
			$ratio = ceil( $ratio );
		} elseif ( 'down' === $rule['mode'] ) {
			$ratio = floor( $ratio );
		} else {
			$ratio = round( $ratio );
		}
		$value = round( $ratio * $step, 10 );
	}
	if ( null !== $rule['min'] && $value < $rule['min'] ) {
		$value = $rule['min'];
	}
	if ( null !== $rule['max'] && $value > $rule['max'] ) {
		$value = $rule['max'];
	}
	return $value;
}

/**
 * Rounds a server-side calculation result before Gravity Forms stores it.
 *
 * @param mixed  $result  Calculation result (filter value).
 * @param string $formula Formula.
 * @param mixed  $field   Field.
 * @param array  $form    Form.
 * @param array  $entry   Entry.
 * @return mixed
 */
function bld_round_calculation_result( $result, $formula, $field, $form, $entry ) {
	$rule = bld_round_rule( $field );
	if ( ! $rule || ! is_numeric( $result ) ) {
		return $result;
	}
	return apply_filters( 'bld_round_value', bld_round_apply( $result, $rule ), $rule, $field );
}

/**
 * Rounds a typed Number field value as the entry is saved.
 *
 * @param mixed  $value    Value being saved (filter value).
 * @param array  $entry    Entry.
 * @param mixed  $field    Field.
 * @param array  $form     Form.
 * @param string $input_id Input ID.
 * @return mixed
 */
function bld_round_save_value( $value, $entry, $field, $form, $input_id ) {
	if ( ! is_object( $field ) || 'number' !== $field->get_input_type() || $field->has_calculation() ) {
		return $value;
	}
	$rule = bld_round_rule( $field );
	if ( ! $rule || '' === $value || null === $value || ! is_numeric( $value ) ) {
		return $value;
	}
	$rounded = (float) apply_filters( 'bld_round_value', bld_round_apply( $value, $rule ), $rule, $field );
	// Gravity Forms stores numbers with a dot; keep that format and drop a trailing ".0".
	return rtrim( rtrim( number_format( $rounded, 10, '.', '' ), '0' ), '.' );
}

/**
 * Prints the setting in the form editor.
 *
 * @param int $position Settings position.
 * @param int $form_id  Form ID.
 * @return void
 */
function bld_round_setting_markup( $position, $form_id ) {
	if ( 50 !== (int) $position ) {
		return;
	}
	?>
	<li class="bld_round_setting field_setting">
		<fieldset>
			<legend class="section_label">Rounding</legend>
			<label for="bld_round_mode">Round</label>
			<select id="bld_round_mode" onchange="bldRoundSave();">
				<option value="none">Do not round</option>
				<option value="up">Up</option>
				<option value="down">Down</option>
				<option value="nearest">To the nearest</option>
			</select>
			<label for="bld_round_step">Step (for example 5 or 0.25)</label>
			<input type="text" id="bld_round_step" size="8" onchange="bldRoundSave();">
			<label for="bld_round_min">Minimum</label>
			<input type="text" id="bld_round_min" size="8" onchange="bldRoundSave();">
			<label for="bld_round_max">Maximum</label>
			<input type="text" id="bld_round_max" size="8" onchange="bldRoundSave();">
		</fieldset>
	</li>
	<?php
}

/**
 * Wires the setting into the editor.
 *
 * @return void
 */
function bld_round_editor_js() {
	?>
	<script>
	(function ($) {
		['number', 'calculation'].forEach((type) => {
			if (typeof fieldSettings !== 'undefined' && typeof fieldSettings[type] === 'string') {
				fieldSettings[type] += ', .bld_round_setting';
			}
		});
		window.bldRoundSave = function () {
			const clean = (id) => {
				const raw = String($('#' + id).val() || '').trim().replace(',', '.');
				return raw !== '' && !isNaN(Number(raw)) ? raw : '';
			};
			SetFieldProperty('bldRound', {
				mode: $('#bld_round_mode').val() || 'none',
				step: clean('bld_round_step'),
				min: clean('bld_round_min'),
				max: clean('bld_round_max'),
			});
		};
		$(document).on('gform_load_field_settings', (event, field) => {
			const rule = field && field.bldRound ? field.bldRound : {};
			$('#bld_round_mode').val(rule.mode || 'none');
			$('#bld_round_step').val(rule.step || '');
			$('#bld_round_min').val(rule.min || '');
			$('#bld_round_max').val(rule.max || '');
		});
	})(jQuery);
	</script>
	<?php
}

/**
 * Adds the browser side of the rules for a form that uses them.
 *
 * @param array $form Form.
 * @return void
 */
function bld_round_init_script( $form ) {
	$rules = [];
	foreach ( (array) rgar( $form, 'fields' ) as $field ) {
		$rule = bld_round_rule( $field );
		if ( $rule ) {
			$rules[ (int) $field->id ] = [
				'rule'   => $rule,
				'calc'   => $field->has_calculation(),
				'format' => (string) $field->numberFormat,
			];
		}
	}
	if ( ! $rules || ! class_exists( 'GFFormDisplay' ) ) {
		return;
	}
	$form_id = (int) $form['id'];
	$script  = '(function(){const formId=' . $form_id . ';const rules=' . wp_json_encode( $rules, JSON_HEX_TAG | JSON_HEX_AMP ) . ';' . <<<'JS'
const apply = (value, rule) => {
	let v = Number(value);
	if (!isFinite(v)) { return value; }
	if (rule.mode !== 'none' && rule.step > 0) {
		let ratio = Number((v / rule.step).toFixed(9));
		ratio = rule.mode === 'up' ? Math.ceil(ratio) : (rule.mode === 'down' ? Math.floor(ratio) : Math.round(ratio));
		v = Number((ratio * rule.step).toFixed(10));
	}
	if (rule.min !== null && v < rule.min) { v = rule.min; }
	if (rule.max !== null && v > rule.max) { v = rule.max; }
	return v;
};
if (!window.bldRoundCalcHooked) {
	window.bldRoundCalcHooked = {};
}
if (!window.bldRoundCalcHooked[formId]) {
	window.bldRoundCalcHooked[formId] = true;
	gform.addFilter('gform_calculation_result', (result, formulaField, fid) => {
		const entry = Number(fid) === formId ? rules[formulaField.field_id] : null;
		return entry ? apply(result, entry.rule) : result;
	});
}
Object.keys(rules).forEach((id) => {
	const entry = rules[id];
	if (entry.calc) { return; }
	const input = document.getElementById('input_' + formId + '_' + id);
	if (!input || input.dataset.bldRound) { return; }
	input.dataset.bldRound = '1';
	input.addEventListener('change', () => {
		if (input.value === '') { return; }
		const comma = entry.format === 'decimal_comma';
		const raw = window.gformCleanNumber ? gformCleanNumber(input.value, '', '', comma ? ',' : '.') : Number(input.value);
		if (raw === false || !isFinite(raw)) { return; }
		const out = apply(raw, entry.rule);
		const shown = comma ? String(out).replace('.', ',') : String(out);
		if (shown !== input.value) {
			input.value = shown;
			input.dispatchEvent(new Event('change', { bubbles: true }));
		}
	});
});
})();
JS;
	GFFormDisplay::add_init_script( $form_id, 'bld_round', GFFormDisplay::ON_PAGE_RENDER, $script );
}
