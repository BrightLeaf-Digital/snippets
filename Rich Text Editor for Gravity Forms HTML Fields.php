<?php
/**
 * Rich Text Editor for Gravity Forms HTML Fields
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Edit the content of an HTML field with the WordPress editor (Visual and Text tabs, Add Media)
 * instead of typing raw markup.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * USAGE:
 * - In the form editor, select an HTML field and tick "Edit with the visual editor" under its
 *   Content box. The box becomes the WordPress editor for that field.
 * - Merge tags still work; insert them from the Text tab or the merge tag list.
 *
 * FEATURES:
 * - When the form is saved, the content of fields that use the editor goes through the same filter
 *   WordPress applies to post content (wp_kses_post), so scripts and unsafe markup are removed.
 *   Script, style and frame elements are removed with their text, so no code shows on the page.
 * - HTML fields that do not use the editor are left exactly as they are, so a field that holds a
 *   script or tracking code keeps working.
 *
 * NOTES:
 * - The setting is stored on the field (bldRichHtml). Nothing else is stored.
 */

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_action( 'gform_field_standard_settings', 'bld_richhtml_setting', 10, 2 );
		add_action( 'gform_editor_js', 'bld_richhtml_editor_js' );
		add_action( 'admin_enqueue_scripts', 'bld_richhtml_enqueue' );
		add_filter( 'gform_form_update_meta', 'bld_richhtml_clean', 10, 3 );
	}
);

/**
 * Loads the WordPress editor on the form editor screen.
 *
 * @return void
 */
function bld_richhtml_enqueue() {
	if ( 'gf_edit_forms' === rgget( 'page' ) && rgget( 'id' ) && ! rgget( 'view' ) ) {
		wp_enqueue_editor();
		wp_enqueue_media();
	}
}

/**
 * The checkbox under the Content box.
 *
 * @param mixed $position Settings position.
 * @param mixed $form_id  Form ID.
 * @return void
 */
function bld_richhtml_setting( $position, $form_id ) {
	if ( 225 !== (int) $position ) {
		return;
	}
	?>
	<li class="bld_richhtml_setting field_setting">
		<input type="checkbox" id="bld_richhtml" onclick="SetFieldProperty('bldRichHtml', this.checked); window.bldRichHtmlSync && window.bldRichHtmlSync();">
		<label for="bld_richhtml" class="inline">Edit with the visual editor</label>
		<p class="description" style="margin:4px 0 0;">Scripts and unsafe markup are removed from this field when the form is saved.</p>
	</li>
	<?php
}

/**
 * Turns the Content box into the WordPress editor for fields that use it.
 *
 * @return void
 */
function bld_richhtml_editor_js() {
	?>
	<script>
	(function ($) {
		const id = 'field_content';
		if (typeof fieldSettings !== 'undefined' && fieldSettings.html && !/bld_richhtml_setting/.test(fieldSettings.html)) {
			fieldSettings.html += ', .bld_richhtml_setting';
		}
		const instance = () => (window.tinymce ? window.tinymce.get(id) : null);
		const remove = () => {
			if (!instance() && !$('#wp-' + id + '-wrap').length) {
				return;
			}
			// Removing the editor writes its old content back into the box; keep the box's value.
			const value = $('#' + id).val();
			window.wp.editor.remove(id);
			$('#' + id).val(value);
		};
		const save = (editor) => {
			const html = editor.getContent();
			$('#' + id).val(html);
			SetFieldProperty('content', html);
		};
		const add = () => {
			window.wp.editor.initialize(id, {
				tinymce: {
					height: 220,
					wpautop: false,
					setup: (editor) => {
						editor.on('change input undo redo keyup ExecCommand', () => save(editor));
					},
				},
				quicktags: true,
				mediaButtons: true,
			});
		};
		const wanted = () => {
			const field = typeof GetSelectedField === 'function' ? GetSelectedField() : null;
			return !!(field && field.type === 'html' && field.bldRichHtml && window.wp && window.wp.editor);
		};
		// Gravity Forms wraps the settings panel in a scroll container about a second after the page
		// loads. Moving an editor's frame empties it, so the editor starts once the panel is wrapped.
		const panelReady = () => !window.SimpleBar || !$('.field_settings[data-js="gform-simplebar"]').not('.gform-initialized').length;
		const healthy = () => {
			const editor = instance();
			const frame = document.getElementById(id + '_ifr');
			return !editor || !!(frame && frame.contentDocument === editor.getDoc());
		};
		let timer = null;
		const start = (tries) => {
			clearTimeout(timer);
			timer = setTimeout(() => {
				if (!panelReady() && tries < 40) {
					start(tries + 1);
				} else if (wanted() && !instance()) {
					add();
				}
			}, 50);
		};
		window.bldRichHtmlSync = () => {
			remove();
			start(0);
		};
		// The settings panel stops clicks from reaching the page, where WordPress listens for the
		// Visual/Code tabs and Add Media; Gravity Forms passes those clicks on through this action.
		if (window.gform && typeof gform.addAction === 'function') {
			gform.addAction('formEditorNullClick', (event) => {
				const $target = $(event.target);
				if (!$target.closest('#wp-' + id + '-wrap').length) {
					return;
				}
				const $tab = $target.closest('.wp-switch-editor');
				if ($tab.length && window.switchEditors) {
					window.switchEditors.go(id, $tab.hasClass('switch-tmce') ? 'tmce' : 'html');
					return;
				}
				if ($target.closest('.insert-media').length && window.wp && window.wp.media && window.wp.media.editor) {
					event.preventDefault();
					window.wp.media.editor.open(id, { frame: 'post', state: 'insert', multiple: true });
				}
			});
		}
		// Repairs an editor whose frame was moved by other code.
		$(document).on('mousedown focusin', '#wp-' + id + '-wrap', () => {
			if (!healthy()) {
				const editor = instance();
				$('#' + id).val(editor.getContent());
				window.bldRichHtmlSync();
			}
		});
		// A merge tag inserted while the Visual tab shows goes into the hidden box: copy it over.
		$(document).on('input', '#' + id, function () {
			const editor = instance();
			if (editor && !editor.isHidden() && editor.getContent() !== this.value) {
				editor.setContent(this.value);
			}
		});
		$(document).on('gform_load_field_settings', (event, field) => {
			$('#bld_richhtml').prop('checked', !!(field && field.bldRichHtml));
			window.bldRichHtmlSync();
		});
	})(jQuery);
	</script>
	<?php
}

/**
 * Cleans the content of HTML fields that use the editor when the form is saved (gform_form_update_meta).
 *
 * @param mixed  $meta      Form meta.
 * @param mixed  $form_id   Form ID.
 * @param string $meta_name Which meta is saved.
 * @return mixed
 */
function bld_richhtml_clean( $meta, $form_id = 0, $meta_name = '' ) {
	if ( 'display_meta' !== $meta_name || ! is_array( $meta ) || empty( $meta['fields'] ) || ! is_array( $meta['fields'] ) ) {
		return $meta;
	}
	foreach ( $meta['fields'] as $i => $field ) {
		$type = is_object( $field ) ? $field->type : rgar( (array) $field, 'type' );
		$rich = is_object( $field ) ? ! empty( $field->bldRichHtml ) : ! empty( $field['bldRichHtml'] );
		if ( 'html' !== $type || ! $rich ) {
			continue;
		}
		if ( is_object( $field ) ) {
			$field->content = bld_richhtml_kses( (string) $field->content );
		} else {
			$meta['fields'][ $i ]['content'] = bld_richhtml_kses( (string) rgar( $field, 'content' ) );
		}
	}
	return $meta;
}

/**
 * Runs wp_kses_post, after removing script-like elements together with their text (wp_kses_post alone
 * removes the tags and leaves their code showing as text).
 *
 * @param string $html Content.
 * @return string
 */
function bld_richhtml_kses( $html ) {
	$html = (string) preg_replace( '#<(script|style|noscript|template|iframe|object|embed|textarea|title)\b[^>]*>.*?</\1\s*>#is', '', $html );
	return wp_kses_post( $html );
}
