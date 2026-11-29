<?php
/**
 * Service container.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile;

use Closure;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * A small service container with lazy singletons and constructor autowiring.
 *
 * Deliberately not PSR-11: WordPress plugins that ship a PSR-11 interface in
 * their own namespace collide with every other plugin doing the same. The
 * surface here is `get()`, `bind()`, `singleton()` and `has()`.
 */
final class Container {

	/**
	 * Factory closures keyed by abstract identifier.
	 *
	 * @var array<string, Closure>
	 */
	private array $bindings = array();

	/**
	 * Identifiers that should only ever be built once.
	 *
	 * @var array<string, bool>
	 */
	private array $shared = array();

	/**
	 * Built instances for shared identifiers.
	 *
	 * @var array<string, mixed>
	 */
	private array $instances = array();

	/**
	 * Identifiers currently mid-resolution, used to detect cycles.
	 *
	 * @var array<string, bool>
	 */
	private array $resolving = array();

	/**
	 * Register a factory that is re-run on every resolution.
	 *
	 * @param string  $id      Abstract identifier, usually a class name.
	 * @param Closure $factory Receives the container, returns the service.
	 * @return void
	 */
	public function bind( string $id, Closure $factory ): void {
		unset( $this->instances[ $id ], $this->shared[ $id ] );

		$this->bindings[ $id ] = $factory;
	}

	/**
	 * Register a factory whose result is cached forever.
	 *
	 * @param string       $id      Abstract identifier.
	 * @param Closure|null $factory Receives the container. Null autowires `$id`.
	 * @return void
	 */
	public function singleton( string $id, ?Closure $factory = null ): void {
		unset( $this->instances[ $id ] );

		$this->bindings[ $id ] = $factory ?? fn( Container $c ) => $c->build( $id );
		$this->shared[ $id ]   = true;
	}

	/**
	 * Store an already-built object.
	 *
	 * @param string $id       Abstract identifier.
	 * @param mixed  $instance The object.
	 * @return void
	 */
	public function instance( string $id, mixed $instance ): void {
		$this->instances[ $id ] = $instance;
		$this->shared[ $id ]    = true;
	}

	/**
	 * Whether the identifier can be resolved without autowiring.
	 *
	 * @param string $id Abstract identifier.
	 * @return bool
	 */
	public function has( string $id ): bool {
		return isset( $this->bindings[ $id ] ) || isset( $this->instances[ $id ] );
	}

	/**
	 * Resolve a service.
	 *
	 * @param string $id Abstract identifier.
	 * @return mixed
	 *
	 * @throws RuntimeException When the identifier cannot be built.
	 */
	public function get( string $id ): mixed {
		if ( isset( $this->instances[ $id ] ) ) {
			return $this->instances[ $id ];
		}

		if ( isset( $this->resolving[ $id ] ) ) {
			throw new RuntimeException(
				sprintf( 'ProjectsFile Restaurant Ordering: circular dependency while resolving "%s".', esc_html( $id ) )
			);
		}

		$this->resolving[ $id ] = true;

		try {
			$object = isset( $this->bindings[ $id ] )
				? ( $this->bindings[ $id ] )( $this )
				: $this->build( $id );
		} finally {
			unset( $this->resolving[ $id ] );
		}

		if ( ! empty( $this->shared[ $id ] ) ) {
			$this->instances[ $id ] = $object;
		}

		return $object;
	}

	/**
	 * Instantiate a concrete class, resolving constructor dependencies.
	 *
	 * Scalar parameters must carry a default; ProjectsFile Restaurant Ordering never autowires
	 * configuration values, those are passed explicitly by the caller.
	 *
	 * @param string $class_name Concrete class name.
	 * @return object
	 *
	 * @throws RuntimeException When the class is missing or not instantiable.
	 */
	public function build( string $class_name ): object {
		if ( ! class_exists( $class_name ) ) {
			throw new RuntimeException(
				sprintf( 'ProjectsFile Restaurant Ordering: cannot resolve unknown class "%s".', esc_html( $class_name ) )
			);
		}

		$reflection = new \ReflectionClass( $class_name );

		if ( ! $reflection->isInstantiable() ) {
			throw new RuntimeException(
				sprintf( 'ProjectsFile Restaurant Ordering: "%s" is not instantiable.', esc_html( $class_name ) )
			);
		}

		$constructor = $reflection->getConstructor();

		if ( null === $constructor || 0 === $constructor->getNumberOfParameters() ) {
			return new $class_name();
		}

		$arguments = array();

		foreach ( $constructor->getParameters() as $parameter ) {
			$type = $parameter->getType();

			if ( $type instanceof \ReflectionNamedType && ! $type->isBuiltin() ) {
				$arguments[] = $this->get( $type->getName() );
				continue;
			}

			if ( $parameter->isDefaultValueAvailable() ) {
				$arguments[] = $parameter->getDefaultValue();
				continue;
			}

			if ( $type instanceof \ReflectionNamedType && $type->allowsNull() ) {
				$arguments[] = null;
				continue;
			}

			throw new RuntimeException(
				sprintf(
					'ProjectsFile Restaurant Ordering: cannot autowire parameter $%1$s of %2$s — give it a default or bind the service explicitly.',
					esc_html( $parameter->getName() ),
					esc_html( $class_name )
				)
			);
		}

		return $reflection->newInstanceArgs( $arguments );
	}

	/**
	 * Forget a resolved instance so the next `get()` rebuilds it.
	 *
	 * Used by the test suite and by the license manager when a tier change
	 * invalidates cached, gate-aware services.
	 *
	 * @param string $id Abstract identifier.
	 * @return void
	 */
	public function forget( string $id ): void {
		unset( $this->instances[ $id ] );
	}
}
