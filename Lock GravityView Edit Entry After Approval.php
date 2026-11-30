<?php
/**
 * Lock GravityView Edit Entry After Approval
 *
 * @gravityview
 *
 * GOAL:
 * Once an entry is **approved** in GravityView, its submitter can no longer change it through
 * Edit Entry. The edit link disappears from the View and the edit screen refuses to open, so
 * nobody can quietly rewrite a submission after it has been reviewed and published. Opening
 * the edit URL directly shows GravityView's standard "You do not have permission to edit this
 * entry." message.
 *
 * Useful for directories, listings, job boards and feedback boards that use GravityView's
 * approval column as a moderation step.
 *
 * Users who can edit other people's entries (administrators, and anyone with the
 * `gravityforms_edit_entries` or `gravityview_edit_others_entries` capability) can still edit,
 * so moderators keep full control.
 *
 * REQUIREMENTS:
 * - GravityView, with **Allow User Edit** turned on in the View settings.
 * - Entries approved through GravityView's approval column or bulk action.
 *
 * CONFIGURATION:
 * - `BLD_GV_LOCK_VIEW_IDS`: the View IDs to lock, for example `[ 12, 34 ]`. Leave it empty to
 *   lock every View.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Approve an entry.
 * - Its submitter no longer sees the Edit link, and the edit URL no longer opens.
 * - Disapprove or unapprove the entry to let them edit again.
 *
 * FILTERS:
 * Let a particular entry or user through anyway:
 *
 *     add_filter( 'bld_gv_lock_approved_entry', function ( $lock, $entry, $view_id ) {
 *         return $lock;
 *     }, 10, 3 );
 *
 * NOTES:
 * - GravityView can also **unapprove** an entry after it is edited (Unapprove Entries After
 *   Edit). That setting does nothing here, because an approved entry can no longer be edited by
 *   its submitter.
 * - The lock only applies to GravityView's Edit Entry. Gravity Forms' own entry editor in the
 *   admin is unaffected.
 */

// === BEGIN CONFIG ===
/**
 * Views to lock.
 *
 * @config array View IDs to lock, for example [ 12, 34 ]. Empty locks every View
 */
const BLD_GV_LOCK_VIEW_IDS = [];
// === END CONFIG ===

add_filter(
	'gravityview/edit_entry/user_can_edit_entry',
	/**
	 * Refuse Edit Entry on approved entries for users who cannot edit other people's entries.
	 *
	 * @param bool        $user_can_edit Whether the current user can edit the entry.
	 * @param array|mixed $entry         The Gravity Forms entry.
	 * @param int|mixed   $view_id       The View being checked.
	 *
	 * @return bool
	 */
	function ( $user_can_edit, $entry, $view_id ) {
		if ( ! $user_can_edit || ! is_array( $entry ) || empty( $entry['id'] ) ) {
			return $user_can_edit;
		}

		$view_id = (int) $view_id;
		if ( ! empty( BLD_GV_LOCK_VIEW_IDS ) && ! in_array( $view_id, array_map( 'intval', BLD_GV_LOCK_VIEW_IDS ), true ) ) {
			return $user_can_edit;
		}

		// Moderators keep editing.
		if ( class_exists( 'GVCommon' ) && GVCommon::has_cap( [ 'gravityforms_edit_entries', 'gravityview_edit_others_entries' ], $entry['id'] ) ) {
			return $user_can_edit;
		}

		// GravityView stores approval as entry meta: 1 = approved, 2 = disapproved, missing = unapproved.
		$is_approved = 1 === (int) gform_get_meta( $entry['id'], 'is_approved' );

		$lock = (bool) apply_filters( 'bld_gv_lock_approved_entry', $is_approved, $entry, $view_id );

		return $lock ? false : $user_can_edit;
	},
	10,
	3
);
