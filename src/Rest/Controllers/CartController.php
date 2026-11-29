<?php
/**
 * Cart endpoints.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Rest\Controllers;

use ProjectsFile\Domain\Cart\Cart;
use ProjectsFile\Rest\AbstractController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * The basket API used by the ordering front end.
 *
 * Every route is public because customers order without accounts, but every
 * write is nonce-protected: the cart cookie alone must not let a third-party
 * page mutate someone's basket.
 */
final class CartController extends AbstractController {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function rest_base(): string {
		return 'cart';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$this->route(
			'',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'show' ),
				'permission_callback' => array( $this, 'allow_public' ),
			)
		);

		$this->route(
			'items',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'add' ),
				'permission_callback' => array( $this, 'verify_nonce' ),
				'args'                => array(
					'item_id'   => array(
						'type'     => 'integer',
						'required' => true,
					),
					'quantity'  => array(
						'type'    => 'number',
						'default' => 1,
					),
					'modifiers' => array(
						'type'    => 'array',
						'default' => array(),
					),
					'notes'     => array( 'type' => 'string' ),
				),
			)
		);

		$this->route(
			'items/(?P<signature>[a-f0-9]{32})',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'verify_nonce' ),
					'args'                => array(
						'quantity' => array(
							'type'     => 'number',
							'required' => true,
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'remove' ),
					'permission_callback' => array( $this, 'verify_nonce' ),
				),
			)
		);

		$this->route(
			'service',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'set_service' ),
				'permission_callback' => array( $this, 'verify_nonce' ),
				'args'                => array(
					'service_type' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		$this->route(
			'coupon',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'apply_coupon' ),
					'permission_callback' => array( $this, 'verify_nonce' ),
					'args'                => array(
						'code' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'remove_coupon' ),
					'permission_callback' => array( $this, 'verify_nonce' ),
				),
			)
		);

		$this->route(
			'points',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'set_points' ),
				'permission_callback' => array( $this, 'verify_nonce' ),
				'args'                => array(
					'points' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 0,
					),
				),
			)
		);

		$this->route(
			'clear',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'clear' ),
				'permission_callback' => array( $this, 'verify_nonce' ),
			)
		);
	}

	/**
	 * Require a valid REST nonce for any cart mutation.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return true|WP_Error
	 */
	public function verify_nonce( WP_REST_Request $request ): bool|WP_Error {
		$nonce = $request->get_header( 'X-WP-Nonce' );

		if ( is_string( $nonce ) && wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return true;
		}

		return $this->fail(
			'projectsfile_bad_nonce',
			__( 'Your session expired. Refresh the page and try again.', 'projectsfile-restaurant-ordering' ),
			403
		);
	}

	/**
	 * The current cart.
	 *
	 * @return WP_REST_Response
	 */
	public function show(): WP_REST_Response {
		return $this->ok( Cart::current() );
	}

	/**
	 * Add an item.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$cart = Cart::current();

		$result = $cart->add(
			$this->int_param( $request, 'item_id' ),
			(float) $request->get_param( 'quantity' ),
			(array) $request->get_param( 'modifiers' ),
			sanitize_textarea_field( (string) $request->get_param( 'notes' ) )
		);

		if ( is_wp_error( $result ) ) {
			return $this->fail( $result->get_error_code(), $result->get_error_message(), 400 );
		}

		return $this->ok( $cart );
	}

	/**
	 * Change a line's quantity.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$cart = Cart::current();

		$result = $cart->update_quantity(
			(string) $request->get_param( 'signature' ),
			(float) $request->get_param( 'quantity' )
		);

		if ( is_wp_error( $result ) ) {
			return $this->fail( $result->get_error_code(), $result->get_error_message(), 400 );
		}

		return $this->ok( $cart );
	}

	/**
	 * Remove a line.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response
	 */
	public function remove( WP_REST_Request $request ): WP_REST_Response {
		$cart = Cart::current();

		$cart->remove( (string) $request->get_param( 'signature' ) );

		return $this->ok( $cart );
	}

	/**
	 * Switch between delivery, pickup and dine in.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_service( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$cart = Cart::current();

		$result = $cart->set_service_type( $this->string_param( $request, 'service_type' ) );

		if ( is_wp_error( $result ) ) {
			return $this->fail( $result->get_error_code(), $result->get_error_message(), 400 );
		}

		return $this->ok( $cart );
	}

	/**
	 * Apply a coupon.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function apply_coupon( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$cart = Cart::current();

		$result = $cart->apply_coupon( $this->string_param( $request, 'code' ) );

		if ( is_wp_error( $result ) ) {
			return $this->fail( $result->get_error_code(), $result->get_error_message(), 400 );
		}

		return $this->ok( $cart );
	}

	/**
	 * Remove a coupon.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response
	 */
	public function remove_coupon( WP_REST_Request $request ): WP_REST_Response {
		$cart = Cart::current();

		$cart->remove_coupon( $this->string_param( $request, 'code' ) );

		return $this->ok( $cart );
	}

	/**
	 * Spend loyalty points on the basket.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_points( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! is_user_logged_in() ) {
			return $this->fail( 'projectsfile_points_login', __( 'Sign in to use your points.', 'projectsfile-restaurant-ordering' ), 401 );
		}

		$cart = Cart::current();

		$cart->set_points( max( 0, (int) $request->get_param( 'points' ) ) );

		return $this->ok( $cart );
	}

	/**
	 * Empty the basket.
	 *
	 * @return WP_REST_Response
	 */
	public function clear(): WP_REST_Response {
		$cart = Cart::current();

		$cart->clear();

		return $this->ok( $cart );
	}
}
