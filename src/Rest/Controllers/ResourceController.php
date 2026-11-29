<?php
/**
 * Generic CRUD endpoints.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Rest\Controllers;

use ProjectsFile\Admin\Crud\ResourceRegistry;
use ProjectsFile\Rest\AbstractController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * One controller serving every editable resource.
 *
 * Routes are `/resources/{key}` and `/resources/{key}/{id}`. The resource
 * declaration carries its own capability, so authorisation is checked per
 * resource on every request rather than once at route registration — a
 * distinction that matters when one endpoint serves eleven resources with
 * different permissions.
 */
final class ResourceController extends AbstractController {

	/**
	 * Registry.
	 *
	 * @var ResourceRegistry
	 */
	private ResourceRegistry $registry;

	/**
	 * Constructor.
	 *
	 * @param ResourceRegistry $registry Registry.
	 */
	public function __construct( ResourceRegistry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function rest_base(): string {
		return 'resources';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$this->route(
			'(?P<resource>[a-z0-9-]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'authorise' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'authorise' ),
				),
			)
		);

		$this->route(
			'(?P<resource>[a-z0-9-]+)/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'authorise' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'destroy' ),
					'permission_callback' => array( $this, 'authorise' ),
				),
			)
		);

		// Options for a `select_id` field, so a form can offer real choices
		// rather than asking somebody to type a numeric ID.
		$this->route(
			'(?P<resource>[a-z0-9_-]+)/options',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'options' ),
				'permission_callback' => array( $this, 'authorise' ),
			)
		);
	}

	/**
	 * Check the capability the requested resource declares.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return true|WP_Error
	 */
	public function authorise( WP_REST_Request $request ): bool|WP_Error {
		// 1. Nonce, on every request and checked on its own, so no other
		// condition can short-circuit it. The admin screens always send it.
		$nonce = $request->get_header( 'X-WP-Nonce' );

		if ( ! is_string( $nonce ) || false === wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return $this->fail( 'projectsfile_bad_nonce', __( 'Your session expired. Refresh and try again.', 'projectsfile-restaurant-ordering' ), 403 );
		}

		// 2. The resource must exist.
		$key = (string) $request->get_param( 'resource' );

		// The driver user picker is not a resource; it needs the drivers capability.
		$resource = $this->registry->get( 'drivers_users' === $key ? 'drivers' : $key );

		if ( null === $resource ) {
			return $this->fail( 'projectsfile_unknown_resource', __( 'Unknown resource.', 'projectsfile-restaurant-ordering' ), 404 );
		}

		// 3. Capability: the nonce proves origin, this proves permission.
		if ( ! $resource->can_edit() ) {
			return $this->fail(
				'projectsfile_forbidden',
				__( 'You do not have permission to change this.', 'projectsfile-restaurant-ordering' ),
				is_user_logged_in() ? 403 : 401
			);
		}

		return true;
	}

	/**
	 * List rows.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$resource = $this->registry->get( (string) $request->get_param( 'resource' ) );

		$filters = array();

		foreach ( (array) $request->get_query_params() as $key => $value ) {
			if ( 'resource' !== $key && is_scalar( $value ) ) {
				$filters[ $key ] = $value;
			}
		}

		return $this->ok(
			array(
				'schema' => $resource,
				'rows'   => $resource?->all( $filters ) ?? array(),
			)
		);
	}

	/**
	 * Create a row.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$resource = $this->registry->get( (string) $request->get_param( 'resource' ) );

		if ( null === $resource ) {
			return $this->fail( 'projectsfile_unknown_resource', __( 'Unknown resource.', 'projectsfile-restaurant-ordering' ), 404 );
		}

		$result = $resource->save( (array) $request->get_json_params() );

		return is_wp_error( $result ) ? $result : $this->ok( $result, 201 );
	}

	/**
	 * Update a row.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$resource = $this->registry->get( (string) $request->get_param( 'resource' ) );

		if ( null === $resource ) {
			return $this->fail( 'projectsfile_unknown_resource', __( 'Unknown resource.', 'projectsfile-restaurant-ordering' ), 404 );
		}

		$result = $resource->save( (array) $request->get_json_params(), $this->int_param( $request, 'id' ) );

		return is_wp_error( $result ) ? $result : $this->ok( $result );
	}

	/**
	 * Delete a row.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function destroy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$resource = $this->registry->get( (string) $request->get_param( 'resource' ) );

		if ( null === $resource ) {
			return $this->fail( 'projectsfile_unknown_resource', __( 'Unknown resource.', 'projectsfile-restaurant-ordering' ), 404 );
		}

		if ( ! $resource->delete( $this->int_param( $request, 'id' ) ) ) {
			return $this->fail( 'projectsfile_delete_failed', __( 'That record could not be deleted.', 'projectsfile-restaurant-ordering' ), 409 );
		}

		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * Choices for a relationship field.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response
	 */
	public function options( WP_REST_Request $request ): WP_REST_Response {
		$key = (string) $request->get_param( 'resource' );

		// WordPress users eligible to be drivers are not a CRUD resource, so
		// they get their own branch rather than a fake one.
		if ( 'drivers_users' === $key ) {
			$users = get_users(
				array(
					'role__in' => array( 'projectsfile_driver', 'projectsfile_manager', 'administrator' ),
					'fields'   => array( 'ID', 'display_name' ),
					'number'   => 200,
				)
			);

			return $this->ok(
				array_map(
					static fn( $user ): array => array(
						'value' => (int) $user->ID,
						'label' => $user->display_name,
					),
					$users
				)
			);
		}

		$resource = $this->registry->get( $key );

		if ( null === $resource ) {
			return $this->ok( array() );
		}

		$options = array();

		foreach ( $resource->all() as $row ) {
			$options[] = array(
				'value' => (int) $row['id'],
				'label' => (string) ( $row['name'] ?? '#' . $row['id'] ),
			);
		}

		return $this->ok( $options );
	}
}
