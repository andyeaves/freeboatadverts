<?php
/**
 * Plugin Name: HivePress New Listing Alert
 * Description: Review queue for listings. New ads are flagged until checked. A daily Claude check (private/fba-review/run.sh) writes better Google titles, descriptions and photo alt text straight away (with Undo), and queues anything needing a human decision (prohibited items, scams, wrong category, duplicates, sold) with the reason and one-click fixes. Shown as a dashboard widget and a badge on the Listings menu.
 * Version: 2.0
 * Author: Andrew
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HPNLA_META_KEY', '_hp_unviewed' );
define( 'HPNLA_POST_TYPE', 'hp_listing' );
define( 'FGA_RV_META', '_fga_review' );       // [ 'checked' => ts, 'issues' => [ [ key, type, why, cat?, dup? ] ] ]
define( 'FGA_RV_OPEN', '_fga_review_open' );  // 1 while there are open issues (for querying)
define( 'FGA_RV_LOG', '_fga_auto_log' );      // [ [ at, field, old, new, why, undone ] ]
define( 'FGA_RV_LOG_AT', '_fga_auto_at' );    // timestamp of latest automatic change (for querying)
define( 'FGA_SEO_NAME', '_fga_seo_name' );    // Google title body, before " - For Sale"
define( 'FGA_SEO_DESC', '_fga_seo_desc' );    // Google description

/* ---------------------------------------------------------------------
 * 1. Flag a listing as new the moment it is published; re-check on seller edits.
 * ------------------------------------------------------------------- */
add_action(
	'transition_post_status',
	function ( $new_status, $old_status, $post ) {
		if ( $post->post_type === HPNLA_POST_TYPE && 'publish' === $new_status && 'publish' !== $old_status ) {
			update_post_meta( $post->ID, HPNLA_META_KEY, 1 );
		}
	},
	10,
	3
);

/* Opening a listing in wp-admin still counts as "seen". */
add_action(
	'load-post.php',
	function () {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		if ( $post_id && HPNLA_POST_TYPE === get_post_type( $post_id ) ) {
			delete_post_meta( $post_id, HPNLA_META_KEY );
		}
	}
);

/* ---------------------------------------------------------------------
 * 2. SEO output: Google description and photo alt text from the review fields.
 *    (The Google title is built in the child theme's title filter.)
 * ------------------------------------------------------------------- */
function fga_seo_name( $listing_id ) {
	$name = trim( (string) get_post_meta( $listing_id, FGA_SEO_NAME, true ) );
	return '' !== $name ? $name : html_entity_decode( get_the_title( $listing_id ), ENT_QUOTES );
}

/** Alt text for a listing photo: "Bavaria 38 Cruiser Sailing Yacht - photo 2". */
function fga_seo_alt( $listing_id, $n = 1 ) {
	$name = fga_seo_name( $listing_id );
	return $n > 1 ? $name . ' - photo ' . (int) $n : $name;
}

add_filter(
	'the_seo_framework_generated_description',
	function ( $desc, $args = null ) {
		$id = isset( $args['id'] ) ? (int) $args['id'] : ( is_singular( HPNLA_POST_TYPE ) ? get_queried_object_id() : 0 );
		if ( $id && HPNLA_POST_TYPE === get_post_type( $id ) ) {
			$own = trim( (string) get_post_meta( $id, FGA_SEO_DESC, true ) );
			if ( '' !== $own ) {
				return $own;
			}
		}
		return $desc;
	},
	10,
	2
);

/* ---------------------------------------------------------------------
 * 3. Queries.
 * ------------------------------------------------------------------- */
function hpnla_get_unviewed_listings( $limit = -1 ) {
	return get_posts(
		array(
			'post_type'        => HPNLA_POST_TYPE,
			'post_status'      => 'publish',
			'meta_key'         => HPNLA_META_KEY,
			'meta_value'       => 1,
			'numberposts'      => $limit,
			'orderby'          => 'date',
			'order'            => 'DESC',
			'suppress_filters' => true,
		)
	);
}

/** Listings with open issues (any status except trash, so drafts with issues still show). */
function fga_rv_needs_you() {
	return get_posts(
		array(
			'post_type'        => HPNLA_POST_TYPE,
			'post_status'      => array( 'publish', 'pending', 'draft' ),
			'meta_key'         => FGA_RV_OPEN,
			'meta_value'       => 1,
			'numberposts'      => 100,
			'orderby'          => 'date',
			'order'            => 'DESC',
			'suppress_filters' => true,
		)
	);
}

/** New listings the daily check has not looked at yet. */
function fga_rv_waiting() {
	return array_values(
		array_filter(
			hpnla_get_unviewed_listings(),
			function ( $p ) {
				$r = get_post_meta( $p->ID, FGA_RV_META, true );
				return empty( $r['checked'] );
			}
		)
	);
}

/** Automatic changes in the last 7 days. */
function fga_rv_recent_auto() {
	return get_posts(
		array(
			'post_type'        => HPNLA_POST_TYPE,
			'post_status'      => 'publish',
			'meta_query'       => array(
				array(
					'key'     => FGA_RV_LOG_AT,
					'value'   => time() - 7 * DAY_IN_SECONDS,
					'compare' => '>=',
					'type'    => 'NUMERIC',
				),
			),
			'numberposts'      => 800,
			'orderby'          => 'meta_value_num',
			'meta_key'         => FGA_RV_LOG_AT,
			'order'            => 'DESC',
			'suppress_filters' => true,
		)
	);
}

/* ---------------------------------------------------------------------
 * 4. Writing review results (used by private/fba-review/apply.php).
 * ------------------------------------------------------------------- */

/** Set an SEO field and log it so it can be undone. */
function fga_rv_set_seo( $id, $field, $new, $why ) {
	$key = 'seo_name' === $field ? FGA_SEO_NAME : FGA_SEO_DESC;
	$old = (string) get_post_meta( $id, $key, true );
	$new = trim( (string) $new );
	if ( '' === $new || $new === $old ) {
		return false;
	}
	update_post_meta( $id, $key, $new );
	fga_rv_log_change( $id, $field, $old, $new, $why );
	return true;
}

/**
 * Log an automatic change so it shows under "Done automatically" with Undo.
 * Fields: seo_name, seo_desc, action (Action term name), left_handed ('1'), location (town label), model (hp_model text),
 * title / content (seller's heading / ad text tidied; old = the seller's original).
 * $bulk: part of a one-off backfill; the widget folds these into one line.
 */
function fga_rv_log_change( $id, $field, $old, $new, $why, $bulk = false ) {
	$log   = get_post_meta( $id, FGA_RV_LOG, true );
	$log   = is_array( $log ) ? $log : array();
	$log[] = array(
		'at'     => time(),
		'field'  => $field,
		'old'    => (string) $old,
		'new'    => (string) $new,
		'why'    => (string) $why,
		'undone' => false,
		'bulk'   => (bool) $bulk,
	);
	update_post_meta( $id, FGA_RV_LOG, array_slice( $log, -20 ) );
	update_post_meta( $id, FGA_RV_LOG_AT, time() );
	fga_rv_purge( $id );
}

/** Put a logged field back to its old value. */
function fga_rv_undo_field( $id, $field, $old ) {
	switch ( $field ) {
		case 'seo_name':
		case 'seo_desc':
			$k = 'seo_name' === $field ? FGA_SEO_NAME : FGA_SEO_DESC;
			'' === $old ? delete_post_meta( $id, $k ) : update_post_meta( $id, $k, $old );
			break;
		case 'action':
			wp_set_object_terms( $id, '' === $old ? array() : array( $old ), 'hp_listing_gun_action' );
			break;
		case 'left_handed':
			'' === $old ? delete_post_meta( $id, 'hp_left_handed' ) : update_post_meta( $id, 'hp_left_handed', $old );
			break;
		case 'title':
		case 'content':
			wp_update_post( array( 'ID' => $id, 'post_' . $field => $old ) );
			$rv = get_post_meta( $id, FGA_RV_META, true );
			if ( is_array( $rv ) ) {
				$rv['checked'] = time() + 120; // our undo, not a seller edit: no re-check
				update_post_meta( $id, FGA_RV_META, $rv );
			}
			break;
		case 'model':
			$GLOBALS['fga_model_raw'] = true; // mu-plugins/fga-models.php: put back exactly, no re-matching
			'' === $old ? delete_post_meta( $id, 'hp_model' ) : update_post_meta( $id, 'hp_model', $old );
			unset( $GLOBALS['fga_model_raw'] );
			break;
		case 'location':
			if ( '' === $old ) {
				foreach ( array( 'hp_location', 'hp_latitude', 'hp_longitude', '_fga_loc_source' ) as $k ) {
					delete_post_meta( $id, $k );
				}
			}
			break;
	}
	fga_rv_purge( $id );
}

/** Widget label for a logged field. */
function fga_rv_field_label( $field ) {
	$labels = array(
		'seo_name'    => 'Google title',
		'seo_desc'    => 'Google description',
		'action'      => 'Action',
		'left_handed' => 'Left-handed',
		'location'    => 'Town',
		'model'       => 'Model',
		'title'       => 'Heading tidied',
		'content'     => 'Ad text tidied',
	);
	return $labels[ $field ] ?? $field;
}

/** Replace the open issues on a listing and mark it checked. */
function fga_rv_set_issues( $id, array $issues ) {
	$clean = array();
	foreach ( $issues as $i ) {
		if ( empty( $i['type'] ) || empty( $i['why'] ) ) {
			continue;
		}
		$clean[] = array(
			'key'  => substr( md5( $i['type'] . '|' . ( $i['cat'] ?? '' ) . '|' . ( $i['dup'] ?? '' ) ), 0, 8 ),
			'type' => sanitize_key( $i['type'] ),
			'why'  => wp_strip_all_tags( $i['why'] ),
			'cat'  => isset( $i['cat'] ) ? (int) $i['cat'] : 0,
			'dup'  => isset( $i['dup'] ) ? (int) $i['dup'] : 0,
			// 'heading' issues: the suggested on-page heading.
			'heading' => isset( $i['heading'] ) ? mb_substr( sanitize_text_field( $i['heading'] ), 0, 70 ) : '',
		);
	}
	update_post_meta( $id, FGA_RV_META, array( 'checked' => time(), 'issues' => $clean ) );
	if ( $clean ) {
		update_post_meta( $id, FGA_RV_OPEN, 1 );
	} else {
		delete_post_meta( $id, FGA_RV_OPEN );
		delete_post_meta( $id, HPNLA_META_KEY ); // checked and nothing wrong: no longer "new"
	}
}

function fga_rv_drop_issue( $id, $key ) {
	$r = get_post_meta( $id, FGA_RV_META, true );
	if ( ! is_array( $r ) ) {
		return;
	}
	$r['issues'] = array_values(
		array_filter(
			(array) ( $r['issues'] ?? array() ),
			function ( $i ) use ( $key ) {
				return $i['key'] !== $key;
			}
		)
	);
	update_post_meta( $id, FGA_RV_META, $r );
	if ( ! $r['issues'] ) {
		delete_post_meta( $id, FGA_RV_OPEN );
		delete_post_meta( $id, HPNLA_META_KEY );
	}
}

function fga_rv_purge( $id ) {
	if ( function_exists( 'wp_cache_post_change' ) ) {
		wp_cache_post_change( $id );
	}
	clean_post_cache( $id );
}

/* ---------------------------------------------------------------------
 * 5. One-click actions from the widget.
 * ------------------------------------------------------------------- */
add_action(
	'admin_post_fga_review',
	function () {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( 'Not allowed.', 403 );
		}
		$id  = absint( $_POST['listing'] ?? 0 );
		$do  = sanitize_key( $_POST['do'] ?? '' );
		$key = sanitize_key( $_POST['issue'] ?? '' );
		check_admin_referer( 'fga_review_' . $id . '_' . $do . '_' . $key );
		$post = get_post( $id );
		if ( ! $post || HPNLA_POST_TYPE !== $post->post_type ) {
			wp_die( 'Listing not found.' );
		}
		$msg = '';

		switch ( $do ) {
			case 'remove':
				wp_trash_post( $id );
				delete_post_meta( $id, FGA_RV_OPEN );
				$msg = 'Ad moved to the bin.';
				break;

			case 'flag':
				$uid = (int) $post->post_author;
				$res = function_exists( 'fga_flag_user_as_spam' ) ? fga_flag_user_as_spam( $uid ) : new WP_Error( 'missing', 'Spam flag tool not found.' );
				if ( is_wp_error( $res ) ) {
					$msg = 'Account not flagged: ' . $res->get_error_message();
					break;
				}
				$ads = get_posts(
					array(
						'post_type'        => HPNLA_POST_TYPE,
						'author'           => $uid,
						'post_status'      => array( 'publish', 'pending', 'draft' ),
						'numberposts'      => -1,
						'fields'           => 'ids',
						'suppress_filters' => true,
					)
				);
				foreach ( $ads as $a ) {
					wp_trash_post( $a );
					delete_post_meta( $a, FGA_RV_OPEN );
				}
				$msg = 'Account flagged as spam and ' . count( $ads ) . ' ad(s) moved to the bin.';
				break;

			case 'move':
				$r = get_post_meta( $id, FGA_RV_META, true );
				foreach ( (array) ( $r['issues'] ?? array() ) as $i ) {
					if ( $i['key'] === $key && $i['cat'] && term_exists( (int) $i['cat'], 'hp_listing_category' ) ) {
						wp_set_object_terms( $id, array( (int) $i['cat'] ), 'hp_listing_category' );
						$msg = 'Moved to ' . get_term( (int) $i['cat'] )->name . '.';
					}
				}
				fga_rv_drop_issue( $id, $key );
				break;

			case 'heading':
				// Better on-page heading + matching web address; the old address forwards (WordPress
				// keeps _wp_old_slug). The seller's original title is kept in _fga_original_ad.
				$r = get_post_meta( $id, FGA_RV_META, true );
				foreach ( (array) ( $r['issues'] ?? array() ) as $i ) {
					if ( $i['key'] === $key && ! empty( $i['heading'] ) ) {
						update_post_meta( $id, '_fga_original_ad', array( 'at' => time(), 'title' => $post->post_title, 'slug' => $post->post_name, 'why' => 'Heading changed from the review widget' ) );
						$old = get_permalink( $id );
						wp_update_post( array( 'ID' => $id, 'post_title' => $i['heading'], 'post_name' => sanitize_title( $i['heading'] ) ) );
						if ( function_exists( 'wpsc_delete_url_cache' ) ) {
							wpsc_delete_url_cache( $old );
						}
						$rv = get_post_meta( $id, FGA_RV_META, true );
						if ( is_array( $rv ) ) {
							$rv['checked'] = time() + 120; // our edit, not the seller's: no re-check
							update_post_meta( $id, FGA_RV_META, $rv );
						}
						$msg = 'Heading changed to "' . $i['heading'] . '".';
					}
				}
				fga_rv_drop_issue( $id, $key );
				break;

			case 'sold':
				update_post_meta( $id, 'hp_sold', '1' );
				fga_rv_drop_issue( $id, $key );
				$msg = 'Marked SOLD.';
				break;

			case 'dismiss':
				fga_rv_drop_issue( $id, $key );
				$msg = 'Left as it is.';
				break;

			case 'undo':
				$n   = absint( $_POST['entry'] ?? 0 );
				$log = get_post_meta( $id, FGA_RV_LOG, true );
				if ( isset( $log[ $n ] ) && empty( $log[ $n ]['undone'] ) ) {
					fga_rv_undo_field( $id, $log[ $n ]['field'], (string) $log[ $n ]['old'] );
					$log[ $n ]['undone'] = true;
					update_post_meta( $id, FGA_RV_LOG, $log );
					$msg = 'Change undone.';
				}
				break;

			case 'seen':
				delete_post_meta( $id, HPNLA_META_KEY );
				break;
		}
		fga_rv_purge( $id );
		set_transient( 'fga_rv_msg_' . get_current_user_id(), $msg, 60 );
		wp_safe_redirect( admin_url( 'index.php#hpnla_widget' ) );
		exit;
	}
);

/* ---------------------------------------------------------------------
 * 6. Menu badge and dashboard widget.
 * ------------------------------------------------------------------- */
add_action(
	'admin_menu',
	function () {
		global $menu;
		$count = count( fga_rv_needs_you() ) + count( fga_rv_waiting() );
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

add_action(
	'wp_dashboard_setup',
	function () {
		wp_add_dashboard_widget( 'hpnla_widget', 'Listings to Review', 'hpnla_render_widget' );
	}
);

function fga_rv_button( $id, $do, $label, $key = '', $extra = array(), $primary = false ) {
	$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:2px 4px 2px 0">';
	$html .= '<input type="hidden" name="action" value="fga_review"><input type="hidden" name="listing" value="' . (int) $id . '">';
	$html .= '<input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="issue" value="' . esc_attr( $key ) . '">';
	foreach ( $extra as $k => $v ) {
		$html .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
	}
	$html .= wp_nonce_field( 'fga_review_' . $id . '_' . $do . '_' . $key, '_wpnonce', false, false );
	$confirm = in_array( $do, array( 'remove', 'flag' ), true ) ? ' onclick="return confirm(\'' . esc_js( $label ) . '?\')"' : '';
	$html .= '<button type="submit" class="button button-small' . ( $primary ? ' button-primary' : '' ) . '"' . $confirm . '>' . esc_html( $label ) . '</button></form>';
	return $html;
}

function fga_rv_type_label( $t ) {
	$labels = array(
		'prohibited'     => 'Prohibited item',
		'scam'           => 'Possible scam',
		'wrong_category' => 'Wrong category',
		'duplicate'      => 'Duplicate',
		'sold'           => 'Looks sold',
		'check'          => 'Check',
		'heading'        => 'Poor heading',
	);
	return $labels[ $t ] ?? ucfirst( str_replace( '_', ' ', $t ) );
}

function hpnla_render_widget() {
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		return;
	}

	if ( isset( $_POST['hpnla_mark_all'] ) && check_admin_referer( 'hpnla_mark_all_action', 'hpnla_nonce' ) ) {
		foreach ( fga_rv_waiting() as $listing ) {
			delete_post_meta( $listing->ID, HPNLA_META_KEY );
		}
	}

	$msg = get_transient( 'fga_rv_msg_' . get_current_user_id() );
	if ( $msg ) {
		delete_transient( 'fga_rv_msg_' . get_current_user_id() );
		echo '<div class="notice notice-success inline" style="margin:0 0 10px"><p>' . esc_html( $msg ) . '</p></div>';
	}

	$colors = array( 'prohibited' => '#b32d2e', 'scam' => '#b32d2e', 'duplicate' => '#996800', 'wrong_category' => '#996800', 'sold' => '#2271b1', 'check' => '#996800', 'heading' => '#2271b1' );

	/* Photos the photo check flagged (mu-plugins/fga-photo-check.php) */
	if ( function_exists( 'fga_pc_count' ) ) {
		$pcn = fga_pc_count();
		if ( $pcn ) {
			echo '<div style="margin:0 0 12px;padding:10px 12px;background:#fcf0f1;border:1px solid #f0b8b8;border-left:4px solid #d63638;border-radius:4px;display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap">'
				. '<span>&#128247; <strong>' . (int) $pcn . ' ad photo' . ( 1 === $pcn ? '' : 's' ) . ' to check</strong><br><span style="font-size:12px;color:#50575e">May be sideways or upside down. Buyers see them like this until you turn them.</span></span>'
				. '<a class="button button-primary" href="' . esc_url( fga_pc_page_url() ) . '">Photos to check &rarr;</a></div>';
		} else {
			echo '<p style="margin:0 0 10px;font-size:12px;color:#777">&#128247; No ad photos to check. <a href="' . esc_url( fga_pc_page_url() ) . '">Photos to check</a></p>';
		}
	}
	/* Weekly learning check for the photo checker (mu-plugins/fga-photo-check.php) */
	if ( function_exists( 'fga_pc_learn_widget_html' ) ) {
		echo fga_pc_learn_widget_html(); // phpcs:ignore -- built and escaped there
	}

	/* New models waiting to be looked over (mu-plugins/fga-models.php) */
	if ( function_exists( 'fga_models_widget_html' ) ) {
		echo fga_models_widget_html(); // phpcs:ignore -- built and escaped there
	}

	/* Needs you */
	$needs = fga_rv_needs_you();
	echo '<h3 style="margin:0 0 6px">Needs you (' . count( $needs ) . ')</h3>';
	if ( ! $needs ) {
		echo '<p style="color:#777;margin-top:0">Nothing waiting for a decision.</p>';
	}
	foreach ( $needs as $p ) {
		$r      = get_post_meta( $p->ID, FGA_RV_META, true );
		$author = get_userdata( $p->post_author );
		echo '<div style="border-left:3px solid #ccc;padding:4px 0 6px 8px;margin-bottom:10px">';
		printf(
			'<strong><a href="%s" target="_blank">%s</a></strong> <span style="color:#777;font-size:12px">#%d · %s · by %s</span>',
			esc_url( get_permalink( $p ) ),
			esc_html( html_entity_decode( get_the_title( $p ), ENT_QUOTES ) ),
			(int) $p->ID,
			esc_html( get_the_date( 'j M', $p ) ),
			esc_html( $author ? $author->user_login : 'unknown' )
		);
		foreach ( (array) ( $r['issues'] ?? array() ) as $i ) {
			$c = $colors[ $i['type'] ] ?? '#996800';
			echo '<div style="margin-top:4px"><span style="color:' . esc_attr( $c ) . ';font-weight:600">' . esc_html( fga_rv_type_label( $i['type'] ) ) . ':</span> ' . esc_html( $i['why'] ) . '</div><div>';
			switch ( $i['type'] ) {
				case 'prohibited':
				case 'scam':
					echo fga_rv_button( $p->ID, 'remove', 'Remove ad', $i['key'], array(), true );
					echo fga_rv_button( $p->ID, 'flag', 'Flag account + bin all their ads', $i['key'] );
					break;
				case 'wrong_category':
					if ( $i['cat'] && ( $t = get_term( $i['cat'], 'hp_listing_category' ) ) && ! is_wp_error( $t ) ) {
						echo fga_rv_button( $p->ID, 'move', 'Move to ' . html_entity_decode( $t->name ), $i['key'], array(), true );
					}
					break;
				case 'duplicate':
					echo fga_rv_button( $p->ID, 'remove', 'Remove this copy', $i['key'], array(), true );
					if ( $i['dup'] ) {
						echo ' <a href="' . esc_url( get_permalink( $i['dup'] ) ) . '" target="_blank" style="font-size:12px">see #' . (int) $i['dup'] . '</a> ';
					}
					break;
				case 'sold':
					echo fga_rv_button( $p->ID, 'sold', 'Mark SOLD', $i['key'], array(), true );
					break;
				case 'heading':
					if ( ! empty( $i['heading'] ) ) {
						echo fga_rv_button( $p->ID, 'heading', 'Use "' . $i['heading'] . '"', $i['key'], array(), true );
					}
					break;
				case 'check':
					// Could go either way: offer the fixes for both outcomes.
					if ( $i['cat'] && ( $t = get_term( $i['cat'], 'hp_listing_category' ) ) && ! is_wp_error( $t ) ) {
						echo fga_rv_button( $p->ID, 'move', 'Move to ' . html_entity_decode( $t->name ), $i['key'] );
					}
					echo fga_rv_button( $p->ID, 'remove', 'Remove ad', $i['key'] );
					echo fga_rv_button( $p->ID, 'flag', 'Flag account + bin all their ads', $i['key'] );
					break;
			}
			echo fga_rv_button( $p->ID, 'dismiss', 'Not a problem', $i['key'] );
			echo ' <a href="' . esc_url( get_edit_post_link( $p->ID ) ) . '" style="font-size:12px">edit ad</a>';
			echo '</div>';
		}
		echo '</div>';
	}

	/* Waiting for the daily check */
	$waiting = fga_rv_waiting();
	echo '<h3 style="margin:14px 0 6px">New, waiting for the daily check (' . count( $waiting ) . ')</h3>';
	if ( ! $waiting ) {
		echo '<p style="color:#777;margin-top:0">None.</p>';
	} else {
		echo '<ul style="margin:0">';
		foreach ( $waiting as $p ) {
			printf(
				'<li style="margin-bottom:4px"><a href="%s" target="_blank">%s</a> <span style="color:#777;font-size:12px">%s</span></li>',
				esc_url( get_permalink( $p ) ),
				esc_html( html_entity_decode( get_the_title( $p ), ENT_QUOTES ) ),
				esc_html( get_the_date( 'j M g:ia', $p ) )
			);
		}
		echo '</ul><form method="post" style="margin-top:6px">';
		wp_nonce_field( 'hpnla_mark_all_action', 'hpnla_nonce' );
		echo '<input type="submit" name="hpnla_mark_all" class="button button-small" value="Mark all as seen"></form>';
	}

	/* Done automatically */
	$auto  = fga_rv_recent_auto();
	$since = time() - 7 * DAY_IN_SECONDS;
	$daily = array();
	$bulk  = array();
	foreach ( $auto as $p ) {
		foreach ( (array) get_post_meta( $p->ID, FGA_RV_LOG, true ) as $n => $e ) {
			if ( ( $e['at'] ?? 0 ) < $since ) {
				continue;
			}
			if ( empty( $e['bulk'] ) ) {
				$daily[ $p->ID ][ $n ] = $e;
			} else {
				$bulk[ $p->ID ][ $n ] = $e;
			}
		}
	}
	$row = function ( $pid, array $entries ) {
		echo '<div style="margin-bottom:8px"><a href="' . esc_url( get_permalink( $pid ) ) . '" target="_blank">' . esc_html( html_entity_decode( get_the_title( $pid ), ENT_QUOTES ) ) . '</a>';
		foreach ( $entries as $n => $e ) {
			echo '<div style="font-size:12px;margin-left:8px' . ( $e['undone'] ? ';text-decoration:line-through;color:#999' : '' ) . '">' . esc_html( fga_rv_field_label( $e['field'] ) ) . ': <em>' . esc_html( 'content' === $e['field'] ? wp_trim_words( $e['new'], 25, '…' ) : $e['new'] ) . '</em>';
			if ( $e['why'] ) {
				echo '<br><span style="color:#777">Why: ' . esc_html( $e['why'] ) . '</span>';
			}
			echo '</div>';
			if ( ! $e['undone'] ) {
				echo '<div style="margin-left:8px">' . fga_rv_button( $pid, 'undo', 'Undo', 'u' . $n, array( 'entry' => $n ) ) . '</div>';
			}
		}
		echo '</div>';
	};
	echo '<h3 style="margin:14px 0 6px">Done automatically, last 7 days (' . count( $daily ) . ')</h3>';
	if ( ! $daily ) {
		echo '<p style="color:#777;margin-top:0">Nothing yet.</p>';
	}
	foreach ( array_slice( $daily, 0, 60, true ) as $pid => $entries ) {
		$row( $pid, $entries );
	}
	if ( $bulk ) {
		$count = array_sum( array_map( 'count', $bulk ) );
		echo '<details style="margin-top:10px"><summary style="cursor:pointer"><strong>One-off fill of older ads:</strong> ' . (int) $count . ' change(s) on ' . count( $bulk ) . ' ad(s), each with Undo</summary><div style="margin-top:6px">';
		foreach ( $bulk as $pid => $entries ) {
			$row( $pid, $entries );
		}
		echo '</div></details>';
	}
}

/* ---------------------------------------------------------------------
 * 7. REST endpoint. Public, but only the count (for the Google Sheet
 *    flag); titles/edit links are added only for logged-in editors.
 * ------------------------------------------------------------------- */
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
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		return new WP_REST_Response( array( 'count' => count( hpnla_get_unviewed_listings() ) ), 200 );
	}
	$data = array();
	foreach ( hpnla_get_unviewed_listings() as $listing ) {
		$data[] = array(
			'id'    => $listing->ID,
			'title' => get_the_title( $listing ),
			'link'  => get_edit_post_link( $listing->ID ),
			'date'  => get_the_date( 'c', $listing ),
		);
	}
	return new WP_REST_Response( array( 'count' => count( $data ), 'listings' => $data ), 200 );
}
