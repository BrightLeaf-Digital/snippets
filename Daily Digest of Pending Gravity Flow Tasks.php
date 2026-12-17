<?php
/**
 * Daily Digest of Pending Gravity Flow Tasks
 *
 * @gravityforms
 * @gravityflow
 * @install GravityOps Code Snippet Manager
 * @cleanup-cron bld_gf_digest_send
 *
 * GOAL:
 * Send each workflow assignee one email each morning that lists the Gravity Flow tasks waiting
 * for them, with a link to each task in the inbox. People with nothing waiting get no email.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - Gravity Flow 2.3 or later.
 * - WordPress cron running (a real server cron is best on quiet sites).
 *
 * CONFIGURATION:
 * - `BLD_GF_DIGEST_HOUR`: the hour of the day, in site time, when digests start going out.
 * - `BLD_GF_DIGEST_SKIP_DAYS`: weekdays with no digest (0 is Sunday, 6 is Saturday).
 * - `BLD_GF_DIGEST_INBOX_PAGE`: the page with the Gravity Flow inbox for the links. 0 uses the
 *   Inbox page set in Gravity Flow's settings (or the admin inbox).
 * - `BLD_GF_DIGEST_MAX_TASKS`: the most tasks listed in one email; the rest are counted.
 * - `BLD_GF_DIGEST_BATCH`: the most people emailed in one run. The rest go out an hour later.
 * - `BLD_GF_DIGEST_SUBJECT`: the subject. {count} is the number of tasks, {date} the date.
 * - `BLD_GF_DIGEST_CAPABILITY`: capability needed to open Forms > Workflow Digest.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Activate it. A check runs every hour; from the configured hour on, everyone with pending
 *   tasks gets their digest once that day.
 * - Forms > Workflow Digest shows when the next check runs, a preview of your own digest, and a
 *   button to send it to yourself now.
 * - Each person can switch the digest off on their profile page (Workflow digest).
 *
 * FEATURES:
 * - Lists the same tasks as the person's Gravity Flow inbox: steps assigned to them and to
 *   their roles.
 * - One email per person per day: a flag is set before sending, so a slow or repeated run never
 *   sends twice.
 * - Links open each task in the inbox; people sign in as usual.
 * - Runs under a database lock, in batches, on the hourly cron.
 *
 * FILTERS:
 * Change one person's email, or return false to skip it:
 *
 *     add_filter( 'bld_gf_digest_email', function ( $email, $user, $entries, $total ) {
 *         return $email; // [ 'to', 'subject', 'message', 'headers' ]
 *     }, 10, 4 );
 *
 * NOTES:
 * - Assignees who are email addresses (not WordPress users) keep getting Gravity Flow's own
 *   step emails; they have no inbox to list.
 * - A digest that fails to send is logged with error_log and not tried again that day, so
 *   nobody gets the same email twice.
 * - On a quiet site WordPress cron runs only when someone visits, so the first digest can come
 *   later than the set hour.
 * - Stores per-person user settings (bld_gf_digest_sent, bld_gf_digest_off) for this site;
 *   deleting the snippet removes them.
 */

// === BEGIN CONFIG ===
/**
 * When digests start going out.
 *
 * @config int Hour of the day in site time, 0 to 23
 */
const BLD_GF_DIGEST_HOUR = 7;

/**
 * Days with no digest.
 *
 * @config array Weekday numbers with no digest, 0 = Sunday ... 6 = Saturday
 */
const BLD_GF_DIGEST_SKIP_DAYS = [];

/**
 * Where the links go.
 *
 * @config page_id Page with the Gravity Flow inbox (0 = Gravity Flow's Inbox page setting)
 */
const BLD_GF_DIGEST_INBOX_PAGE = 0;

/**
 * How long one email gets.
 *
 * @config int Most tasks listed in one email
 */
const BLD_GF_DIGEST_MAX_TASKS = 25;

/**
 * How many emails one run sends.
 *
 * @config int Most people emailed per hourly run
 */
const BLD_GF_DIGEST_BATCH = 100;

/**
 * The subject line.
 *
 * @config string Subject. {count} is the number of tasks, {date} is today's date
 */
const BLD_GF_DIGEST_SUBJECT = 'Your workflow tasks: {count} waiting';

/**
 * Who can open the digest screen.
 *
 * @config string Capability required to open Forms > Workflow Digest
 */
const BLD_GF_DIGEST_CAPABILITY = 'gravityforms_edit_forms';
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else. User settings are per site, so only this site's go.
if ( isset( $snippet_id, $reason ) ) {
	global $wpdb;
	foreach ( [ 'bld_gf_digest_sent', 'bld_gf_digest_off' ] as $bld_gf_digest_key ) {
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . $bld_gf_digest_key, '', true );
	}
}
// END GOCSM DELETE

/**
 * Finds who has tasks waiting, builds each digest and sends it once a day.
 */
final class BLD_GF_Digest {

	const HOOK = 'bld_gf_digest_send';

	/**
	 * Wires the cron job.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( self::HOOK, [ __CLASS__, 'run' ] );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			// Hourly, on the hour: the run itself decides whether it is time.
			wp_schedule_event( (int) ( ceil( time() / HOUR_IN_SECONDS ) * HOUR_IN_SECONDS ), 'hourly', self::HOOK );
		}
	}

	/**
	 * Today in site time.
	 *
	 * @return string Y-m-d.
	 */
	public static function today() {
		return (string) wp_date( 'Y-m-d' );
	}

	/**
	 * Whether digests go out now: at or after the set hour, on a day that is not skipped.
	 *
	 * @return bool
	 */
	public static function due() {
		$skip = array_map( 'intval', (array) BLD_GF_DIGEST_SKIP_DAYS );
		return (int) wp_date( 'G' ) >= max( 0, min( 23, (int) BLD_GF_DIGEST_HOUR ) ) && ! in_array( (int) wp_date( 'w' ), $skip, true );
	}

	/**
	 * The cron run: sends today's digests to the next batch of people, under a lock.
	 *
	 * @return int Emails sent.
	 */
	public static function run() {
		if ( ! self::due() ) {
			return 0;
		}
		global $wpdb;
		$lock = 'bld_gf_digest_' . get_current_blog_id();
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return 0; // Another run is busy.
		}
		$sent = 0;
		try {
			$today = self::today();
			$users = array_slice( self::recipients(), 0, max( 1, (int) BLD_GF_DIGEST_BATCH ) );
			foreach ( $users as $user_id ) {
				// Checked again under the lock, then set before sending: never twice in a day.
				if ( get_user_option( 'bld_gf_digest_sent', $user_id ) === $today ) {
					continue;
				}
				update_user_option( $user_id, 'bld_gf_digest_sent', $today );
				$sent += self::send( $user_id ) ? 1 : 0;
			}
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		return $sent;
	}

	/**
	 * People with pending tasks who still need today's digest, by user ID.
	 *
	 * @return int[]
	 */
	public static function recipients() {
		global $wpdb;
		$form_ids = array_filter( array_map( 'absint', (array) gravity_flow()->get_workflow_form_ids() ) );
		if ( ! $form_ids ) {
			return [];
		}
		$meta    = GFFormsModel::get_entry_meta_table_name();
		$entries = GFFormsModel::get_entry_table_name();
		$in      = implode( ',', $form_ids );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from Gravity Forms, IDs cast to integers.
		$keys  = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT m.meta_key FROM {$meta} m INNER JOIN {$entries} e ON e.id = m.entry_id WHERE e.status = 'active' AND m.form_id IN ({$in}) AND m.meta_value = 'pending' AND ( m.meta_key LIKE %s OR m.meta_key LIKE %s )", $wpdb->esc_like( 'workflow_user_id_' ) . '%', $wpdb->esc_like( 'workflow_role_' ) . '%' ) );
		$users = [];
		foreach ( $keys as $key ) {
			if ( preg_match( '/^workflow_user_id_(\d+)$/', (string) $key, $m ) ) {
				$users[] = (int) $m[1];
			} elseif ( preg_match( '/^workflow_role_(.+)$/', (string) $key, $m ) ) {
				$users = array_merge( $users, array_map( 'intval', get_users( [ 'role' => $m[1], 'fields' => 'ID', 'number' => 2000 ] ) ) );
			}
		}
		$today = self::today();
		$out   = [];
		foreach ( array_unique( $users ) as $user_id ) {
			if ( $user_id > 0 && ! get_user_option( 'bld_gf_digest_off', $user_id ) && get_user_option( 'bld_gf_digest_sent', $user_id ) !== $today ) {
				$out[] = $user_id;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Sends one person's digest. Nothing pending: no email.
	 *
	 * @param int $user_id User ID.
	 * @return bool Sent.
	 */
	public static function send( $user_id ) {
		$email = self::build( (int) $user_id );
		if ( ! $email ) {
			return false;
		}
		$ok = wp_mail( $email['to'], $email['subject'], $email['message'], $email['headers'] );
		if ( ! $ok ) {
			// Not retried: the outcome of a failed send is unknown, and a second email is worse.
			error_log( sprintf( '[bld-gf-digest] Digest for user %d was not sent (wp_mail returned false). Not retried today.', (int) $user_id ) );
		}
		return (bool) $ok;
	}

	/**
	 * The link to one task, or to the inbox when no entry is given.
	 *
	 * @param int $form_id  Form ID.
	 * @param int $entry_id Entry ID.
	 * @return string
	 */
	public static function link( $form_id = 0, $entry_id = 0 ) {
		$page = (int) BLD_GF_DIGEST_INBOX_PAGE ? (int) BLD_GF_DIGEST_INBOX_PAGE : gravity_flow()->get_app_setting( 'inbox_page' );
		$args = [ 'page' => 'gravityflow-inbox' ];
		if ( $entry_id ) {
			$args += [ 'view' => 'entry', 'id' => (int) $form_id, 'lid' => (int) $entry_id ];
		}
		return (string) Gravity_Flow_Common::get_workflow_url( $args, $page );
	}

	/**
	 * One person's digest email, or null when they have nothing pending.
	 *
	 * @param int $user_id User ID.
	 * @return array|null [ to, subject, message, headers ]
	 */
	public static function build( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof WP_User || ! is_email( $user->user_email ) ) {
			return null;
		}
		$total   = 0;
		$entries = Gravity_Flow_API::get_inbox_entries(
			[
				'user_id'    => (int) $user->ID,
				'filter_key' => 'workflow_user_id_' . (int) $user->ID,
				'paging'     => [ 'page_size' => max( 1, (int) BLD_GF_DIGEST_MAX_TASKS ) ],
				'sorting'    => [ 'key' => 'date_created', 'direction' => 'ASC' ],
			],
			$total
		);
		$entries = is_array( $entries ) ? $entries : [];
		$total   = max( (int) $total, count( $entries ) );
		if ( ! $entries ) {
			return null;
		}
		$forms = [];
		$rows  = '';
		foreach ( $entries as $entry ) {
			$form_id = (int) $entry['form_id'];
			if ( ! isset( $forms[ $form_id ] ) ) {
				$forms[ $form_id ] = GFAPI::get_form( $form_id );
			}
			$form  = $forms[ $form_id ];
			$step  = $form ? gravity_flow()->get_current_step( $form, $entry ) : false;
			$since = $step ? (int) gform_get_meta( (int) $entry['id'], 'workflow_step_' . (int) $step->get_id() . '_timestamp' ) : 0;
			$rows .= sprintf(
				'<li style="margin:0 0 8px"><a href="%1$s">%2$s, entry #%3$d</a><br><span style="color:#555">%4$s%5$s</span></li>',
				esc_url( self::link( $form_id, (int) $entry['id'] ) ),
				esc_html( $form ? wp_strip_all_tags( (string) $form['title'] ) : 'Form #' . $form_id ),
				(int) $entry['id'],
				esc_html( $step ? wp_strip_all_tags( (string) $step->get_name() ) : 'Waiting' ),
				esc_html( $since ? ', waiting since ' . wp_date( (string) get_option( 'date_format' ), $since ) : '' )
			);
		}
		$more    = $total - count( $entries );
		$message = '<div style="font-family:Arial,sans-serif;font-size:14px;line-height:1.5;color:#1d2327">'
			. '<p>' . esc_html( sprintf( 'Hello %s,', $user->display_name ) ) . '</p>'
			. '<p>' . esc_html( 1 === $total ? 'You have 1 workflow task waiting.' : sprintf( 'You have %d workflow tasks waiting.', $total ) ) . '</p>'
			. '<ul style="padding-left:18px">' . $rows . '</ul>'
			. ( $more > 0 ? '<p>' . esc_html( sprintf( 'And %d more in your inbox.', $more ) ) . '</p>' : '' )
			. '<p><a href="' . esc_url( self::link() ) . '">' . esc_html( 'Open your inbox' ) . '</a></p>'
			. '<p style="color:#555;font-size:12px">' . esc_html( 'You get this email because tasks are assigned to you. You can switch it off on your profile page.' ) . '</p></div>';
		$subject = str_replace( [ '{count}', '{date}' ], [ (string) $total, (string) wp_date( (string) get_option( 'date_format' ) ) ], (string) BLD_GF_DIGEST_SUBJECT );
		$email   = [
			'to'      => $user->user_email,
			'subject' => wp_strip_all_tags( $subject ),
			'message' => $message,
			'headers' => [ 'Content-Type: text/html; charset=UTF-8' ],
		];
		$email = apply_filters( 'bld_gf_digest_email', $email, $user, $entries, $total );
		return is_array( $email ) && ! empty( $email['to'] ) ? $email : null;
	}
}

/**
 * Forms > Workflow Digest, and the switch on each profile page.
 */
final class BLD_GF_Digest_Admin {

	const SLUG = 'bld-gf-digest';

	/**
	 * Wires the admin hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_filter( 'gform_addon_navigation', [ __CLASS__, 'menu' ] );
		add_action( 'admin_post_bld_gf_digest_send_mine', [ __CLASS__, 'send_mine' ] );
		add_action( 'show_user_profile', [ __CLASS__, 'profile' ] );
		add_action( 'edit_user_profile', [ __CLASS__, 'profile' ] );
		add_action( 'personal_options_update', [ __CLASS__, 'save_profile' ] );
		add_action( 'edit_user_profile_update', [ __CLASS__, 'save_profile' ] );
	}

	/**
	 * Adds the screen to the Forms menu.
	 *
	 * @param array $menus Add-on menu items (filter value).
	 * @return array
	 */
	public static function menu( $menus ) {
		$menus   = is_array( $menus ) ? $menus : [];
		$menus[] = [ 'name' => self::SLUG, 'label' => 'Workflow Digest', 'callback' => [ __CLASS__, 'render' ], 'permission' => BLD_GF_DIGEST_CAPABILITY ];
		return $menus;
	}

	/**
	 * Stops anyone without the capability.
	 *
	 * @return void
	 */
	private static function guard() {
		if ( ! GFCommon::current_user_can_any( BLD_GF_DIGEST_CAPABILITY ) ) {
			wp_die( esc_html( 'You do not have permission to use the workflow digest screen.' ), '', [ 'response' => 403 ] );
		}
	}

	/**
	 * Renders the screen: next run, your preview, send yours now.
	 *
	 * @return void
	 */
	public static function render() {
		self::guard();
		$next  = wp_next_scheduled( BLD_GF_Digest::HOOK );
		$email = BLD_GF_Digest::build( get_current_user_id() );
		echo '<div class="wrap bld-gf-digest"><h1>' . esc_html( 'Workflow Digest' ) . '</h1>';
		settings_errors( 'bld_gf_digest' );
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					'Digests go out once a day from %1$02d:00 site time%2$s. Next check: %3$s. People still due a digest today: %4$d.',
					(int) BLD_GF_DIGEST_HOUR,
					BLD_GF_DIGEST_SKIP_DAYS ? ', except on the skipped weekdays' : '',
					$next ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) : 'not scheduled',
					BLD_GF_Digest::due() ? count( BLD_GF_Digest::recipients() ) : 0
				)
			)
		);
		echo '<h2>' . esc_html( 'Your digest' ) . '</h2>';
		if ( ! $email ) {
			echo '<p>' . esc_html( 'You have no workflow tasks waiting, so you would get no email today.' ) . '</p></div>';
			return;
		}
		echo '<p>' . esc_html( 'Subject: ' . $email['subject'] ) . '</p><div style="border:1px solid #c3c4c7;background:#fff;padding:12px;max-width:700px">' . wp_kses_post( $email['message'] ) . '</div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bld_gf_digest_send_mine' );
		echo '<input type="hidden" name="action" value="bld_gf_digest_send_mine">';
		submit_button( 'Send it to me now' );
		echo '</form></div>';
	}

	/**
	 * Sends the current user's digest now (does not count as today's digest).
	 *
	 * @return void
	 */
	public static function send_mine() {
		self::guard();
		check_admin_referer( 'bld_gf_digest_send_mine' );
		$sent = BLD_GF_Digest::send( get_current_user_id() );
		add_settings_error( 'bld_gf_digest', 'sent', $sent ? 'Your digest was sent.' : 'Nothing was sent: you have no tasks waiting, or the email could not be sent.', $sent ? 'success' : 'error' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( add_query_arg( [ 'page' => self::SLUG, 'settings-updated' => 'true' ], admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The switch on a profile page.
	 *
	 * @param WP_User $user Profile user.
	 * @return void
	 */
	public static function profile( $user ) {
		if ( ! $user instanceof WP_User ) {
			return;
		}
		printf(
			'<h2>%1$s</h2><table class="form-table" role="presentation"><tr><th scope="row">%1$s</th><td><input type="hidden" name="bld_gf_digest_shown" value="1"><label><input type="checkbox" name="bld_gf_digest_on" value="1"%2$s> %3$s</label></td></tr></table>',
			esc_html( 'Workflow digest' ),
			checked( ! get_user_option( 'bld_gf_digest_off', $user->ID ), true, false ),
			esc_html( 'Email me a daily list of my workflow tasks' )
		);
	}

	/**
	 * Saves the switch. WordPress checks the profile form's nonce before this runs.
	 *
	 * @param int $user_id Profile user ID.
	 * @return void
	 */
	public static function save_profile( $user_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by user-edit.php (update-user_{id}).
		if ( empty( $_POST['bld_gf_digest_shown'] ) || ! current_user_can( 'edit_user', (int) $user_id ) ) {
			return;
		}
		if ( empty( $_POST['bld_gf_digest_on'] ) ) {
			update_user_option( (int) $user_id, 'bld_gf_digest_off', 1 );
		} else {
			delete_user_option( (int) $user_id, 'bld_gf_digest_off' );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
}

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) || ! function_exists( 'gravity_flow' ) || ! class_exists( 'Gravity_Flow_API' ) || ! class_exists( 'Gravity_Flow_Common' ) ) {
			error_log( '[bld-gf-digest] Gravity Forms or Gravity Flow is not active; no workflow digests are sent.' );
			return;
		}
		BLD_GF_Digest::boot();
		if ( is_admin() ) {
			BLD_GF_Digest_Admin::boot();
		}
	},
	5
);
