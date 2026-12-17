<?php
/**
 * Add Card Button Prefilled for a Column in Kanban View
 *
 * @gravityforms
 * @gravityview
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Put an "Add card" button on each column of a Kanban board. It opens the board's form with
 * that column already chosen, and the new entry lands in that column.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later, GravityView 3, and Kanban View for GravityView (GravityOps).
 * - The board's form embedded on a page of this site.
 *
 * CONFIGURATION:
 * - `BLD_GO_KBADD_CAPABILITY`: who gets the buttons. Empty means the people who can move cards
 *   on the board (Gravity Forms full access or the `gravityops_kanban_move_cards` capability).
 * - `BLD_GO_KBADD_LINK_HOURS`: how long an "Add card" link stays valid. Default 12.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Edit the Kanban View. Under View Settings tick "Show Add card buttons", paste the address
 *   of the page where the board's form is embedded, and save.
 * - Each column header now has an Add card button. The form opens with the column's choice
 *   selected and, by default, that field hidden.
 *
 * FEATURES:
 * - The column value is set on the server when the entry is saved, from a signed link tied to
 *   the person, the View, the form, the field, the column and an expiry. Editing the address or
 *   the form does not move the card to another column.
 * - Buttons only show to people allowed to add cards, and only for a form page on this site.
 * - Without JavaScript the same links show as a list under the board, and they also show when
 *   the board has no entries yet (the Kanban View hides its columns then).
 * - Each entry added this way gets a note naming the board and column.
 *
 * NOTES:
 * - Boards whose columns are Gravity Flow steps are skipped: a new entry starts its workflow
 *   at the first step.
 * - Works with Kanban columns from Drop Down, Radio Buttons and single-choice Choice fields.
 * - Board pages show per-person links, so keep them out of page caching for signed-in people
 *   (the WordPress default on most hosts).
 */

// === BEGIN CONFIG ===
/**
 * Capability that gets the buttons.
 *
 * @config string Capability; empty = the people who can move cards on the board
 */
const BLD_GO_KBADD_CAPABILITY = '';

/**
 * Link lifetime.
 *
 * @config int Hours an Add card link stays valid
 */
const BLD_GO_KBADD_LINK_HOURS = 12;
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_filter( 'gravityview/view/settings/defaults', 'bld_go_kbadd_view_settings' );
		add_action( 'gravityview_admin_directory_settings', 'bld_go_kbadd_render_settings', 20 );
		add_action( 'gravityview/template/after', 'bld_go_kbadd_board_buttons', 20 );
		add_filter( 'gform_pre_render', 'bld_go_kbadd_prefill' );
		add_filter( 'gform_pre_validation', 'bld_go_kbadd_force' );
		add_action( 'gform_pre_submission', 'bld_go_kbadd_force' );
		add_filter( 'gform_form_tag', 'bld_go_kbadd_form_tag', 10, 2 );
		add_action( 'gform_entry_created', 'bld_go_kbadd_note', 10, 2 );
	},
	15
);

/**
 * Adds the View settings (saved by GravityView with the other template settings).
 *
 * @param array $settings View setting definitions.
 * @return array
 */
function bld_go_kbadd_view_settings( $settings ) {
	$common = [ 'group' => 'default', 'show_in_template' => 'kanban', 'show_in_shortcode' => false ];
	$settings['bld_go_kbadd_enabled'] = $common + [ 'type' => 'checkbox', 'label' => 'Show Add card buttons', 'value' => 0 ];
	$settings['bld_go_kbadd_url']     = $common + [ 'type' => 'text', 'label' => 'Page with the form (Add card)', 'desc' => 'Address of a page on this site where the board\'s form is embedded.', 'value' => '', 'merge_tags' => false, 'class' => 'widefat' ];
	$settings['bld_go_kbadd_label']   = $common + [ 'type' => 'text', 'label' => 'Add card button text', 'value' => 'Add card', 'merge_tags' => false ];
	$settings['bld_go_kbadd_hide']    = $common + [ 'type' => 'checkbox', 'label' => 'Hide the column field on the form', 'value' => 1 ];
	return $settings;
}

/**
 * Prints the setting rows in the View Settings box.
 *
 * @param array $current_settings Current View settings.
 * @return void
 */
function bld_go_kbadd_render_settings( $current_settings ) {
	if ( ! class_exists( 'GravityView_Render_Settings' ) ) {
		return;
	}
	foreach ( [ 'bld_go_kbadd_enabled', 'bld_go_kbadd_url', 'bld_go_kbadd_label', 'bld_go_kbadd_hide' ] as $key ) {
		GravityView_Render_Settings::render_setting_row( $key, $current_settings );
	}
}

/**
 * Whether the current person may add cards.
 *
 * @return bool
 */
function bld_go_kbadd_user_can() {
	if ( '' !== BLD_GO_KBADD_CAPABILITY ) {
		return current_user_can( BLD_GO_KBADD_CAPABILITY );
	}
	return current_user_can( 'gform_full_access' ) || current_user_can( 'gravityops_kanban_move_cards' );
}

/**
 * Signs an add-card payload.
 *
 * @param array $payload View, form, field, value, hide flag.
 * @return string
 */
function bld_go_kbadd_sign( $payload ) {
	$payload['u']   = get_current_user_id();
	$payload['exp'] = time() + max( 1, (int) BLD_GO_KBADD_LINK_HOURS ) * HOUR_IN_SECONDS;
	$body           = rtrim( strtr( base64_encode( wp_json_encode( $payload ) ), '+/', '-_' ), '=' );
	return $body . '.' . hash_hmac( 'sha256', 'bld_go_kbadd|' . $body, wp_salt( 'auth' ) );
}

/**
 * Verifies a token against the current person and a form. Returns the payload or null.
 *
 * @param mixed $token   Token from the request.
 * @param array $form    Form it must belong to.
 * @return array|null
 */
function bld_go_kbadd_verify( $token, $form ) {
	if ( ! is_string( $token ) || ! is_array( $form ) || 1 !== substr_count( $token, '.' ) ) {
		return null;
	}
	[ $body, $sig ] = explode( '.', $token );
	if ( ! hash_equals( hash_hmac( 'sha256', 'bld_go_kbadd|' . $body, wp_salt( 'auth' ) ), $sig ) ) {
		return null;
	}
	$data = json_decode( (string) base64_decode( strtr( $body, '-_', '+/' ) ), true );
	if ( ! is_array( $data ) || (int) ( $data['exp'] ?? 0 ) < time() || (int) ( $data['u'] ?? -1 ) !== get_current_user_id()
		|| ! get_current_user_id() || (int) ( $data['f'] ?? 0 ) !== (int) rgar( $form, 'id' ) || ! bld_go_kbadd_user_can() ) {
		return null;
	}
	$field = GFAPI::get_field( $form, (int) ( $data['fld'] ?? 0 ) );
	if ( ! $field || ! is_array( $field->choices ) || in_array( $field->get_input_type(), [ 'checkbox', 'multiselect' ], true ) ) {
		return null;
	}
	$values = array_map( 'strval', wp_list_pluck( $field->choices, 'value' ) );
	return in_array( (string) ( $data['val'] ?? '' ), $values, true ) ? $data + [ 'field' => $field ] : null;
}

/**
 * The token posted with the form, or given in the address on first view.
 *
 * @return string
 */
function bld_go_kbadd_request_token() {
	// phpcs:ignore WordPress.Security.NonceVerification -- the token is its own signed proof, checked by bld_go_kbadd_verify().
	$raw = $_POST['bld_go_kbadd'] ?? ( $_GET['bld_kbadd'] ?? '' );
	return is_string( $raw ) ? sanitize_text_field( wp_unslash( $raw ) ) : '';
}

/**
 * Prints the buttons (and the no-script list) after a Kanban board.
 *
 * @param object $context GravityView template context.
 * @return void
 */
function bld_go_kbadd_board_buttons( $context ) {
	$view = is_object( $context ) && isset( $context->view ) ? $context->view : null;
	if ( ! $view || 'kanban' !== $view->settings->get( 'template' ) || ! $view->settings->get( 'bld_go_kbadd_enabled' ) || ! bld_go_kbadd_user_can() ) {
		return;
	}
	$page  = wp_validate_redirect( (string) $view->settings->get( 'bld_go_kbadd_url' ), '' );
	$field = (string) $view->settings->get( 'kanban_field' );
	$form  = isset( $view->form->form ) ? $view->form->form : null;
	if ( '' === $page || '' === $field || 'workflow' === $field || ! is_array( $form ) ) {
		return;
	}
	$gf_field = GFAPI::get_field( $form, (int) $field );
	if ( ! $gf_field || ! is_array( $gf_field->choices ) ) {
		return;
	}
	$links = [];
	foreach ( $gf_field->choices as $index => $choice ) {
		if ( '1' !== (string) $view->settings->get( 'kanban_column_field_' . $index, '1' ) ) {
			continue;
		}
		$token   = bld_go_kbadd_sign( [ 'v' => (int) $view->ID, 'f' => (int) $form['id'], 'fld' => (int) $gf_field->id, 'val' => (string) $choice['value'], 'h' => $view->settings->get( 'bld_go_kbadd_hide', 1 ) ? 1 : 0 ] );
		$links[] = [ 'value' => (string) $choice['value'], 'text' => (string) $choice['text'], 'url' => add_query_arg( 'bld_kbadd', rawurlencode( $token ), $page ) ];
	}
	if ( ! $links ) {
		return;
	}
	$label = trim( (string) $view->settings->get( 'bld_go_kbadd_label', 'Add card' ) );
	$label = '' === $label ? 'Add card' : $label;
	$id    = 'bld-go-kbadd-' . (int) $view->ID;
	echo '<nav class="bld-go-kbadd" id="' . esc_attr( $id ) . '" aria-label="' . esc_attr( $label ) . '"><ul>';
	foreach ( $links as $link ) {
		printf(
			'<li><a class="bld-go-kbadd-link" data-column-value="%1$s" href="%2$s">%3$s: %4$s</a></li>',
			esc_attr( $link['value'] ),
			esc_url( $link['url'] ),
			esc_html( $label ),
			esc_html( $link['text'] )
		);
	}
	echo '</ul></nav>';
	$js = <<<'JS'
(() => {
	const nav = document.getElementById(%s);
	const board = document.querySelector('.go-kanban-board.gv-container-' + %d);
	if (!nav || !board) { return; }
	const columns = Array.from(board.querySelectorAll('.go-kanban-column'));
	if (!columns.length) { return; }
	nav.querySelectorAll('a.bld-go-kbadd-link').forEach((link) => {
		const column = columns.find((c) => c.dataset.columnValue === link.dataset.columnValue);
		const header = column && column.querySelector('.go-kanban-column-header');
		if (!header) { return; }
		const button = document.createElement('a');
		button.className = 'bld-go-kbadd-button button';
		button.href = link.href;
		button.textContent = '+ ' + %s;
		button.setAttribute('aria-label', link.textContent);
		header.appendChild(button);
	});
	nav.hidden = true;
})();
JS;
	printf( '<script>%s</script>', sprintf( $js, wp_json_encode( $id, JSON_HEX_TAG | JSON_HEX_AMP ), (int) $view->ID, wp_json_encode( $label, JSON_HEX_TAG | JSON_HEX_AMP ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-encoded values in fixed script.
}

/**
 * Selects the column on the form (and hides the field) when a valid link opened it.
 *
 * @param array $form Form (filter value).
 * @return array
 */
function bld_go_kbadd_prefill( $form ) {
	$data = bld_go_kbadd_verify( bld_go_kbadd_request_token(), $form );
	if ( ! $data ) {
		return $form;
	}
	foreach ( $form['fields'] as $field ) {
		if ( (int) $field->id !== (int) $data['field']->id ) {
			continue;
		}
		$choices = $field->choices;
		foreach ( $choices as $i => $choice ) {
			$choices[ $i ]['isSelected'] = (string) $choice['value'] === (string) $data['val'];
		}
		$field->choices = $choices;
		if ( ! empty( $data['h'] ) ) {
			$field->visibility = 'hidden';
		}
	}
	return $form;
}

/**
 * Sets the column value on the server before validation and again before saving.
 *
 * @param array $form Form (filter value on gform_pre_validation, argument on gform_pre_submission).
 * @return array
 */
function bld_go_kbadd_force( $form ) {
	$data = bld_go_kbadd_verify( bld_go_kbadd_request_token(), $form );
	if ( $data ) {
		$_POST[ 'input_' . (int) $data['field']->id ] = wp_slash( (string) $data['val'] );
	}
	return $form;
}

/**
 * Carries the token through every page of the form.
 *
 * @param string $tag  Opening form tag (filter value).
 * @param array  $form Form.
 * @return string
 */
function bld_go_kbadd_form_tag( $tag, $form ) {
	$token = bld_go_kbadd_request_token();
	if ( ! bld_go_kbadd_verify( $token, $form ) ) {
		return $tag;
	}
	return $tag . '<input type="hidden" name="bld_go_kbadd" value="' . esc_attr( $token ) . '">';
}

/**
 * Notes on the new entry which board and column it was added from.
 *
 * @param array $entry Entry.
 * @param array $form  Form.
 * @return void
 */
function bld_go_kbadd_note( $entry, $form ) {
	$data = bld_go_kbadd_verify( bld_go_kbadd_request_token(), $form );
	if ( $data && (string) rgar( $entry, (string) $data['field']->id ) === (string) $data['val'] ) {
		$user = wp_get_current_user();
		GFAPI::add_note( (int) $entry['id'], (int) $user->ID, (string) $user->display_name, sprintf( 'Added from Kanban board (View #%d) into column "%s".', (int) $data['v'], (string) $data['val'] ), 'bld_go_kbadd' );
	}
}
