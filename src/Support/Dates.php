<?php
/**
 * Date and time helpers.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Time handling for a business whose day does not end at midnight.
 *
 * Two rules hold everywhere in ProjectsFile Restaurant Ordering:
 *
 * 1. Everything is stored in UTC and displayed in the store's timezone.
 * 2. A "service day" runs from opening until closing, even when closing is
 *    02:00 the next calendar day. An order placed at 01:30 on Saturday
 *    belongs to Friday's service, and every report must agree.
 */
final class Dates {

	/**
	 * MySQL datetime format.
	 */
	public const MYSQL = 'Y-m-d H:i:s';

	/**
	 * ISO-8601 date.
	 */
	public const DATE = 'Y-m-d';

	/**
	 * 24-hour time.
	 */
	public const TIME = 'H:i';

	/**
	 * The store timezone.
	 *
	 * Falls back through the ProjectsFile Restaurant Ordering setting, then the WordPress site
	 * timezone, then UTC.
	 *
	 * @return DateTimeZone
	 */
	public static function timezone(): DateTimeZone {
		static $zone = null;

		if ( $zone instanceof DateTimeZone ) {
			return $zone;
		}

		$option   = get_option( 'projectsfile_settings', array() );
		$setting  = is_array( $option ) && ! empty( $option['general']['timezone'] )
			? (string) $option['general']['timezone']
			: '';

		if ( '' !== $setting && 'site' !== $setting ) {
			try {
				$zone = new DateTimeZone( $setting );

				return $zone;
			} catch ( Exception $e ) {
				unset( $e ); // Fall through to the site timezone.
			}
		}

		$zone = wp_timezone();

		return $zone;
	}

	/**
	 * A local calendar day as a UTC range, for querying UTC columns.
	 *
	 * Columns hold UTC, so DATE( column ) = local date drops evening rows
	 * west of UTC into the next day. Use: column >= start AND column < end.
	 *
	 * @param string $local_date Y-m-d in the restaurant's timezone.
	 * @return array{0: string, 1: string} UTC MySQL datetimes.
	 */
	public static function local_day_utc_range( string $local_date ): array {
		$utc   = new DateTimeZone( 'UTC' );
		$start = DateTimeImmutable::createFromFormat( '!Y-m-d', $local_date, self::timezone() );

		if ( false === $start ) {
			$start = self::now()->setTime( 0, 0 );
		}

		return array(
			$start->setTimezone( $utc )->format( self::MYSQL ),
			$start->modify( '+1 day' )->setTimezone( $utc )->format( self::MYSQL ),
		);
	}

	/**
	 * "Now", in the store timezone.
	 *
	 * @return DateTimeImmutable
	 */
	public static function now(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', self::timezone() );
	}

	/**
	 * "Now", in UTC.
	 *
	 * @return DateTimeImmutable
	 */
	public static function now_utc(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Parse an arbitrary value into a store-timezone date.
	 *
	 * Accepts a `DateTimeInterface`, a Unix timestamp, or any string
	 * `DateTimeImmutable` understands. Naive strings are read as store time,
	 * which is what a user typing `2026-09-01 19:30` into a form means.
	 *
	 * @param DateTimeInterface|string|int|null $value Value to parse.
	 * @return DateTimeImmutable|null Null when unparseable.
	 */
	public static function parse( DateTimeInterface|string|int|null $value ): ?DateTimeImmutable {
		if ( null === $value || '' === $value ) {
			return null;
		}

		if ( $value instanceof DateTimeImmutable ) {
			return $value->setTimezone( self::timezone() );
		}

		if ( $value instanceof DateTimeInterface ) {
			return DateTimeImmutable::createFromInterface( $value )->setTimezone( self::timezone() );
		}

		if ( is_int( $value ) ) {
			return ( new DateTimeImmutable( '@' . $value ) )->setTimezone( self::timezone() );
		}

		// A bare integer string is a timestamp, not a year.
		if ( ctype_digit( $value ) && strlen( $value ) >= 9 ) {
			return ( new DateTimeImmutable( '@' . $value ) )->setTimezone( self::timezone() );
		}

		try {
			return new DateTimeImmutable( $value, self::timezone() );
		} catch ( Exception $e ) {
			unset( $e );

			return null;
		}
	}

	/**
	 * Parse a value that is known to be stored in UTC.
	 *
	 * Every datetime column ProjectsFile Restaurant Ordering writes is UTC, so this is the reader for
	 * anything coming back out of the database.
	 *
	 * @param DateTimeInterface|string|int|null $value Value to parse.
	 * @return DateTimeImmutable|null Null when unparseable.
	 */
	public static function parse_utc( DateTimeInterface|string|int|null $value ): ?DateTimeImmutable {
		if ( null === $value || '' === $value || '0000-00-00 00:00:00' === $value ) {
			return null;
		}

		if ( $value instanceof DateTimeInterface ) {
			return DateTimeImmutable::createFromInterface( $value );
		}

		if ( is_int( $value ) ) {
			return new DateTimeImmutable( '@' . $value );
		}

		try {
			return new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
		} catch ( Exception $e ) {
			unset( $e );

			return null;
		}
	}

	/**
	 * Render a date as a UTC MySQL string, ready for `$wpdb`.
	 *
	 * @param DateTimeInterface|string|int|null $value Value to convert.
	 * @return string|null
	 */
	public static function to_mysql_utc( DateTimeInterface|string|int|null $value ): ?string {
		$date = self::parse( $value );

		return $date?->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::MYSQL );
	}

	/**
	 * Format a date for display, honouring the site's date and time formats.
	 *
	 * @param DateTimeInterface|string|int|null $value  Value to format.
	 * @param string                            $format A `date()` format, or
	 *                                                  `date`, `time` or
	 *                                                  `datetime` for the
	 *                                                  site defaults.
	 * @return string Empty string when unparseable.
	 */
	public static function display( DateTimeInterface|string|int|null $value, string $format = 'datetime' ): string {
		$date = $value instanceof DateTimeInterface
			? self::parse( $value )
			: self::parse_utc( $value )?->setTimezone( self::timezone() );

		if ( null === $date ) {
			return '';
		}

		$pattern = match ( $format ) {
			'date'     => (string) get_option( 'date_format', 'F j, Y' ),
			'time'     => (string) get_option( 'time_format', 'g:i a' ),
			'datetime' => get_option( 'date_format', 'F j, Y' ) . ' ' . get_option( 'time_format', 'g:i a' ),
			default    => $format,
		};

		return wp_date( $pattern, $date->getTimestamp(), self::timezone() );
	}

	/**
	 * A relative description such as "in 25 minutes" or "12 minutes ago".
	 *
	 * Used throughout the kitchen display, where an absolute clock time is
	 * useless but "this ticket is 18 minutes old" is the whole job.
	 *
	 * @param DateTimeInterface|string|int|null $value Value to describe.
	 * @return string
	 */
	public static function human_diff( DateTimeInterface|string|int|null $value ): string {
		$date = $value instanceof DateTimeInterface ? self::parse( $value ) : self::parse_utc( $value );

		if ( null === $date ) {
			return '';
		}

		$now     = time();
		$then    = $date->getTimestamp();
		$diff    = human_time_diff( $then, $now );
		$is_past = $then <= $now;

		return $is_past
			/* translators: %s: a human-readable duration such as "12 mins". */
			? sprintf( __( '%s ago', 'projectsfile-restaurant-ordering' ), $diff )
			/* translators: %s: a human-readable duration such as "12 mins". */
			: sprintf( __( 'in %s', 'projectsfile-restaurant-ordering' ), $diff );
	}

	/**
	 * Whole minutes elapsed since a moment. Negative when it is still ahead.
	 *
	 * @param DateTimeInterface|string|int|null $value Value to measure from.
	 * @return int
	 */
	public static function minutes_since( DateTimeInterface|string|int|null $value ): int {
		$date = $value instanceof DateTimeInterface ? self::parse( $value ) : self::parse_utc( $value );

		if ( null === $date ) {
			return 0;
		}

		return (int) floor( ( time() - $date->getTimestamp() ) / MINUTE_IN_SECONDS );
	}

	/**
	 * Convert `HH:MM` to minutes past midnight.
	 *
	 * Accepts `25:30` to mean 01:30 the following day, which is how a late
	 * closing time is expressed in the opening-hours editor.
	 *
	 * @param string $time Time string.
	 * @return int|null Null when malformed.
	 */
	public static function time_to_minutes( string $time ): ?int {
		$time = trim( $time );

		if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', $time, $matches ) ) {
			return null;
		}

		$hours   = (int) $matches[1];
		$minutes = (int) $matches[2];

		if ( $minutes > 59 || $hours > 47 ) {
			return null;
		}

		return ( $hours * 60 ) + $minutes;
	}

	/**
	 * Convert minutes past midnight back to `HH:MM`.
	 *
	 * @param int  $minutes Minutes past midnight, possibly beyond 1440.
	 * @param bool $wrap    Whether to wrap past midnight into 0-23h.
	 * @return string
	 */
	public static function minutes_to_time( int $minutes, bool $wrap = true ): string {
		if ( $wrap ) {
			$minutes %= 1440;
		}

		if ( $minutes < 0 ) {
			$minutes += 1440;
		}

		return sprintf( '%02d:%02d', intdiv( $minutes, 60 ), $minutes % 60 );
	}

	/**
	 * Format minutes past midnight for display, honouring the site's format.
	 *
	 * @param int $minutes Minutes past midnight.
	 * @return string
	 */
	public static function display_minutes( int $minutes ): string {
		$reference = self::now()->setTime( 0, 0 )->modify( '+' . $minutes . ' minutes' );

		return wp_date( (string) get_option( 'time_format', 'g:i a' ), $reference->getTimestamp(), self::timezone() );
	}

	/**
	 * The service day a moment belongs to.
	 *
	 * Anything before the cutoff counts as the previous calendar day's
	 * service, so a 01:30 order lands in Friday night's totals rather than
	 * opening Saturday's books.
	 *
	 * @param DateTimeInterface|string|int|null $value          Moment to classify.
	 * @param int                               $cutoff_minutes Minutes past
	 *                                                          midnight at which
	 *                                                          a new service day
	 *                                                          begins.
	 * @return string `Y-m-d` in the store timezone.
	 */
	public static function service_day( DateTimeInterface|string|int|null $value = null, int $cutoff_minutes = 240 ): string {
		$date = null === $value
			? self::now()
			: ( $value instanceof DateTimeInterface ? self::parse( $value ) : self::parse_utc( $value )?->setTimezone( self::timezone() ) );

		if ( null === $date ) {
			$date = self::now();
		}

		$minutes_today = ( (int) $date->format( 'G' ) * 60 ) + (int) $date->format( 'i' );

		if ( $minutes_today < $cutoff_minutes ) {
			$date = $date->modify( '-1 day' );
		}

		return $date->format( self::DATE );
	}

	/**
	 * Weekday key for a date, as used by the opening-hours schedule.
	 *
	 * @param DateTimeInterface|string|int|null $value Date to inspect.
	 * @return string One of `sunday` … `saturday`.
	 */
	public static function weekday( DateTimeInterface|string|int|null $value = null ): string {
		$date = null === $value ? self::now() : ( self::parse( $value ) ?? self::now() );

		return strtolower( $date->format( 'l' ) );
	}

	/**
	 * The seven weekday keys in the site's configured start-of-week order.
	 *
	 * @return array<int, string>
	 */
	public static function week_days(): array {
		$days  = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );
		$start = (int) get_option( 'start_of_week', 1 );

		return array_merge( array_slice( $days, $start ), array_slice( $days, 0, $start ) );
	}

	/**
	 * Translated weekday labels keyed by weekday key.
	 *
	 * @return array<string, string>
	 */
	public static function week_day_labels(): array {
		return array(
			'monday'    => __( 'Monday', 'projectsfile-restaurant-ordering' ),
			'tuesday'   => __( 'Tuesday', 'projectsfile-restaurant-ordering' ),
			'wednesday' => __( 'Wednesday', 'projectsfile-restaurant-ordering' ),
			'thursday'  => __( 'Thursday', 'projectsfile-restaurant-ordering' ),
			'friday'    => __( 'Friday', 'projectsfile-restaurant-ordering' ),
			'saturday'  => __( 'Saturday', 'projectsfile-restaurant-ordering' ),
			'sunday'    => __( 'Sunday', 'projectsfile-restaurant-ordering' ),
		);
	}

	/**
	 * Round a moment up to the next multiple of an interval.
	 *
	 * Turns "the kitchen needs 20 minutes" into a slot that starts on a tidy
	 * boundary rather than at 19:07.
	 *
	 * @param DateTimeImmutable $date     Moment to round.
	 * @param int               $interval Interval in minutes.
	 * @return DateTimeImmutable
	 */
	public static function ceil_to_interval( DateTimeImmutable $date, int $interval ): DateTimeImmutable {
		if ( $interval < 1 ) {
			return $date;
		}

		$minutes   = ( (int) $date->format( 'G' ) * 60 ) + (int) $date->format( 'i' );
		$remainder = $minutes % $interval;

		if ( 0 === $remainder && 0 === (int) $date->format( 's' ) ) {
			return $date;
		}

		return $date
			->setTime( 0, 0 )
			->modify( '+' . ( $minutes - $remainder + $interval ) . ' minutes' );
	}

	/**
	 * Every date in an inclusive range.
	 *
	 * @param DateTimeImmutable $start First date.
	 * @param DateTimeImmutable $end   Last date.
	 * @param int               $limit Safety cap on the number of dates.
	 * @return array<int, DateTimeImmutable>
	 */
	public static function date_range( DateTimeImmutable $start, DateTimeImmutable $end, int $limit = 366 ): array {
		$dates   = array();
		$cursor  = $start->setTime( 0, 0 );
		$last    = $end->setTime( 0, 0 );
		$counter = 0;

		while ( $cursor <= $last && $counter < $limit ) {
			$dates[] = $cursor;
			$cursor  = $cursor->modify( '+1 day' );
			++$counter;
		}

		return $dates;
	}
}
