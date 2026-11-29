<?php
/**
 * The ordering menu.
 *
 * Copy to `yourtheme/projectsfile/frontend/menu.php` to customise.
 *
 * The item grid is rendered client-side from the REST API so the menu can be
 * cached as static HTML by a page cache while still showing live sold-out
 * state. The server-rendered fallback below keeps the page meaningful for
 * search engines and for anyone with JavaScript disabled.
 *
 * @package ProjectsFile
 *
 * @var array<string, string> $atts Shortcode attributes.
 */

use ProjectsFile\Domain\Menu\MenuItem;
use ProjectsFile\Domain\Menu\PostTypes;
use ProjectsFile\Support\Template;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.

$atts = isset( $atts ) && is_array( $atts ) ? $atts : array();

$query = array_filter(
	array(
		'category'    => $atts['category'] ?? '',
		'location_id' => $atts['location'] ?? '',
	)
);

$columns = (int) ( $atts['columns'] ?? 0 );
?>

<div class="projectsfile-menu alignwide"<?php echo $columns > 0 ? ' style="--projectsfile-columns:' . esc_attr( (string) $columns ) . '"' : ''; ?>>

	<div
		data-projectsfile-menu
		data-query="<?php echo esc_attr( http_build_query( $query ) ); ?>"
	>
		<?php
		/*
		 * No-JS fallback. Rendered from the same data the API returns, so the
		 * page is never blank — it simply cannot add to a basket without
		 * JavaScript, which is the honest limit of a cart.
		 */
		$fallback = new WP_Query(
			array(
				'post_type'      => PostTypes::ITEM,
				'post_status'    => 'publish',
				'posts_per_page' => 60,
				'orderby'        => 'menu_order',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);

		if ( $fallback->have_posts() ) :
			?>
			<noscript>
				<div class="projectsfile-items">
					<?php
					while ( $fallback->have_posts() ) :
						$fallback->the_post();

						$item = new MenuItem( get_post() );
						?>
						<article class="projectsfile-item">
							<?php if ( $item->image() ) : ?>
								<div class="projectsfile-item__media">
									<img src="<?php echo esc_url( $item->image() ); ?>" alt="" loading="lazy">
								</div>
							<?php endif; ?>

							<div class="projectsfile-item__body">
								<h3 class="projectsfile-item__name">
									<a class="projectsfile-item__link" href="<?php echo esc_url( $item->url() ); ?>"><?php echo esc_html( $item->name() ); ?></a>
								</h3>
								<p class="projectsfile-item__description"><?php echo esc_html( $item->description() ); ?></p>
								<div class="projectsfile-item__footer">
									<span class="projectsfile-item__price"><?php echo esc_html( $item->price()->format() ); ?></span>
								</div>
							</div>
						</article>
						<?php
					endwhile;
					?>
				</div>
			</noscript>
			<?php
		endif;

		wp_reset_postdata();
		?>

		<div class="projectsfile-menu__loading" role="status">
			<span class="projectsfile-sr-only"><?php esc_html_e( 'Loading the menu…', 'projectsfile-restaurant-ordering' ); ?></span>
			<div class="projectsfile-skeleton" aria-hidden="true">
				<?php for ( $i = 0; $i < 6; $i++ ) : ?>
					<div class="projectsfile-skeleton__card"><span></span><span></span><span></span></div>
				<?php endfor; ?>
			</div>
		</div>
	</div>

	<?php
	if ( 'inline' !== ( $atts['cart'] ?? '' ) ) {
		Template::output( 'frontend/cart-drawer.php' );
	}
	?>
</div>
