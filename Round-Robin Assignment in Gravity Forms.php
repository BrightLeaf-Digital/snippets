<?php
/**
 * Round-Robin Assignment in Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_roundrobin_state
 *
 * GOAL:
 * Give each new entry the next person (or value) from a list, in turn: sales reps, reviewers,
 * locations. Some can take a bigger share, and some can be skipped while away.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_ROUNDROBIN_RULES`: form ID mapped to the field to fill and the list, for example
 *   `[ 3 => [ 'field' => 5, 'values' => [ 'dana@example.com' => 2, 'eli@example.com' => 1 ], 'skip' => [] ] ]`.
 *   values is a list (`[ 'North', 'South' ]`) or value => share (2 = twice as many entries).
 *   skip lists values to pass over for now. The short form `[ 3 => [ 5, [ 'North', 'South' ] ] ]`
 *   also works.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Put a Hidden field (or a Drop Down, or any text field) on the form and name its ID in the
 *   rule. Each new entry gets the next value; use the field in notifications ("Send To" a field),
 *   routing, conditional logic or a Gravity Flow step.
 * - To start the rotation again from the first value, delete the option bld_roundrobin_state, or
 *   change the list.
 *
 * FEATURES:
 * - Entries that arrive at the same moment still get consecutive values: the turn is taken under
 *   a database lock and read from the database, not from a cache.
 * - Shares spread out evenly (2:1 gives A, B, A, A, B, A...), not in blocks.
 * - Spam entries do not take a turn; one marked "not spam" later gets one then.
 * - A value typed into the field by a visitor is thrown away.
 *
 * FILTERS:
 * - `bld_roundrobin_next` ( string $value, int $form_id, array $entry ): change or empty the
 *   value chosen, for example to pass over someone on holiday. An empty value takes no turn.
 *
 * NOTES:
 * - If every value is skipped, the field stays empty and the entry gets a note.
 * - The same design assigns Gravity Flow steps in "Round-Robin Assignee for Gravity Flow".
 */

// === BEGIN CONFIG ===
/**
 * Rotation per form.
 *
 * @config array Form ID mapped to [ 'field' => field ID, 'values' => list or value => share, 'skip' => values to pass over ]
 */
const BLD_ROUNDROBIN_RULES = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_action( 'gform_pre_process', 'bld_roundrobin_strip', 1 );
		add_filter( 'gform_entry_post_save', 'bld_roundrobin_on_save', 5, 2 );
		add_action( 'gform_update_status', 'bld_roundrobin_on_unspam', 10, 3 );
	}
);

/**
 * A form's rule in one shape: field, values => shares, skip.
 *
 * @param int $form_id Form ID.
 * @return array|null
 */
function bld_roundrobin_rule( $form_id ) {
	$rules = (array) BLD_ROUNDROBIN_RULES;
	$rule  = $rules[ (int) $form_id ] ?? null;
	if ( ! is_array( $rule ) ) {
		return null;
	}
	$field  = (string) ( $rule['field'] ?? $rule[0] ?? '' );
	$list   = (array) ( $rule['values'] ?? $rule[1] ?? [] );
	$shares = [];
	foreach ( $list as $key => $value ) {
		if ( is_int( $key ) ) {
			$shares[ (string) $value ] = 1;
		} else {
			$shares[ (string) $key ] = max( 0, (int) $value );
		}
	}
	$shares = array_filter( $shares );
	if ( ! preg_match( '/^\d+(\.\d+)?$/', $field ) || ! $shares ) {
		return null;
	}
	return [
		'field'  => $field,
		'shares' => $shares,
		'skip'   => array_map( 'strval', (array) ( $rule['skip'] ?? [] ) ),
	];
}

/**
 * The full turn order for a set of shares, spread evenly (smooth weighted round robin).
 *
 * @param array $shares Value => share.
 * @return string[]
 */
function bld_roundrobin_order( $shares ) {
	$total   = array_sum( $shares );
	$current = array_fill_keys( array_keys( $shares ), 0 );
	$order   = [];
	for ( $i = 0; $i < $total; $i++ ) {
		foreach ( $shares as $value => $share ) {
			$current[ $value ] += $share;
		}
		$pick              = array_search( max( $current ), $current, true );
		$current[ $pick ] -= $total;
		$order[]           = (string) $pick;
	}
	return $order;
}

/**
 * Throws away a value a visitor typed into the assigned field (gform_pre_process).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_roundrobin_strip( $form ) {
	$rule = is_array( $form ) ? bld_roundrobin_rule( (int) rgar( $form, 'id' ) ) : null;
	if ( $rule ) {
		unset( $_POST[ 'input_' . str_replace( '.', '_', $rule['field'] ) ] );
	}
	return $form;
}

/**
 * Takes the next turn: under a lock, reading the position from the database.
 *
 * @param int   $form_id Form ID.
 * @param array $entry   Entry.
 * @return string The value, or '' when there is none.
 */
function bld_roundrobin_take( $form_id, $entry ) {
	global $wpdb;
	$rule = bld_roundrobin_rule( $form_id );
	if ( ! $rule ) {
		return '';
	}
	$lock = 'bld_roundrobin_' . (int) $form_id;
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
		GFAPI::add_note( (int) $entry['id'], 0, 'Round robin', 'No value assigned: the rotation was busy for more than 10 seconds.' );
		return '';
	}
	try {
		$raw   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'bld_roundrobin_state' ) );
		$state = is_string( $raw ) ? maybe_unserialize( $raw ) : [];
		$state = is_array( $state ) ? $state : [];
		$order = bld_roundrobin_order( $rule['shares'] );
		$hash  = md5( wp_json_encode( $rule['shares'] ) );
		$pos   = ( ( $state[ $form_id ]['hash'] ?? '' ) === $hash ) ? (int) ( $state[ $form_id ]['pos'] ?? 0 ) : 0;
		$value = '';
		for ( $tries = 0; $tries < count( $order ); $tries++ ) {
			$candidate = $order[ ( $pos + $tries ) % count( $order ) ];
			if ( ! in_array( $candidate, $rule['skip'], true ) ) {
				$value = $candidate;
				break;
			}
		}
		if ( '' === $value ) {
			GFAPI::add_note( (int) $entry['id'], 0, 'Round robin', 'No value assigned: every value in the list is skipped.' );
			return '';
		}
		$value = (string) apply_filters( 'bld_roundrobin_next', $value, (int) $form_id, $entry );
		if ( '' !== $value ) {
			$state[ $form_id ] = [
				'hash' => $hash,
				'pos'  => ( $pos + $tries + 1 ) % count( $order ),
			];
			// Written straight to the table, so a stale cache can never hide the change.
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", 'bld_roundrobin_state', maybe_serialize( $state ) ) );
			wp_cache_delete( 'bld_roundrobin_state', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		return $value;
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

/**
 * Assigns the value to a saved entry.
 *
 * @param array $entry Entry.
 * @return array The entry with the value.
 */
function bld_roundrobin_assign( $entry ) {
	$form_id = (int) rgar( $entry, 'form_id' );
	$rule    = bld_roundrobin_rule( $form_id );
	if ( ! $rule || '' !== (string) rgar( $entry, $rule['field'] ) ) {
		return $entry;
	}
	$value = bld_roundrobin_take( $form_id, $entry );
	if ( '' === $value ) {
		return $entry;
	}
	GFAPI::update_entry_field( (int) $entry['id'], $rule['field'], $value );
	$entry[ $rule['field'] ] = $value;
	return $entry;
}

/**
 * New entries take a turn, spam does not (gform_entry_post_save, before feeds and notifications).
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_roundrobin_on_save( $entry, $form ) {
	if ( ! is_array( $entry ) || 'spam' === rgar( $entry, 'status' ) ) {
		return $entry;
	}
	return bld_roundrobin_assign( $entry );
}

/**
 * An entry marked "not spam" takes its turn then (gform_update_status).
 *
 * @param mixed $entry_id   Entry ID.
 * @param mixed $status     New status.
 * @param mixed $old_status Old status.
 * @return void
 */
function bld_roundrobin_on_unspam( $entry_id, $status, $old_status ) {
	if ( 'spam' === $old_status && 'active' === $status ) {
		$entry = GFAPI::get_entry( (int) $entry_id );
		if ( is_array( $entry ) ) {
			bld_roundrobin_assign( $entry );
		}
	}
}
