<?php
/**
 * Show Field IDs Next to Labels in the Gravity Forms Editor
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-on delete
 *
 * GOAL:
 * Show each field's ID, and the IDs of its inputs, next to its label in the form editor, so
 * merge tags, conditional logic and code can be written without opening every field.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_DEVTOOLSLITE_1_DEFAULT_ON`: true shows the IDs to people who have not switched them
 *   off. False hides them until each person switches them on.
 * - `BLD_DEVTOOLSLITE_1_INPUT_IDS`: true also lists the input IDs of fields with several inputs,
 *   such as Name (1.3 First, 1.6 Last) or Address.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Open a form in the editor. The ID shows after each label.
 * - Click "Field IDs: on" in the toolbar at the top of the screen to hide them, and again to
 *   show them. Each person keeps their own choice.
 *
 * FEATURES:
 * - A per-person setting, not a site-wide one.
 * - Works in the normal editor view, not only the compact view.
 * - New, duplicated and changed fields show their IDs straight away.
 * - Double-click an ID to select it for copying.
 *
 * NOTES:
 * - Visitors never see the IDs: they are added only in the form editor.
 * - Part of the Form Builder Dev Tools suite. When the suite is installed with its field ID
 *   tool switched on, this snippet stands down. The suite adds one-click delete, page names,
 *   live preview and an admins-only unrequire mode.
 * - Deleting the snippet removes everyone's saved choice.
 */

// === BEGIN CONFIG ===
/**
 * Show the IDs to people who have not chosen.
 *
 * @config bool Show field IDs until each person switches them off
 */
const BLD_DEVTOOLSLITE_1_DEFAULT_ON = true;

/**
 * List input IDs of fields with several inputs.
 *
 * @config bool Also list input IDs such as 1.3 and 1.6
 */
const BLD_DEVTOOLSLITE_1_INPUT_IDS = true;
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else.
if ( isset( $snippet_id, $reason ) ) {
	delete_metadata( 'user', 0, 'bld_devtoolslite_1_on', '', true );
}
// END GOCSM DELETE

add_action(
	'init',
	static function () {
		if ( defined( 'BLD_DEVTOOLS_ACTIVE' ) && function_exists( 'bld_devtools_module_enabled' ) && bld_devtools_module_enabled( 'field_ids' ) ) {
			return;
		}
		if ( ! class_exists( 'GFForms' ) || ! is_admin() ) {
			return;
		}
		add_filter( 'gform_field_content', 'bld_devtoolslite_1_badge', 10, 2 );
		add_action( 'wp_ajax_bld_devtoolslite_1_toggle', 'bld_devtoolslite_1_toggle' );
		add_action( 'admin_bar_menu', 'bld_devtoolslite_1_bar', 100 );
		add_filter( 'admin_body_class', 'bld_devtoolslite_1_body_class' );
		add_action( 'admin_head', 'bld_devtoolslite_1_assets' );
	},
	1
);

/** Whether the current person is on the form editor and may edit forms. */
function bld_devtoolslite_1_on_editor() {
	return 'form_editor' === GFForms::get_page() && GFCommon::current_user_can_any( 'gravityforms_edit_forms' );
}

/** The current person's choice, or the default. */
function bld_devtoolslite_1_is_on() {
	$saved = get_user_meta( get_current_user_id(), 'bld_devtoolslite_1_on', true );
	return '' === $saved ? (bool) BLD_DEVTOOLSLITE_1_DEFAULT_ON : '1' === $saved;
}

/**
 * Adds the ID badge to a field's label in the editor. Always added; CSS shows or hides it.
 *
 * @param mixed $content Field markup.
 * @param mixed $field   Field.
 * @return mixed
 */
function bld_devtoolslite_1_badge( $content, $field ) {
	// The submit button is a field in the editor too, but its ID is never used.
	if ( ! is_string( $content ) || ! is_object( $field ) || 'submit' === $field->type || ! GFCommon::is_form_editor() ) {
		return $content;
	}
	$text = 'ID ' . absint( $field->id );
	if ( BLD_DEVTOOLSLITE_1_INPUT_IDS && is_array( $field->inputs ) ) {
		$inputs = [];
		foreach ( $field->inputs as $input ) {
			if ( is_array( $input ) && empty( $input['isHidden'] ) && isset( $input['id'] ) ) {
				$name     = (string) ( rgar( $input, 'customLabel' ) ? $input['customLabel'] : rgar( $input, 'label' ) );
				$inputs[] = trim( preg_replace( '/[^0-9.]/', '', (string) $input['id'] ) . ' ' . $name );
			}
		}
		if ( $inputs ) {
			$text .= ': ' . implode( ', ', $inputs );
		}
	}
	$badge = '<code class="bld-devtoolslite-1-id">' . esc_html( $text ) . '</code>';
	// After the label text and required mark, inside the label, so typing a new label keeps it.
	$out = preg_replace( '/gform-field-label__text.*?(?=<\/(?:label|legend)>)/s', '$0' . str_replace( [ '\\', '$' ], [ '\\\\', '\\$' ], $badge ), $content, 1, $count );
	return ( $count && is_string( $out ) ) ? $out : '<div class="bld-devtoolslite-1-row">' . $badge . '</div>' . $content;
}

/** Saves the current person's choice. */
function bld_devtoolslite_1_toggle() {
	check_ajax_referer( 'bld_devtoolslite_1', 'nonce' );
	if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_forms' ) ) {
		wp_send_json_error( null, 403 );
	}
	$on = isset( $_POST['on'] ) && '1' === sanitize_key( wp_unslash( $_POST['on'] ) );
	update_user_meta( get_current_user_id(), 'bld_devtoolslite_1_on', $on ? '1' : '0' );
	wp_send_json_success( [ 'on' => $on ] );
}

/**
 * Adds the on/off switch to the toolbar on the form editor.
 *
 * @param mixed $bar Admin bar.
 * @return void
 */
function bld_devtoolslite_1_bar( $bar ) {
	if ( ! $bar instanceof WP_Admin_Bar || ! bld_devtoolslite_1_on_editor() ) {
		return;
	}
	$bar->add_node(
		[
			'id'    => 'bld-devtoolslite-1',
			'title' => bld_devtoolslite_1_is_on() ? 'Field IDs: on' : 'Field IDs: off',
			'href'  => '#',
			'meta'  => [ 'title' => 'Show or hide field IDs in the form editor' ],
		]
	);
}

/**
 * Marks the editor page when IDs are on.
 *
 * @param mixed $classes Body classes.
 * @return mixed
 */
function bld_devtoolslite_1_body_class( $classes ) {
	if ( is_string( $classes ) && bld_devtoolslite_1_on_editor() && bld_devtoolslite_1_is_on() ) {
		$classes .= ' bld-devtoolslite-1-on';
	}
	return $classes;
}

/** Styles and the switch script, on the form editor only. */
function bld_devtoolslite_1_assets() {
	if ( ! bld_devtoolslite_1_on_editor() ) {
		return;
	}
	$cfg = wp_json_encode( [ 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'bld_devtoolslite_1' ) ] );
	?>
	<style>
	.bld-devtoolslite-1-id{display:none}
	body.bld-devtoolslite-1-on .bld-devtoolslite-1-id{display:inline-block;margin-inline-start:.5em;padding:0 .4em;border-radius:3px;background:#f0f0f1;color:#1d2327;font:600 11px/1.7 Menlo,Consolas,monospace;vertical-align:middle;user-select:all}
	body.bld-devtoolslite-1-on .bld-devtoolslite-1-row{margin-block-end:.25em}
	</style>
	<script>
	document.addEventListener('DOMContentLoaded', () => {
		const cfg = <?php echo $cfg; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON from wp_json_encode. ?>;
		const link = document.querySelector('#wp-admin-bar-bld-devtoolslite-1 > a');
		if (!link) { return; }
		link.setAttribute('role', 'button');
		const show = (on) => {
			document.body.classList.toggle('bld-devtoolslite-1-on', on);
			link.textContent = on ? 'Field IDs: on' : 'Field IDs: off';
			link.setAttribute('aria-pressed', on ? 'true' : 'false');
		};
		show(document.body.classList.contains('bld-devtoolslite-1-on'));
		link.addEventListener('click', async (event) => {
			event.preventDefault();
			const on = !document.body.classList.contains('bld-devtoolslite-1-on');
			show(on);
			try {
				const body = new URLSearchParams({ action: 'bld_devtoolslite_1_toggle', nonce: cfg.nonce, on: on ? '1' : '0' });
				const response = await fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body });
				if (!response.ok) { throw new Error(String(response.status)); }
			} catch (error) {
				show(!on);
			}
		});
	});
	</script>
	<?php
}
