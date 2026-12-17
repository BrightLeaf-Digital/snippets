<?php
/**
 * Rounding and Precision for Gravity Math with Global Variables
 *
 * @gravitykit
 * @gravityops
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Round Gravity Math results up, down or to the nearest value, fix the number of decimals, or show
 * them in scientific notation, with the number of decimals kept in one Global Variable so a
 * single change updates every result that uses it.
 *
 * REQUIREMENTS:
 * - Gravity Math (GravityKit).
 * - Global Variables for Gravity Math, to keep the precision in a variable. Global Variables works
 *   with Gravity Math formulas; it does not add anything to Gravity Forms forms.
 *
 * CONFIGURATION:
 * - None. Everything is set on the shortcode.
 *
 * USAGE:
 * - Add these attributes to a [gravitymath] shortcode (also [gv_math] and the other Gravity Math
 *   shortcode names):
 *   - `precision`: decimals to show, 0 to 10, or a Global Variable that holds the number, such as
 *     `precision="{price_decimals}"`.
 *   - `round`: `nearest` (default), `up` or `down`. Up and down move to the next value at that
 *     precision: up toward the larger number, down toward the smaller one.
 *   - `notation="scientific"`: show the result as 1.23e+6, with `precision` decimals.
 * - Example: [gravitymath precision="{price_decimals}" round="up"] {Price:3} * 1.17 [/gravitymath]
 *   With the variable {price_decimals} set to 2, 10.001 * 1.17 shows 11.71.
 *
 * FEATURES:
 * - Rounds the exact result before it is formatted, so the number shown is the rounded number,
 *   in the site's number format.
 * - Works inside Global Variables too: a variable that holds a rounded formula passes the rounded
 *   number on to the formulas that use it.
 * - `format="raw"` on the shortcode keeps the plain number (rounded) for use in other formulas.
 * - A precision that is not a number from 0 to 10 (or a variable that does not resolve to one) is
 *   ignored, and the result shows as Gravity Math would show it.
 *
 * NOTES:
 * - Gravity Math's own `decimals` attribute still works; when `precision` is set it takes over.
 */

add_action(
	'init',
	static function () {
		add_filter( 'pre_do_shortcode_tag', 'bld_go_gmround_shortcode', 11, 4 );
	},
	1
);

/**
 * Rounds a Gravity Math shortcode's result when it has precision, round or notation attributes
 * (pre_do_shortcode_tag, after Global Variables at priority 10).
 *
 * @param mixed $output Output so far; false when nothing has handled the shortcode yet.
 * @param mixed $tag    Shortcode name.
 * @param mixed $atts   Shortcode attributes.
 * @param mixed $match  Regex match of the shortcode (index 5 holds its content).
 * @return mixed
 */
function bld_go_gmround_shortcode( $output, $tag, $atts, $match ) {
	if ( ! in_array( $tag, [ 'gravitymath', 'gravitymath2', 'gravitymath3', 'gvmath', 'gv_math' ], true ) || ! is_array( $atts ) ) {
		return $output;
	}
	if ( ! isset( $atts['precision'] ) && ! isset( $atts['round'] ) && ! isset( $atts['notation'] ) ) {
		return $output;
	}
	if ( ! class_exists( 'GravityMath_Shortcode' ) || ! is_object( GravityMath_Shortcode::$instance ) ) {
		return $output;
	}
	$precision = bld_go_gmround_precision( $atts['precision'] ?? '' );
	$mode      = in_array( $atts['round'] ?? '', [ 'up', 'down' ], true ) ? $atts['round'] : 'nearest';
	$raw_only  = 'raw' === ( $atts['format'] ?? '' );
	if ( false !== $output ) {
		// Global Variables already ran the formula with format raw (a math shortcode inside a variable).
		$raw      = $output;
		$raw_only = true;
	} else {
		$plain           = array_diff_key( $atts, array_flip( [ 'precision', 'round', 'notation', 'decimals' ] ) );
		$plain['format'] = 'raw';
		$raw             = GravityMath_Shortcode::$instance->do_shortcode( $plain, (string) ( is_array( $match ) ? ( $match[5] ?? '' ) : '' ), $tag );
	}
	if ( ! is_numeric( $raw ) ) {
		return false !== $output ? $output : $raw; // Errors and skipped formulas stay as Gravity Math made them.
	}
	$value = bld_go_gmround_round( (float) $raw, $precision ?? ( 'nearest' === $mode ? null : 0 ), $mode );
	if ( 'scientific' === ( $atts['notation'] ?? '' ) ) {
		$text = sprintf( '%.' . ( $precision ?? 2 ) . 'e', $value );
		return $raw_only ? $text : str_replace( '.', bld_go_gmround_decimal_point(), $text );
	}
	if ( $raw_only ) {
		return null === $precision ? (string) $value : number_format( $value, $precision, '.', '' );
	}
	$places = $precision ?? strlen( substr( (string) strrchr( (string) $value, '.' ), 1 ) );
	return number_format_i18n( $value, min( 16, $places ) );
}

/**
 * The number of decimals from a precision attribute: a number, or a Global Variable tag such as
 * {price_decimals}. Null when it is missing or not a whole number from 0 to 10.
 *
 * @param mixed $value Attribute value.
 * @return int|null
 */
function bld_go_gmround_precision( $value ) {
	$value = trim( (string) ( is_scalar( $value ) ? $value : '' ) );
	if ( preg_match( '/^\{[^{}]+\}$/', $value ) ) {
		// Global Variables resolves its tags here, as it does in Gravity Forms merge tags.
		$value = trim( (string) apply_filters( 'gform_replace_merge_tags', $value, [], [], false, false, false, 'text' ) );
	}
	if ( ! preg_match( '/^\d+(?:\.0+)?$/', $value ) || (int) $value > 10 ) {
		return null;
	}
	return (int) $value;
}

/**
 * Rounds a number to a number of decimals: nearest (half away from zero), up or down.
 *
 * @param float    $value     Number.
 * @param int|null $precision Decimals, or null to leave the number as it is.
 * @param string   $mode      nearest, up or down.
 * @return float
 */
function bld_go_gmround_round( $value, $precision, $mode ) {
	if ( null === $precision ) {
		return $value;
	}
	if ( 'nearest' === $mode ) {
		return round( $value, $precision, PHP_ROUND_HALF_UP );
	}
	$factor = 10 ** $precision;
	// Trim float noise first, so 1.1 * 100 (110.00000000000001) is not rounded up to 111.
	$scaled = round( $value * $factor, 8 );
	return ( 'up' === $mode ? ceil( $scaled ) : floor( $scaled ) ) / $factor;
}

/**
 * The site's decimal point, for scientific notation shown on the page.
 *
 * @return string
 */
function bld_go_gmround_decimal_point() {
	global $wp_locale;
	return isset( $wp_locale->number_format['decimal_point'] ) ? (string) $wp_locale->number_format['decimal_point'] : '.';
}
