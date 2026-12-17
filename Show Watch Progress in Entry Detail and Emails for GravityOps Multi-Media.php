<?php
/**
 * Show Watch Progress in Entry Detail and Emails for GravityOps Multi-Media
 *
 * @gravityforms
 * @gravityops
 * @install GravityOps Code Snippet Manager
 *
 * GOAL:
 * Show how much of a GravityOps Multi-Media video each person watched, as "2:05 of 3:00 watched
 * (69%)", instead of a bare number of seconds, in entry detail, the entries list, notifications
 * and {all_fields}.
 *
 * REQUIREMENTS:
 * - Gravity Forms 2.9 or later.
 * - GravityOps Multi-Media (the Video field).
 *
 * CONFIGURATION:
 * - `BLD_GO_MMWATCH_POSTER`: true shows the video's poster image next to the progress, when its
 *   Media Library video has a featured image.
 * - `BLD_GO_MMWATCH_LINK_VIDEO`: true adds a link to the video file in emails. Off by default, so a
 *   private video's address is not sent around.
 *
 * Installed through GravityOps Code Snippet Manager, these values are settings fields and
 * survive snippet updates. Anywhere else, edit the config block below.
 *
 * USAGE:
 * - Nothing to set up: every Video field shows its progress.
 * - In merge tags, add a modifier for plain numbers: {Video:3:seconds} (seconds watched),
 *   {Video:3:percent} (percent watched), {Video:3:duration} (video length in seconds).
 *
 * FEATURES:
 * - Uses the video length recorded on the entry when it was sent, so changing the video later
 *   does not change old entries.
 * - Entry detail shows a progress bar; emails get text and the poster image, never a player.
 *
 * NOTES:
 * - The seconds watched are the furthest point Multi-Media verified, not total viewing time.
 */

// === BEGIN CONFIG ===
/**
 * Show the poster image.
 *
 * @config bool Show the video's poster image next to the progress
 */
const BLD_GO_MMWATCH_POSTER = true;

/**
 * Link the video in emails.
 *
 * @config bool Add a link to the video file in emails
 */
const BLD_GO_MMWATCH_LINK_VIDEO = false;
// === END CONFIG ===

add_action(
	'init',
	static function () {
		if ( ! class_exists( 'GFForms' ) ) {
			return;
		}
		add_filter( 'gform_entry_field_value', 'bld_go_mmwatch_entry_detail', 10, 4 );
		add_filter( 'gform_entries_field_value', 'bld_go_mmwatch_entries_list', 10, 4 );
		add_filter( 'gform_pre_replace_merge_tags', 'bld_go_mmwatch_remember_entry', 1, 3 );
		add_filter( 'gform_merge_tag_filter', 'bld_go_mmwatch_merge_tag', 10, 6 );
	}
);

/** Whether a field is a Multi-Media video field. */
function bld_go_mmwatch_is_video( $field ) {
	return is_object( $field ) && 'video' === $field->type;
}

/** Seconds as m:ss or h:mm:ss. */
function bld_go_mmwatch_clock( $seconds ) {
	$s = (int) round( max( 0, (float) $seconds ) );
	return $s >= 3600 ? sprintf( '%d:%02d:%02d', intdiv( $s, 3600 ), intdiv( $s % 3600, 60 ), $s % 60 ) : sprintf( '%d:%02d', intdiv( $s, 60 ), $s % 60 );
}

/**
 * Watched seconds, length and percent for an entry's video field.
 *
 * @return array{watched: float|null, length: float, percent: int|null}
 */
function bld_go_mmwatch_numbers( $field, $raw, $entry = null ) {
	$watched = is_numeric( $raw ) ? max( 0.0, (float) $raw ) : null;
	$length  = 0.0;
	if ( is_array( $entry ) && ! empty( $entry['id'] ) ) {
		$length = (float) gform_get_meta( (int) $entry['id'], 'gomm_video_duration_' . $field->id );
	}
	if ( $length <= 0 ) {
		$length = (float) $field->video_duration;
	}
	$percent = ( null !== $watched && $length > 0 ) ? (int) min( 100, round( $watched / $length * 100 ) ) : null;
	return [ 'watched' => $watched, 'length' => $length, 'percent' => $percent ];
}

/** "2:05 of 3:00 watched (69%)". */
function bld_go_mmwatch_text( $n ) {
	if ( null === $n['watched'] ) {
		return 'Not watched';
	}
	if ( $n['length'] <= 0 ) {
		return bld_go_mmwatch_clock( $n['watched'] ) . ' watched';
	}
	return bld_go_mmwatch_clock( min( $n['watched'], $n['length'] ) ) . ' of ' . bld_go_mmwatch_clock( $n['length'] ) . ' watched (' . $n['percent'] . '%)';
}

/** The poster image URL, or ''. */
function bld_go_mmwatch_poster( $field ) {
	$attachment = absint( $field->video_attachment_id );
	$thumb      = $attachment ? (int) get_post_thumbnail_id( $attachment ) : 0;
	if ( ! BLD_GO_MMWATCH_POSTER || ! $thumb ) {
		return '';
	}
	return (string) ( wp_get_attachment_image_url( $thumb, 'medium' ) ?: wp_get_attachment_url( $thumb ) );
}

/**
 * Entry detail: poster, text and a progress bar.
 *
 * @param mixed $value Display value.
 * @param mixed $field Field.
 * @param mixed $entry Entry.
 * @param mixed $form  Form.
 * @return mixed
 */
function bld_go_mmwatch_entry_detail( $value, $field, $entry, $form ) {
	if ( ! bld_go_mmwatch_is_video( $field ) || ! is_array( $entry ) ) {
		return $value;
	}
	$n      = bld_go_mmwatch_numbers( $field, rgar( $entry, (string) $field->id ), $entry );
	$poster = bld_go_mmwatch_poster( $field );
	$html   = '';
	if ( $poster ) {
		$img   = '<img src="' . esc_url( $poster ) . '" alt="" style="max-width:160px;height:auto;display:block;margin-bottom:6px;" />';
		$html .= $field->video_url ? '<a href="' . esc_url( (string) $field->video_url ) . '" target="_blank" rel="noopener noreferrer">' . $img . '</a>' : $img;
	}
	$html .= '<span>' . esc_html( bld_go_mmwatch_text( $n ) ) . '</span>';
	if ( null !== $n['percent'] ) {
		$html .= '<br /><progress max="100" value="' . (int) $n['percent'] . '" aria-label="Watched">' . (int) $n['percent'] . '%</progress>';
	}
	return $html;
}

/**
 * Entries list: the text.
 *
 * @param mixed $value    Value.
 * @param mixed $form_id  Form ID.
 * @param mixed $field_id Field ID.
 * @param mixed $entry    Entry.
 * @return mixed
 */
function bld_go_mmwatch_entries_list( $value, $form_id, $field_id, $entry ) {
	$field = GFAPI::get_field( absint( $form_id ), absint( $field_id ) );
	if ( ! bld_go_mmwatch_is_video( $field ) || ! is_array( $entry ) ) {
		return $value;
	}
	return esc_html( bld_go_mmwatch_text( bld_go_mmwatch_numbers( $field, rgar( $entry, (string) $field->id ), $entry ) ) );
}

/** Keeps the entry whose merge tags are being replaced, so its recorded length can be used. */
function bld_go_mmwatch_remember_entry( $text, $form, $entry ) {
	$GLOBALS['bld_go_mmwatch_entry'] = is_array( $entry ) ? $entry : null;
	return $text;
}

/**
 * Field merge tags and {all_fields}.
 *
 * @param mixed $value     Value.
 * @param mixed $merge_tag Merge tag (field ID or all_fields).
 * @param mixed $modifier  Modifier.
 * @param mixed $field     Field.
 * @param mixed $raw_value Raw value.
 * @param mixed $format    html or text.
 * @return mixed
 */
function bld_go_mmwatch_merge_tag( $value, $merge_tag, $modifier, $field, $raw_value, $format = 'html' ) {
	if ( ! bld_go_mmwatch_is_video( $field ) ) {
		return $value;
	}
	$entry = $GLOBALS['bld_go_mmwatch_entry'] ?? null;
	$entry = ( is_array( $entry ) && (int) rgar( $entry, 'form_id' ) === (int) $field->formId ) ? $entry : null;
	$n     = bld_go_mmwatch_numbers( $field, $raw_value, $entry );
	switch ( (string) $modifier ) {
		case 'seconds':
			return null === $n['watched'] ? '' : (string) round( $n['watched'], 1 );
		case 'percent':
			return null === $n['percent'] ? '' : (string) $n['percent'];
		case 'duration':
			return $n['length'] > 0 ? (string) round( $n['length'], 1 ) : '';
	}
	$text = bld_go_mmwatch_text( $n );
	if ( 'html' !== $format ) {
		return $text . ( BLD_GO_MMWATCH_LINK_VIDEO && $field->video_url ? ' ' . esc_url_raw( (string) $field->video_url ) : '' );
	}
	$poster = bld_go_mmwatch_poster( $field );
	$html   = $poster ? '<img src="' . esc_url( $poster ) . '" alt="" width="160" style="max-width:160px;height:auto;display:block;margin-bottom:6px;" />' : '';
	$html  .= esc_html( $text );
	if ( BLD_GO_MMWATCH_LINK_VIDEO && $field->video_url ) {
		$html .= ' <a href="' . esc_url( (string) $field->video_url ) . '">Watch the video</a>';
	}
	return $html;
}
