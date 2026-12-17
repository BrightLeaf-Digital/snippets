<?php
/**
 * Submit Another Entry Without Reloading the Page
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * After a form is sent, show the confirmation and a fresh copy of the form right away, with the
 * answers you choose already filled in, so people entering several registrations, orders or
 * reports in a row do not have to reload the page or type the same details again.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * USAGE:
 * - Form Settings > Submit another entry:
 *   - Tick "Show the form again after it is sent".
 *   - Tick the fields whose answers carry over to the next entry, for example the company name
 *     and the event.
 *   - Choose how the confirmation is shown: above the fresh form, or as a short pop-up over it.
 *
 * FEATURES:
 * - Works with forms that reload the page, with AJAX forms (Gravity Forms' frame-based AJAX) and
 *   with forms a site switched to Gravity Forms' newer AJAX submission. With AJAX the previous
 *   confirmation is replaced by the next one, so entries in a row never pile up on the page.
 * - Carried-over answers are put in as the fields' starting values, so the visitor can still
 *   change them. Text, choice, Name, Address and Email fields can carry over; file uploads and
 *   pricing fields always start empty.
 * - Redirect confirmations are left alone.
 *
 * NOTES:
 * - The fresh form is shown without its title and description.
 * - The settings are stored on the form (bldAgain, bldAgainStyle, bldAgainKeep followed by the
 *   field ID). Nothing else is stored.
 */

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_filter( 'gform_form_settings_fields', 'bld_again_settings', 10, 2 );
		add_filter( 'gform_confirmation', 'bld_again_confirmation', 30, 4 );
	}
);

/**
 * Whether a field's answer can carry over.
 *
 * @param GF_Field $field Field.
 * @return bool
 */
function bld_again_can_keep( $field ) {
	return ! $field->displayOnly && ! GFCommon::is_pricing_field( $field->type ) && ! in_array( $field->type, [ 'fileupload', 'captcha', 'html', 'section', 'page', 'submit', 'signature', 'consent', 'password', 'list', 'repeater' ], true );
}

/**
 * The "Submit another entry" section of Form Settings (gform_form_settings_fields).
 *
 * @param mixed $fields Sections.
 * @param mixed $form   Form.
 * @return mixed
 */
function bld_again_settings( $fields, $form ) {
	if ( ! is_array( $fields ) || ! is_array( $form ) ) {
		return $fields;
	}
	$keep = [];
	foreach ( (array) rgar( $form, 'fields' ) as $field ) {
		if ( bld_again_can_keep( $field ) ) {
			$keep[] = [
				'label' => wp_strip_all_tags( (string) GFCommon::get_label( $field ) ) . ' (ID ' . $field->id . ')',
				'name'  => 'bldAgainKeep' . (int) $field->id,
			];
		}
	}
	$section = [
		[
			'name'    => 'bldAgainChoice',
			'type'    => 'checkbox',
			'label'   => 'After the form is sent',
			'choices' => [
				[
					'label' => 'Show the form again after it is sent',
					'name'  => 'bldAgain',
				],
			],
		],
		[
			'name'          => 'bldAgainStyle',
			'type'          => 'radio',
			'label'         => 'Show the confirmation',
			'default_value' => 'above',
			'choices'       => [
				[
					'label' => 'Above the fresh form',
					'value' => 'above',
				],
				[
					'label' => 'As a short pop-up over the fresh form',
					'value' => 'popup',
				],
			],
		],
	];
	if ( $keep ) {
		$section[] = [
			'name'    => 'bldAgainKeepChoice',
			'type'    => 'checkbox',
			'label'   => 'Answers that carry over to the next entry',
			'choices' => $keep,
		];
	}
	$fields['bld_again'] = [
		'title'  => 'Submit another entry',
		'fields' => $section,
	];
	return $fields;
}

/**
 * Puts the kept answers in as starting values (gform_pre_render, only while the fresh form is drawn).
 *
 * @param array $form  Form.
 * @param array $entry Entry just saved.
 * @return array
 */
function bld_again_prefill( $form, $entry ) {
	foreach ( $form['fields'] as $i => $field ) {
		if ( empty( $form[ 'bldAgainKeep' . (int) $field->id ] ) || ! bld_again_can_keep( $field ) ) {
			continue;
		}
		$field = clone $field; // The cached form keeps its own defaults.
		$type  = $field->get_input_type();
		if ( is_array( $field->choices ) && in_array( $type, [ 'select', 'radio', 'checkbox', 'multiselect' ], true ) ) {
			$chosen = [];
			if ( 'checkbox' === $type ) {
				foreach ( (array) $field->inputs as $input ) {
					$chosen[] = (string) rgar( $entry, (string) $input['id'] );
				}
			} elseif ( 'multiselect' === $type ) {
				$chosen = (array) json_decode( (string) rgar( $entry, (string) $field->id ), true );
			} else {
				$chosen = [ (string) rgar( $entry, (string) $field->id ) ];
			}
			$choices = $field->choices;
			foreach ( $choices as $c => $choice ) {
				$choices[ $c ]['isSelected'] = in_array( (string) rgar( $choice, 'value' ), array_map( 'strval', $chosen ), true );
			}
			$field->choices = $choices;
		} elseif ( is_array( $field->inputs ) && $field->inputs && in_array( $type, [ 'name', 'address' ], true ) ) {
			$inputs = $field->inputs;
			foreach ( $inputs as $n => $input ) {
				$inputs[ $n ]['defaultValue'] = (string) rgar( $entry, (string) $input['id'] );
			}
			$field->inputs = $inputs;
		} else {
			$value = (string) rgar( $entry, (string) $field->id );
			if ( is_array( $field->inputs ) && $field->inputs ) {
				$inputs = $field->inputs; // Email with confirmation, date and time drop downs: one saved value.
				foreach ( $inputs as $n => $input ) {
					$inputs[ $n ]['defaultValue'] = 'email' === $type ? $value : '';
				}
				$field->inputs = $inputs;
			}
			$field->defaultValue = $value;
		}
		$form['fields'][ $i ] = $field;
	}
	return $form;
}

/**
 * Draws a fresh copy of the form, as if the page had just loaded.
 *
 * @param array $form  Form.
 * @param array $entry Entry just saved.
 * @param bool  $ajax  Whether the form uses AJAX.
 * @return string
 */
function bld_again_render( $form, $entry, $ajax ) {
	$id      = (int) $form['id'];
	$prefill = static fn( $f ) => is_array( $f ) && (int) $f['id'] === $id ? bld_again_prefill( $f, $entry ) : $f;
	$post    = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- saved and put back unchanged.
	$state   = GFFormDisplay::$submission[ $id ] ?? null;
	unset( GFFormDisplay::$submission[ $id ] );
	$_POST = [];
	add_filter( 'gform_pre_render_' . $id, $prefill, 99 );
	try {
		$html = GFFormDisplay::get_form( $id, false, false, true, null, (bool) $ajax );
	} finally {
		remove_filter( 'gform_pre_render_' . $id, $prefill, 99 );
		$_POST = $post;
		if ( null !== $state ) {
			GFFormDisplay::$submission[ $id ] = $state;
		}
	}
	return (string) $html;
}

/**
 * The browser script that puts the fresh form in place after an AJAX submission.
 *
 * Gravity Forms reads the whole AJAX reply to decide whether it holds a confirmation, a form or a
 * redirect, and a second form inside the reply looks like a redirect to it. So the fresh form
 * travels encoded and this script adds it once the confirmation is on the page. The next reply
 * lands inside the previous one (it replaces the fresh form), so the script moves it out, drops
 * the previous confirmation and the old submit frame, and entries in a row never pile up.
 *
 * @param int $id Form ID.
 * @return string
 */
function bld_again_loader_js( $id ) {
	return '(()=>{if(document.body&&document.body.classList.contains("GF_AJAX_POSTBACK")){return;}const id="' . (int) $id . '";'
		. 'setTimeout(()=>{const boxes=document.querySelectorAll(".bld-again[data-bld-again-form=\'"+id+"\']");const box=boxes[boxes.length-1];'
		. 'const holder=box?box.querySelector(".bld-again-form[data-bld-again-html]"):null;if(!holder){return;}'
		. 'boxes.forEach((b)=>{if(b===box||!b.isConnected){return;}if(b.contains(box)){b.replaceWith(box);}else{b.remove();}});'
		. 'document.querySelectorAll("iframe[name=\'gform_ajax_frame_"+id+"\']").forEach((f)=>f.remove());'
		. 'const bytes=Uint8Array.from(atob(holder.getAttribute("data-bld-again-html")),(c)=>c.charCodeAt(0));'
		. 'holder.removeAttribute("data-bld-again-html");holder.innerHTML=new TextDecoder().decode(bytes);'
		. 'holder.querySelectorAll("script").forEach((old)=>{const run=document.createElement("script");'
		. 'Array.from(old.attributes).forEach((a)=>run.setAttribute(a.name,a.value));run.text=old.text;old.replaceWith(run);});'
		. '},0);})();';
}

/**
 * Adds the fresh form to a message confirmation (gform_confirmation 30).
 *
 * @param mixed $confirmation Confirmation markup, or a redirect.
 * @param mixed $form         Form.
 * @param mixed $entry        Entry.
 * @param mixed $ajax         Whether the form uses AJAX.
 * @return mixed
 */
function bld_again_confirmation( $confirmation, $form, $entry, $ajax = false ) {
	if ( ! is_string( $confirmation ) || ! is_array( $form ) || empty( $form['bldAgain'] ) || ! is_array( $entry ) || ( is_admin() && ! wp_doing_ajax() ) ) {
		return $confirmation;
	}
	$fresh = bld_again_render( $form, $entry, (bool) $ajax );
	if ( '' === $fresh ) {
		return $confirmation;
	}
	$id = (int) $form['id'];
	if ( 'popup' === ( $form['bldAgainStyle'] ?? 'above' ) ) {
		$confirmation = '<div class="bld-again-popup" id="bld-again-popup-' . $id . '" role="status" style="position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:99999;max-width:90vw;padding:12px 18px;background:#fff;border:1px solid #c3c4c7;border-radius:6px;box-shadow:0 4px 18px rgba(0,0,0,.15)">' . $confirmation . '</div>'
			. wp_get_inline_script_tag( 'setTimeout(()=>{document.querySelectorAll("#bld-again-popup-' . $id . '").forEach((p)=>p.remove());},5000);' );
	} else {
		$confirmation = '<div class="bld-again-confirmation">' . $confirmation . '</div>';
	}
	if ( $ajax || wp_doing_ajax() ) {
		$holder = '<div class="bld-again-form" data-bld-again-html="' . esc_attr( base64_encode( $fresh ) ) . '"></div>' . wp_get_inline_script_tag( bld_again_loader_js( $id ) );
	} else {
		$holder = '<div class="bld-again-form">' . $fresh . '</div>';
	}
	return '<div class="bld-again" data-bld-again-form="' . $id . '">' . $confirmation . $holder . '</div>';
}
