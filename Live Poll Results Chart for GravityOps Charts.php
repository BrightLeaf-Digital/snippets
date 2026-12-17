<?php
/**
 * Live Poll Results Chart for GravityOps Charts
 *
 * @gravityforms
 * @gravityops
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Turn any choice question into a poll: a live chart of the votes, with each choice's count and
 * share, shown on any page and to the voter right after they vote, with their own choice marked.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - GravityOps Charts 1.2 or later.
 *
 * CONFIGURATION:
 * - `BLD_GO_POLL_LABEL`: how each choice is labelled. {choice}, {votes} and {percent} are
 *   replaced.
 * - `BLD_GO_POLL_YOURS`: added to the label of the visitor's own choice on the confirmation.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and survive
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Form Settings > "Poll results": choose the poll question (a radio, drop-down or checkbox
 *   field, including Polls add-on fields), the chart style, and whether to
 *   - show the results on the confirmation, right after the visitor votes, and
 *   - let anyone see the results chart for this question.
 * - On any page:
 *       [gravityops_chart form_id="3" poll="5" title="What should we build next?"]
 *   `poll` is the question's field ID. chart_type can be horizontal_bar (the default), bar, pie
 *   or donut. Every other [gravityops_chart] attribute still works (title, height, start_date,
 *   end_date, filters).
 *
 * FEATURES:
 * - Counts every vote in the chart's date range and filters, with no 5,000 entry limit, and
 *   never from the cache, so the numbers are live.
 * - Each choice shows its votes and its share of the voters; the total shows under the title.
 * - On the confirmation, the voter's choice is drawn stronger and labelled. Works with AJAX
 *   forms.
 * - A poll chart is public only when the form says so (or on the voter's own confirmation);
 *   otherwise the chart's usual access rules apply.
 *
 * FILTERS:
 * - `bld_go_poll_counts` ( array $counts, array $form, GF_Field $field, array $criteria ): votes
 *   per choice value, before the chart is drawn.
 *
 * NOTES:
 * - Answers that match no choice (for example an "other" text) are left out of the chart.
 * - For checkbox questions a voter can pick several choices, so the shares can add up to more
 *   than 100%.
 * - GravityOps Charts shows "No data found for this chart." when no entries match, before this
 *   snippet can draw the poll.
 */

// === BEGIN CONFIG ===
/**
 * Choice label.
 *
 * @config string Label for each choice; {choice}, {votes} and {percent} are replaced
 */
const BLD_GO_POLL_LABEL = '{choice}: {votes} ({percent}%)';

/**
 * Own vote marker.
 *
 * @config string Added to the visitor's own choice on the confirmation
 */
const BLD_GO_POLL_YOURS = 'your vote';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		add_filter( 'gform_form_settings_fields', 'bld_go_poll_settings', 10, 2 );
		add_filter( 'gravityops_charts_shortcode_atts', 'bld_go_poll_atts', 10, 3 );
		add_filter( 'gform_confirmation', 'bld_go_poll_confirmation', 20, 4 );
		add_action( 'gform_enqueue_scripts', 'bld_go_poll_enqueue', 10, 2 );
	}
);

/**
 * Adds the "Poll results" section to Form Settings (gform_form_settings_fields).
 *
 * @param mixed $fields Settings sections.
 * @param mixed $form   Form.
 * @return mixed
 */
function bld_go_poll_settings( $fields, $form ) {
	if ( ! is_array( $fields ) || ! is_array( $form ) ) {
		return $fields;
	}
	$choices = [
		[
			'label' => 'Not a poll',
			'value' => '',
		],
	];
	foreach ( (array) rgar( $form, 'fields' ) as $field ) {
		if ( bld_go_poll_is_choice_field( $field ) ) {
			$choices[] = [
				'label' => wp_strip_all_tags( (string) $field->label ) . ' (ID ' . $field->id . ')',
				'value' => (string) $field->id,
			];
		}
	}
	$fields['bld_go_poll'] = [
		'title'  => 'Poll results',
		'fields' => [
			[
				'name'    => 'bldPollField',
				'type'    => 'select',
				'label'   => 'Poll question',
				'choices' => $choices,
			],
			[
				'name'          => 'bldPollStyle',
				'type'          => 'select',
				'label'         => 'Chart style',
				'default_value' => 'horizontal_bar',
				'choices'       => [
					[
						'label' => 'Horizontal bars',
						'value' => 'horizontal_bar',
					],
					[
						'label' => 'Bars',
						'value' => 'bar',
					],
					[
						'label' => 'Donut',
						'value' => 'donut',
					],
					[
						'label' => 'Pie',
						'value' => 'pie',
					],
				],
			],
			[
				'name'    => 'bldPollOptions',
				'type'    => 'checkbox',
				'label'   => 'Show results',
				'choices' => [
					[
						'label' => 'On the confirmation, right after the visitor votes',
						'name'  => 'bldPollConfirm',
					],
					[
						'label' => 'To anyone, wherever the results chart is placed',
						'name'  => 'bldPollPublic',
					],
				],
			],
		],
	];
	return $fields;
}

/**
 * Whether a field is a single or multiple choice question.
 *
 * @param mixed $field Field.
 * @return bool
 */
function bld_go_poll_is_choice_field( $field ) {
	return $field instanceof GF_Field && ! empty( $field->choices ) && in_array( $field->get_input_type(), [ 'radio', 'select', 'checkbox' ], true );
}

/**
 * The poll chart being drawn, or the confirmation about to draw one.
 *
 * @param array|null|false $set Value to store, null to clear, false to read.
 * @param string           $key 'chart' or 'confirmation'.
 * @return array|null
 */
function bld_go_poll_state( $set = false, $key = 'chart' ) {
	static $state = [];
	if ( false !== $set ) {
		$state[ $key ] = $set;
	}
	return $state[ $key ] ?? null;
}

/**
 * Reads poll="..." from the shortcode and sets up the chart (gravityops_charts_shortcode_atts).
 *
 * @param mixed $atts     Attributes after shortcode_atts.
 * @param mixed $raw      Attributes as written.
 * @param mixed $defaults Chart defaults.
 * @return mixed
 */
function bld_go_poll_atts( $atts, $raw = [], $defaults = [] ) {
	// Each chart starts clean, so a chart that stopped early never leaves its hooks to the next.
	remove_filter( 'gravityops_charts_search_criteria', 'bld_go_poll_criteria', 999 );
	remove_filter( 'gravityops_charts_chart_config', 'bld_go_poll_config', 10 );
	bld_go_poll_state( null );
	$raw = is_array( $raw ) ? $raw : [];
	if ( ! is_array( $atts ) || ! isset( $raw['poll'] ) ) {
		return $atts;
	}
	$form  = GFAPI::get_form( absint( rgar( $raw, 'form_id' ) ) );
	$field = $form ? GFAPI::get_field( $form, absint( $raw['poll'] ) ) : null;
	if ( ! bld_go_poll_is_choice_field( $field ) ) {
		error_log( '[bld-go-poll] poll="' . sanitize_text_field( (string) $raw['poll'] ) . '" is not a choice field on form ' . absint( rgar( $raw, 'form_id' ) ) . '; the chart is drawn as written.' );
		return $atts;
	}
	$confirm            = bld_go_poll_state( false, 'confirmation' );
	$confirm            = ( $confirm && (int) $confirm['form'] === (int) $form['id'] && (int) $confirm['field'] === (int) $field->id ) ? $confirm : null;
	$type               = strtolower( (string) rgar( $raw, 'chart_type' ) );
	$type               = in_array( $type, [ 'horizontal_bar', 'bar', 'pie', 'donut' ], true ) ? $type : 'horizontal_bar';
	$atts['chart_type'] = $type;
	if ( in_array( $type, [ 'pie', 'donut' ], true ) ) {
		$atts['section'] = (string) $field->id;
	} else {
		$atts['x_axis'] = (string) $field->id;
	}
	$is_public = $confirm || ( rgar( $form, 'bldPollPublic' ) && (string) rgar( $form, 'bldPollField' ) === (string) $field->id );
	if ( $is_public && ! isset( $raw['access'] ) && ! isset( $raw['capability'] ) ) {
		$atts['access'] = 'public';
	}
	bld_go_poll_state(
		[
			'field'    => (int) $field->id,
			'mine'     => $confirm ? (array) $confirm['mine'] : [],
			'criteria' => null,
		]
	);
	// The config filter also keeps GravityOps Charts from caching this chart, so it stays live.
	add_filter( 'gravityops_charts_search_criteria', 'bld_go_poll_criteria', 999, 2 );
	add_filter( 'gravityops_charts_chart_config', 'bld_go_poll_config', 10, 4 );
	return $atts;
}

/**
 * Keeps the chart's final search criteria (gravityops_charts_search_criteria, last).
 *
 * @param mixed $criteria Search criteria.
 * @param mixed $atts     Parsed attributes.
 * @return mixed
 */
function bld_go_poll_criteria( $criteria, $atts = [] ) {
	$state = bld_go_poll_state();
	if ( $state && is_array( $criteria ) ) {
		$state['criteria'] = $criteria;
		bld_go_poll_state( $state );
	}
	return $criteria;
}

/**
 * Votes per choice value among the entries the chart covers, with no entry cap.
 *
 * @param array    $form     Form.
 * @param GF_Field $field    Poll field.
 * @param array    $criteria Chart search criteria.
 * @return array{votes: array<string,int>, voters: int}
 */
function bld_go_poll_count( $form, $field, $criteria ) {
	global $wpdb;
	$votes = [];
	foreach ( $field->choices as $choice ) {
		$votes[ (string) rgar( $choice, 'value' ) ] = 0;
	}
	$ids    = array_map( 'intval', (array) GFAPI::get_entry_ids( (int) $form['id'], $criteria ) );
	$table  = GFFormsModel::get_entry_meta_table_name();
	$multi  = 'checkbox' === $field->get_input_type();
	$voters = [];
	foreach ( array_chunk( $ids, 2000 ) as $chunk ) {
		$in   = implode( ',', $chunk );
		$rows = $multi
			? $wpdb->get_results( $wpdb->prepare( "SELECT entry_id, meta_value FROM {$table} WHERE entry_id IN ({$in}) AND meta_key LIKE %s AND meta_value <> ''", $wpdb->esc_like( $field->id . '.' ) . '%' ), ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer IDs and the Gravity Forms table name.
			: $wpdb->get_results( $wpdb->prepare( "SELECT entry_id, meta_value FROM {$table} WHERE entry_id IN ({$in}) AND meta_key = %s AND meta_value <> ''", (string) $field->id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
		foreach ( (array) $rows as $row ) {
			$key = bld_go_poll_choice_key( $field, (string) $row['meta_value'] );
			if ( null !== $key ) {
				++$votes[ $key ];
				$voters[ (int) $row['entry_id'] ] = true;
			}
		}
	}
	return [
		'votes'  => (array) apply_filters( 'bld_go_poll_counts', $votes, $form, $field, $criteria ),
		'voters' => count( $voters ),
	];
}

/**
 * The choice a stored answer belongs to: its value, or (for older entries) its decoded text.
 *
 * @param GF_Field $field Poll field.
 * @param string   $value Stored answer.
 * @return string|null Choice value, or null when the answer matches no choice.
 */
function bld_go_poll_choice_key( $field, $value ) {
	$plain = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$match = null;
	foreach ( $field->choices as $choice ) {
		$key = (string) rgar( $choice, 'value' );
		if ( $key === $value ) {
			return $key;
		}
		if ( null === $match && ( html_entity_decode( $key, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === $plain || html_entity_decode( (string) rgar( $choice, 'text' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === $plain ) ) {
			$match = $key;
		}
	}
	return $match;
}

/**
 * Draws the votes (gravityops_charts_chart_config).
 *
 * @param mixed $config  Chart.js config.
 * @param mixed $atts    Parsed attributes.
 * @param mixed $entries Entries the chart read.
 * @param mixed $form    Form.
 * @return mixed
 */
function bld_go_poll_config( $config, $atts = [], $entries = [], $form = [] ) {
	remove_filter( 'gravityops_charts_search_criteria', 'bld_go_poll_criteria', 999 );
	remove_filter( 'gravityops_charts_chart_config', 'bld_go_poll_config', 10 );
	$state = bld_go_poll_state();
	bld_go_poll_state( null );
	$field = ( $state && is_array( $form ) ) ? GFAPI::get_field( $form, $state['field'] ) : null;
	if ( ! is_array( $config ) || ! bld_go_poll_is_choice_field( $field ) || ! is_array( $state['criteria'] ) ) {
		return $config;
	}
	$count  = bld_go_poll_count( $form, $field, $state['criteria'] );
	$mine   = array_map( 'strval', $state['mine'] );
	$round  = in_array( $config['type'] ?? '', [ 'pie', 'doughnut' ], true );
	$labels = [];
	$data   = [];
	$fill   = [];
	$offset = [];
	foreach ( $field->choices as $choice ) {
		$key      = (string) rgar( $choice, 'value' );
		$votes    = (int) ( $count['votes'][ $key ] ?? 0 );
		$percent  = $count['voters'] ? (int) round( 100 * $votes / $count['voters'] ) : 0;
		$label    = strtr(
			BLD_GO_POLL_LABEL,
			[
				'{choice}'  => html_entity_decode( wp_strip_all_tags( (string) rgar( $choice, 'text' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'{votes}'   => number_format_i18n( $votes ),
				'{percent}' => (string) $percent,
			]
		);
		$is_mine  = in_array( $key, $mine, true );
		$labels[] = $is_mine ? $label . ' - ' . BLD_GO_POLL_YOURS : $label;
		$data[]   = $votes;
		$fill[]   = $is_mine || ! $mine ? 'rgba(151, 91, 229, 0.9)' : 'rgba(151, 91, 229, 0.3)';
		$offset[] = $is_mine ? 16 : 0;
	}
	if ( $round && ! $mine ) {
		$fill = []; // GravityOps Charts colours each slice itself.
	}
	$dataset = [
		'label' => 'Votes',
		'data'  => $data,
	];
	if ( $fill ) {
		$dataset['backgroundColor'] = $fill;
	}
	if ( $round && $mine ) {
		$dataset['offset'] = $offset;
	}
	$config['data']['labels']                 = $labels;
	$config['data']['datasets']               = [ $dataset ];
	$config['options']['plugins']['subtitle'] = [
		'display' => true,
		'text'    => sprintf( 1 === $count['voters'] ? '%s voter' : '%s voters', number_format_i18n( $count['voters'] ) ),
	];
	if ( ! $round ) {
		$config['options']['plugins']['legend']['display'] = false;
		$value_axis                                        = 'y' === ( $config['options']['indexAxis'] ?? 'x' ) ? 'x' : 'y';
		$other_axis                                        = 'x' === $value_axis ? 'y' : 'x';
		$config['options']['scales'][ $value_axis ]['beginAtZero']        = true;
		$config['options']['scales'][ $value_axis ]['ticks']['precision'] = 0;
		$config['options']['scales'][ $value_axis ]['title']              = [
			'display' => true,
			'text'    => '' !== (string) rgar( $atts, 'y_label' ) ? (string) $atts['y_label'] : 'Votes',
		];
		$config['options']['scales'][ $other_axis ]['title']              = [
			'display' => '' !== (string) rgar( $atts, 'x_label' ),
			'text'    => (string) rgar( $atts, 'x_label' ),
		];
	}
	return $config;
}

/**
 * Shows the results under the confirmation message (gform_confirmation, 20).
 *
 * @param mixed $confirmation Confirmation markup, or a redirect array.
 * @param mixed $form         Form.
 * @param mixed $entry        Entry.
 * @param mixed $ajax         Whether the form is AJAX.
 * @return mixed
 */
function bld_go_poll_confirmation( $confirmation, $form, $entry = [], $ajax = false ) {
	if ( ! is_string( $confirmation ) || ! is_array( $form ) || ! is_array( $entry ) || ! rgar( $form, 'bldPollConfirm' ) || ! shortcode_exists( 'gravityops_chart' ) ) {
		return $confirmation;
	}
	$field = GFAPI::get_field( $form, absint( rgar( $form, 'bldPollField' ) ) );
	if ( ! bld_go_poll_is_choice_field( $field ) ) {
		return $confirmation;
	}
	$mine = [];
	if ( 'checkbox' === $field->get_input_type() ) {
		foreach ( (array) $field->inputs as $input ) {
			$mine[] = (string) rgar( $entry, (string) $input['id'] );
		}
	} else {
		$mine[] = (string) rgar( $entry, (string) $field->id );
	}
	$mine = array_values( array_filter( array_map( static fn( $v ) => bld_go_poll_choice_key( $field, $v ), array_filter( $mine, 'strlen' ) ), 'is_string' ) );
	$type = in_array( rgar( $form, 'bldPollStyle' ), [ 'horizontal_bar', 'bar', 'pie', 'donut' ], true ) ? $form['bldPollStyle'] : 'horizontal_bar';
	bld_go_poll_state(
		[
			'form'  => (int) $form['id'],
			'field' => (int) $field->id,
			'mine'  => $mine,
		],
		'confirmation'
	);
	$chart = do_shortcode( sprintf( '[gravityops_chart form_id="%d" poll="%d" chart_type="%s" cache_ttl="0"]', (int) $form['id'], (int) $field->id, $type ) );
	bld_go_poll_state( null, 'confirmation' );
	$chart = '<div class="bld-go-poll-results">' . $chart . '</div>';
	// Inside the message, so AJAX forms carry it into the page with the confirmation.
	$end = strrpos( $confirmation, '</div></div>' );
	return false === $end ? $confirmation . $chart : substr_replace( $confirmation, $chart, $end, 0 );
}

/**
 * Loads the chart scripts with a form that shows results on its confirmation, so an AJAX
 * confirmation can draw its chart (gform_enqueue_scripts).
 *
 * @param mixed $form    Form.
 * @param mixed $is_ajax Whether the form is AJAX.
 * @return void
 */
function bld_go_poll_enqueue( $form, $is_ajax = false ) {
	if ( ! is_array( $form ) || ! rgar( $form, 'bldPollConfirm' ) || ! rgar( $form, 'bldPollField' ) ) {
		return;
	}
	did_action( 'wp_enqueue_scripts' ) ? bld_go_poll_load_assets() : add_action( 'wp_enqueue_scripts', 'bld_go_poll_load_assets', 20 );
	add_action( 'wp_footer', 'bld_go_poll_load_assets', 1 ); // GravityOps Charts registers its scripts on wp_enqueue_scripts.
}

/**
 * Enqueues the GravityOps Charts scripts, plus a line that draws charts in an AJAX confirmation.
 *
 * @return void
 */
function bld_go_poll_load_assets() {
	static $added = false;
	if ( ! wp_script_is( 'gocharts-frontend', 'registered' ) ) {
		return;
	}
	wp_enqueue_script( 'gocharts-frontend' );
	wp_enqueue_style( 'gocharts-frontend-style' );
	if ( ! $added ) {
		$added = true;
		wp_add_inline_script( 'gocharts-frontend', '(function ($) { if ($) { $(document).on("gform_confirmation_loaded", function (e, formId) { if (window.gochartsRender) { window.gochartsRender(document.getElementById("gform_confirmation_wrapper_" + formId) || document); } }); } })(window.jQuery);' );
	}
}
