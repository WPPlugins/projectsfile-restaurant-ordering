<?php
/**
 * Order status machine.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Domain\Order;

defined( 'ABSPATH' ) || exit;

/**
 * The order lifecycle, and the rules about moving through it.
 *
 * Restaurant orders are not e-commerce orders. They are not "processing" for
 * three days; they move through a tight operational sequence in under an
 * hour, and each step means something specific to a different person: the
 * manager accepts, the kitchen prepares, the driver collects, the customer
 * receives.
 *
 * Transitions are constrained rather than free-form so the timeline stays
 * meaningful. A ticket cannot jump from `pending` to `delivered` and leave
 * the kitchen wondering when it was ever cooked.
 */
final class OrderStatus {

	/** Placed but not yet paid or accepted. */
	public const PENDING = 'pending';

	/** Paid or approved, waiting for the restaurant to accept. */
	public const CONFIRMED = 'confirmed';

	/** Accepted by the restaurant; the kitchen has it. */
	public const PREPARING = 'preparing';

	/** Food is up and waiting to be collected or dispatched. */
	public const READY = 'ready';

	/** Handed to a driver. */
	public const OUT_FOR_DELIVERY = 'out_for_delivery';

	/** Delivered, collected, or eaten in. */
	public const COMPLETED = 'completed';

	/** Cancelled by staff or customer. */
	public const CANCELLED = 'cancelled';

	/** Payment failed or was abandoned. */
	public const FAILED = 'failed';

	/** Money returned. */
	public const REFUNDED = 'refunded';

	/** Scheduled for later; not yet in the kitchen's queue. */
	public const SCHEDULED = 'scheduled';

	/**
	 * Statuses that mean the order is still live.
	 *
	 * The kitchen display, the dispatch board and the "orders in progress"
	 * counter all key off this list.
	 *
	 * @return array<int, string>
	 */
	public static function active(): array {
		return array(
			self::CONFIRMED,
			self::PREPARING,
			self::READY,
			self::OUT_FOR_DELIVERY,
		);
	}

	/**
	 * Statuses that close an order out.
	 *
	 * @return array<int, string>
	 */
	public static function terminal(): array {
		return array(
			self::COMPLETED,
			self::CANCELLED,
			self::FAILED,
			self::REFUNDED,
		);
	}

	/**
	 * Statuses that count toward revenue.
	 *
	 * @return array<int, string>
	 */
	public static function revenue(): array {
		return array(
			self::CONFIRMED,
			self::PREPARING,
			self::READY,
			self::OUT_FOR_DELIVERY,
			self::COMPLETED,
		);
	}

	/**
	 * Statuses that consume a time-slot allocation.
	 *
	 * Cancelled and failed orders must release their slot, or a lunchtime
	 * rush of abandoned checkouts would close bookings for everyone else.
	 *
	 * @return array<int, string>
	 */
	public static function occupies_slot(): array {
		return array(
			self::PENDING,
			self::SCHEDULED,
			self::CONFIRMED,
			self::PREPARING,
			self::READY,
			self::OUT_FOR_DELIVERY,
			self::COMPLETED,
		);
	}

	/**
	 * Every built-in status.
	 *
	 * @return array<int, string>
	 */
	public static function all(): array {
		return array(
			self::PENDING,
			self::SCHEDULED,
			self::CONFIRMED,
			self::PREPARING,
			self::READY,
			self::OUT_FOR_DELIVERY,
			self::COMPLETED,
			self::CANCELLED,
			self::FAILED,
			self::REFUNDED,
		);
	}

	/**
	 * Translated labels, keyed by status.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		$labels = array(
			self::PENDING          => __( 'Pending', 'projectsfile-restaurant-ordering' ),
			self::SCHEDULED        => __( 'Scheduled', 'projectsfile-restaurant-ordering' ),
			self::CONFIRMED        => __( 'Confirmed', 'projectsfile-restaurant-ordering' ),
			self::PREPARING        => __( 'Preparing', 'projectsfile-restaurant-ordering' ),
			self::READY            => __( 'Ready', 'projectsfile-restaurant-ordering' ),
			self::OUT_FOR_DELIVERY => __( 'Out for delivery', 'projectsfile-restaurant-ordering' ),
			self::COMPLETED        => __( 'Completed', 'projectsfile-restaurant-ordering' ),
			self::CANCELLED        => __( 'Cancelled', 'projectsfile-restaurant-ordering' ),
			self::FAILED           => __( 'Failed', 'projectsfile-restaurant-ordering' ),
			self::REFUNDED         => __( 'Refunded', 'projectsfile-restaurant-ordering' ),
		);

		/**
		 * Filter the order status labels.
		 *
		 * The Pro custom-status module adds its own entries here.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $labels Status => label.
		 */
		return (array) apply_filters( 'projectsfile_order_status_labels', $labels );
	}

	/**
	 * The label for one status.
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	public static function label( string $status ): string {
		$labels = self::labels();

		return $labels[ $status ] ?? ucwords( str_replace( '_', ' ', $status ) );
	}

	/**
	 * A customer-facing label.
	 *
	 * "Preparing" is what a customer wants to read; "confirmed" tells them
	 * nothing about their food.
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	public static function customer_label( string $status ): string {
		$labels = array(
			self::PENDING          => __( 'Awaiting confirmation', 'projectsfile-restaurant-ordering' ),
			self::SCHEDULED        => __( 'Scheduled', 'projectsfile-restaurant-ordering' ),
			self::CONFIRMED        => __( 'Order accepted', 'projectsfile-restaurant-ordering' ),
			self::PREPARING        => __( 'Being prepared', 'projectsfile-restaurant-ordering' ),
			self::READY            => __( 'Ready', 'projectsfile-restaurant-ordering' ),
			self::OUT_FOR_DELIVERY => __( 'On its way', 'projectsfile-restaurant-ordering' ),
			self::COMPLETED        => __( 'Completed', 'projectsfile-restaurant-ordering' ),
			self::CANCELLED        => __( 'Cancelled', 'projectsfile-restaurant-ordering' ),
			self::FAILED           => __( 'Payment failed', 'projectsfile-restaurant-ordering' ),
			self::REFUNDED         => __( 'Refunded', 'projectsfile-restaurant-ordering' ),
		);

		/**
		 * Filter customer-facing status labels.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $labels Status => label.
		 */
		$labels = (array) apply_filters( 'projectsfile_order_status_customer_labels', $labels );

		return $labels[ $status ] ?? self::label( $status );
	}

	/**
	 * A colour token for the status pill.
	 *
	 * @param string $status Status key.
	 * @return string One of `neutral`, `info`, `warning`, `success`, `danger`.
	 */
	public static function tone( string $status ): string {
		$tones = array(
			self::PENDING          => 'warning',
			self::SCHEDULED        => 'info',
			self::CONFIRMED        => 'info',
			self::PREPARING        => 'warning',
			self::READY            => 'success',
			self::OUT_FOR_DELIVERY => 'info',
			self::COMPLETED        => 'success',
			self::CANCELLED        => 'neutral',
			self::FAILED           => 'danger',
			self::REFUNDED         => 'neutral',
		);

		/**
		 * Filter status colour tones.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $tones Status => tone.
		 */
		$tones = (array) apply_filters( 'projectsfile_order_status_tones', $tones );

		return $tones[ $status ] ?? 'neutral';
	}

	/**
	 * The statuses an order may move to next.
	 *
	 * @param string $from        Current status.
	 * @param string $serviceType Service type, which changes the path.
	 * @return array<int, string>
	 */
	public static function allowed_transitions( string $from, string $serviceType = 'delivery' ): array {
		/*
		 * Ready goes back to preparing on purpose: that is the kitchen screen's
		 * Recall, for a dish bumped by mistake or one that has to be redone.
		 * Without it the board offered a button the domain refused, and the
		 * only feedback was "Could not update that ticket."
		 *
		 * `ready_at` is only stamped when it is empty, so recalling and
		 * re-bumping keeps the time the dish was first ready.
		 */
		$map = array(
			self::PENDING          => array( self::CONFIRMED, self::SCHEDULED, self::CANCELLED, self::FAILED ),
			self::SCHEDULED        => array( self::CONFIRMED, self::PREPARING, self::CANCELLED ),
			self::CONFIRMED        => array( self::PREPARING, self::READY, self::CANCELLED, self::REFUNDED ),
			self::PREPARING        => array( self::READY, self::CANCELLED, self::REFUNDED ),
			self::READY            => array( self::PREPARING, self::COMPLETED, self::CANCELLED, self::REFUNDED ),
			self::OUT_FOR_DELIVERY => array( self::COMPLETED, self::CANCELLED, self::REFUNDED ),
			self::COMPLETED        => array( self::REFUNDED ),
			self::CANCELLED        => array(),
			self::FAILED           => array( self::PENDING, self::CONFIRMED, self::CANCELLED ),
			self::REFUNDED         => array(),
		);

		// Only a delivery order passes through the driver.
		if ( 'delivery' === $serviceType ) {
			$map[ self::READY ] = array( self::PREPARING, self::OUT_FOR_DELIVERY, self::COMPLETED, self::CANCELLED, self::REFUNDED );
		}

		$allowed = $map[ $from ] ?? array();

		/**
		 * Filter the statuses an order may move to.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, string> $allowed      Permitted next statuses.
		 * @param string             $from         Current status.
		 * @param string             $serviceType  Service type.
		 */
		return (array) apply_filters( 'projectsfile_allowed_status_transitions', $allowed, $from, $serviceType );
	}

	/**
	 * Whether a transition is permitted.
	 *
	 * @param string $from        Current status.
	 * @param string $to          Proposed status.
	 * @param string $serviceType Service type.
	 * @return bool
	 */
	public static function can_transition( string $from, string $to, string $serviceType = 'delivery' ): bool {
		if ( $from === $to ) {
			return false;
		}

		return in_array( $to, self::allowed_transitions( $from, $serviceType ), true );
	}

	/**
	 * Whether a status closes the order.
	 *
	 * @param string $status Status key.
	 * @return bool
	 */
	public static function is_terminal( string $status ): bool {
		return in_array( $status, self::terminal(), true );
	}

	/**
	 * Whether a status means the order is live.
	 *
	 * @param string $status Status key.
	 * @return bool
	 */
	public static function is_active( string $status ): bool {
		return in_array( $status, self::active(), true );
	}

	/**
	 * Whether an order in this status should appear on the kitchen display.
	 *
	 * @param string $status Status key.
	 * @return bool
	 */
	public static function is_in_kitchen( string $status ): bool {
		return in_array( $status, array( self::CONFIRMED, self::PREPARING, self::READY ), true );
	}
}
