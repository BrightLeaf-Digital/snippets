<?php
/**
 * Email Gravity Flow Assignees When a Note Is Added
 *
 * @gravityforms
 * @gravityflow
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * When someone adds a note to an entry that is waiting in a Gravity Flow step, email the people
 * the step is waiting on, and optionally the person who sent the entry, so the conversation does
 * not sit unread on the entry.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Flow 2.9 or later.
 *
 * USAGE:
 * - In a step's settings, tick "Email new notes to this step's assignees". Tick "Also email the
 *   person who sent the entry" as well if they should hear about notes.
 *
 * FEATURES:
 * - Notes typed into the entry screen's note box and the workflow Note box (approval, user input
 *   and other steps) are sent. Notes written by plugins and the workflow itself are not.
 * - Assignees still waiting on the step get the note: users, email addresses and everyone in an
 *   assigned role. Each address gets one email, and the note's author none.
 * - Assignees get a link to the entry in their workflow inbox; email assignees get their usual
 *   signed link.
 * - A "Don't email this note" box next to the note boxes skips one note.
 *
 * NOTES:
 * - Works with Entry Admin Tools for Gravity Forms: when both email the same note, nobody gets it
 *   twice.
 * - The settings are stored on the step (bld_gf_notes_enabled, bld_gf_notes_submitter). Nothing
 *   else is stored.
 */

add_action(
	'init',
	static function () {
		if ( ! function_exists( 'gravity_flow' ) || ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gravityflow_step_settings_fields', 'bld_gf_notes_settings', 10, 2 );
		add_action( 'gform_post_note_added', 'bld_gf_notes_added', 20, 7 );
		add_action( 'admin_footer', 'bld_gf_notes_quiet_box' );
		add_action( 'gravityflow_entry_detail', 'bld_gf_notes_quiet_box' );
	}
);

/**
 * The step settings (gravityflow_step_settings_fields).
 *
 * @param mixed $settings Settings sections.
 * @param mixed $step_id  Step ID.
 * @return mixed
 */
function bld_gf_notes_settings( $settings, $step_id ) {
	if ( ! is_array( $settings ) || empty( $settings[0]['fields'] ) || ! is_array( $settings[0]['fields'] ) ) {
		return $settings;
	}
	$settings[0]['fields'][] = [
		'name'    => 'bld_gf_notes',
		'label'   => 'Note emails',
		'type'    => 'checkbox',
		'tooltip' => 'Each note typed on the entry while it waits in this step is emailed to the assignees still waiting on it.',
		'choices' => [
			[
				'label' => "Email new notes to this step's assignees",
				'name'  => 'bld_gf_notes_enabled',
			],
			[
				'label' => 'Also email the person who sent the entry (signed-in users)',
				'name'  => 'bld_gf_notes_submitter',
			],
		],
	];
	return $settings;
}

/**
 * Addresses already emailed about a note in this request, shared with other BrightLeaf note
 * emailers so nobody gets the same note twice.
 *
 * @param int      $note_id Note ID.
 * @param string[] $add     Addresses to add.
 * @return string[]
 */
function bld_gf_notes_sent( $note_id, $add = [] ) {
	$sent = (array) wp_cache_get( 'note_' . (int) $note_id, 'bld_note_mail' );
	if ( $add ) {
		$sent = array_values( array_unique( array_merge( $sent, array_map( 'strtolower', $add ) ) ) );
		wp_cache_set( 'note_' . (int) $note_id, $sent, 'bld_note_mail' );
	}
	return $sent;
}

/**
 * The text a person typed for this note, or '' when the note was not typed by a person in this
 * request.
 *
 * @param mixed $note      Note text.
 * @param mixed $note_type Note type.
 * @return string
 */
function bld_gf_notes_typed( $note, $note_type ) {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Gravity Forms or Gravity Flow checked the request before adding the note.
	if ( ! empty( $_POST['bld_note_quiet'] ) ) {
		return '';
	}
	$entry_box = isset( $_POST['new_note'] ) ? trim( wp_unslash( (string) $_POST['new_note'] ) ) : '';
	$flow_box  = isset( $_POST['gravityflow_note'] ) ? trim( wp_unslash( (string) $_POST['gravityflow_note'] ) ) : '';
	// phpcs:enable
	if ( 'user' === $note_type && '' !== $entry_box && trim( (string) $note ) === $entry_box ) {
		return $entry_box;
	}
	if ( 'gravityflow' === $note_type && '' !== $flow_box && str_contains( (string) $note, $flow_box ) ) {
		return $flow_box;
	}
	return '';
}

/**
 * Who the step is still waiting on: address => assignee (or null for role members).
 *
 * @param Gravity_Flow_Step $step Step.
 * @return array
 */
function bld_gf_notes_assignees( $step ) {
	$out = [];
	foreach ( (array) $step->get_assignees() as $assignee ) {
		if ( ! is_object( $assignee ) || ( method_exists( $assignee, 'get_status' ) && 'pending' !== $assignee->get_status() ) ) {
			continue;
		}
		$type = $assignee->get_type();
		if ( 'user_id' === $type ) {
			$user = get_userdata( (int) $assignee->get_id() );
			if ( $user ) {
				$out[ strtolower( $user->user_email ) ] = $assignee;
			}
		} elseif ( 'email' === $type && is_email( (string) $assignee->get_id() ) ) {
			$out[ strtolower( (string) $assignee->get_id() ) ] = $assignee;
		} elseif ( 'role' === $type ) {
			foreach ( get_users(
                [
					'role'   => (string) $assignee->get_id(),
					'fields' => [ 'user_email' ],
				]
                ) as $member ) {
				$out[ strtolower( $member->user_email ) ] = $out[ strtolower( $member->user_email ) ] ?? null;
			}
		}
	}
	return $out;
}

/**
 * Emails a typed note to the step's waiting assignees (gform_post_note_added 20).
 *
 * @param mixed $note_id   Note ID.
 * @param mixed $entry_id  Entry ID.
 * @param mixed $user_id   Author.
 * @param mixed $user_name Author name.
 * @param mixed $note      Note text.
 * @param mixed $note_type Note type.
 * @param mixed $sub_type  Sub type.
 * @return void
 */
function bld_gf_notes_added( $note_id, $entry_id, $user_id, $user_name, $note, $note_type = 'user', $sub_type = null ) {
	$typed = bld_gf_notes_typed( $note, $note_type );
	if ( '' === $typed ) {
		return;
	}
	$entry = GFAPI::get_entry( (int) $entry_id );
	$form  = is_wp_error( $entry ) ? null : GFAPI::get_form( (int) $entry['form_id'] );
	$step  = $form ? gravity_flow()->get_current_step( $form, $entry ) : false;
	if ( ! $step instanceof Gravity_Flow_Step || empty( $step->bld_gf_notes_enabled ) ) {
		return;
	}
	$recipients = bld_gf_notes_assignees( $step );
	if ( ! empty( $step->bld_gf_notes_submitter ) && ! empty( $entry['created_by'] ) ) {
		$creator = get_userdata( (int) $entry['created_by'] );
		if ( $creator && ! isset( $recipients[ strtolower( $creator->user_email ) ] ) ) {
			$recipients[ strtolower( $creator->user_email ) ] = false;
		}
	}
	// The author: a signed-in user, or an email assignee using their signed link.
	$author_user = $user_id ? get_userdata( (int) $user_id ) : false;
	$key         = (string) gravity_flow()->get_current_user_assignee_key();
	$author      = [];
	$name        = 'Someone';
	if ( $author_user ) {
		$author[] = strtolower( $author_user->user_email );
		$name     = $author_user->display_name;
	}
	if ( str_starts_with( $key, 'email|' ) ) {
		$author[] = strtolower( substr( $key, 6 ) );
		$name     = $author_user ? $name : substr( $key, 6 );
	} elseif ( is_user_logged_in() ) {
		$author[] = strtolower( wp_get_current_user()->user_email );
		$name     = $author_user ? $name : wp_get_current_user()->display_name;
	}
	foreach ( array_merge( $author, bld_gf_notes_sent( (int) $note_id ) ) as $skip ) {
		unset( $recipients[ $skip ] );
	}
	if ( ! $recipients ) {
		return;
	}
	bld_gf_notes_sent( (int) $note_id, array_keys( $recipients ) );
	$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$subject = sprintf( '[%s] New note on %s entry %d', $site, wp_strip_all_tags( (string) $form['title'] ), (int) $entry_id );
	foreach ( $recipients as $address => $assignee ) {
		$body = sprintf( "%s added a note to entry %d of %s, waiting in \"%s\":\n\n%s", $name, (int) $entry_id, wp_strip_all_tags( (string) $form['title'] ), $step->get_name(), $typed );
		if ( false !== $assignee && class_exists( 'Gravity_Flow_Common' ) ) {
			$page  = method_exists( gravity_flow(), 'get_app_setting' ) ? gravity_flow()->get_app_setting( 'inbox_page' ) : null;
			$url   = Gravity_Flow_Common::get_workflow_url(
				[
					'page' => 'gravityflow-inbox',
					'view' => 'entry',
					'id'   => (int) $form['id'],
					'lid'  => (int) $entry_id,
				],
				$page ? $page : null,
				$assignee ? $assignee : null
			);
			$body .= "\n\nOpen the entry: " . $url;
		}
		wp_mail( $address, $subject, $body );
	}
}

/** The "Don't email this note" box next to the entry and workflow note boxes (admin_footer, gravityflow_entry_detail). */
function bld_gf_notes_quiet_box() {
	static $done = false;
	// phpcs:ignore WordPress.Security.NonceVerification -- reading which screen this is.
	if ( $done || ( 'admin_footer' === current_action() && ( 'gf_entries' !== ( $_GET['page'] ?? '' ) || 'entry' !== ( $_GET['view'] ?? '' ) ) ) ) {
		return;
	}
	$done = true;
	?>
	<script>
	document.addEventListener('DOMContentLoaded', function () {
		const note = document.querySelector('textarea[name="new_note"], textarea[name="gravityflow_note"]');
		if (!note || document.getElementById('bld-note-quiet')) {
			return;
		}
		const label = document.createElement('label');
		label.style.display = 'block';
		label.style.margin = '6px 0';
		label.innerHTML = '<input type="checkbox" id="bld-note-quiet" name="bld_note_quiet" value="1"> Don\'t email this note';
		note.insertAdjacentElement('afterend', label);
	});
	</script>
	<?php
}
