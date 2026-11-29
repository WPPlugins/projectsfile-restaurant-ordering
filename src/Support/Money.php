<?php
/**
 * Money value object.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Support;

use InvalidArgumentException;
use JsonSerializable;

defined( 'ABSPATH' ) || exit;

/**
 * An immutable amount of money, stored in the currency's minor unit.
 *
 * Restaurant orders are built from many small parts: a base price, four
 * modifiers, a 12.5% service charge, a split across three payment methods.
 * Doing that in floats produces receipts that are off by a cent, which is
 * the fastest way to lose a customer's trust in the software.
 *
 * Every amount inside ProjectsFile Restaurant Ordering is an integer of minor units (cents, pence,
 * fils). Floats only ever appear at the boundary — reading a settings field
 * or rendering a template.
 */
final class Money implements JsonSerializable {

	/**
	 * Currencies with no minor unit at all.
	 *
	 * @var array<int, string>
	 */
	private const ZERO_DECIMAL = array( 'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );

	/**
	 * Currencies with three decimal places.
	 *
	 * @var array<int, string>
	 */
	private const THREE_DECIMAL = array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' );

	/**
	 * Amount in minor units.
	 *
	 * @var int
	 */
	private int $amount;

	/**
	 * ISO 4217 currency code, uppercase.
	 *
	 * @var string
	 */
	private string $currency;

	/**
	 * Constructor.
	 *
	 * @param int         $amount   Amount in minor units.
	 * @param string|null $currency ISO 4217 code. Defaults to the store currency.
	 */
	public function __construct( int $amount, ?string $currency = null ) {
		$this->amount   = $amount;
		$this->currency = strtoupper( $currency ?? self::store_currency() );
	}

	/**
	 * Build from an amount already in minor units.
	 *
	 * @param int         $minor    Amount in minor units.
	 * @param string|null $currency ISO 4217 code.
	 * @return self
	 */
	public static function from_minor( int $minor, ?string $currency = null ): self {
		return new self( $minor, $currency );
	}

	/**
	 * Build from a major-unit value such as `12.50`.
	 *
	 * Accepts the messy strings real input produces: `"1.234,56"`, `"$12.50"`,
	 * `" 12,50 "`. Rounds half up, the convention every till in the world uses.
	 *
	 * @param float|int|string $major    Amount in major units.
	 * @param string|null      $currency ISO 4217 code.
	 * @return self
	 */
	public static function from_major( float|int|string $major, ?string $currency = null ): self {
		$currency = strtoupper( $currency ?? self::store_currency() );

		if ( is_string( $major ) ) {
			$major = self::parse_decimal_string( $major );
		}

		$factor = 10 ** self::decimals_for( $currency );

		return new self( (int) round( ( (float) $major ) * $factor, 0, PHP_ROUND_HALF_UP ), $currency );
	}

	/**
	 * A zero amount.
	 *
	 * @param string|null $currency ISO 4217 code.
	 * @return self
	 */
	public static function zero( ?string $currency = null ): self {
		return new self( 0, $currency );
	}

	/**
	 * Amount in minor units.
	 *
	 * @return int
	 */
	public function minor(): int {
		return $this->amount;
	}

	/**
	 * Amount in major units.
	 *
	 * For display and for gateways that want decimals. Never use the result
	 * for further arithmetic.
	 *
	 * @return float
	 */
	public function major(): float {
		return $this->amount / ( 10 ** self::decimals_for( $this->currency ) );
	}

	/**
	 * ISO 4217 currency code.
	 *
	 * @return string
	 */
	public function currency(): string {
		return $this->currency;
	}

	/**
	 * Add another amount.
	 *
	 * @param Money $other Addend.
	 * @return self
	 *
	 * @throws InvalidArgumentException When currencies differ.
	 */
	public function plus( Money $other ): self {
		$this->assert_same_currency( $other );

		return new self( $this->amount + $other->amount, $this->currency );
	}

	/**
	 * Subtract another amount.
	 *
	 * @param Money $other Subtrahend.
	 * @return self
	 *
	 * @throws InvalidArgumentException When currencies differ.
	 */
	public function minus( Money $other ): self {
		$this->assert_same_currency( $other );

		return new self( $this->amount - $other->amount, $this->currency );
	}

	/**
	 * Multiply by a scalar, e.g. a line quantity.
	 *
	 * @param float|int $multiplier Multiplier.
	 * @return self
	 */
	public function times( float|int $multiplier ): self {
		return new self( (int) round( $this->amount * $multiplier, 0, PHP_ROUND_HALF_UP ), $this->currency );
	}

	/**
	 * Take a percentage, e.g. a 12.5% service charge.
	 *
	 * @param float $percent Percentage, where `12.5` means 12.5%.
	 * @return self
	 */
	public function percentage( float $percent ): self {
		return $this->times( $percent / 100 );
	}

	/**
	 * Flip the sign. Used for refunds and discounts.
	 *
	 * @return self
	 */
	public function negate(): self {
		return new self( -$this->amount, $this->currency );
	}

	/**
	 * Absolute value.
	 *
	 * @return self
	 */
	public function absolute(): self {
		return new self( abs( $this->amount ), $this->currency );
	}

	/**
	 * Clamp negative amounts to zero.
	 *
	 * A discount larger than the basket must not produce a negative total the
	 * gateway will reject.
	 *
	 * @return self
	 */
	public function at_least_zero(): self {
		return $this->amount < 0 ? self::zero( $this->currency ) : $this;
	}

	/**
	 * Split into N parts with no cent lost.
	 *
	 * The remainder is distributed one minor unit at a time across the leading
	 * parts, so splitting 10.00 three ways gives 3.34 / 3.33 / 3.33. This is
	 * what "split the bill" has to do.
	 *
	 * @param int $parts Number of parts.
	 * @return array<int, self>
	 *
	 * @throws InvalidArgumentException When `$parts` is below one.
	 */
	public function allocate_evenly( int $parts ): array {
		if ( $parts < 1 ) {
			throw new InvalidArgumentException( 'ProjectsFile Restaurant Ordering: cannot split money into fewer than one part.' );
		}

		$base      = intdiv( $this->amount, $parts );
		$remainder = $this->amount - ( $base * $parts );
		$result    = array();

		for ( $i = 0; $i < $parts; $i++ ) {
			$extra    = $i < abs( $remainder ) ? ( $remainder <=> 0 ) : 0;
			$result[] = new self( $base + $extra, $this->currency );
		}

		return $result;
	}

	/**
	 * Split by weights with no cent lost.
	 *
	 * Used to spread an order-level discount back across lines so each line's
	 * tax stays correct.
	 *
	 * @param array<int|string, float|int> $weights Relative weights.
	 * @return array<int|string, self> Keyed as `$weights`.
	 */
	public function allocate_by( array $weights ): array {
		$total = array_sum( $weights );

		if ( $total <= 0 ) {
			return array_map( fn() => self::zero( $this->currency ), $weights );
		}

		$result    = array();
		$allocated = 0;

		foreach ( $weights as $key => $weight ) {
			$share            = (int) floor( $this->amount * ( $weight / $total ) );
			$result[ $key ]   = $share;
			$allocated       += $share;
		}

		// Hand the rounding remainder to the largest shares, one unit each.
		$remainder = $this->amount - $allocated;
		$keys      = array_keys( $result );

		usort( $keys, static fn( $a, $b ): int => $result[ $b ] <=> $result[ $a ] );

		$index = 0;
		$count = count( $keys );

		while ( 0 !== $remainder && $count > 0 ) {
			$step                        = $remainder > 0 ? 1 : -1;
			$result[ $keys[ $index ] ]  += $step;
			$remainder                  -= $step;
			$index                       = ( $index + 1 ) % $count;
		}

		return array_map( fn( int $minor ): self => new self( $minor, $this->currency ), $result );
	}

	/**
	 * Whether the amount is exactly zero.
	 *
	 * @return bool
	 */
	public function is_zero(): bool {
		return 0 === $this->amount;
	}

	/**
	 * Whether the amount is above zero.
	 *
	 * @return bool
	 */
	public function is_positive(): bool {
		return $this->amount > 0;
	}

	/**
	 * Whether the amount is below zero.
	 *
	 * @return bool
	 */
	public function is_negative(): bool {
		return $this->amount < 0;
	}

	/**
	 * Compare with another amount.
	 *
	 * @param Money $other Comparand.
	 * @return int -1, 0 or 1.
	 *
	 * @throws InvalidArgumentException When currencies differ.
	 */
	public function compare( Money $other ): int {
		$this->assert_same_currency( $other );

		return $this->amount <=> $other->amount;
	}

	/**
	 * Whether this amount equals another.
	 *
	 * @param Money $other Comparand.
	 * @return bool
	 */
	public function equals( Money $other ): bool {
		return $this->amount === $other->amount && $this->currency === $other->currency;
	}

	/**
	 * Whether this amount is greater than another.
	 *
	 * @param Money $other Comparand.
	 * @return bool
	 */
	public function greater_than( Money $other ): bool {
		return 1 === $this->compare( $other );
	}

	/**
	 * Whether this amount is less than another.
	 *
	 * @param Money $other Comparand.
	 * @return bool
	 */
	public function less_than( Money $other ): bool {
		return -1 === $this->compare( $other );
	}

	/**
	 * Sum a list of amounts.
	 *
	 * @param array<int, Money> $amounts  Amounts to total.
	 * @param string|null       $currency Currency for the empty case.
	 * @return self
	 */
	public static function sum( array $amounts, ?string $currency = null ): self {
		$total = self::zero( $currency ?? ( $amounts[0] ?? null )?->currency() );

		foreach ( $amounts as $amount ) {
			$total = $total->plus( $amount );
		}

		return $total;
	}

	/**
	 * Format for display, with the store's symbol and separators.
	 *
	 * @return string
	 */
	public function format(): string {
		$decimals = self::decimals_for( $this->currency );
		$settings = self::formatting_settings();

		$formatted = number_format(
			abs( $this->major() ),
			$decimals,
			$settings['decimal_separator'],
			$settings['thousand_separator']
		);

		$symbol = self::symbol( $this->currency );
		$sign   = $this->amount < 0 ? '-' : '';

		$output = match ( $settings['position'] ) {
			'left_space'  => $sign . $symbol . "\u{00A0}" . $formatted,
			'right'       => $sign . $formatted . $symbol,
			'right_space' => $sign . $formatted . "\u{00A0}" . $symbol,
			default       => $sign . $symbol . $formatted,
		};

		/**
		 * Filter a formatted money string.
		 *
		 * @since 1.0.0
		 *
		 * @param string $output The formatted string.
		 * @param Money  $money  The amount being formatted.
		 */
		return (string) apply_filters( 'projectsfile_format_money', $output, $this );
	}

	/**
	 * Render as a plain decimal string, e.g. for a CSV export or an API.
	 *
	 * @return string
	 */
	public function to_decimal_string(): string {
		return number_format( $this->major(), self::decimals_for( $this->currency ), '.', '' );
	}

	/**
	 * Cast to a string.
	 *
	 * @return string
	 */
	public function __toString(): string {
		return $this->format();
	}

	/**
	 * JSON shape: enough for a client to render without guessing.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'minor'     => $this->amount,
			'major'     => $this->major(),
			'currency'  => $this->currency,
			'formatted' => $this->format(),
		);
	}

	/**
	 * Number of decimal places for a currency.
	 *
	 * @param string $currency ISO 4217 code.
	 * @return int
	 */
	public static function decimals_for( string $currency ): int {
		$currency = strtoupper( $currency );

		if ( in_array( $currency, self::ZERO_DECIMAL, true ) ) {
			return 0;
		}

		if ( in_array( $currency, self::THREE_DECIMAL, true ) ) {
			return 3;
		}

		return 2;
	}

	/**
	 * The store's configured currency.
	 *
	 * @return string
	 */
	public static function store_currency(): string {
		static $currency = null;

		if ( null !== $currency ) {
			return $currency;
		}

		$option = get_option( 'projectsfile_settings', array() );
		$stored = is_array( $option ) && ! empty( $option['general']['currency'] )
			? (string) $option['general']['currency']
			: 'USD';

		/**
		 * Filter the store currency.
		 *
		 * @since 1.0.0
		 *
		 * @param string $stored ISO 4217 currency code.
		 */
		$currency = strtoupper( (string) apply_filters( 'projectsfile_currency', $stored ) );

		return $currency;
	}

	/**
	 * Currency display settings.
	 *
	 * @return array{position: string, decimal_separator: string, thousand_separator: string}
	 */
	private static function formatting_settings(): array {
		$option  = get_option( 'projectsfile_settings', array() );
		$general = is_array( $option ) && isset( $option['general'] ) && is_array( $option['general'] )
			? $option['general']
			: array();

		return array(
			'position'           => (string) ( $general['currency_position'] ?? 'left' ),
			'decimal_separator'  => (string) ( $general['decimal_separator'] ?? '.' ),
			'thousand_separator' => (string) ( $general['thousand_separator'] ?? ',' ),
		);
	}

	/**
	 * Everything a browser needs to format money the way this store does.
	 *
	 * Screens that keep a running total client-side — the till, the basket —
	 * must not invent their own formatting. Handing them the same settings
	 * `format()` uses keeps a figure on screen identical to the one the server
	 * puts on the receipt.
	 *
	 * @return array{currency: string, symbol: string, position: string, decimals: int, decimalSeparator: string, thousandSeparator: string}
	 */
	public static function js_settings(): array {
		$currency = self::store_currency();
		$settings = self::formatting_settings();

		return array(
			'currency'          => $currency,
			'symbol'            => self::symbol( $currency ),
			'position'          => $settings['position'],
			'decimals'          => self::decimals_for( $currency ),
			'decimalSeparator'  => $settings['decimal_separator'],
			'thousandSeparator' => $settings['thousand_separator'],
		);
	}

	/**
	 * Symbol for a currency code, falling back to the code itself.
	 *
	 * @param string $currency ISO 4217 code.
	 * @return string
	 */
	public static function symbol( string $currency ): string {
		$symbols = array(
			'AED' => 'د.إ',
			'AUD' => '$',
			'BRL' => 'R$',
			'CAD' => '$',
			'CHF' => 'CHF',
			'CNY' => '¥',
			'CZK' => 'Kč',
			'DKK' => 'kr',
			'EGP' => 'E£',
			'EUR' => '€',
			'GBP' => '£',
			'HKD' => '$',
			'HUF' => 'Ft',
			'IDR' => 'Rp',
			'ILS' => '₪',
			'INR' => '₹',
			'IRR' => '﷼',
			'JPY' => '¥',
			'KRW' => '₩',
			'MXN' => '$',
			'MYR' => 'RM',
			'NGN' => '₦',
			'NOK' => 'kr',
			'NZD' => '$',
			'PHP' => '₱',
			'PKR' => '₨',
			'PLN' => 'zł',
			'RON' => 'lei',
			'RUB' => '₽',
			'SAR' => '﷼',
			'SEK' => 'kr',
			'SGD' => '$',
			'THB' => '฿',
			'TRY' => '₺',
			'TWD' => 'NT$',
			'UAH' => '₴',
			'USD' => '$',
			'VND' => '₫',
			'ZAR' => 'R',
		);

		$currency = strtoupper( $currency );

		/**
		 * Filter the symbol used for a currency.
		 *
		 * @since 1.0.0
		 *
		 * @param string $symbol   The symbol.
		 * @param string $currency ISO 4217 code.
		 */
		return (string) apply_filters(
			'projectsfile_currency_symbol',
			$symbols[ $currency ] ?? $currency,
			$currency
		);
	}

	/**
	 * The list of supported currencies, for settings dropdowns.
	 *
	 * @return array<string, string> Code => label.
	 */
	public static function currency_choices(): array {
		$names = array(
			'AED' => 'UAE Dirham',
			'AUD' => 'Australian Dollar',
			'BRL' => 'Brazilian Real',
			'CAD' => 'Canadian Dollar',
			'CHF' => 'Swiss Franc',
			'CNY' => 'Chinese Yuan',
			'CZK' => 'Czech Koruna',
			'DKK' => 'Danish Krone',
			'EGP' => 'Egyptian Pound',
			'EUR' => 'Euro',
			'GBP' => 'Pound Sterling',
			'HKD' => 'Hong Kong Dollar',
			'HUF' => 'Hungarian Forint',
			'IDR' => 'Indonesian Rupiah',
			'ILS' => 'Israeli Shekel',
			'INR' => 'Indian Rupee',
			'IRR' => 'Iranian Rial',
			'JPY' => 'Japanese Yen',
			'KRW' => 'South Korean Won',
			'MXN' => 'Mexican Peso',
			'MYR' => 'Malaysian Ringgit',
			'NGN' => 'Nigerian Naira',
			'NOK' => 'Norwegian Krone',
			'NZD' => 'New Zealand Dollar',
			'PHP' => 'Philippine Peso',
			'PKR' => 'Pakistani Rupee',
			'PLN' => 'Polish Zloty',
			'RON' => 'Romanian Leu',
			'RUB' => 'Russian Ruble',
			'SAR' => 'Saudi Riyal',
			'SEK' => 'Swedish Krona',
			'SGD' => 'Singapore Dollar',
			'THB' => 'Thai Baht',
			'TRY' => 'Turkish Lira',
			'TWD' => 'New Taiwan Dollar',
			'UAH' => 'Ukrainian Hryvnia',
			'USD' => 'US Dollar',
			'VND' => 'Vietnamese Dong',
			'ZAR' => 'South African Rand',
		);

		$choices = array();

		foreach ( $names as $code => $name ) {
			$choices[ $code ] = sprintf( '%1$s (%2$s) — %3$s', $code, self::symbol( $code ), $name );
		}

		/**
		 * Filter the currencies offered in settings.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $choices Code => label.
		 */
		return (array) apply_filters( 'projectsfile_currency_choices', $choices );
	}

	/**
	 * Turn a human-entered decimal string into a float.
	 *
	 * Handles both `1,234.56` and `1.234,56` by treating whichever separator
	 * appears last as the decimal point.
	 *
	 * @param string $value Raw input.
	 * @return float
	 */
	private static function parse_decimal_string( string $value ): float {
		$value = trim( preg_replace( '/[^0-9,.\-]/', '', $value ) ?? '' );

		if ( '' === $value ) {
			return 0.0;
		}

		$last_comma = strrpos( $value, ',' );
		$last_dot   = strrpos( $value, '.' );

		if ( false !== $last_comma && ( false === $last_dot || $last_comma > $last_dot ) ) {
			// Comma is the decimal separator: 1.234,56
			$value = str_replace( '.', '', $value );
			$value = str_replace( ',', '.', $value );
		} else {
			// Dot is the decimal separator: 1,234.56
			$value = str_replace( ',', '', $value );
		}

		return (float) $value;
	}

	/**
	 * Guard against silently adding euros to dollars.
	 *
	 * @param Money $other The other amount.
	 * @return void
	 *
	 * @throws InvalidArgumentException When currencies differ.
	 */
	private function assert_same_currency( Money $other ): void {
		if ( $this->currency !== $other->currency ) {
			throw new InvalidArgumentException(
				sprintf(
					'ProjectsFile Restaurant Ordering: cannot combine %1$s with %2$s.',
					esc_html( $this->currency ),
					esc_html( $other->currency )
				)
			);
		}
	}
}
