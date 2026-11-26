<?php
/**
 * Plugin Name: FreeBoatAdverts - Message UI Labels
 * Description: Small UI text tweaks for the HivePress messages feature. Changes the listing "Reply to Listing" button and modal to "Send Message".
 * Version: 1.0
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'hivepress/v1/strings', 'fga_message_ui_labels' );

/**
 * Overrides HivePress strings for the messages feature.
 *
 * @param array $strings HivePress strings config.
 * @return array
 */
function fga_message_ui_labels( $strings ) {
	$strings['reply_to_listing'] = esc_html__( 'Send Message', 'hivepress-messages' );

	return $strings;
}
