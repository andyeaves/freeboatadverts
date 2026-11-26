<?php
// Child override: H1 uses the search title ("Used Sailing Catamarans for Sale")
// from mu-plugins/fga-seo.php instead of the bare category name.
defined( 'ABSPATH' ) || exit;
$fga_h1 = function_exists( 'fga_seo_cat_title' ) ? fga_seo_cat_title( $listing_category->get_id() ) : '';
if ( '' === $fga_h1 ) {
	$fga_h1 = html_entity_decode( $listing_category->get_name(), ENT_QUOTES );
}
?>
<div class="row">
	<div class="col-sm-8 col-sm-offset-2 col-xs-12">
		<div class="hp-listing-category__header">
			<?php
			echo ( new \HivePress\Blocks\Part(
				[
					'path'    => 'listing-category/view/listing-category-item-count',
					'context' => [ 'listing_category' => $listing_category ],
				]
			) )->render();
			?>
			<h1 class="hp-listing-category__name"><?php echo esc_html( $fga_h1 ); ?></h1>
			<?php if ( $listing_category->get_description() ) : ?>
				<div class="hp-listing-category__description"><?php echo $listing_category->display_description(); ?></div>
			<?php endif; ?>
		</div>
	</div>
</div>
