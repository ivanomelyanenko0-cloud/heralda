<?php
/**
 * Dynamic tags in a bar's texts: {weekday}, {date}, {year}, {days_left} and
 * {site_name}.
 *
 * PHP puts the current value into the page inside a
 * `<span data-hld-tag="...">`, and frontend.js corrects it in the browser, so
 * a page cached yesterday doesn't show yesterday's date. The browser never
 * formats a date itself: PHP hands over the coming days already written out
 * in the site's language, date format and timezone, and the script only
 * picks today's entry.
 *
 * Tags are replaced in text only, never inside HTML attributes such as a
 * link's address.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Days written out for the browser. A page cached for longer than this keeps
 * the values it was rendered with until the cache is refreshed.
 */
const HRLD_TAG_HORIZON_DAYS = 45;

/**
 * @return array<string,string> tag name => what it shows.
 */
function hrld_get_dynamic_tags() {
	return array(
		'weekday'   => __( 'Day of the week', 'heralda' ),
		'date'      => __( 'Today\'s date, in the site\'s date format', 'heralda' ),
		'year'      => __( 'Current year', 'heralda' ),
		'days_left' => __( 'Days until the End date of the schedule, e.g. "3 days"', 'heralda' ),
		'site_name' => __( 'Site title', 'heralda' ),
	);
}

/**
 * @return string Regular expression matching one tag.
 */
function hrld_dynamic_tag_pattern() {
	return '/\{(' . implode( '|', array_keys( hrld_get_dynamic_tags() ) ) . ')\}/';
}

/**
 * @return string Site title as plain text.
 */
function hrld_get_plain_site_name() {
	return wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
}

/**
 * Whether any text of a bar uses a dynamic tag. Looks through all of the
 * bar's settings, so texts added by an extension count too.
 *
 * @param WP_Post $bar Bar.
 * @return bool
 */
function hrld_bar_uses_dynamic_tags( $bar ) {
	$haystack = $bar->post_content;
	foreach ( (array) get_post_meta( $bar->ID ) as $key => $values ) {
		if ( 0 === strpos( (string) $key, '_hrld_' ) ) {
			$haystack .= ' ' . implode( ' ', (array) $values );
		}
	}
	return 1 === preg_match( hrld_dynamic_tag_pattern(), $haystack );
}

/**
 * Whole days until the bar's End date, a started day counting as one: with
 * the end on Sunday night, Friday shows 3, Saturday 2 and Sunday 1.
 *
 * @param int $end UTC timestamp.
 * @param int $now UTC timestamp.
 * @return int
 */
function hrld_count_days_left( $end, $now ) {
	return max( 0, (int) ceil( ( $end - $now ) / DAY_IN_SECONDS ) );
}

/**
 * @param int $days Number of days.
 * @return string
 */
function hrld_format_days_left( $days ) {
	/* translators: %s: number of days, shown by the {days_left} tag, e.g. "3 days" */
	return sprintf( _n( '%s day', '%s days', $days, 'heralda' ), number_format_i18n( $days ) );
}

/**
 * {days_left} for the browser: the end moment, and every value the tag can
 * take over the coming days, already in the right plural form.
 *
 * @param int $bar_id Bar post ID.
 * @param int $now    UTC timestamp.
 * @return array|null Null when the bar has no End date.
 */
function hrld_get_days_left_config( $bar_id, $now ) {
	$end    = get_post_meta( $bar_id, '_hrld_schedule_end', true );
	$end_ts = $end ? hrld_site_time_to_timestamp( $end ) : false;
	if ( false === $end_ts ) {
		return null;
	}

	$left   = hrld_count_days_left( $end_ts, $now );
	$labels = array();
	for ( $days = max( 0, $left - HRLD_TAG_HORIZON_DAYS ); $days <= $left; $days++ ) {
		$labels[ 'd' . $days ] = hrld_format_days_left( $days );
	}

	return array(
		'end'    => $end_ts * 1000,
		'labels' => $labels,
	);
}

/**
 * The coming days as the browser reads them.
 *
 * @param int $now UTC timestamp.
 * @return array[] List of array( day start in ms, {date}, {weekday}, {year} ).
 */
function hrld_get_tag_days( $now ) {
	$today  = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( 0, 0 );
	$format = (string) get_option( 'date_format' );
	$format = '' !== $format ? $format : 'F j, Y';
	$days   = array();

	for ( $i = 0; $i < HRLD_TAG_HORIZON_DAYS; $i++ ) {
		$start  = $today->modify( '+' . $i . ' days' )->setTime( 0, 0 )->getTimestamp();
		$days[] = array( $start * 1000, wp_date( $format, $start ), wp_date( 'l', $start ), wp_date( 'Y', $start ) );
	}

	return $days;
}

/**
 * Current value of one tag.
 *
 * @param string $tag    Tag name.
 * @param int    $bar_id Bar post ID.
 * @param int    $now    UTC timestamp.
 * @return string Plain text. {days_left} is empty without an End date.
 */
function hrld_get_dynamic_tag_value( $tag, $bar_id, $now ) {
	switch ( $tag ) {
		case 'weekday':
			return wp_date( 'l', $now );
		case 'date':
			$format = (string) get_option( 'date_format' );
			return wp_date( '' !== $format ? $format : 'F j, Y', $now );
		case 'year':
			return wp_date( 'Y', $now );
		case 'site_name':
			return hrld_get_plain_site_name();
		case 'days_left':
			$end    = get_post_meta( $bar_id, '_hrld_schedule_end', true );
			$end_ts = $end ? hrld_site_time_to_timestamp( $end ) : false;
			return false === $end_ts ? '' : hrld_format_days_left( hrld_count_days_left( $end_ts, $now ) );
	}
	return '';
}

/**
 * Replaces the tags in the text parts of a bar's HTML.
 *
 * @param string  $html Bar body.
 * @param WP_Post $bar  Bar.
 * @return string
 */
function hrld_apply_dynamic_tags( $html, $bar ) {
	if ( ! preg_match( hrld_dynamic_tag_pattern(), $html ) ) {
		return $html;
	}

	$now   = time();
	$parts = wp_html_split( $html );

	foreach ( $parts as $i => $part ) {
		if ( '' === $part || '<' === $part[0] ) {
			continue;
		}
		$parts[ $i ] = preg_replace_callback(
			hrld_dynamic_tag_pattern(),
			function ( $match ) use ( $bar, $now ) {
				$value = esc_html( hrld_get_dynamic_tag_value( $match[1], $bar->ID, $now ) );
				if ( 'site_name' === $match[1] ) {
					return $value;
				}
				return '<span data-hld-tag="' . esc_attr( $match[1] ) . '">' . $value . '</span>';
			},
			$part
		);
	}

	return implode( '', $parts );
}

/**
 * Click-to-insert list of tags above the editor.
 *
 * @param WP_Post $post
 */
function hrld_render_dynamic_tag_picker( $post ) {
	if ( 'hrld_bar' !== $post->post_type ) {
		return;
	}
	?>
	<div class="hld-dynamic-tags" id="hrld_dynamic_tags">
		<p class="hld-content-templates__label"><?php esc_html_e( 'Insert a dynamic tag:', 'heralda' ); ?></p>
		<div class="hld-content-templates__buttons">
			<?php foreach ( hrld_get_dynamic_tags() as $tag => $label ) : ?>
				<button type="button" class="button button-small hld-dynamic-tag-btn" data-hld-insert-tag="{<?php echo esc_attr( $tag ); ?>}" title="<?php echo esc_attr( $label ); ?>" aria-label="<?php echo esc_attr( '{' . $tag . '} ' . $label ); ?>"><code>{<?php echo esc_html( $tag ); ?>}</code></button>
			<?php endforeach; ?>
		</div>
		<p class="description"><?php esc_html_e( 'Works in the main text, rotating messages, the CTA button and the text after a countdown ends. Goes into the field you were last typing in. Visitors always see the current value, also on cached pages.', 'heralda' ); ?></p>
		<p class="hld-dynamic-tags__warning" id="hrld_days_left_warning" role="status" hidden><?php esc_html_e( '{days_left} needs an End date. Set one under Schedule, otherwise the tag shows nothing.', 'heralda' ); ?></p>
	</div>
	<?php
}
add_action( 'edit_form_after_title', 'hrld_render_dynamic_tag_picker', 11 );

/**
 * Values the editor's live preview shows in place of the tags.
 *
 * @param int $bar_id Bar being edited.
 * @return array<string,string>
 */
function hrld_get_dynamic_tag_preview_values( $bar_id ) {
	$now    = time();
	$values = array();
	foreach ( array_keys( hrld_get_dynamic_tags() ) as $tag ) {
		$values[ $tag ] = hrld_get_dynamic_tag_value( $tag, $bar_id, $now );
	}
	if ( '' === $values['days_left'] ) {
		$values['days_left'] = hrld_format_days_left( 3 );
	}
	return $values;
}
