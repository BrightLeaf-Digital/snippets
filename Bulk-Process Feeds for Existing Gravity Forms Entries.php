<?php
/**
 * Bulk-Process Feeds for Existing Gravity Forms Entries
 *
 * @gravityforms
 * @install GravityOps Code Snippet Manager
 * @cleanup-option bld_feedrun_jobs
 * @cleanup-cron bld_feedrun_batch
 *
 * GOAL:
 * Run Mailchimp, Asana, Webhooks or any other feed on entries that already exist: entries made
 * before the feed was set up, entries a failed connection missed, or a list to send again.
 * Pick the form, the feeds and the entries, try a dry run, then let it work through them in the
 * background.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - WP-Cron, or Action Scheduler (it ships with WooCommerce and several other plugins). With
 *   Action Scheduler the batches run there; without it they run as WP-Cron events.
 *
 * CONFIGURATION:
 * - `BLD_FEEDRUN_CAPABILITY`: who can open the screen and start jobs. Default
 *   `gravityforms_edit_forms`.
 * - `BLD_FEEDRUN_BATCH_SIZE`: entries per batch. Default 20.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and survive
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Open Forms > Bulk Feed Runner, choose a form, tick the feeds, narrow the entries by date or
 *   by a field value, and click "Dry run". The Jobs tab shows how many entries match and, for
 *   each feed, how many would run, would be skipped because the feed's condition is not met, or
 *   already ran.
 * - Click "Run feeds" to do it for real. Each entry gets a note listing what happened to each
 *   feed; the Jobs tab shows progress and errors, and can cancel a job.
 *
 * FEATURES:
 * - Feeds run with the same calls Gravity Forms' own background feed processor makes: the
 *   feed's condition is checked, its result is saved on the entry, and it is recorded as
 *   processed so it is not run twice by accident.
 * - "Skip entries a chosen feed already ran for" is on by default. Turn it off to send again.
 * - Payment feeds (Stripe, PayPal, Square and the like) are never listed or run. Gravity Flow is
 *   left out too.
 * - Batches of 20 entries in the background; one batch of a job at a time; a batch that is
 *   retried starts after the last entry finished, so no entry runs twice. A batch stops after
 *   20 seconds and the next one carries on.
 * - Only active entries count. Finished jobs are kept for 30 days.
 *
 * NOTES:
 * - Feeds send data to other services. Start with a dry run and a narrow date range.
 * - On a site without real cron (for example Kinsta, where WP-Cron runs from the server), the
 *   first batch may wait for the next cron run.
 */

// === BEGIN CONFIG ===
/**
 * Who can run feeds in bulk.
 *
 * @config string Capability needed to open Forms > Bulk Feed Runner and start jobs
 */
const BLD_FEEDRUN_CAPABILITY = 'gravityforms_edit_forms';

/**
 * Batch size.
 *
 * @config int Entries per background batch
 */
const BLD_FEEDRUN_BATCH_SIZE = 20;
// === END CONFIG ===

// BEGIN GOCSM DELETE
// GravityOps Code Snippet Manager runs this only when the snippet is deleted for good. The guard
// keeps it from running anywhere else.
if ( isset( $snippet_id, $reason ) && function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'bld_feedrun_batch' );
}
// END GOCSM DELETE

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFAPI' ) ) {
			return;
		}
		add_action( 'admin_menu', 'bld_feedrun_menu', 20 );
		add_action( 'admin_post_bld_feedrun_start', 'bld_feedrun_start' );
		add_action( 'admin_post_bld_feedrun_cancel', 'bld_feedrun_cancel' );
		add_action( 'bld_feedrun_batch', 'bld_feedrun_batch', 10, 1 );
	},
	1
);

// ---------------------------------------------------------------- Jobs.

/**
 * Runs a callback while holding a short lock on the job list, so a batch and the screen never
 * overwrite each other's changes.
 *
 * @param callable $fn Receives the jobs array by reference.
 * @return mixed What the callback returns, or null when the lock was not free.
 */
function bld_feedrun_with_jobs( $fn ) {
	global $wpdb;
	if ( '1' !== (string) $wpdb->get_var( "SELECT GET_LOCK('bld_feedrun_jobs', 10)" ) ) {
		return null;
	}
	try {
		wp_cache_delete( 'bld_feedrun_jobs', 'options' );
		$jobs = get_option( 'bld_feedrun_jobs', [] );
		$jobs = is_array( $jobs ) ? $jobs : [];
		$out  = $fn( $jobs );
		update_option( 'bld_feedrun_jobs', $jobs, false );
		return $out;
	} finally {
		$wpdb->query( "SELECT RELEASE_LOCK('bld_feedrun_jobs')" );
	}
}

/**
 * All jobs, newest first.
 *
 * @return array
 */
function bld_feedrun_jobs() {
	wp_cache_delete( 'bld_feedrun_jobs', 'options' );
	$jobs = get_option( 'bld_feedrun_jobs', [] );
	$jobs = is_array( $jobs ) ? $jobs : [];
	krsort( $jobs );
	return $jobs;
}

/**
 * The feed add-ons whose feeds may run in bulk, by slug: no payment add-ons, no Gravity Flow.
 *
 * @return array<string, GFFeedAddOn>
 */
function bld_feedrun_addons() {
	$out = [];
	foreach ( GFAddOn::get_registered_addons( true ) as $addon ) {
		if ( $addon instanceof GFFeedAddOn && ! $addon instanceof GFPaymentAddOn && 0 !== strpos( $addon->get_slug(), 'gravityflow' ) ) {
			$out[ $addon->get_slug() ] = $addon;
		}
	}
	return $out;
}

/**
 * The feeds of a form that may run in bulk.
 *
 * @param int $form_id Form ID.
 * @return array<int, array> Feed ID => feed.
 */
function bld_feedrun_feeds( $form_id ) {
	$addons = bld_feedrun_addons();
	$feeds  = GFAPI::get_feeds( null, (int) $form_id, null, true );
	$out    = [];
	foreach ( is_wp_error( $feeds ) ? [] : (array) $feeds as $feed ) {
		if ( isset( $addons[ $feed['addon_slug'] ] ) ) {
			$out[ (int) $feed['id'] ] = $feed;
		}
	}
	return $out;
}

/**
 * Display name of a feed.
 *
 * @param array $feed Feed.
 * @return string
 */
function bld_feedrun_feed_name( $feed ) {
	$addon = bld_feedrun_addons()[ $feed['addon_slug'] ] ?? null;
	$name  = $addon ? $addon->get_feed_name( $feed ) : '';
	return ( $addon ? $addon->get_short_title() : $feed['addon_slug'] ) . ': ' . ( '' !== (string) $name ? $name : 'feed ' . (int) $feed['id'] );
}

/**
 * Gravity Forms search criteria of a job, from the entry after the cursor.
 *
 * @param array $job Job.
 * @return array
 */
function bld_feedrun_criteria( $job ) {
	$criteria = [ 'status' => 'active', 'field_filters' => [ 'mode' => 'all', [ 'key' => 'id', 'operator' => '>', 'value' => (int) $job['cursor'] ] ] ];
	foreach ( [ 'start_date', 'end_date' ] as $key ) {
		if ( ! empty( $job['filter'][ $key ] ) ) {
			$criteria[ $key ] = $job['filter'][ $key ];
		}
	}
	if ( ! empty( $job['filter']['field'] ) ) {
		$criteria['field_filters'][] = [ 'key' => $job['filter']['field'], 'operator' => $job['filter']['op'], 'value' => $job['filter']['value'] ];
	}
	return $criteria;
}

/**
 * Queues the next batch of a job.
 *
 * @param int $job_id Job ID.
 */
function bld_feedrun_schedule( $job_id ) {
	if ( function_exists( 'as_enqueue_async_action' ) ) {
		as_enqueue_async_action( 'bld_feedrun_batch', [ (int) $job_id ], 'bld-feedrun' );
		return;
	}
	if ( ! wp_next_scheduled( 'bld_feedrun_batch', [ (int) $job_id ] ) ) {
		wp_schedule_single_event( time(), 'bld_feedrun_batch', [ (int) $job_id ] );
		spawn_cron();
	}
}

/**
 * Runs one batch of a job (bld_feedrun_batch, from Action Scheduler or WP-Cron).
 *
 * @param mixed $job_id Job ID.
 */
function bld_feedrun_batch( $job_id ) {
	global $wpdb;
	$job_id = absint( $job_id );
	$lock   = 'bld_feedrun_run_' . $job_id;
	if ( ! $job_id || '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
		return; // Another batch of this job is running; it queues the next one.
	}
	try {
		$job = bld_feedrun_jobs()[ $job_id ] ?? null;
		if ( ! $job || ! in_array( $job['status'], [ 'queued', 'running' ], true ) ) {
			return;
		}
		bld_feedrun_with_jobs( static function ( &$jobs ) use ( $job_id ) {
			if ( isset( $jobs[ $job_id ] ) && 'queued' === $jobs[ $job_id ]['status'] ) {
				$jobs[ $job_id ]['status'] = 'running';
			}
		} );
		$form    = GFAPI::get_form( (int) $job['form_id'] );
		$entries = is_array( $form ) ? GFAPI::get_entries( (int) $job['form_id'], bld_feedrun_criteria( $job ), [ 'key' => 'id', 'direction' => 'ASC', 'is_numeric' => true ], [ 'offset' => 0, 'page_size' => max( 1, (int) BLD_FEEDRUN_BATCH_SIZE ) ] ) : [];
		$entries = is_wp_error( $entries ) ? [] : $entries;
		$started = microtime( true );
		$stopped = false;
		$addons  = bld_feedrun_addons();
		$feeds   = bld_feedrun_feeds( (int) $job['form_id'] );
		foreach ( $entries as $entry ) {
			$current = bld_feedrun_jobs()[ $job_id ] ?? null;
			if ( ! $current || 'running' !== $current['status'] ) {
				return; // Cancelled from the screen.
			}
			$report = bld_feedrun_entry( $job, $form, $entry, $feeds, $addons );
			bld_feedrun_with_jobs( static function ( &$jobs ) use ( $job_id, $entry, $report ) {
				if ( ! isset( $jobs[ $job_id ] ) ) {
					return;
				}
				$j           = &$jobs[ $job_id ];
				$j['cursor'] = max( (int) $j['cursor'], (int) $entry['id'] );
				++$j['done'];
				foreach ( $report as $feed_id => [ $state, $message ] ) {
					$j['counts'][ $feed_id ][ $state ] = ( $j['counts'][ $feed_id ][ $state ] ?? 0 ) + 1;
					if ( 'failed' === $state ) {
						$j['errors'][] = sprintf( 'Entry #%d, feed %d: %s', $entry['id'], $feed_id, $message );
						$j['errors']   = array_slice( $j['errors'], -20 );
					}
				}
			} );
			if ( microtime( true ) - $started > 20 ) {
				$stopped = true;
				break;
			}
		}
		$more = $stopped || count( $entries ) >= max( 1, (int) BLD_FEEDRUN_BATCH_SIZE );
		bld_feedrun_with_jobs( static function ( &$jobs ) use ( $job_id, $more ) {
			if ( isset( $jobs[ $job_id ] ) && 'running' === $jobs[ $job_id ]['status'] && ! $more ) {
				$jobs[ $job_id ]['status']   = 'done';
				$jobs[ $job_id ]['finished'] = time();
			}
		} );
		if ( $more ) {
			bld_feedrun_schedule( $job_id );
		}
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

/**
 * Runs (or, in a dry run, checks) a job's feeds on one entry and notes the outcome on it.
 *
 * @param array $job    Job.
 * @param array $form   Form.
 * @param array $entry  Entry.
 * @param array $feeds  Feeds that may run, by ID.
 * @param array $addons Feed add-ons that may run, by slug.
 * @return array<int, array{0: string, 1: string}> Feed ID => [ state, message ].
 */
function bld_feedrun_entry( $job, $form, $entry, $feeds, $addons ) {
	$report = [];
	$lines  = [];
	foreach ( $job['feeds'] as $feed_id ) {
		$feed  = $feeds[ $feed_id ] ?? null;
		$addon = $feed ? ( $addons[ $feed['addon_slug'] ] ?? null ) : null;
		if ( ! $feed || ! $addon ) {
			$report[ $feed_id ] = [ 'failed', 'the feed is no longer active' ];
			continue;
		}
		$name = bld_feedrun_feed_name( $feed );
		$done = GFAPI::get_processed_feeds_meta( (int) $entry['id'], $addon->get_slug() );
		if ( $job['skip_done'] && in_array( (int) $feed_id, array_map( 'intval', (array) $done ), true ) ) {
			$report[ $feed_id ] = [ 'already', '' ];
			$lines[]            = $name . ': skipped, already ran.';
			continue;
		}
		if ( ! $addon->is_feed_condition_met( $feed, $form, $entry ) ) {
			$report[ $feed_id ] = [ 'condition', '' ];
			$lines[]            = $name . ': skipped, its condition is not met.';
			continue;
		}
		if ( $job['dry'] ) {
			$report[ $feed_id ] = [ 'ran', '' ];
			continue;
		}
		try {
			$result = $addon->process_feed( $feed, $entry, $form );
		} catch ( \Throwable $e ) {
			$result = new WP_Error( 'bld_feedrun_exception', $e->getMessage() );
		}
		if ( method_exists( $addon, 'save_entry_feed_status' ) ) {
			$addon->save_entry_feed_status( $result, (int) $entry['id'], (int) $feed_id, (int) $form['id'] );
		}
		if ( is_wp_error( $result ) ) {
			$report[ $feed_id ] = [ 'failed', sanitize_text_field( $result->get_error_message() ) ];
			$lines[]            = $name . ': failed (' . $report[ $feed_id ][1] . ').';
			continue;
		}
		if ( is_array( $result ) && (int) rgar( $result, 'id' ) === (int) $entry['id'] ) {
			$entry = $result;
		}
		if ( method_exists( $addon, 'post_process_feed' ) ) {
			$addon->post_process_feed( $feed, $entry, $form );
		}
		$done[] = (int) $feed_id;
		GFAPI::update_processed_feeds_meta( (int) $entry['id'], $addon->get_slug(), array_values( array_unique( array_map( 'intval', $done ) ) ), (int) $form['id'] );
		$report[ $feed_id ] = [ 'ran', '' ];
		$lines[]            = $name . ': ran.';
	}
	if ( ! $job['dry'] && $lines ) {
		$user = get_userdata( (int) $job['user'] );
		GFAPI::add_note( (int) $entry['id'], (int) $job['user'], $user ? $user->display_name : 'Bulk Feed Runner', sprintf( 'Bulk Feed Runner job #%d: %s', $job['id'], implode( ' ', $lines ) ), 'bld_feedrun' );
	}
	return $report;
}

// ---------------------------------------------------------------- Screen actions.

/**
 * Starts a job from the Run tab (admin-post).
 */
function bld_feedrun_start() {
	check_admin_referer( 'bld_feedrun_start' );
	if ( ! GFCommon::current_user_can_any( BLD_FEEDRUN_CAPABILITY ) ) {
		wp_die( 'You do not have permission to run feeds in bulk.', 403 );
	}
	$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0;
	$form    = $form_id ? GFAPI::get_form( $form_id ) : null;
	$allowed = is_array( $form ) ? bld_feedrun_feeds( $form_id ) : [];
	$chosen  = array_values( array_intersect( array_map( 'absint', isset( $_POST['feeds'] ) ? (array) wp_unslash( $_POST['feeds'] ) : [] ), array_keys( $allowed ) ) );
	$back    = admin_url( 'admin.php?page=bld-feedrun&form=' . $form_id );
	if ( ! $chosen ) {
		wp_safe_redirect( add_query_arg( 'bld_error', 'feeds', $back ) );
		exit;
	}
	$date   = static fn( $v ) => is_string( $v ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : '';
	$field  = isset( $_POST['field'] ) ? preg_replace( '/[^0-9.]/', '', (string) wp_unslash( $_POST['field'] ) ) : '';
	$filter = [
		'start_date' => $date( isset( $_POST['start_date'] ) ? wp_unslash( $_POST['start_date'] ) : '' ),
		'end_date'   => $date( isset( $_POST['end_date'] ) ? wp_unslash( $_POST['end_date'] ) : '' ),
		'field'      => '' !== $field && GFAPI::get_field( $form, $field ) ? $field : '',
		'op'         => isset( $_POST['op'] ) && 'contains' === $_POST['op'] ? 'contains' : 'is',
		'value'      => isset( $_POST['value'] ) ? sanitize_text_field( wp_unslash( $_POST['value'] ) ) : '',
	];
	$job = [
		'form_id'   => $form_id,
		'feeds'     => $chosen,
		'filter'    => $filter,
		'skip_done' => ! empty( $_POST['skip_done'] ),
		'dry'       => isset( $_POST['do'] ) && 'dry' === $_POST['do'],
		'user'      => get_current_user_id(),
		'created'   => time(),
		'status'    => 'queued',
		'cursor'    => 0,
		'done'      => 0,
		'counts'    => [],
		'errors'    => [],
		'finished'  => 0,
	];
	$job['total'] = (int) GFAPI::count_entries( $form_id, bld_feedrun_criteria( $job ) );
	$job_id       = bld_feedrun_with_jobs( static function ( &$jobs ) use ( $job ) {
		foreach ( $jobs as $id => $old ) { // Keep finished jobs for 30 days.
			if ( in_array( $old['status'], [ 'done', 'cancelled' ], true ) && (int) $old['finished'] < time() - 30 * DAY_IN_SECONDS ) {
				unset( $jobs[ $id ] );
			}
		}
		$id          = $jobs ? max( array_keys( $jobs ) ) + 1 : 1;
		$job['id']   = $id;
		$jobs[ $id ] = $job;
		return $id;
	} );
	if ( ! $job_id ) {
		wp_safe_redirect( add_query_arg( 'bld_error', 'busy', $back ) );
		exit;
	}
	bld_feedrun_schedule( $job_id );
	wp_safe_redirect( admin_url( 'admin.php?page=bld-feedrun&tab=jobs&bld_started=' . $job_id ) );
	exit;
}

/**
 * Cancels a job from the Jobs tab (admin-post).
 */
function bld_feedrun_cancel() {
	$job_id = isset( $_POST['job'] ) ? absint( $_POST['job'] ) : 0;
	check_admin_referer( 'bld_feedrun_cancel_' . $job_id );
	if ( ! GFCommon::current_user_can_any( BLD_FEEDRUN_CAPABILITY ) ) {
		wp_die( 'You do not have permission to run feeds in bulk.', 403 );
	}
	bld_feedrun_with_jobs( static function ( &$jobs ) use ( $job_id ) {
		if ( isset( $jobs[ $job_id ] ) && in_array( $jobs[ $job_id ]['status'], [ 'queued', 'running' ], true ) ) {
			$jobs[ $job_id ]['status']   = 'cancelled';
			$jobs[ $job_id ]['finished'] = time();
		}
	} );
	wp_clear_scheduled_hook( 'bld_feedrun_batch', [ $job_id ] );
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'bld_feedrun_batch', [ $job_id ], 'bld-feedrun' );
	}
	wp_safe_redirect( admin_url( 'admin.php?page=bld-feedrun&tab=jobs&bld_cancelled=' . $job_id ) );
	exit;
}

// ---------------------------------------------------------------- Screen.

/**
 * Adds Forms > Bulk Feed Runner (admin_menu).
 */
function bld_feedrun_menu() {
	// Gravity Forms gives administrators its capabilities through gform_full_access.
	$cap = current_user_can( 'gform_full_access' ) ? 'gform_full_access' : BLD_FEEDRUN_CAPABILITY;
	add_submenu_page( 'gf_edit_forms', 'Bulk Feed Runner', 'Bulk Feed Runner', $cap, 'bld-feedrun', 'bld_feedrun_page' );
}

/**
 * The Bulk Feed Runner screen.
 */
function bld_feedrun_page() {
	if ( ! GFCommon::current_user_can_any( BLD_FEEDRUN_CAPABILITY ) ) {
		wp_die( 'You do not have permission to run feeds in bulk.', 403 );
	}
	// phpcs:disable WordPress.Security.NonceVerification -- screen navigation only; actions go through admin-post with a nonce.
	$tab     = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'run';
	$form_id = isset( $_GET['form'] ) ? absint( $_GET['form'] ) : 0;
	$notice  = '';
	if ( isset( $_GET['bld_started'] ) ) {
		$notice = 'Job #' . absint( $_GET['bld_started'] ) . ' started. It runs in the background; refresh this tab to follow it.';
	} elseif ( isset( $_GET['bld_cancelled'] ) ) {
		$notice = 'Job #' . absint( $_GET['bld_cancelled'] ) . ' cancelled.';
	} elseif ( isset( $_GET['bld_error'] ) ) {
		$notice = 'feeds' === $_GET['bld_error'] ? 'Tick at least one feed.' : 'Another job was being saved. Try again.';
	}
	// phpcs:enable WordPress.Security.NonceVerification
	$tabs = [ 'run' => 'Run', 'jobs' => 'Jobs', 'help' => 'Help' ];
	echo '<div class="wrap bld-feedrun"><h1>Bulk-Process Feeds for Existing Gravity Forms Entries</h1>';
	if ( '' !== $notice ) {
		echo '<div class="notice ' . ( isset( $_GET['bld_error'] ) ? 'notice-error' : 'notice-success' ) . '" role="status"><p>' . esc_html( $notice ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification -- display only.
	}
	echo '<nav class="nav-tab-wrapper" aria-label="Bulk Feed Runner">';
	foreach ( $tabs as $key => $label ) {
		echo '<a class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=bld-feedrun&tab=' . $key ) ) . '"' . ( $key === $tab ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
	}
	echo '</nav>';
	if ( 'jobs' === $tab ) {
		bld_feedrun_jobs_tab();
	} elseif ( 'help' === $tab ) {
		echo '<h2>How it works</h2><ol><li>On the Run tab, choose a form, tick the feeds and narrow the entries.</li><li>Click "Dry run": the Jobs tab shows how many entries match and what each feed would do. Nothing is sent.</li><li>Click "Run feeds" to do it for real. Each entry gets a note listing what happened to each feed.</li></ol>';
		echo '<p>Payment feeds and Gravity Flow are never run here. Entries a feed already ran for are skipped unless you untick that box.</p>';
		echo '<p>More snippets in the <a href="https://brightleafdigital.io/code/" target="_blank" rel="noopener noreferrer">snippet library</a>.</p>';
	} else {
		bld_feedrun_run_tab( $form_id );
	}
	echo '</div>';
}

/**
 * The Run tab.
 *
 * @param int $form_id Chosen form.
 */
function bld_feedrun_run_tab( $form_id ) {
	$forms = GFAPI::get_forms( true, false, 'title' );
	echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="bld-feedrun" /><table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="bld_feedrun_form">Form</label></th><td><select id="bld_feedrun_form" name="form"><option value="">Choose a form</option>';
	foreach ( $forms as $f ) {
		echo '<option value="' . (int) $f['id'] . '"' . selected( $form_id, (int) $f['id'], false ) . '>' . esc_html( $f['title'] . ' (ID ' . $f['id'] . ')' ) . '</option>';
	}
	echo '</select> <button type="submit" class="button">Show its feeds</button></td></tr></tbody></table></form>';
	$form = $form_id ? GFAPI::get_form( $form_id ) : null;
	if ( ! is_array( $form ) ) {
		echo '<p>Choose a form to see the feeds that can run on its entries.</p>';
		return;
	}
	$feeds = bld_feedrun_feeds( $form_id );
	if ( ! $feeds ) {
		echo '<p>This form has no active feeds that can run here. Payment feeds and Gravity Flow are not listed. Add or turn on a feed in the form\'s settings first.</p>';
		return;
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'bld_feedrun_start' );
	echo '<input type="hidden" name="action" value="bld_feedrun_start" /><input type="hidden" name="form_id" value="' . (int) $form_id . '" />';
	echo '<fieldset><legend><h2>Feeds</h2></legend>';
	foreach ( $feeds as $id => $feed ) {
		echo '<p><label><input type="checkbox" name="feeds[]" value="' . (int) $id . '" /> ' . esc_html( bld_feedrun_feed_name( $feed ) ) . '</label></p>';
	}
	echo '</fieldset><h2>Entries</h2><table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row"><label for="bld_feedrun_start">Submitted from</label></th><td><input type="date" id="bld_feedrun_start" name="start_date" /> <label for="bld_feedrun_end">to</label> <input type="date" id="bld_feedrun_end" name="end_date" /></td></tr>';
	echo '<tr><th scope="row"><label for="bld_feedrun_field">Only where field</label></th><td><select id="bld_feedrun_field" name="field"><option value="">Any entry</option>';
	foreach ( (array) $form['fields'] as $f ) {
		if ( ! $f->displayOnly ) {
			echo '<option value="' . esc_attr( (string) $f->id ) . '">' . esc_html( GFCommon::get_label( $f ) . ' (ID ' . $f->id . ')' ) . '</option>';
		}
	}
	echo '</select> <label class="screen-reader-text" for="bld_feedrun_op">Condition</label><select id="bld_feedrun_op" name="op"><option value="is">is</option><option value="contains">contains</option></select> <label class="screen-reader-text" for="bld_feedrun_value">Value</label><input type="text" id="bld_feedrun_value" name="value" /></td></tr>';
	echo '<tr><th scope="row">Already processed</th><td><label><input type="checkbox" name="skip_done" value="1" checked /> Skip entries a chosen feed already ran for</label></td></tr>';
	echo '</tbody></table><p class="submit"><button type="submit" name="do" value="dry" class="button button-primary">Dry run</button> <button type="submit" name="do" value="run" class="button">Run feeds</button></p></form>';
}

/**
 * The Jobs tab.
 */
function bld_feedrun_jobs_tab() {
	$jobs = bld_feedrun_jobs();
	if ( ! $jobs ) {
		echo '<p>No jobs yet. Start one on the <a href="' . esc_url( admin_url( 'admin.php?page=bld-feedrun' ) ) . '">Run tab</a>.</p>';
		return;
	}
	$labels = [ 'ran' => 'ran', 'condition' => 'condition not met', 'already' => 'already ran', 'failed' => 'failed' ];
	echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=bld-feedrun&tab=jobs' ) ) . '">Refresh</a></p>';
	echo '<table class="widefat striped"><thead><tr><th scope="col">Job</th><th scope="col">Form</th><th scope="col">Kind</th><th scope="col">Status</th><th scope="col">Entries</th><th scope="col">Results</th><th scope="col">Actions</th></tr></thead><tbody>';
	foreach ( $jobs as $id => $job ) {
		$form    = GFAPI::get_form( (int) $job['form_id'] );
		$feeds   = bld_feedrun_feeds( (int) $job['form_id'] );
		$results = [];
		foreach ( $job['feeds'] as $feed_id ) {
			$parts = [];
			foreach ( $labels as $key => $label ) {
				$n = (int) ( $job['counts'][ $feed_id ][ $key ] ?? 0 );
				if ( $n ) {
					$parts[] = $n . ' ' . ( $job['dry'] && 'ran' === $key ? 'would run' : $label );
				}
			}
			$results[] = '<li>' . esc_html( ( isset( $feeds[ $feed_id ] ) ? bld_feedrun_feed_name( $feeds[ $feed_id ] ) : 'Feed ' . $feed_id ) . ': ' . ( $parts ? implode( ', ', $parts ) : 'nothing yet' ) ) . '</li>';
		}
		$user = get_userdata( (int) $job['user'] );
		echo '<tr><td>#' . (int) $id . '<br />' . esc_html( wp_date( 'Y-m-d H:i', (int) $job['created'] ) . ' by ' . ( $user ? $user->display_name : 'unknown' ) ) . '</td>';
		echo '<td>' . esc_html( is_array( $form ) ? $form['title'] : 'Form ' . $job['form_id'] ) . '</td>';
		echo '<td>' . ( $job['dry'] ? 'Dry run' : 'Run' ) . '</td><td>' . esc_html( ucfirst( $job['status'] ) ) . '</td>';
		echo '<td>' . (int) $job['done'] . ' of ' . (int) $job['total'] . '</td><td><ul>' . implode( '', $results ) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput -- each item escaped above.
		if ( $job['errors'] ) {
			echo '<details><summary>Errors (' . count( $job['errors'] ) . ')</summary><ul>';
			foreach ( $job['errors'] as $error ) {
				echo '<li>' . esc_html( $error ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '</td><td>';
		if ( in_array( $job['status'], [ 'queued', 'running' ], true ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'bld_feedrun_cancel_' . (int) $id );
			echo '<input type="hidden" name="action" value="bld_feedrun_cancel" /><input type="hidden" name="job" value="' . (int) $id . '" /><button type="submit" class="button">Cancel job #' . (int) $id . '</button></form>';
		}
		echo '</td></tr>';
	}
	echo '</tbody></table>';
}
