<?php
/**
 * REST API bootstrap.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Rest;

use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Plugin;
use ProjectsFile\Rest\Controllers\CartController;
use ProjectsFile\Rest\Controllers\CheckoutController;
use ProjectsFile\Rest\Controllers\KitchenController;
use ProjectsFile\Rest\Controllers\MenuController;
use ProjectsFile\Rest\Controllers\OrdersController;
use ProjectsFile\Rest\Controllers\ResourceController;
use ProjectsFile\Rest\Controllers\StripeController;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the ProjectsFile Restaurant Ordering REST namespace.
 *
 * Everything the front end and the kitchen display do goes through here, so
 * the same endpoints serve a browser, a tablet on the pass, and any external
 * integration a customer builds — one surface to secure, document and keep
 * backward compatible.
 */
final class RestServiceProvider {

	/**
	 * API namespace.
	 */
	public const NAMESPACE = 'projectsfile/v1';

	/**
	 * Wire hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'no_cache' ), 10, 3 );
	}

	/**
	 * Register every controller's routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$settings = Plugin::instance()->get( Settings::class );

		if ( ! $settings->bool( 'advanced.rest_api_enabled', true ) ) {
			return;
		}

		$controllers = array(
			MenuController::class,
			CartController::class,
			CheckoutController::class,
			OrdersController::class,
			KitchenController::class,
			ResourceController::class,
			StripeController::class,
		);

		/**
		 * Filter the REST controllers ProjectsFile Restaurant Ordering registers.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, class-string> $controllers Controller class names.
		 */
		$controllers = (array) apply_filters( 'projectsfile_rest_controllers', $controllers );

		foreach ( $controllers as $class_name ) {
			if ( ! class_exists( $class_name ) ) {
				continue;
			}

			$controller = Plugin::instance()->get( $class_name );

			if ( $controller instanceof AbstractController ) {
				$controller->register_routes();
			}
		}
	}

	/**
	 * Keep every ProjectsFile Restaurant Ordering response out of page and proxy caches.
	 *
	 * Cart, checkout and order responses belong to one visitor. A host cache
	 * that stores them serves one customer's basket to the next.
	 *
	 * @param mixed            $response Response.
	 * @param mixed            $server   Server.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function no_cache( $response, $server, $request ) {
		if ( $response instanceof \WP_REST_Response && $request instanceof \WP_REST_Request
			&& str_starts_with( $request->get_route(), '/projectsfile/' ) ) {
			$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate, max-age=0, private' );
			$response->header( 'Vary', 'Cookie' );
			$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		}

		return $response;
	}
}
