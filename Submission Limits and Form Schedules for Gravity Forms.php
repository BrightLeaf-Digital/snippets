<?php
/**
 * Submission Limits and Form Schedules for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_limits_rules
 *
 * GOAL:
 * Limit how often people can submit a form (per user, role, IP address, field value or overall,
 * across one form or a group of forms), open forms only during weekly opening hours or date
 * windows that repeat every year or month, and show a message, results or a redirect instead of
 * the form when it is closed or the limit is reached.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_LIMITS_CAPABILITY`: who can open Forms > Limits & Schedules. Default
 *   'gravityforms_edit_forms'.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Forms > Limits & Schedules > Limits: add a rule. Choose the forms it covers (several forms
 *   share one count), who it counts (each user, users with some roles, each IP address, each
 *   value of a field, or everyone together), how many entries are allowed, and per what (day,
 *   week, month, year or ever). Then the message, or a page to send people to.
 * - Forms > Limits & Schedules > Schedules: pick a form and enter its opening hours per weekday,
 *   for example "09:00-12:30, 14:00-17:00", and date windows, one per line, for example
 *   "*-12-01 | *-12-31 23:59" (every December) or "2027-03-01 09:00 | 2027-03-15 17:00". The
 *   closed message can say when the form opens next with {opens}.
 * - [bld_limits_left form="3"] shows how many entries the visitor has left under the strictest
 *   rule for that form. rule="2" picks one rule; none="Unlimited" sets the text shown when no
 *   rule applies.
 *
 * FEATURES:
 * - Limits (limits): checked when the form is shown and again on the server when it is
 *   submitted, under a database lock with a fresh count, so two quick submissions cannot both
 *   take the last place. One indexed count query per rule, kept for the rest of the request.
 * - Weekly opening hours (hours) and date windows (windows), in the site's timezone. Hours may
 *   run past midnight ("22:00-02:00"). Year and month may be "*" in windows.
 * - Messages may contain shortcodes, so a closed or full form can show results, a chart or a
 *   countdown in its place.
 * - Only active entries count; spam and trashed entries do not.
 *
 * FILTERS:
 * - `bld_limits_count` ( int $count, array $rule, array $context ): change a rule's count.
 *   $context has form_id, scope (user, ip, field or everyone) and key (the user ID, address or
 *   value counted).
 * - `bld_limits_message` ( string $message, array $rule_or_schedule, array $form ): change the
 *   message shown instead of the form or under it.
 *
 * NOTES:
 * - Replaces two lite singles, which stand down while their module is on here: "Limit Gravity
 *   Forms Submissions per User per Day Week or Month" (limits) and "Open a Gravity Form Only
 *   During Weekly Opening Hours" (hours). Their settings are not moved; add them on the screen.
 * - A user rule counts signed-in visitors by user and signed-out visitors by IP address. A role
 *   rule applies only to signed-in users with one of its roles.
 * - Field rules use the same field ID in every form of the rule and are only known once the form
 *   is submitted, so they are checked on submission.
 * - Days, weeks (starting on the site's "Week Starts On" day), months and years follow the site's
 *   timezone. Gravity Forms' own entry limit and schedule still apply as well.
 * - Signed-in people who manage forms see a short note explaining why a form is hidden.
 */

// === BEGIN CONFIG ===
/**
 * Who can open the screen.
 *
 * @config string Capability needed to open Forms > Limits & Schedules
 */
const BLD_LIMITS_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

if ( ! defined( 'BLD_LIMITS_ACTIVE' ) ) {
	define( 'BLD_LIMITS_ACTIVE', true );
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gform_get_form_filter', 'bld_limits_form_html', 20, 2 );
		add_filter( 'gform_validation', 'bld_limits_validate', 100 );
		add_action( 'gform_entry_created', 'bld_limits_release', 1 );
		add_action( 'shutdown', 'bld_limits_release' );
		add_shortcode( 'bld_limits_left', 'bld_limits_left_shortcode' );
		add_action( 'admin_menu', 'bld_limits_menu', 20 );
		add_action( 'admin_post_bld_limits_save', 'bld_limits_save' );
	},
	1
);

/** Module slugs and names. */
function bld_limits_modules() {
	return [
		'limits'  => 'Submission limits',
		'hours'   => 'Weekly opening hours',
		'windows' => 'Date windows',
	];
}

/**
 * Saved settings: modules, limit rules and schedules per form.
 *
 * @return array
 */
function bld_limits_settings() {
	$saved = get_option( 'bld_limits_rules', [] );
	$saved = is_array( $saved ) ? $saved : [];
	$mods  = [];
	foreach ( array_keys( bld_limits_modules() ) as $slug ) {
		$mods[ $slug ] = isset( $saved['modules'][ $slug ] ) ? ! empty( $saved['modules'][ $slug ] ) : true;
	}
	return [
		'modules'   => $mods,
		'rules'     => is_array( $saved['rules'] ?? null ) ? array_values( $saved['rules'] ) : [],
		'schedules' => is_array( $saved['schedules'] ?? null ) ? $saved['schedules'] : [],
	];
}

/**
 * Whether a module is on (lite singles ask this). All modules start on.
 *
 * @param string $slug Module slug.
 * @return bool
 */
function bld_limits_module_enabled( $slug ) {
	return ! empty( bld_limits_settings()['modules'][ $slug ] );
}

/** Periods a rule can count over. */
function bld_limits_periods() {
	return [
		'day'   => 'per day',
		'week'  => 'per week',
		'month' => 'per month',
		'year'  => 'per year',
		'ever'  => 'ever',
	];
}

/**
 * Start of the current period, as a UTC date for the entry table, or '' for "ever".
 *
 * @param string $period Period slug.
 * @return string
 */
function bld_limits_period_start( $period ) {
	if ( ! in_array( $period, [ 'day', 'week', 'month', 'year' ], true ) ) {
		return '';
	}
	$now   = new DateTimeImmutable( 'now', wp_timezone() );
	$start = $now->setTime( 0, 0 );
	if ( 'week' === $period ) {
		$back  = ( (int) $now->format( 'w' ) - (int) get_option( 'start_of_week', 1 ) + 7 ) % 7;
		$start = $start->modify( '-' . $back . ' days' );
	} elseif ( 'month' === $period ) {
		$start = $start->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), 1 );
	} elseif ( 'year' === $period ) {
		$start = $start->setDate( (int) $now->format( 'Y' ), 1, 1 );
	}
	return $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
}

/**
 * The rules that cover a form.
 *
 * @param int $form_id Form ID.
 * @return array
 */
function bld_limits_rules_for( $form_id ) {
	if ( ! bld_limits_module_enabled( 'limits' ) ) {
		return [];
	}
	$out = [];
	foreach ( bld_limits_settings()['rules'] as $rule ) {
		if ( in_array( (int) $form_id, array_map( 'intval', (array) ( $rule['forms'] ?? [] ) ), true ) && (int) ( $rule['limit'] ?? 0 ) > 0 ) {
			$out[] = $rule;
		}
	}
	return $out;
}

/**
 * Who a rule counts for this visitor: scope and key, or null when the rule does not apply.
 *
 * @param array      $rule  Rule.
 * @param array|null $form  Submitted form (needed for field rules), or null before submission.
 * @return array|null [ scope, key ]
 */
function bld_limits_subject( $rule, $form = null ) {
	$who = (string) ( $rule['who'] ?? 'user' );
	if ( 'everyone' === $who ) {
		return [ 'everyone', '' ];
	}
	if ( 'role' === $who ) {
		$user = wp_get_current_user();
		if ( ! $user->exists() || ! array_intersect( (array) $user->roles, (array) ( $rule['roles'] ?? [] ) ) ) {
			return null;
		}
		return [ 'user', (string) $user->ID ];
	}
	if ( 'user' === $who && is_user_logged_in() ) {
		return [ 'user', (string) get_current_user_id() ];
	}
	if ( 'user' === $who || 'ip' === $who ) {
		$ip = (string) GFFormsModel::get_ip();
		return '' === $ip ? null : [ 'ip', $ip ];
	}
	if ( 'field' === $who && is_array( $form ) ) {
		$field_id = (string) ( $rule['field'] ?? '' );
		if ( ! preg_match( '/^\d+(\.\d+)?$/', $field_id ) ) {
			return null;
		}
		$value = rgpost( 'input_' . str_replace( '.', '_', $field_id ) );
		$value = is_array( $value ) ? reset( $value ) : $value;
		$value = is_scalar( $value ) ? trim( wp_unslash( (string) $value ) ) : '';
		return '' === $value ? null : [ 'field', $value ];
	}
	return null;
}

/**
 * Entries already counted against a rule for one subject. One indexed query, kept per request.
 *
 * @param array  $rule    Rule.
 * @param string $scope   user, ip, field or everyone.
 * @param string $key     User ID, address or value.
 * @param int    $form_id Form being shown or submitted.
 * @param bool   $fresh   Skip the per-request copy (after taking the lock).
 * @return int
 */
function bld_limits_count( $rule, $scope, $key, $form_id, $fresh = false ) {
	$seen  = &bld_limits_seen();
	$forms = array_values( array_filter( array_map( 'absint', (array) ( $rule['forms'] ?? [] ) ) ) );
	$id    = md5( wp_json_encode( [ $rule['id'] ?? '', $scope, $key ] ) );
	if ( ! $fresh && isset( $seen[ $id ] ) ) {
		return $seen[ $id ];
	}
	if ( ! $forms ) {
		return 0;
	}
	global $wpdb;
	$entry = GFFormsModel::get_entry_table_name();
	$meta  = GFFormsModel::get_entry_meta_table_name();
	$join  = '';
	$where = 'e.form_id IN (' . implode( ',', array_fill( 0, count( $forms ), '%d' ) ) . ") AND e.status = 'active'";
	$args  = $forms;
	$since = bld_limits_period_start( (string) ( $rule['period'] ?? 'ever' ) );
	if ( '' !== $since ) {
		$where .= ' AND e.date_created >= %s';
		$args[] = $since;
	}
	if ( 'user' === $scope ) {
		$where .= ' AND e.created_by = %d';
		$args[] = (int) $key;
	} elseif ( 'ip' === $scope ) {
		$where .= ' AND e.ip = %s';
		$args[] = $key;
	} elseif ( 'field' === $scope ) {
		$join = " INNER JOIN {$meta} m ON m.entry_id = e.id AND m.meta_key = %s AND m.meta_value = %s";
		$args = array_merge( [ (string) $rule['field'], $key ], $args );
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from Gravity Forms; values are placeholders.
	$count       = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$entry} e{$join} WHERE {$where}", $args ) );
	$count       = (int) apply_filters(
		'bld_limits_count',
		$count,
		$rule,
		[
			'form_id' => (int) $form_id,
			'scope'   => $scope,
			'key'     => $key,
		]
	);
	$seen[ $id ] = $count;
	return $count;
}

/**
 * The first rule this visitor has used up for a form (before submission), or null.
 *
 * @param int $form_id Form ID.
 * @return array|null
 */
function bld_limits_reached( $form_id ) {
	foreach ( bld_limits_rules_for( $form_id ) as $rule ) {
		$subject = bld_limits_subject( $rule );
		if ( $subject && bld_limits_count( $rule, $subject[0], $subject[1], $form_id ) >= (int) $rule['limit'] ) {
			return $rule;
		}
	}
	return null;
}

/**
 * Parses "09:00-12:00, 14:00-17:00" into minute ranges.
 *
 * @param string $text Ranges.
 * @return array[] [ start, end ] in minutes; end <= start runs past midnight.
 */
function bld_limits_parse_ranges( $text ) {
	$out = [];
	foreach ( explode( ',', (string) $text ) as $part ) {
		if ( preg_match( '/^\s*([01]\d|2[0-3]):([0-5]\d)\s*-\s*([01]\d|2[0-4]):([0-5]\d)\s*$/', $part, $m ) ) {
			$out[] = [ (int) $m[1] * 60 + (int) $m[2], min( 1440, (int) $m[3] * 60 + (int) $m[4] ) ];
		}
	}
	return $out;
}

/**
 * Whether the weekly hours are open at a moment.
 *
 * @param array             $hours Weekday (0 = Sunday) => ranges text.
 * @param DateTimeImmutable $at    Moment in the site's timezone.
 * @return bool
 */
function bld_limits_hours_open( $hours, $at ) {
	$day  = (int) $at->format( 'w' );
	$mins = (int) $at->format( 'G' ) * 60 + (int) $at->format( 'i' );
	foreach ( bld_limits_parse_ranges( (string) ( $hours[ $day ] ?? '' ) ) as $r ) {
		$end = $r[1] > $r[0] ? $r[1] : 1440;
		if ( $mins >= $r[0] && $mins < $end ) {
			return true;
		}
	}
	foreach ( bld_limits_parse_ranges( (string) ( $hours[ ( $day + 6 ) % 7 ] ?? '' ) ) as $r ) {
		if ( $r[1] <= $r[0] && $mins < $r[1] ) {
			return true; // Yesterday's range runs past midnight.
		}
	}
	return false;
}

/**
 * When the weekly hours next open, within eight days, or null.
 *
 * @param array             $hours Weekday => ranges text.
 * @param DateTimeImmutable $now   Now, site timezone.
 * @return DateTimeImmutable|null
 */
function bld_limits_next_opening( $hours, $now ) {
	for ( $d = 0; $d < 8; $d++ ) {
		$day = $now->setTime( 0, 0 )->modify( '+' . $d . ' days' );
		foreach ( bld_limits_parse_ranges( (string) ( $hours[ (int) $day->format( 'w' ) ] ?? '' ) ) as $r ) {
			$start = $day->modify( '+' . $r[0] . ' minutes' );
			if ( $start > $now ) {
				return $start;
			}
		}
	}
	return null;
}

/**
 * Whether one date window line ("START | END") contains a moment.
 *
 * @param string            $line Window.
 * @param DateTimeImmutable $at   Moment, site timezone.
 * @return bool|null Null when the line is not valid.
 */
function bld_limits_window_open( $line, $at ) {
	$parts = array_map( 'trim', explode( '|', (string) $line ) );
	$pat   = '/^(\*|\d{4})-(\*|\d{2})-(\d{2})(?:\s+(\d{2}):(\d{2}))?$/';
	if ( 2 !== count( $parts ) || ! preg_match( $pat, $parts[0], $a ) || ! preg_match( $pat, $parts[1], $b ) ) {
		return null;
	}
	$make  = static function ( $m, $end ) use ( $at ) {
		$year  = '*' === $m[1] ? (int) $at->format( 'Y' ) : (int) $m[1];
		$month = '*' === $m[2] ? (int) $at->format( 'n' ) : (int) $m[2];
		$day   = min( (int) $m[3], (int) ( new DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), wp_timezone() ) )->format( 't' ) );
		$hour  = isset( $m[4] ) && '' !== $m[4] ? (int) $m[4] : ( $end ? 23 : 0 );
		$min   = isset( $m[5] ) && '' !== $m[5] ? (int) $m[5] : ( $end ? 59 : 0 );
		return ( new DateTimeImmutable( 'now', wp_timezone() ) )->setDate( $year, $month, $day )->setTime( $hour, $min, $end ? 59 : 0 );
	};
	$start = $make( $a, false );
	$end   = $make( $b, true );
	if ( $end < $start && ( '*' === $a[1] || '*' === $a[2] ) ) {
		return $at >= $start || $at <= $end; // Wraps into the next year or month.
	}
	return $at >= $start && $at <= $end;
}

/**
 * The schedule that keeps a form closed right now, or null when it is open.
 *
 * @param int $form_id Form ID.
 * @return array|null The schedule, with 'reason' set to hours or windows.
 */
function bld_limits_closed( $form_id ) {
	$settings = bld_limits_settings();
	$schedule = $settings['schedules'][ (int) $form_id ] ?? null;
	if ( ! is_array( $schedule ) || empty( $schedule['on'] ) ) {
		return null;
	}
	$now = new DateTimeImmutable( 'now', wp_timezone() );
	if ( bld_limits_module_enabled( 'hours' ) && ! empty( $schedule['hours'] ) && array_filter( (array) $schedule['hours'] ) && ! bld_limits_hours_open( (array) $schedule['hours'], $now ) ) {
		return $schedule + [ 'reason' => 'hours' ];
	}
	if ( bld_limits_module_enabled( 'windows' ) && ! empty( $schedule['windows'] ) ) {
		$valid = false;
		foreach ( (array) $schedule['windows'] as $line ) {
			$open = bld_limits_window_open( $line, $now );
			if ( true === $open ) {
				return null;
			}
			$valid = $valid || null !== $open;
		}
		if ( $valid ) {
			return $schedule + [ 'reason' => 'windows' ];
		}
	}
	return null;
}

/**
 * A message ready to show: shortcodes run, {opens} filled, HTML limited to post content.
 *
 * @param string $message Saved message.
 * @param array  $source  Rule or schedule.
 * @param array  $form    Form.
 * @return string
 */
function bld_limits_message_html( $message, $source, $form ) {
	if ( str_contains( $message, '{opens}' ) ) {
		$next    = ! empty( $source['hours'] ) ? bld_limits_next_opening( (array) $source['hours'], new DateTimeImmutable( 'now', wp_timezone() ) ) : null;
		$message = str_replace( '{opens}', $next ? wp_date( 'l, ' . get_option( 'time_format', 'H:i' ), $next->getTimestamp() ) : 'soon', $message );
	}
	$message = (string) apply_filters( 'bld_limits_message', $message, $source, $form );
	return do_shortcode( wp_kses_post( $message ) );
}

/**
 * Shows the message, or sends the visitor on, instead of a closed or used-up form
 * (gform_get_form_filter).
 *
 * @param mixed $html Form markup.
 * @param mixed $form Form.
 * @return mixed
 */
function bld_limits_form_html( $html, $form ) {
	if ( ! is_array( $form ) || empty( $form['id'] ) || is_admin() ) {
		return $html;
	}
	$form_id = (int) $form['id'];
	if ( class_exists( 'GFFormDisplay' ) && ! empty( GFFormDisplay::$submission[ $form_id ] ) ) {
		return $html; // Just submitted: the confirmation or the validation errors stand.
	}
	$source = bld_limits_closed( $form_id );
	$why    = $source ? 'This form is closed by its schedule (Forms > Limits & Schedules).' : '';
	if ( ! $source ) {
		$source = bld_limits_reached( $form_id );
		$why    = $source ? 'You reached a submission limit (Forms > Limits & Schedules).' : '';
	}
	if ( ! $source ) {
		return $html;
	}
	$note = current_user_can( 'gform_full_access' ) || current_user_can( BLD_LIMITS_CAPABILITY ) ? '<p class="bld-limits-note"><em>' . esc_html( $why ) . ' Only people who manage forms see this note.</em></p>' : '';
	$url  = 'redirect' === ( $source['action'] ?? '' ) ? wp_validate_redirect( esc_url_raw( (string) ( $source['redirect'] ?? '' ) ), '' ) : '';
	if ( '' !== $url ) {
		return '<div class="bld-limits-closed"><p><a href="' . esc_url( $url ) . '">Continue</a></p><script>window.location.replace(' . wp_json_encode( $url ) . ');</script>' . $note . '</div>';
	}
	$message = (string) ( $source['message'] ?? '' );
	$message = '' !== trim( $message ) ? $message : ( isset( $source['reason'] ) ? 'This form is closed right now.' : 'You have reached the limit for this form.' );
	return '<div class="bld-limits-closed">' . bld_limits_message_html( $message, $source, $form ) . $note . '</div>';
}

/**
 * Takes a named MySQL lock for the rest of the request.
 *
 * @param string $name Lock name.
 * @return bool
 */
function bld_limits_lock( $name ) {
	global $wpdb;
	$held = &bld_limits_held();
	if ( isset( $held[ $name ] ) ) {
		return true;
	}
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) {
		return false;
	}
	$held[ $name ] = true;
	return true;
}

/** Counts already made in this request, emptied whenever an entry is saved. */
function &bld_limits_seen() {
	static $seen = [];
	return $seen;
}

/** Locks held by this request. */
function &bld_limits_held() {
	static $held = [];
	return $held;
}

/** Releases this request's locks once the entry is saved, or when the request ends. */
function bld_limits_release() {
	global $wpdb;
	$seen = &bld_limits_seen();
	$seen = [];
	$held = &bld_limits_held();
	foreach ( array_keys( $held ) as $name ) {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		unset( $held[ $name ] );
	}
}

/**
 * Checks schedules and limits on the final submission, counting again under a lock
 * (gform_validation, priority 100: after the fields' own checks).
 *
 * @param mixed $result Validation result.
 * @return mixed
 */
function bld_limits_validate( $result ) {
	$form = is_array( $result ) ? ( $result['form'] ?? null ) : null;
	if ( ! is_array( $form ) || empty( $result['is_valid'] ) || ! empty( $form['bld_limits_skip'] ) ) {
		return $result;
	}
	$form_id = (int) $form['id'];
	$target  = rgpost( 'gform_target_page_number_' . $form_id );
	if ( null !== $target && '' !== $target && '0' !== (string) $target ) {
		return $result; // Moving between pages; checked on the final submission.
	}
	$fail   = static function ( $message, $source ) use ( &$result, $form ) {
		$result['is_valid'] = false;
		$html               = bld_limits_message_html( $message, $source, $form );
		add_filter( 'gform_validation_message_' . (int) $form['id'], static fn() => '<div class="gform_validation_errors bld-limits-error" role="alert">' . $html . '</div>' );
		return $result;
	};
	$closed = bld_limits_closed( $form_id );
	if ( $closed ) {
		return $fail( '' !== trim( (string) ( $closed['message'] ?? '' ) ) ? (string) $closed['message'] : 'This form is closed right now.', $closed );
	}
	$checks = [];
	foreach ( bld_limits_rules_for( $form_id ) as $rule ) {
		$subject = bld_limits_subject( $rule, $form );
		if ( $subject ) {
			$name            = 'bld_limits_' . md5( wp_json_encode( [ $rule['id'] ?? '', $subject ] ) );
			$checks[ $name ] = [ $rule, $subject ];
		}
	}
	ksort( $checks ); // The same order in every request, so two requests never wait on each other.
	foreach ( $checks as $name => $check ) {
		if ( ! bld_limits_lock( $name ) ) {
			return $fail( 'This form is busy. Please try again in a moment.', $check[0] );
		}
	}
	foreach ( $checks as $check ) {
		[ $rule, $subject ] = $check;
		if ( bld_limits_count( $rule, $subject[0], $subject[1], $form_id, true ) >= (int) $rule['limit'] ) {
			bld_limits_release();
			$message = '' !== trim( (string) ( $rule['message'] ?? '' ) ) ? (string) $rule['message'] : 'You have reached the limit for this form.';
			return $fail( $message, $rule );
		}
	}
	return $result;
}

/**
 * [bld_limits_left form="3" rule="" none=""]: entries the visitor has left.
 *
 * @param mixed $atts Attributes.
 * @return string
 */
function bld_limits_left_shortcode( $atts ) {
	$atts    = shortcode_atts(
		[
			'form' => 0,
			'rule' => '',
			'none' => '',
		],
		$atts,
		'bld_limits_left'
	);
	$form_id = absint( $atts['form'] );
	$left    = null;
	foreach ( bld_limits_rules_for( $form_id ) as $rule ) {
		if ( '' !== $atts['rule'] && (string) ( $rule['id'] ?? '' ) !== (string) $atts['rule'] ) {
			continue;
		}
		$subject = bld_limits_subject( $rule );
		if ( $subject ) {
			$remaining = max( 0, (int) $rule['limit'] - bld_limits_count( $rule, $subject[0], $subject[1], $form_id ) );
			$left      = null === $left ? $remaining : min( $left, $remaining );
		}
	}
	return null === $left ? esc_html( (string) $atts['none'] ) : esc_html( number_format_i18n( $left ) );
}

/** Forms > Limits & Schedules. */
function bld_limits_menu() {
	// Gravity Forms gives administrators its capabilities through gform_full_access.
	$cap = current_user_can( 'gform_full_access' ) ? 'gform_full_access' : BLD_LIMITS_CAPABILITY;
	add_submenu_page( 'gf_edit_forms', 'Limits & Schedules', 'Limits & Schedules', $cap, 'bld-limits', 'bld_limits_page' );
}

/** The screen: modules, limit rules and one form's schedule. */
function bld_limits_page() {
	if ( ! GFCommon::current_user_can_any( BLD_LIMITS_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change limits and schedules.', 403 );
	}
	$settings = bld_limits_settings();
	$forms    = GFAPI::get_forms( null );
	$titles   = [];
	foreach ( $forms as $f ) {
		$titles[ (int) $f['id'] ] = (string) $f['title'];
	}
	// phpcs:ignore WordPress.Security.NonceVerification -- choosing which form to show.
	$sched_id = absint( $_GET['form'] ?? 0 );
	$roles    = wp_roles()->get_names();
	$post     = esc_url( admin_url( 'admin-post.php' ) );
	echo '<div class="wrap"><h1>Limits &amp; Schedules</h1>';
	if ( isset( $_GET['bld_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- notice only.
		echo '<div class="notice notice-success"><p>Saved.</p></div>';
	}
	echo '<form method="post" action="' . $post . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	wp_nonce_field( 'bld_limits_save' );
	echo '<input type="hidden" name="action" value="bld_limits_save" /><input type="hidden" name="do" value="limits" />';
	echo '<h2>Modules</h2><fieldset><legend class="screen-reader-text">Modules</legend>';
	foreach ( bld_limits_modules() as $slug => $label ) {
		printf( '<label style="margin-right:1.5em"><input type="checkbox" name="modules[%1$s]" value="1"%2$s /> %3$s</label>', esc_attr( $slug ), checked( $settings['modules'][ $slug ], true, false ), esc_html( $label ) );
	}
	echo '</fieldset><h2>Limits</h2><p class="description">The last row is empty: fill it to add a rule. Hold Ctrl or Command to pick several forms or roles.</p>';
	echo '<table class="widefat striped bld-limits-rules"><thead><tr><th scope="col">Forms</th><th scope="col">Who</th><th scope="col">How many</th><th scope="col">Message or page</th><th scope="col">Delete</th></tr></thead><tbody>';
	$rows   = $settings['rules'];
	$rows[] = [];
	foreach ( $rows as $i => $rule ) {
		$name = static fn( $key ) => 'rules[' . $i . '][' . $key . ']';
		echo '<tr><td><input type="hidden" name="' . esc_attr( $name( 'id' ) ) . '" value="' . esc_attr( (string) ( $rule['id'] ?? '' ) ) . '" />';
		echo '<label class="screen-reader-text" for="bld-limits-forms-' . (int) $i . '">Forms</label><select multiple size="4" id="bld-limits-forms-' . (int) $i . '" name="' . esc_attr( $name( 'forms' ) ) . '[]">';
		foreach ( $titles as $id => $title ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $id, selected( in_array( $id, array_map( 'intval', (array) ( $rule['forms'] ?? [] ) ), true ), true, false ), esc_html( $title . ' (' . $id . ')' ) );
		}
		echo '</select></td><td><label class="screen-reader-text" for="bld-limits-who-' . (int) $i . '">Who</label><select id="bld-limits-who-' . (int) $i . '" name="' . esc_attr( $name( 'who' ) ) . '">';
		foreach ( [
			'user'     => 'Each user (signed out: each IP address)',
			'role'     => 'Each user with these roles',
			'ip'       => 'Each IP address',
			'field'    => 'Each value of a field',
			'everyone' => 'Everyone together',
		] as $who => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $who ), selected( (string) ( $rule['who'] ?? 'user' ), $who, false ), esc_html( $label ) );
		}
		echo '</select><br /><label>Roles <select multiple size="3" name="' . esc_attr( $name( 'roles' ) ) . '[]">';
		foreach ( $roles as $slug => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $slug ), selected( in_array( $slug, (array) ( $rule['roles'] ?? [] ), true ), true, false ), esc_html( $label ) );
		}
		echo '</select></label><br /><label>Field ID <input type="text" class="small-text" name="' . esc_attr( $name( 'field' ) ) . '" value="' . esc_attr( (string) ( $rule['field'] ?? '' ) ) . '" /></label></td>';
		echo '<td><label class="screen-reader-text" for="bld-limits-limit-' . (int) $i . '">How many</label><input type="number" min="1" class="small-text" id="bld-limits-limit-' . (int) $i . '" name="' . esc_attr( $name( 'limit' ) ) . '" value="' . esc_attr( (string) ( $rule['limit'] ?? '' ) ) . '" /> <select name="' . esc_attr( $name( 'period' ) ) . '" aria-label="Per">';
		foreach ( bld_limits_periods() as $slug => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $slug ), selected( (string) ( $rule['period'] ?? 'day' ), $slug, false ), esc_html( $label ) );
		}
		echo '</select>' . ( isset( $rule['id'] ) ? '<br /><small>Rule ' . esc_html( (string) $rule['id'] ) . '</small>' : '' ) . '</td>';
		echo '<td><label><input type="radio" name="' . esc_attr( $name( 'action' ) ) . '" value="message"' . checked( 'redirect' !== ( $rule['action'] ?? '' ), true, false ) . ' /> Message</label> <label><input type="radio" name="' . esc_attr( $name( 'action' ) ) . '" value="redirect"' . checked( 'redirect', (string) ( $rule['action'] ?? '' ), false ) . ' /> Send to page</label><br />';
		echo '<textarea rows="2" class="large-text" name="' . esc_attr( $name( 'message' ) ) . '" aria-label="Message">' . esc_textarea( (string) ( $rule['message'] ?? '' ) ) . '</textarea><input type="url" class="regular-text" placeholder="https://" name="' . esc_attr( $name( 'redirect' ) ) . '" aria-label="Page address" value="' . esc_attr( (string) ( $rule['redirect'] ?? '' ) ) . '" /></td>';
		echo '<td>' . ( isset( $rule['id'] ) ? '<label><input type="checkbox" name="' . esc_attr( $name( 'delete' ) ) . '" value="1" /> Delete</label>' : '' ) . '</td></tr>';
	}
	echo '</tbody></table>';
	submit_button( 'Save limits' );
	echo '</form><h2>Schedules</h2><form method="get"><input type="hidden" name="page" value="bld-limits" /><label for="bld-limits-pick">Form </label><select id="bld-limits-pick" name="form"><option value="">Choose a form</option>';
	foreach ( $titles as $id => $title ) {
		printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $id, selected( $sched_id, $id, false ), esc_html( $title . ' (' . $id . ')' ) );
	}
	echo '</select> <button class="button">Open</button></form>';
	if ( isset( $titles[ $sched_id ] ) ) {
		$s = $settings['schedules'][ $sched_id ] ?? [];
		echo '<form method="post" action="' . $post . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		wp_nonce_field( 'bld_limits_save' );
		echo '<input type="hidden" name="action" value="bld_limits_save" /><input type="hidden" name="do" value="schedule" /><input type="hidden" name="form" value="' . (int) $sched_id . '" />';
		echo '<p><label><input type="checkbox" name="on" value="1"' . checked( ! empty( $s['on'] ), true, false ) . ' /> Use this schedule for ' . esc_html( $titles[ $sched_id ] ) . '</label></p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( [ 1, 2, 3, 4, 5, 6, 0 ] as $day ) {
			$label = wp_date( 'l', strtotime( 'Sunday +' . $day . ' days' ) );
			printf( '<tr><th scope="row"><label for="bld-limits-h%1$d">%2$s</label></th><td><input type="text" class="regular-text" id="bld-limits-h%1$d" name="hours[%1$d]" placeholder="09:00-17:00" value="%3$s" /></td></tr>', (int) $day, esc_html( $label ), esc_attr( (string) ( $s['hours'][ $day ] ?? '' ) ) );
		}
		echo '<tr><th scope="row"><label for="bld-limits-win">Date windows</label></th><td><textarea id="bld-limits-win" name="windows" rows="3" class="large-text" placeholder="*-12-01 | *-12-31 23:59">' . esc_textarea( implode( "\n", (array) ( $s['windows'] ?? [] ) ) ) . '</textarea><p class="description">One per line: start | end. Year and month may be *.</p></td></tr>';
		echo '<tr><th scope="row"><label for="bld-limits-msg">Closed message</label></th><td><textarea id="bld-limits-msg" name="message" rows="2" class="large-text">' . esc_textarea( (string) ( $s['message'] ?? '' ) ) . '</textarea><p class="description">{opens} shows when the weekly hours open next. Shortcodes work.</p></td></tr>';
		echo '<tr><th scope="row">When closed</th><td><label><input type="radio" name="sched_action" value="message"' . checked( 'redirect' !== ( $s['action'] ?? '' ), true, false ) . ' /> Show the message</label> <label><input type="radio" name="sched_action" value="redirect"' . checked( 'redirect', (string) ( $s['action'] ?? '' ), false ) . ' /> Send to page</label> <input type="url" class="regular-text" name="redirect" aria-label="Page address" placeholder="https://" value="' . esc_attr( (string) ( $s['redirect'] ?? '' ) ) . '" /></td></tr>';
		echo '</tbody></table><p class="description">Times use the site timezone (' . esc_html( wp_timezone_string() ) . '). Leave every day empty to use date windows only.</p>';
		submit_button( 'Save schedule' );
		echo '</form>';
	}
	echo '<p><a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">Help</a></p></div>';
}

/** Saves the modules and rules, or one form's schedule. */
function bld_limits_save() {
	check_admin_referer( 'bld_limits_save' );
	if ( ! GFCommon::current_user_can_any( BLD_LIMITS_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change limits and schedules.', 403 );
	}
	$settings = bld_limits_settings();
	$back     = admin_url( 'admin.php?page=bld-limits&bld_saved=1' );
	if ( 'schedule' === sanitize_key( (string) ( $_POST['do'] ?? '' ) ) ) {
		$form_id = absint( $_POST['form'] ?? 0 );
		$hours   = [];
		foreach ( (array) wp_unslash( $_POST['hours'] ?? [] ) as $day => $text ) {
			$ranges = bld_limits_parse_ranges( sanitize_text_field( (string) $text ) );
			if ( $ranges && $day >= 0 && $day <= 6 ) {
				$hours[ (int) $day ] = implode( ', ', array_map( static fn( $r ) => sprintf( '%02d:%02d-%02d:%02d', intdiv( $r[0], 60 ), $r[0] % 60, intdiv( $r[1], 60 ), $r[1] % 60 ), $ranges ) );
			}
		}
		$windows = [];
		foreach ( preg_split( '/\R/', sanitize_textarea_field( wp_unslash( (string) ( $_POST['windows'] ?? '' ) ) ) ) as $line ) {
			if ( null !== bld_limits_window_open( $line, new DateTimeImmutable( 'now', wp_timezone() ) ) ) {
				$windows[] = trim( $line );
			}
		}
		if ( $form_id ) {
			$settings['schedules'][ $form_id ] = [
				'on'       => ! empty( $_POST['on'] ),
				'hours'    => $hours,
				'windows'  => $windows,
				'message'  => wp_kses_post( wp_unslash( (string) ( $_POST['message'] ?? '' ) ) ),
				'action'   => 'redirect' === ( $_POST['sched_action'] ?? '' ) ? 'redirect' : 'message',
				'redirect' => esc_url_raw( wp_unslash( (string) ( $_POST['redirect'] ?? '' ) ) ),
			];
		}
		$back = add_query_arg( 'form', $form_id, $back );
	} else {
		$posted = (array) ( $_POST['modules'] ?? [] );
		foreach ( array_keys( bld_limits_modules() ) as $slug ) {
			$settings['modules'][ $slug ] = ! empty( $posted[ $slug ] );
		}
		$next  = 1 + max( array_merge( [ 0 ], array_map( static fn( $r ) => (int) ( $r['id'] ?? 0 ), $settings['rules'] ) ) );
		$rules = [];
		foreach ( (array) wp_unslash( $_POST['rules'] ?? [] ) as $row ) {
			$row   = (array) $row;
			$forms = array_values( array_filter( array_map( 'absint', (array) ( $row['forms'] ?? [] ) ) ) );
			$limit = absint( $row['limit'] ?? 0 );
			if ( ! empty( $row['delete'] ) || ! $forms || ! $limit ) {
				continue;
			}
			$who     = sanitize_key( (string) ( $row['who'] ?? 'user' ) );
			$period  = sanitize_key( (string) ( $row['period'] ?? 'day' ) );
			$field   = preg_match( '/^\d+(\.\d+)?$/', trim( (string) ( $row['field'] ?? '' ) ) ) ? trim( (string) $row['field'] ) : '';
			$rules[] = [
				'id'       => absint( $row['id'] ?? 0 ) ?: $next++,
				'forms'    => $forms,
				'who'      => in_array( $who, [ 'user', 'role', 'ip', 'field', 'everyone' ], true ) ? $who : 'user',
				'roles'    => array_values( array_intersect( array_map( 'sanitize_key', (array) ( $row['roles'] ?? [] ) ), array_keys( wp_roles()->get_names() ) ) ),
				'field'    => $field,
				'limit'    => $limit,
				'period'   => isset( bld_limits_periods()[ $period ] ) ? $period : 'day',
				'message'  => wp_kses_post( (string) ( $row['message'] ?? '' ) ),
				'action'   => 'redirect' === ( $row['action'] ?? '' ) ? 'redirect' : 'message',
				'redirect' => esc_url_raw( (string) ( $row['redirect'] ?? '' ) ),
			];
		}
		$settings['rules'] = $rules;
	}
	update_option( 'bld_limits_rules', $settings, false );
	wp_safe_redirect( $back );
	exit;
}
