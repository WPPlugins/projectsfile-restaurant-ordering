<?php
/**
 * Installation and lifecycle.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Database;

use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Str;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

/**
 * Creates tables, roles, cron events and first-run data.
 *
 * Activation is idempotent: running it on an existing install repairs
 * anything missing rather than clobbering data. Deactivation only unschedules
 * cron; nothing is destroyed until the plugin is deleted and the site owner
 * has opted in to data removal.
 */
final class Installer {

	/**
	 * Option holding the installed schema version.
	 */
	public const VERSION_OPTION = 'projectsfile_schema_version';

	/**
	 * Option holding the installed plugin version.
	 */
	public const PLUGIN_VERSION_OPTION = 'projectsfile_version';

	/**
	 * Option flagging that the setup wizard has not run.
	 */
	public const ONBOARDING_OPTION = 'projectsfile_needs_onboarding';

	/**
	 * Cron hooks and their recurrence.
	 *
	 * @var array<string, string>
	 */
	private const CRON_EVENTS = array(
		'projectsfile_process_notification_queue' => 'projectsfile_every_minute',
		'projectsfile_reservation_reminders'      => 'projectsfile_quarter_hourly',
		'projectsfile_rollup_analytics'           => 'hourly',
		'projectsfile_daily_maintenance'          => 'daily',
		'projectsfile_license_heartbeat'          => 'twicedaily',
	);

	/**
	 * Cron hooks answered only by code the free WordPress.org build leaves out.
	 *
	 * @var array<int, string>
	 */
	public const PRO_CRON_EVENTS = array(
		'projectsfile_reservation_reminders',
		'projectsfile_rollup_analytics',
		'projectsfile_license_heartbeat',
	);

	/**
	 * Run on plugin activation.
	 *
	 * @param bool $network_wide Whether this is a network activation.
	 * @return void
	 */
	public static function activate( bool $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);

			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install_site();
				restore_current_blog();
			}

			return;
		}

		self::install_site();
	}

	/**
	 * Install into the current site.
	 *
	 * @return void
	 */
	private static function install_site(): void {
		self::create_tables();
		self::register_roles();
		self::seed_defaults();
		self::schedule_cron();

		if ( false === get_option( self::ONBOARDING_OPTION, false ) && ! get_option( self::PLUGIN_VERSION_OPTION ) ) {
			add_option( self::ONBOARDING_OPTION, 1, '', false );
		}

		update_option( self::VERSION_OPTION, Schema::VERSION, false );
		update_option( self::PLUGIN_VERSION_OPTION, PROJECTSFILE_VERSION, false );

		// Rewrite rules for the menu, tracking and QR endpoints.
		set_transient( 'projectsfile_flush_rewrites', 1, MINUTE_IN_SECONDS );

		/**
		 * Fires after ProjectsFile Restaurant Ordering finishes installing or repairing itself.
		 *
		 * @since 1.0.0
		 */
		do_action( 'projectsfile_installed' );
	}

	/**
	 * Run on plugin deactivation.
	 *
	 * Nothing destructive: an accidental deactivation must never cost a
	 * restaurant its order history.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		$hooks = array_merge( array_keys( self::CRON_EVENTS ), array( 'projectsfile_loyalty_expire', 'projectsfile_webhook_deliver' ) );

		foreach ( $hooks as $hook ) {
			// Clears every instance, including events scheduled with arguments.
			wp_unschedule_hook( $hook );
		}

		flush_rewrite_rules();

		/**
		 * Fires when ProjectsFile Restaurant Ordering is deactivated.
		 *
		 * @since 1.0.0
		 */
		do_action( 'projectsfile_deactivated' );
	}

	/**
	 * Apply pending schema upgrades on a normal request.
	 *
	 * Plugin updates do not fire the activation hook, so the version is
	 * compared on every load and the (cheap) comparison short-circuits.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		$installed = (string) get_option( self::VERSION_OPTION, '0' );

		/*
		 * Capabilities can change without the database changing. A release that
		 * puts a screen behind a different capability has to repair the roles
		 * before anything registers against them, or the people that release was
		 * written for are locked out of it. This runs on `init` at priority 1,
		 * ahead of the post types at 5, so the grant lands in the same request.
		 */
		$plugin_version = (string) get_option( self::PLUGIN_VERSION_OPTION, '0' );

		if ( PROJECTSFILE_VERSION !== $plugin_version ) {
			self::register_roles();
			update_option( self::PLUGIN_VERSION_OPTION, PROJECTSFILE_VERSION, false );
		}

		if ( version_compare( $installed, Schema::VERSION, '>=' ) ) {
			self::maybe_flush_rewrites();

			return;
		}

		// Guard against two concurrent requests both running dbDelta.
		if ( ! self::acquire_lock() ) {
			return;
		}

		try {
			self::create_tables();
			self::register_roles();
			self::schedule_cron();

			Migrator::run( $installed, Schema::VERSION );

			update_option( self::VERSION_OPTION, Schema::VERSION, false );
			update_option( self::PLUGIN_VERSION_OPTION, PROJECTSFILE_VERSION, false );

			/**
			 * Fires after a schema upgrade completes.
			 *
			 * @since 1.0.0
			 *
			 * @param string $from Previously installed schema version.
			 * @param string $to   New schema version.
			 */
			do_action( 'projectsfile_upgraded', $installed, Schema::VERSION );
		} finally {
			self::release_lock();
		}

		self::maybe_flush_rewrites();
	}

	/**
	 * Create or update every table.
	 *
	 * @return void
	 */
	public static function create_tables(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// dbDelta reports missing-column notices on perfectly healthy installs.
		$suppress = $GLOBALS['wpdb']->suppress_errors( true );

		foreach ( Schema::definitions() as $definition ) {
			dbDelta( $definition );
		}

		$GLOBALS['wpdb']->suppress_errors( $suppress );
	}

	/**
	 * The capabilities ProjectsFile Restaurant Ordering defines, grouped by role.
	 *
	 * @return array<string, array{name: string, caps: array<int, string>}>
	 */
	public static function role_definitions(): array {
		return array(
			'projectsfile_manager' => array(
				'name' => __( 'Restaurant Manager', 'projectsfile-restaurant-ordering' ),
				'caps' => array(
					'read',
					'upload_files',
					'projectsfile_access_admin',
					'projectsfile_view_orders',
					'projectsfile_edit_orders',
					'projectsfile_delete_orders',
					'projectsfile_refund_orders',
					'projectsfile_manage_menu',
					'projectsfile_manage_availability',
					'projectsfile_manage_tables',
					'projectsfile_manage_reservations',
					'projectsfile_view_kitchen',
					'projectsfile_use_pos',
					'projectsfile_manage_drivers',
					'projectsfile_manage_customers',
					'projectsfile_manage_promotions',
					'projectsfile_manage_locations',
					'projectsfile_view_reports',
					'projectsfile_manage_settings',
				),
			),
			'projectsfile_kitchen' => array(
				'name' => __( 'Kitchen Staff', 'projectsfile-restaurant-ordering' ),
				'caps' => array(
					'read',
					'projectsfile_access_admin',
					'projectsfile_view_orders',
					'projectsfile_view_kitchen',
					'projectsfile_manage_availability',
				),
			),
			'projectsfile_waiter'  => array(
				'name' => __( 'Front of House', 'projectsfile-restaurant-ordering' ),
				'caps' => array(
					'read',
					'projectsfile_access_admin',
					'projectsfile_view_orders',
					'projectsfile_edit_orders',
					'projectsfile_manage_tables',
					'projectsfile_manage_reservations',
					'projectsfile_use_pos',
					'projectsfile_view_kitchen',
				),
			),
			'projectsfile_driver'  => array(
				'name' => __( 'Delivery Driver', 'projectsfile-restaurant-ordering' ),
				'caps' => array(
					'read',
					'projectsfile_access_admin',
					'projectsfile_view_own_deliveries',
					'projectsfile_update_deliveries',
				),
			),
		);
	}

	/**
	 * Capabilities the administrator removed from roles under Staff access.
	 *
	 * @return array<string, array<int, string>> Role key => capabilities.
	 */
	public static function role_denials(): array {
		$stored = get_option( 'projectsfile_role_denials', array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Remember capabilities removed under Staff access.
	 *
	 * @param array<string, array<int, string>> $denials Role key => capabilities.
	 * @return void
	 */
	public static function save_role_denials( array $denials ): void {
		update_option( 'projectsfile_role_denials', array_filter( $denials ), false );
	}

	/**
	 * Create the roles and grant every capability to administrators.
	 *
	 * @return void
	 */
	public static function register_roles(): void {
		foreach ( self::role_definitions() as $role_key => $definition ) {
			$capabilities = array_fill_keys( $definition['caps'], true );

			$existing = get_role( $role_key );

			if ( null === $existing ) {
				add_role( $role_key, $definition['name'], $capabilities );
				continue;
			}

			// Repair a role that lost caps to a partial upgrade, but never
			// re-add one the administrator removed under Staff access.
			$denied = self::role_denials()[ $role_key ] ?? array();

			foreach ( $capabilities as $cap => $granted ) {
				if ( ! $existing->has_cap( $cap ) && ! in_array( $cap, $denied, true ) ) {
					$existing->add_cap( $cap, $granted );
				}
			}
		}

		$all_caps = array();

		foreach ( self::role_definitions() as $definition ) {
			foreach ( $definition['caps'] as $cap ) {
				if ( str_starts_with( $cap, 'projectsfile_' ) ) {
					$all_caps[ $cap ] = true;
				}
			}
		}

		$all_caps['projectsfile_view_own_deliveries'] = true;
		$all_caps['projectsfile_update_deliveries']   = true;

		foreach ( array( 'administrator', 'shop_manager' ) as $role_key ) {
			$role = get_role( $role_key );

			if ( null === $role ) {
				continue;
			}

			foreach ( array_keys( $all_caps ) as $cap ) {
				$role->add_cap( $cap );
			}
		}
	}

	/**
	 * Remove ProjectsFile Restaurant Ordering roles and capabilities.
	 *
	 * Called from `uninstall.php`, never on deactivation.
	 *
	 * @return void
	 */
	public static function remove_roles(): void {
		foreach ( array_keys( self::role_definitions() ) as $role_key ) {
			remove_role( $role_key );
		}

		foreach ( array( 'administrator', 'shop_manager' ) as $role_key ) {
			$role = get_role( $role_key );

			if ( null === $role ) {
				continue;
			}

			foreach ( array_keys( $role->capabilities ) as $cap ) {
				if ( str_starts_with( (string) $cap, 'projectsfile_' ) ) {
					$role->remove_cap( (string) $cap );
				}
			}
		}
	}

	/**
	 * Schedule the recurring jobs.
	 *
	 * @return void
	 */
	public static function schedule_cron(): void {
		foreach ( self::CRON_EVENTS as $hook => $recurrence ) {
			// Nothing in the free build answers these, so they would only wake WP-Cron.
			if ( ! \ProjectsFile\Plugin::is_pro_edition() && in_array( $hook, self::PRO_CRON_EVENTS, true ) ) {
				wp_clear_scheduled_hook( $hook );

				continue;
			}

			if ( ! wp_next_scheduled( $hook ) ) {
				// Stagger starts so five jobs do not fire on the same request.
				wp_schedule_event( time() + wp_rand( 30, 300 ), $recurrence, $hook );
			}
		}
	}

	/**
	 * Register the custom cron intervals ProjectsFile Restaurant Ordering needs.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Existing schedules.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function cron_schedules( array $schedules ): array {
		$schedules['projectsfile_every_minute'] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (ProjectsFile Restaurant Ordering)', 'projectsfile-restaurant-ordering' ),
		);

		$schedules['projectsfile_quarter_hourly'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (ProjectsFile Restaurant Ordering)', 'projectsfile-restaurant-ordering' ),
		);

		return $schedules;
	}

	/**
	 * Seed the data a brand-new install needs to be usable.
	 *
	 * @return void
	 */
	private static function seed_defaults(): void {
		global $wpdb;

		$locations = Schema::table( 'locations' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$has_location = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $locations ) );

		if ( 0 === $has_location ) {
			self::seed_primary_location();
		}

		if ( false === get_option( 'projectsfile_settings', false ) ) {
			add_option( 'projectsfile_settings', self::default_settings(), '', true );
		}

	}

	/**
	 * Create the first location from the site's own details, plus sane hours.
	 *
	 * A restaurant that installs the plugin and immediately opens the menu
	 * should see a working store, not an empty-state wall.
	 *
	 * @return void
	 */
	private static function seed_primary_location(): void {
		global $wpdb;

		$now = Dates::now_utc()->format( Dates::MYSQL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			Schema::table( 'locations' ),
			array(
				'name'                  => get_bloginfo( 'name' ) ?: __( 'Main Location', 'projectsfile-restaurant-ordering' ),
				'slug'                  => 'main',
				'status'                => 'active',
				'is_primary'            => 1,
				'email'                 => (string) get_option( 'admin_email' ),
				'timezone'              => wp_timezone_string(),
				'services'              => (string) wp_json_encode( array( 'delivery', 'pickup', 'dine_in' ) ),
				'prep_minutes'          => 20,
				'delivery_prep_minutes' => 45,
				'accepts_preorders'     => 1,
				'sort_order'            => 0,
				'created_at'            => $now,
				'updated_at'            => $now,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s' )
		);

		$location_id = (int) $wpdb->insert_id;

		if ( $location_id < 1 ) {
			return;
		}

		// Open 11:00–22:00 every day: a starting point, not a recommendation.
		$hours = Schema::table( 'location_hours' );

		for ( $weekday = 0; $weekday < 7; $weekday++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$hours,
				array(
					'location_id'   => $location_id,
					'service_type'  => 'all',
					'weekday'       => $weekday,
					'open_minutes'  => 11 * 60,
					'close_minutes' => 22 * 60,
					'is_closed'     => 0,
				),
				array( '%d', '%s', '%d', '%d', '%d', '%d' )
			);
		}

		// One default time-slot rule per service so scheduling works out of the box.
		$slots = Schema::table( 'time_slots' );

		foreach ( array( 'delivery' => 45, 'pickup' => 20 ) as $service => $lead ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$slots,
				array(
					'location_id'      => $location_id,
					'service_type'     => $service,
					'label'            => '',
					'weekdays'         => '0,1,2,3,4,5,6',
					'start_minutes'    => 11 * 60,
					'end_minutes'      => 22 * 60,
					'interval_minutes' => 15,
					'lead_minutes'     => $lead,
					'max_days_ahead'   => 14,
					'enabled'          => 1,
				),
				array( '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d' )
			);
		}

		// A single table so QR ordering can be demonstrated immediately.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			Schema::table( 'tables' ),
			array(
				'location_id' => $location_id,
				'name'        => __( 'Table 1', 'projectsfile-restaurant-ordering' ),
				'code'        => 'T1',
				'seats'       => 4,
				'qr_token'    => Str::token( 16 ),
				'status'      => 'available',
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s' )
		);
	}

	/**
	 * The default settings tree.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function default_settings(): array {
		return array(
			'general'       => array(
				'currency'           => 'USD',
				'currency_position'  => 'left',
				'decimal_separator'  => '.',
				'thousand_separator' => ',',
				'timezone'           => 'site',
				'service_day_cutoff' => 240,
				'order_prefix'       => 'PF-',
				'order_number_style' => 'sequential',
			),
			'receipt'       => array(
				'header' => '',
				'footer' => 'Thank you!',
			),
			'services'      => array(
				'enabled'             => array( 'delivery', 'pickup' ),
				'default'             => 'delivery',
				'allow_scheduling'    => true,
				'allow_asap'          => true,
				'min_order_delivery'  => 0,
				'min_order_pickup'    => 0,
				'guest_checkout'      => true,
				'require_phone'       => true,
				'auto_accept_orders'  => false,
				'auto_print_on_paid'  => true,
			),
			'checkout'      => array(
				'terms_page_id'     => 0,
				'show_order_notes'  => true,
				'show_cutlery_optin'=> true,
				'tip_enabled'       => true,
				'tip_presets'       => array( 10, 15, 20 ),
				'tip_default_index' => 1,
			),
			'pages'         => array(
				'menu'         => 0,
				'checkout'     => 0,
				'tracking'     => 0,
				'rewards'      => 0,
				'offers'       => 0,
				'reservations' => 0,
				'locations'    => 0,
			),
			'tax'           => array(
				'enabled'            => false,
				'prices_include_tax' => true,
				'default_rate'       => 0,
				'delivery_taxable'   => true,
			),
			'notifications' => array(
				'admin_email'      => (string) get_option( 'admin_email' ),
				'from_name'        => (string) get_bloginfo( 'name' ),
				'from_email'       => (string) get_option( 'admin_email' ),
				'sound_alerts'     => true,
				'alert_tone'       => 'chime',
				'alert_volume'     => 60,
				'alert_repeat'     => 1,
				'browser_push'     => true,
				'customer_emails'  => array( 'confirmed', 'ready', 'out_for_delivery', 'completed', 'cancelled' ),
			),
			'appearance'    => array(
				'accent_color'   => '#E5484D',
				'layout'         => 'grid',
				'columns'        => 3,
				'show_images'    => true,
				'sticky_cart'    => true,
				'cart_style'     => 'drawer',
				'dark_mode'      => 'auto',
			),
			'advanced'      => array(
				'delete_data_on_uninstall' => false,
				'rest_api_enabled'         => true,
				'debug_mode'               => false,
			),
		);
	}

	/**
	 * Flush rewrite rules once, after a transient set at install time.
	 *
	 * @return void
	 */
	private static function maybe_flush_rewrites(): void {
		if ( ! get_transient( 'projectsfile_flush_rewrites' ) ) {
			return;
		}

		delete_transient( 'projectsfile_flush_rewrites' );
		flush_rewrite_rules( false );
	}

	/**
	 * Take a short-lived lock so only one process migrates.
	 *
	 * @return bool Whether the lock was acquired.
	 */
	private static function acquire_lock(): bool {
		if ( get_transient( 'projectsfile_upgrade_lock' ) ) {
			return false;
		}

		set_transient( 'projectsfile_upgrade_lock', 1, 5 * MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * Release the migration lock.
	 *
	 * @return void
	 */
	private static function release_lock(): void {
		delete_transient( 'projectsfile_upgrade_lock' );
	}

	/**
	 * Drop every ProjectsFile Restaurant Ordering table.
	 *
	 * Only ever called from `uninstall.php` when the site owner explicitly
	 * opted in to data removal.
	 *
	 * @return void
	 */
	public static function drop_tables(): void {
		global $wpdb;

		foreach ( Schema::all_tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removes ProjectsFile Restaurant Ordering's own tables, only when the owner chose to delete all data.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}
}
