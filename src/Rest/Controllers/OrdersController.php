<?php
/**
 * Order endpoints.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Rest\Controllers;

use ProjectsFile\Domain\Order\OrderRepository;
use ProjectsFile\Domain\Order\OrderStatus;
use ProjectsFile\Rest\AbstractController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Staff-facing order endpoints, plus the public tracking lookup.
 */
final class OrdersController extends AbstractController {

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Constructor.
	 *
	 * @param OrderRepository $orders Orders.
	 */
	public function __construct( OrderRepository $orders ) {
		$this->orders = $orders;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function rest_base(): string {
		return 'orders';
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
				'callback'            => array( $this, 'index' ),
				'permission_callback' => $this->require_capability( 'projectsfile_view_orders' ),
				'args'                => array(
					'status'   => array( 'type' => 'string' ),
					'search'   => array( 'type' => 'string' ),
					'page'     => array(
						'type'    => 'integer',
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 25,
					),
				),
			)
		);

		$this->route(
			'(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'show' ),
				'permission_callback' => $this->require_capability( 'projectsfile_view_orders' ),
			)
		);

		$this->route(
			'(?P<id>\d+)/status',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'transition' ),
				'permission_callback' => $this->require_capability( 'projectsfile_edit_orders' ),
				'args'                => array(
					'status' => array(
						'type'     => 'string',
						'required' => true,
					),
					'note'   => array( 'type' => 'string' ),
				),
			)
		);

		$this->route(
			'(?P<id>\d+)/notes',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'add_note' ),
				'permission_callback' => $this->require_capability( 'projectsfile_edit_orders' ),
				'args'                => array(
					'content' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		// The one public route: a customer following their own order.
		$this->route(
			'track/(?P<token>[A-Za-z0-9_-]{16,})',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'track' ),
				'permission_callback' => array( $this, 'allow_public' ),
			)
		);

		$this->route(
			'counts',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'counts' ),
				'permission_callback' => $this->require_capability( 'projectsfile_view_orders' ),
			)
		);
	}

	/**
	 * List orders.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$result = $this->orders->search(
			array(
				'status'   => $this->string_param( $request, 'status' ),
				'search'   => $this->string_param( $request, 'search' ),
				'page'     => max( 1, $this->int_param( $request, 'page', 1 ) ),
				'per_page' => min( 100, max( 1, $this->int_param( $request, 'per_page', 25 ) ) ),
			)
		);

		return $this->ok(
			array(
				'orders' => $result['orders'],
				'total'  => $result['total'],
			)
		);
	}

	/**
	 * One order.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$order = $this->orders->find_order( $this->int_param( $request, 'id' ) );

		if ( null === $order ) {
			return $this->fail( 'projectsfile_not_found', __( 'That order does not exist.', 'projectsfile-restaurant-ordering' ), 404 );
		}

		return $this->ok(
			array(
				'order'   => $order,
				'notes'   => $this->orders->notes_for( $order->id() ),
				'history' => $this->orders->history_for( $order->id() ),
			)
		);
	}

	/**
	 * Change an order's status.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function transition( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = $this->int_param( $request, 'id' );
		$status = $this->string_param( $request, 'status' );

		$result = $this->orders->transition(
			$id,
			$status,
			array(
				'note'    => $this->string_param( $request, 'note' ),
				'context' => 'rest',
			)
		);

		if ( is_wp_error( $result ) ) {
			return $this->fail( 'projectsfile_transition_failed', $result->get_error_message(), 409 );
		}

		return $this->ok( $this->orders->find_order( $id ) );
	}

	/**
	 * Add a note.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_note( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id      = $this->int_param( $request, 'id' );
		$content = sanitize_textarea_field( (string) $request->get_param( 'content' ) );

		if ( '' === trim( $content ) ) {
			return $this->fail( 'projectsfile_empty_note', __( 'A note cannot be empty.', 'projectsfile-restaurant-ordering' ) );
		}

		$note_id = $this->orders->add_note(
			$id,
			$content,
			'internal',
			(bool) $request->get_param( 'notify_customer' )
		);

		return $this->ok( array( 'id' => $note_id ), 201 );
	}

	/**
	 * Public order tracking.
	 *
	 * Returns only what the person holding the link already knows: where
	 * their food is. No address, no totals, no contact details — a tracking
	 * URL forwarded to a group chat must not leak the customer's data.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function track( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$order = $this->orders->find_by_token( (string) $request->get_param( 'token' ) );

		if ( null === $order ) {
			return $this->fail( 'projectsfile_not_found', __( 'We could not find that order.', 'projectsfile-restaurant-ordering' ), 404 );
		}

		$steps = array(
			OrderStatus::CONFIRMED,
			OrderStatus::PREPARING,
			OrderStatus::READY,
		);

		if ( 'delivery' === $order->service_type() ) {
			$steps[] = OrderStatus::OUT_FOR_DELIVERY;
		}

		$steps[] = OrderStatus::COMPLETED;

		$position = array_search( $order->status(), $steps, true );

		return $this->ok(
			array(
				'number'       => $order->number(),
				'status'       => $order->status(),
				'statusLabel'  => OrderStatus::customer_label( $order->status() ),
				'service'      => $order->service_type(),
				'serviceLabel' => $order->service_label(),
				'placedAt'     => $order->placed_at()?->format( DATE_ATOM ),
				'expectedAt'   => $order->scheduled_for()?->format( DATE_ATOM ),
				'isAsap'       => $order->is_asap(),
				'steps'        => array_map(
					static fn( string $step ): array => array(
						'key'   => $step,
						'label' => OrderStatus::customer_label( $step ),
					),
					$steps
				),
				'step'         => false === $position ? 0 : $position + 1,
				'isComplete'   => OrderStatus::COMPLETED === $order->status(),
				'isCancelled'  => in_array( $order->status(), array( OrderStatus::CANCELLED, OrderStatus::FAILED ), true ),
				'items'        => array_map(
					static fn( $item ): array => array(
						'quantity' => $item->quantity_label(),
						'name'     => $item->name(),
					),
					$order->items()
				),
			)
		);
	}

	/**
	 * Order counts per status.
	 *
	 * Powers the new-order alert poller, so it must stay very cheap.
	 *
	 * @return WP_REST_Response
	 */
	public function counts(): WP_REST_Response {
		return $this->ok( $this->orders->status_counts() );
	}
}
