<?php
/**
 * Focus the First Error After Gravity Forms Validation
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * When a submission has errors, put the cursor in the first field that needs fixing and read
 * out every error, so nobody has to hunt down a long form for the red text.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_UXLITE_1_FORMS`: IDs of the forms to apply it to, for example `[ 5, 9 ]`. Leave it
 *   empty to apply it to every form.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Submit a form with an empty required Email and a bad Phone: the page shows the list of
 *   both errors, screen readers read it out, and the cursor lands in the Email field.
 *
 * FEATURES:
 * - Turns on Gravity Forms' own error summary (a list linking to each field), which Gravity
 *   Forms announces to screen readers when it appears.
 * - Moves focus to the first field with an error, after Gravity Forms has shown the summary,
 *   and scrolls it into view. Works with AJAX forms, multi-page forms and conditional logic.
 *
 * NOTES:
 * - Part of the Form UX Kit for Gravity Forms, which adds a dozen more behaviours as switches
 *   in each form's settings. It stands down on forms where that suite runs its "error_focus"
 *   module.
 */

// === BEGIN CONFIG ===
/**
 * Forms to apply it to.
 *
 * @config gf_form[] Forms to apply it to; none checked means every form
 */
const BLD_UXLITE_1_FORMS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		add_filter( 'gform_pre_render', 'bld_uxlite_1_summary', 10, 1 );
		add_action( 'gform_register_init_scripts', 'bld_uxlite_1_script', 10, 1 );
	},
	1
);

/**
 * Whether the lite runs on a form.
 *
 * @param int $form_id Form ID.
 * @return bool
 */
function bld_uxlite_1_applies( $form_id ) {
	if ( defined( 'BLD_UX_ACTIVE' ) && function_exists( 'bld_ux_module_enabled' ) && bld_ux_module_enabled( 'error_focus', $form_id ) ) {
		return false; // The suite runs this module on this form.
	}
	$forms = array_map( 'absint', (array) BLD_UXLITE_1_FORMS );
	return ! $forms || in_array( (int) $form_id, $forms, true );
}

/**
 * Turns on the Gravity Forms error summary (gform_pre_render).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_uxlite_1_summary( $form ) {
	if ( is_array( $form ) && bld_uxlite_1_applies( (int) rgar( $form, 'id' ) ) ) {
		$form['validationSummary'] = true;
	}
	return $form;
}

/**
 * Adds the focus script (gform_register_init_scripts).
 *
 * @param mixed $form Form.
 */
function bld_uxlite_1_script( $form ) {
	if ( ! is_array( $form ) || ! bld_uxlite_1_applies( (int) rgar( $form, 'id' ) ) ) {
		return;
	}
	$script = '(() => {
		const form = document.getElementById("gform_' . (int) $form['id'] . '");
		const shown = (el) => !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
		const field = form ? [...form.querySelectorAll(".gfield_error")].find(shown) : null;
		if (!field) { return; }
		const control = [...field.querySelectorAll("input, select, textarea, button")]
			.find((el) => el.type !== "hidden" && !el.disabled && shown(el));
		if (!control) { return; }
		// Gravity Forms focuses its summary first (timeout 0); the field takes focus after it.
		setTimeout(() => {
			control.focus({ preventScroll: true });
			field.scrollIntoView({ block: "center", behavior: matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth" });
		}, 150);
	})();';
	GFFormDisplay::add_init_script( (int) $form['id'], 'bld_uxlite_1', GFFormDisplay::ON_PAGE_RENDER, $script );
}
