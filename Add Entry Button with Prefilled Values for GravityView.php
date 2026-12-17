<?php
/**
 * Add Entry Button with Prefilled Values for GravityView
 *
 * @gravityforms
 * @gravityview
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Put an "Add" button in a GravityView View that opens a form with values already filled in from
 * the entry, the signed-in user or the View's current search: add a payment to this client, log
 * a visit for this site, add a task in the project you are looking at.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - GravityView, where the button is placed (the shortcode also works on any page).
 *
 * USAGE:
 * - In a View, add a Custom Content field (or widget) with:
 *   [bld_gv_add page="/add-payment" form="5" label="Add payment" map="3={entry_id}; 4={Name:1}; 7=current_user:email"]
 * - page: the page that shows the form: a path on this site ("/apply"), a page ID, or a full
 *   address on this site.
 * - form: the ID of the form on that page. Required: the values fill in that form only.
 * - map: "form field ID = value", separated by semicolons. Values can use the entry's merge tags
 *   (GravityView fills them in first), plain text, or current_user: followed by email,
 *   display_name, login, first_name, last_name or ID. Input IDs such as 2.3 work for Name and
 *   Address fields; several Checkboxes or Multi Select choices are separated by commas.
 * - view_filters="1": also carry the View's current search (its filter_ boxes) into the fields
 *   with the same IDs on the form. The search comes from the address of the View page, which
 *   anyone can edit, so these values only fill fields the visitor can see and change: never
 *   Hidden fields or fields whose visibility is Hidden or Administrative.
 * - class="...": extra CSS classes for the button.
 *
 * FEATURES:
 * - The form needs no setup: no "Allow field to be populated dynamically", no parameter names.
 * - The values travel signed for the page and the form the button opens. A link someone edits,
 *   makes up, or points at another page or form fills in nothing, so a link sent by a stranger
 *   cannot slip values into hidden fields.
 * - Values are filled in as plain text; merge tags in them are not run on the form page.
 *
 * NOTES:
 * - Visitors can still change a filled-in value before they submit, as with any default.
 * - A page with a button built from current_user values should not be cached for everyone.
 * - Nothing is stored.
 */

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_shortcode( 'bld_gv_add', 'bld_gvadd_shortcode' );
		add_filter( 'gform_pre_render', 'bld_gvadd_prepare', 5 );
		add_filter( 'gform_pre_validation', 'bld_gvadd_prepare', 5 );
		add_filter( 'gform_pre_submission_filter', 'bld_gvadd_prepare', 5 );
		add_filter( 'gform_field_value', 'bld_gvadd_value', 10, 3 );
	}
);

/**
 * Signs the values of a link for the page and the form it opens, so they fill in no other form.
 * Mapped values and View search values are signed as separate groups, because only the mapped
 * ones come from the page author.
 *
 * @param int    $form_id Form the values are for.
 * @param array  $values  Mapped values by field or input ID.
 * @param array  $filters View search values by field or input ID.
 * @param string $target  "post:ID" of the page, or "path:/its/path" when it has no ID.
 * @return string
 */
function bld_gvadd_sign( $form_id, $values, $filters, $target ) {
	ksort( $values, SORT_STRING );
	ksort( $filters, SORT_STRING );
	return hash_hmac( 'sha256', 'bld_gvadd|' . $target . '|' . (int) $form_id . '|' . wp_json_encode( $values ) . '|' . wp_json_encode( $filters ), wp_salt( 'auth' ) );
}

/**
 * Where a link points, as signed: the page's post ID, or its path.
 *
 * @param string $url Address on this site.
 * @return string
 */
function bld_gvadd_target( $url ) {
	$id = url_to_postid( $url );
	return $id ? 'post:' . $id : 'path:' . untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
}

/**
 * The [bld_gv_add] shortcode.
 *
 * @param mixed $atts Attributes.
 * @return string
 */
function bld_gvadd_shortcode( $atts ) {
	$atts = shortcode_atts(
        [
			'page'         => '',
			'form'         => '',
			'label'        => 'Add',
			'map'          => '',
			'view_filters' => '',
			'class'        => '',
		],
		is_array( $atts ) ? $atts : [],
		'bld_gv_add'
        );
	$page = trim( (string) $atts['page'] );
	if ( ctype_digit( $page ) ) {
		$url = (string) get_permalink( (int) $page );
	} elseif ( str_starts_with( $page, '/' ) && ! str_starts_with( $page, '//' ) ) {
		$url = home_url( $page );
	} else {
		$url = wp_http_validate_url( $page ) && wp_parse_url( $page, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ? $page : '';
	}
	$form_id = absint( $atts['form'] );
	if ( '' === $url || ! $form_id ) {
		return '';
	}
	$values  = [];
	$filters = [];
	if ( ! empty( $atts['view_filters'] ) ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the View's own search, read only.
		foreach ( (array) $_GET as $key => $value ) {
			if ( is_string( $value ) && '' !== $value && preg_match( '/^filter_(\d+)(?:_(\d+))?$/', (string) $key, $m ) ) {
				$filters[ $m[1] . ( isset( $m[2] ) ? '.' . $m[2] : '' ) ] = mb_substr( sanitize_text_field( wp_unslash( $value ) ), 0, 500 );
			}
		}
	}
	$user = wp_get_current_user();
	$who  = [
		'email'        => 'user_email',
		'display_name' => 'display_name',
		'login'        => 'user_login',
		'first_name'   => 'first_name',
		'last_name'    => 'last_name',
		'id'           => 'ID',
	];
	// GravityView escapes the merge tag values it puts into the shortcode; read them back as text.
	foreach ( explode( ';', html_entity_decode( (string) $atts['map'], ENT_QUOTES ) ) as $pair ) {
		if ( ! preg_match( '/^\s*(\d+(?:\.\d+)?)\s*=(.*)$/s', $pair, $m ) ) {
			continue;
		}
		$value = trim( $m[2] );
		if ( preg_match( '/^current_user:(\w+)$/i', $value, $u ) ) {
			$prop  = $who[ strtolower( $u[1] ) ] ?? null;
			$value = $prop && $user->exists() ? (string) $user->get( $prop ) : '';
		}
		$values[ $m[1] ] = mb_substr( sanitize_text_field( $value ), 0, 500 );
	}
	$values  = array_slice( array_filter( $values, 'strlen' ), 0, 50, true );
	$filters = array_slice( array_filter( array_diff_key( $filters, $values ), 'strlen' ), 0, 50, true );
	if ( $values || $filters ) {
		$url = add_query_arg(
			[
				'bld_gvadd'      => array_map( 'rawurlencode', $values ),
				'bld_gvadd_f'    => array_map( 'rawurlencode', $filters ),
				'bld_gvadd_form' => $form_id,
				'bld_gvadd_sig'  => bld_gvadd_sign( $form_id, $values, $filters, bld_gvadd_target( $url ) ),
			],
			$url
		);
	}
	$class = implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', 'bld-gv-add button ' . $atts['class'] ) ) ) );
	return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '">' . esc_html( (string) $atts['label'] ) . '</a>';
}

/**
 * Values posted under one query parameter, by field or input ID.
 *
 * @param string $param Query parameter.
 * @return array
 */
function bld_gvadd_given( $param ) {
	$given = [];
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked by the signature; filled in as plain text.
	$raw = isset( $_GET[ $param ] ) && is_array( $_GET[ $param ] ) ? wp_unslash( $_GET[ $param ] ) : [];
	foreach ( $raw as $key => $value ) {
		if ( is_string( $value ) && preg_match( '/^\d+(?:\.\d+)?$/', (string) $key ) ) {
			$given[ (string) $key ] = $value;
		}
	}
	return $given;
}

/**
 * The signed values of the current request for a form: [ 'map' => [...], 'filters' => [...] ],
 * or an empty list when there are none or the signature does not hold for this page and form.
 *
 * @param int $form_id Form being shown or submitted.
 * @return array
 */
function bld_gvadd_values( $form_id ) {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- checked by the signature below.
	if ( ! isset( $_GET['bld_gvadd_sig'], $_GET['bld_gvadd_form'] ) || absint( $_GET['bld_gvadd_form'] ) !== (int) $form_id ) {
		return [];
	}
	$sig = sanitize_text_field( wp_unslash( (string) $_GET['bld_gvadd_sig'] ) );
	// phpcs:enable
	$given   = bld_gvadd_given( 'bld_gvadd' );
	$filters = bld_gvadd_given( 'bld_gvadd_f' );
	if ( ! $given && ! $filters ) {
		return [];
	}
	$path = untrailingslashit( (string) wp_parse_url( esc_url_raw( wp_unslash( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) ), PHP_URL_PATH ) );
	foreach ( array_filter( [ get_queried_object_id() ? 'post:' . get_queried_object_id() : '', 'path:' . $path ] ) as $target ) {
		if ( hash_equals( bld_gvadd_sign( $form_id, $given, $filters, $target ), $sig ) ) {
			return [
				'map'     => $given,
				'filters' => $filters,
			];
		}
	}
	return [];
}

/**
 * Whether a visitor sees and can change a field, so a View search value may fill it.
 *
 * @param GF_Field $field Field.
 * @return bool
 */
function bld_gvadd_visible( $field ) {
	return 'hidden' !== $field->get_input_type() && in_array( (string) $field->visibility, [ '', 'visible' ], true );
}

/**
 * The values a field may take from a signed link: all mapped values, plus View search values when
 * the visitor can see the field.
 *
 * @param array    $signed What bld_gvadd_values() returned.
 * @param GF_Field $field  Field.
 * @return array
 */
function bld_gvadd_for_field( $signed, $field ) {
	return bld_gvadd_visible( $field ) ? $signed['map'] + $signed['filters'] : $signed['map'];
}

/**
 * Lets the fields named in a signed link be filled in (gform_pre_render, gform_pre_validation,
 * gform_pre_submission_filter). The same change is made when the form is submitted, so Gravity
 * Forms treats those fields the same way both times.
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_gvadd_prepare( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) || empty( $form['id'] ) ) {
		return $form;
	}
	$signed = bld_gvadd_values( (int) $form['id'] );
	if ( ! $signed ) {
		return $form;
	}
	foreach ( $form['fields'] as $i => $field ) {
		if ( ! is_object( $field ) || in_array( $field->type, [ 'html', 'section', 'page', 'captcha' ], true ) ) {
			continue;
		}
		$values  = bld_gvadd_for_field( $signed, $field );
		$id      = (string) $field->id;
		$by_id   = array_key_exists( $id, $values );
		$inputs  = is_array( $field->inputs ) && ! in_array( $field->get_input_type(), [ 'checkbox' ], true ) ? $field->inputs : [];
		$any_sub = false;
		foreach ( $inputs as $input ) {
			$any_sub = $any_sub || array_key_exists( (string) $input['id'], $values );
		}
		if ( ! $by_id && ! $any_sub ) {
			continue;
		}
		// Gravity Forms shares field objects between renders in one request: change a copy.
		$field                    = clone $field;
		$field->allowsPrepopulate = true;
		if ( $any_sub ) {
			foreach ( $inputs as $n => $input ) {
				$inputs[ $n ]['name'] = 'bld_gvadd_' . str_replace( '.', '_', (string) $input['id'] );
			}
			$field->inputs = $inputs;
		} else {
			$field->inputName = 'bld_gvadd_' . $id;
		}
		$form['fields'][ $i ] = $field;
	}
	return $form;
}

/**
 * Supplies the signed value for a field this snippet set up (gform_field_value). A value typed into
 * the address bar under the same name is replaced.
 *
 * @param mixed $value Value found so far.
 * @param mixed $field Field.
 * @param mixed $name  Parameter name.
 * @return mixed
 */
function bld_gvadd_value( $value, $field = null, $name = '' ) {
	if ( ! is_string( $name ) || ! str_starts_with( $name, 'bld_gvadd_' ) ) {
		return $value;
	}
	$signed = is_object( $field ) ? bld_gvadd_values( (int) $field->formId ) : [];
	if ( ! $signed ) {
		return '';
	}
	$key    = str_replace( '_', '.', substr( $name, 10 ) );
	$values = bld_gvadd_for_field( $signed, $field );
	return $values[ $key ] ?? '';
}
