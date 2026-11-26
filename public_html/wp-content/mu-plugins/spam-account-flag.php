<?php
/**
 * Plugin Name: FreeBoatAdverts - Spam Account Flag
 * Description: Adds a "Flag as spam" / "Restore" bulk action to Users. Flagging strips the account's role (no capabilities, can't log into wp-admin or use HivePress features that require a role) while keeping the account on file. The original role is saved so it can be restored. Flagged accounts are excluded from the System Message tool automatically.
 * Version: 1.0
 */

defined( 'ABSPATH' ) || exit;

define( 'FGA_SPAM_FLAG_META', 'fga_spam_flagged' );
define( 'FGA_SPAM_ORIGINAL_ROLES_META', 'fga_spam_original_roles' );

/**
 * Strips a user's role(s) and marks them as spam-flagged. Saves their
 * original roles so the action can be reversed. Refuses to touch
 * administrators as a safety guard against accidental bulk-select mistakes.
 *
 * @param int $user_id User to flag.
 * @return true|WP_Error
 */
function fga_flag_user_as_spam( $user_id ) {
	$user = get_userdata( $user_id );

	if ( ! $user ) {
		return new WP_Error( 'fga_no_user', 'User not found.' );
	}

	if ( in_array( 'administrator', (array) $user->roles, true ) ) {
		return new WP_Error( 'fga_is_admin', 'Refusing to flag an administrator account.' );
	}

	if ( get_user_meta( $user_id, FGA_SPAM_FLAG_META, true ) ) {
		return true; // Already flagged.
	}

	$previous_roles = $user->roles;

	update_user_meta( $user_id, FGA_SPAM_ORIGINAL_ROLES_META, $previous_roles );
	update_user_meta( $user_id, FGA_SPAM_FLAG_META, 1 );
	update_user_meta( $user_id, 'fga_spam_flagged_date', current_time( 'mysql' ) );

	$user->set_role( '' ); // Removes all roles/capabilities.

	fga_spam_log( sprintf( 'FLAGGED user #%d (%s / %s) as spam. Previous roles: %s', $user_id, $user->user_login, $user->user_email, implode( ',', $previous_roles ) ) );

	return true;
}

/**
 * Restores a previously flagged user's original role(s).
 *
 * @param int $user_id User to restore.
 * @return true|WP_Error
 */
function fga_unflag_user_as_spam( $user_id ) {
	$user = get_userdata( $user_id );

	if ( ! $user ) {
		return new WP_Error( 'fga_no_user', 'User not found.' );
	}

	$original_roles = get_user_meta( $user_id, FGA_SPAM_ORIGINAL_ROLES_META, true );
	$original_roles = is_array( $original_roles ) && $original_roles ? $original_roles : [ 'subscriber' ];

	$user->set_role( array_shift( $original_roles ) );
	foreach ( $original_roles as $extra_role ) {
		$user->add_role( $extra_role );
	}

	delete_user_meta( $user_id, FGA_SPAM_FLAG_META );
	delete_user_meta( $user_id, FGA_SPAM_ORIGINAL_ROLES_META );
	delete_user_meta( $user_id, 'fga_spam_flagged_date' );

	fga_spam_log( sprintf( 'RESTORED user #%d (%s / %s), role(s): %s', $user_id, $user->user_login, $user->user_email, implode( ',', $user->roles ) ) );

	return true;
}

/**
 * Adds bulk actions to the Users list table.
 */
add_filter( 'bulk_actions-users', function ( $actions ) {
	$actions['fga_flag_spam']   = 'Flag as spam (remove role)';
	$actions['fga_unflag_spam'] = 'Restore role (unflag)';

	return $actions;
} );

/**
 * Handles the bulk actions.
 */
add_filter( 'handle_bulk_actions-users', function ( $redirect_to, $doaction, $user_ids ) {
	if ( ! current_user_can( 'promote_users' ) ) {
		return $redirect_to;
	}

	if ( 'fga_flag_spam' === $doaction ) {
		$done = 0;
		foreach ( $user_ids as $user_id ) {
			if ( true === fga_flag_user_as_spam( (int) $user_id ) ) {
				$done++;
			}
		}
		$redirect_to = add_query_arg( 'fga_spam_flagged', $done, $redirect_to );
	} elseif ( 'fga_unflag_spam' === $doaction ) {
		$done = 0;
		foreach ( $user_ids as $user_id ) {
			if ( true === fga_unflag_user_as_spam( (int) $user_id ) ) {
				$done++;
			}
		}
		$redirect_to = add_query_arg( 'fga_spam_unflagged', $done, $redirect_to );
	}

	return $redirect_to;
}, 10, 3 );

/**
 * Shows an admin notice after the bulk action redirect.
 */
add_action( 'admin_notices', function () {
	if ( ! empty( $_GET['fga_spam_flagged'] ) ) {
		printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( sprintf( 'Flagged %d account(s) as spam and removed their role.', (int) $_GET['fga_spam_flagged'] ) ) );
	}
	if ( ! empty( $_GET['fga_spam_unflagged'] ) ) {
		printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( sprintf( 'Restored role for %d account(s).', (int) $_GET['fga_spam_unflagged'] ) ) );
	}
} );

/**
 * Adds a "Spam flagged" column to the Users list table.
 */
add_filter( 'manage_users_columns', function ( $columns ) {
	$columns['fga_spam'] = 'Spam flag';

	return $columns;
} );

add_filter( 'manage_users_custom_column', function ( $value, $column_name, $user_id ) {
	if ( 'fga_spam' === $column_name ) {
		if ( get_user_meta( $user_id, FGA_SPAM_FLAG_META, true ) ) {
			$date = get_user_meta( $user_id, 'fga_spam_flagged_date', true );
			return '<span style="color:#a00;font-weight:600;">Flagged</span>' . ( $date ? '<br><small>' . esc_html( $date ) . '</small>' : '' );
		}

		return '&#8212;';
	}

	return $value;
}, 10, 3 );

/**
 * Adds a "Spam flagged" view/filter link above the Users list table.
 */
add_filter( 'views_users', function ( $views ) {
	global $wpdb;

	$count = (int) $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = '1'",
		FGA_SPAM_FLAG_META
	) );

	$class = ! empty( $_GET['fga_spam_view'] ) ? 'current' : '';
	$url   = add_query_arg( 'fga_spam_view', '1', admin_url( 'users.php' ) );

	$views['fga_spam'] = sprintf( '<a href="%s" class="%s">Spam flagged <span class="count">(%d)</span></a>', esc_url( $url ), esc_attr( $class ), $count );

	return $views;
} );

add_action( 'pre_get_users', function ( $query ) {
	if ( is_admin() && ! empty( $_GET['fga_spam_view'] ) && $query->get( 'meta_key' ) !== FGA_SPAM_FLAG_META ) {
		$query->set( 'meta_key', FGA_SPAM_FLAG_META );
		$query->set( 'meta_value', 1 );
	}
} );

/**
 * Logs to the same protected fba-logs directory used by the other tools.
 *
 * @param string $line Log line.
 */
function fga_spam_log( $line ) {
	$dir  = WP_CONTENT_DIR . '/fba-logs';
	$file = $dir . '/spam-accounts.log';

	if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) ) {
		return;
	}

	if ( is_file( $file ) && filesize( $file ) > 5 * MB_IN_BYTES ) {
		@rename( $file, $file . '.1' );
	}

	@file_put_contents( $file, current_time( 'mysql' ) . ' | ' . $line . PHP_EOL, FILE_APPEND | LOCK_EX );
}
