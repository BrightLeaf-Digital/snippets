<?php
/**
 * Archive and Restore Old Gravity Forms Entries
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-cron bld_archive_run
 *
 * GOAL:
 * Move finished or old entries out of the everyday entries list without deleting them. Archived
 * entries stay searchable under their own "Archived" view and can be restored at any time.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_ARCHIVE_AGE_DAYS`: archive entries older than this many days, once a day. 0 (the
 *   default) archives only by hand.
 * - `BLD_ARCHIVE_FORMS`: form IDs the age rule covers, for example `[ 3, 7 ]`. Empty covers every
 *   active form. Archiving by hand works on every form.
 * - `BLD_ARCHIVE_EXCLUDE_FROM_EXPORTS`: true leaves archived entries out of Forms > Import/Export
 *   entry exports.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and survive
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - In a form's entries list, tick entries and choose Bulk actions > Archive. They move to the
 *   "Archived" view at the top of the list.
 * - In the Archived view, tick entries and choose "Restore from archive".
 *
 * FEATURES:
 * - All, Unread and Starred leave archived entries out, and their counts match. Searching those
 *   views leaves them out too; search the Archived view to find them.
 * - Each archive and restore adds a note to the entry saying who did it, or that the age rule did.
 * - The age rule works in batches of 200 and stops after 20 seconds; the rest follows a minute
 *   later.
 * - Archived is an entry property: add it as a column in the entries list, filter on it in a
 *   GravityView View, or use it in conditional logic.
 * - Code can keep an entry out of the age rule:
 *   add_filter( 'bld_archive_should_archive', fn( $archive, $entry_id, $form_id ) => $archive, 10, 3 );
 * - Code can react to changes: do_action( 'bld_archive_changed', $entry_id, $archived, $reason ).
 *
 * NOTES:
 * - GravityView Views, notifications and add-ons still see archived entries unless a View filters
 *   on Archived. The Forms list still counts them in its totals.
 * - The archived mark is entry meta `bld_archived` = '1'. "Archive Entries When a Gravity Flow
 *   Workflow Completes" uses the same mark, so both can run together; while this runs, that one
 *   leaves the view and bulk actions to this one.
 * - Deleting the snippet leaves the mark on the entries. Nothing hides them then, so they show in
 *   the normal list again; installing it again brings the Archived view back.
 */

// === BEGIN CONFIG ===
/**
 * Age rule.
 *
 * @config int Archive entries older than this many days, daily; 0 = only by hand
 */
const BLD_ARCHIVE_AGE_DAYS = 0;

/**
 * Forms the age rule covers.
 *
 * @config gf_form[] Forms; none checked = every active form
 */
const BLD_ARCHIVE_FORMS = [];

/**
 * Exports.
 *
 * @config bool Leave archived entries out of entry exports
 */
const BLD_ARCHIVE_EXCLUDE_FROM_EXPORTS = false;
// === END CONFIG ===

if ( ! defined( 'BLD_ARCHIVE_ACTIVE' ) ) {
	define( 'BLD_ARCHIVE_ACTIVE', true );
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gform_entry_meta', 'bld_archive_entry_meta', 10, 2 );
		add_filter( 'gform_filter_links_entry_list', 'bld_archive_filter_links', 10, 4 );
		add_filter( 'gform_search_criteria_entry_list', 'bld_archive_list_criteria', 10, 2 );
		add_filter( 'gform_entry_list_bulk_actions', 'bld_archive_bulk_actions', 10, 2 );
		add_action( 'gform_entry_list_action', 'bld_archive_bulk_action', 10, 3 );
		add_action( 'bld_archive_run', 'bld_archive_run' );
		if ( BLD_ARCHIVE_EXCLUDE_FROM_EXPORTS ) {
			add_filter( 'gform_search_criteria_export_entries', 'bld_archive_export_criteria', 10, 2 );
			add_filter( 'gform_leads_before_export', 'bld_archive_export_rows', 10, 3 );
		}
		$next = wp_next_scheduled( 'bld_archive_run' );
		if ( (int) BLD_ARCHIVE_AGE_DAYS > 0 && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'bld_archive_run' );
		} elseif ( (int) BLD_ARCHIVE_AGE_DAYS <= 0 && $next ) {
			wp_clear_scheduled_hook( 'bld_archive_run' );
		}
	}
);

/**
 * The search filter for entries that are not archived.
 *
 * @return array
 */
function bld_archive_not_archived() {
	return [
		'key'      => 'bld_archived',
		'operator' => 'isnot',
		'value'    => '1',
	];
}

/**
 * The field filters of a criteria array or filter link, as an array (never [ '' ]).
 *
 * @param mixed $criteria Criteria or link.
 * @return array
 */
function bld_archive_filters( $criteria ) {
	return is_array( $criteria ) && isset( $criteria['field_filters'] ) && is_array( $criteria['field_filters'] ) ? $criteria['field_filters'] : [];
}

/**
 * Registers Archived as an entry property (columns, searches, Views, conditional logic).
 *
 * @param mixed $meta    Entry meta (filter value).
 * @param mixed $form_id Form ID.
 * @return mixed
 */
function bld_archive_entry_meta( $meta, $form_id ) {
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
 * Archives or restores one entry, with a note. Does nothing when it is already in that state.
 *
 * @param int    $entry_id Entry ID.
 * @param bool   $archive  True to archive, false to restore.
 * @param string $reason   Why, for the note: 'bulk' or 'age'.
 * @return bool True when it changed.
 */
function bld_archive_set( $entry_id, $archive, $reason ) {
	$entry = GFAPI::get_entry( absint( $entry_id ) );
	if ( is_wp_error( $entry ) || ( '1' === (string) gform_get_meta( $entry['id'], 'bld_archived' ) ) === (bool) $archive ) {
		return false;
	}
	if ( $archive ) {
		gform_update_meta( $entry['id'], 'bld_archived', '1', $entry['form_id'] );
	} else {
		gform_delete_meta( $entry['id'], 'bld_archived' );
	}
	$user = wp_get_current_user();
	$who  = 'age' === $reason ? 'automatically: older than ' . (int) BLD_ARCHIVE_AGE_DAYS . ' days' : 'by ' . ( $user->exists() ? $user->display_name : 'the system' );
	GFAPI::add_note( $entry['id'], 'age' === $reason ? 0 : (int) $user->ID, 'age' === $reason ? 'Archive' : ( $user->exists() ? $user->display_name : 'Archive' ), ( $archive ? 'Archived ' : 'Restored from the archive ' ) . $who . '.', 'bld_archive', 'success' );
	do_action( 'bld_archive_changed', (int) $entry['id'], (bool) $archive, (string) $reason );
	return true;
}

/**
 * Adds the Archived view and keeps archived entries out of the other views and their counts.
 *
 * @param mixed $links          Filter links (filter value).
 * @param mixed $form           Form.
 * @param mixed $include_counts Whether counts are wanted.
 * @param mixed $counts         Gravity Forms' counts.
 * @return mixed
 */
function bld_archive_filter_links( $links, $form, $include_counts = false, $counts = [] ) {
	if ( ! is_array( $links ) ) {
		return $links;
	}
	$form_id  = absint( rgar( (array) $form, 'id' ) );
	$archived = [
		[
			'key'   => 'bld_archived',
			'value' => '1',
		],
	];
	$total    = $include_counts && $form_id ? (int) GFAPI::count_entries(
        $form_id,
        [
			'status'        => 'active',
			'field_filters' => $archived,
		]
        ) : 0;
	$out      = [];
	$view     = [
		'id'            => 'bld_archived',
		'field_filters' => $archived,
		'count'         => $total,
		'label'         => 'Archived',
	];
	foreach ( $links as $link ) {
		$id = (string) rgar( (array) $link, 'id' );
		if ( is_array( $link ) && ! in_array( $id, [ 'spam', 'trash', 'bld_archived' ], true ) && 'any' !== rgars( $link, 'field_filters/mode' ) ) {
			$link['field_filters']   = bld_archive_filters( $link );
			$link['field_filters'][] = bld_archive_not_archived();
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
 * Leaves archived entries out of the list when no view is chosen (the page as first opened), and
 * of any other view that does not set Archived itself.
 *
 * @param mixed $criteria Search criteria (filter value).
 * @param mixed $form_id  Form ID.
 * @return mixed
 */
function bld_archive_list_criteria( $criteria, $form_id ) {
	if ( ! is_array( $criteria ) || 'active' !== rgar( $criteria, 'status' ) || 'any' === rgars( $criteria, 'field_filters/mode' ) ) {
		return $criteria;
	}
	foreach ( bld_archive_filters( $criteria ) as $filter ) {
		if ( is_array( $filter ) && 'bld_archived' === rgar( $filter, 'key' ) ) {
			return $criteria;
		}
	}
	$criteria['field_filters']   = bld_archive_filters( $criteria );
	$criteria['field_filters'][] = bld_archive_not_archived();
	return $criteria;
}

/**
 * Bulk actions: Archive in the normal views, Restore in the Archived view.
 *
 * @param mixed $actions Bulk actions (filter value).
 * @param mixed $form_id Form ID.
 * @return mixed
 */
function bld_archive_bulk_actions( $actions, $form_id ) {
	$filter = sanitize_key( (string) rgget( 'filter' ) );
	if ( ! is_array( $actions ) || in_array( $filter, [ 'spam', 'trash' ], true ) || ! GFCommon::current_user_can_any( 'gravityforms_edit_entries' ) ) {
		return $actions;
	}
	if ( 'bld_archived' === $filter ) {
		$actions['bld_unarchive'] = 'Restore from archive';
	} else {
		$actions['bld_archive'] = 'Archive';
	}
	return $actions;
}

/**
 * Runs the bulk action. Gravity Forms has already checked the list's nonce.
 *
 * @param mixed $action  Action name.
 * @param mixed $entries Entry IDs.
 * @param mixed $form_id Form ID.
 * @return void
 */
function bld_archive_bulk_action( $action, $entries, $form_id ) {
	if ( ! in_array( $action, [ 'bld_archive', 'bld_unarchive' ], true ) ) {
		return;
	}
	if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_entries' ) ) {
		echo '<div id="message" class="alert error"><p>You are not allowed to change entries.</p></div>';
		return;
	}
	$changed = 0;
	foreach ( array_map( 'absint', (array) $entries ) as $entry_id ) {
		$entry = $entry_id ? GFAPI::get_entry( $entry_id ) : null;
		if ( is_array( $entry ) && (int) $entry['form_id'] === (int) $form_id && bld_archive_set( $entry_id, 'bld_archive' === $action, 'bulk' ) ) {
			++$changed;
		}
	}
	$what = 1 === $changed ? '1 entry' : $changed . ' entries';
	echo '<div id="message" class="alert success"><p>' . esc_html( $what . ( 'bld_archive' === $action ? ' archived.' : ' restored from the archive.' ) ) . '</p></div>';
}

/**
 * The age rule: archives entries older than BLD_ARCHIVE_AGE_DAYS on the chosen forms, in batches.
 *
 * @return void
 */
function bld_archive_run() {
	global $wpdb;
	$days = (int) BLD_ARCHIVE_AGE_DAYS;
	if ( $days <= 0 || ! class_exists( 'GFAPI' ) || '1' !== (string) $wpdb->get_var( "SELECT GET_LOCK('bld_archive_run', 0)" ) ) {
		return;
	}
	try {
		$cutoff = wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		if ( str_ends_with( $cutoff, ' 00:00:00' ) ) {
			// Gravity Forms reads a midnight end date as the whole day.
			$cutoff = wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS - 1 );
		}
		$forms = array_filter( array_map( 'absint', (array) BLD_ARCHIVE_FORMS ) );
		$forms = $forms ? $forms : array_map( 'absint', wp_list_pluck( GFAPI::get_forms( true, false ), 'id' ) );
		$start = microtime( true );
		$more  = false;
		foreach ( $forms as $form_id ) {
			$skipped = 0;
			do {
				$ids = GFAPI::get_entry_ids(
                    $form_id,
                    [
						'status'        => 'active',
						'end_date'      => $cutoff,
						'field_filters' => [ bld_archive_not_archived() ],
					],
					[
						'key'       => 'id',
						'direction' => 'ASC',
					],
					[
						'offset'    => $skipped,
						'page_size' => 200,
					]
                    );
				foreach ( (array) $ids as $entry_id ) {
					if ( ! apply_filters( 'bld_archive_should_archive', true, (int) $entry_id, $form_id ) || ! bld_archive_set( $entry_id, true, 'age' ) ) {
						++$skipped;
					}
				}
				if ( microtime( true ) - $start > 20 ) {
					$more = true; // Out of time: the next run carries on (and stops at once if nothing is left).
					break 2;
				}
			} while ( count( (array) $ids ) >= 200 );
		}
		if ( $more ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'bld_archive_run' );
		}
	} finally {
		$wpdb->query( "SELECT RELEASE_LOCK('bld_archive_run')" );
	}
}

/**
 * Leaves archived entries out of exports (search criteria in "all" mode).
 *
 * @param mixed $criteria Search criteria (filter value).
 * @param mixed $form_id  Form ID.
 * @return mixed
 */
function bld_archive_export_criteria( $criteria, $form_id ) {
	if ( is_array( $criteria ) && 'any' !== rgars( $criteria, 'field_filters/mode' ) ) {
		$criteria['field_filters']   = bld_archive_filters( $criteria );
		$criteria['field_filters'][] = bld_archive_not_archived();
	}
	return $criteria;
}

/**
 * Leaves archived entries out of exports that match "any" condition, row by row.
 *
 * @param mixed $entries Entries in this export batch (filter value).
 * @param mixed $form    Form.
 * @param mixed $paging  Paging.
 * @return mixed
 */
function bld_archive_export_rows( $entries, $form = null, $paging = null ) {
	if ( ! is_array( $entries ) ) {
		return $entries;
	}
	return array_values( array_filter( $entries, static fn( $entry ) => '1' !== (string) rgar( (array) $entry, 'bld_archived' ) ) );
}
