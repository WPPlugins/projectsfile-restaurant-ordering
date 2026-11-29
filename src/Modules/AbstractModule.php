<?php
/**
 * Module base class.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Modules;

use ProjectsFile\Plugin;
use ProjectsFile\Support\Template;

defined( 'ABSPATH' ) || exit;

/**
 * Sensible defaults so a module only writes what makes it different.
 */
abstract class AbstractModule implements ModuleInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		return '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function feature(): string {
		return '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<int, string>
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function is_optional(): bool {
		return true;
	}

	/**
	 * Resolve a service from the plugin container.
	 *
	 * @param string $id Abstract identifier.
	 * @return mixed
	 */
	protected function resolve( string $id ): mixed {
		return Plugin::instance()->get( $id );
	}

	/**
	 * Absolute path to this module's directory.
	 *
	 * @return string
	 */
	protected function path(): string {
		$reflection = new \ReflectionClass( static::class );

		return trailingslashit( dirname( (string) $reflection->getFileName() ) );
	}

	/**
	 * Register this module's template directory with the loader.
	 *
	 * Lets a module ship `templates/` alongside its code while keeping theme
	 * overrides working exactly as they do for core templates.
	 *
	 * @return void
	 */
	protected function register_templates(): void {
		$directory = $this->path() . 'templates/';

		if ( is_dir( $directory ) ) {
			Template::register_path( $directory );
		}
	}

	/**
	 * URL to this module's asset directory.
	 *
	 * @param string $file Optional file appended to the directory.
	 * @return string
	 */
	protected function asset_url( string $file = '' ): string {
		return PROJECTSFILE_ASSETS_URL . 'modules/' . $this->slug() . '/' . ltrim( $file, '/' );
	}
}
