<?php
/**
 * Import and export of bars as a JSON file, for backups and for moving bars
 * between a staging site, the live site and other sites.
 *
 * Only settings listed by hrld_get_portable_meta() travel, each with its own
 * sanitizer, and the same list is applied again on import: a file is treated
 * as untrusted input, and counters or other site-specific data stay behind.
 *
 * Page IDs differ between sites, so target pages are exported with their
 * address (path) and matched by it on import. A bar with a page that can't be
 * found is always imported as a draft: an empty page list means "all pages",
 * and such a bar must not go live site-wide by accident.
 *
 * Extension points:
 * - `hrld_portable_meta`  (array $portable) => array   meta key => sanitizer callback.
 * - `hrld_export_bar`     (array $entry, WP_Post $bar) => array   one exported bar.
 * - `hrld_bars_imported`  fires with a list of array( 'id', 'source_id', 'entry' ),
 *                         once every bar of the file exists.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HRLD_EXPORT_FORMAT = 1;
const HRLD_IMPORT_MAX    = 500;

/**
 * @param string[] $options Allowed values.
 * @param string   $default Fallback.
 * @return callable
 */
function hrld_enum_sanitizer( $options, $default ) {
	return function ( $value ) use ( $options, $default ) {
		return hrld_validate_enum( is_scalar( $value ) ? (string) $value : '', $options, $default );
	};
}

/**
 * @param int $min
 * @param int $max
 * @return callable
 */
function hrld_int_sanitizer( $min, $max ) {
	return function ( $value ) use ( $min, $max ) {
		return min( $max, max( $min, is_scalar( $value ) ? (int) $value : $min ) );
	};
}

/**
 * @param mixed $value
 * @return string
 */
function hrld_sanitize_portable_text( $value ) {
	return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
}

/**
 * @param mixed $value
 * @return string '1' or ''.
 */
function hrld_sanitize_portable_flag( $value ) {
	return $value ? '1' : '';
}

/**
 * @param mixed $value
 * @return string Date and time as the schedule fields store it, or ''.
 */
function hrld_sanitize_portable_datetime( $value ) {
	return is_string( $value ) && preg_match( '/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?)?$/', $value ) && false !== hrld_site_time_to_timestamp( $value ) ? $value : '';
}

/**
 * @param mixed $value
 * @return array[]
 */
function hrld_sanitize_portable_messages( $value ) {
	$clean = array();
	foreach ( is_array( $value ) ? $value : array() as $message ) {
		if ( is_array( $message ) ) {
			$item = hrld_sanitize_message( $message );
			if ( $item ) {
				$clean[] = $item;
			}
		}
	}
	return $clean;
}

/**
 * Every setting that travels with a bar.
 *
 * Target pages are not listed: they are exported as page addresses, see
 * hrld_export_page_refs().
 *
 * @return array<string,callable> meta key => sanitizer.
 */
function hrld_get_portable_meta() {
	$color = function ( $fallback ) {
		return function ( $value ) use ( $fallback ) {
			$color = is_string( $value ) ? sanitize_hex_color( $value ) : '';
			return $color ? $color : $fallback;
		};
	};

	$portable = array(
		'_hrld_type'               => hrld_enum_sanitizer( array_keys( hrld_get_bar_types() ), 'announcement' ),
		'_hrld_position'           => hrld_enum_sanitizer( array( 'top', 'bottom' ), 'top' ),
		'_hrld_sticky'             => 'hrld_sanitize_portable_flag',
		'_hrld_bg_color'           => $color( '#1e1e1e' ),
		'_hrld_text_color'         => $color( '#ffffff' ),
		'_hrld_dismissible'        => 'hrld_sanitize_portable_flag',
		'_hrld_dismiss_days'       => hrld_int_sanitizer( 0, 3650 ),
		'_hrld_schedule_start'     => 'hrld_sanitize_portable_datetime',
		'_hrld_schedule_end'       => 'hrld_sanitize_portable_datetime',
		'_hrld_cta_text'           => 'hrld_sanitize_portable_text',
		'_hrld_cta_url'            => function ( $value ) {
			return is_string( $value ) ? esc_url_raw( $value ) : '';
		},
		'_hrld_color_preset'       => hrld_enum_sanitizer( array_keys( hrld_get_color_presets() ), '' ),
		'_hrld_icon'               => hrld_enum_sanitizer( array_keys( hrld_get_bar_icons() ), '' ),
		'_hrld_bar_style'          => hrld_enum_sanitizer( array_keys( hrld_get_bar_style_options() ), 'full' ),
		'_hrld_cta_style'          => hrld_enum_sanitizer( array_keys( hrld_get_cta_style_options() ), 'outline' ),
		'_hrld_animation'          => hrld_enum_sanitizer( array_keys( hrld_get_animation_options() ), 'none' ),
		'_hrld_align'              => hrld_enum_sanitizer( array_keys( hrld_get_align_options() ), 'center' ),
		'_hrld_cta_position'       => hrld_enum_sanitizer( array_keys( hrld_get_cta_position_options() ), 'inline' ),
		'_hrld_font'               => hrld_enum_sanitizer( array_keys( hrld_get_font_options() ), '' ),
		'_hrld_text_style'         => hrld_enum_sanitizer( array_keys( hrld_get_text_style_options() ), 'normal' ),
		'_hrld_border'             => hrld_enum_sanitizer( array_keys( hrld_get_border_options() ), 'none' ),
		'_hrld_icon_animation'     => hrld_enum_sanitizer( array_keys( hrld_get_icon_animation_options() ), 'none' ),
		'_hrld_messages'           => 'hrld_sanitize_portable_messages',
		'_hrld_rotation_effect'    => hrld_enum_sanitizer( array_keys( hrld_get_rotation_effects() ), 'fade' ),
		'_hrld_rotation_interval'  => hrld_int_sanitizer( 2, 60 ),
		'_hrld_countdown_mode'     => hrld_enum_sanitizer( array_keys( hrld_get_countdown_modes() ), 'end_date' ),
		'_hrld_daily_time'         => function ( $value ) {
			return is_string( $value ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value ) ? $value : '15:00';
		},
		'_hrld_daily_days'         => function ( $value ) {
			return is_array( $value ) ? array_values( array_unique( array_intersect( array_map( 'intval', array_filter( $value, 'is_scalar' ) ), range( 0, 6 ) ) ) ) : array();
		},
		'_hrld_countdown_on_end'   => hrld_enum_sanitizer( array_keys( hrld_get_countdown_end_actions() ), 'expired' ),
		'_hrld_countdown_end_text' => 'hrld_sanitize_portable_text',
		'_hrld_urgent_minutes'     => hrld_int_sanitizer( 0, 1440 ),
		'_hrld_auto_hide'          => hrld_int_sanitizer( 0, 3600 ),
	);

	foreach ( hrld_get_extra_meta_box_fields() as $field ) {
		if ( ! empty( $field['meta_key'] ) && 0 === strpos( $field['meta_key'], '_hrld_' ) ) {
			$portable[ $field['meta_key'] ] = function ( $value ) use ( $field ) {
				return hrld_sanitize_extra_field_value( $field, $value );
			};
		}
	}

	return apply_filters( 'hrld_portable_meta', $portable );
}

/**
 * Pages as another site can recognise them.
 *
 * @param int[] $ids Page IDs.
 * @return array[] Each array( 'path', 'title' ). Deleted pages are left out.
 */
function hrld_export_page_refs( $ids ) {
	$refs = array();
	foreach ( array_filter( array_map( 'absint', (array) $ids ) ) as $id ) {
		$page = get_post( $id );
		if ( $page && 'trash' !== $page->post_status ) {
			$refs[] = array(
				'type'  => $page->post_type,
				'path'  => get_page_uri( $page ),
				'title' => $page->post_title,
			);
		}
	}
	return $refs;
}

/**
 * Finds exported pages on this site by their address.
 *
 * @param mixed $refs From hrld_export_page_refs().
 * @return array{ids:int[],missing:string[]} Found IDs and titles of the rest.
 */
function hrld_resolve_page_refs( $refs ) {
	$out = array(
		'ids'     => array(),
		'missing' => array(),
	);
	foreach ( is_array( $refs ) ? $refs : array() as $ref ) {
		if ( ! is_array( $ref ) ) {
			continue;
		}
		$path = isset( $ref['path'] ) && is_string( $ref['path'] ) ? $ref['path'] : '';
		$type = isset( $ref['type'] ) && is_string( $ref['type'] ) && post_type_exists( $ref['type'] ) ? $ref['type'] : 'page';
		$page = '' !== $path ? get_page_by_path( $path, OBJECT, $type ) : null;
		if ( $page ) {
			$out['ids'][] = (int) $page->ID;
		} else {
			$title            = isset( $ref['title'] ) ? hrld_sanitize_portable_text( $ref['title'] ) : '';
			$out['missing'][] = '' !== $title ? $title : sanitize_text_field( $path );
		}
	}
	return $out;
}

/**
 * One bar as it goes into the file.
 *
 * @param WP_Post $bar Bar.
 * @return array
 */
function hrld_export_bar( $bar ) {
	$meta = array();
	foreach ( array_keys( hrld_get_portable_meta() ) as $key ) {
		if ( metadata_exists( 'post', $bar->ID, $key ) ) {
			$meta[ $key ] = get_post_meta( $bar->ID, $key, true );
		}
	}

	$targets = get_post_meta( $bar->ID, '_hrld_target_pages', true );
	$is_all  = empty( $targets ) || 'all' === $targets;

	return apply_filters(
		'hrld_export_bar',
		array(
			'id'      => $bar->ID,
			'title'   => $bar->post_title,
			'content' => $bar->post_content,
			'status'  => $bar->post_status,
			'date'    => $bar->post_date,
			'meta'    => $meta,
			'pages'   => $is_all ? 'all' : hrld_export_page_refs( $targets ),
		),
		$bar
	);
}

/**
 * The whole export file.
 *
 * @param int[] $ids Bars to export; empty for all.
 * @return array
 */
function hrld_build_export( $ids = array() ) {
	$args = array(
		'post_type'      => 'hrld_bar',
		'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
		'posts_per_page' => -1,
		'orderby'        => 'date',
		'order'          => 'ASC',
		'no_found_rows'  => true,
	);
	if ( $ids ) {
		$args['post__in'] = array_map( 'absint', $ids );
	}

	return array(
		'plugin'   => 'heralda',
		'format'   => HRLD_EXPORT_FORMAT,
		'version'  => HRLD_VERSION,
		'site'     => home_url(),
		'exported' => gmdate( 'c' ),
		'bars'     => array_map( 'hrld_export_bar', get_posts( $args ) ),
	);
}

/**
 * Sends the export file and ends the request.
 *
 * @param int[] $ids Bars to export; empty for all.
 */
function hrld_send_export( $ids = array() ) {
	$json = wp_json_encode( hrld_build_export( $ids ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$host = sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

	nocache_headers();
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Disposition: attachment; filename="heralda-bars-' . $host . '-' . wp_date( 'Y-m-d' ) . '.json"' );
	echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a JSON download, not HTML.
	exit;
}

function hrld_handle_export() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to export bars.', 'heralda' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'hrld_export' );
	$bar = isset( $_GET['bar'] ) ? absint( $_GET['bar'] ) : 0;
	hrld_send_export( $bar ? array( $bar ) : array() );
}
add_action( 'admin_post_hrld_export', 'hrld_handle_export' );

/**
 * @param int $bar_id One bar, or 0 for all.
 * @return string
 */
function hrld_get_export_url( $bar_id = 0 ) {
	$args = array( 'action' => 'hrld_export' );
	if ( $bar_id ) {
		$args['bar'] = $bar_id;
	}
	return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'hrld_export' );
}

/**
 * "Export" under each bar in the list, and for selected bars.
 *
 * @param array   $actions Row actions.
 * @param WP_Post $post    Row's post.
 * @return array
 */
function hrld_add_export_row_action( $actions, $post ) {
	if ( 'hrld_bar' === $post->post_type && 'trash' !== $post->post_status && current_user_can( 'manage_options' ) ) {
		$actions['hrld_export'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( hrld_get_export_url( $post->ID ) ),
			esc_html__( 'Export', 'heralda' )
		);
	}
	return $actions;
}
add_filter( 'post_row_actions', 'hrld_add_export_row_action', 10, 2 );

function hrld_add_export_bulk_action( $actions ) {
	if ( current_user_can( 'manage_options' ) ) {
		$actions['hrld_export'] = __( 'Export', 'heralda' );
	}
	return $actions;
}
add_filter( 'bulk_actions-edit-hrld_bar', 'hrld_add_export_bulk_action' );

/**
 * WordPress has checked the list's nonce before this runs.
 *
 * @param string $redirect Where to go afterwards.
 * @param string $action   Chosen action.
 * @param int[]  $ids      Selected bars.
 * @return string
 */
function hrld_handle_export_bulk_action( $redirect, $action, $ids ) {
	if ( 'hrld_export' === $action && $ids && current_user_can( 'manage_options' ) ) {
		hrld_send_export( $ids );
	}
	return $redirect;
}
add_filter( 'handle_bulk_actions-edit-hrld_bar', 'hrld_handle_export_bulk_action', 10, 3 );

/**
 * Points every link to the old site at this one, in all texts of a value.
 *
 * @param mixed  $value String or nested array.
 * @param string $from  Old site address.
 * @param string $to    New site address.
 * @return mixed
 */
function hrld_replace_site_url( $value, $from, $to ) {
	if ( is_array( $value ) ) {
		foreach ( $value as $key => $item ) {
			$value[ $key ] = hrld_replace_site_url( $item, $from, $to );
		}
		return $value;
	}
	if ( ! is_string( $value ) ) {
		return $value;
	}
	// Not followed by more of a host name or a port: example.com must not
	// match example.com.ua or example.com:8080.
	$pattern = '~https?://' . preg_quote( preg_replace( '~^https?://~i', '', $from ), '~' ) . '(?![\w-]|\.\w|:\d)~i';
	$result  = preg_replace_callback(
		$pattern,
		function () use ( $to ) {
			return $to;
		},
		$value
	);
	return null === $result ? $value : $result;
}

/**
 * Creates bars from a decoded export file. Never changes existing bars.
 *
 * @param mixed $data File contents.
 * @param array $args 'as_draft' (bool) and 'replace_urls' (bool).
 * @return array|WP_Error List of array( 'id', 'title', 'status', 'notes' => string[] ).
 */
function hrld_import_bars( $data, $args ) {
	if ( ! is_array( $data ) || ! isset( $data['plugin'], $data['bars'] ) || 'heralda' !== $data['plugin'] || ! is_array( $data['bars'] ) ) {
		return new WP_Error( 'hrld_not_export', __( 'This is not a Heralda export file.', 'heralda' ) );
	}
	if ( ! isset( $data['format'] ) || (int) $data['format'] > HRLD_EXPORT_FORMAT ) {
		return new WP_Error( 'hrld_newer_format', __( 'This file was made by a newer version of Heralda. Update Heralda on this site and try again.', 'heralda' ) );
	}
	if ( empty( $data['bars'] ) ) {
		return new WP_Error( 'hrld_empty', __( 'The file contains no bars.', 'heralda' ) );
	}
	if ( count( $data['bars'] ) > HRLD_IMPORT_MAX ) {
		/* translators: %s: number of bars */
		return new WP_Error( 'hrld_too_many', sprintf( __( 'The file contains more than %s bars. Export them in smaller groups.', 'heralda' ), number_format_i18n( HRLD_IMPORT_MAX ) ) );
	}

	$from     = isset( $data['site'] ) && is_string( $data['site'] ) ? untrailingslashit( esc_url_raw( $data['site'] ) ) : '';
	$to       = untrailingslashit( home_url() );
	$portable = hrld_get_portable_meta();
	$results  = array();
	$imported = array();

	foreach ( $data['bars'] as $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		if ( ! empty( $args['replace_urls'] ) && '' !== $from && $from !== $to ) {
			$entry = hrld_replace_site_url( $entry, $from, $to );
		}

		$notes  = array();
		$meta   = isset( $entry['meta'] ) && is_array( $entry['meta'] ) ? $entry['meta'] : array();
		$status = isset( $entry['status'] ) && in_array( $entry['status'], array( 'publish', 'future', 'pending', 'private' ), true ) ? $entry['status'] : 'draft';
		if ( ! empty( $args['as_draft'] ) ) {
			$status = 'draft';
		}

		$pages = array(
			'ids'     => array(),
			'missing' => array(),
		);
		$all   = ! isset( $entry['pages'] ) || 'all' === $entry['pages'];
		if ( ! $all ) {
			$pages = hrld_resolve_page_refs( $entry['pages'] );
			if ( $pages['missing'] || ! $pages['ids'] ) {
				$status = 'draft';
				$notes[] = $pages['missing']
					/* translators: %s: comma-separated page titles */
					? sprintf( __( 'Kept as a draft: these target pages were not found on this site: %s. Check Target Pages before publishing.', 'heralda' ), implode( ', ', $pages['missing'] ) )
					: __( 'Kept as a draft: its target pages were not found on this site. Check Target Pages before publishing.', 'heralda' );
			}
		}

		if ( isset( $meta['_hrld_type'] ) && is_string( $meta['_hrld_type'] ) && ! array_key_exists( $meta['_hrld_type'], hrld_get_bar_types() ) ) {
			$status  = 'draft';
			$notes[] = __( 'Kept as a draft: its bar type is not available on this site, so it became an Announcement.', 'heralda' );
		}

		$postarr = array(
			'post_type'    => 'hrld_bar',
			'post_status'  => $status,
			'post_title'   => isset( $entry['title'] ) ? hrld_sanitize_portable_text( $entry['title'] ) : '',
			'post_content' => isset( $entry['content'] ) && is_string( $entry['content'] ) ? wp_kses_post( $entry['content'] ) : '',
		);
		// The date decides which bar shows when several match.
		if ( 'draft' !== $status && isset( $entry['date'] ) && is_string( $entry['date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $entry['date'] ) && strtotime( $entry['date'] ) ) {
			$postarr['post_date'] = $entry['date'];
		}

		$id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $id ) ) {
			$results[] = array(
				'id'     => 0,
				'title'  => $postarr['post_title'],
				'status' => '',
				'notes'  => array( $id->get_error_message() ),
			);
			continue;
		}

		$skipped = false;
		foreach ( $meta as $key => $value ) {
			if ( ! isset( $portable[ $key ] ) ) {
				$skipped = true;
				continue;
			}
			update_post_meta( $id, $key, wp_slash( call_user_func( $portable[ $key ], $value ) ) );
		}
		update_post_meta( $id, '_hrld_target_pages', $all ? 'all' : $pages['ids'] );

		if ( $skipped ) {
			$notes[] = __( 'Some settings were skipped because the plugin that uses them (such as Heralda Pro) is not active on this site.', 'heralda' );
		}

		$results[]  = array(
			'id'     => $id,
			'title'  => $postarr['post_title'],
			'status' => get_post_status( $id ),
			'notes'  => $notes,
		);
		$imported[] = array(
			'id'        => $id,
			'source_id' => isset( $entry['id'] ) ? absint( $entry['id'] ) : 0,
			'entry'     => $entry,
		);
	}

	if ( $imported ) {
		do_action( 'hrld_bars_imported', $imported );
	}

	return $results;
}

function hrld_handle_import() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to import bars.', 'heralda' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'hrld_import' );

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a server-side temp path, checked with is_uploaded_file() and only read.
	$file = isset( $_FILES['hrld_file']['tmp_name'] ) ? (string) $_FILES['hrld_file']['tmp_name'] : '';

	if ( '' === $file || ! is_uploaded_file( $file ) ) {
		$result = new WP_Error( 'hrld_no_file', __( 'Choose a file to import. If you did, it may be larger than your server accepts.', 'heralda' ) );
	} else {
		$data   = wp_json_file_decode( $file, array( 'associative' => true ) );
		$result = hrld_import_bars(
			$data,
			array(
				'as_draft'     => ! empty( $_POST['hrld_as_draft'] ),
				'replace_urls' => ! empty( $_POST['hrld_replace_urls'] ),
			)
		);
	}

	set_transient(
		'hrld_import_result_' . get_current_user_id(),
		is_wp_error( $result ) ? array( 'error' => $result->get_error_message() ) : array( 'bars' => $result ),
		5 * MINUTE_IN_SECONDS
	);
	wp_safe_redirect( admin_url( 'edit.php?post_type=hrld_bar&page=hrld_transfer' ) );
	exit;
}
add_action( 'admin_post_hrld_import', 'hrld_handle_import' );

function hrld_register_transfer_page() {
	add_submenu_page(
		'edit.php?post_type=hrld_bar',
		__( 'Import and export bars', 'heralda' ),
		__( 'Import / Export', 'heralda' ),
		'manage_options',
		'hrld_transfer',
		'hrld_render_transfer_page'
	);
}
add_action( 'admin_menu', 'hrld_register_transfer_page' );

/**
 * Outcome of the import that has just run, shown once.
 */
function hrld_render_import_result() {
	$key    = 'hrld_import_result_' . get_current_user_id();
	$result = get_transient( $key );
	if ( ! is_array( $result ) ) {
		return;
	}
	delete_transient( $key );

	if ( isset( $result['error'] ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html( $result['error'] ) . '</p></div>';
		return;
	}

	$bars  = isset( $result['bars'] ) ? (array) $result['bars'] : array();
	$count = count( array_filter( wp_list_pluck( $bars, 'id' ) ) );
	?>
	<div class="notice notice-<?php echo $count ? 'success' : 'error'; ?>">
		<p><strong>
			<?php
			/* translators: %s: number of bars */
			echo esc_html( sprintf( _n( '%s bar imported.', '%s bars imported.', $count, 'heralda' ), number_format_i18n( $count ) ) );
			?>
		</strong></p>
		<ul class="ul-disc">
			<?php foreach ( $bars as $bar ) : ?>
				<?php
				$title  = '' !== $bar['title'] ? $bar['title'] : __( '(no title)', 'heralda' );
				$status = $bar['status'] ? get_post_status_object( $bar['status'] ) : null;
				$link   = $bar['id'] ? get_edit_post_link( $bar['id'] ) : '';
				?>
				<li>
					<?php if ( $link ) : ?>
						<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $title ); ?></a>
					<?php else : ?>
						<?php echo esc_html( $title ); ?>
					<?php endif; ?>
					<?php echo $status ? esc_html( '(' . $status->label . ')' ) : ''; ?>
					<?php foreach ( $bar['notes'] as $note ) : ?>
						<br /><span class="description"><?php echo esc_html( $note ); ?></span>
					<?php endforeach; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>
	<?php
}

function hrld_render_transfer_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Import and export bars', 'heralda' ); ?></h1>
		<?php hrld_render_import_result(); ?>

		<h2><?php esc_html_e( 'Export', 'heralda' ); ?></h2>
		<p><?php esc_html_e( 'Download all bars, with their texts, design, schedule and target pages, as one JSON file. Use it as a backup or to move bars to another site. To export only some bars, use the Export action in the list of bars.', 'heralda' ); ?></p>
		<p><a class="button button-primary" href="<?php echo esc_url( hrld_get_export_url() ); ?>"><?php esc_html_e( 'Export all bars', 'heralda' ); ?></a></p>

		<h2><?php esc_html_e( 'Import', 'heralda' ); ?></h2>
		<p><?php esc_html_e( 'Bars from the file are added as new bars. Bars you already have are not changed. Images stay where they are: only their addresses are in the file.', 'heralda' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="hrld_import" />
			<?php wp_nonce_field( 'hrld_import' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="hrld_file"><?php esc_html_e( 'File', 'heralda' ); ?></label></th>
					<td><input type="file" id="hrld_file" name="hrld_file" accept=".json,application/json" required /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Options', 'heralda' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'Options', 'heralda' ); ?></legend>
							<label><input type="checkbox" name="hrld_as_draft" value="1" checked /> <?php esc_html_e( 'Import as drafts, so nothing shows until you publish it', 'heralda' ); ?></label><br />
							<label><input type="checkbox" name="hrld_replace_urls" value="1" checked /> <?php esc_html_e( 'Change links to the old site into links to this site', 'heralda' ); ?></label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Target pages are matched by their address. If a page does not exist here, the bar stays a draft and is listed after the import.', 'heralda' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Import bars', 'heralda' ) ); ?>
		</form>
	</div>
	<?php
}
