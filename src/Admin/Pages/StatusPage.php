<?php
/**
 * System status screen.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Pages;

use ProjectsFile\Admin\Layout;
use ProjectsFile\Database\Installer;
use ProjectsFile\Database\Schema;
use ProjectsFile\License\LicenseManager;
use ProjectsFile\Modules\ModuleRegistry;
use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Diagnostics.
 *
 * The page a support engineer asks for first. It exists so the answer to
 * "why is X not working" is a screenshot rather than a week of back and
 * forth: environment, table health, cron state and the recent log, together
 * on one screen and copyable in one click.
 */
final class StatusPage extends AbstractPage {

	/**
	 * Modules.
	 *
	 * @var ModuleRegistry
	 */
	private ModuleRegistry $modules;

	/**
	 * License.
	 *
	 * @var LicenseManager
	 */
	private LicenseManager $license;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param ModuleRegistry $modules Modules.
	 * @param LicenseManager $license License.
	 * @param Logger         $logger  Logger.
	 */
	public function __construct( ModuleRegistry $modules, LicenseManager $license, Logger $logger ) {
		$this->modules = $modules;
		$this->license = $license;
		$this->logger  = $logger;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'projectsfile-status';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function page_title(): string {
		return __( 'Status', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Everything support needs to diagnose a problem.', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function capability(): string {
		return 'projectsfile_manage_settings';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function render(): void {
		$this->render_environment();
		$this->render_capabilities();
		$this->render_tables();
		$this->render_cron();
		$this->render_log();
	}

	/**
	 * Which ProjectsFile Restaurant Ordering capabilities the current user actually holds.
	 *
	 * A missing capability does not raise anything. WordPress removes the
	 * screen from the menu and says nothing, so the symptom is a plugin with
	 * a feature that appears not to exist. This is the only place that state
	 * is visible, which is why it is worth a panel of its own.
	 *
	 * @return void
	 */
	private function render_capabilities(): void {
		$caps = array(
			'projectsfile_access_admin'        => __( 'Open ProjectsFile Restaurant Ordering at all', 'projectsfile-restaurant-ordering' ),
			'projectsfile_manage_menu'         => __( 'Menu Items and Categories', 'projectsfile-restaurant-ordering' ),
			'projectsfile_view_orders'         => __( 'Orders', 'projectsfile-restaurant-ordering' ),
			'projectsfile_view_kitchen'        => __( 'Kitchen', 'projectsfile-restaurant-ordering' ),
			'projectsfile_use_pos'             => __( 'Till', 'projectsfile-restaurant-ordering' ),
			'projectsfile_manage_tables'       => __( 'Tables and Floor', 'projectsfile-restaurant-ordering' ),
			'projectsfile_manage_availability' => __( 'Marking dishes sold out', 'projectsfile-restaurant-ordering' ),
			'projectsfile_manage_settings'     => __( 'Settings', 'projectsfile-restaurant-ordering' ),
			'projectsfile_view_reports'        => __( 'Reports', 'projectsfile-restaurant-ordering' ),
		);

		$missing = array();
		$rows    = array();

		foreach ( $caps as $cap => $label ) {
			$has = current_user_can( $cap );

			if ( ! $has ) {
				$missing[] = $cap;
			}

			$rows[ $label ] = $has
				? __( 'Yes', 'projectsfile-restaurant-ordering' )
				: __( 'No — this screen is hidden from you', 'projectsfile-restaurant-ordering' );
		}

		Layout::card_open(
			__( 'Your permissions', 'projectsfile-restaurant-ordering' ),
			__( 'What your account may reach. A screen missing from the Restaurant menu is almost always a capability, not a bug.', 'projectsfile-restaurant-ordering' )
		);

		/*
		 * The advice depends on who is looking. An administrator is granted
		 * every ProjectsFile Restaurant Ordering capability whatever the stored roles say, so a "No"
		 * in front of one is a fault that no role repair can touch — telling
		 * them to re-save Settings would send them round in a circle. For
		 * anyone else it is their role, and a role editor is the answer.
		 */
		if ( ! empty( $missing ) ) {
			$admin = current_user_can( 'manage_options' );

			$message = $admin
				? sprintf(
					/* translators: %s: comma-separated capability names. */
					__( 'Blocked: %s. You are an administrator, so this is not a missing role grant, and re-saving settings will not change it. Something is intercepting the check. Please send this screen to ProjectsFile Restaurant Ordering support.', 'projectsfile-restaurant-ordering' ),
					implode( ', ', $missing )
				)
				: sprintf(
					/* translators: %s: comma-separated capability names. */
					__( 'Missing: %s. Your role does not include these. An administrator can grant them with a role editor, or re-save any Settings tab to restore the default ProjectsFile Restaurant Ordering roles.', 'projectsfile-restaurant-ordering' ),
					implode( ', ', $missing )
				);

			Layout::notice( esc_html( $message ), $admin ? 'danger' : 'warning' );
		}

		$this->kv( $rows );

		Layout::card_close();
	}

	/**
	 * Environment facts.
	 *
	 * @return void
	 */
	private function render_environment(): void {
		global $wpdb;

		Layout::card_open( __( 'Environment', 'projectsfile-restaurant-ordering' ) );

		$this->kv(
			array(
				__( 'ProjectsFile Restaurant Ordering version', 'projectsfile-restaurant-ordering' ) => PROJECTSFILE_VERSION,
				__( 'Schema version', 'projectsfile-restaurant-ordering' )   => (string) get_option( Installer::VERSION_OPTION, '—' ),
				__( 'Plan', 'projectsfile-restaurant-ordering' )             => \ProjectsFile\Plugin::plan_label(),
				__( 'License state', 'projectsfile-restaurant-ordering' )    => \ProjectsFile\Plugin::is_pro_edition()
					? $this->license->status()->label()
					: __( 'Not used by the free edition', 'projectsfile-restaurant-ordering' ),
				__( 'WordPress', 'projectsfile-restaurant-ordering' )        => get_bloginfo( 'version' ),
				__( 'PHP', 'projectsfile-restaurant-ordering' )              => PHP_VERSION,
				__( 'MySQL', 'projectsfile-restaurant-ordering' )            => (string) $wpdb->db_version(),
				__( 'Memory limit', 'projectsfile-restaurant-ordering' )     => (string) ini_get( 'memory_limit' ),
				__( 'Max execution', 'projectsfile-restaurant-ordering' )    => (string) ini_get( 'max_execution_time' ) . 's',
				__( 'Timezone', 'projectsfile-restaurant-ordering' )         => Dates::timezone()->getName(),
				__( 'Environment', 'projectsfile-restaurant-ordering' )      => wp_get_environment_type(),
				__( 'Sodium available', 'projectsfile-restaurant-ordering' ) => function_exists( 'sodium_crypto_sign_verify_detached' )
					? __( 'Yes', 'projectsfile-restaurant-ordering' )
					: __( 'No — signed license responses cannot be verified', 'projectsfile-restaurant-ordering' ),
				__( 'Active features', 'projectsfile-restaurant-ordering' )  => implode( ', ', $this->modules->booted() ) ?: '—',
			)
		);

		Layout::card_close();
	}

	/**
	 * Table health.
	 *
	 * @return void
	 */
	private function render_tables(): void {
		global $wpdb;

		Layout::card_open( __( 'Database tables', 'projectsfile-restaurant-ordering' ) );

		$missing = array();

		echo '<div class="projectsfile-table-wrap"><table class="projectsfile-table"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Table', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'Status', 'projectsfile-restaurant-ordering' ) );
		printf( '<th class="projectsfile-table__numeric">%s</th>', esc_html__( 'Rows', 'projectsfile-restaurant-ordering' ) );
		echo '</tr></thead><tbody>';

		foreach ( Schema::all_tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;

			$rows = '—';

			if ( $exists ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rows = number_format_i18n( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $table ) ) );
			} else {
				$missing[] = $table;
			}

			echo '<tr>';
			printf( '<td class="projectsfile-mono">%s</td>', esc_html( $table ) );
			echo '<td>';
			Layout::pill(
				$exists ? __( 'OK', 'projectsfile-restaurant-ordering' ) : __( 'Missing', 'projectsfile-restaurant-ordering' ),
				$exists ? 'success' : 'danger'
			);
			echo '</td>';
			printf( '<td class="projectsfile-table__numeric">%s</td>', esc_html( $rows ) );
			echo '</tr>';
		}

		echo '</tbody></table></div>';

		if ( ! empty( $missing ) ) {
			Layout::notice(
				esc_html__( 'Some tables are missing. Deactivating and reactivating ProjectsFile Restaurant Ordering recreates them without touching existing data.', 'projectsfile-restaurant-ordering' ),
				'danger'
			);
		}

		Layout::card_close();
	}

	/**
	 * Scheduled job health.
	 *
	 * @return void
	 */
	private function render_cron(): void {
		Layout::card_open(
			__( 'Scheduled jobs', 'projectsfile-restaurant-ordering' ),
			__( 'Notifications, reminders and nightly reporting all depend on these.', 'projectsfile-restaurant-ordering' )
		);

		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			Layout::notice(
				esc_html__( 'WP-Cron is disabled in wp-config.php. That is fine if a real system cron calls wp-cron.php — if not, notifications and reminders will never send.', 'projectsfile-restaurant-ordering' ),
				'warning'
			);
		}

		$hooks = array(
			'projectsfile_process_notification_queue' => __( 'Send queued notifications', 'projectsfile-restaurant-ordering' ),
			'projectsfile_reservation_reminders'      => __( 'Reservation reminders', 'projectsfile-restaurant-ordering' ),
			'projectsfile_rollup_analytics'           => __( 'Roll up reporting data', 'projectsfile-restaurant-ordering' ),
			'projectsfile_daily_maintenance'          => __( 'Housekeeping', 'projectsfile-restaurant-ordering' ),
			'projectsfile_license_heartbeat'          => __( 'License re-check', 'projectsfile-restaurant-ordering' ),
		);

		echo '<div class="projectsfile-table-wrap"><table class="projectsfile-table"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Job', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'Next run', 'projectsfile-restaurant-ordering' ) );
		echo '</tr></thead><tbody>';

		// The free build never schedules these, so "Not scheduled" would read as a fault.
		if ( ! \ProjectsFile\Plugin::is_pro_edition() ) {
			$hooks = array_diff_key( $hooks, array_flip( Installer::PRO_CRON_EVENTS ) );
		}

		foreach ( $hooks as $hook => $label ) {
			$next = wp_next_scheduled( $hook );

			echo '<tr>';
			printf( '<td>%s</td><td>', esc_html( $label ) );

			if ( false === $next ) {
				Layout::pill( __( 'Not scheduled', 'projectsfile-restaurant-ordering' ), 'danger' );
			} else {
				echo esc_html( Dates::human_diff( (int) $next ) );
			}

			echo '</td></tr>';
		}

		echo '</tbody></table></div>';

		Layout::card_close();
	}

	/**
	 * The most recent log file.
	 *
	 * @return void
	 */
	private function render_log(): void {
		$files = $this->logger->files();

		Layout::card_open(
			__( 'Recent log', 'projectsfile-restaurant-ordering' ),
			__( 'Sensitive values are redacted before they are written.', 'projectsfile-restaurant-ordering' )
		);

		if ( empty( $files ) ) {
			Layout::empty_state(
				__( 'Nothing logged', 'projectsfile-restaurant-ordering' ),
				__( 'A quiet log is a healthy log.', 'projectsfile-restaurant-ordering' )
			);

			Layout::card_close();

			return;
		}

		$newest = $files[0];

		// Only the tail: a busy service can write a very long file.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads ProjectsFile Restaurant Ordering's own local log file.
		$contents = (string) @file_get_contents( $newest['path'] );
		$lines    = array_slice( array_filter( explode( "\n", $contents ) ), -80 );

		printf(
			'<p class="projectsfile-subtle">%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: file name, 2: file size. */
					__( '%1$s — %2$s', 'projectsfile-restaurant-ordering' ),
					$newest['name'],
					size_format( $newest['size'] )
				)
			)
		);

		printf( '<pre class="projectsfile-code">%s</pre>', esc_html( implode( "\n", $lines ) ) );

		Layout::card_close();
	}

	/**
	 * Render a definition list.
	 *
	 * @param array<string, string> $pairs Label => value.
	 * @return void
	 */
	private function kv( array $pairs ): void {
		echo '<dl class="projectsfile-kv">';

		foreach ( $pairs as $label => $value ) {
			printf(
				'<dt>%1$s</dt><dd>%2$s</dd>',
				esc_html( (string) $label ),
				esc_html( (string) $value )
			);
		}

		echo '</dl>';
	}
}
