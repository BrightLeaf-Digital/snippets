<?php
/**
 * Run Feeds After an Entry Is Edited in GravityView
 *
 * @gravityforms
 * @gravityview
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Send an entry to Mailchimp, a CRM, Asana, a webhook or any other feed again after someone
 * changes it in GravityView Edit Entry, GravityView Inline Edit or the Gravity Forms entry screen,
 * with a switch on each feed so nothing is sent twice.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - GravityView 2.0 or later for Edit Entry; GravityView Inline Edit for inline changes.
 *
 * USAGE:
 * - Open a feed (Form Settings > the add-on > the feed). Under "Run again after an edit", tick
 *   where an edit should send the entry again: GravityView Edit Entry, GravityView Inline Edit,
 *   or the Gravity Forms entry screen.
 * - Edit an entry there: each ticked feed runs once with the saved values, if its condition is
 *   met, and the entry gets a note.
 *
 * FEATURES:
 * - Respects the feed's on/off switch and its conditional logic (GravityView's own "run feeds"
 *   View setting does not check conditions).
 * - A feed the View already ran for this edit is not run again.
 * - Payment feeds, User Registration feeds and Gravity Flow are never offered or run: payments
 *   must not be taken twice, and GravityView handles user updates itself.
 * - A feed that fails or throws an error adds a note; the edit itself is saved either way.
 *
 * NOTES:
 * - Inline Edit saves one field at a time, so a feed ticked for it runs after each change.
 * - Feeds run during the edit request, the way GravityView runs them, not in the background.
 */

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gform_addon_feed_settings_fields', 'bld_gvfeeds_settings', 20, 2 );
		add_action( 'gform_post_process_feed', 'bld_gvfeeds_seen', 10, 2 );
		add_action( 'gravityview/edit_entry/after_update', 'bld_gvfeeds_after_gv_edit', 20, 2 );
		add_filter( 'gravityview-inline-edit/entry-updated', 'bld_gvfeeds_after_inline_edit', 20, 3 );
		add_action( 'gform_after_update_entry', 'bld_gvfeeds_after_admin_edit', 20, 2 );
	}
);

/**
 * Whether an add-on's feeds may run again after an edit.
 *
 * @param mixed $addon Add-on.
 * @return bool
 */
function bld_gvfeeds_allowed( $addon ) {
	return $addon instanceof GFFeedAddOn && ! $addon instanceof GFPaymentAddOn && ! in_array( $addon->get_slug(), [ 'gravityformsuserregistration', 'gravityflow' ], true );
}

/** Where an edit can come from: feed setting name => label. */
function bld_gvfeeds_sources() {
	return [
		'bldRunOnEditGv'     => 'GravityView Edit Entry',
		'bldRunOnEditInline' => 'GravityView Inline Edit (after each change)',
		'bldRunOnEditAdmin'  => 'The Gravity Forms entry screen',
	];
}

/**
 * Adds "Run again after an edit" to each allowed feed (gform_addon_feed_settings_fields).
 *
 * @param mixed $fields Feed settings sections.
 * @param mixed $addon  Add-on.
 * @return mixed
 */
function bld_gvfeeds_settings( $fields, $addon ) {
	if ( ! is_array( $fields ) || ! bld_gvfeeds_allowed( $addon ) ) {
		return $fields;
	}
	$choices = [];
	foreach ( bld_gvfeeds_sources() as $name => $label ) {
		$choices[] = [
			'label' => $label,
			'name'  => $name,
		];
	}
	$fields[] = [
		'title'  => 'Run again after an edit',
		'fields' => [
			[
				'name'    => 'bldRunOnEdit',
				'type'    => 'checkbox',
				'label'   => 'Send the entry again when it is edited in',
				'choices' => $choices,
			],
		],
	];
	return $fields;
}

/** Feeds already run in this request: "entry:feed" => true. */
function &bld_gvfeeds_ran() {
	static $ran = [];
	return $ran;
}

/**
 * Remembers feeds run in this request, including those GravityView runs itself
 * (gform_post_process_feed).
 *
 * @param mixed $feed  Feed.
 * @param mixed $entry Entry.
 * @return void
 */
function bld_gvfeeds_seen( $feed, $entry ) {
	$ran = &bld_gvfeeds_ran();
	if ( is_array( $feed ) && is_array( $entry ) ) {
		$ran[ (int) rgar( $entry, 'id' ) . ':' . (int) rgar( $feed, 'id' ) ] = true;
	}
}

/**
 * Runs the feeds ticked for an edit source, once each.
 *
 * @param int    $entry_id Entry ID.
 * @param string $source   Feed setting name of the source.
 * @param string $where    Words for the note.
 * @return int Feeds run.
 */
function bld_gvfeeds_run( $entry_id, $source, $where ) {
	$entry = GFAPI::get_entry( (int) $entry_id );
	if ( ! is_array( $entry ) ) {
		return 0;
	}
	$form   = GFAPI::get_form( (int) $entry['form_id'] );
	$feeds  = GFAPI::get_feeds( null, (int) $entry['form_id'] );
	$addons = [];
	foreach ( GFAddOn::get_registered_addons() as $class ) {
		if ( is_subclass_of( $class, 'GFFeedAddOn' ) && method_exists( $class, 'get_instance' ) ) {
			$addon                        = call_user_func( [ $class, 'get_instance' ] );
			$addons[ $addon->get_slug() ] = $addon;
		}
	}
	$ran   = &bld_gvfeeds_ran();
	$count = 0;
	foreach ( is_array( $feeds ) ? $feeds : [] as $feed ) {
		$addon = $addons[ (string) $feed['addon_slug'] ] ?? null;
		$key   = (int) $entry['id'] . ':' . (int) $feed['id'];
		if ( ! $addon || ! bld_gvfeeds_allowed( $addon ) || empty( $feed['is_active'] ) || empty( $feed['meta'][ $source ] ) || isset( $ran[ $key ] ) || ! $addon->is_feed_condition_met( $feed, $form, $entry ) ) {
			continue;
		}
		$ran[ $key ] = true;
		$name        = (string) ( $feed['meta']['feedName'] ?? $feed['meta']['feed_name'] ?? '#' . $feed['id'] );
		try {
			$result = $addon->process_feed( $feed, $entry, $form );
			$note   = is_wp_error( $result ) ? sprintf( 'Feed "%s" (%s) failed after the entry was edited in %s: %s', $name, $addon->get_short_title(), $where, $result->get_error_message() ) : sprintf( 'Feed "%s" (%s) ran again after the entry was edited in %s.', $name, $addon->get_short_title(), $where );
			if ( ! is_wp_error( $result ) ) {
				++$count;
			}
		} catch ( Throwable $e ) {
			$note = sprintf( 'Feed "%s" (%s) stopped with an error after the entry was edited in %s: %s', $name, $addon->get_short_title(), $where, $e->getMessage() );
		}
		GFAPI::add_note( (int) $entry['id'], 0, 'Run feeds after edit', $note );
	}
	return $count;
}

/**
 * After GravityView Edit Entry saves (gravityview/edit_entry/after_update; GravityView has run
 * its own feeds by then).
 *
 * @param mixed $form     Form.
 * @param mixed $entry_id Entry ID.
 * @return void
 */
function bld_gvfeeds_after_gv_edit( $form, $entry_id ) {
	bld_gvfeeds_run( (int) $entry_id, 'bldRunOnEditGv', 'GravityView' );
}

/**
 * After an Inline Edit change is saved (gravityview-inline-edit/entry-updated).
 *
 * @param mixed $result  True when saved, or WP_Error.
 * @param mixed $entry   Entry.
 * @param mixed $form_id Form ID.
 * @return mixed The result, unchanged.
 */
function bld_gvfeeds_after_inline_edit( $result, $entry, $form_id ) {
	if ( true === $result && is_array( $entry ) && ! empty( $entry['id'] ) ) {
		bld_gvfeeds_run( (int) $entry['id'], 'bldRunOnEditInline', 'Inline Edit' );
	}
	return $result;
}

/**
 * After the Gravity Forms entry screen saves (gform_after_update_entry). GravityView fires the
 * same action on the front end, so only the wp-admin entry screen counts here.
 *
 * @param mixed $form     Form.
 * @param mixed $entry_id Entry ID.
 * @return void
 */
function bld_gvfeeds_after_admin_edit( $form, $entry_id ) {
	// phpcs:ignore WordPress.Security.NonceVerification -- Gravity Forms checked the nonce before saving.
	if ( is_admin() && ! wp_doing_ajax() && 'gf_entries' === sanitize_key( (string) ( $_GET['page'] ?? '' ) ) ) {
		bld_gvfeeds_run( (int) $entry_id, 'bldRunOnEditAdmin', 'the entry screen' );
	}
}
