<?php
/**
 * Merge tag to retrieve GET parameters
 *
 * @wordpress
 * @gravityforms
 * @gravityview
 *
 * GOAL:
 * Creates a new merge tag-available anywhere, not just in standard Gravity Forms areas-that
 * retrieves the specified GET parameter.
 *
 * It will look for "parameter name" in the query strings of the URL and replace the merge tag with
 * the value for that paramater.
 *
 * NOTES:
 * - The value is HTML-escaped in page content, widgets and GravityView output, so a
 *   parameter cannot inject markup or break out of an HTML attribute. In Gravity Forms it
 *   follows the escaping Gravity Forms asks for: URL-encoded in URLs, HTML-escaped in HTML,
 *   and left as plain sanitized text where Gravity Forms escapes the value itself.
 */

if ( ! function_exists( 'bl_gogetthis_replace_tags' ) ) {
	/**
	 * Replaces placeholders in the given text with sanitized `$_GET` parameter values if they exist.
	 *
	 * This function looks for placeholders in the format `{gogetthis:parameter_name}` within the given text.
	 * It replaces them with the corresponding value from the `$_GET` global if the parameter exists,
	 * otherwise leaves the placeholders unchanged.
	 *
	 * @param string $text   The input text containing placeholders to be replaced.
	 * @param string $escape How to escape each value: 'html', 'url' or 'none'.
	 *
	 * @return string The processed text with placeholders replaced, or the original text if no replacements were made.
	 */
	function bl_gogetthis_replace_tags( $text, $escape = 'html' ) {
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return $text;
		}

		// Quick bail if tag is not present
		if ( false === strpos( $text, '{gogetthis:' ) ) {
			return $text;
		}

		return preg_replace_callback(
			'/\{gogetthis:([^}]+)\}/',
			function ( $matches ) use ( $escape ) {
				$param = trim( $matches[1] );

				// If parameter name is empty → empty string
				if ( '' === $param ) {
					return '';
				}

				$raw = sanitize_text_field( wp_unslash( $_GET[ $param ] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
				// If URL doesn't contain this parameter → empty string
				if ( empty( $raw ) ) {
					return '';
				}

				// Parameter exists → return sanitized value
				if ( is_array( $raw ) ) {
					$raw = implode( ',', $raw );
				}

				$raw = sanitize_text_field( $raw );

				if ( 'url' === $escape ) {
					return rawurlencode( $raw );
				}

				return 'none' === $escape ? $raw : esc_html( $raw );
			},
			$text
		);
	}
}

if ( ! function_exists( 'bl_gogetthis_replace_gf_tags' ) ) {
	/**
	 * Replaces {gogetthis:*} tags in Gravity Forms text, escaped the way Gravity Forms asks.
	 *
	 * @param string $text       The text being processed.
	 * @param array  $form       The form.
	 * @param array  $entry      The entry.
	 * @param bool   $url_encode Whether Gravity Forms wants values URL-encoded.
	 * @param bool   $esc_html   Whether Gravity Forms wants values HTML-escaped.
	 *
	 * @return string The processed text.
	 */
	function bl_gogetthis_replace_gf_tags( $text, $form = [], $entry = [], $url_encode = false, $esc_html = false ) {
		if ( $url_encode ) {
			return bl_gogetthis_replace_tags( $text, 'url' );
		}

		return bl_gogetthis_replace_tags( $text, $esc_html ? 'html' : 'none' );
	}
}

/**
 * 1) Apply in standard WordPress content contexts.
 */
add_filter( 'the_content', 'bl_gogetthis_replace_tags', 12 );
add_filter( 'the_excerpt', 'bl_gogetthis_replace_tags', 12 );
add_filter( 'widget_text', 'bl_gogetthis_replace_tags', 12 ); // Classic text widgets

// If you're using block widgets and want extra safety, you can also do:
add_filter( 'widget_block_content', 'bl_gogetthis_replace_tags', 12 );

/**
 * 2) Apply in Gravity Forms merge tag processing.
 *
 * This runs before GF replaces its own merge tags, so {gogetthis:*}
 * will work in:
 *  - field default values
 *  - confirmations
 *  - notifications
 *  - HTML fields, etc.
 */
add_filter( 'gform_pre_replace_merge_tags', 'bl_gogetthis_replace_gf_tags', 10, 5 );

/**
 * 3) Apply in GravityView field output.
 *
 * This lets you use {gogetthis:*} in GravityView Custom Content fields
 * and any other field output that passes through GravityView’s renderer.
 */
add_filter( 'gravityview/field_output/html', 'bl_gogetthis_replace_tags', 12, 1 );
