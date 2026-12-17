<?php
/**
 * Round-Robin Assignee for Gravity Flow
 *
 * @gravityforms
 * @gravityflow
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_gf_rr_state
 *
 * GOAL:
 * Give each entry that reaches a workflow step to one person from a role or a list, in turn, and
 * pass over people who are away.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Flow 2.5 or later.
 *
 * USAGE:
 * - Edit a step that has assignees (approval, user input, notification and others). Under
 *   "Round robin", tick "Give each entry to one person, in turn" and choose the pool: a role,
 *   users (IDs, usernames or emails, separated by commas), or both.
 * - Each entry that reaches the step is assigned to the next person in the pool, ordered by user
 *   ID. The step's own assignees are used only when everyone in the pool is away.
 * - People mark themselves away on their profile (Users > Profile > "Away"), with an optional
 *   last day away. Administrators can set it on anyone's profile.
 *
 * FEATURES:
 * - The turn is taken under a database lock, so entries arriving together still go to different
 *   people, and the choice is kept with the entry: reloading the inbox or the entry never moves
 *   the rotation on.
 * - Restarting the workflow, or sending the entry back to the step, makes a new choice.
 * - The workflow timeline notes who was chosen, or that everyone was away.
 *
 * FILTERS:
 * - `bld_gf_rr_pool` ( int[] $user_ids, Gravity_Flow_Step $step ): change the pool before away
 *   people are removed.
 *
 * NOTES:
 * - Changing the pool keeps the rotation going from the last person chosen.
 * - Deleting the snippet removes the rotation state, the choices kept on entries and the Away
 *   settings on profiles.
 * - The same design fills a field in "Round-Robin Assignment in Gravity Forms".
 */

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good.
if ( isset( $snippet_id, $reason ) ) {
	global $wpdb;
	delete_metadata( 'user', 0, 'bld_gf_rr_away', '', true );
	delete_metadata( 'user', 0, 'bld_gf_rr_away_until', '', true );
	if ( class_exists( 'GFFormsModel' ) ) {
		$bld_gf_rr_meta = GFFormsModel::get_entry_meta_table_name();
		$wpdb->query( "DELETE FROM {$bld_gf_rr_meta} WHERE meta_key LIKE 'bld\\_gf\\_rr\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Gravity Forms, fixed pattern.
	}
}
// END GOCSM DELETE

add_action(
	'init',
	static function () {
		add_action( 'show_user_profile', 'bld_gf_rr_profile' );
		add_action( 'edit_user_profile', 'bld_gf_rr_profile' );
		add_action( 'personal_options_update', 'bld_gf_rr_profile_save' );
		add_action( 'edit_user_profile_update', 'bld_gf_rr_profile_save' );
		if ( ! function_exists( 'gravity_flow' ) ) {
			return;
		}
		add_filter( 'gravityflow_step_settings_fields', 'bld_gf_rr_settings', 10, 2 );
		add_filter( 'gravityflow_step_assignees', 'bld_gf_rr_assignees', 20, 2 );
		add_action( 'gravityflow_step_start', 'bld_gf_rr_step_start', 1, 5 );
	}
);

/**
 * Adds the "Round robin" settings to each step (gravityflow_step_settings_fields).
 *
 * @param mixed $settings Step settings sections.
 * @param mixed $step_id  Step ID.
 * @return mixed
 */
function bld_gf_rr_settings( $settings, $step_id ) {
	if ( ! is_array( $settings ) || empty( $settings[0]['fields'] ) || ! is_array( $settings[0]['fields'] ) ) {
		return $settings;
	}
	$roles = [
		[
			'label' => 'No role',
			'value' => '',
		],
	];
	foreach ( wp_roles()->get_names() as $slug => $name ) {
		$roles[] = [
			'label' => $name,
			'value' => $slug,
		];
	}
	$settings[0]['fields'][] = [
		'name'    => 'bld_gf_rr',
		'label'   => 'Round robin',
		'type'    => 'checkbox',
		'tooltip' => 'Instead of assigning everyone above, give each entry to one person from the pool below, in turn. Everyone above is used only when the whole pool is away.',
		'choices' => [
			[
				'label' => 'Give each entry to one person, in turn',
				'name'  => 'bld_gf_rr_enabled',
			],
		],
	];
	$settings[0]['fields'][] = [
		'name'    => 'bld_gf_rr_role',
		'label'   => 'Round robin pool: role',
		'type'    => 'select',
		'choices' => $roles,
	];
	$settings[0]['fields'][] = [
		'name'  => 'bld_gf_rr_users',
		'label' => 'Round robin pool: users (IDs, usernames or emails, comma separated)',
		'type'  => 'text',
		'class' => 'large',
	];
	return $settings;
}

/**
 * Whether a user is away today.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function bld_gf_rr_is_away( $user_id ) {
	if ( ! get_user_meta( (int) $user_id, 'bld_gf_rr_away', true ) ) {
		return false;
	}
	$until = (string) get_user_meta( (int) $user_id, 'bld_gf_rr_away_until', true );
	return '' === $until || wp_date( 'Y-m-d' ) <= $until;
}

/**
 * The step's pool: user IDs in order, before away people are removed.
 *
 * @param Gravity_Flow_Step $step Step.
 * @return int[]
 */
function bld_gf_rr_pool( $step ) {
	$ids  = [];
	$role = sanitize_key( (string) $step->bld_gf_rr_role );
	if ( '' !== $role ) {
		$ids = array_map(
            'intval',
            get_users(
            [
				'role'   => $role,
				'fields' => 'ID',
			]
            )
            );
	}
	foreach ( array_filter( array_map( 'trim', explode( ',', (string) $step->bld_gf_rr_users ) ) ) as $token ) {
		$user = ctype_digit( $token ) ? get_user_by( 'id', (int) $token ) : ( is_email( $token ) ? get_user_by( 'email', $token ) : get_user_by( 'login', $token ) );
		if ( $user ) {
			$ids[] = (int) $user->ID;
		}
	}
	$ids = array_values( array_unique( array_map( 'intval', (array) apply_filters( 'bld_gf_rr_pool', $ids, $step ) ) ) );
	sort( $ids );
	return $ids;
}

/**
 * Takes the next person after the last one chosen for this step, under a lock, skipping people
 * who are away.
 *
 * @param Gravity_Flow_Step $step Step.
 * @return int User ID, or 0 when the whole pool is away or empty.
 */
function bld_gf_rr_take( $step ) {
	global $wpdb;
	$pool = array_values( array_filter( bld_gf_rr_pool( $step ), static fn( $id ) => ! bld_gf_rr_is_away( $id ) ) );
	if ( ! $pool ) {
		return 0;
	}
	$step_id = (int) $step->get_id();
	$lock    = 'bld_gf_rr_' . $step_id;
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
		return 0;
	}
	try {
		$raw   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'bld_gf_rr_state' ) );
		$state = is_string( $raw ) ? maybe_unserialize( $raw ) : [];
		$state = is_array( $state ) ? $state : [];
		$last  = (int) ( $state[ $step_id ] ?? 0 );
		$next  = $pool[0];
		foreach ( $pool as $id ) {
			if ( $id > $last ) {
				$next = $id;
				break;
			}
		}
		$state[ $step_id ] = $next;
		// Written straight to the table, so a stale cache can never hide the change.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", 'bld_gf_rr_state', maybe_serialize( $state ) ) );
		wp_cache_delete( 'bld_gf_rr_state', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return $next;
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

/**
 * A new start of the step makes a new choice (gravityflow_step_start, before the step works out
 * its assignees).
 *
 * @param mixed $step_id  Step ID.
 * @param mixed $entry_id Entry ID.
 * @param mixed $form_id  Form ID.
 * @param mixed $status   Status.
 * @param mixed $step     Step.
 * @return void
 */
function bld_gf_rr_step_start( $step_id, $entry_id, $form_id = 0, $status = '', $step = null ) {
	gform_delete_meta( (int) $entry_id, 'bld_gf_rr_' . (int) $step_id );
	gform_delete_meta( (int) $entry_id, 'bld_gf_rr_' . (int) $step_id . '_none' );
	if ( $step instanceof Gravity_Flow_Step && method_exists( $step, 'flush_assignees' ) ) {
		$step->flush_assignees();
	}
}

/**
 * Replaces the step's assignees with the person chosen for this entry (gravityflow_step_assignees).
 *
 * @param mixed $assignees Assignees.
 * @param mixed $step      Step.
 * @return mixed
 */
function bld_gf_rr_assignees( $assignees, $step ) {
	if ( ! $step instanceof Gravity_Flow_Step || empty( $step->bld_gf_rr_enabled ) ) {
		return $assignees;
	}
	$entry_id = (int) $step->get_entry_id();
	if ( ! $entry_id ) {
		return $assignees;
	}
	$key    = 'bld_gf_rr_' . (int) $step->get_id();
	$chosen = (int) gform_get_meta( $entry_id, $key );
	if ( ! $chosen ) {
		if ( (int) gform_get_meta( $entry_id, 'workflow_step' ) !== (int) $step->get_id() || $step->is_queued() ) {
			return $assignees; // Only the step the entry is on, once it has started, takes a turn.
		}
		$chosen = bld_gf_rr_take( $step );
		if ( ! $chosen ) {
			if ( ! gform_get_meta( $entry_id, $key . '_none' ) ) {
				gform_update_meta( $entry_id, $key . '_none', 1 );
				$step->add_note( 'Round robin: everyone in the pool is away, so the step\'s usual assignees have it.' );
			}
			return $assignees;
		}
		gform_update_meta( $entry_id, $key, $chosen );
		gform_delete_meta( $entry_id, $key . '_none' );
		$user = get_user_by( 'id', $chosen );
		$step->add_note( sprintf( 'Round robin: assigned to %s.', $user ? $user->display_name : '#' . $chosen ) );
	}
	$args = $step->get_assignee_args( 'user_id|' . $chosen );
	if ( ! empty( $step->editable_fields ) ) {
		$args['editable_fields'] = $step->editable_fields;
	}
	$assignee = $step->get_assignee( $args );
	return $assignee ? [ $assignee ] : $assignees;
}

/**
 * The "Away" setting on user profiles.
 *
 * @param mixed $user User being edited.
 * @return void
 */
function bld_gf_rr_profile( $user ) {
	if ( ! $user instanceof WP_User || ! current_user_can( 'edit_user', $user->ID ) ) {
		return;
	}
	$until = (string) get_user_meta( $user->ID, 'bld_gf_rr_away_until', true );
	echo '<h2>Workflow round robin</h2><table class="form-table" role="presentation"><tr><th scope="row">Away</th><td>';
	echo '<label><input type="checkbox" name="bld_gf_rr_away" value="1"' . checked( (bool) get_user_meta( $user->ID, 'bld_gf_rr_away', true ), true, false ) . ' /> Skip me when workflow steps are shared out in turn</label>';
	echo '<p><label for="bld_gf_rr_away_until">Last day away (optional)</label> <input type="date" id="bld_gf_rr_away_until" name="bld_gf_rr_away_until" value="' . esc_attr( $until ) . '" /></p></td></tr></table>';
}

/**
 * Saves the "Away" setting (personal_options_update, edit_user_profile_update; WordPress has
 * checked the profile nonce).
 *
 * @param mixed $user_id User being saved.
 * @return void
 */
function bld_gf_rr_profile_save( $user_id ) {
	if ( ! current_user_can( 'edit_user', (int) $user_id ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification -- WordPress checked the update-user nonce.
	$away  = ! empty( $_POST['bld_gf_rr_away'] );
	$until = sanitize_text_field( wp_unslash( (string) ( $_POST['bld_gf_rr_away_until'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification -- as above.
	$away ? update_user_meta( (int) $user_id, 'bld_gf_rr_away', 1 ) : delete_user_meta( (int) $user_id, 'bld_gf_rr_away' );
	preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until ) ? update_user_meta( (int) $user_id, 'bld_gf_rr_away_until', $until ) : delete_user_meta( (int) $user_id, 'bld_gf_rr_away_until' );
}
