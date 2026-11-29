<?php
/**
 * Module discovery and boot.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Modules;

use ProjectsFile\License\Features;
use ProjectsFile\Support\Logger;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Finds modules, resolves their order, and boots the ones this site is
 * entitled to run.
 *
 * Three rules govern whether a module boots:
 *
 * 1. Its feature must be within the licensed tier.
 * 2. The site owner must not have switched it off.
 * 3. Every dependency must already have booted.
 *
 * A module that throws during boot is logged and skipped. One broken feature
 * must not take a restaurant's ordering system down with it.
 */
final class ModuleRegistry {

	/**
	 * Option holding the site owner's per-module on/off choices.
	 */
	public const OPTION = 'projectsfile_disabled_modules';

	/**
	 * Discovered modules, keyed by slug.
	 *
	 * @var array<string, ModuleInterface>
	 */
	private array $modules = array();

	/**
	 * Slugs that booted successfully.
	 *
	 * @var array<int, string>
	 */
	private array $booted = array();

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( Logger $logger ) {
		$this->logger = $logger;
	}

	/**
	 * Find every module on disk.
	 *
	 * @return self
	 */
	public function discover(): self {
		$directory = PROJECTSFILE_SRC_PATH . 'Modules/';
		$candidates = (array) glob( $directory . '*/Module.php' );

		foreach ( $candidates as $file ) {
			if ( ! is_string( $file ) ) {
				continue;
			}

			$name  = basename( dirname( $file ) );
			$class = 'ProjectsFile\\Modules\\' . $name . '\\Module';

			if ( ! class_exists( $class ) ) {
				continue;
			}

			try {
				$module = new $class();
			} catch ( Throwable $e ) {
				$this->logger->error(
					'Module could not be constructed.',
					array(
						'module' => $name,
						'error'  => $e->getMessage(),
					)
				);

				continue;
			}

			if ( ! $module instanceof ModuleInterface ) {
				continue;
			}

			$this->modules[ $module->slug() ] = $module;
		}

		/**
		 * Filter the discovered modules before any of them boot.
		 *
		 * Register a custom module here, or remove one you never want loaded.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, ModuleInterface> $modules Modules keyed by slug.
		 */
		$filtered = (array) apply_filters( 'projectsfile_modules', $this->modules );

		$this->modules = array_filter(
			$filtered,
			static fn( $module ): bool => $module instanceof ModuleInterface
		);

		return $this;
	}

	/**
	 * Boot every eligible module, dependencies first.
	 *
	 * @return void
	 */
	public function boot(): void {
		$disabled = $this->disabled_slugs();
		$pending  = $this->modules;
		$guard    = 0;

		/*
		 * Repeated passes rather than a topological sort: the module count is
		 * small, dependency chains are shallow, and this degrades gracefully
		 * when a dependency is missing instead of throwing.
		 */
		while ( ! empty( $pending ) && $guard < 20 ) {
			++$guard;
			$progressed = false;

			foreach ( $pending as $slug => $module ) {
				if ( ! $this->is_eligible( $module, $disabled ) ) {
					unset( $pending[ $slug ] );
					$progressed = true;
					continue;
				}

				if ( ! $this->dependencies_met( $module ) ) {
					continue;
				}

				unset( $pending[ $slug ] );
				$progressed = true;

				try {
					$module->boot();
					$this->booted[] = $slug;
				} catch ( Throwable $e ) {
					$this->logger->error(
						'Module failed to boot and was skipped.',
						array(
							'module' => $slug,
							'error'  => $e->getMessage(),
							'file'   => $e->getFile(),
							'line'   => $e->getLine(),
						)
					);
				}
			}

			if ( ! $progressed ) {
				// Remaining modules have unsatisfiable dependencies — usually
				// because the owner switched the dependency off. That repeats on
				// every request, so it is debug noise, not a warning.
				foreach ( array_keys( $pending ) as $slug ) {
					$this->logger->debug(
						'Module skipped: a dependency is unavailable.',
						array(
							'module'       => $slug,
							'dependencies' => $this->modules[ $slug ]->dependencies(),
						)
					);
				}

				break;
			}
		}

		/**
		 * Fires once every eligible module has booted.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, string> $booted Slugs that booted.
		 */
		do_action( 'projectsfile_modules_booted', $this->booted );
	}

	/**
	 * Whether a module should boot on this site.
	 *
	 * @param ModuleInterface    $module   The module.
	 * @param array<int, string> $disabled Slugs the owner switched off.
	 * @return bool
	 */
	private function is_eligible( ModuleInterface $module, array $disabled ): bool {
		if ( $module->is_optional() && in_array( $module->slug(), $disabled, true ) ) {
			return false;
		}

		$feature = $module->feature();

		if ( '' !== $feature && ! Features::enabled( $feature ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether every dependency has booted.
	 *
	 * @param ModuleInterface $module The module.
	 * @return bool
	 */
	private function dependencies_met( ModuleInterface $module ): bool {
		foreach ( $module->dependencies() as $dependency ) {
			if ( ! in_array( $dependency, $this->booted, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Slugs the site owner has switched off.
	 *
	 * @return array<int, string>
	 */
	public function disabled_slugs(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_string' ) ) : array();
	}

	/**
	 * Turn a module on or off.
	 *
	 * @param string $slug    Module slug.
	 * @param bool   $enabled Whether it should run.
	 * @return void
	 */
	public function set_enabled( string $slug, bool $enabled ): void {
		$disabled = $this->disabled_slugs();

		if ( $enabled ) {
			$disabled = array_values( array_diff( $disabled, array( $slug ) ) );
		} elseif ( ! in_array( $slug, $disabled, true ) ) {
			$disabled[] = $slug;
		}

		update_option( self::OPTION, $disabled, false );
	}

	/**
	 * Every discovered module.
	 *
	 * @return array<string, ModuleInterface>
	 */
	public function all(): array {
		return $this->modules;
	}

	/**
	 * One module by slug.
	 *
	 * @param string $slug Module slug.
	 * @return ModuleInterface|null
	 */
	public function get( string $slug ): ?ModuleInterface {
		return $this->modules[ $slug ] ?? null;
	}

	/**
	 * Slugs that booted this request.
	 *
	 * @return array<int, string>
	 */
	public function booted(): array {
		return $this->booted;
	}

	/**
	 * Whether a module booted this request.
	 *
	 * @param string $slug Module slug.
	 * @return bool
	 */
	public function is_booted( string $slug ): bool {
		return in_array( $slug, $this->booted, true );
	}
}
