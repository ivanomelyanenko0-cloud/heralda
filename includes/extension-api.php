<?php
/**
 * Free extension API consumed by Heralda Pro.
 *
 * hrld_register_pro_slot() is a validated wrapper over add_filter()/add_action()
 * against a documented registry of extension points below. It never carries
 * any conditional "is premium" logic - it fires unconditionally for whoever
 * hooks in, keeping the Free plugin fully self-contained.
 *
 * Frontend counterparts (JS, documented in assets/js/frontend.js):
 * window.hldBarGates (client-side show/hide rules), the `hld:barshown` event
 * (fires once per bar actually shown), window.hldStackBars(), and
 * window.hldRevealBar( id ) (shows a bar rendered hidden) and
 * window.hldExpandTags( text, id ) (fills in dynamic tags). The countdown
 * adds `hld:countdownend`, `hld:countdownurgent` and `hld:barhidden`
 * (see includes/countdown.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Documented extension points a Pro (or any third-party) plugin can hook into.
 *
 * @return array<string,string> hook name => 'filter'|'action'
 */
function hrld_get_extension_points() {
	return apply_filters(
		'hrld_extension_points_registry',
		array(
			// (array $types) => array   extra `_hrld_type` slug => label pairs.
			'hrld_bar_types'           => 'filter',
			// (array $fields) => array   extra metabox form field definitions.
			'hrld_meta_box_fields'     => 'filter',
			// (bool $is_visible, WP_Post $bar, int $now) => bool.
			'hrld_bar_is_visible'      => 'filter',
			// (array $selected, array $visible) => array.
			'hrld_bars_to_render'      => 'filter',
			// (string $style, WP_Post $bar) => string.
			'hrld_bar_container_style' => 'filter',
			// (string $html, WP_Post $bar, string $type) => string.
			'hrld_render_bar_body'     => 'filter',
			// (array $templates) => array   extra slug => array('label','html') content-template picker entries.
			'hrld_content_templates'   => 'filter',
			// (array $data, WP_Post $bar) => array   per-bar frontend data, passed to window.hldBarGates gates as `info`.
			'hrld_frontend_bar_data'   => 'filter',
			// (array $allowed) => array   extra tags/attributes kept in the rendered bar body.
			'hrld_render_bar_body_allowed_html' => 'filter',
			// (array $fields) => array   extra per-message inputs: array('key','label','type' => 'text'|'url').
			'hrld_message_fields'      => 'filter',
			// (array $attributes, array $message, int $index, WP_Post $bar) => array   data-* attributes of one rendered message.
			'hrld_message_attributes'  => 'filter',
			// (array $portable) => array   meta key => sanitizer callback of settings that travel with an export file.
			'hrld_portable_meta'       => 'filter',
			// (array $entry, WP_Post $bar) => array   one bar in an export file.
			'hrld_export_bar'          => 'filter',
			// Fires after an import with a list of array( 'id', 'source_id', 'entry' ).
			'hrld_bars_imported'       => 'action',
			// Fires with the saved post ID and sanitized meta array.
			'hrld_after_bar_save'      => 'action',
			// Fires with the WP_Post about to render.
			'hrld_before_render_bar'   => 'action',
		)
	);
}

/**
 * Register a callback against a documented Heralda extension point.
 *
 * @param string   $hook     One of the keys returned by hrld_get_extension_points().
 * @param callable $callback Callback to attach.
 * @return bool True on success, false if the hook is undocumented or the callback isn't callable.
 */
function hrld_register_pro_slot( $hook, $callback ) {
	$points = hrld_get_extension_points();

	if ( ! isset( $points[ $hook ] ) || ! is_callable( $callback ) ) {
		return false;
	}

	if ( 'action' === $points[ $hook ] ) {
		return add_action( $hook, $callback, 10, 10 );
	}

	return add_filter( $hook, $callback, 10, 10 );
}
