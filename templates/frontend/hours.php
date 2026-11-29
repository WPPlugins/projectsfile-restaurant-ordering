<?php
/**
 * Opening hours.
 *
 * Copy to `yourtheme/projectsfile/frontend/hours.php` to customise.
 *
 * @package ProjectsFile
 *
 * @var array<string, string> $atts Shortcode attributes.
 */

use ProjectsFile\Database\Schema;
use ProjectsFile\Support\Dates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

global $wpdb;

$atts = isset( $atts ) && is_array( $atts ) ? $atts : array();

$location = (int) ( $atts['location'] ?? 0 );
$service  = sanitize_key( (string) ( $atts['service'] ?? 'all' ) );
$table    = Schema::table( 'location_hours' );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$rows = $wpdb->get_results(
	$wpdb->prepare(
		"SELECT weekday, open_minutes, close_minutes, is_closed FROM %i
		WHERE location_id = %d AND service_type IN ('all', %s)
		ORDER BY weekday ASC, open_minutes ASC",
		$table,
		$location,
		$service
	),
	ARRAY_A
);

if ( empty( $rows ) ) {
	return;
}

// Group the shifts by weekday: a split-service kitchen has two rows a day.
$by_day = array();

foreach ( $rows as $row ) {
	$by_day[ (int) $row['weekday'] ][] = $row;
}

$labels  = Dates::week_day_labels();
$keys    = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );
$today   = (int) Dates::now()->format( 'w' );
$ordered = Dates::week_days();
?>
<ul class="projectsfile-hours">
	<?php
	foreach ( $ordered as $day_key ) :
		$index  = array_search( $day_key, $keys, true );
		$shifts = $by_day[ $index ] ?? array();

		$open = array_filter(
			$shifts,
			static fn( array $shift ): bool => empty( $shift['is_closed'] )
		);

		$times = empty( $open )
			? __( 'Closed', 'projectsfile-restaurant-ordering' )
			: implode(
				', ',
				array_map(
					static fn( array $shift ): string => sprintf(
						'%1$s – %2$s',
						Dates::display_minutes( (int) $shift['open_minutes'] ),
						Dates::display_minutes( (int) $shift['close_minutes'] )
					),
					$open
				)
			);
		?>
		<li<?php echo $index === $today ? ' class="is-today"' : ''; ?>>
			<span><?php echo esc_html( $labels[ $day_key ] ); ?></span>
			<span><?php echo esc_html( $times ); ?></span>
		</li>
	<?php endforeach; ?>
</ul>
