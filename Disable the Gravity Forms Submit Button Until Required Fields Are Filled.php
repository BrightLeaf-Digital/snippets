<?php
/**
 * Disable the Gravity Forms Submit Button Until Required Fields Are Filled
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Grey out the Submit button, and the Next button of a multi-page form, until every required
 * field the visitor can see is filled in.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_UXLITE_2_FORMS`: IDs of the forms to apply it to, for example `[ 5, 9 ]`. Leave it
 *   empty to apply it to every form.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Open the form: Submit is greyed out. Fill in the last required field and it turns on.
 *   Click it while it is greyed out and the cursor goes to the first empty field, while
 *   screen readers hear "Fill in: Email, Phone."
 *
 * FEATURES:
 * - Counts only required fields that are showing: on the current page and not hidden by
 *   conditional logic. Checks again after every change and every conditional logic update.
 * - Knows field types: one ticked box is enough for checkboxes and radio buttons, every
 *   required part counts for names and addresses, and an uploaded file counts for uploads.
 * - The button stays reachable with the keyboard (aria-disabled, not disabled), so visitors
 *   can still find out why it is off.
 *
 * NOTES:
 * - A browser aid only. Gravity Forms still checks required fields on the server.
 * - Part of the Form UX Kit for Gravity Forms. It stands down on forms where that suite runs
 *   its "disable_submit" module.
 */

// === BEGIN CONFIG ===
/**
 * Forms to apply it to.
 *
 * @config gf_form[] Forms to apply it to; none checked means every form
 */
const BLD_UXLITE_2_FORMS = [];
// === END CONFIG ===

add_action(
	'init',
	static function () {
		add_action( 'gform_register_init_scripts', 'bld_uxlite_2_script', 10, 1 );
	},
	1
);

/**
 * Adds the script to the forms it applies to (gform_register_init_scripts).
 *
 * @param mixed $form Form.
 */
function bld_uxlite_2_script( $form ) {
	$form_id = (int) rgar( (array) $form, 'id' );
	$forms   = array_map( 'absint', (array) BLD_UXLITE_2_FORMS );
	if ( ! $form_id || ( $forms && ! in_array( $form_id, $forms, true ) ) ) {
		return;
	}
	if ( defined( 'BLD_UX_ACTIVE' ) && function_exists( 'bld_ux_module_enabled' ) && bld_ux_module_enabled( 'disable_submit', $form_id ) ) {
		return; // The suite runs this module on this form.
	}
	$script = '(() => {
		const formId = ' . $form_id . ';
		const form = document.getElementById(`gform_${formId}`);
		if (!form) { return; }
		const shown = (el) => !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
		const empty = (f) => {
			const inputs = [...f.querySelectorAll("input, select, textarea")].filter((i) => i.type !== "hidden" && !i.disabled && shown(i));
			if (!inputs.length) { return false; }
			const ticks = inputs.filter((i) => i.type === "checkbox" || i.type === "radio");
			if (ticks.length) { return !ticks.some((i) => i.checked); }
			const has = (i) => i.type === "file" ? i.files.length > 0 || !!f.querySelector(".ginput_preview") : String(i.value).trim() !== "";
			if (f.classList.contains("gfield--type-list")) { return !inputs.some(has); }
			const req = inputs.filter((i) => i.getAttribute("aria-required") === "true" || i.required);
			return !(req.length ? req : inputs).every(has);
		};
		const missing = () => [...form.querySelectorAll(".gfield_contains_required")].filter((f) => shown(f) && empty(f));
		const buttons = () => [...form.querySelectorAll(`#gform_submit_button_${formId}, .gform_next_button`)].filter(shown);
		let live = document.getElementById(`bld_uxlite_2_live_${formId}`);
		if (!live) {
			live = document.createElement("div");
			live.id = `bld_uxlite_2_live_${formId}`;
			live.className = "screen-reader-text";
			live.setAttribute("aria-live", "polite");
			form.prepend(live);
		}
		const check = () => {
			const off = missing().length > 0;
			buttons().forEach((b) => {
				b.classList.toggle("bld-uxlite-2-off", off);
				off ? b.setAttribute("aria-disabled", "true") : b.removeAttribute("aria-disabled");
			});
		};
		if (!document.getElementById("bld-uxlite-2-css")) {
			const css = document.createElement("style");
			css.id = "bld-uxlite-2-css";
			css.textContent = ".gform_wrapper .bld-uxlite-2-off{opacity:.55!important;cursor:not-allowed!important}";
			document.head.append(css);
		}
		window.bldUxlite2 = window.bldUxlite2 || {};
		if (!Object.keys(window.bldUxlite2).length && window.jQuery) {
			jQuery(document).on("gform_post_conditional_logic", (e, id) => { const run = window.bldUxlite2[Number(id)]; if (run) { run(); } });
		}
		window.bldUxlite2[formId] = check;
		if (!form.dataset.bldUxlite2) {
			form.dataset.bldUxlite2 = "1";
			form.addEventListener("input", check);
			form.addEventListener("change", check);
			form.addEventListener("click", (e) => {
				const b = e.target.closest(".bld-uxlite-2-off");
				if (!b || !form.contains(b)) { return; }
				e.preventDefault();
				e.stopImmediatePropagation();
				const list = missing();
				const first = list.length ? [...list[0].querySelectorAll("input, select, textarea")].find((i) => i.type !== "hidden" && shown(i)) : null;
				if (first) { first.focus(); }
				const names = list.map((f) => {
					const label = (f.querySelector(".gfield_label, legend") || f).cloneNode(true);
					label.querySelectorAll(".gfield_required").forEach((n) => n.remove());
					return label.textContent.trim();
				});
				live.textContent = names.length ? `Fill in: ${names.join(", ")}.` : "";
			}, true);
		}
		check();
	})();';
	GFFormDisplay::add_init_script( $form_id, 'bld_uxlite_2', GFFormDisplay::ON_PAGE_RENDER, $script );
}
