<?php
/**
 * Merge Tag Toolkit for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_mergetags_settings
 * @cleanup-on delete
 *
 * GOAL:
 * Add the merge tags and modifiers people ask for most, each with its own on/off switch, and a
 * tester that shows what any merge tag prints for a real entry, as HTML and as plain text.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later. 3.2.3 or later is best: it protects entry values in merge tags
 *   the same way this toolkit does.
 *
 * CONFIGURATION:
 * - `BLD_MERGETAGS_CAPABILITY`: capability needed to open Forms > Merge Tag Toolkit. Modules and
 *   their settings are set on that screen. The tester also needs `gravityforms_view_entries`.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Open Forms > Merge Tag Toolkit and switch on the modules you want. Date formats are on from
 *   the start; everything else is off until you switch it on.
 * - Each module you switch on adds its tags to the merge tag picker (the "{..}" button next to
 *   notification, confirmation and field settings).
 * - Use the Tester tab to try a merge tag on a real entry before you put it in an email.
 *
 * FEATURES:
 * - Date formats: `{Date:3:format:F j, Y}` and `{date_created:format:Y-m-d H:i}`, any PHP date
 *   format, in the site's time zone and language.
 * - Text before and after: `{Name:1:before[Dear ]:after[,]}` adds the text only when the field
 *   has a value.
 * - Checkboxes as a sentence: `{Colors:3:sentence}` prints "Red, Green and Blue".
 * - Check marks: `{Colors:3:checkmark}` lists every choice with a ticked or an empty box.
 * - Case and spaces: `{Name:1:upper}`, `:lower`, `:title` and `:nospaces`.
 * - Current date and time: `{current_date}`, `{current_date:Y-m-d}`, `{current_time:H:i}`.
 * - Query string values: `{query_param:utm_source}` reads ?utm_source= from the address. The
 *   older `{gogetthis:utm_source}` spelling works too, also in post content and widgets.
 * - Shortcodes in merge tags: `{shortcode:[gravityview id="5"]}` runs shortcodes you allow, from
 *   text an admin wrote, never from what a visitor typed.
 * - Post permalink: `{post_permalink}` links the post the entry created.
 * - Entry notes: `{entry_notes}`, `{entry_notes:last}` (newest only) and `{entry_notes:user}`
 *   (notes people wrote, not system notes).
 * - Site ID: `{blog_id}`.
 * - Tabs and line breaks: `{tab}` and `{newline}`.
 * - Choice values by default: `{Color:4}` prints the choice value instead of its label on the
 *   forms you pick; `{Color:4:text}` still prints the label.
 * - Hide hidden fields: `{all_fields:visible}` leaves out admin-only and hidden fields, and
 *   `{Phone:5:visible}` prints nothing when conditional logic hides the field for that entry.
 * - Uploads as images: `{Photos:6:images}` shows uploaded images as pictures (other files as
 *   links); `{Photos:6:images=300}` sets the width.
 * - User roles: `{user_role}`, `{user_primary_role}`, with `:display` for role names and
 *   `:separator(|)` for the joining text.
 *
 * FILTERS:
 * Switch modules on or off in code (slug => true or false):
 *
 *     add_filter( 'bld_mergetags_modules', function ( $modules ) {
 *         $modules['checkmark'] = true;
 *         return $modules;
 *     } );
 *
 * Change what a tag prints. $value is the plain text before escaping, except for check marks,
 * images and shortcodes in HTML, where it is the finished HTML; escape anything you add:
 *
 *     add_filter( 'bld_mergetags_value', function ( $value, $module, $tag, $format, $entry ) {
 *         return $value;
 *     }, 10, 5 );
 *
 * NOTES:
 * - The lite singles "Format Dates in Gravity Forms Merge Tags", "Prepend or Append Text to
 *   Gravity Forms Merge Tags", "List Checkbox Selections as a Sentence in Merge Tags" and
 *   "Current Date and Time Merge Tags for Gravity Forms" stand down while this toolkit runs the
 *   same module. An admin notice names any of their settings the toolkit does not match.
 * - Replaces the library snippets "Merge tag to retrieve GET parameters" and "Create user role
 *   merge tag". Deactivate those once the matching modules are on; a notice reminds you.
 * - `{user_role}` reads the person who made the entry (anonymous entries print the logged-out
 *   text). Where there is no entry yet, such as a field default value, it reads the person
 *   viewing the page.
 * - Query string values come from the current request. A page cache that ignores marketing
 *   parameters (utm_*) can show one visitor's value to another: keep such pages out of the
 *   cache, or load forms fresh with "Load Fresh Gravity Forms on Cached Pages". To keep a value
 *   with the entry, put the tag in a Hidden field's default value.
 * - Entry notes can be private. Use `{entry_notes}` in emails to your team, not to visitors.
 * - Values from entries are escaped for where the tag is used (HTML, plain text or a URL) and
 *   can never form new merge tags or shortcodes.
 */

// === BEGIN CONFIG ===
/**
 * Who can change the toolkit's settings.
 *
 * @config string Capability required to open the Forms > Merge Tag Toolkit screen
 */
const BLD_MERGETAGS_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

if ( ! defined( 'BLD_MERGETAGS_ACTIVE' ) ) {
	define( 'BLD_MERGETAGS_ACTIVE', true );
}

/**
 * Settings: module switches and module options, kept in one option.
 */
final class BLD_MergeTags_Store {

	const OPTION = 'bld_mergetags_settings';

	/**
	 * Modules: slug => [ name, what it does, tags ].
	 */
	const MODULES = [
		'date_format'    => [ 'Date formats', 'Any PHP date format, in the site time zone and language. Works on Date fields and on date_created, date_updated and payment_date.', '{Date:3:format:F j, Y} {date_created:format:Y-m-d H:i}' ],
		'prepend_append' => [ 'Text before and after', 'Adds text around a field value, only when the field has a value.', '{Name:1:before[Dear ]:after[,]}' ],
		'sentence_list'  => [ 'Checkboxes as a sentence', 'Lists checked choices as a sentence: Red, Green and Blue.', '{Colors:3:sentence} {Colors:3:value,sentence}' ],
		'checkmark'      => [ 'Check marks', 'Lists every choice with a ticked or an empty box.', '{Colors:3:checkmark}' ],
		'text_modifiers' => [ 'Case and spaces', 'Upper case, lower case, title case, or the value with its spaces removed.', '{Name:1:upper} {Name:1:lower} {Name:1:title} {Code:2:nospaces}' ],
		'current_date'   => [ 'Current date and time', 'Today or now, in the site time zone, in the site format or one you give.', '{current_date} {current_date:Y-m-d} {current_time:H:i}' ],
		'query_param'    => [ 'Query string values', 'A value from the page address, such as ?utm_source=. The older gogetthis spelling also works in post content and widgets.', '{query_param:utm_source} {gogetthis:utm_source}' ],
		'shortcodes'     => [ 'Shortcodes in merge tags', 'Runs a shortcode you allow below, from text an admin wrote. {entry_id} and {form_id} may be used inside it.', '{shortcode:[gravityview id="5"]}' ],
		'post_permalink' => [ 'Post permalink', 'The address of the post the entry created.', '{post_permalink}' ],
		'entry_notes'    => [ 'Entry notes', 'The entry notes. last: newest only. user: notes people wrote, not system notes.', '{entry_notes} {entry_notes:last} {entry_notes:user}' ],
		'blog_id'        => [ 'Site ID', 'The ID of the current site.', '{blog_id}' ],
		'tab_newline'    => [ 'Tabs and line breaks', 'A tab, or a line break (a <br> in HTML).', '{tab} {newline}' ],
		'choice_values'  => [ 'Choice values by default', 'Plain choice field tags print the choice value instead of its label. Add :text to print the label.', '{Color:4} {Color:4:text}' ],
		'visible_only'   => [ 'Hide hidden fields', 'all_fields:visible leaves out admin-only and hidden fields. :visible on a field prints nothing when conditional logic hides it.', '{all_fields:visible} {Phone:5:visible}' ],
		'file_images'    => [ 'Uploads as images', 'Shows uploaded images as pictures and other files as links.', '{Photos:6:images} {Photos:6:images=300}' ],
		'user_role'      => [ 'User roles', 'Roles of the person who made the entry (or who is viewing). display: role names. separator(|): joining text.', '{user_role} {user_primary_role} {user_role:display:separator( | )}' ],
	];

	/** @var array|null */
	private static $cache = null;

	/** @var array|null */
	private static $enabled = null;

	/**
	 * All settings, with defaults filled in.
	 *
	 * @return array
	 */
	public static function get() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$raw     = get_option( self::OPTION, [] );
		$raw     = is_array( $raw ) ? $raw : [];
		$modules = [];
		foreach ( array_keys( self::MODULES ) as $slug ) {
			$modules[ $slug ] = isset( $raw['modules'] ) && is_array( $raw['modules'] ) ? ! empty( $raw['modules'][ $slug ] ) : 'date_format' === $slug;
		}
		self::$cache = [
			'modules'         => $modules,
			'sentence_and'    => isset( $raw['sentence_and'] ) ? (string) $raw['sentence_and'] : 'and',
			'sentence_serial' => ! empty( $raw['sentence_serial'] ),
			'choice_forms'    => isset( $raw['choice_forms'] ) && is_array( $raw['choice_forms'] ) ? array_values( array_map( 'absint', $raw['choice_forms'] ) ) : [],
			'role_separator'  => isset( $raw['role_separator'] ) ? (string) $raw['role_separator'] : ', ',
			'role_logged_out' => isset( $raw['role_logged_out'] ) ? (string) $raw['role_logged_out'] : '',
			'role_display'    => ! empty( $raw['role_display'] ),
			'shortcodes'      => isset( $raw['shortcodes'] ) && is_array( $raw['shortcodes'] ) ? array_values( array_filter( array_map( 'strval', $raw['shortcodes'] ) ) ) : [],
			'image_width'     => isset( $raw['image_width'] ) ? max( 16, min( 2000, (int) $raw['image_width'] ) ) : 150,
		];
		return self::$cache;
	}

	/**
	 * Saves settings and forgets cached values.
	 *
	 * @param array $settings Settings, already validated.
	 * @return void
	 */
	public static function save( $settings ) {
		update_option( self::OPTION, $settings, false );
		self::$cache   = null;
		self::$enabled = null;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function setting( $key ) {
		$settings = self::get();
		return $settings[ $key ] ?? null;
	}

	/**
	 * Whether a module is on, after the bld_mergetags_modules filter.
	 *
	 * @param string $slug Module slug.
	 * @return bool
	 */
	public static function module_enabled( $slug ) {
		if ( null === self::$enabled ) {
			$settings = self::get();
			$enabled  = apply_filters( 'bld_mergetags_modules', $settings['modules'] );
			self::$enabled = is_array( $enabled ) ? $enabled : $settings['modules'];
		}
		return ! empty( self::$enabled[ (string) $slug ] );
	}
}

/**
 * The merge tag work: one pass before Gravity Forms replaces its own tags, one pass after.
 */
final class BLD_MergeTags_Runtime {

	/** @var array Parked values: placeholder => output. */
	private static $held = [];

	/**
	 * Wires the hooks. Module-specific hooks load only when their module is on.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'gform_pre_replace_merge_tags', [ __CLASS__, 'pre_replace' ], 10, 7 );
		add_filter( 'gform_replace_merge_tags', [ __CLASS__, 'late' ], 10, 7 );
		add_filter( 'gform_custom_merge_tags', [ __CLASS__, 'picker' ], 10, 4 );
		if ( BLD_MergeTags_Store::module_enabled( 'visible_only' ) ) {
			add_filter( 'gform_merge_tag_filter', [ __CLASS__, 'all_fields_visible' ], 10, 6 );
		}
		if ( BLD_MergeTags_Store::module_enabled( 'query_param' ) ) {
			foreach ( [ 'the_content', 'the_excerpt', 'widget_text', 'widget_block_content', 'gravityview/field_output/html' ] as $hook ) {
				add_filter( $hook, [ __CLASS__, 'query_in_content' ], 12, 1 );
			}
		}
	}

	/**
	 * Whether a module is on.
	 *
	 * @param string $slug Module slug.
	 * @return bool
	 */
	private static function on( $slug ) {
		return BLD_MergeTags_Store::module_enabled( $slug );
	}

	/**
	 * Before Gravity Forms: handles the toolkit's tags and modifiers in the text as written.
	 *
	 * @param string $text       Text (filter value).
	 * @param mixed  $form       Form or false.
	 * @param mixed  $entry      Entry or false.
	 * @param bool   $url_encode URL context.
	 * @param bool   $esc_html   HTML escaping requested.
	 * @param bool   $nl2br      Line breaks requested.
	 * @param string $format     html, text or url.
	 * @return string
	 */
	public static function pre_replace( $text, $form = false, $entry = false, $url_encode = false, $esc_html = false, $nl2br = false, $format = 'html' ) {
		if ( ! is_string( $text ) || false === strpos( $text, '{' ) ) {
			return $text;
		}
		$ctx = self::ctx( $form, $entry, $url_encode, $esc_html, $nl2br, $format );
		// Order matters: shortcodes read the text exactly as an admin wrote it, and modules that
		// hand a plain tag back (before/after, visible) run before the modules that read it.
		$steps = [ 'shortcodes', 'prepend_append', 'visible_only', 'text_modifiers', 'date_format', 'sentence_list', 'checkmark', 'file_images', 'choice_values' ];
		foreach ( $steps as $slug ) {
			if ( self::on( $slug ) && false !== strpos( $text, '{' ) ) {
				$text = call_user_func( [ __CLASS__, 'module_' . $slug ], $text, $ctx );
			}
		}
		if ( self::on( 'post_permalink' ) ) {
			$text = self::module_post_permalink( $text, $ctx );
		}
		if ( self::on( 'entry_notes' ) ) {
			$text = self::module_entry_notes( $text, $ctx );
		}
		return self::simple_tags( $text, $ctx );
	}

	/**
	 * After Gravity Forms: tags that also work in field default values, then the parked values.
	 *
	 * @param string $text       Text (filter value).
	 * @param mixed  $form       Form or false.
	 * @param mixed  $entry      Entry or false.
	 * @param bool   $url_encode URL context.
	 * @param bool   $esc_html   HTML escaping requested.
	 * @param bool   $nl2br      Line breaks requested.
	 * @param string $format     html, text or url.
	 * @return string
	 */
	public static function late( $text, $form = false, $entry = false, $url_encode = false, $esc_html = false, $nl2br = false, $format = 'html' ) {
		if ( ! is_string( $text ) || false === strpos( $text, '{' ) ) {
			return $text;
		}
		$text = self::simple_tags( $text, self::ctx( $form, $entry, $url_encode, $esc_html, $nl2br, $format ) );
		return self::release( $text );
	}

	/**
	 * Tags that need no field: current date, query values, roles, site ID, tabs.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function simple_tags( $text, $ctx ) {
		foreach ( [ 'current_date', 'query_param', 'user_role', 'blog_id', 'tab_newline' ] as $slug ) {
			if ( self::on( $slug ) && false !== strpos( $text, '{' ) ) {
				$text = call_user_func( [ __CLASS__, 'module_' . $slug ], $text, $ctx );
			}
		}
		return $text;
	}

	/**
	 * Context of one merge tag pass.
	 *
	 * @param mixed  $form       Form.
	 * @param mixed  $entry      Entry.
	 * @param bool   $url_encode URL context.
	 * @param bool   $esc_html   HTML escaping requested.
	 * @param bool   $nl2br      Line breaks requested.
	 * @param string $format     html, text or url.
	 * @return array
	 */
	private static function ctx( $form, $entry, $url_encode, $esc_html, $nl2br, $format ) {
		return [
			'form'       => is_array( $form ) ? $form : false,
			'entry'      => is_array( $entry ) ? $entry : [],
			'url_encode' => (bool) $url_encode,
			'esc_html'   => (bool) $esc_html,
			'nl2br'      => (bool) $nl2br,
			'format'     => in_array( $format, [ 'html', 'text', 'url' ], true ) ? $format : 'html',
		];
	}

	/**
	 * Whether the output is HTML (and not a URL).
	 *
	 * @param array $ctx Context.
	 * @return bool
	 */
	private static function is_html( $ctx ) {
		return 'html' === $ctx['format'] && ! $ctx['url_encode'];
	}

	/**
	 * Escapes plain text for where the tag is used and parks it, so Gravity Forms reads none of
	 * it as merge tags. Mirrors what Gravity Forms 3.2.3 does for its own values.
	 *
	 * @param string $value  Plain text.
	 * @param array  $ctx    Context.
	 * @param string $module Module slug.
	 * @param string $tag    The merge tag as written.
	 * @param string $kind   text or url (a URL is escaped with esc_url in HTML).
	 * @return string Placeholder.
	 */
	private static function text_out( $value, $ctx, $module, $tag, $kind = 'text' ) {
		$value = (string) apply_filters( 'bld_mergetags_value', (string) $value, $module, $tag, $ctx['format'], $ctx['entry'] );
		if ( $ctx['url_encode'] ) {
			$value = urlencode( $value );
		} elseif ( 'url' === $kind && 'html' === $ctx['format'] ) {
			$value = esc_url( $value );
		} elseif ( $ctx['esc_html'] || 'html' === $ctx['format'] ) {
			$value = esc_html( $value );
		}
		if ( 'url' !== $ctx['format'] ) {
			$value = GFCommon::encode_shortcodes( $value );
		}
		return self::hold( $value );
	}

	/**
	 * Parks finished HTML (built by the toolkit with escaped parts).
	 *
	 * @param string $html   HTML.
	 * @param array  $ctx    Context.
	 * @param string $module Module slug.
	 * @param string $tag    The merge tag as written.
	 * @return string Placeholder.
	 */
	private static function html_out( $html, $ctx, $module, $tag ) {
		$html = (string) apply_filters( 'bld_mergetags_value', (string) $html, $module, $tag, $ctx['format'], $ctx['entry'] );
		return self::hold( GFCommon::encode_shortcodes( $html ) );
	}

	/**
	 * Parks a value behind a placeholder Gravity Forms does not recognise.
	 *
	 * @param string $value Output.
	 * @return string Placeholder.
	 */
	private static function hold( $value ) {
		$key                = '{bld_mt_' . wp_generate_password( 12, false ) . '}';
		self::$held[ $key ] = (string) $value;
		return $key;
	}

	/**
	 * Puts parked values back, protected so Gravity Forms' final pass shows them as plain text.
	 * Only placeholders in this text are taken, so nested merge tag passes do not interfere.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function release( $text ) {
		if ( false === strpos( $text, '{bld_mt_' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{bld_mt_[A-Za-z0-9]{12}}/',
			static function ( $m ) {
				if ( ! isset( self::$held[ $m[0] ] ) ) {
					return '';
				}
				$value = self::$held[ $m[0] ];
				unset( self::$held[ $m[0] ] );
				return GFCommon::encode_merge_tag( $value );
			},
			$text
		);
	}

	/**
	 * Undoes Gravity Forms' protective encoding on a value rendered as plain text.
	 *
	 * @param string $value Rendered value.
	 * @return string
	 */
	private static function plain( $value ) {
		return str_replace( [ '&#91;', '&#93;', '&#92;', '&#x7b;' ], [ '[', ']', '\\', '{' ], (string) $value );
	}

	/**
	 * Renders one plain field tag as text, through Gravity Forms.
	 *
	 * @param string $tag Merge tag.
	 * @param array  $ctx Context.
	 * @return string
	 */
	private static function render_text( $tag, $ctx ) {
		return self::plain( GFCommon::replace_variables( $tag, $ctx['form'], $ctx['entry'], false, false, false, 'text' ) );
	}

	/**
	 * A field of the form, or null.
	 *
	 * @param array $ctx Context.
	 * @param mixed $id  Field ID.
	 * @return GF_Field|null
	 */
	private static function field( $ctx, $id ) {
		if ( ! $ctx['form'] ) {
			return null;
		}
		$field = GFAPI::get_field( $ctx['form'], (int) $id );
		return $field instanceof GF_Field ? $field : null;
	}

	/**
	 * Splits a modifier string ("value,sentence" or ":a:b") into lower-case parts.
	 *
	 * @param string $mods Modifiers.
	 * @return string[]
	 */
	private static function mods( $mods ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/[,:]/', strtolower( (string) $mods ) ) ), 'strlen' ) );
	}

	/**
	 * Builds a plain field tag.
	 *
	 * @param string   $label Label part.
	 * @param string   $id    Field or input ID.
	 * @param string[] $mods  Modifiers to keep.
	 * @return string
	 */
	private static function tag( $label, $id, $mods = [] ) {
		return '{' . $label . ':' . $id . ( $mods ? ':' . implode( ',', $mods ) : '' ) . '}';
	}

	/**
	 * Selected values of a choice field in an entry.
	 *
	 * @param GF_Field $field Field.
	 * @param array    $entry Entry.
	 * @return string[]
	 */
	private static function selected( $field, $entry ) {
		$type = $field->get_input_type();
		if ( 'checkbox' === $type ) {
			$values = [];
			foreach ( (array) $field->inputs as $input ) {
				$v = (string) rgar( $entry, (string) $input['id'] );
				if ( '' !== $v ) {
					$values[] = $v;
				}
			}
			return $values;
		}
		$raw = rgar( $entry, (string) $field->id );
		if ( 'multiselect' === $type ) {
			return array_values( array_filter( array_map( 'strval', method_exists( $field, 'to_array' ) ? (array) $field->to_array( $raw ) : explode( ',', (string) $raw ) ), 'strlen' ) );
		}
		return '' === (string) $raw ? [] : [ (string) $raw ];
	}

	/**
	 * Label of a choice value, or the value itself.
	 *
	 * @param GF_Field $field Field.
	 * @param string   $value Value.
	 * @return string
	 */
	private static function choice_text( $field, $value ) {
		foreach ( (array) $field->choices as $choice ) {
			if ( (string) rgar( $choice, 'value' ) === (string) $value ) {
				return (string) rgar( $choice, 'text' );
			}
		}
		return (string) $value;
	}

	/**
	 * {shortcode:[name ...]}: runs an allowed shortcode written into the template.
	 *
	 * This runs before Gravity Forms puts entry values in, so the shortcode text is always what an
	 * admin wrote. Only {entry_id} and {form_id} (numbers) may be used inside it.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_shortcodes( $text, $ctx ) {
		if ( false === stripos( $text, '{shortcode:' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{shortcode:(\[(?:[^{}]|{entry_id}|{form_id})*\])}/i',
			static function ( $m ) use ( $ctx ) {
				$inner = str_ireplace(
					[ '{entry_id}', '{form_id}' ],
					[ (string) absint( rgar( $ctx['entry'], 'id' ) ), (string) absint( $ctx['form'] ? rgar( $ctx['form'], 'id' ) : rgar( $ctx['entry'], 'form_id' ) ) ],
					$m[1]
				);
				$inner = html_entity_decode( $inner, ENT_QUOTES, 'UTF-8' );
				if ( ! preg_match( '/^\[([A-Za-z0-9_-]+)/', $inner, $name ) ) {
					return '';
				}
				$allowed = BLD_MergeTags_Store::setting( 'shortcodes' );
				if ( ! in_array( $name[1], (array) $allowed, true ) || ! shortcode_exists( $name[1] ) ) {
					return '';
				}
				// The whole text must be one shortcode of the allowed name, so nothing else runs.
				if ( ! preg_match( '/^' . get_shortcode_regex( [ $name[1] ] ) . '$/s', $inner ) ) {
					return '';
				}
				$output = (string) do_shortcode( $inner );
				if ( self::is_html( $ctx ) ) {
					return self::html_out( $output, $ctx, 'shortcodes', $m[0] );
				}
				return self::text_out( trim( wp_strip_all_tags( $output ) ), $ctx, 'shortcodes', $m[0] );
			},
			$text
		);
	}

	/**
	 * {Label:ID:before[..]:after[..]}: text around a value, only when it has one.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_prepend_append( $text, $ctx ) {
		if ( ( false === stripos( $text, ':before[' ) && false === stripos( $text, ':after[' ) ) || ! $ctx['form'] ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{([^{}:]*):(\d+(?:\.\d+)?)((?::[^{}:\[\]]+)*?)((?::(?:before|after)\[[^\]{}]*\])+)}/i',
			static function ( $m ) use ( $ctx ) {
				$plain = '{' . $m[1] . ':' . $m[2] . $m[3] . '}';
				$inner = GFCommon::replace_variables( $plain, $ctx['form'], $ctx['entry'], $ctx['url_encode'], $ctx['esc_html'], $ctx['nl2br'], $ctx['format'] );
				if ( '' === trim( wp_strip_all_tags( html_entity_decode( (string) $inner, ENT_QUOTES ) ) ) ) {
					return '';
				}
				preg_match_all( '/:(before|after)\[([^\]{}]*)\]/i', $m[4], $parts, PREG_SET_ORDER );
				$before = '';
				$after  = '';
				foreach ( $parts as $part ) {
					if ( 'before' === strtolower( $part[1] ) ) {
						$before = $part[2];
					} else {
						$after = $part[2];
					}
				}
				// The plain tag goes back to Gravity Forms (and the toolkit's later steps) so the
				// value gets the same escaping and protection as any other tag.
				return ( '' === $before ? '' : self::text_out( $before, $ctx, 'prepend_append', $m[0] ) )
					. $plain
					. ( '' === $after ? '' : self::text_out( $after, $ctx, 'prepend_append', $m[0] ) );
			},
			$text
		);
	}

	/**
	 * {Label:ID:visible}: nothing when conditional logic hides the field for this entry.
	 * {all_fields:visible}: adds Gravity Forms' own noadmin and nohidden options.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_visible_only( $text, $ctx ) {
		if ( false === stripos( $text, 'visible' ) ) {
			return $text;
		}
		$text = (string) preg_replace_callback(
			'/{all_fields:([^{}]*)}/i',
			static function ( $m ) {
				$options = array_map( 'trim', explode( ',', strtolower( $m[1] ) ) );
				if ( ! in_array( 'visible', $options, true ) ) {
					return $m[0];
				}
				$options = array_values( array_unique( array_merge( $options, [ 'noadmin', 'nohidden' ] ) ) );
				return '{all_fields:' . implode( ',', array_filter( $options, 'strlen' ) ) . '}';
			},
			$text
		);
		if ( ! $ctx['form'] ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{([^{}:]*):(\d+(?:\.\d+)?):([a-z0-9_\s,=]*\bvisible\b[a-z0-9_\s,=]*)}/i',
			static function ( $m ) use ( $ctx ) {
				$field = self::field( $ctx, $m[2] );
				if ( ! $field ) {
					return $m[0];
				}
				if ( GFFormsModel::is_field_hidden( $ctx['form'], $field, [], $ctx['entry'] ) ) {
					return '';
				}
				$rest = array_values( array_diff( self::mods( $m[3] ), [ 'visible' ] ) );
				return self::tag( $m[1], $m[2], $rest );
			},
			$text
		);
	}

	/**
	 * Leaves fields with "Hidden" visibility out of {all_fields:visible}.
	 *
	 * @param mixed  $value     Value (filter value).
	 * @param string $merge_tag Merge tag name.
	 * @param string $options   Options.
	 * @param mixed  $field     Field.
	 * @param mixed  $raw       Raw value.
	 * @param string $format    Format.
	 * @return mixed
	 */
	public static function all_fields_visible( $value, $merge_tag = '', $options = '', $field = null, $raw = null, $format = 'html' ) {
		if ( 'all_fields' !== $merge_tag || ! is_object( $field ) || ! in_array( 'visible', array_map( 'trim', explode( ',', strtolower( (string) $options ) ) ), true ) ) {
			return $value;
		}
		return 'hidden' === (string) $field->visibility ? false : $value;
	}

	/**
	 * {Label:ID:upper|lower|title|nospaces}.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_text_modifiers( $text, $ctx ) {
		if ( ! $ctx['form'] || ! preg_match( '/:[^{}]*\b(?:upper|lower|title|nospaces)\b/i', $text ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{([^{}:]*):(\d+(?:\.\d+)?):([a-z0-9_\s,=]*\b(?:upper|lower|title|nospaces)\b[a-z0-9_\s,=]*)}/i',
			static function ( $m ) use ( $ctx ) {
				if ( ! self::field( $ctx, $m[2] ) ) {
					return $m[0];
				}
				$mods  = self::mods( $m[3] );
				$ours  = array_values( array_intersect( $mods, [ 'upper', 'lower', 'title', 'nospaces' ] ) );
				$value = self::render_text( self::tag( $m[1], $m[2], array_values( array_diff( $mods, $ours ) ) ), $ctx );
				foreach ( $ours as $mod ) {
					if ( 'upper' === $mod ) {
						$value = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $value, 'UTF-8' ) : strtoupper( $value );
					} elseif ( 'lower' === $mod ) {
						$value = function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
					} elseif ( 'title' === $mod ) {
						$value = function_exists( 'mb_convert_case' ) ? mb_convert_case( $value, MB_CASE_TITLE, 'UTF-8' ) : ucwords( strtolower( $value ) );
					} else {
						$value = (string) preg_replace( '/\s+/u', '', $value );
					}
				}
				return self::text_out( $value, $ctx, 'text_modifiers', $m[0] );
			},
			$text
		);
	}

	/**
	 * Formats one date. Field values are calendar dates; entry dates are UTC date-times.
	 *
	 * @param string $raw     Stored value.
	 * @param string $pattern PHP date format.
	 * @param bool   $is_utc  Stored as UTC date-time.
	 * @return string
	 */
	private static function format_date( $raw, $pattern, $is_utc ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw || '' === $pattern ) {
			return '';
		}
		if ( $is_utc ) {
			$time = strtotime( $raw . ' UTC' );
			return false === $time ? '' : (string) wp_date( $pattern, $time );
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $raw, wp_timezone() );
		return $date ? (string) wp_date( $pattern, $date->getTimestamp(), wp_timezone() ) : '';
	}

	/**
	 * {Date:ID:format:FMT} and {date_created|date_updated|payment_date:format:FMT}.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_date_format( $text, $ctx ) {
		if ( false === stripos( $text, ':format:' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{(?:([^{}:]*):(\d+)|(date_created|date_updated|payment_date)):format:([^{}]+)}/i',
			static function ( $m ) use ( $ctx ) {
				if ( '' !== $m[2] ) {
					$field = self::field( $ctx, $m[2] );
					if ( ! $field || 'date' !== $field->get_input_type() ) {
						return $m[0];
					}
					$value = self::format_date( rgar( $ctx['entry'], $m[2] ), $m[4], false );
				} else {
					$value = self::format_date( rgar( $ctx['entry'], strtolower( $m[3] ) ), $m[4], true );
				}
				return self::text_out( $value, $ctx, 'date_format', $m[0] );
			},
			$text
		);
	}

	/**
	 * {Label:ID:sentence}: checked choices as a sentence.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_sentence_list( $text, $ctx ) {
		if ( false === stripos( $text, 'sentence' ) || ! $ctx['form'] ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{([^{}:]*):(\d+):([a-z_\s,]*\bsentence\b[a-z_\s,]*)}/i',
			static function ( $m ) use ( $ctx ) {
				$field = self::field( $ctx, $m[2] );
				if ( ! $field || ! in_array( $field->get_input_type(), [ 'checkbox', 'multiselect' ], true ) ) {
					return $m[0];
				}
				$use_values = in_array( 'value', self::mods( $m[3] ), true );
				$items      = [];
				foreach ( self::selected( $field, $ctx['entry'] ) as $value ) {
					$items[] = $use_values ? $value : self::choice_text( $field, $value );
				}
				return self::text_out( self::sentence( $items ), $ctx, 'sentence_list', $m[0] );
			},
			$text
		);
	}

	/**
	 * Joins items as a sentence with the joining word from the settings.
	 *
	 * @param string[] $items Items.
	 * @return string
	 */
	private static function sentence( $items ) {
		$count = count( $items );
		if ( $count < 2 ) {
			return (string) reset( $items );
		}
		$and  = trim( (string) BLD_MergeTags_Store::setting( 'sentence_and' ) );
		$last = array_pop( $items );
		$sep  = ( BLD_MergeTags_Store::setting( 'sentence_serial' ) && $count > 2 ) ? ', ' : ' ';
		return implode( ', ', $items ) . $sep . ( '' === $and ? '' : $and . ' ' ) . $last;
	}

	/**
	 * {Label:ID:checkmark}: every choice with a ticked or an empty box.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_checkmark( $text, $ctx ) {
		if ( false === stripos( $text, 'checkmark' ) || ! $ctx['form'] ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{([^{}:]*):(\d+):([a-z_\s,]*\bcheckmark\b[a-z_\s,]*)}/i',
			static function ( $m ) use ( $ctx ) {
				$field = self::field( $ctx, $m[2] );
				if ( ! $field || empty( $field->choices ) || ! in_array( $field->get_input_type(), [ 'checkbox', 'radio', 'select', 'multiselect' ], true ) ) {
					return $m[0];
				}
				$mods = self::mods( $m[3] );
				if ( $ctx['url_encode'] ) {
					return self::tag( $m[1], $m[2], array_values( array_diff( $mods, [ 'checkmark' ] ) ) );
				}
				$use_values = in_array( 'value', $mods, true );
				$selected   = self::selected( $field, $ctx['entry'] );
				$rows       = [];
				foreach ( (array) $field->choices as $choice ) {
					$value  = (string) rgar( $choice, 'value' );
					$rows[] = [ $use_values ? $value : (string) rgar( $choice, 'text' ), in_array( $value, $selected, true ) ];
				}
				// A value no choice matches (an "Other" answer) is listed as ticked.
				$known = array_map( 'strval', array_column( (array) $field->choices, 'value' ) );
				foreach ( $selected as $value ) {
					if ( ! in_array( $value, $known, true ) ) {
						$rows[] = [ $value, true ];
					}
				}
				if ( self::is_html( $ctx ) ) {
					$html = '<ul style="list-style:none;margin:0;padding:0">';
					foreach ( $rows as $row ) {
						$html .= '<li>' . ( $row[1] ? '&#9745;' : '&#9744;' ) . ' ' . esc_html( wp_strip_all_tags( $row[0] ) ) . '</li>';
					}
					return self::html_out( $html . '</ul>', $ctx, 'checkmark', $m[0] );
				}
				$lines = [];
				foreach ( $rows as $row ) {
					$lines[] = ( $row[1] ? '[x] ' : '[ ] ' ) . wp_strip_all_tags( $row[0] );
				}
				return self::text_out( implode( "\n", $lines ), $ctx, 'checkmark', $m[0] );
			},
			$text
		);
	}

	/**
	 * {Label:ID:images} and {Label:ID:images=300}: uploads as pictures.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_file_images( $text, $ctx ) {
		if ( false === stripos( $text, 'images' ) || ! $ctx['form'] ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{([^{}:]*):(\d+):([a-z0-9_\s,=]*\bimages(?:=\d+)?[a-z0-9_\s,=]*)}/i',
			static function ( $m ) use ( $ctx ) {
				$field = self::field( $ctx, $m[2] );
				if ( ! $field || 'fileupload' !== $field->get_input_type() ) {
					return $m[0];
				}
				$mods  = self::mods( $m[3] );
				$width = (int) BLD_MergeTags_Store::setting( 'image_width' );
				$rest  = [];
				foreach ( $mods as $mod ) {
					if ( preg_match( '/^images(?:=(\d+))?$/', $mod, $w ) ) {
						$width = isset( $w[1] ) ? max( 16, min( 2000, (int) $w[1] ) ) : $width;
					} else {
						$rest[] = $mod;
					}
				}
				if ( $ctx['url_encode'] ) {
					return self::tag( $m[1], $m[2], $rest );
				}
				$raw = rgar( $ctx['entry'], (string) $field->id );
				if ( '' === (string) $raw ) {
					return '';
				}
				$files = [];
				foreach ( (array) $field->to_array( $raw ) as $file ) {
					$file = is_array( $file ) ? (string) rgar( $file, 'tmp_url' ) : (string) $file;
					if ( '' === $file ) {
						continue;
					}
					$path    = (string) wp_parse_url( $file, PHP_URL_PATH );
					$files[] = [
						'url'  => str_replace( ' ', '%20', (string) $field->get_download_url( $file, false, absint( rgar( $ctx['entry'], 'id' ) ) ) ),
						'name' => wp_basename( '' !== $path ? $path : $file ),
					];
				}
				if ( ! self::is_html( $ctx ) ) {
					return self::text_out( implode( "\n", array_column( $files, 'url' ) ), $ctx, 'file_images', $m[0] );
				}
				$html = [];
				foreach ( $files as $file ) {
					$ext = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
					if ( in_array( $ext, [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' ], true ) ) {
						$html[] = sprintf( '<a href="%1$s"><img src="%1$s" alt="%2$s" width="%3$d" style="max-width:100%%;height:auto"></a>', esc_url( $file['url'] ), esc_attr( $file['name'] ), $width );
					} else {
						$html[] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( $file['url'] ), esc_html( $file['name'] ) );
					}
				}
				return self::html_out( implode( ' ', $html ), $ctx, 'file_images', $m[0] );
			},
			$text
		);
	}

	/**
	 * {Label:ID} on a choice field: the value instead of the label, on the chosen forms.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_choice_values( $text, $ctx ) {
		if ( ! $ctx['form'] ) {
			return $text;
		}
		$forms = (array) BLD_MergeTags_Store::setting( 'choice_forms' );
		if ( $forms && ! in_array( (int) rgar( $ctx['form'], 'id' ), $forms, true ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{([^{}:]*):(\d+(?:\.\d+)?)}/',
			static function ( $m ) use ( $ctx ) {
				$field = self::field( $ctx, $m[2] );
				if ( ! $field || empty( $field->choices ) || GFCommon::is_product_field( $field->type ) || ! in_array( $field->get_input_type(), [ 'select', 'radio', 'checkbox', 'multiselect' ], true ) ) {
					return $m[0];
				}
				return self::tag( $m[1], $m[2], [ 'value' ] );
			},
			$text
		);
	}

	/**
	 * {post_permalink}.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_post_permalink( $text, $ctx ) {
		if ( false === stripos( $text, '{post_permalink}' ) ) {
			return $text;
		}
		$post_id = absint( rgar( $ctx['entry'], 'post_id' ) );
		$url     = $post_id ? (string) get_permalink( $post_id ) : '';
		return str_ireplace( '{post_permalink}', self::text_out( $url, $ctx, 'post_permalink', '{post_permalink}', 'url' ), $text );
	}

	/**
	 * {entry_notes}, {entry_notes:last}, {entry_notes:user}.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_entry_notes( $text, $ctx ) {
		if ( false === stripos( $text, '{entry_notes' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{entry_notes(?::([a-z,\s]*))?}/i',
			static function ( $m ) use ( $ctx ) {
				$entry_id = absint( rgar( $ctx['entry'], 'id' ) );
				$mods     = self::mods( $m[1] ?? '' );
				if ( ! $entry_id ) {
					return self::text_out( '', $ctx, 'entry_notes', $m[0] );
				}
				$criteria = [ 'entry_id' => $entry_id ];
				if ( in_array( 'user', $mods, true ) ) {
					$criteria['note_type'] = 'user';
				}
				$notes = GFAPI::get_notes( $criteria );
				$notes = is_array( $notes ) ? array_values( $notes ) : [];
				if ( $notes && in_array( 'last', $mods, true ) ) {
					$notes = [ end( $notes ) ];
				}
				$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
				$rows   = [];
				foreach ( $notes as $note ) {
					$time   = strtotime( (string) $note->date_created . ' UTC' );
					$rows[] = [ (string) $note->user_name, false === $time ? '' : (string) wp_date( $format, $time ), wp_strip_all_tags( (string) $note->value ) ];
				}
				if ( self::is_html( $ctx ) ) {
					if ( ! $rows ) {
						return self::html_out( '', $ctx, 'entry_notes', $m[0] );
					}
					$html = '<ul style="margin:0;padding-left:18px">';
					foreach ( $rows as $row ) {
						$html .= '<li><strong>' . esc_html( $row[0] ) . '</strong>, ' . esc_html( $row[1] ) . ': ' . nl2br( esc_html( $row[2] ) ) . '</li>';
					}
					return self::html_out( $html . '</ul>', $ctx, 'entry_notes', $m[0] );
				}
				$lines = [];
				foreach ( $rows as $row ) {
					$lines[] = $row[0] . ', ' . $row[1] . ': ' . $row[2];
				}
				return self::text_out( implode( "\n", $lines ), $ctx, 'entry_notes', $m[0] );
			},
			$text
		);
	}

	/**
	 * {current_date[:FMT]} and {current_time[:FMT]}.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_current_date( $text, $ctx ) {
		if ( false === stripos( $text, '{current_' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{current_(date|time)(?::([^{}]+))?}/i',
			static function ( $m ) use ( $ctx ) {
				$pattern = isset( $m[2] ) && '' !== $m[2] ? $m[2] : (string) get_option( 'date' === strtolower( $m[1] ) ? 'date_format' : 'time_format' );
				return self::text_out( (string) wp_date( $pattern ), $ctx, 'current_date', $m[0] );
			},
			$text
		);
	}

	/**
	 * A query string value of the current request, as plain text.
	 *
	 * @param string $name Parameter name.
	 * @return string
	 */
	private static function query_value( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display of the page address.
		$raw = isset( $_GET[ $name ] ) ? wp_unslash( $_GET[ $name ] ) : '';
		if ( is_array( $raw ) ) {
			$raw = implode( ',', array_filter( $raw, 'is_scalar' ) );
		}
		return sanitize_text_field( (string) $raw );
	}

	/**
	 * {query_param:name} and {gogetthis:name}.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_query_param( $text, $ctx ) {
		if ( false === stripos( $text, '{query_param:' ) && false === stripos( $text, '{gogetthis:' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{(?:query_param|gogetthis):([A-Za-z0-9_.-]+)}/i',
			static function ( $m ) use ( $ctx ) {
				return self::text_out( self::query_value( $m[1] ), $ctx, 'query_param', $m[0] );
			},
			$text
		);
	}

	/**
	 * Query string tags in post content, widgets and GravityView output (always HTML).
	 *
	 * @param mixed $content Content (filter value).
	 * @return mixed
	 */
	public static function query_in_content( $content ) {
		if ( ! is_string( $content ) || ( false === stripos( $content, '{query_param:' ) && false === stripos( $content, '{gogetthis:' ) ) ) {
			return $content;
		}
		return (string) preg_replace_callback(
			'/{(?:query_param|gogetthis):([A-Za-z0-9_.-]+)}/i',
			static function ( $m ) {
				$value = (string) apply_filters( 'bld_mergetags_value', self::query_value( $m[1] ), 'query_param', $m[0], 'html', [] );
				return GFCommon::encode_shortcodes( esc_html( $value ) );
			},
			$content
		);
	}

	/**
	 * {user_role} and {user_primary_role}, with :display and :separator(..).
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_user_role( $text, $ctx ) {
		if ( false === stripos( $text, '{user_' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/{(user_role|user_primary_role)((?::[^{}]+)?)}/',
			static function ( $m ) use ( $ctx ) {
				// With a saved entry, the person who made it (nobody for an anonymous entry);
				// otherwise the person viewing the page.
				$user = rgar( $ctx['entry'], 'id' ) ? get_userdata( absint( rgar( $ctx['entry'], 'created_by' ) ) ) : wp_get_current_user();
				$roles   = ( $user instanceof WP_User && $user->exists() ) ? array_values( (array) $user->roles ) : [];
				$display = (bool) BLD_MergeTags_Store::setting( 'role_display' );
				$sep     = (string) BLD_MergeTags_Store::setting( 'role_separator' );
				foreach ( explode( ':', trim( $m[2], ':' ) ) as $mod ) {
					if ( 'display' === $mod ) {
						$display = true;
					} elseif ( 0 === strpos( $mod, 'separator(' ) && ')' === substr( $mod, -1 ) ) {
						$sep = substr( $mod, 10, -1 );
					}
				}
				if ( ! $roles ) {
					return self::text_out( (string) BLD_MergeTags_Store::setting( 'role_logged_out' ), $ctx, 'user_role', $m[0] );
				}
				if ( 'user_primary_role' === $m[1] ) {
					$roles = [ $roles[0] ];
				}
				if ( $display ) {
					$names = wp_roles()->get_names();
					foreach ( $roles as $i => $slug ) {
						$roles[ $i ] = isset( $names[ $slug ] ) ? (string) $names[ $slug ] : $slug;
					}
				}
				return self::text_out( implode( $sep, $roles ), $ctx, 'user_role', $m[0] );
			},
			$text
		);
	}

	/**
	 * {blog_id}.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_blog_id( $text, $ctx ) {
		if ( false === stripos( $text, '{blog_id}' ) ) {
			return $text;
		}
		return str_ireplace( '{blog_id}', self::text_out( (string) get_current_blog_id(), $ctx, 'blog_id', '{blog_id}' ), $text );
	}

	/**
	 * {tab} and {newline}.
	 *
	 * @param string $text Text.
	 * @param array  $ctx  Context.
	 * @return string
	 */
	private static function module_tab_newline( $text, $ctx ) {
		if ( false === stripos( $text, '{tab}' ) && false === stripos( $text, '{newline}' ) ) {
			return $text;
		}
		$break = self::is_html( $ctx ) ? "<br />\n" : "\n";
		$tab   = "\t";
		if ( $ctx['url_encode'] ) {
			$break = urlencode( "\n" );
			$tab   = urlencode( "\t" );
		}
		return str_ireplace( [ '{tab}', '{newline}' ], [ self::hold( $tab ), self::hold( $break ) ], $text );
	}

	/**
	 * Adds an entry to the merge tag picker for every module that is on. Modifier modules show an
	 * example on the first field they fit.
	 *
	 * @param array $tags       Custom tags (filter value).
	 * @param mixed $form_id    Form ID.
	 * @param mixed $fields     Fields.
	 * @param mixed $element_id Element ID.
	 * @return array
	 */
	public static function picker( $tags, $form_id = 0, $fields = [], $element_id = '' ) {
		$tags  = is_array( $tags ) ? $tags : [];
		$first = static function ( $types ) use ( $fields ) {
			foreach ( (array) $fields as $field ) {
				if ( $field instanceof GF_Field && in_array( $field->get_input_type(), $types, true ) ) {
					return $field;
				}
			}
			return null;
		};
		$add   = static function ( $slug, $label, $tag ) use ( &$tags ) {
			if ( BLD_MergeTags_Store::module_enabled( $slug ) ) {
				$tags[] = [ 'label' => $label, 'tag' => $tag ];
			}
		};
		$name  = static function ( $field ) {
			return str_replace( [ ':', '{', '}' ], '', wp_strip_all_tags( (string) ( '' !== (string) $field->adminLabel ? $field->adminLabel : $field->label ) ) );
		};
		$add( 'date_format', 'Entry date (formatted)', '{date_created:format:F j, Y}' );
		$field = $first( [ 'date' ] );
		if ( $field ) {
			$add( 'date_format', $name( $field ) . ' (formatted)', '{' . $name( $field ) . ':' . $field->id . ':format:F j, Y}' );
		}
		$field = $first( [ 'text', 'name', 'email', 'textarea', 'select', 'radio' ] );
		if ( $field ) {
			$add( 'prepend_append', $name( $field ) . ' (with text before)', '{' . $name( $field ) . ':' . $field->id . ':before[ ]}' );
			$add( 'text_modifiers', $name( $field ) . ' (upper case)', '{' . $name( $field ) . ':' . $field->id . ':upper}' );
			$add( 'visible_only', $name( $field ) . ' (only if shown)', '{' . $name( $field ) . ':' . $field->id . ':visible}' );
		}
		$field = $first( [ 'checkbox', 'multiselect' ] );
		if ( $field ) {
			$add( 'sentence_list', $name( $field ) . ' (as a sentence)', '{' . $name( $field ) . ':' . $field->id . ':sentence}' );
		}
		$field = $first( [ 'checkbox', 'radio', 'select', 'multiselect' ] );
		if ( $field ) {
			$add( 'checkmark', $name( $field ) . ' (check marks)', '{' . $name( $field ) . ':' . $field->id . ':checkmark}' );
		}
		$field = $first( [ 'fileupload' ] );
		if ( $field ) {
			$add( 'file_images', $name( $field ) . ' (as images)', '{' . $name( $field ) . ':' . $field->id . ':images}' );
		}
		$add( 'visible_only', 'All visible fields', '{all_fields:visible}' );
		$add( 'current_date', 'Current date', '{current_date}' );
		$add( 'current_date', 'Current time', '{current_time}' );
		$add( 'query_param', 'Query string value', '{query_param:utm_source}' );
		$add( 'shortcodes', 'Shortcode', '{shortcode:[name]}' );
		$add( 'post_permalink', 'Post permalink', '{post_permalink}' );
		$add( 'entry_notes', 'Entry notes', '{entry_notes}' );
		$add( 'blog_id', 'Site ID', '{blog_id}' );
		$add( 'tab_newline', 'Tab', '{tab}' );
		$add( 'tab_newline', 'Line break', '{newline}' );
		$add( 'user_role', 'User role(s)', '{user_role}' );
		$add( 'user_role', 'Primary user role', '{user_primary_role}' );
		return $tags;
	}
}

/**
 * Forms > Merge Tag Toolkit: module switches, docs per tag, and the tester.
 */
final class BLD_MergeTags_Admin {

	const SLUG = 'bld-mergetags';

	/**
	 * Wires the admin hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'gform_addon_navigation', [ __CLASS__, 'menu' ] );
		add_action( 'admin_post_bld_mergetags_save', [ __CLASS__, 'save' ] );
		add_action( 'admin_notices', [ __CLASS__, 'lite_notices' ] );
	}

	/**
	 * Adds the screen to the Forms menu.
	 *
	 * @param array $menus Add-on menu items (filter value).
	 * @return array
	 */
	public static function menu( $menus ) {
		$menus   = is_array( $menus ) ? $menus : [];
		$menus[] = [ 'name' => self::SLUG, 'label' => 'Merge Tag Toolkit', 'callback' => [ __CLASS__, 'render' ], 'permission' => BLD_MERGETAGS_CAPABILITY ];
		return $menus;
	}

	/**
	 * Stops anyone without the capability.
	 *
	 * @return void
	 */
	private static function guard() {
		if ( ! GFCommon::current_user_can_any( BLD_MERGETAGS_CAPABILITY ) ) {
			wp_die( esc_html( 'You do not have permission to change merge tag settings.' ), '', [ 'response' => 403 ] );
		}
	}

	/**
	 * Screen URL.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	private static function url( $args = [] ) {
		return add_query_arg( array_merge( [ 'page' => self::SLUG ], $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Option tags for a select.
	 *
	 * @param array        $options  Value => label.
	 * @param string|array $selected Selected value(s).
	 * @return string
	 */
	private static function options( $options, $selected ) {
		$html = '';
		foreach ( $options as $value => $label ) {
			$is   = is_array( $selected ) ? in_array( (string) $value, array_map( 'strval', $selected ), true ) : (string) $value === (string) $selected;
			$html .= sprintf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $value ), $is ? ' selected' : '', esc_html( $label ) );
		}
		return $html;
	}

	/**
	 * Renders the screen.
	 *
	 * @return void
	 */
	public static function render() {
		self::guard();
		$tabs = [ 'modules' => 'Modules', 'tester' => 'Tester', 'help' => 'Help' ];
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'modules'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view switch only.
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'modules';
		echo '<div class="wrap bld-mergetags"><h1>' . esc_html( 'Merge Tag Toolkit' ) . '</h1>';
		settings_errors( 'bld_mergetags' );
		echo '<nav class="nav-tab-wrapper" aria-label="Merge Tag Toolkit sections">';
		foreach ( $tabs as $slug => $label ) {
			printf( '<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>', esc_url( self::url( [ 'tab' => $slug ] ) ), $slug === $tab ? ' nav-tab-active' : '', $slug === $tab ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav><style>.bld-mergetags code{white-space:nowrap}.bld-mergetags .bld-mergetags-out{border:1px solid #c3c4c7;background:#fff;padding:12px;max-width:900px}.bld-mergetags pre{white-space:pre-wrap;background:#f6f7f7;padding:12px;max-width:900px}</style><div style="margin-top:16px">';
		call_user_func( [ __CLASS__, 'tab_' . $tab ] );
		echo '</div></div>';
	}

	/**
	 * Modules tab: a switch, docs and settings per module.
	 *
	 * @return void
	 */
	private static function tab_modules() {
		$settings = BLD_MergeTags_Store::get();
		$forms    = [];
		foreach ( GFAPI::get_forms() as $form ) {
			$forms[ (int) $form['id'] ] = wp_strip_all_tags( (string) $form['title'] ) . ' (#' . (int) $form['id'] . ')';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bld_mergetags_save' );
		echo '<input type="hidden" name="action" value="bld_mergetags_save"><p>A module that is off changes nothing. Switching one on adds its tags to the merge tag picker.</p>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">On</th><th scope="col">Module</th><th scope="col">Tags</th><th scope="col">Settings</th></tr></thead><tbody>';
		foreach ( BLD_MergeTags_Store::MODULES as $slug => $module ) {
			$tags = '';
			foreach ( explode( ' {', $module[2] ) as $i => $tag ) {
				$tags .= '<code>' . esc_html( ( $i ? '{' : '' ) . $tag ) . '</code><br>';
			}
			printf(
				'<tr><td><input type="checkbox" id="bld-mt-%1$s" name="modules[%1$s]" value="1"%2$s></td><td><label for="bld-mt-%1$s"><strong>%3$s</strong></label><br>%4$s</td><td>%5$s</td><td>%6$s</td></tr>',
				esc_attr( $slug ),
				checked( $settings['modules'][ $slug ], true, false ),
				esc_html( $module[0] ),
				esc_html( $module[1] ),
				wp_kses( $tags, [ 'code' => [], 'br' => [] ] ),
				self::module_settings( $slug, $settings, $forms ) // Built from escaped parts.
			);
		}
		echo '</tbody></table>';
		submit_button( 'Save modules' );
		echo '</form>';
	}

	/**
	 * Settings fields of one module, or an empty string.
	 *
	 * @param string $slug     Module slug.
	 * @param array  $settings Settings.
	 * @param array  $forms    Form ID => title.
	 * @return string
	 */
	private static function module_settings( $slug, $settings, $forms ) {
		switch ( $slug ) {
			case 'sentence_list':
				return sprintf(
					'<label for="bld-mt-and">Joining word</label><br><input type="text" id="bld-mt-and" name="sentence_and" value="%1$s" class="small-text"><br><label><input type="checkbox" name="sentence_serial" value="1"%2$s> Comma before it</label>',
					esc_attr( $settings['sentence_and'] ),
					checked( $settings['sentence_serial'], true, false )
				);
			case 'choice_values':
				if ( ! $forms ) {
					return esc_html( 'No forms yet. Create a form first.' );
				}
				return sprintf(
					'<label for="bld-mt-forms">Forms (none picked means every form)</label><br><select id="bld-mt-forms" name="choice_forms[]" multiple size="4">%s</select>',
					self::options( $forms, array_map( 'strval', $settings['choice_forms'] ) )
				);
			case 'shortcodes':
				return sprintf(
					'<label for="bld-mt-sc">Allowed shortcodes, comma separated. Others print nothing.</label><br><input type="text" id="bld-mt-sc" name="shortcodes" value="%s" class="regular-text" placeholder="gravityview, gravitypdf">',
					esc_attr( implode( ', ', $settings['shortcodes'] ) )
				);
			case 'file_images':
				return sprintf( '<label for="bld-mt-w">Default width (pixels)</label><br><input type="number" id="bld-mt-w" name="image_width" min="16" max="2000" value="%d" class="small-text">', (int) $settings['image_width'] );
			case 'user_role':
				return sprintf(
					'<label for="bld-mt-sep">Separator</label><br><input type="text" id="bld-mt-sep" name="role_separator" value="%1$s" class="small-text"><br><label for="bld-mt-out">When logged out</label><br><input type="text" id="bld-mt-out" name="role_logged_out" value="%2$s" class="regular-text"><br><label><input type="checkbox" name="role_display" value="1"%3$s> Role names instead of slugs</label>',
					esc_attr( $settings['role_separator'] ),
					esc_attr( $settings['role_logged_out'] ),
					checked( $settings['role_display'], true, false )
				);
		}
		return '';
	}

	/**
	 * Short text a merge tag can hold: no braces, no tags, no control characters.
	 *
	 * @param mixed $value Posted value.
	 * @param int   $max   Maximum length.
	 * @param bool  $trim  Trim spaces.
	 * @return string
	 */
	private static function clean_text( $value, $max, $trim = true ) {
		$value = wp_kses( is_scalar( $value ) ? (string) $value : '', [] );
		$value = (string) preg_replace( '/[\x00-\x1F\x7F{}()]/u', '', $value );
		$value = $trim ? trim( $value ) : $value;
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/**
	 * Saves the Modules tab.
	 *
	 * @return void
	 */
	public static function save() {
		self::guard();
		check_admin_referer( 'bld_mergetags_save' );
		$post     = wp_unslash( $_POST );
		$modules  = isset( $post['modules'] ) && is_array( $post['modules'] ) ? $post['modules'] : [];
		$settings = [ 'modules' => [] ];
		foreach ( array_keys( BLD_MergeTags_Store::MODULES ) as $slug ) {
			$settings['modules'][ $slug ] = ! empty( $modules[ $slug ] );
		}
		$form_ids = [];
		foreach ( GFAPI::get_forms() as $form ) {
			$form_ids[] = (int) $form['id'];
		}
		$picked     = isset( $post['choice_forms'] ) && is_array( $post['choice_forms'] ) ? array_map( 'absint', $post['choice_forms'] ) : [];
		$shortcodes = [];
		foreach ( explode( ',', is_scalar( $post['shortcodes'] ?? '' ) ? (string) ( $post['shortcodes'] ?? '' ) : '' ) as $name ) {
			$name = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $name );
			if ( '' !== $name ) {
				$shortcodes[] = $name;
			}
		}
		$settings += [
			'sentence_and'    => self::clean_text( $post['sentence_and'] ?? 'and', 20 ),
			'sentence_serial' => ! empty( $post['sentence_serial'] ),
			'choice_forms'    => array_values( array_intersect( $picked, $form_ids ) ),
			'role_separator'  => self::clean_text( $post['role_separator'] ?? ', ', 10, false ),
			'role_logged_out' => self::clean_text( $post['role_logged_out'] ?? '', 100 ),
			'role_display'    => ! empty( $post['role_display'] ),
			'shortcodes'      => array_values( array_unique( $shortcodes ) ),
			'image_width'     => max( 16, min( 2000, absint( $post['image_width'] ?? 150 ) ) ),
		];
		if ( '' === $settings['role_separator'] ) {
			$settings['role_separator'] = ', ';
		}
		BLD_MergeTags_Store::save( $settings );
		add_settings_error( 'bld_mergetags', 'saved', 'Merge tag modules saved.', 'success' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( self::url( [ 'tab' => 'modules', 'settings-updated' => 'true' ] ) );
		exit;
	}

	/**
	 * Tester tab: pick a form and an entry, type merge tags, see HTML and text output.
	 * Reading only: nothing is saved and no email is sent.
	 *
	 * @return void
	 */
	private static function tab_tester() {
		if ( ! GFCommon::current_user_can_any( 'gravityforms_view_entries' ) ) {
			echo '<p>' . esc_html( 'The tester shows entry data, so it needs permission to view entries.' ) . '</p>';
			return;
		}
		$forms = GFAPI::get_forms();
		if ( ! $forms ) {
			echo '<p>' . esc_html( 'There are no forms yet. Create a form and submit a test entry first.' ) . '</p>';
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- the form picker is a view switch; the run is checked below.
		$form_id = isset( $_REQUEST['form'] ) ? absint( wp_unslash( $_REQUEST['form'] ) ) : (int) $forms[0]['id'];
		$list    = [];
		foreach ( $forms as $form ) {
			$list[ (int) $form['id'] ] = wp_strip_all_tags( (string) $form['title'] ) . ' (#' . (int) $form['id'] . ')';
		}
		$form_id = isset( $list[ $form_id ] ) ? $form_id : (int) $forms[0]['id'];
		$run     = isset( $_POST['bld_mergetags_run'] );
		$text    = $run && isset( $_POST['merge_text'] ) && is_string( $_POST['merge_text'] ) ? (string) wp_unslash( $_POST['merge_text'] ) : '{all_fields}';
		$picked  = $run && isset( $_POST['entry'] ) ? absint( wp_unslash( $_POST['entry'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="tester">';
		printf( '<p><label for="bld-mt-form">Form</label> <select id="bld-mt-form" name="form">%s</select> ', self::options( $list, (string) $form_id ) );
		submit_button( 'Show entries', 'secondary', '', false );
		echo '</p></form>';
		$entries = GFAPI::get_entries( $form_id, [ 'status' => 'active' ], [ 'key' => 'id', 'direction' => 'DESC' ], [ 'offset' => 0, 'page_size' => 20 ] );
		if ( is_wp_error( $entries ) || ! $entries ) {
			echo '<p>' . esc_html( 'This form has no entries yet. Submit a test entry first, then come back.' ) . '</p>';
			return;
		}
		$choices = [];
		foreach ( $entries as $entry ) {
			$choices[ (int) $entry['id'] ] = '#' . (int) $entry['id'] . ', ' . GFCommon::format_date( (string) $entry['date_created'], false, '', false );
		}
		$listed = isset( $choices[ $picked ] );
		$picked = $listed ? $picked : (int) key( $choices );
		echo '<form method="post" action="' . esc_url( self::url( [ 'tab' => 'tester', 'form' => $form_id ] ) ) . '">';
		wp_nonce_field( 'bld_mergetags_tester' );
		printf( '<p><label for="bld-mt-entry">Entry (newest 20)</label> <select id="bld-mt-entry" name="entry">%s</select></p>', self::options( $choices, (string) $picked ) );
		printf( '<p><label for="bld-mt-text">Merge tags or text</label><br><textarea id="bld-mt-text" name="merge_text" rows="5" class="large-text code">%s</textarea></p>', esc_textarea( $text ) );
		echo '<input type="hidden" name="bld_mergetags_run" value="1">';
		submit_button( 'Run', 'primary', '', false );
		echo '</form>';
		if ( ! $run ) {
			return;
		}
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'bld_mergetags_tester' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( 'The page expired. Run the tester again.' ) . '</p></div>';
			return;
		}
		if ( ! $listed ) {
			echo '<div class="notice notice-error"><p>' . esc_html( 'Pick an entry from the list.' ) . '</p></div>';
			return;
		}
		$form  = GFAPI::get_form( $form_id );
		$entry = GFAPI::get_entry( $picked );
		if ( ! $form || is_wp_error( $entry ) || (int) rgar( $entry, 'form_id' ) !== $form_id ) {
			echo '<div class="notice notice-error"><p>' . esc_html( 'That entry does not belong to this form.' ) . '</p></div>';
			return;
		}
		$html  = (string) GFCommon::replace_variables( $text, $form, $entry, false, false, true, 'html' );
		$plain = (string) GFCommon::replace_variables( $text, $form, $entry, false, false, false, 'text' );
		echo '<h2>' . esc_html( 'HTML (as in an HTML email)' ) . '</h2><div class="bld-mergetags-out">' . wp_kses_post( $html ) . '</div>';
		echo '<details><summary>' . esc_html( 'HTML source' ) . '</summary><pre>' . esc_html( $html ) . '</pre></details>';
		echo '<h2>' . esc_html( 'Plain text (as in a text email)' ) . '</h2><pre>' . esc_html( $plain ) . '</pre>';
		echo '<p class="description">' . esc_html( 'Gravity Forms runs shortcodes in notification messages after merge tags, so an email can differ where the message itself holds shortcodes.' ) . '</p>';
	}

	/**
	 * Help tab.
	 *
	 * @return void
	 */
	private static function tab_help() {
		$items = [
			'Switch on the modules you want on the Modules tab. Date formats are on from the start.',
			'Each module that is on adds its tags to the merge tag picker next to notification, confirmation and field settings.',
			'Use the Tester tab to see what a merge tag prints for a real entry, as HTML and as plain text, before you put it in an email.',
			'Entry values are escaped for where the tag is used and can never form new merge tags or shortcodes.',
			'Shortcodes run only from text an admin wrote, and only those on the allowed list.',
			'The lite single snippets for date formats, before/after text, sentences and current date stand down while the matching module is on here.',
		];
		echo '<ul style="list-style:disc;margin-left:20px">';
		foreach ( $items as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul><p><a href="' . esc_url( 'https://brightleafdigital.io/code/' ) . '">' . esc_html( 'More Gravity Forms snippets in the BrightLeaf Digital library' ) . '</a></p>';
	}

	/**
	 * Names lite single settings the toolkit does not match, and older snippets it replaces.
	 *
	 * @return void
	 */
	public static function lite_notices() {
		if ( ! GFCommon::current_user_can_any( BLD_MERGETAGS_CAPABILITY ) ) {
			return;
		}
		$messages = [];
		if ( BLD_MergeTags_Store::module_enabled( 'sentence_list' ) && defined( 'BLD_MERGETAGSLITE_3_AND' ) ) {
			$diff = [];
			if ( strtolower( trim( (string) constant( 'BLD_MERGETAGSLITE_3_AND' ) ) ) !== strtolower( trim( (string) BLD_MergeTags_Store::setting( 'sentence_and' ) ) ) ) {
				$diff[] = sprintf( 'joining word "%s"', (string) constant( 'BLD_MERGETAGSLITE_3_AND' ) );
			}
			if ( defined( 'BLD_MERGETAGSLITE_3_SERIAL_COMMA' ) && (bool) constant( 'BLD_MERGETAGSLITE_3_SERIAL_COMMA' ) !== (bool) BLD_MergeTags_Store::setting( 'sentence_serial' ) ) {
				$diff[] = 'serial comma ' . ( constant( 'BLD_MERGETAGSLITE_3_SERIAL_COMMA' ) ? 'on' : 'off' );
			}
			if ( $diff ) {
				$messages[] = sprintf( '"List Checkbox Selections as a Sentence in Merge Tags" is standing down because the Merge Tag Toolkit runs the same module. Its %s is not used. Set it on Forms > Merge Tag Toolkit, or turn that module off.', implode( ' and ', $diff ) );
			}
		}
		if ( BLD_MergeTags_Store::module_enabled( 'query_param' ) && function_exists( 'bl_gogetthis_replace_tags' ) ) {
			$messages[] = '"Merge tag to retrieve GET parameters" is still active. The Merge Tag Toolkit\'s query string module replaces it, so deactivate that snippet.';
		}
		if ( BLD_MergeTags_Store::module_enabled( 'user_role' ) && defined( 'BLD_USER_ROLE_CFG' ) ) {
			$messages[] = '"Create user role merge tag" is still active. The Merge Tag Toolkit\'s user role module replaces it (set the separator, logged-out text and role names on Forms > Merge Tag Toolkit), so deactivate that snippet.';
		}
		foreach ( $messages as $message ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div>';
		}
	}
}

/**
 * Whether the toolkit runs a module. Lite singles stand down when it does.
 *
 * @param string $slug Module slug, for example date_format, prepend_append, sentence_list, current_date.
 * @return bool
 */
function bld_mergetags_module_enabled( $slug ) {
	return BLD_MergeTags_Store::module_enabled( (string) $slug );
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) || ! class_exists( 'GFCommon' ) ) {
			error_log( '[bld-mergetags] Gravity Forms is not active; the Merge Tag Toolkit is idle.' );
			return;
		}
		BLD_MergeTags_Runtime::boot();
		if ( is_admin() ) {
			BLD_MergeTags_Admin::boot();
		}
	},
	5
);
