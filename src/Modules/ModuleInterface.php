<?php
/**
 * Module contract.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Modules;

defined( 'ABSPATH' ) || exit;

/**
 * The contract every ProjectsFile Restaurant Ordering feature module implements.
 *
 * A module is a self-contained slice of the product — the kitchen display,
 * reservations, dispatch — that declares which tier it needs and boots only
 * when entitled. Nothing outside a module needs to know it exists, so a
 * feature can be added or removed without touching the core.
 */
interface ModuleInterface {

	/**
	 * Machine slug, e.g. `kds`.
	 *
	 * @return string
	 */
	public function slug(): string;

	/**
	 * Human-readable name, shown on the Modules screen.
	 *
	 * @return string
	 */
	public function name(): string;

	/**
	 * One-line description of what the module does.
	 *
	 * @return string
	 */
	public function description(): string;

	/**
	 * The feature key this module is gated on.
	 *
	 * Looked up in `Features` to decide whether to boot. Return an empty
	 * string for a module that is always available.
	 *
	 * @return string
	 */
	public function feature(): string;

	/**
	 * Slugs of modules that must boot before this one.
	 *
	 * @return array<int, string>
	 */
	public function dependencies(): array;

	/**
	 * Whether the site owner may switch this module off.
	 *
	 * @return bool
	 */
	public function is_optional(): bool;

	/**
	 * Register hooks. Called once, only when entitled and enabled.
	 *
	 * @return void
	 */
	public function boot(): void;
}
