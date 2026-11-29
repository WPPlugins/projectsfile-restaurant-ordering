<?php
/**
 * Stripe hosted-checkout return and webhook endpoints.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Rest\Controllers;

use ProjectsFile\Domain\Cart\Cart;
use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Domain\Order\OrderRepository;
use ProjectsFile\Domain\Order\OrderStatus;
use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Frontend\StorefrontPages;
use ProjectsFile\Payments\GatewayRegistry;
use ProjectsFile\Payments\Gateways\StripeGateway;
use ProjectsFile\Plugin;
use ProjectsFile\Rest\AbstractController;
use ProjectsFile\Support\Logger;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a paid Stripe Checkout session into a paid order.
 *
 * Both routes are public by necessity (Stripe and the customer's browser
 * call them). Neither trusts its input: the return page re-reads the session
 * from Stripe with the secret key, and the webhook checks Stripe's signature.
 */
final class StripeController extends AbstractController {

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Payment gateways.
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
	public function __construct( OrderRepository $orders, GatewayRegistry $gateways, Settings $settings, Logger $logger ) {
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
		return 'stripe';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$this->route(
			'return',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'return_page' ),
				'permission_callback' => array( $this, 'allow_public' ),
			)
		);

		$this->route(
			'webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'webhook' ),
				'permission_callback' => array( $this, 'allow_public' ),
			)
		);
	}

	/**
	 * Where Stripe sends the customer back to.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Redirect.
	 */
	public function return_page( WP_REST_Request $request ): WP_REST_Response {
		$gateway = $this->stripe();
		$target  = home_url( '/' );

		if ( null !== $gateway ) {
			$session = $gateway->fetch_session( $this->string_param( $request, 'session_id' ) );

			if ( is_array( $session ) ) {
				$order = $this->settle( $session );

				if ( null !== $order ) {
					if ( 'paid' === ( $session['payment_status'] ?? '' ) ) {
						// The basket was kept until payment landed so a customer
						// who backs out of Stripe still has it.
						Cart::current()->clear();

						$target = '' !== $order->tracking_url() ? $order->tracking_url() : $target;
					} elseif ( '1' === $this->string_param( $request, 'cancelled' ) ) {
						$this->orders->transition(
							$order->id(),
							OrderStatus::CANCELLED,
							array(
								'note'    => __( 'Card payment was cancelled by the customer.', 'projectsfile-restaurant-ordering' ),
								'context' => 'payment',
								'force'   => true,
							)
						);

						// Back to the basket, which was kept for exactly this.
						$pages  = Plugin::instance()->get( StorefrontPages::class );
						$target = $pages->url( 'checkout' ) ?: ( $pages->url( 'menu' ) ?: $target );
					} else {
						$target = '' !== $order->tracking_url() ? $order->tracking_url() : $target;
					}
				}
			}
		}

		return new WP_REST_Response( null, 302, array( 'Location' => esc_url_raw( $target ) ) );
	}

	/**
	 * Stripe's server-to-server notification.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function webhook( WP_REST_Request $request ): WP_REST_Response {
		$gateway = $this->stripe();
		$payload = (string) $request->get_body();

		if ( null === $gateway || ! $gateway->verify_webhook( $payload, (string) $request->get_header( 'stripe_signature' ) ) ) {
			return new WP_REST_Response( array( 'received' => false ), 400 );
		}

		$event = json_decode( $payload, true );
		$type  = is_array( $event ) ? (string) ( $event['type'] ?? '' ) : '';

		if ( in_array( $type, array( 'checkout.session.completed', 'checkout.session.async_payment_succeeded' ), true ) ) {
			$session = $event['data']['object'] ?? null;

			if ( is_array( $session ) ) {
				$this->settle( $session );
			}
		}

		return new WP_REST_Response( array( 'received' => true ), 200 );
	}

	/**
	 * Record a paid session against its order.
	 *
	 * @param array<string, mixed> $session Checkout session.
	 * @return Order|null The order the session belongs to.
	 */
	private function settle( array $session ): ?Order {
		$order = $this->orders->find_order( (int) ( $session['client_reference_id'] ?? 0 ) );

		if ( null === $order || 'paid' !== ( $session['payment_status'] ?? '' ) ) {
			return $order;
		}

		$amount   = (int) ( $session['amount_total'] ?? -1 );
		$currency = strtolower( (string) ( $session['currency'] ?? '' ) );

		if ( $amount !== $order->total()->minor() || strtolower( $order->currency() ) !== $currency ) {
			$this->logger->error(
				'Stripe session {session} does not match order {order}; payment left for review.',
				array(
					'session' => (string) ( $session['id'] ?? '' ),
					'order'   => $order->number(),
				)
			);

			return $order;
		}

		$reference = (string) ( $session['payment_intent'] ?? '' );
		$reference = '' !== $reference ? $reference : (string) ( $session['id'] ?? '' );

		if ( $this->gateways->settle( $order, 'stripe', $reference, $session ) ) {
			$fresh = $this->orders->find_order( $order->id() ) ?? $order;

			// Payment can land after the stale-checkout sweep; money received
			// revives the order rather than leaving it cancelled.
			if ( in_array( $fresh->status(), array( OrderStatus::PENDING, OrderStatus::CANCELLED, OrderStatus::FAILED ), true ) ) {
				$this->orders->transition(
					$order->id(),
					$this->settings->bool( 'services.auto_accept_orders', false ) ? OrderStatus::CONFIRMED : OrderStatus::PENDING,
					array(
						'note'    => __( 'Card payment received.', 'projectsfile-restaurant-ordering' ),
						'context' => 'payment',
						'force'   => true,
					)
				);
			}
		}

		return $this->orders->find_order( $order->id() );
	}

	/**
	 * The Stripe gateway, when registered.
	 *
	 * @return StripeGateway|null
	 */
	private function stripe(): ?StripeGateway {
		$gateway = $this->gateways->get( 'stripe' );

		return $gateway instanceof StripeGateway ? $gateway : null;
	}
}
