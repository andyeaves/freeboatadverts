/* FreeBoatAdverts – UX enhancements */
(function ($) {
	// ── Category autocomplete via native <datalist> ─────────────────────────
	// fgaCategories is embedded inline in the page by functions.php —
	// no network request needed, filtering is instant.
	var cats      = window.fgaCategories || [];
	var $datalist = null;
	function ensureDatalist($input) {
		if ($datalist) { return; }
		$datalist = $('<datalist id="fga-cat-suggest"></datalist>').appendTo('body');
		$input.attr('list', 'fga-cat-suggest').attr('autocomplete', 'off');
	}
	$(document).on('input', '.hp-form--listing-search input[name="s"]', function () {
		var $input = $(this);
		var term   = ($input.val() || '').trim();
		ensureDatalist($input);
		$datalist.empty();
		if (term.length < 2) { return; }
		var lower = term.toLowerCase();
		var hits  = cats.filter(function (c) {
			return c.name.toLowerCase().indexOf(lower) !== -1;
		}).slice(0, 8);
		$.each(hits, function (i, c) {
			$('<option>').val(c.name).appendTo($datalist);
		});
	});
	// When the user picks a category name and submits, go straight to its
	// archive page instead of running a keyword search.
	$(document).on('submit', '.hp-form--listing-search', function (e) {
		var val   = ($(this).find('input[name="s"]').val() || '').trim();
		if (!val) { return; }
		var match = cats.filter(function (c) {
			return c.name.toLowerCase() === val.toLowerCase();
		})[0];
		if (match && match.url) {
			e.preventDefault();
			$('.site-loader').show();
			window.location.href = match.url;
		}
	});
	// ── Filter auto-submit on radio change ──────────────────────────────────
	$(document).on('change', '.hp-form--listing-filter input[type="radio"]', function () {
		var $form = $(this).closest('form');
		$('.site-loader').show();
		if (typeof $.fancybox !== 'undefined') {
			try { var fb = $.fancybox.getInstance(); if (fb) { fb.close(); } }
			catch (e) { $.fancybox.close(); }
		}
		$form.get(0).submit();
	});
})(jQuery);
