<?php
/**
 * Fundraising Goal Thermometer for GravityOps Charts
 *
 * @gravityforms
 * @gravityops
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Show progress toward a goal (money raised, sign-ups, hours pledged) as a half-circle gauge,
 * with the total and the share of the goal, using the [gravityops_chart] shortcode.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - GravityOps Charts 1.2 or later.
 *
 * CONFIGURATION:
 * - `BLD_GO_GOAL_SUMMARY`: the line under the gauge. {raised}, {goal} and {percent} are replaced.
 * - `BLD_GO_GOAL_RAISED` and `BLD_GO_GOAL_TO_GO`: names of the two parts of the gauge.
 * - `BLD_GO_GOAL_COLOR`: colour of the part reached.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and survive
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Money raised by a donation form's payments:
 *       [gravityops_chart form_id="3" goal="5000" title="Winter appeal" access="public"]
 * - goal_source picks what counts toward the goal:
 *   - payments (the default): payment amounts of entries whose payment is Paid;
 *   - count: the number of entries;
 *   - field:7: the sum of field 7 (a number, total or product price, for example field:7 or
 *     field:7.2).
 * - Every other [gravityops_chart] attribute still works: title, height (default 260),
 *   start_date, end_date, filters, access, capability.
 *
 * FEATURES:
 * - Totals come from one database query over every matching entry, so there is no 5,000 entry
 *   limit, and they are never cached, so the gauge is live.
 * - Money is shown in the site currency; counts and plain numbers as numbers.
 * - Going past the goal fills the gauge and shows the real share (for example 128%).
 *
 * FILTERS:
 * - `bld_go_goal_paid_statuses` ( string[] $statuses, int $form_id ): payment statuses that count
 *   toward a payments goal. Default: Paid.
 * - `bld_go_goal_total` ( float $total, string $source, array $form, array $criteria ): the total
 *   before it is drawn.
 *
 * NOTES:
 * - GravityOps Charts shows "No data found for this chart." when no entries match, before this
 *   snippet can draw the gauge, so a new campaign needs its first entry first.
 * - With more than 5,000 matching entries, GravityOps Charts tells administrators its entry cap
 *   was reached; the goal total still counts every entry.
 * - A payments goal counts each entry's payment amount once. Refunded and failed payments are
 *   left out; later payments of a subscription are not added.
 */

// === BEGIN CONFIG ===
/**
 * Summary line.
 *
 * @config string Line under the gauge; {raised}, {goal} and {percent} are replaced
 */
const BLD_GO_GOAL_SUMMARY = '{raised} of {goal} ({percent}%)';

/**
 * Reached part label.
 *
 * @config string Name of the part of the gauge already reached
 */
const BLD_GO_GOAL_RAISED = 'Raised';

/**
 * Remaining part label.
 *
 * @config string Name of the part of the gauge still to go
 */
const BLD_GO_GOAL_TO_GO = 'To go';

/**
 * Gauge colour.
 *
 * @config string CSS colour of the part reached
 */
const BLD_GO_GOAL_COLOR = 'rgba(75, 222, 165, 0.95)';
// === END CONFIG ===

add_filter( 'gravityops_charts_shortcode_atts', 'bld_go_goal_atts', 10, 3 );

/**
 * The goal chart being drawn.
 *
 * @param array|null|false $set Value to store, null to clear, false to read.
 * @return array|null
 */
function bld_go_goal_state( $set = false ) {
	static $state = null;
	if ( false !== $set ) {
		$state = $set;
	}
	return $state;
}

/**
 * Reads goal="..." from the shortcode and sets up the gauge (gravityops_charts_shortcode_atts).
 *
 * @param mixed $atts     Attributes after shortcode_atts.
 * @param mixed $raw      Attributes as written.
 * @param mixed $defaults Chart defaults.
 * @return mixed
 */
function bld_go_goal_atts( $atts, $raw = [], $defaults = [] ) {
	// Each chart starts clean, so a chart that stopped early never leaves its hooks to the next.
	remove_filter( 'gravityops_charts_search_criteria', 'bld_go_goal_criteria', 999 );
	remove_filter( 'gravityops_charts_chart_config', 'bld_go_goal_config', 10 );
	bld_go_goal_state( null );
	$raw = is_array( $raw ) ? $raw : [];
	if ( ! is_array( $atts ) || ! isset( $raw['goal'] ) ) {
		return $atts;
	}
	$goal   = (float) GFCommon::to_number( (string) $raw['goal'] );
	$source = strtolower( trim( (string) ( $raw['goal_source'] ?? 'payments' ) ) );
	if ( $goal <= 0 || ! preg_match( '/^(payments|count|field:\d+(\.\d+)?)$/', $source ) ) {
		error_log( '[bld-go-goal] goal="' . sanitize_text_field( (string) $raw['goal'] ) . '" goal_source="' . sanitize_text_field( $source ) . '" is not a goal this snippet can draw; the chart is drawn as written.' );
		return $atts;
	}
	$atts['chart_type'] = 'donut';
	$atts['section']    = '0'; // Required by GravityOps Charts for donuts; the gauge replaces its data.
	if ( ! isset( $raw['height'] ) ) {
		$atts['height'] = '260';
	}
	bld_go_goal_state(
		[
			'goal'     => $goal,
			'source'   => $source,
			'criteria' => null,
		]
	);
	// The config filter also keeps GravityOps Charts from caching this chart, so it stays live.
	add_filter( 'gravityops_charts_search_criteria', 'bld_go_goal_criteria', 999, 2 );
	add_filter( 'gravityops_charts_chart_config', 'bld_go_goal_config', 10, 4 );
	return $atts;
}

/**
 * Keeps the chart's final search criteria (gravityops_charts_search_criteria, last).
 *
 * @param mixed $criteria Search criteria.
 * @param mixed $atts     Parsed attributes.
 * @return mixed
 */
function bld_go_goal_criteria( $criteria, $atts = [] ) {
	$state = bld_go_goal_state();
	if ( $state && is_array( $criteria ) ) {
		$state['criteria'] = $criteria;
		bld_go_goal_state( $state );
	}
	return $criteria;
}

/**
 * The total toward the goal over every entry the chart covers.
 *
 * @param array  $form     Form.
 * @param string $source   payments, count or field:ID.
 * @param array  $criteria Chart search criteria.
 * @return float
 */
function bld_go_goal_total( $form, $source, $criteria ) {
	global $wpdb;
	$ids   = array_map( 'intval', (array) GFAPI::get_entry_ids( (int) $form['id'], $criteria ) );
	$total = 0.0;
	if ( 'count' === $source ) {
		$total = (float) count( $ids );
	} elseif ( 'payments' === $source ) {
		$statuses = array_values( array_filter( array_map( 'strval', (array) apply_filters( 'bld_go_goal_paid_statuses', [ 'Paid' ], (int) $form['id'] ) ), 'strlen' ) );
		$table    = GFFormsModel::get_entry_table_name();
		foreach ( $statuses ? array_chunk( $ids, 2000 ) : [] as $chunk ) {
			$in     = implode( ',', $chunk );
			$marks  = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
			$total += (float) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(payment_amount) FROM {$table} WHERE id IN ({$in}) AND payment_status IN ({$marks})", $statuses ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer IDs, placeholders and the Gravity Forms table name.
		}
	} else {
		$key   = substr( $source, 6 );
		$table = GFFormsModel::get_entry_meta_table_name();
		foreach ( array_chunk( $ids, 2000 ) as $chunk ) {
			$in = implode( ',', $chunk );
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE entry_id IN ({$in}) AND meta_key = %s AND meta_value <> ''", $key ) ) as $value ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
				$number = GFCommon::to_number( (string) $value );
				$total += is_numeric( $number ) ? (float) $number : 0.0;
			}
		}
	}
	return (float) apply_filters( 'bld_go_goal_total', $total, $source, $form, $criteria );
}

/**
 * Whether a goal is shown as money.
 *
 * @param array  $form   Form.
 * @param string $source payments, count or field:ID.
 * @return bool
 */
function bld_go_goal_is_money( $form, $source ) {
	if ( 'payments' === $source ) {
		return true;
	}
	if ( 'count' === $source ) {
		return false;
	}
	$field = GFAPI::get_field( $form, (int) substr( $source, 6 ) );
	if ( ! $field ) {
		return false;
	}
	return GFCommon::is_product_field( $field->type ) || ( 'number' === $field->type && 'currency' === $field->numberFormat );
}

/**
 * Draws the gauge (gravityops_charts_chart_config).
 *
 * @param mixed $config  Chart.js config.
 * @param mixed $atts    Parsed attributes.
 * @param mixed $entries Entries the chart read.
 * @param mixed $form    Form.
 * @return mixed
 */
function bld_go_goal_config( $config, $atts = [], $entries = [], $form = [] ) {
	remove_filter( 'gravityops_charts_search_criteria', 'bld_go_goal_criteria', 999 );
	remove_filter( 'gravityops_charts_chart_config', 'bld_go_goal_config', 10 );
	$state = bld_go_goal_state();
	bld_go_goal_state( null );
	if ( ! $state || ! is_array( $config ) || ! is_array( $form ) || ! is_array( $state['criteria'] ) ) {
		return $config;
	}
	$goal    = $state['goal'];
	$total   = bld_go_goal_total( $form, $state['source'], $state['criteria'] );
	$money   = bld_go_goal_is_money( $form, $state['source'] );
	$show    = static fn( $n ) => $money ? html_entity_decode( GFCommon::to_money( $n ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : number_format_i18n( $n, floor( $n ) == $n ? 0 : 2 ); // phpcs:ignore Universal.Operators.StrictComparisons -- whole-number check on a float.
	$percent = (int) round( 100 * $total / $goal );
	$reached = min( $total, $goal );

	$config['type']                                    = 'doughnut';
	$config['data']['labels']                          = [ BLD_GO_GOAL_RAISED, BLD_GO_GOAL_TO_GO ];
	$config['data']['datasets']                        = [
		[
			'label'           => '',
			'data'            => [ round( $reached, 2 ), round( $goal - $reached, 2 ) ],
			'backgroundColor' => [ BLD_GO_GOAL_COLOR, 'rgba(170, 170, 170, 0.25)' ],
			'borderWidth'     => 0,
		],
	];
	$config['options']['rotation']                     = -90;
	$config['options']['circumference']                = 180;
	$config['options']['cutout']                       = '70%';
	$config['options']['plugins']['legend']['display'] = false;
	$config['options']['plugins']['subtitle']          = [
		'display'  => true,
		'position' => 'bottom',
		'font'     => [
			'size'   => 18,
			'weight' => 'bold',
		],
		'text'     => strtr(
			BLD_GO_GOAL_SUMMARY,
			[
				'{raised}'  => $show( $total ),
				'{goal}'    => $show( $goal ),
				'{percent}' => (string) $percent,
			]
		),
	];
	$config['gravityopsMeta']['goal']                  = [
		'total'   => round( $total, 2 ),
		'goal'    => $goal,
		'percent' => $percent,
	];
	return $config;
}
