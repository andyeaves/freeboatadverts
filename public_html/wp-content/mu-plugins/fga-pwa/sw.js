/*
 * Free Boat Adverts service worker.
 * Served from /?fga-pwa-sw=1 (see fga-pwa.php) so its scope is the whole site.
 * Deliberately caches nothing: every request goes to the network as normal.
 * Its jobs are to make the site installable, to show a friendly page
 * instead of the browser's error when a page is opened with no signal, and
 * to display push notifications sent by fga-push.php.
 */

const OFFLINE_HTML = `<!doctype html>
<html lang="en-GB"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Offline - Free Boat Adverts</title>
<style>
body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#fff;color:#222;display:flex;min-height:100vh;align-items:center;justify-content:center;text-align:center;padding:24px;box-sizing:border-box}
h1{font-size:1.4rem;color:#147d71;margin:16px 0 8px}
p{margin:0 0 20px;color:#555}
button{background:#147d71;color:#fff;border:0;border-radius:6px;padding:12px 24px;font-size:1rem}
</style></head><body><div>
<img src="/wp-content/mu-plugins/fga-pwa/icon-192.png" width="96" height="96" alt="">
<h1>You're offline</h1>
<p>Check your signal and try again.</p>
<button onclick="location.reload()">Try again</button>
</div></body></html>`;

self.addEventListener('install', (event) => {
	event.waitUntil(
		caches.open('fga-pwa-v1').then((cache) => cache.add('/wp-content/mu-plugins/fga-pwa/icon-192.png'))
	);
	self.skipWaiting();
});

self.addEventListener('activate', (event) => {
	event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', (event) => {
	if (event.request.method !== 'GET') {
		return; // Form posts (login, messages, listing submit) go straight to the network.
	}
	if (event.request.mode !== 'navigate') {
		// Icon for the offline page; everything else untouched.
		if (event.request.url.endsWith('/fga-pwa/icon-192.png')) {
			event.respondWith(caches.match(event.request).then((r) => r || fetch(event.request)));
		}
		return;
	}
	event.respondWith(
		fetch(event.request).catch(() =>
			new Response(OFFLINE_HTML, { headers: { 'Content-Type': 'text/html; charset=utf-8' } })
		)
	);
});

// Push notifications from fga-push.php. Payload: { title, body, url, tag }.
self.addEventListener('push', (event) => {
	let data = {};
	try {
		data = event.data ? event.data.json() : {};
	} catch (e) {}
	event.waitUntil(
		self.registration.showNotification(data.title || 'Free Boat Adverts', {
			body: data.body || '',
			icon: '/wp-content/mu-plugins/fga-pwa/icon-192.png',
			badge: '/wp-content/mu-plugins/fga-pwa/icon-192.png',
			tag: data.tag || undefined,
			renotify: !!data.tag,
			data: { url: data.url || '/' },
		})
	);
});

// Tapping a notification focuses an open tab on that page, or opens it.
self.addEventListener('notificationclick', (event) => {
	event.notification.close();
	const url = new URL(event.notification.data.url, self.location.origin).href;
	event.waitUntil(
		self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((tabs) => {
			for (const tab of tabs) {
				if (tab.url.split('#')[0] === url.split('#')[0] && 'focus' in tab) {
					return tab.navigate(url).then((t) => (t || tab).focus());
				}
			}
			return self.clients.openWindow(url);
		})
	);
});
