<?php
/**
 * Plugin Name: FreeBoatAdverts - Message Safety Notice
 * Description: Adds a spam-safety warning to the body of every HivePress message (on-site and in "Message Received" notification emails). Works alongside "HivePress - Block Links in Messages".
 * Version: 1.0
 */

defined( 'ABSPATH' ) || exit;

// Warning text (plain, used in emails and as the on-site notice copy).
define( 'FGA_MESSAGE_WARNING', "*** FreeBoatAdverts does not ask you for payment information or send you links to direct you off the site. Please be mindful of spammers. ***\n\nWe don't allow links in messages, so if sending map coordinates, use WhatsApp/iMessage or other." );

/**
 * Prepends a styled warning banner to every HivePress message body on-site.
 *
 * Message text is rendered with comment_text(), so this covers the
 * conversation view (message_view_block) and any other hp_message display.
 *
 * @param string          $text    Message text.
 * @param WP_Comment|null $comment Comment object.
 * @param array           $args    Display arguments.
 * @return string
 */
add_filter( 'comment_text', 'fga_message_warning_banner', 10, 3 );

function fga_message_warning_banner( $text, $comment, $args ) {
	if ( ! $comment || ! isset( $comment->comment_type ) || 'hp_message' !== $comment->comment_type ) {
		return $text;
	}

	// Avoid double-adding if the filter runs more than once.
	if ( false !== strpos( $text, 'fga-message-warning' ) ) {
		return $text;
	}

	$banner  = '<div class="fga-message-warning" style="margin:0 0 12px;padding:8px 12px;background:#fff8e1;border:1px solid #f0c36d;border-radius:4px;color:#5f4b00;font-size:.9em;line-height:1.5;">';
	$banner .= '<strong>&#9888;&#65039; FreeBoatAdverts does not ask you for payment information or send you links to direct you off the site.</strong> ';
	$banner .= 'Please be mindful of spammers.';
	$banner .= '<br>We don\'t allow links in messages, so if sending map coordinates, use WhatsApp/iMessage or other.';
	$banner .= '</div>';

	return $banner . $text;
}

/**
 * Appends the plain-text warning to "Message Received" notification emails.
 *
 * @param array $args Email arguments (body, subject, tokens...).
 * @return array
 */
add_filter( 'hivepress/v1/emails/message_send', 'fga_message_warning_email' );

function fga_message_warning_email( $args ) {
	if ( false !== strpos( (string) ( isset( $args['body'] ) ? $args['body'] : '' ), 'FreeBoatAdverts does not ask' ) ) {
		return $args;
	}

	$args['body'] = ( isset( $args['body'] ) ? $args['body'] : '' ) . "\n\n" . FGA_MESSAGE_WARNING;

	return $args;
}
