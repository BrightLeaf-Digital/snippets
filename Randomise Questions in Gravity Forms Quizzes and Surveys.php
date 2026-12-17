<?php
/**
 * Randomise Questions in Gravity Forms Quizzes and Surveys
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Show each visitor the questions of a quiz, survey or test in a different order, or only a random
 * few of them, and keep the order each person saw with their entry.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * USAGE:
 * - Form Settings > Randomise questions:
 *   - Shuffle: off, only fields with the CSS class bld-random, or every question on the page.
 *   - Show at most: how many of those fields each visitor sees per page (0 = all).
 * - Shuffled fields trade places among themselves; other fields (headings, page breaks, fields
 *   without the class) stay where they are. Each page is shuffled on its own.
 * - The entry screen shows the order the person saw, in a "Question order" box.
 *
 * FEATURES:
 * - The order stays the same while the visitor moves between pages or fixes errors: it comes from
 *   a random seed signed by the server, so it cannot be chosen by editing the page.
 * - Questions left out of a visitor's few are not checked or saved.
 * - The order is saved with the entry (entry meta bld_random_order) for scoring and review.
 *
 * NOTES:
 * - "Every question" leaves out headings, HTML blocks, page breaks, hidden fields and CAPTCHA.
 * - Conditional logic that points to a question left out treats it as empty.
 * - Deleting the snippet removes the saved orders from entries.
 */

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good.
if ( isset( $snippet_id, $reason ) && class_exists( 'GFFormsModel' ) ) {
	global $wpdb;
	$bld_random_meta = GFFormsModel::get_entry_meta_table_name();
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$bld_random_meta} WHERE meta_key = %s", 'bld_random_order' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Gravity Forms.
}
// END GOCSM DELETE

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gform_form_settings_fields', 'bld_random_settings', 10, 2 );
		foreach ( [ 'gform_pre_render', 'gform_pre_validation', 'gform_pre_submission_filter' ] as $hook ) {
			add_filter( $hook, 'bld_random_apply', 50 );
		}
		add_filter( 'gform_form_tag', 'bld_random_form_tag', 10, 2 );
		add_action( 'gform_entry_created', 'bld_random_save', 10, 2 );
		add_filter( 'gform_entry_detail_meta_boxes', 'bld_random_meta_box', 10, 3 );
	}
);

/**
 * Adds the settings to Form Settings (gform_form_settings_fields).
 *
 * @param mixed $fields Settings sections.
 * @param mixed $form   Form.
 * @return mixed
 */
function bld_random_settings( $fields, $form ) {
	if ( ! is_array( $fields ) ) {
		return $fields;
	}
	$fields['bld_random'] = [
		'title'  => 'Randomise questions',
		'fields' => [
			[
				'name'          => 'bldRandomMode',
				'type'          => 'select',
				'label'         => 'Shuffle',
				'default_value' => '',
				'choices'       => [
					[
						'label' => 'Off',
						'value' => '',
					],
					[
						'label' => 'Fields with the CSS class bld-random',
						'value' => 'class',
					],
					[
						'label' => 'Every question on the page',
						'value' => 'all',
					],
				],
			],
			[
				'name'          => 'bldRandomShow',
				'type'          => 'text',
				'input_type'    => 'number',
				'label'         => 'Show at most (per page, 0 = all)',
				'default_value' => '0',
			],
		],
	];
	return $fields;
}

/** Field types never shuffled by "every question". */
function bld_random_skip_types() {
	return [ 'page', 'section', 'html', 'hidden', 'captcha', 'honeypot', 'total', 'shipping' ];
}

/**
 * Whether a field takes part in the shuffle.
 *
 * @param GF_Field $field Field.
 * @param string   $mode  class or all.
 * @return bool
 */
function bld_random_in( $field, $mode ) {
	if ( 'class' === $mode ) {
		return in_array( 'bld-random', preg_split( '/\s+/', (string) $field->cssClass ), true );
	}
	return 'all' === $mode && ! in_array( $field->type, bld_random_skip_types(), true ) && 'administrative' !== $field->visibility;
}

/**
 * The visitor's seed for a form: the signed one posted back, or a new one.
 *
 * @param int $form_id Form ID.
 * @return string
 */
function bld_random_seed( $form_id ) {
	static $seeds = [];
	if ( isset( $seeds[ $form_id ] ) ) {
		return $seeds[ $form_id ];
	}
	$posted = sanitize_text_field( wp_unslash( (string) ( $_POST[ 'bld_random_seed_' . $form_id ] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification -- the value is checked against its signature.
	$parts  = explode( '.', $posted );
	if ( 2 === count( $parts ) && hash_equals( hash_hmac( 'sha256', $form_id . '|' . $parts[0], wp_salt( 'nonce' ) ), $parts[1] ) ) {
		$seeds[ $form_id ] = $parts[0];
	} else {
		$seeds[ $form_id ] = wp_generate_password( 16, false );
	}
	return $seeds[ $form_id ];
}

/**
 * Shuffles the chosen fields within each page and leaves out those beyond "show at most"
 * (gform_pre_render, gform_pre_validation, gform_pre_submission_filter).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_random_apply( $form ) {
	$mode = is_array( $form ) ? (string) rgar( $form, 'bldRandomMode' ) : '';
	if ( '' === $mode || empty( $form['fields'] ) || ( is_admin() && ! wp_doing_ajax() ) ) {
		return $form;
	}
	$form_id = (int) $form['id'];
	$seed    = bld_random_seed( $form_id );
	$show    = max( 0, (int) rgar( $form, 'bldRandomShow' ) );
	$slots   = [];
	foreach ( array_values( $form['fields'] ) as $i => $field ) {
		if ( bld_random_in( $field, $mode ) ) {
			$slots[ (int) $field->pageNumber ][] = $i;
		}
	}
	$fields = array_values( $form['fields'] );
	$drop   = [];
	foreach ( $slots as $indexes ) {
		$group = array_map( static fn( $i ) => $fields[ $i ], $indexes );
		usort( $group, static fn( $a, $b ) => strcmp( hash_hmac( 'sha256', (string) $a->id, $seed ), hash_hmac( 'sha256', (string) $b->id, $seed ) ) );
		foreach ( $indexes as $n => $i ) {
			$fields[ $i ] = $group[ $n ];
			if ( $show && $n >= $show ) {
				$drop[ $i ] = true;
			}
		}
	}
	$form['fields']          = array_values( array_diff_key( $fields, $drop ) );
	$form['bld_random_seed'] = $seed;
	return $form;
}

/**
 * Carries the signed seed in the form (gform_form_tag).
 *
 * @param mixed $tag  Form tag.
 * @param mixed $form Form.
 * @return mixed
 */
function bld_random_form_tag( $tag, $form ) {
	if ( ! is_array( $form ) || '' === (string) rgar( $form, 'bldRandomMode' ) || ! is_string( $tag ) ) {
		return $tag;
	}
	$form_id = (int) $form['id'];
	$seed    = bld_random_seed( $form_id );
	return $tag . '<input type="hidden" name="bld_random_seed_' . $form_id . '" value="' . esc_attr( $seed . '.' . hash_hmac( 'sha256', $form_id . '|' . $seed, wp_salt( 'nonce' ) ) ) . '" />';
}

/**
 * Saves the order the visitor saw (gform_entry_created).
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form, as shuffled for this visitor.
 * @return void
 */
function bld_random_save( $entry, $form ) {
	$mode = is_array( $form ) ? (string) rgar( $form, 'bldRandomMode' ) : '';
	if ( '' === $mode || ! is_array( $entry ) ) {
		return;
	}
	$order = [];
	foreach ( (array) $form['fields'] as $field ) {
		if ( bld_random_in( $field, $mode ) ) {
			$order[] = (string) $field->id;
		}
	}
	gform_update_meta( (int) $entry['id'], 'bld_random_order', wp_json_encode( $order ), (int) $form['id'] );
}

/**
 * Shows the saved order on the entry screen (gform_entry_detail_meta_boxes).
 *
 * @param mixed $boxes Meta boxes.
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_random_meta_box( $boxes, $entry, $form ) {
	$order = json_decode( (string) gform_get_meta( (int) rgar( (array) $entry, 'id' ), 'bld_random_order' ), true );
	if ( ! is_array( $order ) || ! $order ) {
		return $boxes;
	}
	$boxes['bld_random'] = [
		'title'    => 'Question order',
		'context'  => 'side',
		'callback' => static function () use ( $order, $form ) {
			echo '<ol>';
			foreach ( $order as $id ) {
				$field = GFAPI::get_field( $form, $id );
				echo '<li>' . esc_html( $field ? wp_strip_all_tags( (string) $field->label ) : 'Field ' . $id ) . '</li>';
			}
			echo '</ol>';
		},
	];
	return $boxes;
}
