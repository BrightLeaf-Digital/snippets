<?php
/**
 * Open a Gravity Form Only During Weekly Opening Hours
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Show a form only during set hours each week, for example weekdays 9 to 5, and show a closed
 * message with the next opening time the rest of the week.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_LIMITSLITE_2_HOURS`: form ID mapped to its hours per weekday (0 = Sunday, 6 =
 *   Saturday), for example `[ 3 => [ 1 => '09:00-17:00', 2 => '09:00-12:00, 14:00-17:00' ] ]`.
 *   A day that is not listed is closed. A range may run past midnight, such as '22:00-02:00'.
 * - `BLD_LIMITSLITE_2_MESSAGE`: the closed message. {opens} shows when the form opens next.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - With `[ 3 => [ 1 => '09:00-17:00' ] ]`, form 3 shows on Mondays from 9:00 to 17:00 and
 *   shows "Closed. Opens Monday, 9:00" the rest of the week.
 *
 * FEATURES:
 * - Times use the site's timezone (Settings > General).
 * - A submission sent while closed (for example from a page left open) is refused on the server.
 *
 * FILTERS:
 * - `bld_limitslite_2_message` ( string $message, array $form ): the closed message.
 *
 * NOTES:
 * - Part of Submission Limits and Form Schedules for Gravity Forms, which adds date windows that
 *   repeat each year or month, per-form settings on a screen and submission limits. It stands
 *   down while that suite runs its "hours" module.
 * - Gravity Forms' own schedule sets one start and end date; this file repeats every week.
 */

// === BEGIN CONFIG ===
/**
 * Opening hours.
 *
 * @config array Form ID mapped to weekday (0 = Sunday) => ranges such as '09:00-17:00'
 */
const BLD_LIMITSLITE_2_HOURS = [];

/**
 * Closed message.
 *
 * @config string Message shown while the form is closed; {opens} shows the next opening
 */
const BLD_LIMITSLITE_2_MESSAGE = 'This form is closed right now. It opens {opens}.';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) || ( defined( 'BLD_LIMITS_ACTIVE' ) && function_exists( 'bld_limits_module_enabled' ) && bld_limits_module_enabled( 'hours' ) ) ) {
			return; // The suite runs this module.
		}
		add_filter( 'gform_get_form_filter', 'bld_limitslite_2_form_html', 20, 2 );
		add_filter( 'gform_validation', 'bld_limitslite_2_validate', 100 );
	},
	1
);

/**
 * Minute ranges from "09:00-12:00, 14:00-17:00".
 *
 * @param string $text Ranges.
 * @return array[] [ start, end ]; end <= start runs past midnight.
 */
function bld_limitslite_2_ranges( $text ) {
	$out = [];
	foreach ( explode( ',', (string) $text ) as $part ) {
		if ( preg_match( '/^\s*([01]\d|2[0-3]):([0-5]\d)\s*-\s*([01]\d|2[0-4]):([0-5]\d)\s*$/', $part, $m ) ) {
			$out[] = [ (int) $m[1] * 60 + (int) $m[2], min( 1440, (int) $m[3] * 60 + (int) $m[4] ) ];
		}
	}
	return $out;
}

/**
 * Whether a form's hours are open at a moment; true for forms without hours.
 *
 * @param int                    $form_id Form ID.
 * @param DateTimeImmutable|null $at      Moment, site timezone (default now).
 * @return bool
 */
function bld_limitslite_2_is_open( $form_id, $at = null ) {
	$all   = (array) BLD_LIMITSLITE_2_HOURS;
	$hours = $all[ (int) $form_id ] ?? null;
	if ( ! is_array( $hours ) ) {
		return true;
	}
	$at   = $at ?: new DateTimeImmutable( 'now', wp_timezone() );
	$day  = (int) $at->format( 'w' );
	$mins = (int) $at->format( 'G' ) * 60 + (int) $at->format( 'i' );
	foreach ( bld_limitslite_2_ranges( (string) ( $hours[ $day ] ?? '' ) ) as $r ) {
		if ( $mins >= $r[0] && $mins < ( $r[1] > $r[0] ? $r[1] : 1440 ) ) {
			return true;
		}
	}
	foreach ( bld_limitslite_2_ranges( (string) ( $hours[ ( $day + 6 ) % 7 ] ?? '' ) ) as $r ) {
		if ( $r[1] <= $r[0] && $mins < $r[1] ) {
			return true;
		}
	}
	return false;
}

/**
 * The closed message with {opens} filled in.
 *
 * @param array $form Form.
 * @return string
 */
function bld_limitslite_2_message( $form ) {
	$all   = (array) BLD_LIMITSLITE_2_HOURS;
	$hours = (array) ( $all[ (int) $form['id'] ] ?? [] );
	$now   = new DateTimeImmutable( 'now', wp_timezone() );
	$opens = 'soon';
	for ( $d = 0; $d < 8 && 'soon' === $opens; $d++ ) {
		$day = $now->setTime( 0, 0 )->modify( '+' . $d . ' days' );
		foreach ( bld_limitslite_2_ranges( (string) ( $hours[ (int) $day->format( 'w' ) ] ?? '' ) ) as $r ) {
			$start = $day->modify( '+' . $r[0] . ' minutes' );
			if ( $start > $now ) {
				$opens = wp_date( 'l, ' . get_option( 'time_format', 'H:i' ), $start->getTimestamp() );
				break;
			}
		}
	}
	$message = (string) apply_filters( 'bld_limitslite_2_message', BLD_LIMITSLITE_2_MESSAGE, $form );
	return wp_kses_post( str_replace( '{opens}', esc_html( $opens ), $message ) );
}

/**
 * Shows the closed message instead of the form (gform_get_form_filter).
 *
 * @param mixed $html Form markup.
 * @param mixed $form Form.
 * @return mixed
 */
function bld_limitslite_2_form_html( $html, $form ) {
	if ( ! is_array( $form ) || empty( $form['id'] ) || is_admin() || ! empty( GFFormDisplay::$submission[ (int) $form['id'] ] ) || bld_limitslite_2_is_open( (int) $form['id'] ) ) {
		return $html;
	}
	return '<div class="bld-limitslite-2-closed"><p>' . bld_limitslite_2_message( $form ) . '</p></div>';
}

/**
 * Refuses a submission while the form is closed (gform_validation).
 *
 * @param mixed $result Validation result.
 * @return mixed
 */
function bld_limitslite_2_validate( $result ) {
	$form = is_array( $result ) ? ( $result['form'] ?? null ) : null;
	if ( ! is_array( $form ) || empty( $result['is_valid'] ) || bld_limitslite_2_is_open( (int) $form['id'] ) ) {
		return $result;
	}
	$result['is_valid'] = false;
	$message            = bld_limitslite_2_message( $form );
	add_filter( 'gform_validation_message_' . (int) $form['id'], static fn() => '<div class="gform_validation_errors" role="alert"><p>' . $message . '</p></div>' );
	return $result;
}
