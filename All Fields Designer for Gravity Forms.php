<?php
/**
 * All Fields Designer for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_allfields_settings
 *
 * GOAL:
 * Decide what {all_fields} shows and how it looks: leave out fields or personal data, add HTML
 * fields, fold sections, show what changed when an entry was edited, and pick a layout for each
 * notification. Without theme template files.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_ALLFIELDS_CAPABILITY`: who can open Forms > All Fields Designer. Default
 *   `gravityforms_edit_forms`. The preview also needs permission to view entries.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Field settings (form editor, a field's Advanced tab): "Hide from {all_fields}" and
 *   "Contains personal data".
 * - Modifiers, combined with commas and with Gravity Forms' own (admin, value, noadmin,
 *   nohidden, empty):
 *   - {all_fields:exclude[3,5]} leaves out fields 3 and 5; {all_fields:include[3]} shows field 3
 *     even when its setting hides it.
 *   - {all_fields:nopii} leaves out fields marked "Contains personal data".
 *   - {all_fields:html} adds HTML fields, with their merge tags filled in.
 *   - {all_fields:collapse} puts each section in a fold that opens with a click.
 *   - {all_fields:changes} shows each field edited at the last entry edit with its value before.
 *   - {all_fields:layout[list]} or layout[text] for a clean list or compact lines; the default
 *     is Gravity Forms' table.
 * - Forms > All Fields Designer: choose a layout for each notification, preview {all_fields} on a
 *   real entry, and leave personal-data fields out of entry exports.
 *
 * FEATURES:
 * - Every entry edit (entry screen, GravityView, or code through GFAPI::update_entry) saves
 *   which fields changed, with their values before and after, for :changes. The last 20 edits
 *   are kept. Fields marked as personal data are logged as changed without their values.
 * - Everything else {all_fields} does is kept: conditional logic, admin-only fields, the order
 *   summary and Gravity Forms' own modifiers.
 * - Code can hide or show a field: add_filter( 'bld_allfields_field', fn( $show, $field, $form, $modifiers ) => $show, 10, 4 ).
 *
 * NOTES:
 * - Gmail and Outlook do not fold, so collapsed sections show open there.
 * - Layouts chosen per notification apply to Gravity Forms notifications. Gravity Flow sends its
 *   own emails, so there use the modifiers (for example {all_fields:layout[list]}).
 * - Lite single that stands down while this runs: "Exclude Fields from the Gravity Forms All
 *   Fields Merge Tag" (exclude); its field setting carries over.
 * - Field settings are saved in the form (bldAllfieldsHide, bldAllfieldsPii), the edit log on
 *   each entry (entry meta bld_allfields_changes) and the screen's settings in one option.
 *   Deleting the snippet removes the option; field settings and logs stay, where they do nothing.
 */

// === BEGIN CONFIG ===
/**
 * Who can open the screen.
 *
 * @config string Capability needed to open Forms > All Fields Designer
 */
const BLD_ALLFIELDS_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

if ( ! defined( 'BLD_ALLFIELDS_ACTIVE' ) ) {
	define( 'BLD_ALLFIELDS_ACTIVE', true );
}

/**
 * The modules, with their labels.
 *
 * @return array<string, string>
 */
function bld_allfields_modules() {
	return [
		'exclude'  => 'Hide fields and exclude or include modifiers',
		'pii'      => 'Personal data flag',
		'html'     => 'HTML fields',
		'collapse' => 'Collapsible sections',
		'changes'  => 'Changed values',
		'layouts'  => 'Layouts per notification',
	];
}

/**
 * Whether the suite runs a module. The lite single asks and stands down.
 *
 * @param string $slug Module key.
 * @return bool
 */
function bld_allfields_module_enabled( $slug ) {
	return isset( bld_allfields_modules()[ (string) $slug ] );
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gform_merge_tag_filter', 'bld_allfields_filter', 10, 6 );
		add_filter( 'gform_pre_replace_merge_tags', 'bld_allfields_replace', 10, 7 );
		add_filter( 'gform_notification', 'bld_allfields_notification', 10, 3 );
		add_action( 'gform_after_update_entry', 'bld_allfields_log_admin_edit', 10, 3 );
		add_action( 'gform_post_update_entry', 'bld_allfields_log_api_edit', 10, 2 );
		add_action( 'gform_field_advanced_settings', 'bld_allfields_setting_markup', 10, 2 );
		add_action( 'gform_editor_js', 'bld_allfields_editor_js' );
		add_action( 'admin_menu', 'bld_allfields_menu', 20 );
		add_action( 'admin_post_bld_allfields_save', 'bld_allfields_save' );
		if ( ! empty( bld_allfields_settings()['exports'] ) ) {
			add_filter( 'gform_export_fields', 'bld_allfields_export_fields', 10, 1 );
			add_filter( 'gform_export_field_value', 'bld_allfields_export_value', 10, 4 );
		}
	}
);

/**
 * The screen's settings: exports flag and layouts per form and notification.
 *
 * @return array
 */
function bld_allfields_settings() {
	$raw = get_option( 'bld_allfields_settings', [] );
	$raw = is_array( $raw ) ? $raw : [];
	return [
		'exports' => ! empty( $raw['exports'] ),
		'layouts' => is_array( $raw['layouts'] ?? null ) ? $raw['layouts'] : [],
	];
}

/**
 * Splits a modifier string into flags and bracket lists.
 *
 * @param mixed $modifiers Modifiers as written, for example "admin,exclude[3,5],collapse".
 * @return array{flags: string[], exclude: int[], include: int[], layout: string}
 */
function bld_allfields_parse( $modifiers ) {
	$text   = is_string( $modifiers ) ? $modifiers : '';
	$lists  = [
		'exclude' => [],
		'include' => [],
	];
	$layout = '';
	if ( preg_match_all( '/(exclude|include|layout)\[([^\]]*)\]/i', $text, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $one ) {
			$name = strtolower( $one[1] );
			if ( 'layout' === $name ) {
				$layout = in_array( strtolower( trim( $one[2] ) ), [ 'table', 'list', 'text' ], true ) ? strtolower( trim( $one[2] ) ) : '';
			} else {
				$lists[ $name ] = array_merge( $lists[ $name ], array_values( array_filter( array_map( 'intval', preg_split( '/[\s,]+/', $one[2], -1, PREG_SPLIT_NO_EMPTY ) ) ) ) );
			}
		}
	}
	$flags = array_filter( array_map( static fn( $f ) => strtolower( trim( $f ) ), explode( ',', (string) preg_replace( '/\w+\[[^\]]*\]/', '', $text ) ) ) );
	return [
		'flags'   => array_values( $flags ),
		'exclude' => $lists['exclude'],
		'include' => $lists['include'],
		'layout'  => $layout,
	];
}

/**
 * Whether a field shows in {all_fields} under these modifiers.
 *
 * @param GF_Field $field Field.
 * @param array    $mods  Parsed modifiers.
 * @param mixed    $form  Form, for the filter.
 * @param mixed    $raw   Modifiers as written, for the filter.
 * @return bool
 */
function bld_allfields_shows( $field, $mods, $form = null, $raw = '' ) {
	$id   = (int) $field->id;
	$show = ! in_array( $id, $mods['exclude'], true )
		&& ( empty( $field->bldAllfieldsHide ) || in_array( $id, $mods['include'], true ) )
		&& ( empty( $field->bldAllfieldsPii ) || ! in_array( 'nopii', $mods['flags'], true ) );
	return (bool) apply_filters( 'bld_allfields_field', $show, $field, $form, (string) $raw );
}

/**
 * Gravity Forms' own table: hides fields and adds HTML fields (gform_merge_tag_filter).
 *
 * @param mixed $value     Row value; false hides the row.
 * @param mixed $merge_tag Merge tag name.
 * @param mixed $modifiers Modifiers as written.
 * @param mixed $field     Field.
 * @param mixed $raw       Raw value.
 * @param mixed $format    html or text.
 * @return mixed
 */
function bld_allfields_filter( $value, $merge_tag, $modifiers, $field, $raw = null, $format = 'html' ) {
	if ( ! in_array( $merge_tag, [ 'all_fields', 'all_fields_display_empty' ], true ) || false === $value || ! is_object( $field ) ) {
		return $value;
	}
	$mods = bld_allfields_parse( $modifiers );
	if ( ! bld_allfields_shows( $field, $mods, null, $modifiers ) ) {
		return false;
	}
	if ( 'html' === $field->type && in_array( 'html', $mods['flags'], true ) && is_array( $GLOBALS['bld_allfields_entry'] ?? null ) ) {
		$content = preg_replace( '/\{all_fields[^}]*\}/', '', (string) $field->content );
		$content = GFCommon::replace_variables( $content, GFAPI::get_form( (int) $field->formId ), $GLOBALS['bld_allfields_entry'], false, false, false, $format );
		// Encoded so merge tags typed into the entry are not run again; Gravity Forms decodes them last.
		return GFCommon::encode_merge_tag( 'text' === $format ? wp_strip_all_tags( $content ) : wp_kses_post( $content ) );
	}
	return $value;
}

/**
 * Replaces {all_fields} tags that need this snippet's own rendering (layout, collapse, changes),
 * and remembers the entry for HTML fields (gform_pre_replace_merge_tags).
 *
 * @param mixed $text       Text (filter value).
 * @param mixed $form       Form.
 * @param mixed $entry      Entry.
 * @param mixed $url_encode URL-encode.
 * @param mixed $esc_html   Escape HTML.
 * @param mixed $nl2br      New lines to br.
 * @param mixed $format     html or text.
 * @return mixed
 */
function bld_allfields_replace( $text, $form, $entry, $url_encode = false, $esc_html = false, $nl2br = false, $format = 'html' ) {
	if ( ! is_string( $text ) || ! str_contains( $text, '{all_fields' ) || ! is_array( $form ) || ! is_array( $entry ) ) {
		return $text;
	}
	$GLOBALS['bld_allfields_entry'] = $entry;
	return (string) preg_replace_callback(
		'/\{all_fields(?::([^}]*))?\}/',
		static function ( $m ) use ( $form, $entry, $format ) {
			$raw  = $m[1] ?? '';
			$mods = bld_allfields_parse( $raw );
			if ( ( '' === $mods['layout'] || 'table' === $mods['layout'] ) && ! array_intersect( [ 'collapse', 'changes' ], $mods['flags'] ) ) {
				return $m[0]; // Gravity Forms renders it, with bld_allfields_filter.
			}
			// This runs before Gravity Forms replaces the other merge tags. Encode the braces in the
			// output so merge tags typed into the entry are shown as typed, not run; Gravity Forms
			// decodes them as its last step.
			return GFCommon::encode_merge_tag( bld_allfields_render( $form, $entry, $raw, $mods, 'text' === $format ? 'text' : 'html' ) );
		},
		$text
	);
}

/**
 * Renders {all_fields} in a layout. Gravity Forms decides which fields and values appear (its own
 * renderer runs with every row captured); this lays them out.
 *
 * @param array  $form   Form.
 * @param array  $entry  Entry.
 * @param string $raw    Modifiers as written.
 * @param array  $mods   Parsed modifiers.
 * @param string $format html or text.
 * @return string
 */
function bld_allfields_render( $form, $entry, $raw, $mods, $format ) {
	$groups  = [
		[
			'label' => '',
			'rows'  => [],
		],
	];
	$capture = static function ( $value, $merge_tag, $modifiers, $field ) use ( &$groups ) {
		if ( 'all_fields' !== $merge_tag || ! is_object( $field ) ) {
			return $value;
		}
		if ( false !== $value && 'section' === $field->type && '' !== trim( wp_strip_all_tags( (string) $value ) ) ) {
			$groups[] = [
				'label' => GFCommon::get_label( $field ),
				'rows'  => [],
			];
		} elseif ( false !== $value && 'section' !== $field->type && ( '' !== (string) $value || in_array( 'empty', explode( ',', (string) $modifiers ), true ) ) ) {
			$groups[ count( $groups ) - 1 ]['rows'][] = [
				'id'    => (int) $field->id,
				'label' => GFCommon::get_label( $field ),
				'value' => (string) $value,
			];
		}
		return false;
	};
	$opts    = explode( ',', $raw );
	add_filter( 'gform_merge_tag_filter', $capture, 1000, 4 );
	try {
		GFCommon::get_submitted_fields( $form, $entry, in_array( 'empty', $opts, true ), ! in_array( 'value', $opts, true ), $format, in_array( 'admin', $opts, true ), 'all_fields', $raw );
	} finally {
		remove_filter( 'gform_merge_tag_filter', $capture, 1000 );
	}
	$summary = '';
	if ( ! empty( GFCommon::get_product_fields( $form, $entry )['products'] ) ) {
		$summary = GFCommon::get_submitted_pricing_fields( $form, $entry, $format, ! in_array( 'value', $opts, true ), in_array( 'admin', $opts, true ) );
	}
	$changes  = in_array( 'changes', $mods['flags'], true ) ? bld_allfields_last_changes( $entry ) : [];
	$collapse = in_array( 'collapse', $mods['flags'], true ) && 'html' === $format;
	$layout   = '' === $mods['layout'] ? 'table' : $mods['layout'];
	$out      = '';
	foreach ( $groups as $group ) {
		if ( ! $group['rows'] && '' === $group['label'] ) {
			continue;
		}
		$body = '';
		foreach ( $group['rows'] as $row ) {
			$before = array_key_exists( $row['id'], $changes ) ? $changes[ $row['id'] ] : false;
			$body  .= bld_allfields_row( $row, $before, $layout, $format );
		}
		if ( 'text' === $format ) {
			$out .= ( '' === $group['label'] ? '' : "--------------------------------\n" . wp_strip_all_tags( $group['label'] ) . "\n\n" ) . $body;
			continue;
		}
		$body = 'table' === $layout ? '<table width="100%" cellpadding="0" cellspacing="0" style="width:100%;border:none;background-color:#FFFFFF;">' . $body . '</table>' : $body;
		if ( '' === $group['label'] ) {
			$out .= $body;
		} elseif ( $collapse ) {
			$out .= '<details style="margin:0 0 8px;"><summary style="font-size:14px;font-weight:bold;padding:7px;background-color:#EEEEEE;cursor:pointer;">' . esc_html( $group['label'] ) . '</summary>' . $body . '</details>';
		} else {
			$out .= '<div style="font-size:14px;font-weight:bold;padding:7px;background-color:#EEEEEE;margin:8px 0 0;">' . esc_html( $group['label'] ) . '</div>' . $body;
		}
	}
	if ( 'text' === $format ) {
		return $out . $summary;
	}
	if ( '' !== $summary ) {
		$out .= '<table width="100%" cellpadding="0" cellspacing="0" style="width:100%;border:none;background-color:#FFFFFF;">' . $summary . '</table>';
	}
	return '<div class="bld-allfields bld-allfields--' . esc_attr( $layout ) . '" style="font-family:sans-serif;font-size:12px;">' . $out . '</div>';
}

/**
 * One field in a layout. The value comes from Gravity Forms, already made safe for the format.
 *
 * @param array       $row    id, label, value.
 * @param array|false $before [ before, after ] from the edit log, or false.
 * @param string      $layout table, list or text.
 * @param string      $format html or text.
 * @return string
 */
function bld_allfields_row( $row, $before, $layout, $format ) {
	if ( 'text' === $format ) {
		$was = is_array( $before ) ? ( null === $before[0] ? ' (changed)' : ' (before: ' . ( '' === $before[0] ? 'empty' : $before[0] ) . ')' ) : '';
		return wp_strip_all_tags( $row['label'] ) . ': ' . $row['value'] . $was . "\n\n";
	}
	$value = '' === $row['value'] ? '&nbsp;' : $row['value'];
	if ( is_array( $before ) ) {
		$value .= null === $before[0]
			? '<br><span style="color:#8a6d00;">Changed at the last edit</span>'
			: '<br><span style="color:#777777;">Before: <del>' . ( '' === $before[0] ? 'empty' : esc_html( $before[0] ) ) . '</del></span>';
	}
	$label = esc_html( wp_strip_all_tags( $row['label'] ) );
	if ( 'list' === $layout ) {
		return '<p style="margin:0 0 12px;"><strong>' . $label . '</strong><br>' . $value . '</p>';
	}
	if ( 'text' === $layout ) {
		return '<div style="margin:0 0 4px;"><strong>' . $label . ':</strong> ' . $value . '</div>';
	}
	return '<tr style="background-color:#EAF2FA;"><td style="font-family:sans-serif;font-size:12px;padding:8px 16px;"><strong>' . $label . '</strong></td></tr>'
		. '<tr style="background-color:#FFFFFF;"><td style="font-family:sans-serif;font-size:12px;padding:16px;">' . $value . '</td></tr>';
}

/**
 * Field ID => [ before, after ] for the entry's last logged edit; before is null for personal data.
 *
 * @param array $entry Entry.
 * @return array
 */
function bld_allfields_last_changes( $entry ) {
	$log  = json_decode( (string) gform_get_meta( (int) rgar( $entry, 'id' ), 'bld_allfields_changes' ), true );
	$last = is_array( $log ) && $log ? end( $log ) : null;
	$out  = [];
	foreach ( (array) ( $last['f'] ?? [] ) as $id => $pair ) {
		$out[ (int) $id ] = is_array( $pair ) ? [ isset( $pair[0] ) ? (string) $pair[0] : null, isset( $pair[1] ) ? (string) $pair[1] : null ] : [ null, null ];
	}
	return $out;
}

/**
 * Logs an edit from the entry screen or GravityView (gform_after_update_entry).
 *
 * @param mixed $form     Form.
 * @param mixed $entry_id Entry ID.
 * @param mixed $original Entry before the edit.
 * @return void
 */
function bld_allfields_log_admin_edit( $form, $entry_id, $original = null ) {
	$entry = GFAPI::get_entry( absint( $entry_id ) );
	if ( is_array( $form ) && is_array( $entry ) && is_array( $original ) ) {
		bld_allfields_log( $form, $entry, $original );
	}
}

/**
 * Logs an edit made through GFAPI::update_entry (gform_post_update_entry).
 *
 * @param mixed $entry    Entry after the edit.
 * @param mixed $original Entry before the edit.
 * @return void
 */
function bld_allfields_log_api_edit( $entry, $original = null ) {
	if ( is_array( $entry ) && is_array( $original ) && ! empty( $entry['form_id'] ) ) {
		$form = GFAPI::get_form( (int) $entry['form_id'] );
		if ( is_array( $form ) ) {
			bld_allfields_log( $form, $entry, $original );
		}
	}
}

/**
 * Saves which fields changed, keeping the last 20 edits. The same change logged twice within a
 * few seconds (both hooks fire for some editors) is kept once.
 *
 * @param array $form     Form.
 * @param array $entry    Entry after.
 * @param array $original Entry before.
 * @return void
 */
function bld_allfields_log( $form, $entry, $original ) {
	$changed = [];
	foreach ( (array) $form['fields'] as $field ) {
		if ( in_array( $field->type, [ 'html', 'section', 'page', 'captcha' ], true ) ) {
			continue;
		}
		$old = trim( (string) $field->get_value_export( $original, (string) $field->id, true ) );
		$new = trim( (string) $field->get_value_export( $entry, (string) $field->id, true ) );
		if ( $old !== $new ) {
			$changed[ (int) $field->id ] = empty( $field->bldAllfieldsPii ) ? [ wp_strip_all_tags( $old ), wp_strip_all_tags( $new ) ] : null;
		}
	}
	if ( ! $changed ) {
		return;
	}
	$log  = json_decode( (string) gform_get_meta( (int) $entry['id'], 'bld_allfields_changes' ), true );
	$log  = is_array( $log ) ? $log : [];
	$last = $log ? end( $log ) : null;
	if ( $last && ( $last['f'] ?? null ) == $changed && time() - (int) ( $last['t'] ?? 0 ) < 10 ) { // phpcs:ignore Universal.Operators.StrictComparisons -- array key order may differ.
		return;
	}
	$user  = wp_get_current_user();
	$log[] = [
		't' => time(),
		'u' => $user->exists() ? $user->display_name : '',
		'f' => $changed,
	];
	gform_update_meta( (int) $entry['id'], 'bld_allfields_changes', wp_json_encode( array_slice( $log, -20 ) ), (int) $entry['form_id'] );
}

/**
 * Applies a notification's chosen layout to its {all_fields} tags (gform_notification).
 *
 * @param mixed $notification Notification (filter value).
 * @param mixed $form         Form.
 * @param mixed $entry        Entry.
 * @return mixed
 */
function bld_allfields_notification( $notification, $form, $entry = null ) {
	if ( ! is_array( $notification ) || ! is_array( $form ) || ! is_string( $notification['message'] ?? null ) ) {
		return $notification;
	}
	$layout = (string) ( bld_allfields_settings()['layouts'][ (int) $form['id'] ][ (string) ( $notification['id'] ?? '' ) ] ?? '' );
	if ( ! in_array( $layout, [ 'list', 'text' ], true ) ) {
		return $notification;
	}
	$notification['message'] = (string) preg_replace_callback(
		'/\{all_fields(?::([^}]*))?\}/',
		static fn( $m ) => preg_match( '/layout\[/i', $m[1] ?? '' ) ? $m[0] : '{all_fields:' . ( '' === ( $m[1] ?? '' ) ? '' : $m[1] . ',' ) . 'layout[' . $layout . ']}',
		$notification['message']
	);
	return $notification;
}

/**
 * Removes personal-data fields from the export field list (gform_export_fields).
 *
 * @param mixed $form Form (filter value).
 * @return mixed
 */
function bld_allfields_export_fields( $form ) {
	if ( is_array( $form ) && is_array( $form['fields'] ?? null ) ) {
		$form['fields'] = array_values( array_filter( $form['fields'], static fn( $f ) => ! is_object( $f ) || empty( $f->bldAllfieldsPii ) ) );
	}
	return $form;
}

/**
 * Blanks a personal-data value even when an export request names the field (gform_export_field_value).
 *
 * @param mixed $value    Value (filter value).
 * @param mixed $form_id  Form ID.
 * @param mixed $field_id Field or input ID.
 * @param mixed $entry    Entry.
 * @return mixed
 */
function bld_allfields_export_value( $value, $form_id, $field_id, $entry = null ) {
	static $pii = [];
	$form_id    = (int) $form_id;
	if ( ! isset( $pii[ $form_id ] ) ) {
		$form            = GFAPI::get_form( $form_id );
		$pii[ $form_id ] = [];
		foreach ( is_array( $form ) ? (array) $form['fields'] : [] as $f ) {
			if ( ! empty( $f->bldAllfieldsPii ) ) {
				$pii[ $form_id ][] = (int) $f->id;
			}
		}
	}
	return is_numeric( $field_id ) && in_array( (int) $field_id, $pii[ $form_id ], true ) ? '' : $value;
}

/**
 * The two checkboxes on every field's Advanced tab.
 *
 * @param mixed $position Settings position.
 * @param mixed $form_id  Form ID.
 * @return void
 */
function bld_allfields_setting_markup( $position, $form_id ) {
	if ( 50 !== (int) $position ) {
		return;
	}
	?>
	<li class="bld_allfields_setting field_setting">
		<div><input type="checkbox" id="bld_allfields_hide" onclick="SetFieldProperty('bldAllfieldsHide', this.checked);"> <label for="bld_allfields_hide" class="inline">Hide from {all_fields}</label></div>
		<div><input type="checkbox" id="bld_allfields_pii" onclick="SetFieldProperty('bldAllfieldsPii', this.checked);"> <label for="bld_allfields_pii" class="inline">Contains personal data</label></div>
	</li>
	<?php
}

/**
 * Shows the checkboxes for every field type and loads their state.
 *
 * @return void
 */
function bld_allfields_editor_js() {
	?>
	<script>
	(function ($) {
		if (typeof fieldSettings !== 'undefined') {
			Object.keys(fieldSettings).forEach((type) => {
				if (!/\.bld_allfields_setting/.test(fieldSettings[type])) {
					fieldSettings[type] += ', .bld_allfields_setting';
				}
			});
		}
		$(document).on('gform_load_field_settings', (event, field) => {
			$('#bld_allfields_hide').prop('checked', !!(field && field.bldAllfieldsHide));
			$('#bld_allfields_pii').prop('checked', !!(field && field.bldAllfieldsPii));
		});
	})(jQuery);
	</script>
	<?php
}

/**
 * Adds Forms > All Fields Designer (admin_menu).
 *
 * @return void
 */
function bld_allfields_menu() {
	// Gravity Forms gives administrators its capabilities through gform_full_access.
	$cap = current_user_can( 'gform_full_access' ) ? 'gform_full_access' : BLD_ALLFIELDS_CAPABILITY;
	add_submenu_page( 'gf_edit_forms', 'All Fields Designer', 'All Fields Designer', $cap, 'bld-allfields', 'bld_allfields_page' );
}

/**
 * The screen: Layouts, Preview and Settings tabs.
 *
 * @return void
 */
function bld_allfields_page() {
	if ( ! GFCommon::current_user_can_any( BLD_ALLFIELDS_CAPABILITY ) ) {
		wp_die( 'You are not allowed to open this page.' );
	}
	$tabs = [
		'layouts'  => 'Layouts',
		'preview'  => 'Preview',
		'settings' => 'Settings',
	];
	$tab  = isset( $tabs[ sanitize_key( (string) rgget( 'tab' ) ) ] ) ? sanitize_key( (string) rgget( 'tab' ) ) : 'layouts';
	$set  = bld_allfields_settings();
	echo '<div class="wrap"><h1>All Fields Designer</h1>';
	if ( 'saved' === rgget( 'msg' ) ) {
		echo '<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>';
	}
	echo '<nav class="nav-tab-wrapper" aria-label="All Fields Designer">';
	foreach ( $tabs as $key => $label ) {
		echo '<a class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=bld-allfields&tab=' . $key ) ) . '"' . ( $key === $tab ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
	}
	echo '</nav><p><a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">Help</a></p>';
	$forms   = GFAPI::get_forms( null, false );
	$form_id = absint( rgget( 'form' ) );
	$picker  = static function ( $tab_key ) use ( $forms, $form_id ) {
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="bld-allfields"><input type="hidden" name="tab" value="' . esc_attr( $tab_key ) . '">';
		echo '<p><label for="bld_allfields_form">Form</label> <select id="bld_allfields_form" name="form"><option value="">Choose a form</option>';
		foreach ( $forms as $f ) {
			echo '<option value="' . (int) $f['id'] . '"' . selected( $form_id, (int) $f['id'], false ) . '>' . esc_html( $f['title'] ) . '</option>';
		}
		echo '</select> ';
	};
	if ( 'settings' === $tab ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bld_allfields_save' );
		echo '<input type="hidden" name="action" value="bld_allfields_save"><input type="hidden" name="what" value="settings">';
		echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">Entry exports</th><td><label for="bld_allfields_exports"><input type="checkbox" id="bld_allfields_exports" name="exports" value="1"' . checked( $set['exports'], true, false ) . '> Leave fields marked "Contains personal data" out of entry exports</label></td></tr></tbody></table>';
		submit_button( 'Save settings' );
		echo '</form></div>';
		return;
	}
	if ( 'layouts' === $tab ) {
		$picker( 'layouts' );
		echo '<button type="submit" class="button">Show notifications</button></p></form>';
		$form = $form_id ? GFAPI::get_form( $form_id ) : null;
		if ( ! $form ) {
			echo '<p>Choose a form to set a layout for each of its notifications.</p></div>';
			return;
		}
		$notifications = (array) rgar( $form, 'notifications' );
		if ( ! $notifications ) {
			echo '<p>This form has no notifications yet.</p></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bld_allfields_save' );
		echo '<input type="hidden" name="action" value="bld_allfields_save"><input type="hidden" name="what" value="layouts"><input type="hidden" name="form" value="' . (int) $form_id . '">';
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $notifications as $nid => $n ) {
			$current = (string) ( $set['layouts'][ $form_id ][ (string) $nid ] ?? 'table' );
			$field   = 'bld_allfields_layout_' . sanitize_html_class( (string) $nid );
			echo '<tr><th scope="row"><label for="' . esc_attr( $field ) . '">' . esc_html( (string) rgar( $n, 'name' ) ) . '</label></th><td><select id="' . esc_attr( $field ) . '" name="layouts[' . esc_attr( (string) $nid ) . ']">';
			foreach ( [
				'table' => 'Gravity Forms table',
				'list'  => 'Clean list',
				'text'  => 'Compact lines',
			] as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></td></tr>';
		}
		echo '</tbody></table>';
		submit_button( 'Save layouts' );
		echo '</form></div>';
		return;
	}
	$picker( 'preview' );
	$entry_id = absint( rgget( 'entry' ) );
	$layout   = in_array( rgget( 'layout' ), [ 'table', 'list', 'text' ], true ) ? rgget( 'layout' ) : 'table';
	$extra    = preg_replace( '/[^a-z0-9,\[\] ]/i', '', (string) rgget( 'mods' ) );
	echo '<label for="bld_allfields_entry">Entry ID (empty = latest)</label> <input type="number" min="1" id="bld_allfields_entry" name="entry" value="' . ( $entry_id ? (int) $entry_id : '' ) . '"> ';
	echo '<label for="bld_allfields_layout">Layout</label> <select id="bld_allfields_layout" name="layout">';
	foreach ( [
		'table' => 'Gravity Forms table',
		'list'  => 'Clean list',
		'text'  => 'Compact lines',
	] as $value => $label ) {
		echo '<option value="' . esc_attr( $value ) . '"' . selected( $layout, $value, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select> <label for="bld_allfields_mods">More modifiers</label> <input type="text" id="bld_allfields_mods" name="mods" placeholder="nopii,collapse" value="' . esc_attr( $extra ) . '"> <button type="submit" class="button button-primary">Preview</button></p></form>';
	if ( ! $form_id ) {
		echo '<p>Choose a form to preview {all_fields} on one of its entries. The preview changes nothing.</p></div>';
		return;
	}
	if ( ! GFCommon::current_user_can_any( 'gravityforms_view_entries' ) ) {
		echo '<p>You need permission to view entries to preview them.</p></div>';
		return;
	}
	$form = GFAPI::get_form( $form_id );
	if ( ! $entry_id ) {
		$ids      = GFAPI::get_entry_ids(
            $form_id,
            [ 'status' => 'active' ],
            [
				'key'       => 'id',
				'direction' => 'DESC',
			],
			[
				'offset'    => 0,
				'page_size' => 1,
			]
            );
		$entry_id = (int) ( $ids[0] ?? 0 );
	}
	$entry = $entry_id ? GFAPI::get_entry( $entry_id ) : null;
	if ( ! is_array( $form ) || ! is_array( $entry ) || (int) $entry['form_id'] !== $form_id ) {
		echo '<p>No entry to preview on this form.</p></div>';
		return;
	}
	$tag  = '{all_fields:' . trim( $extra . ( '' === trim( $extra ) ? '' : ',' ) . 'layout[' . $layout . ']', ',' ) . '}';
	$html = GFCommon::replace_variables( $tag, $form, $entry, false, false, false, 'html' );
	echo '<p>Entry #' . (int) $entry['id'] . ', merge tag <code>' . esc_html( $tag ) . '</code></p>';
	echo '<iframe title="Preview of {all_fields}" sandbox="" style="width:100%;max-width:760px;height:600px;border:1px solid #c3c4c7;background:#fff;" srcdoc="' . esc_attr( '<!DOCTYPE html><html><body style="margin:12px;">' . $html . '</body></html>' ) . '"></iframe></div>';
}

/**
 * Saves the Layouts or Settings tab (admin-post).
 *
 * @return void
 */
function bld_allfields_save() {
	if ( ! GFCommon::current_user_can_any( BLD_ALLFIELDS_CAPABILITY ) ) {
		wp_die( 'You are not allowed to change these settings.', '', [ 'response' => 403 ] );
	}
	check_admin_referer( 'bld_allfields_save' );
	$set  = bld_allfields_settings();
	$what = sanitize_key( (string) rgpost( 'what' ) );
	$tab  = 'settings';
	$form = 0;
	if ( 'settings' === $what ) {
		$set['exports'] = ! empty( $_POST['exports'] );
	} elseif ( 'layouts' === $what ) {
		$tab        = 'layouts';
		$form       = absint( rgpost( 'form' ) );
		$definition = $form ? GFAPI::get_form( $form ) : null;
		if ( is_array( $definition ) ) {
			$layouts = [];
			foreach ( (array) rgpost( 'layouts' ) as $nid => $layout ) {
				$nid = (string) $nid;
				if ( isset( $definition['notifications'][ $nid ] ) && in_array( $layout, [ 'list', 'text' ], true ) ) {
					$layouts[ $nid ] = $layout;
				}
			}
			$set['layouts'][ $form ] = $layouts;
			$set['layouts']          = array_filter( $set['layouts'] );
		}
	}
	update_option( 'bld_allfields_settings', $set, false );
	wp_safe_redirect( admin_url( 'admin.php?page=bld-allfields&tab=' . $tab . ( $form ? '&form=' . $form : '' ) . '&msg=saved' ) );
	exit;
}
