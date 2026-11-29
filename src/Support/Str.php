<?php
/**
 * String helpers.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Support;

defined( 'ABSPATH' ) || exit;

/**
 * String utilities used across the plugin.
 */
final class Str {

	/**
	 * Alphabet for public codes.
	 *
	 * Excludes 0/O and 1/I/L, which staff misread constantly when a customer
	 * reads a pickup code down the phone.
	 */
	private const UNAMBIGUOUS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

	/**
	 * Generate a short, human-readable code.
	 *
	 * @param int $length Number of characters.
	 * @return string
	 */
	public static function code( int $length = 6 ): string {
		$alphabet = self::UNAMBIGUOUS;
		$max      = strlen( $alphabet ) - 1;
		$code     = '';

		for ( $i = 0; $i < $length; $i++ ) {
			$code .= $alphabet[ random_int( 0, $max ) ];
		}

		return $code;
	}

	/**
	 * Generate a URL-safe random token.
	 *
	 * Used for order-tracking links and QR payloads, where the token is the
	 * only thing standing between a stranger and someone's order.
	 *
	 * @param int $bytes Entropy in bytes.
	 * @return string
	 */
	public static function token( int $bytes = 32 ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe encoding of random bytes for a token.
		return rtrim( strtr( base64_encode( random_bytes( $bytes ) ), '+/', '-_' ), '=' );
	}

	/**
	 * Truncate to a length, breaking on a word boundary.
	 *
	 * @param string $text   Input.
	 * @param int    $length Maximum length.
	 * @param string $append Ellipsis appended when truncated.
	 * @return string
	 */
	public static function truncate( string $text, int $length = 100, string $append = '…' ): string {
		$text = trim( wp_strip_all_tags( $text ) );

		if ( mb_strlen( $text ) <= $length ) {
			return $text;
		}

		$cut   = mb_substr( $text, 0, $length );
		$space = mb_strrpos( $cut, ' ' );

		if ( false !== $space && $space > (int) ( $length * 0.6 ) ) {
			$cut = mb_substr( $cut, 0, $space );
		}

		return rtrim( $cut, " \t\n\r\0\x0B.,;:" ) . $append;
	}

	/**
	 * Initials for an avatar placeholder.
	 *
	 * @param string $name Full name.
	 * @param int    $max  Maximum number of initials.
	 * @return string
	 */
	public static function initials( string $name, int $max = 2 ): string {
		$parts    = preg_split( '/\s+/', trim( $name ) ) ?: array();
		$initials = '';

		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}

			$initials .= mb_strtoupper( mb_substr( $part, 0, 1 ) );

			if ( mb_strlen( $initials ) >= $max ) {
				break;
			}
		}

		return $initials;
	}

	/**
	 * Normalise a postcode for comparison.
	 *
	 * Delivery zones are matched against what a customer typed, which is
	 * rarely what the postal service would call correct. Stripping case and
	 * whitespace makes `sw1a 1aa` match `SW1A1AA`.
	 *
	 * @param string $postcode Raw postcode.
	 * @return string
	 */
	public static function normalize_postcode( string $postcode ): string {
		return strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $postcode ) ?? '' );
	}

	/**
	 * Normalise a phone number to E.164-ish digits.
	 *
	 * Keeps a leading `+` and strips everything else. Good enough to
	 * de-duplicate customers and to hand to an SMS gateway.
	 *
	 * @param string      $phone        Raw phone number.
	 * @param string|null $country_code Dialling code to prepend, e.g. `44`.
	 * @return string
	 */
	public static function normalize_phone( string $phone, ?string $country_code = null ): string {
		$phone   = trim( $phone );
		$is_plus = str_starts_with( $phone, '+' );
		$digits  = preg_replace( '/\D/', '', $phone ) ?? '';

		if ( '' === $digits ) {
			return '';
		}

		if ( $is_plus ) {
			return '+' . $digits;
		}

		if ( null !== $country_code && '' !== $country_code ) {
			$country_code = ltrim( preg_replace( '/\D/', '', $country_code ) ?? '', '0' );

			// A national number usually carries a trunk prefix the country code replaces.
			$digits = ltrim( $digits, '0' );

			return '+' . $country_code . $digits;
		}

		return $digits;
	}

	/**
	 * Mask a value, leaving a readable tail.
	 *
	 * @param string $value   Value to mask.
	 * @param int    $visible Characters left visible at the end.
	 * @return string
	 */
	public static function mask( string $value, int $visible = 4 ): string {
		$length = strlen( $value );

		if ( $length <= $visible ) {
			return str_repeat( '•', max( 0, $length ) );
		}

		return str_repeat( '•', $length - $visible ) . substr( $value, -$visible );
	}

	/**
	 * Convert a delimited string to `StudlyCase`.
	 *
	 * @param string $value Input such as `table-ordering`.
	 * @return string
	 */
	public static function studly( string $value ): string {
		return str_replace( ' ', '', ucwords( str_replace( array( '-', '_' ), ' ', $value ) ) );
	}

	/**
	 * Convert a string to `snake_case`.
	 *
	 * @param string $value Input.
	 * @return string
	 */
	public static function snake( string $value ): string {
		$value = preg_replace( '/\s+|-+/', '_', trim( $value ) ) ?? '';
		$value = preg_replace( '/(?<!^)[A-Z]/', '_$0', $value ) ?? '';

		return strtolower( (string) preg_replace( '/_+/', '_', $value ) );
	}

	/**
	 * A deterministic hex colour derived from a string.
	 *
	 * Gives every menu category and every driver a stable colour without an
	 * admin having to pick one.
	 *
	 * @param string $seed Seed value.
	 * @return string Hex colour including the leading `#`.
	 */
	public static function color_from( string $seed ): string {
		$palette = array(
			'#E5484D',
			'#E54D2E',
			'#F76B15',
			'#FFB224',
			'#46A758',
			'#12A594',
			'#00A2C7',
			'#3E63DD',
			'#6E56CF',
			'#AB4ABA',
			'#E93D82',
			'#AD7F58',
		);

		$index = hexdec( substr( md5( $seed ), 0, 8 ) ) % count( $palette );

		return $palette[ (int) $index ];
	}

	/**
	 * Whether a hex colour is dark enough to need light text on top.
	 *
	 * @param string $hex Hex colour, with or without the leading `#`.
	 * @return bool
	 */
	public static function is_dark( string $hex ): bool {
		$hex = ltrim( trim( $hex ), '#' );

		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return false;
		}

		$r = hexdec( substr( $hex, 0, 2 ) );
		$g = hexdec( substr( $hex, 2, 2 ) );
		$b = hexdec( substr( $hex, 4, 2 ) );

		// Rec. 709 relative luminance.
		$luminance = ( ( 0.2126 * $r ) + ( 0.7152 * $g ) + ( 0.0722 * $b ) ) / 255;

		return $luminance < 0.55;
	}

	/**
	 * Build a stable hash for a set of chosen modifiers.
	 *
	 * Two cart lines merge only when the item *and* every option matches, so
	 * "large, no onions" never merges with "large, extra onions".
	 *
	 * @param array<string, mixed> $parts Anything that distinguishes the line.
	 * @return string
	 */
	public static function signature( array $parts ): string {
		array_walk_recursive(
			$parts,
			static function ( &$value ): void {
				$value = is_scalar( $value ) || null === $value ? (string) $value : wp_json_encode( $value );
			}
		);

		self::ksort_recursive( $parts );

		return md5( (string) wp_json_encode( $parts ) );
	}

	/**
	 * Sort an array by key, at every depth.
	 *
	 * @param array<mixed> $array Array to sort, by reference.
	 * @return void
	 */
	private static function ksort_recursive( array &$array ): void {
		ksort( $array );

		foreach ( $array as &$value ) {
			if ( is_array( $value ) ) {
				self::ksort_recursive( $value );
			}
		}

		unset( $value );
	}
}
