<?php
/**
 * Order line item.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Domain\Order;

use ProjectsFile\Support\Money;
use JsonSerializable;

defined( 'ABSPATH' ) || exit;

/**
 * One line on an order.
 *
 * The line stores the item's name, price and chosen modifiers as they were
 * at the moment of ordering. When the kitchen raises the price of a burger
 * next week, last week's receipt must still say what the customer actually
 * paid — a live lookup would silently rewrite history.
 */
final class OrderItem implements JsonSerializable {

	/**
	 * The raw database row.
	 *
	 * @var array<string, mixed>
	 */
	private array $row;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $row Database row.
	 */
	public function __construct( array $row ) {
		$this->row = $row;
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
	 * Parent order ID.
	 *
	 * @return int
	 */
	public function order_id(): int {
		return (int) ( $this->row['order_id'] ?? 0 );
	}

	/**
	 * The menu item this line came from.
	 *
	 * @return int
	 */
	public function item_id(): int {
		return (int) ( $this->row['item_id'] ?? 0 );
	}

	/**
	 * Item name as ordered.
	 *
	 * @return string
	 */
	public function name(): string {
		return (string) ( $this->row['name'] ?? '' );
	}

	/**
	 * SKU as ordered.
	 *
	 * @return string
	 */
	public function sku(): string {
		return (string) ( $this->row['sku'] ?? '' );
	}

	/**
	 * Quantity. Decimal so a line can be sold by weight.
	 *
	 * @return float
	 */
	public function quantity(): float {
		return (float) ( $this->row['quantity'] ?? 1 );
	}

	/**
	 * Quantity formatted for display, without a pointless `.000`.
	 *
	 * @return string
	 */
	public function quantity_label(): string {
		$quantity = $this->quantity();

		return floor( $quantity ) === $quantity
			? (string) (int) $quantity
			: rtrim( rtrim( number_format( $quantity, 3, '.', '' ), '0' ), '.' );
	}

	/**
	 * Base price for one unit, before modifiers.
	 *
	 * @return Money
	 */
	public function unit_price(): Money {
		return Money::from_minor( (int) ( $this->row['unit_price'] ?? 0 ) );
	}

	/**
	 * Modifier cost for one unit.
	 *
	 * @return Money
	 */
	public function modifiers_total(): Money {
		return Money::from_minor( (int) ( $this->row['modifiers_total'] ?? 0 ) );
	}

	/**
	 * Line subtotal before discount and tax.
	 *
	 * @return Money
	 */
	public function subtotal(): Money {
		return Money::from_minor( (int) ( $this->row['line_subtotal'] ?? 0 ) );
	}

	/**
	 * Discount attributed to this line.
	 *
	 * @return Money
	 */
	public function discount(): Money {
		return Money::from_minor( (int) ( $this->row['line_discount'] ?? 0 ) );
	}

	/**
	 * Tax on this line.
	 *
	 * @return Money
	 */
	public function tax(): Money {
		return Money::from_minor( (int) ( $this->row['line_tax'] ?? 0 ) );
	}

	/**
	 * Line total.
	 *
	 * @return Money
	 */
	public function total(): Money {
		return Money::from_minor( (int) ( $this->row['line_total'] ?? 0 ) );
	}

	/**
	 * Chosen modifiers, as recorded at order time.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function modifiers(): array {
		$raw = $this->row['modifiers'] ?? '';

		if ( is_array( $raw ) ) {
			return $raw;
		}

		$decoded = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * A flat, readable summary of the chosen modifiers.
	 *
	 * What gets printed on the kitchen ticket, where "Large · No onions ·
	 * Extra cheese" has to be legible at a glance under heat lamps.
	 *
	 * @param string $separator Glue between options.
	 * @return string
	 */
	public function modifier_summary( string $separator = ' · ' ): string {
		$parts = array();

		foreach ( $this->modifiers() as $group ) {
			$options = $group['options'] ?? array();

			if ( ! is_array( $options ) ) {
				continue;
			}

			foreach ( $options as $option ) {
				if ( ! is_array( $option ) || empty( $option['name'] ) ) {
					continue;
				}

				$quantity = isset( $option['quantity'] ) ? (int) $option['quantity'] : 1;
				$label    = (string) $option['name'];

				$parts[] = $quantity > 1 ? sprintf( '%1$d× %2$s', $quantity, $label ) : $label;
			}
		}

		return implode( $separator, $parts );
	}

	/**
	 * The customer's note for this line, e.g. "no ice".
	 *
	 * @return string
	 */
	public function notes(): string {
		return (string) ( $this->row['notes'] ?? '' );
	}

	/**
	 * The course this line belongs to: `starter`, `main`, `dessert`.
	 *
	 * @return string
	 */
	public function course(): string {
		return (string) ( $this->row['course'] ?? '' );
	}

	/**
	 * The kitchen station that prepares this line.
	 *
	 * @return string
	 */
	public function station(): string {
		return (string) ( $this->row['station'] ?? '' );
	}

	/**
	 * Per-line preparation status.
	 *
	 * @return string
	 */
	public function status(): string {
		return (string) ( $this->row['status'] ?? 'pending' );
	}

	/**
	 * Whether the kitchen has marked this line ready.
	 *
	 * @return bool
	 */
	public function is_ready(): bool {
		return 'ready' === $this->status();
	}

	/**
	 * The signature used to merge identical cart lines.
	 *
	 * @return string
	 */
	public function signature(): string {
		return (string) ( $this->row['signature'] ?? '' );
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
	 * JSON shape for the admin UI, receipts and the KDS.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'                => $this->id(),
			'item_id'           => $this->item_id(),
			'name'              => $this->name(),
			'sku'               => $this->sku(),
			'quantity'          => $this->quantity(),
			'quantity_label'    => $this->quantity_label(),
			'unit_price'        => $this->unit_price(),
			'modifiers'         => $this->modifiers(),
			'modifier_summary'  => $this->modifier_summary(),
			'notes'             => $this->notes(),
			'course'            => $this->course(),
			'station'           => $this->station(),
			'status'            => $this->status(),
			'subtotal'          => $this->subtotal(),
			'total'             => $this->total(),
		);
	}
}
