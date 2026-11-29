<?php
/**
 * Payment gateway contract.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Payments;

use ProjectsFile\Domain\Order\Order;

defined( 'ABSPATH' ) || exit;

/**
 * What every payment method implements.
 *
 * ProjectsFile Restaurant Ordering does not assume a card processor. Cash on delivery, a bank
 * transfer, a card terminal at the counter and Stripe all satisfy the same
 * contract, and checkout does not care which it is talking to.
 */
interface GatewayInterface {

	/**
	 * Machine identifier, e.g. `cod`.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Name shown to the customer at checkout.
	 *
	 * @return string
	 */
	public function title(): string;

	/**
	 * Short explanation shown under the title.
	 *
	 * @return string
	 */
	public function description(): string;

	/**
	 * Whether the gateway is switched on and configured.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool;

	/**
	 * Whether the gateway may be used for this order.
	 *
	 * Lets cash-on-delivery hide itself for pickup, or a terminal method
	 * appear only for orders taken at the counter.
	 *
	 * @param Order $order The order being paid.
	 * @return bool
	 */
	public function supports( Order $order ): bool;

	/**
	 * Whether payment is taken now or on handover.
	 *
	 * A deferred gateway leaves the order unpaid and lets it into the
	 * kitchen anyway.
	 *
	 * @return bool
	 */
	public function is_deferred(): bool;

	/**
	 * Take payment.
	 *
	 * @param Order                $order   The order being paid.
	 * @param array<string, mixed> $context Checkout data, e.g. a client token.
	 * @return PaymentResult
	 */
	public function process( Order $order, array $context = array() ): PaymentResult;

	/**
	 * Return money to the customer.
	 *
	 * @param Order  $order  The order being refunded.
	 * @param int    $amount Amount in minor units.
	 * @param string $reason Reason recorded against the refund.
	 * @return PaymentResult
	 */
	public function refund( Order $order, int $amount, string $reason = '' ): PaymentResult;

	/**
	 * Settings fields for the admin screen.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function settings_fields(): array;
}
