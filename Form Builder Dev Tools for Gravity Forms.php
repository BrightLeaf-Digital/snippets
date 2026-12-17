<?php
/**
 * Form Builder Dev Tools for Gravity Forms
 *
 * @wordpress
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-on delete
 *
 * GOAL:
 * Small tools that make building forms faster: field IDs on labels, one-click delete, page names
 * in the editor, active forms first, builder notes on fields, an admins-only "unrequire" mode for
 * testing, and a live preview of a form inside your theme.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_DEVTOOLS_CAPABILITY`: who can use the tools. Default `gravityforms_edit_forms`.
 *   Unrequire mode also needs `manage_options` (administrators).
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Go to Forms > Dev Tools and switch each tool on or off for yourself. Everyone keeps their own
 *   choices.
 * - Field notes: in the form editor, open a field's Advanced tab and write in "Builder note".
 * - Unrequire mode: on a page with a form, use "Unrequire fields" in the toolbar at the top. It
 *   switches off after 8 hours or when you log out.
 * - Live preview: in the form editor, use "Live preview" in the toolbar at the top.
 *
 * FEATURES:
 * - Every tool is a personal setting; nothing changes for other builders or for visitors.
 * - Field IDs show in the normal editor view, with input IDs such as 1.3 for Name fields.
 * - Unrequire mode shows a banner on every form while it is on, so it is never left on by mistake.
 * - The live preview page is never cached and never indexed.
 *
 * NOTES:
 * - Runs everywhere, but each tool does nothing unless a signed-in builder switched it on.
 * - One-click delete still asks first when other fields' conditional logic depends on the field.
 * - The lite snippet "Show Field IDs Next to Labels in the Gravity Forms Editor" stands down while
 *   this one is active.
 * - Deleting the snippet removes everyone's saved choices.
 */

// === BEGIN CONFIG ===
/**
 * Who can use the tools.
 *
 * @config string Capability needed to use the tools
 */
const BLD_DEVTOOLS_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else.
if ( isset( $snippet_id, $reason ) ) {
	delete_metadata( 'user', 0, 'bld_devtools_prefs', '', true );
	delete_metadata( 'user', 0, 'bld_devtools_unrequire', '', true );
}
// END GOCSM DELETE

if ( ! defined( 'BLD_DEVTOOLS_ACTIVE' ) ) {
	define( 'BLD_DEVTOOLS_ACTIVE', true );
}

/** The tools: slug => [ label, description, on by default ]. */
function bld_devtools_modules() {
	return [
		'field_ids'        => [ 'Field IDs on labels', 'Show each field\'s ID, and input IDs, next to its label in the form editor.', true ],
		'one_click_delete' => [ 'One-click delete', 'Delete a field without the confirmation, unless other fields depend on it.', false ],
		'page_names'       => [ 'Page names in the editor', 'Show the page number and name on each page break in the editor.', true ],
		'active_first'     => [ 'Active forms first', 'List active forms before inactive ones on the Forms page.', true ],
		'field_notes'      => [ 'Builder notes on fields', 'Add a private note to any field, shown only in the editor.', true ],
		'unrequire'        => [ 'Unrequire fields (admins only)', 'Allow switching required fields off for yourself while testing forms.', false ],
		'live_preview'     => [ 'Live preview', 'Preview a form inside your theme from the form editor.', true ],
	];
}

/** The suite provides every module; the lite snippets ask this before standing down. */
function bld_devtools_module_enabled( $slug ) {
	return isset( bld_devtools_modules()[ (string) $slug ] );
}

/** Whether a tool is on for the current user. */
function bld_devtools_on( $slug ) {
	$modules = bld_devtools_modules();
	if ( ! isset( $modules[ $slug ] ) || ! is_user_logged_in() || ! GFCommon::current_user_can_any( BLD_DEVTOOLS_CAPABILITY ) ) {
		return false;
	}
	if ( 'unrequire' === $slug && ! current_user_can( 'manage_options' ) ) {
		return false;
	}
	$prefs = get_user_meta( get_current_user_id(), 'bld_devtools_prefs', true );
	return is_array( $prefs ) && array_key_exists( $slug, $prefs ) ? (bool) $prefs[ $slug ] : (bool) $modules[ $slug ][2];
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_action( 'admin_menu', 'bld_devtools_menu', 20 );
		add_action( 'admin_post_bld_devtools_save', 'bld_devtools_save' );
		add_action( 'admin_post_bld_devtools_unrequire', 'bld_devtools_unrequire_toggle' );
		add_filter( 'gform_field_content', 'bld_devtools_field_content', 10, 5 );
		add_action( 'gform_field_advanced_settings', 'bld_devtools_note_setting', 10, 2 );
		add_action( 'gform_editor_js', 'bld_devtools_editor_js' );
		add_filter( 'gform_form_list_forms', 'bld_devtools_active_first', 10, 6 );
		add_action( 'admin_bar_menu', 'bld_devtools_bar', 100 );
		add_action( 'admin_head', 'bld_devtools_admin_css' );
		add_action( 'wp_logout', static fn( $user_id ) => delete_user_meta( (int) $user_id, 'bld_devtools_unrequire' ) );
		foreach ( [ 'gform_pre_render', 'gform_pre_validation' ] as $hook ) {
			add_filter( $hook, 'bld_devtools_unrequire_form', 30, 1 );
		}
		add_filter( 'gform_get_form_filter', 'bld_devtools_unrequire_banner', 10, 2 );
		add_filter( 'the_posts', 'bld_devtools_preview_posts', 10, 2 );
		add_action( 'template_redirect', 'bld_devtools_preview_headers', 1 );
		add_filter( 'wp_robots', static fn( $robots ) => bld_devtools_preview_id() ? array_merge( (array) $robots, [ 'noindex' => true, 'nofollow' => true ] ) : $robots );
	}
);

/** Forms > Dev Tools. */
function bld_devtools_menu() {
	// Gravity Forms gives administrators its capabilities through gform_full_access.
	$cap = current_user_can( 'gform_full_access' ) ? 'gform_full_access' : BLD_DEVTOOLS_CAPABILITY;
	add_submenu_page( 'gf_edit_forms', 'Form Builder Dev Tools', 'Dev Tools', $cap, 'bld-devtools', 'bld_devtools_page' );
}

/** The Dev Tools screen: a switch per tool, for the current user. */
function bld_devtools_page() {
	if ( ! GFCommon::current_user_can_any( BLD_DEVTOOLS_CAPABILITY ) ) {
		wp_die( 'You do not have permission to use these tools.', 403 );
	}
	$saved = isset( $_GET['bld_saved'] ); // phpcs:ignore WordPress.Security.NonceVerification -- display only.
	echo '<div class="wrap"><h1>Form Builder Dev Tools</h1>';
	if ( $saved ) {
		echo '<div class="notice notice-success is-dismissible"><p>Your tools are saved.</p></div>';
	}
	echo '<p>These switches are yours alone. Other builders keep their own. <a href="' . esc_url( 'https://brightleafdigital.io/code/' ) . '" target="_blank" rel="noopener noreferrer">Help</a></p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_devtools_save' );
	echo '<input type="hidden" name="action" value="bld_devtools_save" /><fieldset><legend class="screen-reader-text">Tools</legend><table class="form-table" role="presentation"><tbody>';
	foreach ( bld_devtools_modules() as $slug => $module ) {
		$disabled = 'unrequire' === $slug && ! current_user_can( 'manage_options' );
		printf(
			'<tr><th scope="row"><label for="bld-devtools-%1$s">%2$s</label></th><td><input type="checkbox" id="bld-devtools-%1$s" name="tools[%1$s]" value="1" aria-describedby="bld-devtools-%1$s-help" %3$s %4$s /> <p class="description" id="bld-devtools-%1$s-help">%5$s%6$s</p></td></tr>',
			esc_attr( $slug ),
			esc_html( $module[0] ),
			checked( bld_devtools_on( $slug ), true, false ),
			disabled( $disabled, true, false ),
			esc_html( $module[1] ),
			$disabled ? ' Only administrators can use this.' : ''
		);
	}
	echo '</tbody></table></fieldset>';
	submit_button( 'Save my tools' );
	echo '</form></div>';
}

/** Saves the current user's switches. */
function bld_devtools_save() {
	if ( ! GFCommon::current_user_can_any( BLD_DEVTOOLS_CAPABILITY ) ) {
		wp_die( 'You do not have permission to use these tools.', 403 );
	}
	check_admin_referer( 'bld_devtools_save' );
	$posted = isset( $_POST['tools'] ) && is_array( $_POST['tools'] ) ? array_map( 'sanitize_key', array_keys( wp_unslash( $_POST['tools'] ) ) ) : [];
	$prefs  = [];
	foreach ( array_keys( bld_devtools_modules() ) as $slug ) {
		$prefs[ $slug ] = in_array( $slug, $posted, true );
	}
	update_user_meta( get_current_user_id(), 'bld_devtools_prefs', $prefs );
	if ( empty( $prefs['unrequire'] ) ) {
		delete_user_meta( get_current_user_id(), 'bld_devtools_unrequire' );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=bld-devtools&bld_saved=1' ) );
	exit;
}

/**
 * Editor-only additions to field markup: ID badges, page names and builder notes.
 *
 * @param mixed $content  Field markup.
 * @param mixed $field    Field.
 * @param mixed $value    Value.
 * @param mixed $entry_id Entry ID.
 * @param mixed $form_id  Form ID.
 * @return mixed
 */
function bld_devtools_field_content( $content, $field, $value, $entry_id, $form_id ) {
	if ( ! is_string( $content ) || ! is_object( $field ) || 'submit' === $field->type || ! GFCommon::is_form_editor() ) {
		return $content;
	}
	if ( bld_devtools_on( 'field_ids' ) ) {
		$text = 'ID ' . absint( $field->id );
		if ( is_array( $field->inputs ) ) {
			$parts = [];
			foreach ( $field->inputs as $input ) {
				if ( is_array( $input ) && empty( $input['isHidden'] ) && isset( $input['id'] ) ) {
					$parts[] = trim( preg_replace( '/[^0-9.]/', '', (string) $input['id'] ) . ' ' . ( rgar( $input, 'customLabel' ) ? $input['customLabel'] : rgar( $input, 'label' ) ) );
				}
			}
			$text .= $parts ? ': ' . implode( ', ', $parts ) : '';
		}
		$badge = '<code class="bld-devtools-id">' . esc_html( $text ) . '</code>';
		$out   = preg_replace( '/gform-field-label__text.*?(?=<\/(?:label|legend)>)/s', '$0' . str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $badge ), $content, 1, $count );
		$content = ( $count && is_string( $out ) ) ? $out : '<div class="bld-devtools-row">' . $badge . '</div>' . $content;
	}
	if ( 'page' === $field->type && bld_devtools_on( 'page_names' ) ) {
		$form  = GFAPI::get_form( absint( $form_id ?: $field->formId ) );
		$page  = (int) $field->pageNumber;
		$name  = trim( (string) rgars( $form, 'pagination/pages/' . ( $page - 1 ) ) );
		$label = 'Page ' . $page . ( '' !== $name ? ': ' . $name : '' );
		$content .= '<div class="bld-devtools-page">' . esc_html( $label ) . '</div>';
	}
	if ( bld_devtools_on( 'field_notes' ) && '' !== trim( (string) $field->bldNote ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- field property.
		$content .= '<div class="bld-devtools-note"><strong>Builder note:</strong> ' . nl2br( esc_html( (string) $field->bldNote ) ) . '</div>'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- field property.
	}
	return $content;
}

/** The "Builder note" field setting. */
function bld_devtools_note_setting( $position, $form_id ) {
	if ( 50 !== (int) $position || ! bld_devtools_on( 'field_notes' ) ) {
		return;
	}
	echo '<li class="bld_devtools_note_setting field_setting"><label for="bld_devtools_note" class="section_label">Builder note</label><textarea id="bld_devtools_note" class="fieldwidth-3" rows="3" aria-describedby="bld_devtools_note_help"></textarea><span class="howto" id="bld_devtools_note_help">Only builders see this, in the form editor.</span></li>';
}

/** Editor scripts: note setting, one-click delete. */
function bld_devtools_editor_js() {
	$notes  = bld_devtools_on( 'field_notes' );
	$delete = bld_devtools_on( 'one_click_delete' );
	if ( ! $notes && ! $delete ) {
		return;
	}
	?>
	<script>
	(function ($) {
		<?php if ( $notes ) : ?>
		Object.keys(window.fieldSettings || {}).forEach((type) => { fieldSettings[type] += ', .bld_devtools_note_setting'; });
		$(document).on('input', '#bld_devtools_note', function () { SetFieldProperty('bldNote', this.value); });
		$(document).on('gform_load_field_settings', (event, field) => { $('#bld_devtools_note').val(field.bldNote || ''); });
		<?php endif; ?>
		<?php if ( $delete ) : ?>
		if (typeof window.DeleteField === 'function' && typeof window.proceedWithDeletion === 'function') {
			const askFirst = window.DeleteField;
			window.DeleteField = async function (element) {
				// Stop the click selecting the field, before anything waits (as Gravity Forms does).
				if (window.event) { window.event.stopPropagation(); }
				const fieldId = String(element && element.id || '').split('_')[2];
				// Fields other fields depend on still get Gravity Forms' warning.
				if (!fieldId || typeof window.HasConditionalLogicDependency !== 'function' || await window.HasConditionalLogicDependency(fieldId)) {
					return askFirst(element);
				}
				window.proceedWithDeletion(fieldId);
			};
		}
		<?php endif; ?>
	})(jQuery);
	</script>
	<?php
}

/** Editor styles. */
function bld_devtools_admin_css() {
	if ( 'form_editor' !== GFForms::get_page() ) {
		return;
	}
	echo '<style>.bld-devtools-id{display:inline-block;margin-inline-start:.5em;padding:0 .4em;border-radius:3px;background:#f0f0f1;color:#1d2327;font:600 11px/1.7 Menlo,Consolas,monospace;vertical-align:middle;user-select:all}.bld-devtools-page{margin-top:.5em;font-weight:600;color:#1d2327}.bld-devtools-note{margin-top:.5em;padding:.4em .6em;border-inline-start:3px solid #dba617;background:#fcf9e8;color:#1d2327}</style>';
}

/**
 * Forms page: active forms first, each group keeping its order.
 *
 * @param mixed $forms Forms.
 * @return mixed
 */
function bld_devtools_active_first( $forms, $search = '', $active = null, $sort_column = '', $sort_direction = '', $trash = false ) {
	if ( ! is_array( $forms ) || $trash || null !== $active && '' !== $active || ! bld_devtools_on( 'active_first' ) ) {
		return $forms;
	}
	$on  = array_values( array_filter( $forms, static fn( $f ) => ! empty( $f->is_active ) ) );
	$off = array_values( array_filter( $forms, static fn( $f ) => empty( $f->is_active ) ) );
	return array_merge( $on, $off );
}

/** Whether unrequire mode is on for the current user right now. */
function bld_devtools_unrequire_active() {
	if ( ! bld_devtools_on( 'unrequire' ) ) {
		return false;
	}
	return (int) get_user_meta( get_current_user_id(), 'bld_devtools_unrequire', true ) > time();
}

/** Toolbar: unrequire switch on the front end, live preview in the form editor. */
function bld_devtools_bar( $bar ) {
	if ( ! $bar instanceof WP_Admin_Bar ) {
		return;
	}
	if ( ! is_admin() && bld_devtools_on( 'unrequire' ) ) {
		$on   = bld_devtools_unrequire_active();
		$back = home_url( add_query_arg( [] ) );
		$bar->add_node(
			[
				'id'    => 'bld-devtools-unrequire',
				'title' => $on ? 'Unrequire fields: on' : 'Unrequire fields: off',
				'href'  => wp_nonce_url( admin_url( 'admin-post.php?action=bld_devtools_unrequire&back=' . rawurlencode( $back ) ), 'bld_devtools_unrequire' ),
			]
		);
	}
	if ( is_admin() && 'form_editor' === GFForms::get_page() && bld_devtools_on( 'live_preview' ) ) {
		$bar->add_node(
			[
				'id'    => 'bld-devtools-preview',
				'title' => 'Live preview',
				'href'  => add_query_arg( 'bld_devtools_preview', absint( rgget( 'id' ) ), home_url( '/' ) ),
				'meta'  => [ 'target' => '_blank' ],
			]
		);
	}
}

/** Switches unrequire mode for 8 hours, or off. */
function bld_devtools_unrequire_toggle() {
	check_admin_referer( 'bld_devtools_unrequire' );
	if ( ! bld_devtools_on( 'unrequire' ) ) {
		wp_die( 'Only administrators who switched this tool on can use it.', 403 );
	}
	if ( bld_devtools_unrequire_active() ) {
		delete_user_meta( get_current_user_id(), 'bld_devtools_unrequire' );
	} else {
		update_user_meta( get_current_user_id(), 'bld_devtools_unrequire', time() + 8 * HOUR_IN_SECONDS );
	}
	wp_safe_redirect( wp_validate_redirect( isset( $_GET['back'] ) ? esc_url_raw( wp_unslash( $_GET['back'] ) ) : '', home_url( '/' ) ) );
	exit;
}

/**
 * Unrequire mode: no field is required, for this administrator only.
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_devtools_unrequire_form( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) || is_admin() && ! wp_doing_ajax() || ! bld_devtools_unrequire_active() ) {
		return $form;
	}
	foreach ( $form['fields'] as $field ) {
		$field->isRequired = false;
	}
	return $form;
}

/** The banner on every form while unrequire mode is on. */
function bld_devtools_unrequire_banner( $html, $form ) {
	if ( ! is_string( $html ) || is_admin() && ! wp_doing_ajax() || ! bld_devtools_unrequire_active() ) {
		return $html;
	}
	return '<div class="bld-devtools-unrequire" role="status" style="padding:.6em .8em;margin-bottom:1em;border:2px solid #d63638;background:#fcf0f1;color:#1d2327;">Required fields are switched off for you only (administrators). Use "Unrequire fields" in the toolbar to switch it back on.</div>' . $html;
}

/** The form ID of a live preview the current user may see, or 0. */
function bld_devtools_preview_id() {
	$id = isset( $_GET['bld_devtools_preview'] ) ? absint( $_GET['bld_devtools_preview'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- read only, checked by capability.
	if ( ! $id || is_admin() || ! bld_devtools_on( 'live_preview' ) || ! GFCommon::current_user_can_any( [ 'gravityforms_preview_forms', 'gravityforms_edit_forms' ] ) ) {
		return 0;
	}
	$form = GFAPI::get_form( $id );
	return is_array( $form ) ? $id : 0;
}

/** Live preview: never cached, never indexed. */
function bld_devtools_preview_headers() {
	if ( bld_devtools_preview_id() && ! headers_sent() ) {
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		header( 'X-Robots-Tag: noindex, nofollow' );
	}
}

/**
 * Live preview: the main query becomes one virtual page holding the form.
 *
 * @param mixed $posts Posts.
 * @param mixed $query Query.
 * @return mixed
 */
function bld_devtools_preview_posts( $posts, $query ) {
	$id = $query instanceof WP_Query && $query->is_main_query() ? bld_devtools_preview_id() : 0;
	if ( ! $id ) {
		return $posts;
	}
	$form = GFAPI::get_form( $id );
	$post = new WP_Post(
		(object) [
			'ID'             => -1 * $id - 1000,
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'post_title'     => 'Preview: ' . wp_strip_all_tags( (string) rgar( $form, 'title' ) ),
			'post_content'   => '[gravityform id="' . $id . '" title="false" description="true" ajax="true"]',
			'post_name'      => 'bld-devtools-preview',
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
			'filter'         => 'raw',
		]
	);
	$query->is_page     = true;
	$query->is_singular = true;
	$query->is_home     = false;
	$query->is_404      = false;
	$query->found_posts = 1;
	return [ $post ];
}
