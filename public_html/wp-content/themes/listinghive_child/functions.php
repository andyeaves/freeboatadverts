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


// =======================================================================
// Ported from FreeGunAds (2026-11-26).
// =======================================================================

/** First price the seller gave: [amount, ISO currency, symbol], or null. Prices come in £, $ or €. */
function fba_listing_price( $id ) {
    foreach ( [ 'pricegbp' => [ 'GBP', '£' ], 'priceeur' => [ 'EUR', '€' ], 'priceusd' => [ 'USD', '$' ] ] as $k => $c ) {
        $v = get_post_meta( $id, 'hp_' . $k, true );
        if ( '' !== (string) $v && (float) $v > 0 ) {
            return [ (float) $v, $c[0], $c[1] ];
        }
    }
    return null;
}

// Require at least one photo on the Sell / Edit form.
add_filter( 'hivepress/v1/forms/listing_update/errors', function( $errors, $form ) {
    $listing = $form->get_model();
    if ( $listing && ! $listing->get_image__id() ) {
        $errors[] = 'Please upload at least one image.';
    }
    return $errors;
}, 100, 2 );
add_filter( 'hivepress/v1/forms/listing_update', function( $form ) {
    if ( isset( $form['fields']['images'] ) ) {
        $form['fields']['images']['statuses']['optional'] = null;
    }
    return $form;
}, 1000 );

// Share buttons on ad pages: WhatsApp, Telegram, and the phone's share sheet (or Copy link on desktop).
add_filter( 'hivepress/v1/templates/listing_view_page', function( $args ) {
    $id = get_queried_object_id();
    if ( ! $id || get_post_type( $id ) !== 'hp_listing' ) {
        return $args;
    }
    $url   = get_permalink( $id );
    $p     = fba_listing_price( $id );
    $text  = get_the_title( $id ) . ( $p ? ' - ' . $p[2] . number_format( $p[0], 0 ) : '' ) . ' on Free Boat Adverts';

    $html = '<div class="fga-share" data-url="' . esc_url( $url ) . '" data-text="' . esc_attr( $text ) . '">'
        . '<span class="fga-share__title">Share this ad</span>'
        . '<a class="fga-share__btn fga-share__btn--wa" href="' . esc_url( 'https://wa.me/?text=' . rawurlencode( $text . ' ' . $url ) ) . '" target="_blank" rel="noopener" data-method="whatsapp"><svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 1.8a8.2 8.2 0 1 1-4.2 15.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 0 1 12 3.8z"/><path d="M8.6 7.2c-.2 0-.6.1-.9.4-.3.3-1.1 1.1-1.1 2.6s1.1 3 1.3 3.2c.2.2 2.2 3.4 5.3 4.6 2.6 1 3.1.8 3.7.8.6-.1 1.8-.7 2-1.5.3-.7.3-1.3.2-1.5-.1-.1-.3-.2-.6-.4l-2-1c-.3-.1-.5-.2-.7.1l-.9 1.1c-.2.2-.3.2-.6.1-.3-.1-1.2-.5-2.3-1.4-.9-.8-1.4-1.7-1.6-2-.2-.3 0-.4.1-.6l.4-.5.3-.5c.1-.2 0-.4 0-.5l-.9-2.2c-.2-.6-.5-.5-.7-.5z"/></svg><span>WhatsApp</span></a>'
        . '<a class="fga-share__btn fga-share__btn--tg" href="' . esc_url( 'https://t.me/share/url?url=' . rawurlencode( $url ) . '&text=' . rawurlencode( $text ) ) . '" target="_blank" rel="noopener" data-method="telegram"><svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M21.4 3.6 2.9 10.7c-1.3.5-1.2 1.2-.2 1.5l4.7 1.5 1.8 5.6c.2.6.4.8.9.8.4 0 .6-.2 1-.5l2.3-2.2 4.8 3.5c.9.5 1.5.2 1.7-.8l3.2-14.9c.3-1.3-.5-1.9-1.7-1.6zM9.8 14.2l-.4 4.3-1.5-4.6 10.6-6.7z"/></svg><span>Telegram</span></a>'
        . '<button type="button" class="fga-share__btn fga-share__btn--more" data-method="copy"><i class="fas fa-link" aria-hidden="true"></i><span>Copy link</span></button>'
        . '</div>'
        . '<script>(function(){var b=document.currentScript.previousElementSibling,m=b.querySelector(".fga-share__btn--more");'
        . 'if(navigator.share&&/iPhone|iPad|Android/i.test(navigator.userAgent)){m.dataset.method="native";m.innerHTML=\'<i class="fas fa-share-alt" aria-hidden="true"></i><span>Share</span>\';}'
        . 'b.addEventListener("click",function(e){var t=e.target.closest(".fga-share__btn");if(!t)return;'
        . 'if(typeof gtag==="function")gtag("event","share_click",{method:t.dataset.method});'
        . 'if(t.dataset.method==="native"){navigator.share({title:b.dataset.text,text:b.dataset.text,url:b.dataset.url}).catch(function(){});}'
        . 'else if(t.dataset.method==="copy"){(navigator.clipboard?navigator.clipboard.writeText(b.dataset.url):Promise.reject()).then(function(){t.querySelector("span").textContent="Link copied";},function(){window.prompt("Copy this link:",b.dataset.url);});}'
        . '});})();</script>';

    return \HivePress\Helpers\merge_trees( $args, [
        'blocks' => [ 'listing_actions_secondary' => [ 'blocks' => [ 'fga_share' => [ 'type' => 'content', 'content' => $html, '_order' => 30 ] ] ] ],
    ] );
} );

// Speed: don't load the 800 KB password-strength script except on the login / password pages.
add_action( 'wp_enqueue_scripts', function() {
    if ( is_page( [ 997, 998, 159 ] ) ) {
        return;
    }
    wp_deregister_script( 'zxcvbn-async' );
    wp_register_script( 'zxcvbn-async', false );
    wp_deregister_script( 'password-strength-meter' );
    wp_register_script( 'password-strength-meter', false );
}, 100 );

// SEO: seller (vendor) profile pages are thin copies of their ads: keep them out of Google.
add_filter( 'the_seo_framework_robots_meta_array', function( $meta, $args = null ) {
    $is_vendor = false;
    if ( null === $args ) {
        $is_vendor = is_singular( 'hp_vendor' ) || is_post_type_archive( 'hp_vendor' );
    } else {
        if ( ! empty( $args['id'] ) && 'hp_vendor' === get_post_type( $args['id'] ) ) {
            $is_vendor = true;
        }
        if ( ! empty( $args['pta'] ) && 'hp_vendor' === $args['pta'] ) {
            $is_vendor = true;
        }
    }
    if ( $is_vendor ) {
        $meta['noindex'] = 'noindex';
    }
    return $meta;
}, 10, 2 );

// SEO: Product + Offer structured data on ad pages (photos, price in the seller's currency, sold, make, year).
add_action( 'wp_head', function() {
    if ( ! is_singular( 'hp_listing' ) ) {
        return;
    }
    $id = get_queried_object_id();
    if ( function_exists( 'fga_is_wanted' ) && fga_is_wanted( $id ) ) {
        return;
    }
    $schema = [
        '@context' => 'https://schema.org',
        '@type'    => 'Product',
        'name'     => trim( (string) get_post_meta( $id, '_fga_seo_name', true ) ) ?: html_entity_decode( get_the_title( $id ), ENT_QUOTES ),
        'url'      => get_permalink( $id ),
    ];
    $images = [];
    if ( $thumb = get_post_thumbnail_id( $id ) ) {
        $images[] = wp_get_attachment_image_url( $thumb, 'full' );
    }
    foreach ( get_posts( [ 'post_type' => 'attachment', 'post_parent' => $id, 'post_mime_type' => 'image', 'numberposts' => 10, 'fields' => 'ids', 'orderby' => 'menu_order', 'order' => 'ASC' ] ) as $att ) {
        $images[] = wp_get_attachment_image_url( $att, 'full' );
    }
    $images = array_values( array_unique( array_filter( $images ) ) );
    if ( $images ) {
        $schema['image'] = count( $images ) > 1 ? $images : $images[0];
    }
    $desc = trim( (string) get_post_meta( $id, '_fga_seo_desc', true ) );
    if ( '' === $desc ) {
        $desc = wp_trim_words( wp_strip_all_tags( html_entity_decode( get_post_field( 'post_content', $id ), ENT_QUOTES ) ), 50, '…' );
    }
    if ( '' !== $desc ) {
        $schema['description'] = $desc;
    }
    $make = wp_get_post_terms( $id, 'hp_listing_manufacturer', [ 'fields' => 'names' ] );
    if ( $make && ! is_wp_error( $make ) ) {
        $schema['brand'] = [ '@type' => 'Brand', 'name' => html_entity_decode( $make[0], ENT_QUOTES ) ];
    }
    $p = fba_listing_price( $id );
    if ( $p ) {
        $schema['offers'] = [
            '@type'         => 'Offer',
            'price'         => (string) $p[0],
            'priceCurrency' => $p[1],
            'availability'  => '1' === (string) get_post_meta( $id, 'hp_sold', true ) ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock',
            'itemCondition' => 'https://schema.org/UsedCondition',
            'url'           => get_permalink( $id ),
        ];
    }
    echo '<script type="application/ld+json">' . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
}, 5 );

// SEO: every image gets alt text.
add_filter( 'wp_get_attachment_image_attributes', function( $attr, $attachment ) {
    if ( empty( $attr['alt'] ) ) {
        $attr['alt'] = get_the_title( $attachment->ID ) ?: get_bloginfo( 'name' ) . ' listing image';
    }
    return $attr;
}, 10, 2 );

// SEO: ad page <title> = "{Google name or seller title} - {Category} For Sale" (no long site tagline),
// "... - Sold" for sold ads. The daily check's Google name (_fga_seo_name) wins over the seller's title.
add_filter( 'the_seo_framework_title_from_generation', function( $title, $args = null ) {
    $is_listing = isset( $args['id'] ) ? 'hp_listing' === get_post_type( $args['id'] ) : is_singular( 'hp_listing' );
    if ( ! $is_listing ) {
        return $title;
    }
    $id  = isset( $args['id'] ) ? (int) $args['id'] : get_queried_object_id();
    $seo = trim( (string) get_post_meta( $id, '_fga_seo_name', true ) );
    if ( '' !== $seo ) {
        $title = $seo;
    }
    if ( '1' === (string) get_post_meta( $id, 'hp_sold', true ) ) {
        return $title . ' - Sold';
    }
    if ( function_exists( 'fga_is_wanted' ) && fga_is_wanted( $id ) ) {
        return $title;
    }
    $label = '';
    $terms = get_the_terms( $id, 'hp_listing_category' );
    if ( $terms && ! is_wp_error( $terms ) ) {
        usort( $terms, function( $a, $b ) { return count( get_ancestors( $b->term_id, 'hp_listing_category' ) ) - count( get_ancestors( $a->term_id, 'hp_listing_category' ) ); } );
        $name = trim( html_entity_decode( $terms[0]->name, ENT_QUOTES ), ' *' );
        if ( ! preg_match( '/^(All Other|z - Other|Other Marine|Marketplace)/i', $name ) ) {
            $label = preg_replace( '/s$/', '', $name ); // "Sailing Yachts" -> "Sailing Yacht"
        }
    }
    $len = mb_strlen( $title );
    foreach ( [ " - $label For Sale", ' - For Sale' ] as $s ) {
        if ( false === strpos( $s, ' -  ' ) && $len + mb_strlen( $s ) <= 62 ) {
            return $title . $s;
        }
    }
    return $title . ' - For Sale';
}, 10, 2 );
add_action( 'save_post_hp_listing', function( $post_id ) {
    update_post_meta( $post_id, '_tsf_title_no_blogname', 1 );
} );

// Browse and search lists hide sold ads unless "sold" is ticked in the filters.
// A sold ad's own page stays live, and the seller's My Listings still shows it.
add_action( 'pre_get_posts', function( $query ) {
    if ( is_admin() || ! in_array( 'hp_listing', (array) $query->get( 'post_type' ), true ) || ! empty( $_GET['sold'] ) ) {
        return;
    }
    if ( $query->is_singular() || in_array( 'draft', (array) $query->get( 'post_status' ), true ) ) {
        return;
    }
    $meta_query   = (array) $query->get( 'meta_query' );
    $meta_query[] = [
        'relation' => 'OR',
        [ 'key' => 'hp_sold', 'compare' => 'NOT EXISTS' ],
        [ 'key' => 'hp_sold', 'value' => '1', 'compare' => '!=' ],
    ];
    $query->set( 'meta_query', $meta_query );
} );

// -----------------------------------------------------------------------
// Search box: category names suggested as you type (picking one goes
// straight to that category), filters submit on change (js/ux-enhancements.js,
// printed inline so the minifier never touches it), and a REST endpoint
// with matching ad titles. Ported from FreeGunAds.
// -----------------------------------------------------------------------
add_action( 'wp_footer', function() {
    $cats = [];
    foreach ( (array) get_terms( [ 'taxonomy' => 'hp_listing_category', 'hide_empty' => false, 'orderby' => 'name' ] ) as $t ) {
        if ( 0 === stripos( $t->name, 'z - Other' ) ) {
            continue;
        }
        $url    = get_term_link( $t, 'hp_listing_category' );
        $cats[] = [ 'id' => $t->term_id, 'name' => html_entity_decode( $t->name, ENT_QUOTES ), 'url' => is_wp_error( $url ) ? '' : $url ];
    }
    echo '<script>var fgaCategories=' . wp_json_encode( $cats ) . ';</script>';
}, 9998 );
add_action( 'wp_footer', function() {
    $js = file_get_contents( get_stylesheet_directory() . '/js/ux-enhancements.js' );
    if ( $js ) {
        echo '<script id="fga-ux-enhancements">' . $js . '</script>';
    }
}, 9999 );
add_action( 'rest_api_init', function() {
    register_rest_route( 'custom/v1', '/search-suggest', [
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'args'                => [
            's'        => [ 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
            'per_page' => [ 'default' => 7, 'sanitize_callback' => 'absint' ],
        ],
        'callback'            => function( WP_REST_Request $request ) {
            global $wpdb;
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type='hp_listing' AND post_status='publish' AND post_title LIKE %s ORDER BY post_title ASC LIMIT %d",
                '%' . $wpdb->esc_like( $request->get_param( 's' ) ) . '%',
                min( $request->get_param( 'per_page' ), 10 )
            ) );
            return rest_ensure_response( array_map( function( $r ) {
                return [ 'title' => $r->post_title, 'url' => get_permalink( (int) $r->ID ) ];
            }, $rows ) );
        },
    ] );
} );

// -----------------------------------------------------------------------
// Homepage category list (icon, name, "View All"; five rows then "Show all"
// on phones) and, everywhere else, a swipeable row of category chips.
// Reset filters link in the Filter panel; a visible "Set Search Alert"
// button above filtered results. Styles in style.css. Ported from FreeGunAds.
// -----------------------------------------------------------------------
function fba_category_icon( $id ) {
    $sail = '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"><path d="M11 2v13H4.5zM12.5 4.5c3.5 2.6 5.6 6.2 6 10.5h-6zM2 16.5h20l-2.6 3.3c-.3.4-.8.7-1.3.7H5.9c-.5 0-1-.3-1.3-.7z"/></svg>';
    $cat  = '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"><path d="M11.2 2v12.5H5zM12.6 4.4c3.2 2.4 5 5.9 5.4 10.1h-5.4zM2 16h8.5v1.3L9 20.5H4.4zM13.5 16H22l-2.4 4.5H15l-1.5-3.2z"/><path d="M8 16.5h8v1.2H8z"/></svg>';
    $boat = '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"><path d="M7 8h7l3 4H5.5zM2 13h20l-2.8 5.2c-.3.5-.8.8-1.4.8H5.6c-.6 0-1.1-.3-1.4-.8z"/><path d="M8.5 9.3h2v1.8h-2zM11.6 9.3h1.8l1.2 1.8h-3z" fill="#fff"/></svg>';
    if ( in_array( $id, [ 26 ], true ) ) {
        return $sail;
    }
    if ( 58 === $id ) {
        return $cat;
    }
    if ( in_array( $id, [ 20, 33 ], true ) ) {
        return $boat;
    }
    $fa = [ 14 => 'ship', 45 => 'cogs', 13 => 'anchor', 34 => 'life-ring', 777 => 'tools' ];
    return '<i class="fas fa-' . ( $fa[ $id ] ?? 'tag' ) . '" aria-hidden="true"></i>';
}

function fba_category_chips_html() {
    // Category id => label, in display order (some are subcategories people look for most).
    $chips = [
        26  => 'Sailing Yachts',
        20  => 'Motor Boats',
        58  => 'Catamarans',
        33  => 'Other Boats',
        777 => 'Project Boats',
        14  => 'Commercial',
        45  => 'Engines',
        13  => 'Parts & Gear',
        34  => 'Other Marine',
    ];
    $current = is_tax( 'hp_listing_category' ) ? get_queried_object_id() : absint( $_GET['_category'] ?? 0 );
    if ( $current && ! isset( $chips[ $current ] ) ) {
        foreach ( get_ancestors( $current, 'hp_listing_category', 'taxonomy' ) as $a ) {
            if ( isset( $chips[ $a ] ) ) {
                $current = $a;
                break;
            }
        }
    }
    $keyword  = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
    $chip_url = function( $id ) use ( $keyword ) {
        if ( '' === $keyword ) {
            $link = get_term_link( (int) $id, 'hp_listing_category' );
            if ( ! is_wp_error( $link ) ) {
                return $link;
            }
        }
        return add_query_arg( [ '_category' => $id, 's' => rawurlencode( $keyword ), 'post_type' => 'hp_listing' ], home_url( '/' ) );
    };
    $has_wanted = function_exists( 'fga_wanted_term_id' ) && fga_wanted_term_id();

    if ( ! $current && '' === $keyword && is_front_page() ) {
        $rows = '';
        $i    = 0;
        foreach ( $chips as $id => $label ) {
            $rows .= '<a class="fga-catlist__row' . ( $i++ >= 5 ? ' fga-catlist__row--extra' : '' ) . '" href="' . esc_url( $chip_url( $id ) ) . '">'
                . '<span class="fga-catlist__icon">' . fba_category_icon( $id ) . '</span>'
                . '<span class="fga-catlist__name">' . esc_html( $label ) . '</span>'
                . '<span class="fga-catlist__all">View All</span></a>';
        }
        if ( $has_wanted ) {
            $rows .= '<a class="fga-catlist__row fga-catlist__row--wanted" href="' . esc_url( fga_wanted_browse_url() ) . '">'
                . '<span class="fga-catlist__icon">' . ( function_exists( 'fga_wanted_star' ) ? fga_wanted_star( 22 ) : '' ) . '</span>'
                . '<span class="fga-catlist__name">Wanted</span><span class="fga-catlist__all">View All</span></a>';
        }
        return '<nav class="fga-catlist" aria-label="Categories">' . $rows
            . '<button type="button" class="fga-catlist__toggle" onclick="this.parentNode.classList.toggle(\'is-open\')"><span>Show all</span></button></nav>';
    }

    $html = '<nav class="fga-cats" aria-label="Categories"><a class="fga-cat' . ( $current || '' !== $keyword ? '' : ' is-active' ) . '" href="' . esc_url( home_url( '/' ) ) . '">All</a>';
    foreach ( $chips as $id => $label ) {
        $html .= '<a class="fga-cat' . ( $current === $id ? ' is-active' : '' ) . '" href="' . esc_url( $chip_url( $id ) ) . '">' . esc_html( $label ) . '</a>';
    }
    if ( $has_wanted ) {
        $html .= '<a class="fga-cat' . ( $current === fga_wanted_term_id() ? ' is-active' : '' ) . '" href="' . esc_url( fga_wanted_browse_url() ) . '">' . ( function_exists( 'fga_wanted_star' ) ? fga_wanted_star( 15 ) : '' ) . ' Wanted</a>';
    }
    return $html . '</nav>';
}

add_filter( 'hivepress/v1/templates/listings_view_page', function( $args ) {
    $filtered = ! empty( $_GET['_category'] ) || ( isset( $_GET['s'] ) && '' !== $_GET['s'] );
    $blocks   = [
        'page_header'         => [ 'blocks' => [ 'fga_category_chips' => [ 'type' => 'content', 'content' => fba_category_chips_html(), '_order' => 15 ] ] ],
        'listing_filter_form' => [
            'footer' => [
                'fga_filter_reset' => [
                    'type'    => 'content',
                    'content' => '<a class="fga-filter-reset" href="' . esc_url( home_url( '/' ) ) . '"><i class="hp-icon fas fa-undo"></i><span>Reset filters</span></a>',
                    '_order'  => 20,
                ],
            ],
        ],
    ];
    if ( $filtered ) {
        $blocks['page_topbar'] = [ 'blocks' => [ 'fga_search_alert' => [ 'type' => 'search_alert_toggle', 'attributes' => [ 'class' => [ 'fga-alert-btn' ] ], '_order' => 15 ] ] ];
    }
    return \HivePress\Helpers\merge_trees( $args, [ 'blocks' => $blocks ] );
}, 20 );

// -----------------------------------------------------------------------
// SEO: homepage text under the ads (the homepage is a listings archive with
// no words of its own for Google). Category pages don't get it.
// -----------------------------------------------------------------------
add_filter( 'hivepress/v1/templates/listings_view_page', function( $args ) {
    if ( ! is_front_page() || is_tax() || ! empty( $_GET['s'] ) || ! empty( $_GET['_category'] ) ) {
        return $args;
    }
    $link = function( $id, $text ) {
        $u = get_term_link( $id, 'hp_listing_category' );
        return is_wp_error( $u ) ? '' : '<li><a href="' . esc_url( $u ) . '">' . esc_html( $text ) . '</a></li>';
    };
    $copy = '<section class="hp-page__seo-copy" style="padding:2rem 0 1rem;border-top:1px solid #eee;margin-top:1.5rem;">'
        . '<h1>Buy &amp; Sell Boats Free</h1>'
        . '<p>FreeBoatAdverts is a free classifieds site for used boats, yachts and marine gear. Private owners, brokers and dealers list sailing yachts, catamarans, motor boats, project boats, marine engines and parts, with buyers and sellers from around the world. Listing is free: no listing fee and no commission.</p>'
        . '<h2>Popular Categories</h2><ul style="columns:2;list-style:none;padding:0;">'
        . $link( 26, 'Used Sailing Yachts' ) . $link( 60, 'Monohull Sailing Yachts' ) . $link( 58, 'Sailing Catamarans' ) . $link( 20, 'Motor Boats' )
        . $link( 36, 'Cabin Cruisers' ) . $link( 48, 'Fishing Boats' ) . $link( 17, 'RIBs' ) . $link( 777, 'Project Boats' )
        . $link( 14, 'Commercial Vessels' ) . $link( 45, 'Marine Engines' ) . $link( 13, 'Boat Parts & Equipment' ) . $link( 786, 'Wanted Ads' )
        . '</ul>'
        . '<h2>Why Use FreeBoatAdverts?</h2><ul>'
        . '<li><strong>Free to list</strong> &#8212; no listing fees and no commission</li>'
        . '<li><strong>Worldwide</strong> &#8212; boats for sale across the UK, Europe, the Americas and beyond, with prices in £, $ or €</li>'
        . '<li><strong>Simple and fast</strong> &#8212; post your boat with photos in a few minutes</li>'
        . '<li><strong>Search alerts</strong> &#8212; get an email when a boat matching your search is listed</li>'
        . '<li><strong>Wanted ads</strong> &#8212; tell sellers what you are looking for, and owners of matching boats get an email</li>'
        . '</ul>'
        . '<h2>Frequently Asked Questions</h2>'
        . '<h3>Is it really free to sell my boat?</h3><p>Yes. Listing a boat, engine or marine equipment is free, with no commission when it sells.</p>'
        . '<h3>How do I buy a boat safely?</h3><p>View the boat in person or send a surveyor, check the ownership papers and hull ID match the seller, and never send money for a boat you have not seen to someone you have not met.</p>'
        . '<h3>How do I set a search alert?</h3><p>Search or filter for the kind of boat you want, then press &#8220;Set Search Alert&#8221;. We email you when a matching boat is listed.</p>'
        . '</section>';
    $args['blocks']['page_container']['blocks']['page_columns']['blocks']['page_content']['blocks']['seo_footer'] = [ 'type' => 'content', 'content' => $copy, '_order' => 30 ];
    return $args;
} );
