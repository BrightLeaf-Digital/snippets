<?php
/**
 * Populate Dropdowns with Asana Projects Sections or Users
 *
 * @gravityforms
 * @gravityops
 * @install GravityOps Code Snippet Manager
 * @cleanup-transient bld_go_asanapop_cache
 *
 * GOAL:
 * Let a form pick an Asana project, a section of a project, or a person, from live Asana data,
 * through the Asana connection you already set up in Integrate Asana with Gravity Forms.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Integrate Asana with Gravity Forms 1.11 or later, connected to Asana.
 *
 * CONFIGURATION:
 * - `BLD_GO_ASANAPOP_FIELDS`: fields keyed "form ID.field ID", each mapped to what it lists:
 *   `projects`, `users`, or `sections:` plus a project GID. Example:
 *   `[ '4.2' => 'projects', '4.3' => 'users', '4.5' => 'sections:1204021515817271' ]`.
 * - `BLD_GO_ASANAPOP_WORKSPACE`: the workspace GID to list from. Empty uses the connected
 *   account's first workspace.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Add a Drop Down, Radio Buttons or Multi Select field and list it in the config. Its choices
 *   become the Asana names, and the saved value is the Asana GID, ready to map in an Asana feed.
 *
 * FEATURES:
 * - Lists are kept for 10 minutes, so a busy form does not call Asana on every visit.
 * - A submitted value is checked against the list. If Asana cannot be reached, the form asks the
 *   visitor to try again instead of saving a value nobody checked.
 *
 * NOTES:
 * - Uses the plugin's own Asana connection and asks Asana directly, not through the plugin's
 *   week-long cache. Nothing is stored except the 10-minute list cache, which is removed when
 *   the snippet is deleted.
 * - Names of projects and people in your Asana workspace are shown to anyone who can see the
 *   form. Put the form behind a login if they are private.
 */

// === BEGIN CONFIG ===
/**
 * Fields and what each lists.
 *
 * @config array Fields keyed "form ID.field ID" mapped to projects, users or sections:PROJECT_GID
 */
const BLD_GO_ASANAPOP_FIELDS = [];

/**
 * Workspace GID.
 *
 * @config string Asana workspace GID; empty uses the first workspace of the connected account
 */
const BLD_GO_ASANAPOP_WORKSPACE = '';
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) || ! BLD_GO_ASANAPOP_FIELDS ) {
			return;
		}
		foreach ( [ 'gform_pre_render', 'gform_pre_validation', 'gform_pre_submission_filter', 'gform_admin_pre_render' ] as $hook ) {
			add_filter( $hook, 'bld_go_asanapop_populate', 20, 1 );
		}
		add_filter( 'gform_field_validation', 'bld_go_asanapop_validate', 20, 4 );
	}
);

/** What a field lists, or ''. */
function bld_go_asanapop_kind( $form_id, $field ) {
	$kind = (string) ( ( (array) BLD_GO_ASANAPOP_FIELDS )[ absint( $form_id ) . '.' . absint( is_object( $field ) ? $field->id : 0 ) ] ?? '' );
	return ( 'projects' === $kind || 'users' === $kind || preg_match( '/^sections:\d+$/', $kind ) ) ? $kind : '';
}

/**
 * The [ label, value ] list for a kind, from the 10-minute cache or from Asana.
 *
 * @param string $kind projects, users or sections:GID.
 * @return array[]|null Null when Asana could not be reached.
 */
function bld_go_asanapop_list( $kind ) {
	static $memo = [];
	if ( array_key_exists( $kind, $memo ) ) {
		return $memo[ $kind ];
	}
	$cache = get_transient( 'bld_go_asanapop_cache' );
	$cache = is_array( $cache ) ? $cache : [];
	if ( isset( $cache[ $kind ]['at'], $cache[ $kind ]['rows'] ) && time() - (int) $cache[ $kind ]['at'] < 10 * MINUTE_IN_SECONDS ) {
		$memo[ $kind ] = $cache[ $kind ]['rows'];
		return $memo[ $kind ];
	}
	$rows = bld_go_asanapop_fetch( $kind );
	if ( null !== $rows ) {
		$cache[ $kind ] = [ 'at' => time(), 'rows' => $rows ];
		// Only the configured lists are kept, so the cache cannot grow past them.
		$cache = array_intersect_key( $cache, array_flip( array_map( 'strval', array_values( (array) BLD_GO_ASANAPOP_FIELDS ) ) ) );
		set_transient( 'bld_go_asanapop_cache', $cache, 10 * MINUTE_IN_SECONDS );
	}
	$memo[ $kind ] = $rows;
	return $rows;
}

/** Fetches a list with the Asana client of Integrate Asana with Gravity Forms; null on any failure. */
function bld_go_asanapop_fetch( $kind ) {
	$addon = function_exists( 'integrate_asana_with_gravity_forms' ) ? integrate_asana_with_gravity_forms() : null;
	if ( ! $addon || ! method_exists( $addon, 'create_asana_client' ) ) {
		error_log( 'BLD Asana dropdowns: Integrate Asana with Gravity Forms 1.11+ is not active, so the lists stay empty.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		return null;
	}
	try {
		$client = $addon->create_asana_client();
		if ( ! is_object( $client ) ) {
			return null;
		}
		$workspace = (string) BLD_GO_ASANAPOP_WORKSPACE;
		if ( '' === $workspace && in_array( $kind, [ 'projects', 'users' ], true ) ) {
			$me        = $client->users()->getUser( 'me', [ 'opt_fields' => 'workspaces' ] );
			$workspace = (string) ( $me['workspaces'][0]['gid'] ?? '' );
		}
		// One page per call. 2 asks the client for the whole reply, which carries next_page.
		$page = static function ( $options ) use ( $client, $kind, $workspace ) {
			if ( 'projects' === $kind ) {
				return $client->projects()->getProjectsForWorkspace( $workspace, $options, 2 );
			}
			if ( 'users' === $kind ) {
				return $client->users()->getUsersForWorkspace( $workspace, $options, 2 );
			}
			return $client->sections()->getSectionsForProject( substr( $kind, 9 ), $options, 2 );
		};
		$items  = [];
		$offset = '';
		// At most 50 pages of 100, so a huge workspace cannot hold the request.
		for ( $n = 0; $n < 50; $n++ ) {
			$options  = [ 'opt_fields' => 'name', 'limit' => 100 ] + ( '' === $offset ? [] : [ 'offset' => $offset ] );
			$response = (array) $page( $options );
			$items    = array_merge( $items, (array) ( $response['data'] ?? [] ) );
			$offset   = (string) ( $response['next_page']['offset'] ?? '' );
			if ( '' === $offset ) {
				break;
			}
		}
		if ( '' !== $offset ) {
			error_log( 'BLD Asana dropdowns: ' . $kind . ' has more than 5000 items; only the first 5000 are listed.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	} catch ( \Throwable $e ) {
		error_log( 'BLD Asana dropdowns: could not load ' . $kind . ' from Asana: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		return null;
	}
	$rows = [];
	foreach ( (array) $items as $item ) {
		$label = trim( wp_strip_all_tags( (string) ( $item['name'] ?? '' ) ) );
		$value = preg_replace( '/[^0-9]/', '', (string) ( $item['gid'] ?? '' ) );
		if ( '' !== $label && '' !== $value ) {
			$rows[] = [ 'text' => $label, 'value' => $value ];
		}
	}
	usort( $rows, static fn( $a, $b ) => strnatcasecmp( $a['text'], $b['text'] ) );
	return $rows;
}

/**
 * Fills the configured fields.
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_go_asanapop_populate( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return $form;
	}
	foreach ( $form['fields'] as $field ) {
		$kind = bld_go_asanapop_kind( rgar( $form, 'id' ), $field );
		if ( '' === $kind || ! in_array( $field->get_input_type(), [ 'select', 'radio', 'multiselect' ], true ) ) {
			continue;
		}
		$rows = bld_go_asanapop_list( $kind );
		$list = [];
		foreach ( (array) $rows as $row ) {
			$list[] = $row + [ 'isSelected' => false, 'price' => '' ];
		}
		$field->choices = $list;
		if ( null === $rows && 'select' === $field->get_input_type() ) {
			$field->placeholder = 'Could not load the list from Asana. Please try again later.';
		}
	}
	return $form;
}

/**
 * Refuses values that are not in the Asana list, and everything when the list could not load.
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_go_asanapop_validate( $result, $value, $form, $field ) {
	$kind = bld_go_asanapop_kind( rgar( (array) $form, 'id' ), $field );
	if ( ! is_array( $result ) || '' === $kind || empty( $result['is_valid'] ) ) {
		return $result;
	}
	$values = is_array( $value ) ? $value : ( 'multiselect' === $field->get_input_type() ? ( json_decode( (string) $value, true ) ?: explode( ',', (string) $value ) ) : [ $value ] );
	$values = array_filter( array_map( 'strval', (array) $values ), 'strlen' );
	if ( ! $values ) {
		return $result;
	}
	$rows = bld_go_asanapop_list( $kind );
	if ( null === $rows ) {
		$result['is_valid'] = false;
		$result['message']  = 'We could not check this choice with Asana just now. Please try again in a minute.';
		return $result;
	}
	if ( array_diff( $values, wp_list_pluck( $rows, 'value' ) ) ) {
		$result['is_valid'] = false;
		$result['message']  = 'Please choose one of the listed options.';
	}
	return $result;
}
