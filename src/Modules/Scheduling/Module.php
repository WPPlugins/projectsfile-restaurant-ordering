<?php
/**
 * Scheduling module.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Modules\Scheduling;

use ProjectsFile\Modules\AbstractModule;
use ProjectsFile\Rest\RestServiceProvider;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Opening hours, time slots and the "are we open?" question.
 */
final class Module extends AbstractModule {

	/**
	 * Slot service.
	 *
	 * @var SlotService
	 */
	private SlotService $slots;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->slots = new SlotService();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'scheduling';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function name(): string {
		return __( 'Opening hours & time slots', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'When you are open, how far ahead customers can order, and how many orders each slot can take.', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function feature(): string {
		return 'time_slots';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function is_optional(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * The slot service, for other modules.
	 *
	 * @return SlotService
	 */
	public function slots(): SlotService {
		return $this->slots;
	}

	/**
	 * Register the scheduling endpoints.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			RestServiceProvider::NAMESPACE,
			'/schedule/slots',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_slots' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'service_type' => array(
						'type'     => 'string',
						'required' => true,
					),
					'date'         => array( 'type' => 'string' ),
					'location_id'  => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);

		register_rest_route(
			RestServiceProvider::NAMESPACE,
			'/schedule/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_status' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'service_type' => array(
						'type'    => 'string',
						'default' => 'delivery',
					),
					'location_id'  => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * Available dates and slots.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response
	 */
	public function get_slots( WP_REST_Request $request ): WP_REST_Response {
		$service  = sanitize_key( (string) $request->get_param( 'service_type' ) );
		$location = (int) $request->get_param( 'location_id' );
		$date     = sanitize_text_field( (string) $request->get_param( 'date' ) );

		$dates = $this->slots->available_dates( $service, $location );

		if ( '' === $date ) {
			$date = $dates[0]['date'] ?? '';
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => array(
					'dates'    => $dates,
					'date'     => $date,
					'slots'    => '' === $date ? array() : $this->slots->slots_for_date( $service, $date, $location ),
					'asap'     => $this->slots->asap_time( $service, $location )?->format( DATE_ATOM ),
					'isOpen'   => $this->slots->is_open_now( $service, $location ),
					'prepTime' => $this->slots->prep_minutes( $service, $location ),
				),
			)
		);
	}

	/**
	 * Whether the restaurant is currently taking orders.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response
	 */
	public function get_status( WP_REST_Request $request ): WP_REST_Response {
		$service  = sanitize_key( (string) $request->get_param( 'service_type' ) );
		$location = (int) $request->get_param( 'location_id' );

		$is_open = $this->slots->is_open_now( $service, $location );
		$dates   = $this->slots->available_dates( $service, $location, 7 );

		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => array(
					'isOpen'          => $is_open,
					'acceptsPreorder' => ! empty( $dates ),
					'nextAvailable'   => $dates[0] ?? null,
					'message'         => $this->status_message( $is_open, ! empty( $dates ) ),
				),
			)
		);
	}

	/**
	 * A message explaining the current state to a customer.
	 *
	 * @param bool $is_open      Whether the branch is open now.
	 * @param bool $has_preorder Whether future slots exist.
	 * @return string
	 */
	private function status_message( bool $is_open, bool $has_preorder ): string {
		if ( $is_open ) {
			return __( 'We are open and taking orders.', 'projectsfile-restaurant-ordering' );
		}

		return $has_preorder
			? __( 'We are closed right now, but you can order ahead for a later time.', 'projectsfile-restaurant-ordering' )
			: __( 'We are closed and not taking orders at the moment.', 'projectsfile-restaurant-ordering' );
	}
}
