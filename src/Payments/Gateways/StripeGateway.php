<?php
/**
 * Stripe.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Payments\Gateways;

use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Payments\PaymentResult;

defined( 'ABSPATH' ) || exit;

/**
 * Card payments via Stripe Payment Intents.
 *
 * Talks to the REST API directly with `wp_remote_post` rather than bundling
 * the Stripe PHP SDK. The SDK is roughly 2 MB and routinely collides with
 * another plugin shipping a different version of it — a real and common
 * cause of fatals on WordPress sites. Three endpoints are all this needs.
 *
 * Card details never touch this server: the browser tokenises with Stripe.js
 * and only a PaymentIntent id is posted back, which keeps the site out of
 * PCI DSS scope beyond SAQ A.
 */
final class StripeGateway extends AbstractGateway {

	/**
	 * Stripe API base.
	 */
	private const API = 'https://api.stripe.com/v1/';

	/**
	 * API version pinned so a Stripe upgrade cannot change behaviour silently.
	 */
	private const API_VERSION = '2024-06-20';

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'stripe';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function title(): string {
		$title = $this->setting( 'title', '' );

		if ( is_string( $title ) && '' !== $title ) {
			return $title;
		}

		return __( 'Card', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		$description = $this->setting( 'description', '' );

		if ( is_string( $description ) && '' !== $description ) {
			return $description;
		}

		return __( 'Pay securely by card.', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return (bool) $this->setting( 'enabled', false ) && '' !== $this->secret_key();
	}

	/**
	 * Publishable key for Stripe.js.
	 *
	 * @return string
	 */
	public function publishable_key(): string {
		return (string) $this->setting(
			$this->is_test_mode() ? 'test_publishable_key' : 'live_publishable_key',
			''
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Order                $order   The order.
	 * @param array<string, mixed> $context Must carry `payment_intent_id`.
	 * @return PaymentResult
	 */
	public function process( Order $order, array $context = array() ): PaymentResult {
		$intent_id = isset( $context['payment_intent_id'] ) ? (string) $context['payment_intent_id'] : '';

		if ( '' === $intent_id ) {
			// The storefront has no embedded card form, so payment happens on
			// Stripe's hosted Checkout page and comes back through
			// /stripe/return and the webhook.
			return $this->create_checkout_session( $order );
		}

		return $this->confirm_intent( $order, $intent_id );
	}

	/**
	 * Start a hosted Stripe Checkout session for an order.
	 *
	 * @param Order $order The order.
	 * @return PaymentResult Pending, with Stripe's URL as the redirect.
	 */
	private function create_checkout_session( Order $order ): PaymentResult {
		$return = rest_url( 'projectsfile/v1/stripe/return' );

		$response = $this->request(
			'checkout/sessions',
			array(
				'mode'                => 'payment',
				'client_reference_id' => (string) $order->id(),
				'customer_email'      => $order->customer_email(),
				'line_items'          => array(
					array(
						'quantity'   => 1,
						'price_data' => array(
							'currency'     => strtolower( $order->currency() ),
							'unit_amount'  => $order->total()->minor(),
							'product_data' => array(
								'name' => sprintf(
									/* translators: 1: site name, 2: order number. */
									__( '%1$s order %2$s', 'projectsfile-restaurant-ordering' ),
									wp_strip_all_tags( (string) get_bloginfo( 'name' ) ),
									$order->number()
								),
							),
						),
					),
				),
				'metadata'            => array(
					'projectsfile_order_id' => (string) $order->id(),
					'projectsfile_number'   => $order->number(),
				),
				'payment_intent_data' => array(
					'metadata' => array(
						'projectsfile_order_id' => (string) $order->id(),
					),
				),
				// Stripe substitutes the literal {CHECKOUT_SESSION_ID}.
				'success_url'         => add_query_arg( 'session_id', '{CHECKOUT_SESSION_ID}', $return ),
				'cancel_url'          => add_query_arg( array( 'session_id' => '{CHECKOUT_SESSION_ID}', 'cancelled' => '1' ), $return ),
			),
			'projectsfile_session_' . $order->id() . '_' . $order->total()->minor()
		);

		if ( is_wp_error( $response ) ) {
			return PaymentResult::failure( $response->get_error_message() );
		}

		if ( empty( $response['url'] ) ) {
			return PaymentResult::failure( __( 'Stripe did not return a payment page.', 'projectsfile-restaurant-ordering' ) );
		}

		return PaymentResult::pending(
			__( 'Complete your payment on the secure card page.', 'projectsfile-restaurant-ordering' ),
			(string) $response['url'],
			array( 'session_id' => (string) ( $response['id'] ?? '' ) )
		);
	}

	/**
	 * Read a Checkout session back from Stripe.
	 *
	 * @param string $session_id Session ID.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function fetch_session( string $session_id ): array|\WP_Error {
		if ( ! preg_match( '/^cs_[A-Za-z0-9_]+$/', $session_id ) ) {
			return new \WP_Error( 'projectsfile_stripe_bad_session', __( 'That payment session is not valid.', 'projectsfile-restaurant-ordering' ) );
		}

		return $this->request( 'checkout/sessions/' . rawurlencode( $session_id ), array(), '', 'GET' );
	}

	/**
	 * Verify a webhook's Stripe-Signature header.
	 *
	 * @param string $payload Raw request body.
	 * @param string $header  Stripe-Signature header.
	 * @return bool
	 */
	public function verify_webhook( string $payload, string $header ): bool {
		$secret = (string) $this->setting( 'webhook_secret', '' );

		if ( '' === $secret || '' === $header ) {
			return false;
		}

		$timestamp  = 0;
		$signatures = array();

		foreach ( explode( ',', $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );

			if ( 2 !== count( $pair ) ) {
				continue;
			}

			if ( 't' === $pair[0] ) {
				$timestamp = (int) $pair[1];
			} elseif ( 'v1' === $pair[0] ) {
				$signatures[] = $pair[1];
			}
		}

		// Five minutes of tolerance, as Stripe's own libraries use.
		if ( $timestamp < 1 || abs( time() - $timestamp ) > 300 ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );

		foreach ( $signatures as $signature ) {
			if ( hash_equals( $expected, $signature ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Read back an intent the browser has confirmed.
	 *
	 * The status is fetched from Stripe rather than trusted from the client:
	 * a browser can claim anything, and only Stripe knows whether the money
	 * actually moved.
	 *
	 * @param Order  $order     The order.
	 * @param string $intent_id PaymentIntent id.
	 * @return PaymentResult
	 */
	private function confirm_intent( Order $order, string $intent_id ): PaymentResult {
		$response = $this->request( 'payment_intents/' . rawurlencode( $intent_id ), array(), '', 'GET' );

		if ( is_wp_error( $response ) ) {
			return PaymentResult::failure( $response->get_error_message() );
		}

		$status = (string) ( $response['status'] ?? '' );

		// The intent must have been made for this order: matching the amount
		// alone let a paid intent from an earlier order settle a new one.
		$owner  = (string) ( $response['metadata']['projectsfile_order_id'] ?? '' );
		$amount = (int) ( $response['amount'] ?? 0 );

		if ( (string) $order->id() !== $owner ) {
			return PaymentResult::failure( __( 'That payment does not belong to this order.', 'projectsfile-restaurant-ordering' ) );
		}

		if ( $amount !== $order->total()->minor() || strtolower( (string) ( $response['currency'] ?? '' ) ) !== strtolower( $order->currency() ) ) {
			return PaymentResult::failure( __( 'The payment amount did not match the order total.', 'projectsfile-restaurant-ordering' ) );
		}

		return match ( $status ) {
			'succeeded' => PaymentResult::success( $intent_id, $response ),
			'processing' => PaymentResult::pending(
				__( 'Your payment is being processed. We will confirm your order shortly.', 'projectsfile-restaurant-ordering' ),
				'',
				$response
			),
			'requires_action', 'requires_confirmation' => PaymentResult::pending(
				__( 'Your bank needs to verify this payment.', 'projectsfile-restaurant-ordering' ),
				'',
				$response
			),
			default => PaymentResult::failure(
				(string) ( $response['last_payment_error']['message'] ?? __( 'The card was declined.', 'projectsfile-restaurant-ordering' ) ),
				$response
			),
		};
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Order  $order  The order.
	 * @param int    $amount Amount in minor units.
	 * @param string $reason Reason for the refund.
	 * @return PaymentResult
	 */
	public function refund( Order $order, int $amount, string $reason = '' ): PaymentResult {
		$intent = $order->to_array()['transaction_id'] ?? '';

		if ( ! is_string( $intent ) || '' === $intent ) {
			return PaymentResult::failure( __( 'This order has no Stripe transaction to refund.', 'projectsfile-restaurant-ordering' ) );
		}

		$response = $this->request(
			'refunds',
			array(
				'payment_intent' => $intent,
				'amount'         => $amount,
				'metadata'       => array( 'reason' => $reason ),
			),
			'projectsfile_refund_' . $order->id() . '_' . $amount
		);

		if ( is_wp_error( $response ) ) {
			return PaymentResult::failure( $response->get_error_message() );
		}

		return 'succeeded' === ( $response['status'] ?? '' ) || 'pending' === ( $response['status'] ?? '' )
			? PaymentResult::success( (string) ( $response['id'] ?? '' ), $response )
			: PaymentResult::failure( __( 'Stripe declined the refund.', 'projectsfile-restaurant-ordering' ), $response );
	}

	/**
	 * Call the Stripe API.
	 *
	 * @param string               $endpoint        Path below the API base.
	 * @param array<string, mixed> $body            Request body.
	 * @param string               $idempotency_key Idempotency key.
	 * @param string               $method          HTTP method.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function request( string $endpoint, array $body = array(), string $idempotency_key = '', string $method = 'POST' ): array|\WP_Error {
		$secret = $this->secret_key();

		if ( '' === $secret ) {
			return new \WP_Error( 'projectsfile_stripe_unconfigured', __( 'Stripe is not configured.', 'projectsfile-restaurant-ordering' ) );
		}

		$headers = array(
			'Authorization'  => 'Bearer ' . $secret,
			'Stripe-Version' => self::API_VERSION,
		);

		if ( '' !== $idempotency_key ) {
			$headers['Idempotency-Key'] = $idempotency_key;
		}

		$args = array(
			'method'    => $method,
			'timeout'   => 30,
			'headers'   => $headers,
			'sslverify' => true,
		);

		if ( 'POST' === $method ) {
			// Stripe wants form encoding with bracket notation for nesting.
			$args['body'] = http_build_query( $body, '', '&', PHP_QUERY_RFC3986 );
		}

		$response = wp_remote_request( self::API . $endpoint, $args );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'projectsfile_stripe_unreachable',
				__( 'Could not reach the payment processor. Please try again.', 'projectsfile-restaurant-ordering' )
			);
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $decoded ) ) {
			return new \WP_Error( 'projectsfile_stripe_bad_response', __( 'The payment processor returned an unreadable response.', 'projectsfile-restaurant-ordering' ) );
		}

		if ( isset( $decoded['error'] ) ) {
			return new \WP_Error(
				'projectsfile_stripe_error',
				(string) ( $decoded['error']['message'] ?? __( 'The payment was declined.', 'projectsfile-restaurant-ordering' ) )
			);
		}

		return $decoded;
	}

	/**
	 * Whether test keys are in use.
	 *
	 * @return bool
	 */
	private function is_test_mode(): bool {
		return (bool) $this->setting( 'test_mode', true );
	}

	/**
	 * The active secret key.
	 *
	 * @return string
	 */
	private function secret_key(): string {
		// A constant in wp-config.php beats a key in the database.
		if ( $this->is_test_mode() && defined( 'PROJECTSFILE_STRIPE_TEST_SECRET' ) ) {
			return (string) PROJECTSFILE_STRIPE_TEST_SECRET;
		}

		if ( ! $this->is_test_mode() && defined( 'PROJECTSFILE_STRIPE_LIVE_SECRET' ) ) {
			return (string) PROJECTSFILE_STRIPE_LIVE_SECRET;
		}

		return (string) $this->setting(
			$this->is_test_mode() ? 'test_secret_key' : 'live_secret_key',
			''
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function settings_fields(): array {
		return array_merge(
			parent::settings_fields(),
			array(
				'test_mode'            => array(
					'label'       => __( 'Test mode', 'projectsfile-restaurant-ordering' ),
					'type'        => 'toggle',
					'description' => __( 'Use your test keys. No real money moves.', 'projectsfile-restaurant-ordering' ),
				),
				'test_publishable_key' => array(
					'label'       => __( 'Test publishable key', 'projectsfile-restaurant-ordering' ),
					'type'        => 'text',
					'placeholder' => 'pk_test_…',
				),
				'test_secret_key'      => array(
					'label'       => __( 'Test secret key', 'projectsfile-restaurant-ordering' ),
					'type'        => 'password',
					'placeholder' => 'sk_test_…',
				),
				'live_publishable_key' => array(
					'label'       => __( 'Live publishable key', 'projectsfile-restaurant-ordering' ),
					'type'        => 'text',
					'placeholder' => 'pk_live_…',
				),
				'live_secret_key'      => array(
					'label'       => __( 'Live secret key', 'projectsfile-restaurant-ordering' ),
					'type'        => 'password',
					'placeholder' => 'sk_live_…',
					'description' => __( 'Safer still: define PROJECTSFILE_STRIPE_LIVE_SECRET in wp-config.php and leave this blank.', 'projectsfile-restaurant-ordering' ),
				),
				'webhook_secret'       => array(
					'label'       => __( 'Webhook signing secret', 'projectsfile-restaurant-ordering' ),
					'type'        => 'password',
					'description' => __( 'Point a Stripe webhook at /wp-json/projectsfile/v1/stripe/webhook so payments confirmed after checkout still reconcile.', 'projectsfile-restaurant-ordering' ),
				),
			)
		);
	}
}
