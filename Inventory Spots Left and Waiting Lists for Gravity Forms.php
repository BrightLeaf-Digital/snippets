<?php
/**
 * Inventory Spots Left and Waiting Lists for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_inventory_pools, bld_inventory_db_version
 * @cleanup-cron bld_inventory_reset
 * @cleanup-on delete
 *
 * GOAL:
 * Cap how many of a product or a choice can be taken across all entries, show what is left,
 * reset stock every day, every week or per event date, share one stock pool across fields and
 * forms, and take a waiting list once a pool is full.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - MySQL 5.7 or MariaDB 10.0 or later (named locks).
 *
 * CONFIGURATION:
 * - `BLD_INVENTORY_CAPABILITY`: capability needed to open Forms > Inventory. Pools, modules,
 *   the unpaid hold time and time-slot rules are set on that screen.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Open Forms > Inventory and add a pool: a name, a limit, and the form, field and (optionally)
 *   choice it draws from. Add more sources to share one pool across fields and forms.
 * - Pick when stock resets: never, daily at site midnight, weekly on the site's first day of the
 *   week, or per date picked in a date field (one stock count per event date).
 * - Pick what happens when a pool runs out: disable the choice, hide it, or take the entry onto
 *   the waiting list.
 * - Pick whether every entry counts or only paid ones. Unpaid entries hold their stock for the
 *   hold time set on the Modules tab.
 * - Show what is left anywhere: [bld_inventory pool="Workshop seats" show="remaining"]. show can
 *   be remaining, used or limit; date="2026-12-24" picks one event date of a date pool.
 * - On the Modules tab, list choice fields whose choices are times of day ("9:00 am"): times
 *   that have passed, plus a buffer, close for the day.
 * - "Count existing entries" on the Stock tab adds entries made before the pool existed.
 *
 * FEATURES:
 * - The last unit goes to one person only: a submission locks the pool in the database and
 *   counts again inside the lock, so two people submitting together never both get it.
 * - Product quantities, dropdowns, radio buttons, checkboxes and multi-selects can draw stock.
 * - Refunds release stock by the refunded quantity. Trashed, spam and deleted entries release
 *   theirs, and an entry restored from the trash takes its stock back when there is room.
 * - Live stock per pool and period, and the waiting list per pool, on the admin screen.
 * - Labels such as "(3 left)" and "(sold out)" on choices, in your own words.
 *
 * FILTERS:
 * Decide whether an entry counts as paid in a paid-only pool (for gateways outside the Gravity
 * Forms payment framework):
 *
 *     add_filter( 'bld_inventory_count_entry', function ( $counts, $entry, $pool ) {
 *         return $counts;
 *     }, 10, 3 );
 *
 * Change the stock a pool has left:
 *
 *     add_filter( 'bld_inventory_available', function ( $remaining, $pool, $period ) {
 *         return $remaining;
 *     }, 10, 3 );
 *
 * NOTES:
 * - The lite singles "Limit Product Quantity Across All Entries in Gravity Forms" and "Show Spots
 *   Left and Disable Full Choices in Gravity Forms" stand down while this suite runs the same
 *   module. An admin notice names any of their limits no pool here covers.
 * - Pairs with "Reserve and Release Inventory on Gravity Flow Approval" and "Inventory and Capacity
 *   Dashboard for GravityOps Charts", which read the pools set up here.
 * - Resets need no scheduled job: each day, week or event date has its own count. The daily
 *   bld_inventory_reset job only confirms late payments.
 * - A partial refund that is not a whole number of units of one product is left to a person: the
 *   entry gets a note and the site admin gets an email.
 * - Date pools label their choices once the date is known (a date field on an earlier page).
 *   The count is always checked on submit.
 */

// === BEGIN CONFIG ===
/**
 * Who can manage stock.
 *
 * @config string Capability required to open the Forms > Inventory screen
 */
const BLD_INVENTORY_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else.
if ( isset( $snippet_id, $reason ) ) {
	global $wpdb;
	$bld_inventory_table = $wpdb->base_prefix . 'bld_inventory_ledger';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $bld_inventory_table ) ) === $bld_inventory_table ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$bld_inventory_table} WHERE blog_id = %d", get_current_blog_id() ) );
		if ( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$bld_inventory_table}" ) ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$bld_inventory_table}" );
		}
	}
}
// END GOCSM DELETE

if ( ! defined( 'BLD_INVENTORY_ACTIVE' ) ) {
	define( 'BLD_INVENTORY_ACTIVE', true );
}

/**
 * Settings: pools, modules, hold time and time-slot rules, kept in one option.
 */
final class BLD_Inventory_Store {

	const OPTION  = 'bld_inventory_pools';
	const MODULES = [
		'product_limits' => 'Product quantity limits',
		'choice_limits'  => 'Choice limits (dropdown, radio, checkbox, multi-select)',
		'waitlist'       => 'Waiting list when a pool is full',
		'timeslots'      => 'Time-slot choices that close',
		'shortcode'      => '[bld_inventory] shortcode',
	];

	/** @var array|null */
	private static $cache = null;

	/**
	 * All settings, with defaults filled in.
	 *
	 * @return array
	 */
	public static function get() {
		if ( null === self::$cache ) {
			$raw         = get_option( self::OPTION, [] );
			$raw         = is_array( $raw ) ? $raw : [];
			$modules     = isset( $raw['modules'] ) && is_array( $raw['modules'] ) ? $raw['modules'] : [];
			$pools       = isset( $raw['pools'] ) && is_array( $raw['pools'] ) ? $raw['pools'] : [];
			$settings  = [
				'pools'        => [],
				'modules'      => [],
				'hold_minutes' => isset( $raw['hold_minutes'] ) ? max( 1, (int) $raw['hold_minutes'] ) : 30,
				'timeslots'    => isset( $raw['timeslots'] ) && is_array( $raw['timeslots'] ) ? $raw['timeslots'] : [],
			];
			foreach ( array_keys( self::MODULES ) as $slug ) {
				$settings['modules'][ $slug ] = isset( $modules[ $slug ] ) ? (bool) $modules[ $slug ] : true;
			}
			foreach ( $pools as $pool ) {
				if ( is_array( $pool ) && ! empty( $pool['id'] ) ) {
					$pool                                  = self::normalize_pool( $pool );
					$settings['pools'][ $pool['id'] ] = $pool;
				}
			}
			self::$cache = $settings;
		}
		return self::$cache;
	}

	/**
	 * Saves settings.
	 *
	 * @param array $data Settings in the shape get() returns.
	 * @return void
	 */
	public static function save( $data ) {
		update_option( self::OPTION, $data, false );
		self::$cache = null;
	}

	/**
	 * Cleans one pool definition.
	 *
	 * @param array $pool Raw pool.
	 * @return array
	 */
	public static function normalize_pool( $pool ) {
		$sources = [];
		foreach ( (array) rgar( $pool, 'sources' ) as $source ) {
			if ( ! is_array( $source ) || ! absint( rgar( $source, 'form' ) ) || ! absint( rgar( $source, 'field' ) ) ) {
				continue;
			}
			$sources[] = [
				'form'       => absint( $source['form'] ),
				'field'      => absint( $source['field'] ),
				'choice'     => (string) rgar( $source, 'choice', '' ),
				'qty_field'  => absint( rgar( $source, 'qty_field' ) ),
				'date_field' => absint( rgar( $source, 'date_field' ) ),
			];
		}
		$pick = static function ( $value, $allowed, $default ) {
			return in_array( $value, $allowed, true ) ? $value : $default;
		};
		return [
			'id'             => sanitize_key( (string) $pool['id'] ),
			'name'           => (string) rgar( $pool, 'name', 'Pool' ),
			'limit'          => max( 0, (int) rgar( $pool, 'limit', 0 ) ),
			'sources'        => $sources,
			'reset'          => $pick( (string) rgar( $pool, 'reset' ), [ 'none', 'daily', 'weekly', 'date' ], 'none' ),
			'count'          => $pick( (string) rgar( $pool, 'count' ), [ 'all', 'paid' ], 'all' ),
			'sold_out'       => $pick( (string) rgar( $pool, 'sold_out' ), [ 'disable', 'hide', 'waitlist' ], 'disable' ),
			'label'          => (string) rgar( $pool, 'label', '({remaining} left)' ),
			'sold_out_label' => (string) rgar( $pool, 'sold_out_label', '(sold out)' ),
			'waitlist_label' => (string) rgar( $pool, 'waitlist_label', '(waiting list)' ),
		];
	}

	/**
	 * All pools, keyed by pool ID.
	 *
	 * @return array[]
	 */
	public static function pools() {
		return self::get()['pools'];
	}

	/**
	 * One pool by ID or by name (case-insensitive).
	 *
	 * @param string $key Pool ID or name.
	 * @return array|null
	 */
	public static function pool( $key ) {
		$pools = self::pools();
		$key   = (string) $key;
		if ( isset( $pools[ $key ] ) ) {
			return $pools[ $key ];
		}
		foreach ( $pools as $pool ) {
			if ( 0 === strcasecmp( trim( $pool['name'] ), trim( $key ) ) ) {
				return $pool;
			}
		}
		return null;
	}

	/**
	 * Whether a module is switched on.
	 *
	 * @param string $slug Module slug.
	 * @return bool
	 */
	public static function module_enabled( $slug ) {
		return ! empty( self::get()['modules'][ $slug ] );
	}

	/**
	 * Unpaid hold time in seconds.
	 *
	 * @return int
	 */
	public static function hold_seconds() {
		return self::get()['hold_minutes'] * MINUTE_IN_SECONDS;
	}

	/**
	 * Pools drawing from a form, with the source that matched.
	 *
	 * @param int $form_id Form ID.
	 * @return array[] Each [ 'pool' => array, 'source' => array ].
	 */
	public static function sources_for_form( $form_id ) {
		$out = [];
		foreach ( self::pools() as $pool ) {
			foreach ( $pool['sources'] as $source ) {
				if ( (int) $source['form'] === (int) $form_id ) {
					$out[] = [ 'pool' => $pool, 'source' => $source ];
				}
			}
		}
		return $out;
	}
}

/**
 * The stock ledger: one row per entry, pool, period and item.
 *
 * States: reserved (counts; in paid-only pools only within the hold time), confirmed (paid,
 * counts), waitlist, trashed and trashed_wl (entry in trash or spam), released, refund (marker).
 */
final class BLD_Inventory_Ledger {

	const DB_VERSION = '1';

	/** @var string[] Lock names this request holds. */
	private static $locks = [];

	/**
	 * Ledger table name; one table per network, rows keyed by site.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'bld_inventory_ledger';
	}

	/**
	 * Creates or upgrades the table.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( get_option( 'bld_inventory_db_version' ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			blog_id bigint(20) unsigned NOT NULL DEFAULT 0,
			pool_id varchar(32) NOT NULL,
			period varchar(32) NOT NULL DEFAULT '',
			entry_id bigint(20) unsigned NOT NULL,
			form_id bigint(20) unsigned NOT NULL DEFAULT 0,
			item_key varchar(64) NOT NULL,
			item_label varchar(191) NOT NULL DEFAULT '',
			qty int(11) NOT NULL DEFAULT 0,
			state varchar(16) NOT NULL DEFAULT 'reserved',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY entry_item (blog_id,pool_id,period,entry_id,item_key),
			KEY pool_period (blog_id,pool_id,period,state),
			KEY entry (blog_id,entry_id)
			) {$collate};"
		);
		update_option( 'bld_inventory_db_version', self::DB_VERSION, true );
	}

	/**
	 * Database lock name for one pool period on this site.
	 *
	 * @param string $pool_id Pool ID.
	 * @param string $period  Period key.
	 * @return string
	 */
	public static function lock_name( $pool_id, $period ) {
		return 'bld_inv_' . md5( get_current_blog_id() . '|' . $pool_id . '|' . $period );
	}

	/**
	 * Takes named locks in a fixed order, all or none.
	 *
	 * @param string[] $names Lock names.
	 * @return bool
	 */
	public static function lock( $names ) {
		global $wpdb;
		$names = array_values( array_unique( $names ) );
		sort( $names );
		$taken = [];
		foreach ( $names as $name ) {
			if ( in_array( $name, self::$locks, true ) ) {
				continue;
			}
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $name ) ) ) {
				foreach ( $taken as $held ) {
					$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $held ) );
				}
				self::$locks = array_values( array_diff( self::$locks, $taken ) );
				return false;
			}
			$taken[]       = $name;
			self::$locks[] = $name;
		}
		return true;
	}

	/**
	 * Releases every lock this request holds.
	 *
	 * @return void
	 */
	public static function release_locks() {
		global $wpdb;
		foreach ( self::$locks as $name ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
		self::$locks = [];
	}

	/**
	 * Units counted against a pool period.
	 *
	 * @param array  $pool          Pool.
	 * @param string $period        Period key.
	 * @param int    $exclude_entry Entry to leave out of the count.
	 * @return int
	 */
	public static function counted( $pool, $period, $exclude_entry = 0 ) {
		global $wpdb;
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - BLD_Inventory_Store::hold_seconds() );
		$paid   = 'paid' === $pool['count'] ? 1 : 0;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(qty),0) FROM {$table}
				WHERE blog_id = %d AND pool_id = %s AND period = %s AND entry_id <> %d
				AND ( state = 'confirmed' OR ( state = 'reserved' AND ( %d = 0 OR created_at >= %s ) ) )",
				get_current_blog_id(),
				$pool['id'],
				(string) $period,
				(int) $exclude_entry,
				$paid,
				$cutoff
			)
		);
	}

	/**
	 * Units a pool period has left.
	 *
	 * @param array  $pool   Pool.
	 * @param string $period Period key.
	 * @return int
	 */
	public static function remaining( $pool, $period ) {
		$remaining = max( 0, (int) $pool['limit'] - self::counted( $pool, $period ) );
		return (int) apply_filters( 'bld_inventory_available', $remaining, $pool, (string) $period );
	}

	/**
	 * Writes ledger rows for an entry. A row that already exists is left alone.
	 *
	 * @param int   $entry_id Entry ID.
	 * @param int   $form_id  Form ID.
	 * @param array $items    Items from BLD_Inventory_Items, each with a state.
	 * @return int Rows written.
	 */
	public static function insert( $entry_id, $form_id, $items ) {
		global $wpdb;
		$table   = self::table();
		$now     = current_time( 'mysql', true );
		$written = 0;
		foreach ( $items as $item ) {
			$written += (int) $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$table} (blog_id, pool_id, period, entry_id, form_id, item_key, item_label, qty, state, created_at, updated_at)
					VALUES (%d, %s, %s, %d, %d, %s, %s, %d, %s, %s, %s)",
					get_current_blog_id(),
					$item['pool_id'],
					$item['period'],
					$entry_id,
					$form_id,
					$item['item_key'],
					mb_substr( (string) $item['label'], 0, 191 ),
					(int) $item['qty'],
					$item['state'],
					$now,
					$now
				)
			);
		}
		return $written;
	}

	/**
	 * Claims a once-only marker for an entry (for example one refund).
	 *
	 * @param int    $entry_id Entry ID.
	 * @param int    $form_id  Form ID.
	 * @param string $key      Marker key.
	 * @return bool True the first time only.
	 */
	public static function claim_marker( $entry_id, $form_id, $key ) {
		$item = [
			'pool_id'  => '_marker',
			'period'   => '',
			'item_key' => substr( $key, 0, 64 ),
			'label'    => '',
			'qty'      => 0,
			'state'    => 'refund',
		];
		return 1 === self::insert( $entry_id, $form_id, [ $item ] );
	}

	/**
	 * Ledger rows of an entry.
	 *
	 * @param int      $entry_id Entry ID.
	 * @param string[] $states   Only these states; empty for all but markers.
	 * @return array[]
	 */
	public static function entry_rows( $entry_id, $states = [] ) {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE blog_id = %d AND entry_id = %d AND pool_id <> '_marker' ORDER BY id",
				get_current_blog_id(),
				$entry_id
			),
			ARRAY_A
		);
		if ( $states ) {
			$rows = array_values(
				array_filter(
					(array) $rows,
					static function ( $row ) use ( $states ) {
						return in_array( $row['state'], $states, true );
					}
				)
			);
		}
		return (array) $rows;
	}

	/**
	 * Moves an entry's rows from some states to another, optionally for one pool.
	 *
	 * @param int      $entry_id Entry ID.
	 * @param string[] $from     States to move.
	 * @param string   $to       New state.
	 * @param string   $pool_id  Limit to one pool, or '' for all.
	 * @return int Rows changed.
	 */
	public static function move( $entry_id, $from, $to, $pool_id = '' ) {
		global $wpdb;
		$table = self::table();
		$in    = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		$args  = array_merge( [ $to, current_time( 'mysql', true ), get_current_blog_id(), $entry_id ], $from );
		$sql   = "UPDATE {$table} SET state = %s, updated_at = %s WHERE blog_id = %d AND entry_id = %d AND state IN ({$in})";
		if ( '' !== $pool_id ) {
			$sql   .= ' AND pool_id = %s';
			$args[] = $pool_id;
		}
		return (int) $wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * Changes one row.
	 *
	 * @param int    $row_id Row ID.
	 * @param int    $qty    New quantity.
	 * @param string $state  New state.
	 * @return void
	 */
	public static function update_row( $row_id, $qty, $state ) {
		global $wpdb;
		$wpdb->update(
			self::table(),
			[ 'qty' => (int) $qty, 'state' => $state, 'updated_at' => current_time( 'mysql', true ) ],
			[ 'id' => (int) $row_id ],
			[ '%d', '%s', '%s' ],
			[ '%d' ]
		);
	}

	/**
	 * Deletes an entry's rows.
	 *
	 * @param int $entry_id Entry ID.
	 * @return void
	 */
	public static function delete_entry( $entry_id ) {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'blog_id' => get_current_blog_id(), 'entry_id' => (int) $entry_id ], [ '%d', '%d' ] );
	}

	/**
	 * Units used per period of a pool, newest first.
	 *
	 * @param array $pool  Pool.
	 * @param int   $limit Most periods returned.
	 * @return array Period => used units.
	 */
	public static function usage_by_period( $pool, $limit = 30 ) {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT period FROM {$table} WHERE blog_id = %d AND pool_id = %s ORDER BY period DESC LIMIT %d",
				get_current_blog_id(),
				$pool['id'],
				$limit
			)
		);
		$out = [];
		foreach ( (array) $rows as $period ) {
			$out[ $period ] = self::counted( $pool, $period );
		}
		return $out;
	}

	/**
	 * Waiting-list rows, newest first.
	 *
	 * @param string $pool_id Pool ID, or '' for every pool.
	 * @return array[]
	 */
	public static function waitlist( $pool_id = '' ) {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT * FROM {$table} WHERE blog_id = %d AND state = 'waitlist'";
		$args  = [ get_current_blog_id() ];
		if ( '' !== $pool_id ) {
			$sql   .= ' AND pool_id = %s';
			$args[] = $pool_id;
		}
		$sql .= ' ORDER BY id DESC LIMIT 500';
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
	}

	/**
	 * Reserved rows older than the hold time, for the daily check.
	 *
	 * @return array[]
	 */
	public static function stale_reserved() {
		global $wpdb;
		$table = self::table();
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE blog_id = %d AND state = 'reserved' AND created_at < %s AND created_at >= %s ORDER BY id LIMIT 500",
				get_current_blog_id(),
				gmdate( 'Y-m-d H:i:s', time() - BLD_Inventory_Store::hold_seconds() ),
				gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS )
			),
			ARRAY_A
		);
	}
}

/**
 * Works out what an entry or a submission takes from which pool.
 */
final class BLD_Inventory_Items {

	/**
	 * Period key of a pool for an entry: 'all', a site date, 'W' + week start, or an event date.
	 *
	 * @param array $pool   Pool.
	 * @param array $source Source that matched.
	 * @param array $entry  Entry or submission values ( [] for now ).
	 * @return string|null Null when a date pool has no valid date.
	 */
	public static function period( $pool, $source, $entry ) {
		$tz = wp_timezone();
		if ( 'date' === $pool['reset'] ) {
			$value = (string) rgar( $entry, (string) $source['date_field'] );
			$date  = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $tz );
			return ( $date && $date->format( 'Y-m-d' ) === $value ) ? $value : null;
		}
		if ( 'none' === $pool['reset'] ) {
			return 'all';
		}
		$created = (string) rgar( $entry, 'date_created' );
		try {
			$when = '' !== $created ? new DateTimeImmutable( $created, new DateTimeZone( 'UTC' ) ) : new DateTimeImmutable( 'now', $tz );
		} catch ( Exception $e ) {
			$when = new DateTimeImmutable( 'now', $tz );
		}
		$when = $when->setTimezone( $tz );
		if ( 'daily' === $pool['reset'] ) {
			return $when->format( 'Y-m-d' );
		}
		$diff = ( (int) $when->format( 'w' ) - (int) get_option( 'start_of_week', 1 ) + 7 ) % 7;
		return 'W' . $when->modify( '-' . $diff . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * Whether a field is priced (product or option).
	 *
	 * @param GF_Field $field Field.
	 * @return bool
	 */
	public static function is_pricing( $field ) {
		return in_array( $field->type, [ 'product', 'option' ], true );
	}

	/**
	 * Whether a product field is a single item with no choices.
	 *
	 * @param GF_Field $field Field.
	 * @return bool
	 */
	public static function is_single_product( $field ) {
		return 'product' === $field->type && in_array( $field->get_input_type(), [ 'singleproduct', 'calculation', 'hiddenproduct', 'price' ], true );
	}

	/**
	 * Choice values selected in a field, without "|price" on priced fields.
	 *
	 * @param GF_Field $field Field.
	 * @param array    $entry Entry or submission values.
	 * @return string[]
	 */
	public static function selected_values( $field, $entry ) {
		$type   = $field->get_input_type();
		$values = [];
		if ( 'checkbox' === $type && is_array( $field->inputs ) ) {
			foreach ( $field->inputs as $input ) {
				$value = (string) rgar( $entry, (string) $input['id'] );
				if ( '' !== $value ) {
					$values[] = $value;
				}
			}
		} elseif ( 'multiselect' === $type ) {
			$raw     = rgar( $entry, (string) $field->id );
			$decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
			$values  = is_array( $decoded ) ? $decoded : ( '' !== (string) $raw ? explode( ',', (string) $raw ) : [] );
		} else {
			$value = rgar( $entry, (string) $field->id );
			if ( is_scalar( $value ) && '' !== (string) $value ) {
				$values[] = (string) $value;
			}
		}
		if ( self::is_pricing( $field ) ) {
			foreach ( $values as $i => $value ) {
				$pipe         = strrpos( (string) $value, '|' );
				$values[ $i ] = false === $pipe ? (string) $value : substr( (string) $value, 0, $pipe );
			}
		}
		return array_map( 'strval', $values );
	}

	/**
	 * Items an entry or submission takes, one per pool, period and field choice.
	 *
	 * @param array  $form    Form.
	 * @param array  $entry   Entry or submission values.
	 * @param string $pool_id Only this pool, or '' for all.
	 * @return array[] Each pool_id, period, item_key, label, qty, field_id, page, state.
	 */
	public static function from_entry( $form, $entry, $pool_id = '' ) {
		$items    = [];
		$products = null;
		foreach ( BLD_Inventory_Store::sources_for_form( (int) rgar( $form, 'id' ) ) as $pair ) {
			$pool   = $pair['pool'];
			$source = $pair['source'];
			if ( '' !== $pool_id && $pool['id'] !== $pool_id ) {
				continue;
			}
			$field = GFAPI::get_field( $form, $source['field'] );
			if ( ! $field || ! BLD_Inventory_Store::module_enabled( self::is_pricing( $field ) ? 'product_limits' : 'choice_limits' ) ) {
				continue;
			}
			$period = self::period( $pool, $source, $entry );
			if ( null === $period ) {
				continue;
			}
			$qty = 1;
			if ( self::is_pricing( $field ) ) {
				if ( null === $products ) {
					$products = GFCommon::get_product_fields( $form, $entry );
				}
				$product_id = 'option' === $field->type ? (int) $field->productField : (int) $field->id;
				$qty        = (int) rgars( $products, 'products/' . $product_id . '/quantity' );
			}
			if ( $source['qty_field'] ) {
				$qty = (int) GFCommon::to_number( (string) rgar( $entry, (string) $source['qty_field'] ) );
			}
			if ( $qty <= 0 ) {
				continue;
			}
			if ( self::is_single_product( $field ) || empty( $field->choices ) ) {
				$items[] = self::item( $pool, $period, $field, '', $qty );
				continue;
			}
			foreach ( self::selected_values( $field, $entry ) as $value ) {
				if ( '' !== $source['choice'] && $value !== $source['choice'] ) {
					continue;
				}
				$items[] = self::item( $pool, $period, $field, $value, $qty );
			}
		}
		return $items;
	}

	/**
	 * Builds one item.
	 *
	 * @param array    $pool   Pool.
	 * @param string   $period Period key.
	 * @param GF_Field $field  Field.
	 * @param string   $value  Choice value, or '' for the whole field.
	 * @param int      $qty    Units.
	 * @return array
	 */
	private static function item( $pool, $period, $field, $value, $qty ) {
		$label = (string) ( '' !== (string) $field->label ? $field->label : $field->adminLabel );
		if ( '' !== $value ) {
			$text = $value;
			foreach ( (array) $field->choices as $choice ) {
				if ( (string) rgar( $choice, 'value' ) === $value ) {
					$text = (string) rgar( $choice, 'text' );
					break;
				}
			}
			$label .= ': ' . $text;
		}
		return [
			'pool_id'  => $pool['id'],
			'period'   => (string) $period,
			'item_key' => 'f' . (int) $field->id . ( '' !== $value ? ':' . substr( md5( $value ), 0, 16 ) : '' ),
			'label'    => wp_strip_all_tags( $label ),
			'qty'      => (int) $qty,
			'field_id' => (int) $field->id,
			'page'     => max( 1, (int) $field->pageNumber ),
			'state'    => 'reserved',
		];
	}
}

/**
 * Front end, submissions, payments and entry changes.
 */
final class BLD_Inventory_Runtime {

	/** @var array Items checked in validation, per form ID, waiting for their entry. */
	private static $pending = [];

	/** @var bool Whether the shutdown lock release is registered. */
	private static $shutdown = false;

	/**
	 * Wires the hooks of the modules that are on.
	 *
	 * @return void
	 */
	public static function boot() {
		BLD_Inventory_Ledger::maybe_install();
		if ( ! wp_next_scheduled( 'bld_inventory_reset' ) ) {
			wp_schedule_event( ( new DateTimeImmutable( 'tomorrow', wp_timezone() ) )->getTimestamp(), 'daily', 'bld_inventory_reset' );
		}
		add_action( 'bld_inventory_reset', [ __CLASS__, 'daily' ] );

		$limits = BLD_Inventory_Store::module_enabled( 'product_limits' ) || BLD_Inventory_Store::module_enabled( 'choice_limits' );
		if ( $limits || BLD_Inventory_Store::module_enabled( 'timeslots' ) ) {
			add_filter( 'gform_pre_render', [ __CLASS__, 'pre_render' ], 20, 1 );
			add_filter( 'gform_field_choice_markup_pre_render', [ __CLASS__, 'choice_markup' ], 20, 4 );
			add_filter( 'gform_validation', [ __CLASS__, 'validate' ], 15, 2 );
		}
		if ( $limits ) {
			add_action( 'gform_entry_created', [ __CLASS__, 'entry_created' ], 10, 2 );
			add_action( 'gform_post_payment_action', [ __CLASS__, 'payment_action' ], 10, 2 );
			add_action( 'gform_update_status', [ __CLASS__, 'status_changed' ], 10, 3 );
			add_action( 'gform_delete_entry', [ __CLASS__, 'entry_deleted' ], 10, 1 );
			add_action( 'gform_after_update_entry', [ __CLASS__, 'entry_updated' ], 10, 3 );
		}
		if ( BLD_Inventory_Store::module_enabled( 'shortcode' ) ) {
			add_shortcode( 'bld_inventory', [ __CLASS__, 'shortcode' ] );
		}
	}

	/**
	 * Submission values of this form, when it is being submitted.
	 *
	 * @param array $form Form.
	 * @return array
	 */
	private static function current_values( $form ) {
		$lead = GFFormsModel::get_current_lead( $form );
		return ( is_array( $lead ) && (int) rgar( $lead, 'form_id' ) === (int) $form['id'] ) ? $lead : [];
	}

	/**
	 * Label text for a pool's stock.
	 *
	 * @param array $pool      Pool.
	 * @param int   $remaining Units left.
	 * @return string
	 */
	private static function label_text( $pool, $remaining ) {
		if ( $remaining > 0 ) {
			return str_replace( '{remaining}', (string) $remaining, $pool['label'] );
		}
		return 'waitlist' === $pool['sold_out'] && BLD_Inventory_Store::module_enabled( 'waitlist' ) ? $pool['waitlist_label'] : $pool['sold_out_label'];
	}

	/**
	 * Adds stock labels, and disables or hides sold-out and closed choices.
	 *
	 * @param array $form Form (filter value).
	 * @return array
	 */
	public static function pre_render( $form ) {
		if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
			return $form;
		}
		$values = self::current_values( $form );
		foreach ( BLD_Inventory_Store::sources_for_form( (int) $form['id'] ) as $pair ) {
			self::label_source( $form, $pair['pool'], $pair['source'], $values );
		}
		if ( BLD_Inventory_Store::module_enabled( 'timeslots' ) ) {
			self::label_slots( $form, $values );
		}
		return $form;
	}

	/**
	 * Labels one pool source.
	 *
	 * @param array $form   Form.
	 * @param array $pool   Pool.
	 * @param array $source Source.
	 * @param array $values Submission values.
	 * @return void
	 */
	private static function label_source( $form, $pool, $source, $values ) {
		$field = GFAPI::get_field( $form, $source['field'] );
		if ( ! $field || ! BLD_Inventory_Store::module_enabled( BLD_Inventory_Items::is_pricing( $field ) ? 'product_limits' : 'choice_limits' ) ) {
			return;
		}
		$period = BLD_Inventory_Items::period( $pool, $source, $values );
		if ( null === $period ) {
			return;
		}
		$remaining = BLD_Inventory_Ledger::remaining( $pool, $period );
		$text      = trim( self::label_text( $pool, $remaining ) );
		if ( BLD_Inventory_Items::is_single_product( $field ) || empty( $field->choices ) ) {
			if ( '' !== $text ) {
				$field->label = $field->label . ' ' . $text;
			}
			return;
		}
		$sold_out = $remaining <= 0 && 'waitlist' !== $pool['sold_out'];
		// Removing a checkbox choice would break its inputs, so checkboxes are disabled instead.
		$hide    = $sold_out && 'hide' === $pool['sold_out'] && 'checkbox' !== $field->get_input_type();
		$choices = $field->choices;
		foreach ( $choices as $i => $choice ) {
			if ( '' !== $source['choice'] && (string) rgar( $choice, 'value' ) !== $source['choice'] ) {
				continue;
			}
			if ( $hide ) {
				unset( $choices[ $i ] );
				continue;
			}
			if ( $sold_out ) {
				$choices[ $i ]['bldInventoryDisabled'] = true;
			}
			if ( '' !== $text ) {
				$choices[ $i ]['text'] = rgar( $choice, 'text' ) . ' ' . esc_html( $text );
			}
		}
		$field->choices = array_values( $choices );
	}

	/**
	 * Disables sold-out and closed choices in the markup.
	 *
	 * @param string   $markup Choice markup (filter value).
	 * @param array    $choice Choice.
	 * @param GF_Field $field  Field.
	 * @param mixed    $value  Field value.
	 * @return string
	 */
	public static function choice_markup( $markup, $choice, $field, $value ) {
		if ( ! is_array( $choice ) || ( empty( $choice['bldInventoryDisabled'] ) && empty( $choice['bldInventoryClosed'] ) ) ) {
			return $markup;
		}
		if ( false !== strpos( (string) $markup, '<option' ) ) {
			return preg_replace( '/<option\b/', "<option disabled='disabled'", (string) $markup, 1 );
		}
		return preg_replace( '/<input\b/', "<input disabled='disabled' aria-disabled='true'", (string) $markup, 1 );
	}

	/**
	 * Checks stock and time slots; on the final page, locks the pools until the entry is saved.
	 *
	 * @param array  $result  Validation result (filter value).
	 * @param string $context form-submit, api-submit or api-validate.
	 * @return array
	 */
	public static function validate( $result, $context = 'form-submit' ) {
		if ( ! is_array( $result ) || empty( $result['is_valid'] ) || empty( $result['form'] ) ) {
			return $result;
		}
		if ( ! class_exists( 'GFFormDisplay' ) ) {
			require_once GFCommon::get_base_path() . '/form_display.php';
		}
		$form   = $result['form'];
		$values = GFFormsModel::get_current_lead( $form );
		$values = is_array( $values ) ? $values : GFFormsModel::create_lead( $form );
		$last   = 'api-validate' !== $context && GFFormDisplay::is_last_page( $form );
		$page   = GFFormDisplay::get_source_page( (int) $form['id'] );
		$errors = BLD_Inventory_Store::module_enabled( 'timeslots' ) ? self::slot_errors( $form, $values, $last ? 0 : $page ) : [];

		$items = BLD_Inventory_Items::from_entry( $form, $values );
		if ( ! $last ) {
			$items = array_values(
				array_filter(
					$items,
					static function ( $item ) use ( $page ) {
						return $item['page'] === $page;
					}
				)
			);
		}

		$groups = [];
		foreach ( $items as $item ) {
			$key = $item['pool_id'] . '|' . $item['period'];
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = [ 'pool' => BLD_Inventory_Store::pool( $item['pool_id'] ), 'period' => $item['period'], 'qty' => 0, 'fields' => [] ];
			}
			$groups[ $key ]['qty']                        += $item['qty'];
			$groups[ $key ]['fields'][ $item['field_id'] ] = true;
		}

		$states = [];
		if ( $groups && $last ) {
			$names = [];
			foreach ( $groups as $group ) {
				$names[] = BLD_Inventory_Ledger::lock_name( $group['pool']['id'], $group['period'] );
			}
			if ( ! BLD_Inventory_Ledger::lock( $names ) ) {
				foreach ( $groups as $group ) {
					foreach ( array_keys( $group['fields'] ) as $field_id ) {
						$errors[ $field_id ] = 'Many people are booking right now. Please submit again.';
					}
				}
				$groups = [];
			}
		}
		foreach ( $groups as $key => $group ) {
			$remaining      = BLD_Inventory_Ledger::remaining( $group['pool'], $group['period'] );
			$states[ $key ] = 'reserved';
			if ( $group['qty'] <= $remaining ) {
				continue;
			}
			if ( $remaining <= 0 && 'waitlist' === $group['pool']['sold_out'] && BLD_Inventory_Store::module_enabled( 'waitlist' ) ) {
				$states[ $key ] = 'waitlist';
				continue;
			}
			$message = $remaining > 0 ? sprintf( 'Only %d left.', $remaining ) : 'Sold out.';
			foreach ( array_keys( $group['fields'] ) as $field_id ) {
				$errors[ $field_id ] = $message;
			}
		}

		if ( $errors ) {
			BLD_Inventory_Ledger::release_locks();
			$first_page = 0;
			foreach ( $form['fields'] as $field ) {
				if ( isset( $errors[ $field->id ] ) ) {
					$field->failed_validation  = true;
					$field->validation_message = $errors[ $field->id ];
					$page_number               = max( 1, (int) $field->pageNumber );
					$first_page                = $first_page ? min( $first_page, $page_number ) : $page_number;
				}
			}
			$result['is_valid']               = false;
			$result['failed_validation_page'] = $first_page;
			$result['form']                   = $form;
			return $result;
		}

		if ( $last && $items ) {
			foreach ( $items as $i => $item ) {
				$items[ $i ]['state'] = $states[ $item['pool_id'] . '|' . $item['period'] ];
			}
			self::$pending[ (int) $form['id'] ] = $items;
			if ( ! self::$shutdown ) {
				self::$shutdown = true;
				add_action( 'shutdown', [ 'BLD_Inventory_Ledger', 'release_locks' ] );
			}
		}
		return $result;
	}

	/**
	 * Writes the checked items for a new entry, then releases the pool locks.
	 *
	 * @param array $entry Entry.
	 * @param array $form  Form.
	 * @return void
	 */
	public static function entry_created( $entry, $form ) {
		$form_id = (int) rgar( $form, 'id' );
		if ( empty( self::$pending[ $form_id ] ) || ! is_array( $entry ) || empty( $entry['id'] ) ) {
			return;
		}
		$items = self::$pending[ $form_id ];
		unset( self::$pending[ $form_id ] );
		$spam       = 'spam' === rgar( $entry, 'status' );
		$waitlisted = [];
		foreach ( $items as $i => $item ) {
			if ( $spam ) {
				$items[ $i ]['state'] = 'waitlist' === $item['state'] ? 'trashed_wl' : 'trashed';
			} elseif ( 'waitlist' === $item['state'] ) {
				$waitlisted[] = $item['label'];
			}
		}
		try {
			BLD_Inventory_Ledger::insert( (int) $entry['id'], $form_id, $items );
		} finally {
			BLD_Inventory_Ledger::release_locks();
		}
		if ( $waitlisted ) {
			self::note( $entry['id'], 'Added to the waiting list for: ' . implode( ', ', $waitlisted ) . '.' );
		}
		if ( ! $spam ) {
			foreach ( array_unique( wp_list_pluck( $items, 'pool_id' ) ) as $pool_id ) {
				$pool = BLD_Inventory_Store::pool( $pool_id );
				if ( $pool && self::entry_counts( $entry, $pool ) ) {
					BLD_Inventory_Ledger::move( (int) $entry['id'], [ 'reserved' ], 'confirmed', $pool_id );
				}
			}
		}
	}

	/**
	 * Whether an entry counts as paid for a pool.
	 *
	 * @param array $entry Entry.
	 * @param array $pool  Pool.
	 * @return bool
	 */
	public static function entry_counts( $entry, $pool ) {
		$counts = in_array( strtolower( (string) rgar( $entry, 'payment_status' ) ), [ 'paid', 'active' ], true );
		return (bool) apply_filters( 'bld_inventory_count_entry', $counts, $entry, $pool );
	}

	/**
	 * Gravity Forms payment events: confirm, refund, fail.
	 *
	 * @param array $entry  Entry.
	 * @param array $action Payment action (type, amount, transaction_id, ...).
	 * @return void
	 */
	public static function payment_action( $entry, $action ) {
		if ( ! is_array( $entry ) || empty( $entry['id'] ) || ! is_array( $action ) ) {
			return;
		}
		switch ( (string) rgar( $action, 'type' ) ) {
			case 'complete_payment':
			case 'create_subscription':
			case 'add_subscription_payment':
				self::confirm( $entry );
				break;
			case 'refund_payment':
				self::refund( $entry, $action );
				break;
			case 'fail_payment':
			case 'void_authorization':
				if ( BLD_Inventory_Ledger::move( (int) $entry['id'], [ 'reserved' ], 'released' ) ) {
					self::note( $entry['id'], 'Payment failed or was voided: stock released.' );
				}
				break;
		}
	}

	/**
	 * Confirms an entry's reserved stock. A payment that lands after the hold time is checked
	 * against the pool again, and a person is told if the pool is now oversold.
	 *
	 * @param array $entry Entry.
	 * @return void
	 */
	public static function confirm( $entry ) {
		$entry_id = (int) $entry['id'];
		$cutoff   = time() - BLD_Inventory_Store::hold_seconds();
		$over     = [];
		foreach ( BLD_Inventory_Ledger::entry_rows( $entry_id, [ 'reserved' ] ) as $row ) {
			$pool = BLD_Inventory_Store::pool( $row['pool_id'] );
			if ( ! $pool || ! self::entry_counts( $entry, $pool ) ) {
				continue;
			}
			$late = 'paid' === $pool['count'] && strtotime( $row['created_at'] . ' UTC' ) < $cutoff;
			if ( ! $late ) {
				BLD_Inventory_Ledger::update_row( $row['id'], (int) $row['qty'], 'confirmed' );
				continue;
			}
			$locked = BLD_Inventory_Ledger::lock( [ BLD_Inventory_Ledger::lock_name( $pool['id'], $row['period'] ) ] );
			try {
				if ( BLD_Inventory_Ledger::counted( $pool, $row['period'], $entry_id ) + (int) $row['qty'] > (int) $pool['limit'] ) {
					$over[] = $row['item_label'] . ' (' . $pool['name'] . ')';
				}
				// The customer has paid: the stock is theirs either way.
				BLD_Inventory_Ledger::update_row( $row['id'], (int) $row['qty'], 'confirmed' );
			} finally {
				if ( $locked ) {
					BLD_Inventory_Ledger::release_locks();
				}
			}
		}
		if ( $over ) {
			self::alert( $entry, 'A payment arrived after the hold time and the pool is now oversold for: ' . implode( ', ', $over ) . '. Contact the customer or raise the limit.' );
		}
	}

	/**
	 * Releases stock for a refund, once per refund transaction.
	 *
	 * @param array $entry  Entry.
	 * @param array $action Payment action.
	 * @return void
	 */
	private static function refund( $entry, $action ) {
		$entry_id = (int) $entry['id'];
		$rows     = BLD_Inventory_Ledger::entry_rows( $entry_id, [ 'reserved', 'confirmed' ] );
		if ( ! $rows ) {
			return;
		}
		$amount = (float) GFCommon::to_number( (string) rgar( $action, 'amount' ), $entry );
		$paid   = (float) GFCommon::to_number( (string) rgar( $entry, 'payment_amount' ), $entry );
		$txn    = (string) rgar( $action, 'transaction_id' );
		$full   = $amount <= 0 || ( $paid > 0 && $amount >= $paid - 0.005 );
		$money  = GFCommon::to_money( $amount, (string) rgar( $entry, 'currency' ) );
		if ( '' === $txn && ! $full ) {
			self::alert( $entry, sprintf( 'A partial refund of %s has no transaction ID, so no stock was released. Release it on Forms > Inventory if needed.', $money ) );
			return;
		}
		if ( ! BLD_Inventory_Ledger::claim_marker( $entry_id, (int) $entry['form_id'], 'refund:' . ( '' !== $txn ? md5( $txn ) : 'full' ) ) ) {
			return;
		}
		if ( $full ) {
			BLD_Inventory_Ledger::move( $entry_id, [ 'reserved', 'confirmed' ], 'released' );
			self::note( $entry_id, 'Refunded in full: all stock released.' );
			return;
		}

		$form     = GFAPI::get_form( (int) $entry['form_id'] );
		$products = GFCommon::get_product_fields( $form, $entry );
		$matches  = [];
		foreach ( $rows as $row ) {
			if ( ! preg_match( '/^f(\d+)/', $row['item_key'], $m ) ) {
				continue;
			}
			$field = GFAPI::get_field( $form, (int) $m[1] );
			$line  = $field && 'product' === $field->type ? rgars( $products, 'products/' . (int) $field->id ) : null;
			if ( ! is_array( $line ) ) {
				continue;
			}
			$unit = (float) GFCommon::to_number( (string) rgar( $line, 'price' ), $entry );
			foreach ( (array) rgar( $line, 'options' ) as $option ) {
				$unit += (float) GFCommon::to_number( (string) rgar( $option, 'price' ), $entry );
			}
			if ( $unit <= 0 ) {
				continue;
			}
			$units = $amount / $unit;
			if ( abs( $units - round( $units ) ) < 0.001 && round( $units ) >= 1 && round( $units ) <= (int) $row['qty'] ) {
				$matches[] = [ $row, (int) round( $units ) ];
			}
		}
		if ( 1 === count( $matches ) ) {
			list( $row, $units ) = $matches[0];
			$left                = (int) $row['qty'] - $units;
			BLD_Inventory_Ledger::update_row( $row['id'], $left > 0 ? $left : (int) $row['qty'], $left > 0 ? $row['state'] : 'released' );
			self::note( $entry_id, sprintf( 'Partial refund of %1$s: released %2$d of %3$s.', $money, $units, $row['item_label'] ) );
			return;
		}
		self::alert( $entry, sprintf( 'A partial refund of %s is not a whole number of units of one product, so no stock was released. Release it on Forms > Inventory if needed.', $money ) );
	}

	/**
	 * Trash and spam release stock; restoring takes it back when there is room.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param string $new      New status.
	 * @param string $old      Previous status.
	 * @return void
	 */
	public static function status_changed( $entry_id, $new, $old ) {
		$entry_id = (int) $entry_id;
		if ( in_array( $new, [ 'trash', 'spam' ], true ) ) {
			BLD_Inventory_Ledger::move( $entry_id, [ 'reserved', 'confirmed' ], 'trashed' );
			BLD_Inventory_Ledger::move( $entry_id, [ 'waitlist' ], 'trashed_wl' );
			return;
		}
		if ( 'active' !== $new || ! in_array( $old, [ 'trash', 'spam' ], true ) ) {
			return;
		}
		BLD_Inventory_Ledger::move( $entry_id, [ 'trashed_wl' ], 'waitlist' );
		$rows  = BLD_Inventory_Ledger::entry_rows( $entry_id, [ 'trashed' ] );
		$entry = $rows ? GFAPI::get_entry( $entry_id ) : null;
		if ( ! $rows || ! is_array( $entry ) ) {
			return;
		}
		$failed = [];
		foreach ( $rows as $row ) {
			$pool = BLD_Inventory_Store::pool( $row['pool_id'] );
			if ( ! $pool || ! BLD_Inventory_Ledger::lock( [ BLD_Inventory_Ledger::lock_name( $pool ? $pool['id'] : '', $row['period'] ) ] ) ) {
				BLD_Inventory_Ledger::update_row( $row['id'], (int) $row['qty'], 'released' );
				$failed[] = $row['item_label'];
				continue;
			}
			try {
				$room  = (int) $pool['limit'] - BLD_Inventory_Ledger::counted( $pool, $row['period'], $entry_id ) >= (int) $row['qty'];
				$state = $room ? ( self::entry_counts( $entry, $pool ) ? 'confirmed' : 'reserved' ) : 'released';
				BLD_Inventory_Ledger::update_row( $row['id'], (int) $row['qty'], $state );
				if ( ! $room ) {
					$failed[] = $row['item_label'];
				}
			} finally {
				BLD_Inventory_Ledger::release_locks();
			}
		}
		if ( $failed ) {
			self::alert( $entry, 'This entry was restored, but its stock could not be taken back because the pool is full: ' . implode( ', ', $failed ) . '.' );
		}
	}

	/**
	 * Deleted entries leave the ledger.
	 *
	 * @param int $entry_id Entry ID.
	 * @return void
	 */
	public static function entry_deleted( $entry_id ) {
		BLD_Inventory_Ledger::delete_entry( (int) $entry_id );
	}

	/**
	 * Re-counts an entry edited on the Gravity Forms entry screen.
	 *
	 * @param array $form     Form.
	 * @param int   $entry_id Entry ID.
	 * @param array $original Entry before the edit.
	 * @return void
	 */
	public static function entry_updated( $form, $entry_id, $original = null ) {
		$entry = GFAPI::get_entry( (int) $entry_id );
		if ( ! is_array( $entry ) || 'active' !== rgar( $entry, 'status' ) || ! is_array( $form ) ) {
			return;
		}
		$rows = [];
		foreach ( BLD_Inventory_Ledger::entry_rows( (int) $entry_id ) as $row ) {
			$rows[ $row['pool_id'] . '|' . $row['period'] . '|' . $row['item_key'] ] = $row;
		}
		$wanted = [];
		foreach ( BLD_Inventory_Items::from_entry( $form, $entry ) as $item ) {
			$wanted[ $item['pool_id'] . '|' . $item['period'] . '|' . $item['item_key'] ] = $item;
		}
		$names = [];
		foreach ( $rows + $wanted as $key => $unused ) {
			list( $pool_id, $period ) = explode( '|', $key );
			$names[]                  = BLD_Inventory_Ledger::lock_name( $pool_id, $period );
		}
		$changed = false;
		if ( ! $names || ! BLD_Inventory_Ledger::lock( $names ) ) {
			return;
		}
		try {
			foreach ( $rows as $key => $row ) {
				if ( ! isset( $wanted[ $key ] ) && in_array( $row['state'], [ 'reserved', 'confirmed' ], true ) ) {
					BLD_Inventory_Ledger::update_row( $row['id'], (int) $row['qty'], 'released' );
					$changed = true;
				}
			}
			$new = [];
			foreach ( $wanted as $key => $item ) {
				$pool  = BLD_Inventory_Store::pool( $item['pool_id'] );
				$state = $pool && self::entry_counts( $entry, $pool ) ? 'confirmed' : 'reserved';
				if ( isset( $rows[ $key ] ) ) {
					$row = $rows[ $key ];
					if ( 'waitlist' === $row['state'] || ( (int) $row['qty'] === $item['qty'] && in_array( $row['state'], [ 'reserved', 'confirmed' ], true ) ) ) {
						continue;
					}
					BLD_Inventory_Ledger::update_row( $row['id'], $item['qty'], in_array( $row['state'], [ 'reserved', 'confirmed' ], true ) ? $row['state'] : $state );
				} else {
					$item['state'] = $state;
					$new[]         = $item;
				}
				$changed = true;
			}
			if ( $new ) {
				BLD_Inventory_Ledger::insert( (int) $entry_id, (int) $form['id'], $new );
			}
			$over = [];
			if ( $changed ) {
				foreach ( $wanted as $item ) {
					$pool = BLD_Inventory_Store::pool( $item['pool_id'] );
					if ( $pool && BLD_Inventory_Ledger::counted( $pool, $item['period'] ) > (int) $pool['limit'] ) {
						$over[ $pool['name'] ] = $pool['name'];
					}
				}
			}
		} finally {
			BLD_Inventory_Ledger::release_locks();
		}
		if ( ! empty( $over ) ) {
			self::alert( $entry, 'After this edit the pool is over its limit: ' . implode( ', ', $over ) . '.' );
		}
	}

	/**
	 * Daily job: confirms paid-only entries whose payment arrived without a payment event.
	 *
	 * @return void
	 */
	public static function daily() {
		$seen = [];
		foreach ( BLD_Inventory_Ledger::stale_reserved() as $row ) {
			$pool = BLD_Inventory_Store::pool( $row['pool_id'] );
			if ( ! $pool || 'paid' !== $pool['count'] || isset( $seen[ $row['entry_id'] ] ) ) {
				continue;
			}
			$seen[ $row['entry_id'] ] = true;
			$entry                    = GFAPI::get_entry( (int) $row['entry_id'] );
			if ( is_array( $entry ) && self::entry_counts( $entry, $pool ) ) {
				self::confirm( $entry );
			}
		}
	}

	/**
	 * Time-slot rules of a form.
	 *
	 * @param int $form_id Form ID.
	 * @return array[]
	 */
	private static function slot_rules( $form_id ) {
		$rules = [];
		foreach ( (array) BLD_Inventory_Store::get()['timeslots'] as $rule ) {
			if ( is_array( $rule ) && (int) rgar( $rule, 'form' ) === (int) $form_id && (int) rgar( $rule, 'field' ) ) {
				$rules[] = $rule;
			}
		}
		return $rules;
	}

	/**
	 * Minutes after midnight of a time written as "9:00", "09:00", "9:00 am", "9am" or "21:30".
	 * Ranges ("9:00 - 10:00") use their start.
	 *
	 * @param string $text Choice value or text.
	 * @return int|null
	 */
	public static function parse_time( $text ) {
		$text  = strtolower( trim( wp_strip_all_tags( (string) $text ) ) );
		$parts = preg_split( '/\s*-\s*|\s+to\s+/', $text );
		$text  = trim( (string) $parts[0] );
		if ( ! preg_match( '/^(\d{1,2})(?::(\d{2}))?\s*(am|pm|a\.m\.|p\.m\.)?$/', $text, $m ) ) {
			return null;
		}
		$hour     = (int) $m[1];
		$minute   = isset( $m[2] ) && '' !== $m[2] ? (int) $m[2] : 0;
		$meridiem = isset( $m[3] ) ? str_replace( '.', '', $m[3] ) : '';
		if ( '' === $meridiem && ( ! isset( $m[2] ) || '' === $m[2] ) ) {
			return null;
		}
		if ( $minute > 59 || $hour > 23 || ( '' !== $meridiem && ( $hour < 1 || $hour > 12 ) ) ) {
			return null;
		}
		if ( 'pm' === $meridiem && $hour < 12 ) {
			$hour += 12;
		} elseif ( 'am' === $meridiem && 12 === $hour ) {
			$hour = 0;
		}
		return $hour * 60 + $minute;
	}

	/**
	 * Whether a time slot has closed.
	 *
	 * @param array  $choice Choice.
	 * @param string $date   Slot date (Y-m-d), or '' for today.
	 * @param int    $buffer Minutes before the slot that it closes.
	 * @return bool
	 */
	public static function slot_closed( $choice, $date, $buffer ) {
		$now   = new DateTimeImmutable( 'now', wp_timezone() );
		$today = $now->format( 'Y-m-d' );
		if ( '' !== $date && $date !== $today ) {
			return $date < $today;
		}
		$minutes = self::parse_time( (string) rgar( $choice, 'value' ) );
		if ( null === $minutes ) {
			$minutes = self::parse_time( (string) rgar( $choice, 'text' ) );
		}
		if ( null === $minutes ) {
			return false;
		}
		return $minutes <= (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' ) + max( 0, (int) $buffer );
	}

	/**
	 * Marks closed time slots.
	 *
	 * @param array $form   Form.
	 * @param array $values Submission values.
	 * @return void
	 */
	private static function label_slots( $form, $values ) {
		foreach ( self::slot_rules( (int) $form['id'] ) as $rule ) {
			$field = GFAPI::get_field( $form, (int) $rule['field'] );
			if ( ! $field || empty( $field->choices ) ) {
				continue;
			}
			$date = '';
			if ( (int) rgar( $rule, 'date_field' ) ) {
				$date = (string) rgar( $values, (string) (int) $rule['date_field'] );
				if ( '' === $date ) {
					continue;
				}
			}
			$choices = $field->choices;
			foreach ( $choices as $i => $choice ) {
				if ( self::slot_closed( $choice, $date, (int) rgar( $rule, 'buffer' ) ) ) {
					$choices[ $i ]['bldInventoryClosed'] = true;
					$choices[ $i ]['text']               = rgar( $choice, 'text' ) . ' (closed)';
				}
			}
			$field->choices = $choices;
		}
	}

	/**
	 * Closed time slots picked in a submission.
	 *
	 * @param array $form   Form.
	 * @param array $values Submission values.
	 * @param int   $page   Only fields on this page, or 0 for all.
	 * @return array Field ID => message.
	 */
	private static function slot_errors( $form, $values, $page ) {
		$errors = [];
		foreach ( self::slot_rules( (int) $form['id'] ) as $rule ) {
			$field = GFAPI::get_field( $form, (int) $rule['field'] );
			if ( ! $field || ( $page && max( 1, (int) $field->pageNumber ) !== $page ) ) {
				continue;
			}
			$date = (int) rgar( $rule, 'date_field' ) ? (string) rgar( $values, (string) (int) $rule['date_field'] ) : '';
			if ( (int) rgar( $rule, 'date_field' ) && '' === $date ) {
				continue;
			}
			foreach ( BLD_Inventory_Items::selected_values( $field, $values ) as $value ) {
				foreach ( (array) $field->choices as $choice ) {
					if ( (string) rgar( $choice, 'value' ) === $value && self::slot_closed( $choice, $date, (int) rgar( $rule, 'buffer' ) ) ) {
						$errors[ (int) $field->id ] = 'That time is no longer available. Please pick a later one.';
					}
				}
			}
		}
		return $errors;
	}

	/**
	 * [bld_inventory pool="" show="remaining|used|limit" date=""]
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts( [ 'pool' => '', 'show' => 'remaining', 'date' => '' ], $atts, 'bld_inventory' );
		$pool = BLD_Inventory_Store::pool( (string) $atts['pool'] );
		if ( ! $pool ) {
			return '';
		}
		$period = bld_inventory_period( $pool['id'], (string) $atts['date'] );
		if ( null === $period ) {
			return '';
		}
		$used = BLD_Inventory_Ledger::counted( $pool, $period );
		switch ( $atts['show'] ) {
			case 'used':
				$number = $used;
				break;
			case 'limit':
				$number = (int) $pool['limit'];
				break;
			default:
				$number = BLD_Inventory_Ledger::remaining( $pool, $period );
		}
		return esc_html( (string) $number );
	}

	/**
	 * Adds an entry note.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param string $text     Note.
	 * @return void
	 */
	public static function note( $entry_id, $text ) {
		if ( class_exists( 'GFAPI' ) && method_exists( 'GFAPI', 'add_note' ) ) {
			GFAPI::add_note( (int) $entry_id, 0, 'Inventory', $text );
		}
	}

	/**
	 * Tells a person: entry note plus an email to the site admin.
	 *
	 * @param array  $entry   Entry.
	 * @param string $message What happened.
	 * @return void
	 */
	public static function alert( $entry, $message ) {
		self::note( $entry['id'], $message );
		$link = admin_url( 'admin.php?page=gf_entries&view=entry&id=' . (int) $entry['form_id'] . '&lid=' . (int) $entry['id'] );
		wp_mail(
			get_option( 'admin_email' ),
			sprintf( '[%s] Inventory needs attention (entry %d)', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), (int) $entry['id'] ),
			$message . "\n\n" . $link
		);
	}
}

/**
 * Forms > Inventory: pools, stock, waiting list, modules and help.
 */
final class BLD_Inventory_Admin {

	const SLUG = 'bld_inventory';

	/**
	 * Wires the admin hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'gform_addon_navigation', [ __CLASS__, 'menu' ] );
		foreach ( [ 'save_pool', 'delete_pool', 'save_modules', 'count_existing', 'release' ] as $action ) {
			add_action( 'admin_post_bld_inventory_' . $action, [ __CLASS__, $action ] );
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
		$menus[] = [ 'name' => self::SLUG, 'label' => 'Inventory', 'callback' => [ __CLASS__, 'render' ], 'permission' => BLD_INVENTORY_CAPABILITY ];
		return $menus;
	}

	/**
	 * Stops anyone without the capability.
	 *
	 * @return void
	 */
	private static function guard() {
		if ( ! GFCommon::current_user_can_any( BLD_INVENTORY_CAPABILITY ) ) {
			wp_die( esc_html( 'You do not have permission to manage inventory.' ), '', [ 'response' => 403 ] );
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
	 * Back to the screen after a save.
	 *
	 * @param string $tab     Tab.
	 * @param string $message Message.
	 * @param array  $args    More arguments.
	 * @return void
	 */
	private static function back( $tab, $message, $args = [] ) {
		wp_safe_redirect( self::url( array_merge( [ 'tab' => $tab, 'bld_msg' => rawurlencode( $message ) ], $args ) ) );
		exit;
	}

	/**
	 * Forms and the fields a pool can use, for the source pickers.
	 *
	 * @return array Form ID => [ title, fields => [ id, label, type, choices, kind ] ].
	 */
	private static function form_map() {
		$map = [];
		foreach ( GFAPI::get_forms() as $form ) {
			$fields = [];
			foreach ( (array) $form['fields'] as $field ) {
				$kind = '';
				if ( BLD_Inventory_Items::is_pricing( $field ) || ! empty( $field->choices ) ) {
					$kind = 'stock';
				} elseif ( 'date' === $field->type ) {
					$kind = 'date';
				} elseif ( in_array( $field->type, [ 'number', 'quantity' ], true ) ) {
					$kind = 'number';
				}
				if ( '' === $kind ) {
					continue;
				}
				$choices = [];
				foreach ( (array) $field->choices as $choice ) {
					$choices[] = [ 'value' => (string) rgar( $choice, 'value' ), 'text' => wp_strip_all_tags( (string) rgar( $choice, 'text' ) ) ];
				}
				$fields[] = [
					'id'      => (int) $field->id,
					'label'   => wp_strip_all_tags( (string) ( '' !== (string) $field->label ? $field->label : $field->adminLabel ) ),
					'kind'    => $kind,
					'choices' => BLD_Inventory_Items::is_single_product( $field ) ? [] : $choices,
				];
			}
			$map[ (int) $form['id'] ] = [ 'title' => wp_strip_all_tags( (string) $form['title'] ), 'fields' => $fields ];
		}
		return $map;
	}

	/**
	 * Renders the screen.
	 *
	 * @return void
	 */
	public static function render() {
		self::guard();
		$tabs = [ 'pools' => 'Pools', 'stock' => 'Stock', 'waitlist' => 'Waiting list', 'modules' => 'Modules', 'help' => 'Help' ];
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'pools'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view switch only.
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'pools';
		echo '<div class="wrap"><h1>' . esc_html( 'Inventory' ) . '</h1>';
		if ( isset( $_GET['bld_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['bld_msg'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( [ 'tab' => $slug ] ) ), $slug === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav><div style="margin-top:16px">';
		call_user_func( [ __CLASS__, 'tab_' . $tab ] );
		echo '</div></div>';
	}

	/**
	 * Pools tab: list, then the add/edit form.
	 *
	 * @return void
	 */
	private static function tab_pools() {
		$pools = BLD_Inventory_Store::pools();
		$edit  = isset( $_GET['pool'] ) ? BLD_Inventory_Store::pool( sanitize_key( wp_unslash( $_GET['pool'] ) ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view switch only.
		$names = [ 'none' => 'Never', 'daily' => 'Daily at site midnight', 'weekly' => 'Weekly', 'date' => 'Per date in a date field' ];
		if ( $pools ) {
			echo '<table class="widefat striped"><thead><tr><th>Pool</th><th>Limit</th><th>Sources</th><th>Resets</th><th>Counts</th><th>When full</th><th></th></tr></thead><tbody>';
			foreach ( $pools as $pool ) {
				printf(
					'<tr><td>%1$s</td><td>%2$d</td><td>%3$d</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td><a href="%7$s">Edit</a> | <form method="post" action="%8$s" style="display:inline" onsubmit="return confirm(\'Delete this pool and its stock records?\');">%9$s<input type="hidden" name="action" value="bld_inventory_delete_pool"><input type="hidden" name="pool_id" value="%10$s"><button type="submit" class="button-link">Delete</button></form></td></tr>',
					esc_html( $pool['name'] ),
					(int) $pool['limit'],
					count( $pool['sources'] ),
					esc_html( $names[ $pool['reset'] ] ),
					esc_html( 'paid' === $pool['count'] ? 'Paid entries' : 'All entries' ),
					esc_html( ucfirst( $pool['sold_out'] ) ),
					esc_url( self::url( [ 'tab' => 'pools', 'pool' => $pool['id'] ] ) ),
					esc_url( admin_url( 'admin-post.php' ) ),
					wp_nonce_field( 'bld_inventory_pool', '_wpnonce', true, false ),
					esc_attr( $pool['id'] )
				);
			}
			echo '</tbody></table>';
		}

		$pool = $edit ? $edit : BLD_Inventory_Store::normalize_pool( [ 'id' => 'new', 'name' => '', 'limit' => 10 ] );
		$map  = self::form_map();
		echo '<h2>' . esc_html( $edit ? 'Edit pool' : 'Add a pool' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bld_inventory_pool' );
		echo '<input type="hidden" name="action" value="bld_inventory_save_pool"><input type="hidden" name="pool_id" value="' . esc_attr( $edit ? $pool['id'] : '' ) . '">';
		echo '<table class="form-table"><tbody>';
		printf( '<tr><th><label for="bld-inv-name">Name</label></th><td><input id="bld-inv-name" name="name" class="regular-text" required value="%s"></td></tr>', esc_attr( $pool['name'] ) );
		printf( '<tr><th><label for="bld-inv-limit">Limit</label></th><td><input id="bld-inv-limit" type="number" min="0" name="limit" value="%d"> units per period</td></tr>', (int) $pool['limit'] );
		self::select_row( 'reset', 'Resets', $names, $pool['reset'] );
		self::select_row( 'count', 'Counts', [ 'all' => 'Every entry', 'paid' => 'Paid entries only (unpaid ones hold stock for the hold time)' ], $pool['count'] );
		self::select_row( 'sold_out', 'When full', [ 'disable' => 'Disable the choice', 'hide' => 'Hide the choice', 'waitlist' => 'Take entries onto the waiting list' ], $pool['sold_out'] );
		foreach ( [ 'label' => 'Stock label ({remaining} = units left; empty for none)', 'sold_out_label' => 'Sold-out label', 'waitlist_label' => 'Waiting-list label' ] as $key => $label ) {
			printf( '<tr><th><label for="bld-inv-%1$s">%2$s</label></th><td><input id="bld-inv-%1$s" name="%1$s" class="regular-text" value="%3$s"></td></tr>', esc_attr( $key ), esc_html( $label ), esc_attr( $pool[ $key ] ) );
		}
		echo '</tbody></table>';

		echo '<h3>Sources</h3><p>Each source is a field (and optionally one of its choices) that takes stock from this pool.</p>';
		echo '<table class="widefat" id="bld-inv-sources"><thead><tr><th>Form</th><th>Field</th><th>Choice</th><th>Event date field (date pools)</th><th>Quantity from</th><th></th></tr></thead><tbody>';
		$sources = $pool['sources'] ? $pool['sources'] : [ [ 'form' => 0, 'field' => 0, 'choice' => '', 'qty_field' => 0, 'date_field' => 0 ] ];
		foreach ( $sources as $i => $source ) {
			self::source_row( $i, $source, $map );
		}
		echo '</tbody></table><p><button type="button" class="button" id="bld-inv-add">Add source</button></p>';
		submit_button( $edit ? 'Save pool' : 'Add pool' );
		echo '</form>';
		self::source_script( $map, count( $sources ) );
	}

	/**
	 * One select row in a form table.
	 *
	 * @param string $name    Field name.
	 * @param string $label   Label.
	 * @param array  $options Value => label.
	 * @param string $current Selected value.
	 * @return void
	 */
	private static function select_row( $name, $label, $options, $current ) {
		printf( '<tr><th><label for="bld-inv-%1$s">%2$s</label></th><td><select id="bld-inv-%1$s" name="%1$s">', esc_attr( $name ), esc_html( $label ) );
		foreach ( $options as $value => $text ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $current, $value, false ), esc_html( $text ) );
		}
		echo '</select></td></tr>';
	}

	/**
	 * Options markup.
	 *
	 * @param array  $options Value => label.
	 * @param string $current Selected value.
	 * @return string
	 */
	private static function options( $options, $current ) {
		$html = '';
		foreach ( $options as $value => $text ) {
			$html .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( (string) $value ), selected( (string) $current, (string) $value, false ), esc_html( $text ) );
		}
		return $html;
	}

	/**
	 * One source row, rendered with its saved values.
	 *
	 * @param int   $i      Row index.
	 * @param array $source Source.
	 * @param array $map    Form map.
	 * @return void
	 */
	private static function source_row( $i, $source, $map ) {
		$forms = [ '' => 'Pick a form' ];
		foreach ( $map as $form_id => $form ) {
			$forms[ $form_id ] = $form['title'] . ' (#' . $form_id . ')';
		}
		$fields  = [ '' => 'Pick a field' ];
		$dates   = [ '0' => 'None' ];
		$numbers = [ '0' => 'The product quantity, or 1 per choice' ];
		$choices = [ '' => 'Any choice' ];
		foreach ( (array) rgars( $map, $source['form'] . '/fields' ) as $field ) {
			if ( 'stock' === $field['kind'] ) {
				$fields[ $field['id'] ] = $field['label'] . ' (#' . $field['id'] . ')';
				if ( (int) $field['id'] === (int) $source['field'] ) {
					foreach ( $field['choices'] as $choice ) {
						$choices[ $choice['value'] ] = $choice['text'];
					}
				}
			} elseif ( 'date' === $field['kind'] ) {
				$dates[ $field['id'] ] = $field['label'];
			} else {
				$numbers[ $field['id'] ] = $field['label'];
			}
		}
		printf(
			'<tr><td><select class="bld-inv-form" name="sources[%1$d][form]">%2$s</select></td><td><select class="bld-inv-field" name="sources[%1$d][field]">%3$s</select></td><td><select class="bld-inv-choice" name="sources[%1$d][choice]">%4$s</select></td><td><select class="bld-inv-date" name="sources[%1$d][date_field]">%5$s</select></td><td><select class="bld-inv-qty" name="sources[%1$d][qty_field]">%6$s</select></td><td><button type="button" class="button-link bld-inv-remove">Remove</button></td></tr>',
			(int) $i,
			self::options( $forms, (string) $source['form'] ),
			self::options( $fields, (string) $source['field'] ),
			self::options( $choices, (string) $source['choice'] ),
			self::options( $dates, (string) $source['date_field'] ),
			self::options( $numbers, (string) $source['qty_field'] )
		);
	}

	/**
	 * Script that fills the source pickers when a form or field changes.
	 *
	 * @param array $map  Form map.
	 * @param int   $rows Rows already shown.
	 * @return void
	 */
	private static function source_script( $map, $rows ) {
		$data = wp_json_encode( $map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		$js   = <<<JS
(() => {
	const map = {$data};
	const table = document.querySelector( '#bld-inv-sources tbody' );
	if ( ! table ) { return; }
	let next = {$rows};
	const fill = ( select, items, first ) => {
		select.textContent = '';
		const add = ( value, text ) => { const o = document.createElement( 'option' ); o.value = value; o.textContent = text; select.appendChild( o ); };
		add( first[0], first[1] );
		items.forEach( ( i ) => add( i[0], i[1] ) );
	};
	const fieldsOf = ( row ) => ( map[ row.querySelector( '.bld-inv-form' ).value ] || { fields: [] } ).fields;
	const onForm = ( row ) => {
		const fields = fieldsOf( row );
		fill( row.querySelector( '.bld-inv-field' ), fields.filter( ( f ) => f.kind === 'stock' ).map( ( f ) => [ f.id, f.label + ' (#' + f.id + ')' ] ), [ '', 'Pick a field' ] );
		fill( row.querySelector( '.bld-inv-date' ), fields.filter( ( f ) => f.kind === 'date' ).map( ( f ) => [ f.id, f.label ] ), [ '0', 'None' ] );
		fill( row.querySelector( '.bld-inv-qty' ), fields.filter( ( f ) => f.kind === 'number' ).map( ( f ) => [ f.id, f.label ] ), [ '0', 'The product quantity, or 1 per choice' ] );
		onField( row );
	};
	const onField = ( row ) => {
		const id = row.querySelector( '.bld-inv-field' ).value;
		const field = fieldsOf( row ).find( ( f ) => String( f.id ) === id );
		fill( row.querySelector( '.bld-inv-choice' ), field ? field.choices.map( ( c ) => [ c.value, c.text ] ) : [], [ '', 'Any choice' ] );
	};
	table.addEventListener( 'change', ( e ) => {
		const row = e.target.closest( 'tr' );
		if ( e.target.classList.contains( 'bld-inv-form' ) ) { onForm( row ); }
		if ( e.target.classList.contains( 'bld-inv-field' ) ) { onField( row ); }
	} );
	table.addEventListener( 'click', ( e ) => {
		if ( e.target.classList.contains( 'bld-inv-remove' ) && table.rows.length > 1 ) { e.target.closest( 'tr' ).remove(); }
	} );
	document.getElementById( 'bld-inv-add' ).addEventListener( 'click', () => {
		const row = table.rows[0].cloneNode( true );
		row.querySelectorAll( 'select' ).forEach( ( s ) => { s.name = s.name.replace( /sources\[\d+\]/, 'sources[' + next + ']' ); } );
		next++;
		row.querySelector( '.bld-inv-form' ).value = '';
		table.appendChild( row );
		onForm( row );
	} );
})();
JS;
		wp_print_inline_script_tag( $js );
	}

	/**
	 * Stock tab: live stock per pool and period, plus counting existing entries and releasing by hand.
	 *
	 * @return void
	 */
	private static function tab_stock() {
		$pools = BLD_Inventory_Store::pools();
		if ( ! $pools ) {
			echo '<p>' . esc_html( 'No pools yet.' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>Pool</th><th>Period</th><th>Limit</th><th>Used</th><th>Left</th><th></th></tr></thead><tbody>';
		foreach ( $pools as $pool ) {
			$current = bld_inventory_period( $pool['id'] );
			$periods = BLD_Inventory_Ledger::usage_by_period( $pool, 14 );
			if ( null !== $current && ! isset( $periods[ $current ] ) ) {
				$periods = [ $current => BLD_Inventory_Ledger::counted( $pool, $current ) ] + $periods;
			}
			$first = true;
			foreach ( $periods as $period => $used ) {
				printf(
					'<tr><td>%1$s</td><td>%2$s%3$s</td><td>%4$d</td><td>%5$d</td><td>%6$d</td><td>%7$s</td></tr>',
					$first ? esc_html( $pool['name'] ) : '',
					esc_html( self::period_label( (string) $period ) ),
					$period === $current ? esc_html( ' (current)' ) : '',
					(int) $pool['limit'],
					(int) $used,
					BLD_Inventory_Ledger::remaining( $pool, (string) $period ),
					$first ? self::count_button( $pool ) : ''
				);
				$first = false;
			}
			if ( ! $periods ) {
				printf( '<tr><td>%1$s</td><td colspan="4">%2$s</td><td>%3$s</td></tr>', esc_html( $pool['name'] ), esc_html( 'Nothing taken yet.' ), self::count_button( $pool ) );
			}
		}
		echo '</tbody></table>';

		echo '<h2>Release stock by hand</h2><p>For a refund or cancellation this screen could not match. Releases units of one entry in one pool, newest rows first.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bld_inventory_release' );
		echo '<input type="hidden" name="action" value="bld_inventory_release">';
		echo '<label>Entry ID <input type="number" min="1" name="entry_id" required></label> ';
		echo '<label>Pool <select name="pool_id">';
		foreach ( $pools as $pool ) {
			printf( '<option value="%s">%s</option>', esc_attr( $pool['id'] ), esc_html( $pool['name'] ) );
		}
		echo '</select></label> <label>Units <input type="number" min="1" name="units" value="1" required></label> ';
		submit_button( 'Release', 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Readable period.
	 *
	 * @param string $period Period key.
	 * @return string
	 */
	private static function period_label( $period ) {
		if ( 'all' === $period ) {
			return 'All time';
		}
		if ( 0 === strpos( $period, 'W' ) ) {
			return 'Week of ' . substr( $period, 1 );
		}
		return $period;
	}

	/**
	 * "Count existing entries" button for one pool.
	 *
	 * @param array $pool Pool.
	 * @return string
	 */
	private static function count_button( $pool ) {
		return sprintf(
			'<form method="post" action="%1$s">%2$s<input type="hidden" name="action" value="bld_inventory_count_existing"><input type="hidden" name="pool_id" value="%3$s"><button type="submit" class="button">Count existing entries</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			wp_nonce_field( 'bld_inventory_count', '_wpnonce', true, false ),
			esc_attr( $pool['id'] )
		);
	}

	/**
	 * Waiting-list tab.
	 *
	 * @return void
	 */
	private static function tab_waitlist() {
		$pools   = BLD_Inventory_Store::pools();
		$pool_id = isset( $_GET['pool'] ) ? sanitize_key( wp_unslash( $_GET['pool'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filter only.
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="waitlist"><select name="pool"><option value="">All pools</option>';
		foreach ( $pools as $pool ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $pool['id'] ), selected( $pool_id, $pool['id'], false ), esc_html( $pool['name'] ) );
		}
		echo '</select> <button class="button">Show</button></form>';
		$rows = BLD_Inventory_Ledger::waitlist( $pool_id );
		if ( ! $rows ) {
			echo '<p>' . esc_html( 'Nobody is on the waiting list.' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>Added</th><th>Pool</th><th>Period</th><th>Item</th><th>Units</th><th>Entry</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$pool = isset( $pools[ $row['pool_id'] ] ) ? $pools[ $row['pool_id'] ]['name'] : $row['pool_id'];
			printf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$d</td><td><a href="%6$s">#%7$d</a></td></tr>',
				esc_html( get_date_from_gmt( $row['created_at'], 'Y-m-d H:i' ) ),
				esc_html( $pool ),
				esc_html( self::period_label( $row['period'] ) ),
				esc_html( $row['item_label'] ),
				(int) $row['qty'],
				esc_url( admin_url( 'admin.php?page=gf_entries&view=entry&id=' . (int) $row['form_id'] . '&lid=' . (int) $row['entry_id'] ) ),
				(int) $row['entry_id']
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Modules tab: switches, hold time, time-slot rules.
	 *
	 * @return void
	 */
	private static function tab_modules() {
		$settings = BLD_Inventory_Store::get();
		$map      = self::form_map();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bld_inventory_modules' );
		echo '<input type="hidden" name="action" value="bld_inventory_save_modules"><h2>Modules</h2><p>A module that is off loads none of its code.</p>';
		foreach ( BLD_Inventory_Store::MODULES as $slug => $label ) {
			printf( '<p><label><input type="checkbox" name="modules[%1$s]" value="1"%2$s> %3$s</label></p>', esc_attr( $slug ), checked( $settings['modules'][ $slug ], true, false ), esc_html( $label ) );
		}
		printf( '<h2>Unpaid hold</h2><p><label>Unpaid entries in paid-only pools hold their stock for <input type="number" min="1" name="hold_minutes" value="%d"> minutes.</label></p>', (int) $settings['hold_minutes'] );
		echo '<h2>Time slots</h2><p>Choice fields whose choices are times of day ("9:00 am", "14:30"). Times that have passed, plus the buffer, close for the day. With a date field, only that date\'s slots close.</p>';
		echo '<table class="widefat"><thead><tr><th>Form</th><th>Time field</th><th>Date field</th><th>Buffer (minutes)</th></tr></thead><tbody>';
		$rules   = $settings['timeslots'];
		$rules[] = [ 'form' => 0, 'field' => 0, 'date_field' => 0, 'buffer' => 30 ];
		foreach ( array_values( $rules ) as $i => $rule ) {
			$fields = [ '0' => 'None' ];
			$dates  = [ '0' => 'Today only' ];
			$forms  = [ '0' => 'Pick a form' ];
			foreach ( $map as $form_id => $form ) {
				$forms[ $form_id ] = $form['title'] . ' (#' . $form_id . ')';
				foreach ( $form['fields'] as $field ) {
					$name = $form['title'] . ': ' . $field['label'] . ' (#' . $field['id'] . ')';
					if ( 'stock' === $field['kind'] ) {
						$fields[ $field['id'] . '' ] = $name;
					} elseif ( 'date' === $field['kind'] ) {
						$dates[ $field['id'] . '' ] = $name;
					}
				}
			}
			printf(
				'<tr><td><select name="timeslots[%1$d][form]">%2$s</select></td><td><select name="timeslots[%1$d][field]">%3$s</select></td><td><select name="timeslots[%1$d][date_field]">%4$s</select></td><td><input type="number" min="0" name="timeslots[%1$d][buffer]" value="%5$d"></td></tr>',
				(int) $i,
				self::options( $forms, (string) (int) rgar( $rule, 'form' ) ),
				self::options( $fields, (string) (int) rgar( $rule, 'field' ) ),
				self::options( $dates, (string) (int) rgar( $rule, 'date_field' ) ),
				(int) rgar( $rule, 'buffer' )
			);
		}
		echo '</tbody></table><p>Pick "None" as the time field to remove a rule. Save to get another empty row.</p>';
		submit_button( 'Save modules' );
		echo '</form>';
	}

	/**
	 * Help tab.
	 *
	 * @return void
	 */
	private static function tab_help() {
		$items = [
			'A pool is a stock count. Add the fields, and optionally the single choices, that take from it. Several sources share one count.',
			'Daily and weekly pools start a new count at site midnight and on the first day of the week (Settings > General). Date pools keep one count per date picked in the event date field.',
			'Paid-only pools count paid entries. An unpaid entry holds its stock for the hold time on the Modules tab; a payment after that is confirmed and you get an email if the pool is then oversold.',
			'Refunds release stock: in full, or by whole units of one product. Anything else emails the site admin so a person can release it on the Stock tab.',
			'Show what is left with [bld_inventory pool="Pool name" show="remaining"]. show can be remaining, used or limit; add date="YYYY-MM-DD" for date pools.',
			'Pools made after entries already exist start empty: use "Count existing entries" on the Stock tab.',
		];
		echo '<ul style="list-style:disc;margin-left:20px">';
		foreach ( $items as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Saves a pool.
	 *
	 * @return void
	 */
	public static function save_pool() {
		self::guard();
		check_admin_referer( 'bld_inventory_pool' );
		$post    = wp_unslash( $_POST );
		$id      = sanitize_key( (string) rgar( $post, 'pool_id' ) );
		$id      = '' !== $id ? $id : 'p_' . strtolower( wp_generate_password( 8, false ) );
		$sources = [];
		foreach ( (array) rgar( $post, 'sources' ) as $source ) {
			$form  = GFAPI::get_form( absint( rgar( $source, 'form' ) ) );
			$field = $form ? GFAPI::get_field( $form, absint( rgar( $source, 'field' ) ) ) : false;
			if ( ! $field ) {
				continue;
			}
			$choice = (string) rgar( $source, 'choice', '' );
			$known  = '' === $choice;
			foreach ( (array) $field->choices as $item ) {
				$known = $known || (string) rgar( $item, 'value' ) === $choice;
			}
			$sources[] = [
				'form'       => (int) $form['id'],
				'field'      => (int) $field->id,
				'choice'     => $known ? $choice : '',
				'qty_field'  => absint( rgar( $source, 'qty_field' ) ),
				'date_field' => absint( rgar( $source, 'date_field' ) ),
			];
		}
		$pool = [
			'id'             => $id,
			'name'           => sanitize_text_field( (string) rgar( $post, 'name' ) ),
			'limit'          => absint( rgar( $post, 'limit' ) ),
			'sources'        => $sources,
			'reset'          => sanitize_key( (string) rgar( $post, 'reset' ) ),
			'count'          => sanitize_key( (string) rgar( $post, 'count' ) ),
			'sold_out'       => sanitize_key( (string) rgar( $post, 'sold_out' ) ),
			'label'          => sanitize_text_field( (string) rgar( $post, 'label' ) ),
			'sold_out_label' => sanitize_text_field( (string) rgar( $post, 'sold_out_label' ) ),
			'waitlist_label' => sanitize_text_field( (string) rgar( $post, 'waitlist_label' ) ),
		];
		if ( '' === $pool['name'] ) {
			self::back( 'pools', 'A pool needs a name.' );
		}
		if ( 'date' === $pool['reset'] ) {
			foreach ( $sources as $source ) {
				if ( ! $source['date_field'] ) {
					self::back( 'pools', 'A date pool needs an event date field on every source.', [ 'pool' => $id ] );
				}
			}
		}
		$settings                  = BLD_Inventory_Store::get();
		$settings['pools'][ $id ] = BLD_Inventory_Store::normalize_pool( $pool );
		BLD_Inventory_Store::save( $settings );
		self::back( 'pools', 'Pool saved.' );
	}

	/**
	 * Deletes a pool and its stock records.
	 *
	 * @return void
	 */
	public static function delete_pool() {
		global $wpdb;
		self::guard();
		check_admin_referer( 'bld_inventory_pool' );
		$id       = sanitize_key( wp_unslash( (string) rgar( $_POST, 'pool_id' ) ) );
		$settings = BLD_Inventory_Store::get();
		if ( isset( $settings['pools'][ $id ] ) ) {
			unset( $settings['pools'][ $id ] );
			BLD_Inventory_Store::save( $settings );
			$wpdb->delete( BLD_Inventory_Ledger::table(), [ 'blog_id' => get_current_blog_id(), 'pool_id' => $id ], [ '%d', '%s' ] );
		}
		self::back( 'pools', 'Pool deleted.' );
	}

	/**
	 * Saves modules, hold time and time-slot rules.
	 *
	 * @return void
	 */
	public static function save_modules() {
		self::guard();
		check_admin_referer( 'bld_inventory_modules' );
		$post     = wp_unslash( $_POST );
		$settings = BLD_Inventory_Store::get();
		foreach ( array_keys( BLD_Inventory_Store::MODULES ) as $slug ) {
			$settings['modules'][ $slug ] = ! empty( $post['modules'][ $slug ] );
		}
		$settings['hold_minutes'] = max( 1, absint( rgar( $post, 'hold_minutes' ) ) );
		$settings['timeslots']    = [];
		foreach ( (array) rgar( $post, 'timeslots' ) as $rule ) {
			$form = GFAPI::get_form( absint( rgar( $rule, 'form' ) ) );
			if ( $form && GFAPI::get_field( $form, absint( rgar( $rule, 'field' ) ) ) ) {
				$settings['timeslots'][] = [
					'form'       => (int) $form['id'],
					'field'      => absint( $rule['field'] ),
					'date_field' => absint( rgar( $rule, 'date_field' ) ),
					'buffer'     => absint( rgar( $rule, 'buffer' ) ),
				];
			}
		}
		BLD_Inventory_Store::save( $settings );
		self::back( 'modules', 'Modules saved.' );
	}

	/**
	 * Adds entries made before a pool existed (active entries, up to 5,000 per form per click).
	 *
	 * @return void
	 */
	public static function count_existing() {
		self::guard();
		check_admin_referer( 'bld_inventory_count' );
		$pool = BLD_Inventory_Store::pool( sanitize_key( wp_unslash( (string) rgar( $_POST, 'pool_id' ) ) ) );
		if ( ! $pool ) {
			self::back( 'stock', 'Pool not found.' );
		}
		$added = 0;
		foreach ( array_unique( wp_list_pluck( $pool['sources'], 'form' ) ) as $form_id ) {
			$form = GFAPI::get_form( (int) $form_id );
			if ( ! $form ) {
				continue;
			}
			for ( $offset = 0; $offset < 5000; $offset += 200 ) {
				$entries = GFAPI::get_entries( (int) $form_id, [ 'status' => 'active' ], [ 'key' => 'id', 'direction' => 'ASC' ], [ 'offset' => $offset, 'page_size' => 200 ] );
				if ( is_wp_error( $entries ) || ! $entries ) {
					break;
				}
				foreach ( $entries as $entry ) {
					$items = BLD_Inventory_Items::from_entry( $form, $entry, $pool['id'] );
					foreach ( $items as $i => $item ) {
						$items[ $i ]['state'] = BLD_Inventory_Runtime::entry_counts( $entry, $pool ) ? 'confirmed' : 'reserved';
					}
					$added += BLD_Inventory_Ledger::insert( (int) $entry['id'], (int) $form_id, $items );
				}
			}
		}
		self::back( 'stock', sprintf( 'Counted %d new stock records for %s.', $added, $pool['name'] ) );
	}

	/**
	 * Releases units of one entry in one pool by hand.
	 *
	 * @return void
	 */
	public static function release() {
		self::guard();
		check_admin_referer( 'bld_inventory_release' );
		$post     = wp_unslash( $_POST );
		$entry_id = absint( rgar( $post, 'entry_id' ) );
		$pool     = BLD_Inventory_Store::pool( sanitize_key( (string) rgar( $post, 'pool_id' ) ) );
		$units    = absint( rgar( $post, 'units' ) );
		if ( ! $pool || ! $entry_id || ! $units ) {
			self::back( 'stock', 'Nothing released: pick an entry, a pool and a number of units.' );
		}
		$left = $units;
		foreach ( array_reverse( BLD_Inventory_Ledger::entry_rows( $entry_id, [ 'reserved', 'confirmed' ] ) ) as $row ) {
			if ( $row['pool_id'] !== $pool['id'] || $left <= 0 ) {
				continue;
			}
			$take = min( $left, (int) $row['qty'] );
			BLD_Inventory_Ledger::update_row( $row['id'], (int) $row['qty'] - $take > 0 ? (int) $row['qty'] - $take : (int) $row['qty'], (int) $row['qty'] - $take > 0 ? $row['state'] : 'released' );
			$left -= $take;
		}
		$done = $units - $left;
		if ( $done ) {
			$user = wp_get_current_user();
			BLD_Inventory_Runtime::note( $entry_id, sprintf( '%1$s released %2$d unit(s) of %3$s by hand.', $user->display_name, $done, $pool['name'] ) );
		}
		self::back( 'stock', sprintf( 'Released %1$d of %2$d unit(s).', $done, $units ) );
	}

	/**
	 * Names lite single limits that stand down while this suite runs their module.
	 *
	 * @return void
	 */
	public static function lite_notices() {
		if ( ! GFCommon::current_user_can_any( BLD_INVENTORY_CAPABILITY ) ) {
			return;
		}
		$lites = [
			'product_limits' => [ 'BLD_INVENTORYLITE_1_LIMITS', 'Limit Product Quantity Across All Entries in Gravity Forms' ],
			'choice_limits'  => [ 'BLD_INVENTORYLITE_2_LIMITS', 'Show Spots Left and Disable Full Choices in Gravity Forms' ],
		];
		foreach ( $lites as $module => $lite ) {
			if ( ! BLD_Inventory_Store::module_enabled( $module ) || ! defined( $lite[0] ) || ! is_array( constant( $lite[0] ) ) ) {
				continue;
			}
			$uncovered = [];
			foreach ( array_keys( constant( $lite[0] ) ) as $key ) {
				$parts   = explode( '.', (string) $key );
				$covered = false;
				foreach ( BLD_Inventory_Store::pools() as $pool ) {
					foreach ( $pool['sources'] as $source ) {
						$covered = $covered || ( (int) $source['form'] === (int) $parts[0] && (int) $source['field'] === (int) rgar( $parts, 1 ) );
					}
				}
				if ( ! $covered ) {
					$uncovered[] = sprintf( 'form %1$d field %2$d', (int) $parts[0], (int) rgar( $parts, 1 ) );
				}
			}
			if ( $uncovered ) {
				printf(
					'<div class="notice notice-warning"><p>%1$s</p></div>',
					esc_html( sprintf( '"%1$s" is standing down because the Inventory suite runs the same module. Its limits for %2$s are not enforced. Add them as pools on Forms > Inventory, or turn that module off.', $lite[1], implode( ', ', $uncovered ) ) )
				);
			}
		}
	}
}

/**
 * Whether the suite runs a module. Lite singles stand down when it does.
 *
 * @param string $slug Module slug: product_limits, choice_limits, waitlist, timeslots, shortcode.
 * @return bool
 */
function bld_inventory_module_enabled( $slug ) {
	return BLD_Inventory_Store::module_enabled( (string) $slug );
}

/**
 * All pools, keyed by pool ID.
 *
 * @return array[]
 */
function bld_inventory_pools() {
	return BLD_Inventory_Store::pools();
}

/**
 * Current period of a pool, or the given date's period for a date pool.
 *
 * @param string $pool_id Pool ID or name.
 * @param string $date    Y-m-d, for date pools.
 * @return string|null
 */
function bld_inventory_period( $pool_id, $date = '' ) {
	$pool = BLD_Inventory_Store::pool( (string) $pool_id );
	if ( ! $pool ) {
		return null;
	}
	$source = isset( $pool['sources'][0] ) ? $pool['sources'][0] : [ 'date_field' => 0 ];
	$values = 'date' === $pool['reset'] ? [ (string) $source['date_field'] => (string) $date ] : [];
	return BLD_Inventory_Items::period( $pool, $source, $values );
}

/**
 * Units a pool has left in a period (current period by default).
 *
 * @param string      $pool_id Pool ID or name.
 * @param string|null $period  Period key.
 * @return int|null
 */
function bld_inventory_remaining( $pool_id, $period = null ) {
	$pool   = BLD_Inventory_Store::pool( (string) $pool_id );
	$period = null === $period ? bld_inventory_period( (string) $pool_id ) : (string) $period;
	return $pool && null !== $period ? BLD_Inventory_Ledger::remaining( $pool, $period ) : null;
}

/**
 * Units counted against a pool in a period (current period by default).
 *
 * @param string      $pool_id Pool ID or name.
 * @param string|null $period  Period key.
 * @return int|null
 */
function bld_inventory_used( $pool_id, $period = null ) {
	$pool   = BLD_Inventory_Store::pool( (string) $pool_id );
	$period = null === $period ? bld_inventory_period( (string) $pool_id ) : (string) $period;
	return $pool && null !== $period ? BLD_Inventory_Ledger::counted( $pool, $period ) : null;
}

/**
 * Stock rows of an entry.
 *
 * @param int $entry_id Entry ID.
 * @return array[]
 */
function bld_inventory_entry_rows( $entry_id ) {
	return BLD_Inventory_Ledger::entry_rows( (int) $entry_id );
}

/**
 * Confirms or releases an entry's stock (for example from an approval workflow).
 *
 * @param int    $entry_id Entry ID.
 * @param string $state    'confirmed' or 'released'.
 * @param string $pool_id  One pool, or '' for every pool.
 * @return int Rows changed.
 */
function bld_inventory_set_entry_state( $entry_id, $state, $pool_id = '' ) {
	if ( 'confirmed' === $state ) {
		return BLD_Inventory_Ledger::move( (int) $entry_id, [ 'reserved' ], 'confirmed', (string) $pool_id );
	}
	if ( 'released' === $state ) {
		return BLD_Inventory_Ledger::move( (int) $entry_id, [ 'reserved', 'confirmed', 'waitlist' ], 'released', (string) $pool_id );
	}
	return 0;
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) || ! class_exists( 'GFCommon' ) ) {
			error_log( '[bld-inventory] Gravity Forms is not active; the Inventory suite is idle.' );
			return;
		}
		BLD_Inventory_Runtime::boot();
		if ( is_admin() ) {
			BLD_Inventory_Admin::boot();
		}
	},
	5
);
