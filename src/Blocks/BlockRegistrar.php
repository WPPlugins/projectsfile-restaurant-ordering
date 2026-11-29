<?php
/**
 * Gutenberg blocks.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Blocks;

use ProjectsFile\Domain\Cart\Cart;
use ProjectsFile\Support\Template;

defined( 'ABSPATH' ) || exit;

/**
 * Registers ProjectsFile Restaurant Ordering blocks for the block editor.
 *
 * Every block is server-rendered through the same template the shortcode
 * uses. That is deliberate: a menu block that rendered its own markup in
 * JavaScript would drift from the shortcode within one release, and a theme
 * override would then only apply to half the site.
 *
 * Blocks are registered in PHP rather than from `block.json` files because
 * ProjectsFile Restaurant Ordering ships no build step — a plugin that requires `npm run build`
 * before it works is a plugin most restaurant owners cannot install.
 */
final class BlockRegistrar {

	/**
	 * Wire hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_blocks' ), 20 );
		add_filter( 'block_categories_all', array( $this, 'register_category' ), 10, 1 );
	}

	/**
	 * Add a ProjectsFile Restaurant Ordering category to the inserter.
	 *
	 * @param array<int, array<string, mixed>> $categories Existing categories.
	 * @return array<int, array<string, mixed>>
	 */
	public function register_category( array $categories ): array {
		array_unshift(
			$categories,
			array(
				'slug'  => 'projectsfile',
				'title' => __( 'ProjectsFile Restaurant Ordering', 'projectsfile-restaurant-ordering' ),
				'icon'  => null,
			)
		);

		return $categories;
	}

	/**
	 * Register the editor asset and every block.
	 *
	 * @return void
	 */
	public function register_blocks(): void {
		wp_register_script(
			'projectsfile-blocks',
			PROJECTSFILE_ASSETS_URL . 'admin/js/blocks.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-server-side-render' ),
			PROJECTSFILE_VERSION,
			true
		);

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'projectsfile-blocks', 'projectsfile-restaurant-ordering', PROJECTSFILE_PATH . 'languages' );
		}

		$modules = \ProjectsFile\Plugin::instance()->get( \ProjectsFile\Modules\ModuleRegistry::class );

		foreach ( $this->definitions() as $name => $definition ) {
			/*
			 * A block for a module that is not running would draw a form
			 * nothing answers — or, in the free edition, which has no such
			 * module or template, an empty box.
			 */
			if ( ! empty( $definition['module'] ) && ! $modules->is_booted( (string) $definition['module'] ) ) {
				continue;
			}

			register_block_type(
				'projectsfile/' . $name,
				array(
					'api_version'     => 3,
					'title'           => $definition['title'],
					'description'     => $definition['description'],
					'category'        => 'projectsfile',
					'icon'            => $definition['icon'],
					'editor_script'   => 'projectsfile-blocks',
					'attributes'      => $definition['attributes'],
					'render_callback' => $definition['render'],
					'supports'        => array(
						'html'   => false,
						'align'  => array( 'wide', 'full' ),
						'anchor' => true,
					),
				)
			);
		}
	}

	/**
	 * The block definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function definitions(): array {
		return array(
			'menu'         => array(
				'title'       => __( 'Food Menu', 'projectsfile-restaurant-ordering' ),
				'description' => __( 'Your orderable menu, with categories and an add-to-basket button.', 'projectsfile-restaurant-ordering' ),
				'icon'        => 'food',
				'attributes'  => array(
					'category' => array(
						'type'    => 'string',
						'default' => '',
					),
					'columns'  => array(
						'type'    => 'number',
						'default' => 3,
					),
					'layout'   => array(
						'type'    => 'string',
						'default' => 'grid',
					),
					'location' => array(
						'type'    => 'number',
						'default' => 0,
					),
				),
				'render'      => array( $this, 'render_menu' ),
			),
			'cart'         => array(
				'title'       => __( 'Basket', 'projectsfile-restaurant-ordering' ),
				'description' => __( 'The current basket, with totals.', 'projectsfile-restaurant-ordering' ),
				'icon'        => 'cart',
				'attributes'  => array(),
				'render'      => array( $this, 'render_cart' ),
			),
			'checkout'     => array(
				'title'       => __( 'Checkout', 'projectsfile-restaurant-ordering' ),
				'description' => __( 'The one-page checkout form.', 'projectsfile-restaurant-ordering' ),
				'icon'        => 'money-alt',
				'attributes'  => array(),
				'render'      => array( $this, 'render_checkout' ),
			),
			'hours'        => array(
				'title'       => __( 'Opening Hours', 'projectsfile-restaurant-ordering' ),
				'description' => __( 'When you are open, with today highlighted.', 'projectsfile-restaurant-ordering' ),
				'icon'        => 'clock',
				'attributes'  => array(
					'location' => array(
						'type'    => 'number',
						'default' => 0,
					),
					'service'  => array(
						'type'    => 'string',
						'default' => 'all',
					),
				),
				'render'      => array( $this, 'render_hours' ),
			),
			'reservations' => array(
				'title'       => __( 'Table Booking', 'projectsfile-restaurant-ordering' ),
				'description' => __( 'A booking form that only offers times you can actually seat.', 'projectsfile-restaurant-ordering' ),
				'icon'        => 'calendar-alt',
				'attributes'  => array(
					'location' => array(
						'type'    => 'number',
						'default' => 0,
					),
				),
				'render'      => array( $this, 'render_reservations' ),
				'module'      => 'reservations',
			),
			'tracking'     => array(
				'title'       => __( 'Order Tracking', 'projectsfile-restaurant-ordering' ),
				'description' => __( 'Lets a customer look up their order.', 'projectsfile-restaurant-ordering' ),
				'icon'        => 'location',
				'attributes'  => array(),
				'render'      => array( $this, 'render_tracking' ),
			),
		);
	}

	/**
	 * Render the menu block.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	public function render_menu( array $attributes ): string {
		$this->enqueue_frontend();

		return Template::render(
			'frontend/menu.php',
			array(
				'atts' => array(
					'category' => (string) ( $attributes['category'] ?? '' ),
					'columns'  => (string) ( $attributes['columns'] ?? 3 ),
					'layout'   => (string) ( $attributes['layout'] ?? 'grid' ),
					'location' => (string) ( $attributes['location'] ?? 0 ),
				),
			)
		);
	}

	/**
	 * Render the basket block.
	 *
	 * @return string
	 */
	public function render_cart(): string {
		$this->enqueue_frontend();

		return Template::render( 'frontend/cart.php', array( 'cart' => Cart::current() ) );
	}

	/**
	 * Render the checkout block.
	 *
	 * @return string
	 */
	public function render_checkout(): string {
		$this->enqueue_frontend();

		return Template::render( 'frontend/checkout.php', array( 'cart' => Cart::current() ) );
	}

	/**
	 * Render the hours block.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	public function render_hours( array $attributes ): string {
		wp_enqueue_style( 'projectsfile' );

		return Template::render(
			'frontend/hours.php',
			array(
				'atts' => array(
					'location' => (string) ( $attributes['location'] ?? 0 ),
					'service'  => (string) ( $attributes['service'] ?? 'all' ),
				),
			)
		);
	}

	/**
	 * Render the reservations block.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	public function render_reservations( array $attributes ): string {
		$this->enqueue_frontend();

		return Template::render( 'frontend/reservation-form.php', array( 'atts' => $attributes ) );
	}

	/**
	 * Render the tracking block.
	 *
	 * @return string
	 */
	public function render_tracking(): string {
		$this->enqueue_frontend();

		return Template::render( 'frontend/tracking-form.php' );
	}

	/**
	 * Load the ordering bundle for a block that needs it.
	 *
	 * Called at render time rather than on every page, so a site with one
	 * menu page does not ship the bundle site-wide.
	 *
	 * @return void
	 */
	private function enqueue_frontend(): void {
		\ProjectsFile\Plugin::instance()->get( \ProjectsFile\Frontend\FrontendServiceProvider::class )->enqueue_storefront();
	}
}
