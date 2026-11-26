<?php
/**
 * Plugin Name: FreeBoatAdverts - Wanted Ads
 * Description: Simple "Wanted" ads (looking to buy). A top-level listing category "Wanted" (term ID in option fga_wanted_term) shown as a gold-star row on the homepage category list (child theme fga_category_chips_html). Posting uses a 4-field form, not the full listing form: the page with the [fga_wanted] shortcode (option fga_wanted_page). The same page lists the member's Wanted ads (Edit / Found it / Delete) and is in the account menu as "My Wanted ads". On posting: (1) the poster gets a HivePress saved search (search alert) for their keywords + type, so the site's hourly alert emails tell them when a match is listed; (2) members who already have a matching for-sale listing get one email + push: "someone is looking for this". Wanted ads are kept out of normal for-sale browsing/search/alerts (only shown in the Wanted category), and HivePress's own edit page redirects to the simple form for them. Log: wp-content/fba-logs/wanted.log. Added 2026-11-01.
 */

defined( 'ABSPATH' ) || exit;

/** Wanted ads a member can post per 24 hours (spam brake). */
define( 'FGA_WANTED_PER_DAY', 3 );
/** Most sellers pinged about one Wanted ad. */
define( 'FGA_WANTED_MAX_PINGS', 10 );

function fga_wanted_term_id() {
	return (int) get_option( 'fga_wanted_term', 0 );
}

function fga_wanted_page_url( $args = [] ) {
	$id = (int) get_option( 'fga_wanted_page', 0 );
	return add_query_arg( $args, $id ? get_permalink( $id ) : home_url( '/' ) );
}

function fga_wanted_browse_url() {
	$link = fga_wanted_term_id() ? get_term_link( fga_wanted_term_id(), 'hp_listing_category' ) : '';
	if ( $link && ! is_wp_error( $link ) ) {
		return $link;
	}
	return add_query_arg( [ '_category' => fga_wanted_term_id(), 's' => '', 'post_type' => 'hp_listing' ], home_url( '/' ) );
}

/** Bright gold star (gradient + darker rim), used for every Wanted icon. */
function fga_wanted_star( $size = 18 ) {
	static $n = 0;
	$g = 'fgaStar' . ( ++$n );
	return '<svg class="fga-goldstar" width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 24 24" aria-hidden="true" style="vertical-align:-0.15em;filter:drop-shadow(0 1px 1px rgba(150,100,0,.35))">'
		. '<defs><linearGradient id="' . $g . '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fff3a0"/><stop offset=".45" stop-color="#ffd21f"/><stop offset="1" stop-color="#f0a500"/></linearGradient></defs>'
		. '<path d="M12 1.8l3.1 6.4 7 1-5.1 4.9 1.2 7L12 17.8l-6.2 3.3 1.2-7L1.9 9.2l7-1z" fill="url(#' . $g . ')" stroke="#c98a00" stroke-width="1.1" stroke-linejoin="round"/>'
		. '<path d="M12 4.6l1.9 3.9" stroke="#fffbe0" stroke-width="1" stroke-linecap="round" opacity=".8"/>'
		. '</svg>';
}

function fga_is_wanted( $post_id ) {
	$t = fga_wanted_term_id();
	return $t && has_term( $t, 'hp_listing_category', (int) $post_id );
}

/** Top-level categories offered as "Type" on the form. */
function fga_wanted_types() {
	$out = [];
	foreach ( get_terms( [ 'taxonomy' => 'hp_listing_category', 'parent' => 0, 'hide_empty' => false, 'exclude' => [ fga_wanted_term_id() ] ] ) as $t ) {
		$out[ $t->term_id ] = $t->name;
	}
	uksort( $out, fn( $a, $b ) => (int) get_term_meta( $a, 'hp_sort_order', true ) <=> (int) get_term_meta( $b, 'hp_sort_order', true ) ?: strcmp( $out[ $a ], $out[ $b ] ) );
	return $out;
}

function fga_wanted_log( $line ) {
	$dir = WP_CONTENT_DIR . '/fba-logs';
	if ( ! is_dir( $dir ) ) {
		wp_mkdir_p( $dir );
	}
	@file_put_contents( $dir . '/wanted.log', '[' . current_time( 'mysql' ) . "] {$line}\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore
}

// ---------------------------------------------------------------------
// Keep Wanted ads out of everything except the Wanted category itself:
// homepage feed, other categories, keyword search, other members' saved
// search alerts, related listings. Single pages, a member's own listings
// (author queries) and admin are left alone.
// ---------------------------------------------------------------------
add_action( 'pre_get_posts', function ( $q ) {
	$term = fga_wanted_term_id();
	if ( ! $term || is_admin() || ! in_array( 'hp_listing', (array) $q->get( 'post_type' ), true ) ) {
		return;
	}
	if ( $q->is_singular() || $q->get( 'p' ) || $q->get( 'name' ) || $q->get( 'post__in' ) || $q->get( 'author' ) || $q->get( 'author__in' ) || $q->get( 'fga_wanted_all' ) ) {
		return;
	}
	if ( (int) $q->get( 'hp_listing_category' ) === $term ) {
		return;
	}
	$tax = (array) $q->get( 'tax_query' );
	$hit = false;
	array_walk_recursive( $tax, function ( $v, $k ) use ( $term, &$hit ) {
		if ( 'terms' === $k && (int) $v === $term ) {
			$hit = true;
		}
	} );
	foreach ( $tax as $c ) {
		if ( is_array( $c ) && isset( $c['terms'] ) && in_array( $term, array_map( 'intval', (array) $c['terms'] ), true ) ) {
			$hit = true;
		}
	}
	if ( $hit || ( $q->is_main_query() && ( absint( $_GET['_category'] ?? 0 ) === $term || ( is_tax( 'hp_listing_category' ) && get_queried_object_id() === $term ) ) ) ) {
		return;
	}
	$tax[] = [ 'taxonomy' => 'hp_listing_category', 'terms' => [ $term ], 'operator' => 'NOT IN' ];
	$q->set( 'tax_query', $tax );
}, 20 );

// Normal listing form: no "Wanted" category (that goes through the simple form).
foreach ( [ 'listing_submit', 'listing_update', 'listing_submit_details' ] as $fga_f ) {
	add_filter( "hivepress/v1/forms/{$fga_f}", function ( $form ) {
		if ( isset( $form['fields']['categories'] ) && fga_wanted_term_id() ) {
			$form['fields']['categories']['option_args']['exclude'] = [ fga_wanted_term_id() ];
		}
		return $form;
	}, 1000 );
}
unset( $fga_f );

// HivePress edit page for a Wanted ad -> the simple form.
add_action( 'template_redirect', function () {
	if ( ! is_user_logged_in() || ! function_exists( 'hivepress' ) ) {
		return;
	}
	$route = hivepress()->router->get_current_route_name();
	if ( 'listing_edit_page' === $route ) {
		$id = absint( hivepress()->request->get_param( 'listing_id' ) );
		if ( $id && fga_is_wanted( $id ) ) {
			wp_safe_redirect( fga_wanted_page_url( [ 'edit' => $id ] ) );
			exit;
		}
	}
}, 5 );

// Never auto-post Wanted ads to Facebook: take Blog2Social's auto-post
// (transition_post_status, priority 9999) off for just this publish, and put
// it back straight after.
add_action( 'transition_post_status', function ( $new, $old, $post ) {
	if ( 'publish' !== $new || 'publish' === $old || ! $post || 'hp_listing' !== $post->post_type || ! fga_is_wanted( $post->ID ) ) {
		return;
	}
	global $wp_filter, $fga_b2s_removed;
	$fga_b2s_removed = [];
	foreach ( $wp_filter['transition_post_status']->callbacks[9999] ?? [] as $cb ) {
		if ( is_array( $cb['function'] ) && is_object( $cb['function'][0] ) && 'B2S_Loader' === get_class( $cb['function'][0] ) ) {
			remove_action( 'transition_post_status', $cb['function'], 9999 );
			$fga_b2s_removed[] = $cb['function'];
		}
	}
	if ( $fga_b2s_removed ) {
		fga_wanted_log( "blocked Blog2Social auto-post for wanted {$post->ID}" );
	}
}, 9990, 3 );

add_action( 'transition_post_status', function () {
	global $fga_b2s_removed;
	foreach ( (array) $fga_b2s_removed as $fn ) {
		add_action( 'transition_post_status', $fn, 9999, 3 );
	}
	$fga_b2s_removed = [];
}, 10001, 0 );

// Account menu: "My Wanted ads".
add_filter( 'hivepress/v1/menus/user_account', function ( $menu ) {
	if ( get_option( 'fga_wanted_page' ) ) {
		$menu['items']['fga_wanted'] = [
			'label'  => 'My Wanted ads',
			'url'    => fga_wanted_page_url(),
			'_order' => 22,
		];
	}
	return $menu;
} );

// ---------------------------------------------------------------------
// Display: gold Wanted label, "Budget" before the price, "- Wanted" title,
// "Post a Wanted ad" banner on the Wanted category results.
// ---------------------------------------------------------------------
add_filter( 'body_class', function ( $classes ) {
	if ( is_singular( 'hp_listing' ) && fga_is_wanted( get_queried_object_id() ) ) {
		$classes[] = 'fga-wanted-listing';
	}
	return $classes;
} );

add_action( 'wp_head', function () {
	?>
<style id="fga-wanted-css">
.fga-catlist__icon svg.fga-goldstar{width:24px;height:24px}
.fga-catlist__row--wanted .fga-catlist__icon{background:#fff4c7}
.fga-catlist__row--wanted .fga-catlist__name{font-weight:700}
.hp-listing__category a[href*="/listing-category/wanted/"]{background:#d4a017;color:#fff!important;font-weight:700;padding:1px 7px;border-radius:3px}
.hp-listing--view-block:has(a[href*="/listing-category/wanted/"]) .hp-listing__attribute--pricegbp::before,
body.fga-wanted-listing [data-block="listing_attributes_primary"] .hp-listing__attribute--pricegbp::before{content:"Budget ";font-weight:400}
.fga-wanted-cta{display:flex;flex-wrap:wrap;gap:.6em 1em;align-items:center;justify-content:space-between;background:#fdf6e3;border:1px solid #ecd9a0;border-radius:6px;padding:.8em 1em;margin:0 0 1.2em}
.fga-wanted-cta p{margin:0}
.fga-wanted-form{max-width:560px}
.fga-wanted-form label{display:block;font-weight:600;margin:1em 0 .3em}
.fga-wanted-form .fga-hint{font-size:.85em;opacity:.7;margin:.25em 0 0}
.fga-wanted-form input[type=text],.fga-wanted-form input[type=number],.fga-wanted-form select,.fga-wanted-form textarea{width:100%}
.fga-wanted-form button{margin-top:1.2em}
.fga-wanted-msg{padding:.8em 1em;border-radius:6px;margin:0 0 1em;background:#e8f5e9}
.fga-wanted-msg--err{background:#fdecea}
.fga-wanted-mine{margin-top:2.5em}
.fga-wanted-mine li{margin:.5em 0}
.fga-wanted-mine form{display:inline}
.fga-wanted-mine li{padding:.6em 0;border-bottom:1px solid rgba(0,0,0,.08)}
.fga-wanted-row{display:flex;flex-wrap:wrap;gap:.4em;align-items:center;margin-top:.4em}
.fga-wanted-row .button,.fga-wanted-mine button{font-size:.85em;padding:.35em .8em;margin:0}
.fga-alert-state{font-size:.85em;font-weight:600;margin-right:.3em}
.fga-alert-state--on{color:#1b7f3b}.fga-alert-state--off{color:#999}
</style>
	<?php
}, 20 );

add_filter( 'the_seo_framework_title_from_generation', function ( $title, $args ) {
	$id = isset( $args['id'] ) ? (int) $args['id'] : ( is_singular( 'hp_listing' ) ? get_queried_object_id() : 0 );
	if ( $id && 'hp_listing' === get_post_type( $id ) && fga_is_wanted( $id ) ) {
		$title = preg_replace( '/ - [^-]*For Sale( UK)?$/', '', $title ); // already starts "Wanted: "
	}
	return $title;
}, 20, 2 );

function fga_wanted_cta_html() {
	return '<div class="fga-wanted-cta"><p>' . fga_wanted_star( 20 ) . ' <strong>Looking for something?</strong> Post a free Wanted ad in 30 seconds. Sellers with a match get told, and you get an email when one is listed.</p>'
		. '<a class="button button--primary alt" href="' . esc_url( fga_wanted_page_url() ) . '">Post a Wanted ad</a></div>';
}

foreach ( [ 'listings_view_page', 'listing_category_view_page' ] as $fga_t ) {
	add_filter( "hivepress/v1/templates/{$fga_t}", function ( $args ) {
		$term    = fga_wanted_term_id();
		$current = is_tax( 'hp_listing_category' ) ? get_queried_object_id() : absint( $_GET['_category'] ?? 0 );
		if ( $term && $current === $term ) {
			$args = \HivePress\Helpers\merge_trees( $args, [
				'blocks' => [
					'page_header' => [
						'blocks' => [
							'fga_wanted_cta' => [
								'type'    => 'content',
								'content' => fga_wanted_cta_html(),
								'_order'  => 16,
							],
						],
					],
				],
			] );
		}
		return $args;
	}, 1000 );
}
unset( $fga_t );

// ---------------------------------------------------------------------
// The form: [fga_wanted]
// ---------------------------------------------------------------------
add_shortcode( 'fga_wanted', 'fga_wanted_shortcode' );

/** Signed one-click link to stop "someone is looking for" emails. */
function fga_wanted_pings_off_url( $uid ) {
	return fga_wanted_page_url( [ 'fga_pings_off' => (int) $uid, 'k' => substr( wp_hash( 'fga_pings_off|' . (int) $uid ), 0, 20 ) ] );
}

add_action( 'template_redirect', function () {
	if ( empty( $_GET['fga_pings_off'] ) ) {
		return;
	}
	$uid = absint( $_GET['fga_pings_off'] );
	if ( $uid && hash_equals( substr( wp_hash( 'fga_pings_off|' . $uid ), 0, 20 ), (string) ( $_GET['k'] ?? '' ) ) ) {
		update_user_meta( $uid, 'fga_wanted_pings_off', 1 );
		fga_wanted_log( "user {$uid} turned off seller pings (email link)" );
		wp_safe_redirect( fga_wanted_page_url( [ 'msg' => 'pings_off' ] ) );
		exit;
	}
}, 1 );

/** Handles POSTs early so we can redirect (post/redirect/get). */
add_action( 'template_redirect', function () {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['fga_wanted_action'] ) ) {
		return;
	}
	if ( ! is_user_logged_in() || ! wp_verify_nonce( $_POST['_fga_wanted'] ?? '', 'fga_wanted' ) ) {
		wp_safe_redirect( fga_wanted_page_url( [ 'msg' => 'expired' ] ) );
		exit;
	}
	$uid    = get_current_user_id();
	$action = sanitize_key( $_POST['fga_wanted_action'] );
	$id     = absint( $_POST['id'] ?? 0 );

	if ( in_array( $action, [ 'pings_on', 'pings_off' ], true ) ) {
		'pings_off' === $action ? update_user_meta( $uid, 'fga_wanted_pings_off', 1 ) : delete_user_meta( $uid, 'fga_wanted_pings_off' );
		wp_safe_redirect( fga_wanted_page_url( [ 'msg' => $action ] ) );
		exit;
	}

	if ( in_array( $action, [ 'alert_on', 'alert_off' ], true ) ) {
		$post = get_post( $id );
		if ( $post && (int) $post->post_author === $uid && fga_is_wanted( $id ) ) {
			if ( 'alert_off' === $action ) {
				fga_wanted_remove_alert( $id );
				update_post_meta( $id, 'fga_wanted_alert_off', 1 );
				$msg = 'alert_off';
			} else {
				delete_post_meta( $id, 'fga_wanted_alert_off' );
				$msg = fga_wanted_sync_alert( $id, $uid, (string) get_post_meta( $id, 'fga_wanted_kw', true ), (int) get_post_meta( $id, 'fga_wanted_type', true ) ) ? 'alert_on' : 'alert_full';
			}
			fga_wanted_log( "{$action} wanted {$id} by user {$uid}" );
		}
		wp_safe_redirect( fga_wanted_page_url( [ 'msg' => $msg ?? '' ] ) );
		exit;
	}

	if ( in_array( $action, [ 'found', 'delete' ], true ) ) {
		$post = get_post( $id );
		if ( $post && (int) $post->post_author === $uid && fga_is_wanted( $id ) ) {
			fga_wanted_remove_alert( $id );
			if ( 'found' === $action ) {
				update_post_meta( $id, 'hp_sold', '1' );
			} else {
				wp_trash_post( $id );
			}
			fga_wanted_log( "{$action} wanted {$id} by user {$uid}" );
		}
		wp_safe_redirect( fga_wanted_page_url( [ 'msg' => $action ] ) );
		exit;
	}

	if ( 'save' !== $action ) {
		return;
	}

	$kw      = trim( sanitize_text_field( wp_unslash( $_POST['kw'] ?? '' ) ) );
	$kw      = preg_replace( '/^wanted:?\s*/i', '', $kw );
	$type    = absint( $_POST['type'] ?? 0 );
	$budget  = (float) str_replace( [ '£', ',' ], '', (string) wp_unslash( $_POST['budget'] ?? '' ) );
	$details = trim( sanitize_textarea_field( wp_unslash( $_POST['details'] ?? '' ) ) );

	$back = [ 'kw' => rawurlencode( $kw ), 'type' => $type, 'budget' => $budget ?: '', 'edit' => $id ?: '' ];
	if ( mb_strlen( $kw ) < 3 || mb_strlen( $kw ) > 80 ) {
		wp_safe_redirect( fga_wanted_page_url( $back + [ 'msg' => 'kw' ] ) );
		exit;
	}
	if ( $type && ! isset( fga_wanted_types()[ $type ] ) ) {
		$type = 0;
	}
	$details = mb_substr( $details, 0, 2000 );

	if ( $id ) {
		$post = get_post( $id );
		if ( ! $post || (int) $post->post_author !== $uid || ! fga_is_wanted( $id ) ) {
			wp_safe_redirect( fga_wanted_page_url() );
			exit;
		}
		wp_update_post( [ 'ID' => $id, 'post_title' => 'Wanted: ' . $kw, 'post_content' => $details ] );
	} else {
		$recent = get_posts( [
			'post_type'      => 'hp_listing',
			'post_status'    => [ 'publish', 'draft', 'trash' ],
			'author'         => $uid,
			'fields'         => 'ids',
			'posts_per_page' => FGA_WANTED_PER_DAY,
			'date_query'     => [ [ 'after' => '24 hours ago' ] ],
			'tax_query'      => [ [ 'taxonomy' => 'hp_listing_category', 'terms' => [ fga_wanted_term_id() ] ] ],
		] );
		if ( count( $recent ) >= FGA_WANTED_PER_DAY ) {
			wp_safe_redirect( fga_wanted_page_url( $back + [ 'msg' => 'limit' ] ) );
			exit;
		}
		// Draft first so the Wanted category is already set when it goes live
		// (the Blog2Social block below keys off the category).
		$id = wp_insert_post( [
			'post_type'    => 'hp_listing',
			'post_status'  => 'draft',
			'post_author'  => $uid,
			'post_title'   => 'Wanted: ' . $kw,
			'post_content' => $details,
		], true );
		if ( is_wp_error( $id ) ) {
			wp_safe_redirect( fga_wanted_page_url( $back + [ 'msg' => 'error' ] ) );
			exit;
		}
		wp_set_object_terms( $id, [ fga_wanted_term_id() ], 'hp_listing_category' );
		wp_update_post( [ 'ID' => $id, 'post_status' => 'publish' ] );
		fga_wanted_link_vendor( $id, $uid );
		wp_schedule_single_event( time(), 'fga_wanted_ping_sellers', [ (int) $id ] );
	}

	update_post_meta( $id, 'fga_wanted_kw', $kw );
	update_post_meta( $id, 'fga_wanted_type', $type );
	if ( $budget > 0 ) {
		update_post_meta( $id, 'hp_pricegbp', round( $budget, 2 ) );
	} else {
		delete_post_meta( $id, 'hp_pricegbp' );
	}
	update_post_meta( $id, '_tsf_title_no_blogname', 1 );

	$alert_ok = get_post_meta( $id, 'fga_wanted_alert_off', true ) ? true : fga_wanted_sync_alert( $id, $uid, $kw, $type );
	clean_post_cache( $id );
	fga_wanted_log( "saved wanted {$id} by user {$uid}: {$kw}" . ( $type ? " (type {$type})" : '' ) . ( $alert_ok ? '' : ' [no alert: user at 10 alerts]' ) );

	wp_safe_redirect( fga_wanted_page_url( [ 'msg' => $alert_ok ? 'saved' : 'saved_noalert', 'id' => $id ] ) );
	exit;
}, 1 );

/** Link the listing to the member's seller profile, creating it like HivePress does on first listing. */
function fga_wanted_link_vendor( $listing_id, $uid ) {
	if ( ! class_exists( '\HivePress\Models\Vendor' ) ) {
		return;
	}
	$vendor = \HivePress\Models\Vendor::query()->filter( [ 'status' => [ 'auto-draft', 'draft', 'publish' ], 'user' => $uid ] )->get_first();
	if ( ! $vendor ) {
		$user   = \HivePress\Models\User::query()->get_by_id( $uid );
		$vendor = ( new \HivePress\Models\Vendor() )->fill( [
			'name'        => $user->get_display_name(),
			'description' => $user->get_description(),
			'slug'        => $user->get_username(),
			'status'      => 'publish',
			'image'       => $user->get_image__id(),
			'user'        => $uid,
		] );
		if ( ! $vendor->save( [ 'name', 'description', 'slug', 'status', 'image', 'user' ] ) ) {
			return;
		}
	} elseif ( 'publish' !== $vendor->get_status() ) {
		$vendor->set_status( 'publish' )->save_status();
	}
	wp_update_post( [ 'ID' => $listing_id, 'post_parent' => $vendor->get_id() ] );
}

/** The poster's saved search, so HivePress's hourly alert emails them on a match. */
function fga_wanted_sync_alert( $listing_id, $uid, $kw, $type ) {
	if ( ! class_exists( '\HivePress\Models\Search_Alert' ) || ! function_exists( 'hivepress' ) || ! is_object( hivepress()->search_alert ) ) {
		return false;
	}
	fga_wanted_remove_alert( $listing_id );

	$params = [ 'post_type' => 'hp_listing', 's' => $kw ];
	if ( $type ) {
		$params['_category'] = $type;
	}
	ksort( $params );
	$key = hivepress()->search_alert->get_alert_key( $params );

	$alert = \HivePress\Models\Search_Alert::query()->filter( [ 'key' => $key, 'user' => $uid ] )->get_first();
	if ( ! $alert ) {
		if ( \HivePress\Models\Search_Alert::query()->filter( [ 'user' => $uid ] )->get_count() >= 10 ) {
			return false;
		}
		$alert = ( new \HivePress\Models\Search_Alert() )->fill( [
			'query'    => $kw,
			'key'      => $key,
			'params'   => $params,
			'category' => $type ?: null,
			'user'     => $uid,
		] );
		// Only listings posted from now on; current matches are shown on screen.
		$alert->set_found_time( time() );
		if ( ! $alert->save() ) {
			return false;
		}
	}
	update_post_meta( $listing_id, 'fga_wanted_alert', $alert->get_id() );
	return true;
}

function fga_wanted_remove_alert( $listing_id ) {
	$alert_id = (int) get_post_meta( $listing_id, 'fga_wanted_alert', true );
	if ( $alert_id && class_exists( '\HivePress\Models\Search_Alert' ) ) {
		$alert = \HivePress\Models\Search_Alert::query()->get_by_id( $alert_id );
		if ( $alert ) {
			$alert->delete();
		}
	}
	delete_post_meta( $listing_id, 'fga_wanted_alert' );
}

// HivePress's own "new listings match your search" email has no way out;
// add where to manage / stop alerts.
add_filter( 'hivepress/v1/emails/listing_find', function ( $args ) {
	if ( isset( $args['body'] ) && function_exists( 'hivepress' ) ) {
		$args['body'] .= '<p style="font-size:13px;color:#777">To stop or change these emails, go to <a href="' . esc_url( hivepress()->router->get_url( 'search_alerts_view_page' ) ) . '">Account &gt; Search Alerts</a>'
			. ( get_option( 'fga_wanted_page' ) ? ' or <a href="' . esc_url( fga_wanted_page_url() ) . '">My Wanted ads</a>' : '' ) . '.</p>';
	}
	return $args;
} );

// Trashed/deleted from admin or "My listings": drop the saved search too.
add_action( 'wp_trash_post', function ( $id ) {
	if ( 'hp_listing' === get_post_type( $id ) ) {
		fga_wanted_remove_alert( $id );
	}
} );

/** For-sale listings matching a Wanted ad (live, not sold, not the poster's). */
function fga_wanted_matches( $kw, $type, $exclude_author = 0, $limit = 30 ) {
	$args = [
		'post_type'      => 'hp_listing',
		'post_status'    => 'publish',
		's'              => $kw,
		'posts_per_page' => $limit,
		'orderby'        => 'date',
		'order'          => 'DESC',
		'meta_query'     => [
			'relation' => 'OR',
			[ 'key' => 'hp_sold', 'compare' => 'NOT EXISTS' ],
			[ 'key' => 'hp_sold', 'value' => '1', 'compare' => '!=' ],
		],
		'tax_query'      => [ [ 'taxonomy' => 'hp_listing_category', 'terms' => [ fga_wanted_term_id() ], 'operator' => 'NOT IN' ] ],
		'fga_wanted_all' => true,
	];
	if ( $type ) {
		$args['tax_query'][] = [ 'taxonomy' => 'hp_listing_category', 'terms' => [ $type ] ];
	}
	if ( $exclude_author ) {
		$args['author__not_in'] = [ (int) $exclude_author ];
	}
	return get_posts( $args );
}

add_action( 'fga_wanted_ping_sellers', function ( $wanted_id ) {
	$w = get_post( $wanted_id );
	if ( ! $w || 'publish' !== $w->post_status || get_post_meta( $wanted_id, '_fga_wanted_pinged', true ) ) {
		return;
	}
	update_post_meta( $wanted_id, '_fga_wanted_pinged', current_time( 'mysql' ) );

	$kw     = (string) get_post_meta( $wanted_id, 'fga_wanted_kw', true );
	$type   = (int) get_post_meta( $wanted_id, 'fga_wanted_type', true );
	$budget = get_post_meta( $wanted_id, 'hp_pricegbp', true );
	$url    = get_permalink( $w );

	$by_seller = [];
	foreach ( fga_wanted_matches( $kw, $type, $w->post_author ) as $l ) {
		$by_seller[ (int) $l->post_author ][] = $l;
	}
	$by_seller = array_slice( $by_seller, 0, FGA_WANTED_MAX_PINGS, true );

	foreach ( $by_seller as $seller_id => $listings ) {
		$user = get_userdata( $seller_id );
		if ( ! $user || get_user_meta( $seller_id, 'fga_wanted_pings_off', true ) || ( defined( 'FGA_SPAM_FLAG_META' ) && get_user_meta( $seller_id, FGA_SPAM_FLAG_META, true ) ) ) {
			continue;
		}
		$yours = implode( "\n", array_map( fn( $l ) => '- ' . $l->post_title . ' ' . get_permalink( $l ), $listings ) );

		if ( $user->user_email && ! ( defined( 'FGA_BOUNCE_META_KEY' ) && get_user_meta( $seller_id, FGA_BOUNCE_META_KEY, true ) ) ) {
			$name = $user->first_name ?: $user->display_name;
			wp_mail(
				$user->user_email,
				'Someone is looking for: ' . $kw,
				"Hi {$name},\n\n"
				. "A member has just posted a Wanted ad on Free Boat Adverts that may match something you have listed.\n\n"
				. "They're looking for: {$kw}" . ( '' !== (string) $budget ? ' (budget £' . number_format( (float) $budget, 2 ) . ')' : '' ) . "\n{$url}\n\n"
				. "Your listing:\n{$yours}\n\n"
				. "If it's a match, open their Wanted ad and send them a message through the site.\n\n"
				. "Free Boat Adverts\n" . home_url( '/' ) . "\n\n"
				. "Don't want these emails? Turn them off with one click:\n" . fga_wanted_pings_off_url( $seller_id )
			);
		}
		if ( function_exists( 'fga_push_queue' ) ) {
			fga_push_queue( $seller_id, [
				'title' => 'Someone is looking for: ' . $kw,
				'body'  => 'You may have a match. Tap to see their Wanted ad.',
				'url'   => $url,
				'tag'   => 'fga-wanted-' . $wanted_id,
			] );
		}
		fga_wanted_log( "wanted {$wanted_id} pinged seller {$seller_id} (" . implode( ',', wp_list_pluck( $listings, 'ID' ) ) . ')' );
	}
} );

function fga_wanted_shortcode() {
	$msgs = [
		'saved'         => [ 'ok', 'Your Wanted ad is live. We\'ll email you when a matching item is listed (it\'s saved under Account > Search Alerts), and sellers who already have one have been told.' ],
		'saved_noalert' => [ 'ok', 'Your Wanted ad is live. You already have 10 search alerts, so no email alert was added: delete one under Account > Search Alerts to get alerts for this.' ],
		'found'         => [ 'ok', 'Great, marked as found. It no longer shows and the alert is off.' ],
		'delete'        => [ 'ok', 'Wanted ad deleted.' ],
		'alert_on'      => [ 'ok', 'Email alerts are on for that Wanted ad.' ],
		'alert_off'     => [ 'ok', 'Email alerts are off for that Wanted ad. The ad stays live.' ],
		'alert_full'    => [ 'err', 'You already have 10 search alerts. Delete one under Account > Search Alerts first.' ],
		'pings_on'      => [ 'ok', 'We\'ll tell you when someone wants something you\'re selling.' ],
		'pings_off'     => [ 'ok', 'Done. We won\'t email you when someone wants something you\'re selling.' ],
		'kw'            => [ 'err', 'Please say what you\'re looking for (3 to 80 characters).' ],
		'limit'         => [ 'err', 'You can post up to ' . FGA_WANTED_PER_DAY . ' Wanted ads a day. Please try again tomorrow.' ],
		'expired'       => [ 'err', 'That form expired. Please try again.' ],
		'error'         => [ 'err', 'Sorry, something went wrong. Please try again.' ],
	];
	$out = '';
	$msg = sanitize_key( $_GET['msg'] ?? '' );
	if ( isset( $msgs[ $msg ] ) ) {
		$out .= '<div class="fga-wanted-msg' . ( 'err' === $msgs[ $msg ][0] ? ' fga-wanted-msg--err' : '' ) . '">' . esc_html( $msgs[ $msg ][1] ) . '</div>';
	}

	if ( ! is_user_logged_in() ) {
		return $out . '<p>Tell other members what you\'re looking for. It\'s free and takes 30 seconds. Sellers with a match get told, and you get an email when one is listed.</p>'
			. '<p><a class="button button--primary alt" href="#user_login_modal">Log in or register to post</a></p>'
			. '<p><a href="' . esc_url( fga_wanted_browse_url() ) . '">Browse Wanted ads</a></p>';
	}

	$uid = get_current_user_id();

	// Just saved: show items already on the site.
	if ( 'saved' === substr( $msg, 0, 5 ) && ( $sid = absint( $_GET['id'] ?? 0 ) ) && (int) get_post_field( 'post_author', $sid ) === $uid ) {
		$m = fga_wanted_matches( (string) get_post_meta( $sid, 'fga_wanted_kw', true ), (int) get_post_meta( $sid, 'fga_wanted_type', true ), $uid, 6 );
		if ( $m ) {
			$out .= '<h3>Already listed that might match</h3><ul>';
			foreach ( $m as $l ) {
				$out .= '<li><a href="' . esc_url( get_permalink( $l ) ) . '">' . esc_html( $l->post_title ) . '</a></li>';
			}
			$out .= '</ul>';
		}
		$out .= '<p><a href="' . esc_url( get_permalink( $sid ) ) . '">View your Wanted ad</a> &middot; <a href="' . esc_url( fga_wanted_page_url() ) . '">Post another</a></p>';
	}

	// Values: editing, or bounced back with an error, or blank.
	$edit = absint( $_GET['edit'] ?? 0 );
	$v    = [ 'kw' => '', 'type' => 0, 'budget' => '', 'details' => '' ];
	if ( $edit && (int) get_post_field( 'post_author', $edit ) === $uid && fga_is_wanted( $edit ) ) {
		$v = [
			'kw'      => (string) get_post_meta( $edit, 'fga_wanted_kw', true ),
			'type'    => (int) get_post_meta( $edit, 'fga_wanted_type', true ),
			'budget'  => (string) get_post_meta( $edit, 'hp_pricegbp', true ),
			'details' => (string) get_post_field( 'post_content', $edit ),
		];
	} else {
		$edit = 0;
	}
	if ( isset( $_GET['kw'] ) ) {
		$v['kw']     = sanitize_text_field( rawurldecode( wp_unslash( $_GET['kw'] ) ) );
		$v['type']   = absint( $_GET['type'] ?? 0 );
		$v['budget'] = sanitize_text_field( wp_unslash( $_GET['budget'] ?? '' ) );
	}

	$opts = '<option value="0">Any</option>';
	foreach ( fga_wanted_types() as $id => $name ) {
		$opts .= '<option value="' . (int) $id . '"' . selected( $v['type'], $id, false ) . '>' . esc_html( $name ) . '</option>';
	}

	$out .= '<form method="post" class="fga-wanted-form">'
		. wp_nonce_field( 'fga_wanted', '_fga_wanted', true, false )
		. '<input type="hidden" name="fga_wanted_action" value="save"><input type="hidden" name="id" value="' . (int) $edit . '">'
		. '<label for="fga-kw">What are you looking for?</label>'
		. '<input type="text" id="fga-kw" name="kw" required minlength="3" maxlength="80" placeholder="e.g. Bavaria 38 or Westerly Centaur" value="' . esc_attr( $v['kw'] ) . '">'
		. '<p class="fga-hint">Make and model works best. We use these words to find matches.</p>'
		. '<label for="fga-type">Type</label><select id="fga-type" name="type">' . $opts . '</select>'
		. '<label for="fga-budget">Budget £ <span class="fga-hint">(optional)</span></label>'
		. '<input type="number" id="fga-budget" name="budget" min="0" step="1" inputmode="numeric" value="' . esc_attr( $v['budget'] ) . '">'
		. '<label for="fga-details">Anything else? <span class="fga-hint">(optional)</span></label>'
		. '<textarea id="fga-details" name="details" rows="4" maxlength="2000" placeholder="Length, age, where you would keep it, how far you can travel...">' . esc_textarea( $v['details'] ) . '</textarea>'
		. '<button type="submit" class="button button--primary alt">' . ( $edit ? 'Save changes' : 'Post Wanted ad' ) . '</button>'
		. ( $edit ? ' <a href="' . esc_url( fga_wanted_page_url() ) . '">Cancel</a>' : '' )
		. '</form>';

	$mine = get_posts( [
		'post_type'      => 'hp_listing',
		'post_status'    => 'publish',
		'author'         => $uid,
		'posts_per_page' => 20,
		'tax_query'      => [ [ 'taxonomy' => 'hp_listing_category', 'terms' => [ fga_wanted_term_id() ] ] ],
		'meta_query'     => [
			'relation' => 'OR',
			[ 'key' => 'hp_sold', 'compare' => 'NOT EXISTS' ],
			[ 'key' => 'hp_sold', 'value' => '1', 'compare' => '!=' ],
		],
	] );
	if ( $mine ) {
		$nonce = wp_nonce_field( 'fga_wanted', '_fga_wanted', true, false );
		$out  .= '<div class="fga-wanted-mine"><h3>My Wanted ads</h3><ul>';
		foreach ( $mine as $p ) {
			$btn = fn( $a, $label, $confirm = '' ) => '<form method="post"' . ( $confirm ? ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\')"' : '' ) . '>' . $nonce
				. '<input type="hidden" name="fga_wanted_action" value="' . $a . '"><input type="hidden" name="id" value="' . (int) $p->ID . '">'
				. '<button type="submit" class="button">' . $label . '</button></form>';
			$on   = (bool) get_post_meta( $p->ID, 'fga_wanted_alert', true );
			$out .= '<li><a href="' . esc_url( get_permalink( $p ) ) . '">' . esc_html( $p->post_title ) . '</a>'
				. '<div class="fga-wanted-row">'
				. '<span class="fga-alert-state fga-alert-state--' . ( $on ? 'on' : 'off' ) . '">Email alerts: ' . ( $on ? 'On' : 'Off' ) . '</span>'
				. $btn( $on ? 'alert_off' : 'alert_on', $on ? 'Turn off' : 'Turn on' )
				. ' <a class="button" href="' . esc_url( fga_wanted_page_url( [ 'edit' => $p->ID ] ) ) . '">Edit</a>'
				. $btn( 'found', 'Found it' )
				. $btn( 'delete', 'Delete', 'Delete this Wanted ad?' )
				. '</div></li>';
		}
		$out .= '</ul><p class="fga-hint">With alerts on, we email you when a matching item is listed. <strong>Found it</strong> hides the ad and stops the alerts.</p></div>';
	}

	$off  = (bool) get_user_meta( $uid, 'fga_wanted_pings_off', true );
	$out .= '<div class="fga-wanted-mine"><h3>When someone wants what you\'re selling</h3>'
		. '<p>' . ( $off ? 'We <strong>won\'t</strong> email you when a member posts a Wanted ad matching one of your listings.' : 'We email you when a member posts a Wanted ad matching one of your listings.' ) . '</p>'
		. '<form method="post">' . wp_nonce_field( 'fga_wanted', '_fga_wanted', true, false )
		. '<input type="hidden" name="fga_wanted_action" value="' . ( $off ? 'pings_on' : 'pings_off' ) . '">'
		. '<button type="submit" class="button">' . ( $off ? 'Turn these emails on' : 'Turn these emails off' ) . '</button></form></div>';

	return $out;
}
