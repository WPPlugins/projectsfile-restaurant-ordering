<?php
/**
 * Admin notices.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin;

use ProjectsFile\Database\Installer;
use ProjectsFile\License\LicenseManager;

defined( 'ABSPATH' ) || exit;

/**
 * The few things worth interrupting an administrator about.
 *
 * Nothing here nags. A notice appears when acting on it prevents a real
 * problem — a licence about to lapse mid-service, a schema that failed to
 * install — and each one is dismissible for a sensible period. Plugins that
 * shout on every page load get muted, and then the one notice that mattered
 * gets muted with them.
 */
final class Notices {

	/**
	 * User meta key holding dismissals.
	 */
	private const DISMISSED_META = 'projectsfile_dismissed_notices';

	/**
	 * License.
	 *
	 * @var LicenseManager
	 */
	private LicenseManager $license;

	/**
	 * Constructor.
	 *
	 * @param LicenseManager $license License.
	 */
	public function __construct( LicenseManager $license ) {
		$this->license = $license;
	}

	/**
	 * Wire hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_init', array( $this, 'handle_dismissals' ) );
	}

	/**
	 * Process a dismissal or onboarding hide.
	 *
	 * @return void
	 */
	public function handle_dismissals(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['projectsfile_dismiss'] ) ) {
			check_admin_referer( 'projectsfile_dismiss_notice' );

			$key = sanitize_key( wp_unslash( (string) $_GET['projectsfile_dismiss'] ) );

			$this->dismiss( $key );

			wp_safe_redirect( remove_query_arg( array( 'projectsfile_dismiss', '_wpnonce' ) ) );
			exit;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['projectsfile_dismiss_onboarding'] ) ) {
			check_admin_referer( 'projectsfile_dismiss_onboarding' );

			delete_option( Installer::ONBOARDING_OPTION );

			wp_safe_redirect( remove_query_arg( array( 'projectsfile_dismiss_onboarding', '_wpnonce' ) ) );
			exit;
		}
	}

	/**
	 * Render whichever notices apply.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'projectsfile_manage_settings' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->license_notice();
		$this->schema_notice();
	}

	/**
	 * Warn about a lapsing or lapsed license.
	 *
	 * @return void
	 */
	private function license_notice(): void {
		if ( ! $this->license->has_key() ) {
			return;
		}

		$status = $this->license->status();

		if ( $status->has_expired() && ! $this->is_dismissed( 'license_expired' ) ) {
			$this->notice(
				'error',
				'license_expired',
				sprintf(
					/* translators: %s: link to the license screen. */
					__( 'Your ProjectsFile Restaurant Ordering license has expired, so Pro features are paused. Nothing has been deleted — %s once you renew.', 'projectsfile-restaurant-ordering' ),
					sprintf(
						'<a href="%1$s">%2$s</a>',
						esc_url( \ProjectsFile\Plugin::license_url() ),
						esc_html__( 're-check your license', 'projectsfile-restaurant-ordering' )
					)
				)
			);

			return;
		}

		if ( $status->expires_soon( 14 ) && ! $this->is_dismissed( 'license_expiring' ) ) {
			$days = (int) $status->days_remaining();

			$this->notice(
				'warning',
				'license_expiring',
				sprintf(
					/* translators: 1: number of days, 2: link to the license screen. */
					_n(
						'Your ProjectsFile Restaurant Ordering license expires in %1$d day. %2$s to keep Pro features running.',
						'Your ProjectsFile Restaurant Ordering license expires in %1$d days. %2$s to keep Pro features running.',
						max( 0, $days ),
						'projectsfile-restaurant-ordering'
					),
					max( 0, $days ),
					sprintf(
						'<a href="%1$s">%2$s</a>',
						esc_url( Layout::upgrade_url() ),
						esc_html__( 'Renew now', 'projectsfile-restaurant-ordering' )
					)
				)
			);
		}
	}

	/**
	 * Warn when the schema did not install.
	 *
	 * @return void
	 */
	private function schema_notice(): void {
		global $wpdb;

		// SHOW TABLES is slow on shared hosts and this runs on every admin
		// screen, so a positive answer is remembered for a day.
		if ( get_transient( 'projectsfile_schema_ok' ) ) {
			return;
		}

		$table = \ProjectsFile\Database\Schema::table( 'orders' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;

		if ( $exists ) {
			set_transient( 'projectsfile_schema_ok', 1, DAY_IN_SECONDS );

			return;
		}

		$this->notice(
			'error',
			'schema_missing',
			sprintf(
				/* translators: %s: link to the status screen. */
				__( 'ProjectsFile Restaurant Ordering could not create its database tables, so orders cannot be saved. %s for details.', 'projectsfile-restaurant-ordering' ),
				sprintf(
					'<a href="%1$s">%2$s</a>',
					esc_url( admin_url( 'admin.php?page=projectsfile-status' ) ),
					esc_html__( 'Open the status page', 'projectsfile-restaurant-ordering' )
				)
			),
			false
		);
	}

	/**
	 * Print one notice.
	 *
	 * @param string $tone        `error`, `warning`, `success` or `info`.
	 * @param string $key         Dismissal key.
	 * @param string $message     Body; limited HTML allowed.
	 * @param bool   $dismissible Whether to offer a dismiss link.
	 * @return void
	 */
	private function notice( string $tone, string $key, string $message, bool $dismissible = true ): void {
		printf(
			'<div class="notice notice-%1$s"><p><strong>ProjectsFile Restaurant Ordering:</strong> %2$s%3$s</p></div>',
			esc_attr( $tone ),
			wp_kses(
				$message,
				array(
					'a'      => array( 'href' => array() ),
					'strong' => array(),
					'em'     => array(),
				)
			),
			$dismissible
				? sprintf(
					' <a href="%1$s" style="text-decoration:none">%2$s</a>',
					esc_url(
						wp_nonce_url(
							add_query_arg( 'projectsfile_dismiss', $key ),
							'projectsfile_dismiss_notice'
						)
					),
					esc_html__( 'Dismiss', 'projectsfile-restaurant-ordering' )
				)
				: ''
		);
	}

	/**
	 * Whether the current user dismissed a notice recently.
	 *
	 * Dismissals lapse so a genuinely important warning resurfaces rather
	 * than being silenced forever by one impatient click.
	 *
	 * @param string $key Dismissal key.
	 * @return bool
	 */
	private function is_dismissed( string $key ): bool {
		$dismissed = get_user_meta( get_current_user_id(), self::DISMISSED_META, true );

		if ( ! is_array( $dismissed ) || ! isset( $dismissed[ $key ] ) ) {
			return false;
		}

		return ( time() - (int) $dismissed[ $key ] ) < ( 7 * DAY_IN_SECONDS );
	}

	/**
	 * Record a dismissal.
	 *
	 * @param string $key Dismissal key.
	 * @return void
	 */
	private function dismiss( string $key ): void {
		$dismissed = get_user_meta( get_current_user_id(), self::DISMISSED_META, true );
		$dismissed = is_array( $dismissed ) ? $dismissed : array();

		$dismissed[ $key ] = time();

		update_user_meta( get_current_user_id(), self::DISMISSED_META, $dismissed );
	}
}
