<?php
/**
 * License orchestration.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\License;

use ProjectsFile\License\Drivers\DlmDriver;
use ProjectsFile\License\Drivers\EddDriver;
use ProjectsFile\License\Drivers\LmfwcDriver;
use ProjectsFile\License\Drivers\MockDriver;
use ProjectsFile\License\Drivers\NativeDriver;
use ProjectsFile\License\Drivers\SlmDriver;
use ProjectsFile\License\Drivers\SlmServerDriver;
use ProjectsFile\License\Drivers\WooSlDriver;
use ProjectsFile\Plugin;
use ProjectsFile\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the license key, the cached entitlement, and the decision to unlock.
 *
 * The design goals, in priority order:
 *
 * 1. **A paying restaurant never loses features to someone else's outage.**
 *    An unreachable server keeps the last known-good entitlement alive for a
 *    grace window. Losing the kitchen display mid-service because a store
 *    site went down would be indefensible.
 * 2. **A definite rejection is honoured immediately.** "Expired" and
 *    "revoked" are answers, not failures, and they downgrade at once.
 * 3. **The cache is not a back door.** Entitlement state is stored with an
 *    HMAC keyed on the site's own salts, so flipping `tier` to `pro` with a
 *    database edit invalidates the record rather than unlocking the plugin.
 * 4. **The key survives a lapse.** Expiry downgrades entitlement but keeps
 *    the key, so renewing is one click rather than a support ticket.
 */
final class LicenseManager {

	/**
	 * Option holding the license key.
	 */
	public const KEY_OPTION = 'projectsfile_license_key';

	/**
	 * Option holding the signed entitlement snapshot.
	 */
	public const STATE_OPTION = 'projectsfile_license_state';

	/**
	 * Option holding the selected driver id.
	 */
	public const DRIVER_OPTION = 'projectsfile_license_driver';

	/**
	 * Days a site keeps Pro features while the server is unreachable.
	 */
	private const GRACE_DAYS = 14;

	/**
	 * Minimum seconds between automatic revalidations.
	 */
	private const CHECK_INTERVAL = 12 * HOUR_IN_SECONDS;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Memoised status for this request.
	 *
	 * @var LicenseStatus|null
	 */
	private ?LicenseStatus $status = null;

	/**
	 * Registered drivers, keyed by id.
	 *
	 * @var array<string, DriverInterface>|null
	 */
	private ?array $drivers = null;

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( Logger $logger ) {
		$this->logger = $logger;
	}

	/**
	 * Wire hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'projectsfile_license_heartbeat', array( $this, 'heartbeat' ) );

		// A lapsed license must stop unlocking Pro even if cron never runs.
		add_action( 'admin_init', array( $this, 'maybe_refresh' ) );
	}

	/**
	 * Every available driver, keyed by id.
	 *
	 * @return array<string, DriverInterface>
	 */
	public function drivers(): array {
		if ( null !== $this->drivers ) {
			return $this->drivers;
		}

		$classes = array(
			SlmServerDriver::class,
			NativeDriver::class,
			LmfwcDriver::class,
			DlmDriver::class,
			SlmDriver::class,
			WooSlDriver::class,
			EddDriver::class,
		);

		if ( class_exists( MockDriver::class ) && MockDriver::is_available() ) {
			$classes[] = MockDriver::class;
		}

		$drivers = array();

		// The free build carries no drivers, and must not fatal if asked for them.
		foreach ( $classes as $class_name ) {
			if ( class_exists( $class_name ) ) {
				$drivers[] = new $class_name();
			}
		}

		$keyed = array();

		foreach ( $drivers as $driver ) {
			$keyed[ $driver->id() ] = $driver;
		}

		/**
		 * Filter the registered license drivers.
		 *
		 * Add a driver here to support a licensing backend ProjectsFile Restaurant Ordering does not
		 * ship with. Implementations must satisfy `DriverInterface`.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, DriverInterface> $keyed Drivers keyed by id.
		 */
		$filtered = (array) apply_filters( 'projectsfile_license_drivers', $keyed );

		$this->drivers = array_filter(
			$filtered,
			static fn( $driver ): bool => $driver instanceof DriverInterface
		);

		return $this->drivers;
	}

	/**
	 * The active driver.
	 *
	 * @return DriverInterface
	 */
	public function driver(): DriverInterface {
		$drivers = $this->drivers();
		$id      = (string) get_option( self::DRIVER_OPTION, self::default_driver() );

		if ( isset( $drivers[ $id ] ) ) {
			return $drivers[ $id ];
		}

		// Configured driver vanished (e.g. mock disabled in production).
		$fallback = $drivers[ self::default_driver() ] ?? $drivers['native'] ?? reset( $drivers );

		// Only the free build has none; say so rather than fail on the return type.
		if ( ! $fallback instanceof DriverInterface ) {
			throw new \LogicException( 'No licence driver is available in this build of ProjectsFile Restaurant Ordering.' );
		}

		return $fallback;
	}

	/**
	 * The driver used when nothing has been chosen yet.
	 *
	 * @return string
	 */
	public static function default_driver(): string {
		/**
		 * Filter the license driver a fresh install starts on.
		 *
		 * @since 1.0.0
		 *
		 * @param string $id Driver id.
		 */
		return (string) apply_filters( 'projectsfile_default_license_driver', 'slm_server' );
	}

	/**
	 * The stored license key.
	 *
	 * @return string
	 */
	public function key(): string {
		/*
		 * The free WordPress.org build has no licensing. A site that ran Pro
		 * and switched to it still holds the old key and its cached Pro
		 * entitlement, and honouring them unlocked Pro screens whose code the
		 * free build does not carry: a "Pro" badge, and a Kitchen board that
		 * never loaded. The key is left in the database, so going back to
		 * Pro restores the licence without re-entering it.
		 */
		if ( ! Plugin::is_pro_edition() ) {
			return '';
		}

		$key = get_option( self::KEY_OPTION, '' );

		return is_string( $key ) ? trim( $key ) : '';
	}

	/**
	 * Whether a key has been entered.
	 *
	 * @return bool
	 */
	public function has_key(): bool {
		return '' !== $this->key();
	}

	/**
	 * The key with its middle masked, for display.
	 *
	 * @return string
	 */
	public function masked_key(): string {
		$key = $this->key();

		if ( '' === $key ) {
			return '';
		}

		if ( strlen( $key ) <= 12 ) {
			return str_repeat( '•', max( 0, strlen( $key ) - 4 ) ) . substr( $key, -4 );
		}

		return substr( $key, 0, 8 ) . str_repeat( '•', 12 ) . substr( $key, -4 );
	}

	/**
	 * The current entitlement.
	 *
	 * @return LicenseStatus
	 */
	public function status(): LicenseStatus {
		if ( null !== $this->status ) {
			return $this->status;
		}

		if ( ! $this->has_key() ) {
			$this->status = LicenseStatus::inactive();

			return $this->status;
		}

		$cached = $this->read_state();

		if ( null === $cached ) {
			// No trustworthy record: assume core until a check succeeds.
			$this->status = LicenseStatus::inactive();

			return $this->status;
		}

		$this->status = $this->apply_grace( $cached );

		return $this->status;
	}

	/**
	 * Whether Pro features are unlocked.
	 *
	 * @return bool
	 */
	public function is_pro(): bool {
		// Pro modules are not in the free build, so nothing may unlock them.
		if ( ! Plugin::is_pro_edition() ) {
			return false;
		}

		/**
		 * Short-circuit the Pro entitlement check.
		 *
		 * Intended for automated tests and staging. Returning true here on a
		 * live site is a license bypass; ProjectsFile Restaurant Ordering does not support it.
		 *
		 * @since 1.0.0
		 *
		 * @param bool|null     $override Null to defer to the license.
		 * @param LicenseStatus $status   The resolved status.
		 */
		$override = apply_filters( 'projectsfile_pre_is_pro', null, $this->status() );

		if ( is_bool( $override ) ) {
			return $override;
		}

		return LicenseStatus::TIER_PRO === $this->status()->tier();
	}

	/**
	 * Activate a key against the configured driver.
	 *
	 * @param string $key The license key as entered.
	 * @return LicenseStatus
	 */
	public function activate( string $key ): LicenseStatus {
		$key = trim( $key );

		if ( '' === $key ) {
			return LicenseStatus::failure(
				LicenseStatus::STATE_INVALID,
				__( 'Enter a license key.', 'projectsfile-restaurant-ordering' )
			);
		}

		$driver = $this->driver();

		if ( ! $driver->is_configured() ) {
			return LicenseStatus::failure(
				LicenseStatus::STATE_INVALID,
				__( 'Finish configuring the license server connection before activating.', 'projectsfile-restaurant-ordering' )
			);
		}

		$status = $driver->activate( $key, $this->domain() );

		$this->logger->info(
			'License activation attempted.',
			array(
				'driver' => $driver->id(),
				'state'  => $status->state(),
			)
		);

		if ( $status->is_valid() && LicenseStatus::STATE_UNREACHABLE !== $status->state() ) {
			update_option( self::KEY_OPTION, $key, false );
			$this->write_state( $status );

			/**
			 * Fires when a license is successfully activated.
			 *
			 * @since 1.0.0
			 *
			 * @param LicenseStatus $status The resolved status.
			 */
			do_action( 'projectsfile_license_activated', $status );
		}

		$this->status = $status;

		return $status;
	}

	/**
	 * Release this site's activation and drop to the free tier.
	 *
	 * @return LicenseStatus
	 */
	public function deactivate(): LicenseStatus {
		$key = $this->key();

		if ( '' === $key ) {
			return LicenseStatus::inactive();
		}

		$status = $this->driver()->deactivate( $key, $this->domain() );

		/*
		 * A vendor can require support to free a seat. That refusal is about
		 * the seat, not the licence — which is still valid and still paid for.
		 * Clearing the key here would drop this site to Core while the seat
		 * stayed claimed on the server: the worst of both outcomes, and not
		 * something the customer could undo themselves.
		 */
		if ( $status->get( 'deactivation_refused' ) ) {
			// The stored key and state are left untouched, so `is_pro()` and
			// `status()` still report Pro. Only the refusal is returned, for
			// the caller to show.
			return $status;
		}

		/*
		 * Any other failure still clears locally. A site being decommissioned
		 * or migrated must be able to let go even when the server is
		 * unreachable; leaving the key behind would strand it instead.
		 */
		delete_option( self::KEY_OPTION );
		delete_option( self::STATE_OPTION );

		$this->status = LicenseStatus::inactive();

		/**
		 * Fires when a license is deactivated on this site.
		 *
		 * @since 1.0.0
		 *
		 * @param LicenseStatus $status The driver's response.
		 */
		do_action( 'projectsfile_license_deactivated', $status );

		return $this->status;
	}

	/**
	 * Re-check the license now.
	 *
	 * @return LicenseStatus
	 */
	public function refresh(): LicenseStatus {
		$key = $this->key();

		if ( '' === $key ) {
			$this->status = LicenseStatus::inactive();

			return $this->status;
		}

		$status = $this->driver()->check( $key, $this->domain() );

		update_option( 'projectsfile_license_last_check', time(), false );

		if ( LicenseStatus::STATE_UNREACHABLE === $status->state() ) {
			$this->logger->warning(
				'License server unreachable; entitlements held under grace period.',
				array( 'message' => $status->message() )
			);

			// Keep the cached record so the grace window can run its course.
			$this->status = $this->apply_grace( $this->read_state() ?? $status );

			return $this->status;
		}

		$this->write_state( $status );

		$this->status = $status;

		/**
		 * Fires after a license revalidation completes.
		 *
		 * @since 1.0.0
		 *
		 * @param LicenseStatus $status The refreshed status.
		 */
		do_action( 'projectsfile_license_refreshed', $status );

		return $status;
	}

	/**
	 * Cron entry point.
	 *
	 * @return void
	 */
	public function heartbeat(): void {
		if ( ! $this->has_key() ) {
			return;
		}

		$this->refresh();
	}

	/**
	 * Revalidate on an admin page load if the last check is stale.
	 *
	 * Cron is unreliable on low-traffic sites and disabled outright on some
	 * hosts, so an expiry must not depend on it alone.
	 *
	 * @return void
	 */
	public function maybe_refresh(): void {
		if ( ! $this->has_key() || wp_doing_ajax() ) {
			return;
		}

		$last = (int) get_option( 'projectsfile_license_last_check', 0 );

		if ( ( time() - $last ) < self::CHECK_INTERVAL ) {
			return;
		}

		// Claim the slot before the request, so a slow server cannot stack up checks.
		update_option( 'projectsfile_license_last_check', time(), false );

		$this->refresh();
	}

	/**
	 * Test the connection without changing any stored state.
	 *
	 * Powers the "Test connection" panel: an administrator can point ProjectsFile Restaurant Ordering
	 * at a brand-new license server and see the exact request and response,
	 * rather than guessing at a red error box.
	 *
	 * @param string|null $key Key to test. Defaults to the stored key.
	 * @return array{status: LicenseStatus, exchange: array{request: array<string, mixed>, response: array<string, mixed>}, driver: string, configured: bool}
	 */
	public function test_connection( ?string $key = null ): array {
		$driver = $this->driver();
		$key    = null !== $key && '' !== trim( $key ) ? trim( $key ) : $this->key();

		if ( '' === $key ) {
			return array(
				'status'     => LicenseStatus::failure(
					LicenseStatus::STATE_INVALID,
					__( 'Enter a license key to test.', 'projectsfile-restaurant-ordering' )
				),
				'exchange'   => $driver->last_exchange(),
				'driver'     => $driver->id(),
				'configured' => $driver->is_configured(),
			);
		}

		$status = $driver->check( $key, $this->domain() );

		return array(
			'status'     => $status,
			'exchange'   => $driver->last_exchange(),
			'driver'     => $driver->id(),
			'configured' => $driver->is_configured(),
		);
	}

	/**
	 * The domain registered against the license.
	 *
	 * Normalised so `https://www.example.com/shop` and `example.com` count as
	 * one site rather than burning two activations.
	 *
	 * @return string
	 */
	public function domain(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		if ( ! is_string( $host ) || '' === $host ) {
			return 'localhost';
		}

		$host = strtolower( $host );

		/**
		 * Filter the domain sent to the license server.
		 *
		 * @since 1.0.0
		 *
		 * @param string $host The normalised host.
		 */
		return (string) apply_filters( 'projectsfile_license_domain', preg_replace( '/^www\./', '', $host ) ?? $host );
	}

	/**
	 * Seconds until the grace window closes, or null when not in one.
	 *
	 * @return int|null
	 */
	public function grace_remaining(): ?int {
		$state = $this->read_state();

		if ( null === $state || ! $this->server_is_unreachable() ) {
			return null;
		}

		$since = (int) get_option( 'projectsfile_license_unreachable_since', 0 );

		if ( 0 === $since ) {
			return null;
		}

		$remaining = ( $since + ( self::GRACE_DAYS * DAY_IN_SECONDS ) ) - time();

		return max( 0, $remaining );
	}

	/**
	 * Keep a cached entitlement alive while the server is unreachable.
	 *
	 * @param LicenseStatus $cached The cached status.
	 * @return LicenseStatus
	 */
	private function apply_grace( LicenseStatus $cached ): LicenseStatus {
		if ( ! $this->server_is_unreachable() ) {
			// delete_option() always hits the database; this runs on every request.
			if ( false !== get_option( 'projectsfile_license_unreachable_since', false ) ) {
				delete_option( 'projectsfile_license_unreachable_since' );
			}

			return $cached;
		}

		$since = (int) get_option( 'projectsfile_license_unreachable_since', 0 );

		if ( 0 === $since ) {
			$since = time();
			update_option( 'projectsfile_license_unreachable_since', $since, false );
		}

		// Grace exhausted: fall back to the free tier until contact resumes.
		if ( ( time() - $since ) > ( self::GRACE_DAYS * DAY_IN_SECONDS ) ) {
			return LicenseStatus::failure(
				LicenseStatus::STATE_UNREACHABLE,
				__( 'ProjectsFile Restaurant Ordering has been unable to reach the license server for two weeks, so Pro features are paused. They resume automatically once the connection is restored.', 'projectsfile-restaurant-ordering' )
			);
		}

		// Still inside the window: honour the cached entitlement.
		return $cached;
	}

	/**
	 * Whether the most recent contact attempt failed at the transport layer.
	 *
	 * @return bool
	 */
	private function server_is_unreachable(): bool {
		return (bool) get_option( 'projectsfile_license_unreachable', false );
	}

	/**
	 * Persist an entitlement snapshot, signed against this site's salts.
	 *
	 * @param LicenseStatus $status The status to store.
	 * @return void
	 */
	private function write_state( LicenseStatus $status ): void {
		$payload = $status->to_array();

		$payload['stored_at'] = time();
		$payload['domain']    = $this->domain();

		update_option(
			self::STATE_OPTION,
			array(
				'payload'   => $payload,
				'signature' => $this->sign( $payload ),
			),
			false
		);

		update_option(
			'projectsfile_license_unreachable',
			LicenseStatus::STATE_UNREACHABLE === $status->state(),
			false
		);
	}

	/**
	 * Read and verify the cached entitlement snapshot.
	 *
	 * @return LicenseStatus|null Null when absent or tampered with.
	 */
	private function read_state(): ?LicenseStatus {
		$stored = get_option( self::STATE_OPTION, null );

		if ( ! is_array( $stored ) || ! isset( $stored['payload'], $stored['signature'] ) ) {
			return null;
		}

		$payload = $stored['payload'];

		if ( ! is_array( $payload ) ) {
			return null;
		}

		if ( ! hash_equals( $this->sign( $payload ), (string) $stored['signature'] ) ) {
			$this->logger->warning( 'Cached license state failed its integrity check and was discarded.' );

			delete_option( self::STATE_OPTION );

			return null;
		}

		/*
		 * A snapshot copied from another site (a cloned staging database, a
		 * migration) is not evidence this domain is licensed.
		 */
		if ( ( $payload['domain'] ?? '' ) !== $this->domain() ) {
			return null;
		}

		return LicenseStatus::from_array( $payload );
	}

	/**
	 * HMAC a payload with a site-specific key.
	 *
	 * `wp_salt()` lives in `wp-config.php`, so a database-only edit cannot
	 * produce a valid signature.
	 *
	 * @param array<string, mixed> $payload Payload to sign.
	 * @return string
	 */
	private function sign( array $payload ): string {
		ksort( $payload );

		return hash_hmac(
			'sha256',
			(string) wp_json_encode( $payload ),
			wp_salt( 'auth' ) . '|projectsfile-license|' . $this->domain()
		);
	}
}
