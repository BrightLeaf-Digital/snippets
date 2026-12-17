<?php
/**
 * Populate Gravity Forms Choices from WordPress Posts Users and Entries
 *
 * @wordpress
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Fill Drop Down, Multi Select, Radio Buttons and Checkboxes fields with posts, users, terms or
 * another form's entries, using your own label and value templates.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 *
 * CONFIGURATION:
 * - `BLD_CHOICESRC_MAX`: the most choices one field can get. Default 200, never more than 500.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - In the form editor, select a choice field. Under "Choices from", pick Posts, Users, Terms or
 *   Entries and fill in the details.
 * - Label and value templates use tokens in braces:
 *   - Posts: {ID} {post_title} {post_name} {post_date} {post_excerpt} {meta:your_key}
 *   - Users: {ID} {display_name} {user_login} {user_email} {first_name} {last_name}
 *   - Terms: {term_id} {name} {slug} {description} {count}
 *   - Entries: {id} {date_created} {field:3} (field 3 of the source form)
 *   Example: label "{post_title}", value "{ID}".
 *
 * FEATURES:
 * - The same list is built again when the form is checked and saved, and a value that is not in
 *   the list is refused.
 * - Entries: "My entries" lists the visitor's own entries; "All entries" only shows to people who
 *   can view entries; anyone else sees nothing unless you tick "Public".
 * - Users are listed only to people who can list users, unless you tick "Public".
 * - Only the tokens in your templates reach the page; nothing else from the source is sent.
 * - Sort by label or date, newest or oldest first, up to the limit.
 *
 * FILTERS:
 * - `bld_choicesrc_query` ( array $args, string $source, GF_Field $field, array $form ): change the
 *   query arguments (get_posts, get_users, get_terms or GFAPI::get_entries search criteria).
 *
 * NOTES:
 * - Anything in a template can be read in the page source. Don't put private details in a
 *   public list.
 * - Custom fields whose key starts with an underscore are WordPress's own and are never shown.
 * - Posts must be published. Draft and private posts are never listed.
 */

// === BEGIN CONFIG ===
/**
 * The most choices one field can get.
 *
 * @config int Most choices one field can get (at most 500)
 */
const BLD_CHOICESRC_MAX = 200;
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		foreach ( [ 'gform_pre_render', 'gform_pre_validation', 'gform_pre_submission_filter', 'gform_admin_pre_render' ] as $hook ) {
			add_filter( $hook, 'bld_choicesrc_populate', 20, 1 );
		}
		add_filter( 'gform_field_validation', 'bld_choicesrc_validate', 20, 4 );
		add_action( 'gform_field_standard_settings', 'bld_choicesrc_setting', 10, 2 );
		add_action( 'gform_editor_js', 'bld_choicesrc_editor_js' );
	}
);

/** Choice field types this snippet fills. */
function bld_choicesrc_types() {
	return [ 'select', 'multiselect', 'radio', 'checkbox' ];
}

/** The field's source settings, cleaned, or null when it has none. */
function bld_choicesrc_config( $field ) {
	$raw = is_object( $field ) ? $field->bldChoiceSrc : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- field property.
	if ( ! is_array( $raw ) || ! in_array( $field->get_input_type(), bld_choicesrc_types(), true ) ) {
		return null;
	}
	$source = (string) ( $raw['source'] ?? '' );
	if ( ! in_array( $source, [ 'posts', 'users', 'terms', 'entries' ], true ) ) {
		return null;
	}
	return [
		'source'  => $source,
		'type'    => sanitize_key( (string) ( $raw['type'] ?? '' ) ),
		'filter'  => sanitize_text_field( (string) ( $raw['filter'] ?? '' ) ),
		'scope'   => in_array( $raw['scope'] ?? '', [ 'mine', 'all' ], true ) ? $raw['scope'] : 'mine',
		'public'  => ! empty( $raw['public'] ),
		'label'   => (string) ( $raw['label'] ?? '' ),
		'value'   => (string) ( $raw['value'] ?? '' ),
		'sort'    => in_array( $raw['sort'] ?? '', [ 'label_asc', 'label_desc', 'date_desc', 'date_asc' ], true ) ? $raw['sort'] : 'label_asc',
		'limit'   => max( 1, min( (int) ( $raw['limit'] ?? 0 ) ?: (int) BLD_CHOICESRC_MAX, (int) BLD_CHOICESRC_MAX, 500 ) ),
	];
}

/**
 * The [ label => value ] rows for a field, built once per request.
 *
 * @param GF_Field $field Field.
 * @param array    $form  Form.
 * @return array[] Each [ 'text' => string, 'value' => string ].
 */
function bld_choicesrc_rows( $field, $form ) {
	static $cache = [];
	$cfg = bld_choicesrc_config( $field );
	if ( ! $cfg ) {
		return [];
	}
	$key = md5( wp_json_encode( [ $cfg, get_current_user_id(), (int) rgar( $form, 'id' ), (int) $field->id ] ) );
	if ( isset( $cache[ $key ] ) ) {
		return $cache[ $key ];
	}
	$order = in_array( $cfg['sort'], [ 'date_desc', 'label_desc' ], true ) ? 'DESC' : 'ASC';
	$items = [];
	switch ( $cfg['source'] ) {
		case 'posts':
			$type = post_type_exists( $cfg['type'] ) ? $cfg['type'] : 'post';
			$args = [ 'post_type' => $type, 'post_status' => 'publish', 'numberposts' => $cfg['limit'], 'orderby' => str_starts_with( $cfg['sort'], 'date' ) ? 'date' : 'title', 'order' => $order, 'has_password' => false ];
			if ( preg_match( '/^([a-z0-9_-]+):([a-z0-9_,-]+)$/', $cfg['filter'], $m ) && taxonomy_exists( $m[1] ) ) {
				$args['tax_query'] = [ [ 'taxonomy' => $m[1], 'field' => 'slug', 'terms' => explode( ',', $m[2] ) ] ]; // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded by the limit.
			}
			foreach ( get_posts( apply_filters( 'bld_choicesrc_query', $args, 'posts', $field, $form ) ) as $post ) {
				if ( 'publish' === $post->post_status && empty( $post->post_password ) ) {
					$items[] = static fn( $t, $a ) => bld_choicesrc_post_token( $post, $t, $a );
				}
			}
			break;
		case 'users':
			if ( ! $cfg['public'] && ! current_user_can( 'list_users' ) ) {
				break;
			}
			$args = [ 'number' => $cfg['limit'], 'orderby' => str_starts_with( $cfg['sort'], 'date' ) ? 'registered' : 'display_name', 'order' => $order, 'fields' => 'all' ];
			if ( '' !== $cfg['filter'] ) {
				$args['role__in'] = array_map( 'sanitize_key', explode( ',', $cfg['filter'] ) );
			}
			foreach ( get_users( apply_filters( 'bld_choicesrc_query', $args, 'users', $field, $form ) ) as $user ) {
				$items[] = static fn( $t, $a ) => bld_choicesrc_user_token( $user, $t );
			}
			break;
		case 'terms':
			$tax  = taxonomy_exists( $cfg['type'] ) && is_taxonomy_viewable( $cfg['type'] ) ? $cfg['type'] : 'category';
			$args = [ 'taxonomy' => $tax, 'hide_empty' => 'empty' !== $cfg['filter'], 'number' => $cfg['limit'], 'orderby' => 'name', 'order' => $order ];
			$terms = get_terms( apply_filters( 'bld_choicesrc_query', $args, 'terms', $field, $form ) );
			foreach ( is_array( $terms ) ? $terms : [] as $term ) {
				$items[] = static fn( $t, $a ) => in_array( $t, [ 'term_id', 'name', 'slug', 'description', 'count' ], true ) ? (string) $term->$t : '';
			}
			break;
		case 'entries':
			$source_form = absint( $cfg['type'] );
			$criteria    = [ 'status' => 'active' ];
			$allowed     = $cfg['public'] || ( 'all' === $cfg['scope'] && GFCommon::current_user_can_any( 'gravityforms_view_entries' ) ) || ( 'mine' === $cfg['scope'] && is_user_logged_in() );
			if ( ! $source_form || ! $allowed ) {
				break;
			}
			if ( 'mine' === $cfg['scope'] && ! $cfg['public'] ) {
				$criteria['field_filters'] = [ [ 'key' => 'created_by', 'value' => get_current_user_id() ] ];
			}
			$criteria = apply_filters( 'bld_choicesrc_query', $criteria, 'entries', $field, $form );
			$entries  = GFAPI::get_entries( $source_form, $criteria, [ 'key' => 'date_created', 'direction' => 'ASC' === $order ? 'ASC' : 'DESC' ], [ 'offset' => 0, 'page_size' => $cfg['limit'] ] );
			foreach ( is_wp_error( $entries ) ? [] : $entries as $entry ) {
				$items[] = static fn( $t, $a ) => bld_choicesrc_entry_token( $entry, $t, $a );
			}
			break;
	}
	$rows = [];
	foreach ( $items as $read ) {
		$text  = bld_choicesrc_fill( '' !== $cfg['label'] ? $cfg['label'] : bld_choicesrc_default_template( $cfg['source'] ), $read );
		$value = bld_choicesrc_fill( '' !== $cfg['value'] ? $cfg['value'] : ( '' !== $cfg['label'] ? $cfg['label'] : bld_choicesrc_default_template( $cfg['source'] ) ), $read );
		if ( '' !== $text && '' !== $value ) {
			$rows[ $value ] = [ 'text' => $text, 'value' => $value ];
		}
	}
	$rows = array_values( $rows );
	if ( str_starts_with( $cfg['sort'], 'label' ) ) {
		usort( $rows, static fn( $a, $b ) => strnatcasecmp( $a['text'], $b['text'] ) * ( 'label_desc' === $cfg['sort'] ? -1 : 1 ) );
	}
	$cache[ $key ] = array_slice( $rows, 0, $cfg['limit'] );
	return $cache[ $key ];
}

/** Template used when none is set. */
function bld_choicesrc_default_template( $source ) {
	return [ 'posts' => '{post_title}', 'users' => '{display_name}', 'terms' => '{name}', 'entries' => '{id}' ][ $source ] ?? '';
}

/** Replaces {token} and {token:arg} with plain text from the item reader. */
function bld_choicesrc_fill( $template, $read ) {
	$out = preg_replace_callback( '/\{([A-Za-z_]+)(?::([A-Za-z0-9_.-]+))?\}/', static fn( $m ) => (string) $read( $m[1], $m[2] ?? '' ), $template );
	return trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( html_entity_decode( (string) $out, ENT_QUOTES ) ) ) );
}

/** A post token. */
function bld_choicesrc_post_token( $post, $token, $arg ) {
	switch ( $token ) {
		case 'ID':
			return (string) $post->ID;
		case 'post_title':
			return get_the_title( $post );
		case 'post_name':
		case 'post_date':
		case 'post_excerpt':
			return (string) $post->$token;
		case 'meta':
			return ( '' !== $arg && ! is_protected_meta( $arg, 'post' ) && is_scalar( get_post_meta( $post->ID, $arg, true ) ) ) ? (string) get_post_meta( $post->ID, $arg, true ) : '';
	}
	return '';
}

/** A user token. User meta other than the name fields is never read. */
function bld_choicesrc_user_token( $user, $token ) {
	return in_array( $token, [ 'ID', 'display_name', 'user_login', 'user_email', 'first_name', 'last_name' ], true ) ? (string) $user->$token : '';
}

/** An entry token. */
function bld_choicesrc_entry_token( $entry, $token, $arg ) {
	if ( 'id' === $token || 'date_created' === $token ) {
		return (string) rgar( $entry, $token );
	}
	if ( 'field' === $token && preg_match( '/^\d+(\.\d+)?$/', $arg ) ) {
		$value = rgar( $entry, $arg );
		return is_scalar( $value ) ? (string) $value : '';
	}
	return '';
}

/**
 * Fills each configured field's choices (and checkbox inputs).
 *
 * @param mixed $form Form.
 * @return mixed
 */
function bld_choicesrc_populate( $form ) {
	if ( ! is_array( $form ) || empty( $form['fields'] ) ) {
		return $form;
	}
	foreach ( $form['fields'] as $field ) {
		if ( ! bld_choicesrc_config( $field ) ) {
			continue;
		}
		$choices = [];
		foreach ( bld_choicesrc_rows( $field, $form ) as $row ) {
			$choices[] = [ 'text' => $row['text'], 'value' => $row['value'], 'isSelected' => false, 'price' => '' ];
		}
		$field->choices = $choices;
		if ( 'checkbox' === $field->get_input_type() ) {
			$inputs = [];
			$n      = 0;
			foreach ( $choices as $choice ) {
				++$n;
				// Gravity Forms skips input numbers that end in zero (1.10 would read as 1.1).
				if ( 0 === $n % 10 ) {
					++$n;
				}
				$inputs[] = [ 'id' => $field->id . '.' . $n, 'label' => $choice['text'], 'name' => '' ];
			}
			$field->inputs = $inputs;
		}
	}
	return $form;
}

/**
 * Refuses a value that is not in the list built for this field.
 *
 * @param mixed $result Validation result.
 * @param mixed $value  Submitted value.
 * @param mixed $form   Form.
 * @param mixed $field  Field.
 * @return mixed
 */
function bld_choicesrc_validate( $result, $value, $form, $field ) {
	if ( ! is_array( $result ) || empty( $result['is_valid'] ) || ! bld_choicesrc_config( $field ) ) {
		return $result;
	}
	$allowed = wp_list_pluck( bld_choicesrc_rows( $field, $form ), 'value' );
	$values  = is_array( $value ) ? $value : ( 'multiselect' === $field->get_input_type() && is_string( $value ) ? (array) json_decode( $value, true ) ?: explode( ',', $value ) : [ $value ] );
	foreach ( $values as $v ) {
		if ( is_scalar( $v ) && '' !== (string) $v && ! in_array( (string) $v, $allowed, true ) ) {
			$result['is_valid'] = false;
			$result['message']  = 'Please choose one of the listed options.';
			break;
		}
	}
	return $result;
}

/**
 * Prints the "Choices from" settings in the form editor.
 *
 * @param mixed $position Settings position.
 * @param mixed $form_id  Form ID.
 * @return void
 */
function bld_choicesrc_setting( $position, $form_id ) {
	if ( 1362 !== (int) $position ) {
		return;
	}
	$opts = static function ( $list ) {
		$out = '';
		foreach ( $list as $value => $label ) {
			$out .= '<option value="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</option>';
		}
		return $out;
	};
	$types = [];
	foreach ( get_post_types( [ 'public' => true ], 'objects' ) as $pt ) {
		$types[ $pt->name ] = $pt->labels->singular_name;
	}
	?>
	<li class="bld_choicesrc_setting field_setting">
		<fieldset>
			<legend class="section_label">Choices from</legend>
			<label for="bld_choicesrc_source">Source</label>
			<select id="bld_choicesrc_source" data-key="source"><?php echo $opts( [ '' => 'The choices above', 'posts' => 'Posts', 'users' => 'Users', 'terms' => 'Terms', 'entries' => 'Entries of another form' ] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $opts. ?></select>
			<div class="bld_choicesrc_more">
				<label for="bld_choicesrc_type">Post type, taxonomy or form ID</label>
				<input type="text" id="bld_choicesrc_type" data-key="type" list="bld_choicesrc_types" />
				<datalist id="bld_choicesrc_types"><?php echo $opts( $types ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $opts. ?></datalist>
				<label for="bld_choicesrc_filter">Filter</label>
				<input type="text" id="bld_choicesrc_filter" data-key="filter" aria-describedby="bld_choicesrc_filter_help" />
				<span class="howto" id="bld_choicesrc_filter_help">Posts: taxonomy:term-slug. Users: roles, comma separated. Terms: "empty" to include empty terms.</span>
				<label for="bld_choicesrc_scope">Entries to list</label>
				<select id="bld_choicesrc_scope" data-key="scope"><?php echo $opts( [ 'mine' => 'My entries', 'all' => 'All entries (people who can view entries)' ] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $opts. ?></select>
				<input type="checkbox" id="bld_choicesrc_public" data-key="public" /> <label for="bld_choicesrc_public" class="inline">Public: show this list to everyone</label><br />
				<label for="bld_choicesrc_label">Label template</label>
				<input type="text" id="bld_choicesrc_label" data-key="label" placeholder="{post_title}" />
				<label for="bld_choicesrc_value">Value template</label>
				<input type="text" id="bld_choicesrc_value" data-key="value" placeholder="{ID}" />
				<label for="bld_choicesrc_sort">Sort</label>
				<select id="bld_choicesrc_sort" data-key="sort"><?php echo $opts( [ 'label_asc' => 'Label A to Z', 'label_desc' => 'Label Z to A', 'date_desc' => 'Newest first', 'date_asc' => 'Oldest first' ] ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $opts. ?></select>
				<label for="bld_choicesrc_limit">Limit</label>
				<input type="number" id="bld_choicesrc_limit" data-key="limit" min="1" max="<?php echo (int) min( 500, (int) BLD_CHOICESRC_MAX ); ?>" />
			</div>
		</fieldset>
	</li>
	<?php
}

/** Saves and loads the settings in the form editor. */
function bld_choicesrc_editor_js() {
	?>
	<script>
	(function ($) {
		['select', 'multiselect', 'radio', 'checkbox'].forEach((type) => {
			if (window.fieldSettings && fieldSettings[type]) { fieldSettings[type] += ', .bld_choicesrc_setting'; }
		});
		const box = () => document.querySelector('.bld_choicesrc_setting');
		const read = () => {
			const out = {};
			box().querySelectorAll('[data-key]').forEach((el) => { out[el.dataset.key] = el.type === 'checkbox' ? el.checked : el.value; });
			return out;
		};
		const toggle = () => { box().querySelector('.bld_choicesrc_more').hidden = !box().querySelector('[data-key="source"]').value; };
		$(document).on('change input', '.bld_choicesrc_setting [data-key]', () => { SetFieldProperty('bldChoiceSrc', read()); toggle(); });
		$(document).on('gform_load_field_settings', (event, field) => {
			const cfg = field.bldChoiceSrc || {};
			box().querySelectorAll('[data-key]').forEach((el) => {
				if (el.type === 'checkbox') { el.checked = !!cfg[el.dataset.key]; } else { el.value = cfg[el.dataset.key] ?? (el.tagName === 'SELECT' ? el.options[0].value : ''); }
			});
			toggle();
		});
	})(jQuery);
	</script>
	<?php
}
