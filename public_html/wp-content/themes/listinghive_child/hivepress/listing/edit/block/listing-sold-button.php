<?php
// "Mark as SOLD" on each row of My Listings. See mu-plugins/fga-mark-sold.php.
defined( 'ABSPATH' ) || exit;

if ( function_exists( 'fga_sold_can_manage' ) && fga_sold_can_manage( $listing->get_id() ) ) {
	echo fga_sold_button_html( $listing->get_id() ); // phpcs:ignore WordPress.Security.EscapeOutput
}
