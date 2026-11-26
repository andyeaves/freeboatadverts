<?php
/**
 * Plugin Name: FGA Push Notifications
 * Description: Web push notifications for logged-in users, delivered through the fga-pwa service worker. Users opt in from a small card ("Get alerts on your phone") shown on account pages, after setting a search alert or after sending a message; iPhone users are asked to add the app first (Apple only allows web push for home-screen apps, iOS 16.4+). Subscriptions live in {prefix}fga_push_subs. Currently notifies: new HivePress messages. Sending happens after the response is flushed (fastcgi_finish_request) so it never slows the page. Library: minishlink/web-push, installed with Composer in private/fga-push/ (outside the web root). VAPID keys are generated on first use and stored in the fga_push_vapid option. GA4 events: push_prompt_shown (reason), push_enabled, push_denied, push_dismissed.
 */

defined( 'ABSPATH' ) || exit;

define( 'FGA_PUSH_VENDOR', dirname( ABSPATH ) . '/private/fba-push/vendor/autoload.php' );

function fga_push_table() {
	global $wpdb;
	return $wpdb->prefix . 'fga_push_subs';
}

// Create the subscriptions table once.
add_action( 'init', function () {
	if ( get_option( 'fga_push_db' ) === '1' ) {
		return;
	}
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( 'CREATE TABLE ' . fga_push_table() . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		user_id bigint(20) unsigned NOT NULL,
		endpoint text NOT NULL,
		endpoint_hash char(64) NOT NULL,
		p256dh varchar(255) NOT NULL,
		auth varchar(255) NOT NULL,
		platform varchar(20) NOT NULL DEFAULT '',
		created datetime NOT NULL,
		last_used datetime DEFAULT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY endpoint_hash (endpoint_hash),
		KEY user_id (user_id)
	) {$wpdb->get_charset_collate()};" );
	update_option( 'fga_push_db', '1' );
} );

// VAPID keys: generated once, never autoloaded.
function fga_push_keys() {
	$keys = get_option( 'fga_push_vapid' );
	if ( empty( $keys['publicKey'] ) ) {
		require_once FGA_PUSH_VENDOR;
		$keys = \Minishlink\WebPush\VAPID::createVapidKeys();
		add_option( 'fga_push_vapid', $keys, '', 'no' );
	}
	return $keys;
}

// ---------------------------------------------------------------------
// REST: subscribe / unsubscribe / test (logged-in users, cookie + nonce).
// ---------------------------------------------------------------------
add_action( 'rest_api_init', function () {
	$logged_in = function () {
		return is_user_logged_in();
	};

	register_rest_route( 'fga/v1', '/push/subscribe', [
		'methods'             => 'POST',
		'permission_callback' => $logged_in,
		'callback'            => function ( WP_REST_Request $request ) {
			global $wpdb;
			$sub      = (array) $request->get_param( 'subscription' );
			$endpoint = (string) ( $sub['endpoint'] ?? '' );
			$p256dh   = (string) ( $sub['keys']['p256dh'] ?? '' );
			$auth     = (string) ( $sub['keys']['auth'] ?? '' );
			$b64url   = '/^[A-Za-z0-9_-]+={0,2}$/';

			if ( strpos( $endpoint, 'https://' ) !== 0 || strlen( $endpoint ) > 1000 || ! preg_match( $b64url, $p256dh ) || ! preg_match( $b64url, $auth ) ) {
				return new WP_Error( 'fga_push_invalid', 'Invalid subscription', [ 'status' => 400 ] );
			}

			$wpdb->replace( fga_push_table(), [
				'user_id'       => get_current_user_id(),
				'endpoint'      => $endpoint,
				'endpoint_hash' => hash( 'sha256', $endpoint ),
				'p256dh'        => $p256dh,
				'auth'          => $auth,
				'platform'      => sanitize_key( $request->get_param( 'platform' ) ),
				'created'       => current_time( 'mysql', true ),
			] );

			return [ 'ok' => true ];
		},
	] );

	register_rest_route( 'fga/v1', '/push/unsubscribe', [
		'methods'             => 'POST',
		'permission_callback' => $logged_in,
		'callback'            => function ( WP_REST_Request $request ) {
			global $wpdb;
			$wpdb->delete( fga_push_table(), [
				'endpoint_hash' => hash( 'sha256', (string) $request->get_param( 'endpoint' ) ),
				'user_id'       => get_current_user_id(),
			] );
			return [ 'ok' => true ];
		},
	] );

	register_rest_route( 'fga/v1', '/push/test', [
		'methods'             => 'POST',
		'permission_callback' => $logged_in,
		'callback'            => function () {
			$user_id = get_current_user_id();
			if ( get_transient( 'fga_push_test_' . $user_id ) ) {
				return new WP_Error( 'fga_push_wait', 'Please wait a moment', [ 'status' => 429 ] );
			}
			set_transient( 'fga_push_test_' . $user_id, 1, 30 );
			fga_push_queue( $user_id, [
				'title' => 'Alerts are on',
				'body'  => "You'll get new messages from Free Boat Adverts here.",
				'url'   => home_url( '/' ),
				'tag'   => 'fga-test',
			] );
			return [ 'ok' => true ];
		},
	] );
} );

add_action( 'deleted_user', function ( $user_id ) {
	global $wpdb;
	$wpdb->delete( fga_push_table(), [ 'user_id' => $user_id ] );
} );

// ---------------------------------------------------------------------
// Sending. Notifications are queued during the request and sent at
// shutdown, after the response has gone to the browser.
// ---------------------------------------------------------------------
function fga_push_queue( $user_id, array $payload ) {
	global $fga_push_queue;
	if ( empty( $fga_push_queue ) ) {
		$fga_push_queue = [];
		add_action( 'shutdown', 'fga_push_flush', 99 );
	}
	$fga_push_queue[] = [ (int) $user_id, $payload ];
}

function fga_push_flush() {
	global $fga_push_queue, $wpdb;
	if ( empty( $fga_push_queue ) ) {
		return;
	}
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		fastcgi_finish_request();
	}

	try {
		require_once FGA_PUSH_VENDOR;
		$keys = fga_push_keys();
		$push = new \Minishlink\WebPush\WebPush(
			[ 'VAPID' => [ 'subject' => home_url( '/' ), 'publicKey' => $keys['publicKey'], 'privateKey' => $keys['privateKey'] ] ],
			[ 'TTL' => DAY_IN_SECONDS, 'urgency' => 'high' ],
			10
		);

		foreach ( $fga_push_queue as list( $user_id, $payload ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT endpoint, p256dh, auth FROM ' . fga_push_table() . ' WHERE user_id = %d', $user_id ) );
			foreach ( $rows as $row ) {
				$push->queueNotification(
					\Minishlink\WebPush\Subscription::create( [
						'endpoint'        => $row->endpoint,
						'publicKey'       => $row->p256dh,
						'authToken'       => $row->auth,
						'contentEncoding' => 'aes128gcm',
					] ),
					wp_json_encode( $payload )
				);
			}
		}
		$fga_push_queue = [];

		foreach ( $push->flush() as $report ) {
			$hash = hash( 'sha256', $report->getEndpoint() );
			if ( $report->isSuccess() ) {
				$wpdb->update( fga_push_table(), [ 'last_used' => current_time( 'mysql', true ) ], [ 'endpoint_hash' => $hash ] );
			} elseif ( $report->isSubscriptionExpired() ) {
				$wpdb->delete( fga_push_table(), [ 'endpoint_hash' => $hash ] ); // Phone unsubscribed or app removed.
			} else {
				error_log( 'fga-push: ' . $report->getReason() );
			}
		}
	} catch ( \Throwable $e ) {
		error_log( 'fga-push: ' . $e->getMessage() );
	}
}

// New HivePress message -> notify the recipient.
add_action( 'hivepress/v1/models/message/create', function ( $message_id, $message ) {
	$recipient = (int) $message->get_recipient__id();
	$sender    = (int) $message->get_sender__id();
	if ( ! $recipient || $recipient === $sender ) {
		return;
	}

	$title = $message->get_listing__id()
		? 'New reply about "' . $message->get_listing__title() . '"'
		: 'New message from ' . $message->get_sender__display_name();
	$body  = wp_trim_words( wp_strip_all_tags( (string) $message->get_text() ), 20 );

	fga_push_queue( $recipient, [
		'title' => $title,
		'body'  => $body,
		'url'   => hivepress()->router->get_url( 'messages_view_page', [ 'user_id' => $sender ] ) . '#message-' . $message_id,
		'tag'   => 'fga-msg-' . $sender, // Several messages from one person replace each other.
	] );
}, 20, 2 );

// ---------------------------------------------------------------------
// Opt-in card (logged-in users only; those pages are never page-cached).
// ---------------------------------------------------------------------
add_action( 'wp_footer', function () {
	if ( ! is_user_logged_in() ) {
		return;
	}
	$config = [
		'key'     => fga_push_keys()['publicKey'],
		'rest'    => esc_url_raw( rest_url( 'fga/v1/push' ) ),
		'nonce'   => wp_create_nonce( 'wp_rest' ),
		'account' => strpos( $_SERVER['REQUEST_URI'] ?? '', '/account/' ) === 0,
	];
	?>
<style>
#fga-push-card{position:fixed;left:12px;right:12px;bottom:12px;z-index:99998;max-width:420px;margin:0 auto;background:#fff;color:#222;border-radius:12px;box-shadow:0 6px 28px rgba(0,0,0,.22);padding:14px 16px;font-size:15px;line-height:1.4}
#fga-push-card .fga-push-row{display:flex;gap:12px;align-items:flex-start}
#fga-push-card .fga-push-ico{flex:none;width:38px;height:38px;border-radius:9px;background:#e6ecf6;color:#043380;display:flex;align-items:center;justify-content:center;font-size:18px}
#fga-push-card strong{display:block;color:#043380;font-size:16px;margin-bottom:2px}
#fga-push-card .fga-push-actions{display:flex;gap:10px;justify-content:flex-end;margin-top:12px}
#fga-push-card button{height:38px;padding:0 16px;border-radius:6px;font-size:15px;font-weight:700;cursor:pointer}
#fga-push-card .fga-push-yes{background:#043380;border:1px solid #043380;color:#fff}
#fga-push-card .fga-push-no{background:none;border:0;color:#666}
</style>
<script>
window.fgaPush = <?php echo wp_json_encode( $config ); ?>;
(function () {
	var C = window.fgaPush;
	var ua = navigator.userAgent;
	var isIOS = /iPhone|iPad|iPod/i.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
	var supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
	var inApp = window.fgaDisplayMode === 'app';

	function store(k, v) { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) {} }
	function track(name, params) { if (typeof window.gtag === 'function') window.gtag('event', name, params || {}); }
	function keyBytes(s) {
		var b = atob((s + '='.repeat((4 - s.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/'));
		var a = new Uint8Array(b.length);
		for (var i = 0; i < b.length; i++) a[i] = b.charCodeAt(i);
		return a;
	}
	function post(path, body) {
		return fetch(C.rest + path, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': C.nonce },
			body: JSON.stringify(body || {})
		}).then(function (r) { return r.ok ? r.json() : Promise.reject(r); });
	}
	function subscribe() {
		return navigator.serviceWorker.ready.then(function (reg) {
			return reg.pushManager.getSubscription().then(function (s) {
				return s || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(C.key) });
			});
		}).then(function (s) {
			return post('/subscribe', { subscription: s.toJSON(), platform: isIOS ? 'ios' : (/Android/i.test(ua) ? 'android' : 'desktop') });
		});
	}

	// Already allowed on this device: keep the server's copy up to date.
	if (supported && Notification.permission === 'granted') subscribe().catch(function () {});

	function eligible() {
		var dismissed = +store('fgaPushDismissed') || 0;
		if (Date.now() - dismissed < 14 * 864e5) return false;
		if (supported) return Notification.permission === 'default';
		return isIOS && !inApp; // iPhone in Safari: suggest adding the app first.
	}

	function show(reason) {
		if (!eligible() || document.getElementById('fga-push-card')) return;
		var needsApp = !supported;
		var card = document.createElement('div');
		card.id = 'fga-push-card';
		card.setAttribute('role', 'dialog');
		card.innerHTML = '<div class="fga-push-row"><span class="fga-push-ico"><i class="fas fa-bell" aria-hidden="true"></i></span><div>'
			+ '<strong>Get alerts on your phone</strong><span class="fga-push-text">'
			+ (needsApp ? 'Add the Free Boat Adverts app to your home screen to get new messages on your iPhone.' : 'New messages straight to your phone, so you never miss a buyer or seller.')
			+ '</span></div></div><div class="fga-push-actions"><button type="button" class="fga-push-no">Not now</button>'
			+ '<button type="button" class="fga-push-yes">' + (needsApp ? 'Add App' : 'Turn on') + '</button></div>';
		document.body.appendChild(card);
		track('push_prompt_shown', { reason: reason });

		function close() { card.remove(); }
		card.querySelector('.fga-push-no').addEventListener('click', function () {
			store('fgaPushDismissed', String(Date.now()));
			track('push_dismissed');
			close();
		});
		card.querySelector('.fga-push-yes').addEventListener('click', function () {
			if (needsApp) {
				close();
				var addApp = document.querySelector('.fga-pwa-btn');
				if (addApp) addApp.click();
				return;
			}
			Notification.requestPermission().then(function (p) {
				if (p !== 'granted') { track('push_denied'); close(); return; }
				subscribe().then(function () { return post('/test'); }).then(function () {
					track('push_enabled');
					card.querySelector('.fga-push-text').textContent = "Done! We've sent a test notification to this device.";
					card.querySelector('.fga-push-actions').remove();
					setTimeout(close, 4000);
				}).catch(function () {
					card.querySelector('.fga-push-text').textContent = 'Something went wrong. Please try again later.';
					setTimeout(close, 4000);
				});
			});
		});
	}

	// When to ask: on account pages, just after setting a search alert, or after sending a message.
	if (C.account) setTimeout(function () { show('account'); }, 1500);
	document.addEventListener('click', function (e) {
		if (e.target.closest('.fga-alert-btn, .hp-form--listing-filter .hp-form__footer a[data-component="toggle"]')) {
			setTimeout(function () { show('alert'); }, 1500);
		}
	});
	document.addEventListener('submit', function (e) {
		if (e.target.closest('.hp-form--message-send')) setTimeout(function () { show('message'); }, 2000);
	}, true);
})();
</script>
	<?php
}, 100 );
