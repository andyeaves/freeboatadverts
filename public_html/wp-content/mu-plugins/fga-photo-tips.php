<?php
/**
 * Plugin Name: FreeBoatAdverts - Photo Tips
 * Description: On the Sell / Edit form: short photo tips under "Images", and a friendly note when an uploaded photo is portrait (taller than wide), asking for a landscape shot with the whole boat in the frame. The check reads only the photo's width and height in the browser (with the phone's rotation applied); it never blocks the upload. Added 2026-11-14.
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'hivepress/v1/forms/listing_update', function ( $form ) {
	if ( isset( $form['fields']['images'] ) ) {
		$form['fields']['images']['description'] = 'Best photos: turn your phone sideways (landscape), get the whole boat in the picture, in daylight. Add photos of the cabin, engine, deck and any marks or damage. Your first photo is the main one.';
	}
	return $form;
}, 1001 );

add_action( 'wp_footer', function () {
	if ( ! is_user_logged_in() ) {
		return;
	}
	?>
<script id="fga-photo-tips">
(function () {
	var NOTE = 'This photo is upright (portrait). Boats look much better in landscape: turn your phone on its side and fit the whole boat in the picture. You can keep this one if you like.';
	document.addEventListener('change', function (e) {
		var input = e.target;
		if (!input || input.type !== 'file' || input.getAttribute('data-name') !== 'images' || !input.files || !input.files.length || !window.URL) {
			return;
		}
		var field = input.closest('.hp-form__field') || input.closest('label').parentNode;
		var files = Array.prototype.slice.call(input.files, 0, 20);
		var portrait = 0, done = 0;
		files.forEach(function (f) {
			if (!/^image\//.test(f.type)) { if (++done === files.length) show(); return; }
			var url = URL.createObjectURL(f), img = new Image();
			img.onload = function () {
				if (img.naturalHeight > img.naturalWidth * 1.05) { portrait++; }
				URL.revokeObjectURL(url);
				if (++done === files.length) { show(); }
			};
			img.onerror = function () { URL.revokeObjectURL(url); if (++done === files.length) { show(); } };
			img.src = url;
		});
		function show() {
			var box = field.querySelector('.fga-photo-note');
			if (!portrait) { if (box) { box.remove(); } return; }
			if (!box) {
				box = document.createElement('div');
				box.className = 'fga-photo-note';
				box.setAttribute('role', 'status');
				field.appendChild(box);
			}
			box.textContent = (files.length > 1 ? portrait + ' of these ' + files.length + ' photos ' + (portrait > 1 ? 'are' : 'is') + ' upright (portrait). ' + NOTE.replace(/^This photo is upright \(portrait\)\. /, '') : NOTE);
		}
	}, true);
})();
</script>
<style>.fga-photo-note{margin:.6em 0 0;padding:.6em .8em;border:1px solid #ecd9a0;background:#fffbef;border-radius:6px;font-size:.9em;line-height:1.4}</style>
	<?php
}, 50 );
