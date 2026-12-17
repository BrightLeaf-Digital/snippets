<?php
/**
 * Entry Counts and Stats Shortcodes for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_stats_public_forms
 * @cleanup-option bld_stats_cache_version
 *
 * GOAL:
 * Show live numbers from a form's entries on any page: how many signed up, the total raised, the
 * average rating, seats left, or how many chose each option, filtered by field values, dates and
 * status. A builder writes the shortcode and previews it.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_STATS_CAPABILITY`: who can open Forms > Stats Shortcodes. Default `gravityforms_edit_forms`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Forms > Stats Shortcodes > Public forms: tick the forms whose numbers may appear on public
 *   pages. A shortcode for any other form shows nothing to visitors.
 * - Forms > Stats Shortcodes > Builder: choose the form, metric, field and filters, copy the
 *   shortcode and check the preview.
 * - [bld_stat form="3"] shows the number of entries. Attributes:
 *   - metric: count (default), sum, avg, left (entries left before the form's entry limit) or
 *     choices (how many entries chose each option of a Radio Buttons, Drop Down or Checkboxes
 *     field).
 *   - field: the field (or input, such as 4.3) to add up, average or tally.
 *   - status: active (default), spam or trash.
 *   - start, end: dates, for example start="2026-01-01" end="today".
 *   - filter: conditions separated by semicolons, each "field operator value", for example
 *     filter="4 is yes; 6 > 10". Operators: is, isnot, contains, >, <. Add mode="any" to match any
 *     condition instead of all.
 *   - mine="1": only the signed-in visitor's own entries.
 *   - format: number (default), currency or raw; decimals: digits after the point.
 *   - display (choices): list (default) or inline.
 *
 * FEATURES:
 * - Results are cached and refreshed as soon as an entry of that form is added, edited (also
 *   through GFAPI or an inline editor), deleted or changes status.
 * - "left" counts the way Gravity Forms counts its entry limit (active entries in the limit period).
 * - Code can change the search: add_filter( 'bld_stats_query', fn( $criteria, $atts, $form ) => $criteria, 10, 3 ).
 *
 * NOTES:
 * - People who can view entries see numbers for any form, with a note when the form is not public.
 * - Cached results are temporary (transients that expire within an hour); the two options hold the
 *   public forms and a version number per form. Deleting the snippet removes both options.
 */

// === BEGIN CONFIG ===
/**
 * Who can open the screen.
 *
 * @config string Capability needed to open Forms > Stats Shortcodes
 */
const BLD_STATS_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_shortcode( 'bld_stat', 'bld_stats_shortcode' );
		foreach ( [ 'gform_entry_created', 'gform_post_add_entry', 'gform_after_update_entry', 'gform_post_update_entry', 'gform_post_update_entry_property', 'gform_delete_entry' ] as $hook ) {
			add_action( $hook, 'bld_stats_bump', 10, 2 );
		}
		add_filter( 'gform_save_field_value', 'bld_stats_bump_on_save', 10, 4 );
		add_action( 'admin_menu', 'bld_stats_menu', 20 );
		add_action( 'admin_post_bld_stats_save', 'bld_stats_save' );
	}
);

/**
 * The IDs of the forms whose numbers may be shown to anyone.
 *
 * @return int[]
 */
function bld_stats_public_forms() {
	return array_values( array_filter( array_map( 'absint', (array) get_option( 'bld_stats_public_forms', [] ) ) ) );
}

/**
 * Starts a new cache version for the form of an entry that changed.
 *
 * @param mixed $a An entry, a form or an entry ID (the hooks differ).
 * @param mixed $b A form or entry, when the first argument is not one.
 * @return void
 */
function bld_stats_bump( $a = null, $b = null ) {
	$form_id = 0;
	foreach ( [ $a, $b ] as $arg ) {
		if ( is_array( $arg ) && isset( $arg['form_id'] ) ) {
			$form_id = (int) $arg['form_id'];
		} elseif ( is_array( $arg ) && isset( $arg['fields'], $arg['id'] ) ) {
			$form_id = (int) $arg['id'];
		}
		if ( $form_id ) {
			break;
		}
	}
	if ( ! $form_id && is_numeric( $a ) ) {
		$entry   = GFAPI::get_entry( (int) $a );
		$form_id = is_array( $entry ) ? (int) $entry['form_id'] : 0;
	}
	if ( $form_id ) {
		$versions             = (array) get_option( 'bld_stats_cache_version', [] );
		$versions[ $form_id ] = (int) ( $versions[ $form_id ] ?? 0 ) + 1;
		update_option( 'bld_stats_cache_version', $versions, false );
	}
}

/**
 * Marks the form's cache stale when a field value is saved: edits through GFAPI::update_entry_field()
 * and inline editors fire no other hook (gform_save_field_value, value returned unchanged). The
 * version is bumped once, before the next stat of that form is shown or when the request ends.
 *
 * @param mixed $value Value (filter value).
 * @param mixed $entry Entry.
 * @param mixed $field Field.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_stats_bump_on_save( $value, $entry = null, $field = null, $form = null ) {
	$form_id = (int) rgar( (array) $form, 'id' );
	if ( $form_id ) {
		bld_stats_dirty( $form_id );
	}
	return $value;
}

/**
 * Remembers forms whose cache went stale in this request, or bumps them.
 *
 * @param int  $form_id Form to mark stale, or 0.
 * @param bool $flush   Bump the version of every form marked stale (or of $form_id only).
 * @return void
 */
function bld_stats_dirty( $form_id = 0, $flush = false ) {
	static $dirty  = [];
	static $hooked = false;
	if ( ! $flush ) {
		$dirty[ $form_id ] = true;
		if ( ! $hooked ) {
			$hooked = true;
			add_action( 'shutdown', static fn() => bld_stats_dirty( 0, true ) );
		}
		return;
	}
	foreach ( array_keys( $dirty ) as $id ) {
		if ( ! $form_id || $id === $form_id ) {
			unset( $dirty[ $id ] );
			bld_stats_bump( [ 'form_id' => $id ] );
		}
	}
}

/**
 * The [bld_stat] shortcode.
 *
 * @param mixed $atts Attributes.
 * @return string
 */
function bld_stats_shortcode( $atts ) {
	$atts    = shortcode_atts(
		[
			'form'     => 0,
			'metric'   => 'count',
			'field'    => '',
			'status'   => 'active',
			'start'    => '',
			'end'      => '',
			'filter'   => '',
			'mode'     => 'all',
			'mine'     => '',
			'format'   => 'number',
			'decimals' => '',
			'display'  => 'list',
		],
		is_array( $atts ) ? $atts : [],
		'bld_stat'
	);
	$form_id = absint( $atts['form'] );
	$form    = $form_id ? GFAPI::get_form( $form_id ) : null;
	if ( ! is_array( $form ) ) {
		return '';
	}
	$public = in_array( $form_id, bld_stats_public_forms(), true );
	$viewer = GFCommon::current_user_can_any( 'gravityforms_view_entries' );
	if ( ! $public && ! $viewer ) {
		return '';
	}
	$html = bld_stats_render( $form, $atts );
	if ( ! $public ) {
		$html .= ' <small class="bld-stat-private">(Only you can see this: form not public.)</small>';
	}
	return $html;
}

/**
 * The result of a stat, formatted and cached.
 *
 * @param array $form Form.
 * @param array $atts Shortcode attributes, cleaned by shortcode_atts.
 * @return string Safe HTML.
 */
function bld_stats_render( $form, $atts ) {
	$metric = in_array( $atts['metric'], [ 'count', 'sum', 'avg', 'left', 'choices' ], true ) ? $atts['metric'] : 'count';
	$user   = ! empty( $atts['mine'] ) ? get_current_user_id() : 0;
	if ( ! empty( $atts['mine'] ) && ! $user ) {
		return '';
	}
	bld_stats_dirty( (int) $form['id'], true );
	$versions = (array) get_option( 'bld_stats_cache_version', [] );
	$key      = 'bld_stats_' . md5( wp_json_encode( [ $atts, $user, (int) ( $versions[ (int) $form['id'] ] ?? 0 ), current_time( 'Y-m-d' ) ] ) );
	$result   = get_transient( $key );
	if ( false === $result ) {
		$result = bld_stats_compute( $form, $atts, $metric, $user );
		set_transient( $key, $result, HOUR_IN_SECONDS );
	}
	if ( 'choices' === $metric ) {
		$items = [];
		foreach ( (array) $result as $row ) {
			$items[] = esc_html( $row[0] ) . ' (' . esc_html( number_format_i18n( (int) $row[1] ) ) . ')';
		}
		return 'inline' === $atts['display']
			? '<span class="bld-stat bld-stat--choices">' . implode( ', ', $items ) . '</span>'
			: '<ul class="bld-stat bld-stat--choices"><li>' . implode( '</li><li>', $items ) . '</li></ul>';
	}
	if ( null === $result ) {
		return '';
	}
	$decimals = '' !== $atts['decimals'] ? min( 6, absint( $atts['decimals'] ) ) : ( 'avg' === $metric ? 2 : 0 );
	if ( 'raw' === $atts['format'] ) {
		$text = number_format( (float) $result, $decimals, '.', '' );
	} elseif ( 'currency' === $atts['format'] ) {
		$text = GFCommon::to_money( (float) $result, (string) rgar( $form, 'currency' ) );
	} else {
		$text = number_format_i18n( (float) $result, $decimals );
	}
	return '<span class="bld-stat bld-stat--' . esc_attr( $metric ) . '">' . esc_html( $text ) . '</span>';
}

/**
 * The search criteria for a stat.
 *
 * @param array $form Form.
 * @param array $atts Attributes.
 * @param int   $user Only this user's entries, or 0.
 * @return array
 */
function bld_stats_criteria( $form, $atts, $user ) {
	$criteria = [ 'status' => in_array( $atts['status'], [ 'active', 'spam', 'trash' ], true ) ? $atts['status'] : 'active' ];
	foreach ( [
		'start' => 'start_date',
		'end'   => 'end_date',
	] as $att => $key ) {
		$time = '' !== trim( (string) $atts[ $att ] ) ? strtotime( (string) $atts[ $att ], (int) current_time( 'timestamp' ) ) : false; // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- relative dates are read in the site's time zone.
		if ( false !== $time ) {
			$criteria[ $key ] = gmdate( 'start' === $att ? 'Y-m-d' : 'Y-m-d 23:59:59', $time );
		}
	}
	$filters = [];
	// The editor may store < and > as entities.
	foreach ( array_filter( array_map( 'trim', explode( ';', html_entity_decode( (string) $atts['filter'], ENT_QUOTES ) ) ) ) as $condition ) {
		if ( preg_match( '/^(\d+(?:\.\d+)?|payment_status|is_starred|is_read)\s+(isnot|is|contains|>|<)\s+(.*)$/i', $condition, $m ) ) {
			$filters[] = [
				'key'      => $m[1],
				'operator' => strtolower( $m[2] ),
				'value'    => trim( $m[3] ),
			];
		}
	}
	if ( $user ) {
		$filters[] = [
			'key'   => 'created_by',
			'value' => (string) $user,
		];
	}
	if ( $filters ) {
		$filters['mode']           = 'any' === $atts['mode'] && ! $user ? 'any' : 'all';
		$criteria['field_filters'] = $filters;
	}
	return (array) apply_filters( 'bld_stats_query', $criteria, $atts, $form );
}

/**
 * Computes a stat: a number, null when there is nothing to show, or [ label, count ] rows for choices.
 *
 * @param array  $form   Form.
 * @param array  $atts   Attributes.
 * @param string $metric count, sum, avg, left or choices.
 * @param int    $user   Only this user's entries, or 0.
 * @return float|int|array|null
 */
function bld_stats_compute( $form, $atts, $metric, $user ) {
	global $wpdb;
	$form_id  = (int) $form['id'];
	$criteria = bld_stats_criteria( $form, $atts, $user );
	if ( 'left' === $metric ) {
		if ( ! rgar( $form, 'limitEntries' ) ) {
			return null;
		}
		$range = bld_stats_period( (string) rgar( $form, 'limitEntriesPeriod' ) );
		$limit = gf_apply_filters(
            [ 'gform_search_criteria_entry_limit_validation', $form_id ],
            [
				'status'     => 'active',
				'start_date' => $range[0],
				'end_date'   => $range[1],
			],
			$form
            );
		return max( 0, (int) rgar( $form, 'limitEntriesCount' ) - (int) GFAPI::count_entries( $form_id, $limit ) );
	}
	if ( 'count' === $metric ) {
		return (int) GFAPI::count_entries( $form_id, $criteria );
	}
	$field = GFAPI::get_field( $form, (int) $atts['field'] );
	if ( ! $field ) {
		return 'choices' === $metric ? [] : null;
	}
	$ids   = array_map(
        'intval',
        (array) GFAPI::get_entry_ids(
        $form_id,
        $criteria,
        [],
        [
			'offset'    => 0,
			'page_size' => 100000,
		]
        )
        );
	$keys  = 'choices' === $metric && 'checkbox' === $field->get_input_type() ? array_map( static fn( $i ) => (string) $i['id'], (array) $field->inputs ) : [ (string) $atts['field'] ];
	$table = GFFormsModel::get_entry_meta_table_name();
	$vals  = [];
	foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
		$in   = implode( ',', $chunk );
		$keyq = implode( ',', array_map( static fn( $k ) => $wpdb->prepare( '%s', $k ), $keys ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list and prepared keys.
		$vals = array_merge( $vals, (array) $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE form_id = %d AND entry_id IN ({$in}) AND meta_key IN ({$keyq})", $form_id ) ) );
	}
	if ( 'choices' === $metric ) {
		$rows = [];
		foreach ( (array) $field->choices as $choice ) {
			$value          = (string) rgar( (array) $choice, 'value' );
			$rows[ $value ] = [ (string) rgar( (array) $choice, 'text' ), 0 ];
		}
		foreach ( $vals as $v ) {
			if ( isset( $rows[ (string) $v ] ) ) {
				++$rows[ (string) $v ][1];
			}
		}
		return array_values( $rows );
	}
	$numbers = [];
	foreach ( $vals as $v ) {
		$n = GFCommon::to_number( (string) $v, (string) rgar( $form, 'currency' ) );
		if ( false !== $n && '' !== trim( (string) $v ) ) {
			$numbers[] = (float) $n;
		}
	}
	if ( 'avg' === $metric ) {
		return $numbers ? array_sum( $numbers ) / count( $numbers ) : null;
	}
	return array_sum( $numbers );
}

/**
 * The start and end of an entry-limit period, as Gravity Forms reckons them.
 *
 * @param string $period day, week, month, year or empty for all time.
 * @return array{0: string|null, 1: string|null}
 */
function bld_stats_period( $period ) {
	switch ( $period ) {
		case 'day':
			return [ current_time( 'Y-m-d' ), current_time( 'Y-m-d 23:59:59' ) ];
		case 'week':
			return [ gmdate( 'Y-m-d', strtotime( 'Monday this week' ) ), gmdate( 'Y-m-d 23:59:59', strtotime( 'Sunday this week' ) ) ];
		case 'month':
			return [ gmdate( 'Y-m-1' ), gmdate( 'Y-m-d H:i:s', strtotime( gmdate( 'Y-m-1' ) . ' +1 month -1 second' ) ) ];
		case 'year':
			return [ gmdate( 'Y-1-1' ), gmdate( 'Y-12-31 23:59:59' ) ];
	}
	return [ null, null ];
}

/**
 * Adds Forms > Stats Shortcodes (admin_menu).
 *
 * @return void
 */
function bld_stats_menu() {
	// Gravity Forms gives administrators its capabilities through gform_full_access.
	$cap = current_user_can( 'gform_full_access' ) ? 'gform_full_access' : BLD_STATS_CAPABILITY;
	add_submenu_page( 'gf_edit_forms', 'Stats Shortcodes', 'Stats Shortcodes', $cap, 'bld-stats', 'bld_stats_page' );
}

/**
 * The screen: Builder and Public forms tabs.
 *
 * @return void
 */
function bld_stats_page() {
	if ( ! GFCommon::current_user_can_any( BLD_STATS_CAPABILITY ) ) {
		wp_die( 'You are not allowed to open this page.' );
	}
	$tabs  = [
		'builder' => 'Builder',
		'public'  => 'Public forms',
	];
	$tab   = isset( $tabs[ sanitize_key( (string) rgget( 'tab' ) ) ] ) ? sanitize_key( (string) rgget( 'tab' ) ) : 'builder';
	$forms = GFAPI::get_forms( null, false );
	echo '<div class="wrap"><h1>Stats Shortcodes</h1>';
	if ( 'saved' === rgget( 'msg' ) ) {
		echo '<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>';
	}
	echo '<nav class="nav-tab-wrapper" aria-label="Stats Shortcodes">';
	foreach ( $tabs as $key => $label ) {
		echo '<a class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=bld-stats&tab=' . $key ) ) . '"' . ( $key === $tab ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
	}
	echo '</nav><p><a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">Help</a></p>';
	if ( 'public' === $tab ) {
		$public = bld_stats_public_forms();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bld_stats_save' );
		echo '<input type="hidden" name="action" value="bld_stats_save"><table class="form-table" role="presentation"><tbody><tr><th scope="row">Public forms</th><td><fieldset><legend class="screen-reader-text">Forms whose numbers may appear on public pages</legend>';
		foreach ( $forms as $f ) {
			$id = (int) $f['id'];
			echo '<label for="bld_stats_f' . $id . '"><input type="checkbox" id="bld_stats_f' . $id . '" name="forms[]" value="' . $id . '"' . checked( in_array( $id, $public, true ), true, false ) . '> ' . esc_html( $f['title'] ) . '</label><br>';
		}
		echo '<p class="description">Numbers from other forms are shown only to people who can view entries.</p></fieldset></td></tr></tbody></table>';
		submit_button( 'Save' );
		echo '</form></div>';
		return;
	}
	$atts = [];
	foreach ( [ 'form', 'metric', 'field', 'status', 'start', 'end', 'filter', 'mode', 'format', 'decimals', 'display' ] as $key ) {
		$atts[ $key ] = sanitize_text_field( (string) wp_unslash( $_GET[ $key ] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only builder.
	}
	$atts['filter'] = str_replace( [ '"', ']' ], '', $atts['filter'] );
	$select         = static function ( $name, $label, $options, $current ) {
		echo '<tr><th scope="row"><label for="bld_stats_' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><select id="bld_stats_' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $current, (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></td></tr>';
	};
	echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="bld-stats"><table class="form-table" role="presentation"><tbody>';
	$select( 'form', 'Form', [ '' => 'Choose a form' ] + array_column( array_map( static fn( $f ) => [ (int) $f['id'], $f['title'] ], $forms ), 1, 0 ), $atts['form'] );
	$select(
        'metric',
        'Metric',
        [
			'count'   => 'Number of entries',
			'sum'     => 'Sum of a field',
			'avg'     => 'Average of a field',
			'left'    => 'Entries left (entry limit)',
			'choices' => 'Count per choice',
		],
		$atts['metric']
        );
	$form   = absint( $atts['form'] ) ? GFAPI::get_form( absint( $atts['form'] ) ) : null;
	$fields = [ '' => 'None' ];
	foreach ( is_array( $form ) ? (array) $form['fields'] : [] as $f ) {
		if ( ! in_array( $f->type, [ 'html', 'section', 'page', 'captcha' ], true ) ) {
			$fields[ (string) $f->id ] = GFCommon::get_label( $f ) . ' (' . $f->id . ')';
		}
	}
	$select( 'field', 'Field', $fields, $atts['field'] );
	$select(
        'status',
        'Status',
        [
			'active' => 'Active',
			'spam'   => 'Spam',
			'trash'  => 'Trash',
		],
		$atts['status']
        );
	foreach ( [
		'start'  => 'From date',
		'end'    => 'To date',
		'filter' => 'Filter',
	] as $key => $label ) {
		echo '<tr><th scope="row"><label for="bld_stats_' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><input type="text" id="bld_stats_' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" class="regular-text" value="' . esc_attr( $atts[ $key ] ) . '"' . ( 'filter' === $key ? ' placeholder="4 is yes; 6 &gt; 10"' : ' placeholder="2026-01-01"' ) . '></td></tr>';
	}
	$select(
        'format',
        'Format',
        [
			'number'   => 'Number',
			'currency' => 'Currency',
			'raw'      => 'Raw number',
		],
		$atts['format']
        );
	echo '</tbody></table>';
	submit_button( 'Build and preview', 'primary', '', false );
	echo '</form>';
	if ( is_array( $form ) ) {
		$code = '[bld_stat';
		foreach ( $atts as $key => $value ) {
			$defaults = [
				'metric'  => 'count',
				'status'  => 'active',
				'format'  => 'number',
				'mode'    => 'all',
				'display' => 'list',
			];
			if ( '' !== $value && ( $defaults[ $key ] ?? null ) !== $value ) {
				$code .= ' ' . $key . '="' . $value . '"';
			}
		}
		$code   .= ']';
		$preview = bld_stats_render(
            $form,
            shortcode_atts(
            [
				'form'     => 0,
				'metric'   => 'count',
				'field'    => '',
				'status'   => 'active',
				'start'    => '',
				'end'      => '',
				'filter'   => '',
				'mode'     => 'all',
				'mine'     => '',
				'format'   => 'number',
				'decimals' => '',
				'display'  => 'list',
			],
			array_filter( $atts, 'strlen' )
            )
            );
		echo '<h2>Shortcode</h2><p><input type="text" readonly class="large-text code" aria-label="Shortcode" value="' . esc_attr( $code ) . '" onfocus="this.select()"></p>';
		echo '<h2>Preview</h2><div class="bld-stats-preview" style="font-size:1.4em;">' . ( '' !== $preview ? $preview : '<em>Nothing to show (no entry limit, or no such field).</em>' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		if ( ! in_array( (int) $form['id'], bld_stats_public_forms(), true ) ) {
			echo '<p class="description">This form is not public: visitors will not see this number until it is ticked under Public forms.</p>';
		}
	}
	echo '</div>';
}

/**
 * Saves the public forms (admin-post).
 *
 * @return void
 */
function bld_stats_save() {
	if ( ! GFCommon::current_user_can_any( BLD_STATS_CAPABILITY ) ) {
		wp_die( 'You are not allowed to change these settings.', '', [ 'response' => 403 ] );
	}
	check_admin_referer( 'bld_stats_save' );
	update_option( 'bld_stats_public_forms', array_values( array_filter( array_map( 'absint', (array) ( $_POST['forms'] ?? [] ) ) ) ), false );
	wp_safe_redirect( admin_url( 'admin.php?page=bld-stats&tab=public&msg=saved' ) );
	exit;
}
