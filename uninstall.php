<?php
/**
 * Uninstall handler.
 *
 * Runs only when ProjectsFile Restaurant Ordering is *deleted*, never on deactivation.
 *
 * Data is kept by default. A restaurant's order history is its books; a
 * mis-click on "Delete" must not destroy three years of trading records, and
 * plugins that wipe data on removal are how people lose them. Destructive
 * removal happens only when the site owner has explicitly ticked
 * "Delete everything on uninstall" in Settings → Advanced.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

// Bail unless WordPress is genuinely uninstalling this plugin.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove every trace of ProjectsFile Restaurant Ordering from one site.
 *
 * @return void
 */
function projectsfile_uninstall_site(): void {
	global $wpdb;

	$settings = get_option( 'projectsfile_settings', array() );

	$should_delete = is_array( $settings )
		&& ! empty( $settings['advanced']['delete_data_on_uninstall'] );

	/**
	 * Filter whether uninstall destroys ProjectsFile Restaurant Ordering's data.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $should_delete Whether to delete everything.
	 */
	$should_delete = (bool) apply_filters( 'projectsfile_delete_data_on_uninstall', $should_delete );

	// Scheduled jobs go regardless: leaving cron entries pointing at code
	// that no longer exists produces a warning on every cron run forever.
	foreach (
		array(
			'projectsfile_process_notification_queue',
			'projectsfile_reservation_reminders',
			'projectsfile_rollup_analytics',
			'projectsfile_daily_maintenance',
			'projectsfile_license_heartbeat',
			'projectsfile_abandon_stale_orders',
			'projectsfile_loyalty_expire',
			'projectsfile_webhook_deliver',
		) as $hook
	) {
		// Clears every instance, including events scheduled with arguments.
		wp_unschedule_hook( $hook );
	}

	if ( ! $should_delete ) {
		return;
	}

	// --- Tables -----------------------------------------------------------

	$tables = array(
		'orders',
		'order_items',
		'order_notes',
		'order_status_log',
		'payments',
		'customers',
		'addresses',
		'locations',
		'location_hours',
		'holidays',
		'time_slots',
		'delivery_zones',
		'tables',
		'reservations',
		'reservation_shifts',
		'drivers',
		'deliveries',
		'modifier_groups',
		'modifiers',
		'item_modifier_groups',
		'item_availability',
		'promotions',
		'promotion_usage',
		'loyalty_transactions',
		'notifications',
		'printers',
		'carts',
		'analytics_daily',
		'webhooks',
		'audit_log',
	);

	foreach ( $tables as $table ) {
		$name = $wpdb->prefix . 'projectsfile_' . $table;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removes ProjectsFile Restaurant Ordering's own tables, only when the owner chose to delete all data.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $name ) );
	}

	// --- Posts and terms --------------------------------------------------

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$post_ids = $wpdb->get_col(
		$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'projectsfile_item' )
	);

	foreach ( (array) $post_ids as $post_id ) {
		wp_delete_post( (int) $post_id, true );
	}

	foreach ( array( 'projectsfile_category', 'projectsfile_diet', 'projectsfile_allergen' ) as $taxonomy ) {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);

		if ( is_wp_error( $terms ) ) {
			continue;
		}

		foreach ( $terms as $term_id ) {
			wp_delete_term( (int) $term_id, $taxonomy );
		}
	}

	// --- Storefront pages -------------------------------------------------

	// Only the pages ProjectsFile Restaurant Ordering created, never one the owner pointed it at, and
	// to the bin rather than gone, where they can still be restored.
	$pages = get_posts(
		array(
			'post_type'      => 'page',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_key'       => '_projectsfile_page',
		)
	);

	foreach ( $pages as $page_id ) {
		wp_trash_post( (int) $page_id );
	}

	// --- Options, transients and user meta --------------------------------

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'projectsfile_' ) . '%',
			$wpdb->esc_like( '_transient_projectsfile_' ) . '%'
		)
	);

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
			$wpdb->esc_like( 'projectsfile_' ) . '%'
		)
	);

	// --- Roles and capabilities -------------------------------------------

	foreach ( array( 'projectsfile_manager', 'projectsfile_kitchen', 'projectsfile_waiter', 'projectsfile_driver' ) as $role ) {
		remove_role( $role );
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

	// --- Log files --------------------------------------------------------

	$uploads = wp_upload_dir( null, false );

	if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
		$directory = trailingslashit( $uploads['basedir'] ) . 'projectsfile-logs/';

		foreach ( (array) glob( $directory . '*' ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink
				wp_delete_file( $file );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( $directory );
	}
}

if ( is_multisite() ) {
	$projectsfile_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $projectsfile_sites as $projectsfile_site_id ) {
		switch_to_blog( (int) $projectsfile_site_id );
		projectsfile_uninstall_site();
		restore_current_blog();
	}
} else {
	projectsfile_uninstall_site();
}
