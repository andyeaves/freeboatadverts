<?php
/**
 * Plugin Name: FreeBoatAdverts - PWA (installable app)
 * Description: Lets mobile users add the site to their home screen as an app. Adds a web app manifest link, theme colour and iOS home-screen meta tags, swaps the apple-touch-icon for a PNG (iOS doesn't reliably use the WebP site icon), serves a minimal service worker (no caching, offline message only) and adds an "Add App" button to the mobile header. Tapping it opens the browser's own install prompt on Android/Chrome, or a panel with Add to Home Screen steps on iPhone, other Android browsers and in-app browsers. Hidden on desktop and inside the installed app. GA4 events: pwa_button_click (param platform), pwa_install_accepted / pwa_install_declined, pwa_installed. Static assets live in mu-plugins/fga-pwa/.
 * Version: 1.2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FGA_PWA_VERSION', '3' ); // Bump after editing manifest.json, sw.js or icons to bust browser/CDN caches.

function fga_pwa_url( $file ) {
	return content_url( 'mu-plugins/fga-pwa/' . $file ) . '?v=' . FGA_PWA_VERSION;
}

// Service worker. Served from the site root (/?fga-pwa-sw=1) rather than
// the mu-plugins folder so that its scope can cover the whole site.
if ( isset( $_GET['fga-pwa-sw'] ) ) {
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	while ( ob_get_level() ) {
		ob_end_clean();
	}
	header( 'Content-Type: application/javascript; charset=utf-8' );
	header( 'Cache-Control: no-cache, max-age=0' );
	header( 'Service-Worker-Allowed: /' );
	readfile( __DIR__ . '/fga-pwa/sw.js' );
	exit;
}

// Work out display_mode = "app" (opened from the home-screen icon) or "browser".
// The GA4 config call in the child theme (priority 1) passes it on, which tags
// every event. (GA4 ignores custom params set with gtag('set'), so it has to go there.)
add_action( 'wp_head', function () {
	?>
<script>
window.fgaDisplayMode = (window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true) ? 'app' : 'browser';
</script>
	<?php
}, 0 );

add_action( 'wp_head', function () {
	?>
<link rel="manifest" href="<?php echo esc_url( fga_pwa_url( 'manifest.json' ) ); ?>">
<meta name="theme-color" content="#043380">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Boat Adverts">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
	<?php
}, 2 );

// Replace WordPress's WebP apple-touch-icon with our PNG version.
add_filter( 'site_icon_meta_tags', function ( $tags ) {
	$tags = array_filter( $tags, function ( $tag ) {
		return false === strpos( $tag, 'apple-touch-icon' );
	} );
	$tags[] = sprintf( '<link rel="apple-touch-icon" href="%s" />', esc_url( fga_pwa_url( 'apple-touch-icon.png' ) ) );
	return $tags;
} );

// Service worker registration + "Get App" header button. All decisions are made
// in the browser, so the output is identical for every visitor and safe to page-cache.
add_action( 'wp_footer', function () {
	if ( is_admin() ) {
		return;
	}
	?>
<div id="fga-pwa-sheet" role="dialog" aria-modal="true" aria-labelledby="fga-pwa-title" hidden>
	<div class="fga-pwa-card">
		<button type="button" class="fga-pwa-close" aria-label="Close">&times;</button>
		<div class="fga-pwa-row">
			<img src="<?php echo esc_url( fga_pwa_url( 'icon-192.png' ) ); ?>" width="56" height="56" alt="">
			<div>
				<strong id="fga-pwa-title">Get the Free Boat Adverts app</strong>
				<span>Free, no app store needed. It adds an icon to your home screen.</span>
			</div>
		</div>
		<div class="fga-pwa-steps" data-for="ios">
			<ol>
				<li>Tap the Share button <svg width="16" height="20" viewBox="0 0 16 20" aria-hidden="true"><path d="M8 1v12M4 5l4-4 4 4M3 8H1v11h14V8h-2" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg> in your browser bar</li>
				<li>Scroll down and choose <b>Add to Home Screen</b></li>
				<li>Tap <b>Add</b></li>
			</ol>
		</div>
		<div class="fga-pwa-steps" data-for="android">
			<ol>
				<li>Tap your browser's menu button (<b>&#8942;</b> or <b>&#8801;</b>)</li>
				<li>Choose <b>Install app</b> or <b>Add to Home screen</b></li>
				<li>Tap <b>Install</b> or <b>Add</b></li>
			</ol>
		</div>
		<div class="fga-pwa-steps" data-for="inapp">
			<p>You're viewing this inside another app. Open the menu (<b>&#8942;</b> or <b>&hellip;</b>) and choose <b>Open in browser</b>, <b>Open in Safari</b> or <b>Open in Chrome</b>, then tap <b>Add App</b> again.</p>
		</div>
		<button type="button" class="fga-pwa-ok">OK</button>
	</div>
</div>
<style>
.fga-pwa-btn{display:none;position:relative;isolation:isolate;overflow:hidden;align-items:center;gap:6px;margin-right:8px;padding:0 12px;height:38px;border:0;border-radius:4px;background:#043380;color:#fff;font-weight:700;font-size:14px;line-height:1;white-space:nowrap;cursor:pointer;box-shadow:0 2px 6px rgba(20,125,113,.4)}
.fga-pwa-btn.is-on{display:inline-flex}
/* A light that runs round the border: a spinning conic gradient behind a 2px-inset fill. */
.fga-pwa-btn::before{content:"";position:absolute;z-index:-2;left:50%;top:50%;width:220px;height:220px;margin:-110px 0 0 -110px;background:conic-gradient(transparent 0 65%,#ffd54a 85%,#fff 92%,transparent 100%);animation:fga-pwa-spin 2.4s linear infinite}
.fga-pwa-btn::after{content:"";position:absolute;z-index:-1;inset:2px;border-radius:3px;background:#043380}
.fga-pwa-btn:active::after{background:#022463}
.fga-pwa-btn i{font-size:18px}
@keyframes fga-pwa-spin{to{transform:rotate(1turn)}}
@media (prefers-reduced-motion:reduce){.fga-pwa-btn::before{animation:none;background:#ffd54a}}
.hp-menu--site-header .fga-pwa-btn span{display:inline}
#fga-pwa-sheet{position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.45);display:flex;align-items:flex-end;justify-content:center;padding:8px}
#fga-pwa-sheet[hidden]{display:none}
#fga-pwa-sheet .fga-pwa-card{position:relative;background:#fff;color:#222;border-radius:12px;padding:16px;width:100%;max-width:480px;font-size:15px;line-height:1.45;box-shadow:0 4px 24px rgba(0,0,0,.25)}
#fga-pwa-sheet .fga-pwa-row{display:flex;gap:12px;align-items:center;padding-right:24px}
#fga-pwa-sheet img{border-radius:12px;flex:none;border:1px solid #eee}
#fga-pwa-sheet strong{display:block;font-size:17px;color:#043380;margin-bottom:2px}
#fga-pwa-sheet .fga-pwa-steps{display:none;margin-top:14px}
#fga-pwa-sheet .fga-pwa-steps.is-on{display:block}
#fga-pwa-sheet ol{margin:0 0 0 22px;padding:0}
#fga-pwa-sheet li{margin-bottom:6px}
#fga-pwa-sheet p{margin:0}
#fga-pwa-sheet ol svg{vertical-align:-4px;color:#043380}
#fga-pwa-sheet .fga-pwa-ok{margin-top:14px;width:100%;border-radius:8px;padding:11px;font-size:15px;font-weight:600;border:0;background:#043380;color:#fff;cursor:pointer}
#fga-pwa-sheet .fga-pwa-close{position:absolute;top:4px;right:6px;background:none;border:0;font-size:26px;line-height:1;color:#888;padding:6px;cursor:pointer}
</style>
<script>
(function () {
	var swUrl = '/?fga-pwa-sw=1&v=<?php echo esc_js( FGA_PWA_VERSION ); ?>';
	if ('serviceWorker' in navigator) {
		window.addEventListener('load', function () {
			navigator.serviceWorker.register(swUrl, { scope: '/' }).catch(function () {});
		});
	}

	var ua = navigator.userAgent;
	var standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
	var isIOS = /iPhone|iPad|iPod/i.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
	var isMobile = isIOS || /Android/i.test(ua);
	var inAppBrowser = /FBAN|FBAV|FB_IAB|Instagram|Line\/|Twitter|TikTok|Snapchat|; wv\)/i.test(ua);
	if (standalone) {
		// Apple gives no install event, so count the first launch from the
		// home-screen icon instead. The installed app has its own storage,
		// so this fires once per install on both iPhone and Android.
		try {
			if (!localStorage.getItem('fgaPwaOpened')) {
				localStorage.setItem('fgaPwaOpened', String(Date.now()));
				if (typeof window.gtag === 'function') window.gtag('event', 'pwa_first_open', { platform: isIOS ? 'ios' : 'android' });
			}
		} catch (e) {}
		return;
	}
	if (!isMobile) return;

	var sheet = document.getElementById('fga-pwa-sheet');
	var actions = document.querySelector('.header-navbar__actions .hp-menu') || document.querySelector('.header-navbar__actions');
	if (!sheet || !actions) return;

	function track(name, platform) {
		if (typeof window.gtag === 'function') window.gtag('event', name, { platform: platform });
	}

	var btn = document.createElement('button');
	btn.type = 'button';
	btn.className = 'fga-pwa-btn';
	btn.innerHTML = '<i class="fas fa-mobile-alt" aria-hidden="true"></i><span>Add App</span>';
	actions.insertBefore(btn, actions.firstChild);
	btn.classList.add('is-on');

	var deferred = null;
	window.addEventListener('beforeinstallprompt', function (e) {
		e.preventDefault();
		deferred = e;
	});
	window.addEventListener('appinstalled', function () {
		track('pwa_installed', 'android');
		btn.classList.remove('is-on');
		closeSheet();
	});

	function openSheet(which) {
		var steps = sheet.querySelectorAll('.fga-pwa-steps');
		for (var i = 0; i < steps.length; i++) {
			steps[i].classList.toggle('is-on', steps[i].getAttribute('data-for') === which);
		}
		sheet.hidden = false;
		sheet.querySelector('.fga-pwa-ok').focus();
	}
	function closeSheet() {
		sheet.hidden = true;
	}
	sheet.querySelector('.fga-pwa-close').addEventListener('click', closeSheet);
	sheet.querySelector('.fga-pwa-ok').addEventListener('click', closeSheet);
	sheet.addEventListener('click', function (e) { if (e.target === sheet) closeSheet(); });
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeSheet(); });

	btn.addEventListener('click', function () {
		if (inAppBrowser) {
			track('pwa_button_click', 'inapp');
			openSheet('inapp');
		} else if (deferred) {
			// Android/Chromium with the browser's own install prompt ready.
			track('pwa_button_click', 'android_prompt');
			deferred.prompt();
			deferred.userChoice.then(function (choice) {
				track(choice.outcome === 'accepted' ? 'pwa_install_accepted' : 'pwa_install_declined', 'android');
			});
			deferred = null;
		} else if (isIOS) {
			track('pwa_button_click', 'ios');
			openSheet('ios');
		} else {
			track('pwa_button_click', 'android_manual');
			openSheet('android');
		}
	});
})();
</script>
	<?php
}, 20 );
