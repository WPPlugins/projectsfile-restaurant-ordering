<?php
/**
 * The basket button and its slide-out drawer.
 *
 * Copy to `yourtheme/projectsfile/frontend/cart-drawer.php` to customise.
 *
 * Shared by the menu and every dish page, so a customer can reach checkout
 * from wherever they added their last dish.
 *
 * @package ProjectsFile
 */

use ProjectsFile\Frontend\StorefrontPages;
use ProjectsFile\Plugin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.

$checkout = Plugin::instance()->get( StorefrontPages::class )->url( 'checkout' );
?>
<button type="button" class="projectsfile-cart-toggle" data-projectsfile-cart-toggle aria-expanded="false" aria-controls="projectsfile-cart-drawer">
	<span class="projectsfile-cart-toggle__icon" aria-hidden="true">
		<svg viewBox="0 0 24 24" width="20" height="20" focusable="false"><path d="M6 8h12l-1 12H7L6 8z M9 8V6a3 3 0 0 1 6 0v2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
		<span class="projectsfile-cart-toggle__count" data-projectsfile-cart-count hidden>0</span>
	</span>
	<span class="projectsfile-cart-toggle__label"><?php esc_html_e( 'View order', 'projectsfile-restaurant-ordering' ); ?></span>
	<span class="projectsfile-cart-toggle__total" data-projectsfile-cart-total></span>
</button>

<div class="projectsfile-cart-backdrop" data-projectsfile-cart-close aria-hidden="true"></div>

<aside id="projectsfile-cart-drawer" class="projectsfile-cart projectsfile-cart--drawer" role="dialog" aria-modal="true" aria-labelledby="projectsfile-cart-title">
	<header class="projectsfile-cart__head">
		<div>
			<h2 id="projectsfile-cart-title"><?php esc_html_e( 'Your order', 'projectsfile-restaurant-ordering' ); ?></h2>
			<p class="projectsfile-cart__count" data-projectsfile-cart-items></p>
		</div>
		<button type="button" class="projectsfile-icon-button" data-projectsfile-cart-close aria-label="<?php esc_attr_e( 'Close your order', 'projectsfile-restaurant-ordering' ); ?>">
			<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
		</button>
	</header>

	<div class="projectsfile-cart__body" data-projectsfile-cart></div>

	<footer class="projectsfile-cart__foot">
		<?php if ( '' !== $checkout ) : ?>
			<a class="projectsfile-button projectsfile-button--primary projectsfile-button--block projectsfile-cart__checkout" href="<?php echo esc_url( $checkout ); ?>" data-projectsfile-cart-checkout hidden>
				<span><?php esc_html_e( 'Go to checkout', 'projectsfile-restaurant-ordering' ); ?></span>
				<span data-projectsfile-cart-total></span>
			</a>
		<?php elseif ( current_user_can( 'manage_options' ) || current_user_can( 'projectsfile_manage_settings' ) ) : ?>
			<p class="projectsfile-notice projectsfile-notice--warning">
				<?php
				printf(
					/* translators: %s: link to the Pages settings. */
					esc_html__( 'Only you can see this: customers cannot check out, because there is no checkout page. %s', 'projectsfile-restaurant-ordering' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=projectsfile-settings&tab=pages' ) ) . '">' .
						esc_html__( 'Create it in one click', 'projectsfile-restaurant-ordering' ) . '</a>'
				);
				?>
			</p>
		<?php endif; ?>
	</footer>
</aside>
