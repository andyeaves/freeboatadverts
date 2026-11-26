<?php
/**
 * Plugin Name: Brevo over IPv4
 * Description: Forces requests to the Brevo API over IPv4. The server also has
 * an IPv6 address, which Brevo's authorised-IP list rejects ("unrecognised IP
 * address"). The IPv4 address 159.195.247.8 is the one Brevo authorises.
 */

add_action( 'http_api_curl', function ( $handle, $args, $url ) {
	$host = wp_parse_url( $url, PHP_URL_HOST );

	if ( $host && preg_match( '/(^|\.)(brevo|sendinblue)\.com$/', $host ) ) {
		curl_setopt( $handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 );
	}
}, 10, 3 );
