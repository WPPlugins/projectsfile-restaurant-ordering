<?php
/**
 * Data migrations.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Database;

use ProjectsFile\Support\Str;

defined( 'ABSPATH' ) || exit;

/**
 * Runs one-off data migrations between schema versions.
 *
 * `dbDelta()` already reconciles table structure, so migrations here are only
 * for data that has to be *moved* or *recomputed* — backfilling a new column,
 * renaming a status, splitting a field. Each step runs at most once, tracked
 * by the schema version it belongs to.
 */
final class Migrator {

	/**
	 * Option storing the list of migration keys already applied.
	 */
	private const APPLIED_OPTION = 'projectsfile_applied_migrations';

	/**
	 * Migration steps, keyed by the schema version that introduced them.
	 *
	 * Keys are compared with `version_compare()`, so order in this array is
	 * irrelevant — the runner sorts them.
	 *
	 * @return array<string, callable(): void>
	 */
	private static function steps(): array {
		return array(
			/*
			 * 1.0.0 is the initial release, so there is nothing to migrate
			 * from. The entry documents the shape for the first real upgrade.
			 */
			'1.0.0' => static function (): void {
				// No-op: baseline.
			},

			/*
			 * `promotions.code` carries a UNIQUE index, and a blank code is a
			 * legitimate value: it means the offer applies itself rather than
			 * being typed in. MySQL permits many NULLs under a UNIQUE index
			 * but only one empty string, so a second automatic offer was
			 * refused by the database. The column is now nullable; the rows
			 * that predate that have to follow it, or the old value keeps
			 * occupying the one blank slot.
			 */
			'1.0.1' => static function (): void {
				global $wpdb;

				$table = Schema::table( 'promotions' );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET code = NULL WHERE code = ''", $table ) );

				/*
				 * A table saved through the editor before this release got no QR
				 * token, because the editor had no way to generate one. Its
				 * ordering link points at an empty token, so its printed code
				 * would open the menu with no table attached. Give those rows a
				 * token now rather than waiting for someone to notice.
				 */
				$tables = Schema::table( 'tables' );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$blank = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE qr_token = ''", $tables ) );

				foreach ( $blank as $id ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update(
						$tables,
						array( 'qr_token' => Str::token( 16 ) ),
						array( 'id' => (int) $id ),
						array( '%s' ),
						array( '%d' )
					);
				}
			},
		);
	}

	/**
	 * Apply every migration between two versions.
	 *
	 * @param string $from Previously installed schema version.
	 * @param string $to   Target schema version.
	 * @return void
	 */
	public static function run( string $from, string $to ): void {
		$applied = (array) get_option( self::APPLIED_OPTION, array() );
		$steps   = self::steps();

		uksort( $steps, static fn( string $a, string $b ): int => version_compare( $a, $b ) );

		foreach ( $steps as $version => $callback ) {
			if ( in_array( $version, $applied, true ) ) {
				continue;
			}

			if ( version_compare( $version, $from, '<=' ) && '0' !== $from ) {
				// Already covered by an earlier install; record and skip.
				$applied[] = $version;
				continue;
			}

			if ( version_compare( $version, $to, '>' ) ) {
				continue;
			}

			$callback();

			$applied[] = $version;

			/**
			 * Fires after a single migration step completes.
			 *
			 * @since 1.0.0
			 *
			 * @param string $version The migration key.
			 */
			do_action( 'projectsfile_migration_applied', $version );
		}

		update_option( self::APPLIED_OPTION, array_values( array_unique( $applied ) ), false );
	}

	/**
	 * Mark every known migration as applied, without running any.
	 *
	 * Used on a fresh install: there is no legacy data to convert.
	 *
	 * @return void
	 */
	public static function mark_all_applied(): void {
		update_option( self::APPLIED_OPTION, array_keys( self::steps() ), false );
	}
}
