<?php
/**
 * Recipient Groups for Mass Email Notifications
 *
 * @gravityforms
 * @gravityops
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_go_groups_settings
 *
 * GOAL:
 * Send a Mass Email Notifications email to a named group of people (the board, volunteers, the
 * office) without building a sign-up form for them first. Each group becomes a small form that
 * holds one entry per address, kept in step with the group, and a Mass Email feed picks that form
 * as its audience.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Mass Email Notifications for Gravity Forms (GravityOps).
 *
 * CONFIGURATION:
 * - `BLD_GO_GROUPS_CAPABILITY`: who can open Forms > Recipient Groups. Default
 *   `gravityforms_edit_forms`.
 *
 * Installed through GravityOps Code Snippet Manager, the capability is a settings field and
 * survives snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Forms > Recipient Groups: one group per line, `Name: address, address`, then "Save and sync".
 * - In a Mass Email feed, choose the form "Recipient group: Name" as the form to send to and its
 *   Email field as Email To.
 *
 * FEATURES:
 * - Each address is one entry, written in lower case and only once. Addresses added to a group
 *   are added to its form; addresses taken out are moved to the trash, so Mass Email no longer
 *   sends to them.
 * - Mass Email's own options still apply: unique addresses only, unsubscribes, merge tags and
 *   conditional logic.
 * - A group that is removed has its entries and its form moved to the trash. If the group comes
 *   back, the same form is restored, so feeds that picked it keep working.
 * - The group forms take no submissions: they need a login, show a short note instead of the
 *   form, and refuse anything sent to them. Only this snippet adds their entries.
 *
 * NOTES:
 * - Mass Email lists only active forms, so the group forms stay active and are closed to
 *   submissions as above.
 * - Group forms are marked with the form setting bldGoGroup. The list of groups and which form
 *   belongs to which group are one option. Deleting the
 *   snippet removes the option and deletes the group forms with their entries; a Mass Email feed
 *   that sent to one then has no form to send to. Deactivating the snippet stops the syncing and
 *   leaves the forms as they are.
 */

// === BEGIN CONFIG ===
/**
 * Who can open the screen.
 *
 * @config string Capability needed to open Forms > Recipient Groups
 */
const BLD_GO_GROUPS_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else.
if ( isset( $snippet_id, $reason ) && class_exists( 'GFAPI' ) && class_exists( 'GFFormsModel' ) ) {
	foreach ( GFFormsModel::get_form_ids( null, null ) as $bld_go_groups_form_id ) {
		$bld_go_groups_form = GFAPI::get_form( (int) $bld_go_groups_form_id );
		if ( is_array( $bld_go_groups_form ) && ! empty( $bld_go_groups_form['bldGoGroup'] ) ) {
			GFAPI::delete_form( (int) $bld_go_groups_form_id );
		}
	}
}
// END GOCSM DELETE

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_action( 'admin_menu', 'bld_go_groups_menu', 20 );
		add_action( 'admin_post_bld_go_groups_save', 'bld_go_groups_save' );
		add_filter( 'gform_get_form_filter', 'bld_go_groups_hide_form', 20, 2 );
		add_filter( 'gform_validation', 'bld_go_groups_refuse', 5, 1 );
	}
);

/**
 * The stored settings: the snippet's own groups and which form holds each group.
 *
 * @return array{groups: array, forms: array, synced: int}
 */
function bld_go_groups_settings() {
	wp_cache_delete( 'bld_go_groups_settings', 'options' );
	$raw = get_option( 'bld_go_groups_settings', [] );
	$raw = is_array( $raw ) ? $raw : [];
	return [
		'groups' => is_array( $raw['groups'] ?? null ) ? $raw['groups'] : [],
		'forms'  => is_array( $raw['forms'] ?? null ) ? array_map( 'absint', $raw['forms'] ) : [],
		'synced' => (int) ( $raw['synced'] ?? 0 ),
	];
}

/**
 * Valid, distinct, lower-case addresses.
 *
 * @param mixed $emails Addresses.
 * @return string[]
 */
function bld_go_groups_clean( $emails ) {
	$out = [];
	foreach ( (array) $emails as $email ) {
		$email = strtolower( trim( sanitize_email( (string) $email ) ) );
		if ( '' !== $email && is_email( $email ) ) {
			$out[ $email ] = $email;
		}
	}
	return array_values( $out );
}

/**
 * The groups to keep in sync: slug => [name, emails].
 *
 * @return array<string, array{name: string, emails: string[]}>
 */
function bld_go_groups_list() {
	$groups = [];
	foreach ( bld_go_groups_settings()['groups'] as $slug => $group ) {
		$slug = sanitize_key( (string) $slug );
		$name = sanitize_text_field( (string) ( $group['name'] ?? $slug ) );
		if ( '' !== $slug ) {
			$groups[ $slug ] = [
				'name'   => '' !== $name ? $name : $slug,
				'emails' => bld_go_groups_clean( $group['emails'] ?? [] ),
			];
		}
	}
	return $groups;
}

/**
 * The form for one group: found, restored from the trash, or created.
 *
 * @param string $slug    Group slug.
 * @param string $name    Group name.
 * @param int    $form_id Form ID on record, or 0.
 * @return int Form ID, or 0 when it could not be created.
 */
function bld_go_groups_form( $slug, $name, $form_id ) {
	$title = 'Recipient group: ' . $name;
	$form  = $form_id ? GFAPI::get_form( $form_id ) : false;
	if ( is_array( $form ) && $slug === (string) rgar( $form, 'bldGoGroup' ) ) {
		$info = GFFormsModel::get_form( $form_id, true );
		if ( $info && ! empty( $info->is_trash ) ) {
			GFFormsModel::restore_form( $form_id );
		}
		if ( $info && empty( $info->is_active ) ) {
			GFFormsModel::update_form_active( $form_id, true ); // Mass Email lists only active forms.
		}
		if ( $title !== (string) $form['title'] ) {
			$form['title'] = $title;
			GFAPI::update_form( $form );
		}
		return $form_id;
	}
	$new = GFAPI::add_form(
		[
			'title'               => $title,
			'description'         => 'Kept in step with the recipient group "' . $name . '" by the Recipient Groups snippet. Choose it as the audience of a Mass Email feed. Edits here are overwritten.',
			'labelPlacement'      => 'top_label',
			'bldGoGroup'          => $slug,
			'requireLogin'        => true,
			'requireLoginMessage' => 'This form holds a recipient group and takes no submissions.',
			'notifications'       => [],
			'fields'              => [
				[
					'id'         => 1,
					'type'       => 'email',
					'label'      => 'Email',
					'isRequired' => true,
				],
			],
		]
	);
	if ( is_wp_error( $new ) ) {
		error_log( 'Recipient Groups: could not create the form for group "' . $slug . '": ' . $new->get_error_message() );
		return 0;
	}
	return (int) $new;
}

/**
 * The active entries of a group form: address => entry IDs.
 *
 * @param int $form_id Form ID.
 * @return array<string, int[]>
 */
function bld_go_groups_entries( $form_id ) {
	$by     = [];
	$offset = 0;
	do {
		$total = 0;
		$page  = GFAPI::get_entries(
            $form_id,
            [ 'status' => 'active' ],
            [
				'key'       => 'id',
				'direction' => 'ASC',
			],
			[
				'offset'    => $offset,
				'page_size' => 200,
			],
			$total
            );
		if ( is_wp_error( $page ) ) {
			break;
		}
		foreach ( $page as $entry ) {
			$by[ strtolower( trim( (string) rgar( $entry, '1' ) ) ) ][] = (int) $entry['id'];
		}
		$offset += 200;
	} while ( $offset < $total );
	return $by;
}

/**
 * Brings every group form in step with its group.
 *
 * @return array{added: int, removed: int, groups: int}|WP_Error
 */
function bld_go_groups_sync() {
	global $wpdb;
	$lock = 'bld_go_groups_sync_' . get_current_blog_id();
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
		return new WP_Error( 'bld_go_groups_busy', 'Another sync is running. Try again in a moment.' );
	}
	try {
		$set    = bld_go_groups_settings(); // Read again now that the lock is held.
		$groups = bld_go_groups_list();
		$sum    = [
			'added'   => 0,
			'removed' => 0,
			'groups'  => count( $groups ),
		];
		foreach ( $groups as $slug => $group ) {
			$form_id = bld_go_groups_form( $slug, $group['name'], (int) ( $set['forms'][ $slug ] ?? 0 ) );
			if ( ! $form_id ) {
				continue;
			}
			$set['forms'][ $slug ] = $form_id;
			$have                  = bld_go_groups_entries( $form_id );
			foreach ( $group['emails'] as $email ) {
				if ( empty( $have[ $email ] ) ) {
					$id = GFAPI::add_entry(
                        [
							'form_id' => $form_id,
							'1'       => $email,
						]
                        );
					if ( is_wp_error( $id ) ) {
						error_log( 'Recipient Groups: could not add ' . $email . ' to group "' . $slug . '": ' . $id->get_error_message() );
					} else {
						++$sum['added'];
					}
				}
			}
			foreach ( $have as $email => $ids ) {
				$keep = in_array( (string) $email, $group['emails'], true ) ? 1 : 0; // One entry per address in the group.
				foreach ( array_slice( $ids, $keep ) as $entry_id ) {
					GFAPI::update_entry_property( $entry_id, 'status', 'trash' );
					++$sum['removed'];
				}
			}
		}
		foreach ( $set['forms'] as $slug => $form_id ) {
			if ( isset( $groups[ $slug ] ) || ! $form_id ) {
				continue;
			}
			$form = GFAPI::get_form( $form_id );
			if ( ! is_array( $form ) || (string) $slug !== (string) rgar( $form, 'bldGoGroup' ) ) {
				unset( $set['forms'][ $slug ] );
				continue;
			}
			foreach ( bld_go_groups_entries( $form_id ) as $ids ) {
				foreach ( $ids as $entry_id ) {
					GFAPI::update_entry_property( $entry_id, 'status', 'trash' );
					++$sum['removed'];
				}
			}
			GFFormsModel::trash_form( $form_id );
		}
		$set['synced'] = time();
		update_option( 'bld_go_groups_settings', $set, false );
		return $sum;
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

/**
 * Whether a form is a group form.
 *
 * @param mixed $form Form.
 * @return bool
 */
function bld_go_groups_is_group( $form ) {
	return is_array( $form ) && ! empty( $form['bldGoGroup'] );
}

/**
 * Shows a note instead of a group form on the site (gform_get_form_filter).
 *
 * @param mixed $html Form markup.
 * @param mixed $form Form.
 * @return mixed
 */
function bld_go_groups_hide_form( $html, $form ) {
	if ( ! bld_go_groups_is_group( $form ) || ( is_admin() && ! wp_doing_ajax() ) ) {
		return $html;
	}
	return '<p class="bld-go-groups-note">This form holds a recipient group and takes no submissions.</p>';
}

/**
 * Refuses anything sent to a group form (gform_validation 5).
 *
 * @param mixed $result Validation result.
 * @return mixed
 */
function bld_go_groups_refuse( $result ) {
	if ( ! is_array( $result ) || ! bld_go_groups_is_group( $result['form'] ?? null ) ) {
		return $result;
	}
	$result['is_valid'] = false;
	foreach ( $result['form']['fields'] as $field ) {
		if ( 1 === (int) $field->id ) {
			$field->failed_validation  = true;
			$field->validation_message = 'This form holds a recipient group and takes no submissions.';
		}
	}
	return $result;
}

/**
 * Adds Forms > Recipient Groups (admin_menu 20).
 *
 * @return void
 */
function bld_go_groups_menu() {
	// Gravity Forms gives administrators its capabilities through gform_full_access.
	$cap = current_user_can( 'gform_full_access' ) ? 'gform_full_access' : BLD_GO_GROUPS_CAPABILITY;
	add_submenu_page( 'gf_edit_forms', 'Recipient Groups', 'Recipient Groups', $cap, 'bld-go-groups', 'bld_go_groups_page' );
}

/**
 * Whether the current user may manage the groups.
 *
 * @return bool
 */
function bld_go_groups_can() {
	return GFCommon::current_user_can_any( BLD_GO_GROUPS_CAPABILITY );
}

/**
 * The screen.
 *
 * @return void
 */
function bld_go_groups_page() {
	if ( ! bld_go_groups_can() ) {
		wp_die( 'You are not allowed to manage recipient groups.', '', [ 'response' => 403 ] );
	}
	$set    = bld_go_groups_settings();
	$groups = bld_go_groups_list();
	$msg    = sanitize_text_field( wp_unslash( (string) rgget( 'bld_go_groups_msg' ) ) );
	echo '<div class="wrap"><h1>Recipient Groups</h1>';
	if ( '' !== $msg ) {
		$error = str_starts_with( $msg, 'Error' );
		echo '<div class="notice ' . ( $error ? 'notice-error' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
	}
	echo '<p>Each group is a form with one entry per address. In a Mass Email feed, choose the group\'s form as the form to send to and its Email field as Email To. <a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">Help</a></p>';
	echo '<p>' . ( $set['synced'] ? 'Last synced ' . esc_html( wp_date( 'j M Y, H:i', $set['synced'] ) ) . '.' : 'Not synced yet.' ) . '</p>';
	if ( $groups ) {
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Group</th><th>Addresses</th><th>Form</th></tr></thead><tbody>';
		foreach ( $groups as $slug => $group ) {
			$form_id = (int) ( $set['forms'][ $slug ] ?? 0 );
			$form    = $form_id ? '<a href="' . esc_url( admin_url( 'admin.php?page=gf_entries&id=' . $form_id ) ) . '">Recipient group: ' . esc_html( $group['name'] ) . ' (ID ' . $form_id . ')</a>' : 'Not created yet; sync to create it';
			echo '<tr><td>' . esc_html( $group['name'] ) . '</td><td>' . count( $group['emails'] ) . '</td><td>' . wp_kses_post( $form ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="max-width:900px">';
	wp_nonce_field( 'bld_go_groups_save' );
	echo '<input type="hidden" name="action" value="bld_go_groups_save">';
	$lines = [];
	foreach ( $set['groups'] as $group ) {
		$lines[] = (string) ( $group['name'] ?? '' ) . ': ' . implode( ', ', (array) ( $group['emails'] ?? [] ) );
	}
	echo '<p><label for="bld_go_groups_text">One group per line: <code>Name: address, address</code></label></p>';
	echo '<textarea id="bld_go_groups_text" name="groups" rows="10" class="large-text code">' . esc_textarea( implode( "\n", $lines ) ) . '</textarea>';
	submit_button( 'Save and sync' );
	echo '</form></div>';
}

/**
 * Back to the screen with a message.
 *
 * @param string $msg Message.
 * @return void
 */
function bld_go_groups_back( $msg ) {
	wp_safe_redirect( add_query_arg( 'bld_go_groups_msg', rawurlencode( $msg ), admin_url( 'admin.php?page=bld-go-groups' ) ) );
	exit;
}

/**
 * The result of a sync, in words.
 *
 * @param mixed $result Sync result.
 * @return string
 */
function bld_go_groups_summary( $result ) {
	if ( is_wp_error( $result ) ) {
		return 'Error: ' . $result->get_error_message();
	}
	return sprintf( 'Synced %d group(s): %d address(es) added, %d removed.', $result['groups'], $result['added'], $result['removed'] );
}

/**
 * Saves the snippet's own groups and syncs (admin-post bld_go_groups_save).
 *
 * @return void
 */
function bld_go_groups_save() {
	if ( ! bld_go_groups_can() ) {
		wp_die( 'You are not allowed to manage recipient groups.', '', [ 'response' => 403 ] );
	}
	check_admin_referer( 'bld_go_groups_save' );
	$set           = bld_go_groups_settings();
	$set['groups'] = [];
	foreach ( preg_split( '/\R/', (string) wp_unslash( $_POST['groups'] ?? '' ) ) as $line ) {
		$parts  = explode( ':', $line, 2 );
		$name   = sanitize_text_field( $parts[0] );
		$slug   = sanitize_key( str_replace( ' ', '_', $name ) );
		$emails = bld_go_groups_clean( preg_split( '/[\s,;]+/', (string) ( $parts[1] ?? '' ) ) );
		if ( '' !== $slug && $emails ) {
			$set['groups'][ $slug ] = [
				'name'   => $name,
				'emails' => $emails,
			];
		}
	}
	update_option( 'bld_go_groups_settings', $set, false );
	bld_go_groups_back( bld_go_groups_summary( bld_go_groups_sync() ) );
}
