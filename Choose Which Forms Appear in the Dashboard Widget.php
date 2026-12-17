<?php
/**
 * Choose Which Forms Appear in the Dashboard Widget
 *
 * @wordpress
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-on delete
 *
 * GOAL:
 * Let each person pick which forms the Gravity Forms box on their WordPress dashboard lists,
 * instead of every form that has entries.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_DASHWIDGET_DEFAULT_FORMS`: form IDs shown to someone who has not chosen yet, as a
 *   comma-separated list such as "3, 7". Empty shows every active form that has entries, like
 *   Gravity Forms does.
 * - `BLD_DASHWIDGET_HIDE_DEFAULT`: true removes Gravity Forms' own dashboard box so only this
 *   one shows.
 * - `BLD_DASHWIDGET_CAPABILITY`: who sees the box. Default `gravityforms_view_entries`.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - On the dashboard, hover the "Gravity Forms" box and click Configure. Tick the forms you
 *   want, then Submit. Each person keeps their own choice.
 *
 * FEATURES:
 * - Same columns and links as Gravity Forms' box: title, unread and total entries.
 * - A chosen form shows even before it has entries.
 * - The choice is saved through WordPress' own dashboard widget form, which checks its nonce,
 *   and only for people who can see the box.
 *
 * FILTERS:
 * - `bld_dashwidget_form_ids` ( int[] $form_ids, int $user_id ): the forms about to be listed.
 *
 * NOTES:
 * - WordPress shows the Configure link only to people with its `edit_dashboard` capability
 *   (administrators and editors by default). Others see the default list.
 * - To show a whole form inside the dashboard instead, use the companion snippet
 *   "Embed Form in Admin Dashboard Widget".
 * - Deleting the snippet removes everyone's saved choice (user meta `bld_dashwidget_forms`).
 */

// === BEGIN CONFIG ===
/**
 * Forms shown before someone chooses.
 *
 * @config string Comma-separated form IDs; empty = every active form with entries
 */
const BLD_DASHWIDGET_DEFAULT_FORMS = '';

/**
 * Remove Gravity Forms' own dashboard box.
 *
 * @config bool Hide the built-in Gravity Forms dashboard box
 */
const BLD_DASHWIDGET_HIDE_DEFAULT = true;

/**
 * Who sees the box.
 *
 * @config string Capability required to see and configure the box
 */
const BLD_DASHWIDGET_CAPABILITY = 'gravityforms_view_entries';
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else.
if ( isset( $snippet_id, $reason ) ) {
	delete_metadata( 'user', 0, 'bld_dashwidget_forms', '', true );
}
// END GOCSM DELETE

add_action(
	'wp_dashboard_setup',
	static function () {
		if ( ! class_exists( 'GFForms' ) || ! bld_dashwidget_can_see() ) {
			return;
		}
		if ( BLD_DASHWIDGET_HIDE_DEFAULT ) {
			remove_meta_box( 'rg_forms_dashboard', 'dashboard', 'normal' );
		}
		wp_add_dashboard_widget( 'bld_dashwidget', 'Gravity Forms', 'bld_dashwidget_render', 'bld_dashwidget_control' );
	},
	20
);

/**
 * Whether the current user may see and configure the box.
 *
 * @return bool
 */
function bld_dashwidget_can_see() {
	return current_user_can( BLD_DASHWIDGET_CAPABILITY ) || current_user_can( 'gform_full_access' );
}

/**
 * Form IDs the user chose, or null when they have not chosen yet.
 *
 * @param int $user_id User ID.
 * @return int[]|null
 */
function bld_dashwidget_chosen( $user_id ) {
	if ( ! metadata_exists( 'user', $user_id, 'bld_dashwidget_forms' ) ) {
		return null;
	}
	return array_values( array_filter( array_map( 'absint', (array) get_user_meta( $user_id, 'bld_dashwidget_forms', true ) ) ) );
}

/**
 * Prints the box.
 *
 * @return void
 */
function bld_dashwidget_render() {
	$user_id = get_current_user_id();
	$chosen  = bld_dashwidget_chosen( $user_id );
	if ( null === $chosen && '' !== trim( BLD_DASHWIDGET_DEFAULT_FORMS ) ) {
		$chosen = array_values( array_filter( array_map( 'absint', explode( ',', BLD_DASHWIDGET_DEFAULT_FORMS ) ) ) );
	}
	$summary = [];
	foreach ( (array) RGFormsModel::get_form_summary() as $row ) {
		if ( empty( $row['is_trash'] ) ) {
			$summary[ (int) $row['id'] ] = $row;
		}
	}
	$ids = null === $chosen
		? array_keys( array_filter( $summary, static fn( $row ) => ! empty( $row['total_entries'] ) ) )
		: array_values( array_intersect( array_keys( $summary ), $chosen ) );
	$ids = array_map( 'absint', (array) apply_filters( 'bld_dashwidget_form_ids', $ids, $user_id ) );

	if ( ! $ids ) {
		echo '<p class="bld-dashwidget-empty">No forms to show. Hover this box and click Configure to choose forms.</p>';
		return;
	}
	$entries = admin_url( 'admin.php?page=gf_entries&view=entries' );
	echo '<table class="widefat gf_dashboard_view bld-dashwidget"><thead><tr>';
	echo '<th scope="col">Title</th><th scope="col" style="text-align:center">Unread</th><th scope="col" style="text-align:center">Total</th>';
	echo '</tr></thead><tbody>';
	foreach ( $ids as $id ) {
		if ( ! isset( $summary[ $id ] ) ) {
			continue;
		}
		$row    = $summary[ $id ];
		$unread = absint( $row['unread_count'] ?? 0 );
		$total  = absint( $row['total_entries'] ?? 0 );
		$weight = $unread > 0 ? ' style="font-weight:bold"' : '';
		printf(
			'<tr><td><a href="%1$s"%2$s>%3$s</a></td><td style="text-align:center"><a href="%4$s"%2$s>%5$d</a></td><td style="text-align:center"><a href="%1$s">%6$d</a></td></tr>',
			esc_url( add_query_arg( 'id', $id, $entries ) ),
			$weight, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup.
			esc_html( (string) $row['title'] ),
			esc_url( add_query_arg( [ 'id' => $id, 'filter' => 'unread' ], $entries ) ),
			$unread,
			$total
		);
	}
	echo '</tbody></table>';
	if ( GFCommon::current_user_can_any( 'gravityforms_edit_forms' ) ) {
		echo '<p class="textright"><a class="button" href="' . esc_url( admin_url( 'admin.php?page=gf_edit_forms' ) ) . '">View All Forms</a></p>';
	}
}

/**
 * The Configure panel. WordPress verifies the widget nonce before calling this on POST.
 *
 * @return void
 */
function bld_dashwidget_control() {
	$user_id = get_current_user_id();
	if ( ! bld_dashwidget_can_see() ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- wp_dashboard_setup() checked edit-dashboard-widget_bld_dashwidget.
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['bld_dashwidget_submitted'] ) ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$posted = isset( $_POST['bld_dashwidget_forms'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['bld_dashwidget_forms'] ) ) : [];
		$valid  = array_map( 'absint', wp_list_pluck( (array) GFAPI::get_forms(), 'id' ) );
		update_user_meta( $user_id, 'bld_dashwidget_forms', array_values( array_intersect( $posted, $valid ) ) );
		return;
	}
	$chosen = bld_dashwidget_chosen( $user_id );
	$forms  = (array) GFAPI::get_forms();
	if ( ! $forms ) {
		echo '<p>There are no active forms yet.</p>';
		return;
	}
	echo '<input type="hidden" name="bld_dashwidget_submitted" value="1">';
	echo '<fieldset><legend>Forms to list</legend>';
	foreach ( $forms as $form ) {
		$id      = (int) $form['id'];
		$checked = null === $chosen ? '' : checked( in_array( $id, $chosen, true ), true, false );
		printf(
			'<label style="display:block"><input type="checkbox" name="bld_dashwidget_forms[]" value="%1$d"%2$s> %3$s</label>',
			$id,
			$checked, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- checked() output.
			esc_html( (string) $form['title'] )
		);
	}
	echo '</fieldset>';
}
