<?php
// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

// Global counter — persists across multiple include() calls in the same request.
// Image 1: LCP candidate — fetchpriority=high, no lazy.
// Images 2-3: likely above fold — no lazy.
// Images 4+: below fold — lazy loading.
if ( ! isset( $GLOBALS['hp_image_render_count'] ) ) {
	$GLOBALS['hp_image_render_count'] = 0;
}
$GLOBALS['hp_image_render_count']++;
$_img_n = $GLOBALS['hp_image_render_count'];

$loading_attr  = $_img_n <= 3 ? '' : ' loading="lazy"';
$priority_attr = $_img_n === 1 ? ' fetchpriority="high"' : '';

$image_count = count( (array) $listing->get_images__id() );
$_alt        = function_exists( 'fga_seo_alt' ) ? fga_seo_alt( $listing->get_id() ) : $listing->get_title();
?>
<div class="hp-listing__image" data-component="carousel-slider" data-preview="false" data-aspect-ratio="<?php echo esc_attr( hivepress()->asset->get_aspect_ratio( 'landscape_small' ) ); ?>" data-url="<?php echo esc_url( hivepress()->router->get_url( 'listing_view_page', [ 'listing_id' => $listing->get_id() ] ) ); ?>">
	<?php
	if ( get_option( 'hp_listing_enable_image_preview' ) && $image_count > 1 ) :
		foreach ( $listing->get_images() as $image ) :
			if ( strpos( $image->get_mime_type(), 'video' ) === 0 ) :
				?>
				<video controls>
					<source src="<?php echo esc_url( $image->get_url() ); ?>#t=0.001" type="<?php echo esc_attr( $image->get_mime_type() ); ?>">
				</video>
			<?php else : ?>
				<img src="<?php echo esc_url( $image->get_url( 'hp_landscape_small' ) ); ?>" alt="<?php echo esc_attr( $_alt ); ?>" width="400" height="300"<?php echo $loading_attr . $priority_attr; ?>>
			<?php endif; ?>
		<?php endforeach; ?>
	<?php else : ?>
		<a href="<?php echo esc_url( hivepress()->router->get_url( 'listing_view_page', [ 'listing_id' => $listing->get_id() ] ) ); ?>">
			<?php if ( $image_count >= 1 ) : ?>
				<img src="<?php echo esc_url( $listing->get_image__url( 'hp_landscape_small' ) ); ?>" alt="<?php echo esc_attr( $_alt ); ?>" width="400" height="300"<?php echo $loading_attr . $priority_attr; ?>>
			<?php else : ?>
				<img src="<?php echo esc_url( hivepress()->get_url() . '/assets/images/placeholders/image-landscape.svg' ); ?>" alt="<?php echo esc_attr( $_alt ); ?>"<?php echo $loading_attr; ?>>
			<?php endif; ?>
		</a>
	<?php endif; ?>
</div>
