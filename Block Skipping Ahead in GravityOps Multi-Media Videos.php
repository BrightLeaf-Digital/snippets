<?php
/**
 * Block Skipping Ahead in GravityOps Multi-Media Videos
 *
 * @gravityforms
 * @gravityops
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Make viewers watch a video in order: they cannot jump past the furthest point they have
 * watched, and they see a short notice when they try. Going back and watching again works.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - GravityOps Multi-Media (its Video field).
 *
 * USAGE:
 * - Required Video fields: Multi-Media already stops viewers from skipping ahead; this snippet
 *   adds the notice. Nothing to set.
 * - Video fields that are not required: tick "Block skipping ahead" on the field's General tab.
 *
 * FEATURES:
 * - Every way of jumping ahead is caught: the progress bar, the keyboard and media keys all move
 *   the video the same way, and the jump is undone before the player moves on. Only playing the
 *   video moves the limit, so many small key presses can't add up to a skip.
 * - The notice is announced to screen readers and fades after a few seconds.
 *
 * NOTES:
 * - Runs in the viewer's browser only. Multi-Media's own server check of watch time is unchanged,
 *   and nothing this snippet does is trusted by the server.
 * - The setting is stored on the field (bldNoSkip). Nothing else is stored.
 */

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_action( 'gform_field_standard_settings', 'bld_go_mmnoskip_setting', 10, 2 );
		add_action( 'gform_editor_js', 'bld_go_mmnoskip_editor_js' );
		add_filter( 'gform_field_content', 'bld_go_mmnoskip_mark', 20, 5 );
		add_action( 'gform_register_init_scripts', 'bld_go_mmnoskip_script', 10, 1 );
	}
);

/**
 * Whether a field is a Multi-Media video that should not be skipped.
 *
 * @param mixed $field Field.
 * @return bool
 */
function bld_go_mmnoskip_applies( $field ) {
	return is_object( $field ) && 'video' === $field->type && ( ! empty( $field->bldNoSkip ) || ! empty( $field->isRequired ) );
}

/**
 * The checkbox on the Video field's General tab.
 *
 * @param mixed $position Settings position.
 * @param mixed $form_id  Form ID.
 * @return void
 */
function bld_go_mmnoskip_setting( $position, $form_id ) {
	if ( 1600 !== (int) $position ) {
		return;
	}
	?>
	<li class="bld_go_mmnoskip_setting field_setting">
		<input type="checkbox" id="bld_go_mmnoskip" onclick="SetFieldProperty('bldNoSkip', this.checked);">
		<label for="bld_go_mmnoskip" class="inline">Block skipping ahead</label>
		<p class="description" style="margin:4px 0 0;">Viewers can't jump past what they have watched. Required videos already work this way.</p>
	</li>
	<?php
}

/**
 * Offers the setting on Video fields and loads its state.
 *
 * @return void
 */
function bld_go_mmnoskip_editor_js() {
	?>
	<script>
	(function ($) {
		if (typeof fieldSettings !== 'undefined' && fieldSettings.video && !/bld_go_mmnoskip_setting/.test(fieldSettings.video)) {
			fieldSettings.video += ', .bld_go_mmnoskip_setting';
		}
		$(document).on('gform_load_field_settings', (event, field) => {
			$('#bld_go_mmnoskip').prop('checked', !!(field && field.bldNoSkip));
		});
	})(jQuery);
	</script>
	<?php
}

/**
 * Marks the video's box on the form (gform_field_content).
 *
 * @param mixed $content  Field markup.
 * @param mixed $field    Field.
 * @param mixed $value    Value.
 * @param mixed $entry_id Entry ID.
 * @param mixed $form_id  Form ID.
 * @return mixed
 */
function bld_go_mmnoskip_mark( $content, $field = null, $value = '', $entry_id = 0, $form_id = 0 ) {
	if ( ! is_string( $content ) || ! bld_go_mmnoskip_applies( $field ) || GFCommon::is_form_editor() ) {
		return $content;
	}
	// "block": this snippet stops the jump; "notice": Multi-Media stops it (required video), the snippet says so.
	$mode = ! empty( $field->bldNoSkip ) ? 'block' : 'notice';
	return (string) preg_replace( '/<div class="gomm-video-field-container"/', '<div class="gomm-video-field-container" data-bld-noskip="' . $mode . '"', $content, 1 );
}

/**
 * Adds the browser code to forms with such a video (gform_register_init_scripts).
 *
 * @param mixed $form Form.
 * @return void
 */
function bld_go_mmnoskip_script( $form ) {
	if ( ! is_array( $form ) || ! array_filter( (array) rgar( $form, 'fields' ), 'bld_go_mmnoskip_applies' ) ) {
		return;
	}
	$form_id = (int) $form['id'];
	$script  = <<<JS
(function () {
	const boxes = document.querySelectorAll('#gform_wrapper_{$form_id} .gomm-video-field-container[data-bld-noskip]');
	boxes.forEach((box) => {
		if (box.dataset.bldNoskipReady) {
			return;
		}
		const player = box.querySelector('video.gomm-video-player');
		const progress = box.querySelector('.gomm-video-progress-input');
		if (!player || !progress) {
			return;
		}
		box.dataset.bldNoskipReady = '1';
		const notice = document.createElement('div');
		notice.className = 'bld-go-mmnoskip-notice';
		notice.setAttribute('role', 'status');
		notice.setAttribute('aria-live', 'polite');
		notice.hidden = true;
		notice.style.cssText = 'margin:6px 0;padding:6px 10px;border-left:4px solid #d63638;background:#fcf0f1;font-size:.9em;';
		player.insertAdjacentElement('afterend', notice);
		let timer = null;
		const block = 'block' === box.dataset.bldNoskip;
		// The furthest point reached by playing, not by jumping: small jumps (a key press moves the
		// video less than a second) never move it, so they can't add up.
		let furthest = parseFloat(progress.value) || 0;
		let last = player.currentTime || 0;
		player.addEventListener('timeupdate', () => {
			const now = player.currentTime;
			if (!player.seeking && !player.paused && now >= last && now - last <= 1.5) {
				furthest = Math.max(furthest, now);
			}
			last = now;
		});
		const tell = () => {
			notice.textContent = 'Skipping ahead is turned off for this video. Keep watching to continue.';
			notice.hidden = false;
			clearTimeout(timer);
			timer = setTimeout(() => {
				notice.hidden = true;
			}, 4000);
		};
		// Listening on the box in the capture phase runs before any listener on the video itself,
		// so the jump is undone before the player or Multi-Media records the new position.
		box.addEventListener('seeking', (event) => {
			if (event.target !== player) {
				return;
			}
			if (block) {
				if (player.currentTime > furthest + 1) {
					player.currentTime = furthest;
					tell();
				}
				return;
			}
			// Required video: Multi-Media undoes jumps past its own progress value; say so.
			if (player.currentTime > (parseFloat(progress.value) || 0) + 1) {
				tell();
			}
		}, true);
	});
})();
JS;
	GFFormDisplay::add_init_script( $form_id, 'bld_go_mmnoskip', GFFormDisplay::ON_PAGE_RENDER, $script );
}
