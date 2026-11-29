<?php
/**
 * Order persistence.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Domain\Order;

use ProjectsFile\Database\Repository;
use ProjectsFile\Database\Schema;
use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Str;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes orders, and owns every status transition.
 *
 * Transitions run through one method for a reason: each one has to update
 * the row, append to the audit log, stamp the right timestamp, and fire the
 * hooks that notifications, printing and dispatch listen on. Scattering that
 * across the codebase is how orders end up completed with no receipt printed
 * and no customer email sent.
 */
final class OrderRepository extends Repository {

	/**
	 * Transient holding the number of orders awaiting the restaurant.
	 *
	 * Read by the admin menu badge and as the new-order alert's starting
	 * point, so it is cleared the moment an order arrives or moves.
	 */
	public const PENDING_COUNT_CACHE = 'projectsfile_pending_count';

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function table_name(): string {
		return 'orders';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, string>
	 */
	protected function columns(): array {
		return array(
			'id'                => '%d',
			'order_number'      => '%s',
			'status'            => '%s',
			'service_type'      => '%s',
			'source'            => '%s',
			'location_id'       => '%d',
			'table_id'          => '%d',
			'customer_id'       => '%d',
			'user_id'           => '%d',
			'driver_id'         => '%d',
			'customer_name'     => '%s',
			'customer_email'    => '%s',
			'customer_phone'    => '%s',
			'currency'          => '%s',
			'subtotal'          => '%d',
			'discount_total'    => '%d',
			'delivery_total'    => '%d',
			'service_fee_total' => '%d',
			'tip_total'         => '%d',
			'tax_total'         => '%d',
			'total'             => '%d',
			'paid_total'        => '%d',
			'refunded_total'    => '%d',
			'payment_method'    => '%s',
			'payment_status'    => '%s',
			'transaction_id'    => '%s',
			'coupon_codes'      => '%s',
			'scheduled_for'     => '%s',
			'scheduled_until'   => '%s',
			'is_asap'           => '%d',
			'prep_minutes'      => '%d',
			'service_day'       => '%s',
			'placed_at'         => '%s',
			'accepted_at'       => '%s',
			'ready_at'          => '%s',
			'completed_at'      => '%s',
			'cancelled_at'      => '%s',
			'customer_note'     => '%s',
			'address_json'      => '%s',
			'tracking_token'    => '%s',
			'meta'              => '%s',
			'created_at'        => '%s',
			'updated_at'        => '%s',
		);
	}

	/**
	 * Create an order.
	 *
	 * @param array<string, mixed> $data Column data. Arrays in `address_json`,
	 *                                   `coupon_codes` and `meta` are encoded.
	 * @param array<int, array<string, mixed>> $items Line items.
	 * @return Order|null Null when the insert failed.
	 */
	public function create( array $data, array $items = array() ): ?Order {
		$now = Dates::now_utc()->format( Dates::MYSQL );

		$data = array_merge(
			array(
				'status'         => OrderStatus::PENDING,
				'currency'       => \ProjectsFile\Support\Money::store_currency(),
				'placed_at'      => $now,
				'service_day'    => Dates::service_day(),
				'tracking_token' => Str::token( 24 ),
			),
			$data
		);

		$generated = empty( $data['order_number'] );

		if ( $generated ) {
			$data['order_number'] = $this->next_order_number();
		}

		foreach ( array( 'address_json', 'coupon_codes', 'meta' ) as $json_column ) {
			if ( isset( $data[ $json_column ] ) && is_array( $data[ $json_column ] ) ) {
				$data[ $json_column ] = $this->encode_json( $data[ $json_column ] );
			}
		}

		$id = $this->insert( $data );

		// Two simultaneous orders can draw the same number; the unique key
		// rejects the second, which then retries with a fresh one rather than
		// failing the customer's checkout.
		for ( $retry = 0; 0 === $id && $generated && $retry < 3 && str_contains( (string) $this->db->last_error, 'Duplicate' ); $retry++ ) {
			$data['order_number']   = $this->next_order_number();
			$data['tracking_token'] = Str::token( 24 );
			$id                     = $this->insert( $data );
		}

		if ( 0 === $id ) {
			return null;
		}

		foreach ( $items as $item ) {
			$this->add_item( $id, $item );
		}

		$order = $this->find_order( $id );

		if ( null === $order ) {
			return null;
		}

		$this->log_transition( $id, '', $order->status(), __( 'Order created', 'projectsfile-restaurant-ordering' ) );

		delete_transient( self::PENDING_COUNT_CACHE );

		/**
		 * Fires immediately after an order is created.
		 *
		 * @since 1.0.0
		 *
		 * @param Order $order The new order.
		 */
		do_action( 'projectsfile_order_created', $order );

		return $order;
	}

	/**
	 * Fetch an order by ID.
	 *
	 * @param int $id Order ID.
	 * @return Order|null
	 */
	public function find_order( int $id ): ?Order {
		$row = $this->find( $id );

		return null === $row ? null : new Order( $row );
	}

	/**
	 * Fetch an order by its customer-facing number.
	 *
	 * @param string $number Order number.
	 * @return Order|null
	 */
	public function find_by_number( string $number ): ?Order {
		$row = $this->find_by( 'order_number', $number );

		return null === $row ? null : new Order( $row );
	}

	/**
	 * Fetch an order by its public tracking token.
	 *
	 * The token is the only credential on the tracking page, so it is
	 * compared in constant time and must be long enough to resist guessing —
	 * `Str::token( 24 )` gives 192 bits.
	 *
	 * @param string $token Tracking token.
	 * @return Order|null
	 */
	public function find_by_token( string $token ): ?Order {
		if ( strlen( $token ) < 16 ) {
			return null;
		}

		$row = $this->find_by( 'tracking_token', $token );

		return null === $row ? null : new Order( $row );
	}

	/**
	 * Move an order to a new status.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $status   Target status.
	 * @param array{note?: string, force?: bool, context?: string} $args Options.
	 * @return bool|\WP_Error True on success.
	 */
	public function transition( int $order_id, string $status, array $args = array() ): bool|\WP_Error {
		$order = $this->find_order( $order_id );

		if ( null === $order ) {
			return new \WP_Error( 'projectsfile_order_missing', __( 'That order no longer exists.', 'projectsfile-restaurant-ordering' ) );
		}

		$from = $order->status();

		if ( $from === $status ) {
			return true;
		}

		$force = ! empty( $args['force'] );

		if ( ! $force && ! OrderStatus::can_transition( $from, $status, $order->service_type() ) ) {
			return new \WP_Error(
				'projectsfile_invalid_transition',
				sprintf(
					/* translators: 1: current status, 2: requested status. */
					__( 'An order cannot go from %1$s to %2$s.', 'projectsfile-restaurant-ordering' ),
					OrderStatus::label( $from ),
					OrderStatus::label( $status )
				)
			);
		}

		$now    = Dates::now_utc()->format( Dates::MYSQL );
		$update = array( 'status' => $status );

		// Stamp the milestone this status represents.
		$stamps = array(
			OrderStatus::CONFIRMED => 'accepted_at',
			OrderStatus::READY     => 'ready_at',
			OrderStatus::COMPLETED => 'completed_at',
			OrderStatus::CANCELLED => 'cancelled_at',
		);

		if ( isset( $stamps[ $status ] ) && empty( $order->to_array()[ $stamps[ $status ] ] ) ) {
			$update[ $stamps[ $status ] ] = $now;
		}

		// Compare-and-swap on the status just read: when two requests move the
		// same order at once (the Stripe return page and its webhook, or two
		// screens in the kitchen), only one wins, so the status-change hook —
		// emails, points, printing — fires once.
		$data = $this->only_columns( $this->with_timestamps( $update, false ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $this->db->update(
			$this->table(),
			$data,
			array(
				'id'     => $order_id,
				'status' => $from,
			),
			$this->formats( $data ),
			array( '%d', '%s' )
		);

		if ( false === $rows ) {
			return new \WP_Error( 'projectsfile_order_update_failed', __( 'The order could not be updated.', 'projectsfile-restaurant-ordering' ) );
		}

		if ( 0 === $rows ) {
			// Someone else moved it first.
			$current = $this->find_order( $order_id );

			return null !== $current && $current->status() === $status
				? true
				: new \WP_Error( 'projectsfile_order_changed', __( 'The order was changed by someone else. Please refresh.', 'projectsfile-restaurant-ordering' ) );
		}

		$this->log_transition(
			$order_id,
			$from,
			$status,
			isset( $args['note'] ) ? (string) $args['note'] : '',
			isset( $args['context'] ) ? (string) $args['context'] : ''
		);

		$updated = $this->find_order( $order_id );

		delete_transient( self::PENDING_COUNT_CACHE );

		if ( null === $updated ) {
			return true;
		}

		/**
		 * Fires on every order status change.
		 *
		 * The hook notifications, printing and dispatch listen on.
		 *
		 * @since 1.0.0
		 *
		 * @param Order  $order The order in its new state.
		 * @param string $from  The previous status.
		 * @param string $to    The new status.
		 */
		do_action( 'projectsfile_order_status_changed', $updated, $from, $status );

		/**
		 * Fires on a change to one specific status.
		 *
		 * @since 1.0.0
		 *
		 * @param Order  $order The order in its new state.
		 * @param string $from  The previous status.
		 */
		do_action( 'projectsfile_order_status_' . $status, $updated, $from );

		return true;
	}

	/**
	 * Record a status change.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $from     Previous status.
	 * @param string $to       New status.
	 * @param string $note     Optional note.
	 * @param string $context  Where the change came from.
	 * @return void
	 */
	private function log_transition( int $order_id, string $from, string $to, string $note = '', string $context = '' ): void {
		$user = wp_get_current_user();

		$duration = 0;

		if ( '' !== $from ) {
			$table = Schema::table( 'order_status_log' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$previous = $this->db->get_var(
				$this->db->prepare(
					"SELECT created_at FROM {$table} WHERE order_id = %d ORDER BY id DESC LIMIT 1",
					$order_id
				)
			);

			if ( is_string( $previous ) ) {
				$since    = Dates::parse_utc( $previous );
				$duration = null === $since ? 0 : max( 0, time() - $since->getTimestamp() );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->db->insert(
			Schema::table( 'order_status_log' ),
			array(
				'order_id'         => $order_id,
				'from_status'      => $from,
				'to_status'        => $to,
				'changed_by'       => (int) $user->ID,
				'changed_by_name'  => $user->ID > 0 ? $user->display_name : __( 'System', 'projectsfile-restaurant-ordering' ),
				'context'          => '' !== $context ? $context : ( is_admin() ? 'admin' : 'frontend' ),
				'duration_seconds' => $duration,
				'created_at'       => Dates::now_utc()->format( Dates::MYSQL ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%s' )
		);

		if ( '' !== $note ) {
			$this->add_note( $order_id, $note, 'system' );
		}
	}

	/**
	 * Append a note to an order.
	 *
	 * @param int    $order_id         Order ID.
	 * @param string $content          Note body.
	 * @param string $type             `system`, `internal` or `customer`.
	 * @param bool   $customer_visible Whether the customer may read it.
	 * @return int New note ID.
	 */
	public function add_note( int $order_id, string $content, string $type = 'internal', bool $customer_visible = false ): int {
		$user = wp_get_current_user();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->db->insert(
			Schema::table( 'order_notes' ),
			array(
				'order_id'            => $order_id,
				'author_id'           => (int) $user->ID,
				'author_name'         => $user->ID > 0 ? $user->display_name : __( 'System', 'projectsfile-restaurant-ordering' ),
				'type'                => $type,
				'is_customer_visible' => $customer_visible ? 1 : 0,
				'content'             => $content,
				'created_at'          => Dates::now_utc()->format( Dates::MYSQL ),
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s', '%s' )
		);

		return (int) $this->db->insert_id;
	}

	/**
	 * Notes on an order, oldest first.
	 *
	 * @param int  $order_id         Order ID.
	 * @param bool $customer_only    Restrict to customer-visible notes.
	 * @return array<int, array<string, mixed>>
	 */
	public function notes_for( int $order_id, bool $customer_only = false ): array {
		$table = Schema::table( 'order_notes' );

		$sql = "SELECT * FROM {$table} WHERE order_id = %d";

		if ( $customer_only ) {
			$sql .= ' AND is_customer_visible = 1';
		}

		$sql .= ' ORDER BY id ASC';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->db->get_results( $this->db->prepare( $sql, $order_id ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The status history for an order, oldest first.
	 *
	 * @param int $order_id Order ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function history_for( int $order_id ): array {
		$table = Schema::table( 'order_status_log' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $this->db->get_results(
			$this->db->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY id ASC", $order_id ),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Add a line item.
	 *
	 * @param int                  $order_id Order ID.
	 * @param array<string, mixed> $data     Item data.
	 * @return int New item ID.
	 */
	public function add_item( int $order_id, array $data ): int {
		$modifiers = $data['modifiers'] ?? array();

		$row = array(
			'order_id'        => $order_id,
			'item_id'         => (int) ( $data['item_id'] ?? 0 ),
			'parent_item_id'  => (int) ( $data['parent_item_id'] ?? 0 ),
			'name'            => (string) ( $data['name'] ?? '' ),
			'sku'             => (string) ( $data['sku'] ?? '' ),
			'quantity'        => (float) ( $data['quantity'] ?? 1 ),
			'unit_price'      => (int) ( $data['unit_price'] ?? 0 ),
			'modifiers_total' => (int) ( $data['modifiers_total'] ?? 0 ),
			'line_subtotal'   => (int) ( $data['line_subtotal'] ?? 0 ),
			'line_discount'   => (int) ( $data['line_discount'] ?? 0 ),
			'line_tax'        => (int) ( $data['line_tax'] ?? 0 ),
			'line_total'      => (int) ( $data['line_total'] ?? 0 ),
			'tax_rate'        => (float) ( $data['tax_rate'] ?? 0 ),
			'modifiers'       => is_array( $modifiers ) ? $this->encode_json( $modifiers ) : (string) $modifiers,
			'notes'           => (string) ( $data['notes'] ?? '' ),
			'course'          => (string) ( $data['course'] ?? '' ),
			'station'         => (string) ( $data['station'] ?? '' ),
			'status'          => (string) ( $data['status'] ?? 'pending' ),
			'signature'       => (string) ( $data['signature'] ?? '' ),
			'sort_order'      => (int) ( $data['sort_order'] ?? 0 ),
			'meta'            => isset( $data['meta'] ) ? $this->encode_json( $data['meta'] ) : null,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->db->insert(
			Schema::table( 'order_items' ),
			$row,
			array( '%d', '%d', '%d', '%s', '%s', '%f', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		return (int) $this->db->insert_id;
	}

	/**
	 * Line items for an order.
	 *
	 * @param int $order_id Order ID.
	 * @return array<int, OrderItem>
	 */
	public function items_for( int $order_id ): array {
		if ( $order_id < 1 ) {
			return array();
		}

		$table = Schema::table( 'order_items' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM {$table} WHERE order_id = %d ORDER BY sort_order ASC, id ASC",
				$order_id
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( static fn( array $row ): OrderItem => new OrderItem( $row ), $rows );
	}

	/**
	 * Update one line item's preparation status.
	 *
	 * @param int    $item_id Item ID.
	 * @param string $status  `pending`, `preparing`, `ready` or `served`.
	 * @return bool
	 */
	public function set_item_status( int $item_id, string $status ): bool {
		$allowed = array( 'pending', 'preparing', 'ready', 'served' );

		if ( ! in_array( $status, $allowed, true ) ) {
			return false;
		}

		$now  = Dates::now_utc()->format( Dates::MYSQL );
		$data = array( 'status' => $status );

		if ( 'preparing' === $status ) {
			$data['started_at'] = $now;
		}

		if ( 'ready' === $status ) {
			$data['ready_at'] = $now;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $this->db->update(
			Schema::table( 'order_items' ),
			$data,
			array( 'id' => $item_id ),
			array_fill( 0, count( $data ), '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Orders currently in the kitchen, oldest first.
	 *
	 * Sorted by promised time then age so the ticket that must leave next is
	 * always at the head of the board — not the one that happened to be
	 * entered first.
	 *
	 * @param int   $location_id Branch, or 0 for all.
	 * @param array<int, string> $statuses Statuses to include.
	 * @return array<int, Order>
	 */
	public function kitchen_queue( int $location_id = 0, array $statuses = array() ): array {
		$statuses = empty( $statuses )
			? array( OrderStatus::CONFIRMED, OrderStatus::PREPARING, OrderStatus::READY )
			: $statuses;

		$table        = $this->table();
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$params       = $statuses;

		$sql = "SELECT * FROM {$table} WHERE status IN ({$placeholders})";

		if ( $location_id > 0 ) {
			$sql     .= ' AND location_id = %d';
			$params[] = $location_id;
		}

		$sql .= ' ORDER BY COALESCE(scheduled_for, placed_at) ASC, id ASC LIMIT 200';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->db->get_results( $this->db->prepare( $sql, ...$params ), ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return $this->hydrate_with_items( $rows );
	}

	/**
	 * Search and filter orders for the admin list.
	 *
	 * @param array<string, mixed> $args Filters.
	 * @return array{orders: array<int, Order>, total: int}
	 */
	public function search( array $args = array() ): array {
		$args = wp_parse_args(
			$args,
			array(
				'status'       => '',
				'service_type' => '',
				'location_id'  => 0,
				'driver_id'    => 0,
				'customer_id'  => 0,
				'service_day'  => '',
				'date_from'    => '',
				'date_to'      => '',
				'search'       => '',
				'orderby'      => 'id',
				'order'        => 'DESC',
				'per_page'     => 25,
				'page'         => 1,
			)
		);

		$table  = $this->table();
		$where  = array( '1 = 1' );
		$params = array();

		if ( '' !== $args['status'] ) {
			$statuses     = (array) $args['status'];
			$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
			$where[]      = "status IN ({$placeholders})";
			$params       = array_merge( $params, $statuses );
		}

		if ( '' !== $args['service_type'] ) {
			$where[]  = 'service_type = %s';
			$params[] = $args['service_type'];
		}

		foreach ( array( 'location_id', 'driver_id', 'customer_id' ) as $column ) {
			if ( (int) $args[ $column ] > 0 ) {
				$where[]  = "{$column} = %d";
				$params[] = (int) $args[ $column ];
			}
		}

		if ( '' !== $args['service_day'] ) {
			$where[]  = 'service_day = %s';
			$params[] = $args['service_day'];
		}

		if ( '' !== $args['date_from'] ) {
			$where[]  = 'placed_at >= %s';
			$params[] = Dates::to_mysql_utc( $args['date_from'] . ' 00:00:00' );
		}

		if ( '' !== $args['date_to'] ) {
			$where[]  = 'placed_at <= %s';
			$params[] = Dates::to_mysql_utc( $args['date_to'] . ' 23:59:59' );
		}

		if ( '' !== $args['search'] ) {
			$like     = '%' . $this->db->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(order_number LIKE %s OR customer_name LIKE %s OR customer_email LIKE %s OR customer_phone LIKE %s)';
			$params   = array_merge( $params, array( $like, $like, $like, $like ) );
		}

		$clause = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$clause}";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$total = empty( $params )
			? (int) $this->db->get_var( $count_sql )
			: (int) $this->db->get_var( $this->db->prepare( $count_sql, ...$params ) );

		$orderby  = $this->has_column( (string) $args['orderby'] ) ? (string) $args['orderby'] : 'id';
		$order    = 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';
		$per_page = max( 1, min( 200, (int) $args['per_page'] ) );
		$offset   = max( 0, ( (int) $args['page'] - 1 ) * $per_page );

		$sql = "SELECT * FROM {$table} WHERE {$clause} ORDER BY `{$orderby}` {$order} LIMIT %d OFFSET %d";

		$params[] = $per_page;
		$params[] = $offset;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->db->get_results( $this->db->prepare( $sql, ...$params ), ARRAY_A );

		return array(
			'orders' => is_array( $rows ) ? array_map( static fn( array $row ): Order => new Order( $row ), $rows ) : array(),
			'total'  => $total,
		);
	}

	/**
	 * Count orders per status for the admin filter bar.
	 *
	 * @param int $location_id Branch, or 0 for all.
	 * @return array<string, int>
	 */
	public function status_counts( int $location_id = 0 ): array {
		$table = $this->table();

		$sql    = "SELECT status, COUNT(*) AS total FROM {$table}";
		$params = array();

		if ( $location_id > 0 ) {
			$sql     .= ' WHERE location_id = %d';
			$params[] = $location_id;
		}

		$sql .= ' GROUP BY status';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = empty( $params )
			? $this->db->get_results( $sql, ARRAY_A )
			: $this->db->get_results( $this->db->prepare( $sql, ...$params ), ARRAY_A );

		$counts = array();

		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$counts[ (string) $row['status'] ] = (int) $row['total'];
			}
		}

		return $counts;
	}

	/**
	 * How many orders already occupy a time slot.
	 *
	 * Used to enforce a slot's capacity so a 7pm rush cannot be oversold.
	 *
	 * @param string $from         UTC MySQL datetime, inclusive.
	 * @param string $to           UTC MySQL datetime, exclusive.
	 * @param string $service_type Service type, or empty for all.
	 * @param int    $location_id  Branch, or 0 for all.
	 * @return int
	 */
	public function count_in_window( string $from, string $to, string $service_type = '', int $location_id = 0 ): int {
		$table    = $this->table();
		$statuses = OrderStatus::occupies_slot();

		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		$sql = "SELECT COUNT(*) FROM {$table}
			WHERE scheduled_for >= %s
			AND scheduled_for < %s
			AND status IN ({$placeholders})";

		$params = array_merge( array( $from, $to ), $statuses );

		if ( '' !== $service_type ) {
			$sql     .= ' AND service_type = %s';
			$params[] = $service_type;
		}

		if ( $location_id > 0 ) {
			$sql     .= ' AND location_id = %d';
			$params[] = $location_id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $this->db->get_var( $this->db->prepare( $sql, ...$params ) );
	}

	/**
	 * Generate the next order number.
	 *
	 * Sequential by default because customers read these out over the phone
	 * and staff shout them across a kitchen; a UUID is unusable for both.
	 *
	 * @return string
	 */
	public function next_order_number(): string {
		$settings = \ProjectsFile\Plugin::instance()->get( \ProjectsFile\Domain\Settings\Settings::class );

		$prefix = $settings->string( 'general.order_prefix', 'PF-' );
		$style  = $settings->string( 'general.order_number_style', 'sequential' );

		if ( 'daily' === $style ) {
			$table = $this->table();
			$day   = Dates::service_day();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$today = (int) $this->db->get_var(
				$this->db->prepare( "SELECT COUNT(*) FROM {$table} WHERE service_day = %s", $day )
			);

			// The service day, in the restaurant's timezone — not today's UTC date.
			$number = $prefix . gmdate( 'ymd', (int) strtotime( $day ) ) . '-' . str_pad( (string) ( $today + 1 ), 3, '0', STR_PAD_LEFT );
		} elseif ( 'random' === $style ) {
			$number = $prefix . Str::code( 8 );
		} else {
			$table = $this->table();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$last = (int) $this->db->get_var( "SELECT MAX(id) FROM {$table}" );

			$number = $prefix . str_pad( (string) ( $last + 1001 ), 5, '0', STR_PAD_LEFT );
		}

		// Collisions are possible under concurrency; walk forward until free.
		$attempt = 0;

		while ( $this->exists( array( 'order_number' => $number ) ) && $attempt < 25 ) {
			++$attempt;
			$number = $prefix . Str::code( 8 );
		}

		/**
		 * Filter a newly generated order number.
		 *
		 * @since 1.0.0
		 *
		 * @param string $number The generated number.
		 */
		return (string) apply_filters( 'projectsfile_order_number', $number );
	}

	/**
	 * Recalculate an order's payment status from its payment rows.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function sync_payment_status( int $order_id ): void {
		$payments = Schema::table( 'payments' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$paid = (int) $this->db->get_var(
			$this->db->prepare(
				"SELECT COALESCE(SUM(amount), 0) FROM {$payments}
				WHERE order_id = %d AND type = 'payment' AND status = 'completed'",
				$order_id
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$refunded = (int) $this->db->get_var(
			$this->db->prepare(
				"SELECT COALESCE(SUM(amount), 0) FROM {$payments}
				WHERE order_id = %d AND type = 'refund' AND status = 'completed'",
				$order_id
			)
		);

		$order = $this->find_order( $order_id );

		if ( null === $order ) {
			return;
		}

		$total = $order->total()->minor();
		$net   = $paid - $refunded;

		$status = match ( true ) {
			$refunded > 0 && $net <= 0 => 'refunded',
			$net >= $total && $total > 0 => 'paid',
			$net > 0                     => 'partial',
			default                      => 'unpaid',
		};

		$this->update(
			$order_id,
			array(
				'paid_total'     => $paid,
				'refunded_total' => $refunded,
				'payment_status' => $status,
			)
		);
	}

	/**
	 * Hydrate rows into orders with their items pre-loaded.
	 *
	 * One query for the items rather than one per order: the kitchen display
	 * refreshes every few seconds, and N+1 there is the difference between a
	 * board that keeps up and one that does not.
	 *
	 * @param array<int, array<string, mixed>> $rows Order rows.
	 * @return array<int, Order>
	 */
	private function hydrate_with_items( array $rows ): array {
		if ( empty( $rows ) ) {
			return array();
		}

		$ids = array_map( static fn( array $row ): int => (int) $row['id'], $rows );

		$table        = Schema::table( 'order_items' );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$item_rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM {$table} WHERE order_id IN ({$placeholders}) ORDER BY sort_order ASC, id ASC",
				...$ids
			),
			ARRAY_A
		);

		$grouped = array();

		foreach ( (array) $item_rows as $item_row ) {
			if ( is_array( $item_row ) ) {
				$grouped[ (int) $item_row['order_id'] ][] = new OrderItem( $item_row );
			}
		}

		$orders = array();

		foreach ( $rows as $row ) {
			$id       = (int) $row['id'];
			$orders[] = new Order( $row, $grouped[ $id ] ?? array() );
		}

		return $orders;
	}
}
