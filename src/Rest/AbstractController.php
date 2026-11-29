<?php
/**
 * REST controller base class.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Rest;

use ProjectsFile\License\Features;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Shared behaviour for ProjectsFile Restaurant Ordering's REST controllers.
 *
 * Permission callbacks are the security boundary for the whole plugin, so
 * they live here in one reviewable place rather than being re-implemented,
 * slightly differently, on twenty routes.
 */
abstract class AbstractController {

	/**
	 * The route base below the namespace, e.g. `orders`.
	 *
	 * @return string
	 */
	abstract protected function rest_base(): string;

	/**
	 * Register this controller's routes.
	 *
	 * @return void
	 */
	abstract public function register_routes(): void;

	/**
	 * Register one route.
	 *
	 * @param string               $route Route below the base. Empty for the base itself.
	 * @param array<string, mixed> $args  `register_rest_route()` arguments.
	 * @return void
	 */
	protected function route( string $route, array $args ): void {
		$path = '/' . $this->rest_base() . ( '' !== $route ? '/' . ltrim( $route, '/' ) : '' );

		register_rest_route( RestServiceProvider::NAMESPACE, $path, $args );
	}

	/**
	 * Permission callback: anyone, including logged-out customers.
	 *
	 * Used only for genuinely public reads such as the menu.
	 *
	 * @return true
	 */
	public function allow_public(): bool {
		return true;
	}

	/**
	 * Permission callback factory for a capability.
	 *
	 * @param string $capability Capability to require.
	 * @return callable(): (true|WP_Error)
	 */
	protected function require_capability( string $capability ): callable {
		return static function () use ( $capability ): bool|WP_Error {
			if ( current_user_can( $capability ) || current_user_can( 'manage_options' ) ) {
				return true;
			}

			return new WP_Error(
				'projectsfile_forbidden',
				__( 'You do not have permission to do that.', 'projectsfile-restaurant-ordering' ),
				array( 'status' => is_user_logged_in() ? 403 : 401 )
			);
		};
	}

	/**
	 * Permission callback factory for a capability plus a licensed feature.
	 *
	 * A Pro endpoint must refuse an unlicensed request even when the caller
	 * is an administrator — hiding the menu item is not access control.
	 *
	 * @param string $capability Capability to require.
	 * @param string $feature    Feature key to require.
	 * @return callable(): (true|WP_Error)
	 */
	protected function require_pro( string $capability, string $feature ): callable {
		$capability_check = $this->require_capability( $capability );

		return static function () use ( $capability_check, $feature ): bool|WP_Error {
			$allowed = $capability_check();

			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}

			return Features::guard( $feature );
		};
	}

	/**
	 * A successful response.
	 *
	 * @param mixed $data   Payload.
	 * @param int   $status HTTP status.
	 * @return WP_REST_Response
	 */
	protected function ok( mixed $data, int $status = 200 ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => $data,
			),
			$status
		);
	}

	/**
	 * An error response.
	 *
	 * @param string $code    Machine code.
	 * @param string $message Human message.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	protected function fail( string $code, string $message, int $status = 400 ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Read an integer parameter.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @param string                                $key     Parameter name.
	 * @param int                                   $default Fallback.
	 * @return int
	 */
	protected function int_param( WP_REST_Request $request, string $key, int $default = 0 ): int {
		$value = $request->get_param( $key );

		return is_numeric( $value ) ? (int) $value : $default;
	}

	/**
	 * Read a sanitised string parameter.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @param string                                $key     Parameter name.
	 * @param string                                $default Fallback.
	 * @return string
	 */
	protected function string_param( WP_REST_Request $request, string $key, string $default = '' ): string {
		$value = $request->get_param( $key );

		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : $default;
	}
}
