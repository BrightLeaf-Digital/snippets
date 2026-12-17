<?php
/**
 * Spam and Abuse Shield for Gravity Forms
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_spam_settings
 * @cleanup-cron bld_spam_digest
 *
 * GOAL:
 * Keep spam out of Gravity Forms without turning away real people: check that every form has
 * reCAPTCHA, block known bad values, stop double clicks from saving two entries, stop the Enter
 * key from sending a form early, and send a daily list of what went to spam so a good entry
 * caught by mistake can be put back.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later. reCAPTCHA keys in Forms > Settings > reCAPTCHA for the reCAPTCHA
 *   part.
 *
 * CONFIGURATION:
 * - `BLD_SPAM_CAPABILITY`: who can open Forms > Spam Shield. Default 'gravityforms_edit_forms'.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Forms > Spam Shield:
 *   - reCAPTCHA: each form with its protection. "Add reCAPTCHA" puts a reCAPTCHA field at the
 *     end of the form (before a Submit field when the form has one); "Add to every form missing
 *     it" does all of them. Forms that still use Gravity Forms' anti-spam honeypot are flagged
 *     with a "Turn off" button, because the honeypot also rejects real people.
 *   - Blocklist: one rule per row. Choose the forms (all or one), the field (any field or a
 *     field ID), how to match (contains, is exactly, or email domain) and the values, one per
 *     line. A match is refused with a neutral message, or saved as spam so it shows in the
 *     digest.
 *   - Double clicks: how long a repeat of the same submission is ignored (default 10 seconds).
 *   - Digest: who gets the daily list of new spam entries, and at what hour.
 *
 * FEATURES:
 * - Modules, each switched on or off on the screen: reCAPTCHA report (recaptcha), Blocklist
 *   (blocklist), Double-click guard (doubleclick), Enter key guard (enterkey), Daily spam digest
 *   (digest).
 * - Double-click guard: Gravity Forms already ignores a second click while the page is waiting;
 *   this adds the server check for copies that still get through. A repeat of the same values
 *   from the same person within the window shows the confirmation again and saves nothing. The
 *   check runs under a database lock, so two requests that arrive together cannot both save.
 * - Enter key guard: pressing Enter in a text box no longer sends the form; it still adds a line
 *   in a paragraph box.
 * - Digest: sent once a day, only when there is new spam, with a Restore link for each entry.
 *   The link opens a page with a "Not spam" button for people who can edit entries; the entry is
 *   put back and gets a note saying who restored it.
 * - Blocklist and spam checks run on the server; nothing relies on the browser.
 *
 * FILTERS:
 * - `bld_spam_block` ( bool $blocked, string $value, array $rule, GF_Field|null $field, array $form ):
 *   change whether a value matches a blocklist rule.
 *
 * NOTES:
 * - No honeypot is added anywhere.
 * - The lite single "Prevent Double-Click Duplicate Gravity Forms Submissions" stands down while
 *   the doubleclick module is on here.
 * - Different from "Prevent duplicate submission if multiple fields match existing entries",
 *   which blocks repeat entries by field values over any period; this guard only stops a burst of
 *   the same submission.
 * - Settings are one option and the digest is one cron event; deleting the snippet removes both.
 *   The double-click guard keeps a short-lived transient per submission, which expires by itself.
 */

// === BEGIN CONFIG ===
/**
 * Who can open the screen.
 *
 * @config string Capability needed to open Forms > Spam Shield
 */
const BLD_SPAM_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

if ( ! defined( 'BLD_SPAM_ACTIVE' ) ) {
	define( 'BLD_SPAM_ACTIVE', true );
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_filter( 'gform_validation', 'bld_spam_validate', 20 );
		add_filter( 'gform_entry_is_spam', 'bld_spam_is_spam', 20, 3 );
		add_filter( 'gform_abort_submission_with_confirmation', 'bld_spam_repeat_abort', 20, 2 );
		add_action( 'gform_entry_created', 'bld_spam_repeat_created', 5, 2 );
		add_action( 'shutdown', 'bld_spam_repeat_release' );
		add_action( 'gform_enqueue_scripts', 'bld_spam_scripts', 10, 1 );
		add_action( 'bld_spam_digest', 'bld_spam_digest_run' );
		add_action( 'admin_menu', 'bld_spam_menu', 20 );
		add_action( 'admin_init', 'bld_spam_digest_schedule' );
		add_action( 'admin_post_bld_spam_save', 'bld_spam_save' );
		add_action( 'admin_post_bld_spam_form', 'bld_spam_form_action' );
		add_action( 'admin_post_bld_spam_restore', 'bld_spam_restore' );
	},
	1
);

/** Module slugs and names. */
function bld_spam_modules() {
	return [
		'recaptcha'   => 'reCAPTCHA report',
		'blocklist'   => 'Blocklist',
		'doubleclick' => 'Double-click guard',
		'enterkey'    => 'Enter key guard',
		'digest'      => 'Daily spam digest',
	];
}

/**
 * Saved settings with defaults. All modules start on.
 *
 * @return array
 */
function bld_spam_settings() {
	$saved = get_option( 'bld_spam_settings', [] );
	$saved = is_array( $saved ) ? $saved : [];
	$mods  = [];
	foreach ( array_keys( bld_spam_modules() ) as $slug ) {
		$mods[ $slug ] = isset( $saved['modules'][ $slug ] ) ? ! empty( $saved['modules'][ $slug ] ) : true;
	}
	return [
		'modules'     => $mods,
		'rules'       => is_array( $saved['rules'] ?? null ) ? array_values( $saved['rules'] ) : [],
		'window'      => max( 1, min( 300, (int) ( $saved['window'] ?? 10 ) ) ),
		'digest_to'   => (string) ( $saved['digest_to'] ?? get_option( 'admin_email' ) ),
		'digest_hour' => max( 0, min( 23, (int) ( $saved['digest_hour'] ?? 8 ) ) ),
		'digest_last' => (int) ( $saved['digest_last'] ?? 0 ),
	];
}

/**
 * Whether a module is on (the lite single asks this).
 *
 * @param string $slug Module slug.
 * @return bool
 */
function bld_spam_module_enabled( $slug ) {
	return ! empty( bld_spam_settings()['modules'][ $slug ] );
}

/**
 * The blocklist rules that cover a form.
 *
 * @param int $form_id Form ID.
 * @return array
 */
function bld_spam_rules_for( $form_id ) {
	if ( ! bld_spam_module_enabled( 'blocklist' ) ) {
		return [];
	}
	return array_values( array_filter( bld_spam_settings()['rules'], static fn( $r ) => ! empty( $r['values'] ) && ( empty( $r['form'] ) || (int) $r['form'] === (int) $form_id ) ) );
}

/**
 * Whether one value matches a rule.
 *
 * @param string        $value Value.
 * @param array         $rule  Rule.
 * @param GF_Field|null $field Field the value came from.
 * @param array         $form  Form.
 * @return bool
 */
function bld_spam_match( $value, $rule, $field, $form ) {
	$value   = strtolower( trim( wp_strip_all_tags( (string) $value ) ) );
	$blocked = false;
	if ( '' !== $value ) {
		foreach ( (array) $rule['values'] as $needle ) {
			$needle = strtolower( trim( (string) $needle ) );
			if ( '' === $needle ) {
				continue;
			}
			if ( 'is' === $rule['match'] ) {
				$blocked = $value === $needle;
			} elseif ( 'domain' === $rule['match'] ) {
				$at      = strrpos( $value, '@' );
				$domain  = false === $at ? '' : substr( $value, $at + 1 );
				$needle  = ltrim( $needle, '@.' );
				$blocked = '' !== $domain && ( $domain === $needle || str_ends_with( $domain, '.' . $needle ) );
			} else {
				$blocked = str_contains( $value, $needle );
			}
			if ( $blocked ) {
				break;
			}
		}
	}
	return (bool) apply_filters( 'bld_spam_block', $blocked, $value, $rule, $field, $form );
}

/**
 * The first rule with the given action that an entry matches: [ rule, field or null ], or null.
 *
 * @param array  $form   Form.
 * @param array  $entry  Entry (saved or being built).
 * @param string $action reject or spam.
 * @return array|null
 */
function bld_spam_find( $form, $entry, $action ) {
	foreach ( bld_spam_rules_for( (int) $form['id'] ) as $rule ) {
		if ( ( $rule['action'] ?? 'reject' ) !== $action ) {
			continue;
		}
		foreach ( $form['fields'] as $field ) {
			if ( in_array( $field->type, [ 'html', 'section', 'page', 'captcha', 'submit' ], true ) ) {
				continue;
			}
			if ( '' !== (string) $rule['field'] && (string) $field->id !== (string) $rule['field'] ) {
				continue;
			}
			$ids = is_array( $field->inputs ) && $field->inputs ? array_column( $field->inputs, 'id' ) : [ $field->id ];
			foreach ( $ids as $input_id ) {
				$value = rgar( $entry, (string) $input_id );
				if ( is_scalar( $value ) && bld_spam_match( (string) $value, $rule, $field, $form ) ) {
					return [ $rule, $field ];
				}
			}
		}
	}
	return null;
}

/**
 * Refuses values matched by a "refuse" rule, on the final submission (gform_validation 20).
 *
 * @param mixed $result Validation result.
 * @return mixed
 */
function bld_spam_validate( $result ) {
	$form = is_array( $result ) ? ( $result['form'] ?? null ) : null;
	if ( ! is_array( $form ) || empty( $result['is_valid'] ) || ! bld_spam_rules_for( (int) $form['id'] ) ) {
		return $result;
	}
	$target = rgpost( 'gform_target_page_number_' . (int) $form['id'] );
	if ( null !== $target && '' !== $target && '0' !== (string) $target ) {
		return $result;
	}
	$found = bld_spam_find( $form, (array) GFFormsModel::get_current_lead(), 'reject' );
	if ( $found ) {
		[ $rule, $field ]          = $found;
		$field->failed_validation  = true;
		$field->validation_message = '' !== trim( (string) ( $rule['message'] ?? '' ) ) ? (string) $rule['message'] : 'Please check this value and try again.';
		$result['is_valid']        = false;
		$result['form']            = $form;
	}
	return $result;
}

/**
 * Saves entries matched by a "spam" rule as spam (gform_entry_is_spam 20).
 *
 * @param mixed $is_spam Spam so far.
 * @param mixed $form    Form.
 * @param mixed $entry   Entry.
 * @return mixed
 */
function bld_spam_is_spam( $is_spam, $form, $entry ) {
	if ( $is_spam || ! is_array( $form ) || ! is_array( $entry ) ) {
		return $is_spam;
	}
	$found = bld_spam_find( $form, $entry, 'spam' );
	if ( ! $found ) {
		return $is_spam;
	}
	GFCommon::set_spam_filter( (int) $form['id'], 'Spam Shield', 'Blocklist rule ' . (int) ( $found[0]['id'] ?? 0 ) . ' matched field ' . (int) $found[1]->id . '.' );
	return true;
}

/** This request's double-click key and whether it holds the lock. */
function &bld_spam_repeat_state() {
	static $state = [];
	return $state;
}

/**
 * Same form, same person, same values: one key for a burst of the same submission.
 *
 * @param int $form_id Form ID.
 * @return string
 */
function bld_spam_repeat_key( $form_id ) {
	$values = [];
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- hashed to recognise a repeat; nothing is stored.
	foreach ( (array) $_POST as $name => $value ) {
		if ( preg_match( '/^input_\d+(_\d+)*$/', (string) $name ) ) {
			$values[ $name ] = $value;
		}
	}
	ksort( $values );
	$who = is_user_logged_in() ? 'u' . get_current_user_id() : 'ip' . GFFormsModel::get_ip();
	return 'bld_spam_dc_' . sha1( (int) $form_id . '|' . $who . '|' . wp_json_encode( $values ) . '|' . wp_json_encode( rgpost( 'gform_uploaded_files' ) ) );
}

/**
 * Shows the confirmation without saving when the same submission was just saved
 * (gform_abort_submission_with_confirmation, runs only on a valid final submission).
 *
 * @param mixed $abort Abort.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_spam_repeat_abort( $abort, $form ) {
	if ( $abort || ! is_array( $form ) || ! bld_spam_module_enabled( 'doubleclick' ) ) {
		return $abort;
	}
	global $wpdb;
	$key   = bld_spam_repeat_key( (int) $form['id'] );
	$state = &bld_spam_repeat_state();
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $key ) ) ) {
		return true; // Another copy of this submission is still being saved.
	}
	$state = [
		'key'    => $key,
		'locked' => true,
	];
	if ( false !== get_transient( $key ) ) {
		bld_spam_repeat_release();
		return true;
	}
	return $abort;
}

/**
 * Remembers the saved submission for the window, then lets the next copy in (gform_entry_created 5).
 *
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return void
 */
function bld_spam_repeat_created( $entry, $form ) {
	$state = bld_spam_repeat_state();
	if ( empty( $state['key'] ) || ! is_array( $entry ) ) {
		return;
	}
	set_transient( $state['key'], (int) $entry['id'], bld_spam_settings()['window'] );
	bld_spam_repeat_release();
}

/** Releases this request's double-click lock. */
function bld_spam_repeat_release() {
	global $wpdb;
	$state = &bld_spam_repeat_state();
	if ( ! empty( $state['locked'] ) ) {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $state['key'] ) );
	}
	$state = [];
}

/**
 * Browser side of the Enter key guard (gform_enqueue_scripts).
 *
 * @param mixed $form Form.
 * @return void
 */
function bld_spam_scripts( $form ) {
	static $done = false;
	if ( $done || is_admin() || ! bld_spam_module_enabled( 'enterkey' ) ) {
		return;
	}
	$done = true;
	$js   = '(function(){document.addEventListener("keydown",(e)=>{if(e.key!=="Enter"||e.isComposing){return;}const t=e.target;'
		. 'if(!(t instanceof HTMLInputElement)||!t.form||!t.form.id||t.form.id.indexOf("gform_")!==0){return;}'
		. 'if(["submit","button","image","reset","checkbox","radio","file"].includes(t.type)){return;}e.preventDefault();},true);})();';
	wp_add_inline_script( 'gform_gravityforms', $js );
}

/**
 * Whether a form has reCAPTCHA and whether its honeypot is on.
 *
 * @param array $form Form.
 * @return array{captcha: bool, honeypot: bool}
 */
function bld_spam_coverage( $form ) {
	$captcha = false;
	foreach ( (array) $form['fields'] as $field ) {
		if ( 'captcha' === $field->type && in_array( (string) $field->captchaType, [ '', 'captcha', 'recaptcha' ], true ) ) {
			$captcha = true;
		}
	}
	return [
		'captcha'  => $captcha,
		'honeypot' => ! empty( $form['enableHoneypot'] ),
	];
}

/**
 * Adds a reCAPTCHA field at the end of a form, before its Submit field if it has one.
 *
 * @param int $form_id Form ID.
 * @return bool
 */
function bld_spam_add_captcha( $form_id ) {
	$form = GFAPI::get_form( (int) $form_id );
	if ( ! $form || bld_spam_coverage( $form )['captcha'] ) {
		return false;
	}
	$page = 1;
	$last = 0;
	foreach ( $form['fields'] as $field ) {
		$page = max( $page, (int) $field->pageNumber );
		$last = max( $last, (int) $field->id );
	}
	$captcha = GF_Fields::create(
		[
			'type'        => 'captcha',
			'id'          => $last + 1,
			'label'       => 'CAPTCHA',
			'formId'      => (int) $form_id,
			'pageNumber'  => $page,
			'captchaType' => '',
		]
	);
	$fields  = [];
	$added   = false;
	foreach ( $form['fields'] as $field ) {
		if ( ! $added && 'submit' === $field->type ) {
			$fields[] = $captcha;
			$added    = true;
		}
		$fields[] = $field;
	}
	if ( ! $added ) {
		$fields[] = $captcha;
	}
	$form['fields'] = $fields;
	return ! is_wp_error( GFAPI::update_form( $form ) );
}

/** Whether reCAPTCHA keys are saved in Gravity Forms. */
function bld_spam_has_keys() {
	return '' !== (string) get_option( 'rg_gforms_captcha_public_key' ) && '' !== (string) get_option( 'rg_gforms_captcha_private_key' );
}

/** Keeps the digest scheduled while its module is on (admin_init, and after saving). */
function bld_spam_digest_schedule() {
	$next = wp_next_scheduled( 'bld_spam_digest' );
	if ( ! bld_spam_module_enabled( 'digest' ) ) {
		if ( $next ) {
			wp_clear_scheduled_hook( 'bld_spam_digest' );
		}
		return;
	}
	$hour = bld_spam_settings()['digest_hour'];
	$at   = ( new DateTimeImmutable( 'now', wp_timezone() ) )->setTime( $hour, 0 );
	if ( $at->getTimestamp() <= time() ) {
		$at = $at->modify( '+1 day' );
	}
	if ( $next && abs( ( $next - $at->getTimestamp() ) % DAY_IN_SECONDS ) > HOUR_IN_SECONDS ) {
		wp_clear_scheduled_hook( 'bld_spam_digest' );
		$next = false; // The hour changed.
	}
	if ( ! $next ) {
		wp_schedule_event( $at->getTimestamp(), 'daily', 'bld_spam_digest' );
	}
}

/** Emails the list of entries saved as spam since the last digest (cron bld_spam_digest). */
function bld_spam_digest_run() {
	if ( ! bld_spam_module_enabled( 'digest' ) ) {
		return;
	}
	$settings = bld_spam_settings();
	$since    = $settings['digest_last'] ? $settings['digest_last'] - MINUTE_IN_SECONDS : time() - DAY_IN_SECONDS;
	$last_id  = (int) ( get_option( 'bld_spam_settings', [] )['digest_last_id'] ?? 0 );
	$now      = time();
	$to       = array_filter( array_map( 'trim', explode( ',', $settings['digest_to'] ) ), 'is_email' );
	$entries  = GFAPI::get_entries(
		0,
		[
			'status'     => 'spam',
			'start_date' => wp_date( 'Y-m-d H:i:s', $since ), // Gravity Forms reads this in the site's timezone.
		],
		[
			'key'       => 'date_created',
			'direction' => 'ASC',
		],
		[
			'offset'    => 0,
			'page_size' => 200,
		]
	);
	$entries  = is_array( $entries ) ? $entries : [];
	$top      = $last_id;
	foreach ( $entries as $i => $entry ) {
		$top = max( $top, (int) $entry['id'] );
		if ( (int) $entry['id'] <= $last_id ) {
			unset( $entries[ $i ] ); // Listed in an earlier digest.
		}
	}
	$saved                   = get_option( 'bld_spam_settings', [] );
	$saved                   = is_array( $saved ) ? $saved : [];
	$saved['digest_last']    = $now;
	$saved['digest_last_id'] = $top;
	update_option( 'bld_spam_settings', $saved, false );
	if ( ! $to || ! $entries ) {
		return;
	}
	$titles = [];
	$lines  = [];
	foreach ( $entries as $entry ) {
		$form_id = (int) $entry['form_id'];
		if ( ! isset( $titles[ $form_id ] ) ) {
			$form               = GFAPI::get_form( $form_id );
			$titles[ $form_id ] = $form ? (string) $form['title'] : 'Form ' . $form_id;
		}
		$sample = [];
		foreach ( $entry as $key => $value ) {
			if ( is_numeric( $key ) && is_string( $value ) && '' !== trim( $value ) && count( $sample ) < 3 ) {
				$sample[] = wp_html_excerpt( wp_strip_all_tags( $value ), 60, '...' );
			}
		}
		$lines[] = sprintf(
			"%s - %s (entry %d)\n%s\nRestore: %s",
			wp_date( 'Y-m-d H:i', strtotime( $entry['date_created'] . ' UTC' ) ),
			$titles[ $form_id ],
			(int) $entry['id'],
			implode( ' | ', $sample ),
			admin_url( 'admin.php?page=bld-spam&restore=' . (int) $entry['id'] )
		);
	}
	$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$subject = sprintf( '[%s] %d new spam %s', $site, count( $lines ), 1 === count( $lines ) ? 'entry' : 'entries' );
	$body    = "These entries were saved as spam since the last digest. If one is real, open its Restore link and press Not spam.\n\n" . implode( "\n\n", $lines );
	if ( 200 <= count( $entries ) ) {
		$body .= "\n\nOnly the first 200 are listed. See the Spam view of each form's entries for the rest.";
	}
	wp_mail( $to, $subject, $body );
}

/** Forms > Spam Shield. */
function bld_spam_menu() {
	// Gravity Forms gives administrators its capabilities through gform_full_access.
	$cap = current_user_can( 'gform_full_access' ) ? 'gform_full_access' : BLD_SPAM_CAPABILITY;
	add_submenu_page( 'gf_edit_forms', 'Spam Shield', 'Spam Shield', $cap, 'bld-spam', 'bld_spam_page' );
}

/** The screen, or the restore page for one entry. */
function bld_spam_page() {
	// phpcs:ignore WordPress.Security.NonceVerification -- choosing what to show.
	$restore = absint( $_GET['restore'] ?? 0 );
	if ( $restore ) {
		bld_spam_restore_page( $restore );
		return;
	}
	if ( ! GFCommon::current_user_can_any( BLD_SPAM_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change spam settings.', 403 );
	}
	$s    = bld_spam_settings();
	$post = esc_url( admin_url( 'admin-post.php' ) );
	echo '<div class="wrap"><h1>Spam Shield</h1>';
	// phpcs:ignore WordPress.Security.NonceVerification -- notice only.
	$notice = sanitize_key( (string) ( $_GET['bld_notice'] ?? '' ) );
	$notes  = [
		'saved'    => 'Saved.',
		'added'    => 'reCAPTCHA added.',
		'honeypot' => 'Honeypot turned off.',
		'restored' => 'The entry is no longer spam.',
		'nokeys'   => 'Add your reCAPTCHA keys in Forms > Settings > reCAPTCHA first.',
	];
	if ( isset( $notes[ $notice ] ) ) {
		echo '<div class="notice notice-' . ( 'nokeys' === $notice ? 'warning' : 'success' ) . '"><p>' . esc_html( $notes[ $notice ] ) . '</p></div>';
	}
	echo '<form method="post" action="' . $post . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	wp_nonce_field( 'bld_spam_save' );
	echo '<input type="hidden" name="action" value="bld_spam_save" /><h2>Modules</h2><fieldset><legend class="screen-reader-text">Modules</legend>';
	foreach ( bld_spam_modules() as $slug => $label ) {
		printf( '<label style="margin-right:1.5em"><input type="checkbox" name="modules[%1$s]" value="1"%2$s /> %3$s</label>', esc_attr( $slug ), checked( $s['modules'][ $slug ], true, false ), esc_html( $label ) );
	}
	echo '</fieldset><h2>Blocklist</h2><p class="description">The last row is empty: fill it to add a rule. Values are matched without regard to capitals, one per line.</p>';
	echo '<table class="widefat striped bld-spam-rules"><thead><tr><th scope="col">Form</th><th scope="col">Field ID</th><th scope="col">Match</th><th scope="col">Values</th><th scope="col">When it matches</th><th scope="col">Delete</th></tr></thead><tbody>';
	$forms  = GFAPI::get_forms( null );
	$rows   = $s['rules'];
	$rows[] = [];
	foreach ( $rows as $i => $rule ) {
		$name = static fn( $key ) => 'rules[' . $i . '][' . $key . ']';
		echo '<tr><td><input type="hidden" name="' . esc_attr( $name( 'id' ) ) . '" value="' . esc_attr( (string) ( $rule['id'] ?? '' ) ) . '" /><select name="' . esc_attr( $name( 'form' ) ) . '" aria-label="Form"><option value="0">All forms</option>';
		foreach ( $forms as $f ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $f['id'], selected( (int) ( $rule['form'] ?? 0 ), (int) $f['id'], false ), esc_html( $f['title'] . ' (' . $f['id'] . ')' ) );
		}
		echo '</select></td><td><input type="text" class="small-text" placeholder="any" aria-label="Field ID" name="' . esc_attr( $name( 'field' ) ) . '" value="' . esc_attr( (string) ( $rule['field'] ?? '' ) ) . '" /></td><td><select name="' . esc_attr( $name( 'match' ) ) . '" aria-label="Match">';
		foreach ( [
			'contains' => 'Contains',
			'is'       => 'Is exactly',
			'domain'   => 'Email domain',
		] as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( (string) ( $rule['match'] ?? 'contains' ), $value, false ), esc_html( $label ) );
		}
		echo '</select></td><td><textarea rows="3" cols="30" aria-label="Values" name="' . esc_attr( $name( 'values' ) ) . '">' . esc_textarea( implode( "\n", (array) ( $rule['values'] ?? [] ) ) ) . '</textarea></td><td><select name="' . esc_attr( $name( 'action' ) ) . '" aria-label="When it matches">';
		foreach ( [
			'reject' => 'Refuse with a message',
			'spam'   => 'Save as spam',
		] as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( (string) ( $rule['action'] ?? 'reject' ), $value, false ), esc_html( $label ) );
		}
		echo '</select><br /><input type="text" class="regular-text" placeholder="Please check this value and try again." aria-label="Message" name="' . esc_attr( $name( 'message' ) ) . '" value="' . esc_attr( (string) ( $rule['message'] ?? '' ) ) . '" /></td>';
		echo '<td>' . ( isset( $rule['id'] ) ? '<label><input type="checkbox" name="' . esc_attr( $name( 'delete' ) ) . '" value="1" /> Delete</label>' : '' ) . '</td></tr>';
	}
	echo '</tbody></table><h2>Double clicks and digest</h2><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="bld-spam-window">Ignore a repeat for</label></th><td><input type="number" min="1" max="300" class="small-text" id="bld-spam-window" name="window" value="' . (int) $s['window'] . '" /> seconds</td></tr>';
	echo '<tr><th scope="row"><label for="bld-spam-to">Send the digest to</label></th><td><input type="text" class="regular-text" id="bld-spam-to" name="digest_to" value="' . esc_attr( $s['digest_to'] ) . '" /><p class="description">Addresses separated by commas.</p></td></tr>';
	echo '<tr><th scope="row"><label for="bld-spam-hour">At</label></th><td><select id="bld-spam-hour" name="digest_hour">';
	for ( $h = 0; $h < 24; $h++ ) {
		printf( '<option value="%1$d"%2$s>%3$02d:00</option>', (int) $h, selected( $s['digest_hour'], $h, false ), (int) $h );
	}
	echo '</select> <span class="description">(' . esc_html( wp_timezone_string() ) . ')</span></td></tr></tbody></table>';
	submit_button();
	echo '</form>';
	if ( $s['modules']['recaptcha'] ) {
		bld_spam_coverage_table( $forms );
	}
	echo '<p><a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">Help</a></p></div>';
}

/**
 * The reCAPTCHA report.
 *
 * @param array $forms Forms.
 * @return void
 */
function bld_spam_coverage_table( $forms ) {
	$post    = esc_url( admin_url( 'admin-post.php' ) );
	$missing = 0;
	echo '<h2>reCAPTCHA</h2>';
	if ( ! bld_spam_has_keys() ) {
		echo '<div class="notice notice-warning inline"><p>Gravity Forms has no reCAPTCHA keys yet. Add them in Forms &gt; Settings &gt; reCAPTCHA before adding the field.</p></div>';
	}
	echo '<table class="widefat striped bld-spam-coverage"><thead><tr><th scope="col">Form</th><th scope="col">reCAPTCHA</th><th scope="col">Honeypot</th></tr></thead><tbody>';
	foreach ( $forms as $form ) {
		$cover    = bld_spam_coverage( $form );
		$missing += $cover['captcha'] ? 0 : 1;
		$button   = static function ( $do, $label, $id ) use ( $post ) {
			return '<form method="post" action="' . $post . '" style="display:inline">' . wp_nonce_field( 'bld_spam_form', '_wpnonce', true, false ) . '<input type="hidden" name="action" value="bld_spam_form" /><input type="hidden" name="do" value="' . esc_attr( $do ) . '" /><input type="hidden" name="form" value="' . (int) $id . '" /><button class="button button-small">' . esc_html( $label ) . '</button></form>';
		};
		echo '<tr><td>' . esc_html( $form['title'] . ' (' . $form['id'] . ')' ) . ( empty( $form['is_active'] ) ? ' <em>(inactive)</em>' : '' ) . '</td><td>';
		echo $cover['captcha'] ? 'Yes' : 'No ' . $button( 'captcha', 'Add reCAPTCHA', (int) $form['id'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo '</td><td>';
		echo $cover['honeypot'] ? 'On (also rejects real people) ' . $button( 'honeypot', 'Turn off', (int) $form['id'] ) : 'Off'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		echo '</td></tr>';
	}
	echo '</tbody></table>';
	if ( $missing ) {
		echo '<form method="post" action="' . $post . '" style="margin-top:8px">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		wp_nonce_field( 'bld_spam_form' );
		echo '<input type="hidden" name="action" value="bld_spam_form" /><input type="hidden" name="do" value="captcha_all" /><button class="button">Add to every form missing it (' . (int) $missing . ')</button></form>';
	}
	if ( function_exists( 'gf_recaptcha' ) ) {
		echo '<p class="description">The reCAPTCHA v3 add-on is active as well; this report only counts reCAPTCHA fields.</p>';
	}
}

/** Saves modules, rules and digest settings. */
function bld_spam_save() {
	check_admin_referer( 'bld_spam_save' );
	if ( ! GFCommon::current_user_can_any( BLD_SPAM_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change spam settings.', 403 );
	}
	$saved   = get_option( 'bld_spam_settings', [] );
	$saved   = is_array( $saved ) ? $saved : [];
	$current = bld_spam_settings();
	$posted  = (array) ( $_POST['modules'] ?? [] );
	foreach ( array_keys( bld_spam_modules() ) as $slug ) {
		$saved['modules'][ $slug ] = ! empty( $posted[ $slug ] );
	}
	$next  = 1 + max( array_merge( [ 0 ], array_map( static fn( $r ) => (int) ( $r['id'] ?? 0 ), $current['rules'] ) ) );
	$rules = [];
	foreach ( (array) wp_unslash( $_POST['rules'] ?? [] ) as $row ) {
		$row    = (array) $row;
		$values = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', sanitize_textarea_field( (string) ( $row['values'] ?? '' ) ) ) ) ) );
		if ( ! empty( $row['delete'] ) || ! $values ) {
			continue;
		}
		$match   = sanitize_key( (string) ( $row['match'] ?? 'contains' ) );
		$field   = trim( (string) ( $row['field'] ?? '' ) );
		$rules[] = [
			'id'      => absint( $row['id'] ?? 0 ) ?: $next++,
			'form'    => absint( $row['form'] ?? 0 ),
			'field'   => preg_match( '/^\d+$/', $field ) ? $field : '',
			'match'   => in_array( $match, [ 'contains', 'is', 'domain' ], true ) ? $match : 'contains',
			'values'  => $values,
			'action'  => 'spam' === ( $row['action'] ?? '' ) ? 'spam' : 'reject',
			'message' => sanitize_text_field( (string) ( $row['message'] ?? '' ) ),
		];
	}
	$saved['rules']       = $rules;
	$saved['window']      = max( 1, min( 300, absint( $_POST['window'] ?? 10 ) ) );
	$saved['digest_to']   = implode( ', ', array_filter( array_map( 'sanitize_email', explode( ',', wp_unslash( (string) ( $_POST['digest_to'] ?? '' ) ) ) ), 'is_email' ) );
	$saved['digest_hour'] = max( 0, min( 23, absint( $_POST['digest_hour'] ?? 8 ) ) );
	update_option( 'bld_spam_settings', $saved, false );
	bld_spam_digest_schedule();
	wp_safe_redirect( admin_url( 'admin.php?page=bld-spam&bld_notice=saved' ) );
	exit;
}

/** Adds reCAPTCHA to one form or all, or turns a form's honeypot off. */
function bld_spam_form_action() {
	check_admin_referer( 'bld_spam_form' );
	if ( ! GFCommon::current_user_can_any( BLD_SPAM_CAPABILITY ) ) {
		wp_die( 'You do not have permission to change spam settings.', 403 );
	}
	$do      = sanitize_key( (string) ( $_POST['do'] ?? '' ) );
	$form_id = absint( $_POST['form'] ?? 0 );
	$notice  = 'saved';
	if ( 'honeypot' === $do && $form_id ) {
		$form = GFAPI::get_form( $form_id );
		if ( $form ) {
			$form['enableHoneypot'] = false;
			GFAPI::update_form( $form );
			$notice = 'honeypot';
		}
	} elseif ( in_array( $do, [ 'captcha', 'captcha_all' ], true ) ) {
		if ( ! bld_spam_has_keys() ) {
			$notice = 'nokeys';
		} else {
			$ids = 'captcha_all' === $do ? array_map( static fn( $f ) => (int) $f['id'], GFAPI::get_forms( null ) ) : [ $form_id ];
			foreach ( $ids as $id ) {
				bld_spam_add_captcha( $id );
			}
			$notice = 'added';
		}
	}
	wp_safe_redirect( admin_url( 'admin.php?page=bld-spam&bld_notice=' . $notice ) );
	exit;
}

/**
 * The page a digest link opens: what the entry says and a Not spam button.
 *
 * @param int $entry_id Entry ID.
 * @return void
 */
function bld_spam_restore_page( $entry_id ) {
	if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_entries' ) ) {
		wp_die( 'You do not have permission to restore entries.', 403 );
	}
	$entry = GFAPI::get_entry( $entry_id );
	if ( is_wp_error( $entry ) ) {
		wp_die( 'That entry no longer exists.', 404 );
	}
	$form = GFAPI::get_form( (int) $entry['form_id'] );
	echo '<div class="wrap"><h1>Restore a spam entry</h1><p>' . esc_html( ( $form ? $form['title'] : 'Form' ) . ', entry ' . (int) $entry['id'] . ', ' . $entry['date_created'] . ' UTC' ) . '</p>';
	echo '<table class="widefat striped" style="max-width:720px"><tbody>';
	foreach ( (array) ( $form['fields'] ?? [] ) as $field ) {
		$value = GFCommon::get_lead_field_display( $field, RGFormsModel::get_lead_field_value( $entry, $field ), $entry['currency'] ?? '' );
		if ( '' !== trim( wp_strip_all_tags( (string) $value ) ) ) {
			echo '<tr><th scope="row" style="width:30%">' . esc_html( GFCommon::get_label( $field ) ) . '</th><td>' . wp_kses_post( (string) $value ) . '</td></tr>';
		}
	}
	echo '</tbody></table>';
	if ( 'spam' !== $entry['status'] ) {
		echo '<p><strong>This entry is not in spam any more.</strong></p></div>';
		return;
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_spam_restore_' . (int) $entry['id'] );
	echo '<input type="hidden" name="action" value="bld_spam_restore" /><input type="hidden" name="entry" value="' . (int) $entry['id'] . '" />';
	submit_button( 'Not spam' );
	echo '</form></div>';
}

/** Puts a spam entry back and notes who did it. */
function bld_spam_restore() {
	$entry_id = absint( $_POST['entry'] ?? 0 );
	check_admin_referer( 'bld_spam_restore_' . $entry_id );
	if ( ! GFCommon::current_user_can_any( 'gravityforms_edit_entries' ) ) {
		wp_die( 'You do not have permission to restore entries.', 403 );
	}
	$entry = GFAPI::get_entry( $entry_id );
	if ( ! is_wp_error( $entry ) && 'spam' === $entry['status'] ) {
		GFAPI::update_entry_property( $entry_id, 'status', 'active' );
		$user = wp_get_current_user();
		GFAPI::add_note( $entry_id, $user->ID, $user->display_name, 'Marked not spam from the Spam Shield digest by ' . $user->display_name . '.' );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=bld-spam&bld_notice=restored' ) );
	exit;
}
