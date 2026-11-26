<?php
/**
 * Plugin Name: FreeBoatAdverts - System Message Sender
 * Description: Admin tool to send an occasional email to selected registered users. Queues recipients and drips them out via WP-Cron at a fixed rate (default: 3 per minute, i.e. one every 20 seconds) so the site's mail provider (Sendinblue/Brevo via WP Mail SMTP) doesn't see a burst and flag the sending domain.
 * Version: 1.0
 */

defined( 'ABSPATH' ) || exit;

define( 'FGA_SYSMSG_BATCH_SIZE', 3 );   // Emails sent per cron tick.
define( 'FGA_SYSMSG_INTERVAL', 20 );    // Seconds between each send within a tick.
define( 'FGA_SYSMSG_TABLE', 'fga_system_messages' );

// Brevo's API only reports *remaining* credits, not the plan total, so the
// daily limit itself has to be a constant here — update this if the Brevo
// plan ever changes. 300/day is their documented free-tier transactional cap.
define( 'FGA_SYSMSG_BREVO_DAILY_LIMIT', 300 );

// Stop sending system messages once this fraction of the daily limit has
// been used, reserving the rest for listing alerts, password resets,
// contact-form mail, etc. that need to keep working the rest of the day.
define( 'FGA_SYSMSG_BREVO_RESERVE_PCT', 0.25 );

/**
 * Creates the queue table on demand (mu-plugins have no activation hook).
 */
function fga_sysmsg_maybe_create_table() {
	global $wpdb;

	if ( get_option( 'fga_sysmsg_table_version' ) === '1' ) {
		return;
	}

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table_name      = $wpdb->prefix . FGA_SYSMSG_TABLE;
	$charset_collate = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE $table_name (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		user_id BIGINT UNSIGNED NOT NULL,
		email VARCHAR(100) NOT NULL,
		display_name VARCHAR(250) NOT NULL,
		subject VARCHAR(255) NOT NULL,
		body LONGTEXT NOT NULL,
		status VARCHAR(10) NOT NULL DEFAULT 'pending',
		error VARCHAR(255) NOT NULL DEFAULT '',
		created_at DATETIME NOT NULL,
		sent_at DATETIME NULL,
		PRIMARY KEY  (id),
		KEY status (status)
	) $charset_collate;";

	dbDelta( $sql );

	update_option( 'fga_sysmsg_table_version', '1' );
}
add_action( 'init', 'fga_sysmsg_maybe_create_table' );

/**
 * Registers the admin page under Users.
 */
add_action( 'admin_menu', function () {
	add_users_page(
		'System Message',
		'System Message',
		'manage_options',
		'fga-system-message',
		'fga_sysmsg_render_page'
	);
} );

/**
 * Handles form submissions (queue new message / cancel pending queue).
 */
add_action( 'admin_init', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( isset( $_POST['fga_sysmsg_action'] ) && 'queue' === $_POST['fga_sysmsg_action'] ) {
		check_admin_referer( 'fga_sysmsg_queue' );
		fga_sysmsg_handle_queue_submit();
	} elseif ( isset( $_POST['fga_sysmsg_action'] ) && 'test_send' === $_POST['fga_sysmsg_action'] ) {
		check_admin_referer( 'fga_sysmsg_queue' );
		fga_sysmsg_handle_test_send();
	} elseif ( isset( $_POST['fga_sysmsg_action'] ) && 'cancel' === $_POST['fga_sysmsg_action'] ) {
		check_admin_referer( 'fga_sysmsg_cancel' );
		fga_sysmsg_handle_cancel();
	}
} );

/**
 * Sends the composed subject/body straight to the current admin's own
 * email address, bypassing the queue entirely, so it can be previewed
 * before committing to a full send.
 */
function fga_sysmsg_handle_test_send() {
	$subject = sanitize_text_field( wp_unslash( $_POST['fga_subject'] ?? '' ) );
	$body    = sanitize_textarea_field( wp_unslash( $_POST['fga_body'] ?? '' ) );

	if ( '' === $subject || '' === $body ) {
		fga_sysmsg_redirect_with_notice( 'error', 'Subject and message body are required to send a test.' );
	}

	$to   = wp_get_current_user()->user_email;
	$sent = wp_mail( $to, '[TEST] ' . $subject, $body );

	fga_sysmsg_log( sprintf( 'TEST SEND to %s (admin user #%d): %s', $to, get_current_user_id(), $sent ? 'ok' : 'FAILED' ) );

	if ( $sent ) {
		fga_sysmsg_redirect_with_notice( 'success', sprintf( 'Test message sent to %s.', $to ) );
	} else {
		fga_sysmsg_redirect_with_notice( 'error', sprintf( 'Test message to %s failed (wp_mail returned false). Check the mail log.', $to ) );
	}
}

/**
 * Builds the recipient list, inserts queue rows, redirects with a notice.
 */
function fga_sysmsg_handle_queue_submit() {
	global $wpdb;

	$subject = sanitize_text_field( wp_unslash( $_POST['fga_subject'] ?? '' ) );
	$body    = sanitize_textarea_field( wp_unslash( $_POST['fga_body'] ?? '' ) );
	$target  = sanitize_key( $_POST['fga_target'] ?? 'all' );
	$exclude_raw = sanitize_textarea_field( wp_unslash( $_POST['fga_exclude'] ?? '' ) );

	if ( '' === $subject || '' === $body ) {
		fga_sysmsg_redirect_with_notice( 'error', 'Subject and message body are required.' );
	}

	$role_map = [
		'all'            => [],
		'administrator'  => [ 'administrator' ],
		'contributor'    => [ 'contributor' ],
		'subscriber'     => [ 'subscriber' ],
	];

	$args = [
		'fields'     => [ 'ID', 'user_email', 'display_name', 'user_login' ],
		// Always exclude accounts flagged as spam, regardless of target group.
		'meta_query' => [
			[
				'key'     => 'fga_spam_flagged',
				'compare' => 'NOT EXISTS',
			],
		],
	];

	if ( 'all' !== $target && isset( $role_map[ $target ] ) ) {
		$args['role__in'] = $role_map[ $target ];
	}

	/**
	 * Filters the get_users() args used to build the recipient list, so
	 * other tools (e.g. the bounce tracker) can add their own exclusions
	 * without editing this function directly.
	 */
	$args = apply_filters( 'fga_sysmsg_recipient_query_args', $args );

	$users = get_users( $args );

	// Parse exclude list: one identifier per line, matches ID, email, or login.
	$exclude = array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $exclude_raw ) ) );
	$exclude = array_map( 'strtolower', $exclude );

	$inserted = 0;
	$now      = current_time( 'mysql' );

	foreach ( $users as $user ) {
		if ( ! is_email( $user->user_email ) ) {
			continue;
		}

		if ( $exclude && (
			in_array( (string) $user->ID, $exclude, true ) ||
			in_array( strtolower( $user->user_email ), $exclude, true ) ||
			in_array( strtolower( $user->user_login ), $exclude, true )
		) ) {
			continue;
		}

		$wpdb->insert(
			$wpdb->prefix . FGA_SYSMSG_TABLE,
			[
				'user_id'      => $user->ID,
				'email'        => $user->user_email,
				'display_name' => $user->display_name,
				'subject'      => $subject,
				'body'         => $body,
				'status'       => 'pending',
				'created_at'   => $now,
			],
			[ '%d', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);

		$inserted++;
	}

	fga_sysmsg_log( sprintf( 'QUEUED %d messages ("%s") by admin user #%d', $inserted, $subject, get_current_user_id() ) );

	fga_sysmsg_ensure_cron_scheduled();

	$minutes = ceil( $inserted / FGA_SYSMSG_BATCH_SIZE );
	fga_sysmsg_redirect_with_notice( 'success', sprintf( 'Queued %d message(s). At %d per minute this will take roughly %d minute(s) to finish sending.', $inserted, FGA_SYSMSG_BATCH_SIZE, $minutes ) );
}

/**
 * Deletes all pending (not yet sent) queue rows.
 */
function fga_sysmsg_handle_cancel() {
	global $wpdb;

	$deleted = $wpdb->query( "DELETE FROM {$wpdb->prefix}" . FGA_SYSMSG_TABLE . " WHERE status = 'pending'" );

	fga_sysmsg_log( sprintf( 'CANCELLED %d pending messages by admin user #%d', (int) $deleted, get_current_user_id() ) );

	fga_sysmsg_redirect_with_notice( 'success', sprintf( 'Cancelled %d pending message(s).', (int) $deleted ) );
}

/**
 * Redirects back to the admin page with a one-off notice, then exits.
 *
 * @param string $type    "success" or "error".
 * @param string $message Notice text.
 */
function fga_sysmsg_redirect_with_notice( $type, $message ) {
	set_transient( 'fga_sysmsg_notice_' . get_current_user_id(), [ 'type' => $type, 'message' => $message ], 60 );
	wp_safe_redirect( admin_url( 'users.php?page=fga-system-message' ) );
	exit;
}

/**
 * Registers our custom cron interval and schedules the queue processor.
 */
function fga_sysmsg_ensure_cron_scheduled() {
	if ( ! wp_next_scheduled( 'fga_sysmsg_process_queue' ) ) {
		wp_schedule_event( time(), 'fga_sysmsg_minute', 'fga_sysmsg_process_queue' );
	}
}

add_filter( 'cron_schedules', function ( $schedules ) {
	$schedules['fga_sysmsg_minute'] = [
		'interval' => 60,
		'display'  => 'Every minute (FGA system messages)',
	];

	return $schedules;
} );

add_action( 'init', 'fga_sysmsg_ensure_cron_scheduled' );

/**
 * Sends up to FGA_SYSMSG_BATCH_SIZE queued messages, FGA_SYSMSG_INTERVAL
 * seconds apart. Runs once per real cron tick (every 60s per system crontab).
 */
/**
 * Checks Brevo's remaining daily send credits via their account API, so the
 * queue doesn't blindly attempt sends that Brevo will silently drop once the
 * free-plan quota is exhausted (their API accepts the request and returns
 * success regardless of whether any credit is left — wp_mail() has no way
 * to tell the difference on its own). Cached briefly so this doesn't add an
 * extra outbound request on every single cron tick.
 *
 * @return int|null Remaining credits, or null if it can't be determined
 *                   (wrong mailer configured, missing API key, Brevo API
 *                   error) — callers should treat null as "proceed as
 *                   before", not as "zero credits".
 */
function fga_sysmsg_get_brevo_credits() {
	$cached = get_transient( 'fga_sysmsg_brevo_credits' );
	if ( false !== $cached ) {
		return (int) $cached;
	}

	$smtp_options = get_option( 'wp_mail_smtp', [] );
	if ( ( $smtp_options['mail']['mailer'] ?? '' ) !== 'sendinblue' ) {
		return null;
	}
	$api_key = $smtp_options['sendinblue']['api_key'] ?? '';
	if ( ! $api_key ) {
		return null;
	}

	$response = wp_remote_get(
		'https://api.brevo.com/v3/account',
		[
			'headers' => [ 'api-key' => $api_key ],
			'timeout' => 10,
		]
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return null;
	}

	$body    = json_decode( wp_remote_retrieve_body( $response ), true );
	$credits = null;

	foreach ( (array) ( $body['plan'] ?? [] ) as $plan ) {
		if ( ( $plan['creditsType'] ?? '' ) === 'sendLimit' ) {
			$credits = (int) $plan['credits'];
			break;
		}
	}

	if ( null !== $credits ) {
		set_transient( 'fga_sysmsg_brevo_credits', $credits, 5 * MINUTE_IN_SECONDS );
	}

	return $credits;
}

add_action( 'fga_sysmsg_process_queue', function () {
	global $wpdb;

	// Prevent overlapping runs.
	if ( get_transient( 'fga_sysmsg_lock' ) ) {
		return;
	}
	set_transient( 'fga_sysmsg_lock', 1, 55 );

	// Don't attempt sends Brevo will just silently drop, and don't eat into
	// the reserve kept for other same-day mail (listing alerts, password
	// resets, contact forms). Leaves rows pending untouched — tries again
	// next tick once usage drops back under the reserve threshold (i.e.
	// tomorrow, once the daily quota resets).
	$credits = fga_sysmsg_get_brevo_credits();
	$reserve = (int) ceil( FGA_SYSMSG_BREVO_DAILY_LIMIT * FGA_SYSMSG_BREVO_RESERVE_PCT );
	if ( null !== $credits && $credits <= $reserve ) {
		fga_sysmsg_log( sprintf( 'SKIPPED this tick — Brevo has %d credit(s) left (reserve threshold is %d), waiting for quota to reset.', $credits, $reserve ) );
		delete_transient( 'fga_sysmsg_lock' );
		return;
	}

	$table = $wpdb->prefix . FGA_SYSMSG_TABLE;

	$rows = $wpdb->get_results(
		$wpdb->prepare( "SELECT * FROM $table WHERE status = 'pending' ORDER BY id ASC LIMIT %d", FGA_SYSMSG_BATCH_SIZE )
	);

	foreach ( $rows as $i => $row ) {
		$sent = wp_mail( $row->email, $row->subject, $row->body );

		if ( $sent ) {
			$wpdb->update(
				$table,
				[ 'status' => 'sent', 'sent_at' => current_time( 'mysql' ) ],
				[ 'id' => $row->id ],
				[ '%s', '%s' ],
				[ '%d' ]
			);
			fga_sysmsg_log( sprintf( 'SENT #%d to %s (user #%d)', $row->id, $row->email, $row->user_id ) );
		} else {
			$wpdb->update(
				$table,
				[ 'status' => 'failed', 'error' => 'wp_mail() returned false' ],
				[ 'id' => $row->id ],
				[ '%s', '%s' ],
				[ '%d' ]
			);
			fga_sysmsg_log( sprintf( 'FAILED #%d to %s (user #%d)', $row->id, $row->email, $row->user_id ) );
		}

		// Pace sends within this batch; skip the sleep after the last one.
		if ( $i < count( $rows ) - 1 ) {
			sleep( FGA_SYSMSG_INTERVAL );
		}
	}

	delete_transient( 'fga_sysmsg_lock' );
} );

/**
 * Appends a line to wp-content/fba-logs/system-messages.log (same
 * protected directory used by the message-spam blocker).
 *
 * @param string $line Log line (timestamp is prefixed automatically).
 */
function fga_sysmsg_log( $line ) {
	$dir  = WP_CONTENT_DIR . '/fba-logs';
	$file = $dir . '/system-messages.log';

	if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) ) {
		return;
	}

	if ( is_file( $file ) && filesize( $file ) > 5 * MB_IN_BYTES ) {
		@rename( $file, $file . '.1' );
	}

	@file_put_contents( $file, current_time( 'mysql' ) . ' | ' . $line . PHP_EOL, FILE_APPEND | LOCK_EX );
}

/**
 * Renders the admin page: compose form + queue status + recent log tail.
 */
function fga_sysmsg_render_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	global $wpdb;
	$table = $wpdb->prefix . FGA_SYSMSG_TABLE;

	$counts = $wpdb->get_results( "SELECT status, COUNT(*) AS c FROM $table GROUP BY status", OBJECT_K );
	$pending = isset( $counts['pending'] ) ? (int) $counts['pending']->c : 0;
	$sent    = isset( $counts['sent'] ) ? (int) $counts['sent']->c : 0;
	$failed  = isset( $counts['failed'] ) ? (int) $counts['failed']->c : 0;

	$notice = get_transient( 'fga_sysmsg_notice_' . get_current_user_id() );
	delete_transient( 'fga_sysmsg_notice_' . get_current_user_id() );

	$role_counts = count_users();
	?>
	<div class="wrap">
		<h1>System Message</h1>
		<p>Send an email to a group of registered users. Messages are queued and sent gradually
			(<?php echo (int) FGA_SYSMSG_BATCH_SIZE; ?> every 60 seconds, <?php echo (int) FGA_SYSMSG_INTERVAL; ?>s apart)
			so the mail provider doesn't see a burst.</p>

		<?php if ( $notice ) : ?>
			<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible">
				<p><?php echo esc_html( $notice['message'] ); ?></p>
			</div>
		<?php endif; ?>

		<h2>Queue status</h2>
		<p>
			<strong>Pending:</strong> <?php echo esc_html( $pending ); ?> &nbsp;|&nbsp;
			<strong>Sent:</strong> <?php echo esc_html( $sent ); ?> &nbsp;|&nbsp;
			<strong>Failed:</strong> <?php echo esc_html( $failed ); ?>
		</p>

		<?php if ( $pending > 0 ) : ?>
			<form method="post">
				<?php wp_nonce_field( 'fga_sysmsg_cancel' ); ?>
				<input type="hidden" name="fga_sysmsg_action" value="cancel">
				<p><button type="submit" class="button" onclick="return confirm('Cancel all pending messages that have not been sent yet?');">Cancel pending queue (<?php echo esc_html( $pending ); ?>)</button></p>
			</form>
		<?php endif; ?>

		<hr>

		<h2>Compose new message</h2>
		<form method="post">
			<?php wp_nonce_field( 'fga_sysmsg_queue' ); ?>

			<table class="form-table">
				<tr>
					<th><label for="fga_target">Recipients</label></th>
					<td>
						<select name="fga_target" id="fga_target">
							<option value="all">All registered users (<?php echo esc_html( $role_counts['total_users'] ); ?>)</option>
							<option value="contributor">Contributors / sellers only (<?php echo esc_html( $role_counts['avail_roles']['contributor'] ?? 0 ); ?>)</option>
							<option value="subscriber">Subscribers only (<?php echo esc_html( $role_counts['avail_roles']['subscriber'] ?? 0 ); ?>)</option>
							<option value="administrator">Administrators only (<?php echo esc_html( $role_counts['avail_roles']['administrator'] ?? 0 ); ?>)</option>
						</select>
					</td>
				</tr>
				<tr>
					<th><label for="fga_exclude">Exclude (optional)</label></th>
					<td>
						<textarea name="fga_exclude" id="fga_exclude" rows="3" cols="50" placeholder="One user ID, email or username per line to skip"></textarea>
						<p class="description">Use this to skip known spam/scam accounts.</p>
					</td>
				</tr>
				<tr>
					<th><label for="fga_subject">Subject</label></th>
					<td><input type="text" name="fga_subject" id="fga_subject" class="regular-text" required></td>
				</tr>
				<tr>
					<th><label for="fga_body">Message</label></th>
					<td><textarea name="fga_body" id="fga_body" rows="10" cols="60" required></textarea></td>
				</tr>
			</table>

			<p>
				<button type="submit" name="fga_sysmsg_action" value="test_send" class="button">Send test to me (<?php echo esc_html( wp_get_current_user()->user_email ); ?>)</button>
				<button type="submit" name="fga_sysmsg_action" value="queue" class="button button-primary" onclick="return confirm('Queue this message for the selected recipients?');">Queue message</button>
			</p>
		</form>

		<hr>

		<h2>Recent activity</h2>
		<pre style="background:#fff;border:1px solid #ccd0d4;padding:10px;max-height:300px;overflow:auto;"><?php
		$log_file = WP_CONTENT_DIR . '/fba-logs/system-messages.log';
		if ( is_file( $log_file ) ) {
			$lines = array_slice( file( $log_file ), -20 );
			echo esc_html( implode( '', $lines ) );
		} else {
			echo 'No activity yet.';
		}
		?></pre>
	</div>
	<?php
}
