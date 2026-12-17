<?php
/**
 * Form UX Kit for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * The small fixes that make long and multi-page Gravity Forms easier to fill in, as switches in
 * each form's settings instead of a pasted script per form: focus on the first error, a
 * greyed-out Submit until required fields are done, page skipping, submit from any page, step
 * labels, a loading indicator, better mobile keyboards and more.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_UX_CAPABILITY`: who can change a form's UX settings. Default `gravityforms_edit_forms`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Open a form, then Settings > UX. Switch on the behaviours you want and save. Settings are
 *   saved in the form, so they export and import with it.
 *
 * FEATURES:
 * - First error: turns on Gravity Forms' error summary (read out to screen readers) and puts
 *   the cursor in the first field with an error.
 * - Submit and Next wait for required fields: greyed out (aria-disabled, still reachable with
 *   the keyboard) until the required fields showing on the page are filled; clicking names what
 *   is missing. Checks again after conditional logic.
 * - Skip pages by field value: "on page 2, when Type is Personal, go to page 4". Worked out on
 *   the server. Going back returns to the last page visited, required fields on skipped pages
 *   do not block the final submit, and their values are not saved.
 * - Submit from any page: a Submit button next to Next. Gravity Forms still checks every page
 *   and opens the first page with an error.
 * - Step labels: letters (A, B, C) instead of numbers, and your own name for each step.
 * - Navigation buttons on one line.
 * - Loading indicator while the form is sent: button text, spinner or a cover over the form,
 *   announced to screen readers.
 * - Enter moves to the next field instead of sending the form (not in paragraph fields).
 * - Number keyboard on phones for number, quantity and phone fields.
 * - Website fields get https:// when it is missing, in the page and again on the server.
 * - Keep values when hidden: a field hidden by conditional logic keeps its value if it comes
 *   back. Gravity Forms still saves only fields that are showing.
 * - Scroll to the confirmation and move focus to it after sending.
 *
 * FILTERS:
 * Turn behaviours on or off in code, per form (keys are listed in bld_ux_modules()):
 *
 *     add_filter( 'bld_ux_behaviours', function ( $on, $form ) {
 *         $on['enter_next'] = false;
 *         return $on;
 *     }, 10, 2 );
 *
 * NOTES:
 * - Replaces the library snippet "Scroll to the Gravity Forms Confirmation Message"; use one or
 *   the other.
 * - Lite singles that stand down on forms where this suite runs their behaviour: Focus the
 *   First Error After Gravity Forms Validation (error_focus) and Disable the Gravity Forms
 *   Submit Button Until Required Fields Are Filled (disable_submit).
 * - Each form's UX settings are saved in the form. Deleting the snippet leaves them there, where
 *   they do nothing; installing it again brings them back.
 */

// === BEGIN CONFIG ===
/**
 * Who can change a form's UX settings.
 *
 * @config string Capability needed to change a form's UX settings
 */
const BLD_UX_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

if ( ! defined( 'BLD_UX_ACTIVE' ) ) {
	define( 'BLD_UX_ACTIVE', true );
}

/**
 * The behaviours, with their labels.
 *
 * @return array<string, string>
 */
function bld_ux_modules() {
	return [
		'error_focus'         => 'Focus the first error and list all errors',
		'disable_submit'      => 'Grey out Submit and Next until required fields are filled',
		'skip_pages'          => 'Skip pages by field value',
		'submit_any_page'     => 'Submit from any page',
		'page_steps'          => 'Step letters and labels',
		'inline_nav'          => 'Navigation buttons on one line',
		'loading'             => 'Loading indicator while sending',
		'enter_next'          => 'Enter moves to the next field',
		'numeric_keyboard'    => 'Number keyboard on phones',
		'auto_https'          => 'Add https:// to website fields',
		'keep_values'         => 'Keep values when hidden',
		'scroll_confirmation' => 'Scroll to the confirmation',
	];
}

/**
 * Whether the suite runs a behaviour. The lite singles ask, with their form, and stand down.
 *
 * @param string $slug    Behaviour key.
 * @param int    $form_id Form ID; 0 asks whether the suite has the behaviour at all.
 * @return bool
 */
function bld_ux_module_enabled( $slug, $form_id = 0 ) {
	if ( ! isset( bld_ux_modules()[ $slug ] ) ) {
		return false;
	}
	if ( ! $form_id ) {
		return true;
	}
	$form = class_exists( 'GFAPI' ) ? GFAPI::get_form( (int) $form_id ) : null;
	return is_array( $form ) && ! empty( bld_ux_on( $form )[ $slug ] );
}

/**
 * A form's UX settings, cleaned and with defaults.
 *
 * @param mixed $form Form.
 * @return array
 */
function bld_ux_config( $form ) {
	$raw     = is_array( $form ) && is_array( $form['bld_ux'] ?? null ) ? $form['bld_ux'] : [];
	$modules = [];
	foreach ( array_keys( bld_ux_modules() ) as $slug ) {
		$modules[ $slug ] = ! empty( $raw['modules'][ $slug ] );
	}
	$skips = [];
	foreach ( (array) ( $raw['skips'] ?? [] ) as $skip ) {
		$from = absint( $skip['from'] ?? 0 );
		$to   = absint( $skip['to'] ?? 0 );
		$fld  = preg_replace( '/[^0-9.]/', '', (string) ( $skip['field'] ?? '' ) );
		$op   = (string) ( $skip['op'] ?? 'is' );
		if ( $from && $to > $from && '' !== $fld && in_array( $op, [ 'is', 'isnot', 'contains', '>', '<' ], true ) ) {
			$skips[] = [ 'from' => $from, 'field' => $fld, 'op' => $op, 'value' => sanitize_text_field( (string) ( $skip['value'] ?? '' ) ), 'to' => $to ];
		}
	}
	$labels = [];
	foreach ( (array) ( $raw['labels'] ?? [] ) as $page => $label ) {
		if ( absint( $page ) && '' !== trim( (string) $label ) ) {
			$labels[ absint( $page ) ] = sanitize_text_field( (string) $label );
		}
	}
	return [
		'modules' => $modules,
		'skips'   => $skips,
		'letters' => ! empty( $raw['letters'] ),
		'labels'  => $labels,
		'loading' => in_array( $raw['loading'] ?? '', [ 'text', 'spinner', 'overlay' ], true ) ? $raw['loading'] : 'text',
		'sending' => '' !== trim( (string) ( $raw['sending'] ?? '' ) ) ? sanitize_text_field( (string) $raw['sending'] ) : 'Sending...',
	];
}

/**
 * The behaviours that run on a form, after the bld_ux_behaviours filter.
 *
 * @param array $form Form.
 * @return array<string, bool>
 */
function bld_ux_on( $form ) {
	$on  = bld_ux_config( $form )['modules'];
	$out = apply_filters( 'bld_ux_behaviours', $on, $form );
	return is_array( $out ) ? array_map( 'boolval', array_intersect_key( $out + $on, $on ) ) : $on;
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gform_form_settings_menu', 'bld_ux_menu', 10, 2 );
		add_action( 'gform_form_settings_page_bld_ux', 'bld_ux_page' );
		add_action( 'admin_post_bld_ux_save', 'bld_ux_save' );
		add_filter( 'gform_pre_render', 'bld_ux_pre_render', 10, 1 );
		add_action( 'gform_register_init_scripts', 'bld_ux_script', 10, 1 );
		add_filter( 'gform_get_form_filter', 'bld_ux_style', 10, 2 );
		add_filter( 'gform_target_page', 'bld_ux_target_page', 10, 3 );
		add_filter( 'gform_field_validation', 'bld_ux_skipped_valid', 20, 4 );
		add_filter( 'gform_save_field_value', 'bld_ux_skipped_value', 10, 4 );
		add_action( 'gform_pre_validation', 'bld_ux_https', 10, 1 );
		add_filter( 'gform_field_content', 'bld_ux_keyboard', 10, 2 );
		add_filter( 'gform_next_button', 'bld_ux_submit_here', 10, 2 );
		add_filter( 'gform_confirmation_anchor', 'bld_ux_anchor', 10, 2 );
	},
	1
);

// ---------------------------------------------------------------- Server-side behaviours.

/**
 * Error summary on, and custom step labels (gform_pre_render).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_ux_pre_render( $form ) {
	if ( ! is_array( $form ) ) {
		return $form;
	}
	$on = bld_ux_on( $form );
	if ( $on['error_focus'] ) {
		$form['validationSummary'] = true;
	}
	if ( $on['page_steps'] && isset( $form['pagination']['pages'] ) && is_array( $form['pagination']['pages'] ) ) {
		foreach ( bld_ux_config( $form )['labels'] as $page => $label ) {
			if ( array_key_exists( $page - 1, $form['pagination']['pages'] ) ) {
				$form['pagination']['pages'][ $page - 1 ] = $label;
			}
		}
	}
	return $form;
}

/**
 * The pages a visitor goes through with the values submitted so far, in order.
 *
 * @param array $form Form.
 * @return int[]
 */
function bld_ux_path( $form ) {
	static $memo = [];
	$cfg  = bld_ux_config( $form );
	$last = (int) GFFormDisplay::get_max_page_number( $form );
	$key  = (int) $form['id'] . ':' . md5( wp_json_encode( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification -- read only, to reuse the result within a request.
	if ( isset( $memo[ $key ] ) ) {
		return $memo[ $key ];
	}
	$path = [];
	$page = 1;
	while ( $page >= 1 && $page <= $last && ! in_array( $page, $path, true ) ) {
		$path[] = $page;
		$next   = $page + 1;
		foreach ( $cfg['skips'] as $skip ) {
			if ( $skip['from'] === $page && bld_ux_matches( $form, $skip['field'], $skip['op'], $skip['value'] ) ) {
				$next = $skip['to'];
				break;
			}
		}
		while ( $next <= $last && GFFormsModel::is_page_hidden( $form, $next, [] ) ) {
			++$next;
		}
		$page = $next;
	}
	return $memo[ $key ] = $path;
}

/**
 * Whether a submitted field value meets a condition. Hidden fields never match.
 *
 * @param array  $form  Form.
 * @param string $field Field ID.
 * @param string $op    Operator.
 * @param string $value Value to compare with.
 * @return bool
 */
function bld_ux_matches( $form, $field, $op, $value ) {
	$source = GFFormsModel::get_field( $form, $field );
	if ( ! $source || GFFormsModel::is_field_hidden( $form, $source, [] ) ) {
		return false;
	}
	return GFCommon::evaluate_conditional_logic( [ 'logicType' => 'all', 'rules' => [ [ 'fieldId' => $field, 'operator' => $op, 'value' => $value ] ] ], $form, [] );
}

/**
 * Sends the visitor past skipped pages, forward and back (gform_target_page).
 *
 * @param mixed $target  Page Gravity Forms would open.
 * @param mixed $form    Form.
 * @param mixed $current Page that was submitted.
 * @return mixed
 */
function bld_ux_target_page( $target, $form, $current ) {
	if ( ! is_array( $form ) || ! bld_ux_on( $form )['skip_pages'] || ! $target ) {
		return $target;
	}
	$path = bld_ux_path( $form );
	if ( $target > $current ) { // Next: the page after the current one on the path.
		$at = array_search( (int) $current, $path, true );
		return false !== $at && isset( $path[ $at + 1 ] ) ? $path[ $at + 1 ] : ( false === $at ? $target : 0 );
	}
	$back = array_values( array_filter( $path, static fn( $p ) => $p <= (int) $target ) ); // Previous: the last visited page.
	return $back ? end( $back ) : $target;
}

/**
 * Whether a field is on a page the visitor skipped, on the final submit.
 *
 * @param array    $form  Form.
 * @param GF_Field $field Field.
 * @return bool
 */
function bld_ux_is_skipped( $form, $field ) {
	if ( ! bld_ux_on( $form )['skip_pages'] || ! bld_ux_config( $form )['skips'] || 0 !== absint( rgpost( 'gform_target_page_number_' . $form['id'] ) ) ) {
		return false;
	}
	return ! in_array( max( 1, (int) $field->pageNumber ), bld_ux_path( $form ), true );
}

/**
 * Fields on skipped pages pass validation (gform_field_validation).
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_ux_skipped_valid( $result, $value, $form, $field ) {
	if ( is_array( $result ) && empty( $result['is_valid'] ) && is_array( $form ) && is_object( $field ) && bld_ux_is_skipped( $form, $field ) ) {
		return [ 'is_valid' => true, 'message' => '' ];
	}
	return $result;
}

/**
 * Values on skipped pages are not saved (gform_save_field_value).
 *
 * @param mixed $value Value.
 * @param mixed $entry Entry.
 * @param mixed $field Field.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_ux_skipped_value( $value, $entry, $field, $form ) {
	return is_array( $form ) && is_object( $field ) && bld_ux_is_skipped( $form, $field ) ? '' : $value;
}

/**
 * Adds https:// to website values that lack a scheme, before validation (gform_pre_validation).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_ux_https( $form ) {
	if ( ! is_array( $form ) || ! bld_ux_on( $form )['auto_https'] ) {
		return $form;
	}
	foreach ( $form['fields'] as $field ) {
		$key = 'input_' . $field->id;
		if ( 'website' === $field->get_input_type() && isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- Gravity Forms handles the submission.
			$value = trim( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- cleaned by Gravity Forms' own website validation next.
			if ( '' !== $value && ! preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $value ) && preg_match( '#^[^\s/]+\.[^\s/]+#', $value ) ) {
				$_POST[ $key ] = wp_slash( 'https://' . ltrim( $value, '/' ) ); // Slashed like the rest of $_POST.
			}
		}
	}
	return $form;
}

/**
 * Number keyboards on phones (gform_field_content).
 *
 * @param mixed $content Field markup.
 * @param mixed $field   Field.
 * @return mixed
 */
function bld_ux_keyboard( $content, $field ) {
	if ( ! is_string( $content ) || ! is_object( $field ) || is_admin() ) {
		return $content;
	}
	$mode = [ 'number' => 'decimal', 'quantity' => 'decimal', 'phone' => 'tel' ][ $field->type ] ?? '';
	$form = $mode ? GFAPI::get_form( (int) $field->formId ) : null;
	if ( ! is_array( $form ) || ! bld_ux_on( $form )['numeric_keyboard'] ) {
		return $content;
	}
	return preg_replace_callback(
		"/<input\\b(?![^>]*\\binputmode=)[^>]*\\bname='input_{$field->id}(?:\\.\\d+)?'[^>]*>/",
		static fn( $m ) => preg_replace( '/^<input\b/', "<input inputmode='{$mode}'", $m[0] ),
		$content
	);
}

/**
 * Adds a Submit button beside Next (gform_next_button).
 *
 * @param mixed $button Next button markup.
 * @param mixed $form   Form.
 * @return mixed
 */
function bld_ux_submit_here( $button, $form ) {
	if ( ! is_string( $button ) || ! is_array( $form ) || ! bld_ux_on( $form )['submit_any_page'] ) {
		return $button;
	}
	$label = (string) rgars( $form, 'button/text' ) ?: 'Submit';
	return $button . ' <button type="button" class="gform_button button gform-theme-button bld-ux-submit-here" data-bld-form="' . (int) $form['id'] . '">' . esc_html( $label ) . '</button>';
}

/**
 * Scroll to the confirmation (gform_confirmation_anchor).
 *
 * @param mixed $anchor Whether to add the anchor.
 * @param mixed $form   Form.
 * @return mixed
 */
function bld_ux_anchor( $anchor, $form ) {
	return is_array( $form ) && bld_ux_on( $form )['scroll_confirmation'] ? true : $anchor;
}

// ---------------------------------------------------------------- Browser behaviours.

/**
 * Scoped styles for the form (gform_get_form_filter).
 *
 * @param mixed $html Form markup.
 * @param mixed $form Form.
 * @return mixed
 */
function bld_ux_style( $html, $form ) {
	if ( ! is_string( $html ) || ! is_array( $form ) ) {
		return $html;
	}
	$on  = bld_ux_on( $form );
	$id  = '#gform_wrapper_' . (int) $form['id'];
	$css = '';
	if ( $on['disable_submit'] ) {
		$css .= "{$id} .bld-ux-off{opacity:.55!important;cursor:not-allowed!important}";
	}
	if ( $on['inline_nav'] ) {
		$css .= "{$id} .gform_page_footer,{$id} .gform_footer{display:flex;flex-wrap:wrap;align-items:center;gap:.5rem}{$id} .gform_page_footer>*,{$id} .gform_footer>*{margin:0}";
	}
	if ( $on['loading'] ) {
		$css .= "{$id}{position:relative}{$id} .bld-ux-cover{position:absolute;inset:0;background:rgba(255,255,255,.7);display:flex;align-items:center;justify-content:center;z-index:5}"
			. "{$id} .bld-ux-spin{width:2rem;height:2rem;border:.25rem solid #ccc;border-top-color:#333;border-radius:50%;animation:bld-ux-spin 1s linear infinite}"
			. '@keyframes bld-ux-spin{to{transform:rotate(360deg)}}@media (prefers-reduced-motion:reduce){.bld-ux-spin{animation:none}}';
	}
	return '' === $css ? $html : $html . '<style>' . $css . '</style>';
}

/**
 * Adds one script with the form's browser behaviours (gform_register_init_scripts).
 *
 * @param mixed $form Form.
 */
function bld_ux_script( $form ) {
	if ( ! is_array( $form ) ) {
		return;
	}
	$on  = bld_ux_on( $form );
	$cfg = bld_ux_config( $form );
	$js  = [];
	if ( $on['error_focus'] ) {
		$js[] = 'const bad = [...form.querySelectorAll(".gfield_error")].find(shown);
		const ctl = bad ? [...bad.querySelectorAll("input, select, textarea, button")].find((el) => el.type !== "hidden" && !el.disabled && shown(el)) : null;
		if (ctl) { setTimeout(() => { ctl.focus({ preventScroll: true }); bad.scrollIntoView({ block: "center", behavior: calm ? "auto" : "smooth" }); }, 150); }';
	}
	if ( $on['disable_submit'] ) {
		$js[] = 'const empty = (f) => {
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
		const check = () => {
			const off = missing().length > 0;
			[...form.querySelectorAll(`#gform_submit_button_${formId}, .gform_next_button, .bld-ux-submit-here`)].filter(shown).forEach((b) => {
				b.classList.toggle("bld-ux-off", off);
				off ? b.setAttribute("aria-disabled", "true") : b.removeAttribute("aria-disabled");
			});
		};
		bldUx.checks[formId] = check;
		if (fresh) {
			form.addEventListener("input", check);
			form.addEventListener("change", check);
			form.addEventListener("click", (e) => {
				const b = e.target.closest(".bld-ux-off");
				if (!b || !form.contains(b)) { return; }
				e.preventDefault();
				e.stopImmediatePropagation();
				const list = missing();
				const first = list.length ? [...list[0].querySelectorAll("input, select, textarea")].find((i) => i.type !== "hidden" && shown(i)) : null;
				if (first) { first.focus(); }
				live.textContent = list.length ? "Fill in: " + list.map((f) => { const l = (f.querySelector(".gfield_label, legend") || f).cloneNode(true); l.querySelectorAll(".gfield_required").forEach((n) => n.remove()); return l.textContent.trim(); }).join(", ") + "." : "";
			}, true);
		}
		check();';
	}
	if ( $on['submit_any_page'] ) {
		$js[] = 'if (fresh) {
			form.addEventListener("click", (e) => {
				const b = e.target.closest(".bld-ux-submit-here");
				if (!b || e.defaultPrevented) { return; }
				e.preventDefault();
				const target = document.getElementById(`gform_target_page_number_${formId}`);
				if (target) { target.value = "0"; }
				const final = document.getElementById(`gform_submit_button_${formId}`);
				if (final) { final.click(); }
			});
		}';
	}
	if ( $on['page_steps'] && $cfg['letters'] ) {
		$js[] = 'const letter = (n) => String.fromCharCode(64 + Number(n));
		const wrap = document.getElementById(`gform_wrapper_${formId}`) || form;
		// Gravity Forms renumbers the steps whenever pages show or hide; turn its numbers into letters each time.
		const relabel = () => wrap.querySelectorAll(".gf_step_number, .gf_step_current_page, .gf_step_page_count").forEach((el) => {
			const t = el.textContent.trim();
			if (/^\\d+$/.test(t)) { el.textContent = letter(t); }
		});
		wrap.querySelectorAll(".gf_page_steps, .gf_progressbar_wrapper").forEach((box) => new MutationObserver(relabel).observe(box, { subtree: true, childList: true, characterData: true }));
		relabel();';
	}
	if ( $on['loading'] ) {
		$js[] = 'const style = ' . wp_json_encode( $cfg['loading'] ) . ', sending = ' . wp_json_encode( $cfg['sending'] ) . ';
		const busy = (on) => {
			const wrap = document.getElementById(`gform_wrapper_${formId}`);
			if (!wrap) { return; }
			form.setAttribute("aria-busy", on ? "true" : "false");
			wrap.querySelectorAll(".bld-ux-cover, .bld-ux-spin-inline").forEach((n) => n.remove());
			if (!on) { return; }
			live.textContent = sending;
			if (style === "overlay") {
				const cover = document.createElement("div");
				cover.className = "bld-ux-cover";
				cover.innerHTML = "<span class=\"bld-ux-spin\" aria-hidden=\"true\"></span>";
				wrap.append(cover);
			} else {
				const btn = wrap.querySelector(`#gform_submit_button_${formId}:not([style*=\"display: none\"]), .gform_page:not([style*=\"display: none\"]) .gform_next_button`);
				if (btn && style === "text") { btn.dataset.bldUxLabel = btn.value || btn.textContent; if (btn.tagName === "INPUT") { btn.value = sending; } else { btn.textContent = sending; } }
				if (btn && style === "spinner") { const s = document.createElement("span"); s.className = "bld-ux-spin bld-ux-spin-inline"; s.setAttribute("aria-hidden", "true"); btn.after(s); }
			}
		};
		bldUx.busy[formId] = busy;
		busy(false); // A re-rendered form (errors, next page) starts idle.
		if (fresh) {
			form.addEventListener("submit", () => busy(true));
			// Capture phase: Gravity Forms 3 cancels the click itself and sends with fetch. A greyed-out
			// button never gets here (the disable check stops the event first).
			form.addEventListener("click", (e) => {
				const b = e.target.closest(`#gform_submit_button_${formId}, .gform_next_button, .gform_previous_button`);
				if (b) { setTimeout(() => busy(true), 0); }
			}, true);
		}';
	}
	if ( $on['enter_next'] ) {
		$js[] = 'if (fresh) {
			form.addEventListener("keydown", (e) => {
				const t = e.target;
				if (e.key !== "Enter" || e.isComposing || !t.matches("input") || ["submit", "button", "checkbox", "radio", "file", "image", "reset"].includes(t.type)) { return; }
				e.preventDefault();
				const all = [...form.querySelectorAll("input, select, textarea")].filter((el) => el.type !== "hidden" && !el.disabled && shown(el));
				const next = all[all.indexOf(t) + 1];
				if (next) { next.focus(); }
			}, true);
		}';
	}
	if ( $on['auto_https'] ) {
		$js[] = 'if (fresh) {
			form.addEventListener("blur", (e) => {
				const t = e.target;
				if (!t.matches || !t.matches(".gfield--type-website input, input[type=url]")) { return; }
				const v = t.value.trim();
				if (v !== "" && !/^[a-z][a-z0-9+.-]*:/i.test(v) && /^[^\s/]+\.[^\s/]+/.test(v)) { t.value = "https://" + v.replace(/^\/+/, ""); }
			}, true);
		}';
	}
	if ( $on['keep_values'] ) {
		$js[] = 'bldUx.keep[formId] = true;';
	}
	if ( $on['scroll_confirmation'] ) {
		$js[] = 'bldUx.confirm[formId] = true;';
	}
	if ( ! $js ) {
		return;
	}
	$script = '(() => {
		const formId = ' . (int) $form['id'] . ';
		const form = document.getElementById(`gform_${formId}`);
		if (!form) { return; }
		const shown = (el) => !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
		const calm = window.matchMedia && matchMedia("(prefers-reduced-motion: reduce)").matches;
		const fresh = !form.dataset.bldUx;
		form.dataset.bldUx = "1";
		const bldUx = window.bldUx = window.bldUx || { checks: {}, busy: {}, keep: {}, confirm: {}, bound: false };
		let live = document.getElementById(`bld_ux_live_${formId}`);
		if (!live) {
			live = document.createElement("div");
			live.id = `bld_ux_live_${formId}`;
			live.className = "screen-reader-text";
			live.setAttribute("aria-live", "polite");
			form.prepend(live);
		}
		if (!bldUx.bound) {
			bldUx.bound = true;
			const seen = (id) => {
				const box = document.getElementById(`gform_confirmation_message_${id}`) || document.getElementById(`gform_confirmation_wrapper_${id}`);
				if (!box) { return; }
				box.setAttribute("tabindex", "-1");
				box.focus({ preventScroll: true });
				box.scrollIntoView({ block: "start", behavior: window.matchMedia && matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth" });
			};
			if (window.jQuery) {
				jQuery(document).on("gform_post_conditional_logic", (e, id) => { const run = bldUx.checks[Number(id)]; if (run) { run(); } });
				jQuery(document).on("gform_confirmation_loaded", (e, id) => { if (bldUx.confirm[Number(id)]) { setTimeout(() => seen(Number(id)), 100); } });
			}
			document.addEventListener("gform/ajax/post_ajax_submission", () => setTimeout(() => Object.keys(bldUx.confirm).forEach((id) => seen(id)), 150));
			document.addEventListener("gform/submission/submission_aborted", () => Object.values(bldUx.busy).forEach((run) => run(false)));
			if (window.gform && gform.addFilter) {
				gform.addFilter("gform_reset_pre_conditional_logic_field_action", (reset, id) => bldUx.keep[Number(id)] ? false : reset);
			}
		}
		' . implode( "\n\t\t", $js ) . '
	})();';
	GFFormDisplay::add_init_script( (int) $form['id'], 'bld_ux', GFFormDisplay::ON_PAGE_RENDER, $script );
}

// ---------------------------------------------------------------- Form settings > UX.

/**
 * Adds the UX tab to form settings (gform_form_settings_menu).
 *
 * @param mixed $tabs    Tabs.
 * @param mixed $form_id Form ID.
 * @return mixed
 */
function bld_ux_menu( $tabs, $form_id ) {
	if ( is_array( $tabs ) && GFCommon::current_user_can_any( BLD_UX_CAPABILITY ) ) {
		$tabs[] = [ 'name' => 'bld_ux', 'label' => 'UX', 'icon' => 'gform-icon--cog' ];
	}
	return $tabs;
}

/**
 * The UX screen of a form.
 */
function bld_ux_page() {
	if ( ! GFCommon::current_user_can_any( BLD_UX_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change UX settings.', 403 );
	}
	$form_id = absint( rgget( 'id' ) );
	$form    = GFAPI::get_form( $form_id );
	if ( ! is_array( $form ) ) {
		wp_die( 'That form does not exist.', 404 );
	}
	$cfg    = bld_ux_config( $form );
	$pages  = max( 1, (int) GFFormDisplay::get_max_page_number( $form ) );
	$fields = [ '' => 'Choose a field' ];
	foreach ( (array) $form['fields'] as $f ) {
		if ( ! $f->displayOnly ) {
			$fields[ (string) $f->id ] = GFCommon::get_label( $f ) . ' (ID ' . $f->id . ', page ' . max( 1, (int) $f->pageNumber ) . ')';
		}
	}
	$page_opts = [ '' => 'Page' ];
	for ( $p = 1; $p <= $pages; $p++ ) {
		$page_opts[ $p ] = 'Page ' . $p;
	}
	$select = static function ( $name, $value, $id, $options ) {
		$out = '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '">';
		foreach ( $options as $k => $label ) {
			$out .= '<option value="' . esc_attr( (string) $k ) . '"' . selected( (string) $value, (string) $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $out . '</select>';
	};
	GFFormSettings::page_header( 'UX' );
	echo '<div class="bld-ux">';
	if ( isset( $_GET['bld_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- display only.
		echo '<div class="notice notice-success" role="status"><p>UX settings saved.</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_ux_save_' . $form_id );
	echo '<input type="hidden" name="action" value="bld_ux_save" /><input type="hidden" name="form_id" value="' . (int) $form_id . '" />';
	echo '<h3>Behaviours</h3><fieldset><legend class="screen-reader-text">Behaviours</legend>';
	foreach ( bld_ux_modules() as $slug => $label ) {
		echo '<p><label><input type="checkbox" name="cfg[modules][' . esc_attr( $slug ) . ']" value="1" ' . checked( $cfg['modules'][ $slug ], true, false ) . ' /> ' . esc_html( $label ) . '</label></p>';
	}
	echo '</fieldset><h3>Loading indicator</h3><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="bld_ux_loading">Style</label></th><td>' . $select( 'cfg[loading]', $cfg['loading'], 'bld_ux_loading', [ 'text' => 'Button text', 'spinner' => 'Spinner beside the button', 'overlay' => 'Cover the form' ] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
	echo '<tr><th scope="row"><label for="bld_ux_sending">Text while sending</label></th><td><input type="text" class="regular-text" id="bld_ux_sending" name="cfg[sending]" value="' . esc_attr( $cfg['sending'] ) . '" /></td></tr></tbody></table>';
	if ( $pages < 2 ) {
		echo '<p class="description">Page skipping and step labels need a form with more than one page. Add a Page field in the form editor first.</p>';
	} else {
		echo '<h3>Step labels</h3><table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">Step numbers</th><td><label><input type="checkbox" name="cfg[letters]" value="1" ' . checked( $cfg['letters'], true, false ) . ' /> Show letters (A, B, C) instead of numbers</label></td></tr>';
		for ( $p = 1; $p <= $pages; $p++ ) {
			echo '<tr><th scope="row"><label for="bld_ux_label_' . (int) $p . '">Label of page ' . (int) $p . '</label></th><td><input type="text" class="regular-text" id="bld_ux_label_' . (int) $p . '" name="cfg[labels][' . (int) $p . ']" value="' . esc_attr( $cfg['labels'][ $p ] ?? '' ) . '" placeholder="Keep the page name" /></td></tr>';
		}
		echo '</tbody></table><h3>Skip pages</h3><table class="widefat striped" style="max-width:1000px"><thead><tr><th scope="col">On page</th><th scope="col">When field</th><th scope="col">Condition</th><th scope="col">Value</th><th scope="col">Go to</th></tr></thead><tbody>';
		$skips = $cfg['skips'];
		for ( $i = 0; $i < 3; $i++ ) {
			$skips[] = [ 'from' => '', 'field' => '', 'op' => 'is', 'value' => '', 'to' => '' ];
		}
		$ops = [ 'is' => 'is', 'isnot' => 'is not', 'contains' => 'contains', '>' => 'greater than', '<' => 'less than' ];
		foreach ( array_values( $skips ) as $i => $s ) {
			echo '<tr><td><label class="screen-reader-text" for="bld_ux_sf' . (int) $i . '">On page</label>' . $select( 'skips[' . $i . '][from]', $s['from'], 'bld_ux_sf' . $i, $page_opts ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
			echo '<td><label class="screen-reader-text" for="bld_ux_sd' . (int) $i . '">When field</label>' . $select( 'skips[' . $i . '][field]', $s['field'], 'bld_ux_sd' . $i, $fields ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
			echo '<td><label class="screen-reader-text" for="bld_ux_so' . (int) $i . '">Condition</label>' . $select( 'skips[' . $i . '][op]', $s['op'], 'bld_ux_so' . $i, $ops ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
			echo '<td><label class="screen-reader-text" for="bld_ux_sv' . (int) $i . '">Value</label><input type="text" id="bld_ux_sv' . (int) $i . '" name="skips[' . (int) $i . '][value]" value="' . esc_attr( (string) $s['value'] ) . '" /></td>';
			echo '<td><label class="screen-reader-text" for="bld_ux_st' . (int) $i . '">Go to</label>' . $select( 'skips[' . $i . '][to]', $s['to'], 'bld_ux_st' . $i, $page_opts ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
		}
		echo '</tbody></table><p class="description">The first matching row of a page wins. A row must go forward. Save to get three more empty rows.</p>';
	}
	submit_button( 'Save UX' );
	echo '<p>Help: switch on a behaviour and save; it then runs on this form only. More snippets in the <a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">snippet library</a>.</p></form></div>';
	GFFormSettings::page_footer();
}

/**
 * Saves a form's UX settings (admin-post).
 */
function bld_ux_save() {
	$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- checked next.
	check_admin_referer( 'bld_ux_save_' . $form_id );
	if ( ! GFCommon::current_user_can_any( BLD_UX_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change UX settings.', 403 );
	}
	$form = GFAPI::get_form( $form_id );
	if ( ! is_array( $form ) ) {
		wp_die( 'That form does not exist.', 404 );
	}
	$raw          = isset( $_POST['cfg'] ) && is_array( $_POST['cfg'] ) ? wp_unslash( $_POST['cfg'] ) : [];
	$raw['skips'] = isset( $_POST['skips'] ) && is_array( $_POST['skips'] ) ? array_values( wp_unslash( $_POST['skips'] ) ) : [];
	$form['bld_ux'] = bld_ux_config( [ 'bld_ux' => $raw ] );
	GFAPI::update_form( $form );
	wp_safe_redirect( admin_url( 'admin.php?page=gf_edit_forms&view=settings&subview=bld_ux&id=' . $form_id . '&bld_saved=1' ) );
	exit;
}
