<?php
/**
 * Server-side cart.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Domain\Cart;

use ProjectsFile\Database\Schema;
use ProjectsFile\Domain\Menu\MenuItem;
use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Plugin;
use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Money;
use ProjectsFile\Support\Str;
use JsonSerializable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

/**
 * The basket, held on the server.
 *
 * Server-side rather than in a browser session for three reasons that all
 * matter in a restaurant: a QR table order has to survive the diner locking
 * their phone; a customer who starts on mobile and finishes on a laptop
 * should not retype everything; and an abandoned basket is worth recovering,
 * which is impossible if it only ever existed in someone's tab.
 *
 * Prices are re-read from the menu on every recalculation. A basket is a
 * list of intentions, never a list of prices — otherwise a stale tab could
 * check out at yesterday's price.
 */
final class Cart implements JsonSerializable {

	/**
	 * Cookie holding the cart key.
	 */
	public const COOKIE = 'projectsfile_cart';

	/**
	 * How long an untouched cart survives.
	 */
	private const LIFETIME_DAYS = 14;

	/**
	 * The cart's public key.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Line items, keyed by signature.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $lines = array();

	/**
	 * Chosen service type.
	 *
	 * @var string
	 */
	private string $service_type = '';

	/**
	 * Chosen branch.
	 *
	 * @var int
	 */
	private int $location_id = 0;

	/**
	 * Table, when ordering from a QR code.
	 *
	 * @var int
	 */
	private int $table_id = 0;

	/**
	 * Applied coupon codes.
	 *
	 * @var array<int, string>
	 */
	private array $coupons = array();

	/**
	 * Loyalty points the customer asked to spend on this basket.
	 *
	 * @var int
	 */
	private int $points = 0;

	/**
	 * Memoised totals.
	 *
	 * @var array<string, Money>|null
	 */
	private ?array $totals = null;

	/**
	 * Constructor.
	 *
	 * @param string $key Cart key. Empty to start a new cart.
	 */
	public function __construct( string $key = '' ) {
		$this->key = '' !== $key ? $key : Str::token( 16 );

		$this->load();
	}

	/**
	 * The cart for the current visitor.
	 *
	 * @return self
	 */
	public static function current(): self {
		static $cart = null;

		if ( $cart instanceof self ) {
			return $cart;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		$key = isset( $_COOKIE[ self::COOKIE ] )
			? sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::COOKIE ] ) )
			: '';

		// Only accept a key that looks like one we issued.
		if ( ! preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $key ) ) {
			$key = '';
		}

		$cart = new self( $key );

		return $cart;
	}

	/**
	 * The cart key.
	 *
	 * @return string
	 */
	public function key(): string {
		return $this->key;
	}

	/**
	 * Add an item.
	 *
	 * @param int                  $item_id   Menu item ID.
	 * @param float                $quantity  Units to add.
	 * @param array<int, array{group_id: int, option_ids: array<int, int>, quantities?: array<int, int>}> $modifiers Chosen options.
	 * @param string               $notes     Line note, e.g. "no ice".
	 * @return true|WP_Error
	 */
	public function add( int $item_id, float $quantity = 1, array $modifiers = array(), string $notes = '' ): bool|WP_Error {
		$item = MenuItem::find( $item_id );

		if ( null === $item ) {
			return new WP_Error( 'projectsfile_item_missing', __( 'That item is no longer on the menu.', 'projectsfile-restaurant-ordering' ) );
		}

		if ( ! $item->is_available( $this->location_id ) ) {
			return new WP_Error(
				'projectsfile_item_unavailable',
				sprintf(
					/* translators: %s: item name. */
					__( '%s is not available right now.', 'projectsfile-restaurant-ordering' ),
					$item->name()
				)
			);
		}

		if ( $quantity <= 0 ) {
			return new WP_Error( 'projectsfile_bad_quantity', __( 'Choose at least one.', 'projectsfile-restaurant-ordering' ) );
		}

		// The dish editor promises a dish with no price cannot be ordered.
		if ( ! $item->price()->is_positive() ) {
			return new WP_Error(
				'projectsfile_item_unpriced',
				sprintf(
					/* translators: %s: item name. */
					__( '%s cannot be ordered yet.', 'projectsfile-restaurant-ordering' ),
					$item->name()
				)
			);
		}

		// Dishes are sold in whole portions; a fractional line would charge a fraction of the price.
		if ( (float) (int) $quantity !== $quantity ) {
			return new WP_Error( 'projectsfile_bad_quantity', __( 'Choose whole portions.', 'projectsfile-restaurant-ordering' ) );
		}

		$resolved = $this->resolve_modifiers( $item, $modifiers );

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$signature = Str::signature(
			array(
				'item'      => $item_id,
				'modifiers' => $resolved,
				'notes'     => $notes,
			)
		);

		$existing = $this->lines[ $signature ]['quantity'] ?? 0;
		$total    = $existing + $quantity;

		$max = $item->max_per_order();

		if ( $max > 0 && $total > $max ) {
			return new WP_Error(
				'projectsfile_max_per_order',
				sprintf(
					/* translators: 1: maximum quantity, 2: item name. */
					__( 'You can order at most %1$d × %2$s.', 'projectsfile-restaurant-ordering' ),
					$max,
					$item->name()
				)
			);
		}

		$this->lines[ $signature ] = array(
			'signature' => $signature,
			'item_id'   => $item_id,
			'quantity'  => $total,
			'modifiers' => $resolved,
			'notes'     => $notes,
			'added_at'  => $this->lines[ $signature ]['added_at'] ?? time(),
		);

		$this->save();

		/**
		 * Fires after an item is added to the cart.
		 *
		 * @since 1.0.0
		 *
		 * @param string $signature The line signature.
		 * @param Cart   $cart      The cart.
		 */
		do_action( 'projectsfile_cart_item_added', $signature, $this );

		return true;
	}

	/**
	 * Change a line's quantity. Zero removes it.
	 *
	 * @param string $signature Line signature.
	 * @param float  $quantity  New quantity.
	 * @return true|WP_Error
	 */
	public function update_quantity( string $signature, float $quantity ): bool|WP_Error {
		if ( ! isset( $this->lines[ $signature ] ) ) {
			return new WP_Error( 'projectsfile_line_missing', __( 'That item is no longer in your basket.', 'projectsfile-restaurant-ordering' ) );
		}

		if ( $quantity <= 0 ) {
			return $this->remove( $signature );
		}

		if ( (float) (int) $quantity !== $quantity ) {
			return new WP_Error( 'projectsfile_bad_quantity', __( 'Choose whole portions.', 'projectsfile-restaurant-ordering' ) );
		}

		// The same cap add() applies; otherwise the quantity stepper got round it.
		$item = MenuItem::find( (int) $this->lines[ $signature ]['item_id'] );
		$max  = null !== $item ? $item->max_per_order() : 0;

		if ( $max > 0 && $quantity > $max ) {
			return new WP_Error(
				'projectsfile_max_per_order',
				sprintf(
					/* translators: 1: maximum quantity, 2: item name. */
					__( 'You can order at most %1$d × %2$s.', 'projectsfile-restaurant-ordering' ),
					$max,
					$item->name()
				)
			);
		}

		$this->lines[ $signature ]['quantity'] = $quantity;

		$this->save();

		return true;
	}

	/**
	 * Remove a line.
	 *
	 * @param string $signature Line signature.
	 * @return true
	 */
	public function remove( string $signature ): bool {
		unset( $this->lines[ $signature ] );

		$this->save();

		return true;
	}

	/**
	 * Empty the cart.
	 *
	 * @return void
	 */
	public function clear(): void {
		$this->lines   = array();
		$this->coupons = array();
		$this->points  = 0;

		$this->save();
	}

	/**
	 * Whether the cart has no lines.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return empty( $this->lines );
	}

	/**
	 * Total units across all lines.
	 *
	 * @return float
	 */
	public function count(): float {
		return array_sum( array_column( $this->lines, 'quantity' ) );
	}

	/**
	 * The raw lines.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function lines(): array {
		return $this->lines;
	}

	/**
	 * Lines rendered for display, with live prices.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function contents(): array {
		$contents = array();

		foreach ( $this->lines as $signature => $line ) {
			$item = MenuItem::find( (int) $line['item_id'] );

			if ( null === $item ) {
				// The item was deleted from the menu; drop it silently rather
				// than showing a phantom line the customer cannot buy.
				unset( $this->lines[ $signature ] );
				continue;
			}

			$unit = $item->price();

			// Re-price extras from the menu as it is now: a basket left open
			// must not keep an old price, or an extra since withdrawn.
			[ $line['modifiers'], $mods_ok ] = $this->refresh_modifiers( $item, (array) $line['modifiers'] );
			$this->lines[ $signature ]['modifiers'] = $line['modifiers'];

			$mod_total = $this->modifier_total( $line['modifiers'] );
			$each      = $unit->plus( $mod_total );
			$quantity  = (float) $line['quantity'];

			$contents[] = array(
				'signature'   => $signature,
				'item_id'     => $item->id(),
				'name'        => $item->name(),
				'image'       => $item->image( 'thumbnail' ),
				'quantity'    => $quantity,
				'unit_price'  => $unit,
				'modifiers'   => $line['modifiers'],
				'modifierSum' => $mod_total,
				'each'        => $each,
				'subtotal'    => $each->times( $quantity ),
				'notes'       => (string) $line['notes'],
				'available'   => $mods_ok && $unit->is_positive() && $item->is_available( $this->location_id ),
				'station'     => $item->station(),
				'course'      => $item->course(),
			);
		}

		return $contents;
	}

	/**
	 * Cart totals.
	 *
	 * @return array<string, Money>
	 */
	public function totals(): array {
		if ( null !== $this->totals ) {
			return $this->totals;
		}

		$subtotal = Money::zero();

		foreach ( $this->contents() as $line ) {
			$subtotal = $subtotal->plus( $line['subtotal'] );
		}

		$discount = Money::zero();
		$delivery = Money::zero();
		$fee      = Money::zero();
		$tax      = Money::zero();

		/**
		 * Filter the cart discount.
		 *
		 * Promotions and loyalty redemption hook here.
		 *
		 * @since 1.0.0
		 *
		 * @param Money $discount The discount, as a positive amount.
		 * @param Cart  $cart     The cart.
		 */
		$discount = apply_filters( 'projectsfile_cart_discount', $discount, $this );

		/**
		 * Filter the delivery charge.
		 *
		 * @since 1.0.0
		 *
		 * @param Money $delivery The delivery charge.
		 * @param Cart  $cart     The cart.
		 */
		$delivery = apply_filters( 'projectsfile_cart_delivery_fee', $delivery, $this );

		/**
		 * Filter the service fee.
		 *
		 * @since 1.0.0
		 *
		 * @param Money $fee  The service fee.
		 * @param Cart  $cart The cart.
		 */
		$fee = apply_filters( 'projectsfile_cart_service_fee', $fee, $this );

		// A discount can never exceed the goods.
		if ( $discount->greater_than( $subtotal ) ) {
			$discount = $subtotal;
		}

		$taxable = $subtotal->minus( $discount )->plus( $delivery )->plus( $fee );

		/**
		 * Filter the tax due on the cart.
		 *
		 * @since 1.0.0
		 *
		 * @param Money $tax     The tax.
		 * @param Money $taxable The taxable base.
		 * @param Cart  $cart    The cart.
		 */
		$tax = apply_filters( 'projectsfile_cart_tax', $tax, $taxable, $this );

		$total = $taxable->plus( $tax )->at_least_zero();

		$this->totals = array(
			'subtotal'    => $subtotal,
			'discount'    => $discount,
			'delivery'    => $delivery,
			'service_fee' => $fee,
			'tax'         => $tax,
			'total'       => $total,
		);

		return $this->totals;
	}

	/**
	 * Whether the cart meets the minimum for its service type.
	 *
	 * @return true|WP_Error
	 */
	public function meets_minimum(): bool|WP_Error {
		// Minimums are set for pickup and delivery; a table order has none.
		if ( 'dine_in' === $this->service_type() ) {
			return true;
		}

		$settings = Plugin::instance()->get( Settings::class );

		$minimum = 'pickup' === $this->service_type()
			? $settings->int( 'services.min_order_pickup', 0 )
			: $settings->int( 'services.min_order_delivery', 0 );

		if ( $minimum <= 0 ) {
			return true;
		}

		$subtotal = $this->totals()['subtotal'];

		if ( $subtotal->minor() >= $minimum ) {
			return true;
		}

		return new WP_Error(
			'projectsfile_below_minimum',
			sprintf(
				/* translators: 1: minimum order amount, 2: amount still needed. */
				__( 'The minimum order is %1$s. Add %2$s more to check out.', 'projectsfile-restaurant-ordering' ),
				Money::from_minor( $minimum )->format(),
				Money::from_minor( $minimum - $subtotal->minor() )->format()
			)
		);
	}

	/**
	 * The chosen service type, falling back to the configured default.
	 *
	 * @return string
	 */
	public function service_type(): string {
		if ( '' !== $this->service_type ) {
			return $this->service_type;
		}

		$settings = Plugin::instance()->get( Settings::class );
		$default  = $settings->string( 'services.default', 'delivery' );

		return $settings->service_enabled( $default )
			? $default
			: ( $settings->enabled_services()[0] ?? 'pickup' );
	}

	/**
	 * Set the service type.
	 *
	 * @param string $service `delivery`, `pickup` or `dine_in`.
	 * @return true|WP_Error
	 */
	public function set_service_type( string $service ): bool|WP_Error {
		$settings = Plugin::instance()->get( Settings::class );

		if ( ! $settings->service_enabled( $service ) ) {
			return new WP_Error( 'projectsfile_service_unavailable', __( 'That order type is not available.', 'projectsfile-restaurant-ordering' ) );
		}

		$this->service_type = $service;
		$this->totals       = null;

		$this->save();

		return true;
	}

	/**
	 * The chosen branch.
	 *
	 * @return int
	 */
	public function location_id(): int {
		return $this->location_id;
	}

	/**
	 * Set the branch.
	 *
	 * @param int $location_id Branch ID.
	 * @return void
	 */
	public function set_location( int $location_id ): void {
		$this->location_id = $location_id;
		$this->totals      = null;

		$this->save();
	}

	/**
	 * The table this cart belongs to, when ordering from a QR code.
	 *
	 * @return int
	 */
	public function table_id(): int {
		return $this->table_id;
	}

	/**
	 * Display name of the table the basket is bound to, or '' when none.
	 *
	 * @return string
	 */
	public function table_name(): string {
		if ( $this->table_id <= 0 ) {
			return '';
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$name = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT name FROM %i WHERE id = %d",
				\ProjectsFile\Database\Schema::table( 'tables' ),
				$this->table_id
			)
		);

		return is_string( $name ) ? $name : '';
	}

	/**
	 * Bind the cart to a table.
	 *
	 * @param int $table_id Table ID.
	 * @return void
	 */
	public function set_table( int $table_id ): void {
		$this->table_id = $table_id;

		if ( $table_id > 0 ) {
			$this->service_type = 'dine_in';
		}

		$this->save();
	}

	/**
	 * Applied coupon codes.
	 *
	 * @return array<int, string>
	 */
	public function coupons(): array {
		return $this->coupons;
	}

	/**
	 * Apply a coupon code.
	 *
	 * @param string $code The code.
	 * @return true|WP_Error
	 */
	public function apply_coupon( string $code ): bool|WP_Error {
		$code = strtoupper( trim( $code ) );

		if ( '' === $code ) {
			return new WP_Error( 'projectsfile_empty_coupon', __( 'Enter a code.', 'projectsfile-restaurant-ordering' ) );
		}

		if ( in_array( $code, $this->coupons, true ) ) {
			return new WP_Error( 'projectsfile_coupon_applied', __( 'That code is already applied.', 'projectsfile-restaurant-ordering' ) );
		}

		/**
		 * Filter whether a coupon may be applied.
		 *
		 * The promotions module validates the code here and returns a
		 * `WP_Error` explaining why not.
		 *
		 * @since 1.0.0
		 *
		 * @param true|WP_Error $valid Whether the coupon is usable.
		 * @param string        $code  The code.
		 * @param Cart          $cart  The cart.
		 */
		// Without a module that validates codes, nothing can give a discount,
		// so accepting the code would only mislead the customer.
		if ( ! has_filter( 'projectsfile_validate_coupon' ) ) {
			return new WP_Error( 'projectsfile_coupon_unknown', __( 'That code is not valid.', 'projectsfile-restaurant-ordering' ) );
		}

		$valid = apply_filters( 'projectsfile_validate_coupon', true, $code, $this );

		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$this->coupons[] = $code;
		$this->totals    = null;

		$this->save();

		return true;
	}

	/**
	 * Points requested for redemption. The Loyalty module decides how many
	 * of them actually apply.
	 *
	 * @return int
	 */
	public function points(): int {
		return $this->points;
	}

	/**
	 * Ask to spend loyalty points on this basket.
	 *
	 * @param int $points Points, 0 to stop using them.
	 * @return void
	 */
	public function set_points( int $points ): void {
		$this->points = max( 0, $points );
		$this->totals = null;

		$this->save();
	}

	/**
	 * Remove a coupon.
	 *
	 * @param string $code The code.
	 * @return void
	 */
	public function remove_coupon( string $code ): void {
		$this->coupons = array_values( array_diff( $this->coupons, array( strtoupper( trim( $code ) ) ) ) );
		$this->totals  = null;

		$this->save();
	}

	/**
	 * Validate and price the chosen modifiers.
	 *
	 * Prices come from the database, never from the request, and the group's
	 * min/max rules are enforced here rather than trusted from the browser.
	 *
	 * @param MenuItem                        $item      The item.
	 * @param array<int, array<string, mixed>> $modifiers Raw selections.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function resolve_modifiers( MenuItem $item, array $modifiers ): array|WP_Error {
		$groups   = $item->modifier_groups();
		$selected = array();

		// Index the submitted selections by group.
		$by_group = array();

		foreach ( $modifiers as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['group_id'] ) ) {
				continue;
			}

			$by_group[ (int) $entry['group_id'] ] = array_map( 'intval', (array) ( $entry['option_ids'] ?? array() ) );
		}

		foreach ( $groups as $group ) {
			$chosen_ids = $by_group[ $group['id'] ] ?? array();

			$options = array();

			foreach ( $group['options'] as $option ) {
				if ( ! in_array( $option['id'], $chosen_ids, true ) ) {
					continue;
				}

				if ( ! $option['available'] ) {
					return new WP_Error(
						'projectsfile_option_unavailable',
						sprintf(
							/* translators: %s: option name. */
							__( '%s is not available right now.', 'projectsfile-restaurant-ordering' ),
							$option['name']
						)
					);
				}

				$options[] = array(
					'id'       => $option['id'],
					'name'     => $option['name'],
					'price'    => $option['price']->minor(),
					'quantity' => 1,
				);
			}

			$count = count( $options );

			if ( $group['required'] && 0 === $count ) {
				return new WP_Error(
					'projectsfile_option_required',
					sprintf(
						/* translators: %s: modifier group name. */
						__( 'Please choose an option for %s.', 'projectsfile-restaurant-ordering' ),
						$group['name']
					)
				);
			}

			if ( $group['min'] > 0 && $count > 0 && $count < $group['min'] ) {
				return new WP_Error(
					'projectsfile_option_min',
					sprintf(
						/* translators: 1: minimum, 2: group name. */
						__( 'Choose at least %1$d option for %2$s.', 'projectsfile-restaurant-ordering' ),
						$group['min'],
						$group['name']
					)
				);
			}

			if ( $group['max'] > 0 && $count > $group['max'] ) {
				return new WP_Error(
					'projectsfile_option_max',
					sprintf(
						/* translators: 1: maximum, 2: group name. */
						__( 'Choose at most %1$d options for %2$s.', 'projectsfile-restaurant-ordering' ),
						$group['max'],
						$group['name']
					)
				);
			}

			if ( empty( $options ) ) {
				continue;
			}

			$selected[] = array(
				'group_id' => $group['id'],
				'group'    => $group['name'],
				'options'  => $options,
				'free'     => $group['free'],
			);
		}

		return $selected;
	}

	/**
	 * Current prices for a line's extras, and whether all are still offered.
	 *
	 * @param MenuItem                         $item      The dish.
	 * @param array<int, array<string, mixed>> $modifiers Stored selections.
	 * @return array{0: array<int, array<string, mixed>>, 1: bool}
	 */
	private function refresh_modifiers( MenuItem $item, array $modifiers ): array {
		if ( empty( $modifiers ) ) {
			return array( $modifiers, true );
		}

		$current = array();

		foreach ( $item->modifier_groups() as $group ) {
			foreach ( $group['options'] as $option ) {
				$current[ (int) $option['id'] ] = $option;
			}
		}

		$ok = true;

		foreach ( $modifiers as $g => $group ) {
			foreach ( (array) ( $group['options'] ?? array() ) as $o => $option ) {
				$live = $current[ (int) ( $option['id'] ?? 0 ) ] ?? null;

				if ( null === $live || ! $live['available'] ) {
					$ok = false;
					continue;
				}

				$modifiers[ $g ]['options'][ $o ]['price'] = $live['price']->minor();
			}
		}

		return array( $modifiers, $ok );
	}

	/**
	 * Total of a line's extras.
	 *
	 * @param array<int, array<string, mixed>> $modifiers Stored selections.
	 * @return Money
	 */
	private function modifier_total( array $modifiers ): Money {
		$total = Money::zero();

		foreach ( $modifiers as $group ) {
			$options = (array) ( $group['options'] ?? array() );
			$free    = (int) ( $group['free'] ?? 0 );

			// "First two toppings free": drop the cheapest N from the charge.
			if ( $free > 0 && count( $options ) > 0 ) {
				usort(
					$options,
					static fn( array $a, array $b ): int => ( (int) $a['price'] ) <=> ( (int) $b['price'] )
				);

				$options = array_slice( $options, $free );
			}

			foreach ( $options as $option ) {
				$total = $total->plus(
					Money::from_minor( (int) $option['price'] )->times( (int) ( $option['quantity'] ?? 1 ) )
				);
			}
		}

		return $total;
	}

	/**
	 * Load the cart from the database.
	 *
	 * @return void
	 */
	private function load(): void {
		global $wpdb;

		$table = Schema::table( 'carts' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM %i WHERE cart_key = %s LIMIT 1", $table, $this->key ),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return;
		}

		$contents = json_decode( (string) $row['contents'], true );

		if ( is_array( $contents ) ) {
			$this->lines   = is_array( $contents['lines'] ?? null ) ? $contents['lines'] : array();
			$this->coupons = is_array( $contents['coupons'] ?? null ) ? $contents['coupons'] : array();
			$this->points  = max( 0, (int) ( $contents['points'] ?? 0 ) );
		}

		$this->service_type = (string) $row['service_type'];
		$this->location_id  = (int) $row['location_id'];
		$this->table_id     = (int) $row['table_id'];
	}

	/**
	 * Persist the cart.
	 *
	 * @return void
	 */
	private function save(): void {
		global $wpdb;

		$this->totals = null;

		$table = Schema::table( 'carts' );
		$now   = Dates::now_utc();

		$data = array(
			'cart_key'     => $this->key,
			'user_id'      => get_current_user_id(),
			'location_id'  => $this->location_id,
			'table_id'     => $this->table_id,
			'service_type' => $this->service_type,
			'contents'     => (string) wp_json_encode(
				array(
					'lines'   => $this->lines,
					'coupons' => $this->coupons,
					'points'  => $this->points,
				)
			),
			'item_count'   => (int) ceil( $this->count() ),
			'expires_at'   => $now->modify( '+' . self::LIFETIME_DAYS . ' days' )->format( Dates::MYSQL ),
			'updated_at'   => $now->format( Dates::MYSQL ),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$exists = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM %i WHERE cart_key = %s", $table, $this->key )
		);

		if ( $exists > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $table, $data, array( 'id' => $exists ) );
		} else {
			$data['created_at'] = $now->format( Dates::MYSQL );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert( $table, $data );
		}

		$this->set_cookie();
	}

	/**
	 * Issue the cart cookie.
	 *
	 * @return void
	 */
	private function set_cookie(): void {
		if ( headers_sent() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		if ( isset( $_COOKIE[ self::COOKIE ] ) && $_COOKIE[ self::COOKIE ] === $this->key ) {
			return;
		}

		setcookie(
			self::COOKIE,
			$this->key,
			array(
				'expires'  => time() + ( self::LIFETIME_DAYS * DAY_IN_SECONDS ),
				'path'     => COOKIEPATH ?: '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);

		$_COOKIE[ self::COOKIE ] = $this->key;
	}

	/**
	 * Delete carts that have expired.
	 *
	 * @return int Rows removed.
	 */
	public static function purge_expired(): int {
		global $wpdb;

		$table = Schema::table( 'carts' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE expires_at < %s AND converted_order_id = 0",
				$table,
				Dates::now_utc()->format( Dates::MYSQL )
			)
		);
	}

	/**
	 * JSON shape for the ordering front end.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		$minimum = $this->meets_minimum();

		return array(
			'key'          => $this->key,
			'items'        => $this->contents(),
			'count'        => $this->count(),
			'isEmpty'      => $this->is_empty(),
			'totals'       => $this->totals(),
			'serviceType'  => $this->service_type(),
			'locationId'   => $this->location_id,
			'tableId'      => $this->table_id,
			'tableName'    => $this->table_name(),
			'coupons'      => $this->coupons,
			'discountLabels' => array_values( array_unique( (array) apply_filters( 'projectsfile_cart_discount_labels', array(), $this ) ) ),
			'points'       => $this->points,
			'pointsUsed'   => (int) apply_filters( 'projectsfile_cart_points_used', 0, $this ),
			'meetsMinimum' => ! is_wp_error( $minimum ),
			'minimumError' => is_wp_error( $minimum ) ? $minimum->get_error_message() : '',
		);
	}
}
