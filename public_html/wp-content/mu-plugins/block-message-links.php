<?php
/**
 * Plugin Name: HivePress - Block Links in Messages
 * Description: Stops spam in HivePress messages (buyer/seller inbox). 1) Rejects messages that contain a URL, "www.", a bare domain (e.g. example.com), or an obfuscated link (e.g. "example dot com", "hxxp://", spaced-out domains). 2) Blocks blast spam: the identical message sent to more than 3 different recipients within 1 minute; the first time this fires for a sender, their account is auto-flagged as spam (role removed, see spam-account-flag.php) and the admin is emailed. Blocked sends fail silently: the sender sees the normal success confirmation and no warning. Every block is logged to wp-content/fba-logs/message-blocks.log.
 * Version: 1.4
 * Author: Andrew
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'hivepress/v1/models/message/errors', 'aec_block_message_links', 10, 2 );
add_filter( 'hivepress/v1/models/message/errors', 'aec_block_message_blast', 10, 2 );
add_filter( 'rest_post_dispatch', 'aec_message_silent_drop', 100, 3 );

/**
 * Reject new messages that contain links.
 *
 * @param array  $errors  Existing validation errors.
 * @param object $message HivePress Message model instance.
 * @return array
 */
function aec_block_message_links( $errors, $message ) {

	// Only check brand-new messages (not edits/system messages).
	if ( $message->get_id() ) {
		return $errors;
	}

	$text = (string) $message->get_text();

	if ( '' === trim( $text ) ) {
		return $errors;
	}

	if ( aec_message_contains_link( $text ) ) {

		// Mark this request for a silent drop (handled in rest_post_dispatch).
		aec_message_drop_flag( true );

		// The error is only used internally to stop the message from being
		// saved or emailed; it is never shown to the sender.
		$errors[] = esc_html__( 'For your safety, links are not allowed in messages.', 'hivepress-messages' );

		// Record the block for the site owner.
		aec_log_message_block( 'link', $message );
	}

	return $errors;
}

/**
 * Blocks blast spam: the identical message sent to more than 3 different
 * recipients by the same sender within 1 minute.
 *
 * @param array  $errors  Existing validation errors.
 * @param object $message HivePress Message model instance.
 * @return array
 */
function aec_block_message_blast( $errors, $message ) {

	// Only check brand-new messages.
	if ( $message->get_id() ) {
		return $errors;
	}

	// Get sender and text.
	$sender_id = (int) $message->get_sender__id();
	$text      = trim( (string) $message->get_text() );

	if ( ! $sender_id || '' === $text ) {
		return $errors;
	}

	// Normalize text for comparison (case-insensitive, collapsed whitespace).
	$text = strtolower( preg_replace( '/\s+/', ' ', $text ) );

	// Get the sender's messages from the last minute.
	$recent = get_comments(
		[
			'type'       => 'hp_message',
			'user_id'    => $sender_id,
			'status'     => 'all',
			'number'     => 50,
			'date_query' => [
				[
					'after' => date( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ),
				],
			],
		]
	);

	// Count distinct recipients that already received the identical text.
	$recipients = [];

	foreach ( $recent as $comment ) {
		if ( (int) $comment->comment_karma <= 0 ) {
			continue;
		}

		$comment_text = strtolower( preg_replace( '/\s+/', ' ', trim( (string) $comment->comment_content ) ) );

		if ( $comment_text === $text ) {
			$recipients[ (int) $comment->comment_karma ] = true;
		}
	}

	// Block the send once 3 distinct recipients already received it, so this
	// would be the 4th identical recipient within the window.
	if ( count( $recipients ) >= 3 ) {

		// Mark this request for a silent drop (handled in rest_post_dispatch).
		aec_message_drop_flag( true );

		// The error is only used internally to stop the message from being
		// saved or emailed; it is never shown to the sender.
		$errors[] = esc_html__( 'For your safety, this message could not be sent.', 'hivepress-messages' );

		// Record the block for the site owner.
		aec_log_message_block( 'blast', $message );

		// Blast spam is high-confidence: auto-flag the sender immediately.
		aec_auto_flag_spam_sender( $sender_id, $message, 'blast' );
	}

	return $errors;
}

/**
 * Auto-flags a message sender as spam (strips their role via
 * fga_flag_user_as_spam(), defined in spam-account-flag.php) and emails the
 * site admin so a false positive can be manually restored. No-ops if the
 * account is already flagged, so this only fires once per spammer.
 *
 * @param int    $sender_id User ID that triggered the block.
 * @param object $message   HivePress Message model instance.
 * @param string $reason    Block reason, e.g. "blast".
 */
function aec_auto_flag_spam_sender( $sender_id, $message, $reason ) {
	if ( ! $sender_id || ! function_exists( 'fga_flag_user_as_spam' ) ) {
		return;
	}

	// Already flagged: nothing to do, and avoids repeat admin emails.
	if ( get_user_meta( $sender_id, 'fga_spam_flagged', true ) ) {
		return;
	}

	$result = fga_flag_user_as_spam( $sender_id );

	if ( is_wp_error( $result ) ) {
		return;
	}

	$user = get_userdata( $sender_id );

	$subject = '[FreeBoatAdverts] Account auto-flagged as spam';
	$body    = sprintf(
		"An account was automatically flagged as spam and had its role removed after triggering the %s-spam block.\n\n" .
		"User: #%d %s <%s>\n" .
		"Reason: %s\n" .
		"Recipient of blocked message: #%d\n\n" .
		"The account still exists but can no longer log in with a role or use HivePress features until restored.\n" .
		"If this was a mistake, restore it from Users > Spam flagged, or via the \"Restore role (unflag)\" bulk action.",
		$reason,
		$sender_id,
		$user ? $user->display_name : '',
		$user ? $user->user_email : '',
		$reason,
		(int) $message->get_recipient__id()
	);

	wp_mail( get_option( 'admin_email' ), $subject, $body );
}

/**
 * Logs a blocked message to wp-content/fba-logs/message-blocks.log.
 *
 * The directory is protected by .htaccess so the log is not web-accessible.
 *
 * @param string $reason  Block reason: "link" or "blast".
 * @param object $message HivePress Message model instance.
 */
function aec_log_message_block( $reason, $message ) {
	$dir  = WP_CONTENT_DIR . '/fba-logs';
	$file = $dir . '/message-blocks.log';

	if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) ) {
		error_log( 'FreeBoatAdverts: cannot create message block log directory.' );

		return;
	}

	// Rotate the log if it grows past 5MB.
	if ( is_file( $file ) && filesize( $file ) > 5 * MB_IN_BYTES ) {
		@rename( $file, $file . '.1' );
	}

	// Sanitize the text into a single truncated line.
	$text = preg_replace( '/\s+/', ' ', trim( (string) $message->get_text() ) );

	if ( function_exists( 'mb_substr' ) ) {
		$text = mb_substr( $text, 0, 200 );
	} else {
		$text = substr( $text, 0, 200 );
	}

	$line = implode(
		' | ',
		[
			current_time( 'mysql' ),
			$reason,
			(int) $message->get_sender__id(),
			(string) $message->get_sender__email(),
			(string) $message->get_sender__display_name(),
			(int) $message->get_recipient__id(),
			$text,
		]
	) . PHP_EOL;

	if ( false === @file_put_contents( $file, $line, FILE_APPEND | LOCK_EX ) ) {
		error_log( 'FreeBoatAdverts: cannot write message block log.' );
	}
}

/**
 * Gets or sets the in-request flag for a message rejected because of links.
 *
 * @param bool|null $set New flag value (null to read only).
 * @return bool
 */
function aec_message_drop_flag( $set = null ) {
	static $flag = false;

	if ( null !== $set ) {
		$flag = (bool) $set;
	}

	return $flag;
}

/**
 * Converts a link-blocked message send into a silent success.
 *
 * The message is never stored or emailed, but the sender sees the usual
 * "Your message has been sent." confirmation and no warning in the message
 * box, so spammers get no signal that their message was blocked.
 *
 * @param WP_REST_Response $response Current response.
 * @param WP_REST_Server   $server   REST server.
 * @param WP_REST_Request  $request  REST request.
 * @return WP_REST_Response
 */
function aec_message_silent_drop( $response, $server, $request ) {

	// Only the HivePress message send endpoint.
	if ( '/hivepress/v1/messages' !== $request->get_route() || 'POST' !== $request->get_method() ) {
		return $response;
	}

	// Only when a link was detected in this request.
	if ( ! aec_message_drop_flag() ) {
		return $response;
	}

	// Reset the flag and pretend the message was sent.
	aec_message_drop_flag( false );

	return new \WP_Rest_Response(
		[
			'data' => [],
		],
		201
	);
}

/**
 * Full list of current ICANN TLDs (IANA root zone, punycode/IDN entries
 * excluded since spammers overwhelmingly use ASCII domains). Source:
 * https://data.iana.org/TLD/tlds-alpha-by-domain.txt
 *
 * @return array
 */
function aec_get_link_tlds() {
	static $tlds = null;

	if ( null !== $tlds ) {
		return $tlds;
	}

	$tlds = array(
		'aaa', 'aarp', 'abb', 'abbott', 'abbvie', 'abc', 'able', 'abogado', 'abudhabi', 'ac',
		'academy', 'accenture', 'accountant', 'accountants', 'aco', 'actor', 'ad', 'ads', 'adult', 'ae',
		'aeg', 'aero', 'aetna', 'af', 'afl', 'africa', 'ag', 'agakhan', 'agency', 'ai',
		'aig', 'airbus', 'airforce', 'airtel', 'akdn', 'al', 'alibaba', 'alipay', 'allfinanz', 'allstate',
		'ally', 'alsace', 'alstom', 'am', 'amazon', 'americanexpress', 'americanfamily', 'amex', 'amfam', 'amica',
		'amsterdam', 'analytics', 'android', 'anquan', 'anz', 'ao', 'aol', 'apartments', 'app', 'apple',
		'aq', 'aquarelle', 'ar', 'arab', 'aramco', 'archi', 'army', 'arpa', 'art', 'arte',
		'as', 'asda', 'asia', 'associates', 'at', 'athleta', 'attorney', 'au', 'auction', 'audi',
		'audible', 'audio', 'auspost', 'author', 'auto', 'autos', 'aw', 'aws', 'ax', 'axa',
		'az', 'azure', 'ba', 'baby', 'baidu', 'banamex', 'band', 'bank', 'bar', 'barcelona',
		'barclaycard', 'barclays', 'barefoot', 'bargains', 'baseball', 'basketball', 'bauhaus', 'bayern', 'bb', 'bbc',
		'bbt', 'bbva', 'bcg', 'bcn', 'bd', 'be', 'beats', 'beauty', 'beer', 'berlin',
		'best', 'bestbuy', 'bet', 'bf', 'bg', 'bh', 'bharti', 'bi', 'bible', 'bid',
		'bike', 'bing', 'bingo', 'bio', 'biz', 'bj', 'black', 'blackfriday', 'blockbuster', 'blog',
		'bloomberg', 'blue', 'bm', 'bms', 'bmw', 'bn', 'bnpparibas', 'bo', 'boats', 'boehringer',
		'bofa', 'bom', 'bond', 'boo', 'book', 'booking', 'bosch', 'bostik', 'boston', 'bot',
		'boutique', 'box', 'br', 'bradesco', 'bridgestone', 'broadway', 'broker', 'brother', 'brussels', 'bs',
		'bt', 'build', 'builders', 'business', 'buy', 'buzz', 'bv', 'bw', 'by', 'bz',
		'bzh', 'ca', 'cab', 'cafe', 'cal', 'call', 'calvinklein', 'cam', 'camera', 'camp',
		'canon', 'capetown', 'capital', 'capitalone', 'car', 'caravan', 'cards', 'care', 'career', 'careers',
		'cars', 'casa', 'case', 'cash', 'casino', 'cat', 'catering', 'catholic', 'cba', 'cbn',
		'cbre', 'cc', 'cd', 'center', 'ceo', 'cern', 'cf', 'cfa', 'cfd', 'cg',
		'ch', 'chanel', 'channel', 'charity', 'chase', 'chat', 'cheap', 'chintai', 'christmas', 'chrome',
		'church', 'ci', 'cipriani', 'circle', 'cisco', 'citadel', 'citi', 'citic', 'city', 'ck',
		'cl', 'claims', 'cleaning', 'click', 'clinic', 'clinique', 'clothing', 'cloud', 'club', 'clubmed',
		'cm', 'cn', 'co', 'coach', 'codes', 'coffee', 'college', 'cologne', 'com', 'commbank',
		'community', 'company', 'compare', 'computer', 'comsec', 'condos', 'construction', 'consulting', 'contact', 'contractors',
		'cooking', 'cool', 'coop', 'corsica', 'country', 'coupon', 'coupons', 'courses', 'cpa', 'cr',
		'credit', 'creditcard', 'creditunion', 'cricket', 'crown', 'crs', 'cruise', 'cruises', 'cu', 'cuisinella',
		'cv', 'cw', 'cx', 'cy', 'cymru', 'cyou', 'cz', 'dad', 'dance', 'data',
		'date', 'dating', 'datsun', 'day', 'dclk', 'dds', 'de', 'deal', 'dealer', 'deals',
		'degree', 'delivery', 'dell', 'deloitte', 'delta', 'democrat', 'dental', 'dentist', 'desi', 'design',
		'dev', 'dhl', 'diamonds', 'diet', 'digital', 'direct', 'directory', 'discount', 'discover', 'dish',
		'diy', 'dj', 'dk', 'dm', 'dnp', 'do', 'docs', 'doctor', 'dog', 'domains',
		'dot', 'download', 'drive', 'dtv', 'dubai', 'dupont', 'durban', 'dvag', 'dvr', 'dz',
		'earth', 'eat', 'ec', 'eco', 'edeka', 'edu', 'education', 'ee', 'eg', 'email',
		'emerck', 'energy', 'engineer', 'engineering', 'enterprises', 'epson', 'equipment', 'er', 'ericsson', 'erni',
		'es', 'esq', 'estate', 'et', 'eu', 'eurovision', 'eus', 'events', 'exchange', 'expert',
		'exposed', 'express', 'extraspace', 'fage', 'fail', 'fairwinds', 'faith', 'family', 'fan', 'fans',
		'farm', 'farmers', 'fashion', 'fast', 'fedex', 'feedback', 'ferrari', 'ferrero', 'fi', 'fidelity',
		'fido', 'film', 'final', 'finance', 'financial', 'fire', 'firestone', 'firmdale', 'fish', 'fishing',
		'fit', 'fitness', 'fj', 'fk', 'flickr', 'flights', 'flir', 'florist', 'flowers', 'fly',
		'fm', 'fo', 'foo', 'food', 'football', 'ford', 'forex', 'forsale', 'forum', 'foundation',
		'fox', 'fr', 'free', 'fresenius', 'frl', 'frogans', 'frontier', 'ftr', 'fujitsu', 'fun',
		'fund', 'furniture', 'futbol', 'fyi', 'ga', 'gal', 'gallery', 'gallo', 'gallup', 'game',
		'games', 'gap', 'garden', 'gay', 'gb', 'gbiz', 'gd', 'gdn', 'ge', 'gea',
		'gent', 'genting', 'george', 'gf', 'gg', 'ggee', 'gh', 'gi', 'gift', 'gifts',
		'gives', 'giving', 'gl', 'glass', 'gle', 'global', 'globo', 'gm', 'gmail', 'gmbh',
		'gmo', 'gmx', 'gn', 'godaddy', 'gold', 'goldpoint', 'golf', 'goodyear', 'goog', 'google',
		'gop', 'got', 'gov', 'gp', 'gq', 'gr', 'grainger', 'graphics', 'gratis', 'green',
		'gripe', 'grocery', 'group', 'gs', 'gt', 'gu', 'gucci', 'guge', 'guide', 'guitars',
		'guru', 'gw', 'gy', 'hair', 'hamburg', 'hangout', 'haus', 'hbo', 'hdfc', 'hdfcbank',
		'health', 'healthcare', 'help', 'helsinki', 'here', 'hermes', 'hiphop', 'hisamitsu', 'hitachi', 'hiv',
		'hk', 'hkt', 'hm', 'hn', 'hockey', 'holdings', 'holiday', 'homedepot', 'homegoods', 'homes',
		'homesense', 'honda', 'horse', 'hospital', 'host', 'hosting', 'hot', 'hotels', 'hotmail', 'house',
		'how', 'hr', 'hsbc', 'ht', 'hu', 'hughes', 'hyatt', 'hyundai', 'ibm', 'icbc',
		'ice', 'icu', 'id', 'ie', 'ieee', 'ifm', 'ikano', 'il', 'im', 'imamat',
		'imdb', 'immo', 'immobilien', 'in', 'inc', 'industries', 'infiniti', 'info', 'ing', 'ink',
		'institute', 'insurance', 'insure', 'int', 'international', 'intuit', 'investments', 'io', 'ipiranga', 'iq',
		'ir', 'irish', 'is', 'ismaili', 'ist', 'istanbul', 'it', 'itau', 'itv', 'jaguar',
		'java', 'jcb', 'je', 'jeep', 'jetzt', 'jewelry', 'jio', 'jll', 'jm', 'jmp',
		'jnj', 'jo', 'jobs', 'joburg', 'jot', 'joy', 'jp', 'jpmorgan', 'jprs', 'juegos',
		'juniper', 'kaufen', 'kddi', 'ke', 'kerryhotels', 'kerryproperties', 'kfh', 'kg', 'kh', 'ki',
		'kia', 'kids', 'kim', 'kindle', 'kitchen', 'kiwi', 'km', 'kn', 'koeln', 'komatsu',
		'kosher', 'kp', 'kpmg', 'kpn', 'kr', 'krd', 'kred', 'kuokgroup', 'kw', 'ky',
		'kyoto', 'kz', 'la', 'lacaixa', 'lamborghini', 'lamer', 'land', 'landrover', 'lanxess', 'lasalle',
		'lat', 'latino', 'latrobe', 'law', 'lawyer', 'lb', 'lc', 'lds', 'lease', 'leclerc',
		'lefrak', 'legal', 'lego', 'lexus', 'lgbt', 'li', 'lidl', 'life', 'lifeinsurance', 'lifestyle',
		'lighting', 'like', 'lilly', 'limited', 'limo', 'lincoln', 'link', 'live', 'living', 'lk',
		'llc', 'llp', 'loan', 'loans', 'locker', 'locus', 'lol', 'london', 'lotte', 'lotto',
		'love', 'lpl', 'lplfinancial', 'lr', 'ls', 'lt', 'ltd', 'ltda', 'lu', 'lundbeck',
		'luxe', 'luxury', 'lv', 'ly', 'ma', 'madrid', 'maif', 'maison', 'makeup', 'man',
		'management', 'mango', 'map', 'market', 'marketing', 'markets', 'marriott', 'marshalls', 'mattel', 'mba',
		'mc', 'mckinsey', 'md', 'me', 'med', 'media', 'meet', 'melbourne', 'meme', 'memorial',
		'men', 'menu', 'merck', 'merckmsd', 'mg', 'mh', 'miami', 'microsoft', 'mil', 'mini',
		'mint', 'mit', 'mitsubishi', 'mk', 'ml', 'mlb', 'mls', 'mm', 'mma', 'mn',
		'mo', 'mobi', 'mobile', 'moda', 'moe', 'moi', 'mom', 'monash', 'money', 'monster',
		'mormon', 'mortgage', 'moscow', 'moto', 'motorcycles', 'mov', 'movie', 'mp', 'mq', 'mr',
		'ms', 'msd', 'mt', 'mtn', 'mtr', 'mu', 'museum', 'music', 'mv', 'mw',
		'mx', 'my', 'mz', 'na', 'nab', 'nagoya', 'name', 'navy', 'nba', 'nc',
		'ne', 'nec', 'net', 'netbank', 'netflix', 'network', 'neustar', 'new', 'news', 'next',
		'nextdirect', 'nexus', 'nf', 'nfl', 'ng', 'ngo', 'nhk', 'ni', 'nico', 'nike',
		'nikon', 'ninja', 'nissan', 'nissay', 'nl', 'no', 'nokia', 'norton', 'now', 'nowruz',
		'nowtv', 'np', 'nr', 'nra', 'nrw', 'ntt', 'nu', 'nyc', 'nz', 'obi',
		'observer', 'office', 'okinawa', 'olayan', 'olayangroup', 'ollo', 'om', 'omega', 'one', 'ong',
		'onl', 'online', 'ooo', 'open', 'oracle', 'orange', 'org', 'organic', 'origins', 'osaka',
		'otsuka', 'ott', 'ovh', 'pa', 'page', 'panasonic', 'paris', 'pars', 'partners', 'parts',
		'party', 'pay', 'pccw', 'pe', 'pet', 'pf', 'pfizer', 'pg', 'ph', 'pharmacy',
		'phd', 'philips', 'phone', 'photo', 'photography', 'photos', 'physio', 'pics', 'pictet', 'pictures',
		'pid', 'pin', 'ping', 'pink', 'pioneer', 'pizza', 'pk', 'pl', 'place', 'play',
		'playstation', 'plumbing', 'plus', 'pm', 'pn', 'pnc', 'pohl', 'poker', 'politie', 'porn',
		'post', 'pr', 'praxi', 'press', 'prime', 'pro', 'prod', 'productions', 'prof', 'progressive',
		'promo', 'properties', 'property', 'protection', 'pru', 'prudential', 'ps', 'pt', 'pub', 'pw',
		'pwc', 'py', 'qa', 'qpon', 'quebec', 'quest', 'racing', 'radio', 're', 'read',
		'realestate', 'realtor', 'realty', 'recipes', 'red', 'redumbrella', 'rehab', 'reise', 'reisen', 'reit',
		'reliance', 'ren', 'rent', 'rentals', 'repair', 'report', 'republican', 'rest', 'restaurant', 'review',
		'reviews', 'rexroth', 'rich', 'richardli', 'ricoh', 'ril', 'rio', 'rip', 'ro', 'rocks',
		'rodeo', 'rogers', 'room', 'rs', 'rsvp', 'ru', 'rugby', 'ruhr', 'run', 'rw',
		'rwe', 'ryukyu', 'sa', 'saarland', 'safe', 'safety', 'sakura', 'sale', 'salon', 'samsclub',
		'samsung', 'sandvik', 'sandvikcoromant', 'sanofi', 'sap', 'sarl', 'sas', 'save', 'saxo', 'sb',
		'sbi', 'sbs', 'sc', 'scb', 'schaeffler', 'schmidt', 'scholarships', 'school', 'schule', 'schwarz',
		'science', 'scot', 'sd', 'se', 'search', 'seat', 'secure', 'security', 'seek', 'select',
		'sener', 'services', 'seven', 'sew', 'sex', 'sexy', 'sfr', 'sg', 'sh', 'shangrila',
		'sharp', 'shell', 'shia', 'shiksha', 'shoes', 'shop', 'shopping', 'shouji', 'show', 'si',
		'silk', 'sina', 'singles', 'site', 'sj', 'sk', 'ski', 'skin', 'sky', 'skype',
		'sl', 'sling', 'sm', 'smart', 'smile', 'sn', 'sncf', 'so', 'soccer', 'social',
		'softbank', 'software', 'sohu', 'solar', 'solutions', 'song', 'sony', 'soy', 'spa', 'space',
		'sport', 'spot', 'sr', 'srl', 'ss', 'st', 'stada', 'staples', 'star', 'statebank',
		'statefarm', 'stc', 'stcgroup', 'stockholm', 'storage', 'store', 'stream', 'studio', 'study', 'style',
		'su', 'sucks', 'supplies', 'supply', 'support', 'surf', 'surgery', 'suzuki', 'sv', 'swatch',
		'swiss', 'sx', 'sy', 'sydney', 'systems', 'sz', 'tab', 'taipei', 'talk', 'taobao',
		'target', 'tatamotors', 'tatar', 'tattoo', 'tax', 'taxi', 'tc', 'tci', 'td', 'tdk',
		'team', 'tech', 'technology', 'tel', 'temasek', 'tennis', 'teva', 'tf', 'tg', 'th',
		'thd', 'theater', 'theatre', 'tiaa', 'tickets', 'tienda', 'tips', 'tires', 'tirol', 'tj',
		'tjmaxx', 'tjx', 'tk', 'tkmaxx', 'tl', 'tm', 'tmall', 'tn', 'to', 'today',
		'tokyo', 'tools', 'top', 'toray', 'toshiba', 'total', 'tours', 'town', 'toyota', 'toys',
		'tr', 'trade', 'trading', 'training', 'travel', 'travelers', 'travelersinsurance', 'trust', 'trv', 'tt',
		'tube', 'tui', 'tunes', 'tushu', 'tv', 'tvs', 'tw', 'tz', 'ua', 'ubank',
		'ubs', 'ug', 'uk', 'unicom', 'university', 'uno', 'uol', 'ups', 'us', 'uy',
		'uz', 'va', 'vacations', 'vana', 'vanguard', 'vc', 've', 'vegas', 'ventures', 'verisign',
		'versicherung', 'vet', 'vg', 'vi', 'viajes', 'video', 'vig', 'viking', 'villas', 'vin',
		'vip', 'virgin', 'visa', 'vision', 'viva', 'vivo', 'vlaanderen', 'vn', 'vodka', 'volvo',
		'vote', 'voting', 'voto', 'voyage', 'vu', 'wales', 'walmart', 'walter', 'wang', 'wanggou',
		'watch', 'watches', 'weather', 'weatherchannel', 'webcam', 'weber', 'website', 'wed', 'wedding', 'weibo',
		'weir', 'wf', 'whoswho', 'wien', 'wiki', 'williamhill', 'win', 'windows', 'wine', 'winners',
		'wme', 'woodside', 'work', 'works', 'world', 'wow', 'ws', 'wtc', 'wtf', 'xbox',
		'xerox', 'xihuan', 'xin', 'xxx', 'xyz', 'yachts', 'yahoo', 'yamaxun', 'yandex', 'ye',
		'yodobashi', 'yoga', 'yokohama', 'you', 'youtube', 'yt', 'yun', 'za', 'zappos', 'zara',
		'zero', 'zip', 'zm', 'zone', 'zuerich', 'zw',
	);

	return $tlds;
}

/**
 * Detect URLs, bare domains, and common obfuscation tricks.
 *
 * @param string $text Message text.
 * @return bool
 */
function aec_message_contains_link( $text ) {

	// Normalize common obfuscation: "example dot com", "example[.]com", "hxxp://".
	$normalized = preg_replace( '/\s*\[\s*dot\s*\]\s*|\s+dot\s+/i', '.', $text );
	$normalized = preg_replace( '/\bhxxp/i', 'http', $normalized );

	// Collapse spaced-out letters, e.g. "g o o g l e" -> "google". Only joins
	// single letters that stand alone, so normal word spacing is preserved.
	$collapsed = preg_replace( '/\b([a-z0-9])\s+(?=[a-z0-9]\b)/i', '$1', $normalized );

	// Strip zero-width characters, e.g. "go​ogle.com".
	$stripped = preg_replace( '/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $text );

	// Join dots padded with spaces on both sides, e.g. "paypal . com" -> "paypal.com".
	$dotspaced = preg_replace( '/\s+\.\s+/', '.', $text );

	// Also collapse letter-spacing inside the joined candidate, e.g. "paypal . c o m".
	$dotspaced = preg_replace( '/\b([a-z0-9])\s+(?=[a-z0-9]\b)/i', '$1', $dotspaced );

	static $domain_pattern = null;

	if ( null === $domain_pattern ) {
		// Bare domains ending in any current ICANN TLD, e.g. paypal-verify.com, bit.ly.
		$domain_pattern = '/\b[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.(?:' . implode( '|', aec_get_link_tlds() ) . ')\b/i';
	}

	$patterns = array(
		// http(s):// or www. links.
		'/\b(?:https?:\/\/|www\.)\S+/i',

		// Letter-spaced domain shape, e.g. "g o o g l e . c o m".
		'/(?:^|\s)(?:[a-z0-9]\s+){2,}[a-z0-9]\s*\./i',

		// Spaced TLD after a dot, e.g. "paypal . c o m" -> "paypal.c o m".
		'/\.[a-z0-9]\s+[a-z0-9](?:\s+[a-z0-9])+\b/i',

		$domain_pattern,
	);

	foreach ( array( $text, $normalized, $collapsed, $stripped, $dotspaced ) as $candidate ) {
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $candidate ) ) {
				return true;
			}
		}
	}

	return false;
}
