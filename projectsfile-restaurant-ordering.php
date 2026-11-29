<?php
/**
 * Plugin Name:       ProjectsFile Restaurant Ordering
 * Plugin URI:        https://projectsfile.com/restaurant-ordering/
 * Description:       Online ordering for restaurants: a menu with options, a basket, checkout with cash or card, delivery and collection times, order tracking and a kitchen-ready order screen. No commission, no monthly fees.
 * Version:           1.0.26
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            ProjectsFile team
 * Author URI:        https://projectsfile.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       projectsfile-restaurant-ordering
 * Domain Path:       /languages
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/*
|--------------------------------------------------------------------------
| Guard: never boot twice.
|--------------------------------------------------------------------------
|
| A second copy of ProjectsFile Restaurant Ordering (for example the free build left in place
| alongside a manual upload) must fail loudly rather than fatal on a
| redeclared class.
|
*/
if ( defined( 'PROJECTSFILE_VERSION' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Two copies of ProjectsFile Restaurant Ordering are active. Deactivate one of them from the Plugins screen.', 'projectsfile-restaurant-ordering' )
			);
		}
	);

	return;
}

define( 'PROJECTSFILE_VERSION', '1.0.26' );

/*
 * `pro` is the full plugin sold from projectsfile.com. `free` is the
 * WordPress.org build: no Pro modules, no license checks and no update
 * server. `php build.php --edition=free` rewrites this line.
 */
define( 'PROJECTSFILE_EDITION', 'free' );
define( 'PROJECTSFILE_FILE', __FILE__ );
define( 'PROJECTSFILE_BASENAME', plugin_basename( __FILE__ ) );
define( 'PROJECTSFILE_PATH', plugin_dir_path( __FILE__ ) );
define( 'PROJECTSFILE_URL', plugin_dir_url( __FILE__ ) );
define( 'PROJECTSFILE_ASSETS_URL', PROJECTSFILE_URL . 'assets/' );
define( 'PROJECTSFILE_SRC_PATH', PROJECTSFILE_PATH . 'src/' );
define( 'PROJECTSFILE_MODULES_PATH', PROJECTSFILE_PATH . 'src/Modules/' );
define( 'PROJECTSFILE_TEMPLATES_PATH', PROJECTSFILE_PATH . 'templates/' );
define( 'PROJECTSFILE_MIN_PHP', '8.0' );
define( 'PROJECTSFILE_MIN_WP', '6.4' );

/**
 * Report a fatal environment problem and bail out.
 *
 * Runs before the autoloader is registered, so it deliberately uses no
 * ProjectsFile Restaurant Ordering classes.
 *
 * @param string $message Already-translated message.
 * @return void
 */
function projectsfile_requirement_failure( string $message ): void {
	add_action(
		'admin_notices',
		static function () use ( $message ): void {
			printf(
				'<div class="notice notice-error"><p><strong>ProjectsFile Restaurant Ordering:</strong> %s</p></div>',
				wp_kses( $message, array( 'code' => array(), 'a' => array( 'href' => array() ) ) )
			);
		}
	);

	// Self-deactivate so the site is never left in a half-booted state.
	add_action(
		'admin_init',
		static function (): void {
			if ( ! function_exists( 'deactivate_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			deactivate_plugins( PROJECTSFILE_BASENAME );

			// Suppress the "Plugin activated" notice that would otherwise lie to the user.
			unset( $_GET['activate'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	);
}

/*
|--------------------------------------------------------------------------
| Environment checks.
|--------------------------------------------------------------------------
*/
if ( version_compare( PHP_VERSION, PROJECTSFILE_MIN_PHP, '<' ) ) {
	projectsfile_requirement_failure(
		sprintf(
			/* translators: 1: required PHP version, 2: current PHP version. */
			esc_html__( 'requires PHP %1$s or newer. This server runs PHP %2$s. Ask your host to upgrade.', 'projectsfile-restaurant-ordering' ),
			PROJECTSFILE_MIN_PHP,
			PHP_VERSION
		)
	);

	return;
}

if ( version_compare( get_bloginfo( 'version' ), PROJECTSFILE_MIN_WP, '<' ) ) {
	projectsfile_requirement_failure(
		sprintf(
			/* translators: 1: required WordPress version, 2: current WordPress version. */
			esc_html__( 'requires WordPress %1$s or newer. This site runs %2$s.', 'projectsfile-restaurant-ordering' ),
			PROJECTSFILE_MIN_WP,
			get_bloginfo( 'version' )
		)
	);

	return;
}

/*
|--------------------------------------------------------------------------
| Autoloading.
|--------------------------------------------------------------------------
|
| Composer's autoloader is used when the plugin was built with dependencies;
| otherwise the bundled PSR-4 loader takes over. ProjectsFile Restaurant Ordering ships with zero
| hard runtime dependencies, so the fallback is the normal path.
|
*/
if ( is_readable( PROJECTSFILE_PATH . 'vendor/autoload.php' ) ) {
	require_once PROJECTSFILE_PATH . 'vendor/autoload.php';
} else {
	require_once PROJECTSFILE_SRC_PATH . 'Autoloader.php';
	( new \ProjectsFile\Autoloader( 'ProjectsFile\\', PROJECTSFILE_SRC_PATH ) )->register();
}

/*
|--------------------------------------------------------------------------
| Lifecycle hooks.
|--------------------------------------------------------------------------
|
| Registered against the file, so they must be wired before `plugins_loaded`.
|
*/
register_activation_hook( __FILE__, array( \ProjectsFile\Database\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \ProjectsFile\Database\Installer::class, 'deactivate' ) );

/**
 * Resolve the plugin container.
 *
 * The single public entry point for third-party code:
 *
 *     projectsfile()->get( \ProjectsFile\Domain\Order\OrderRepository::class );
 *
 * @return \ProjectsFile\Plugin
 */
function projectsfile(): \ProjectsFile\Plugin {
	return \ProjectsFile\Plugin::instance();
}

// Boot at priority 5 so integrations can hook `projectsfile_booted` on the default priority.
add_action( 'plugins_loaded', static fn() => projectsfile()->boot(), 5 );
