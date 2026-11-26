<?php
/**
 * Daily review, step 1: write the listings that need checking to a JSON file.
 * A listing needs checking if it is live and has never been checked, or the seller edited it since.
 * --tidy: instead, live listings whose heading/text were never tidied (_fga_tidy), for tidy-backfill.sh.
 * Usage: php export.php out.json [limit] [--tidy]
 * FreeBoatAdverts copy of freegunads.co.uk/private/fga-review/export.php (no gun facts; prices in £/$/€).
 */
define( 'WP_USE_THEMES', false );
$_SERVER['HTTP_HOST'] = 'freeboatadverts.com';
require '/home/web/web/freeboatadverts.com/public_html/wp-load.php';

$out   = $argv[1] ?? 'php://stdout';
$limit = (int) ( $argv[2] ?? 40 );
$tidy  = in_array( '--tidy', $argv, true );
global $wpdb;

$ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type='hp_listing' AND post_status='publish' ORDER BY ID DESC" );
$todo = array();
foreach ( $ids as $id ) {
	if ( $tidy ) {
		$due = ! get_post_meta( $id, '_fga_tidy', true );
	} else {
		$r       = get_post_meta( $id, '_fga_review', true );
		$checked = (int) ( $r['checked'] ?? 0 );
		$due     = ! $checked || strtotime( get_post_field( 'post_modified_gmt', $id ) . ' UTC' ) > $checked + 60;
	}
	if ( $due ) {
		$todo[] = (int) $id;
	}
	if ( count( $todo ) >= $limit ) {
		break;
	}
}

$cats = array();
foreach ( get_terms( array( 'taxonomy' => 'hp_listing_category', 'hide_empty' => false ) ) as $t ) {
	$path = html_entity_decode( $t->name );
	foreach ( get_ancestors( $t->term_id, 'hp_listing_category' ) as $a ) {
		$path = html_entity_decode( get_term( $a )->name ) . ' > ' . $path;
	}
	$cats[] = array( 'id' => $t->term_id, 'path' => $path );
}

$norm = function ( $s ) {
	return strtolower( preg_replace( '/[^a-z0-9]+/i', '', wp_strip_all_tags( $s ) ) );
};

$listings = array();
foreach ( $todo as $id ) {
	$p      = get_post( $id );
	$text   = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( html_entity_decode( $p->post_content, ENT_QUOTES ) ) ) );
	$author = get_userdata( $p->post_author );
	$terms  = wp_get_post_terms( $id, 'hp_listing_category', array( 'fields' => 'ids' ) );

	$own = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type='hp_listing' AND post_status='publish' AND post_author=%d AND ID<>%d ORDER BY ID DESC LIMIT 10", $p->post_author, $id ) );

	// Same ad text or same title posted by anyone else (possible duplicate or copied scam ad).
	$same = array();
	$key  = $norm( mb_substr( $text, 0, 300 ) );
	$tkey = $norm( $p->post_title );
	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_author, post_title, post_content FROM {$wpdb->posts} WHERE post_type='hp_listing' AND post_status='publish' AND ID<>%d", $id ) ) as $o ) {
		if ( ( strlen( $key ) > 40 && $norm( mb_substr( wp_strip_all_tags( html_entity_decode( $o->post_content, ENT_QUOTES ) ), 0, 300 ) ) === $key ) || ( strlen( $tkey ) > 8 && $norm( $o->post_title ) === $tkey ) ) {
			$same[] = array( 'id' => (int) $o->ID, 'same_seller' => (int) $o->post_author === (int) $p->post_author, 'title' => $o->post_title );
		}
	}

	$listings[] = array(
		'id'                 => $id,
		'seller_title'       => html_entity_decode( $p->post_title, ENT_QUOTES ),
		'current_seo_name'   => (string) get_post_meta( $id, '_fga_seo_name', true ),
		'category_ids'       => array_map( 'intval', $terms ),
		'text'               => mb_substr( $text, 0, 3000 ),
		'text_truncated'     => mb_strlen( $text ) > 3000,
		// Seller's text with line breaks kept, for tidy_text (paragraphs matter there).
		'text_raw'           => mb_substr( trim( wp_strip_all_tags( html_entity_decode( $p->post_content, ENT_QUOTES ) ) ), 0, 3000 ),
		'has_html'           => (bool) preg_match( '/<(p|br|strong|b|ul|ol|li|a|h\d)[ >\/]/i', $p->post_content ),
		'price'              => function_exists( 'fba_listing_price' ) && ( $pr = fba_listing_price( $id ) ) ? $pr[2] . $pr[0] : null,
		'make'               => ( $mk = wp_get_post_terms( $id, 'hp_listing_manufacturer', array( 'fields' => 'names' ) ) ) && ! is_wp_error( $mk ) ? html_entity_decode( $mk[0] ) : null,
		'year'               => (string) get_post_meta( $id, 'hp_yob', true ),
		'length_m'           => (string) get_post_meta( $id, 'hp_length', true ),
		'location'           => (string) get_post_meta( $id, 'hp_location', true ),
		'sold'               => '1' === (string) get_post_meta( $id, 'hp_sold', true ),
		'wanted_ad'          => function_exists( 'fga_is_wanted' ) && fga_is_wanted( $id ),
		'photos'             => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment' AND post_parent=%d", $id ) ),
		'posted'             => $p->post_date,
		'seller'             => array(
			'id'           => (int) $p->post_author,
			'registered'   => $author ? $author->user_registered : null,
			'other_ads'    => array_map( function ( $o ) { return array( 'id' => (int) $o->ID, 'title' => $o->post_title ); }, $own ),
		),
		'same_text_or_title' => $same,
	);
}

file_put_contents( $out, wp_json_encode( array( 'categories' => $cats, 'listings' => $listings ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
fwrite( STDERR, count( $listings ) . " listing(s) to check\n" );
