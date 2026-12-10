<?php
/**
 * Countdown and timing: what the promo countdown counts to, what happens
 * when it reaches zero, the "urgent" state near the end, and auto-hiding a
 * bar after a number of seconds.
 *
 * Everything time-dependent is decided in the browser (countdown.js and
 * frontend.js), not in PHP, because a page cache would freeze a PHP answer
 * into the HTML. PHP only hands over the configuration plus, for the daily
 * cut-off, a list of upcoming deadlines worked out in the site's timezone,
 * so daylight saving changes are handled by PHP's timezone database rather
 * than by the visitor's clock settings.
 *
 * Frontend events fired on the bar element (bubbling):
 * - `hld:countdownend`    detail { id }  the countdown reached zero.
 * - `hld:countdownurgent` detail { id }  the urgent window started.
 * - `hld:barhidden`       detail { id, reason } the bar hid itself
 *                         (reason 'countdown' or 'autohide').
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @return array<string,string> mode slug => label.
 */
function hrld_get_countdown_modes() {
	return array(
		'end_date' => __( 'The End date of the schedule', 'heralda' ),
		'daily'    => __( 'A cut-off time every day (e.g. "order within 2h to ship today")', 'heralda' ),
	);
}

/**
 * @return array<string,string> action slug => label.
 */
function hrld_get_countdown_end_actions() {
	return array(
		'expired' => __( 'Show "Offer expired" in place of the timer', 'heralda' ),
		'text'    => __( 'Replace the message with the text below', 'heralda' ),
		'hide'    => __( 'Hide the bar', 'heralda' ),
		'next'    => __( 'Start counting to the next cut-off (daily cut-off only)', 'heralda' ),
	);
}

/**
 * Weekday numbers as PHP's date( 'w' ) gives them, in Monday-first order.
 *
 * @return array<int,string> 0 (Sunday) .. 6 (Saturday) => short label.
 */
function hrld_get_weekday_labels() {
	global $wp_locale;

	$labels = array();
	foreach ( array( 1, 2, 3, 4, 5, 6, 0 ) as $day ) {
		$labels[ $day ] = $wp_locale ? $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $day ) ) : (string) $day;
	}
	return $labels;
}

/**
 * Stored countdown and timing settings of a bar, validated, with defaults.
 *
 * @param int $bar_id Bar post ID.
 * @return array{mode:string,daily_time:string,daily_days:int[],on_end:string,end_text:string,urgent_minutes:int,auto_hide:int}
 */
function hrld_get_timing_settings( $bar_id ) {
	$mode = hrld_validate_enum( get_post_meta( $bar_id, '_hrld_countdown_mode', true ), array_keys( hrld_get_countdown_modes() ), 'end_date' );

	$time = (string) get_post_meta( $bar_id, '_hrld_daily_time', true );
	if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ) {
		$time = '15:00';
	}

	$days = get_post_meta( $bar_id, '_hrld_daily_days', true );
	$days = is_array( $days ) ? array_values( array_intersect( array_map( 'intval', $days ), range( 0, 6 ) ) ) : array( 1, 2, 3, 4, 5 );

	$on_end = hrld_validate_enum( get_post_meta( $bar_id, '_hrld_countdown_on_end', true ), array_keys( hrld_get_countdown_end_actions() ), 'expired' );
	if ( 'next' === $on_end && 'daily' !== $mode ) {
		$on_end = 'expired';
	}

	return array(
		'mode'           => $mode,
		'daily_time'     => $time,
		'daily_days'     => $days,
		'on_end'         => $on_end,
		'end_text'       => (string) get_post_meta( $bar_id, '_hrld_countdown_end_text', true ),
		'urgent_minutes' => min( 1440, absint( get_post_meta( $bar_id, '_hrld_urgent_minutes', true ) ) ),
		'auto_hide'      => min( 3600, absint( get_post_meta( $bar_id, '_hrld_auto_hide', true ) ) ),
	);
}

/**
 * Upcoming daily deadlines, each with the start of its day, in milliseconds.
 *
 * A deadline whose time has already passed today is skipped. Enough are
 * returned to outlive a typical page cache; a page cached for longer than
 * that stops counting until the cache is refreshed.
 *
 * @param string $time  'HH:MM' in the site's timezone.
 * @param int[]  $days  Weekdays the cut-off applies on, 0 = Sunday.
 * @param int    $now   UTC timestamp.
 * @param int    $count How many deadlines to return.
 * @return array<int,int[]> List of array( day start ms, deadline ms ).
 */
function hrld_get_daily_deadlines( $time, $days, $now, $count = 30 ) {
	if ( empty( $days ) ) {
		return array();
	}

	list( $hour, $minute ) = array_map( 'intval', explode( ':', $time ) );

	$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( 0, 0 );
	$out   = array();

	for ( $i = 0; $i < 400 && count( $out ) < $count; $i++ ) {
		$day = $today->modify( '+' . $i . ' days' )->setTime( 0, 0 );
		if ( ! in_array( (int) $day->format( 'w' ), $days, true ) ) {
			continue;
		}
		$deadline = $day->setTime( $hour, $minute )->getTimestamp();
		if ( $deadline <= $now ) {
			continue;
		}
		$out[] = array( $day->getTimestamp() * 1000, $deadline * 1000 );
	}

	return $out;
}

/**
 * Countdown configuration for one bar, as countdown.js reads it.
 *
 * @param WP_Post $bar Bar.
 * @param int     $now UTC timestamp.
 * @return array|null Null when the bar has no countdown.
 */
function hrld_get_countdown_frontend_config( $bar, $now ) {
	if ( 'promo' !== get_post_meta( $bar->ID, '_hrld_type', true ) ) {
		return null;
	}

	$settings = hrld_get_timing_settings( $bar->ID );
	$config   = array(
		'mode'      => $settings['mode'],
		'onEnd'     => $settings['on_end'],
		'endText'   => 'text' === $settings['on_end'] ? wp_strip_all_tags( $settings['end_text'] ) : '',
		'urgentMs'  => $settings['urgent_minutes'] * 60000,
		'end'       => null,
		'deadlines' => array(),
	);

	if ( 'daily' === $settings['mode'] ) {
		$config['deadlines'] = hrld_get_daily_deadlines( $settings['daily_time'], $settings['daily_days'], $now );
	} else {
		$end    = get_post_meta( $bar->ID, '_hrld_schedule_end', true );
		$end_ts = $end ? hrld_site_time_to_timestamp( $end ) : false;
		if ( false !== $end_ts ) {
			$config['end'] = $end_ts * 1000;
		}
	}

	return $config;
}

function hrld_register_timing_meta_box() {
	add_meta_box(
		'hrld_bar_timing',
		__( 'Countdown and timing', 'heralda' ),
		'hrld_render_timing_meta_box',
		'hrld_bar',
		'normal',
		'high'
	);
}
add_action( 'add_meta_boxes', 'hrld_register_timing_meta_box', 12 );

/**
 * @param WP_Post $post Bar being edited.
 */
function hrld_render_timing_meta_box( $post ) {
	$settings = hrld_get_timing_settings( $post->ID );
	$tz_label = wp_timezone_string();
	?>
	<table class="form-table hld-meta-box">
		<tbody class="hld-countdown-rows">
			<tr>
				<th scope="row"><?php esc_html_e( 'Count down to', 'heralda' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Count down to', 'heralda' ); ?></legend>
						<?php foreach ( hrld_get_countdown_modes() as $slug => $label ) : ?>
							<label style="display:block;margin-bottom:.3em;">
								<input type="radio" name="_hrld_countdown_mode" value="<?php echo esc_attr( $slug ); ?>" <?php checked( $settings['mode'], $slug ); ?> />
								<?php echo esc_html( $label ); ?>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<p class="description"><?php esc_html_e( 'Used by the Promo bar type. Other types have no countdown.', 'heralda' ); ?></p>
				</td>
			</tr>
			<tr class="hld-daily-row">
				<th scope="row"><label for="hrld_daily_time"><?php esc_html_e( 'Daily cut-off', 'heralda' ); ?></label></th>
				<td>
					<input type="time" id="hrld_daily_time" name="_hrld_daily_time" value="<?php echo esc_attr( $settings['daily_time'] ); ?>" />
					<fieldset style="margin-top:.5em;">
						<legend class="screen-reader-text"><?php esc_html_e( 'Days the cut-off applies', 'heralda' ); ?></legend>
						<?php foreach ( hrld_get_weekday_labels() as $day => $label ) : ?>
							<label style="margin-right:.8em;white-space:nowrap;">
								<input type="checkbox" name="_hrld_daily_days[]" value="<?php echo esc_attr( (string) $day ); ?>" <?php checked( in_array( $day, $settings['daily_days'], true ) ); ?> />
								<?php echo esc_html( $label ); ?>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<p class="description">
						<?php
						printf(
							/* translators: %s: site timezone, e.g. "Europe/Kyiv" or "+02:00" */
							esc_html__( 'Site time (%s), the same for every visitor wherever they are. On unticked days, such as weekends, there is no cut-off: the bar does what you choose below until the next ticked day starts.', 'heralda' ),
							esc_html( $tz_label )
						);
						?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="hrld_countdown_on_end"><?php esc_html_e( 'When the countdown ends', 'heralda' ); ?></label></th>
				<td>
					<select id="hrld_countdown_on_end" name="_hrld_countdown_on_end">
						<?php foreach ( hrld_get_countdown_end_actions() as $slug => $label ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $settings['on_end'], $slug ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p style="margin-top:.5em;">
						<label for="hrld_countdown_end_text"><?php esc_html_e( 'Text after the countdown ends', 'heralda' ); ?></label><br />
						<input type="text" id="hrld_countdown_end_text" name="_hrld_countdown_end_text" value="<?php echo esc_attr( $settings['end_text'] ); ?>" class="large-text" placeholder="<?php esc_attr_e( 'Orders placed now ship on the next working day', 'heralda' ); ?>" />
					</p>
					<p class="description"><?php esc_html_e( 'Happens in the visitor\'s browser the moment the timer reaches zero, so it also works on cached pages. With a daily cut-off, the bar returns to the countdown when the next ticked day starts. The CTA button stays.', 'heralda' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="hrld_urgent_minutes"><?php esc_html_e( 'Urgent for the last', 'heralda' ); ?></label></th>
				<td>
					<input type="number" id="hrld_urgent_minutes" name="_hrld_urgent_minutes" value="<?php echo esc_attr( (string) $settings['urgent_minutes'] ); ?>" min="0" max="1440" class="small-text" />
					<?php esc_html_e( 'minutes', 'heralda' ); ?>
					<p class="description"><?php esc_html_e( 'The timer is highlighted for the final minutes, and screen readers hear once that time is running out. 0 turns it off.', 'heralda' ); ?></p>
				</td>
			</tr>
		</tbody>
		<tbody>
			<tr>
				<th scope="row"><label for="hrld_auto_hide"><?php esc_html_e( 'Hide automatically after', 'heralda' ); ?></label></th>
				<td>
					<input type="number" id="hrld_auto_hide" name="_hrld_auto_hide" value="<?php echo esc_attr( (string) $settings['auto_hide'] ); ?>" min="0" max="3600" class="small-text" />
					<?php esc_html_e( 'seconds', 'heralda' ); ?>
					<p class="description"><?php esc_html_e( 'Any bar type. The bar leaves after this many seconds on each page view; the time stops while the pointer or keyboard focus is on the bar. 0 keeps it on screen.', 'heralda' ); ?></p>
				</td>
			</tr>
		</tbody>
	</table>
	<?php
}

/**
 * Saves the countdown and timing settings. Runs on the same form submit as
 * the Bar Settings box, so it checks that box's nonce.
 *
 * @param int $post_id Post ID.
 */
function hrld_save_timing( $post_id ) {
	if ( ! isset( $_POST['hrld_bar_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['hrld_bar_nonce'] ) ), 'hrld_save_bar' ) ) {
		return;
	}
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	$mode = isset( $_POST['_hrld_countdown_mode'] ) ? sanitize_key( wp_unslash( $_POST['_hrld_countdown_mode'] ) ) : '';
	$mode = hrld_validate_enum( $mode, array_keys( hrld_get_countdown_modes() ), 'end_date' );
	update_post_meta( $post_id, '_hrld_countdown_mode', $mode );

	$time = isset( $_POST['_hrld_daily_time'] ) ? sanitize_text_field( wp_unslash( $_POST['_hrld_daily_time'] ) ) : '';
	update_post_meta( $post_id, '_hrld_daily_time', preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ? $time : '15:00' );

	$days = isset( $_POST['_hrld_daily_days'] ) ? array_map( 'intval', (array) wp_unslash( $_POST['_hrld_daily_days'] ) ) : array();
	update_post_meta( $post_id, '_hrld_daily_days', array_values( array_unique( array_intersect( $days, range( 0, 6 ) ) ) ) );

	$on_end = isset( $_POST['_hrld_countdown_on_end'] ) ? sanitize_key( wp_unslash( $_POST['_hrld_countdown_on_end'] ) ) : '';
	update_post_meta( $post_id, '_hrld_countdown_on_end', hrld_validate_enum( $on_end, array_keys( hrld_get_countdown_end_actions() ), 'expired' ) );

	$end_text = isset( $_POST['_hrld_countdown_end_text'] ) ? sanitize_text_field( wp_unslash( $_POST['_hrld_countdown_end_text'] ) ) : '';
	update_post_meta( $post_id, '_hrld_countdown_end_text', $end_text );

	$urgent = isset( $_POST['_hrld_urgent_minutes'] ) ? absint( $_POST['_hrld_urgent_minutes'] ) : 0;
	update_post_meta( $post_id, '_hrld_urgent_minutes', min( 1440, $urgent ) );

	$auto_hide = isset( $_POST['_hrld_auto_hide'] ) ? absint( $_POST['_hrld_auto_hide'] ) : 0;
	update_post_meta( $post_id, '_hrld_auto_hide', min( 3600, $auto_hide ) );
}
add_action( 'save_post_hrld_bar', 'hrld_save_timing' );
