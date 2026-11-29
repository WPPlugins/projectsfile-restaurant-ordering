<?php
/**
 * Ordering module.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Modules\Ordering;

use ProjectsFile\Domain\Cart\Cart;
use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Domain\Order\OrderRepository;
use ProjectsFile\Domain\Order\OrderStatus;
use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Modules\AbstractModule;
use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Logger;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

/**
 * Turns baskets into orders, and keeps orders moving.
 *
 * Always on: without it ProjectsFile Restaurant Ordering cannot take an order, so there is nothing
 * to switch off.
 */
final class Module extends AbstractModule {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'ordering';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function name(): string {
		return __( 'Online ordering', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Menu, basket, checkout and the order lifecycle. The core of ProjectsFile Restaurant Ordering.', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function feature(): string {
		return 'orders';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function is_optional(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function boot(): void {
		$this->register_templates();

		( new \ProjectsFile\Domain\Menu\PostTypes() )->register();

		// The item's price and kitchen routing live in protected post meta,
		// which WordPress will not surface on its own. Without these screens
		// there is no way to price a dish from the admin.
		if ( is_admin() ) {
			( new \ProjectsFile\Domain\Menu\ItemEditor() )->register();
		}

		add_action( 'projectsfile_order_created', array( $this, 'maybe_auto_accept' ) );
		add_action( 'projectsfile_payment_processed', array( $this, 'advance_on_payment' ), 10, 3 );
		add_action( 'projectsfile_order_status_changed', array( $this, 'release_table' ), 10, 3 );
		add_action( 'projectsfile_daily_maintenance', array( $this, 'daily_maintenance' ) );

		// Menu changes invalidate the cached menu response.
		add_action( 'save_post_projectsfile_item', array( $this, 'flush_menu_cache' ) );
		add_action( 'deleted_post', array( $this, 'flush_menu_cache' ) );
		add_action( 'projectsfile_item_availability_changed', array( $this, 'flush_menu_cache' ) );

		add_action( 'projectsfile_abandon_stale_orders', array( $this, 'abandon_stale_orders' ) );
	}

	/**
	 * Send a paid order straight to the kitchen when configured to.
	 *
	 * @param Order $order The new order.
	 * @return void
	 */
	public function maybe_auto_accept( Order $order ): void {
		$settings = $this->resolve( Settings::class );

		if ( ! $settings->bool( 'services.auto_accept_orders', false ) ) {
			return;
		}

		// Only auto-accept once the money is in, or the restaurant ends up
		// cooking for abandoned checkouts.
		if ( ! $order->is_paid() ) {
			return;
		}

		$this->resolve( OrderRepository::class )->transition(
			$order->id(),
			OrderStatus::CONFIRMED,
			array(
				'note'    => __( 'Accepted automatically.', 'projectsfile-restaurant-ordering' ),
				'context' => 'auto',
			)
		);
	}

	/**
	 * Move an order forward when its payment completes.
	 *
	 * @param \ProjectsFile\Payments\PaymentResult $result  The outcome.
	 * @param Order                            $order   The order.
	 * @param string                           $gateway The gateway id.
	 * @return void
	 */
	public function advance_on_payment( $result, Order $order, string $gateway ): void {
		if ( ! $result->is_success() ) {
			return;
		}

		$orders = $this->resolve( OrderRepository::class );

		$fresh = $orders->find_order( $order->id() );

		if ( null === $fresh || OrderStatus::PENDING !== $fresh->status() ) {
			return;
		}

		$settings = $this->resolve( Settings::class );

		$target = $settings->bool( 'services.auto_accept_orders', false )
			? OrderStatus::CONFIRMED
			: OrderStatus::PENDING;

		if ( OrderStatus::PENDING === $target ) {
			return;
		}

		$orders->transition( $order->id(), $target, array( 'context' => 'payment' ) );
	}

	/**
	 * Free a table when its order closes.
	 *
	 * @param Order  $order The order.
	 * @param string $from  Previous status.
	 * @param string $to    New status.
	 * @return void
	 */
	public function release_table( Order $order, string $from, string $to ): void {
		if ( $order->table_id() < 1 || ! OrderStatus::is_terminal( $to ) ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			\ProjectsFile\Database\Schema::table( 'tables' ),
			array(
				'status'           => OrderStatus::COMPLETED === $to ? 'dirty' : 'available',
				'current_order_id' => 0,
			),
			array( 'id' => $order->table_id() ),
			array( '%s', '%d' ),
			array( '%d' )
		);
	}

	/**
	 * Cancel checkouts that were started and never paid.
	 *
	 * Without this, unpaid `pending` orders hold their time slots forever and
	 * quietly close the booking calendar for real customers.
	 *
	 * @return void
	 */
	public function abandon_stale_orders(): void {
		global $wpdb;

		$table  = \ProjectsFile\Database\Schema::table( 'orders' );
		$cutoff = Dates::now_utc()->modify( '-2 hours' )->format( Dates::MYSQL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i
				WHERE status = %s AND payment_status = 'unpaid' AND created_at < %s
				AND payment_method NOT IN ('cash', 'bank_transfer')
				LIMIT 100",
				$table,
				OrderStatus::PENDING,
				$cutoff
			)
		);

		if ( empty( $ids ) ) {
			return;
		}

		$orders = $this->resolve( OrderRepository::class );

		foreach ( $ids as $id ) {
			$orders->transition(
				(int) $id,
				OrderStatus::CANCELLED,
				array(
					'note'    => __( 'Cancelled automatically: payment was never completed.', 'projectsfile-restaurant-ordering' ),
					'context' => 'cron',
					'force'   => true,
				)
			);
		}

		$this->resolve( Logger::class )->info(
			'Abandoned {count} unpaid orders.',
			array( 'count' => count( $ids ) )
		);
	}

	/**
	 * Nightly housekeeping.
	 *
	 * @return void
	 */
	public function daily_maintenance(): void {
		Cart::purge_expired();

		$this->resolve( Logger::class )->prune( 30 );

		$this->abandon_stale_orders();
	}

	/**
	 * Clear the cached menu response.
	 *
	 * @return void
	 */
	public function flush_menu_cache(): void {
		if ( function_exists( 'wp_cache_flush_group' ) ) {
			wp_cache_flush_group( 'projectsfile_menu' );
		}
	}
}
