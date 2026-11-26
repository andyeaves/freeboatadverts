<?php
/**
 * Plugin Name: FreeBoatAdverts - SEO tweaks
 * Description: Category page titles built for search ("Used Sailing Catamarans for Sale"), and near-empty categories kept out of Google (noindex + left out of the sitemap) until they have enough live ads. Works with The SEO Framework. A title typed into a category's own SEO box still wins. Ported from FreeGunAds 2026-11-26.
 * Version: 1.0
 */

defined( 'ABSPATH' ) || exit;

const FGA_SEO_MIN_ADS = 2; // categories with fewer live, unsold ads than this are noindexed

/** Term id when TSF is building a title/robots for a listing category, else 0. */
function fga_seo_cat_id( $args ) {
	if ( is_array( $args ) ) {
		return ( isset( $args['tax'] ) && 'hp_listing_category' === $args['tax'] && ! empty( $args['id'] ) ) ? (int) $args['id'] : 0;
	}
	return is_tax( 'hp_listing_category' ) ? (int) get_queried_object_id() : 0;
}

/** Search-friendly title for a category: "Used Sailing Catamarans for Sale". */
function fga_seo_cat_title( $term_id ) {
	$t = get_term( $term_id, 'hp_listing_category' );
	if ( ! $t || is_wp_error( $t ) ) {
		return '';
	}
	$fixed = array(
		33  => 'Used Boats for Sale',
		26  => 'Used Sailing Yachts for Sale',
		58  => 'Used Sailing Catamarans for Sale',
		60  => 'Used Monohull Sailing Yachts for Sale',
		57  => 'Used Trimarans for Sale',
		25  => 'Used Sailing Dinghies for Sale',
		62  => 'Used Trailer Sailers for Sale',
		53  => 'Used Sailing Superyachts for Sale',
		54  => 'Gulets for Sale',
		30  => 'Tall Ships for Sale',
		61  => 'Sailing Yacht Shares for Sale',
		55  => 'Flat Bottom Boats for Sale',
		29  => 'Used Motor Superyachts for Sale',
		46  => 'Used Centre Console Boats for Sale',
		38  => 'Used Hardtop Boats for Sale',
		47  => 'Used Pilothouse Boats for Sale',
		28  => 'Submarines for Sale',
		52  => 'Wakeboard & Wakesurf Boats for Sale',
		51  => 'Water Ski Boats for Sale',
		16  => 'Houseboats for Sale',
		43  => 'Narrowboats for Sale',
		20  => 'Used Motor Boats for Sale',
		14  => 'Commercial Vessels for Sale',
		13  => 'Used Boat Parts & Marine Equipment for Sale',
		45  => 'Used Marine Engines & Outboards for Sale',
		779 => 'Boat Anchors for Sale',
		238 => 'Marine Generators for Sale',
		239 => 'Marine Solar Panels & Batteries',
		10  => 'Boat Trailers for Sale',
		783 => 'Marine WiFi Systems',
		34  => 'Other Marine Adverts',
		7   => 'Boat Charters',
		8   => 'Boat Exchange & Swaps',
		9   => 'Boat Shares for Sale',
		11  => 'Marine Businesses for Sale',
		18  => 'Marinas & Moorings',
		19  => 'Marine Services',
		31  => 'Waterside Property',
		32  => 'Watersports Equipment for Sale',
		777 => 'Project Boats for Sale',
		786 => 'Wanted: Boats & Marine Gear',
	);
	if ( isset( $fixed[ $term_id ] ) ) {
		return $fixed[ $term_id ];
	}
	$name = trim( html_entity_decode( $t->name, ENT_QUOTES ), " *" );
	if ( 0 === stripos( $name, 'z - Other' ) ) {
		return '';
	}
	if ( ! preg_match( '/s$/i', $name ) ) {
		$name .= 's';
	}
	return 'Used ' . $name . ' for Sale';
}
add_filter(
	'the_seo_framework_title_from_generation',
	function ( $title, $args = null ) {
		$id = fga_seo_cat_id( $args );
		if ( $id ) {
			$new = fga_seo_cat_title( $id );
			if ( '' !== $new ) {
				return $new;
			}
		}
		return $title;
	},
	5,
	2
);

/** Live, unsold ads in a category (including its subcategories). */
function fga_seo_live_count( $term_id ) {
	$key = 'fga_seo_live_' . $term_id;
	$n   = wp_cache_get( $key, 'fga_seo' );
	if ( false === $n ) {
		$q = new WP_Query(
			array(
				'post_type'        => 'hp_listing',
				'post_status'      => 'publish',
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'no_found_rows'    => false,
				'suppress_filters' => true,
				'tax_query'        => array( array( 'taxonomy' => 'hp_listing_category', 'terms' => $term_id, 'include_children' => true ) ),
				'meta_query'       => array(
					'relation' => 'OR',
					array( 'key' => 'hp_sold', 'compare' => 'NOT EXISTS' ),
					array( 'key' => 'hp_sold', 'value' => '1', 'compare' => '!=' ),
				),
			)
		);
		$n = (int) $q->found_posts;
		wp_cache_set( $key, $n, 'fga_seo', HOUR_IN_SECONDS );
	}
	return $n;
}

add_filter(
	'the_seo_framework_robots_meta_array',
	function ( $meta, $args = null ) {
		$id = fga_seo_cat_id( $args );
		if ( $id && fga_seo_live_count( $id ) < FGA_SEO_MIN_ADS ) {
			$meta['noindex'] = 'noindex';
		}
		return $meta;
	},
	10,
	2
);

add_filter(
	'the_seo_framework_sitemap_exclude_term_ids',
	function ( $ids ) {
		foreach ( get_terms( array( 'taxonomy' => 'hp_listing_category', 'hide_empty' => false, 'fields' => 'ids' ) ) as $t ) {
			if ( fga_seo_live_count( $t ) < FGA_SEO_MIN_ADS ) {
				$ids[] = (int) $t;
			}
		}
		return $ids;
	}
);

