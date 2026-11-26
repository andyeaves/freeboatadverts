<?php
/**
 * Plugin Name: FreeBoatAdverts - Email Bounce Tracker
 * Description: Receives Brevo's delivery webhook and flags a user's account
 *              when their email address genuinely hard-bounces or is
 *              reported invalid, so future broadcasts (system messages,
 *              listing alerts, etc.) skip them automatically instead of
 *              wasting send quota on a dead address every time.
 * Version: 1.0
 */

defined( 'ABSPATH' ) || exit;

define( 'FGA_BOUNCE_META_KEY', 'fga_email_invalid' );
define( 'FGA_BOUNCE_TOKEN_OPTION', 'fga_bounce_webhook_token' );

// Only these events are an unambiguous signal that the address itself is
// bad. Deliberately NOT including 'blocked' — that can fire for reasons
// that have nothing to do with the recipient (e.g. the sending account
// itself running out of credits, as happened 2026-08-30).
define( 'FGA_BOUNCE_EVENTS', [ 'hardBounce', 'invalid' ] );

/**
 * Generates the webhook's shared-secret token on first use, so the
 * endpoint can reject requests that don't have it.
 *
 * @return string
 */
function fga_bounce_get_token() {
	$token = get_option( FGA_BOUNCE_TOKEN_OPTION );
	if ( ! $token ) {
		$token = wp_generate_password( 32, false );
		update_option( FGA_BOUNCE_TOKEN_OPTION, $token, false );
	}
	return $token;
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'fga/v1',
			'/brevo-webhook',
			[
				'methods'             => 'POST',
				'callback'            => 'fga_bounce_handle_webhook',
				'permission_callback' => function ( $request ) {
					return hash_equals( fga_bounce_get_token(), (string) $request->get_param( 'token' ) );
				},
			]
		);
	}
);

/**
 * Handles one Brevo webhook event. Brevo can also batch multiple events in
 * a single request as a JSON array — support both shapes.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function fga_bounce_handle_webhook( $request ) {
	$body   = json_decode( $request->get_body(), true );
	$events = is_array( $body ) && array_is_list( $body ) ? $body : [ $body ];

	foreach ( $events as $event ) {
		if ( ! is_array( $event ) ) {
			continue;
		}

		$event_type = $event['event'] ?? '';
		$email      = $event['email'] ?? '';

		if ( ! in_array( $event_type, FGA_BOUNCE_EVENTS, true ) || ! is_email( $email ) ) {
			continue;
		}

		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			continue;
		}

		if ( get_user_meta( $user->ID, FGA_BOUNCE_META_KEY, true ) ) {
			continue; // Already flagged.
		}

		update_user_meta( $user->ID, FGA_BOUNCE_META_KEY, 1 );
		update_user_meta( $user->ID, 'fga_email_invalid_reason', sanitize_text_field( $event_type ) );
		update_user_meta( $user->ID, 'fga_email_invalid_date', current_time( 'mysql' ) );

		fga_bounce_log( sprintf( 'FLAGGED user #%d (%s) — Brevo reported "%s"', $user->ID, $email, $event_type ) );
	}

	return new WP_REST_Response( [ 'ok' => true ], 200 );
}

/**
 * Adds the exclusion to the system-message queue's recipient query, the
 * same way it already excludes spam-flagged accounts.
 *
 * @param array $args get_users() args being built by fga_sysmsg_handle_queue_submit().
 * @return array
 */
add_filter(
	'fga_sysmsg_recipient_query_args',
	function ( $args ) {
		$args['meta_query'][] = [
			'key'     => FGA_BOUNCE_META_KEY,
			'compare' => 'NOT EXISTS',
		];
		return $args;
	}
);

/**
 * Shows a "Bad email" column on the Users list table, same pattern as the
 * spam-flag tool.
 */
add_filter(
	'manage_users_columns',
	function ( $columns ) {
		$columns['fga_email_invalid'] = 'Bad email';
		return $columns;
	}
);

add_filter(
	'manage_users_custom_column',
	function ( $value, $column_name, $user_id ) {
		if ( 'fga_email_invalid' === $column_name ) {
			if ( get_user_meta( $user_id, FGA_BOUNCE_META_KEY, true ) ) {
				$reason = get_user_meta( $user_id, 'fga_email_invalid_reason', true );
				$date   = get_user_meta( $user_id, 'fga_email_invalid_date', true );
				return '<span style="color:#a00;font-weight:600;">' . esc_html( $reason ?: 'Flagged' ) . '</span>' . ( $date ? '<br><small>' . esc_html( $date ) . '</small>' : '' );
			}
			return '&#8212;';
		}
		return $value;
	},
	10,
	3
);

/**
 * Logs to the same protected fba-logs directory used by the other tools.
 *
 * @param string $line Log line.
 */
function fga_bounce_log( $line ) {
	$dir  = WP_CONTENT_DIR . '/fba-logs';
	$file = $dir . '/bounce-tracker.log';

	if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) ) {
		return;
	}

	if ( is_file( $file ) && filesize( $file ) > 5 * MB_IN_BYTES ) {
		@rename( $file, $file . '.1' );
	}

	@file_put_contents( $file, current_time( 'mysql' ) . ' | ' . $line . PHP_EOL, FILE_APPEND | LOCK_EX );
}
