<?php
// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

if ( $section_title ) :
	?>
	<h1 class="hp-section__title"><?php echo esc_html( $section_title ); ?></h1>
	<?php
endif;
