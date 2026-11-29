<?php
/**
 * Plugin bootstrap.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile;

use ProjectsFile\Admin\AdminServiceProvider;
use ProjectsFile\Database\Installer;
use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Frontend\FrontendServiceProvider;
use ProjectsFile\License\LicenseManager;
use ProjectsFile\Modules\ModuleRegistry;
use ProjectsFile\Payments\GatewayRegistry;
use ProjectsFile\Rest\RestServiceProvider;
use ProjectsFile\Support\Logger;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Root object. Owns the container and orchestrates boot order.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * Whether `boot()` has already run.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Private constructor — use `instance()`.
	 */
	private function __construct() {
		$this->container = new Container();
		$this->container->instance( Container::class, $this->container );
		$this->container->instance( self::class, $this );
	}

	/**
	 * Get the shared instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Resolve a service from the container.
	 *
	 * @param string $id Abstract identifier.
	 * @return mixed
	 */
	public function get( string $id ): mixed {
		return $this->container->get( $id );
	}

	/**
	 * Access the container directly.
	 *
	 * @return Container
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Whether the plugin finished booting.
	 *
	 * @return bool
	 */
	public function is_booted(): bool {
		return $this->booted;
	}

	/**
	 * Boot the plugin.
	 *
	 * Everything after the core singletons is wrapped so that a fatal in one
	 * subsystem degrades ProjectsFile Restaurant Ordering rather than white-screening the whole site.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		$this->register_core_services();

		/*
		 * Custom cron intervals must exist before anything calls
		 * wp_schedule_event(), including the activation hook later in this
		 * same request. Without this the minute and quarter-hour schedules
		 * are unknown and the notification queue is never drained.
		 */
		add_filter( 'cron_schedules', array( Installer::class, 'cron_schedules' ) );

		// Translations load on `init` per the WordPress 6.7 guidance.

		// A schema change shipped in an update must land before anything queries.
		add_action( 'init', array( Installer::class, 'maybe_upgrade' ), 1 );

		try {
			$this->register_providers();
		} catch ( Throwable $e ) {
			$this->handle_boot_failure( $e );

			return;
		}

		/**
		 * Fires once ProjectsFile Restaurant Ordering's own services are registered.
		 *
		 * The safe place for integrations to hook: the container is populated,
		 * modules are registered, and the license tier is known.
		 *
		 * @since 1.0.0
		 *
		 * @param Plugin $plugin The plugin instance.
		 */
		do_action( 'projectsfile_booted', $this );
	}

	/**
	 * Register the services every request needs.
	 *
	 * @return void
	 */
	private function register_core_services(): void {
		$this->container->singleton( Logger::class );
		$this->container->singleton( Settings::class );
		$this->container->singleton( LicenseManager::class );
		$this->container->singleton( ModuleRegistry::class );
		$this->container->singleton( GatewayRegistry::class );
		$this->container->singleton( FrontendServiceProvider::class );
	}

	/**
	 * Register and boot the context-appropriate providers.
	 *
	 * @return void
	 */
	private function register_providers(): void {
		// The license gate must resolve before modules ask what tier they run at.
		if ( self::is_pro_edition() ) {
			$this->get( LicenseManager::class )->init();
		}

		$this->get( ModuleRegistry::class )->discover()->boot();

		$this->get( GatewayRegistry::class )->init();

		$this->get( RestServiceProvider::class )->register();

		// Blocks register on `init`, so they must be wired in every context —
		// the editor, the front end and the REST preview all need them.
		$this->get( \ProjectsFile\Blocks\BlockRegistrar::class )->register();

		$this->get( \ProjectsFile\Integrations\Elementor\ElementorIntegration::class )->register();
		$this->get( \ProjectsFile\Integrations\WooCommerce\WooCommerceBridge::class )->register();

		// Updates are served by the licence server, so this needs the licence.
		if ( self::is_pro_edition() && class_exists( \ProjectsFile\License\Updater::class ) ) {
			$this->get( \ProjectsFile\License\Updater::class )->register();
		}

		if ( is_admin() ) {
			$this->get( AdminServiceProvider::class )->register();
		}

		if ( ! is_admin() || wp_doing_ajax() ) {
			$this->get( FrontendServiceProvider::class )->register();
		} else {
			// The table confirmation form posts to admin-post.php, which runs
			// in admin context where the storefront is not loaded. Hook just
			// that handler; it verifies its own nonce.
			$bind = function (): void {
				$this->get( FrontendServiceProvider::class )->handle_table_bind();
			};

			add_action( 'admin_post_nopriv_projectsfile_bind_table', $bind );
			add_action( 'admin_post_projectsfile_bind_table', $bind );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\ProjectsFile\Cli\CommandRegistrar::register();
		}
	}

	/**
	 * Record a boot failure and tell an administrator what broke.
	 *
	 * @param Throwable $e The failure.
	 * @return void
	 */
	private function handle_boot_failure( Throwable $e ): void {
		try {
			$this->get( Logger::class )->critical(
				'Boot failed: ' . $e->getMessage(),
				array(
					'file'  => $e->getFile(),
					'line'  => $e->getLine(),
					'trace' => $e->getTraceAsString(),
				)
			);
		} catch ( Throwable $ignored ) {
			// The logger itself failed; there is nowhere left to write.
			unset( $ignored );
		}

		if ( ! is_admin() ) {
			return;
		}

		add_action(
			'admin_notices',
			static function () use ( $e ): void {
				if ( ! current_user_can( 'manage_options' ) ) {
					return;
				}

				printf(
					'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p><p><code>%3$s</code></p></div>',
					esc_html__( 'ProjectsFile Restaurant Ordering could not start.', 'projectsfile-restaurant-ordering' ),
					esc_html__( 'The rest of your site is unaffected. Details have been written to the ProjectsFile Restaurant Ordering log.', 'projectsfile-restaurant-ordering' ),
					esc_html( $e->getMessage() )
				);
			}
		);
	}

	/**
	 * Prevent cloning of the singleton.
	 *
	 * @return void
	 */
	private function __clone() {}

	/**
	 * Prevent unserialising of the singleton.
	 *
	 * @throws \LogicException Always.
	 * @return void
	 */
	public function __wakeup() {
		throw new \LogicException( 'ProjectsFile\Plugin cannot be unserialised.' );
	}

	/**
	 * Whether this is the full build sold from projectsfile.com, as opposed
	 * to the free WordPress.org build.
	 *
	 * @return bool
	 */
	public static function is_pro_edition(): bool {
		return ! defined( 'PROJECTSFILE_EDITION' ) || 'free' !== PROJECTSFILE_EDITION;
	}

	/**
	 * The plan this site runs, for display: Free, Core or Pro.
	 *
	 * "Core" is the full build without a licence; "Free" is the WordPress.org
	 * build, which has no licence to be without.
	 *
	 * @return string
	 */
	public static function plan_label(): string {
		if ( ! self::is_pro_edition() ) {
			return __( 'Free', 'projectsfile-restaurant-ordering' );
		}

		return self::instance()->get( \ProjectsFile\License\LicenseManager::class )->is_pro()
			? __( 'Pro', 'projectsfile-restaurant-ordering' )
			: __( 'Core', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * Where "Upgrade" and "License" buttons lead.
	 *
	 * @return string
	 */
	public static function license_url(): string {
		return self::is_pro_edition()
			? admin_url( 'admin.php?page=projectsfile-license' )
			: admin_url( 'admin.php?page=projectsfile-upgrade' );
	}
}
