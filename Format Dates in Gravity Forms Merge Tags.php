<?php
/**
 * Format Dates in Gravity Forms Merge Tags
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Show a Date field, or the entry's created, updated or payment date, in any date format inside
 * notifications, confirmations and anywhere else merge tags work.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - None.
 *
 * USAGE:
 * - Add `:format:` and a PHP date format after the merge tag:
 *   - `{Event date:3:format:l, F j, Y}` gives "Tuesday, March 4, 2027".
 *   - `{date_created:format:j M Y H:i}` gives the submission time in the site's time zone.
 *   - `{date_updated:format:Y-m-d}` and `{payment_date:format:d/m/Y}` work the same way.
 * - Month and day names follow the site language.
 *
 * FEATURES:
 * - Escaped for where it is used: HTML, plain text or a URL.
 * - Entry dates are stored in UTC and shown in the site's time zone. Date field values are
 *   calendar dates and are never shifted.
 * - An empty or unreadable date gives an empty result.
 *
 * NOTES:
 * - Part of "Merge Tag Toolkit for Gravity Forms". It stands down while that suite runs its
 *   "date_format" module.
 */

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_MERGETAGS_ACTIVE' ) && function_exists( 'bld_mergetags_module_enabled' ) && bld_mergetags_module_enabled( 'date_format' ) ) {
			return;
		}
		add_filter( 'gform_pre_replace_merge_tags', 'bld_mergetagslite_1_replace', 10, 7 );
	},
	6
);

/**
 * Formats a value for the place the merge tag is used, like Gravity Forms 3.2.3 does for its
 * own values. A formatted date cannot contain "{" (the format excludes braces), so no merge-tag
 * protection is needed; Gravity Forms skips its final decoding when no "{" is left.
 *
 * @param string $value      Value.
 * @param bool   $url_encode URL context.
 * @param bool   $esc_html   HTML escaping requested.
 * @param string $format     html, text or url.
 * @return string
 */
function bld_mergetagslite_1_out( $value, $url_encode, $esc_html, $format ) {
	if ( $esc_html || ( 'html' === $format && ! $url_encode ) ) {
		$value = esc_html( $value );
	}
	if ( $url_encode ) {
		$value = urlencode( $value );
	}
	return 'url' !== $format ? GFCommon::encode_shortcodes( $value ) : $value;
}

/**
 * Formats one date. Field values are calendar dates; entry dates are UTC date-times.
 *
 * @param string $raw      Stored value.
 * @param string $pattern  PHP date format.
 * @param bool   $is_utc   Stored as UTC date-time.
 * @return string
 */
function bld_mergetagslite_1_format( $raw, $pattern, $is_utc ) {
	$raw = trim( (string) $raw );
	if ( '' === $raw || '' === $pattern ) {
		return '';
	}
	if ( $is_utc ) {
		$time = strtotime( $raw . ' UTC' );
		return false === $time ? '' : (string) wp_date( $pattern, $time );
	}
	$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $raw, wp_timezone() );
	return $date ? (string) wp_date( $pattern, $date->getTimestamp(), wp_timezone() ) : '';
}

/**
 * Replaces the date tags before Gravity Forms handles the rest.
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
function bld_mergetagslite_1_replace( $text, $form, $entry, $url_encode, $esc_html, $nl2br, $format ) {
	if ( ! is_string( $text ) || false === stripos( $text, ':format:' ) || ! is_array( $entry ) ) {
		return $text;
	}
	return (string) preg_replace_callback(
		'/{(?:([^{}:]*):(\d+)|(date_created|date_updated|payment_date)):format:([^{}]+)}/i',
		static function ( $m ) use ( $form, $entry, $url_encode, $esc_html, $format ) {
			if ( '' !== $m[2] ) {
				$field = is_array( $form ) ? GFAPI::get_field( $form, (int) $m[2] ) : null;
				if ( ! $field || 'date' !== $field->get_input_type() ) {
					return $m[0];
				}
				$value = bld_mergetagslite_1_format( rgar( $entry, $m[2] ), $m[4], false );
			} else {
				$value = bld_mergetagslite_1_format( rgar( $entry, strtolower( $m[3] ) ), $m[4], true );
			}
			return bld_mergetagslite_1_out( $value, $url_encode, $esc_html, $format );
		},
		$text
	);
}
