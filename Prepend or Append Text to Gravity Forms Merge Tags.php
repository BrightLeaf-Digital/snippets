<?php
/**
 * Prepend or Append Text to Gravity Forms Merge Tags
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Add text before or after a field's merge tag only when the field has a value, so empty
 * fields leave no stray labels or punctuation behind.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - None.
 *
 * USAGE:
 * - Add `:before[...]` and/or `:after[...]` to a field merge tag:
 *   - `{Phone:4:before[Phone: ]}` gives "Phone: 555-0100", or nothing when Phone is empty.
 *   - `{Company:6:before[ at ]:after[.]}` gives " at Acme." or nothing.
 *   - Gravity Forms modifiers still work in front: `{Plan:7:value:before[Plan code: ]}`.
 * - The text inside the brackets cannot contain "]" or "}".
 *
 * FEATURES:
 * - The added text is escaped for where it is used: HTML, plain text or a URL.
 * - Works in notifications, confirmations, and anywhere else Gravity Forms replaces merge tags.
 *
 * NOTES:
 * - Part of "Merge Tag Toolkit for Gravity Forms". It stands down while that suite runs its
 *   "prepend_append" module.
 */

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_MERGETAGS_ACTIVE' ) && function_exists( 'bld_mergetags_module_enabled' ) && bld_mergetags_module_enabled( 'prepend_append' ) ) {
			return;
		}
		add_filter( 'gform_pre_replace_merge_tags', 'bld_mergetagslite_2_replace', 10, 7 );
	},
	6
);

/**
 * Formats added text for the place the merge tag is used. The text cannot contain "{" or "}"
 * (the tag syntax excludes them), so it never forms a merge tag.
 *
 * @param string $value      Text.
 * @param bool   $url_encode URL context.
 * @param bool   $esc_html   HTML escaping requested.
 * @param string $format     html, text or url.
 * @return string
 */
function bld_mergetagslite_2_out( $value, $url_encode, $esc_html, $format ) {
	if ( $esc_html || ( 'html' === $format && ! $url_encode ) ) {
		$value = esc_html( $value );
	}
	if ( $url_encode ) {
		$value = urlencode( $value );
	}
	return 'url' !== $format ? GFCommon::encode_shortcodes( $value ) : $value;
}

/**
 * Replaces tags that carry before/after text.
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
function bld_mergetagslite_2_replace( $text, $form, $entry, $url_encode, $esc_html, $nl2br, $format ) {
	if ( ! is_string( $text ) || ( false === stripos( $text, ':before[' ) && false === stripos( $text, ':after[' ) ) || ! is_array( $form ) ) {
		return $text;
	}
	return (string) preg_replace_callback(
		'/{([^{}:]*):(\d+(?:\.\d+)?)((?::[^{}:\[\]]+)*?)((?::(?:before|after)\[[^\]{}]*\])+)}/i',
		static function ( $m ) use ( $form, $entry, $url_encode, $esc_html, $nl2br, $format ) {
			// Render the plain tag (with any of its own modifiers) once to see whether it is empty.
			$inner = GFCommon::replace_variables( '{' . $m[1] . ':' . $m[2] . $m[3] . '}', $form, $entry, $url_encode, $esc_html, $nl2br, $format );
			if ( '' === trim( wp_strip_all_tags( html_entity_decode( (string) $inner, ENT_QUOTES ) ) ) ) {
				return '';
			}
			preg_match_all( '/:(before|after)\[([^\]{}]*)\]/i', $m[4], $parts, PREG_SET_ORDER );
			$before = '';
			$after  = '';
			foreach ( $parts as $part ) {
				if ( 'before' === strtolower( $part[1] ) ) {
					$before = $part[2];
				} else {
					$after = $part[2];
				}
			}
			// Hand the plain tag back to Gravity Forms so its value gets Gravity Forms' own escaping
			// and merge-tag protection in the same pass.
			return bld_mergetagslite_2_out( $before, $url_encode, $esc_html, $format )
				. '{' . $m[1] . ':' . $m[2] . $m[3] . '}'
				. bld_mergetagslite_2_out( $after, $url_encode, $esc_html, $format );
		},
		$text
	);
}
