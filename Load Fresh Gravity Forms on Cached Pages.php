<?php
/**
 * Load Fresh Gravity Forms on Cached Pages
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Show forms on fully cached pages without stale security tokens, expired forms or another
 * visitor's values: the cached page carries a placeholder, and the form itself is drawn by an
 * uncached request for each visitor.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - JavaScript in the visitor's browser (the form loads after the page).
 *
 * CONFIGURATION:
 * - `BLD_FRESHFORM_FORMS`: form IDs that always load fresh, for example `[ 3, 7 ]`. Leave it
 *   empty to load fresh only the forms marked on the page.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Shortcode: add `bld_fresh="1"`, as in `[gravityform id="3" ajax="true" bld_fresh="1"]`.
 * - Form block: add the CSS class `bld-fresh-form` under the block's Advanced settings.
 * - Or list the form in `BLD_FRESHFORM_FORMS`.
 *
 * FEATURES:
 * - All fresh forms on a page load in one request, sent to the page's own address, so each form
 *   is drawn exactly as on an uncached page: the same form action, embed page and signed-in user.
 * - Every reply of that request, errors included, is sent with no-store headers, so no cache
 *   keeps it.
 * - Only forms that the page itself asked for can be drawn: each placeholder carries a signature
 *   of the form and its settings bound to the page, and the request refuses anything else.
 * - Submissions, validation errors, confirmations and "save and continue" links work as usual;
 *   a page that receives a form submission draws its forms directly.
 *
 * NOTES:
 * - The form block loads with its shortcode settings (form, title, description, AJAX, tab index,
 *   field values, theme); block-only style settings fall back to the theme's defaults.
 * - Changing the site's security salts makes old cached placeholders invalid: they show "please
 *   reload" until the page cache is cleared.
 */

// === BEGIN CONFIG ===
/**
 * Forms that always load fresh.
 *
 * @config gf_form[] Forms to load uncached (none checked: only forms marked on the page)
 */
const BLD_FRESHFORM_FORMS = [];
// === END CONFIG ===

/**
 * Placeholders on cached pages and the uncached request that draws them.
 */
final class BLD_FreshForm {

	const MAX_FORMS = 10;

	/** @var bool Whether this page printed a placeholder. */
	private static $used = false;

	/**
	 * Wires the hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( ! class_exists( 'GFForms' ) || ! function_exists( 'gravity_form_enqueue_scripts' ) ) {
			error_log( '[bld-freshform] Gravity Forms is not active; forms render as usual.' );
			return;
		}
		add_filter( 'pre_do_shortcode_tag', [ __CLASS__, 'shortcode' ], 10, 3 );
		add_filter( 'pre_render_block', [ __CLASS__, 'block' ], 10, 2 );
		add_action( 'template_redirect', [ __CLASS__, 'respond' ], 1, 0 );
		add_action( 'wp_footer', [ __CLASS__, 'script' ], 20, 0 );
	}

	/**
	 * Whether this request may show placeholders (a plain page view).
	 *
	 * @return bool
	 */
	public static function placeholders_allowed() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		return 'GET' === $method && ! is_admin() && ! wp_doing_ajax() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! is_feed() && ! isset( $_GET['gf_page'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check for Gravity Forms preview.
	}

	/**
	 * Whether a form should load fresh.
	 *
	 * @param int  $form_id Form ID.
	 * @param bool $marked  Marked on the page (shortcode attribute or block class).
	 * @return bool
	 */
	public static function wanted( $form_id, $marked ) {
		return $form_id > 0 && ( $marked || in_array( $form_id, array_map( 'absint', (array) BLD_FRESHFORM_FORMS ), true ) );
	}

	/**
	 * [gravityform] shortcode: placeholder instead of the form.
	 *
	 * @param false|string $output Short-circuit value (filter value).
	 * @param string       $tag    Shortcode tag.
	 * @param array|string $attr   Shortcode attributes.
	 * @return false|string
	 */
	public static function shortcode( $output, $tag, $attr ) {
		if ( false !== $output || ! in_array( $tag, [ 'gravityform', 'gravityforms' ], true ) || ! self::placeholders_allowed() ) {
			return $output;
		}
		$attr = is_array( $attr ) ? $attr : [];
		if ( isset( $attr['action'] ) && 'form' !== $attr['action'] ) {
			return $output;
		}
		$form_id = absint( rgar( $attr, 'id' ) );
		$marked  = in_array( strtolower( (string) rgar( $attr, 'bld_fresh' ) ), [ '1', 'true', 'yes' ], true );
		if ( ! self::wanted( $form_id, $marked ) ) {
			return $output;
		}
		$keep = array_intersect_key( $attr, array_flip( [ 'id', 'title', 'description', 'field_values', 'ajax', 'tabindex', 'theme', 'styles' ] ) );
		return self::placeholder( $form_id, array_map( 'strval', $keep ) );
	}

	/**
	 * Gravity Forms form block: placeholder instead of the form.
	 *
	 * @param string|null $pre   Short-circuit value (filter value).
	 * @param array       $block Parsed block.
	 * @return string|null
	 */
	public static function block( $pre, $block ) {
		if ( null !== $pre || 'gravityforms/form' !== rgar( $block, 'blockName' ) || ! self::placeholders_allowed() ) {
			return $pre;
		}
		$a       = (array) rgar( $block, 'attrs' );
		$form_id = absint( rgar( $a, 'formId' ) );
		$marked  = in_array( 'bld-fresh-form', preg_split( '/\s+/', (string) rgar( $a, 'className' ) ), true );
		if ( ! self::wanted( $form_id, $marked ) ) {
			return $pre;
		}
		$keep = [
			'id'           => (string) $form_id,
			'title'        => isset( $a['title'] ) && ! $a['title'] ? 'false' : 'true',
			'description'  => isset( $a['description'] ) && ! $a['description'] ? 'false' : 'true',
			'ajax'         => ! empty( $a['ajax'] ) ? 'true' : 'false',
			'tabindex'     => (string) absint( rgar( $a, 'tabindex' ) ),
			'field_values' => (string) rgar( $a, 'fieldValues' ),
		];
		if ( ! empty( $a['theme'] ) ) {
			$keep['theme'] = sanitize_key( (string) $a['theme'] );
		}
		return self::placeholder( $form_id, $keep );
	}

	/**
	 * Signature of a form spec, bound to the page.
	 *
	 * @param int    $post_id Page ID.
	 * @param string $spec    Encoded spec.
	 * @return string
	 */
	public static function sign( $post_id, $spec ) {
		return hash_hmac( 'sha256', 'bld_freshform|' . (int) $post_id . '|' . $spec, wp_salt( 'auth' ) );
	}

	/**
	 * Placeholder markup, with the form's scripts queued so the page can show the fresh form.
	 *
	 * @param int   $form_id Form ID.
	 * @param array $attr    Shortcode-style attributes to draw it with.
	 * @return string
	 */
	public static function placeholder( $form_id, $attr ) {
		gravity_form_enqueue_scripts( $form_id, 'true' === strtolower( (string) rgar( $attr, 'ajax' ) ) );
		self::$used = true;
		$spec       = base64_encode( (string) wp_json_encode( $attr ) );
		return sprintf(
			'<div class="bld-freshform" data-spec="%1$s" data-sig="%2$s" aria-busy="true"><p class="bld-freshform-loading">Loading form...</p><noscript><p>Please turn on JavaScript to use this form.</p></noscript></div>',
			esc_attr( $spec ),
			esc_attr( self::sign( (int) get_queried_object_id(), $spec ) )
		);
	}

	/**
	 * The uncached request: draws each requested form in this page's context and replies in JSON.
	 *
	 * @return void
	 */
	public static function respond() {
		if ( '1' !== (string) rgpost( 'bld_freshform' ) ) {
			return;
		}
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		header( 'X-Robots-Tag: noindex' );
		$specs = rgpost( 'specs' );
		$sigs  = rgpost( 'sigs' );
		if ( ! is_array( $specs ) || ! is_array( $sigs ) || ! $specs || count( $specs ) !== count( $sigs ) || count( $specs ) > self::MAX_FORMS ) {
			wp_send_json( [ 'error' => 'bad_request' ], 400 );
		}
		$post_id = (int) get_queried_object_id();
		$forms   = [];
		add_filter( 'gform_init_scripts_footer', '__return_false', 99 );
		foreach ( array_values( $specs ) as $i => $spec ) {
			$spec = (string) wp_unslash( $spec );
			$sig  = (string) wp_unslash( (string) $sigs[ $i ] );
			$attr = json_decode( (string) base64_decode( $spec, true ), true );
			if ( ! is_array( $attr ) || ! hash_equals( self::sign( $post_id, $spec ), $sig ) || ! self::wanted( absint( rgar( $attr, 'id' ) ), true ) ) {
				remove_filter( 'gform_init_scripts_footer', '__return_false', 99 );
				wp_send_json( [ 'error' => 'invalid_form' ], 403 );
			}
			$forms[] = GFForms::parse_shortcode( array_map( 'strval', $attr ), '' );
		}
		remove_filter( 'gform_init_scripts_footer', '__return_false', 99 );
		wp_send_json( [ 'forms' => $forms ], 200 );
	}

	/**
	 * Footer script that swaps placeholders for fresh forms.
	 *
	 * @return void
	 */
	public static function script() {
		if ( ! self::$used ) {
			return;
		}
		wp_print_inline_script_tag( self::LOADER );
	}

	/** One request for all placeholders; scripts inside the reply are run in order. */
	const LOADER = <<<'JS'
(() => {
	const run = (node, html) => {
		const holder = document.createElement('div');
		holder.innerHTML = html;
		const scripts = Array.from(holder.querySelectorAll('script'));
		const parent = node.parentNode;
		const kids = Array.from(holder.childNodes);
		kids.forEach((kid) => parent.insertBefore(kid, node));
		parent.removeChild(node);
		scripts.forEach((old) => {
			const fresh = document.createElement('script');
			Array.from(old.attributes).forEach((a) => fresh.setAttribute(a.name, a.value));
			fresh.text = old.textContent;
			old.replaceWith(fresh);
		});
	};
	const load = async () => {
		const nodes = Array.from(document.querySelectorAll('.bld-freshform[data-spec]'));
		if (!nodes.length) {
			return;
		}
		const body = new FormData();
		body.append('bld_freshform', '1');
		nodes.forEach((node) => {
			body.append('specs[]', node.dataset.spec);
			body.append('sigs[]', node.dataset.sig);
		});
		try {
			const reply = await fetch(window.location.href, { method: 'POST', body, credentials: 'same-origin', cache: 'no-store' });
			const data = await reply.json();
			if (!reply.ok || !Array.isArray(data.forms) || data.forms.length !== nodes.length) {
				throw new Error(data && data.error ? data.error : `HTTP ${reply.status}`);
			}
			nodes.forEach((node, i) => run(node, data.forms[i]));
		} catch (error) {
			nodes.forEach((node) => {
				node.setAttribute('aria-busy', 'false');
				node.setAttribute('role', 'alert');
				node.textContent = 'This form could not load. Please reload the page.';
			});
		}
	};
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', load);
	} else {
		load();
	}
})();
JS;
}

add_action( 'init', [ 'BLD_FreshForm', 'boot' ], 5 );
