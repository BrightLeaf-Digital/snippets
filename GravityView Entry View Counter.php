<?php
/**
 * GravityView Entry View Counter
 *
 * @gravityview
 * @gravityforms
 *
 * GOAL:
 * Count how many times each entry's **Single Entry** page is opened in GravityView, show the
 * count on the entry ("Viewed 123 times"), and let a View sort entries by **most viewed**.
 *
 * Useful for directories, listings, job boards, knowledge bases and anything else where you want
 * to know which entries people actually look at.
 *
 * The count is stored as Gravity Forms entry meta, so it also appears as a **View Count** column in the
 * Gravity Forms entries list and in entry exports.
 *
 * REQUIREMENTS:
 * - GravityView.
 * - WordPress 6.2 or later.
 *
 * CONFIGURATION:
 * - `BLD_GV_ENTRY_VIEWS_FORM_IDS`: the form IDs whose entries are counted, for example `[ 12 ]`.
 *   Nothing is counted until you add at least one form.
 *
 * Installed through GravityOps Code Snippet Manager, this value is a settings field and survives
 * snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * # Count views
 * - Nothing to set up. Once a form is listed, every visit to one of its entries' Single Entry
 *   pages counts, in any View.
 *
 * # Show the count
 * - Edit the View and add a **Custom Content** field to the Single Entry layout (or the Multiple
 *   Entries layout, to show counts in the list).
 * - Put this in the field:
 *
 *     Viewed [bld_entry_views entry_id="{entry_id}"] times
 *
 * # Sort by most viewed
 * - In the View's **Filter & Sort** settings, choose **View Count** as the sort field and **DESC** as
 *   the direction.
 *
 * FILTERS:
 * Decide whether a visit counts (default: every visitor except search engines and other bots).
 * For example, to leave out your own team:
 *
 *     add_filter( 'bld_gv_entry_views_count_visit', function ( $count, $entry ) {
 *         return $count && ! current_user_can( 'gravityforms_edit_entries' );
 *     }, 10, 2 );
 *
 * NOTES:
 * - Views are counted by a small script after the page loads, so they are counted even when the
 *   page is served from a page cache. On cached pages the number shown can lag behind the real
 *   count until the cache is cleared.
 * - Each visitor counts once per entry per browser session; reloading the page does not add more.
 * - The count is a popularity indicator, not an audited statistic. Visitors without JavaScript
 *   are not counted, and someone determined to inflate a number can.
 * - Edit Entry pages and entries shown in a lightbox are not counted.
 * - Only active entries are counted. Trashed and spam entries are ignored.
 * - Entries that have never been viewed have no count stored yet, so they sort after entries with
 *   one or more views.
 */

// === BEGIN CONFIG ===
/**
 * Forms to count.
 *
 * @config array Form IDs whose entries are counted, for example [ 12 ]
 */
const BLD_GV_ENTRY_VIEWS_FORM_IDS = [];
// === END CONFIG ===

const BLD_GV_ENTRY_VIEWS_META = 'bld_entry_views';

/**
 * Whether entries of this form are counted.
 *
 * @param int|string $form_id Form ID.
 *
 * @return bool
 */
function bld_gv_entry_views_form_enabled( $form_id ) {
	return in_array( (int) $form_id, array_map( 'intval', BLD_GV_ENTRY_VIEWS_FORM_IDS ), true );
}

/**
 * Remembers entry IDs shown on this page, and returns them.
 *
 * @param int $entry_id Entry ID to add, or 0 to only read.
 *
 * @return int[]
 */
function bld_gv_entry_views_queue( $entry_id = 0 ) {
	static $queue = [];

	if ( $entry_id ) {
		$queue[ $entry_id ] = $entry_id;
	}

	return array_values( $queue );
}

// Register the count as entry meta, so it shows in the entries list and can be sorted on.
add_filter(
	'gform_entry_meta',
	function ( $entry_meta, $form_id ) {
		if ( ! is_array( $entry_meta ) || ! bld_gv_entry_views_form_enabled( $form_id ) ) {
			return $entry_meta;
		}

		$entry_meta[ BLD_GV_ENTRY_VIEWS_META ] = [
			'label'                      => 'View Count',
			'is_numeric'                 => true,
			'is_default_column'          => false,
			// Runs on new entries and on admin edits, so keep any existing count.
			'update_entry_meta_callback' => function ( $key, $entry ) {
				$entry_id = absint( rgar( $entry, 'id' ) );
				$current  = $entry_id ? gform_get_meta( $entry_id, $key ) : false;

				return (int) $current;
			},
		];

		return $entry_meta;
	},
	10,
	2
);

// Offer the count in the View's sort options.
add_filter(
	'gravityview/common/sortable_fields',
	function ( $fields, $form_id ) {
		if ( ! is_array( $fields ) || ! bld_gv_entry_views_form_enabled( $form_id ) ) {
			return $fields;
		}

		$fields[ BLD_GV_ENTRY_VIEWS_META ] = [
			'type'  => BLD_GV_ENTRY_VIEWS_META,
			'label' => 'View Count',
		];

		return $fields;
	},
	10,
	2
);

// When a Single Entry page renders, queue its entry to be counted from the browser.
add_action(
	'gravityview/template/before',
	function ( $context ) {
		if ( ! is_object( $context ) || empty( $context->entry ) || ! is_object( $context->entry ) || ! method_exists( $context->entry, 'as_entry' ) ) {
			return;
		}

		if ( function_exists( 'gravityview' ) && gravityview()->request->is_edit_entry() ) {
			return;
		}

		$entry = $context->entry->as_entry();
		if ( ! is_array( $entry ) || ! bld_gv_entry_views_form_enabled( rgar( $entry, 'form_id' ) ) ) {
			return;
		}

		bld_gv_entry_views_queue( absint( rgar( $entry, 'id' ) ) );

		if ( ! has_action( 'wp_footer', 'bld_gv_entry_views_footer' ) ) {
			add_action( 'wp_footer', 'bld_gv_entry_views_footer' );
		}
	}
);

/**
 * Prints the script that reports the page's entries as viewed.
 *
 * @return void
 */
function bld_gv_entry_views_footer() {
	$entry_ids = array_filter( bld_gv_entry_views_queue() );
	if ( ! $entry_ids ) {
		return;
	}

	$config = [
		'url'      => admin_url( 'admin-ajax.php' ),
		'entryIds' => $entry_ids,
	];
	?>
	<script>
		( () => {
			const config = <?= wp_json_encode( $config ); ?>;

			config.entryIds.forEach( ( entryId ) => {
				const key = `bld-gv-entry-viewed-${ entryId }`;
				try {
					if ( window.sessionStorage.getItem( key ) ) {
						return;
					}
					window.sessionStorage.setItem( key, '1' );
				} catch ( error ) {
					// Storage unavailable: count the visit anyway.
				}

				const body = new FormData();
				body.append( 'action', 'bld_gv_entry_view' );
				body.append( 'entry_id', String( entryId ) );
				navigator.sendBeacon( config.url, body );
			} );
		} )();
	</script>
	<?php
}

/**
 * Records one view of an entry. Public on purpose: there is no nonce, because cached pages would
 * serve an expired one. The request can only add one to the count of an active entry on a listed form.
 *
 * @return void
 */
function bld_gv_entry_views_record() {
	global $wpdb;

	$entry_id = isset( $_POST['entry_id'] ) ? absint( wp_unslash( $_POST['entry_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public counter on cacheable pages; see docblock.
	$entry    = $entry_id && class_exists( 'GFAPI' ) ? GFAPI::get_entry( $entry_id ) : null;

	if ( ! is_array( $entry ) || 'active' !== rgar( $entry, 'status' ) || ! bld_gv_entry_views_form_enabled( rgar( $entry, 'form_id' ) ) ) {
		wp_send_json_error( null, 400 );
	}

	$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	$count = '' !== $agent && ! preg_match( '/bot|crawl|spider|slurp|preview|facebookexternalhit|headless/i', $agent );

	if ( ! apply_filters( 'bld_gv_entry_views_count_visit', $count, $entry ) ) {
		wp_send_json_success();
	}

	// Add one in a single query, so simultaneous visits are not lost.
	$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic increment; GF has no API for it.
		$wpdb->prepare(
			'UPDATE %i SET meta_value = meta_value + 1 WHERE entry_id = %d AND meta_key = %s',
			GFFormsModel::get_entry_meta_table_name(),
			$entry_id,
			BLD_GV_ENTRY_VIEWS_META
		)
	);

	if ( ! $updated ) {
		gform_update_meta( $entry_id, BLD_GV_ENTRY_VIEWS_META, 1, $entry['form_id'] );
	}

	wp_send_json_success();
}

add_action( 'wp_ajax_bld_gv_entry_view', 'bld_gv_entry_views_record' );
add_action( 'wp_ajax_nopriv_bld_gv_entry_view', 'bld_gv_entry_views_record' );

add_shortcode(
	'bld_entry_views',
	function ( $atts ) {
		$atts = shortcode_atts(
			[
				'entry_id' => 0,
			],
			$atts,
			'bld_entry_views'
		);

		$entry_id = absint( $atts['entry_id'] );
		if ( ! $entry_id ) {
			return '';
		}

		return esc_html( number_format_i18n( (int) gform_get_meta( $entry_id, BLD_GV_ENTRY_VIEWS_META ) ) );
	}
);
