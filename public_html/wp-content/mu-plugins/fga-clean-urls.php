<?php
/**
 * Plugin Name: FreeBoatAdverts - Clean URLs & breadcrumbs
 * Description: (1) Old filter URLs that only pick a category (e.g. /?_category=52&s&post_type=hp_listing, /page/4/?_category=48) 301 to the real category page, so Google stops crawling duplicates and the ranking moves to the clean URL. With no category they go to the homepage. (2) Real searches/filtered results (keyword, sort, price, condition…) stay as they are but get noindex,follow. (3) Breadcrumb schema: no one-item breadcrumb on the homepage (Google's "Unnamed item"), and the "Listings" step (/listing/, which redirects home) is removed from listing breadcrumbs. Added 2026-11-14.
 * Version: 1.0
 */

defined( 'ABSPATH' ) || exit;

/** Query keys the HivePress listing search/filter forms produce. */
const FGA_FILTER_KEYS = array( '_category', 's', 'post_type', '_sort', 'location', 'latitude', 'longitude', '_radius', 'priceusd', 'pricegbp', 'priceeur', 'equipment', 'galley', 'onboardinstr', 'shoreconnection', 'holdingtank', 'noofberths', 'propulsion', 'fuel', 'furling', 'sailconfig', 'draughtmax', 'beam', 'length', 'steering', 'keel', 'material', 'yob', 'manufacturer', 'sold', 'sellertype' );

/** True when the current request carries listing search/filter parameters. */
function fga_is_filter_request() {
	if ( empty( $_GET ) ) {
		return false;
	}
	foreach ( FGA_FILTER_KEYS as $k ) {
		if ( isset( $_GET[ $k ] ) ) {
			return true;
		}
	}
	return false;
}

/** Clean URL for a category-only filter request, or '' when it's a real search. */
function fga_clean_filter_target() {
	if ( ! fga_is_filter_request() ) {
		return '';
	}
	foreach ( $_GET as $k => $v ) {
		if ( ! in_array( $k, FGA_FILTER_KEYS, true ) ) {
			return ''; // unknown param (tracking, etc.): leave the URL alone
		}
		if ( '_category' === $k ) {
			continue;
		}
		if ( 'post_type' === $k ) {
			if ( '' !== $v && 'hp_listing' !== $v ) {
				return '';
			}
			continue;
		}
		if ( is_array( $v ) || '' !== trim( (string) $v ) ) {
			return ''; // keyword, sort, price or another filter is set
		}
	}

	$cat = isset( $_GET['_category'] ) && ! is_array( $_GET['_category'] ) ? trim( (string) $_GET['_category'] ) : '';
	if ( '' === $cat ) {
		$base = home_url( '/' );
	} elseif ( ctype_digit( $cat ) ) {
		$link = get_term_link( (int) $cat, 'hp_listing_category' );
		if ( is_wp_error( $link ) ) {
			return '';
		}
		$base = $link;
	} else {
		return '';
	}

	$paged = max( (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
	if ( $paged > 1 && ctype_digit( $cat ) ) {
		// Old deep page numbers can run past the end of the category: send those to page 1.
		$per = (int) get_option( 'hp_listings_per_page' ) ?: (int) get_option( 'posts_per_page', 10 );
		$q   = new WP_Query(
			array(
				'post_type'      => 'hp_listing',
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => max( 1, $per ),
				'tax_query'      => array( array( 'taxonomy' => 'hp_listing_category', 'terms' => (int) $cat ) ),
			)
		);
		if ( $paged > (int) $q->max_num_pages ) {
			$paged = 1;
		}
	}
	return $paged > 1 ? trailingslashit( $base ) . 'page/' . $paged . '/' : $base;
}

add_action(
	'template_redirect',
	function () {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}
		$target = fga_clean_filter_target();
		if ( $target ) {
			wp_safe_redirect( $target, 301, 'FreeBoatAdverts clean URLs' );
			exit;
		}
	},
	1
);

// Searches and filtered results: keep links followed, keep the page out of the index.
add_filter(
	'the_seo_framework_robots_meta_array',
	function ( $meta, $args = null ) {
		if ( null === $args && ! is_admin() && fga_is_filter_request() ) {
			$meta['noindex'] = 'noindex';
			$meta['follow']  = 'follow';
			unset( $meta['nofollow'] );
		}
		return $meta;
	},
	20,
	2
);

// Breadcrumb schema tidy-up.

/** Cleaned BreadcrumbList, or null when it should be dropped. */
function fga_clean_breadcrumb( array $crumb, $front ) {
	$listings = trailingslashit( home_url( '/listing/' ) );
	$items    = $crumb['itemListElement'] ?? array();
	if ( isset( $items['@type'] ) ) {
		$items = array( $items ); // a single item comes through as an object
	}
	$items = array_values(
		array_filter(
			(array) $items,
			function ( $it ) use ( $listings ) {
				return ! ( isset( $it['item'] ) && trailingslashit( (string) $it['item'] ) === $listings );
			}
		)
	);
	if ( $front || count( $items ) < 2 ) {
		return null;
	}
	foreach ( $items as $n => $it ) {
		$items[ $n ]['position'] = $n + 1;
	}
	$crumb['itemListElement'] = $items;
	return $crumb;
}

add_filter(
	'the_seo_framework_schema_graph_data',
	function ( $graph, $args = null ) {
		$front = null === $args ? is_front_page() : ( empty( $args['id'] ) && empty( $args['tax'] ) && empty( $args['pta'] ) && empty( $args['uid'] ) );
		$out   = array();
		foreach ( $graph as $entity ) {
			if ( is_array( $entity ) && 'BreadcrumbList' === ( $entity['@type'] ?? '' ) ) {
				$entity = fga_clean_breadcrumb( $entity, $front );
				if ( null === $entity ) {
					continue;
				}
			} elseif ( is_array( $entity ) && isset( $entity['breadcrumb'] ) && is_array( $entity['breadcrumb'] ) && 'BreadcrumbList' === ( $entity['breadcrumb']['@type'] ?? '' ) ) {
				$clean = fga_clean_breadcrumb( $entity['breadcrumb'], $front );
				if ( null === $clean ) {
					unset( $entity['breadcrumb'] );
				} else {
					$entity['breadcrumb'] = $clean;
				}
			}
			$out[] = $entity;
		}
		return $out;
	},
	10,
	2
);
