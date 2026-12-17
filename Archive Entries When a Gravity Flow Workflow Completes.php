<?php
/**
 * Archive Entries When a Gravity Flow Workflow Completes
 *
 * @gravityforms
 * @gravityflow
 * @install GravityOps Code Snippet Manager
 * @cleanup-cron bld_gf_archive_run
 *
 * GOAL:
 * Keep the entries list to work in progress: some days after an entry's workflow completes, the
 * entry moves to an "Archived" view, where it stays searchable and can be restored.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Flow.
 *
 * CONFIGURATION:
 * - `BLD_GF_ARCHIVE_DAYS`: days after the workflow completes. 0 archives at once.
 * - `BLD_GF_ARCHIVE_FORMS`: form IDs, for example `[ 3, 7 ]`. Empty covers every form.
 * - `BLD_GF_ARCHIVE_STATUSES`: final workflow statuses that count, for example
 *   `[ 'complete', 'approved' ]`. Empty counts every way a workflow completes.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and survive
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Set the days and forms. Entries are archived on the first daily run after their date, with a
 *   note on the entry.
 * - To bring an entry back, restore it from the Archived view, or restart its workflow.
 *
 * FEATURES:
 * - Restarting the workflow unarchives the entry; when it completes again the count starts over.
 * - Restoring an entry by hand cancels its pending archive date.
 * - Works in batches of 200 and stops after 20 seconds; the rest follows a minute later.
 *
 * NOTES:
 * - Uses the same archived mark as "Archive and Restore Old Gravity Forms Entries" (entry meta
 *   `bld_archived`). With that snippet running, its Archived view and bulk actions are used and
 *   this one only archives and unarchives. Without it, this one adds the Archived view and a
 *   "Restore from archive" bulk action itself.
 * - A cancelled workflow does not complete, so its entry is not archived.
 * - The pending date is entry meta `bld_gf_archive_due`. Deleting the snippet leaves both marks
 *   on the entries, where they do nothing.
 */

// === BEGIN CONFIG ===
/**
 * Delay.
 *
 * @config int Days after the workflow completes; 0 = at once
 */
const BLD_GF_ARCHIVE_DAYS = 30;

/**
 * Forms.
 *
 * @config gf_form[] Forms; none checked = every form
 */
const BLD_GF_ARCHIVE_FORMS = [];

/**
 * Final statuses.
 *
 * @config gflow_status[] Final workflow statuses that count, for example complete or approved; none checked = any
 */
const BLD_GF_ARCHIVE_STATUSES = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_action( 'gravityflow_workflow_complete', 'bld_gf_archive_complete', 10, 3 );
		add_action( 'gravityflow_pre_restart_workflow', 'bld_gf_archive_restart', 10, 2 );
		add_action( 'bld_archive_changed', 'bld_gf_archive_changed', 10, 2 );
		add_action( 'bld_gf_archive_run', 'bld_gf_archive_run' );
		if ( ! defined( 'BLD_ARCHIVE_ACTIVE' ) ) {
			// "Archive and Restore Old Gravity Forms Entries" is not running: add the view and Restore here.
			add_filter( 'gform_entry_meta', 'bld_gf_archive_entry_meta', 10, 2 );
			add_filter( 'gform_filter_links_entry_list', 'bld_gf_archive_links', 10, 4 );
			add_filter( 'gform_search_criteria_entry_list', 'bld_gf_archive_list_criteria', 10, 2 );
			add_filter( 'gform_entry_list_bulk_actions', 'bld_gf_archive_bulk_actions', 10, 2 );
			add_action( 'gform_entry_list_action', 'bld_gf_archive_bulk_action', 10, 3 );
		}
		$next = wp_next_scheduled( 'bld_gf_archive_run' );
		if ( (int) BLD_GF_ARCHIVE_DAYS > 0 && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'bld_gf_archive_run' );
		} elseif ( (int) BLD_GF_ARCHIVE_DAYS <= 0 && $next ) {
			wp_clear_scheduled_hook( 'bld_gf_archive_run' );
		}
	}
);

/**
 * Archives or unarchives one entry with a note, and tells other code (bld_archive_changed).
 *
 * @param int    $entry_id Entry ID.
 * @param bool   $archive  True to archive.
 * @param string $reason   workflow, restart or bulk.
 * @return bool True when it changed.
 */
function bld_gf_archive_set( $entry_id, $archive, $reason ) {
	$entry = GFAPI::get_entry( absint( $entry_id ) );
	if ( is_wp_error( $entry ) || ( '1' === (string) gform_get_meta( $entry['id'], 'bld_archived' ) ) === (bool) $archive ) {
		return false;
	}
	if ( $archive ) {
		gform_update_meta( $entry['id'], 'bld_archived', '1', $entry['form_id'] );
	} else {
		gform_delete_meta( $entry['id'], 'bld_archived' );
	}
	$user  = wp_get_current_user();
	$notes = [
		'workflow' => (int) BLD_GF_ARCHIVE_DAYS > 0 ? 'Archived automatically, ' . (int) BLD_GF_ARCHIVE_DAYS . ' days after its workflow completed.' : 'Archived automatically when its workflow completed.',
		'restart'  => 'Restored from the archive: the workflow was restarted.',
		'bulk'     => 'Restored from the archive by ' . ( $user->exists() ? $user->display_name : 'the system' ) . '.',
	];
	GFAPI::add_note( $entry['id'], 'bulk' === $reason ? (int) $user->ID : 0, 'bulk' === $reason && $user->exists() ? $user->display_name : 'Workflow archive', $notes[ $reason ] ?? $notes['bulk'], 'bld_archive', 'success' );
	do_action( 'bld_archive_changed', (int) $entry['id'], (bool) $archive, (string) $reason );
	return true;
}

/**
 * Schedules the archive when a workflow completes (gravityflow_workflow_complete).
 *
 * @param mixed $entry_id     Entry ID.
 * @param mixed $form         Form.
 * @param mixed $final_status Final workflow status.
 * @return void
 */
function bld_gf_archive_complete( $entry_id, $form, $final_status = '' ) {
	$form_id  = absint( rgar( (array) $form, 'id' ) );
	$forms    = array_map( 'absint', (array) BLD_GF_ARCHIVE_FORMS );
	$statuses = array_map( 'strval', (array) BLD_GF_ARCHIVE_STATUSES );
	if ( ! absint( $entry_id ) || ( $forms && ! in_array( $form_id, $forms, true ) ) || ( $statuses && ! in_array( (string) $final_status, $statuses, true ) ) ) {
		return;
	}
	if ( (int) BLD_GF_ARCHIVE_DAYS <= 0 ) {
		bld_gf_archive_set( $entry_id, true, 'workflow' );
		return;
	}
	gform_update_meta( absint( $entry_id ), 'bld_gf_archive_due', (string) ( time() + (int) BLD_GF_ARCHIVE_DAYS * DAY_IN_SECONDS ), $form_id );
}

/**
 * Unarchives an entry whose workflow restarts (gravityflow_pre_restart_workflow).
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return void
 */
function bld_gf_archive_restart( $entry, $form = null ) {
	$entry_id = absint( rgar( (array) $entry, 'id' ) );
	if ( $entry_id ) {
		gform_delete_meta( $entry_id, 'bld_gf_archive_due' );
		bld_gf_archive_set( $entry_id, false, 'restart' );
	}
}

/**
 * Any archive or restore, here or by hand, cancels the pending date.
 *
 * @param mixed $entry_id Entry ID.
 * @param mixed $archived New state.
 * @return void
 */
function bld_gf_archive_changed( $entry_id, $archived ) {
	if ( absint( $entry_id ) ) {
		gform_delete_meta( absint( $entry_id ), 'bld_gf_archive_due' );
	}
}

/**
 * Daily run: archives entries whose date has come.
 *
 * @return void
 */
function bld_gf_archive_run() {
	global $wpdb;
	if ( ! class_exists( 'GFFormsModel' ) || '1' !== (string) $wpdb->get_var( "SELECT GET_LOCK('bld_gf_archive_run', 0)" ) ) {
		return;
	}
	try {
		$table = GFFormsModel::get_entry_meta_table_name();
		$start = microtime( true );
		do {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT entry_id FROM {$table} WHERE meta_key = 'bld_gf_archive_due' AND CAST(meta_value AS UNSIGNED) <= %d ORDER BY entry_id LIMIT 200", time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Gravity Forms.
			foreach ( $ids as $entry_id ) {
				$entry = GFAPI::get_entry( (int) $entry_id );
				gform_delete_meta( (int) $entry_id, 'bld_gf_archive_due' );
				if ( is_array( $entry ) && 'active' === $entry['status'] ) {
					bld_gf_archive_set( (int) $entry_id, true, 'workflow' );
				}
			}
			if ( microtime( true ) - $start > 20 ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'bld_gf_archive_run' );
				break;
			}
		} while ( count( $ids ) >= 200 );
	} finally {
		$wpdb->query( "SELECT RELEASE_LOCK('bld_gf_archive_run')" );
	}
}

/**
 * Registers Archived as an entry property (only without the Archive and Restore snippet).
 *
 * @param mixed $meta    Entry meta (filter value).
 * @param mixed $form_id Form ID.
 * @return mixed
 */
function bld_gf_archive_entry_meta( $meta, $form_id ) {
	if ( is_array( $meta ) ) {
		$meta['bld_archived'] = [
			'label'             => 'Archived',
			'is_numeric'        => false,
			'is_default_column' => false,
			'filter'            => [
				'operators' => [ 'is', 'isnot' ],
				'choices'   => [
					[
						'value' => '1',
						'text'  => 'Yes',
					],
				],
			],
		];
	}
	return $meta;
}

/**
 * Adds an Archived view and leaves archived entries out of the other views and counts.
 *
 * @param mixed $links          Filter links (filter value).
 * @param mixed $form           Form.
 * @param mixed $include_counts Whether counts are wanted.
 * @param mixed $counts         Gravity Forms' counts.
 * @return mixed
 */
function bld_gf_archive_links( $links, $form, $include_counts = false, $counts = [] ) {
	if ( ! is_array( $links ) ) {
		return $links;
	}
	$form_id = absint( rgar( (array) $form, 'id' ) );
	$yes     = [
		[
			'key'   => 'bld_archived',
			'value' => '1',
		],
	];
	$total   = $include_counts && $form_id ? (int) GFAPI::count_entries(
        $form_id,
        [
			'status'        => 'active',
			'field_filters' => $yes,
		]
        ) : 0;
	$view    = [
		'id'            => 'bld_archived',
		'field_filters' => $yes,
		'count'         => $total,
		'label'         => 'Archived',
	];
	$out     = [];
	foreach ( $links as $link ) {
		$id = (string) rgar( (array) $link, 'id' );
		if ( is_array( $link ) && ! in_array( $id, [ 'spam', 'trash', 'bld_archived' ], true ) ) {
			$link = bld_gf_archive_list_criteria( $link, $form_id, true );
			if ( $total > 0 && isset( $link['count'] ) ) {
				$link['count'] = (int) GFAPI::count_entries(
                    $form_id,
                    [
						'status'        => 'active',
						'field_filters' => $link['field_filters'],
					]
                    );
			}
		}
		if ( $view && ( 'spam' === $id || 'trash' === $id ) ) {
			$out[] = $view;
			$view  = null;
		}
		if ( 'bld_archived' !== $id ) {
			$out[] = $link;
		}
	}
	if ( $view ) {
		$out[] = $view;
	}
	return $out;
}

/**
 * Adds "not archived" to a view or to the list's search, unless it already filters on Archived.
 *
 * @param mixed $criteria Search criteria or filter link (filter value).
 * @param mixed $form_id  Form ID.
 * @param bool  $is_link  True for a filter link (no status key).
 * @return mixed
 */
function bld_gf_archive_list_criteria( $criteria, $form_id, $is_link = false ) {
	if ( ! is_array( $criteria ) || ( ! $is_link && 'active' !== rgar( $criteria, 'status' ) ) ) {
		return $criteria;
	}
	$filters = isset( $criteria['field_filters'] ) && is_array( $criteria['field_filters'] ) ? $criteria['field_filters'] : [];
	if ( 'any' === rgar( $filters, 'mode' ) || in_array( 'bld_archived', array_map( static fn( $f ) => is_array( $f ) ? (string) rgar( $f, 'key' ) : '', $filters ), true ) ) {
		return $criteria;
	}
	$filters[]                 = [
		'key'      => 'bld_archived',
		'operator' => 'isnot',
		'value'    => '1',
	];
	$criteria['field_filters'] = $filters;
	return $criteria;
}

/**
 * Bulk action "Restore from archive" in the Archived view.
 *
 * @param mixed $actions Bulk actions (filter value).
 * @param mixed $form_id Form ID.
 * @return mixed
 */
function bld_gf_archive_bulk_actions( $actions, $form_id ) {
	if ( is_array( $actions ) && 'bld_archived' === sanitize_key( (string) rgget( 'filter' ) ) && GFCommon::current_user_can_any( 'gravityforms_edit_entries' ) ) {
		$actions['bld_unarchive'] = 'Restore from archive';
	}
	return $actions;
}

/**
 * Runs Restore from archive. Gravity Forms has already checked the list's nonce.
 *
 * @param mixed $action  Action name.
 * @param mixed $entries Entry IDs.
 * @param mixed $form_id Form ID.
 * @return void
 */
function bld_gf_archive_bulk_action( $action, $entries, $form_id ) {
	if ( 'bld_unarchive' !== $action ) {
		return;
	}
	if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_entries' ) ) {
		echo '<div id="message" class="alert error"><p>You are not allowed to change entries.</p></div>';
		return;
	}
	$changed = 0;
	foreach ( array_map( 'absint', (array) $entries ) as $entry_id ) {
		$entry = $entry_id ? GFAPI::get_entry( $entry_id ) : null;
		if ( is_array( $entry ) && (int) $entry['form_id'] === (int) $form_id && bld_gf_archive_set( $entry_id, false, 'bulk' ) ) {
			++$changed;
		}
	}
	echo '<div id="message" class="alert success"><p>' . esc_html( ( 1 === $changed ? '1 entry' : $changed . ' entries' ) . ' restored from the archive.' ) . '</p></div>';
}
