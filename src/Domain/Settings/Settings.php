<?php
/**
 * Settings store.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Domain\Settings;

use ProjectsFile\Database\Installer;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's settings tree.
 *
 * Everything lives in one autoloaded option as a two-level array
 * (`group.key`), so a page load costs one query no matter how many settings
 * are read. Values are accessed by dotted path:
 *
 *     $settings->get( 'services.default', 'delivery' );
 *
 * Defaults come from `Installer::default_settings()`, which means a setting
 * added in a later release resolves correctly on an install that has never
 * saved it — no migration needed just to introduce an option.
 */
final class Settings {

	/**
	 * The option name.
	 */
	public const OPTION = 'projectsfile_settings';

	/**
	 * In-memory copy of the settings tree.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $data = null;

	/**
	 * Memoised defaults.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $defaults = null;

	/**
	 * Read a setting by dotted path.
	 *
	 * @param string $path    Dotted path, e.g. `general.currency`.
	 * @param mixed  $default Returned when neither the stored value nor a
	 *                        registered default exists.
	 * @return mixed
	 */
	public function get( string $path, mixed $default = null ): mixed {
		$value = $this->dig( $this->all(), $path );

		if ( null !== $value ) {
			return $value;
		}

		$fallback = $this->dig( $this->defaults(), $path );

		return null !== $fallback ? $fallback : $default;
	}

	/**
	 * Read a setting as a boolean.
	 *
	 * Checkbox values arrive as `'1'`, `'0'`, `'yes'` or `''` depending on how
	 * they were saved; this normalises all of them.
	 *
	 * @param string $path    Dotted path.
	 * @param bool   $default Fallback.
	 * @return bool
	 */
	public function bool( string $path, bool $default = false ): bool {
		$value = $this->get( $path, $default );

		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			return in_array( strtolower( $value ), array( '1', 'yes', 'true', 'on' ), true );
		}

		return (bool) $value;
	}

	/**
	 * Read a setting as an integer.
	 *
	 * @param string $path    Dotted path.
	 * @param int    $default Fallback.
	 * @return int
	 */
	public function int( string $path, int $default = 0 ): int {
		$value = $this->get( $path, $default );

		return is_numeric( $value ) ? (int) $value : $default;
	}

	/**
	 * Read a setting as a string.
	 *
	 * @param string $path    Dotted path.
	 * @param string $default Fallback.
	 * @return string
	 */
	public function string( string $path, string $default = '' ): string {
		$value = $this->get( $path, $default );

		return is_scalar( $value ) ? (string) $value : $default;
	}

	/**
	 * Read a setting as a list.
	 *
	 * @param string             $path    Dotted path.
	 * @param array<int, mixed>  $default Fallback.
	 * @return array<int, mixed>
	 */
	public function list( string $path, array $default = array() ): array {
		$value = $this->get( $path, $default );

		return is_array( $value ) ? array_values( $value ) : $default;
	}

	/**
	 * Write a setting by dotted path.
	 *
	 * @param string $path  Dotted path.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public function set( string $path, mixed $value ): void {
		$data     = $this->all();
		$segments = explode( '.', $path );
		$cursor   = &$data;

		foreach ( $segments as $index => $segment ) {
			if ( $index === count( $segments ) - 1 ) {
				$cursor[ $segment ] = $value;
				break;
			}

			if ( ! isset( $cursor[ $segment ] ) || ! is_array( $cursor[ $segment ] ) ) {
				$cursor[ $segment ] = array();
			}

			$cursor = &$cursor[ $segment ];
		}

		unset( $cursor );

		$this->save( $data );
	}

	/**
	 * Merge a group of settings, keeping unlisted keys intact.
	 *
	 * @param string               $group  Top-level group, e.g. `general`.
	 * @param array<string, mixed> $values Values to merge in.
	 * @return void
	 */
	public function merge_group( string $group, array $values ): void {
		$data = $this->all();

		$existing = isset( $data[ $group ] ) && is_array( $data[ $group ] ) ? $data[ $group ] : array();

		$data[ $group ] = array_merge( $existing, $values );

		$this->save( $data );
	}

	/**
	 * The whole settings tree as stored.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		if ( null !== $this->data ) {
			return $this->data;
		}

		$stored = get_option( self::OPTION, array() );

		$this->data = is_array( $stored ) ? $stored : array();

		return $this->data;
	}

	/**
	 * The settings tree with defaults filled in.
	 *
	 * @return array<string, mixed>
	 */
	public function resolved(): array {
		$resolved = $this->defaults();

		foreach ( $this->all() as $group => $values ) {
			if ( is_array( $values ) && isset( $resolved[ $group ] ) && is_array( $resolved[ $group ] ) ) {
				$resolved[ $group ] = array_merge( $resolved[ $group ], $values );
				continue;
			}

			$resolved[ $group ] = $values;
		}

		return $resolved;
	}

	/**
	 * The registered defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function defaults(): array {
		if ( null !== $this->defaults ) {
			return $this->defaults;
		}

		/**
		 * Filter the default settings tree.
		 *
		 * Modules add their own group here, which is what lets a setting
		 * resolve on an install that has never saved it.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $defaults Default settings.
		 */
		$this->defaults = (array) apply_filters( 'projectsfile_default_settings', Installer::default_settings() );

		return $this->defaults;
	}

	/**
	 * Persist the tree and clear the in-memory copy.
	 *
	 * @param array<string, mixed> $data Full settings tree.
	 * @return void
	 */
	public function save( array $data ): void {
		$before = $this->all();

		update_option( self::OPTION, $data, true );

		$this->data = $data;

		// Currency and timezone are memoised in static caches elsewhere.
		wp_cache_delete( self::OPTION, 'options' );

		/**
		 * Fires after settings are saved.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $data   The new tree.
		 * @param array<string, mixed> $before The tree before the save.
		 */
		do_action( 'projectsfile_settings_saved', $data, $before );
	}

	/**
	 * Discard the in-memory copy so the next read hits the database.
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->data     = null;
		$this->defaults = null;
	}

	/**
	 * Whether a service type is switched on.
	 *
	 * @param string $service `delivery`, `pickup` or `dine_in`.
	 * @return bool
	 */
	public function service_enabled( string $service ): bool {
		$enabled = $this->list( 'services.enabled', array( 'delivery', 'pickup' ) );

		return in_array( $service, $enabled, true );
	}

	/**
	 * The service types currently offered.
	 *
	 * @return array<int, string>
	 */
	public function enabled_services(): array {
		$enabled = $this->list( 'services.enabled', array( 'delivery', 'pickup' ) );

		return array_values(
			array_filter(
				$enabled,
				static fn( $service ): bool => in_array( $service, array( 'delivery', 'pickup', 'dine_in' ), true )
			)
		);
	}

	/**
	 * Follow a dotted path into an array.
	 *
	 * @param array<string, mixed> $data Source array.
	 * @param string               $path Dotted path.
	 * @return mixed Null when any segment is missing.
	 */
	private function dig( array $data, string $path ): mixed {
		$cursor = $data;

		foreach ( explode( '.', $path ) as $segment ) {
			if ( ! is_array( $cursor ) || ! array_key_exists( $segment, $cursor ) ) {
				return null;
			}

			$cursor = $cursor[ $segment ];
		}

		return $cursor;
	}
}
