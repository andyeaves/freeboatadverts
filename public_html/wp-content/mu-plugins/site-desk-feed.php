<?php
/**
 * Plugin Name: Desk feed (FreeGunAds / FreeBoatAdverts)
 * Description: Token-guarded JSON for the Mac desktop widget (Übersicht, ~/desk-widget/sites-desk.jsx): new ads, ads to review (the dashboard's Listings badge), photos to check, messages, new members, saved searches, blocked spam messages and (FreeGunAds) Google Search clicks. Every figure is read from the site's own data; nothing is typed in. GET /wp-json/site-desk/v1/feed with "Authorization: Bearer <token>" (or ?token=). Token = option desk_feed_token; the feed answers 404 while it is empty. The same file runs on freegunads.co.uk (in git) and freeboatadverts.com (copy): FreeGunAds-only figures switch on when that site's plugins are present. Added 2026-11-17.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SDF_TZ        = 'Europe/London';  // "today" = UK day; WordPress stores *_gmt columns in UTC
const SDF_GSC_OPT   = 'desk_feed_gsc';  // cached Search Console figures (FreeGunAds only)
const SDF_GSC_HOOK  = 'sdf_refresh_gsc';
const SDF_GSC_FILE  = '/home/web/web/freegunads.co.uk/private/fga-review/gsc.php';

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'site-desk/v1',
			'/feed',
			array(
				'methods'             => 'GET',
				'callback'            => 'sdf_feed',
				'permission_callback' => '__return_true', // token checked inside so a bad token looks like "no such route"
			)
		);
	}
);

function sdf_feed( WP_REST_Request $request ) {
	$expected = (string) get_option( 'desk_feed_token', '' );
	$auth     = (string) $request->get_header( 'authorization' );
	$given    = 0 === stripos( $auth, 'Bearer ' ) ? trim( substr( $auth, 7 ) ) : (string) $request->get_param( 'token' );

	if ( '' === $expected || ! hash_equals( $expected, $given ) ) {
		return new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.', array( 'status' => 404 ) );
	}

	$response = new WP_REST_Response( sdf_build(), 200 );
	$response->header( 'Cache-Control', 'no-store, private' );
	return $response;
}

/** UTC 'Y-m-d H:i:s' for the start of today and of 6 days before today, UK time. */
function sdf_bounds() {
	$today = new DateTime( 'today', new DateTimeZone( SDF_TZ ) );
	$week  = ( clone $today )->modify( '-6 days' );
	$utc   = new DateTimeZone( 'UTC' );
	return array(
		'today' => $today->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		'week'  => $week->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
	);
}

function sdf_build() {
	global $wpdb;
	$b = sdf_bounds();
	$p = $wpdb->posts;
	$c = $wpdb->comments;

	$listings = function ( $since ) use ( $wpdb, $p ) {
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $p WHERE post_type = 'hp_listing' AND post_status = 'publish' AND post_date_gmt >= %s", $since ) );
	};
	$comments = function ( $type, $since ) use ( $wpdb, $c ) {
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $c WHERE comment_type = %s AND comment_date_gmt >= %s", $type, $since ) );
	};
	$members = function ( $since ) use ( $wpdb ) {
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_registered >= %s", $since ) );
	};

	$latest = $wpdb->get_results(
		"SELECT ID, post_title, post_date_gmt FROM $p WHERE post_type = 'hp_listing' AND post_status = 'publish' ORDER BY post_date_gmt DESC LIMIT 5"
	);

	$out = array(
		'generated_at' => gmdate( 'c' ),
		'site'         => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		'live_ads'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $p WHERE post_type = 'hp_listing' AND post_status = 'publish'" ),
		'new_ads'      => array( 'today' => $listings( $b['today'] ), 'week' => $listings( $b['week'] ) ),
		'latest_ads'   => array_map(
			function ( $r ) {
				return array(
					'title'  => html_entity_decode( $r->post_title, ENT_QUOTES ),
					'at'     => gmdate( 'c', strtotime( $r->post_date_gmt . ' UTC' ) ),
					'url'    => get_permalink( $r->ID ),
				);
			},
			$latest
		),
		// "New listing alerts": live ads nobody has opened/checked yet (hivepress-new-listing-alert).
		'unreviewed'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $p l JOIN {$wpdb->postmeta} m ON m.post_id = l.ID AND m.meta_key = '_hp_unviewed' AND m.meta_value = '1' WHERE l.post_type = 'hp_listing' AND l.post_status = 'publish'" ),
		'pending_ads'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $p WHERE post_type = 'hp_listing' AND post_status = 'pending'" ),
		'messages'     => array( 'today' => $comments( 'hp_message', $b['today'] ), 'week' => $comments( 'hp_message', $b['week'] ) ),
		'members'      => array( 'today' => $members( $b['today'] ), 'week' => $members( $b['week'] ) ),
		// Saved searches. Not "today": HivePress rewrites comment_date on every alert run.
		'search_alerts' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $c WHERE comment_type = 'hp_search_alert'" ),
		'favourites_today'    => $comments( 'hp_favorite', $b['today'] ),
		'needs_you'    => null,
		'photos'       => null,
		'blocked_today' => null,
		'gsc'          => null,
	);

	// FreeGunAds: the daily Claude check's "needs your decision" queue (open issues on any non-trash ad).
	if ( defined( 'FGA_RV_OPEN' ) ) {
		$out['needs_you'] = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM $p l JOIN {$wpdb->postmeta} m ON m.post_id = l.ID AND m.meta_key = %s AND m.meta_value = '1' WHERE l.post_type = 'hp_listing' AND l.post_status IN ('publish','pending','draft')", FGA_RV_OPEN )
		);
	}
	// The dashboard's figure (Listings menu badge): FreeGunAds = Needs you + New, waiting for the
	// daily check; FreeBoatAdverts (plugin v1) = ads not opened yet.
	$out['to_review'] = function_exists( 'fga_rv_waiting' )
		? count( fga_rv_needs_you() ) + count( fga_rv_waiting() )
		: $out['unreviewed'];

	if ( function_exists( 'fga_pc_count' ) ) {
		$out['photos'] = fga_pc_count();
	}

	// Messages stopped by block-message-links.php today (lines start "Y-m-d H:i:s |", server time = UTC).
	$log = WP_CONTENT_DIR . '/fga-logs/message-blocks.log';
	if ( is_readable( $log ) ) {
		$out['blocked_today'] = sdf_log_lines_since( $log, $b['today'] );
	}

	$gsc = get_option( SDF_GSC_OPT );
	if ( is_array( $gsc ) ) {
		$out['gsc'] = $gsc;
	}

	return $out;
}

/** Count log lines whose leading timestamp is >= $since. Reads only the tail of the file. */
function sdf_log_lines_since( $file, $since ) {
	$size = filesize( $file );
	$fh   = fopen( $file, 'r' );
	if ( ! $fh ) {
		return null;
	}
	fseek( $fh, max( 0, $size - 512 * 1024 ) );
	$n = 0;
	while ( ( $line = fgets( $fh ) ) !== false ) {
		if ( preg_match( '/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)/', $line, $m ) && $m[1] >= $since ) {
			$n++;
		}
	}
	fclose( $fh );
	return $n;
}

/* ---------------------------------------------------------------------
 * FreeGunAds: Google Search clicks, refreshed every 6 hours by WP-Cron into an option,
 * so the feed never waits on Google. Search Console data runs ~2 days behind.
 * ------------------------------------------------------------------- */
if ( file_exists( SDF_GSC_FILE ) && false !== strpos( home_url(), 'freegunads.co.uk' ) ) {
	add_filter(
		'cron_schedules',
		function ( $s ) {
			$s['sdf_6h'] = array( 'interval' => 6 * HOUR_IN_SECONDS, 'display' => 'Every 6 hours' );
			return $s;
		}
	);
	add_action(
		'init',
		function () {
			if ( ! wp_next_scheduled( SDF_GSC_HOOK ) ) {
				wp_schedule_event( time() + 60, 'sdf_6h', SDF_GSC_HOOK );
			}
		}
	);
	add_action( SDF_GSC_HOOK, 'sdf_refresh_gsc' );
}

function sdf_refresh_gsc() {
	require_once SDF_GSC_FILE;
	try {
		$end   = new DateTime( 'today -1 day', new DateTimeZone( 'UTC' ) );
		$start = ( clone $end )->modify( '-27 days' );
		$rows  = gsc_query( $start->format( 'Y-m-d' ), $end->format( 'Y-m-d' ), array( 'date' ), 100 );
	} catch ( Throwable $e ) {
		error_log( 'site-desk-feed GSC: ' . $e->getMessage() );
		return;
	}
	$by = array();
	foreach ( $rows as $r ) {
		$by[ $r['keys'][0] ] = array( (int) $r['clicks'], (int) $r['impressions'] );
	}
	if ( ! $by ) {
		return;
	}
	ksort( $by );
	$days = array_keys( $by );
	$last = end( $days );                       // latest day Google has finished
	$cut  = gmdate( 'Y-m-d', strtotime( "$last -6 days" ) );
	$prev = gmdate( 'Y-m-d', strtotime( "$last -13 days" ) );
	$sum  = function ( $from, $to, $i ) use ( $by ) {
		$t = 0;
		foreach ( $by as $d => $v ) {
			if ( $d >= $from && $d <= $to ) {
				$t += $v[ $i ];
			}
		}
		return $t;
	};
	update_option(
		SDF_GSC_OPT,
		array(
			'through'          => $last,
			'clicks_last_day'  => $by[ $last ][0],
			'clicks_7d'        => $sum( $cut, $last, 0 ),
			'clicks_prev_7d'   => $sum( $prev, gmdate( 'Y-m-d', strtotime( "$cut -1 day" ) ), 0 ),
			'impressions_7d'   => $sum( $cut, $last, 1 ),
			'daily_clicks'     => array_map( fn( $v ) => $v[0], $by ), // up to 28 days, for a sparkline
			'refreshed_at'     => gmdate( 'c' ),
		),
		false
	);
}
