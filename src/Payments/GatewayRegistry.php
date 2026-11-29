<?php
/**
 * Payment gateway registry.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Payments;

use ProjectsFile\Database\Schema;
use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Domain\Order\OrderRepository;
use ProjectsFile\Payments\Gateways\BankTransferGateway;
use ProjectsFile\Payments\Gateways\CashGateway;
use ProjectsFile\Payments\Gateways\StripeGateway;
use ProjectsFile\Plugin;
use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Logger;
use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

/**
 * Holds the available payment methods and records every attempt.
 *
 * The registry, not the gateway, writes the payment row. That keeps the
 * ledger consistent no matter how a third-party gateway behaves, and means
 * a gateway author cannot accidentally leave an order marked paid when the
 * capture actually failed.
 */
final class GatewayRegistry {

	/**
	 * Registered gateways, keyed by id.
	 *
	 * @var array<string, GatewayInterface>
	 */
	private array $gateways = array();

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( Logger $logger ) {
		$this->logger = $logger;
	}

	/**
	 * Register the built-in gateways.
	 *
	 * @return void
	 */
	public function init(): void {
		foreach ( array( new CashGateway(), new BankTransferGateway(), new StripeGateway() ) as $gateway ) {
			$this->register( $gateway );
		}

		/**
		 * Fires so third-party gateways can register themselves.
		 *
		 * @since 1.0.0
		 *
		 * @param GatewayRegistry $registry The registry.
		 */
		do_action( 'projectsfile_register_gateways', $this );
	}

	/**
	 * Add a gateway.
	 *
	 * @param GatewayInterface $gateway The gateway.
	 * @return void
	 */
	public function register( GatewayInterface $gateway ): void {
		$this->gateways[ $gateway->id() ] = $gateway;
	}

	/**
	 * Every registered gateway.
	 *
	 * @return array<string, GatewayInterface>
	 */
	public function all(): array {
		return $this->gateways;
	}

	/**
	 * One gateway by id.
	 *
	 * @param string $id Gateway id.
	 * @return GatewayInterface|null
	 */
	public function get( string $id ): ?GatewayInterface {
		return $this->gateways[ $id ] ?? null;
	}

	/**
	 * Gateways usable for a given order.
	 *
	 * @param Order $order The order.
	 * @return array<string, GatewayInterface>
	 */
	public function available_for( Order $order ): array {
		$available = array_filter(
			$this->gateways,
			static fn( GatewayInterface $gateway ): bool => $gateway->is_enabled() && $gateway->supports( $order )
		);

		/**
		 * Filter the gateways offered for an order.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, GatewayInterface> $available Gateways keyed by id.
		 * @param Order                           $order     The order.
		 */
		return (array) apply_filters( 'projectsfile_available_gateways', $available, $order );
	}

	/**
	 * Take payment and record the attempt.
	 *
	 * @param Order                $order      The order.
	 * @param string               $gateway_id Gateway to charge with.
	 * @param array<string, mixed> $context    Checkout data.
	 * @return PaymentResult
	 */
	public function process( Order $order, string $gateway_id, array $context = array() ): PaymentResult {
		$gateway = $this->get( $gateway_id );

		if ( null === $gateway || ! $gateway->is_enabled() ) {
			return PaymentResult::failure( __( 'That payment method is not available.', 'projectsfile-restaurant-ordering' ) );
		}

		if ( ! $gateway->supports( $order ) ) {
			return PaymentResult::failure( __( 'That payment method cannot be used for this order.', 'projectsfile-restaurant-ordering' ) );
		}

		/*
		 * An idempotency key derived from the order and its total means a
		 * double-submitted checkout cannot charge twice, and a retry after a
		 * timeout resolves to the same attempt rather than a second one.
		 */
		$idempotency_key = substr(
			hash( 'sha256', $order->id() . '|' . $gateway_id . '|' . $order->total()->minor() ),
			0,
			64
		);

		if ( $this->attempt_exists( $idempotency_key ) ) {
			return PaymentResult::pending( __( 'This payment is already being processed.', 'projectsfile-restaurant-ordering' ) );
		}

		$payment_id = $this->record(
			$order,
			$gateway_id,
			'payment',
			$order->total()->minor(),
			'pending',
			'',
			$idempotency_key
		);

		try {
			$result = $gateway->process( $order, $context );
		} catch ( Throwable $e ) {
			$this->logger->error(
				'Payment gateway threw an exception.',
				array(
					'gateway'  => $gateway_id,
					'order_id' => $order->id(),
					'error'    => $e->getMessage(),
				)
			);

			$this->update( $payment_id, 'failed', '', $e->getMessage() );

			return PaymentResult::failure(
				__( 'Payment could not be processed. Please try again or choose another method.', 'projectsfile-restaurant-ordering' )
			);
		}

		$this->update(
			$payment_id,
			match ( $result->status() ) {
				PaymentResult::SUCCESS => 'completed',
				PaymentResult::FAILURE => 'failed',
				default                => 'pending',
			},
			$result->transaction_id(),
			$result->is_failure() ? $result->message() : '',
			$result->data()
		);

		if ( $result->is_success() && '' !== $result->transaction_id() ) {
			// Refunds look the charge up on the order, so it has to be stored there.
			Plugin::instance()->get( OrderRepository::class )->update( $order->id(), array( 'transaction_id' => $result->transaction_id() ) );
		}

		Plugin::instance()->get( OrderRepository::class )->sync_payment_status( $order->id() );

		/**
		 * Fires after a payment attempt resolves.
		 *
		 * @since 1.0.0
		 *
		 * @param PaymentResult $result  The outcome.
		 * @param Order         $order   The order.
		 * @param string        $gateway The gateway id.
		 */
		do_action( 'projectsfile_payment_processed', $result, $order, $gateway_id );

		return $result;
	}

	/**
	 * Refund all or part of an order.
	 *
	 * @param Order  $order  The order.
	 * @param int    $amount Amount in minor units. Zero refunds the balance.
	 * @param string $reason Reason recorded against the refund.
	 * @return PaymentResult
	 */
	public function refund( Order $order, int $amount = 0, string $reason = '' ): PaymentResult {
		$gateway = $this->get( $order->payment_method() );

		if ( null === $gateway ) {
			return PaymentResult::failure( __( 'The original payment method is no longer available.', 'projectsfile-restaurant-ordering' ) );
		}

		$amount = $amount > 0 ? $amount : $order->paid_total()->minor();

		$refundable = $order->paid_total()->minor() - $order->refunded_total()->minor();

		if ( $amount > $refundable ) {
			return PaymentResult::failure( __( 'That is more than the amount still refundable on this order.', 'projectsfile-restaurant-ordering' ) );
		}

		$payment_id = $this->record( $order, $gateway->id(), 'refund', $amount, 'pending', $reason );

		try {
			$result = $gateway->refund( $order, $amount, $reason );
		} catch ( Throwable $e ) {
			$this->update( $payment_id, 'failed', '', $e->getMessage() );

			return PaymentResult::failure( __( 'The refund could not be completed.', 'projectsfile-restaurant-ordering' ) );
		}

		$this->update(
			$payment_id,
			$result->is_success() ? 'completed' : 'failed',
			$result->transaction_id(),
			$result->is_failure() ? $result->message() : '',
			$result->data()
		);

		Plugin::instance()->get( OrderRepository::class )->sync_payment_status( $order->id() );

		/**
		 * Fires after a refund attempt resolves.
		 *
		 * @since 1.0.0
		 *
		 * @param PaymentResult $result The outcome.
		 * @param Order         $order  The order.
		 * @param int           $amount Amount in minor units.
		 */
		do_action( 'projectsfile_refund_processed', $result, $order, $amount );

		return $result;
	}

	/**
	 * Mark an off-site payment (hosted page, webhook) as received.
	 *
	 * Safe to call more than once and from concurrent requests: only the call
	 * that flips the pending row to completed returns true.
	 *
	 * @param Order                $order          The order.
	 * @param string               $gateway_id     Gateway id.
	 * @param string               $transaction_id Gateway charge reference.
	 * @param array<string, mixed> $response       Raw gateway payload.
	 * @return bool True when this call settled the payment.
	 */
	public function settle( Order $order, string $gateway_id, string $transaction_id, array $response = array() ): bool {
		global $wpdb;

		$table = Schema::table( 'payments' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$payment_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE order_id = %d AND gateway = %s AND type = 'payment' AND status = 'pending' ORDER BY id DESC LIMIT 1",
				$table,
				$order->id(),
				$gateway_id
			)
		);

		if ( $payment_id < 1 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$already = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE order_id = %d AND type = 'payment' AND status = 'completed'",
					$table,
					$order->id()
				)
			);

			if ( $already > 0 ) {
				return false;
			}

			$payment_id = $this->record( $order, $gateway_id, 'payment', $order->total()->minor(), 'pending' );
		}

		// The status guard makes this the single winner between the return
		// page and the webhook arriving at the same moment.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$won = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'completed', transaction_id = %s, response = %s, processed_at = %s WHERE id = %d AND status = 'pending'",
				$table,
				$transaction_id,
				(string) wp_json_encode( $response ),
				Dates::now_utc()->format( Dates::MYSQL ),
				$payment_id
			)
		);

		if ( $won < 1 ) {
			return false;
		}

		$orders = Plugin::instance()->get( OrderRepository::class );
		$orders->update( $order->id(), array( 'transaction_id' => $transaction_id ) );
		$orders->sync_payment_status( $order->id() );

		/** This action is documented in process() above. */
		do_action( 'projectsfile_payment_processed', PaymentResult::success( $transaction_id, $response ), $order, $gateway_id );

		return true;
	}

	/**
	 * Insert a payment row.
	 *
	 * @param Order  $order           The order.
	 * @param string $gateway_id      Gateway id.
	 * @param string $type            `payment` or `refund`.
	 * @param int    $amount          Amount in minor units.
	 * @param string $status          Row status.
	 * @param string $reason          Optional reason.
	 * @param string $idempotency_key Idempotency key.
	 * @return int New row ID.
	 */
	private function record(
		Order $order,
		string $gateway_id,
		string $type,
		int $amount,
		string $status,
		string $reason = '',
		string $idempotency_key = ''
	): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			Schema::table( 'payments' ),
			array(
				'order_id'        => $order->id(),
				'gateway'         => $gateway_id,
				'type'            => $type,
				'amount'          => $amount,
				'currency'        => $order->currency(),
				'status'          => $status,
				'error_message'   => $reason,
				'idempotency_key' => '' !== $idempotency_key ? $idempotency_key : wp_generate_uuid4(),
				'created_at'      => Dates::now_utc()->format( Dates::MYSQL ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a payment row.
	 *
	 * @param int                  $payment_id     Row ID.
	 * @param string               $status         New status.
	 * @param string               $transaction_id Gateway reference.
	 * @param string               $error          Error message.
	 * @param array<string, mixed> $response       Raw payload.
	 * @return void
	 */
	private function update(
		int $payment_id,
		string $status,
		string $transaction_id = '',
		string $error = '',
		array $response = array()
	): void {
		global $wpdb;

		if ( $payment_id < 1 ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Schema::table( 'payments' ),
			array(
				'status'         => $status,
				'transaction_id' => $transaction_id,
				'error_message'  => $error,
				'response'       => (string) wp_json_encode( $response ),
				'processed_at'   => Dates::now_utc()->format( Dates::MYSQL ),
			),
			array( 'id' => $payment_id ),
			array( '%s', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Whether an attempt with this idempotency key is already open.
	 *
	 * @param string $key Idempotency key.
	 * @return bool
	 */
	private function attempt_exists( string $key ): bool {
		global $wpdb;

		$table = Schema::table( 'payments' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE idempotency_key = %s AND status IN ('pending', 'completed')",
				$table,
				$key
			)
		) > 0;
	}
}
