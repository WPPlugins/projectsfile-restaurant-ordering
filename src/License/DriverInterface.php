<?php
/**
 * License driver contract.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\License;

defined( 'ABSPATH' ) || exit;

/**
 * The contract every license backend implements.
 *
 * ProjectsFile Restaurant Ordering never assumes a particular store platform. A driver translates
 * between whatever the licensing server speaks and `LicenseStatus`; nothing
 * above this interface knows the difference between a REST endpoint, a
 * query-string API or a signed offline token.
 *
 * Implementations must not throw. Network trouble, malformed JSON and
 * unexpected payloads all become a `LicenseStatus` with an explanatory state
 * so the caller can decide whether to fall back to cached entitlements.
 */
interface DriverInterface {

	/**
	 * Machine identifier, e.g. `native` or `lmfwc`.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Human-readable name for the settings dropdown.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * Settings fields this driver needs beyond the license key.
	 *
	 * Rendered on the License screen. Each entry is keyed by option name.
	 *
	 * @return array<string, array{label: string, type: string, description?: string, placeholder?: string, required?: bool}>
	 */
	public function settings_fields(): array;

	/**
	 * Whether the driver has enough configuration to attempt a call.
	 *
	 * @return bool
	 */
	public function is_configured(): bool;

	/**
	 * Bind this site's license to the key.
	 *
	 * @param string $key    The license key as entered.
	 * @param string $domain The domain to register.
	 * @return LicenseStatus
	 */
	public function activate( string $key, string $domain ): LicenseStatus;

	/**
	 * Release this site's activation.
	 *
	 * @param string $key    The license key.
	 * @param string $domain The domain to release.
	 * @return LicenseStatus
	 */
	public function deactivate( string $key, string $domain ): LicenseStatus;

	/**
	 * Re-check an existing activation.
	 *
	 * Called on a schedule. Must be cheap and must distinguish "the server
	 * says this license is dead" from "the server did not answer".
	 *
	 * @param string $key    The license key.
	 * @param string $domain The domain to check.
	 * @return LicenseStatus
	 */
	public function check( string $key, string $domain ): LicenseStatus;

	/**
	 * Ask the server for update information.
	 *
	 * @param string $key     The license key.
	 * @param string $domain  The domain.
	 * @param string $version The currently installed version.
	 * @return array<string, mixed> Update payload, or an empty array when the
	 *                              driver does not serve updates.
	 */
	public function fetch_update( string $key, string $domain, string $version ): array;

	/**
	 * Describe the last raw exchange, for the connection tester.
	 *
	 * Lets an administrator see exactly what was sent and received when
	 * pointing ProjectsFile Restaurant Ordering at a new license server for the first time.
	 *
	 * @return array{request: array<string, mixed>, response: array<string, mixed>}
	 */
	public function last_exchange(): array;
}
