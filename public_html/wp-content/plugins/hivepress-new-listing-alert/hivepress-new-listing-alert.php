<?php
/**
 * Plugin Name: HivePress New Listing Alert
 * Description: Flags newly published HivePress listings that haven't been opened/reviewed yet — shows a badge on the Listings menu and a dashboard widget.
 * Version: 1.1
 * Author: Andrew
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HPNLA_META_KEY', '_hp_unviewed' );
define( 'HPNLA_POST_TYPE', 'hp_listing' );

/**
 * 1. Flag a listing as "unviewed" the moment it's first published
 *    (covers auto-published listings now that moderation is off).
 */
add_action(
	'transition_post_status',
	function ( $new_status, $old_status, $post ) {
		if ( $post->post_type !== HPNLA_POST_TYPE ) {
			return;
		}
		if ( 'publish' === $new_status && 'publish' !== $old_status ) {
			update_post_meta( $post->ID, HPNLA_META_KEY, 1 );
		}
	},
	10,
	3
);

/**
 * 2. Clear the flag as soon as you open the listing to review it.
 */
add_action(
	'load-post.php',
	function () {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( ! $post_id ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== HPNLA_POST_TYPE ) {
			return;
		}
		if ( get_post_meta( $post_id, HPNLA_META_KEY, true ) ) {
			delete_post_meta( $post_id, HPNLA_META_KEY );
		}
	}
);

/**
 * Helper: get all listings still flagged as unviewed.
 */
function hpnla_get_unviewed_listings( $limit = -1 ) {
	return get_posts(
		array(
			'post_type'   => HPNLA_POST_TYPE,
			'post_status' => 'publish',
			'meta_key'    => HPNLA_META_KEY,
			'meta_value'  => 1,
			'numberposts' => $limit,
			'orderby'     => 'date',
			'order'       => 'DESC',
		)
	);
}

/**
 * 3. Badge/count bubble on the Listings admin menu item.
 */
add_action(
	'admin_menu',
	function () {
		global $menu;
		$count = count( hpnla_get_unviewed_listings() );
		if ( ! $count ) {
			return;
		}
		$slug = 'edit.php?post_type=' . HPNLA_POST_TYPE;
		foreach ( $menu as $key => $item ) {
			if ( isset( $item[2] ) && $item[2] === $slug ) {
				$menu[ $key ][0] .= ' <span class="awaiting-mod count-' . (int) $count . '"><span class="pending-count">' . (int) $count . '</span></span>';
				break;
			}
		}
	},
	999
);

/**
 * 4. Dashboard widget listing everything still unreviewed.
 */
add_action(
	'wp_dashboard_setup',
	function () {
		wp_add_dashboard_widget( 'hpnla_widget', 'New Listings to Review', 'hpnla_render_widget' );
	}
);

function hpnla_render_widget() {
	if ( ! current_user_can( 'edit_posts' ) ) {
		return;
	}

	if ( isset( $_POST['hpnla_mark_all'] ) && check_admin_referer( 'hpnla_mark_all_action', 'hpnla_nonce' ) ) {
		foreach ( hpnla_get_unviewed_listings() as $listing ) {
			delete_post_meta( $listing->ID, HPNLA_META_KEY );
		}
		echo '<p>All marked as reviewed.</p>';
	}

	$listings = hpnla_get_unviewed_listings();

	if ( ! $listings ) {
		echo '<p>No new listings waiting for review.</p>';
		return;
	}

	echo '<ul style="margin:0;">';
	foreach ( $listings as $listing ) {
		printf(
			'<li style="margin-bottom:8px;"><a href="%s">%s</a><br><span style="color:#777;font-size:12px;">Published %s</span></li>',
			esc_url( get_edit_post_link( $listing->ID ) ),
			esc_html( get_the_title( $listing ) ),
			esc_html( get_the_date( 'M j, Y g:ia', $listing ) )
		);
	}
	echo '</ul>';

	echo '<form method="post" style="margin-top:10px;">';
	wp_nonce_field( 'hpnla_mark_all_action', 'hpnla_nonce' );
	echo '<input type="submit" name="hpnla_mark_all" class="button" value="Mark all as reviewed">';
	echo '</form>';
}

/**
 * 5. Add REST API endpoint to retrieve unviewed listings and count.
 */
add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'hpnla/v1',
			'/unviewed',
			array(
				'methods'             => 'GET',
				'callback'            => 'hpnla_rest_get_unviewed',
				'permission_callback' => '__return_true',
			)
		);
	}
);

function hpnla_rest_get_unviewed() {
	$listings = hpnla_get_unviewed_listings();
	$data     = array();
	foreach ( $listings as $listing ) {
		$data[] = array(
			'id'    => $listing->ID,
			'title' => get_the_title( $listing ),
			'link'  => get_edit_post_link( $listing->ID ),
			'date'  => get_the_date( 'c', $listing ),
		);
	}
	return new WP_REST_Response(
		array(
			'count'    => count( $data ),
			'listings' => $data,
		),
		200
	);
}

