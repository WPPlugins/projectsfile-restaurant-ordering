<?php
/**
 * Standalone basket.
 *
 * Copy to `yourtheme/projectsfile/frontend/cart.php` to customise.
 *
 * @package ProjectsFile
 *
 * @var \ProjectsFile\Domain\Cart\Cart $cart The current basket.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.
?>
<div class="projectsfile-cart">
	<h2><?php esc_html_e( 'Your order', 'projectsfile-restaurant-ordering' ); ?></h2>

	<div data-projectsfile-cart>
		<p class="projectsfile-cart__empty"><?php esc_html_e( 'Loading your basket…', 'projectsfile-restaurant-ordering' ); ?></p>
	</div>
</div>
