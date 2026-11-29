<?php
/**
 * Checkout endpoint.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Rest\Controllers;

use ProjectsFile\Database\Schema;
use ProjectsFile\Domain\Cart\Cart;
use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Domain\Order\OrderRepository;
use ProjectsFile\Domain\Order\OrderStatus;
use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Modules\ModuleRegistry;
use ProjectsFile\Modules\Scheduling\Module as SchedulingModule;
use ProjectsFile\Payments\GatewayRegistry;
use ProjectsFile\Payments\PaymentResult;
use ProjectsFile\Plugin;
use ProjectsFile\Rest\AbstractController;
use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Logger;
use ProjectsFile\Support\Str;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

/**
 * Turns a basket into an order.
 *
 * The single most consequential request in the plugin, and the one most
 * likely to be replayed, double-submitted or tampered with. Three rules
 * govern it:
 *
 * 1. **Nothing about price comes from the request.** Totals are recomputed
 *    from the server-side cart at the moment of submission, so a customer
 *    editing the payload cannot buy a £40 order for £4.
 * 2. **Validate before writing.** Availability, minimums and the requested
 *    time are all re-checked here — the basket may have been sitting open
 *    while the kitchen sold out of something.
 * 3. **The order exists before the payment is attempted.** A charge with no
 *    order attached is unreconcilable; an unpaid order is merely pending.
 */
final class CheckoutController extends AbstractController {

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Gateways.
	 *
	 * @var GatewayRegistry
	 */
	private GatewayRegistry $gateways;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param OrderRepository $orders   Orders.
	 * @param GatewayRegistry $gateways Gateways.
	 * @param Settings        $settings Settings.
	 * @param Logger          $logger   Logger.
	 */
	public function __construct(
		OrderRepository $orders,
		GatewayRegistry $gateways,
		Settings $settings,
		Logger $logger
	) {
		$this->orders   = $orders;
		$this->gateways = $gateways;
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function rest_base(): string {
		return 'checkout';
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
				'methods'             => 'POST',
				'callback'            => array( $this, 'submit' ),
				'permission_callback' => array( $this, 'verify_nonce' ),
				'args'                => array(
					'customer_name'  => array(
						'type'     => 'string',
						'required' => true,
					),
					'customer_email' => array(
						'type'     => 'string',
						'required' => true,
					),
					'customer_phone' => array( 'type' => 'string' ),
					'payment_method' => array(
						'type'     => 'string',
						'required' => true,
					),
					'scheduled_for'  => array( 'type' => 'string' ),
					'customer_note'  => array( 'type' => 'string' ),
					'address'        => array( 'type' => 'object' ),
				),
			)
		);
	}

	/**
	 * Require a valid REST nonce.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return true|WP_Error
	 */
	public function verify_nonce( WP_REST_Request $request ): bool|WP_Error {
		$nonce = $request->get_header( 'X-WP-Nonce' );

		return is_string( $nonce ) && wp_verify_nonce( $nonce, 'wp_rest' )
			? true
			: $this->fail(
				'projectsfile_bad_nonce',
				__( 'Your session expired. Refresh the page and try again.', 'projectsfile-restaurant-ordering' ),
				403
			);
	}

	/**
	 * Place the order.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function submit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$cart = Cart::current();

		if ( $cart->is_empty() ) {
			return $this->fail( 'projectsfile_empty_cart', __( 'Your basket is empty.', 'projectsfile-restaurant-ordering' ), 409 );
		}

		$minimum = $cart->meets_minimum();

		if ( is_wp_error( $minimum ) ) {
			return $this->fail( 'projectsfile_below_minimum', $minimum->get_error_message(), 409 );
		}

		$email = sanitize_email( (string) $request->get_param( 'customer_email' ) );

		if ( ! is_email( $email ) ) {
			return $this->fail( 'projectsfile_bad_email', __( 'Please give a valid email address.', 'projectsfile-restaurant-ordering' ) );
		}

		$name  = sanitize_text_field( (string) $request->get_param( 'customer_name' ) );
		$phone = sanitize_text_field( (string) $request->get_param( 'customer_phone' ) );

		if ( '' === trim( $name ) ) {
			return $this->fail( 'projectsfile_bad_name', __( 'Please give a name for the order.', 'projectsfile-restaurant-ordering' ) );
		}

		if ( $this->settings->bool( 'services.require_phone', true ) && '' === trim( $phone ) ) {
			return $this->fail( 'projectsfile_phone_required', __( 'Please give a phone number.', 'projectsfile-restaurant-ordering' ) );
		}

		$service = $cart->service_type();

		// Re-checked here: the basket may have picked this order type before
		// the restaurant switched it off. A table's QR code is its own
		// permission for dine-in.
		$table_dine_in = 'dine_in' === $service && $cart->table_id() > 0;

		if ( $cart->table_id() > 0 ) {
			global $wpdb;

			// QR ordering may have been switched off for this table since it
			// was scanned.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$orderable = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT is_orderable FROM %i WHERE id = %d', Schema::table( 'tables' ), $cart->table_id() )
			);

			if ( 1 !== $orderable ) {
				$cart->set_table( 0 );

				return $this->fail( 'projectsfile_table_closed', __( 'Ordering from this table is not available right now. Please ask a member of staff.', 'projectsfile-restaurant-ordering' ), 409 );
			}
		}

		if ( ! $table_dine_in && ! $this->settings->service_enabled( $service ) ) {
			return $this->fail( 'projectsfile_service_unavailable', __( 'That order type is not available. Please choose another.', 'projectsfile-restaurant-ordering' ), 409 );
		}

		// An item can sell out while a basket sits open on somebody's phone.
		$unavailable = array_filter(
			$cart->contents(),
			static fn( array $line ): bool => empty( $line['available'] )
		);

		if ( ! empty( $unavailable ) ) {
			return $this->fail(
				'projectsfile_items_unavailable',
				sprintf(
					/* translators: %s: comma-separated item names. */
					__( 'Sorry, these are no longer available: %s. Please remove them and try again.', 'projectsfile-restaurant-ordering' ),
					implode( ', ', array_column( $unavailable, 'name' ) )
				),
				409
			);
		}

		$address = $this->sanitize_address( (array) $request->get_param( 'address' ) );

		if ( 'delivery' === $service && '' === trim( (string) $address['line1'] ) ) {
			return $this->fail( 'projectsfile_address_required', __( 'Please give a delivery address.', 'projectsfile-restaurant-ordering' ) );
		}

		$schedule = $this->resolve_schedule( (string) $request->get_param( 'scheduled_for' ), $service, $cart->location_id() );

		if ( is_wp_error( $schedule ) ) {
			return $this->fail( $schedule->get_error_code(), $schedule->get_error_message(), 409 );
		}

		$gateway = $this->gateways->get( sanitize_key( (string) $request->get_param( 'payment_method' ) ) );

		if ( null === $gateway || ! $gateway->is_enabled() ) {
			return $this->fail( 'projectsfile_bad_gateway', __( 'Choose a payment method.', 'projectsfile-restaurant-ordering' ) );
		}

		/**
		 * Last check before the order is written, once the email is known.
		 * Coupons use it to enforce per-customer limits for guests and to
		 * claim the total-uses cap atomically.
		 *
		 * @param true|WP_Error $valid Verdict.
		 * @param Cart          $cart  The cart.
		 * @param string        $email Customer email.
		 */
		$checked = apply_filters( 'projectsfile_checkout_validate', true, $cart, $email );

		if ( is_wp_error( $checked ) ) {
			return $this->fail( $checked->get_error_code(), $checked->get_error_message(), 409 );
		}

		// Totals are computed here, from the server-side cart, and never read
		// from the request.
		$totals   = $cart->totals();
		$customer = $this->upsert_customer( $name, $email, $phone );

		$order = $this->orders->create(
			array(
				'status'            => OrderStatus::PENDING,
				'service_type'      => $service,
				'source'            => $cart->table_id() > 0 ? 'qr' : 'web',
				'location_id'       => $cart->location_id(),
				'table_id'          => $cart->table_id(),
				'customer_id'       => $customer,
				'user_id'           => get_current_user_id(),
				'customer_name'     => $name,
				'customer_email'    => $email,
				'customer_phone'    => $phone,
				'currency'          => $totals['total']->currency(),
				'subtotal'          => $totals['subtotal']->minor(),
				'discount_total'    => $totals['discount']->minor(),
				'delivery_total'    => $totals['delivery']->minor(),
				'service_fee_total' => $totals['service_fee']->minor(),
				'tax_total'         => $totals['tax']->minor(),
				'total'             => $totals['total']->minor(),
				'payment_method'    => $gateway->id(),
				'payment_status'    => 'unpaid',
				'coupon_codes'      => $cart->coupons(),
				'is_asap'           => $schedule['is_asap'] ? 1 : 0,
				'scheduled_for'     => $schedule['scheduled_for'],
				'service_day'       => Dates::service_day(),
				'customer_note'     => sanitize_textarea_field( (string) $request->get_param( 'customer_note' ) ),
				'address_json'      => 'delivery' === $service ? $address : array(),
				'meta'              => array(
					'wants_cutlery'   => (bool) $request->get_param( 'wants_cutlery' ),
					'points_redeemed' => (int) apply_filters( 'projectsfile_cart_points_used', 0, $cart ),
					'user_agent'    => substr( (string) $request->get_header( 'user_agent' ), 0, 255 ),
				),
			),
			$this->build_items( $cart )
		);

		if ( null === $order ) {
			$this->logger->error( 'Checkout failed: the order could not be written.' );

			return $this->fail(
				'projectsfile_order_failed',
				__( 'We could not save your order. Please try again.', 'projectsfile-restaurant-ordering' ),
				500
			);
		}

		$payment = $this->gateways->process(
			$order,
			$gateway->id(),
			array(
				'payment_intent_id' => sanitize_text_field( (string) $request->get_param( 'payment_intent_id' ) ),
			)
		);

		if ( $payment->is_failure() ) {
			// The order is kept, marked failed. A customer who retries with a
			// different card should not have to rebuild their basket, and the
			// restaurant can see that an attempt happened at all.
			$this->orders->transition(
				$order->id(),
				OrderStatus::FAILED,
				array(
					'note'    => $payment->message(),
					'context' => 'checkout',
					'force'   => true,
				)
			);

			return $this->fail( 'projectsfile_payment_failed', $payment->message(), 402 );
		}

		$fresh = $this->orders->find_order( $order->id() );
		$order = $fresh ?? $order;

		// A deferred method (cash, bank transfer) still puts the order in the
		// queue — the restaurant is expecting to be paid on handover.
		if ( $gateway->is_deferred() || $payment->is_success() ) {
			$this->orders->transition(
				$order->id(),
				OrderStatus::PENDING === $order->status() && $this->settings->bool( 'services.auto_accept_orders', false )
					? OrderStatus::CONFIRMED
					: OrderStatus::PENDING,
				array( 'context' => 'checkout' )
			);
		}

		// A hosted payment page may be abandoned; keep the basket until the
		// payment comes back (the Stripe return route clears it).
		if ( ! ( $payment->is_pending() && '' !== $payment->redirect_url() ) ) {
			$this->mark_cart_converted( $cart, $order->id() );

			$cart->clear();
		}

		/**
		 * Fires once a checkout completes successfully.
		 *
		 * @since 1.0.0
		 *
		 * @param Order         $order   The new order.
		 * @param PaymentResult $payment The payment outcome.
		 */
		do_action( 'projectsfile_checkout_completed', $order, $payment );

		return $this->ok(
			array(
				'order'       => array(
					'id'     => $order->id(),
					'number' => $order->number(),
					'total'  => $order->total(),
					'status' => $order->status(),
				),
				'payment'     => array(
					'status'  => $payment->status(),
					'message' => $payment->message(),
					'data'    => $payment->data(),
				),
				'redirect'    => '' !== $payment->redirect_url()
					? $payment->redirect_url()
					: $order->tracking_url(),
				'trackingUrl' => $order->tracking_url(),
			),
			201
		);
	}

	/**
	 * Snapshot the basket as order line items.
	 *
	 * The name, price and options are frozen here. Next week's price rise
	 * must not rewrite this receipt.
	 *
	 * @param Cart $cart The basket.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_items( Cart $cart ): array {
		$items = array();
		$sort  = 0;

		foreach ( $cart->contents() as $line ) {
			$items[] = array(
				'item_id'         => (int) $line['item_id'],
				'name'            => (string) $line['name'],
				'quantity'        => (float) $line['quantity'],
				'unit_price'      => $line['unit_price']->minor(),
				'modifiers_total' => $line['modifierSum']->minor(),
				'line_subtotal'   => $line['subtotal']->minor(),
				'line_total'      => $line['subtotal']->minor(),
				'modifiers'       => $line['modifiers'],
				'notes'           => (string) $line['notes'],
				'course'          => (string) $line['course'],
				'station'         => (string) $line['station'],
				'signature'       => (string) $line['signature'],
				'sort_order'      => $sort++,
			);
		}

		return $items;
	}

	/**
	 * Validate the requested service time.
	 *
	 * @param string $requested Raw `Y-m-d H:i`, or empty for ASAP.
	 * @return array{is_asap: bool, scheduled_for: string|null}|WP_Error
	 */
	private function resolve_schedule( string $requested, string $service = '', int $location_id = 0 ): array|WP_Error {
		// Opening hours and slot caps were only applied in the browser, so a
		// stale page or a direct API call could order while closed or overfill
		// a slot. Enforce them here when scheduling is running.
		$slots = null;

		if ( in_array( $service, array( 'delivery', 'pickup' ), true ) ) {
			$registry = Plugin::instance()->get( ModuleRegistry::class );
			$module   = $registry->is_booted( 'scheduling' ) ? $registry->get( 'scheduling' ) : null;
			$slots    = $module instanceof SchedulingModule ? $module->slots() : null;
		}

		if ( '' === trim( $requested ) ) {
			if ( ! $this->settings->bool( 'services.allow_asap', true ) ) {
				return new WP_Error(
					'projectsfile_time_required',
					__( 'Please choose a time for your order.', 'projectsfile-restaurant-ordering' )
				);
			}

			if ( null !== $slots && ! $slots->is_open_now( $service, $location_id ) ) {
				return new WP_Error(
					'projectsfile_closed',
					__( 'We are closed right now. Please choose a later time.', 'projectsfile-restaurant-ordering' )
				);
			}

			return array(
				'is_asap'       => true,
				'scheduled_for' => null,
			);
		}

		$when = Dates::parse( $requested );

		if ( null === $when ) {
			return new WP_Error( 'projectsfile_bad_time', __( 'That time is not valid.', 'projectsfile-restaurant-ordering' ) );
		}

		// A minute of slack absorbs the gap between rendering the slot list
		// and the customer pressing the button.
		if ( $when->getTimestamp() < ( time() - MINUTE_IN_SECONDS ) ) {
			return new WP_Error(
				'projectsfile_time_passed',
				__( 'That time has passed. Please choose another.', 'projectsfile-restaurant-ordering' )
			);
		}

		if ( null !== $slots ) {
			$offered = array_column( $slots->slots_for_date( $service, $when->format( Dates::DATE ), $location_id ), 'value' );

			if ( ! in_array( $when->format( 'Y-m-d H:i' ), $offered, true ) ) {
				return new WP_Error(
					'projectsfile_slot_unavailable',
					__( 'That time is no longer available. Please choose another.', 'projectsfile-restaurant-ordering' )
				);
			}
		}

		return array(
			'is_asap'       => false,
			'scheduled_for' => $when->setTimezone( new \DateTimeZone( 'UTC' ) )->format( Dates::MYSQL ),
		);
	}

	/**
	 * Find or create the customer record.
	 *
	 * Matched on email so a guest ordering for the third time accumulates a
	 * history rather than becoming three strangers.
	 *
	 * @param string $name  Customer name.
	 * @param string $email Customer email.
	 * @param string $phone Customer phone.
	 * @return int Customer ID.
	 */
	private function upsert_customer( string $name, string $email, string $phone ): int {
		global $wpdb;

		$table = Schema::table( 'customers' );
		$now   = Dates::now_utc()->format( Dates::MYSQL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM %i WHERE email = %s LIMIT 1", $table, $email )
		);

		$parts = preg_split( '/\s+/', trim( $name ) ) ?: array( $name );

		if ( $existing > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					SET total_orders = total_orders + 1, last_order_at = %s, phone = IF(%s = '', phone, %s), updated_at = %s,
					user_id = IF(user_id = 0, %d, user_id)
					WHERE id = %d",
					$table,
					$now,
					$phone,
					$phone,
					$now,
					get_current_user_id(),
					$existing
				)
			);

			return $existing;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$table,
			array(
				'user_id'        => get_current_user_id(),
				'email'          => $email,
				'phone'          => $phone,
				'first_name'     => (string) ( $parts[0] ?? '' ),
				'last_name'      => count( $parts ) > 1 ? (string) end( $parts ) : '',
				'total_orders'   => 1,
				'first_order_at' => $now,
				'last_order_at'  => $now,
				'created_at'     => $now,
				'updated_at'     => $now,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Sanitise a submitted address.
	 *
	 * @param array<string, mixed> $raw Raw address fields.
	 * @return array<string, string>
	 */
	private function sanitize_address( array $raw ): array {
		$fields = array( 'line1', 'line2', 'city', 'state', 'postcode', 'country', 'instructions' );
		$clean  = array();

		foreach ( $fields as $field ) {
			$clean[ $field ] = sanitize_text_field( (string) ( $raw[ $field ] ?? '' ) );
		}

		$clean['postcode_normalized'] = Str::normalize_postcode( $clean['postcode'] );

		return $clean;
	}

	/**
	 * Record which order a basket became.
	 *
	 * Keeps the row out of the abandoned-cart sweep, and gives the analytics
	 * module a conversion to measure against.
	 *
	 * @param Cart $cart     The basket.
	 * @param int  $order_id The resulting order.
	 * @return void
	 */
	private function mark_cart_converted( Cart $cart, int $order_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Schema::table( 'carts' ),
			array( 'converted_order_id' => $order_id ),
			array( 'cart_key' => $cart->key() ),
			array( '%d' ),
			array( '%s' )
		);
	}
}
