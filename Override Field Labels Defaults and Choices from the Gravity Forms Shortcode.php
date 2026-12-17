<?php
/**
 * Override Field Labels Defaults and Choices from the Gravity Forms Shortcode
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Reuse one form on many pages: each page's shortcode can change field labels, default values,
 * placeholders and choices, so one "Register" form serves every event.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_SCPROPS_ALLOWED`: the field properties a shortcode may change. Default: label,
 *   defaultValue, placeholder, choices. Also available: description, cssClass, isRequired,
 *   maxLength. Anything else is ignored.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Add bld_props to the shortcode: field ID, a dot, the property, "=", the value; separate
 *   several with semicolons:
 *   [gravityform id="3" bld_props="3.label=Your name; 4.defaultValue=Jerusalem; 5.choices=Red|Green|Blue"]
 * - choices: the choices separated by "|" (each choice's value is its text).
 * - isRequired: yes or no. maxLength: a number. cssClass: class names separated by spaces.
 *
 * FEATURES:
 * - The changes travel with the form in a signed hidden input, so the next page of a multi-page
 *   form, a failed validation, the saved entry and the notifications see the same fields. The
 *   signature covers the form, the page the form is embedded on and every change, so a changed
 *   or forged value, or one copied from another page's form, is ignored.
 * - Choices are checked against the changed list when the form is submitted.
 * - Values are stored as plain text: no markup.
 *
 * NOTES:
 * - Choices are not changed on fields with prices, so totals stay right.
 * - Entry screens show the form's own labels; only the page, submission and notifications change.
 * - Nothing is stored.
 */

// === BEGIN CONFIG ===
/**
 * Properties a shortcode may change.
 *
 * @config array Field properties a shortcode may override
 */
const BLD_SCPROPS_ALLOWED = [ 'label', 'defaultValue', 'placeholder', 'choices' ];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_filter( 'shortcode_atts_gravityforms', 'bld_scprops_read', 10, 4 );
		add_filter( 'gform_pre_render', 'bld_scprops_render', 5 );
		add_filter( 'gform_pre_validation', 'bld_scprops_posted', 5 );
		add_filter( 'gform_pre_submission_filter', 'bld_scprops_posted', 5 );
		add_filter( 'gform_form_tag', 'bld_scprops_tag', 10, 2 );
		add_filter( 'gform_get_form_filter', 'bld_scprops_done', 10, 2 );
	}
);

/**
 * Holds the changes waiting for the next render of each form, and those in use.
 *
 * @return array{pending: array, current: array}
 */
function &bld_scprops_state() {
	static $state = [
		'pending' => [],
		'current' => [],
	];
	return $state;
}

/**
 * Reads bld_props from a [gravityform] shortcode (shortcode_atts_gravityforms).
 *
 * @param mixed $out       Cleaned attributes.
 * @param mixed $pairs     Defaults.
 * @param mixed $atts      Raw attributes.
 * @param mixed $shortcode Shortcode.
 * @return mixed
 */
function bld_scprops_read( $out, $pairs = [], $atts = [], $shortcode = '' ) {
	if ( ! is_array( $out ) || ( ! empty( $out['action'] ) && 'form' !== $out['action'] ) ) {
		return $out;
	}
	$id      = $out['id'] ?: rgar( (array) $out, 'name' );
	$form_id = is_numeric( $id ) ? (int) $id : (int) GFFormsModel::get_form_id( (string) $id );
	if ( ! $form_id ) {
		return $out;
	}
	$state                        = &bld_scprops_state();
	$state['pending'][ $form_id ] = bld_scprops_parse( (string) rgar( (array) $atts, 'bld_props' ) );
	// Gravity Forms keeps the first render of a form for the rest of the page; start fresh for this one.
	GFFormDisplay::flush_cached_forms( $form_id . '_form_display' );
	GFFormDisplay::flush_cached_forms( $form_id . '_form_config' );
	return $out;
}

/**
 * Turns "3.label=Name; 5.choices=A|B" into [ 3 => [ 'label' => 'Name' ], 5 => [ 'choices' => [ 'A', 'B' ] ] ],
 * keeping allowed properties only and cleaning each value for its type.
 *
 * @param string $text Attribute value.
 * @return array
 */
function bld_scprops_parse( $text ) {
	$allowed = array_intersect( (array) BLD_SCPROPS_ALLOWED, [ 'label', 'description', 'placeholder', 'defaultValue', 'choices', 'cssClass', 'isRequired', 'maxLength' ] );
	$props   = [];
	foreach ( explode( ';', html_entity_decode( $text, ENT_QUOTES ) ) as $pair ) {
		if ( ! preg_match( '/^\s*(\d+)\.([A-Za-z]+)\s*=(.*)$/s', $pair, $m ) || ! in_array( $m[2], $allowed, true ) ) {
			continue;
		}
		$value = trim( $m[3] );
		switch ( $m[2] ) {
			case 'choices':
				$value = array_slice( array_values( array_filter( array_map( static fn( $c ) => sanitize_text_field( $c ), explode( '|', $value ) ), 'strlen' ) ), 0, 200 );
				break;
			case 'cssClass':
				$value = implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', $value ) ) ) );
				break;
			case 'isRequired':
				$value = in_array( strtolower( $value ), [ '1', 'yes', 'true' ], true );
				break;
			case 'maxLength':
				$value = absint( $value );
				break;
			default:
				$value = sanitize_text_field( $value );
		}
		$props[ (int) $m[1] ][ $m[2] ] = $value;
	}
	return $props;
}

/**
 * The page the form is embedded on: the post ID of the address being shown, or for an AJAX
 * submission the address Gravity Forms posts with it. 0 when the address is not a single post.
 *
 * @return int
 */
function bld_scprops_page_id() {
	static $page_id = null;
	if ( null === $page_id ) {
		if ( wp_doing_ajax() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Gravity Forms checks the AJAX nonce; this only picks the page to compare.
			$url = isset( $_POST['current_page_url'] ) ? esc_url_raw( wp_unslash( (string) $_POST['current_page_url'] ) ) : '';
		} else {
			$url = home_url( esc_url_raw( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) ) );
		}
		$page_id = '' !== $url ? (int) url_to_postid( $url ) : 0;
	}
	return $page_id;
}

/**
 * Signs the changes for one form on one page.
 *
 * @param int   $form_id Form ID.
 * @param array $props   Changes.
 * @return string payload.signature
 */
function bld_scprops_sign( $form_id, $props ) {
	$payload = rtrim( strtr( base64_encode( (string) wp_json_encode( $props ) ), '+/', '-_' ), '=' );
	return $payload . '.' . bld_scprops_hmac( $form_id, $payload );
}

/**
 * The signature of a payload for this form on the current page.
 *
 * @param int    $form_id Form ID.
 * @param string $payload Encoded changes.
 * @return string
 */
function bld_scprops_hmac( $form_id, $payload ) {
	return hash_hmac( 'sha256', 'bld_scprops|' . (int) $form_id . '|' . bld_scprops_page_id() . '|' . $payload, wp_salt( 'auth' ) );
}

/**
 * The changes posted with a submission of this form, if the signature holds.
 *
 * @param int $form_id Form ID.
 * @return array|null
 */
function bld_scprops_from_post( $form_id ) {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- the value is checked by its signature.
	if ( (int) rgpost( 'gform_submit' ) !== (int) $form_id || ! isset( $_POST['bld_scprops'] ) ) {
		return null;
	}
	$parts = explode( '.', sanitize_text_field( wp_unslash( (string) $_POST['bld_scprops'] ) ) );
	// phpcs:enable
	if ( 2 !== count( $parts ) || ! hash_equals( bld_scprops_hmac( $form_id, $parts[0] ), $parts[1] ) ) {
		return null;
	}
	$props = json_decode( (string) base64_decode( strtr( $parts[0], '-_', '+/' ) ), true );
	return is_array( $props ) ? $props : null;
}

/**
 * Applies changes to the form's fields.
 *
 * @param array $form  Form.
 * @param array $props Changes by field ID.
 * @return array
 */
function bld_scprops_apply( $form, $props ) {
	if ( empty( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
		return $form;
	}
	foreach ( $form['fields'] as $i => $field ) {
		$changes = $props[ (int) $field->id ] ?? null;
		if ( ! is_array( $changes ) || ! is_object( $field ) ) {
			continue;
		}
		// Gravity Forms shares field objects between renders in one request: change a copy.
		$field                = clone $field;
		$form['fields'][ $i ] = $field;
		foreach ( $changes as $prop => $value ) {
			if ( 'choices' === $prop ) {
				if ( ! is_array( $field->choices ) || ! empty( $field->enablePrice ) || ! $value ) {
					continue;
				}
				$field->choices = array_map(
                    static fn( $text ) => [
						'text'       => (string) $text,
						'value'      => (string) $text,
						'isSelected' => false,
						'price'      => '',
					],
                    (array) $value
                    );
				if ( 'checkbox' === $field->get_input_type() ) {
					$inputs = [];
					$n      = 0;
					foreach ( $field->choices as $choice ) {
						++$n;
						if ( 0 === $n % 10 ) {
							++$n; // Gravity Forms skips input numbers ending in 0.
						}
						$inputs[] = [
							'id'    => $field->id . '.' . $n,
							'label' => $choice['text'],
							'name'  => '',
						];
					}
					$field->inputs = $inputs;
				}
				continue;
			}
			$field->{$prop} = $value;
		}
	}
	return $form;
}

/**
 * Applies the shortcode's (or the posted) changes before the form is shown (gform_pre_render).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_scprops_render( $form ) {
	if ( ! is_array( $form ) || empty( $form['id'] ) ) {
		return $form;
	}
	$form_id = (int) $form['id'];
	$state   = &bld_scprops_state();
	$props   = bld_scprops_from_post( $form_id ) ?? ( $state['pending'][ $form_id ] ?? [] );
	if ( ! $props ) {
		unset( $state['current'][ $form_id ] );
		return $form;
	}
	$state['current'][ $form_id ] = $props;
	return bld_scprops_apply( $form, $props );
}

/**
 * Applies the posted changes during a submission (gform_pre_validation, gform_pre_submission_filter).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_scprops_posted( $form ) {
	if ( ! is_array( $form ) || empty( $form['id'] ) ) {
		return $form;
	}
	$props = bld_scprops_from_post( (int) $form['id'] );
	return $props ? bld_scprops_apply( $form, $props ) : $form;
}

/**
 * Adds the signed changes to the form (gform_form_tag).
 *
 * @param mixed $tag  Form tag.
 * @param mixed $form Form.
 * @return mixed
 */
function bld_scprops_tag( $tag, $form = [] ) {
	$form_id = (int) rgar( (array) $form, 'id' );
	$state   = &bld_scprops_state();
	if ( ! $form_id || empty( $state['current'][ $form_id ] ) ) {
		return $tag;
	}
	return $tag . '<input type="hidden" name="bld_scprops" value="' . esc_attr( bld_scprops_sign( $form_id, $state['current'][ $form_id ] ) ) . '">';
}

/**
 * Forgets one shortcode's changes once its form is built (gform_get_form_filter).
 *
 * @param mixed $html Form markup.
 * @param mixed $form Form.
 * @return mixed
 */
function bld_scprops_done( $html, $form = [] ) {
	$form_id = (int) rgar( (array) $form, 'id' );
	$state   = &bld_scprops_state();
	unset( $state['pending'][ $form_id ], $state['current'][ $form_id ] );
	return $html;
}
