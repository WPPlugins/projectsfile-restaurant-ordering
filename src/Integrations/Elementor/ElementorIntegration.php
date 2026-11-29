<?php
/**
 * Elementor widgets.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Integrations\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * Registers ProjectsFile Restaurant Ordering widgets with Elementor.
 *
 * Elementor is how a large share of restaurant sites are actually built, and
 * a plugin that only offers shortcodes gets passed over for one that appears
 * in the widget panel.
 *
 * The widget classes are declared inside a callback rather than at file
 * scope: `\Elementor\Widget_Base` does not exist until Elementor loads, and
 * extending a missing class is a fatal error on every site that does not run
 * it.
 */
final class ElementorIntegration {

	/**
	 * Wire hooks, if Elementor is present.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( ! did_action( 'elementor/loaded' ) ) {
			return;
		}

		add_action( 'elementor/widgets/register', array( $this, 'register_widgets' ) );
		add_action( 'elementor/elements/categories_registered', array( $this, 'register_category' ) );
	}

	/**
	 * Add a ProjectsFile Restaurant Ordering panel category.
	 *
	 * @param object $manager Elementor elements manager.
	 * @return void
	 */
	public function register_category( $manager ): void {
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'add_category' ) ) {
			return;
		}

		$manager->add_category(
			'projectsfile',
			array(
				'title' => __( 'ProjectsFile Restaurant Ordering', 'projectsfile-restaurant-ordering' ),
				'icon'  => 'eicon-food',
			)
		);
	}

	/**
	 * Register each widget.
	 *
	 * @param object $widgets Elementor widgets manager.
	 * @return void
	 */
	public function register_widgets( $widgets ): void {
		if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
			return;
		}

		require_once __DIR__ . '/widgets.php';

		foreach ( projectsfile_elementor_widgets() as $widget ) {
			$widgets->register( $widget );
		}
	}

	/**
	 * The widget definitions, shared with the loader.
	 *
	 * Kept as data so the shortcode, the block and the widget all describe
	 * the same features in the same words.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		return array(
			'projectsfile_menu'         => array(
				'title'     => __( 'Food Menu', 'projectsfile-restaurant-ordering' ),
				'icon'      => 'eicon-post-list',
				'shortcode' => 'projectsfile_menu',
				'controls'  => array(
					'category' => array(
						'label' => __( 'Category slug', 'projectsfile-restaurant-ordering' ),
						'type'  => 'text',
					),
					'columns'  => array(
						'label'   => __( 'Columns', 'projectsfile-restaurant-ordering' ),
						'type'    => 'select',
						'options' => array(
							'1' => '1',
							'2' => '2',
							'3' => '3',
							'4' => '4',
						),
						'default' => '3',
					),
				),
			),
			'projectsfile_cart'         => array(
				'title'     => __( 'Basket', 'projectsfile-restaurant-ordering' ),
				'icon'      => 'eicon-cart',
				'shortcode' => 'projectsfile_cart',
				'controls'  => array(),
			),
			'projectsfile_checkout'     => array(
				'title'     => __( 'Checkout', 'projectsfile-restaurant-ordering' ),
				'icon'      => 'eicon-form-horizontal',
				'shortcode' => 'projectsfile_checkout',
				'controls'  => array(),
			),
			'projectsfile_hours'        => array(
				'title'     => __( 'Opening Hours', 'projectsfile-restaurant-ordering' ),
				'icon'      => 'eicon-clock-o',
				'shortcode' => 'projectsfile_hours',
				'controls'  => array(
					'service' => array(
						'label'   => __( 'Service', 'projectsfile-restaurant-ordering' ),
						'type'    => 'select',
						'options' => array(
							'all'      => __( 'All services', 'projectsfile-restaurant-ordering' ),
							'delivery' => __( 'Delivery', 'projectsfile-restaurant-ordering' ),
							'pickup'   => __( 'Collection', 'projectsfile-restaurant-ordering' ),
						),
						'default' => 'all',
					),
				),
			),
			'projectsfile_tracking'     => array(
				'title'     => __( 'Order Tracking', 'projectsfile-restaurant-ordering' ),
				'icon'      => 'eicon-map-pin',
				'shortcode' => 'projectsfile_order_tracking',
				'controls'  => array(),
			),
			'projectsfile_reservations' => array(
				'title'     => __( 'Table Booking', 'projectsfile-restaurant-ordering' ),
				'icon'      => 'eicon-calendar',
				'shortcode' => 'projectsfile_reservations',
				'controls'  => array(),
				// Its shortcode exists only while Reservations runs; otherwise
				// the widget would print "[projectsfile_reservations]" on the page.
				'module'    => 'reservations',
			),
		);
	}
}
