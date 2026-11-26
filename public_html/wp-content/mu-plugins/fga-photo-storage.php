<?php
/**
 * Plugin Name: FreeBoatAdverts - Photo storage
 * Description: Keeps ad photos small and private. (1) Ad photos (attachments of an hp_listing) skip the sizes nothing on an ad uses: 1536x1536, 2048x2048, hp_square_small, ht_portrait_small, ht_landscape_large, ht_cover_large. Ads use hp_landscape_small (cards), hp_landscape_large (ad page), large (zoom), full (schema, turning), thumbnail / medium / medium_large (admin). (2) Any upload big enough for WordPress to make a "-scaled" copy no longer keeps the phone original in the public uploads folder: it is moved to private/photo-trash/<date>/ (phone originals carry GPS location; the copies the site shows do not). Smaller uploads (no -scaled copy) have any GPS location stripped from the file itself. (3) private/photo-trash is emptied of days older than 90 days, daily. Turned photos' old files go to the same trash (fga-photo-rotate.php). One-off clean-up of older files: private/fba-review/photo-storage-cleanup.php. Added 2026-11-16.
 */

defined( 'ABSPATH' ) || exit;

const FGA_PHOTO_TRASH_DAYS = 90;

add_filter( 'intermediate_image_sizes_advanced', function ( $sizes, $meta = array(), $att_id = 0 ) {
	$parent = $att_id ? (int) get_post_field( 'post_parent', $att_id ) : 0;
	if ( $parent && 'hp_listing' === get_post_type( $parent ) ) {
		foreach ( array( '1536x1536', '2048x2048', 'hp_square_small', 'ht_portrait_small', 'ht_landscape_large', 'ht_cover_large' ) as $s ) {
			unset( $sizes[ $s ] );
		}
	}
	return $sizes;
}, 20, 3 );

// Late, after other plugins (reSmush.it, WP-Optimize) have done their work on the new upload.
add_filter( 'wp_generate_attachment_metadata', function ( $meta, $att_id ) {
	// Smaller uploads are shown as they came. Remove any GPS location from them (reSmush.it
	// normally strips it, but not when its service fails). WordPress has already turned any
	// photo with a rotation tag into a "-rotated" copy, so stripping all metadata is safe.
	$main = get_attached_file( $att_id );
	if ( empty( $meta['original_image'] ) && $main && preg_match( '/\.jpe?g$/i', $main ) && is_file( $main ) ) {
		$exif = @exif_read_data( $main );
		if ( ! empty( $exif['GPSLatitude'] ) ) {
			exec( 'mogrify -strip ' . escapeshellarg( $main ) . ' 2>/dev/null' );
		}
	}
	if ( empty( $meta['original_image'] ) || ! function_exists( 'fga_photo_trash' ) ) {
		return $meta;
	}
	$main = get_attached_file( $att_id );
	$orig = $main ? dirname( $main ) . '/' . $meta['original_image'] : '';
	if ( $orig && $orig !== $main && is_file( $orig ) && fga_photo_trash( $orig ) ) {
		unset( $meta['original_image'] );
	}
	return $meta;
}, 999, 2 );

add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'fga_photo_trash_purge' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'fga_photo_trash_purge' );
	}
} );

add_action( 'fga_photo_trash_purge', function () {
	$root = dirname( untrailingslashit( ABSPATH ) ) . '/private/photo-trash';
	$cut  = gmdate( 'Y-m-d', time() - FGA_PHOTO_TRASH_DAYS * DAY_IN_SECONDS );
	foreach ( (array) glob( $root . '/[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]', GLOB_ONLYDIR ) as $d ) {
		if ( basename( $d ) < $cut ) {
			exec( 'rm -rf ' . escapeshellarg( $d ) );
		}
	}
} );
