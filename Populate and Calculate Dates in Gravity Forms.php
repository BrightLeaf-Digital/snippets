<?php
/**
 * Populate and Calculate Dates in Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_dates_rules
 * @cleanup-on delete
 *
 * GOAL:
 * Fill date fields from today or from another date, add or subtract days or business days while
 * skipping holidays, count the days between two dates, offer upcoming dates as choices, limit
 * the date picker, keep end times after start times, and show time fields as dropdowns. Every
 * rule is set on one screen, per form, with no code.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later (the date picker limits use the date picker of Gravity Forms 3).
 *
 * CONFIGURATION:
 * - `BLD_DATES_CAPABILITY`: capability needed to open Forms > Date Rules. Rules, holidays,
 *   weekend days and modules are set on that screen.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Open Forms > Date Rules, pick a form and a kind of rule, then pick its fields from the lists.
 * - Populate a date: today or another date field, plus or minus days, business days, weeks,
 *   months or years. Lock it to make the field read-only and work it out again on the server
 *   when the form is sent. Into a text, number or hidden field, give a PHP date format: `U` is a
 *   Unix timestamp, `Y` a year, and `Q` the quarter (1 to 4).
 * - Days between two dates: into a number field, from a date field or today to a date field or
 *   today, in days or business days, counting both ends or not.
 * - Dates as choices: a dropdown or radio field lists the next N dates on the weekdays you pick.
 * - Date picker limits: block weekdays, set the earliest and latest date (days from today) and
 *   reserve date ranges. Blocked dates are greyed out in the picker and refused on submit.
 * - End time after start time: the end time moves forward when the start time passes it, and
 *   an end time too close to the start is refused.
 * - Time as dropdowns: hours and minutes become lists, in steps you choose.
 * - On the Holidays tab, list holidays and pick the weekend days. Business days skip both, and
 *   the date picker blocks holidays wherever a limit rule applies.
 * - The Rules tab shows what each rule gives today.
 *
 * FEATURES:
 * - Modules: populate dates, days between dates, dates as choices, date picker limits, end time
 *   after start time, time as dropdowns. Each can be switched off.
 * - Any number of rules on any number of forms, all from one screen.
 * - Month and day names in the site's language, and a time zone per rule.
 * - The server is the judge: locked dates, counts and limits are worked out again or checked
 *   when the form is sent, so a cached page or an edited request cannot change them.
 *
 * FILTERS:
 * Add holidays from code (dates as YYYY-MM-DD):
 *
 *     add_filter( 'bld_dates_holidays', function ( $dates, $form_id ) {
 *         $dates[] = '2026-12-25';
 *         return $dates;
 *     }, 10, 2 );
 *
 * Change a computed value before it is used ($value is in the target field's format):
 *
 *     add_filter( 'bld_dates_computed', function ( $value, $rule, $form ) {
 *         return $value;
 *     }, 10, 3 );
 *
 * NOTES:
 * - The lite singles "Populate a Date Field Relative to Today in Gravity Forms", "Count Days or
 *   Business Days Between Two Dates in Gravity Forms", "Use Upcoming Dates as Dropdown Choices in
 *   Gravity Forms" and "Block Weekends and Holidays in the Gravity Forms Date Picker" stand down
 *   while this suite runs the same module. An admin notice names any of their settings that no
 *   rule here covers.
 * - The picker's earliest and latest dates follow the visitor's clock; the server checks them
 *   against the rule's time zone.
 * - A date worked out from another field shows live in Date fields. In text and number fields
 *   it is filled in when the form is sent.
 * - Locked dates and counts are recomputed only for single-input Date Picker fields and plain
 *   text, number and hidden fields.
 * - A page cache can serve yesterday's starting date. Lock the rule (the server recomputes it
 *   on submit), or load forms fresh with "Load Fresh Gravity Forms on Cached Pages".
 */

// === BEGIN CONFIG ===
/**
 * Who can manage date rules.
 *
 * @config string Capability required to open the Forms > Date Rules screen
 */
const BLD_DATES_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

if ( ! defined( 'BLD_DATES_ACTIVE' ) ) {
	define( 'BLD_DATES_ACTIVE', true );
}

/**
 * Rules, holidays, weekend days and module switches, kept in one option.
 */
final class BLD_Dates_Store {

	const OPTION = 'bld_dates_rules';

	const MODULES = [
		'relative_date'  => 'Populate dates',
		'date_diff'      => 'Days between dates',
		'date_choices'   => 'Dates as choices',
		'picker_limits'  => 'Date picker limits',
		'time_order'     => 'End time after start time',
		'time_dropdowns' => 'Time fields as dropdowns',
	];

	/** Rule type => module that runs it. */
	const TYPES = [
		'populate' => 'relative_date',
		'count'    => 'date_diff',
		'choices'  => 'date_choices',
		'limits'   => 'picker_limits',
		'endtime'  => 'time_order',
		'timedrop' => 'time_dropdowns',
	];

	const TYPE_NAMES = [
		'populate' => 'Populate a date',
		'count'    => 'Days between dates',
		'choices'  => 'Dates as choices',
		'limits'   => 'Date picker limits',
		'endtime'  => 'End time after start time',
		'timedrop' => 'Time as dropdowns',
	];

	/** @var array|null */
	private static $cache = null;

	/**
	 * All settings, with defaults filled in.
	 *
	 * @return array
	 */
	public static function get() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$raw     = get_option( self::OPTION, [] );
		$raw     = is_array( $raw ) ? $raw : [];
		$modules = [];
		foreach ( array_keys( self::MODULES ) as $slug ) {
			$modules[ $slug ] = isset( $raw['modules'] ) && is_array( $raw['modules'] ) ? ! empty( $raw['modules'][ $slug ] ) : true;
		}
		$rules = [];
		foreach ( isset( $raw['rules'] ) && is_array( $raw['rules'] ) ? $raw['rules'] : [] as $id => $rule ) {
			if ( is_array( $rule ) && isset( self::TYPES[ $rule['type'] ?? '' ] ) ) {
				$rules[ sanitize_key( (string) $id ) ] = $rule + [ 'id' => sanitize_key( (string) $id ) ];
			}
		}
		self::$cache = [
			'modules'  => $modules,
			'rules'    => $rules,
			'holidays' => isset( $raw['holidays'] ) && is_array( $raw['holidays'] ) ? $raw['holidays'] : [],
			'weekend'  => isset( $raw['weekend'] ) && is_array( $raw['weekend'] ) ? array_values( array_map( 'intval', $raw['weekend'] ) ) : [ 0, 6 ],
		];
		return self::$cache;
	}

	/**
	 * Saves settings and forgets the cache.
	 *
	 * @param array $settings Settings, already validated.
	 * @return void
	 */
	public static function save( $settings ) {
		update_option( self::OPTION, $settings, false );
		self::$cache = null;
	}

	/**
	 * Whether a module is on.
	 *
	 * @param string $slug Module slug.
	 * @return bool
	 */
	public static function module_enabled( $slug ) {
		$settings = self::get();
		return ! empty( $settings['modules'][ (string) $slug ] );
	}

	/**
	 * Rules of a form whose module is on, optionally of one type.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $type    Rule type, or '' for all.
	 * @return array[]
	 */
	public static function rules_for( $form_id, $type = '' ) {
		$out = [];
		foreach ( self::get()['rules'] as $rule ) {
			if ( (int) $rule['form'] === (int) $form_id && ( '' === $type || $type === $rule['type'] ) && self::module_enabled( self::TYPES[ $rule['type'] ] ) ) {
				$out[] = $rule;
			}
		}
		return $out;
	}

	/**
	 * Holidays as Y-m-d, after the bld_dates_holidays filter.
	 *
	 * @param int $form_id Form ID.
	 * @return string[]
	 */
	public static function holidays( $form_id ) {
		$dates = array_map( 'strval', array_keys( self::get()['holidays'] ) );
		$dates = apply_filters( 'bld_dates_holidays', $dates, (int) $form_id );
		return array_values( array_unique( array_filter( array_map( 'strval', (array) $dates ), static fn( $d ) => 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ) ) );
	}

	/**
	 * Weekend weekday numbers (0 = Sunday).
	 *
	 * @return int[]
	 */
	public static function weekend() {
		return self::get()['weekend'];
	}
}

/**
 * Date and time arithmetic. Dates are calendar dates (Y-m-d); "today" is in the rule's time zone.
 */
final class BLD_Dates_Calc {

	/**
	 * The rule's time zone, or the site's.
	 *
	 * @param array $rule Rule.
	 * @return DateTimeZone
	 */
	public static function tz( $rule ) {
		$name = (string) ( $rule['timezone'] ?? '' );
		if ( '' !== $name && in_array( $name, timezone_identifiers_list(), true ) ) {
			return new DateTimeZone( $name );
		}
		return wp_timezone();
	}

	/**
	 * Today in the rule's time zone.
	 *
	 * @param array $rule Rule.
	 * @return string Y-m-d.
	 */
	public static function today( $rule ) {
		return ( new DateTimeImmutable( 'now', self::tz( $rule ) ) )->format( 'Y-m-d' );
	}

	/**
	 * Adds an amount of a unit to a date.
	 *
	 * @param string $ymd     Start date.
	 * @param int    $amount  Amount, may be negative.
	 * @param string $unit    days, business_days, weeks, months or years.
	 * @param int    $form_id Form ID (for holidays).
	 * @return string Y-m-d.
	 */
	public static function add( $ymd, $amount, $unit, $form_id ) {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, new DateTimeZone( 'UTC' ) );
		if ( ! $date ) {
			return '';
		}
		if ( 'business_days' !== $unit ) {
			$map = [ 'days' => 'day', 'weeks' => 'week', 'months' => 'month', 'years' => 'year' ];
			return $date->modify( sprintf( '%+d %s', (int) $amount, $map[ $unit ] ?? 'day' ) )->format( 'Y-m-d' );
		}
		$weekend  = BLD_Dates_Store::weekend();
		$holidays = BLD_Dates_Store::holidays( $form_id );
		$step     = $amount < 0 ? -1 : 1;
		$left     = abs( (int) $amount );
		// Guard against settings where no day is a business day.
		for ( $guard = 0; $left > 0 && $guard < 3700; $guard++ ) {
			$date = $date->modify( sprintf( '%+d day', $step ) );
			if ( ! in_array( (int) $date->format( 'w' ), $weekend, true ) && ! in_array( $date->format( 'Y-m-d' ), $holidays, true ) ) {
				--$left;
			}
		}
		return $date->format( 'Y-m-d' );
	}

	/**
	 * Days or business days from $start to $end. Null when a date is missing or the end is earlier.
	 *
	 * @param string $start     Y-m-d.
	 * @param string $end       Y-m-d.
	 * @param string $unit      days or business_days.
	 * @param bool   $inclusive Count both ends.
	 * @param int    $form_id   Form ID (for holidays).
	 * @return int|null
	 */
	public static function count( $start, $end, $unit, $inclusive, $form_id ) {
		$utc = new DateTimeZone( 'UTC' );
		$a   = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $start, $utc );
		$b   = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $end, $utc );
		if ( ! $a || ! $b || $b < $a ) {
			return null;
		}
		if ( 'business_days' !== $unit ) {
			return (int) $a->diff( $b )->days + ( $inclusive ? 1 : 0 );
		}
		$weekend  = BLD_Dates_Store::weekend();
		$holidays = BLD_Dates_Store::holidays( $form_id );
		$count    = 0;
		for ( $d = $inclusive ? $a : $a->modify( '+1 day' ), $guard = 0; $d <= $b && $guard < 40000; $d = $d->modify( '+1 day' ), $guard++ ) {
			if ( ! in_array( (int) $d->format( 'w' ), $weekend, true ) && ! in_array( $d->format( 'Y-m-d' ), $holidays, true ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Formats a calendar date with a PHP date format, in the site language. "Q" is the quarter.
	 *
	 * @param string       $ymd    Y-m-d.
	 * @param string       $format PHP date format.
	 * @param DateTimeZone $tz     Time zone (midnight of the date there, for U).
	 * @return string
	 */
	public static function format( $ymd, $format, $tz ) {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $ymd, $tz );
		if ( ! $date ) {
			return '';
		}
		$quarter = (string) (int) ceil( (int) $date->format( 'n' ) / 3 );
		$out     = '';
		$len     = strlen( $format );
		for ( $i = 0; $i < $len; $i++ ) {
			$char = $format[ $i ];
			if ( '\\' === $char && $i + 1 < $len ) {
				$out .= '\\' . $format[ ++$i ];
			} elseif ( 'Q' === $char ) {
				$out .= '\\' . $quarter;
			} else {
				$out .= $char;
			}
		}
		return (string) wp_date( $out, $date->getTimestamp(), $tz );
	}

	/**
	 * A submitted Date field as Y-m-d, or ''.
	 *
	 * @param array $form     Form.
	 * @param mixed $field_id Field ID.
	 * @return string
	 */
	public static function posted_date( $form, $field_id ) {
		$field = GFAPI::get_field( $form, (int) $field_id );
		if ( ! $field || 'date' !== $field->get_input_type() ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read during Gravity Forms' own submission handling.
		$raw  = isset( $_POST[ 'input_' . (int) $field_id ] ) ? wp_unslash( $_POST[ 'input_' . (int) $field_id ] ) : '';
		$raw  = is_array( $raw ) ? array_map( 'sanitize_text_field', $raw ) : sanitize_text_field( (string) $raw );
		$date = GFCommon::parse_date( $raw, $field->dateFormat ? $field->dateFormat : 'mdy' );
		return self::ymd( $date );
	}

	/**
	 * Y-m-d from Gravity Forms' parsed date parts, or ''.
	 *
	 * @param mixed $date Parsed date.
	 * @return string
	 */
	public static function ymd( $date ) {
		if ( empty( $date['year'] ) || ! checkdate( (int) $date['month'], (int) $date['day'], (int) $date['year'] ) ) {
			return '';
		}
		return sprintf( '%04d-%02d-%02d', $date['year'], $date['month'], $date['day'] );
	}

	/**
	 * A source as Y-m-d: "today" or a submitted Date field.
	 *
	 * @param string $source  today or a field ID.
	 * @param array  $form    Form.
	 * @param array  $rule    Rule.
	 * @return string
	 */
	public static function source( $source, $form, $rule ) {
		return 'today' === (string) $source ? self::today( $rule ) : self::posted_date( $form, $source );
	}

	/**
	 * The value a populate rule gives, in the target field's format.
	 *
	 * @param array    $rule   Rule.
	 * @param array    $form   Form.
	 * @param GF_Field $target Target field.
	 * @param string   $start  Start date Y-m-d.
	 * @return string
	 */
	public static function populate_value( $rule, $form, $target, $start ) {
		if ( '' === $start ) {
			return '';
		}
		$ymd = self::add( $start, (int) $rule['amount'], (string) $rule['unit'], (int) $form['id'] );
		if ( '' === $ymd ) {
			return '';
		}
		if ( 'date' === $target->get_input_type() ) {
			$value = (string) GFCommon::date_display( $ymd, 'ymd_dash', $target->dateFormat ? $target->dateFormat : 'mdy' );
		} else {
			$value = self::format( $ymd, '' !== (string) $rule['format'] ? (string) $rule['format'] : (string) get_option( 'date_format' ), self::tz( $rule ) );
		}
		return (string) apply_filters( 'bld_dates_computed', $value, $rule, $form );
	}

	/**
	 * The dates a choices rule offers: Y-m-d => label.
	 *
	 * @param array $rule Rule.
	 * @return array
	 */
	public static function choice_dates( $rule ) {
		$count    = max( 1, min( 60, (int) $rule['count'] ) );
		$weekdays = array_map( 'intval', (array) $rule['weekdays'] );
		$format   = '' !== (string) $rule['format'] ? (string) $rule['format'] : (string) get_option( 'date_format' );
		$holidays = BLD_Dates_Store::holidays( (int) $rule['form'] );
		$tz       = self::tz( $rule );
		$day      = DateTimeImmutable::createFromFormat( '!Y-m-d', self::today( $rule ), new DateTimeZone( 'UTC' ) )->modify( sprintf( '%+d day', (int) $rule['offset'] ) );
		$out      = [];
		for ( $guard = 0; count( $out ) < $count && $guard < 800; $guard++, $day = $day->modify( '+1 day' ) ) {
			$ymd = $day->format( 'Y-m-d' );
			if ( ( ! $weekdays || in_array( (int) $day->format( 'w' ), $weekdays, true ) ) && ! in_array( $ymd, $holidays, true ) ) {
				$out[ $ymd ] = self::format( $ymd, $format, $tz );
			}
		}
		return $out;
	}

	/**
	 * Every Y-m-d inside the rule's reserved ranges (at most 800 days per range).
	 *
	 * @param array $rule Rule.
	 * @return string[]
	 */
	public static function reserved_days( $rule ) {
		$days = [];
		$utc  = new DateTimeZone( 'UTC' );
		foreach ( (array) $rule['ranges'] as $range ) {
			$a = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) ( $range[0] ?? '' ), $utc );
			$b = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) ( $range[1] ?? '' ), $utc );
			for ( $d = $a, $guard = 0; $a && $b && $d <= $b && $guard < 800; $d = $d->modify( '+1 day' ), $guard++ ) {
				$days[] = $d->format( 'Y-m-d' );
			}
		}
		return array_values( array_unique( $days ) );
	}

	/**
	 * Why a date is blocked by a limits rule, or '' when it is allowed.
	 *
	 * @param string $ymd  Y-m-d.
	 * @param array  $rule Rule.
	 * @return string
	 */
	public static function blocked( $ymd, $rule ) {
		$utc   = new DateTimeZone( 'UTC' );
		$date  = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $ymd, $utc );
		$today = DateTimeImmutable::createFromFormat( '!Y-m-d', self::today( $rule ), $utc );
		if ( ! $date ) {
			return 'Please enter a valid date.';
		}
		if ( in_array( (int) $date->format( 'w' ), array_map( 'intval', (array) $rule['weekdays'] ), true ) ) {
			return 'That day of the week is not available. Please choose another date.';
		}
		if ( in_array( $ymd, BLD_Dates_Store::holidays( (int) $rule['form'] ), true ) || in_array( $ymd, self::reserved_days( $rule ), true ) ) {
			return 'That date is not available. Please choose another date.';
		}
		if ( null !== $rule['min'] && $date < $today->modify( sprintf( '%+d day', (int) $rule['min'] ) ) ) {
			return 'Please choose a later date.';
		}
		if ( null !== $rule['max'] && $date > $today->modify( sprintf( '%+d day', (int) $rule['max'] ) ) ) {
			return 'Please choose an earlier date.';
		}
		return '';
	}

	/**
	 * Minutes since midnight of a Time field value ([hour, minute, am/pm] or "hh:mm am"), or null.
	 *
	 * @param mixed    $value Value.
	 * @param GF_Field $field Time field.
	 * @return int|null
	 */
	public static function minutes( $value, $field ) {
		if ( is_string( $value ) && preg_match( '/^(\d{1,2}):(\d{1,2})\s*([ap]m)?$/i', trim( $value ), $m ) ) {
			$value = [ $m[1], $m[2], $m[3] ?? '' ];
		}
		if ( ! is_array( $value ) || '' === (string) rgar( $value, 0 ) || '' === (string) rgar( $value, 1 ) || ! is_numeric( rgar( $value, 0 ) ) || ! is_numeric( rgar( $value, 1 ) ) ) {
			return null;
		}
		$hour   = (int) $value[0];
		$minute = (int) $value[1];
		if ( '24' !== (string) $field->timeFormat ) {
			$pm   = 'pm' === strtolower( (string) rgar( $value, 2 ) );
			$hour = ( $hour % 12 ) + ( $pm ? 12 : 0 );
		}
		return $hour * 60 + $minute;
	}
}

/**
 * The rules at work on forms: render, recompute on submit, validate, and the browser script.
 */
final class BLD_Dates_Runtime {

	/**
	 * Wires the hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'gform_pre_render', [ __CLASS__, 'render' ], 20, 1 );
		foreach ( [ 'gform_pre_validation', 'gform_pre_submission_filter', 'gform_admin_pre_render' ] as $hook ) {
			add_filter( $hook, [ __CLASS__, 'choices' ], 20, 1 );
		}
		add_filter( 'gform_pre_validation', [ __CLASS__, 'force' ], 21, 1 );
		add_action( 'gform_pre_submission', [ __CLASS__, 'force' ], 10, 1 );
		add_filter( 'gform_field_validation', [ __CLASS__, 'validate' ], 10, 4 );
		add_action( 'gform_register_init_scripts', [ __CLASS__, 'script' ], 10, 1 );
	}

	/**
	 * A field of the form, or null.
	 *
	 * @param array $form Form.
	 * @param mixed $id   Field ID.
	 * @return GF_Field|null
	 */
	private static function field( $form, $id ) {
		$field = GFAPI::get_field( $form, (int) $id );
		return $field instanceof GF_Field ? $field : null;
	}

	/**
	 * Whether a Date field is a single-input date picker.
	 *
	 * @param GF_Field $field Field.
	 * @return bool
	 */
	private static function is_picker( $field ) {
		return 'date' === $field->get_input_type() && 'datepicker' === ( $field->dateType ? $field->dateType : 'datepicker' );
	}

	/**
	 * Sets starting values, choices and locked fields when the form renders.
	 *
	 * @param array $form Form (filter value).
	 * @return array
	 */
	public static function render( $form ) {
		if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
			return $form;
		}
		$form = self::choices( $form );
		foreach ( BLD_Dates_Store::rules_for( $form['id'], 'populate' ) as $rule ) {
			$field = self::field( $form, $rule['target'] );
			if ( ! $field || 'today' !== (string) $rule['source'] ) {
				if ( $field && ! empty( $rule['lock'] ) ) {
					$field->cssClass = trim( $field->cssClass . ' bld-dates-locked' );
				}
				continue;
			}
			$ymd   = BLD_Dates_Calc::add( BLD_Dates_Calc::today( $rule ), (int) $rule['amount'], (string) $rule['unit'], (int) $form['id'] );
			$value = BLD_Dates_Calc::populate_value( $rule, $form, $field, BLD_Dates_Calc::today( $rule ) );
			$field->defaultValue = $value;
			if ( 'date' === $field->get_input_type() && is_array( $field->inputs ) && ! self::is_picker( $field ) ) {
				// Three-input dates take their starting values per input: .1 month, .2 day, .3 year.
				$parts  = explode( '-', $ymd );
				$by_sub = [ '1' => $parts[1] ?? '', '2' => $parts[2] ?? '', '3' => $parts[0] ?? '' ];
				$inputs = $field->inputs;
				foreach ( $inputs as $i => $input ) {
					$inputs[ $i ]['defaultValue'] = $by_sub[ substr( (string) strrchr( (string) $input['id'], '.' ), 1 ) ] ?? '';
				}
				$field->inputs = $inputs;
			}
			if ( ! empty( $rule['lock'] ) ) {
				$field->cssClass = trim( $field->cssClass . ' bld-dates-locked' );
			}
		}
		return $form;
	}

	/**
	 * Replaces the choices of fields with a choices rule.
	 *
	 * @param array $form Form (filter value).
	 * @return array
	 */
	public static function choices( $form ) {
		if ( ! is_array( $form ) || empty( $form['id'] ) ) {
			return $form;
		}
		foreach ( BLD_Dates_Store::rules_for( $form['id'], 'choices' ) as $rule ) {
			$field = self::field( $form, $rule['target'] );
			if ( ! $field || ! in_array( $field->get_input_type(), [ 'select', 'radio' ], true ) ) {
				continue;
			}
			$choices = [];
			foreach ( BLD_Dates_Calc::choice_dates( $rule ) as $value => $label ) {
				$choices[] = [ 'text' => $label, 'value' => $value, 'isSelected' => false ];
			}
			$field->choices = $choices;
		}
		return $form;
	}

	/**
	 * Works out locked dates and counts again on the server, before validation and saving.
	 *
	 * @param array $form Form (filter value on gform_pre_validation, argument on gform_pre_submission).
	 * @return array
	 */
	public static function force( $form ) {
		if ( ! is_array( $form ) || empty( $form['id'] ) ) {
			return $form;
		}
		foreach ( BLD_Dates_Store::rules_for( $form['id'], 'populate' ) as $rule ) {
			$field = self::field( $form, $rule['target'] );
			if ( ! $field || empty( $rule['lock'] ) ) {
				continue;
			}
			// Single-input fields only: a date picker, or a text, number or hidden field.
			if ( 'date' === $field->get_input_type() ? ! self::is_picker( $field ) : is_array( $field->inputs ) ) {
				continue;
			}
			$_POST[ 'input_' . (int) $field->id ] = BLD_Dates_Calc::populate_value( $rule, $form, $field, BLD_Dates_Calc::source( $rule['source'], $form, $rule ) );
		}
		foreach ( BLD_Dates_Store::rules_for( $form['id'], 'count' ) as $rule ) {
			$field = self::field( $form, $rule['target'] );
			if ( ! $field || is_array( $field->inputs ) ) {
				continue;
			}
			$count = BLD_Dates_Calc::count( BLD_Dates_Calc::source( $rule['start'], $form, $rule ), BLD_Dates_Calc::source( $rule['end'], $form, $rule ), (string) $rule['unit'], ! empty( $rule['inclusive'] ), (int) $form['id'] );
			$_POST[ 'input_' . (int) $field->id ] = null === $count ? '' : (string) apply_filters( 'bld_dates_computed', (string) $count, $rule, $form );
		}
		return $form;
	}

	/**
	 * Server checks: offered dates, picker limits, end time after start time, time steps.
	 *
	 * @param array  $result Validation result (filter value).
	 * @param mixed  $value  Submitted value.
	 * @param array  $form   Form.
	 * @param object $field  Field.
	 * @return array
	 */
	public static function validate( $result, $value, $form, $field ) {
		if ( ! is_array( $result ) || ! rgar( $result, 'is_valid' ) || ! is_array( $form ) || ! $field instanceof GF_Field ) {
			return $result;
		}
		$empty = '' === $value || null === $value || ( is_array( $value ) && ! array_filter( $value, static fn( $v ) => '' !== (string) $v ) );
		if ( $empty ) {
			return $result;
		}
		foreach ( BLD_Dates_Store::rules_for( $form['id'] ) as $rule ) {
			if ( (int) $rule['target'] !== (int) $field->id ) {
				continue;
			}
			$message = '';
			if ( 'choices' === $rule['type'] && is_string( $value ) && ! array_key_exists( $value, BLD_Dates_Calc::choice_dates( $rule ) ) ) {
				$message = 'That date is no longer available. Please choose one of the dates shown.';
			} elseif ( 'limits' === $rule['type'] && 'date' === $field->get_input_type() ) {
				$message = BLD_Dates_Calc::blocked( BLD_Dates_Calc::ymd( GFCommon::parse_date( $value, $field->dateFormat ? $field->dateFormat : 'mdy' ) ), $rule );
			} elseif ( 'endtime' === $rule['type'] && 'time' === $field->get_input_type() ) {
				$start_field = self::field( $form, $rule['start'] );
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read during Gravity Forms' own submission handling.
				$posted = $start_field && isset( $_POST[ 'input_' . (int) $start_field->id ] ) ? map_deep( wp_unslash( $_POST[ 'input_' . (int) $start_field->id ] ), 'sanitize_text_field' ) : null;
				$start  = $start_field ? BLD_Dates_Calc::minutes( $posted, $start_field ) : null;
				$end    = BLD_Dates_Calc::minutes( $value, $field );
				$gap    = max( 1, (int) $rule['gap'] );
				if ( null !== $start && null !== $end && $end - $start < $gap ) {
					$message = 1 === $gap ? 'Please choose an end time after the start time.' : sprintf( 'Please choose an end time at least %d minutes after the start time.', $gap );
				}
			} elseif ( 'timedrop' === $rule['type'] && 'time' === $field->get_input_type() ) {
				$minutes = BLD_Dates_Calc::minutes( $value, $field );
				$hour    = null === $minutes ? 0 : intdiv( $minutes, 60 );
				if ( null === $minutes || 0 !== ( $minutes % 60 ) % max( 1, (int) $rule['step'] ) || $hour < (int) $rule['from'] || $hour > (int) $rule['to'] ) {
					$message = 'Please choose a time from the list.';
				}
			}
			if ( '' !== $message ) {
				$result['is_valid'] = false;
				$result['message']  = $message;
				break;
			}
		}
		return $result;
	}

	/**
	 * Adds the browser part: live dates and counts, picker limits, locked fields, times.
	 *
	 * @param array $form Form.
	 * @return void
	 */
	public static function script( $form ) {
		if ( ! is_array( $form ) || empty( $form['id'] ) || ! class_exists( 'GFFormDisplay' ) ) {
			return;
		}
		$cfg     = [ 'form' => (int) $form['id'], 'weekend' => BLD_Dates_Store::weekend(), 'holidays' => BLD_Dates_Store::holidays( (int) $form['id'] ), 'today' => wp_date( 'Y-m-d' ), 'formats' => [], 'populate' => [], 'count' => [], 'locked' => [], 'picker' => [], 'endtime' => [], 'timedrop' => [] ];
		$formats = static function ( $id ) use ( $form, &$cfg ) {
			$field = 'today' === (string) $id ? null : GFAPI::get_field( $form, (int) $id );
			if ( $field && 'date' === $field->get_input_type() ) {
				$cfg['formats'][ (int) $id ] = $field->dateFormat ? $field->dateFormat : 'mdy';
			}
		};
		foreach ( BLD_Dates_Store::rules_for( $form['id'] ) as $rule ) {
			$field = self::field( $form, $rule['target'] );
			if ( ! $field ) {
				continue;
			}
			switch ( $rule['type'] ) {
				case 'populate':
					if ( ! empty( $rule['lock'] ) && ( 'date' === $field->get_input_type() ? self::is_picker( $field ) : ! is_array( $field->inputs ) ) ) {
						$cfg['locked'][] = (int) $field->id;
					}
					if ( 'today' !== (string) $rule['source'] && self::is_picker( $field ) ) {
						$cfg['populate'][] = [ 'target' => (int) $field->id, 'source' => (int) $rule['source'], 'amount' => (int) $rule['amount'], 'unit' => (string) $rule['unit'] ];
						$formats( $rule['source'] );
						$formats( $field->id );
					}
					break;
				case 'count':
					if ( ! is_array( $field->inputs ) ) {
						$cfg['count'][] = [ 'target' => (int) $field->id, 'start' => (string) $rule['start'], 'end' => (string) $rule['end'], 'unit' => (string) $rule['unit'], 'inclusive' => ! empty( $rule['inclusive'] ), 'today' => BLD_Dates_Calc::today( $rule ) ];
						$formats( $rule['start'] );
						$formats( $rule['end'] );
					}
					break;
				case 'limits':
					if ( self::is_picker( $field ) ) {
						$cfg['picker'][ (int) $field->id ] = [ 'weekdays' => array_values( array_map( 'intval', (array) $rule['weekdays'] ) ), 'min' => $rule['min'], 'max' => $rule['max'], 'days' => BLD_Dates_Calc::reserved_days( $rule ) ];
					}
					break;
				case 'endtime':
					$start = self::field( $form, $rule['start'] );
					if ( $start && 'time' === $start->get_input_type() && 'time' === $field->get_input_type() ) {
						$cfg['endtime'][] = [ 'start' => (int) $start->id, 'end' => (int) $field->id, 'gap' => max( 1, (int) $rule['gap'] ), 'h24' => [ '24' === (string) $start->timeFormat, '24' === (string) $field->timeFormat ] ];
					}
					break;
				case 'timedrop':
					if ( 'time' === $field->get_input_type() ) {
						$cfg['timedrop'][] = [ 'field' => (int) $field->id, 'step' => max( 1, (int) $rule['step'] ), 'from' => (int) $rule['from'], 'to' => (int) $rule['to'], 'h24' => '24' === (string) $field->timeFormat ];
					}
					break;
			}
		}
		if ( ! $cfg['populate'] && ! $cfg['count'] && ! $cfg['locked'] && ! $cfg['picker'] && ! $cfg['endtime'] && ! $cfg['timedrop'] ) {
			return;
		}
		$script = '(function(){const cfg=' . wp_json_encode( $cfg, JSON_HEX_TAG | JSON_HEX_AMP ) . ';' . <<<'JS'
window.bldDates = window.bldDates || {};
window.bldDates[cfg.form] = cfg;
const pad = (n) => String(n).padStart(2, '0');
const ymd = (d) => d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate());
const fromYmd = (s) => { const [y, m, d] = String(s).split('-').map(Number); return y && m && d ? new Date(Date.UTC(y, m - 1, d)) : null; };
const order = (fmt) => String(fmt || 'mdy').slice(0, 3);
const sep = (fmt) => ({ dmy_dash: '-', dmy_dot: '.', ymd_dash: '-', ymd_dot: '.' })[fmt] || '/';
const parse = (value, fmt) => {
	const parts = String(value || '').trim().split(/[\/.\-]/);
	if (parts.length !== 3) { return null; }
	const o = order(fmt);
	const [y, m, d] = o === 'ymd' ? [parts[0], parts[1], parts[2]] : (o === 'dmy' ? [parts[2], parts[1], parts[0]] : [parts[2], parts[0], parts[1]]);
	const date = new Date(Date.UTC(Number(y), Number(m) - 1, Number(d)));
	return y.length === 4 && date.getUTCMonth() === Number(m) - 1 && date.getUTCDate() === Number(d) ? date : null;
};
const show = (date, fmt) => {
	const y = String(date.getUTCFullYear()), m = pad(date.getUTCMonth() + 1), d = pad(date.getUTCDate());
	const o = order(fmt);
	return (o === 'ymd' ? [y, m, d] : (o === 'dmy' ? [d, m, y] : [m, d, y])).join(sep(fmt));
};
const business = (d) => !cfg.weekend.includes(d.getUTCDay()) && !cfg.holidays.includes(ymd(d));
const add = (start, amount, unit) => {
	const d = new Date(start.getTime());
	if (unit === 'business_days') {
		const step = amount < 0 ? -1 : 1;
		for (let left = Math.abs(amount), guard = 0; left > 0 && guard < 3700; guard++) {
			d.setUTCDate(d.getUTCDate() + step);
			if (business(d)) { left--; }
		}
	} else if (unit === 'months') {
		d.setUTCMonth(d.getUTCMonth() + amount);
	} else if (unit === 'years') {
		d.setUTCFullYear(d.getUTCFullYear() + amount);
	} else {
		d.setUTCDate(d.getUTCDate() + amount * (unit === 'weeks' ? 7 : 1));
	}
	return d;
};
const count = (a, b, unit, inclusive) => {
	if (!a || !b || b < a) { return ''; }
	if (unit !== 'business_days') { return String(Math.round((b - a) / 86400000) + (inclusive ? 1 : 0)); }
	let n = 0;
	const d = new Date(a.getTime());
	if (!inclusive) { d.setUTCDate(d.getUTCDate() + 1); }
	for (let guard = 0; d <= b && guard < 40000; d.setUTCDate(d.getUTCDate() + 1), guard++) {
		if (business(d)) { n++; }
	}
	return String(n);
};
const el = (id, sub) => document.getElementById('input_' + cfg.form + '_' + id + (sub ? '_' + sub : ''));
const dateOf = (src, today) => (src === 'today' ? fromYmd(today || cfg.today) : (el(src) ? parse(el(src).value, cfg.formats[src]) : null));
const set = (input, value) => {
	if (input && input.value !== value) {
		input.value = value;
		input.dispatchEvent(new Event('change', { bubbles: true }));
	}
};
const update = () => {
	cfg.populate.forEach((r) => {
		const start = dateOf(String(r.source));
		set(el(r.target), start ? show(add(start, r.amount, r.unit), cfg.formats[r.target]) : '');
	});
	cfg.count.forEach((r) => set(el(r.target), count(dateOf(r.start, r.today), dateOf(r.end, r.today), r.unit, r.inclusive)));
};
const watch = (input, handler) => {
	if (input && !input.dataset.bldDates) {
		input.dataset.bldDates = '1';
		input.addEventListener('change', handler);
		input.addEventListener('input', handler);
	}
};
Object.keys(cfg.formats).forEach((id) => watch(el(id), update));
update();
cfg.locked.forEach((id) => {
	const input = el(id);
	if (input) { input.readOnly = true; input.setAttribute('aria-readonly', 'true'); }
	const toggle = document.getElementById('datepicker_toggle_input_' + cfg.form + '_' + id);
	if (toggle) { toggle.hidden = true; toggle.disabled = true; }
});
// Time fields: minutes since midnight, and back.
const timeOf = (id, h24) => {
	const h = el(id, 1), m = el(id, 2), ap = el(id, 3);
	if (!h || !m || h.value === '' || m.value === '') { return null; }
	let hour = Number(h.value);
	if (!h24) { hour = (hour % 12) + (ap && ap.value === 'pm' ? 12 : 0); }
	return hour * 60 + Number(m.value);
};
const setTime = (id, h24, minutes) => {
	const h = el(id, 1), m = el(id, 2), ap = el(id, 3);
	if (!h || !m) { return; }
	minutes = Math.min(minutes, 24 * 60 - 1);
	const hour = Math.floor(minutes / 60);
	const shown = h24 ? hour : ((hour % 12) || 12);
	set(h, h.tagName === 'SELECT' || h24 ? pad(shown) : String(shown));
	set(m, pad(minutes % 60));
	if (!h24 && ap) { set(ap, hour >= 12 ? 'pm' : 'am'); }
};
// Lists first, so the end-time listeners attach to the lists.
cfg.timedrop.forEach((r) => {
	const swap = (input, values) => {
		if (!input || input.tagName === 'SELECT') { return; }
		const select = document.createElement('select');
		Array.from(input.attributes).forEach((a) => {
			if (!['type', 'value', 'min', 'max', 'step', 'maxlength', 'placeholder', 'pattern', 'inputmode'].includes(a.name)) { select.setAttribute(a.name, a.value); }
		});
		const blank = document.createElement('option');
		blank.value = '';
		blank.textContent = input.getAttribute('placeholder') || '--';
		select.appendChild(blank);
		const current = input.value === '' ? '' : pad(Number(input.value));
		values.forEach((v) => {
			const option = document.createElement('option');
			option.value = v;
			option.textContent = v;
			option.selected = v === current;
			select.appendChild(option);
		});
		input.replaceWith(select);
	};
	const hours = [];
	for (let h = r.from; h <= r.to; h++) {
		const shown = pad(r.h24 ? h : ((h % 12) || 12));
		if (!hours.includes(shown)) { hours.push(shown); }
	}
	if (!r.h24) { hours.sort((a, b) => (Number(a) % 12) - (Number(b) % 12)); }
	const minutes = [];
	for (let m = 0; m < 60; m += r.step) { minutes.push(pad(m)); }
	swap(el(r.field, 1), hours);
	swap(el(r.field, 2), minutes);
});
cfg.endtime.forEach((r) => {
	const fix = () => {
		const start = timeOf(r.start, r.h24[0]);
		const end = timeOf(r.end, r.h24[1]);
		if (start !== null && (end === null || end - start < r.gap)) { setTime(r.end, r.h24[1], start + r.gap); }
	};
	[1, 2, 3].forEach((sub) => { const input = el(r.start, sub); if (input && !input.dataset.bldDatesTime) { input.dataset.bldDatesTime = '1'; input.addEventListener('change', fix); } });
});
if (!window.bldDatesPickerHooked && window.gform && gform.addFilter) {
	window.bldDatesPickerHooked = true;
	gform.addFilter('gform_datepicker_options_pre_init', (options, formId, fieldId) => {
		const form = window.bldDates[Number(formId)];
		if (!form) { return options; }
		if (form.locked.includes(Number(fieldId))) {
			options.configure = () => false;
			options.openOnFocus = false;
			return options;
		}
		const rule = form.picker[Number(fieldId)];
		if (!rule) { return options; }
		if (rule.min !== null) { options.minDate = rule.min; }
		if (rule.max !== null) { options.maxDate = rule.max; }
		// The date picker cancels its first render when a configure callback exists and renders
		// again only when the callback returns true.
		const configure = options.configure;
		options.configure = function (dc) {
			dc.range.disabledWDays = rule.weekdays.slice();
			form.holidays.concat(rule.days).forEach((day) => {
				const [y, m, d] = day.split('-').map(Number);
				if (y && m && d) { dc.setDayDisabled(dc, new Date(y, m - 1, d), true); }
			});
			if (typeof configure === 'function') { configure.apply(this, [dc]); }
			return true;
		};
		return options;
	});
}
})();
JS;
		GFFormDisplay::add_init_script( $form['id'], 'bld_dates', GFFormDisplay::ON_PAGE_RENDER, $script );
	}
}

/**
 * Forms > Date Rules: rules per form with a preview, holidays and weekend, modules, help.
 */
final class BLD_Dates_Admin {

	const SLUG = 'bld-dates';

	/** Field types each part of a rule may use. */
	const TARGETS = [
		'populate' => [ 'date', 'text', 'number', 'hidden' ],
		'count'    => [ 'number', 'text', 'hidden' ],
		'choices'  => [ 'select', 'radio' ],
		'limits'   => [ 'date' ],
		'endtime'  => [ 'time' ],
		'timedrop' => [ 'time' ],
	];

	const UNITS = [
		'days'          => 'days',
		'business_days' => 'business days',
		'weeks'         => 'weeks',
		'months'        => 'months',
		'years'         => 'years',
	];

	/**
	 * Wires the admin hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'gform_addon_navigation', [ __CLASS__, 'menu' ] );
		foreach ( [ 'save_rule', 'delete_rule', 'save_holidays', 'save_modules' ] as $action ) {
			add_action( 'admin_post_bld_dates_' . $action, [ __CLASS__, $action ] );
		}
		add_action( 'admin_notices', [ __CLASS__, 'lite_notices' ] );
	}

	/**
	 * Adds the screen to the Forms menu.
	 *
	 * @param array $menus Add-on menu items (filter value).
	 * @return array
	 */
	public static function menu( $menus ) {
		$menus   = is_array( $menus ) ? $menus : [];
		$menus[] = [ 'name' => self::SLUG, 'label' => 'Date Rules', 'callback' => [ __CLASS__, 'render' ], 'permission' => BLD_DATES_CAPABILITY ];
		return $menus;
	}

	/**
	 * Stops anyone without the capability.
	 *
	 * @return void
	 */
	private static function guard() {
		if ( ! GFCommon::current_user_can_any( BLD_DATES_CAPABILITY ) ) {
			wp_die( esc_html( 'You do not have permission to manage date rules.' ), '', [ 'response' => 403 ] );
		}
	}

	/**
	 * Screen URL.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	private static function url( $args = [] ) {
		return add_query_arg( array_merge( [ 'page' => self::SLUG ], $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Back to the screen with a message.
	 *
	 * @param string $tab     Tab.
	 * @param string $message Message.
	 * @param string $type    success or error.
	 * @param array  $args    More query arguments.
	 * @return void
	 */
	private static function back( $tab, $message, $type = 'success', $args = [] ) {
		add_settings_error( 'bld_dates', 'bld_dates', $message, $type );
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( self::url( array_merge( [ 'tab' => $tab, 'settings-updated' => 'true' ], $args ) ) );
		exit;
	}

	/**
	 * Option tags for a select.
	 *
	 * @param array        $options  Value => label.
	 * @param string|array $selected Selected value(s).
	 * @return string
	 */
	private static function options( $options, $selected ) {
		$html = '';
		foreach ( $options as $value => $label ) {
			$is    = is_array( $selected ) ? in_array( (string) $value, array_map( 'strval', $selected ), true ) : (string) $value === (string) $selected;
			$html .= sprintf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $value ), $is ? ' selected' : '', esc_html( $label ) );
		}
		return $html;
	}

	/**
	 * Forms as ID => title.
	 *
	 * @return array
	 */
	private static function forms() {
		$out = [];
		foreach ( GFAPI::get_forms() as $form ) {
			$out[ (int) $form['id'] ] = wp_strip_all_tags( (string) $form['title'] ) . ' (#' . (int) $form['id'] . ')';
		}
		return $out;
	}

	/**
	 * Fields of a form whose input type is in the list, as ID => label.
	 *
	 * @param array    $form  Form.
	 * @param string[] $types Input types.
	 * @return array
	 */
	private static function fields( $form, $types ) {
		$out = [];
		foreach ( (array) rgar( $form, 'fields' ) as $field ) {
			if ( $field instanceof GF_Field && in_array( $field->get_input_type(), $types, true ) ) {
				$label                   = '' !== (string) $field->label ? $field->label : $field->adminLabel;
				$out[ (int) $field->id ] = wp_strip_all_tags( (string) $label ) . ' (#' . (int) $field->id . ')';
			}
		}
		return $out;
	}

	/**
	 * Weekday names, 0 = Sunday, in the site language.
	 *
	 * @return string[]
	 */
	private static function weekdays() {
		global $wp_locale;
		$out = [];
		for ( $i = 0; $i < 7; $i++ ) {
			$out[ $i ] = $wp_locale ? (string) $wp_locale->get_weekday( $i ) : (string) $i;
		}
		return $out;
	}

	/**
	 * Weekday checkboxes.
	 *
	 * @param string $name    Input name.
	 * @param int[]  $checked Checked weekdays.
	 * @param string $legend  Legend.
	 * @return string
	 */
	private static function weekday_boxes( $name, $checked, $legend ) {
		$html = '<fieldset><legend>' . esc_html( $legend ) . '</legend>';
		foreach ( self::weekdays() as $i => $day ) {
			$html .= sprintf( '<label style="margin-right:12px"><input type="checkbox" name="%1$s[]" value="%2$d"%3$s> %4$s</label>', esc_attr( $name ), $i, checked( in_array( $i, array_map( 'intval', (array) $checked ), true ), true, false ), esc_html( $day ) );
		}
		return $html . '</fieldset>';
	}

	/**
	 * Renders the screen.
	 *
	 * @return void
	 */
	public static function render() {
		self::guard();
		$tabs = [ 'rules' => 'Rules', 'holidays' => 'Holidays', 'modules' => 'Modules', 'help' => 'Help' ];
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'rules'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view switch only.
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'rules';
		echo '<div class="wrap bld-dates"><h1>' . esc_html( 'Date Rules' ) . '</h1>';
		settings_errors( 'bld_dates' );
		echo '<nav class="nav-tab-wrapper" aria-label="Date Rules sections">';
		foreach ( $tabs as $slug => $label ) {
			printf( '<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>', esc_url( self::url( [ 'tab' => $slug ] ) ), $slug === $tab ? ' nav-tab-active' : '', $slug === $tab ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav><style>.bld-dates fieldset{margin:6px 0}.bld-dates legend{font-weight:600}.bld-dates .bld-dates-preview{font-weight:600}</style><div style="margin-top:16px">';
		call_user_func( [ __CLASS__, 'tab_' . $tab ] );
		echo '</div></div>';
	}

	/**
	 * One line on what a rule does.
	 *
	 * @param array $rule Rule.
	 * @param array $form Form.
	 * @return string
	 */
	private static function describe( $rule, $form ) {
		$name = static function ( $id ) use ( $form ) {
			if ( 'today' === (string) $id ) {
				return 'today';
			}
			$field = GFAPI::get_field( $form, (int) $id );
			return $field ? wp_strip_all_tags( (string) $field->label ) : 'field #' . (int) $id;
		};
		$days = self::weekdays();
		switch ( $rule['type'] ) {
			case 'populate':
				return sprintf( '%1$s %2$+d %3$s%4$s', ucfirst( $name( $rule['source'] ) ), (int) $rule['amount'], self::UNITS[ $rule['unit'] ] ?? 'days', empty( $rule['lock'] ) ? '' : ', locked' );
			case 'count':
				return sprintf( '%1$s from %2$s to %3$s%4$s', 'business_days' === $rule['unit'] ? 'Business days' : 'Days', $name( $rule['start'] ), $name( $rule['end'] ), empty( $rule['inclusive'] ) ? '' : ', both ends counted' );
			case 'choices':
				return sprintf( 'Next %1$d dates%2$s', (int) $rule['count'], $rule['weekdays'] ? ' on ' . implode( ', ', array_intersect_key( $days, array_flip( $rule['weekdays'] ) ) ) : '' );
			case 'limits':
				$parts = [];
				if ( $rule['weekdays'] ) {
					$parts[] = 'blocks ' . implode( ', ', array_intersect_key( $days, array_flip( $rule['weekdays'] ) ) );
				}
				if ( null !== $rule['min'] ) {
					$parts[] = sprintf( 'from %+d days', (int) $rule['min'] );
				}
				if ( null !== $rule['max'] ) {
					$parts[] = sprintf( 'up to %+d days', (int) $rule['max'] );
				}
				if ( $rule['ranges'] ) {
					$parts[] = count( $rule['ranges'] ) . ' reserved range(s)';
				}
				return $parts ? ucfirst( implode( ', ', $parts ) ) : 'Holidays only';
			case 'endtime':
				return sprintf( 'At least %1$d minutes after %2$s', max( 1, (int) $rule['gap'] ), $name( $rule['start'] ) );
			case 'timedrop':
				return sprintf( 'Every %1$d minutes, %2$02d:00 to %3$02d:59', (int) $rule['step'], (int) $rule['from'], (int) $rule['to'] );
		}
		return '';
	}

	/**
	 * What a rule gives today, for the preview column.
	 *
	 * @param array $rule Rule.
	 * @param array $form Form.
	 * @return string
	 */
	private static function preview( $rule, $form ) {
		$target = GFAPI::get_field( $form, (int) $rule['target'] );
		if ( ! $target ) {
			return 'The field is gone from the form. Edit or delete this rule.';
		}
		$today = BLD_Dates_Calc::today( $rule );
		switch ( $rule['type'] ) {
			case 'populate':
				$value = BLD_Dates_Calc::populate_value( $rule, $form, $target, $today );
				return 'today' === (string) $rule['source'] ? $value : sprintf( 'With %1$s as the start: %2$s', BLD_Dates_Calc::format( $today, (string) get_option( 'date_format' ), BLD_Dates_Calc::tz( $rule ) ), $value );
			case 'count':
				$start = 'today' === (string) $rule['start'] ? $today : BLD_Dates_Calc::add( $today, 0, 'days', (int) $form['id'] );
				$end   = 'today' === (string) $rule['end'] ? $today : BLD_Dates_Calc::add( $today, 7, 'days', (int) $form['id'] );
				$count = BLD_Dates_Calc::count( $start, $end, (string) $rule['unit'], ! empty( $rule['inclusive'] ), (int) $form['id'] );
				return sprintf( 'Example, %1$s to %2$s: %3$s', $start, $end, null === $count ? 'nothing' : (string) $count );
			case 'choices':
				$dates = array_values( BLD_Dates_Calc::choice_dates( $rule ) );
				return implode( '; ', array_slice( $dates, 0, 3 ) ) . ( count( $dates ) > 3 ? '; ...' : '' );
			case 'limits':
				$first = null === $rule['min'] ? 'any' : BLD_Dates_Calc::add( $today, (int) $rule['min'], 'days', (int) $form['id'] );
				$last  = null === $rule['max'] ? 'any' : BLD_Dates_Calc::add( $today, (int) $rule['max'], 'days', (int) $form['id'] );
				return sprintf( 'Earliest %1$s, latest %2$s', $first, $last );
		}
		return '';
	}

	/**
	 * Rules tab: the list, then the add or edit form.
	 *
	 * @return void
	 */
	private static function tab_rules() {
		$settings = BLD_Dates_Store::get();
		$forms    = self::forms();
		if ( ! $forms ) {
			echo '<p>' . esc_html( 'There are no forms yet. Create a form with a date field first.' ) . '</p>';
			return;
		}
		if ( $settings['rules'] ) {
			echo '<table class="widefat striped"><caption class="screen-reader-text">Date rules</caption><thead><tr><th scope="col">Form</th><th scope="col">Kind</th><th scope="col">Field</th><th scope="col">What it does</th><th scope="col">Today it gives</th><th scope="col">Actions</th></tr></thead><tbody>';
			foreach ( $settings['rules'] as $rule ) {
				$form   = GFAPI::get_form( (int) $rule['form'] );
				$target = $form ? GFAPI::get_field( $form, (int) $rule['target'] ) : null;
				$off    = BLD_Dates_Store::module_enabled( BLD_Dates_Store::TYPES[ $rule['type'] ] ) ? '' : ' (module off)';
				printf(
					'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td><td class="bld-dates-preview">%5$s</td><td><a href="%6$s">Edit</a> | <form method="post" action="%7$s" style="display:inline">%8$s<input type="hidden" name="action" value="bld_dates_delete_rule"><input type="hidden" name="rule" value="%9$s"><button type="submit" class="button-link button-link-delete">Delete</button></form></td></tr>',
					esc_html( $forms[ (int) $rule['form'] ] ?? 'Deleted form #' . (int) $rule['form'] ),
					esc_html( BLD_Dates_Store::TYPE_NAMES[ $rule['type'] ] . $off ),
					esc_html( $target ? wp_strip_all_tags( (string) $target->label ) . ' (#' . (int) $target->id . ')' : '#' . (int) $rule['target'] ),
					esc_html( $form ? self::describe( $rule, $form ) : '' ),
					esc_html( $form ? self::preview( $rule, $form ) : 'The form is gone. Delete this rule.' ),
					esc_url( self::url( [ 'tab' => 'rules', 'edit' => $rule['id'] ] ) ),
					esc_url( admin_url( 'admin-post.php' ) ),
					'<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'bld_dates_rule' ) ) . '">',
					esc_attr( $rule['id'] )
				);
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html( 'No rules yet. Pick a form and a kind of rule below to add the first one.' ) . '</p>';
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- view switches only.
		$edit = isset( $_GET['edit'] ) ? ( $settings['rules'][ sanitize_key( wp_unslash( $_GET['edit'] ) ) ] ?? null ) : null;
		$form_id = $edit ? (int) $edit['form'] : ( isset( $_GET['form'] ) ? absint( wp_unslash( $_GET['form'] ) ) : 0 );
		$type    = $edit ? (string) $edit['type'] : ( isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		echo '<h2>' . esc_html( $edit ? 'Edit rule' : 'Add a rule' ) . '</h2>';
		if ( ! $edit ) {
			echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="rules"><p>';
			printf( '<label for="bld-dates-form">Form</label> <select id="bld-dates-form" name="form">%s</select> ', self::options( [ '' => 'Pick a form' ] + $forms, (string) $form_id ) );
			printf( '<label for="bld-dates-type">Kind of rule</label> <select id="bld-dates-type" name="type">%s</select> ', self::options( [ '' => 'Pick a kind' ] + BLD_Dates_Store::TYPE_NAMES, $type ) );
			submit_button( 'Choose fields', 'secondary', '', false );
			echo '</p></form>';
		}
		$form = $form_id ? GFAPI::get_form( $form_id ) : null;
		if ( ! $form || ! isset( BLD_Dates_Store::TYPES[ $type ] ) ) {
			return;
		}
		$targets = self::fields( $form, self::TARGETS[ $type ] );
		if ( ! $targets ) {
			echo '<p>' . esc_html( sprintf( 'This form has no field this rule can fill. It needs one of these field types: %s.', implode( ', ', self::TARGETS[ $type ] ) ) ) . '</p>';
			return;
		}
		$rule = ( $edit ? $edit : [] ) + [
			'id'        => '',
			'target'    => (int) key( $targets ),
			'source'    => 'today',
			'amount'    => 0,
			'unit'      => 'days',
			'format'    => '',
			'timezone'  => '',
			'lock'      => true,
			'start'     => 'today',
			'end'       => 'today',
			'inclusive' => false,
			'count'     => 7,
			'weekdays'  => [],
			'offset'    => 1,
			'min'       => null,
			'max'       => null,
			'ranges'    => [],
			'gap'       => 60,
			'step'      => 15,
			'from'      => 0,
			'to'        => 23,
		];
		$dates   = [ 'today' => 'Today' ] + self::fields( $form, [ 'date' ] );
		$times   = self::fields( $form, [ 'time' ] );
		$zones   = [ '' => 'Site time zone (' . wp_timezone_string() . ')' ] + array_combine( timezone_identifiers_list(), timezone_identifiers_list() );
		$row     = static function ( $label, $for, $control, $hint = '' ) {
			return '<tr><th scope="row"><label for="' . esc_attr( $for ) . '">' . esc_html( $label ) . '</label></th><td>' . $control . ( '' !== $hint ? '<p class="description">' . esc_html( $hint ) . '</p>' : '' ) . '</td></tr>';
		};
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bld_dates_rule' );
		printf( '<input type="hidden" name="action" value="bld_dates_save_rule"><input type="hidden" name="rule" value="%1$s"><input type="hidden" name="form" value="%2$d"><input type="hidden" name="type" value="%3$s">', esc_attr( (string) $rule['id'] ), (int) $form['id'], esc_attr( $type ) );
		echo '<p>' . esc_html( BLD_Dates_Store::TYPE_NAMES[ $type ] . ' on ' . ( $forms[ (int) $form['id'] ] ?? '' ) ) . '</p><table class="form-table" role="presentation"><tbody>';
		$label = 'endtime' === $type ? 'End time field' : 'Field';
		echo $row( $label, 'bld-dates-target', '<select id="bld-dates-target" name="target">' . self::options( $targets, (string) $rule['target'] ) . '</select>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		switch ( $type ) {
			case 'populate':
				// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
				echo $row( 'Start from', 'bld-dates-source', '<select id="bld-dates-source" name="source">' . self::options( $dates, (string) $rule['source'] ) . '</select>' );
				echo $row( 'Add', 'bld-dates-amount', '<input type="number" id="bld-dates-amount" name="amount" value="' . (int) $rule['amount'] . '" class="small-text" min="-3650" max="3650"> <label class="screen-reader-text" for="bld-dates-unit">Unit</label><select id="bld-dates-unit" name="unit">' . self::options( self::UNITS, (string) $rule['unit'] ) . '</select>', 'A negative number goes back in time.' );
				echo $row( 'Format', 'bld-dates-format', '<input type="text" id="bld-dates-format" name="format" value="' . esc_attr( (string) $rule['format'] ) . '" class="regular-text" placeholder="' . esc_attr( (string) get_option( 'date_format' ) ) . '">', 'For text, number and hidden fields: a PHP date format. U is a Unix timestamp, Y the year, Q the quarter. Date fields use their own format.' );
				echo $row( 'Time zone', 'bld-dates-tz', '<select id="bld-dates-tz" name="timezone">' . self::options( $zones, (string) $rule['timezone'] ) . '</select>' );
				echo $row( 'Lock', 'bld-dates-lock', '<label><input type="checkbox" id="bld-dates-lock" name="lock" value="1"' . checked( ! empty( $rule['lock'] ), true, false ) . '> Read-only, and worked out again on the server when the form is sent</label>' );
				break;
			case 'count':
				echo $row( 'From', 'bld-dates-start', '<select id="bld-dates-start" name="start">' . self::options( $dates, (string) $rule['start'] ) . '</select>' );
				echo $row( 'To', 'bld-dates-end', '<select id="bld-dates-end" name="end">' . self::options( $dates, (string) $rule['end'] ) . '</select>' );
				echo $row( 'Count', 'bld-dates-unit', '<select id="bld-dates-unit" name="unit">' . self::options( [ 'days' => 'Days', 'business_days' => 'Business days' ], (string) $rule['unit'] ) . '</select> <label><input type="checkbox" name="inclusive" value="1"' . checked( ! empty( $rule['inclusive'] ), true, false ) . '> Count both ends</label>' );
				echo $row( 'Time zone (for today)', 'bld-dates-tz', '<select id="bld-dates-tz" name="timezone">' . self::options( $zones, (string) $rule['timezone'] ) . '</select>' );
				break;
			case 'choices':
				echo $row( 'How many dates', 'bld-dates-count', '<input type="number" id="bld-dates-count" name="count" min="1" max="60" value="' . (int) $rule['count'] . '" class="small-text">' );
				echo $row( 'First date', 'bld-dates-offset', '<input type="number" id="bld-dates-offset" name="offset" min="-365" max="3650" value="' . (int) $rule['offset'] . '" class="small-text">', 'Days from today: 0 is today, 1 is tomorrow.' );
				echo $row( 'On', 'bld-dates-days', self::weekday_boxes( 'weekdays', $rule['weekdays'], 'Weekdays to offer (none picked means every day)' ) );
				echo $row( 'Format', 'bld-dates-format', '<input type="text" id="bld-dates-format" name="format" value="' . esc_attr( (string) $rule['format'] ) . '" class="regular-text" placeholder="' . esc_attr( (string) get_option( 'date_format' ) ) . '">', 'How each date is shown. The saved value is always YYYY-MM-DD.' );
				echo $row( 'Time zone', 'bld-dates-tz', '<select id="bld-dates-tz" name="timezone">' . self::options( $zones, (string) $rule['timezone'] ) . '</select>' );
				break;
			case 'limits':
				echo $row( 'Blocked days', 'bld-dates-days', self::weekday_boxes( 'weekdays', $rule['weekdays'], 'Weekdays that cannot be picked' ) );
				echo $row( 'Earliest', 'bld-dates-min', '<input type="number" id="bld-dates-min" name="min" value="' . esc_attr( null === $rule['min'] ? '' : (string) $rule['min'] ) . '" class="small-text">', 'Days from today. Leave empty for no limit.' );
				echo $row( 'Latest', 'bld-dates-max', '<input type="number" id="bld-dates-max" name="max" value="' . esc_attr( null === $rule['max'] ? '' : (string) $rule['max'] ) . '" class="small-text">', 'Days from today. Leave empty for no limit.' );
				$ranges = [];
				foreach ( (array) $rule['ranges'] as $range ) {
					$ranges[] = $range[0] === $range[1] ? $range[0] : $range[0] . ' to ' . $range[1];
				}
				echo $row( 'Reserved', 'bld-dates-ranges', '<textarea id="bld-dates-ranges" name="ranges" rows="4" class="regular-text code">' . esc_textarea( implode( "\n", $ranges ) ) . '</textarea>', 'One per line: 2026-12-24 or 2026-12-24 to 2026-12-31. Holidays are always blocked.' );
				echo $row( 'Time zone (for today)', 'bld-dates-tz', '<select id="bld-dates-tz" name="timezone">' . self::options( $zones, (string) $rule['timezone'] ) . '</select>' );
				break;
			case 'endtime':
				echo $row( 'Start time field', 'bld-dates-start', '<select id="bld-dates-start" name="start">' . self::options( $times, (string) $rule['start'] ) . '</select>' );
				echo $row( 'At least', 'bld-dates-gap', '<input type="number" id="bld-dates-gap" name="gap" min="1" max="1440" value="' . max( 1, (int) $rule['gap'] ) . '" class="small-text"> minutes later' );
				break;
			case 'timedrop':
				echo $row( 'Minutes in steps of', 'bld-dates-step', '<select id="bld-dates-step" name="step">' . self::options( array_combine( [ 1, 5, 10, 15, 20, 30, 60 ], [ '1', '5', '10', '15', '20', '30', '60' ] ), (string) $rule['step'] ) . '</select>' );
				echo $row( 'First hour', 'bld-dates-from', '<input type="number" id="bld-dates-from" name="from" min="0" max="23" value="' . (int) $rule['from'] . '" class="small-text">', '24-hour clock: 9 is 9 am, 17 is 5 pm.' );
				echo $row( 'Last hour', 'bld-dates-to', '<input type="number" id="bld-dates-to" name="to" min="0" max="23" value="' . (int) $rule['to'] . '" class="small-text">' );
				break;
				// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table>';
		submit_button( $edit ? 'Save rule' : 'Add rule' );
		echo '</form>';
		if ( $edit ) {
			echo '<p><a href="' . esc_url( self::url( [ 'tab' => 'rules' ] ) ) . '">' . esc_html( 'Cancel' ) . '</a></p>';
		}
	}

	/**
	 * Saves a rule.
	 *
	 * @return void
	 */
	public static function save_rule() {
		self::guard();
		check_admin_referer( 'bld_dates_rule' );
		$post = wp_unslash( $_POST );
		$type = sanitize_key( (string) ( $post['type'] ?? '' ) );
		$form = GFAPI::get_form( absint( $post['form'] ?? 0 ) );
		if ( ! $form || ! isset( BLD_Dates_Store::TYPES[ $type ] ) ) {
			self::back( 'rules', 'Pick a form and a kind of rule.', 'error' );
		}
		$back     = [ 'form' => (int) $form['id'], 'type' => $type ];
		$targets  = self::fields( $form, self::TARGETS[ $type ] );
		$target   = absint( $post['target'] ?? 0 );
		$dates    = self::fields( $form, [ 'date' ] );
		$date_src = static function ( $value ) use ( $dates ) {
			$value = (string) $value;
			return 'today' === $value || isset( $dates[ (int) $value ] ) ? ( 'today' === $value ? 'today' : (string) (int) $value ) : null;
		};
		if ( ! isset( $targets[ $target ] ) ) {
			self::back( 'rules', 'Pick a field this rule can fill.', 'error', $back );
		}
		$zone     = (string) ( $post['timezone'] ?? '' );
		$zone     = in_array( $zone, timezone_identifiers_list(), true ) ? $zone : '';
		$weekdays = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $post['weekdays'] ?? [] ) ), static fn( $d ) => $d >= 0 && $d <= 6 ) ) );
		sort( $weekdays );
		$format = substr( sanitize_text_field( (string) ( $post['format'] ?? '' ) ), 0, 60 );
		$rule   = [ 'type' => $type, 'form' => (int) $form['id'], 'target' => $target ];
		switch ( $type ) {
			case 'populate':
				$source = $date_src( $post['source'] ?? 'today' );
				if ( null === $source || (string) $target === $source ) {
					self::back( 'rules', 'Pick today or another date field to start from.', 'error', $back );
				}
				$rule += [
					'source'   => $source,
					'amount'   => max( -3650, min( 3650, (int) ( $post['amount'] ?? 0 ) ) ),
					'unit'     => isset( self::UNITS[ $post['unit'] ?? '' ] ) ? (string) $post['unit'] : 'days',
					'format'   => $format,
					'timezone' => $zone,
					'lock'     => ! empty( $post['lock'] ),
				];
				break;
			case 'count':
				$start = $date_src( $post['start'] ?? 'today' );
				$end   = $date_src( $post['end'] ?? 'today' );
				if ( null === $start || null === $end ) {
					self::back( 'rules', 'Pick the two dates to count between.', 'error', $back );
				}
				$rule += [ 'start' => $start, 'end' => $end, 'unit' => 'business_days' === ( $post['unit'] ?? '' ) ? 'business_days' : 'days', 'inclusive' => ! empty( $post['inclusive'] ), 'timezone' => $zone ];
				break;
			case 'choices':
				$rule += [ 'count' => max( 1, min( 60, (int) ( $post['count'] ?? 7 ) ) ), 'offset' => max( -365, min( 3650, (int) ( $post['offset'] ?? 1 ) ) ), 'weekdays' => $weekdays, 'format' => $format, 'timezone' => $zone ];
				break;
			case 'limits':
				$ranges = [];
				foreach ( preg_split( '/\R/', (string) ( $post['ranges'] ?? '' ) ) as $line ) {
					$line = trim( $line );
					if ( '' === $line ) {
						continue;
					}
					if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})(?:\s*(?:to|-|\x{2013})\s*(\d{4}-\d{2}-\d{2}))?$/u', $line, $m ) || ! BLD_Dates_Calc::ymd( GFCommon::parse_date( $m[1], 'ymd_dash' ) ) || ( isset( $m[2] ) && ! BLD_Dates_Calc::ymd( GFCommon::parse_date( $m[2], 'ymd_dash' ) ) ) ) {
						self::back( 'rules', sprintf( 'This reserved line is not a date or a range: %s', $line ), 'error', $back );
					}
					$to       = $m[2] ?? $m[1];
					$ranges[] = $to < $m[1] ? [ $to, $m[1] ] : [ $m[1], $to ];
				}
				$min   = '' === trim( (string) ( $post['min'] ?? '' ) ) ? null : max( -3650, min( 3650, (int) $post['min'] ) );
				$max   = '' === trim( (string) ( $post['max'] ?? '' ) ) ? null : max( -3650, min( 3650, (int) $post['max'] ) );
				if ( null !== $min && null !== $max && $max < $min ) {
					self::back( 'rules', 'The latest date is before the earliest date.', 'error', $back );
				}
				$rule += [ 'weekdays' => $weekdays, 'min' => $min, 'max' => $max, 'ranges' => $ranges, 'timezone' => $zone ];
				break;
			case 'endtime':
				$times = self::fields( $form, [ 'time' ] );
				$start = absint( $post['start'] ?? 0 );
				if ( ! isset( $times[ $start ] ) || $start === $target ) {
					self::back( 'rules', 'Pick a different time field as the start time.', 'error', $back );
				}
				$rule += [ 'start' => $start, 'gap' => max( 1, min( 1440, (int) ( $post['gap'] ?? 60 ) ) ) ];
				break;
			case 'timedrop':
				$step = (int) ( $post['step'] ?? 15 );
				$from = max( 0, min( 23, (int) ( $post['from'] ?? 0 ) ) );
				$to   = max( 0, min( 23, (int) ( $post['to'] ?? 23 ) ) );
				$rule += [ 'step' => in_array( $step, [ 1, 5, 10, 15, 20, 30, 60 ], true ) ? $step : 15, 'from' => min( $from, $to ), 'to' => max( $from, $to ) ];
				break;
		}
		$settings = BLD_Dates_Store::get();
		$id       = sanitize_key( (string) ( $post['rule'] ?? '' ) );
		$id       = isset( $settings['rules'][ $id ] ) ? $id : 'r' . strtolower( wp_generate_password( 10, false ) );
		foreach ( $settings['rules'] as $other ) {
			if ( $other['id'] !== $id && $other['type'] === $type && (int) $other['form'] === (int) $form['id'] && (int) $other['target'] === $target ) {
				self::back( 'rules', 'That field already has a rule of this kind. Edit that rule instead.', 'error', $back );
			}
		}
		$settings['rules'][ $id ] = $rule + [ 'id' => $id ];
		BLD_Dates_Store::save( $settings );
		self::back( 'rules', 'Rule saved. Today it gives: ' . self::preview( $settings['rules'][ $id ], $form ) );
	}

	/**
	 * Deletes a rule.
	 *
	 * @return void
	 */
	public static function delete_rule() {
		self::guard();
		check_admin_referer( 'bld_dates_rule' );
		$id       = sanitize_key( wp_unslash( (string) ( $_POST['rule'] ?? '' ) ) );
		$settings = BLD_Dates_Store::get();
		unset( $settings['rules'][ $id ] );
		BLD_Dates_Store::save( $settings );
		self::back( 'rules', 'Rule deleted.' );
	}

	/**
	 * Holidays tab: holiday list and weekend days.
	 *
	 * @return void
	 */
	private static function tab_holidays() {
		$settings = BLD_Dates_Store::get();
		$lines    = [];
		foreach ( $settings['holidays'] as $date => $label ) {
			$lines[] = trim( $date . ' ' . $label );
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bld_dates_holidays' );
		echo '<input type="hidden" name="action" value="bld_dates_save_holidays"><table class="form-table" role="presentation"><tbody>';
		printf( '<tr><th scope="row"><label for="bld-dates-holidays">Holidays</label></th><td><textarea id="bld-dates-holidays" name="holidays" rows="10" class="large-text code" placeholder="2026-12-25 Christmas">%s</textarea><p class="description">One per line: the date as YYYY-MM-DD, then an optional name. Business days skip them, date choices leave them out and limited date pickers block them.</p></td></tr>', esc_textarea( implode( "\n", $lines ) ) );
		echo '<tr><th scope="row">Weekend</th><td>' . self::weekday_boxes( 'weekend', $settings['weekend'], 'Days that are not business days' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo '</tbody></table>';
		submit_button( 'Save holidays' );
		echo '</form>';
	}

	/**
	 * Saves holidays and weekend days.
	 *
	 * @return void
	 */
	public static function save_holidays() {
		self::guard();
		check_admin_referer( 'bld_dates_holidays' );
		$post     = wp_unslash( $_POST );
		$holidays = [];
		foreach ( preg_split( '/\R/', is_scalar( $post['holidays'] ?? '' ) ? (string) ( $post['holidays'] ?? '' ) : '' ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})\s*(.*)$/', $line, $m ) || ! BLD_Dates_Calc::ymd( GFCommon::parse_date( $m[1], 'ymd_dash' ) ) ) {
				self::back( 'holidays', sprintf( 'This line does not start with a date as YYYY-MM-DD: %s', $line ), 'error' );
			}
			$holidays[ $m[1] ] = substr( sanitize_text_field( $m[2] ), 0, 80 );
		}
		ksort( $holidays );
		$weekend = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $post['weekend'] ?? [] ) ), static fn( $d ) => $d >= 0 && $d <= 6 ) ) );
		sort( $weekend );
		$settings             = BLD_Dates_Store::get();
		$settings['holidays'] = $holidays;
		$settings['weekend']  = $weekend;
		BLD_Dates_Store::save( $settings );
		self::back( 'holidays', sprintf( 'Saved %d holiday(s).', count( $holidays ) ) );
	}

	/**
	 * Modules tab.
	 *
	 * @return void
	 */
	private static function tab_modules() {
		$settings = BLD_Dates_Store::get();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bld_dates_modules' );
		echo '<input type="hidden" name="action" value="bld_dates_save_modules"><p>A module that is off ignores its rules (they are kept).</p><fieldset><legend class="screen-reader-text">Modules</legend>';
		foreach ( BLD_Dates_Store::MODULES as $slug => $label ) {
			printf( '<p><label><input type="checkbox" name="modules[%1$s]" value="1"%2$s> %3$s</label></p>', esc_attr( $slug ), checked( $settings['modules'][ $slug ], true, false ), esc_html( $label ) );
		}
		echo '</fieldset>';
		submit_button( 'Save modules' );
		echo '</form>';
	}

	/**
	 * Saves module switches.
	 *
	 * @return void
	 */
	public static function save_modules() {
		self::guard();
		check_admin_referer( 'bld_dates_modules' );
		$posted   = isset( $_POST['modules'] ) && is_array( $_POST['modules'] ) ? wp_unslash( $_POST['modules'] ) : [];
		$settings = BLD_Dates_Store::get();
		foreach ( array_keys( BLD_Dates_Store::MODULES ) as $slug ) {
			$settings['modules'][ $slug ] = ! empty( $posted[ $slug ] );
		}
		BLD_Dates_Store::save( $settings );
		self::back( 'modules', 'Modules saved.' );
	}

	/**
	 * Help tab.
	 *
	 * @return void
	 */
	private static function tab_help() {
		$items = [
			'Pick a form and a kind of rule on the Rules tab, then pick its fields from the lists. The Rules tab shows what each rule gives today.',
			'Populate a date starts from today or another date field and adds days, business days, weeks, months or years. Lock it to make the field read-only and work it out again when the form is sent.',
			'Into text, number and hidden fields, give a PHP date format: U is a Unix timestamp, Y the year, Q the quarter (1 to 4).',
			'Days between dates fills a number field, live as dates are picked and again on the server.',
			'Dates as choices fills a dropdown or radio field with the next dates on the weekdays you pick. The saved value is YYYY-MM-DD.',
			'Date picker limits block weekdays, holidays and reserved ranges, and set the earliest and latest date. The server refuses blocked dates too.',
			'Business days skip the weekend days and holidays on the Holidays tab.',
			'Time rules keep an end time after a start time, and show hours and minutes as lists.',
		];
		echo '<ul style="list-style:disc;margin-left:20px">';
		foreach ( $items as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul><p><a href="' . esc_url( 'https://brightleafdigital.io/code/' ) . '">' . esc_html( 'More Gravity Forms snippets in the BrightLeaf Digital library' ) . '</a></p>';
	}

	/**
	 * Names lite single settings no rule here covers.
	 *
	 * @return void
	 */
	public static function lite_notices() {
		if ( ! GFCommon::current_user_can_any( BLD_DATES_CAPABILITY ) ) {
			return;
		}
		$lites    = [
			'relative_date' => [ 'BLD_DATESLITE_1_FIELDS', 'populate', 'Populate a Date Field Relative to Today in Gravity Forms' ],
			'date_diff'     => [ 'BLD_DATESLITE_2_COUNTS', 'count', 'Count Days or Business Days Between Two Dates in Gravity Forms' ],
			'date_choices'  => [ 'BLD_DATESLITE_3_FIELDS', 'choices', 'Use Upcoming Dates as Dropdown Choices in Gravity Forms' ],
			'picker_limits' => [ 'BLD_DATESLITE_4_FIELDS', 'limits', 'Block Weekends and Holidays in the Gravity Forms Date Picker' ],
		];
		$settings = BLD_Dates_Store::get();
		foreach ( $lites as $module => $lite ) {
			if ( ! BLD_Dates_Store::module_enabled( $module ) || ! defined( $lite[0] ) || ! is_array( constant( $lite[0] ) ) ) {
				continue;
			}
			$uncovered = [];
			foreach ( array_keys( constant( $lite[0] ) ) as $key ) {
				$parts   = explode( '.', (string) $key );
				$covered = false;
				foreach ( $settings['rules'] as $rule ) {
					$covered = $covered || ( $lite[1] === $rule['type'] && (int) $rule['form'] === (int) $parts[0] && (int) $rule['target'] === (int) ( $parts[1] ?? 0 ) );
				}
				if ( ! $covered ) {
					$uncovered[] = sprintf( 'form %1$d field %2$d', (int) $parts[0], (int) ( $parts[1] ?? 0 ) );
				}
			}
			$days = [];
			foreach ( [ 'BLD_DATESLITE_1_HOLIDAYS', 'BLD_DATESLITE_2_HOLIDAYS', 'BLD_DATESLITE_3_SKIP', 'BLD_DATESLITE_4_HOLIDAYS' ] as $const ) {
				if ( 0 === strpos( $const, 'BLD_DATESLITE_' . substr( $lite[0], 14, 1 ) ) && defined( $const ) && is_array( constant( $const ) ) ) {
					$days = array_merge( $days, array_diff( array_map( 'strval', constant( $const ) ), array_keys( $settings['holidays'] ) ) );
				}
			}
			$parts = [];
			if ( $uncovered ) {
				$parts[] = 'its rules for ' . implode( ', ', $uncovered ) . ' have no rule here';
			}
			if ( $days ) {
				$parts[] = 'its holidays ' . implode( ', ', $days ) . ' are not on the Holidays tab';
			}
			if ( $parts ) {
				printf(
					'<div class="notice notice-warning"><p>%s</p></div>',
					esc_html( sprintf( '"%1$s" is standing down because the Date Rules suite runs the same module, so %2$s. Add them on Forms > Date Rules, or turn that module off.', $lite[2], implode( ' and ', $parts ) ) )
				);
			}
		}
	}
}

/**
 * Whether the suite runs a module. Lite singles stand down when it does.
 *
 * @param string $slug relative_date, date_diff, date_choices, picker_limits, time_order or time_dropdowns.
 * @return bool
 */
function bld_dates_module_enabled( $slug ) {
	return BLD_Dates_Store::module_enabled( (string) $slug );
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) || ! class_exists( 'GFCommon' ) ) {
			error_log( '[bld-dates] Gravity Forms is not active; Date Rules is idle.' );
			return;
		}
		BLD_Dates_Runtime::boot();
		if ( is_admin() ) {
			BLD_Dates_Admin::boot();
		}
	},
	5
);
