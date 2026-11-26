<?php
/**
 * Plugin Name: FreeBoatAdverts - Rotate ad photos
 * Description: ⟲ ⟳ buttons under the photos on an ad page, for admins/editors and for the seller on their own ad. Rotates the original image, saves it under a new file name (so page caches and the CDN can't show the old one), regenerates all sizes and purges the ad's page cache. Undo keeps working: each rotation stores the previous file in _fga_rotate_log.
 * Version: 1.0
 */

defined( 'ABSPATH' ) || exit;

/** Can the current user rotate photos on this ad? */
function fga_rotate_can( $listing_id ) {
	if ( ! is_user_logged_in() || 'hp_listing' !== get_post_type( $listing_id ) ) {
		return false;
	}
	return current_user_can( 'edit_others_posts' ) || (int) get_post_field( 'post_author', $listing_id ) === get_current_user_id();
}

/** Photos of an ad: lead image first, then the rest of its attachments. */
function fga_rotate_photos( $listing_id ) {
	$ids  = array();
	$lead = (int) get_post_thumbnail_id( $listing_id );
	if ( $lead ) {
		$ids[] = $lead;
	}
	foreach ( get_children( array( 'post_parent' => $listing_id, 'post_type' => 'attachment', 'post_mime_type' => 'image', 'orderby' => 'menu_order', 'order' => 'ASC', 'fields' => 'ids' ) ) as $id ) {
		if ( (int) $id !== $lead ) {
			$ids[] = (int) $id;
		}
	}
	return $ids;
}

/**
 * Rotate an attachment. $dir: 'cw' (clockwise), 'ccw' or '180'.
 * Returns true or WP_Error. Used by the buttons and by batch scripts.
 */
function fga_rotate_image( $att_id, $dir, $listing = 0, $source = '' ) {
	$angles = array( 'cw' => -90, 'ccw' => 90, '180' => 180 ); // WP_Image_Editor::rotate is counter-clockwise
	if ( ! isset( $angles[ $dir ] ) || ! wp_attachment_is_image( $att_id ) ) {
		return new WP_Error( 'fga_rotate', 'Not an image or bad direction' );
	}
	require_once ABSPATH . 'wp-admin/includes/image.php';
	// Work from the file people actually see, with any camera EXIF orientation applied to
	// the pixels first (phones store "which way up" as a tag; rotating raw pixels while
	// the tag remains makes the turn cancel out).
	$src = get_attached_file( $att_id );
	if ( ! $src || ! file_exists( $src ) ) {
		return new WP_Error( 'fga_rotate', 'Image file missing' );
	}
	$ed = wp_get_image_editor( $src );
	if ( is_wp_error( $ed ) ) {
		return $ed;
	}
	if ( method_exists( $ed, 'maybe_exif_rotate' ) ) {
		$ed->maybe_exif_rotate();
	}
	$r = $ed->rotate( $angles[ $dir ] );
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	$info = pathinfo( $src );
	$base = preg_replace( '/(-r\d{10}(-\d+)?|-scaled|-rotated)+$/', '', $info['filename'] );
	$new  = $info['dirname'] . '/' . $base . '-r' . time() . '.' . $info['extension'];
	for ( $i = 2; file_exists( $new ); $i++ ) { // two turns in the same second
		$new = $info['dirname'] . '/' . $base . '-r' . time() . '-' . $i . '.' . $info['extension'];
	}
	// For the weekly learning check: who turned it, what the checker had said, the photo before.
	if ( function_exists( 'fga_pc_log' ) ) {
		fga_pc_log( $att_id, $dir, $source ?: ( current_user_can( 'edit_others_posts' ) ? 'ad_page_admin' : 'seller' ) );
	}
	$old_meta = wp_get_attachment_metadata( $att_id );
	$saved = $ed->save( $new );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	$log   = (array) get_post_meta( $att_id, '_fga_rotate_log', true );
	$log[] = array( 'time' => time(), 'user' => get_current_user_id(), 'dir' => $dir, 'previous_file' => get_post_meta( $att_id, '_wp_attached_file', true ) );
	update_post_meta( $att_id, '_fga_rotate_log', array_filter( $log ) );

	update_attached_file( $att_id, $saved['path'] );
	$new_meta = wp_generate_attachment_metadata( $att_id, $saved['path'] );
	wp_update_attachment_metadata( $att_id, $new_meta );
	fga_rotate_delete_old( $src, (array) $old_meta, $saved['path'], (array) $new_meta );

	$listing = $listing ?: (int) get_post_field( 'post_parent', $att_id );
	if ( $listing ) {
		clean_post_cache( $listing );
		if ( class_exists( 'WPO_Page_Cache' ) && method_exists( 'WPO_Page_Cache', 'delete_single_post_cache' ) ) {
			WPO_Page_Cache::delete_single_post_cache( $listing );
		}
		if ( function_exists( 'wp_cache_post_change' ) ) {
			wp_cache_post_change( $listing );
		}
	}
	return true;
}

/**
 * After a turn, move the previous set of files (the old picture, its sizes, any phone original
 * and WP-Optimize backup) out of the public uploads folder into private/photo-trash/<date>/,
 * same sub-path. Nothing shows them any more. The trash is emptied after 90 days
 * (fga_photo_trash_purge, daily). Never touches a file that belongs to the new set. Added 2026-11-16.
 */
function fga_photo_trash( $file ) {
	$up   = wp_get_upload_dir()['basedir'];
	$rel  = ltrim( substr( $file, strlen( $up ) ), '/' );
	if ( 0 !== strpos( $file, $up . '/' ) || '' === $rel ) {
		return false;
	}
	$dest = dirname( untrailingslashit( ABSPATH ) ) . '/private/photo-trash/' . gmdate( 'Y-m-d' ) . '/' . $rel;
	wp_mkdir_p( dirname( $dest ) );
	return @rename( $file, $dest );
}

function fga_rotate_delete_old( $old_file, $old_meta, $new_file, $new_meta ) {
	global $wpdb;
	$rel = _wp_relative_upload_path( $old_file );
	if ( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s", $rel ) ) ) {
		return; // another attachment still uses these files
	}
	$dir  = dirname( $old_file );
	$keep = array( $new_file => 1 );
	foreach ( (array) ( $new_meta['sizes'] ?? array() ) as $sz ) {
		$keep[ dirname( $new_file ) . '/' . $sz['file'] ] = 1;
	}
	$del = array( $old_file );
	foreach ( (array) ( $old_meta['sizes'] ?? array() ) as $sz ) {
		if ( ! empty( $sz['file'] ) ) {
			$del[] = $dir . '/' . $sz['file'];
		}
	}
	if ( ! empty( $old_meta['original_image'] ) ) {
		$del[] = $dir . '/' . $old_meta['original_image'];
	}
	$p = pathinfo( $old_file );
	foreach ( (array) glob( $dir . '/' . glob_escape_fga( $p['filename'] ) . '-updraft-pre-smush-original.*' ) as $f ) {
		$del[] = $f;
	}
	foreach ( array_unique( $del ) as $f ) {
		if ( empty( $keep[ $f ] ) && is_file( $f ) ) {
			fga_photo_trash( $f );
		}
	}
}

function glob_escape_fga( $s ) {
	return preg_replace( '/([*?\[\]])/', '[$1]', $s );
}

add_action(
	'wp_ajax_fga_rotate_photo',
	function () {
		check_ajax_referer( 'fga_rotate', 'nonce' );
		$att     = (int) ( $_POST['id'] ?? 0 );
		$listing = (int) ( $_POST['listing'] ?? 0 );
		if ( ! $listing || ! fga_rotate_can( $listing ) || ! in_array( $att, fga_rotate_photos( $listing ), true ) ) {
			wp_send_json_error( 'Not allowed', 403 );
		}
		$r = fga_rotate_image( $att, sanitize_key( $_POST['dir'] ?? '' ), $listing );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( $r->get_error_message(), 500 );
		}
		wp_send_json_success( array( 'thumb' => wp_get_attachment_image_url( $att, 'thumbnail' ), 'medium' => wp_get_attachment_image_url( $att, 'medium' ) ) );
	}
);

/** The panel under the ad: small thumbnails with ⟲ ⟳. */
add_filter(
	'hivepress/v1/templates/listing_view_page',
	function ( $args ) {
		$listing = get_queried_object_id();
		if ( ! $listing || ! fga_rotate_can( $listing ) ) {
			return $args;
		}
		$photos = fga_rotate_photos( $listing );
		if ( ! $photos ) {
			return $args;
		}
		$nonce = wp_create_nonce( 'fga_rotate' );
		$ajax  = admin_url( 'admin-ajax.php' );
		$html  = '<div class="fga-rotate" style="margin:1rem 0;padding:.8rem;border:1px dashed #bbb;border-radius:6px;font-size:14px">'
			. '<strong>Photo the wrong way round?</strong> Turn it here (only you can see this). Each tap turns it a quarter; the new picture shows straight away.<div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:.6rem">';
		foreach ( $photos as $i => $id ) {
			// Whole photo, not a square crop: a cropped thumbnail hides which way up the photo is.
			$html .= '<div style="text-align:center"><img data-fga-photo="' . (int) $id . '" src="' . esc_url( wp_get_attachment_image_url( $id, 'medium' ) ) . '" style="width:160px;height:160px;object-fit:contain;background:#f2f2f2;border-radius:4px;display:block" alt="">'
				. '<button type="button" data-fga-rot="ccw" data-id="' . (int) $id . '" title="Turn left" style="padding:2px 8px;margin:3px 2px 0">⟲</button>'
				. '<button type="button" data-fga-rot="cw" data-id="' . (int) $id . '" title="Turn right" style="padding:2px 8px;margin:3px 2px 0">⟳</button>'
				. ( 0 === $i ? '<div style="font-size:11px;color:#777">main photo</div>' : '' ) . '</div>';
		}
		$html .= '</div><div class="fga-rotate-msg" style="margin-top:.4rem;color:#666"></div></div>'
			. '<script>document.addEventListener("click",function(e){var b=e.target.closest("[data-fga-rot]");if(!b)return;var box=b.closest(".fga-rotate"),msg=box.querySelector(".fga-rotate-msg");box.querySelectorAll("button").forEach(function(x){x.disabled=true});msg.textContent="Turning photo…";'
			. 'var f=new FormData();f.append("action","fga_rotate_photo");f.append("nonce",' . wp_json_encode( $nonce ) . ');f.append("id",b.dataset.id);f.append("dir",b.dataset.fgaRot);f.append("listing",' . (int) $listing . ');'
			. 'fetch(' . wp_json_encode( $ajax ) . ',{method:"POST",body:f,credentials:"same-origin"}).then(function(r){return r.json()}).then(function(j){if(j.success){var im=box.querySelector("img[data-fga-photo=\""+b.dataset.id+"\"]");if(im&&j.data&&j.data.medium){im.src=j.data.medium}msg.textContent="Turned. Updating the page…";setTimeout(function(){location.reload()},1500)}else{msg.textContent="Could not turn the photo: "+(j.data||"error");box.querySelectorAll("button").forEach(function(x){x.disabled=false})}}).catch(function(){msg.textContent="Could not turn the photo.";box.querySelectorAll("button").forEach(function(x){x.disabled=false})})});</script>';

		$args['blocks']['page_container']['blocks']['page_columns']['blocks']['page_content']['blocks']['fga_rotate'] = array(
			'type'    => 'content',
			'content' => $html,
			'_order'  => 15,
		);
		return $args;
	}
);

/**
 * The same ⟲ ⟳ buttons on each photo in the Sell / Edit form (where sellers on phones
 * manage their photos). Works on photos already saved and on ones just uploaded.
 * Added 2026-11-14.
 */
add_action(
	'wp_footer',
	function () {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$nonce = wp_create_nonce( 'fga_rotate' );
		$ajax  = admin_url( 'admin-ajax.php' );
		?>
<style>.fga-rot-btns{display:flex;justify-content:center;gap:4px;margin-top:4px}.fga-rot-btns button{padding:4px 10px;font-size:16px;line-height:1;min-width:40px;border:1px solid #ccc;border-radius:4px;background:#fff;color:#333;cursor:pointer}.fga-rot-btns button:disabled{opacity:.4}</style>
<script id="fga-rotate-form">
(function () {
	var NONCE = <?php echo wp_json_encode( $nonce ); ?>, AJAX = <?php echo wp_json_encode( $ajax ); ?>;
	function listingId(el) {
		var f = el.closest('form'), a = f && (f.getAttribute('data-action') || f.getAttribute('action') || '');
		var m = a.match(/\/listings\/(\d+)/);
		return m ? m[1] : '';
	}
	function add(root) {
		root.querySelectorAll('[data-component="file-upload"][data-name="images"]').forEach(function (input) {
			var wrap = input.closest('.hp-form__field') || (input.closest('label') || input).parentNode;
			wrap.querySelectorAll('[data-url*="/attachments/"]').forEach(function (tile) {
				if (tile.querySelector('.fga-rot-btns') || !tile.querySelector('img')) { return; }
				var m = tile.getAttribute('data-url').match(/\/attachments\/(\d+)/);
				if (!m) { return; }
				var box = document.createElement('div');
				box.className = 'fga-rot-btns';
				box.innerHTML = '<button type="button" data-d="ccw" title="Turn left" aria-label="Turn photo left">&#10226;</button><button type="button" data-d="cw" title="Turn right" aria-label="Turn photo right">&#10227;</button>';
				box.addEventListener('click', function (e) {
					var b = e.target.closest('button');
					if (!b) { return; }
					e.preventDefault(); e.stopPropagation();
					var id = listingId(tile);
					if (!id) { alert('Please save the ad first, then turn the photo.'); return; }
					var btns = box.querySelectorAll('button');
					btns.forEach(function (x) { x.disabled = true; });
					var img = tile.querySelector('img');
					img.style.opacity = '.4';
					var f = new FormData();
					f.append('action', 'fga_rotate_photo'); f.append('nonce', NONCE); f.append('id', m[1]); f.append('dir', b.getAttribute('data-d')); f.append('listing', id);
					fetch(AJAX, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
						if (j.success && j.data && j.data.thumb) { img.removeAttribute('srcset'); img.src = j.data.thumb; }
						else { alert('Could not turn the photo: ' + (j.data || 'error')); }
					}).catch(function () { alert('Could not turn the photo.'); }).then(function () {
						img.style.opacity = ''; btns.forEach(function (x) { x.disabled = false; });
					});
				});
				box.addEventListener('mousedown', function (e) { e.stopPropagation(); });
				box.addEventListener('touchstart', function (e) { e.stopPropagation(); }, { passive: true });
				tile.appendChild(box);
			});
		});
	}
	function run() { add(document); }
	if (document.readyState !== 'loading') { run(); } else { document.addEventListener('DOMContentLoaded', run); }
	new MutationObserver(function () { run(); }).observe(document.documentElement, { childList: true, subtree: true });
})();
</script>
		<?php
	},
	60
);
