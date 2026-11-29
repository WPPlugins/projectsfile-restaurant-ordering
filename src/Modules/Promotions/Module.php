<?php
/**
 * Promotions module.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Modules\Promotions;

use ProjectsFile\Database\Schema;
use ProjectsFile\Domain\Cart\Cart;
use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Modules\AbstractModule;
use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Money;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

/**
 * Coupons, automatic discounts and meal deals.
 *
 * Discounts are always recalculated from the rule, never stored on the cart.
 * A basket that changes after a coupon is applied has to re-evaluate every
 * condition — otherwise "£10 off orders over £40" survives the customer
 * removing £20 of food, and the restaurant eats the difference.
 */
final class Module extends AbstractModule {

	/**
	 * Names of applied offers, per basket key, for this request.
	 *
	 * @var array<string, array<int, string>>
	 */
	private array $labels = array();

	/**
	 * Promotion IDs whose global use was already claimed at checkout this request.
	 *
	 * @var array<int, bool>
	 */
	private array $claimed = array();

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'promotions';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function name(): string {
		return __( 'Coupons & offers', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Discount codes, automatic offers, free delivery and meal deals, with per-customer limits and time windows.', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function feature(): string {
		return 'coupons';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function boot(): void {
		add_filter( 'projectsfile_validate_coupon', array( $this, 'validate' ), 10, 3 );
		add_filter( 'projectsfile_cart_discount', array( $this, 'calculate_discount' ), 10, 2 );
		add_filter( 'projectsfile_cart_discount_labels', array( $this, 'discount_labels' ), 10, 2 );
		add_filter( 'projectsfile_cart_delivery_fee', array( $this, 'maybe_free_delivery' ), 20, 2 );
		add_action( 'projectsfile_order_created', array( $this, 'record_usage' ) );
		add_filter( 'projectsfile_checkout_validate', array( $this, 'claim_at_checkout' ), 10, 3 );
	}

	/**
	 * Check whether a code may be applied to this basket.
	 *
	 * @param true|WP_Error $valid Current verdict.
	 * @param string        $code  The code.
	 * @param Cart          $cart  The cart.
	 * @return true|WP_Error
	 */
	public function validate( $valid, string $code, Cart $cart ): bool|WP_Error {
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$promotion = $this->find_by_code( $code );

		if ( null === $promotion ) {
			return new WP_Error( 'projectsfile_coupon_unknown', __( 'That code is not valid.', 'projectsfile-restaurant-ordering' ) );
		}

		return $this->check_conditions( $promotion, $cart );
	}

	/**
	 * Names of the offers applied to a basket, so the customer sees why.
	 *
	 * @param array<int, string> $labels Labels so far.
	 * @param Cart               $cart   The basket.
	 * @return array<int, string>
	 */
	public function discount_labels( array $labels, Cart $cart ): array {
		$cart->totals();

		return array_merge( $labels, $this->labels[ $cart->key() ] ?? array() );
	}

	/**
	 * The total discount for a cart.
	 *
	 * @param Money $discount Running discount.
	 * @param Cart  $cart     The cart.
	 * @return Money
	 */
	public function calculate_discount( Money $discount, Cart $cart ): Money {
		$subtotal = Money::zero();

		foreach ( $cart->contents() as $line ) {
			$subtotal = $subtotal->plus( $line['subtotal'] );
		}

		if ( $subtotal->is_zero() ) {
			return $discount;
		}

		$this->labels[ $cart->key() ] = array();

		// Offers that combine add up; an offer that does not combine stands
		// alone. The customer gets whichever of the two saves them more, so a
		// code they typed is never beaten by a smaller automatic offer.
		$best        = null;
		$best_amount = Money::zero();
		$stack       = array();
		$stack_total = Money::zero();

		foreach ( $this->applicable_promotions( $cart ) as $promotion ) {
			$amount = $this->amount_for( $promotion, $subtotal );

			if ( $amount->is_zero() ) {
				continue;
			}

			if ( ! empty( $promotion['stackable'] ) ) {
				$stack[]     = $promotion;
				$stack_total = $stack_total->plus( $amount );
			} elseif ( $amount->greater_than( $best_amount ) ) {
				$best        = $promotion;
				$best_amount = $amount;
			}
		}

		$use_best = null !== $best && ! $stack_total->greater_than( $best_amount );
		$applied  = $use_best ? array( $best ) : $stack;
		$discount = $discount->plus( $use_best ? $best_amount : $stack_total );

		foreach ( $applied as $promotion ) {
			$this->labels[ $cart->key() ][] = (string) ( $promotion['name'] ?: $promotion['code'] );
		}

		// Never discount below zero.
		return $discount->greater_than( $subtotal ) ? $subtotal : $discount;
	}

	/**
	 * Zero the delivery fee when a free-delivery offer applies.
	 *
	 * @param Money $fee  The delivery fee.
	 * @param Cart  $cart The cart.
	 * @return Money
	 */
	public function maybe_free_delivery( Money $fee, Cart $cart ): Money {
		if ( $fee->is_zero() ) {
			return $fee;
		}

		foreach ( $this->applicable_promotions( $cart ) as $promotion ) {
			if ( 'free_delivery' === $promotion['type'] ) {
				return Money::zero();
			}
		}

		return $fee;
	}

	/**
	 * Promotions that currently apply to a cart.
	 *
	 * @param Cart $cart The cart.
	 * @return array<int, array<string, mixed>>
	 */
	private function applicable_promotions( Cart $cart ): array {
		global $wpdb;

		$table = Schema::table( 'promotions' );
		$now   = Dates::now_utc()->format( Dates::MYSQL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$automatic = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE enabled = 1 AND is_automatic = 1
				AND (code IS NULL OR code = '')
				AND (starts_at IS NULL OR starts_at <= %s)
				AND (ends_at IS NULL OR ends_at >= %s)
				ORDER BY priority ASC",
				$table,
				$now,
				$now
			),
			ARRAY_A
		);

		$promotions = array();

		foreach ( (array) $automatic as $row ) {
			if ( is_array( $row ) && true === $this->check_conditions( $row, $cart ) ) {
				$promotions[] = $row;
			}
		}

		foreach ( $cart->coupons() as $code ) {
			$row = $this->find_by_code( $code );

			if ( null !== $row && true === $this->check_conditions( $row, $cart ) ) {
				$promotions[] = $row;
			}
		}

		usort(
			$promotions,
			static fn( array $a, array $b ): int => ( (int) $a['priority'] ) <=> ( (int) $b['priority'] )
		);

		return $promotions;
	}

	/**
	 * Whether a promotion's conditions are met.
	 *
	 * @param array<string, mixed> $promotion Promotion row.
	 * @param Cart                 $cart      The cart.
	 * @return true|WP_Error
	 */
	private function check_conditions( array $promotion, Cart $cart ): bool|WP_Error {
		$subtotal = Money::zero();

		foreach ( $cart->contents() as $line ) {
			$subtotal = $subtotal->plus( $line['subtotal'] );
		}

		return $this->check_conditions_for( $promotion, $cart->service_type(), $subtotal );
	}

	/**
	 * Price a code for a sale that has no customer basket, such as the till.
	 *
	 * @param string $code     The code.
	 * @param string $service  Service type.
	 * @param Money  $subtotal Goods total.
	 * @return Money|WP_Error The discount, or why the code does not apply.
	 */
	public function quote_code( string $code, string $service, Money $subtotal ): Money|WP_Error {
		$promotion = $this->find_by_code( strtoupper( trim( $code ) ) );

		if ( null === $promotion ) {
			return new WP_Error( 'projectsfile_coupon_unknown', __( 'That code is not valid.', 'projectsfile-restaurant-ordering' ) );
		}

		// The till serves whoever is at the counter, so the signed-in staff
		// member's own usage history must not count against the code.
		$promotion['per_customer_limit'] = 0;

		$valid = $this->check_conditions_for( $promotion, $service, $subtotal );

		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		if ( 'free_delivery' === $promotion['type'] ) {
			return Money::zero();
		}

		return $this->amount_for( $promotion, $subtotal );
	}

	/**
	 * Whether an offer's conditions (dates, days, times, order type,
	 * minimum, usage limits) allow it for this order.
	 *
	 * @param array<string, mixed> $promotion Promotion row.
	 * @param string               $service   Service type.
	 * @param Money                $subtotal  Goods total.
	 * @return bool
	 */
	public function is_eligible( array $promotion, string $service, Money $subtotal ): bool {
		return true === $this->check_conditions_for( $promotion, $service, $subtotal );
	}

	/**
	 * Whether a promotion's conditions are met for a service and subtotal.
	 *
	 * @param array<string, mixed> $promotion Promotion row.
	 * @param string               $service   Service type.
	 * @param Money                $subtotal  Goods total.
	 * @return true|WP_Error
	 */
	private function check_conditions_for( array $promotion, string $service, Money $subtotal ): bool|WP_Error {
		$now = Dates::now();

		if ( empty( $promotion['enabled'] ) ) {
			return new WP_Error( 'projectsfile_coupon_disabled', __( 'That code is no longer active.', 'projectsfile-restaurant-ordering' ) );
		}

		if ( ! empty( $promotion['starts_at'] ) ) {
			$starts = Dates::parse_utc( (string) $promotion['starts_at'] );

			if ( null !== $starts && $starts->getTimestamp() > time() ) {
				return new WP_Error( 'projectsfile_coupon_early', __( 'That code is not active yet.', 'projectsfile-restaurant-ordering' ) );
			}
		}

		if ( ! empty( $promotion['ends_at'] ) ) {
			$ends = Dates::parse_utc( (string) $promotion['ends_at'] );

			if ( null !== $ends && $ends->getTimestamp() < time() ) {
				return new WP_Error( 'projectsfile_coupon_expired', __( 'That code has expired.', 'projectsfile-restaurant-ordering' ) );
			}
		}

		$usage_limit = (int) $promotion['usage_limit'];

		if ( $usage_limit > 0 && (int) $promotion['usage_count'] >= $usage_limit ) {
			return new WP_Error( 'projectsfile_coupon_exhausted', __( 'That code has been fully redeemed.', 'projectsfile-restaurant-ordering' ) );
		}

		// Happy-hour windows: a weekday list and a time range.
		$weekdays = array_filter( explode( ',', (string) $promotion['active_weekdays'] ), 'is_numeric' );

		if ( ! empty( $weekdays ) && ! in_array( (int) $now->format( 'w' ), array_map( 'intval', $weekdays ), true ) ) {
			return new WP_Error( 'projectsfile_coupon_wrong_day', __( 'That code is not valid today.', 'projectsfile-restaurant-ordering' ) );
		}

		if ( null !== $promotion['active_start_minutes'] && null !== $promotion['active_end_minutes'] ) {
			$minutes = ( (int) $now->format( 'G' ) * 60 ) + (int) $now->format( 'i' );

			if ( $minutes < (int) $promotion['active_start_minutes'] || $minutes >= (int) $promotion['active_end_minutes'] ) {
				return new WP_Error( 'projectsfile_coupon_wrong_time', __( 'That code is not valid at this time of day.', 'projectsfile-restaurant-ordering' ) );
			}
		}

		$services = array_filter( explode( ',', (string) $promotion['service_types'] ) );

		if ( ! empty( $services ) && ! in_array( $service, $services, true ) ) {
			return new WP_Error(
				'projectsfile_coupon_wrong_service',
				__( 'That code cannot be used with this order type.', 'projectsfile-restaurant-ordering' )
			);
		}

		$minimum = (int) $promotion['min_order_amount'];

		if ( $minimum > 0 ) {
			if ( $subtotal->minor() < $minimum ) {
				return new WP_Error(
					'projectsfile_coupon_minimum',
					sprintf(
						/* translators: %s: minimum order amount. */
						__( 'That code needs a minimum order of %s.', 'projectsfile-restaurant-ordering' ),
						Money::from_minor( $minimum )->format()
					)
				);
			}
		}

		if ( ! $this->customer_may_use( $promotion ) ) {
			return new WP_Error(
				'projectsfile_coupon_used',
				__( 'You have already used that code.', 'projectsfile-restaurant-ordering' )
			);
		}

		return true;
	}

	/**
	 * Whether the current customer is still within their personal limit.
	 *
	 * @param array<string, mixed> $promotion Promotion row.
	 * @return bool
	 */
	private function customer_may_use( array $promotion ): bool {
		$limit = (int) $promotion['per_customer_limit'];

		if ( $limit < 1 ) {
			return true;
		}

		$user_id = get_current_user_id();

		if ( $user_id < 1 ) {
			// A guest cannot be reliably identified until checkout, so the
			// limit is enforced there rather than refused here.
			return true;
		}

		global $wpdb;

		$usage     = Schema::table( 'promotion_usage' );
		$customers = Schema::table( 'customers' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$used = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i u
				INNER JOIN %i c ON c.id = u.customer_id
				WHERE u.promotion_id = %d AND c.user_id = %d",
				$usage,
				$customers,
				(int) $promotion['id'],
				$user_id
			)
		);

		return $used < $limit;
	}

	/**
	 * The discount a promotion produces.
	 *
	 * @param array<string, mixed> $promotion Promotion row.
	 * @param Money                $subtotal  Cart subtotal.
	 * @return Money
	 */
	private function amount_for( array $promotion, Money $subtotal ): Money {
		$value = (int) $promotion['value'];

		$amount = match ( (string) $promotion['type'] ) {
			'percent' => $subtotal->percentage( (float) $value ),
			'fixed'   => Money::from_minor( $value ),
			default   => Money::zero(),
		};

		$cap = (int) $promotion['max_discount_amount'];

		if ( $cap > 0 && $amount->minor() > $cap ) {
			$amount = Money::from_minor( $cap );
		}

		return $amount->greater_than( $subtotal ) ? $subtotal : $amount;
	}

	/**
	 * Record redemptions once an order exists.
	 *
	 * @param Order $order The order.
	 * @return void
	 */
	public function record_usage( Order $order ): void {
		global $wpdb;

		foreach ( $order->coupon_codes() as $code ) {
			$promotion = $this->find_by_code( $code );

			if ( null === $promotion ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				Schema::table( 'promotion_usage' ),
				array(
					'promotion_id'    => (int) $promotion['id'],
					'order_id'        => $order->id(),
					'customer_id'     => $order->customer_id(),
					'customer_email'  => $order->customer_email(),
					'discount_amount' => $order->discount_total()->minor(),
					'created_at'      => Dates::now_utc()->format( Dates::MYSQL ),
				),
				array( '%d', '%d', '%d', '%s', '%d', '%s' )
			);

			if ( isset( $this->claimed[ (int) $promotion['id'] ] ) ) {
				// Already counted atomically at checkout.
				continue;
			}

			$table = Schema::table( 'promotions' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET usage_count = usage_count + 1 WHERE id = %d",
					$table,
					(int) $promotion['id']
				)
			);
		}
	}

	/**
	 * Final coupon check at checkout, once the customer's email is known.
	 *
	 * Enforces the per-customer limit for guests too (by email), and claims the
	 * total-uses cap atomically so two simultaneous orders cannot both take the
	 * last use.
	 *
	 * @param true|WP_Error $valid Current verdict.
	 * @param Cart          $cart  The cart.
	 * @param string        $email Customer email.
	 * @return true|WP_Error
	 */
	public function claim_at_checkout( $valid, Cart $cart, string $email ): bool|WP_Error {
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		global $wpdb;

		$table = Schema::table( 'promotions' );
		$taken = array();

		foreach ( $cart->coupons() as $code ) {
			$promotion = $this->find_by_code( $code );

			if ( null === $promotion ) {
				continue;
			}

			$id    = (int) $promotion['id'];
			$limit = (int) $promotion['per_customer_limit'];

			if ( $limit > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$used = (int) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COUNT(*) FROM %i WHERE promotion_id = %d AND customer_email = %s',
						Schema::table( 'promotion_usage' ),
						$id,
						$email
					)
				);

				if ( $used >= $limit ) {
					$this->release( $taken );

					return new WP_Error( 'projectsfile_coupon_used', __( 'You have already used that code.', 'projectsfile-restaurant-ordering' ) );
				}
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$won = (int) $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET usage_count = usage_count + 1 WHERE id = %d AND ( usage_limit = 0 OR usage_count < usage_limit )',
					$table,
					$id
				)
			);

			if ( $won < 1 ) {
				$this->release( $taken );

				return new WP_Error( 'projectsfile_coupon_exhausted', __( 'That code has been fully used.', 'projectsfile-restaurant-ordering' ) );
			}

			$taken[]              = $id;
			$this->claimed[ $id ] = true;
		}

		return true;
	}

	/**
	 * Give back uses claimed earlier in a checkout that was then refused.
	 *
	 * @param array<int, int> $ids Promotion IDs.
	 * @return void
	 */
	private function release( array $ids ): void {
		global $wpdb;

		foreach ( $ids as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET usage_count = GREATEST( usage_count - 1, 0 ) WHERE id = %d', Schema::table( 'promotions' ), $id ) );
			unset( $this->claimed[ $id ] );
		}
	}

	/**
	 * Look up a promotion by its code.
	 *
	 * @param string $code The code.
	 * @return array<string, mixed>|null
	 */
	private function find_by_code( string $code ): ?array {
		global $wpdb;

		$table = Schema::table( 'promotions' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM %i WHERE code = %s LIMIT 1", $table, strtoupper( trim( $code ) ) ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}
}
