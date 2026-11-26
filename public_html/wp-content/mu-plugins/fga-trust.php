<?php
/**
 * Plugin Name: FreeBoatAdverts - Seller Trust
 * Description: Free trust signals under the seller box on every ad page (HivePress already shows "Member since"): how many ads the seller has live and has marked sold, and "Signed in with Google" (HivePress Social Login, user meta hp_google_id / hp_facebook_id). Under it, a short "How to check a seller" guide explaining the seller's profile links (fga-profile-links.php) and safe buying. Facts only from our own records; nothing here claims we checked the person. Email confirmation is off on this site, so it is not shown as a signal. Added 2026-11-14.
 */

defined( 'ABSPATH' ) || exit;

function fga_trust_html( $listing_id ) {
	$uid = (int) get_post_field( 'post_author', $listing_id );
	$u   = $uid ? get_userdata( $uid ) : null;
	if ( ! $u ) {
		return '';
	}
	global $wpdb;
	$live = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='hp_listing' AND post_status='publish' AND post_author=%d", $uid ) );
	$sold = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='hp_sold' AND m.meta_value='1'
		 WHERE p.post_type='hp_listing' AND p.post_status IN ('publish','draft','private') AND p.post_author=%d", $uid ) );

	$items   = []; // "Member since" is already in HivePress's seller box above
	$items[] = $live . ' ad' . ( 1 === $live ? '' : 's' ) . ' live' . ( $sold ? ', ' . $sold . ' sold' : '' );
	foreach ( [ 'google' => 'Google', 'facebook' => 'Facebook' ] as $k => $label ) {
		if ( get_user_meta( $uid, 'hp_' . $k . '_id', true ) ) {
			$items[] = '&#10003; Signed in with ' . $label;
			break;
		}
	}

	$guide = '<details class="fga-trust__guide"><summary>How to check a seller</summary><ul>'
		. '<li><strong>Tap their Seller Socials.</strong> A real person\'s Facebook or sailing club account is usually years old, with posts, photos and friends. A brand-new or empty profile is a warning sign.</li>'
		. '<li><strong>Message them on that profile</strong> and ask them to confirm this ad is theirs. A scammer using someone else\'s name can\'t.</li>'
		. '<li><strong>See it before you pay.</strong> View the boat in person (or send a surveyor) and check the papers: proof of ownership, registration and the hull ID number should match the seller.</li>'
		. '<li><strong>Never pay by bank transfer</strong> for something you haven\'t seen, to someone you haven\'t met.</li>'
		. '</ul><p>Profile links are added by the seller. Free Boat Adverts doesn\'t check them, which is why it\'s worth taking a minute to look.</p></details>';

	return '<div class="fga-trust"><div class="fga-trust__facts">' . implode( '<span class="fga-trust__dot" aria-hidden="true"> &middot; </span>', $items ) . '</div>' . $guide . '</div>';
}

add_filter( 'hivepress/v1/templates/listing_view_page', function ( $args ) {
	$id = get_queried_object_id();
	if ( ! $id || 'hp_listing' !== get_post_type( $id ) ) {
		return $args;
	}
	$html = fga_trust_html( $id );
	if ( '' === $html ) {
		return $args;
	}
	return \HivePress\Helpers\merge_trees( $args, [
		'blocks' => [ 'page_sidebar' => [ 'blocks' => [ 'fga_trust' => [ 'type' => 'content', 'content' => $html, '_order' => 31 ] ] ] ],
	] );
}, 1000 );

add_action( 'wp_head', function () {
	if ( ! is_singular( 'hp_listing' ) ) {
		return;
	}
	?>
<style id="fga-trust-css">
.fga-trust{margin:-1rem 0 1.5rem;padding:.7em 1em .8em;border:1px solid rgba(7,36,86,.1);border-top:0;border-radius:0 0 4px 4px;background:#fff;font-size:.88em}
.fga-trust__facts{text-align:center;line-height:1.6}
.fga-trust__guide{margin-top:.5em;border-top:1px solid #eee;padding-top:.5em}
.fga-trust__guide summary{cursor:pointer;color:#147d71;font-weight:600;text-align:center}
.fga-trust__guide ul{margin:.6em 0 .4em 1.1em;padding:0}
.fga-trust__guide li{margin:0 0 .45em;line-height:1.45}
.fga-trust__guide p{font-size:.92em;opacity:.75;margin:.3em 0 0}
</style>
	<?php
} );
