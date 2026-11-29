<?php
/**
 * Time slot generation.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Modules\Scheduling;

use DateTimeImmutable;
use ProjectsFile\Database\Schema;
use ProjectsFile\Domain\Order\OrderRepository;
use ProjectsFile\Plugin;
use ProjectsFile\Support\Dates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

/**
 * Works out when a customer can actually receive their food.
 *
 * This is the least glamorous and most consequential calculation in the
 * plugin. Get it wrong in one direction and the kitchen is handed twelve
 * orders for 7:15pm it cannot possibly cook; get it wrong in the other and
 * the restaurant turns away business it could have taken.
 *
 * A slot is offered only when all of these hold:
 *
 * - the branch is open for that service on that weekday;
 * - the slot is not inside a holiday or a manual pause;
 * - it is far enough ahead to satisfy the lead time;
 * - today's cut-off for that slot has not passed;
 * - the slot's order cap has not been reached.
 */
final class SlotService {

	/**
	 * Available slots for a date.
	 *
	 * @param string $service_type `delivery`, `pickup` or `dine_in`.
	 * @param string $date         `Y-m-d` in the store timezone.
	 * @param int    $location_id  Branch.
	 * @return array<int, array{value: string, label: string, timestamp: int, remaining: int|null}>
	 */
	public function slots_for_date( string $service_type, string $date, int $location_id = 0 ): array {
		// Order counts stay on the caller's id (0 = every branch); hours, rules
		// and closures are stored against a real branch.
		$requested   = $location_id;
		$location_id = $this->branch( $location_id );

		$day = Dates::parse( $date . ' 00:00:00' );

		if ( null === $day ) {
			return array();
		}

		if ( $this->is_closed( $day, $service_type, $location_id ) ) {
			return array();
		}

		$rules = $this->rules_for( $service_type, $location_id, (int) $day->format( 'w' ) );

		if ( empty( $rules ) ) {
			return array();
		}

		$now    = Dates::now();
		$slots  = array();
		$orders = Plugin::instance()->get( OrderRepository::class );

		foreach ( $rules as $rule ) {
			$interval = max( 5, (int) $rule['interval_minutes'] );
			$lead     = (int) $rule['lead_minutes'];
			$cutoff   = (int) $rule['cutoff_minutes'];
			$max      = (int) $rule['max_orders'];

			// Never offer a slot further out than the rule allows.
			$horizon = $now->modify( '+' . max( 0, (int) $rule['max_days_ahead'] ) . ' days' )->setTime( 23, 59 );

			if ( $day > $horizon ) {
				continue;
			}

			$earliest = $now->modify( '+' . $lead . ' minutes' );

			for ( $minutes = (int) $rule['start_minutes']; $minutes < (int) $rule['end_minutes']; $minutes += $interval ) {
				$slot_start = $day->setTime( 0, 0 )->modify( '+' . $minutes . ' minutes' );

				// Already gone.
				if ( $slot_start < $earliest ) {
					continue;
				}

				// A cut-off closes ordering some minutes before the slot itself.
				if ( $cutoff > 0 && $slot_start->modify( '-' . $cutoff . ' minutes' ) < $now ) {
					continue;
				}

				if ( $this->is_paused( $slot_start, $service_type, $location_id ) ) {
					continue;
				}

				$remaining = null;

				if ( $max > 0 ) {
					$taken = $orders->count_in_window(
						$slot_start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( Dates::MYSQL ),
						$slot_start->modify( '+' . $interval . ' minutes' )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( Dates::MYSQL ),
						$service_type,
						$requested
					);

					$remaining = $max - $taken;

					if ( $remaining < 1 ) {
						continue;
					}
				}

				$slots[] = array(
					'value'     => $slot_start->format( 'Y-m-d H:i' ),
					'label'     => $this->format_slot_label( $slot_start, $interval, (string) $rule['label'] ),
					'timestamp' => $slot_start->getTimestamp(),
					'remaining' => $remaining,
				);
			}
		}

		// Two overlapping rules can produce the same moment twice.
		$unique = array();

		foreach ( $slots as $slot ) {
			$unique[ $slot['value'] ] = $slot;
		}

		ksort( $unique );

		/**
		 * Filter the generated time slots for a date.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, array<string, mixed>> $slots        The slots.
		 * @param string                           $service_type Service type.
		 * @param string                           $date         `Y-m-d`.
		 * @param int                              $location_id  Branch.
		 */
		return (array) apply_filters(
			'projectsfile_time_slots',
			array_values( $unique ),
			$service_type,
			$date,
			$location_id
		);
	}

	/**
	 * The next N dates that have at least one slot.
	 *
	 * @param string $service_type Service type.
	 * @param int    $location_id  Branch.
	 * @param int    $days         How many days to look ahead.
	 * @return array<int, array{date: string, label: string, slots: int}>
	 */
	public function available_dates( string $service_type, int $location_id = 0, int $days = 14 ): array {
		$dates  = array();
		$cursor = Dates::now();

		for ( $offset = 0; $offset < $days; $offset++ ) {
			$date  = $cursor->modify( '+' . $offset . ' days' );
			$key   = $date->format( Dates::DATE );
			$slots = $this->slots_for_date( $service_type, $key, $location_id );

			if ( empty( $slots ) ) {
				continue;
			}

			$dates[] = array(
				'date'  => $key,
				'label' => $this->format_date_label( $date, $offset ),
				'slots' => count( $slots ),
			);
		}

		return $dates;
	}

	/**
	 * The soonest moment an ASAP order could be ready.
	 *
	 * @param string $service_type Service type.
	 * @param int    $location_id  Branch.
	 * @return DateTimeImmutable|null Null when the branch is closed.
	 */
	public function asap_time( string $service_type, int $location_id = 0 ): ?DateTimeImmutable {
		$now = Dates::now();

		if ( ! $this->is_open_now( $service_type, $location_id ) ) {
			return null;
		}

		$prep = $this->prep_minutes( $service_type, $location_id );

		return $now->modify( '+' . $prep . ' minutes' );
	}

	/**
	 * Whether the branch is open for this service right now.
	 *
	 * @param string $service_type Service type.
	 * @param int    $location_id  Branch.
	 * @return bool
	 */
	public function is_open_now( string $service_type, int $location_id = 0 ): bool {
		global $wpdb;

		$location_id = $this->branch( $location_id );

		$now = Dates::now();

		if ( $this->is_paused( $now, $service_type, $location_id ) ) {
			return false;
		}

		if ( $this->is_closed( $now, $service_type, $location_id ) ) {
			return false;
		}

		$table   = Schema::table( 'location_hours' );
		$weekday = (int) $now->format( 'w' );
		$minutes = ( (int) $now->format( 'G' ) * 60 ) + (int) $now->format( 'i' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT open_minutes, close_minutes, is_closed FROM %i
				WHERE location_id = %d AND weekday = %d AND service_type IN ('all', %s)",
				$table,
				$location_id,
				$weekday,
				$service_type
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['is_closed'] ) ) {
				continue;
			}

			$open  = (int) $row['open_minutes'];
			$close = (int) $row['close_minutes'];

			if ( $minutes >= $open && $minutes < $close ) {
				return true;
			}
		}

		/*
		 * A shift that runs past midnight is stored on the previous day with
		 * a close time above 1440, so "now" at 00:30 has to be checked as
		 * 24:30 against yesterday's row.
		 */
		$yesterday = ( $weekday + 6 ) % 7;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$late = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT open_minutes, close_minutes FROM %i
				WHERE location_id = %d AND weekday = %d AND is_closed = 0
				AND close_minutes > 1440 AND service_type IN ('all', %s)",
				$table,
				$location_id,
				$yesterday,
				$service_type
			),
			ARRAY_A
		);

		foreach ( (array) $late as $row ) {
			if ( is_array( $row ) && ( $minutes + 1440 ) < (int) $row['close_minutes'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve "no branch chosen" (0) to the primary branch.
	 *
	 * Single-location stores never set a branch on the cart, but their hours,
	 * slot rules and closures are saved against the real branch row. Querying
	 * with 0 found nothing, so the shop always showed as closed.
	 *
	 * @param int $location_id Requested branch.
	 * @return int
	 */
	private function branch( int $location_id ): int {
		if ( $location_id > 0 ) {
			return $location_id;
		}

		static $primary = null;

		if ( null === $primary ) {
			global $wpdb;

			$table = Schema::table( 'locations' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$primary = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i ORDER BY is_primary DESC, id ASC LIMIT 1", $table ) );
		}

		return $primary;
	}

	/**
	 * Preparation time for a service.
	 *
	 * @param string $service_type Service type.
	 * @param int    $location_id  Branch.
	 * @return int
	 */
	public function prep_minutes( string $service_type, int $location_id = 0 ): int {
		global $wpdb;

		$table = Schema::table( 'locations' );

		$column = 'delivery' === $service_type ? 'delivery_prep_minutes' : 'prep_minutes';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$minutes = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT %i FROM %i WHERE id = %d OR (%d = 0 AND is_primary = 1) LIMIT 1',
				$column,
				$table,
				$location_id,
				$location_id
			)
		);

		/**
		 * Filter the preparation time used for ASAP orders.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $minutes      Preparation minutes.
		 * @param string $service_type Service type.
		 * @param int    $location_id  Branch.
		 */
		return (int) apply_filters(
			'projectsfile_prep_minutes',
			$minutes > 0 ? $minutes : 20,
			$service_type,
			$location_id
		);
	}

	/**
	 * Slot rules that apply to a weekday.
	 *
	 * @param string $service_type Service type.
	 * @param int    $location_id  Branch.
	 * @param int    $weekday      0 (Sunday) to 6.
	 * @return array<int, array<string, mixed>>
	 */
	private function rules_for( string $service_type, int $location_id, int $weekday ): array {
		global $wpdb;

		$table = Schema::table( 'time_slots' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE location_id = %d AND service_type = %s AND enabled = 1
				ORDER BY sort_order ASC, start_minutes ASC",
				$table,
				$location_id,
				$service_type
			),
			ARRAY_A
		);

		return array_values(
			array_filter(
				(array) $rows,
				static function ( $row ) use ( $weekday ): bool {
					if ( ! is_array( $row ) ) {
						return false;
					}

					$days = array_map( 'intval', array_filter( explode( ',', (string) $row['weekdays'] ), 'is_numeric' ) );

					return empty( $days ) || in_array( $weekday, $days, true );
				}
			)
		);
	}

	/**
	 * Whether a moment falls inside a holiday closure.
	 *
	 * @param DateTimeImmutable $moment       The moment.
	 * @param string            $service_type Service type.
	 * @param int               $location_id  Branch.
	 * @return bool
	 */
	private function is_closed( DateTimeImmutable $moment, string $service_type, int $location_id ): bool {
		global $wpdb;

		$table = Schema::table( 'holidays' );
		$date  = $moment->format( Dates::DATE );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT start_date, end_date, repeats_yearly, start_minutes, end_minutes FROM %i
				WHERE location_id = %d AND service_type IN ('all', %s)",
				$table,
				$location_id,
				$service_type
			),
			ARRAY_A
		);

		$minutes = ( (int) $moment->format( 'G' ) * 60 ) + (int) $moment->format( 'i' );

		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$start = (string) $row['start_date'];
			$end   = (string) $row['end_date'];

			// A yearly closure matches on month and day, whatever the year.
			if ( ! empty( $row['repeats_yearly'] ) ) {
				$start = $moment->format( 'Y' ) . substr( $start, 4 );
				$end   = $moment->format( 'Y' ) . substr( $end, 4 );
			}

			if ( $date < $start || $date > $end ) {
				continue;
			}

			// A part-day closure only blocks its own window.
			if ( null !== $row['start_minutes'] && null !== $row['end_minutes'] ) {
				if ( $minutes >= (int) $row['start_minutes'] && $minutes < (int) $row['end_minutes'] ) {
					return true;
				}

				continue;
			}

			return true;
		}

		return false;
	}

	/**
	 * Whether the branch has manually paused this service.
	 *
	 * The button a manager hits when the kitchen is drowning. It has to take
	 * effect on the next page load, not the next cron run.
	 *
	 * @param DateTimeImmutable $moment       The moment.
	 * @param string            $service_type Service type.
	 * @param int               $location_id  Branch.
	 * @return bool
	 */
	private function is_paused( DateTimeImmutable $moment, string $service_type, int $location_id ): bool {
		global $wpdb;

		$table = Schema::table( 'locations' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT is_paused, paused_until FROM %i WHERE id = %d OR (%d = 0 AND is_primary = 1) LIMIT 1",
				$table,
				$location_id,
				$location_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) || empty( $row['is_paused'] ) ) {
			return false;
		}

		// A pause with no end time is indefinite.
		if ( empty( $row['paused_until'] ) ) {
			return true;
		}

		$until = Dates::parse_utc( (string) $row['paused_until'] );

		return null !== $until && $moment->getTimestamp() < $until->getTimestamp();
	}

	/**
	 * A readable label for a slot.
	 *
	 * @param DateTimeImmutable $start    Slot start.
	 * @param int               $interval Slot length in minutes.
	 * @param string            $label    Optional label from the rule.
	 * @return string
	 */
	private function format_slot_label( DateTimeImmutable $start, int $interval, string $label ): string {
		if ( '' !== $label ) {
			return $label;
		}

		$format = (string) get_option( 'time_format', 'g:i a' );

		// A window reads better than a single time for anything over 20 minutes.
		if ( $interval > 20 ) {
			return sprintf(
				'%1$s – %2$s',
				wp_date( $format, $start->getTimestamp(), Dates::timezone() ),
				wp_date( $format, $start->modify( '+' . $interval . ' minutes' )->getTimestamp(), Dates::timezone() )
			);
		}

		return (string) wp_date( $format, $start->getTimestamp(), Dates::timezone() );
	}

	/**
	 * A readable label for a date.
	 *
	 * @param DateTimeImmutable $date   The date.
	 * @param int               $offset Days from today.
	 * @return string
	 */
	private function format_date_label( DateTimeImmutable $date, int $offset ): string {
		if ( 0 === $offset ) {
			return __( 'Today', 'projectsfile-restaurant-ordering' );
		}

		if ( 1 === $offset ) {
			return __( 'Tomorrow', 'projectsfile-restaurant-ordering' );
		}

		return (string) wp_date( 'D j M', $date->getTimestamp(), Dates::timezone() );
	}
}
