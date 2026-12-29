<?php
/**
 * Full-canvas template for pages that carry [hvacb_storefront]. No theme header, footer or sidebar:
 * the storefront draws its own shell edge to edge. wp_head() and wp_footer() stay so plugins and the
 * booking script load normally.
 */
defined( 'ABSPATH' ) || exit;
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<?php
while ( have_posts() ) {
	the_post();
	echo do_shortcode( get_the_content() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode output is escaped at source.
}
?>
<?php wp_footer(); ?>
</body>
</html>
