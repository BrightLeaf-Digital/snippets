<?php
/**
 * Inventory and Capacity Dashboard for GravityOps Charts
 *
 * @gravityforms
 * @gravityops
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Chart how much stock is taken and how much is left, per inventory pool or per choice, with
 * the [gravityops_chart] shortcode.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - GravityOps Charts 1.2 or later.
 * - For pools: "Inventory Spots Left and Waiting Lists for Gravity Forms".
 *
 * CONFIGURATION:
 * - `BLD_GO_STOCK_CAPABILITY`: capability a visitor needs to see a stock chart when the
 *   shortcode sets neither `access="public"` nor its own `capability`.
 * - `BLD_GO_STOCK_TAKEN` and `BLD_GO_STOCK_LEFT`: names of the two bars in each stack.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and survive
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - One stacked bar per inventory pool, taken and left in the current period:
 *       [gravityops_chart stock="pools" title="Capacity"]
 *   `stock_pools="Workshop seats, Tickets"` limits it to some pools (names or IDs).
 *   `stock_date="2026-12-24"` picks the event date for pools that reset per date (default:
 *   today). `form_id` defaults to the first pool's form.
 * - Per choice of one field, without the Inventory suite:
 *       [gravityops_chart stock="choices" form_id="3" x_axis="6"]
 *   Each choice shows how many active entries took it. When "Show Spots Left and Disable Full
 *   Choices in Gravity Forms" limits that field, each bar also shows what is left.
 * - Every other [gravityops_chart] attribute still works (title, height, chart_type
 *   "horizontal_bar", start_date, filters, access, capability).
 *
 * FEATURES:
 * - Stock charts are visible to people with `BLD_GO_STOCK_CAPABILITY` (by default
 *   edit_others_posts: WordPress editors and administrators), unless the shortcode says
 *   `access="public"` or names its own `capability`.
 * - Stock charts are never cached, so they show live numbers; other charts keep their cache.
 *
 * NOTES:
 * - GravityOps Charts shows "No data found for this chart." before this snippet can draw a chart
 *   when the chart's form has no active entries. Until the plugin lets the chart be drawn
 *   anyway, a pool chart needs at least one entry on its form.
 * - Pool numbers come from the Inventory suite, which counts entries per pool and period. In
 *   choice charts, "taken" is the chart's own count of active entries per choice, so
 *   start_date, end_date and filters narrow it, and "left" is the lite limit minus that count.
 */

// === BEGIN CONFIG ===
/**
 * Who sees stock charts.
 *
 * @config string Capability needed to see a stock chart that is not public
 */
const BLD_GO_STOCK_CAPABILITY = 'edit_others_posts';

/**
 * Taken bar label.
 *
 * @config string Name of the bar that shows what is taken
 */
const BLD_GO_STOCK_TAKEN = 'Taken';

/**
 * Left bar label.
 *
 * @config string Name of the bar that shows what is left
 */
const BLD_GO_STOCK_LEFT = 'Left';
// === END CONFIG ===

add_filter( 'gravityops_charts_shortcode_atts', 'bld_go_stock_atts', 10, 3 );

/**
 * The stock chart being drawn (set while its attributes are read, used once by its config).
 *
 * @param array|null|false $set Request to store, null to clear, false to read.
 * @return array|null
 */
function bld_go_stock_request( $set = false ) {
	static $request = null;
	if ( false !== $set ) {
		$request = $set;
	}
	return $request;
}

/**
 * Reads stock="..." from the shortcode and fills in what a stock chart needs.
 *
 * @param array $atts     Attributes after shortcode_atts (filter value).
 * @param array $raw      Attributes as written in the shortcode.
 * @param array $defaults Chart defaults.
 * @return array
 */
function bld_go_stock_atts( $atts, $raw = [], $defaults = [] ) {
	// Each chart starts clean, so a chart that stopped early never leaves its request to the next.
	remove_filter( 'gravityops_charts_chart_config', 'bld_go_stock_config', 10 );
	bld_go_stock_request( null );
	$raw  = is_array( $raw ) ? $raw : [];
	$mode = strtolower( trim( (string) rgar( $raw, 'stock' ) ) );
	if ( ! is_array( $atts ) || ! in_array( $mode, [ 'pools', 'choices' ], true ) ) {
		return $atts;
	}
	if ( 'pools' === $mode && ( ! function_exists( 'bld_inventory_pools' ) || ! function_exists( 'bld_inventory_used' ) ) ) {
		error_log( '[bld-go-stock] stock="pools" needs "Inventory Spots Left and Waiting Lists for Gravity Forms"; the chart is drawn as written.' );
		return $atts;
	}
	$request = [
		'mode'  => $mode,
		'pools' => array_filter( array_map( 'trim', explode( ',', (string) rgar( $raw, 'stock_pools' ) ) ), 'strlen' ),
		'date'  => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) rgar( $raw, 'stock_date' ) ) ? (string) $raw['stock_date'] : wp_date( 'Y-m-d' ),
	];
	if ( ! isset( $raw['capability'] ) ) {
		$atts['capability'] = BLD_GO_STOCK_CAPABILITY;
	}
	if ( ! isset( $raw['chart_type'] ) || ! in_array( (string) $raw['chart_type'], [ 'bar', 'stacked_bar', 'horizontal_bar' ], true ) ) {
		$atts['chart_type'] = 'stacked_bar';
	}
	if ( 'pools' === $mode ) {
		$atts['x_axis'] = '' !== trim( (string) rgar( $raw, 'x_axis' ) ) ? $atts['x_axis'] : '1';
		if ( ! absint( rgar( $raw, 'form_id' ) ) ) {
			foreach ( (array) bld_inventory_pools() as $pool ) {
				if ( ! empty( $pool['sources'][0]['form'] ) ) {
					$atts['form_id'] = (string) absint( $pool['sources'][0]['form'] );
					break;
				}
			}
		}
	}
	bld_go_stock_request( $request );
	add_filter( 'gravityops_charts_chart_config', 'bld_go_stock_config', 10, 4 );
	return $atts;
}

/**
 * Replaces the chart's bars with taken and left.
 *
 * @param array $config Chart.js config (filter value).
 * @param array $atts   Parsed attributes.
 * @param array $entries Entries the chart read.
 * @param array $form   Form.
 * @return array
 */
function bld_go_stock_config( $config, $atts = [], $entries = [], $form = [] ) {
	remove_filter( 'gravityops_charts_chart_config', 'bld_go_stock_config', 10 );
	$request = bld_go_stock_request();
	bld_go_stock_request( null );
	if ( ! $request || ! is_array( $config ) || ! isset( $config['data'] ) ) {
		return $config;
	}
	$bars = 'pools' === $request['mode'] ? bld_go_stock_pool_bars( $request ) : bld_go_stock_choice_bars( $config, $atts, $form );
	$datasets = [ [ 'label' => BLD_GO_STOCK_TAKEN, 'data' => $bars['taken'] ] ];
	if ( null !== $bars['left'] ) {
		$datasets[] = [ 'label' => BLD_GO_STOCK_LEFT, 'data' => $bars['left'] ];
	}
	$config['data']['labels']   = $bars['labels'];
	$config['data']['datasets'] = $datasets;
	$config['options']['scales']['x']['stacked'] = true;
	$config['options']['scales']['y']['stacked'] = true;
	if ( '' === (string) rgar( $atts, 'y_label' ) ) {
		$config['options']['scales']['y']['title']['text'] = 'Units';
	}
	return $config;
}

/**
 * Taken and left per inventory pool.
 *
 * @param array $request Stock request.
 * @return array labels, taken, left.
 */
function bld_go_stock_pool_bars( $request ) {
	$wanted = array_map( 'strtolower', $request['pools'] );
	$out    = [ 'labels' => [], 'taken' => [], 'left' => [] ];
	foreach ( (array) bld_inventory_pools() as $pool ) {
		if ( $wanted && ! in_array( strtolower( (string) $pool['id'] ), $wanted, true ) && ! in_array( strtolower( (string) $pool['name'] ), $wanted, true ) ) {
			continue;
		}
		$period = bld_inventory_period( (string) $pool['id'], $request['date'] );
		if ( null === $period ) {
			continue;
		}
		$out['labels'][] = html_entity_decode( (string) $pool['name'], ENT_QUOTES, 'UTF-8' );
		$out['taken'][]  = (int) bld_inventory_used( (string) $pool['id'], $period );
		$out['left'][]   = (int) bld_inventory_remaining( (string) $pool['id'], $period );
	}
	return $out;
}

/**
 * Taken per choice (the chart's own counts) and, when a lite limit covers the field, left.
 *
 * @param array $config Chart config with the per-choice counts.
 * @param array $atts   Parsed attributes.
 * @param array $form   Form.
 * @return array labels, taken, left (null when no limit is known).
 */
function bld_go_stock_choice_bars( $config, $atts, $form ) {
	$labels = array_values( (array) rgars( $config, 'data/labels' ) );
	$taken  = array_map( 'intval', array_values( (array) rgars( $config, 'data/datasets/0/data' ) ) );
	$field  = is_array( $form ) && ! empty( $atts['x_axis'][0] ) ? GFAPI::get_field( $form, $atts['x_axis'][0] ) : false;
	$key    = (int) rgar( $form, 'id' ) . '.' . ( $field ? (int) $field->id : 0 );
	$limits = defined( 'BLD_INVENTORYLITE_2_LIMITS' ) && is_array( BLD_INVENTORYLITE_2_LIMITS ) ? rgar( BLD_INVENTORYLITE_2_LIMITS, $key ) : null;
	if ( ! $field || ! is_array( $limits ) || 1 !== count( (array) $atts['x_axis'] ) ) {
		return [ 'labels' => $labels, 'taken' => $taken, 'left' => null ];
	}
	// The chart lists the field's choices first, in order; values outside them come after.
	$left = [];
	foreach ( $labels as $i => $label ) {
		$choice     = isset( $field->choices[ $i ] ) ? (string) rgar( $field->choices[ $i ], 'value' ) : null;
		$left[ $i ] = null !== $choice && isset( $limits[ $choice ] ) ? max( 0, (int) $limits[ $choice ] - ( $taken[ $i ] ?? 0 ) ) : null; // No limit: no bar.
	}
	return [ 'labels' => $labels, 'taken' => $taken, 'left' => $left ];
}
