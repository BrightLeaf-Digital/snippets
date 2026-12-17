<?php
/**
 * Link Related Asana Tasks from Gravity Forms Entries
 *
 * @gravityforms
 * @gravityops
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * When Integrate Asana with Gravity Forms creates a task, make it a subtask of the task created
 * from another entry, or make it wait on that task. For example, a "Follow-up request" form
 * files its task under the task of the original request.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Integrate Asana with Gravity Forms, connected to Asana, with a feed that creates tasks on
 *   both forms.
 *
 * CONFIGURATION:
 * - `BLD_GO_ASANALINK_LINKS`: the field that holds the other entry's ID, keyed "form ID.field
 *   ID", mapped to `[ form ID of that entry, 'parent' or 'dependency' ]`. For example
 *   `[ '8.4' => [ 5, 'parent' ] ]`: field 4 of form 8 holds an entry ID from form 5, and the new
 *   task becomes its subtask. With 'dependency' the new task waits on the other task instead.
 * - `BLD_GO_ASANALINK_SAME_USER`: only link to an entry the same logged-in user submitted. On by
 *   default; turn it off only when anyone may file under any entry of that form.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and survive
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Fill the ID field from the original entry, for example with a hidden field populated from
 *   a link such as /follow-up/?request={entry_id}.
 * - Submit: the new task appears under the original task in Asana, and the entry gets a note.
 *
 * FEATURES:
 * - Uses the plugin's own Asana connection; no second login.
 * - Runs after the plugin has stored the new task, also for feeds processed in the background.
 * - The other entry must belong to the configured form, be active and have a task. Anything
 *   missing adds an entry note saying why and leaves the task where it is.
 *
 * NOTES:
 * - The task is linked to the first task stored on the other entry.
 */

// === BEGIN CONFIG ===
/**
 * Fields holding the linked entry ID.
 *
 * @config array "Form ID.field ID" mapped to [ form ID of the linked entry, 'parent' or 'dependency' ]
 */
const BLD_GO_ASANALINK_LINKS = [];

/**
 * Same user only.
 *
 * @config bool Link only to entries the same logged-in user submitted
 */
const BLD_GO_ASANALINK_SAME_USER = true;
// === END CONFIG ===

add_action(
	'init',
	static function () {
		add_action( 'iawgf_tasks_created', 'bld_go_asanalink_run', 10, 3 );
	},
	1
);

/**
 * Links the tasks just created for an entry (iawgf_tasks_created).
 *
 * @param mixed $entry     Entry the tasks were created for.
 * @param mixed $form      Form.
 * @param mixed $tasks_gid GIDs of the new tasks.
 */
function bld_go_asanalink_run( $entry, $form, $tasks_gid ) {
	$entry_id = (int) rgar( (array) $entry, 'id' );
	$form_id  = (int) rgar( (array) $form, 'id' );
	foreach ( (array) BLD_GO_ASANALINK_LINKS as $key => $rule ) {
		$parts = explode( '.', (string) $key );
		if ( 2 !== count( $parts ) || (int) $parts[0] !== $form_id || ! is_array( $rule ) || ! $entry_id ) {
			continue;
		}
		$mode   = 'dependency' === rgar( $rule, 1 ) ? 'dependency' : 'parent';
		$linked = bld_go_asanalink_task( $entry, absint( rgar( $entry, $parts[1] ) ), absint( rgar( $rule, 0 ) ) );
		if ( is_string( $linked ) && ! ctype_digit( $linked ) ) {
			bld_go_asanalink_note( $entry_id, 'Asana task not linked: ' . $linked );
			continue;
		}
		$addon  = function_exists( 'integrate_asana_with_gravity_forms' ) ? integrate_asana_with_gravity_forms() : null;
		$client = $addon && method_exists( $addon, 'create_asana_client' ) ? $addon->create_asana_client() : null;
		if ( ! is_object( $client ) ) {
			bld_go_asanalink_note( $entry_id, 'Asana task not linked: Integrate Asana with Gravity Forms is not connected.' );
			continue;
		}
		foreach ( array_filter( array_map( 'strval', (array) $tasks_gid ), 'ctype_digit' ) as $gid ) {
			try {
				if ( 'parent' === $mode ) {
					$client->tasks()->setParentForTask( $gid, [ 'parent' => $linked ] );
					$done = 'made a subtask of';
				} else {
					$client->tasks()->setDependenciesForTask( $gid, [ 'dependencies' => [ $linked ] ] );
					$done = 'set to wait on';
				}
				bld_go_asanalink_note( $entry_id, sprintf( 'Asana task %s %s task %s from entry #%d.', $gid, $done, $linked, absint( rgar( $entry, $parts[1] ) ) ) );
			} catch ( \Exception $e ) {
				bld_go_asanalink_note( $entry_id, sprintf( 'Asana task %s not linked: Asana answered "%s".', $gid, sanitize_text_field( $e->getMessage() ) ) );
			}
		}
	}
}

/**
 * The task GID stored on the linked entry, or the reason there is none.
 *
 * @param array $entry       New entry.
 * @param int   $linked_id   Entry ID from the field.
 * @param int   $source_form Form the linked entry must belong to.
 * @return string Task GID (digits) or a reason.
 */
function bld_go_asanalink_task( $entry, $linked_id, $source_form ) {
	if ( ! $linked_id ) {
		return 'no linked entry ID was given.';
	}
	$linked = GFAPI::get_entry( $linked_id );
	if ( is_wp_error( $linked ) || (int) rgar( $linked, 'form_id' ) !== $source_form || 'active' !== rgar( $linked, 'status' ) ) {
		return sprintf( 'entry #%d is not an active entry of form %d.', $linked_id, $source_form );
	}
	$owner = (int) rgar( $linked, 'created_by' );
	if ( BLD_GO_ASANALINK_SAME_USER && ( ! $owner || (int) rgar( $entry, 'created_by' ) !== $owner ) ) {
		return sprintf( 'entry #%d was not submitted by the same logged-in user.', $linked_id );
	}
	$tasks = gform_get_meta( $linked_id, 'tasks_gid' );
	$gid   = is_array( $tasks ) ? (string) rgars( $tasks, '0/0' ) : '';
	return ctype_digit( $gid ) ? $gid : sprintf( 'entry #%d has no Asana task.', $linked_id );
}

/**
 * Adds a note to the entry.
 *
 * @param int    $entry_id Entry ID.
 * @param string $text     Note.
 */
function bld_go_asanalink_note( $entry_id, $text ) {
	GFAPI::add_note( $entry_id, 0, 'Asana links', $text );
}
