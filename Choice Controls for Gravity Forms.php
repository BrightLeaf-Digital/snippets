<?php
/**
 * Choice Controls for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Give dropdown, radio, checkbox, multi-select and Likert survey fields the controls people keep
 * asking for: no duplicate picks across fields, a "None of the above" choice, Select all and
 * check all by default, a minimum and maximum number of picks, option groups, choices taken from
 * a List field, a randomised order, unselected choices in entries, and one pick per survey column.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Forms Survey Add-On, for "one choice per column" on Likert fields.
 *
 * CONFIGURATION:
 * - `BLD_CHOICES_MODULES`: which modules run. Every module is on by default; set one to false
 *   to switch it off on this site.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Open a choice field in the form editor, then Advanced > "Choice controls". Each setting is
 *   saved on the field, so it exports with the form.
 * - No duplicates: give two or more fields the same group name ("seats"). A choice picked in one
 *   is disabled in the others, and the server refuses a submission that picks it twice.
 * - None of the above: enter the value of the choice that excludes all others (checkboxes and
 *   multi-selects).
 * - Select all: adds a "Select all" checkbox above a multi-select (checkbox fields have their own
 *   Gravity Forms setting). "Check all by default" ticks every choice when the form first shows.
 * - Minimum and maximum: how many choices must and may be picked (checkboxes and multi-selects).
 *   The minimum applies when the field is required or anything is picked.
 * - Option groups: a choice whose label starts with "## " becomes a heading: an optgroup in
 *   dropdowns, a heading line in radio and checkbox lists. Headings can never be submitted.
 * - Choices from a List field: enter the List field's ID (on an earlier page) and, for a list
 *   with columns, the column label. Each filled row becomes a choice.
 * - Randomise: shuffles the choices once per visitor; the order stays the same on every page and
 *   after a failed submit. "Keep last" pins that many choices at the end (for "Other").
 * - Show unselected choices: entry detail and {all_fields} list every choice of a checkbox
 *   field, ticked or not.
 * - One choice per column: in a Likert field with several rows, a column picked in one row is
 *   disabled in the other rows.
 *
 * FEATURES:
 * - Modules: no_duplicates, none_above, select_all, min_max, groups, list_choices, randomise,
 *   unselected, survey_columns.
 * - Every rule shown in the browser is enforced again on the server; fields hidden by
 *   conditional logic are skipped.
 * - One small script per page, started by Gravity Forms on every render (AJAX forms and page
 *   changes included). It uses the native inputs, so keyboards and screen readers work as
 *   usual, and announces changes it makes for you through the page's live region.
 *
 * FILTERS:
 * Change a field's controls before they are used:
 *
 *     add_filter( 'bld_choices_controls', function ( $controls, $field, $form ) {
 *         return $controls;
 *     }, 10, 3 );
 *
 * NOTES:
 * - The lite singles "Add a None of the Above Option to Gravity Forms Checkboxes", "Add a Select
 *   All Option to Gravity Forms Checkbox Fields", "Require a Minimum and Maximum Number of Checked
 *   Boxes" and "Prevent the Same Choice Being Picked in Two Dropdowns" stand down while this suite
 *   runs the same module. An admin notice names any field they configure that has no matching
 *   setting here.
 * - Replaces the library snippet "Prevent selected fields on child form having the same value"
 *   outside Nested Forms.
 * - Randomise and option groups do not mix: a field with headings keeps its order.
 * - The settings are field properties in the form; the suite keeps no option of its own.
 */

// === BEGIN CONFIG ===
/**
 * Modules.
 *
 * @config array Module slug mapped to true (on) or false (off)
 */
const BLD_CHOICES_MODULES = [
	'no_duplicates'  => true,
	'none_above'     => true,
	'select_all'     => true,
	'min_max'        => true,
	'groups'         => true,
	'list_choices'   => true,
	'randomise'      => true,
	'unselected'     => true,
	'survey_columns' => true,
];
// === END CONFIG ===

if ( ! defined( 'BLD_CHOICES_ACTIVE' ) ) {
	define( 'BLD_CHOICES_ACTIVE', true );
}

/**
 * Whether the suite runs a module. Lite singles stand down when it does.
 *
 * @param string $slug Module slug.
 * @return bool
 */
function bld_choices_module_enabled( $slug ) {
	$modules = (array) BLD_CHOICES_MODULES;
	return ! array_key_exists( (string) $slug, $modules ) || ! empty( $modules[ (string) $slug ] );
}

/**
 * Field controls, validation and rendering.
 */
final class BLD_Choices {

	const CHOICE_TYPES = [ 'select', 'multiselect', 'radio', 'checkbox' ];

	/** @var string[] Seed per form for this request. */
	private static $seeds = [];

	/**
	 * Wires the hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( ! class_exists( 'GFAPI' ) || ! class_exists( 'GFCommon' ) ) {
			error_log( '[bld-choices] Gravity Forms is not active; Choice Controls are idle.' );
			return;
		}
		add_filter( 'gform_pre_render', [ __CLASS__, 'prepare' ], 20, 1 );
		add_filter( 'gform_pre_validation', [ __CLASS__, 'prepare_choices' ], 20, 1 );
		add_filter( 'gform_pre_submission_filter', [ __CLASS__, 'prepare_choices' ], 20, 1 );
		add_filter( 'gform_field_choice_markup_pre_render', [ __CLASS__, 'choice_markup' ], 10, 4 );
		add_filter( 'gform_field_validation', [ __CLASS__, 'validate' ], 10, 4 );
		add_filter( 'gform_form_tag', [ __CLASS__, 'form_tag' ], 10, 2 );
		add_action( 'gform_register_init_scripts', [ __CLASS__, 'init_script' ], 10, 1 );
		if ( bld_choices_module_enabled( 'unselected' ) ) {
			add_filter( 'gform_entry_field_value', [ __CLASS__, 'entry_value' ], 10, 4 );
			add_filter( 'gform_merge_tag_filter', [ __CLASS__, 'all_fields_value' ], 10, 6 );
		}
		if ( is_admin() ) {
			add_action( 'gform_field_advanced_settings', [ 'BLD_Choices_Editor', 'settings' ], 10, 2 );
			add_action( 'gform_editor_js', [ 'BLD_Choices_Editor', 'editor_js' ], 10, 0 );
			add_action( 'admin_notices', [ 'BLD_Choices_Editor', 'lite_notices' ], 10, 0 );
		}
	}

	/**
	 * A field's controls, with modules that are off left out.
	 *
	 * @param GF_Field   $field Field.
	 * @param array|null $form  Form.
	 * @return array
	 */
	public static function controls( $field, $form = null ) {
		$type     = self::type( $field );
		$multi    = in_array( $type, [ 'checkbox', 'multiselect' ], true );
		$controls = [
			'unique'     => '',
			'none'       => '',
			'select_all' => false,
			'check_all'  => false,
			'min'        => 0,
			'max'        => 0,
			'groups'     => false,
			'list_field' => 0,
			'list_col'   => '',
			'random'     => false,
			'pin'        => 0,
			'unselected' => false,
			'columns'    => false,
		];
		if ( in_array( $type, self::CHOICE_TYPES, true ) ) {
			$controls['unique']     = bld_choices_module_enabled( 'no_duplicates' ) ? sanitize_key( (string) $field->bldChoicesUnique ) : '';
			$controls['none']       = bld_choices_module_enabled( 'none_above' ) && $multi ? (string) $field->bldChoicesNone : '';
			$controls['select_all'] = bld_choices_module_enabled( 'select_all' ) && 'multiselect' === $type && ! empty( $field->bldChoicesSelectAll );
			$controls['check_all']  = bld_choices_module_enabled( 'select_all' ) && $multi && ! empty( $field->bldChoicesCheckAll );
			$controls['min']        = bld_choices_module_enabled( 'min_max' ) && $multi ? absint( $field->bldChoicesMin ) : 0;
			$controls['max']        = bld_choices_module_enabled( 'min_max' ) && $multi ? absint( $field->bldChoicesMax ) : 0;
			$controls['groups']     = bld_choices_module_enabled( 'groups' ) && ! empty( $field->bldChoicesGroups );
			$controls['list_field'] = bld_choices_module_enabled( 'list_choices' ) ? absint( $field->bldChoicesListField ) : 0;
			$controls['list_col']   = (string) $field->bldChoicesListColumn;
			$controls['random']     = bld_choices_module_enabled( 'randomise' ) && ! empty( $field->bldChoicesRandom ) && empty( $controls['groups'] );
			$controls['pin']        = absint( $field->bldChoicesPin );
			$controls['unselected'] = bld_choices_module_enabled( 'unselected' ) && 'checkbox' === $type && ! empty( $field->bldChoicesShowUnselected );
		}
		if ( 'likert' === $type ) {
			$controls['columns'] = bld_choices_module_enabled( 'survey_columns' ) && ! empty( $field->bldChoicesColumns ) && ! empty( $field->gsurveyLikertEnableMultipleRows );
		}
		$controls = apply_filters( 'bld_choices_controls', $controls, $field, $form );
		return is_array( $controls ) ? $controls : [];
	}

	/**
	 * Field type as the controls see it (product and option fields by their input type).
	 *
	 * @param GF_Field $field Field.
	 * @return string
	 */
	public static function type( $field ) {
		return in_array( $field->type, [ 'product', 'option', 'survey', 'poll', 'quiz' ], true ) ? (string) $field->get_input_type() : (string) $field->type;
	}

	/**
	 * Whether a field's values carry a "|price" suffix.
	 *
	 * @param GF_Field $field Field.
	 * @return bool
	 */
	public static function priced( $field ) {
		return in_array( $field->type, [ 'product', 'option' ], true );
	}

	/**
	 * A value without its "|price" suffix.
	 *
	 * @param GF_Field $field Field.
	 * @param string   $value Value.
	 * @return string
	 */
	public static function plain( $field, $value ) {
		$value = (string) $value;
		$pipe  = strrpos( $value, '|' );
		return self::priced( $field ) && false !== $pipe ? substr( $value, 0, $pipe ) : $value;
	}

	/**
	 * Whether a choice is a group heading.
	 *
	 * @param array $choice Choice.
	 * @return bool
	 */
	public static function is_heading( $choice ) {
		return 0 === strpos( ltrim( (string) rgar( $choice, 'text' ) ), '## ' );
	}

	/**
	 * Values a field was submitted with, from the request, without "|price".
	 *
	 * @param GF_Field $field Field.
	 * @return string[]
	 */
	public static function posted( $field ) {
		$values = [];
		if ( is_array( $field->inputs ) && $field->inputs && in_array( self::type( $field ), [ 'checkbox', 'likert' ], true ) ) {
			foreach ( $field->inputs as $input ) {
				$values[] = rgpost( 'input_' . str_replace( '.', '_', (string) $input['id'] ) );
			}
		} else {
			$values = (array) rgpost( 'input_' . $field->id );
		}
		$out = [];
		foreach ( $values as $value ) {
			if ( is_scalar( $value ) && '' !== (string) $value ) {
				$out[] = self::plain( $field, wp_unslash( (string) $value ) );
			}
		}
		return $out;
	}

	/**
	 * Fields of a form that use any control, with their controls.
	 *
	 * @param array $form Form.
	 * @return array[] Field ID => [ 'field' => GF_Field, 'controls' => array ].
	 */
	public static function fields( $form ) {
		$out = [];
		foreach ( (array) rgar( $form, 'fields' ) as $field ) {
			if ( ! is_object( $field ) ) {
				continue;
			}
			$controls = self::controls( $field, $form );
			$defaults = [ '', false, 0 ];
			foreach ( $controls as $key => $value ) {
				if ( 'list_col' !== $key && 'pin' !== $key && ! in_array( $value, $defaults, true ) ) {
					$out[ (int) $field->id ] = [ 'field' => $field, 'controls' => $controls ];
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Before display: List-field choices, check all by default.
	 *
	 * @param array $form Form (filter value).
	 * @return array
	 */
	public static function prepare( $form ) {
		$form      = self::prepare_choices( $form );
		$submitted = (int) rgpost( 'gform_submit' ) === (int) rgar( $form, 'id' );
		foreach ( self::fields( $form ) as $item ) {
			if ( $item['controls']['check_all'] && ! $submitted && is_array( $item['field']->choices ) ) {
				$choices = $item['field']->choices;
				foreach ( $choices as $i => $choice ) {
					$excluded                    = self::is_heading( $choice ) || ( '' !== $item['controls']['none'] && self::plain( $item['field'], rgar( $choice, 'value' ) ) === $item['controls']['none'] );
					$choices[ $i ]['isSelected'] = ! $excluded;
				}
				$item['field']->choices = $choices;
			}
		}
		return $form;
	}

	/**
	 * Fills choices from a List field, before display, validation and saving.
	 *
	 * @param array $form Form (filter value).
	 * @return array
	 */
	public static function prepare_choices( $form ) {
		if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
			return $form;
		}
		foreach ( self::fields( $form ) as $item ) {
			$list_id = $item['controls']['list_field'];
			$list    = $list_id ? GFAPI::get_field( $form, $list_id ) : false;
			if ( ! $list || 'list' !== $list->type ) {
				continue;
			}
			$choices = [];
			foreach ( self::list_values( $list, $item['controls']['list_col'] ) as $value ) {
				$choices[] = [ 'text' => $value, 'value' => $value, 'isSelected' => false ];
			}
			$item['field']->choices = $choices;
			if ( 'checkbox' === self::type( $item['field'] ) ) {
				$inputs = [];
				$number = 1;
				foreach ( $choices as $choice ) {
					$number   += 0 === $number % 10 ? 1 : 0;
					$inputs[]  = [ 'id' => $item['field']->id . '.' . $number, 'label' => $choice['text'] ];
					++$number;
				}
				$item['field']->inputs = $inputs;
			}
		}
		return $form;
	}

	/**
	 * Filled values of one List field column, as posted.
	 *
	 * @param GF_Field $list   List field.
	 * @param string   $column Column label ('' for the first or only column).
	 * @return string[]
	 */
	public static function list_values( $list, $column ) {
		$raw  = rgpost( 'input_' . $list->id );
		$raw  = is_array( $raw ) ? array_values( $raw ) : [];
		$cols = ! empty( $list->enableColumns ) && is_array( $list->choices ) ? max( 1, count( $list->choices ) ) : 1;
		$at   = 0;
		if ( $cols > 1 && '' !== $column ) {
			foreach ( $list->choices as $i => $choice ) {
				if ( 0 === strcasecmp( trim( (string) rgar( $choice, 'text' ) ), trim( $column ) ) ) {
					$at = $i;
				}
			}
		}
		$out = [];
		foreach ( array_chunk( $raw, $cols ) as $row ) {
			$value = sanitize_text_field( wp_unslash( (string) rgar( $row, $at, '' ) ) );
			if ( '' !== $value && ! in_array( $value, $out, true ) ) {
				$out[] = $value;
			}
		}
		return $out;
	}

	/**
	 * Option groups: headings become optgroups or heading lines.
	 *
	 * @param string   $markup Choice markup (filter value).
	 * @param array    $choice Choice.
	 * @param GF_Field $field  Field.
	 * @param mixed    $value  Field value.
	 * @return string
	 */
	public static function choice_markup( $markup, $choice, $field, $value = '' ) {
		if ( ! is_object( $field ) || ! self::is_heading( $choice ) || empty( self::controls( $field )['groups'] ) ) {
			return $markup;
		}
		$label = trim( substr( ltrim( (string) rgar( $choice, 'text' ) ), 3 ) );
		if ( in_array( self::type( $field ), [ 'select', 'multiselect' ], true ) ) {
			return sprintf( '<optgroup label="%s">', esc_attr( wp_strip_all_tags( $label ) ) );
		}
		$tag = GFCommon::is_legacy_markup_enabled( (int) $field->formId ) ? 'li' : 'div';
		return sprintf( '<%1$s class="gchoice bld-choices-heading" role="presentation"><strong>%2$s</strong></%1$s>', $tag, esc_html( wp_strip_all_tags( $label ) ) );
	}

	/**
	 * Server-side rules for every control.
	 *
	 * @param array    $result Validation result (filter value).
	 * @param mixed    $value  Submitted value.
	 * @param array    $form   Form.
	 * @param GF_Field $field  Field.
	 * @return array
	 */
	public static function validate( $result, $value, $form, $field ) {
		if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! is_object( $field ) ) {
			return $result;
		}
		$controls = self::controls( $field, $form );
		$values   = self::posted( $field );
		$message  = self::message( $field, $controls, $values, $form );
		if ( '' !== $message ) {
			$result['is_valid'] = false;
			$result['message']  = $message;
		}
		return $result;
	}

	/**
	 * The first rule a submission breaks, or ''.
	 *
	 * @param GF_Field $field    Field.
	 * @param array    $controls Controls.
	 * @param string[] $values   Submitted values.
	 * @param array    $form     Form.
	 * @return string
	 */
	public static function message( $field, $controls, $values, $form ) {
		$count = count( $values );
		if ( ! empty( $controls['groups'] ) && is_array( $field->choices ) ) {
			foreach ( $field->choices as $choice ) {
				if ( self::is_heading( $choice ) && in_array( self::plain( $field, rgar( $choice, 'value' ) ), $values, true ) ) {
					return 'Pick an option, not a group heading.';
				}
			}
		}
		if ( '' !== (string) $controls['none'] && $count > 1 && in_array( (string) $controls['none'], $values, true ) ) {
			return '"None of the above" cannot be combined with other choices.';
		}
		if ( $controls['max'] > 0 && $count > $controls['max'] ) {
			return sprintf( 'Choose no more than %d.', (int) $controls['max'] );
		}
		if ( $controls['min'] > 0 && $count < $controls['min'] && ( $count > 0 || ! empty( $field->isRequired ) ) && ! in_array( (string) $controls['none'], $values, true ) ) {
			return sprintf( 'Choose at least %d.', (int) $controls['min'] );
		}
		if ( '' !== (string) $controls['unique'] && $values ) {
			foreach ( self::fields( $form ) as $other_id => $item ) {
				if ( $other_id === (int) $field->id || $item['controls']['unique'] !== $controls['unique'] || GFFormsModel::is_field_hidden( $form, $item['field'], [] ) ) {
					continue;
				}
				$taken = array_intersect( $values, self::posted( $item['field'] ) );
				if ( $taken ) {
					return sprintf( '"%s" is already picked in another field.', self::choice_text( $field, reset( $taken ) ) );
				}
			}
		}
		if ( ! empty( $controls['columns'] ) ) {
			$cols = [];
			foreach ( $values as $value ) {
				$parts = explode( ':', $value, 2 );
				$col   = isset( $parts[1] ) ? $parts[1] : '';
				if ( isset( $cols[ $col ] ) ) {
					return 'Each column can be picked for one row only.';
				}
				$cols[ $col ] = true;
			}
		}
		return '';
	}

	/**
	 * Choice label for a value.
	 *
	 * @param GF_Field $field Field.
	 * @param string   $value Value.
	 * @return string
	 */
	public static function choice_text( $field, $value ) {
		foreach ( (array) $field->choices as $choice ) {
			if ( self::plain( $field, rgar( $choice, 'value' ) ) === (string) $value ) {
				return wp_strip_all_tags( (string) rgar( $choice, 'text' ) );
			}
		}
		return (string) $value;
	}

	/**
	 * Per-visitor seed for randomised order, carried in a hidden input from page to page.
	 *
	 * @param int $form_id Form ID.
	 * @return string
	 */
	public static function seed( $form_id ) {
		if ( ! isset( self::$seeds[ $form_id ] ) ) {
			$posted                 = (int) rgpost( 'gform_submit' ) === (int) $form_id ? (string) rgpost( 'bld_choices_seed' ) : '';
			self::$seeds[ $form_id ] = preg_match( '/^[A-Za-z0-9]{16,40}$/', $posted ) ? $posted : wp_generate_password( 24, false );
		}
		return self::$seeds[ $form_id ];
	}

	/**
	 * Display order of a field's choices (indexes), stable for one seed.
	 *
	 * @param array    $form     Form.
	 * @param GF_Field $field    Field.
	 * @param array    $controls Controls.
	 * @return int[]
	 */
	public static function order( $form, $field, $controls ) {
		$count = is_array( $field->choices ) ? count( $field->choices ) : 0;
		$pin   = min( $count, (int) $controls['pin'] );
		$keys  = [];
		for ( $i = 0; $i < $count - $pin; $i++ ) {
			$keys[ $i ] = hash_hmac( 'sha256', $form['id'] . '|' . $field->id . '|' . self::seed( (int) $form['id'] ) . '|' . $i, wp_salt( 'nonce' ) );
		}
		asort( $keys );
		return array_merge( array_keys( $keys ), $pin > 0 ? range( $count - $pin, $count - 1 ) : [] );
	}

	/**
	 * Adds the seed input to forms with a randomised field.
	 *
	 * @param string $tag  Form tag (filter value).
	 * @param array  $form Form.
	 * @return string
	 */
	public static function form_tag( $tag, $form ) {
		foreach ( self::fields( $form ) as $item ) {
			if ( $item['controls']['random'] ) {
				return $tag . sprintf( '<input type="hidden" name="bld_choices_seed" value="%s" />', esc_attr( self::seed( (int) $form['id'] ) ) );
			}
		}
		return $tag;
	}

	/**
	 * Starts the browser script for every render of a form that uses a browser-side control.
	 *
	 * @param array $form Form.
	 * @return void
	 */
	public static function init_script( $form ) {
		$fields = [];
		foreach ( self::fields( $form ) as $id => $item ) {
			$c = $item['controls'];
			$f = [
				'priced'    => self::priced( $item['field'] ),
				'unique'    => (string) $c['unique'],
				'none'      => (string) $c['none'],
				'selectAll' => (bool) $c['select_all'],
				'max'       => (int) $c['max'],
				'columns'   => (bool) $c['columns'],
				'order'     => $c['random'] ? self::order( $form, $item['field'], $c ) : null,
			];
			if ( '' !== $f['unique'] || '' !== $f['none'] || $f['selectAll'] || $f['max'] || $f['columns'] || $f['order'] ) {
				$fields[ (string) $id ] = $f;
			}
		}
		if ( ! $fields || ! class_exists( 'GFFormDisplay' ) ) {
			return;
		}
		$script = self::LIBRARY . 'window.bldChoices.init(' . (int) $form['id'] . ',' . wp_json_encode( [ 'fields' => $fields ] ) . ');';
		GFFormDisplay::add_init_script( (int) $form['id'], 'bld_choices', GFFormDisplay::ON_PAGE_RENDER, $script );
	}

	/**
	 * Entry detail: every choice of a checkbox field, ticked or not.
	 *
	 * @param string   $display Display value (filter value).
	 * @param GF_Field $field   Field.
	 * @param array    $entry   Entry.
	 * @param array    $form    Form.
	 * @return string
	 */
	public static function entry_value( $display, $field, $entry, $form ) {
		if ( ! is_object( $field ) || empty( self::controls( $field, $form )['unselected'] ) || ! is_array( $entry ) ) {
			return $display;
		}
		return self::all_choices( $field, GFFormsModel::get_lead_field_value( $entry, $field ), 'html' );
	}

	/**
	 * {all_fields}: every choice of a checkbox field, ticked or not.
	 *
	 * @param string|false $value     Field value (filter value).
	 * @param string       $merge_tag Merge tag.
	 * @param string       $options   Modifiers.
	 * @param GF_Field     $field     Field.
	 * @param mixed        $raw       Raw field value.
	 * @param string       $format    html or text.
	 * @return string|false
	 */
	public static function all_fields_value( $value, $merge_tag, $options = '', $field = null, $raw = '', $format = 'html' ) {
		if ( 'all_fields' !== $merge_tag || false === $value || ! is_object( $field ) || ! is_array( $raw ) || empty( self::controls( $field )['unselected'] ) ) {
			return $value;
		}
		return self::all_choices( $field, $raw, 'text' === $format ? 'text' : 'html' );
	}

	/**
	 * Every choice with a tick or an empty box.
	 *
	 * @param GF_Field $field  Checkbox field.
	 * @param mixed    $values Entry values keyed by input ID.
	 * @param string   $format html or text.
	 * @return string
	 */
	public static function all_choices( $field, $values, $format ) {
		$values = is_array( $values ) ? $values : [];
		$lines  = [];
		foreach ( (array) $field->choices as $i => $choice ) {
			if ( self::is_heading( $choice ) ) {
				continue;
			}
			$input = isset( $field->inputs[ $i ]['id'] ) ? (string) $field->inputs[ $i ]['id'] : '';
			$on    = '' !== $input && '' !== (string) rgar( $values, $input );
			$text  = wp_strip_all_tags( (string) rgar( $choice, 'text' ) );
			$lines[] = 'text' === $format
				? ( $on ? '[x] ' : '[ ] ' ) . $text
				: sprintf( '<li class="%1$s"><span aria-hidden="true">%2$s</span> %3$s<span class="screen-reader-text">%4$s</span></li>', $on ? 'bld-choices-on' : 'bld-choices-off', $on ? '&#9745;' : '&#9744;', esc_html( $text ), $on ? ' (selected)' : ' (not selected)' );
		}
		return 'text' === $format ? implode( "\n", $lines ) : '<ul class="bld-choices-list" style="list-style:none;margin:0;padding:0">' . implode( '', $lines ) . '</ul>';
	}

	/** Browser script: defined once per page, started once per form render. */
	const LIBRARY = <<<'JS'
(function () {
	if (window.bldChoices) {
		return;
	}
	const state = {};
	const say = (msg) => {
		if (window.wp && window.wp.a11y && typeof window.wp.a11y.speak === 'function') {
			window.wp.a11y.speak(msg);
		}
	};
	const plain = (value, priced) => {
		const v = String(value);
		const pipe = v.lastIndexOf('|');
		return priced && pipe > -1 ? v.slice(0, pipe) : v;
	};
	const fieldEl = (formId, id) => document.getElementById(`field_${formId}_${id}`);
	const selectOf = (el) => el.querySelector('select');
	const choiceInputs = (el) => Array.from(el.querySelectorAll('.gchoice input[type="checkbox"], .gchoice input[type="radio"]'))
		.filter((input) => input.value !== 'gf_other_choice');
	const items = (el) => {
		const select = selectOf(el);
		return select ? Array.from(select.options).filter((o) => o.value !== '') : choiceInputs(el);
	};
	const isOn = (item) => (item.tagName === 'OPTION' ? item.selected : item.checked);
	const setOn = (item, on) => {
		if (item.tagName === 'OPTION') {
			item.selected = on;
		} else {
			item.checked = on;
		}
	};
	const selectedValues = (el, f) => items(el).filter(isOn).map((item) => plain(item.value, f.priced));
	const block = (item, reason, on) => {
		if (item.dataset.bldOrig === undefined) {
			item.dataset.bldOrig = item.disabled ? '1' : '';
		}
		item.dataset[reason] = on ? '1' : '';
		item.disabled = ['bldOrig', 'bldDup', 'bldMax', 'bldCol'].some((key) => item.dataset[key] === '1');
		const choice = item.closest ? item.closest('.gchoice') : null;
		if (choice) {
			choice.classList.toggle('bld-choices-off', item.disabled);
		}
	};
	const enhanced = (el) => {
		const select = selectOf(el);
		if (select && window.jQuery) {
			window.jQuery(select).trigger('chosen:updated');
		}
	};
	const refresh = (formId) => {
		const cfg = state[formId];
		if (!cfg) {
			return;
		}
		const groups = {};
		Object.keys(cfg.fields).forEach((id) => {
			const name = cfg.fields[id].unique;
			if (name) {
				(groups[name] = groups[name] || []).push(id);
			}
		});
		Object.keys(groups).forEach((name) => {
			const ids = groups[name];
			ids.forEach((id) => {
				const el = fieldEl(formId, id);
				if (!el) {
					return;
				}
				const taken = new Set();
				ids.forEach((other) => {
					const otherEl = fieldEl(formId, other);
					if (other !== id && otherEl && otherEl.style.display !== 'none') {
						selectedValues(otherEl, cfg.fields[other]).forEach((v) => taken.add(v));
					}
				});
				items(el).forEach((item) => block(item, 'bldDup', !isOn(item) && taken.has(plain(item.value, cfg.fields[id].priced))));
				enhanced(el);
			});
		});
		Object.keys(cfg.fields).forEach((id) => {
			const f = cfg.fields[id];
			const el = fieldEl(formId, id);
			if (!el) {
				return;
			}
			if (f.max && !selectOf(el)) {
				const full = selectedValues(el, f).length >= f.max;
				choiceInputs(el).forEach((input) => block(input, 'bldMax', full && !input.checked));
			}
			if (f.columns) {
				const rows = Array.from(el.querySelectorAll('tbody tr'));
				const used = {};
				rows.forEach((row, r) => row.querySelectorAll('input[type="radio"]').forEach((input) => {
					if (input.checked) {
						used[input.value.split(':')[1]] = r;
					}
				}));
				rows.forEach((row, r) => row.querySelectorAll('input[type="radio"]').forEach((input) => {
					const col = input.value.split(':')[1];
					block(input, 'bldCol', used[col] !== undefined && used[col] !== r);
				}));
			}
		});
	};
	const syncAll = (el, f) => {
		const box = el.querySelector('.bld-choices-all');
		if (box) {
			const usable = items(el).filter((o) => !o.disabled && plain(o.value, f.priced) !== f.none);
			box.checked = usable.length > 0 && usable.every(isOn);
		}
	};
	const onChange = (formId, event) => {
		const cfg = state[formId];
		const target = event.target;
		const el = target && target.closest ? target.closest('.gfield') : null;
		if (!cfg || !el) {
			return;
		}
		const id = el.id.split('_').pop();
		const f = cfg.fields[id];
		if (f) {
			if (target.classList.contains('bld-choices-all')) {
				let count = 0;
				items(el).forEach((o) => {
					const isNone = f.none !== '' && plain(o.value, f.priced) === f.none;
					const on = target.checked && !o.disabled && !isNone && (!f.max || count < f.max);
					setOn(o, on);
					count += on ? 1 : 0;
				});
				if (target.checked && f.max && count >= f.max) {
					say(`Selected the first ${f.max}, the most allowed.`);
				}
				el.dataset.bldPrev = JSON.stringify(selectedValues(el, f));
				enhanced(el);
				refresh(formId);
				return;
			}
			const prev = el.dataset.bldPrev ? JSON.parse(el.dataset.bldPrev) : [];
			let now = selectedValues(el, f);
			if (f.none !== '' && now.length > 1 && now.includes(f.none)) {
				const picked = selectOf(el) ? !prev.includes(f.none) : plain(target.value, f.priced) === f.none;
				items(el).forEach((item) => {
					const v = plain(item.value, f.priced);
					if (picked ? v !== f.none : v === f.none) {
						setOn(item, false);
					}
				});
				say(picked ? 'Other choices cleared.' : '"None of the above" cleared.');
				now = selectedValues(el, f);
			}
			if (f.max && selectOf(el) && now.length > f.max) {
				items(el).forEach((item) => setOn(item, prev.includes(plain(item.value, f.priced))));
				say(`You can choose up to ${f.max}.`);
				now = selectedValues(el, f);
			} else if (f.max && !selectOf(el) && target.checked && now.length === f.max) {
				say(`You have chosen ${f.max}, the most allowed.`);
			}
			el.dataset.bldPrev = JSON.stringify(now);
			syncAll(el, f);
			enhanced(el);
		}
		refresh(formId);
	};
	const shuffle = (el, order) => {
		if (el.dataset.bldShuffled === '1') {
			return;
		}
		el.dataset.bldShuffled = '1';
		const select = selectOf(el);
		if (select) {
			const options = Array.from(select.options).filter((o) => !o.classList.contains('gf_placeholder'));
			if (options.length === order.length) {
				order.forEach((i) => select.appendChild(options[i]));
			}
			return;
		}
		const nodes = Array.from(el.querySelectorAll('.gchoice')).filter((n) => !n.querySelector('input[value="gf_other_choice"]'));
		if (nodes.length < order.length || !nodes.length) {
			return;
		}
		const parent = nodes[0].parentNode;
		const after = nodes[order.length - 1].nextSibling;
		order.forEach((i) => parent.insertBefore(nodes[i], after));
	};
	const addAll = (el, f) => {
		const select = selectOf(el);
		if (!f.selectAll || !select || el.querySelector('.bld-choices-all')) {
			return;
		}
		const wrap = document.createElement('div');
		wrap.className = 'bld-choices-all-wrap';
		const box = document.createElement('input');
		box.type = 'checkbox';
		box.className = 'bld-choices-all';
		box.id = `${select.id}_bld_all`;
		const label = document.createElement('label');
		label.htmlFor = box.id;
		label.textContent = 'Select all';
		wrap.append(box, label);
		select.parentNode.insertBefore(wrap, select);
	};
	window.bldChoices = {
		init: (formId, cfg) => {
			state[formId] = cfg;
			const form = document.getElementById(`gform_${formId}`);
			if (!form) {
				return;
			}
			Object.keys(cfg.fields).forEach((id) => {
				const el = fieldEl(formId, id);
				const f = cfg.fields[id];
				if (!el) {
					return;
				}
				if (f.order) {
					shuffle(el, f.order);
				}
				addAll(el, f);
				el.dataset.bldPrev = JSON.stringify(selectedValues(el, f));
				syncAll(el, f);
			});
			if (form.dataset.bldChoices !== '1') {
				form.dataset.bldChoices = '1';
				form.addEventListener('change', (event) => onChange(formId, event));
			}
			refresh(formId);
		},
		refresh,
	};
	if (window.jQuery) {
		window.jQuery(document).on('gform_post_conditional_logic', (event, formId) => refresh(formId));
	}
})();
JS;
}

/**
 * Form editor: the "Choice controls" settings and the lite-single notice.
 */
final class BLD_Choices_Editor {

	/** Editor input ID => field property. */
	const PROPS = [
		'bld_choices_unique'     => 'bldChoicesUnique',
		'bld_choices_none'       => 'bldChoicesNone',
		'bld_choices_select_all' => 'bldChoicesSelectAll',
		'bld_choices_check_all'  => 'bldChoicesCheckAll',
		'bld_choices_min'        => 'bldChoicesMin',
		'bld_choices_max'        => 'bldChoicesMax',
		'bld_choices_groups'     => 'bldChoicesGroups',
		'bld_choices_list_field' => 'bldChoicesListField',
		'bld_choices_list_col'   => 'bldChoicesListColumn',
		'bld_choices_random'     => 'bldChoicesRandom',
		'bld_choices_pin'        => 'bldChoicesPin',
		'bld_choices_unselected' => 'bldChoicesShowUnselected',
		'bld_choices_columns'    => 'bldChoicesColumns',
	];

	/**
	 * Settings rows in Advanced > Choice controls.
	 *
	 * @param int $position Position in the Advanced tab.
	 * @param int $form_id  Form ID.
	 * @return void
	 */
	public static function settings( $position, $form_id = 0 ) {
		if ( 50 !== (int) $position ) {
			return;
		}
		$rows = [
			[ 'no_duplicates', 'bld_choices_unique', 'text', 'No duplicates group (fields with the same name cannot share a pick)', 'select multiselect radio checkbox' ],
			[ 'none_above', 'bld_choices_none', 'text', '"None of the above" choice value', 'multiselect checkbox' ],
			[ 'select_all', 'bld_choices_select_all', 'checkbox', 'Add a "Select all" checkbox', 'multiselect' ],
			[ 'select_all', 'bld_choices_check_all', 'checkbox', 'Check all choices by default', 'multiselect checkbox' ],
			[ 'min_max', 'bld_choices_min', 'number', 'Minimum picks', 'multiselect checkbox' ],
			[ 'min_max', 'bld_choices_max', 'number', 'Maximum picks', 'multiselect checkbox' ],
			[ 'groups', 'bld_choices_groups', 'checkbox', 'Choices starting with "## " are group headings', 'select multiselect radio checkbox' ],
			[ 'list_choices', 'bld_choices_list_field', 'number', 'Take choices from List field ID', 'select multiselect radio checkbox' ],
			[ 'list_choices', 'bld_choices_list_col', 'text', 'List column label (lists with columns)', 'select multiselect radio checkbox' ],
			[ 'randomise', 'bld_choices_random', 'checkbox', 'Randomise the order for each visitor', 'select multiselect radio checkbox' ],
			[ 'randomise', 'bld_choices_pin', 'number', 'Keep this many last choices at the end', 'select multiselect radio checkbox' ],
			[ 'unselected', 'bld_choices_unselected', 'checkbox', 'Show unselected choices in entries and {all_fields}', 'checkbox' ],
			[ 'survey_columns', 'bld_choices_columns', 'checkbox', 'One choice per column (Likert with several rows)', 'likert' ],
		];
		echo '<li class="bld_choices_setting field_setting"><fieldset><legend class="section_label">Choice controls</legend>';
		foreach ( $rows as $row ) {
			if ( ! bld_choices_module_enabled( $row[0] ) ) {
				continue;
			}
			$input = 'checkbox' === $row[2]
				? sprintf( '<input type="checkbox" id="%s" /> ', esc_attr( $row[1] ) )
				: sprintf( '<input type="%s" id="%s" class="fieldwidth-3" %s/>', esc_attr( $row[2] ), esc_attr( $row[1] ), 'number' === $row[2] ? 'min="0" step="1" ' : '' );
			if ( 'checkbox' === $row[2] ) {
				printf( '<div data-types="%1$s">%2$s<label for="%3$s" class="inline">%4$s</label></div>', esc_attr( $row[4] ), $input, esc_attr( $row[1] ), esc_html( $row[3] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $input is built from escaped parts.
			} else {
				printf( '<div data-types="%1$s"><label for="%2$s">%3$s</label>%4$s</div>', esc_attr( $row[4] ), esc_attr( $row[1] ), esc_html( $row[3] ), $input ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $input is built from escaped parts.
			}
		}
		echo '</fieldset></li>';
	}

	/**
	 * Binds the settings to the field being edited.
	 *
	 * @return void
	 */
	public static function editor_js() {
		$map = wp_json_encode( self::PROPS );
		echo '<script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo <<<JS
(function ($) {
	const map = {$map};
	['select', 'multiselect', 'radio', 'checkbox', 'likert'].forEach((type) => {
		if (window.fieldSettings && typeof window.fieldSettings[type] === 'string') {
			window.fieldSettings[type] += ', .bld_choices_setting';
		}
	});
	$(document).on('gform_load_field_settings', (event, field) => {
		Object.keys(map).forEach((id) => {
			const input = document.getElementById(id);
			if (!input) {
				return;
			}
			const value = field[map[id]];
			if (input.type === 'checkbox') {
				input.checked = !!value;
			} else {
				input.value = value === undefined || value === null ? '' : value;
			}
		});
		const type = field.inputType || field.type;
		document.querySelectorAll('.bld_choices_setting [data-types]').forEach((row) => {
			row.style.display = row.dataset.types.split(' ').includes(type) ? '' : 'none';
		});
	});
	$(document).on('input change', '.bld_choices_setting input', (event) => {
		const id = event.target.id;
		if (map[id] && typeof window.SetFieldProperty === 'function') {
			window.SetFieldProperty(map[id], event.target.type === 'checkbox' ? event.target.checked : event.target.value);
		}
	});
})(jQuery);
JS;
		echo '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Names lite-single fields that stand down while the suite runs their module.
	 *
	 * @return void
	 */
	public static function lite_notices() {
		if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_forms' ) ) {
			return;
		}
		$lites = [
			[ 'none_above', 'BLD_CHOICESLITE_1_FIELDS', 'Add a None of the Above Option to Gravity Forms Checkboxes', [ 'bldChoicesNone' ] ],
			[ 'select_all', 'BLD_CHOICESLITE_2_FIELDS', 'Add a Select All Option to Gravity Forms Checkbox Fields', [ 'bldChoicesSelectAll', 'bldChoicesCheckAll' ] ],
			[ 'min_max', 'BLD_CHOICESLITE_3_LIMITS', 'Require a Minimum and Maximum Number of Checked Boxes', [ 'bldChoicesMin', 'bldChoicesMax' ] ],
			[ 'no_duplicates', 'BLD_CHOICESLITE_4_GROUPS', 'Prevent the Same Choice Being Picked in Two Dropdowns', [ 'bldChoicesUnique' ] ],
		];
		foreach ( $lites as $lite ) {
			if ( ! bld_choices_module_enabled( $lite[0] ) || ! defined( $lite[1] ) || ! is_array( constant( $lite[1] ) ) ) {
				continue;
			}
			$keys = [];
			foreach ( constant( $lite[1] ) as $key => $value ) {
				$keys = array_merge( $keys, 'BLD_CHOICESLITE_4_GROUPS' === $lite[1] ? (array) $value : [ $key ] );
			}
			$uncovered = [];
			foreach ( array_unique( array_map( 'strval', $keys ) ) as $key ) {
				$parts = explode( '.', $key );
				$field = GFAPI::get_field( GFAPI::get_form( (int) $parts[0] ), (int) rgar( $parts, 1 ) );
				$set   = false;
				foreach ( $lite[3] as $prop ) {
					$set = $set || ( $field && ! empty( $field->$prop ) );
				}
				if ( ! $set ) {
					$uncovered[] = sprintf( 'form %1$d field %2$d', (int) $parts[0], (int) rgar( $parts, 1 ) );
				}
			}
			if ( $uncovered ) {
				printf(
					'<div class="notice notice-warning"><p>%s</p></div>',
					esc_html( sprintf( '"%1$s" is standing down because Choice Controls runs the same module. Its settings for %2$s are not applied. Set them under Advanced > Choice controls on each field, or switch the module off.', $lite[2], implode( ', ', $uncovered ) ) )
				);
			}
		}
	}
}

add_action( 'init', [ 'BLD_Choices', 'boot' ], 5 );
