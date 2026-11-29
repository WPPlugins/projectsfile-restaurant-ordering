<?php
/**
 * Shared gateway behaviour.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Payments\Gateways;

use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Payments\GatewayInterface;
use ProjectsFile\Payments\PaymentResult;

defined( 'ABSPATH' ) || exit;

/**
 * Defaults so a gateway only writes what makes it different.
 */
abstract class AbstractGateway implements GatewayInterface {

	/**
	 * Option holding all gateway configuration.
	 */
	protected const OPTION = 'projectsfile_gateways';

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		return $this->setting( 'description', '' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return (bool) $this->setting( 'enabled', false );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Order $order The order.
	 * @return bool
	 */
	public function supports( Order $order ): bool {
		$services = $this->setting( 'services', array() );

		if ( ! is_array( $services ) || empty( $services ) ) {
			return true;
		}

		return in_array( $order->service_type(), $services, true );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function is_deferred(): bool {
		return false;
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
		return PaymentResult::failure(
			__( 'This payment method cannot be refunded automatically. Refund it manually and record it against the order.', 'projectsfile-restaurant-ordering' )
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function settings_fields(): array {
		return array(
			'enabled'     => array(
				'label' => __( 'Enable', 'projectsfile-restaurant-ordering' ),
				'type'  => 'toggle',
			),
			'title'       => array(
				'label' => __( 'Title shown at checkout', 'projectsfile-restaurant-ordering' ),
				'type'  => 'text',
			),
			'description' => array(
				'label' => __( 'Description', 'projectsfile-restaurant-ordering' ),
				'type'  => 'text',
			),
			'services'    => array(
				'label'   => __( 'Available for', 'projectsfile-restaurant-ordering' ),
				'type'    => 'checkboxes',
				'options' => array(
					'delivery' => __( 'Delivery', 'projectsfile-restaurant-ordering' ),
					'pickup'   => __( 'Pickup', 'projectsfile-restaurant-ordering' ),
					'dine_in'  => __( 'Dine in', 'projectsfile-restaurant-ordering' ),
				),
			),
		);
	}

	/**
	 * Read one setting for this gateway.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	protected function setting( string $key, mixed $default = null ): mixed {
		$all = get_option( self::OPTION, array() );

		if ( ! is_array( $all ) || ! isset( $all[ $this->id() ] ) || ! is_array( $all[ $this->id() ] ) ) {
			return $default;
		}

		return $all[ $this->id() ][ $key ] ?? $default;
	}
}
