<?php
/**
 * A dish's own page.
 *
 * Copy to `yourtheme/projectsfile/frontend/single-item.php` to customise.
 *
 * Drawn in place of the dish's content, inside the theme's own single
 * template, so the page keeps the site's header and footer and the dish's
 * title as the theme prints it. That is also why the name has no heading
 * here: the theme has already printed one.
 *
 * @package ProjectsFile
 *
 * @var \ProjectsFile\Domain\Menu\MenuItem $item     The dish.
 * @var string                        $content  Its description, already filtered.
 * @var string                        $menu_url The menu page, or ''.
 */

use ProjectsFile\Domain\Menu\ItemEditor;
use ProjectsFile\Support\Template;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.

if ( ! isset( $item ) ) {
	return;
}

$content   = isset( $content ) ? (string) $content : '';
$menu_url  = isset( $menu_url ) ? (string) $menu_url : '';
$photo     = (int) get_post_thumbnail_id( $item->post() );
$category  = $item->categories()[0] ?? null;
$dietary   = $item->dietary_tags();
$allergens = $item->allergens();
$calories  = $item->calories();
$spice     = $item->spice_level();
$spices    = ItemEditor::spice_levels();
$priced    = $item->price()->is_positive();
$available = $priced && $item->is_available();
$choices   = $available && ! empty( $item->modifier_groups() );
$about     = trim( wp_strip_all_tags( $content ) );

// The short description sits under the price, unless the full description
// below already opens with the same words.
$lead = trim( (string) $item->post()->post_excerpt );

if ( '' !== $lead && '' !== $about && str_starts_with( $about, $lead ) ) {
	$lead = '';
}

if ( '' !== $menu_url && $category instanceof WP_Term ) {
	$back_url = $menu_url . '#projectsfile-cat-' . $category->slug;
	/* translators: %s: menu category name, such as Starters. */
	$back_label = sprintf( __( 'Back to %s', 'projectsfile-restaurant-ordering' ), $category->name );
} else {
	$back_url   = $menu_url;
	$back_label = __( 'Back to the menu', 'projectsfile-restaurant-ordering' );
}
?>
<div class="projectsfile-single alignwide">

	<?php if ( '' !== $back_url ) : ?>
		<a class="projectsfile-single__back" href="<?php echo esc_url( $back_url ); ?>">
			<span aria-hidden="true">&larr;</span> <?php echo esc_html( $back_label ); ?>
		</a>
	<?php endif; ?>

	<div class="projectsfile-single__grid<?php echo $photo > 0 ? '' : ' projectsfile-single__grid--no-media'; ?>">

		<?php if ( $photo > 0 ) : ?>
			<figure class="projectsfile-single__media">
				<?php
				echo wp_get_attachment_image(
					$photo,
					'large',
					false,
					array(
						'alt'           => $item->name(),
						'loading'       => 'eager',
						'fetchpriority' => 'high',
					)
				);
				?>
			</figure>
		<?php endif; ?>

		<div class="projectsfile-single__panel">
			<?php if ( ! empty( $dietary ) ) : ?>
				<div class="projectsfile-item__tags">
					<?php foreach ( $dietary as $tag ) : ?>
						<span class="projectsfile-tag"><?php echo esc_html( $tag ); ?></span>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<p class="projectsfile-single__price">
				<?php if ( $item->is_on_sale() ) : ?>
					<span class="projectsfile-item__was"><?php echo esc_html( $item->regular_price()->format() ); ?></span>
				<?php endif; ?>
				<span class="projectsfile-item__now"><?php echo esc_html( $item->price()->format() ); ?></span>
			</p>

			<?php if ( '' !== $lead ) : ?>
				<p class="projectsfile-single__lead"><?php echo esc_html( $lead ); ?></p>
			<?php endif; ?>

			<?php if ( $available ) : ?>
				<button type="button" class="projectsfile-button projectsfile-button--primary projectsfile-single__add" data-add="<?php echo esc_attr( (string) $item->id() ); ?>">
					<?php esc_html_e( 'Add to order', 'projectsfile-restaurant-ordering' ); ?>
				</button>

				<?php if ( $choices ) : ?>
					<p class="projectsfile-single__hint"><?php esc_html_e( 'You choose the options when you add it.', 'projectsfile-restaurant-ordering' ); ?></p>
				<?php endif; ?>
			<?php else : ?>
				<p class="projectsfile-single__soldout"><?php echo esc_html( $priced ? $item->unavailable_reason() : __( 'Not available to order yet', 'projectsfile-restaurant-ordering' ) ); ?></p>
			<?php endif; ?>

			<?php if ( $calories > 0 || $spice > 0 ) : ?>
				<dl class="projectsfile-single__facts">
					<?php if ( $calories > 0 ) : ?>
						<div>
							<dt><?php esc_html_e( 'Energy', 'projectsfile-restaurant-ordering' ); ?></dt>
							<dd>
								<?php
								/* translators: %s: number of kilocalories. */
								echo esc_html( sprintf( __( '%s kcal', 'projectsfile-restaurant-ordering' ), number_format_i18n( $calories ) ) );
								?>
							</dd>
						</div>
					<?php endif; ?>

					<?php if ( $spice > 0 ) : ?>
						<div>
							<dt><?php esc_html_e( 'Spice level', 'projectsfile-restaurant-ordering' ); ?></dt>
							<dd><?php echo esc_html( (string) ( $spices[ $spice ] ?? $spice ) ); ?></dd>
						</div>
					<?php endif; ?>
				</dl>
			<?php endif; ?>
		</div>
	</div>

	<div class="projectsfile-single__details">
		<?php if ( '' !== $about ) : ?>
			<section class="projectsfile-single__section">
				<h2><?php esc_html_e( 'About this dish', 'projectsfile-restaurant-ordering' ); ?></h2>
				<div class="projectsfile-single__content">
					<?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The post's own content, already through the_content. ?>
				</div>
			</section>
		<?php endif; ?>

		<?php if ( '' !== $item->ingredients() ) : ?>
			<section class="projectsfile-single__section">
				<h2><?php esc_html_e( 'Ingredients', 'projectsfile-restaurant-ordering' ); ?></h2>
				<p><?php echo nl2br( esc_html( $item->ingredients() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped before the line breaks are added. ?></p>
			</section>
		<?php endif; ?>

		<section class="projectsfile-single__section">
			<h2><?php esc_html_e( 'Allergens', 'projectsfile-restaurant-ordering' ); ?></h2>

			<?php if ( ! empty( $allergens ) ) : ?>
				<ul class="projectsfile-single__allergens">
					<?php foreach ( $allergens as $allergen ) : ?>
						<li><?php echo esc_html( $allergen ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p class="projectsfile-single__muted"><?php esc_html_e( 'No allergens are recorded for this dish. If you have an allergy, please ask us before you order.', 'projectsfile-restaurant-ordering' ); ?></p>
			<?php endif; ?>
		</section>
	</div>

	<?php Template::output( 'frontend/cart-drawer.php' ); ?>
</div>
