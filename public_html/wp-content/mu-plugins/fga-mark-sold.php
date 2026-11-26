<?php
/**
 * Plugin Name: FreeBoatAdverts - Mark as Sold
 * Description: One-tap "Mark as SOLD" / "Put back on sale" for sellers: a big panel on their own ad and at the top of the edit page, and a button on each row of My Listings. Sets the same hp_sold value as the "Sold Item?" checkbox on the edit form.
 * Version: 1.0
 */

defined( 'ABSPATH' ) || exit;

/** Whether the logged-in member can mark this ad sold: their own live ad, not a Wanted ad. */
function fga_sold_can_manage( $id ) {
	if ( ! is_user_logged_in() || 'hp_listing' !== get_post_type( $id ) || 'publish' !== get_post_status( $id ) ) {
		return false;
	}
	if ( (int) get_post_field( 'post_author', $id ) !== get_current_user_id() ) {
		return false;
	}
	return ! ( function_exists( 'fga_is_wanted' ) && fga_is_wanted( $id ) );
}

function fga_sold_is_sold( $id ) {
	return '1' === (string) get_post_meta( $id, 'hp_sold', true );
}

/** The button itself. Posts to the home page; the handler below runs on any front-end URL. */
function fga_sold_button_html( $id, $class = '' ) {
	$sold  = fga_sold_is_sold( $id );
	$label = $sold ? 'Put back on sale' : 'Mark as SOLD';
	return '<form method="post" action="' . esc_url( home_url( '/' ) ) . '" class="fga-sold-form">'
		. '<input type="hidden" name="fga_sold_listing" value="' . (int) $id . '">'
		. '<input type="hidden" name="fga_sold_to" value="' . ( $sold ? '0' : '1' ) . '">'
		. wp_nonce_field( 'fga_sold_' . $id, '_fga_sold', false, false )
		. '<button type="submit" class="fga-sold-btn ' . ( $sold ? 'fga-sold-btn--undo' : 'fga-sold-btn--mark' ) . ' ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button>'
		. '</form>';
}

/** The big panel for the seller's own ad and the edit page. */
function fga_sold_panel_html( $id ) {
	if ( ! fga_sold_can_manage( $id ) ) {
		return '';
	}
	if ( fga_sold_is_sold( $id ) ) {
		return '<div class="fga-sold-panel fga-sold-panel--done"><div><strong>&#10003; This ad is marked SOLD</strong><br>Buyers won\'t see it when browsing. Still got the item?</div>' . fga_sold_button_html( $id ) . '</div>';
	}
	return '<div class="fga-sold-panel"><div><strong>Sold this item?</strong><br>Tap the button and your ad will show as SOLD. Nothing else to do.</div>' . fga_sold_button_html( $id ) . '</div>';
}

add_action( 'wp_loaded', function () {
	if ( empty( $_POST['fga_sold_listing'] ) ) {
		return;
	}
	$id = absint( $_POST['fga_sold_listing'] );
	if ( ! isset( $_POST['_fga_sold'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_fga_sold'] ) ), 'fga_sold_' . $id ) ) {
		wp_die( 'This page has been open too long. Please go back, refresh the page and try again.', 'Please try again', [ 'response' => 403, 'back_link' => true ] );
	}
	if ( ! fga_sold_can_manage( $id ) ) {
		wp_die( 'Sorry, you can only change your own ads.', 'Not your ad', [ 'response' => 403, 'back_link' => true ] );
	}

	if ( ! empty( $_POST['fga_sold_to'] ) ) {
		update_post_meta( $id, 'hp_sold', '1' );
	} else {
		delete_post_meta( $id, 'hp_sold' );
	}

	// A meta change alone doesn't tell WP Super Cache the public ad page is out of date.
	if ( function_exists( 'wp_cache_post_change' ) ) {
		wp_cache_post_change( $id );
	}

	wp_safe_redirect( wp_get_referer() ?: get_permalink( $id ) );
	exit;
} );

// The seller's own ad page.
add_filter( 'hivepress/v1/templates/listing_view_page', function ( $args ) {
	if ( ! is_singular( 'hp_listing' ) ) {
		return $args;
	}
	$html = fga_sold_panel_html( get_queried_object_id() );
	if ( '' === $html ) {
		return $args;
	}
	return \HivePress\Helpers\merge_trees( $args, [
		'blocks' => [ 'page_content' => [ 'blocks' => [ 'fga_sold_panel' => [ 'type' => 'content', 'content' => $html, '_order' => 0 ] ] ] ],
	] );
}, 1000 );

// Top of the edit page.
add_filter( 'hivepress/v1/templates/listing_edit_page', function ( $args ) {
	$html = fga_sold_panel_html( absint( hivepress()->request->get_param( 'listing_id' ) ) );
	if ( '' === $html ) {
		return $args;
	}
	return \HivePress\Helpers\merge_trees( $args, [
		'blocks' => [ 'page_content' => [ 'blocks' => [ 'fga_sold_panel' => [ 'type' => 'content', 'content' => $html, '_order' => 0 ] ] ] ],
	] );
}, 1000 );

// A button on each row of My Listings (part lives in the child theme).
add_filter( 'hivepress/v1/templates/listing_edit_block', function ( $args ) {
	return \HivePress\Helpers\merge_trees( $args, [
		'blocks' => [ 'listing_container' => [ 'blocks' => [ 'listing_actions_primary' => [ 'blocks' => [
			'fga_sold_button' => [ 'type' => 'part', 'path' => 'listing/edit/block/listing-sold-button', '_order' => 1 ],
		] ] ] ] ],
	] );
}, 1000 );

add_action( 'wp_head', function () {
	if ( ! is_user_logged_in() ) {
		return;
	}
	?>
<style>
.fga-sold-panel{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:16px 18px;margin:0 0 20px;border:2px solid #c62828;border-radius:8px;background:#fff5f5;font-size:16px;line-height:1.4}
.fga-sold-panel strong{font-size:19px}
.fga-sold-panel--done{border-color:#2e7d32;background:#f1f8f2}
.fga-sold-form{margin:0}
.fga-sold-btn{display:inline-block;padding:13px 26px;border:0;border-radius:6px;font-size:18px;font-weight:700;line-height:1.1;color:#fff;white-space:nowrap;cursor:pointer}
.fga-sold-btn--mark{background:#c62828}
.fga-sold-btn--undo{background:#2e7d32}
.fga-sold-btn:hover{filter:brightness(.92)}
.hp-listing--edit-block .fga-sold-form{display:inline-block;margin-right:10px;vertical-align:middle}
.hp-listing--edit-block .fga-sold-btn{padding:9px 14px;font-size:15px}
@media (max-width:600px){
	.fga-sold-panel{flex-direction:column;align-items:stretch;text-align:center}
	.fga-sold-panel .fga-sold-btn{width:100%}
}
</style>
	<?php
} );
