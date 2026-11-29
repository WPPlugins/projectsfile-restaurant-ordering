<?php
/**
 * PSR-4 autoloader.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile;

defined( 'ABSPATH' ) || exit;

/**
 * A minimal, dependency-free PSR-4 autoloader.
 *
 * ProjectsFile Restaurant Ordering ships without a Composer `vendor/` directory so that the plugin
 * ZIP stays small and installable on hosts with no shell access. This loader
 * is behaviourally identical to Composer's for the single namespace we own.
 */
final class Autoloader {

	/**
	 * Namespace prefix, normalised with a single trailing separator.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Absolute base directory, normalised with a single trailing slash.
	 *
	 * @var string
	 */
	private string $base_dir;

	/**
	 * Length of the prefix, cached because it is used on every miss.
	 *
	 * @var int
	 */
	private int $prefix_length;

	/**
	 * Constructor.
	 *
	 * @param string $prefix   Namespace prefix, e.g. `ProjectsFile\`.
	 * @param string $base_dir Directory that maps to the prefix root.
	 */
	public function __construct( string $prefix, string $base_dir ) {
		$this->prefix        = rtrim( $prefix, '\\' ) . '\\';
		$this->base_dir      = rtrim( $base_dir, '/\\' ) . '/';
		$this->prefix_length = strlen( $this->prefix );
	}

	/**
	 * Register with the SPL autoload stack.
	 *
	 * @return void
	 */
	public function register(): void {
		spl_autoload_register( array( $this, 'load' ) );
	}

	/**
	 * Attempt to load a class.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public function load( string $class_name ): void {
		// Not ours — let the next autoloader try.
		if ( 0 !== strncmp( $this->prefix, $class_name, $this->prefix_length ) ) {
			return;
		}

		$relative = substr( $class_name, $this->prefix_length );
		$path     = $this->base_dir . str_replace( '\\', '/', $relative ) . '.php';

		/*
		 * realpath() collapses any `..` a malformed class name could smuggle in,
		 * and the prefix check confirms the result is still inside src/.
		 */
		$real = realpath( $path );

		if ( false === $real ) {
			return;
		}

		if ( 0 !== strncmp( $real, realpath( $this->base_dir ), strlen( (string) realpath( $this->base_dir ) ) ) ) {
			return;
		}

		require_once $real;
	}
}
