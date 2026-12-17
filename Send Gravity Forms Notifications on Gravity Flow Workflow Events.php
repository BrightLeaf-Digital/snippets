<?php
/**
 * Send Gravity Forms Notifications on Gravity Flow Workflow Events
 *
 * @gravityforms
 * @gravityflow
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Send ordinary Gravity Forms notifications when a workflow step starts, completes, expires or is
 * reverted, for every step or for one step, without building a Notification step for each.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Flow.
 *
 * CONFIGURATION:
 * - None. Everything is set on each notification.
 *
 * USAGE:
 * - In a form with a workflow, open a notification and choose one of the new events:
 *   "Workflow: step started", "Workflow: step completed", "Workflow: step expired" or
 *   "Workflow: step reverted". Then choose the step it is for in "Workflow step", or leave it on
 *   "Any step".
 *
 * FEATURES:
 * - Each notification is sent once per occurrence: a step that starts, completes or is reverted
 *   twice sends twice, but the same occurrence never sends twice.
 * - "Step expired" is sent when a step ends because its expiration date passed, together with
 *   "step completed".
 * - "Step reverted" is sent when an approver reverts an approval step to an earlier step; the
 *   step setting matches the approval step that was reverted.
 * - Merge tags, conditional logic, routing and attachments work as in any notification.
 *
 * NOTES:
 * - Gravity Flow's own events (Workflow: complete, approved or rejected, user input, cancelled)
 *   are unchanged and still listed.
 * - Each entry keeps the list of occurrences already sent (entry meta bld_gf_events_sent, the last
 *   100). Deleting the snippet leaves it on the entries, where it does nothing.
 */

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gform_notification_events', 'bld_gf_events_list', 20, 2 );
		add_filter( 'gform_notification_settings_fields', 'bld_gf_events_setting', 10, 3 );
		add_action( 'gravityflow_step_start', 'bld_gf_events_started', 10, 5 );
		add_action( 'gravityflow_step_complete', 'bld_gf_events_completed', 10, 5 );
		add_filter( 'gravityflow_approval_revert_step_id', 'bld_gf_events_reverting', 10, 4 );
	}
);

/**
 * The events this snippet adds.
 *
 * @return array<string, string>
 */
function bld_gf_events_names() {
	return [
		'bld_gf_step_start'    => 'Workflow: step started',
		'bld_gf_step_complete' => 'Workflow: step completed',
		'bld_gf_step_expired'  => 'Workflow: step expired',
		'bld_gf_step_reverted' => 'Workflow: step reverted',
	];
}

/**
 * The form's workflow steps, ID => name; empty without Gravity Flow or a workflow.
 *
 * @param int $form_id Form ID.
 * @return array<int, string>
 */
function bld_gf_events_steps( $form_id ) {
	if ( ! class_exists( 'Gravity_Flow_API' ) || ! $form_id ) {
		return [];
	}
	$steps = ( new Gravity_Flow_API( (int) $form_id ) )->get_steps();
	$out   = [];
	foreach ( is_array( $steps ) ? $steps : [] as $step ) {
		if ( is_object( $step ) && method_exists( $step, 'get_id' ) ) {
			$out[ (int) $step->get_id() ] = method_exists( $step, 'get_name' ) ? (string) $step->get_name() : 'Step ' . $step->get_id();
		}
	}
	return $out;
}

/**
 * Lists the step events on forms with a workflow (gform_notification_events).
 *
 * @param mixed $events Events (filter value).
 * @param mixed $form   Form.
 * @return mixed
 */
function bld_gf_events_list( $events, $form = null ) {
	if ( is_array( $events ) && is_array( $form ) && bld_gf_events_steps( (int) rgar( $form, 'id' ) ) ) {
		$events = array_merge( $events, bld_gf_events_names() );
	}
	return $events;
}

/**
 * Adds "Workflow step" to the notification settings, shown for the step events
 * (gform_notification_settings_fields).
 *
 * @param mixed $fields       Settings sections (filter value).
 * @param mixed $notification Notification.
 * @param mixed $form         Form.
 * @return mixed
 */
function bld_gf_events_setting( $fields, $notification, $form ) {
	$steps = is_array( $form ) ? bld_gf_events_steps( (int) rgar( $form, 'id' ) ) : [];
	if ( ! is_array( $fields ) || ! $steps || ! is_array( $fields[0]['fields'] ?? null ) ) {
		return $fields;
	}
	$choices = [
		[
			'label' => 'Any step',
			'value' => '',
		],
	];
	foreach ( $steps as $id => $name ) {
		$choices[] = [
			'label' => $name,
			'value' => (string) $id,
		];
	}
	$setting = [
		'name'       => 'bldGfEventsStep',
		'label'      => 'Workflow step',
		'type'       => 'select',
		'choices'    => $choices,
		'tooltip'    => 'The step this notification is for. For "step reverted", the approval step that was reverted.',
		'dependency' => [
			'live'   => true,
			'fields' => [
				[
					'field'  => 'event',
					'values' => array_keys( bld_gf_events_names() ),
				],
			],
		],
	];
	$at      = array_search( 'event', array_column( $fields[0]['fields'], 'name' ), true );
	array_splice( $fields[0]['fields'], false === $at ? count( $fields[0]['fields'] ) : $at + 1, 0, [ $setting ] );
	return $fields;
}

/**
 * Sends the step-started notifications, and step-reverted ones when a revert started this step
 * (gravityflow_step_start).
 *
 * @param mixed $step_id  Step ID.
 * @param mixed $entry_id Entry ID.
 * @param mixed $form_id  Form ID.
 * @param mixed $status   Status.
 * @param mixed $step     Step.
 * @return void
 */
function bld_gf_events_started( $step_id, $entry_id, $form_id, $status = '', $step = null ) {
	$entry_id = absint( $entry_id );
	$started  = (string) gform_get_meta( $entry_id, 'workflow_step_' . absint( $step_id ) . '_timestamp' );
	bld_gf_events_send( 'bld_gf_step_start', absint( $step_id ), $entry_id, absint( $form_id ), $started );
	$revert = $GLOBALS['bld_gf_events_revert'][ $entry_id ] ?? null;
	if ( is_array( $revert ) && absint( $revert[1] ) === absint( $step_id ) ) {
		unset( $GLOBALS['bld_gf_events_revert'][ $entry_id ] );
		bld_gf_events_send( 'bld_gf_step_reverted', absint( $revert[0] ), $entry_id, absint( $form_id ), $started );
	}
}

/**
 * Sends the step-completed notifications, and step-expired ones when the step expired
 * (gravityflow_step_complete).
 *
 * @param mixed $step_id  Step ID.
 * @param mixed $entry_id Entry ID.
 * @param mixed $form_id  Form ID.
 * @param mixed $status   Status.
 * @param mixed $step     Step.
 * @return void
 */
function bld_gf_events_completed( $step_id, $entry_id, $form_id, $status = '', $step = null ) {
	$entry_id = absint( $entry_id );
	$started  = (string) gform_get_meta( $entry_id, 'workflow_step_' . absint( $step_id ) . '_timestamp' );
	bld_gf_events_send( 'bld_gf_step_complete', absint( $step_id ), $entry_id, absint( $form_id ), $started );
	if ( 'expired' === $status || ( is_object( $step ) && method_exists( $step, 'is_expired' ) && $step->is_expired() ) ) {
		bld_gf_events_send( 'bld_gf_step_expired', absint( $step_id ), $entry_id, absint( $form_id ), $started );
	}
}

/**
 * Notes that an approval step is being reverted; the revert is sent when its target starts
 * (gravityflow_approval_revert_step_id, returned unchanged).
 *
 * @param mixed $revert_step_id Step the entry goes back to (filter value).
 * @param mixed $entry          Entry.
 * @param mixed $form           Form.
 * @param mixed $step           The approval step being reverted.
 * @return mixed
 */
function bld_gf_events_reverting( $revert_step_id, $entry = null, $form = null, $step = null ) {
	$entry_id = absint( rgar( (array) $entry, 'id' ) );
	if ( $entry_id && is_object( $step ) && method_exists( $step, 'get_id' ) ) {
		$GLOBALS['bld_gf_events_revert'][ $entry_id ] = [ (int) $step->get_id(), absint( $revert_step_id ) ];
	}
	return $revert_step_id;
}

/**
 * Sends the notifications for one event and step, once per occurrence.
 *
 * @param string $event      Event key.
 * @param int    $step_id    Step the notifications are for.
 * @param int    $entry_id   Entry ID.
 * @param int    $form_id    Form ID.
 * @param string $occurrence The step's start time, which tells occurrences apart.
 * @return string[] IDs of the notifications sent.
 */
function bld_gf_events_send( $event, $step_id, $entry_id, $form_id, $occurrence ) {
	global $wpdb;
	$form = GFAPI::get_form( $form_id );
	if ( ! is_array( $form ) || ! $entry_id ) {
		return [];
	}
	$chosen = array_filter(
		(array) rgar( $form, 'notifications' ),
		static fn( $n ) => is_array( $n ) && $event === rgar( $n, 'event' ) && in_array( (string) rgar( $n, 'bldGfEventsStep' ), [ '', (string) $step_id ], true )
	);
	if ( ! $chosen ) {
		return [];
	}
	$lock = 'bld_gf_events_' . $entry_id;
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
		error_log( 'BLD workflow event notifications: entry ' . $entry_id . ' is locked by another request; ' . $event . ' for step ' . $step_id . ' not sent.' );
		return [];
	}
	try {
		$key  = $event . '|' . $step_id . '|' . $occurrence;
		$sent = gform_get_meta( $entry_id, 'bld_gf_events_sent' );
		$sent = is_array( $sent ) ? $sent : [];
		if ( in_array( $key, $sent, true ) ) {
			return [];
		}
		$sent[] = $key;
		gform_update_meta( $entry_id, 'bld_gf_events_sent', array_slice( $sent, -100 ), $form_id );
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
	$entry = GFAPI::get_entry( $entry_id );
	if ( ! is_array( $entry ) ) {
		return [];
	}
	$form['notifications'] = $chosen;
	return (array) GFAPI::send_notifications( $form, $entry, $event );
}
