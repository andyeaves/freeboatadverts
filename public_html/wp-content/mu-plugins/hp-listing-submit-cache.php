<?php
/**
 * Plugin Name: HP Listing Submit Form Cache
 * Description: Transient cache for the listing_submit REST endpoint (/wp-json/hivepress/v1/forms/listing_submit).
 *              Caches rendered form HTML per category so the expensive DB rebuild only runs once per hour.
 *
 * Cache key:   hp_lsf_cat_{category_id}
 * Invalidated: on hp_listing_attribute post save, or hp_listing_category term save/delete.
 */

defined( 'ABSPATH' ) || exit;

define( 'HP_LSF_CACHE_PREFIX', 'hp_lsf_cat_' );
define( 'HP_LSF_CACHE_TTL', HOUR_IN_SECONDS );

// ──────────────────────────────────────────────────────────────────────────────
// Main intercept: fires on every REST request before WordPress dispatches it.
// ──────────────────────────────────────────────────────────────────────────────
add_filter( 'rest_dispatch_request', 'hp_lsf_intercept', 1, 4 );

function hp_lsf_intercept( $result, $request, $route, $handler ) {

	// Pass through if another filter already handled this request.
	if ( null !== $result ) {
		return $result;
	}

	// Only intercept POST requests.
	if ( 'POST' !== $request->get_method() ) {
		return $result;
	}

	// Only intercept the listing_submit form route.
	// form_name is a URL path param captured by WP_REST_Request.
	if ( 'listing_submit' !== $request->get_param( 'form_name' ) ) {
		return $result;
	}

	// Must be authenticated (HivePress itself requires this).
	if ( ! is_user_logged_in() ) {
		return $result;
	}

	$category_id = absint( $request->get_param( 'categories' ) );
	$model_id    = absint( $request->get_param( '_id' ) );

	if ( ! $category_id || ! $model_id ) {
		return $result;
	}

	// Quick ownership/status check before serving any cached HTML.
	$post = get_post( $model_id );
	if ( ! $post || 'hp_listing' !== $post->post_type ) {
		return $result;
	}
	if ( ! in_array( $post->post_status, [ 'auto-draft', 'draft', 'publish' ], true ) ) {
		return $result;
	}
	if ( ! current_user_can( 'edit_others_posts' ) && get_current_user_id() !== (int) $post->post_author ) {
		return $result;
	}

	$transient_key = HP_LSF_CACHE_PREFIX . $category_id;
	$cached        = get_transient( $transient_key );

	// ── Cache hit ─────────────────────────────────────────────────────────────
	if ( false !== $cached && isset( $cached['html'], $cached['lid'] ) ) {

		// The category still needs to be persisted so that the final form
		// submission (listing_update_action) has the correct term when it saves.
		wp_set_object_terms( $model_id, $category_id, 'hp_listing_category' );

		// Substitute the listing ID that was cached with the current one.
		// Two locations in the HTML: data-id attribute and the REST action URL.
		$old_id = (string) $cached['lid'];
		$new_id = (string) $model_id;

		$html = str_replace(
			[
				'data-id="' . $old_id . '"',
				'/listings/' . $old_id,
			],
			[
				'data-id="' . $new_id . '"',
				'/listings/' . $new_id,
			],
			$cached['html']
		);

		return new WP_REST_Response( [ 'html' => $html ], 200 );
	}

	// ── Cache miss: call the HivePress handler, then cache the result ─────────
	if ( ! isset( $handler['callback'] ) || ! is_callable( $handler['callback'] ) ) {
		return $result;
	}

	/** @var WP_REST_Response|WP_Error $response */
	$response = call_user_func( $handler['callback'], $request );

	if (
		! is_wp_error( $response )
		&& $response instanceof WP_REST_Response
		&& 200 === $response->get_status()
	) {
		$data = $response->get_data();
		if ( ! empty( $data['html'] ) ) {
			set_transient(
				$transient_key,
				[
					'html' => $data['html'],
					'lid'  => $model_id,
				],
				HP_LSF_CACHE_TTL
			);
		}
	}

	return $response;
}

// ──────────────────────────────────────────────────────────────────────────────
// Cache invalidation
// ──────────────────────────────────────────────────────────────────────────────

// Listing attribute post saved/updated in admin.
add_action( 'save_post_hp_listing_attribute', 'hp_lsf_clear_all' );

// Listing category taxonomy term created, edited, or deleted.
add_action( 'created_hp_listing_category', 'hp_lsf_clear_all' );
add_action( 'edited_hp_listing_category',  'hp_lsf_clear_all' );
add_action( 'delete_hp_listing_category',  'hp_lsf_clear_all' );

function hp_lsf_clear_all() {
	global $wpdb;
	$prefix = HP_LSF_CACHE_PREFIX;

	// Remove both the value and timeout rows in a single query pair.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options}
			 WHERE option_name LIKE %s
			    OR option_name LIKE %s",
			'_transient_' . $prefix . '%',
			'_transient_timeout_' . $prefix . '%'
		)
	);
}
