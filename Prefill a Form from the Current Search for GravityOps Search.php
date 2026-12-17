<?php
/**
 * Prefill a Form from the Current Search for GravityOps Search
 *
 * @gravityforms
 * @gravityops
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Carry the values a GravityOps Search shortcode searched with into a form on the same page, so
 * a visitor looking at a listing can send "request this listing" without typing it again.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - GravityOps Search.
 *
 * CONFIGURATION:
 * - `BLD_GO_SRCHFILL_MAP`: form fields to fill, each mapped to the Search filter it takes its
 *   value from. Keys are "form ID.field ID" (or "form ID.field ID.input ID" for one part of a
 *   Name or Address field); values are "target form ID.search field ID" or
 *   "target form ID.label:Field label" for searches made with `search_label`, for example
 *   `[ '12.4' => '5.3', '12.6' => '5.label:City' ]`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Put `[gravops_search target="5" search="3" display="{1}"]Lakewood[/gravops_search]` and
 *   form 12 on one page, map `'12.4' => '5.3'`, and open the page: field 4 of form 12 starts with
 *   "Lakewood".
 * - Merge tags in the search value are resolved the same way GravityOps Search resolves them,
 *   for example `{user:user_email}`, or `{get:city}` on sites where GravityView provides it.
 * - The form can sit above or below the search shortcode.
 *
 * FEATURES:
 * - Reads the search values as GravityOps Search resolves them, merge tags included.
 * - Cleans every value for the field it fills: text, paragraph, email, number, phone, website
 *   and date fields, and choice fields only when the value matches one of their choices.
 * - Fills the starting value only. Anything the visitor submits is handled like typed input.
 *
 * FILTERS:
 * Change a value before it fills a field:
 *
 *     add_filter( 'bld_go_srchfill_value', function ( $value, $field, $form ) {
 *         return $value;
 *     }, 10, 3 );
 *
 * NOTES:
 * - Search values often come from the page address, so a visitor can change them. Do not map
 *   them into fields your workflow trusts (prices, statuses, owner IDs).
 * - Searches made with `search_type` are not read.
 */

// === BEGIN CONFIG ===
/**
 * Fields to fill.
 *
 * @config array Form ID.field ID mapped to target form ID.search field ID (or target form ID.label:Label)
 */
const BLD_GO_SRCHFILL_MAP = [];
// === END CONFIG ===

add_filter( 'gogv_shortcode_process', 'bld_go_srchfill_note_content', 1, 1 );
add_filter( 'shortcode_atts_gravops_search', 'bld_go_srchfill_note_atts', 99, 4 );
add_filter( 'gform_pre_render', 'bld_go_srchfill_prefill', 20, 1 );

/**
 * Request-scoped store: the last shortcode content and the search values seen so far.
 *
 * @param string     $key   'content' or 'values'.
 * @param mixed|null $value Value to set, or null to read.
 * @return mixed
 */
function bld_go_srchfill_store( $key, $value = null ) {
	static $store = [ 'content' => null, 'values' => [] ];
	if ( null !== $value ) {
		$store[ $key ] = $value;
	}
	return $store[ $key ];
}

/**
 * Keeps the shortcode content: GravityOps Search applies this filter before it parses its attributes.
 *
 * @param string $content Shortcode content (filter value, returned unchanged).
 * @return string
 */
function bld_go_srchfill_note_content( $content ) {
	bld_go_srchfill_store( 'content', is_string( $content ) ? $content : '' );
	return $content;
}

/**
 * Records the search values of one gravops_search shortcode once its attributes are known.
 *
 * @param array  $out       Merged attributes (filter value, returned unchanged).
 * @param array  $pairs     Defaults.
 * @param array  $atts      Raw attributes.
 * @param string $shortcode Shortcode tag.
 * @return array
 */
function bld_go_srchfill_note_atts( $out, $pairs, $atts, $shortcode ) {
	$content = bld_go_srchfill_store( 'content' );
	bld_go_srchfill_store( 'content', '' );
	if ( is_array( $out ) && is_string( $content ) ) {
		bld_go_srchfill_record( $out, $content );
	}
	return $out;
}

/**
 * Turns one shortcode's attributes and content into "target.key" => value pairs.
 *
 * Mirrors how GravityOps Search reads them: content split on "|", search IDs first, then
 * search_label entries, each value run through Gravity Forms merge tags.
 *
 * @param array  $atts    Shortcode attributes.
 * @param string $content Shortcode content.
 * @return void
 */
function bld_go_srchfill_record( $atts, $content ) {
	$targets = array_filter( array_map( 'absint', explode( ',', (string) rgar( $atts, 'target', '0' ) ) ) );
	$target  = (int) reset( $targets );
	if ( ! $target || ! class_exists( 'GFCommon' ) ) {
		return;
	}
	$values = array_map( 'trim', explode( '|', html_entity_decode( $content, ENT_QUOTES ) ) );
	$keys   = [];
	foreach ( explode( ',', (string) rgar( $atts, 'search', '' ) ) as $search_id ) {
		$keys[] = trim( (string) GFCommon::replace_variables( trim( $search_id ), [], [] ) );
	}
	if ( '' !== (string) rgar( $atts, 'search_label', '' ) ) {
		foreach ( explode( ',', (string) $atts['search_label'] ) as $label ) {
			$keys[] = 'label:' . strtolower( trim( $label ) );
		}
	}

	$found = bld_go_srchfill_store( 'values' );
	foreach ( $keys as $i => $key ) {
		$raw = $values[ $i ] ?? '';
		// Skip list values (GravityOps Search's in / not in syntax): they fill no single field.
		if ( '' === $key || '' === $raw || preg_match( '/\barray\s*\(/i', $raw ) ) {
			continue;
		}
		$id = $target . '.' . $key;
		if ( ! isset( $found[ $id ] ) ) {
			$found[ $id ] = (string) GFCommon::replace_variables( $raw, [], [] );
		}
	}
	bld_go_srchfill_store( 'values', $found );
}

/**
 * Reads gravops_search shortcodes from the current post when the form renders first.
 *
 * @return void
 */
function bld_go_srchfill_scan_post() {
	static $scanned = false;
	$post           = get_post();
	if ( $scanned || ! $post || false === strpos( (string) $post->post_content, '[gravops_search' ) ) {
		return;
	}
	$scanned = true;
	if ( ! preg_match_all( '/' . get_shortcode_regex( [ 'gravops_search' ] ) . '/s', $post->post_content, $matches, PREG_SET_ORDER ) ) {
		return;
	}
	foreach ( $matches as $m ) {
		if ( '[' === $m[1] && ']' === $m[6] ) {
			continue; // Escaped [[gravops_search]].
		}
		$atts = shortcode_parse_atts( $m[3] );
		bld_go_srchfill_record( is_array( $atts ) ? $atts : [], (string) $m[5] );
	}
}

/**
 * Sets starting values on mapped fields.
 *
 * @param array $form Form being rendered (filter value).
 * @return array
 */
function bld_go_srchfill_prefill( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) || ! is_array( BLD_GO_SRCHFILL_MAP ) || [] === BLD_GO_SRCHFILL_MAP ) {
		return $form;
	}
	$form_id = (int) rgar( $form, 'id' );
	if ( rgpost( 'is_submit_' . $form_id ) ) {
		return $form; // Postback: the visitor's own values win.
	}

	$map = [];
	foreach ( BLD_GO_SRCHFILL_MAP as $key => $source ) {
		$parts = explode( '.', (string) $key );
		if ( (int) $parts[0] === $form_id && isset( $parts[1] ) ) {
			$map[ $parts[1] . ( isset( $parts[2] ) ? '.' . $parts[2] : '' ) ] = strtolower( (string) $source );
		}
	}
	if ( [] === $map ) {
		return $form;
	}

	bld_go_srchfill_scan_post();
	$found = bld_go_srchfill_store( 'values' );

	foreach ( $form['fields'] as $field ) {
		foreach ( $map as $target_key => $source ) {
			$ids = explode( '.', $target_key );
			if ( (int) $ids[0] !== (int) $field->id || ! isset( $found[ $source ] ) ) {
				continue;
			}
			$value = apply_filters( 'bld_go_srchfill_value', $found[ $source ], $field, $form );
			$clean = bld_go_srchfill_clean( is_scalar( $value ) ? (string) $value : '', $field );
			if ( null === $clean ) {
				continue;
			}
			if ( isset( $ids[1] ) && is_array( $field->inputs ) ) {
				$inputs = $field->inputs;
				foreach ( $inputs as &$input ) {
					if ( (string) $input['id'] === $target_key ) {
						$input['defaultValue'] = $clean;
					}
				}
				unset( $input );
				$field->inputs = $inputs;
			} elseif ( is_array( $field->choices ) && in_array( $field->type, [ 'select', 'radio', 'checkbox', 'multiselect' ], true ) ) {
				$choices = $field->choices;
				foreach ( $choices as &$choice ) {
					$choice['isSelected'] = ( (string) $choice['value'] === $clean );
				}
				unset( $choice );
				$field->choices = $choices;
			} else {
				$field->defaultValue = $clean;
			}
		}
	}
	return $form;
}

/**
 * Cleans a value for the field it fills, or returns null to skip it.
 *
 * @param string   $value Raw search value.
 * @param GF_Field $field Field to fill.
 * @return string|null
 */
function bld_go_srchfill_clean( $value, $field ) {
	$value = trim( $value );
	if ( '' === $value ) {
		return null;
	}
	switch ( $field->type ) {
		case 'email':
			$value = sanitize_email( $value );
			return is_email( $value ) ? $value : null;
		case 'number':
			$value = str_replace( ',', '', $value );
			return is_numeric( $value ) ? $value : null;
		case 'phone':
			$value = preg_replace( '/[^0-9+()\-. x]/', '', $value );
			return '' === $value ? null : $value;
		case 'website':
			$value = esc_url_raw( $value, [ 'http', 'https' ] );
			return '' === $value ? null : $value;
		case 'date':
			$date = DateTime::createFromFormat( '!Y-m-d', $value );
			if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
				return null;
			}
			return class_exists( 'GFCommon' ) && method_exists( 'GFCommon', 'date_display' )
				? (string) GFCommon::date_display( $value, 'ymd_dash', $field->dateFormat ? $field->dateFormat : 'mdy' )
				: $value;
		case 'textarea':
			return sanitize_textarea_field( $value );
		case 'select':
		case 'radio':
		case 'checkbox':
		case 'multiselect':
			foreach ( (array) $field->choices as $choice ) {
				if ( (string) rgar( $choice, 'value' ) === $value ) {
					return $value;
				}
			}
			return null;
		default:
			return sanitize_text_field( $value );
	}
}
