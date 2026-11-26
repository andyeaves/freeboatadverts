<?php
/**
 * Plugin Name: FreeBoatAdverts - Profile Links
 * Description: Optional Facebook / Instagram / YouTube / TikTok on member (vendor) profiles, so buyers and sellers can check who they're dealing with. Own page "Profile links" ([fga_profile_links], option fga_profile_links_page) near the top of the account menu, a nudge card on account pages until links are added or the card is dismissed, and the same fields under Account > Settings. Members can type a username, @username, paste a link, or (Facebook) just their name: links are cut down to the handle, the @ is handled for them, a Facebook name is shown as plain text. Links to any other site are refused, so profiles can't carry spam links; links are rel="nofollow ugc". Shown in the seller box on every listing and on the seller's profile, with a "not checked by us" note. Meta hp_fga_* on hp_vendor posts. Added 2026-11-01.
 */

defined( 'ABSPATH' ) || exit;

function fga_profile_networks() {
	return [
		'fga_facebook'  => [
			'label'       => 'Facebook',
			'placeholder' => 'Your name as it shows on Facebook',
			'hint'        => 'Just type your name, e.g. <strong>John Smith</strong>. That\'s all you need.',
			'more'        => '<strong>On your phone (Facebook app):</strong> tap your profile picture, then the <strong>&middot;&middot;&middot;</strong> button next to <em>Edit profile</em>, scroll down to <em>Your profile link</em> and tap <strong>Copy link</strong>. Come back here and tap <strong>Paste</strong>.<br><strong>On a computer:</strong> click <strong>Open my Facebook</strong>, copy the address from the top of the page and paste it here.',
			'more_label'  => 'Want a clickable link instead? (optional)',
			'open'        => 'https://www.facebook.com/me',
			'open_label'  => 'Open my Facebook',
			'domains'     => [ 'facebook.com', 'fb.com' ],
			'base'        => 'https://www.facebook.com/',
		],
		'fga_instagram' => [
			'label'       => 'Instagram',
			'placeholder' => 'Your Instagram username',
			'hint'        => 'In the Instagram app, open your profile: your username is at the very top. With or without the @.',
			'domains'     => [ 'instagram.com' ],
			'base'        => 'https://www.instagram.com/',
		],
		'fga_whatsapp'  => [
			'label'       => 'WhatsApp',
			'placeholder' => 'Your mobile with country code, e.g. +44 7700 900123',
			'hint'        => 'The number you use WhatsApp on, with your country code (e.g. +44, +1, +30). Buyers get a button that opens a WhatsApp chat with you. <strong>Your number will be visible to anyone who taps it.</strong>',
		],
		'fga_telegram'  => [
			'label'       => 'Telegram',
			'placeholder' => 'Your Telegram username or mobile number',
			'hint'        => 'Your @username (Telegram <strong>Settings</strong>, under your name) or, if you haven\'t set one, your mobile number. A number only works if Telegram lets people find you by it: <strong>Settings &gt; Privacy and Security &gt; Phone Number &gt; Who can find me by my number: Everybody</strong>. Your number will be visible to anyone who taps it.',
			'domains'     => [ 't.me', 'telegram.me' ],
			'base'        => 'https://t.me/',
		],
		'fga_signal'    => [
			'label'       => 'Signal',
			'placeholder' => 'Your Signal username, e.g. john.42',
			'hint'        => 'In Signal tap your photo, then <strong>Profile</strong>: your username ends with a dot and numbers, e.g. john.42. Shown as text (Signal has no profile pages).',
		],
		'fga_youtube'   => [
			'label'       => 'YouTube',
			'placeholder' => 'Your channel @handle',
			'hint'        => 'In the YouTube app tap your picture: your @handle is under your name. With or without the @.',
			'open'        => 'https://www.youtube.com/profile',
			'open_label'  => 'Open my channel',
			'domains'     => [ 'youtube.com' ],
			'base'        => 'https://www.youtube.com/',
		],
		'fga_tiktok'    => [
			'label'       => 'TikTok',
			'placeholder' => 'Your TikTok username',
			'hint'        => 'In the TikTok app tap <strong>Profile</strong>: your @username is under your photo. With or without the @.',
			'domains'     => [ 'tiktok.com' ],
			'base'        => 'https://www.tiktok.com/',
		],
	];
}

/**
 * Cuts what the member typed down to something safe to store.
 * Facebook names (contain a space) are kept as "name:<Name>" and shown as text.
 *
 * @return array{0: string, 1: string|null} [value, error]
 */
function fga_profile_normalize( $name, $raw ) {
	$net = fga_profile_networks()[ $name ] ?? null;
	$raw = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $raw ) ) );
	if ( ! $net || '' === $raw ) {
		return [ '', null ];
	}

	if ( 'fga_whatsapp' === $name ) {
		if ( preg_match( '#(?:wa\.me|whatsapp\.com)/(?:send\?phone=)?\+?(\d+)#i', $raw, $m ) ) {
			$raw = $m[1];
		}
		$d = preg_replace( '/\D+/', '', preg_replace( '/\(0\)/', '', $raw ) );
		if ( 0 === strpos( $d, '00' ) ) {
			$d = substr( $d, 2 );
		} elseif ( 0 === strpos( $d, '0' ) ) {
			return [ '', 'WhatsApp: please add your country code at the start, e.g. +44 7700 900123 or +30 69...' ];
		}
		return preg_match( '/^[1-9]\d{9,14}$/', $d )
			? [ $d, null ]
			: [ '', 'WhatsApp: please enter your mobile number with country code, e.g. +44 7700 900123.' ];
	}

	if ( 'fga_telegram' === $name ) {
		$t = preg_replace( '#^(?:https?://)?(?:t|telegram)\.me/#i', '', $raw );
		if ( preg_match( '/^[+0(]?[\d\s()+-]{9,}$/', $t ) ) {
			list( $d, $e ) = fga_profile_normalize( 'fga_whatsapp', $t );
			return $e ? [ '', 'Telegram: that number doesn\'t look right. Use your mobile number, e.g. 07700 900123, or your @username.' ] : [ '+' . $d, null ];
		}
		$u = ltrim( trim( (string) strtok( $t, '/?' ) ), '@' );
		return preg_match( '/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $u )
			? [ $u, null ]
			: [ '', 'Telegram: enter your @username (5 or more letters/numbers) or your mobile number, e.g. 07700 900123.' ];
	}

	if ( 'fga_signal' === $name ) {
		$v = ltrim( $raw, '@' );
		return preg_match( '/^[A-Za-z_][A-Za-z0-9_]{2,31}\.\d{2,9}$/', $v )
			? [ $v, null ]
			: [ '', 'Signal: just your Signal username, e.g. john.42 (it ends with a dot and numbers).' ];
	}

	if ( 'fga_agf' === $name ) {
		$v = ltrim( $raw, '@' );
		return preg_match( '/^[\p{L}\p{N} ._\-]{1,40}$/u', $v )
			? [ $v, null ]
			: [ '', 'AGF: just your forum username please (letters, numbers, spaces, . _ -), not a link.' ];
	}

	$bad = sprintf( '%s: we couldn\'t read that. Type your username, or paste a %s link.', $net['label'], $net['domains'][0] );

	if ( 'fga_facebook' === $name ) {
		if ( preg_match( '#^profile\.php\?id=\d+$#', $raw ) ) {
			return [ $raw, null ];
		}
		$name_only = preg_replace( '/^name:/', '', $raw );
		if ( strpos( $name_only, ' ' ) !== false && ! preg_match( '#[/:]#', $name_only ) ) {
			return preg_match( "/^[\p{L}\p{N} .'\-]{2,60}$/u", $name_only )
				? [ 'name:' . $name_only, null ]
				: [ '', 'Facebook: that name has characters we can\'t use. Try just your first and last name.' ];
		}
	}

	// A link: has a scheme or www., or is domain.tld/something. A bare
	// "name.surname" is an Instagram-style handle, not a website.
	if ( preg_match( '#^(https?://|www\.)|^([a-z0-9-]+\.)+[a-z]{2,}/#i', $raw ) ) {
		$url  = preg_match( '#^https?://#i', $raw ) ? $raw : 'https://' . $raw;
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$ok   = false;
		foreach ( $net['domains'] as $d ) {
			if ( $host === $d || str_ends_with( $host, '.' . $d ) ) {
				$ok = true;
			}
		}
		if ( ! $ok ) {
			return [ '', sprintf( '%s: that link isn\'t a %s link.', $net['label'], $net['domains'][0] ) ];
		}

		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );

		if ( 'fga_facebook' === $name && 'profile.php' === $path && isset( $q['id'] ) && ctype_digit( (string) $q['id'] ) ) {
			return [ 'profile.php?id=' . $q['id'], null ];
		}

		$parts = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
		if ( ! $parts || in_array( $parts[0], [ 'me', 'home.php', 'profile' ], true ) ) {
			return [ '', $net['label'] . ': that\'s the general page. Open your own profile and copy that address.' ];
		}
		// The Facebook app's "Copy link" gives /share/<code>/ (or /share/p/<code>/): it opens the profile, so keep it.
		$keep = ( 'fga_youtube' === $name && in_array( $parts[0], [ 'channel', 'c', 'user' ], true ) )
			|| ( 'fga_facebook' === $name && in_array( $parts[0], [ 'groups', 'people', 'pages', 'share' ], true ) )
			? array_slice( $parts, 0, in_array( $parts[0], [ 'people', 'share' ], true ) ? 3 : 2 )
			: [ $parts[0] ];
		$v = implode( '/', $keep );
	} else {
		$v = ltrim( $raw, '@' );
		if ( in_array( $name, [ 'fga_youtube', 'fga_tiktok' ], true ) ) {
			$v = '@' . $v;
		}
	}

	return preg_match( '#^@?[\p{L}\p{N}._\-]+(/[\p{L}\p{N}._\-]+){0,2}$#u', $v ) && strlen( $v ) <= 100
		? [ $v, null ]
		: [ '', $bad ];
}

/** A stored WhatsApp number (447532043141) the way people write it: 07532 043141; other countries +CC... */
function fga_profile_phone_display( $digits ) {
	$digits = preg_replace( '/\D+/', '', (string) $digits );
	return '' === $digits ? '' : '+' . $digits;
}

/** Small brand-coloured icon (drawn here, no icon font needed). */
function fga_profile_icon( $name, $size = 20 ) {
	static $n = 0;
	$n++;
	$svg = [
		'fga_facebook'  => '<circle cx="12" cy="12" r="12" fill="#1877F2"/><path d="M13.4 19.5v-6.3h2.1l.3-2.5h-2.4V9.2c0-.7.2-1.2 1.2-1.2h1.3V5.8c-.2 0-1-.1-1.9-.1-1.9 0-3.2 1.2-3.2 3.3v1.8H8.7v2.5h2.1v6.3z" fill="#fff"/>',
		'fga_instagram' => '<defs><linearGradient id="fgaIg' . $n . '" x1="0" y1="1" x2="1" y2="0"><stop offset="0" stop-color="#feda75"/><stop offset=".35" stop-color="#fa7e1e"/><stop offset=".65" stop-color="#d62976"/><stop offset="1" stop-color="#4f5bd5"/></linearGradient></defs><rect width="24" height="24" rx="6" fill="url(#fgaIg' . $n . ')"/><rect x="5.5" y="5.5" width="13" height="13" rx="3.8" fill="none" stroke="#fff" stroke-width="1.8"/><circle cx="12" cy="12" r="3.1" fill="none" stroke="#fff" stroke-width="1.8"/><circle cx="16" cy="8" r="1.1" fill="#fff"/>',
		'fga_youtube'   => '<rect y="4" width="24" height="16" rx="5" fill="#FF0000"/><path d="M10 8.6v6.8l5.8-3.4z" fill="#fff"/>',
		'fga_tiktok'    => '<rect width="24" height="24" rx="6" fill="#111"/><path d="M13.6 5.2h2.2c.2 1.6 1.2 2.7 2.8 2.9v2.2c-1.1 0-2-.3-2.8-.8v4.6c0 2.5-2 4.4-4.4 4.4S7 16.6 7 14.1s2-4.4 4.4-4.4c.3 0 .5 0 .7.1v2.3c-.2-.1-.5-.1-.7-.1-1.2 0-2.2 1-2.2 2.1s1 2.2 2.2 2.2 2.2-1 2.2-2.2z" fill="#fff"/><path d="M13.6 5.2h.6c.2 1.6 1.2 2.7 2.8 2.9" fill="none" stroke="#25F4EE" stroke-width=".7" opacity=".9"/>',
		'fga_whatsapp'  => '<circle cx="12" cy="12" r="12" fill="#25D366"/><path d="M12 5.2a6.8 6.8 0 0 0-5.9 10.2L5.2 18.8l3.5-.9A6.8 6.8 0 1 0 12 5.2zm0 1.3a5.5 5.5 0 1 1-2.9 10.2l-.2-.1-2 .5.5-2-.1-.2A5.5 5.5 0 0 1 12 6.5zm-2.3 2.5c-.1 0-.4 0-.6.3-.2.2-.7.7-.7 1.7s.7 2 .8 2.1c.1.2 1.4 2.3 3.5 3.1 1.7.7 2.1.6 2.5.5.4 0 1.2-.5 1.3-1 .2-.5.2-.9.1-1l-.4-.2-1.3-.7c-.2-.1-.3-.1-.5.1l-.6.7c-.1.1-.2.2-.4.1s-.8-.3-1.5-.9c-.6-.5-.9-1.1-1-1.3-.1-.2 0-.3.1-.4l.3-.3.2-.3v-.3l-.6-1.4c-.1-.4-.3-.3-.4-.3z" fill="#fff"/>',
		'fga_telegram'  => '<circle cx="12" cy="12" r="12" fill="#229ED9"/><path d="M17.6 7.1 5.9 11.6c-.8.3-.8.8-.1 1l3 .9 1.1 3.5c.1.4.3.5.6.5.3 0 .4-.1.6-.3l1.5-1.4 3 2.2c.6.3.9.2 1.1-.5l2-9.4c.2-.8-.3-1.2-1.1-1zm-7 5.6-.3 2.7-.9-2.9 6.6-4.2z" fill="#fff"/>',
		'fga_signal'    => '<circle cx="12" cy="12" r="12" fill="#3A76F0"/><path d="M12 6a6 6 0 0 0-5.2 9l-.7 2.8 2.9-.7A6 6 0 1 0 12 6z" fill="#fff"/>',
		'fga_agf'       => '<rect width="24" height="24" rx="6" fill="#2e7d32"/><path d="M6 7.5h12a1.5 1.5 0 0 1 1.5 1.5v6a1.5 1.5 0 0 1-1.5 1.5h-6.5L8 19v-2.5H6A1.5 1.5 0 0 1 4.5 15V9A1.5 1.5 0 0 1 6 7.5z" fill="#fff"/><text x="12" y="14.2" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-size="5.2" font-weight="700" fill="#2e7d32">AGF</text>',
	];
	return isset( $svg[ $name ] )
		? '<svg class="fga-picon" width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 24 24" aria-hidden="true">' . $svg[ $name ] . '</svg>'
		: '';
}

/** One stored value as a pill: icon + link, or icon + plain text for AGF / a Facebook name. */
function fga_profile_link_html( $name, $value ) {
	$net   = fga_profile_networks()[ $name ] ?? null;
	$value = (string) $value;
	if ( ! $net || '' === $value ) {
		return '';
	}
	$cls  = 'fga-plink fga-plink--' . esc_attr( substr( $name, 4 ) );
	$icon = fga_profile_icon( $name, 18 );
	if ( 'fga_agf' === $name ) {
		return '<span class="' . $cls . '" title="AGF (airgun forum) username">' . $icon . '<span>' . esc_html( $value ) . '</span></span>';
	}
	if ( 0 === strpos( $value, 'name:' ) ) {
		return '<span class="' . $cls . '" title="Name on Facebook">' . $icon . '<span>' . esc_html( substr( $value, 5 ) ) . '</span></span>';
	}
	if ( 'fga_signal' === $name ) {
		return '<span class="' . $cls . '" title="Signal username">' . $icon . '<span>' . esc_html( $value ) . '</span></span>';
	}
	if ( 'fga_telegram' === $name && 0 === strpos( $value, '+' ) ) {
		return '<a class="' . $cls . '" href="' . esc_url( 'https://t.me/' . $value ) . '" target="_blank" rel="nofollow noopener noreferrer" title="Message ' . esc_attr( fga_profile_phone_display( $value ) ) . ' on Telegram">' . $icon . '<span>Telegram</span></a>';
	}
	if ( 'fga_whatsapp' === $name ) {
		return '<a class="' . $cls . '" href="' . esc_url( 'https://wa.me/' . $value ) . '" target="_blank" rel="nofollow noopener noreferrer" title="Message ' . esc_attr( fga_profile_phone_display( $value ) ) . ' on WhatsApp">' . $icon . '<span>WhatsApp</span></a>';
	}
	$shown = in_array( $name, [ 'fga_instagram', 'fga_tiktok', 'fga_youtube', 'fga_telegram' ], true ) && strpos( $value, '/' ) === false ? '@' . ltrim( $value, '@' ) : $net['label'];
	return '<a class="' . $cls . '" href="' . esc_url( $net['base'] . $value . ( 0 === strpos( $value, 'share/' ) ? '/' : '' ) ) . '" target="_blank" rel="nofollow ugc noopener noreferrer" title="' . esc_attr( $net['label'] ) . '">' . $icon . '<span>' . esc_html( $shown ) . '</span></a>';
}

// ---------------------------------------------------------------------
// Attributes on the vendor (seller profile) model. Shown through
// fga_profile_link_html() via the display_value filter below.
// ---------------------------------------------------------------------
add_filter( 'hivepress/v1/models/vendor/attributes', function ( $attributes ) {
	$order = 300;
	foreach ( fga_profile_networks() as $name => $net ) {
		$field = [
			'label'       => $net['label'],
			'type'        => 'text',
			'max_length'  => 200,
			'placeholder' => $net['placeholder'],
			'description' => wp_strip_all_tags( $net['hint'] ),
			'_order'      => $order++,
		];
		$attributes[ $name ] = [
			'label'          => $net['label'],
			'editable'       => true,
			'display_areas'  => [ 'view_block_ternary', 'view_page_ternary' ],
			'display_format' => '%value%',
			'edit_field'     => $field,
		];
	}
	return $attributes;
} );

add_filter( 'hivepress/v1/fields/text/display_value', function ( $value, $field ) {
	$name = $field->get_name();
	if ( array_key_exists( $name, fga_profile_networks() ) ) {
		return fga_profile_link_html( $name, html_entity_decode( (string) $value, ENT_QUOTES ) );
	}
	return $value;
}, 10, 2 );

// Account > Settings form: normalise before HivePress saves vendor fields (priority 100).
foreach ( [ 'user_update', 'user_update_profile', 'vendor_update', 'vendor_submit' ] as $fga_form ) {
	add_filter( "hivepress/v1/forms/{$fga_form}/errors", function ( $errors, $form ) {
		foreach ( $form->get_fields() as $field_name => $field ) {
			if ( ! array_key_exists( $field_name, fga_profile_networks() ) ) {
				continue;
			}
			list( $value, $error ) = fga_profile_normalize( $field_name, $field->get_value() );
			if ( $error ) {
				$errors[] = esc_html( $error );
			} else {
				$field->set_value( $value );
			}
		}
		return $errors;
	}, 50, 2 );
}
unset( $fga_form );

// Any other save path (admin meta box, imports).
foreach ( array_keys( fga_profile_networks() ) as $fga_name ) {
	add_filter( "sanitize_post_meta_hp_{$fga_name}", function ( $value ) use ( $fga_name ) {
		return fga_profile_normalize( $fga_name, $value )[0];
	} );
}
unset( $fga_name );

// ---------------------------------------------------------------------
// The "Profile links" page: [fga_profile_links]
// ---------------------------------------------------------------------
function fga_profile_page_url( $args = [] ) {
	$id = (int) get_option( 'fga_profile_links_page', 0 );
	return add_query_arg( $args, $id ? get_permalink( $id ) : home_url( '/' ) );
}

/** The member's vendor post; created as a draft if they have none (HivePress publishes it with their first listing). */
function fga_profile_vendor_id( $uid, $create = false ) {
	if ( ! class_exists( '\HivePress\Models\Vendor' ) ) {
		return 0;
	}
	$vendor = \HivePress\Models\Vendor::query()->filter( [ 'status' => [ 'auto-draft', 'draft', 'publish' ], 'user' => $uid ] )->get_first();
	if ( ! $vendor && $create ) {
		$user   = \HivePress\Models\User::query()->get_by_id( $uid );
		$vendor = ( new \HivePress\Models\Vendor() )->fill( [
			'name'   => $user->get_display_name(),
			'slug'   => $user->get_username(),
			'status' => 'draft',
			'image'  => $user->get_image__id(),
			'user'   => $uid,
		] );
		if ( ! $vendor->save( [ 'name', 'slug', 'status', 'image', 'user' ] ) ) {
			return 0;
		}
	}
	return $vendor ? (int) $vendor->get_id() : 0;
}

function fga_profile_has_links( $uid ) {
	$vid = fga_profile_vendor_id( $uid );
	if ( ! $vid ) {
		return false;
	}
	foreach ( array_keys( fga_profile_networks() ) as $n ) {
		if ( '' !== (string) get_post_meta( $vid, 'hp_' . $n, true ) ) {
			return true;
		}
	}
	return false;
}

add_shortcode( 'fga_profile_links', function () {
	if ( ! is_user_logged_in() ) {
		return '<p>Log in to add your social links to your profile.</p><p><a class="button button--primary alt" href="#user_login_modal">Log in or register</a></p>';
	}
	$uid  = get_current_user_id();
	$vid  = fga_profile_vendor_id( $uid );
	$errs = get_transient( 'fga_pl_err_' . $uid ) ?: [];
	$old  = get_transient( 'fga_pl_old_' . $uid ) ?: [];
	delete_transient( 'fga_pl_err_' . $uid );
	delete_transient( 'fga_pl_old_' . $uid );

	$out = '';
	$test = '';
	if ( $vid ) {
		foreach ( array_keys( fga_profile_networks() ) as $n ) {
			$test .= fga_profile_link_html( $n, get_post_meta( $vid, 'hp_' . $n, true ) ) . ' ';
		}
	}
	if ( isset( $_GET['saved'] ) && ! $errs ) {
		$out .= '<div class="fga-wanted-msg"><strong>Saved.</strong> This is how your links look on your ads. Tap each one to check it opens your profile:<div class="fga-pl-preview" style="margin-top:.5em">' . ( trim( $test ) ?: 'No links added yet.' ) . '</div></div>';
	}
	if ( $errs ) {
		$out .= '<div class="fga-wanted-msg fga-wanted-msg--err">' . implode( '<br>', array_map( 'esc_html', $errs ) ) . '</div>';
	}
	$out .= '<p>Buyers like to know who they are dealing with. Add your Facebook, Instagram or WhatsApp so other members can see you\'re genuine. All optional, and it only takes a minute.</p>';

	$out .= '<p><strong>Tap the ones you\'re on:</strong></p>';
	$out .= '<form method="post" class="fga-pl-form" id="fga-pl-form">' . wp_nonce_field( 'fga_pl', '_fga_pl', true, false ) . '<input type="hidden" name="fga_pl_save" value="1">';
	$tiles  = '';
	$panels = '';
	foreach ( fga_profile_networks() as $n => $net ) {
		$val    = $old[ $n ] ?? ( $vid ? (string) get_post_meta( $vid, 'hp_' . $n, true ) : '' );
		$val    = preg_replace( '/^name:/', '', $val );
		if ( ( 'fga_whatsapp' === $n || ( 'fga_telegram' === $n && 0 === strpos( $val, '+' ) ) ) && ! isset( $old[ $n ] ) ) {
			$val = fga_profile_phone_display( $val );
		}
		$filled = '' !== $val && ! isset( $old[ $n ] );
		$open   = isset( $old[ $n ] );
		$tiles .= '<button type="button" class="fga-pl-tile' . ( $filled ? ' is-filled' : '' ) . ( $open ? ' is-open' : '' ) . '" data-panel="fga-panel-' . esc_attr( $n ) . '" aria-expanded="' . ( $open ? 'true' : 'false' ) . '">'
			. fga_profile_icon( $n, 34 ) . '<span class="fga-pl-tile__name">' . esc_html( 'fga_agf' === $n ? 'AGF' : $net['label'] ) . '</span>'
			. '<span class="fga-pl-tile__state">' . ( $filled ? '&#10003; Added<br><small>tap to test or change</small>' : 'Add' ) . '</span></button>';
		$panels .= '<div class="fga-pl-panel' . ( $open ? ' is-open' : '' ) . '" id="fga-panel-' . esc_attr( $n ) . '">'
			. '<label for="fga-' . esc_attr( $n ) . '">' . fga_profile_icon( $n, 18 ) . ' ' . esc_html( $net['label'] ) . '</label>'
			. '<p class="fga-hint">' . wp_kses( $net['hint'], [ 'strong' => [] ] ) . '</p>'
			. '<div class="fga-pl-row"><input type="text" id="fga-' . esc_attr( $n ) . '" name="' . esc_attr( $n ) . '" maxlength="200" autocomplete="off" autocapitalize="off"' . ( 'fga_whatsapp' === $n ? ' inputmode="tel"' : '' ) . ' placeholder="' . esc_attr( $net['placeholder'] ) . '" value="' . esc_attr( $val ) . '">'
			. '<button type="button" class="button fga-pl-paste" data-for="fga-' . esc_attr( $n ) . '" hidden>Paste</button>'
			. ( isset( $net['open'] ) ? '<a class="button fga-pl-open" href="' . esc_url( $net['open'] ) . '" target="_blank" rel="noopener">' . esc_html( $net['open_label'] ) . '</a>' : '' )
			. '</div>'
			. ( isset( $net['more'] ) ? '<details class="fga-pl-more"><summary>' . esc_html( $net['more_label'] ) . '</summary><p class="fga-hint">' . wp_kses( $net['more'], [ 'strong' => [], 'em' => [], 'br' => [] ] ) . '</p></details>' : '' )
			. ( $filled ? '<p class="fga-pl-test">' . ( 0 === strpos( (string) get_post_meta( $vid, 'hp_' . $n, true ), 'name:' ) || in_array( $n, [ 'fga_agf', 'fga_signal' ], true ) ? 'Shows on your ads as: ' : 'Test it: ' ) . fga_profile_link_html( $n, get_post_meta( $vid, 'hp_' . $n, true ) ) . ' &nbsp; <a href="#" class="fga-pl-clear" data-for="fga-' . esc_attr( $n ) . '">Remove</a></p>' : '' ) . '</div>';
	}
	$out .= '<div class="fga-pl-tiles">' . $tiles . '</div>' . $panels
		. '<div class="fga-pl-save"><button type="submit" class="button button--primary alt">Save</button></div></form>'
		. '<script>(function(){var f=document.getElementById("fga-pl-form");if(!f)return;f.classList.add("js");'
		. 'f.querySelectorAll(".fga-pl-tile").forEach(function(t){t.addEventListener("click",function(){var p=document.getElementById(t.dataset.panel),o=!p.classList.contains("is-open");'
		. 'p.classList.toggle("is-open",o);t.classList.toggle("is-open",o);t.setAttribute("aria-expanded",o);if(o){var i=p.querySelector("input");i.focus();}});});'
		. 'if(navigator.clipboard&&navigator.clipboard.readText){f.querySelectorAll(".fga-pl-paste").forEach(function(b){b.hidden=false;b.addEventListener("click",function(){navigator.clipboard.readText().then(function(t){var i=document.getElementById(b.dataset.for);i.value=(t||"").trim();i.focus();}).catch(function(){var i=document.getElementById(b.dataset.for);i.focus();});});});}'
		. 'f.querySelectorAll(".fga-pl-clear").forEach(function(a){a.addEventListener("click",function(e){e.preventDefault();document.getElementById(a.dataset.for).value="";f.submit();});});})();</script>';

	if ( $vid ) {
		$preview = '';
		foreach ( array_keys( fga_profile_networks() ) as $n ) {
			$preview .= fga_profile_link_html( $n, get_post_meta( $vid, 'hp_' . $n, true ) ) . ' ';
		}
		if ( trim( $preview ) ) {
			$out .= '<div class="fga-wanted-mine"><h3>How it looks on your ads</h3><p class="fga-pl-preview">' . $preview . '</p><p class="fga-hint">Tap each one to check it opens the right profile.</p></div>';
		}
	}
	$out .= '<p class="fga-hint" style="margin-top:2em">These links are added by you and not checked by Free Boat Adverts. Never share passwords or payment details through them.</p>';
	return $out;
} );

add_action( 'template_redirect', function () {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['fga_pl_save'] ) ) {
		return;
	}
	if ( ! is_user_logged_in() || ! wp_verify_nonce( $_POST['_fga_pl'] ?? '', 'fga_pl' ) ) {
		wp_safe_redirect( fga_profile_page_url() );
		exit;
	}
	$uid  = get_current_user_id();
	$vid  = fga_profile_vendor_id( $uid, true );
	$errs = [];
	$old  = [];
	foreach ( array_keys( fga_profile_networks() ) as $n ) {
		$raw = wp_unslash( (string) ( $_POST[ $n ] ?? '' ) );
		list( $v, $e ) = fga_profile_normalize( $n, $raw );
		if ( $e ) {
			$errs[]    = $e;
			$old[ $n ] = sanitize_text_field( $raw );
			continue;
		}
		if ( ! $vid ) {
			continue;
		}
		'' === $v ? delete_post_meta( $vid, 'hp_' . $n ) : update_post_meta( $vid, 'hp_' . $n, $v );
	}
	if ( $vid && function_exists( 'hivepress' ) ) {
		clean_post_cache( $vid );
	}
	if ( $errs ) {
		set_transient( 'fga_pl_err_' . $uid, $errs, 300 );
		set_transient( 'fga_pl_old_' . $uid, $old, 300 );
	}
	wp_safe_redirect( fga_profile_page_url( [ 'saved' => 1 ] ) );
	exit;
}, 1 );

// Account menu: near the top.
add_filter( 'hivepress/v1/menus/user_account', function ( $menu ) {
	if ( get_option( 'fga_profile_links_page' ) ) {
		$menu['items']['fga_profile_links'] = [
			'label'  => is_user_logged_in() && fga_profile_has_links( get_current_user_id() ) ? 'My socials (Facebook, WhatsApp)' : 'Add your socials (Facebook, WhatsApp)',
			'url'    => fga_profile_page_url(),
			'_order' => 5,
		];
	}
	return $menu;
} );

// ---------------------------------------------------------------------
// Nudge card on account pages until links are added or it's dismissed.
// ---------------------------------------------------------------------
add_action( 'template_redirect', function () {
	if ( isset( $_GET['fga_pl_dismiss'] ) && is_user_logged_in() && wp_verify_nonce( $_GET['fga_pl_dismiss'], 'fga_pl_dismiss' ) ) {
		update_user_meta( get_current_user_id(), 'fga_pl_dismissed', 1 );
		wp_safe_redirect( remove_query_arg( 'fga_pl_dismiss' ) );
		exit;
	}
}, 1 );

function fga_profile_nudge_html() {
	if ( ! is_user_logged_in() || ! get_option( 'fga_profile_links_page' ) ) {
		return '';
	}
	$uid = get_current_user_id();
	if ( get_user_meta( $uid, 'fga_pl_dismissed', true ) || fga_profile_has_links( $uid ) ) {
		return '';
	}
	return '<div class="fga-pl-nudge"><div><strong>Add your socials for trust</strong><br>Are you on Facebook or Instagram? Add it to your profile so members can see you\'re genuine. It takes a minute.</div>'
		. '<div class="fga-pl-nudge__btns"><a class="button button--primary alt" href="' . esc_url( fga_profile_page_url() ) . '">Add my socials</a>'
		. '<a class="fga-pl-nudge__x" href="' . esc_url( add_query_arg( 'fga_pl_dismiss', wp_create_nonce( 'fga_pl_dismiss' ) ) ) . '">Not now</a></div></div>';
}

add_filter( 'hivepress/v1/templates/user_account_page', function ( $args ) {
	return \HivePress\Helpers\merge_trees( $args, [
		'blocks' => [
			'page_content' => [
				'blocks' => [
					'fga_pl_nudge' => [
						'type'    => 'content',
						'content' => fga_profile_nudge_html(),
						'_order'  => 1,
					],
				],
			],
		],
	] );
}, 1000 );

// Also on the Wanted page (below its own messages).
add_filter( 'do_shortcode_tag', function ( $output, $tag ) {
	return 'fga_wanted' === $tag && is_user_logged_in() ? fga_profile_nudge_html() . $output : $output;
}, 10, 2 );

// ---------------------------------------------------------------------
// Selling: trust banner on the Sell pages, the edit page and the seller's
// own ad. Not dismissible (unlike the account-page nudge): it is the moment
// it matters. Once links exist it turns into a green "your links show" note.
// ---------------------------------------------------------------------
function fga_profile_seller_banner_html( $new_tab = false ) {
	if ( ! is_user_logged_in() || ! get_option( 'fga_profile_links_page' ) ) {
		return '';
	}
	$uid    = get_current_user_id();
	$target = $new_tab ? ' target="_blank" rel="noopener"' : '';
	if ( fga_profile_has_links( $uid ) ) {
		return '<div class="fga-pl-seller fga-pl-seller--ok"><span class="fga-pl-shield" aria-hidden="true">&#10003;</span><div>Your profile links show on your ads, so buyers can check you\'re genuine. <a href="' . esc_url( fga_profile_page_url() ) . '"' . $target . '>Edit links</a></div></div>';
	}
	return '<div class="fga-pl-seller"><span class="fga-pl-shield" aria-hidden="true">&#9734;</span>'
		. '<div><strong>Add your socials for trust</strong><br>Buyers want to know who they are dealing with. Add your Facebook, Instagram or WhatsApp and it shows on your ads, so buyers can see you\'re genuine.</div>'
		. '<a class="button button--primary alt" href="' . esc_url( fga_profile_page_url() ) . '"' . $target . '>Add my socials</a></div>';
}

// Sell flow (category / details / done) and editing an ad. During the form
// the button opens a new tab so nothing typed is lost.
foreach ( [ 'listing_submit_page' => true, 'listing_submit_complete_page' => false, 'listing_manage_page' => true ] as $fga_tpl => $fga_tab ) {
	add_filter( "hivepress/v1/templates/{$fga_tpl}", function ( $args ) use ( $fga_tpl, $fga_tab ) {
		$html = fga_profile_seller_banner_html( $fga_tab );
		if ( '' === $html ) {
			return $args;
		}
		return \HivePress\Helpers\merge_trees( $args, [
			'blocks' => [ 'page_content' => [ 'blocks' => [ 'fga_pl_seller' => [ 'type' => 'content', 'content' => $html, '_order' => 1 ] ] ] ],
		] );
	}, 1000 );
}
unset( $fga_tpl, $fga_tab );

/** Socials pills for a listing's seller, or '' if none. */
function fga_profile_listing_socials_html( $listing_id ) {
	$vid = (int) get_post_field( 'post_parent', $listing_id );
	if ( ! $vid || 'hp_vendor' !== get_post_type( $vid ) ) {
		return '';
	}
	$pills = '';
	foreach ( array_keys( fga_profile_networks() ) as $n ) {
		$pills .= fga_profile_link_html( $n, get_post_meta( $vid, 'hp_' . $n, true ) );
	}
	// Rendered after the details box; the script moves it inside, under the phone number.
	return $pills ? '<div class="fga-ad-socials" id="fga-ad-socials"><div class="fga-ad-socials__title">Seller Socials</div><div class="fga-ad-socials__pills">' . $pills . '</div><div class="fga-ad-socials__note">Added by the seller, not checked by Free Boat Adverts.</div></div>'
		. '<script>(function(){var s=document.getElementById("fga-ad-socials"),b=document.querySelector(\'[data-block="listing_attributes_primary"]\');if(s&&b){b.appendChild(s);s.classList.add("is-inside");}})();</script>' : '';
}

add_filter( 'hivepress/v1/templates/listing_view_page', function ( $args ) {
	$id = get_queried_object_id();
	if ( ! $id || 'hp_listing' !== get_post_type( $id ) ) {
		return $args;
	}
	$html = fga_profile_listing_socials_html( $id );
	if ( '' === $html ) {
		return $args;
	}
	return \HivePress\Helpers\merge_trees( $args, [
		'blocks' => [ 'page_sidebar' => [ 'blocks' => [ 'fga_ad_socials' => [ 'type' => 'content', 'content' => $html, '_order' => 15 ] ] ] ],
	] );
}, 1000 );

// The seller's own ad page, seen only by them.
add_filter( 'hivepress/v1/templates/listing_view_page', function ( $args ) {
	if ( ! is_user_logged_in() || ! is_singular( 'hp_listing' ) || (int) get_post_field( 'post_author', get_queried_object_id() ) !== get_current_user_id() ) {
		return $args;
	}
	if ( function_exists( 'fga_is_wanted' ) && fga_is_wanted( get_queried_object_id() ) ) {
		return $args;
	}
	return \HivePress\Helpers\merge_trees( $args, [
		'blocks' => [ 'page_content' => [ 'blocks' => [ 'fga_pl_seller' => [ 'type' => 'content', 'content' => fga_profile_seller_banner_html(), '_order' => 1 ] ] ] ],
	] );
}, 1000 );

// ---------------------------------------------------------------------
// Sell form: prefill "Phone Number" with the member's number, from their
// most recent ad, else their WhatsApp / Telegram number on their socials.
// HivePress only uses a required field's default when the ad has no value,
// so an ad that already has a phone is never changed.
// ---------------------------------------------------------------------
function fga_member_phone( $uid ) {
	global $wpdb;
	$recent = $wpdb->get_col( $wpdb->prepare(
		"SELECT m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
		 WHERE m.meta_key = 'hp_phone' AND m.meta_value <> '' AND p.post_type = 'hp_listing' AND p.post_author = %d
		 AND p.post_status IN ('publish','draft','pending') ORDER BY p.post_date DESC LIMIT 5",
		$uid
	) );
	foreach ( $recent as $ph ) {
		if ( strlen( preg_replace( '/\D+/', '', $ph ) ) >= 11 ) { // skip junk like +440000000
			return $ph;
		}
	}
	$vid = fga_profile_vendor_id( $uid );
	if ( $vid ) {
		$wa = (string) get_post_meta( $vid, 'hp_fga_whatsapp', true );
		if ( $wa ) {
			return '+' . $wa;
		}
		$tg = (string) get_post_meta( $vid, 'hp_fga_telegram', true );
		if ( 0 === strpos( $tg, '+' ) ) {
			return $tg;
		}
	}
	return '';
}

// SWITCHED OFF 2026-11-01: suspected of the Sell form returning
// "Phone Number field is required". Not confirmed; retest before re-enabling.
// fga_member_phone() is kept but not hooked to any form.

// ---------------------------------------------------------------------
// Styles.
// ---------------------------------------------------------------------
add_action( 'wp_head', function () {
	?>
<style id="fga-plinks-css">
.hp-vendor__attributes--ternary .hp-vendor__attribute,.hp-vendor .hp-vendor__attributes--ternary>div{display:inline-block;margin:0 .6em .3em 0}
.fga-plink{display:inline-flex;align-items:center;gap:.35em;font-size:.9em;font-weight:600;line-height:1.2}
.fga-plink .fga-picon{flex:none}
.fga-pl-tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(96px,1fr));gap:.6em;margin:.4em 0 1em;max-width:620px}
.fga-pl-tile{display:flex;flex-direction:column;align-items:center;gap:.3em;padding:.8em .4em;border:2px solid #e3e3e3;border-radius:10px;background:#fff;color:inherit;cursor:pointer;font:inherit;box-shadow:none}
.fga-pl-tile:hover,.fga-pl-tile.is-open{border-color:#d4a017}
.fga-pl-tile.is-filled{border-color:#9fd3ad;background:#f3faf5}
.fga-pl-tile__name{font-weight:700;font-size:.9em}
.fga-pl-tile__state{font-size:.75em;opacity:.75}
.fga-pl-tile.is-filled .fga-pl-tile__state{color:#1b7f3b;opacity:1;font-weight:700}
.fga-pl-form.js .fga-pl-panel{display:none}
.fga-pl-form .fga-pl-panel{max-width:620px;border:1px solid #ecd9a0;background:#fffbef;border-radius:8px;padding:.6em 1em 1em;margin:0 0 .8em}
.fga-pl-form.js .fga-pl-panel.is-open{display:block}
.fga-pl-panel label{display:flex;align-items:center;gap:.4em;font-weight:700;margin:.4em 0 .2em}
.fga-pl-save{position:sticky;bottom:0;background:linear-gradient(rgba(255,255,255,0),#fff 35%);padding:.8em 0 .6em;max-width:620px}
.fga-pl-save .button{width:100%;max-width:320px}
.hp-vendor:has(.fga-plink) .hp-vendor__attributes--ternary::before{content:"Seller Socials";display:block;font-size:.8em;font-weight:700;color:#1b7f3b;margin:.5em 0 .3em}
.hp-vendor .hp-vendor__attributes--ternary .fga-plink{background:#fff;border:1px solid #dcdcdc;border-radius:999px;padding:.25em .75em .25em .3em}
.hp-vendor .hp-vendor__attributes--ternary a.fga-plink:hover{border-color:#999}
.hp-vendor:has(.fga-plink) .hp-vendor__content::after{content:"Links added by the member, not checked by Free Boat Adverts.";display:block;font-size:.75em;opacity:.65;margin-top:.3em}
.fga-pl-seller{display:flex;flex-wrap:wrap;gap:.8em 1em;align-items:center;background:#fdf6e3;border:2px solid #e8c766;border-radius:8px;padding:.9em 1em;margin:0 0 1.3em}
.fga-pl-seller>div{flex:1;min-width:200px}
.fga-pl-seller--ok{background:#eef6f0;border:1px solid #cfe6d6;font-size:.9em;padding:.6em 1em}
.fga-pl-shield{font-size:1.6em;line-height:1;color:#d4a017}
.fga-pl-seller--ok .fga-pl-shield{font-size:1.2em;color:#1b7f3b}
@media (max-width:600px){.fga-pl-seller .button{width:100%;text-align:center}}
.fga-pl-row{display:flex;gap:.5em}
.fga-pl-row input{flex:1;min-width:0}
.fga-pl-open,.fga-pl-paste{white-space:nowrap;font-size:.85em}
@media (hover:none),(pointer:coarse){.fga-pl-open{display:none!important}}
.fga-pl-more{margin:.6em 0 0;font-size:.95em}
.fga-ad-socials{margin:0 0 1.5rem;padding:.8em 1em 1em;border:1px solid rgba(7,36,86,.1);border-radius:4px;background:#fff}
.fga-ad-socials.is-inside{margin:0;padding:.6em 0 0;border:0;border-radius:0;background:none}
.fga-ad-socials__title{font-size:.8em;font-weight:700;color:#1b7f3b;margin:0 0 .45em;text-align:center}
.fga-ad-socials__pills{display:flex;flex-wrap:wrap;gap:.4em;justify-content:center}
.fga-ad-socials .fga-plink{background:#fff;border:1px solid #dcdcdc;border-radius:999px;padding:.3em .8em .3em .35em}
.fga-ad-socials__note{font-size:.72em;opacity:.6;text-align:center;margin-top:.5em}
body.single-hp_listing .hp-vendor--view-block .hp-vendor__attributes--ternary{display:none}
body.single-hp_listing .hp-vendor--view-block .hp-vendor__content::after{display:none!important}
.fga-pl-test{margin:.7em 0 0;display:flex;flex-wrap:wrap;align-items:center;gap:.4em;font-size:.9em}
.fga-pl-test .fga-plink,.fga-pl-preview .fga-plink{background:#fff;border:1px solid #dcdcdc;border-radius:999px;padding:.3em .8em .3em .35em}
.fga-pl-tile__state small{font-weight:400;opacity:.8}
.fga-pl-more summary{cursor:pointer;color:#147d71;font-weight:600}
.fga-pl-more .fga-hint{opacity:.9;line-height:1.5}
.fga-pl-preview .fga-plink{display:inline-block;margin:0 .8em .4em 0}
.fga-pl-nudge{display:flex;flex-wrap:wrap;gap:.8em 1.2em;align-items:center;justify-content:space-between;background:#fdf6e3;border:1px solid #ecd9a0;border-radius:8px;padding:.9em 1em;margin:0 0 1.3em}
.fga-pl-nudge__btns{display:flex;gap:1em;align-items:center}
.fga-pl-nudge__x{font-size:.85em;opacity:.7}
@media (max-width:600px){.fga-pl-nudge__btns{width:100%}.fga-pl-nudge__btns .button{flex:1;text-align:center}}
</style>
	<?php
}, 20 );
