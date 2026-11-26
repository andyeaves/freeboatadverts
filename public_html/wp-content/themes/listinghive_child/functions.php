<?php
/*
 * Child theme for ListingHive
 */

// Enqueue parent and child styles properly
add_action( 'wp_enqueue_scripts', 'listinghive_child_enqueue_styles' );
function listinghive_child_enqueue_styles() {
    wp_enqueue_style( 'parent-style', get_template_directory_uri() . '/style.css' );
    wp_enqueue_style( 'child-style',
        get_stylesheet_directory_uri() . '/style.css',
        array('parent-style')
    );
}

// REST API for pending listings
add_action('rest_api_init', function () {
    register_rest_route('custom/v1', '/listings', [
        'methods' => 'GET',
        'callback' => 'get_latest_hivepress_listings',
        'permission_callback' => '__return_true'
    ]);
});

function get_latest_hivepress_listings() {
    $args = [
        'post_type' => 'hp_listing',
        'post_status' => ['pending'],
        'posts_per_page' => 20,
    ];
    $query = new WP_Query($args);
    $listings = [];
    while ($query->have_posts()) {
        $query->the_post();
        global $post;
        $listings[] = [
            'title' => get_the_title(),
            'link' => get_permalink(),
            'date' => get_the_date('Y-m-d H:i:s'),
            'status' => $post->post_status,
        ];
    }
    wp_reset_postdata();
    return $listings;
}

// Admin submenu for Blog2Social status
add_action('admin_menu', function() {
    add_submenu_page(
        'edit.php?post_type=hp_listing',
        'Shared Status',
        'Shared Status',
        'manage_options',
        'hp-listings-shared-status',
        'render_hp_listings_shared_status_page'
    );
});

function render_hp_listings_shared_status_page() {
    global $wpdb;
    $b2s_table = $wpdb->prefix . 'b2s_posts';
    $args = [
        'post_type' => 'hp_listing',
        'posts_per_page' => 50,
        'post_status' => 'publish',
        'orderby' => 'date',
        'order' => 'DESC',
    ];
    $listings = get_posts($args);
    ?>
    <div class="wrap">
        <h1>Listings Shared Status (Blog2Social)</h1>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Title</th>
                    <th>Shared?</th>
                </tr>
            </thead>
            <tbody>
            <?php
            if ( ! empty($listings) ) {
                foreach ( $listings as $listing ) {
                    $shared = $wpdb->get_var(
                        $wpdb->prepare(
                            "SELECT COUNT(*) FROM `$b2s_table` WHERE post_id = %d",
                            $listing->ID
                        )
                    );
                    echo '<tr>';
                    echo '<td>' . esc_html( $listing->ID ) . '</td>';
                    echo '<td><a href="' . esc_url( get_edit_post_link( $listing->ID ) ) . '" target="_blank">' . esc_html( $listing->post_title ) . '</a></td>';
                    echo '<td style="color:' . ($shared > 0 ? 'green' : 'red') . ';font-weight:bold;">' . ($shared > 0 ? 'Yes' : 'No') . '</td>';
                    echo '</tr>';
                }
            } else {
                echo '<tr><td colspan="3">No listings found.</td></tr>';
            }
            ?>
            </tbody>
        </table>
    </div>
    <?php
}

/**
 * ✅ Ensure Chart.js is registered before HivePress loads its adapter
 */
add_action( 'init', function() {
    if ( ! wp_script_is( 'chartjs', 'registered' ) ) {
        wp_register_script(
            'chartjs',
            'https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js',
            array(),
            null,
            true
        );
    }
}, 0 ); // priority 0 to run extremely early

// -----------------------------------------------------------------------
// SEO: Add hp_listing_category taxonomy archives to the sitemap.
// The SEO Framework's built-in "optimized" (flat, single-file) sitemap only
// ever queries post types, never taxonomy terms — categories were always
// crawlable (not blocked or noindexed) but never listed in sitemap.xml.
// Queried fresh on every regeneration, so new categories appear here
// automatically with no further changes needed; empty categories (no live
// listings) are skipped and reappear on their own once they have one again.
// -----------------------------------------------------------------------
add_filter( 'the_seo_framework_sitemap_additional_urls', function( $urls ) {
    $terms = get_terms( array(
        'taxonomy'   => 'hp_listing_category',
        'hide_empty' => true,
    ) );

    if ( is_wp_error( $terms ) ) {
        return $urls;
    }

    foreach ( $terms as $term ) {
        $link = get_term_link( $term );
        if ( ! is_wp_error( $link ) ) {
            $urls[ $link ] = array();
        }
    }

    return $urls;
} );

// -----------------------------------------------------------------------
// SEO: Drop sold listings (hp_sold = 1) from the sitemap.
// Listings are never deleted here, only marked sold, so without this the
// sitemap accumulates dead-end pages forever (20 of 82 published listings
// already, ~24%) — wasted crawl attention and a bad click-through
// experience for anyone who lands on a sold boat from search. The listing
// page itself stays live and indexable either way; this only stops actively
// pushing sold items via the sitemap. Queried fresh every regeneration, so
// newly-sold listings drop out automatically with no further changes needed.
// -----------------------------------------------------------------------
add_filter( 'the_seo_framework_sitemap_exclude_ids', function( $excluded ) {
    global $wpdb;

    $sold_ids = $wpdb->get_col(
        "SELECT pm.post_id FROM {$wpdb->postmeta} pm
         INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
         WHERE p.post_type = 'hp_listing' AND p.post_status = 'publish'
         AND pm.meta_key = 'hp_sold' AND pm.meta_value = '1'"
    );

    return array_merge( $excluded, array_map( 'intval', $sold_ids ) );
} );

// -----------------------------------------------------------------------
// SEO: Remove Blog2Social's duplicate OG / Twitter meta tags.
// The SEO Framework (autodescription) already outputs correct og:title,
// og:description, and og:url. Blog2Social only checks for Yoast SEO and
// doesn't detect The SEO Framework, so it outputs a second set with the
// wrong title ("Listings") and an empty description. Remove its wp_head
// callback at template_redirect time (after init but before wp_head).
// -----------------------------------------------------------------------
add_action( 'template_redirect', function() {
    global $wp_filter;
    if ( ! isset( $wp_filter['wp_head'] ) ) {
        return;
    }
    foreach ( $wp_filter['wp_head']->callbacks as $priority => $callbacks ) {
        foreach ( $callbacks as $cb ) {
            if ( is_array( $cb['function'] )
                && is_object( $cb['function'][0] )
                && $cb['function'][1] === 'b2s_build_frontend_meta' ) {
                remove_action( 'wp_head', $cb['function'], (int) $priority );
                return;
            }
        }
    }
} );

