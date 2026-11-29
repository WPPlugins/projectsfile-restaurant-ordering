<?php
/**
 * WP-CLI commands.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Cli;

use ProjectsFile\Database\Installer;
use ProjectsFile\Domain\Cart\Cart;
use ProjectsFile\Domain\Order\OrderRepository;
use ProjectsFile\License\LicenseManager;
use ProjectsFile\Plugin;
use ProjectsFile\Support\Logger;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * `wp projectsfile …`
 *
 * Exists because the people who run restaurant sites at scale — agencies and
 * hosts managing dozens of locations — do not want to click through wp-admin
 * on every one of them. Licence activation and health checks in particular
 * need to be scriptable.
 */
final class CommandRegistrar {

	/**
	 * Register the command namespace.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! class_exists( WP_CLI::class ) ) {
			return;
		}

		if ( Plugin::is_pro_edition() ) {
			WP_CLI::add_command( 'projectsfile license', array( self::class, 'license' ) );
		}
		WP_CLI::add_command( 'projectsfile status', array( self::class, 'status' ) );
		WP_CLI::add_command( 'projectsfile install', array( self::class, 'install' ) );
		WP_CLI::add_command( 'projectsfile cleanup', array( self::class, 'cleanup' ) );
		WP_CLI::add_command( 'projectsfile import-woo', array( self::class, 'import_woo' ) );
		WP_CLI::add_command( 'projectsfile rollup', array( self::class, 'rollup' ) );
	}

	/**
	 * Import WooCommerce products as menu items.
	 *
	 * Idempotent: re-running updates the items it already created rather than
	 * duplicating them, so a partial import can simply be run again.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<limit>]
	 * : How many products to process. Default 200.
	 *
	 * ## EXAMPLES
	 *
	 *     wp projectsfile import-woo --limit=500
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Flags.
	 * @return void
	 */
	public static function import_woo( array $args, array $assoc_args ): void {
		$bridge = Plugin::instance()->get( \ProjectsFile\Integrations\WooCommerce\WooCommerceBridge::class );

		if ( ! $bridge->is_woocommerce_active() ) {
			WP_CLI::error( 'WooCommerce is not active on this site.' );
		}

		$result = $bridge->import_products( (int) ( $assoc_args['limit'] ?? 200 ) );

		WP_CLI::success(
			sprintf(
				'%d created, %d updated, %d skipped.',
				$result['created'],
				$result['updated'],
				$result['skipped']
			)
		);
	}

	/**
	 * Rebuild the reporting rollups.
	 *
	 * Useful after importing historical orders, or if cron was disabled for a
	 * stretch and the numbers on the Reports screen have gaps.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : How many days back to rebuild. Default 30.
	 *
	 * ## EXAMPLES
	 *
	 *     wp projectsfile rollup --days=365
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Flags.
	 * @return void
	 */
	public static function rollup( array $args, array $assoc_args ): void {
		$days = max( 1, (int) ( $assoc_args['days'] ?? 30 ) );

		$registry = Plugin::instance()->get( \ProjectsFile\Modules\ModuleRegistry::class );
		$module   = $registry->get( 'analytics' );

		if ( ! $module instanceof \ProjectsFile\Modules\Analytics\Module ) {
			WP_CLI::error( 'The reporting module is not available. It requires a Pro licence.' );
		}

		$progress = \WP_CLI\Utils\make_progress_bar( 'Rebuilding reports', $days );

		for ( $offset = 0; $offset < $days; $offset++ ) {
			$day = \ProjectsFile\Support\Dates::now()->modify( '-' . $offset . ' days' );

			$module->rollup( $day->format( \ProjectsFile\Support\Dates::DATE ) );

			$progress->tick();
		}

		$progress->finish();

		WP_CLI::success( sprintf( 'Rebuilt %d day(s) of reporting data.', $days ) );
	}

	/**
	 * Manage the license.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : One of activate, deactivate, check, status.
	 *
	 * [--key=<key>]
	 * : The license key. Required for activate.
	 *
	 * ## EXAMPLES
	 *
	 *     wp projectsfile license activate --key=XXXX-XXXX-XXXX
	 *     wp projectsfile license check
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Flags.
	 * @return void
	 */
	public static function license( array $args, array $assoc_args ): void {
		$manager = Plugin::instance()->get( LicenseManager::class );
		$action  = $args[0] ?? 'status';

		switch ( $action ) {
			case 'activate':
				$key = $assoc_args['key'] ?? '';

				if ( '' === $key ) {
					WP_CLI::error( 'Pass a key with --key=…' );
				}

				$status = $manager->activate( $key );

				if ( $status->is_valid() ) {
					WP_CLI::success( 'License activated. Pro features are available.' );
				} else {
					WP_CLI::error( $status->message() ?: $status->label() );
				}
				break;

			case 'deactivate':
				$status = $manager->deactivate();

				if ( $status->get( 'deactivation_refused' ) ) {
					WP_CLI::error( $status->message() ?: 'Only the vendor can release this seat. Contact support.' );
				}

				WP_CLI::success( 'License deactivated on this site.' );
				break;

			case 'check':
				$status = $manager->refresh();
				WP_CLI::log( 'State:  ' . $status->label() );
				WP_CLI::log( 'Tier:   ' . $status->tier() );
				WP_CLI::log( 'Expiry: ' . ( $status->expires_at() ?? 'never' ) );

				if ( ! $status->is_valid() ) {
					WP_CLI::warning( $status->message() ?: 'Pro features are not active.' );
				}
				break;

			default:
				$status = $manager->status();

				WP_CLI::log( 'Plan:   ' . ( $manager->is_pro() ? 'Pro' : 'Core' ) );
				WP_CLI::log( 'State:  ' . $status->label() );
				WP_CLI::log( 'Domain: ' . $manager->domain() );
				WP_CLI::log( 'Expiry: ' . ( $status->expires_at() ?? 'never' ) );
		}
	}

	/**
	 * Report on this install's health.
	 *
	 * ## EXAMPLES
	 *
	 *     wp projectsfile status
	 *
	 * @return void
	 */
	public static function status(): void {
		global $wpdb;

		$missing = array();

		foreach ( \ProjectsFile\Database\Schema::all_tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				$missing[] = $table;
			}
		}

		$orders = Plugin::instance()->get( OrderRepository::class );

		WP_CLI::log( 'Version:  ' . PROJECTSFILE_VERSION );
		WP_CLI::log( 'Schema:   ' . (string) get_option( Installer::VERSION_OPTION, 'not installed' ) );
		WP_CLI::log( 'Plan:     ' . Plugin::plan_label() );
		WP_CLI::log( 'Orders:   ' . number_format_i18n( $orders->count() ) );
		WP_CLI::log( 'Features: ' . implode( ', ', Plugin::instance()->get( \ProjectsFile\Modules\ModuleRegistry::class )->booted() ) );

		if ( empty( $missing ) ) {
			WP_CLI::success( 'All database tables present.' );

			return;
		}

		WP_CLI::warning( count( $missing ) . ' table(s) missing:' );

		foreach ( $missing as $table ) {
			WP_CLI::log( '  - ' . $table );
		}

		WP_CLI::log( 'Run: wp projectsfile install' );
	}

	/**
	 * Create or repair the database tables and roles.
	 *
	 * Safe to run on a live install: `dbDelta` only adds what is missing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp projectsfile install
	 *
	 * @return void
	 */
	public static function install(): void {
		Installer::create_tables();
		Installer::register_roles();
		Installer::schedule_cron();

		WP_CLI::success( 'Tables, roles and scheduled jobs are in place.' );
	}

	/**
	 * Remove expired carts and old log files.
	 *
	 * ## OPTIONS
	 *
	 * [--log-days=<days>]
	 * : Keep log files newer than this many days. Default 30.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Flags.
	 * @return void
	 */
	public static function cleanup( array $args, array $assoc_args ): void {
		$carts = Cart::purge_expired();
		$logs  = Plugin::instance()->get( Logger::class )->prune( (int) ( $assoc_args['log-days'] ?? 30 ) );

		WP_CLI::success(
			sprintf( 'Removed %d expired cart(s) and %d old log file(s).', $carts, $logs )
		);
	}
}
