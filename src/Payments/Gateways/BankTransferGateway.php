<?php
/**
 * Bank transfer.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Payments\Gateways;

use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Payments\PaymentResult;

defined( 'ABSPATH' ) || exit;

/**
 * Direct bank transfer.
 *
 * Mostly used for catering and large pre-orders, where a restaurant wants an
 * invoice rather than a card payment. The order is accepted and left unpaid
 * until someone reconciles the transfer.
 */
final class BankTransferGateway extends AbstractGateway {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'bank_transfer';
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

		return __( 'Bank transfer', 'projectsfile-restaurant-ordering' );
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
		$instructions = (string) $this->setting( 'instructions', '' );

		return PaymentResult::pending(
			'' !== $instructions
				? $instructions
				: sprintf(
					/* translators: %s: order number. */
					__( 'Please transfer the total and quote %s as the reference. Your order is confirmed once payment clears.', 'projectsfile-restaurant-ordering' ),
					$order->number()
				)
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
				'account_name'   => array(
					'label' => __( 'Account name', 'projectsfile-restaurant-ordering' ),
					'type'  => 'text',
				),
				'account_number' => array(
					'label' => __( 'Account number / IBAN', 'projectsfile-restaurant-ordering' ),
					'type'  => 'text',
				),
				'sort_code'      => array(
					'label' => __( 'Sort code / BIC', 'projectsfile-restaurant-ordering' ),
					'type'  => 'text',
				),
				'instructions'   => array(
					'label'       => __( 'Instructions', 'projectsfile-restaurant-ordering' ),
					'type'        => 'textarea',
					'description' => __( 'Shown on the confirmation page and in the order email.', 'projectsfile-restaurant-ordering' ),
				),
			)
		);
	}
}
