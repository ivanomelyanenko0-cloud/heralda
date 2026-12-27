<?php
/**
 * Rotating messages: extra messages a bar cycles through after its main
 * text (the post content).
 *
 * Markup: the main text keeps its own `<div class="hld-bar__text">` as the
 * first child of `.hld-rotator`, and every extra message is a sibling
 * `.hld-bar__text.hld-rotator__item`. Keeping the main text's wrapper
 * byte-for-byte unchanged means anything that edits it in the rendered
 * body (Heralda Pro's A/B variant swap matches that exact opening tag)
 * keeps working with rotation on. All messages share one CSS grid cell, so
 * the bar is as tall as its tallest message and never jumps while rotating.
 *
 * The rotation itself runs in frontend.js. Visitors who prefer reduced
 * motion get the main text only, and the rotation pauses on hover, on
 * keyboard focus and with a visible pause button (WCAG 2.2.2).
 *
 * Extension points:
 * - `hrld_message_fields`: extra per-message inputs (key, label, type text|url).
 * - `hrld_message_attributes`: data-* attributes on a rendered message.
 * - frontend event `hld:messagechange` on the bar element, detail { id, index, item }.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @return array<string,string> effect slug => label.
 */
function hrld_get_rotation_effects() {
	return array(
		'fade'       => __( 'Fade', 'heralda' ),
		'slide'      => __( 'Slide up', 'heralda' ),
		'typewriter' => __( 'Typewriter', 'heralda' ),
	);
}

/**
 * Inline-only markup for a message: it sits in one row of the bar, so no
 * headings, lists or images.
 *
 * @return array
 */
function hrld_message_allowed_html() {
	return array(
		'a'      => array(
			'href'   => true,
			'target' => true,
			'rel'    => true,
		),
		'strong' => array(),
		'b'      => array(),
		'em'     => array(),
		'i'      => array(),
		'span'   => array( 'class' => true ),
		'br'     => array(),
		'code'   => array(),
		'mark'   => array(),
	);
}

/**
 * Extra per-message fields, rendered under each message's text.
 *
 * Each entry: array( 'key' => 'cta_url', 'label' => 'Button URL', 'type' => 'text|url' ).
 *
 * @return array[]
 */
function hrld_get_message_fields() {
	$fields = apply_filters( 'hrld_message_fields', array() );
	$valid  = array();
	foreach ( (array) $fields as $field ) {
		$key = is_array( $field ) && isset( $field['key'] ) ? sanitize_key( $field['key'] ) : '';
		if ( '' === $key || 'text' === $key ) {
			continue;
		}
		$field['key'] = $key;
		$valid[]      = $field;
	}
	return $valid;
}

/**
 * Extra messages of a bar, without the main text. Empty messages are dropped.
 *
 * @param int $bar_id Bar post ID.
 * @return array[] Each with at least 'text'.
 */
function hrld_get_bar_messages( $bar_id ) {
	$messages = get_post_meta( $bar_id, '_hrld_messages', true );
	if ( ! is_array( $messages ) ) {
		return array();
	}

	$out = array();
	foreach ( $messages as $message ) {
		if ( is_array( $message ) && isset( $message['text'] ) && '' !== trim( wp_strip_all_tags( (string) $message['text'] ) ) ) {
			$out[] = $message;
		}
	}
	return $out;
}

/**
 * @param int $bar_id Bar post ID.
 * @return int Seconds each message stays, 2-60.
 */
function hrld_get_rotation_interval( $bar_id ) {
	$seconds = (int) get_post_meta( $bar_id, '_hrld_rotation_interval', true );
	return $seconds ? min( 60, max( 2, $seconds ) ) : 5;
}

/**
 * @param int $bar_id Bar post ID.
 * @return string Effect slug.
 */
function hrld_get_rotation_effect( $bar_id ) {
	return hrld_validate_enum( get_post_meta( $bar_id, '_hrld_rotation_effect', true ), array_keys( hrld_get_rotation_effects() ), 'fade' );
}

function hrld_register_messages_meta_box() {
	add_meta_box(
		'hrld_bar_messages',
		__( 'Rotating messages', 'heralda' ),
		'hrld_render_messages_meta_box',
		'hrld_bar',
		'normal',
		'high'
	);
}
add_action( 'add_meta_boxes', 'hrld_register_messages_meta_box', 11 );

/**
 * One editable message row. Also rendered once with index "__i__" inside a
 * <template> that admin.js clones for "Add message".
 *
 * @param int|string $index   Row index.
 * @param array      $message Stored message.
 */
function hrld_render_message_row( $index, $message ) {
	$base = '_hrld_messages[' . $index . ']';
	$id   = 'hrld_message_' . $index;
	$text = isset( $message['text'] ) ? (string) $message['text'] : '';
	?>
	<div class="hld-message">
		<label class="hld-message__label" for="<?php echo esc_attr( $id . '_text' ); ?>"><?php esc_html_e( 'Message', 'heralda' ); ?> <span class="hld-message__num"></span></label>
		<textarea id="<?php echo esc_attr( $id . '_text' ); ?>" name="<?php echo esc_attr( $base . '[text]' ); ?>" rows="2" class="large-text"><?php echo esc_textarea( $text ); ?></textarea>
		<?php foreach ( hrld_get_message_fields() as $field ) : ?>
			<?php
			$key   = $field['key'];
			$type  = isset( $field['type'] ) && 'url' === $field['type'] ? 'url' : 'text';
			$label = isset( $field['label'] ) ? $field['label'] : $key;
			$value = isset( $message[ $key ] ) ? (string) $message[ $key ] : '';
			?>
			<label class="hld-message__field">
				<span><?php echo esc_html( $label ); ?></span>
				<input type="<?php echo esc_attr( $type ); ?>" name="<?php echo esc_attr( $base . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( $value ); ?>" class="regular-text" />
			</label>
		<?php endforeach; ?>
		<button type="button" class="button-link button-link-delete hld-message__remove"><?php esc_html_e( 'Remove message', 'heralda' ); ?></button>
	</div>
	<?php
}

/**
 * @param WP_Post $post Bar being edited.
 */
function hrld_render_messages_meta_box( $post ) {
	$messages = hrld_get_bar_messages( $post->ID );
	$effect   = hrld_get_rotation_effect( $post->ID );
	$interval = hrld_get_rotation_interval( $post->ID );
	?>
	<p class="description"><?php esc_html_e( 'The bar\'s main text (the editor above) is message 1. Add more messages and the bar rotates through them. Short inline text works best: bold, italic and links are kept. The rotation pauses while the pointer or keyboard focus is on the bar, visitors can pause it with a button, and visitors who prefer reduced motion see message 1 only.', 'heralda' ); ?></p>
	<div class="hld-messages" id="hrld_messages" data-next-index="<?php echo esc_attr( (string) count( $messages ) ); ?>">
		<?php foreach ( $messages as $index => $message ) : ?>
			<?php hrld_render_message_row( $index, $message ); ?>
		<?php endforeach; ?>
	</div>
	<template id="hrld_message_template"><?php hrld_render_message_row( '__i__', array() ); ?></template>
	<p><button type="button" class="button" id="hrld_add_message"><?php esc_html_e( 'Add message', 'heralda' ); ?></button></p>
	<table class="form-table hld-meta-box">
		<tr>
			<th scope="row"><label for="hrld_rotation_effect"><?php esc_html_e( 'Transition', 'heralda' ); ?></label></th>
			<td>
				<select id="hrld_rotation_effect" name="_hrld_rotation_effect">
					<?php foreach ( hrld_get_rotation_effects() as $slug => $label ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $effect, $slug ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="hrld_rotation_interval"><?php esc_html_e( 'Show each message for (seconds)', 'heralda' ); ?></label></th>
			<td>
				<input type="number" id="hrld_rotation_interval" name="_hrld_rotation_interval" value="<?php echo esc_attr( (string) $interval ); ?>" min="2" max="60" class="small-text" />
			</td>
		</tr>
	</table>
	<?php
}

/**
 * @param array $message Unslashed message from a form or an import file.
 * @return array|null Clean message, or null when it has no text.
 */
function hrld_sanitize_message( $message ) {
	$text = isset( $message['text'] ) && is_scalar( $message['text'] ) ? trim( wp_kses( (string) $message['text'], hrld_message_allowed_html() ) ) : '';
	if ( '' === trim( wp_strip_all_tags( $text ) ) ) {
		return null;
	}

	$item = array( 'text' => $text );
	foreach ( hrld_get_message_fields() as $field ) {
		$value                 = isset( $message[ $field['key'] ] ) && is_scalar( $message[ $field['key'] ] ) ? (string) $message[ $field['key'] ] : '';
		$item[ $field['key'] ] = ( isset( $field['type'] ) && 'url' === $field['type'] ) ? esc_url_raw( $value ) : sanitize_text_field( $value );
	}
	return $item;
}

/**
 * Saves the messages. Runs on the same form submit as the Bar Settings box,
 * so it checks that box's nonce.
 *
 * @param int $post_id Post ID.
 */
function hrld_save_messages( $post_id ) {
	if ( ! isset( $_POST['hrld_bar_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['hrld_bar_nonce'] ) ), 'hrld_save_bar' ) ) {
		return;
	}
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value is sanitized by hrld_sanitize_message().
	$raw   = isset( $_POST['_hrld_messages'] ) && is_array( $_POST['_hrld_messages'] ) ? wp_unslash( $_POST['_hrld_messages'] ) : array();
	$clean = array();

	foreach ( $raw as $key => $message ) {
		if ( '__i__' === (string) $key || ! is_array( $message ) ) {
			continue;
		}
		$item = hrld_sanitize_message( $message );
		if ( $item ) {
			$clean[] = $item;
		}
	}

	if ( $clean ) {
		update_post_meta( $post_id, '_hrld_messages', $clean );
	} else {
		delete_post_meta( $post_id, '_hrld_messages' );
	}

	$effect = isset( $_POST['_hrld_rotation_effect'] ) ? sanitize_key( wp_unslash( $_POST['_hrld_rotation_effect'] ) ) : '';
	update_post_meta( $post_id, '_hrld_rotation_effect', hrld_validate_enum( $effect, array_keys( hrld_get_rotation_effects() ), 'fade' ) );

	$interval = isset( $_POST['_hrld_rotation_interval'] ) ? absint( $_POST['_hrld_rotation_interval'] ) : 5;
	update_post_meta( $post_id, '_hrld_rotation_interval', min( 60, max( 2, $interval ? $interval : 5 ) ) );
}
add_action( 'save_post_hrld_bar', 'hrld_save_messages' );

/**
 * Wraps the main text in the rotator when the bar has extra messages.
 *
 * @param string  $primary_html `<div class="hld-bar__text">...</div>` of the main text.
 * @param WP_Post $bar          Bar.
 * @return string
 */
function hrld_wrap_rotating_messages( $primary_html, $bar ) {
	$messages = hrld_get_bar_messages( $bar->ID );
	if ( empty( $messages ) ) {
		return $primary_html;
	}

	$items = $primary_html;
	foreach ( $messages as $i => $message ) {
		/**
		 * data-* attributes for one rendered message, e.g. its own button.
		 *
		 * @param array   $attributes name => value; only data-* names are kept.
		 * @param array   $message    Stored message.
		 * @param int     $index      Position in the rotation (the main text is 0).
		 * @param WP_Post $bar        Bar.
		 */
		$attributes = apply_filters( 'hrld_message_attributes', array(), $message, $i + 1, $bar );
		$attr_html  = '';
		foreach ( (array) $attributes as $name => $value ) {
			$name = strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $name ) );
			if ( 0 === strpos( $name, 'data-' ) ) {
				$attr_html .= ' ' . $name . '="' . esc_attr( (string) $value ) . '"';
			}
		}
		$items .= '<div class="hld-bar__text hld-rotator__item" aria-hidden="true"' . $attr_html . '>' . wpautop( wp_kses( $message['text'], hrld_message_allowed_html() ) ) . '</div>';
	}

	$effect = hrld_get_rotation_effect( $bar->ID );

	return sprintf(
		'<div class="hld-rotator hld-rotator--%1$s" data-hld-rotator="1" data-hld-effect="%1$s" data-hld-interval="%2$d" aria-live="off">%3$s</div>' .
		'<button type="button" class="hld-rotator__toggle" aria-pressed="false" aria-label="%4$s" data-hld-label-pause="%4$s" data-hld-label-play="%5$s" hidden></button>',
		esc_attr( $effect ),
		hrld_get_rotation_interval( $bar->ID ) * 1000,
		$items,
		esc_attr__( 'Pause messages', 'heralda' ),
		esc_attr__( 'Play messages', 'heralda' )
	);
}
