<?php
/**
 * List Checkbox Selections as a Sentence in Merge Tags
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Write the choices someone ticked in a Checkboxes or Multi Select field as a sentence, such as
 * "red, green and blue", instead of a bulleted list.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_MERGETAGSLITE_3_AND`: the word before the last item. Default "and".
 * - `BLD_MERGETAGSLITE_3_SERIAL_COMMA`: true adds a comma before that word ("a, b, and c").
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Add `:sentence` to the field's merge tag: `{Colors:5:sentence}`.
 * - Add `value` to use the choice values instead of their labels: `{Colors:5:value,sentence}`.
 *
 * FEATURES:
 * - One item gives just that item; two give "a and b".
 * - Escaped for where it is used: HTML, plain text or a URL.
 *
 * NOTES:
 * - Part of "Merge Tag Toolkit for Gravity Forms". It stands down while that suite runs its
 *   "sentence_list" module.
 */

// === BEGIN CONFIG ===
/**
 * Word before the last item.
 *
 * @config string Joining word, for example "and" or "or"
 */
const BLD_MERGETAGSLITE_3_AND = 'and';

/**
 * Comma before the joining word.
 *
 * @config bool Add a serial (Oxford) comma
 */
const BLD_MERGETAGSLITE_3_SERIAL_COMMA = false;
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_MERGETAGS_ACTIVE' ) && function_exists( 'bld_mergetags_module_enabled' ) && bld_mergetags_module_enabled( 'sentence_list' ) ) {
			return;
		}
		add_filter( 'gform_pre_replace_merge_tags', 'bld_mergetagslite_3_replace', 10, 7 );
		add_filter( 'gform_replace_merge_tags', 'bld_mergetagslite_3_release', 10, 1 );
	},
	6
);

/**
 * Selected items of a Checkboxes or Multi Select field.
 *
 * @param object $field      Field.
 * @param array  $entry      Entry.
 * @param bool   $use_values Values instead of labels.
 * @return string[]
 */
function bld_mergetagslite_3_items( $field, $entry, $use_values ) {
	$values = [];
	if ( 'checkbox' === $field->get_input_type() ) {
		foreach ( (array) $field->inputs as $input ) {
			$v = (string) rgar( $entry, (string) $input['id'] );
			if ( '' !== $v ) {
				$values[] = $v;
			}
		}
	} else {
		$raw    = rgar( $entry, (string) $field->id );
		$values = method_exists( $field, 'to_array' ) ? (array) $field->to_array( $raw ) : array_filter( explode( ',', (string) $raw ), 'strlen' );
	}
	if ( $use_values ) {
		return array_values( $values );
	}
	$labels = [];
	foreach ( $values as $v ) {
		$text = $v;
		foreach ( (array) $field->choices as $choice ) {
			if ( (string) $choice['value'] === (string) $v ) {
				$text = (string) $choice['text'];
				break;
			}
		}
		$labels[] = $text;
	}
	return $labels;
}

/**
 * Joins items as a sentence.
 *
 * @param string[] $items Items.
 * @return string
 */
function bld_mergetagslite_3_join( $items ) {
	$count = count( $items );
	if ( $count < 2 ) {
		return (string) reset( $items );
	}
	$and  = trim( (string) BLD_MERGETAGSLITE_3_AND );
	$last = array_pop( $items );
	$sep  = ( BLD_MERGETAGSLITE_3_SERIAL_COMMA && $count > 2 ) ? ', ' : ' ';
	return implode( ', ', $items ) . $sep . ( '' === $and ? '' : $and . ' ' ) . $last;
}

/**
 * Replaces `:sentence` tags.
 *
 * @param string $text       Text (filter value).
 * @param mixed  $form       Form.
 * @param mixed  $entry      Entry.
 * @param bool   $url_encode URL context.
 * @param bool   $esc_html   HTML escaping requested.
 * @param bool   $nl2br      Line breaks requested.
 * @param string $format     html, text or url.
 * @return string
 */
function bld_mergetagslite_3_replace( $text, $form, $entry, $url_encode, $esc_html, $nl2br, $format ) {
	if ( ! is_string( $text ) || false === stripos( $text, 'sentence' ) || ! is_array( $form ) || ! is_array( $entry ) ) {
		return $text;
	}
	return (string) preg_replace_callback(
		'/{([^{}:]*):(\d+):([a-z_\s,]*\bsentence\b[a-z_\s,]*)}/i',
		static function ( $m ) use ( $form, $entry, $url_encode, $esc_html, $format ) {
			$field = GFAPI::get_field( $form, (int) $m[2] );
			if ( ! $field || ! in_array( $field->get_input_type(), [ 'checkbox', 'multiselect' ], true ) ) {
				return $m[0];
			}
			$mods  = array_map( 'trim', explode( ',', strtolower( $m[3] ) ) );
			$value = bld_mergetagslite_3_join( bld_mergetagslite_3_items( $field, $entry, in_array( 'value', $mods, true ) ) );
			if ( $esc_html || ( 'html' === $format && ! $url_encode ) ) {
				$value = esc_html( $value );
			}
			if ( $url_encode ) {
				$value = urlencode( $value );
			}
			if ( 'url' !== $format ) {
				$value = GFCommon::encode_shortcodes( $value );
			}
			// Items can hold entry text, so Gravity Forms must not read them as merge tags. Park the
			// value behind a placeholder and put it back, protected, just before Gravity Forms'
			// final decoding (gform_replace_merge_tags runs right before it).
			return bld_mergetagslite_3_hold( $value );
		},
		$text
	);
}

/**
 * Parks a value and returns its placeholder; with a placeholder as $take, returns and forgets it.
 *
 * @param string|null $value Value to park.
 * @param string|null $take  Placeholder to take back.
 * @return string|null
 */
function bld_mergetagslite_3_hold( $value = null, $take = null ) {
	static $held = [];
	if ( null !== $take ) {
		$out = $held[ $take ] ?? null;
		unset( $held[ $take ] );
		return $out;
	}
	$key          = '{bld_mtl3_' . wp_generate_password( 12, false ) . '}';
	$held[ $key ] = (string) $value;
	return $key;
}

/**
 * Puts parked values back, protected so Gravity Forms' final pass shows them as plain text.
 * Only the placeholders in this text are taken, so nested merge tag passes do not interfere.
 *
 * @param string $text Text (filter value).
 * @return string
 */
function bld_mergetagslite_3_release( $text ) {
	if ( ! is_string( $text ) || false === strpos( $text, '{bld_mtl3_' ) ) {
		return $text;
	}
	return (string) preg_replace_callback(
		'/{bld_mtl3_[A-Za-z0-9]{12}}/',
		static function ( $m ) {
			$value = bld_mergetagslite_3_hold( null, $m[0] );
			return null === $value ? '' : GFCommon::encode_merge_tag( $value );
		},
		$text
	);
}
