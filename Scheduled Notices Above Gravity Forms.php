<?php
/**
 * Scheduled Notices Above Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_notices_list
 *
 * GOAL:
 * Show a message above your forms between two dates: holiday closures, slower replies during an
 * event, a promotion. Each notice can cover every form or only the forms you pick.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_NOTICES_CAPABILITY`: who can manage notices. Default `gravityforms_edit_forms`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Go to Forms > Form Notices and add a notice: the message, when it starts and ends, and the
 *   forms it shows on (leave the forms empty for every form).
 * - Times are in the site's time zone (Settings > General). Leave the start empty to show it now,
 *   or the end empty to keep it until you delete it.
 *
 * FEATURES:
 * - The list shows which notices are showing now, upcoming or ended.
 * - Three looks: information, warning and success.
 * - The message keeps links and simple formatting; scripts are removed.
 * - Screen readers announce the notice with the form.
 *
 * NOTES:
 * - Pages served from a page cache keep whatever was cached. Exclude the form pages from the
 *   cache (on Kinsta, ask support for an exclusion) or clear the cache when a notice starts or
 *   ends.
 * - Notices show above the form only. They do not close the form; use the form's own schedule
 *   for that.
 */

// === BEGIN CONFIG ===
/**
 * Who can manage notices.
 *
 * @config string Capability needed to manage form notices
 */
const BLD_NOTICES_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_action( 'admin_menu', 'bld_notices_menu', 20 );
		add_action( 'admin_post_bld_notices_save', 'bld_notices_save' );
		add_action( 'admin_post_bld_notices_delete', 'bld_notices_delete' );
		add_filter( 'gform_get_form_filter', 'bld_notices_render', 10, 2 );
	}
);

/** All notices, cleaned. */
function bld_notices_all() {
	$list = get_option( 'bld_notices_list', [] );
	$out  = [];
	foreach ( is_array( $list ) ? $list : [] as $n ) {
		if ( is_array( $n ) && ! empty( $n['id'] ) ) {
			$out[ (string) $n['id'] ] = [
				'id'      => (string) $n['id'],
				'message' => (string) ( $n['message'] ?? '' ),
				'forms'   => array_values( array_filter( array_map( 'absint', (array) ( $n['forms'] ?? [] ) ) ) ),
				'start'   => (int) ( $n['start'] ?? 0 ),
				'end'     => (int) ( $n['end'] ?? 0 ),
				'style'   => in_array( $n['style'] ?? '', [ 'info', 'warning', 'success' ], true ) ? $n['style'] : 'info',
			];
		}
	}
	return $out;
}

/** Whether a notice shows at a moment (Unix time). */
function bld_notices_live( $n, $now ) {
	return ( ! $n['start'] || $now >= $n['start'] ) && ( ! $n['end'] || $now < $n['end'] );
}

/**
 * Adds the notices that are live for this form above it.
 *
 * @param mixed $html Form markup.
 * @param mixed $form Form.
 * @return mixed
 */
function bld_notices_render( $html, $form ) {
	if ( ! is_string( $html ) || ! is_array( $form ) || empty( $form['id'] ) ) {
		return $html;
	}
	$now = time();
	$out = '';
	foreach ( bld_notices_all() as $n ) {
		if ( '' === trim( $n['message'] ) || ! bld_notices_live( $n, $now ) || ( $n['forms'] && ! in_array( (int) $form['id'], $n['forms'], true ) ) ) {
			continue;
		}
		$out .= sprintf(
			'<div class="bld-notices bld-notices--%1$s" role="%2$s" style="margin:0 0 1em;padding:.75em 1em;border-inline-start:4px solid %3$s;background:%4$s;color:#1d2327;">%5$s</div>',
			esc_attr( $n['style'] ),
			'warning' === $n['style'] ? 'alert' : 'status',
			[ 'info' => '#2271b1', 'warning' => '#dba617', 'success' => '#00a32a' ][ $n['style'] ],
			[ 'info' => '#f0f6fc', 'warning' => '#fcf9e8', 'success' => '#edfaef' ][ $n['style'] ],
			wpautop( wp_kses_post( $n['message'] ) )
		);
	}
	return $out . $html;
}

/** Forms > Form Notices. */
function bld_notices_menu() {
	// Gravity Forms gives administrators its capabilities through gform_full_access.
	$cap = current_user_can( 'gform_full_access' ) ? 'gform_full_access' : BLD_NOTICES_CAPABILITY;
	add_submenu_page( 'gf_edit_forms', 'Form Notices', 'Form Notices', $cap, 'bld-notices', 'bld_notices_page' );
}

/** Local "Y-m-d\TH:i" for a datetime-local input, or ''. */
function bld_notices_input_time( $ts ) {
	return $ts ? wp_date( 'Y-m-d\TH:i', $ts ) : '';
}

/** The notices screen: list plus an add/edit form. */
function bld_notices_page() {
	if ( ! GFCommon::current_user_can_any( BLD_NOTICES_CAPABILITY ) ) {
		wp_die( 'You do not have permission to manage form notices.', 403 );
	}
	// phpcs:disable WordPress.Security.NonceVerification -- display only.
	$notices = bld_notices_all();
	$edit    = isset( $_GET['edit'] ) ? ( $notices[ sanitize_key( wp_unslash( $_GET['edit'] ) ) ] ?? null ) : null;
	$done    = isset( $_GET['bld_done'] ) ? sanitize_key( wp_unslash( $_GET['bld_done'] ) ) : '';
	// phpcs:enable
	$forms = [];
	foreach ( GFAPI::get_forms( null ) as $f ) {
		$forms[ (int) $f['id'] ] = (string) $f['title'];
	}
	$now = time();
	echo '<div class="wrap"><h1>Form Notices</h1>';
	$messages = [ 'saved' => [ 'success', 'Notice saved.' ], 'deleted' => [ 'success', 'Notice deleted.' ], 'dates' => [ 'error', 'The end must be after the start. Nothing was saved.' ], 'empty' => [ 'error', 'Write a message. Nothing was saved.' ] ];
	if ( isset( $messages[ $done ] ) ) {
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $messages[ $done ][0] ), esc_html( $messages[ $done ][1] ) );
	}
	echo '<p>Messages shown above your forms between two dates, in the site time zone (' . esc_html( wp_timezone_string() ) . '). <a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">Help</a></p>';
	if ( ! $notices ) {
		echo '<p><em>No notices yet. Add one below.</em></p>';
	} else {
		echo '<table class="widefat striped"><thead><tr><th scope="col">Message</th><th scope="col">Forms</th><th scope="col">Starts</th><th scope="col">Ends</th><th scope="col">Status</th><th scope="col"><span class="screen-reader-text">Actions</span></th></tr></thead><tbody>';
		foreach ( $notices as $n ) {
			$status = bld_notices_live( $n, $now ) ? 'Showing' : ( $n['start'] && $now < $n['start'] ? 'Upcoming' : 'Ended' );
			$names  = $n['forms'] ? implode( ', ', array_map( static fn( $id ) => $forms[ $id ] ?? ( 'Form ' . $id ), $n['forms'] ) ) : 'All forms';
			$delete = wp_nonce_url( admin_url( 'admin-post.php?action=bld_notices_delete&id=' . rawurlencode( $n['id'] ) ), 'bld_notices_delete_' . $n['id'] );
			printf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td><a href="%6$s">Edit<span class="screen-reader-text"> notice: %8$s</span></a> | <a href="%7$s" class="submitdelete">Delete<span class="screen-reader-text"> notice: %8$s</span></a></td></tr>',
				esc_html( wp_trim_words( wp_strip_all_tags( $n['message'] ), 15 ) ),
				esc_html( $names ),
				esc_html( $n['start'] ? wp_date( 'Y-m-d H:i', $n['start'] ) : 'Now' ),
				esc_html( $n['end'] ? wp_date( 'Y-m-d H:i', $n['end'] ) : 'No end' ),
				esc_html( $status ),
				esc_url( add_query_arg( 'edit', $n['id'] ) . '#bld-notices-form' ),
				esc_url( $delete ),
				esc_html( wp_trim_words( wp_strip_all_tags( $n['message'] ), 5 ) )
			);
		}
		echo '</tbody></table>';
	}
	$n = $edit ?? [ 'id' => '', 'message' => '', 'forms' => [], 'start' => 0, 'end' => 0, 'style' => 'info' ];
	echo '<h2 id="bld-notices-form">' . ( $edit ? 'Edit notice' : 'Add a notice' ) . '</h2>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_notices_save' );
	echo '<input type="hidden" name="action" value="bld_notices_save" /><input type="hidden" name="id" value="' . esc_attr( $n['id'] ) . '" />';
	echo '<table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="bld-notices-message">Message</label></th><td><textarea id="bld-notices-message" name="message" rows="4" class="large-text" required>' . esc_textarea( $n['message'] ) . '</textarea><p class="description">Links and simple formatting are kept.</p></td></tr>';
	echo '<tr><th scope="row"><label for="bld-notices-forms">Forms</label></th><td><select id="bld-notices-forms" name="forms[]" multiple size="' . (int) min( 8, max( 3, count( $forms ) ) ) . '" aria-describedby="bld-notices-forms-help">';
	foreach ( $forms as $id => $title ) {
		echo '<option value="' . (int) $id . '"' . selected( in_array( $id, $n['forms'], true ), true, false ) . '>' . esc_html( $title . ' (ID ' . $id . ')' ) . '</option>';
	}
	echo '</select><p class="description" id="bld-notices-forms-help">Select none for every form.</p></td></tr>';
	echo '<tr><th scope="row"><label for="bld-notices-start">Starts</label></th><td><input type="datetime-local" id="bld-notices-start" name="start" value="' . esc_attr( bld_notices_input_time( $n['start'] ) ) . '" /></td></tr>';
	echo '<tr><th scope="row"><label for="bld-notices-end">Ends</label></th><td><input type="datetime-local" id="bld-notices-end" name="end" value="' . esc_attr( bld_notices_input_time( $n['end'] ) ) . '" /></td></tr>';
	echo '<tr><th scope="row"><label for="bld-notices-style">Look</label></th><td><select id="bld-notices-style" name="style">';
	foreach ( [ 'info' => 'Information', 'warning' => 'Warning', 'success' => 'Success' ] as $value => $label ) {
		echo '<option value="' . esc_attr( $value ) . '"' . selected( $n['style'], $value, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select></td></tr></tbody></table>';
	submit_button( $edit ? 'Save notice' : 'Add notice' );
	echo '</form></div>';
}

/** Local datetime-local value to a Unix time, 0 for empty, false for nonsense. */
function bld_notices_parse_time( $value ) {
	$value = trim( (string) $value );
	if ( '' === $value ) {
		return 0;
	}
	$dt = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $value, wp_timezone() );
	return $dt ? $dt->getTimestamp() : false;
}

/** Back to the screen with a message code. */
function bld_notices_back( $code ) {
	wp_safe_redirect( admin_url( 'admin.php?page=bld-notices&bld_done=' . $code ) );
	exit;
}

/** Adds or updates a notice. */
function bld_notices_save() {
	check_admin_referer( 'bld_notices_save' );
	if ( ! GFCommon::current_user_can_any( BLD_NOTICES_CAPABILITY ) ) {
		wp_die( 'You do not have permission to manage form notices.', 403 );
	}
	$message = isset( $_POST['message'] ) ? wp_kses_post( wp_unslash( $_POST['message'] ) ) : '';
	$start   = bld_notices_parse_time( isset( $_POST['start'] ) ? sanitize_text_field( wp_unslash( $_POST['start'] ) ) : '' );
	$end     = bld_notices_parse_time( isset( $_POST['end'] ) ? sanitize_text_field( wp_unslash( $_POST['end'] ) ) : '' );
	if ( '' === trim( wp_strip_all_tags( $message ) ) ) {
		bld_notices_back( 'empty' );
	}
	if ( false === $start || false === $end || ( $start && $end && $end <= $start ) ) {
		bld_notices_back( 'dates' );
	}
	$list = bld_notices_all();
	$id   = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
	$id   = isset( $list[ $id ] ) ? $id : strtolower( wp_generate_password( 10, false ) );
	$list[ $id ] = [
		'id'      => $id,
		'message' => $message,
		'forms'   => isset( $_POST['forms'] ) && is_array( $_POST['forms'] ) ? array_values( array_filter( array_map( 'absint', wp_unslash( $_POST['forms'] ) ) ) ) : [],
		'start'   => $start,
		'end'     => $end,
		'style'   => isset( $_POST['style'] ) && in_array( $_POST['style'], [ 'info', 'warning', 'success' ], true ) ? sanitize_key( wp_unslash( $_POST['style'] ) ) : 'info',
	];
	update_option( 'bld_notices_list', array_values( $list ), false );
	bld_notices_back( 'saved' );
}

/** Deletes a notice. */
function bld_notices_delete() {
	$id = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : '';
	check_admin_referer( 'bld_notices_delete_' . $id );
	if ( ! GFCommon::current_user_can_any( BLD_NOTICES_CAPABILITY ) ) {
		wp_die( 'You do not have permission to manage form notices.', 403 );
	}
	$list = bld_notices_all();
	unset( $list[ $id ] );
	update_option( 'bld_notices_list', array_values( $list ), false );
	bld_notices_back( 'deleted' );
}
