<?php
/**
 * Auto-Grow Paragraph Text Fields
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Paragraph Text boxes grow as people type, so long answers stay readable without a scroll bar
 * inside a small box, up to a maximum height.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_AUTOGROW_MAX_HEIGHT`: the tallest a box grows, in pixels. Default 480. Past that the box
 *   scrolls.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Nothing to set up: every Paragraph Text field on every form grows. To leave one field as it
 *   is, add the CSS class `bld-no-autogrow` to it (field settings > Appearance).
 *
 * FEATURES:
 * - Never shrinks below the size the field was given (small, medium or large).
 * - Uses the browser's own CSS `field-sizing: content` where it is supported, and a small script
 *   everywhere else.
 * - Works on multi-page forms, fields shown by conditional logic, values filled in by the page
 *   and forms re-rendered by AJAX.
 * - Also covers Post Body and Post Excerpt fields. Rich text (visual editor) fields keep their
 *   own editor.
 */

// === BEGIN CONFIG ===
/**
 * Maximum height.
 *
 * @config int Tallest height a Paragraph Text box grows to, in pixels
 */
const BLD_AUTOGROW_MAX_HEIGHT = 480;
// === END CONFIG ===

add_action(
	'init',
	static function () {
		add_action( 'gform_register_init_scripts', 'bld_autogrow_script', 10, 1 );
	},
	1
);

/**
 * Adds the auto-grow script to forms with paragraph boxes (gform_register_init_scripts).
 *
 * @param mixed $form Form.
 */
function bld_autogrow_script( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return;
	}
	$has = false;
	foreach ( $form['fields'] as $field ) {
		if ( in_array( $field->type, [ 'textarea', 'post_content', 'post_excerpt' ], true ) ) {
			$has = true;
			break;
		}
	}
	if ( ! $has ) {
		return;
	}
	$max    = max( 40, absint( BLD_AUTOGROW_MAX_HEIGHT ) );
	$script = '(() => {
		const form = document.getElementById("gform_' . (int) $form['id'] . '");
		if (!form) { return; }
		const max = ' . $max . ';
		const native = !!(window.CSS && CSS.supports && CSS.supports("field-sizing", "content"));
		if (!document.getElementById("bld-autogrow-css")) {
			const css = document.createElement("style");
			css.id = "bld-autogrow-css";
			css.textContent = ".gform_wrapper textarea.bld-autogrow{resize:vertical}.gform_wrapper textarea.bld-autogrow-native{field-sizing:content;height:auto!important;block-size:auto!important}";
			document.head.append(css);
		}
		const boxes = () => [...form.querySelectorAll(".gfield--type-textarea textarea, .gfield--type-post_content textarea, .gfield--type-post_excerpt textarea")]
			.filter((t) => !t.closest(".bld-no-autogrow") && !t.classList.contains("wp-editor-area"));
		// The size a box was given, read once it is on screen (hidden pages and fields measure 0).
		const ready = (t) => {
			if (t.dataset.bldAutogrowMin) { return true; }
			if (!t.offsetHeight) { return false; }
			t.dataset.bldAutogrowMin = String(Math.min(t.offsetHeight, max));
			t.style.minHeight = t.dataset.bldAutogrowMin + "px";
			t.style.maxHeight = max + "px";
			t.classList.add("bld-autogrow");
			if (native) {
				t.classList.add("bld-autogrow-native");
			} else {
				// The theme animates size changes, which would make the box measure its old size.
				t.style.setProperty("transition", "none", "important");
			}
			return true;
		};
		const grow = (t) => {
			if (!ready(t)) { return; }
			if (native) {
				t.style.overflowY = t.scrollHeight > t.clientHeight ? "auto" : "hidden";
				return;
			}
			const edges = t.offsetHeight - t.clientHeight;
			// A textarea with height auto sizes to its rows, not its text: measure from zero (min-height holds the floor).
			// The form theme sizes textareas with block-size, so the inline size has to win over it.
			t.style.setProperty("block-size", "0px", "important");
			const want = Math.max(t.scrollHeight + edges, Number(t.dataset.bldAutogrowMin));
			t.style.setProperty("block-size", Math.min(want, max) + "px", "important");
			t.style.overflowY = want > max ? "auto" : "hidden";
		};
		boxes().forEach(grow);
		if (!form.dataset.bldAutogrow) {
			form.dataset.bldAutogrow = "1";
			const on = (e) => { if (e.target.matches && e.target.matches("textarea") && boxes().includes(e.target)) { grow(e.target); } };
			form.addEventListener("input", on);
			form.addEventListener("change", on);
			form.addEventListener("focusin", on);
		}
		// Boxes on later pages or behind conditional logic are measured when they appear.
		window.bldAutogrow = window.bldAutogrow || {};
		if (!Object.keys(window.bldAutogrow).length && window.jQuery) {
			jQuery(document).on("gform_page_loaded gform_post_conditional_logic", (e, id) => { const run = window.bldAutogrow[Number(id)]; if (run) { run(); } });
		}
		window.bldAutogrow[' . (int) $form['id'] . '] = () => boxes().forEach(grow);
	})();';
	GFFormDisplay::add_init_script( (int) $form['id'], 'bld_autogrow', GFFormDisplay::ON_PAGE_RENDER, $script );
}
