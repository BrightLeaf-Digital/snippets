<?php
/**
 * Reserve and Release Inventory on Gravity Flow Approval
 *
 * @gravityforms
 * @gravityflow
 * @install GravityOps Code Snippet Manager
 * @cleanup-on delete
 *
 * GOAL:
 * Hold stock for an entry while it waits for approval in Gravity Flow, take it for good when the
 * entry is approved, and give it back when the entry is rejected, expires or is cancelled.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Flow 2.9 or later.
 * - MySQL 5.7 or MariaDB 10.0 or later (named locks).
 *
 * CONFIGURATION:
 * - `BLD_GF_STOCK_RULES`: the fields that draw stock, keyed "form ID.field ID". Each rule is
 *   `[ 'limit' => units, 'step' => approval step ID ]`. Step 0 (or a bare number, as in
 *   `'3.5' => 20`) follows the workflow's final status instead of one step.
 * - `BLD_GF_STOCK_LEFT`: message when a submission asks for more than is left; `{remaining}` is
 *   the number left.
 * - `BLD_GF_STOCK_SOLD_OUT`: message once nothing is left.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and survive
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Set `[ '3.5' => [ 'limit' => 20, 'step' => 12 ] ]`: field 5 of form 3 draws on 20 units.
 *   A submission holds its units; approval step 12 decides. Approved takes them, anything else
 *   gives them back.
 * - What a field draws: a product field draws its quantity; a Number or Quantity field draws its
 *   value; any other field draws 1 unit when it has a value.
 *
 * FEATURES:
 * - The last unit goes to one entry only: the submission locks the stock in the database and
 *   counts again inside the lock, so two people submitting together never both hold it.
 * - Held and taken units both count against the limit, so pending entries cannot be oversold.
 * - Each release happens once: the entry's stock state moves from held to released in a single
 *   conditional database write, and only the write that changed it adds the entry note.
 * - Rejected, expired and cancelled entries give their stock back. So do entries whose workflow
 *   ends without reaching the approval step.
 * - Trash and spam stop an entry counting; restoring it takes its stock back when there is room.
 * - An entry approved again after a restart or "send to step" takes its stock back if there is
 *   room, or the site admin gets an email.
 * - When "Inventory Spots Left and Waiting Lists for Gravity Forms" has a pool on the same form
 *   and field, the suite holds the stock and this snippet confirms or releases it in the pool.
 *
 * FILTERS:
 * Change how many units an entry draws:
 *
 *     add_filter( 'bld_gf_stock_quantity', function ( $qty, $values, $form, $field_id ) {
 *         return $qty;
 *     }, 10, 4 );
 *
 * Decide whether a step or workflow status counts as approved:
 *
 *     add_filter( 'bld_gf_stock_is_approved', function ( $approved, $status, $entry_id, $rule ) {
 *         return $approved;
 *     }, 10, 4 );
 *
 * NOTES:
 * - An approval step that expires follows its "status after expiration": approved takes the
 *   stock, anything else gives it back.
 * - Entries added by code (GFAPI::add_entry, the REST API) are not refused when stock is short;
 *   they hold what is left and the site admin gets an email for the rest.
 * - Entries made before a rule existed hold nothing until they are approved; approval takes
 *   their stock if there is room.
 * - With the Inventory suite, use pools that count every entry. Paid-only pools let unpaid
 *   holds lapse after the suite's hold time, which is usually shorter than an approval.
 * - The stock state is kept in entry meta (bld_gf_stock_qty_N and bld_gf_stock_state_N) and is
 *   removed when the snippet is deleted.
 */

// === BEGIN CONFIG ===
/**
 * Stock rules.
 *
 * @config array "Form ID.field ID" mapped to [ 'limit' => units, 'step' => approval step ID or 0 ]
 */
const BLD_GF_STOCK_RULES = [];

/**
 * Not-enough-left message.
 *
 * @config string Shown when a submission asks for more than is left; {remaining} is the number left
 */
const BLD_GF_STOCK_LEFT = 'Only {remaining} left.';

/**
 * Sold-out message.
 *
 * @config string Shown once nothing is left
 */
const BLD_GF_STOCK_SOLD_OUT = 'Sold out.';
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else.
if ( isset( $snippet_id, $reason ) ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}gf_entry_meta WHERE meta_key LIKE %s", $wpdb->esc_like( 'bld_gf_stock_' ) . '%' ) );
}
// END GOCSM DELETE

/**
 * Stock held, taken and released through Gravity Flow approval.
 *
 * States in entry meta: held (counts), converted (approved, counts), released, trashed_held and
 * trashed_converted (entry in trash or spam).
 */
final class BLD_GF_Stock {

	const QTY   = 'bld_gf_stock_qty_';
	const STATE = 'bld_gf_stock_state_';

	/** @var string[] Lock names this request holds, keyed by name. */
	private static $locks = [];

	/**
	 * Wires the hooks once Gravity Forms and Gravity Flow are loaded.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( ! class_exists( 'GFAPI' ) || ! class_exists( 'GFFormsModel' ) || ! function_exists( 'gravity_flow' ) ) {
			error_log( '[bld-gf-stock] Gravity Forms or Gravity Flow is not active; nothing is held.' );
			return;
		}
		add_filter( 'gform_validation', [ __CLASS__, 'validate' ], 15, 2 );
		add_action( 'gform_entry_created', [ __CLASS__, 'entry_created' ], 10, 2 );
		add_action( 'gform_post_add_entry', [ __CLASS__, 'entry_added' ], 5, 2 );
		add_action( 'gform_update_status', [ __CLASS__, 'status_changed' ], 10, 3 );
		add_action( 'gravityflow_step_complete', [ __CLASS__, 'step_complete' ], 10, 5 );
		add_action( 'gravityflow_workflow_complete', [ __CLASS__, 'workflow_complete' ], 10, 3 );
		add_action( 'gravityflow_pre_cancel_workflow', [ __CLASS__, 'workflow_cancelled' ], 10, 3 );
		add_action( 'shutdown', [ __CLASS__, 'unlock_all' ], 10, 0 );
	}

	/**
	 * Rules for a form, keyed by field ID in ascending order (the order locks are taken in).
	 *
	 * @param int $form_id Form ID.
	 * @return array[] Each form, field, limit, step.
	 */
	public static function rules( $form_id ) {
		$out = [];
		foreach ( (array) BLD_GF_STOCK_RULES as $key => $rule ) {
			$parts = explode( '.', (string) $key );
			if ( 2 !== count( $parts ) || (int) $parts[0] !== (int) $form_id || (int) $parts[1] <= 0 ) {
				continue;
			}
			$rule = is_array( $rule ) ? $rule : [ 'limit' => $rule ];
			$out[ (int) $parts[1] ] = [
				'form'  => (int) $form_id,
				'field' => (int) $parts[1],
				'limit' => max( 0, (int) rgar( $rule, 'limit', 0 ) ),
				'step'  => absint( rgar( $rule, 'step', 0 ) ),
			];
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Units a submission or entry draws for one field.
	 *
	 * @param array $form     Form.
	 * @param int   $field_id Field ID.
	 * @param array $values   Entry or submission values.
	 * @return int
	 */
	public static function quantity( $form, $field_id, $values ) {
		$field = GFAPI::get_field( $form, $field_id );
		$qty   = 0;
		if ( $field && in_array( $field->type, [ 'product', 'option' ], true ) ) {
			$product = 'option' === $field->type ? (int) $field->productField : (int) $field->id;
			$qty     = (int) rgars( GFCommon::get_product_fields( $form, $values ), 'products/' . $product . '/quantity' );
		} elseif ( $field && in_array( $field->get_input_type(), [ 'number', 'quantity' ], true ) ) {
			$qty = (int) floor( GFCommon::to_number( (string) rgar( $values, (string) $field_id ) ) );
		} elseif ( $field ) {
			$raw = GFFormsModel::get_lead_field_value( $values, $field );
			$raw = is_array( $raw ) ? implode( '', array_map( 'strval', $raw ) ) : (string) $raw;
			$qty = '' !== trim( $raw ) && '[]' !== $raw ? 1 : 0;
		}
		return max( 0, (int) apply_filters( 'bld_gf_stock_quantity', $qty, $values, $form, (int) $field_id ) );
	}

	/**
	 * Inventory suite pools that cover a rule, when the suite runs that field's module.
	 *
	 * @param array $rule Rule.
	 * @return string[] Pool IDs.
	 */
	public static function suite_pools( $rule ) {
		if ( ! defined( 'BLD_INVENTORY_ACTIVE' ) || ! function_exists( 'bld_inventory_pools' ) || ! function_exists( 'bld_inventory_set_entry_state' ) || ! function_exists( 'bld_inventory_entry_rows' ) ) {
			return [];
		}
		$field = GFAPI::get_field( GFAPI::get_form( $rule['form'] ), $rule['field'] );
		$type  = $field && in_array( $field->type, [ 'product', 'option' ], true ) ? 'product_limits' : 'choice_limits';
		if ( ! bld_inventory_module_enabled( $type ) ) {
			return [];
		}
		$ids = [];
		foreach ( (array) bld_inventory_pools() as $pool ) {
			foreach ( (array) rgar( $pool, 'sources' ) as $source ) {
				if ( (int) rgar( $source, 'form' ) === $rule['form'] && (int) rgar( $source, 'field' ) === $rule['field'] ) {
					$ids[] = (string) $pool['id'];
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Units held or taken by active entries.
	 *
	 * @param array $rule          Rule.
	 * @param int   $exclude_entry Entry to leave out.
	 * @return int
	 */
	public static function used( $rule, $exclude_entry = 0 ) {
		global $wpdb;
		$meta  = GFFormsModel::get_entry_meta_table_name();
		$entry = GFFormsModel::get_entry_table_name();
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(CAST(q.meta_value AS UNSIGNED)),0) FROM {$meta} q
				INNER JOIN {$meta} s ON s.entry_id = q.entry_id AND s.meta_key = %s
				INNER JOIN {$entry} e ON e.id = q.entry_id
				WHERE q.form_id = %d AND q.meta_key = %s AND s.meta_value IN ('held','converted')
				AND e.status = 'active' AND q.entry_id <> %d",
				self::STATE . $rule['field'],
				$rule['form'],
				self::QTY . $rule['field'],
				(int) $exclude_entry
			)
		);
	}

	/**
	 * Units left for a rule.
	 *
	 * @param array $rule          Rule.
	 * @param int   $exclude_entry Entry to leave out.
	 * @return int
	 */
	public static function remaining( $rule, $exclude_entry = 0 ) {
		return max( 0, $rule['limit'] - self::used( $rule, $exclude_entry ) );
	}

	/**
	 * Takes the rule's database lock (waits up to 10 seconds).
	 *
	 * @param array $rule Rule.
	 * @return bool
	 */
	public static function lock( $rule ) {
		global $wpdb;
		$name = self::lock_name( $rule );
		if ( isset( self::$locks[ $name ] ) ) {
			return true;
		}
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $name ) ) ) {
			return false;
		}
		self::$locks[ $name ] = $name;
		return true;
	}

	/**
	 * Lock name for a rule.
	 *
	 * @param array $rule Rule.
	 * @return string
	 */
	private static function lock_name( $rule ) {
		return 'bld_gfstk_' . md5( get_current_blog_id() . '|' . $rule['form'] . '|' . $rule['field'] );
	}

	/**
	 * Releases every lock this request holds.
	 *
	 * @return void
	 */
	public static function unlock_all() {
		global $wpdb;
		foreach ( self::$locks as $name ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
		self::$locks = [];
	}

	/**
	 * Stock state of an entry for a rule, read from the database.
	 *
	 * @param int   $entry_id Entry ID.
	 * @param array $rule     Rule.
	 * @return string '' when the entry holds nothing.
	 */
	public static function state( $entry_id, $rule ) {
		global $wpdb;
		$table = GFFormsModel::get_entry_meta_table_name();
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE entry_id = %d AND meta_key = %s", $entry_id, self::STATE . $rule['field'] ) );
	}

	/**
	 * Moves an entry's state in one conditional write.
	 *
	 * @param int      $entry_id Entry ID.
	 * @param array    $rule     Rule.
	 * @param string[] $from     States it may move from.
	 * @param string   $to       New state.
	 * @return bool True only for the write that changed it.
	 */
	public static function move( $entry_id, $rule, $from, $to ) {
		global $wpdb, $_gform_lead_meta;
		$table = GFFormsModel::get_entry_meta_table_name();
		$key   = self::STATE . $rule['field'];
		$in    = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		$args  = array_merge( [ $to, $entry_id, $key ], $from );
		$done  = 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET meta_value = %s WHERE entry_id = %d AND meta_key = %s AND meta_value IN ({$in})", $args ) );
		if ( is_array( $_gform_lead_meta ) ) {
			unset( $_gform_lead_meta[ get_current_blog_id() . '_' . $entry_id . '_' . $key ] );
		}
		return $done;
	}

	/**
	 * Locks each rule on the final submit and refuses more than is left.
	 *
	 * @param array  $result  Validation result (filter value).
	 * @param string $context form-submit, api-submit or api-validate.
	 * @return array
	 */
	public static function validate( $result, $context = 'form-submit' ) {
		if ( ! is_array( $result ) || empty( $result['is_valid'] ) || 'api-validate' === $context || empty( $result['form']['id'] ) ) {
			return $result;
		}
		$form = $result['form'];
		if ( '0' !== (string) rgpost( 'gform_target_page_number_' . (int) $form['id'] ) ) {
			return $result; // Checked once, on the page that submits.
		}
		$values = GFFormsModel::get_current_lead( $form );
		$values = is_array( $values ) ? $values : GFFormsModel::create_lead( $form );
		foreach ( self::rules( (int) $form['id'] ) as $rule ) {
			$wanted = self::suite_pools( $rule ) ? 0 : self::quantity( $form, $rule['field'], $values );
			if ( $wanted <= 0 ) {
				continue;
			}
			if ( ! self::lock( $rule ) ) {
				$message = 'Many people are submitting right now. Please submit again.';
			} else {
				$left    = self::remaining( $rule );
				$message = $wanted <= $left ? '' : ( $left > 0 ? str_replace( '{remaining}', (string) $left, BLD_GF_STOCK_LEFT ) : BLD_GF_STOCK_SOLD_OUT );
			}
			if ( '' !== $message ) {
				$field = GFAPI::get_field( $form, $rule['field'] );
				if ( $field ) {
					$field->failed_validation  = true;
					$field->validation_message = $message;
				}
				$result['is_valid'] = false;
			}
		}
		if ( ! $result['is_valid'] ) {
			self::unlock_all();
		}
		$result['form'] = $form;
		return $result;
	}

	/**
	 * Holds stock for a new submission, then releases the locks.
	 *
	 * @param array $entry Entry.
	 * @param array $form  Form.
	 * @return void
	 */
	public static function entry_created( $entry, $form ) {
		if ( is_array( $entry ) && is_array( $form ) && 'active' === rgar( $entry, 'status' ) ) {
			foreach ( self::rules( (int) $form['id'] ) as $rule ) {
				self::hold( $entry, $form, $rule, isset( self::$locks[ self::lock_name( $rule ) ] ) );
			}
		}
		self::unlock_all();
	}

	/**
	 * Holds stock for an entry added by code (it was never validated, so it is checked here).
	 *
	 * @param array $entry Entry.
	 * @param array $form  Form.
	 * @return void
	 */
	public static function entry_added( $entry, $form ) {
		if ( is_array( $entry ) && is_array( $form ) && 'active' === rgar( $entry, 'status' ) ) {
			foreach ( self::rules( (int) $form['id'] ) as $rule ) {
				self::hold( $entry, $form, $rule, false );
			}
			self::unlock_all();
		}
	}

	/**
	 * Writes the hold. Unchecked entries are counted under the lock first.
	 *
	 * @param array $entry   Entry.
	 * @param array $form    Form.
	 * @param array $rule    Rule.
	 * @param bool  $checked Whether this request already counted it under the lock.
	 * @return void
	 */
	private static function hold( $entry, $form, $rule, $checked ) {
		if ( self::suite_pools( $rule ) || '' !== self::state( (int) $entry['id'], $rule ) ) {
			return;
		}
		$qty = self::quantity( $form, $rule['field'], $entry );
		if ( $qty <= 0 ) {
			return;
		}
		if ( ! $checked ) {
			$left = self::lock( $rule ) ? self::remaining( $rule, (int) $entry['id'] ) : -1;
			if ( $qty > $left ) {
				self::alert( $entry, sprintf( 'Stock: this entry draws %1$d of %2$s but %3$s. Nothing is held for it; check stock before approving.', $qty, self::label( $form, $rule ), $left < 0 ? 'the stock could not be locked' : 'only ' . $left . ' are left' ) );
				return;
			}
		}
		gform_update_meta( (int) $entry['id'], self::QTY . $rule['field'], $qty, $rule['form'] );
		gform_update_meta( (int) $entry['id'], self::STATE . $rule['field'], 'held', $rule['form'] );
		self::note( $entry['id'], sprintf( 'Stock: holding %1$d of %2$s until %3$s.', $qty, self::label( $form, $rule ), $rule['step'] ? 'approval step ' . $rule['step'] . ' decides' : 'the workflow ends' ) );
	}

	/**
	 * Approves: held stock is taken; stock given back earlier is taken again if there is room.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param array  $rule     Rule.
	 * @param string $why      Reason for the note.
	 * @return void
	 */
	private static function approve( $entry_id, $rule, $why ) {
		$entry = GFAPI::get_entry( $entry_id );
		if ( is_wp_error( $entry ) ) {
			return;
		}
		$form  = GFAPI::get_form( $rule['form'] );
		$pools = self::suite_pools( $rule );
		if ( $pools ) {
			$changed = 0;
			foreach ( $pools as $pool_id ) {
				$changed += (int) bld_inventory_set_entry_state( $entry_id, 'confirmed', $pool_id );
			}
			$rows = array_filter( (array) bld_inventory_entry_rows( $entry_id ), static fn( $row ) => in_array( (string) $row['pool_id'], $pools, true ) );
			$kept = array_filter( $rows, static fn( $row ) => 'confirmed' === $row['state'] );
			if ( $changed ) {
				self::note( $entry_id, sprintf( 'Stock: %1$s confirmed in the Inventory suite (%2$s).', self::label( $form, $rule ), $why ) );
			} elseif ( $rows && ! $kept ) {
				self::alert( $entry, sprintf( 'Stock: the entry was approved (%1$s) but the Inventory suite no longer holds its stock for %2$s. Check stock before fulfilling it.', $why, self::label( $form, $rule ) ) );
			}
			return;
		}
		$state = self::state( $entry_id, $rule );
		if ( 'held' === $state ) {
			if ( self::move( $entry_id, $rule, [ 'held' ], 'converted' ) ) {
				self::note( $entry_id, sprintf( 'Stock: %1$d of %2$s taken (%3$s).', (int) gform_get_meta( $entry_id, self::QTY . $rule['field'] ), self::label( $form, $rule ), $why ) );
			}
			return;
		}
		if ( '' !== $state && 'released' !== $state ) {
			return; // Already taken, or in the trash.
		}
		$qty = self::quantity( $form, $rule['field'], $entry );
		if ( $qty <= 0 ) {
			return;
		}
		$left = self::lock( $rule ) ? self::remaining( $rule, $entry_id ) : -1;
		try {
			if ( $qty > $left ) {
				self::alert( $entry, sprintf( 'Stock: the entry was approved (%1$s) and draws %2$d of %3$s, but %4$s. Nothing was taken; check stock before fulfilling it.', $why, $qty, self::label( $form, $rule ), $left < 0 ? 'the stock could not be locked' : 'only ' . $left . ' are left' ) );
				return;
			}
			gform_update_meta( $entry_id, self::QTY . $rule['field'], $qty, $rule['form'] );
			if ( '' === $state ) {
				gform_update_meta( $entry_id, self::STATE . $rule['field'], 'converted', $rule['form'] );
				$taken = true;
			} else {
				$taken = self::move( $entry_id, $rule, [ 'released' ], 'converted' );
			}
			if ( $taken ) {
				self::note( $entry_id, sprintf( 'Stock: %1$d of %2$s taken (%3$s).', $qty, self::label( $form, $rule ), $why ) );
			}
		} finally {
			self::unlock_all();
		}
	}

	/**
	 * Gives stock back, once.
	 *
	 * @param int      $entry_id Entry ID.
	 * @param array    $rule     Rule.
	 * @param string[] $from     States that release (held, or held and converted).
	 * @param string   $why      Reason for the note.
	 * @return void
	 */
	private static function release( $entry_id, $rule, $from, $why ) {
		$form  = GFAPI::get_form( $rule['form'] );
		$pools = self::suite_pools( $rule );
		if ( $pools ) {
			$rows = array_filter( (array) bld_inventory_entry_rows( $entry_id ), static fn( $row ) => in_array( (string) $row['pool_id'], $pools, true ) );
			if ( ! in_array( 'converted', $from, true ) && array_filter( $rows, static fn( $row ) => 'confirmed' === $row['state'] ) ) {
				return; // Only holds go back here; confirmed stock stays.
			}
			$changed = 0;
			foreach ( $pools as $pool_id ) {
				$changed += (int) bld_inventory_set_entry_state( $entry_id, 'released', $pool_id );
			}
			if ( $changed ) {
				self::note( $entry_id, sprintf( 'Stock: %1$s released in the Inventory suite (%2$s).', self::label( $form, $rule ), $why ) );
			}
			return;
		}
		if ( self::move( $entry_id, $rule, $from, 'released' ) ) {
			self::note( $entry_id, sprintf( 'Stock: %1$d of %2$s released (%3$s).', (int) gform_get_meta( $entry_id, self::QTY . $rule['field'] ), self::label( $form, $rule ), $why ) );
		}
	}

	/**
	 * Gravity Flow step finished: the rule's step decides.
	 *
	 * @param int               $step_id  Step ID.
	 * @param int               $entry_id Entry ID.
	 * @param int               $form_id  Form ID.
	 * @param string            $status   Step status: approved, rejected, or the expiration status.
	 * @param Gravity_Flow_Step $step     Step.
	 * @return void
	 */
	public static function step_complete( $step_id, $entry_id, $form_id, $status, $step = null ) {
		foreach ( self::rules( (int) $form_id ) as $rule ) {
			if ( ! $rule['step'] || (int) $step_id !== $rule['step'] ) {
				continue;
			}
			$type     = is_object( $step ) && method_exists( $step, 'get_type' ) ? $step->get_type() : 'approval';
			$expired  = is_object( $step ) && method_exists( $step, 'is_expired' ) && $step->is_expired();
			$approved = 'approved' === $status || ( 'approval' !== $type && 'complete' === $status && ! $expired );
			$approved = (bool) apply_filters( 'bld_gf_stock_is_approved', $approved, (string) $status, (int) $entry_id, $rule );
			$why      = sprintf( 'step %1$d %2$s%3$s', (int) $step_id, (string) $status, $expired ? ' after expiring' : '' );
			if ( $approved ) {
				self::approve( (int) $entry_id, $rule, $why );
			} else {
				self::release( (int) $entry_id, $rule, [ 'held', 'converted' ], $why );
			}
		}
	}

	/**
	 * Workflow ended: step-0 rules follow the final status; holds that never reached their step go back.
	 *
	 * @param int    $entry_id     Entry ID.
	 * @param array  $form         Form.
	 * @param string $final_status Final status.
	 * @return void
	 */
	public static function workflow_complete( $entry_id, $form, $final_status ) {
		foreach ( self::rules( (int) rgar( $form, 'id' ) ) as $rule ) {
			if ( $rule['step'] ) {
				self::release( (int) $entry_id, $rule, [ 'held' ], 'the workflow ended before step ' . $rule['step'] );
				continue;
			}
			$approved = in_array( (string) $final_status, [ 'approved', 'complete' ], true );
			$approved = (bool) apply_filters( 'bld_gf_stock_is_approved', $approved, (string) $final_status, (int) $entry_id, $rule );
			if ( $approved ) {
				self::approve( (int) $entry_id, $rule, 'workflow ' . $final_status );
			} else {
				self::release( (int) $entry_id, $rule, [ 'held', 'converted' ], 'workflow ' . $final_status );
			}
		}
	}

	/**
	 * Workflow cancelled: holds go back; approved stock stays.
	 *
	 * @param array $entry Entry.
	 * @param array $form  Form.
	 * @param mixed $step  Current step.
	 * @return void
	 */
	public static function workflow_cancelled( $entry, $form, $step = null ) {
		foreach ( self::rules( (int) rgar( $form, 'id' ) ) as $rule ) {
			self::release( (int) rgar( $entry, 'id' ), $rule, [ 'held' ], 'workflow cancelled' );
		}
	}

	/**
	 * Trash and spam stop an entry counting; restoring it takes its stock back if there is room.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param string $status   New status.
	 * @param string $previous Previous status.
	 * @return void
	 */
	public static function status_changed( $entry_id, $status, $previous ) {
		$entry = GFAPI::get_entry( (int) $entry_id );
		if ( is_wp_error( $entry ) ) {
			return;
		}
		$form = GFAPI::get_form( (int) $entry['form_id'] );
		foreach ( self::rules( (int) $entry['form_id'] ) as $rule ) {
			if ( self::suite_pools( $rule ) ) {
				continue; // The Inventory suite handles trash and restore for its pools.
			}
			if ( 'active' === $previous && in_array( $status, [ 'trash', 'spam' ], true ) ) {
				self::move( (int) $entry_id, $rule, [ 'held' ], 'trashed_held' );
				self::move( (int) $entry_id, $rule, [ 'converted' ], 'trashed_converted' );
				continue;
			}
			if ( 'active' !== $status ) {
				continue;
			}
			$state = self::state( (int) $entry_id, $rule );
			if ( '' === $state ) {
				self::hold( $entry, $form, $rule, false );
				self::unlock_all();
				continue;
			}
			if ( 0 !== strpos( $state, 'trashed_' ) ) {
				continue;
			}
			$qty  = (int) gform_get_meta( (int) $entry_id, self::QTY . $rule['field'] );
			$left = self::lock( $rule ) ? self::remaining( $rule, (int) $entry_id ) : -1;
			try {
				if ( $qty <= $left ) {
					self::move( (int) $entry_id, $rule, [ $state ], substr( $state, 8 ) );
				} elseif ( self::move( (int) $entry_id, $rule, [ $state ], 'released' ) ) {
					self::alert( $entry, sprintf( 'Stock: the entry was restored but only %1$s of %2$s are left, so its %3$d were not taken back. Check stock before going on with it.', $left < 0 ? 'an unknown number' : (string) $left, self::label( $form, $rule ), $qty ) );
				}
			} finally {
				self::unlock_all();
			}
		}
	}

	/**
	 * Field label for notes.
	 *
	 * @param array|false $form Form.
	 * @param array       $rule Rule.
	 * @return string
	 */
	private static function label( $form, $rule ) {
		$field = $form ? GFAPI::get_field( $form, $rule['field'] ) : false;
		return $field && '' !== (string) $field->label ? '"' . $field->label . '"' : 'field ' . $rule['field'];
	}

	/**
	 * Entry note.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param string $text     Note.
	 * @return void
	 */
	private static function note( $entry_id, $text ) {
		GFAPI::add_note( (int) $entry_id, 0, 'Stock', $text );
	}

	/**
	 * Tells a person: entry note plus an email to the site admin.
	 *
	 * @param array  $entry   Entry.
	 * @param string $message What happened.
	 * @return void
	 */
	private static function alert( $entry, $message ) {
		self::note( $entry['id'], $message );
		$link = admin_url( 'admin.php?page=gf_entries&view=entry&id=' . (int) $entry['form_id'] . '&lid=' . (int) $entry['id'] );
		wp_mail(
			get_option( 'admin_email' ),
			sprintf( '[%s] Stock needs attention (entry %d)', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), (int) $entry['id'] ),
			$message . "\n\n" . $link
		);
	}
}

/**
 * Units left for a "form ID.field ID" rule, or null when there is no such rule.
 *
 * @param int $form_id  Form ID.
 * @param int $field_id Field ID.
 * @return int|null
 */
function bld_gf_stock_remaining( $form_id, $field_id ) {
	$rules = BLD_GF_Stock::rules( (int) $form_id );
	return isset( $rules[ (int) $field_id ] ) ? BLD_GF_Stock::remaining( $rules[ (int) $field_id ] ) : null;
}

add_action( 'init', [ 'BLD_GF_Stock', 'boot' ], 5 );
