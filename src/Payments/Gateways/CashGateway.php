<?php
/**
 * Cash on delivery / collection.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Payments\Gateways;

use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Payments\PaymentResult;

defined( 'ABSPATH' ) || exit;

/**
 * Pay the driver, or pay at the counter.
 *
 * Still the majority of orders for a great many independent restaurants, so
 * it is enabled by default rather than buried behind a card processor.
 * Payment is deferred: the order goes to the kitchen immediately and is
 * marked paid when the money actually changes hands.
 */
final class CashGateway extends AbstractGateway {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'cash';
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

		return __( 'Cash on delivery', 'projectsfile-restaurant-ordering' );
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

		return __( 'Pay when your order arrives.', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Enabled by default: a brand-new install must be able to take an order
	 * before anyone has configured a card processor.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		$enabled = $this->setting( 'enabled', null );

		return null === $enabled ? true : (bool) $enabled;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function is_deferred(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Order                $order   The order.
	 * @param array<string, mixed> $context Checkout data.
	 * @return PaymentResult
	 */
	public function process( Order $order, array $context = array() ): PaymentResult {
		$limit = (int) $this->setting( 'max_amount', 0 );

		// A cash limit protects a driver from carrying a large float.
		if ( $limit > 0 && $order->total()->minor() > $limit ) {
			return PaymentResult::failure(
				sprintf(
					/* translators: %s: formatted maximum amount. */
					__( 'Cash payment is only available on orders up to %s. Please choose another method.', 'projectsfile-restaurant-ordering' ),
					\ProjectsFile\Support\Money::from_minor( $limit )->format()
				)
			);
		}

		return PaymentResult::pending(
			'pickup' === $order->service_type()
				? __( 'Pay when you collect your order.', 'projectsfile-restaurant-ordering' )
				: __( 'Please have the exact amount ready for the driver.', 'projectsfile-restaurant-ordering' )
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
				'max_amount' => array(
					'label'       => __( 'Maximum order value', 'projectsfile-restaurant-ordering' ),
					'type'        => 'money',
					'description' => __( 'Hide cash payment above this total. Leave at zero for no limit.', 'projectsfile-restaurant-ordering' ),
				),
			)
		);
	}
}
