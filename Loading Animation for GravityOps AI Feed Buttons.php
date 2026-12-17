<?php
/**
 * Loading Animation for GravityOps AI Feed Buttons
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Show a clear loading animation on GravityOps AI Feed generate buttons while the AI is working,
 * and a typing cursor while a streamed answer comes in.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later and GravityOps AI Feed for Gravity Forms.
 * - Streaming needs the AI Feed plan that includes the `[goaif_stream_button]` shortcode; the
 *   animation also works on the plain `[goaif_button]`.
 *
 * CONFIGURATION:
 * - `BLD_GO_AISTREAM_STYLE`: `spinner` (a ring on the button) or `dots` (three pulsing dots
 *   next to the status text).
 * - `BLD_GO_AISTREAM_COLOR`: any CSS color for the animation; empty uses the text color.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Nothing to add to the form. On any page with an AI Feed button the animation runs while the
 *   button is busy and stops when the answer arrives or an error is shown.
 *
 * FEATURES:
 * - Screen readers are told the status area is busy while the AI works.
 * - People who ask their system for reduced motion get a still indicator instead.
 * - Loads only on pages that show an AI Feed button, attached to the plugin's own script.
 * - Changes nothing in the request, the answer or what is saved. It makes no AI calls.
 *
 * NOTES:
 * - GravityOps AI Feed already streams answers (`[goaif_stream_button]`), so this snippet only
 *   adds the animation. Streamed text appears in the button's status line, as the plugin shows it.
 */

// === BEGIN CONFIG ===
/**
 * Animation style.
 *
 * @config select:spinner|dots Animation style
 */
const BLD_GO_AISTREAM_STYLE = 'spinner';

/**
 * Animation color.
 *
 * @config color CSS color; empty uses the text color
 */
const BLD_GO_AISTREAM_COLOR = '';
// === END CONFIG ===

add_action(
	'wp_footer',
	static function () {
		// The AI Feed enqueues its script while rendering the button, so check late.
		if ( ! wp_script_is( 'goaif-frontend', 'enqueued' ) ) {
			return;
		}
		$style = 'dots' === BLD_GO_AISTREAM_STYLE ? 'dots' : 'spinner';
		$color = preg_match( '/^(#[0-9a-fA-F]{3,8}|[a-zA-Z]{3,20}|(rgb|hsl)a?\([0-9.,%\s]+\))$/', BLD_GO_AISTREAM_COLOR ) ? BLD_GO_AISTREAM_COLOR : 'currentColor';
		$css   = <<<'CSS'
.goaif-button.bld-go-aistream-busy { position: relative; }
.bld-go-aistream-spinner .goaif-button.bld-go-aistream-busy { padding-right: 2.2em; }
.bld-go-aistream-spinner .goaif-button.bld-go-aistream-busy::after {
	content: ""; position: absolute; right: .7em; top: 50%; width: .9em; height: .9em; margin-top: -.45em;
	border: 2px solid COLOR; border-right-color: transparent; border-radius: 50%;
	animation: bld-go-aistream-spin .8s linear infinite;
}
.bld-go-aistream-dots .goaif-status.bld-go-aistream-busy::after {
	content: " \2022\2022\2022"; color: COLOR; letter-spacing: .1em;
	animation: bld-go-aistream-pulse 1s ease-in-out infinite;
}
.goaif-status.bld-go-aistream-streaming::after {
	content: "\258D"; color: COLOR; margin-left: .1em;
	animation: bld-go-aistream-blink 1s steps(2, start) infinite;
}
@keyframes bld-go-aistream-spin { to { transform: rotate(360deg); } }
@keyframes bld-go-aistream-pulse { 50% { opacity: .3; } }
@keyframes bld-go-aistream-blink { to { visibility: hidden; } }
@media (prefers-reduced-motion: reduce) {
	.bld-go-aistream-spinner .goaif-button.bld-go-aistream-busy::after,
	.bld-go-aistream-dots .goaif-status.bld-go-aistream-busy::after,
	.goaif-status.bld-go-aistream-streaming::after { animation: none; }
}
CSS;
		$js    = <<<'JS'
(() => {
	document.documentElement.classList.add('bld-go-aistream-' + STYLE);
	const sync = (button) => {
		const status = button.nextElementSibling && button.nextElementSibling.classList.contains('goaif-status') ? button.nextElementSibling : null;
		const busy = button.disabled;
		button.classList.toggle('bld-go-aistream-busy', busy);
		if (!status) { return; }
		status.classList.toggle('bld-go-aistream-busy', busy);
		status.setAttribute('aria-busy', busy ? 'true' : 'false');
		if (!busy) {
			status.classList.remove('bld-go-aistream-streaming');
			status.dataset.bldGoAistreamStart = '';
		} else {
			status.dataset.bldGoAistreamStart = status.textContent;
		}
	};
	const observer = new MutationObserver((records) => {
		records.forEach((record) => {
			const target = record.target.nodeType === 1 ? record.target : record.target.parentElement;
			if (!target) { return; }
			if (record.type === 'attributes' && target.classList.contains('goaif-button')) {
				sync(target);
				return;
			}
			const status = target.closest('.goaif-status');
			if (status && status.classList.contains('bld-go-aistream-busy') && status.textContent !== status.dataset.bldGoAistreamStart) {
				// Text beyond the first "Working..." while still busy is a streamed answer.
				status.classList.add('bld-go-aistream-streaming');
				status.classList.remove('bld-go-aistream-busy');
			}
		});
	});
	observer.observe(document.body, { subtree: true, attributes: true, attributeFilter: ['disabled'], childList: true, characterData: true });
	document.querySelectorAll('.goaif-button').forEach(sync);
})();
JS;
		// Own style handle: on block themes the plugin's stylesheet is printed in the head before
		// this runs, so CSS attached to it would be lost. A late handle prints in the footer.
		wp_register_style( 'bld-go-aistream', false, [], '1.0.0' );
		wp_add_inline_style( 'bld-go-aistream', str_replace( 'COLOR', $color, $css ) );
		wp_enqueue_style( 'bld-go-aistream' );
		wp_add_inline_script( 'goaif-frontend', str_replace( 'STYLE', wp_json_encode( $style ), $js ) );
	},
	1
);
