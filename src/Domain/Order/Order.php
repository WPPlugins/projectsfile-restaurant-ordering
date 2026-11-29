<?php
/**
 * Order entity.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Domain\Order;

use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Money;
use JsonSerializable;

defined( 'ABSPATH' ) || exit;

/**
 * A single order, hydrated from its database row.
 *
 * Reads are typed and total-aware; writes go through `OrderRepository`, which
 * owns transitions, logging and side effects. Keeping mutation out of the
 * entity means an order can be passed to a template or a REST response
 * without any risk of it saving itself halfway through rendering.
 */
final class Order implements JsonSerializable {

	/**
	 * The raw database row.
	 *
	 * @var array<string, mixed>
	 */
	private array $row;

	/**
	 * Line items, lazily loaded.
	 *
	 * @var array<int, OrderItem>|null
	 */
	private ?array $items = null;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed>       $row   Database row.
	 * @param array<int, OrderItem>|null $items Pre-loaded items, if available.
	 */
	public function __construct( array $row, ?array $items = null ) {
		$this->row   = $row;
		$this->items = $items;
	}

	/**
	 * Primary key.
	 *
	 * @return int
	 */
	public function id(): int {
		return (int) ( $this->row['id'] ?? 0 );
	}

	/**
	 * The customer-facing order number.
	 *
	 * @return string
	 */
	public function number(): string {
		return (string) ( $this->row['order_number'] ?? '' );
	}

	/**
	 * Current status.
	 *
	 * @return string
	 */
	public function status(): string {
		return (string) ( $this->row['status'] ?? OrderStatus::PENDING );
	}

	/**
	 * Translated status label.
	 *
	 * @return string
	 */
	public function status_label(): string {
		return OrderStatus::label( $this->status() );
	}

	/**
	 * Service type: `delivery`, `pickup` or `dine_in`.
	 *
	 * @return string
	 */
	public function service_type(): string {
		return (string) ( $this->row['service_type'] ?? 'delivery' );
	}

	/**
	 * Translated service label.
	 *
	 * @return string
	 */
	public function service_label(): string {
		return match ( $this->service_type() ) {
			'pickup'  => __( 'Pickup', 'projectsfile-restaurant-ordering' ),
			'dine_in' => __( 'Dine in', 'projectsfile-restaurant-ordering' ),
			default   => __( 'Delivery', 'projectsfile-restaurant-ordering' ),
		};
	}

	/**
	 * Where the order came from: `web`, `qr`, `pos`, `phone` or `api`.
	 *
	 * @return string
	 */
	public function source(): string {
		return (string) ( $this->row['source'] ?? 'web' );
	}

	/**
	 * Branch the order belongs to.
	 *
	 * @return int
	 */
	public function location_id(): int {
		return (int) ( $this->row['location_id'] ?? 0 );
	}

	/**
	 * Table the order belongs to, or 0.
	 *
	 * @return int
	 */
	public function table_id(): int {
		return (int) ( $this->row['table_id'] ?? 0 );
	}

	/**
	 * ProjectsFile Restaurant Ordering customer record ID, or 0 for an unmatched guest.
	 *
	 * @return int
	 */
	public function customer_id(): int {
		return (int) ( $this->row['customer_id'] ?? 0 );
	}

	/**
	 * WordPress user ID, or 0 for a guest.
	 *
	 * @return int
	 */
	public function user_id(): int {
		return (int) ( $this->row['user_id'] ?? 0 );
	}

	/**
	 * Assigned driver, or 0.
	 *
	 * @return int
	 */
	public function driver_id(): int {
		return (int) ( $this->row['driver_id'] ?? 0 );
	}

	/**
	 * Customer name as given at checkout.
	 *
	 * @return string
	 */
	public function customer_name(): string {
		return (string) ( $this->row['customer_name'] ?? '' );
	}

	/**
	 * Customer email.
	 *
	 * @return string
	 */
	public function customer_email(): string {
		return (string) ( $this->row['customer_email'] ?? '' );
	}

	/**
	 * Customer phone.
	 *
	 * @return string
	 */
	public function customer_phone(): string {
		return (string) ( $this->row['customer_phone'] ?? '' );
	}

	/**
	 * Currency code.
	 *
	 * @return string
	 */
	public function currency(): string {
		$currency = (string) ( $this->row['currency'] ?? '' );

		return '' !== $currency ? $currency : Money::store_currency();
	}

	/**
	 * Subtotal before discounts, fees and tax.
	 *
	 * @return Money
	 */
	public function subtotal(): Money {
		return $this->money( 'subtotal' );
	}

	/**
	 * Total discount, as a positive amount.
	 *
	 * @return Money
	 */
	public function discount_total(): Money {
		return $this->money( 'discount_total' );
	}

	/**
	 * Delivery charge.
	 *
	 * @return Money
	 */
	public function delivery_total(): Money {
		return $this->money( 'delivery_total' );
	}

	/**
	 * Service fee.
	 *
	 * @return Money
	 */
	public function service_fee_total(): Money {
		return $this->money( 'service_fee_total' );
	}

	/**
	 * Tip.
	 *
	 * @return Money
	 */
	public function tip_total(): Money {
		return $this->money( 'tip_total' );
	}

	/**
	 * Tax.
	 *
	 * @return Money
	 */
	public function tax_total(): Money {
		return $this->money( 'tax_total' );
	}

	/**
	 * Grand total.
	 *
	 * @return Money
	 */
	public function total(): Money {
		return $this->money( 'total' );
	}

	/**
	 * Amount captured so far.
	 *
	 * @return Money
	 */
	public function paid_total(): Money {
		return $this->money( 'paid_total' );
	}

	/**
	 * Amount refunded so far.
	 *
	 * @return Money
	 */
	public function refunded_total(): Money {
		return $this->money( 'refunded_total' );
	}

	/**
	 * Amount still owed.
	 *
	 * Never negative: an overpayment is a refund to reconcile, not a
	 * balance the customer can spend.
	 *
	 * @return Money
	 */
	public function balance_due(): Money {
		return $this->total()->minus( $this->paid_total() )->at_least_zero();
	}

	/**
	 * Payment status: `unpaid`, `partial`, `paid` or `refunded`.
	 *
	 * @return string
	 */
	public function payment_status(): string {
		return (string) ( $this->row['payment_status'] ?? 'unpaid' );
	}

	/**
	 * Whether the order is fully paid.
	 *
	 * @return bool
	 */
	public function is_paid(): bool {
		return 'paid' === $this->payment_status() || $this->balance_due()->is_zero();
	}

	/**
	 * Payment method slug.
	 *
	 * @return string
	 */
	public function payment_method(): string {
		return (string) ( $this->row['payment_method'] ?? '' );
	}

	/**
	 * Whether the customer asked for it as soon as possible.
	 *
	 * @return bool
	 */
	public function is_asap(): bool {
		return ! empty( $this->row['is_asap'] );
	}

	/**
	 * The requested service time, in the store's timezone.
	 *
	 * @return \DateTimeImmutable|null
	 */
	public function scheduled_for(): ?\DateTimeImmutable {
		return Dates::parse_utc( $this->row['scheduled_for'] ?? null )?->setTimezone( Dates::timezone() );
	}

	/**
	 * When the order was placed.
	 *
	 * @return \DateTimeImmutable|null
	 */
	public function placed_at(): ?\DateTimeImmutable {
		return Dates::parse_utc( $this->row['placed_at'] ?? $this->row['created_at'] ?? null );
	}

	/**
	 * When the order was completed.
	 *
	 * @return \DateTimeImmutable|null
	 */
	public function completed_at(): ?\DateTimeImmutable {
		return Dates::parse_utc( $this->row['completed_at'] ?? null );
	}

	/**
	 * How long the order has been open, in whole minutes.
	 *
	 * The number the kitchen display sizes its urgency on.
	 *
	 * @return int
	 */
	public function age_minutes(): int {
		return Dates::minutes_since( $this->row['placed_at'] ?? $this->row['created_at'] ?? null );
	}

	/**
	 * Minutes until the promised time. Negative once late.
	 *
	 * @return int|null Null when there is no promised time.
	 */
	public function minutes_until_due(): ?int {
		$due = $this->scheduled_for();

		if ( null === $due ) {
			return null;
		}

		return (int) floor( ( $due->getTimestamp() - time() ) / MINUTE_IN_SECONDS );
	}

	/**
	 * Whether the promised time has passed while the order is still open.
	 *
	 * @return bool
	 */
	public function is_late(): bool {
		if ( OrderStatus::is_terminal( $this->status() ) ) {
			return false;
		}

		$remaining = $this->minutes_until_due();

		return null !== $remaining && $remaining < 0;
	}

	/**
	 * The service day this order belongs to.
	 *
	 * @return string
	 */
	public function service_day(): string {
		$stored = (string) ( $this->row['service_day'] ?? '' );

		if ( '' !== $stored && '0000-00-00' !== $stored ) {
			return $stored;
		}

		return Dates::service_day( $this->row['placed_at'] ?? $this->row['created_at'] ?? null );
	}

	/**
	 * Note the customer left at checkout.
	 *
	 * @return string
	 */
	public function customer_note(): string {
		return (string) ( $this->row['customer_note'] ?? '' );
	}

	/**
	 * The delivery address, as captured at checkout.
	 *
	 * Stored as a snapshot rather than a reference: a customer editing their
	 * saved address next month must not rewrite where last month's order
	 * actually went.
	 *
	 * @return array<string, mixed>
	 */
	public function address(): array {
		$raw = $this->row['address_json'] ?? '';

		if ( is_array( $raw ) ) {
			return $raw;
		}

		$decoded = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * A one-line formatted address.
	 *
	 * @return string
	 */
	public function address_line(): string {
		$address = $this->address();

		$parts = array_filter(
			array(
				$address['line1'] ?? '',
				$address['line2'] ?? '',
				$address['city'] ?? '',
				$address['postcode'] ?? '',
			),
			static fn( $part ): bool => is_string( $part ) && '' !== trim( $part )
		);

		return implode( ', ', $parts );
	}

	/**
	 * Coupon codes applied.
	 *
	 * @return array<int, string>
	 */
	public function coupon_codes(): array {
		$raw = $this->row['coupon_codes'] ?? '';

		if ( is_array( $raw ) ) {
			return array_values( array_filter( $raw, 'is_string' ) );
		}

		$decoded = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;

		return is_array( $decoded ) ? array_values( array_filter( $decoded, 'is_string' ) ) : array();
	}

	/**
	 * The public tracking token.
	 *
	 * @return string
	 */
	public function tracking_token(): string {
		return (string) ( $this->row['tracking_token'] ?? '' );
	}

	/**
	 * The customer-facing tracking URL.
	 *
	 * @return string
	 */
	public function tracking_url(): string {
		$token = $this->tracking_token();

		if ( '' === $token ) {
			return '';
		}

		/**
		 * Filter the order tracking URL.
		 *
		 * @since 1.0.0
		 *
		 * @param string $url   The tracking URL.
		 * @param Order  $order The order.
		 */
		return (string) apply_filters(
			'projectsfile_order_tracking_url',
			add_query_arg( 'projectsfile_track', $token, home_url( '/' ) ),
			$this
		);
	}

	/**
	 * Line items.
	 *
	 * @return array<int, OrderItem>
	 */
	public function items(): array {
		if ( null !== $this->items ) {
			return $this->items;
		}

		$this->items = \ProjectsFile\Plugin::instance()
			->get( OrderRepository::class )
			->items_for( $this->id() );

		return $this->items;
	}

	/**
	 * Total number of units across all lines.
	 *
	 * @return float
	 */
	public function item_count(): float {
		$count = 0.0;

		foreach ( $this->items() as $item ) {
			$count += $item->quantity();
		}

		return $count;
	}

	/**
	 * One value from the order's meta bag.
	 *
	 * @param string $key     Meta key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function meta( string $key, mixed $default = null ): mixed {
		$raw = $this->row['meta'] ?? '';

		$meta = is_array( $raw )
			? $raw
			: ( is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : array() );

		if ( ! is_array( $meta ) ) {
			return $default;
		}

		return $meta[ $key ] ?? $default;
	}

	/**
	 * The underlying row.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->row;
	}

	/**
	 * Read a monetary column as `Money`.
	 *
	 * @param string $column Column name.
	 * @return Money
	 */
	private function money( string $column ): Money {
		return Money::from_minor( (int) ( $this->row[ $column ] ?? 0 ), $this->currency() );
	}

	/**
	 * The shape sent to the admin UI, the REST API and the KDS.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'              => $this->id(),
			'number'          => $this->number(),
			'status'          => $this->status(),
			'status_label'    => $this->status_label(),
			'status_tone'     => OrderStatus::tone( $this->status() ),
			'service_type'    => $this->service_type(),
			'service_label'   => $this->service_label(),
			'source'          => $this->source(),
			'location_id'     => $this->location_id(),
			'table_id'        => $this->table_id(),
			'driver_id'       => $this->driver_id(),
			'customer'        => array(
				'id'    => $this->customer_id(),
				'name'  => $this->customer_name(),
				'email' => $this->customer_email(),
				'phone' => $this->customer_phone(),
			),
			'address'         => $this->address(),
			'address_line'    => $this->address_line(),
			'totals'          => array(
				'subtotal'    => $this->subtotal(),
				'discount'    => $this->discount_total(),
				'delivery'    => $this->delivery_total(),
				'service_fee' => $this->service_fee_total(),
				'tip'         => $this->tip_total(),
				'tax'         => $this->tax_total(),
				'total'       => $this->total(),
				'paid'        => $this->paid_total(),
				'balance'     => $this->balance_due(),
			),
			'payment'         => array(
				'status'  => $this->payment_status(),
				'method'  => $this->payment_method(),
				'is_paid' => $this->is_paid(),
			),
			'is_asap'         => $this->is_asap(),
			'scheduled_for'   => $this->scheduled_for()?->format( DATE_ATOM ),
			'placed_at'       => $this->placed_at()?->format( DATE_ATOM ),
			'age_minutes'     => $this->age_minutes(),
			'minutes_due'     => $this->minutes_until_due(),
			'is_late'         => $this->is_late(),
			'customer_note'   => $this->customer_note(),
			'coupon_codes'    => $this->coupon_codes(),
			'tracking_url'    => $this->tracking_url(),
			'items'           => $this->items(),
			'item_count'      => $this->item_count(),
		);
	}
}
