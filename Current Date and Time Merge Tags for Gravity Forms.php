<?php
/**
 * Current Date and Time Merge Tags for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Insert today's date or the current time, in any format and in the site's time zone, with
 * `{current_date}` and `{current_time}`.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - None. Without a format the tags use the site's date and time formats from
 *   Settings > General.
 *
 * USAGE:
 * - `{current_date}` gives today's date, `{current_time}` the time.
 * - Add a PHP date format after a colon: `{current_date:Y-m-d}`, `{current_date:l, F j}`,
 *   `{current_time:H:i}`.
 * - Both tags show in the merge tag picker under "Custom".
 * - They also work as a field's default value, where they fill in when the form is shown.
 *
 * FEATURES:
 * - Uses the site's time zone, not the server's, and the site language for names.
 * - Escaped for where it is used: HTML, plain text or a URL.
 *
 * NOTES:
 * - Part of "Merge Tag Toolkit for Gravity Forms". It stands down while that suite runs its
 *   "current_date" module.
 */

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_MERGETAGS_ACTIVE' ) && function_exists( 'bld_mergetags_module_enabled' ) && bld_mergetags_module_enabled( 'current_date' ) ) {
			return;
		}
		add_filter( 'gform_pre_replace_merge_tags', 'bld_mergetagslite_4_replace', 10, 7 );
		add_filter( 'gform_replace_merge_tags', 'bld_mergetagslite_4_replace', 10, 7 );
		add_filter( 'gform_custom_merge_tags', 'bld_mergetagslite_4_picker', 10, 4 );
	},
	6
);

/**
 * Adds the tags to the merge tag picker.
 *
 * @param array $tags       Custom tags (filter value).
 * @param int   $form_id    Form ID.
 * @param array $fields     Fields.
 * @param mixed $element_id Element ID.
 * @return array
 */
function bld_mergetagslite_4_picker( $tags, $form_id, $fields, $element_id ) {
	$tags[] = [ 'label' => 'Current date', 'tag' => '{current_date}' ];
	$tags[] = [ 'label' => 'Current time', 'tag' => '{current_time}' ];
	return $tags;
}

/**
 * Replaces `{current_date}` and `{current_time}`. Runs before Gravity Forms' own pass and again
 * in `gform_replace_merge_tags`, which also covers field default values on render.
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
function bld_mergetagslite_4_replace( $text, $form = null, $entry = null, $url_encode = false, $esc_html = false, $nl2br = false, $format = 'html' ) {
	if ( ! is_string( $text ) || false === stripos( $text, '{current_' ) ) {
		return $text;
	}
	return (string) preg_replace_callback(
		'/{current_(date|time)(?::([^{}]+))?}/i',
		static function ( $m ) use ( $url_encode, $esc_html, $format ) {
			$pattern = isset( $m[2] ) && '' !== $m[2] ? $m[2] : (string) get_option( 'date' === strtolower( $m[1] ) ? 'date_format' : 'time_format' );
			$value   = (string) wp_date( $pattern );
			if ( $esc_html || ( 'html' === $format && ! $url_encode ) ) {
				$value = esc_html( $value );
			}
			if ( $url_encode ) {
				$value = urlencode( $value );
			}
			// A date cannot contain "{" (the format excludes braces), so no merge-tag protection.
			return 'url' !== $format ? GFCommon::encode_shortcodes( $value ) : $value;
		},
		$text
	);
}
