<?php
/**
 * Admin bootstrap.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin;

use ProjectsFile\Admin\Pages\DashboardPage;
use ProjectsFile\Admin\Pages\HelpPage;
use ProjectsFile\Admin\Pages\KitchenPage;
use ProjectsFile\Admin\Pages\LicensePage;
use ProjectsFile\Admin\Pages\ManagePage;
use ProjectsFile\Admin\Pages\ModulesPage;
use ProjectsFile\Admin\Pages\OrdersPage;
use ProjectsFile\Admin\Pages\SettingsPage;
use ProjectsFile\Admin\Pages\StatusPage;
use ProjectsFile\Admin\Pages\UpgradePage;
use ProjectsFile\Domain\Menu\PostTypes;
use ProjectsFile\Domain\Order\OrderRepository;
use ProjectsFile\Domain\Order\OrderStatus;
use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\License\LicenseManager;
use ProjectsFile\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Wires everything that only exists inside wp-admin.
 */
final class AdminServiceProvider {

	/**
	 * The plugin's admin menu slug.
	 */
	public const MENU_SLUG = 'projectsfile';

	/**
	 * Slug of the Help screen, which is always pinned to the bottom.
	 */
	private const HELP_SLUG = 'projectsfile-help';

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_filter( 'user_has_cap', array( $this, 'grant_admin_caps' ), 10, 4 );
		add_action( 'admin_menu', array( $this, 'order_menu' ), 999 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'hide_add_dish_row' ) );
		add_action( 'admin_body_class', array( $this, 'body_class' ) );
		add_filter( 'admin_footer_text', array( $this, 'footer_text' ) );

		$this->pages();

		( new AppShell() )->register();

		Plugin::instance()->get( Notices::class )->register();
	}

	/**
	 * Treat `manage_options` as implying every ProjectsFile Restaurant Ordering capability.
	 *
	 * ProjectsFile Restaurant Ordering's capabilities are granted to roles at activation, which puts
	 * them one stored option away from being wrong: a role editor, a
	 * migration or a restored backup can drop them. The symptom is not an
	 * error. `add_submenu_page()` returns false for a capability the user
	 * lacks, so the screen is simply not there.
	 *
	 * Anyone who can `manage_options` can already install plugins and edit
	 * roles, so granting them the plugin's own capabilities concedes nothing.
	 *
	 * This is a safety net, not the fix for the missing Menu Items screen.
	 * That capability was being rewritten into `do_not_allow` by the post
	 * type's meta-capability map (see PostTypes::item_capabilities()), and
	 * no filter can grant `do_not_allow` — which is how it got past this.
	 *
	 * @param array<string, bool> $allcaps The user's capabilities.
	 * @param array<int, string>  $caps    Required primitive capabilities.
	 * @param array<int, mixed>   $args    The capability check's arguments.
	 * @param \WP_User            $user    The user being tested.
	 * @return array<string, bool>
	 */
	public function grant_admin_caps( array $allcaps, array $caps, array $args, $user ): array {
		if ( empty( $allcaps['manage_options'] ) ) {
			return $allcaps;
		}

		foreach ( $caps as $cap ) {
			if ( is_string( $cap ) && str_starts_with( $cap, 'projectsfile_' ) ) {
				$allcaps[ $cap ] = true;
			}
		}

		return $allcaps;
	}

	/**
	 * The admin screens, keyed by menu slug.
	 *
	 * @return array<string, Pages\AbstractPage>
	 */
	private function pages(): array {
		static $pages = null;

		if ( null !== $pages ) {
			return $pages;
		}

		$container = Plugin::instance();

		$definitions = array(
			DashboardPage::class,
			OrdersPage::class,
			KitchenPage::class,
			ManagePage::class,
			ModulesPage::class,
			SettingsPage::class,
			StatusPage::class,
			HelpPage::class,
		);

		// Staff access is Pro; the free build ships without the file.
		if ( Plugin::is_pro_edition() && class_exists( Pages\AccessPage::class ) ) {
			array_splice( $definitions, array_search( SettingsPage::class, $definitions, true ) + 1, 0, array( Pages\AccessPage::class ) );
		}

		// The free WordPress.org build ships no license screen.
		if ( Plugin::is_pro_edition() && class_exists( LicensePage::class ) ) {
			array_splice( $definitions, count( $definitions ) - 2, 0, array( LicensePage::class ) );
		}

		if ( ! Plugin::is_pro_edition() ) {
			// In place of the License screen: what Pro adds, and where to buy it.
			array_splice( $definitions, count( $definitions ) - 2, 0, array( UpgradePage::class ) );
		}

		$pages = array();

		foreach ( $definitions as $class_name ) {
			/** @var Pages\AbstractPage $page */
			$page = $container->get( $class_name );

			$page->register();

			$pages[ $page->slug() ] = $page;
		}

		/**
		 * Filter the registered admin pages.
		 *
		 * Modules add their own screens here.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, Pages\AbstractPage> $pages Pages keyed by slug.
		 */
		$pages = (array) apply_filters( 'projectsfile_admin_pages', $pages );

		return $pages;
	}

	/**
	 * Build the admin menu.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		$capability = 'projectsfile_access_admin';

		if ( ! current_user_can( $capability ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$pending = $this->pending_count();

		$title = __( 'Restaurant', 'projectsfile-restaurant-ordering' );

		if ( $pending > 0 ) {
			$title .= sprintf(
				' <span class="update-plugins count-%1$d"><span class="plugin-count">%2$s</span></span>',
				$pending,
				number_format_i18n( $pending )
			);
		}

		add_menu_page(
			__( 'ProjectsFile Restaurant Ordering', 'projectsfile-restaurant-ordering' ),
			$title,
			$capability,
			self::MENU_SLUG,
			array( $this, 'render' ),
			$this->menu_icon(),
			'25.7'
		);

		foreach ( $this->pages() as $page ) {
			if ( ! $page->show_in_menu() || ! $page->can_view() ) {
				continue;
			}

			/*
			 * The page that shares the parent slug is already reachable through
			 * the top-level entry. Registering it again would add a second row
			 * pointing at the same screen — the duplicate "Dashboard".
			 * order_menu() labels the existing row instead.
			 */
			if ( self::MENU_SLUG === $page->slug() ) {
				continue;
			}

			add_submenu_page(
				self::MENU_SLUG,
				$page->page_title(),
				$page->menu_title(),
				$page->capability(),
				$page->slug(),
				array( $this, 'render' )
			);
		}

		/*
		 * WordPress refuses post-new.php to anyone without its own
		 * "edit posts" permission unless that exact page is in a menu, and the
		 * Restaurant Manager role deliberately does not have it. Registering
		 * "Add a dish" here gives WordPress the parent it checks against.
		 * It is hidden from the menus; the Menu Items screen has the button.
		 */
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Add a dish', 'projectsfile-restaurant-ordering' ),
			__( 'Add a dish', 'projectsfile-restaurant-ordering' ),
			'projectsfile_manage_menu',
			'post-new.php?post_type=' . \ProjectsFile\Domain\Menu\PostTypes::ITEM
		);
	}

	/**
	 * Hide the "Add a dish" menu row on every admin screen.
	 *
	 * The row exists only so WordPress lets managers open the screen (see
	 * register_menu()). It rides on WordPress's own admin-menu stylesheet,
	 * which every admin screen loads.
	 *
	 * @return void
	 */
	public function hide_add_dish_row(): void {
		wp_add_inline_style(
			'admin-menu',
			'#adminmenu a[href="post-new.php?post_type=' . \ProjectsFile\Domain\Menu\PostTypes::ITEM . '"]{display:none}'
		);
	}

	/**
	 * Put the submenu in its final order.
	 *
	 * Runs late so that everything which registers a ProjectsFile Restaurant Ordering submenu has had
	 * its turn: our own pages, the modules, the Menu Items post type, and any
	 * third-party addition.
	 *
	 * Two things are settled here. The landing row is found by slug rather
	 * than by position — whichever caller happens to register first owns
	 * index 0, and when that was the Menu Items post type the old code
	 * relabelled *it* "Dashboard", which both hid the menu editor and sent
	 * the Dashboard link to the wrong screen. And Help is moved to the end,
	 * because it is reference material: it should sit below the screens used
	 * during service rather than in the middle of them.
	 *
	 * @return void
	 */
	public function order_menu(): void {
		global $submenu;

		if ( ! isset( $submenu[ self::MENU_SLUG ] ) || ! is_array( $submenu[ self::MENU_SLUG ] ) ) {
			return;
		}

		$items   = array_values( $submenu[ self::MENU_SLUG ] );
		$landing = $this->pages()[ self::MENU_SLUG ] ?? null;
		$first   = array();
		$menu    = array();
		$last    = array();
		$middle  = array();

		foreach ( $items as $item ) {
			$slug = isset( $item[2] ) ? (string) $item[2] : '';

			if ( self::MENU_SLUG === $slug ) {
				if ( null !== $landing ) {
					$item[0] = $landing->menu_title();
				}

				$first[] = $item;
				continue;
			}

			if ( self::HELP_SLUG === $slug ) {
				$last[] = $item;
				continue;
			}

			// The food itself belongs directly under the dashboard, not
			// wherever WordPress happened to append it.
			if ( str_starts_with( $slug, 'edit.php?post_type=' . PostTypes::ITEM )
				|| str_starts_with( $slug, 'edit-tags.php?taxonomy=' . PostTypes::CATEGORY ) ) {
				$menu[] = $item;
				continue;
			}

			$middle[] = $item;
		}

		// Nothing claimed the parent slug, so the landing screen has no row.
		if ( empty( $first ) && null !== $landing && $landing->can_view() ) {
			$first[] = array(
				$landing->menu_title(),
				$landing->capability(),
				self::MENU_SLUG,
				$landing->page_title(),
			);
		}

		$menu = array_merge( $menu, $this->missing_menu_rows( $menu ) );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$submenu[ self::MENU_SLUG ] = array_merge( $first, $menu, $middle, $last );
	}

	/**
	 * The menu rows WordPress did not add, added here instead.
	 *
	 * `_add_post_type_submenus()` registers the Menu Items screen through
	 * `add_submenu_page()`, which drops it without a word when the current
	 * user fails the post type's capability. A plugin whose point is a food
	 * menu should not depend on that one lookup for the menu to exist.
	 *
	 * The rows carry the same capability WordPress would have used, so this
	 * decides where they appear, never who may see them.
	 *
	 * @param array<int, array<int, string>> $present Rows already in the menu.
	 * @return array<int, array<int, string>>
	 */
	private function missing_menu_rows( array $present ): array {
		$wanted = array(
			array(
				'label' => __( 'Menu Items', 'projectsfile-restaurant-ordering' ),
				'slug'  => 'edit.php?post_type=' . PostTypes::ITEM,
			),
			array(
				'label' => __( 'Categories', 'projectsfile-restaurant-ordering' ),
				'slug'  => 'edit-tags.php?taxonomy=' . PostTypes::CATEGORY . '&post_type=' . PostTypes::ITEM,
			),
		);

		$have = array_map(
			static fn( array $row ): string => isset( $row[2] ) ? (string) $row[2] : '',
			$present
		);

		$rows = array();

		foreach ( $wanted as $entry ) {
			foreach ( $have as $slug ) {
				// A prefix match: WordPress adds the categories row with its
				// own argument order.
				if ( str_starts_with( $slug, strtok( $entry['slug'], '&' ) ) ) {
					continue 2;
				}
			}

			$rows[] = array( $entry['label'], 'projectsfile_manage_menu', $entry['slug'], $entry['label'] );
		}

		return $rows;
	}

	/**
	 * Render whichever page the request resolves to.
	 *
	 * @return void
	 */
	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing.
		$slug  = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : self::MENU_SLUG;
		$pages = $this->pages();

		$page = $pages[ $slug ] ?? $pages[ self::MENU_SLUG ] ?? null;

		if ( null === $page ) {
			return;
		}

		if ( ! $page->can_view() ) {
			wp_die(
				esc_html__( 'You do not have permission to view this screen.', 'projectsfile-restaurant-ordering' ),
				esc_html__( 'Permission denied', 'projectsfile-restaurant-ordering' ),
				array( 'response' => 403 )
			);
		}

		echo '<div class="wrap projectsfile-wrap">';

		Layout::header( $page );

		echo '<div class="projectsfile-page" id="projectsfile-page">';
		$page->render();
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Load admin assets on ProjectsFile Restaurant Ordering screens only.
	 *
	 * @param string $hook_suffix The current screen hook.
	 * @return void
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( ! $this->is_projectsfile_screen( $hook_suffix ) ) {
			// The order-alert poller runs everywhere, so staff hear a new
			// ticket whichever admin screen they happen to be on.
			$this->enqueue_alerts();

			return;
		}

		wp_enqueue_style(
			'projectsfile-admin',
			PROJECTSFILE_ASSETS_URL . 'admin/css/admin.css',
			array(),
			PROJECTSFILE_VERSION
		);

		wp_enqueue_script(
			'projectsfile-admin',
			PROJECTSFILE_ASSETS_URL . 'admin/js/admin.js',
			array(),
			PROJECTSFILE_VERSION,
			true
		);

		wp_localize_script( 'projectsfile-admin', 'projectsfileAdmin', $this->script_data() );

		if ( str_contains( $hook_suffix, 'projectsfile-manage' ) ) {
			wp_enqueue_script(
				'projectsfile-crud',
				PROJECTSFILE_ASSETS_URL . 'admin/js/crud.js',
				array(),
				PROJECTSFILE_VERSION,
				true
			);

			wp_localize_script( 'projectsfile-crud', 'projectsfileCrud', $this->crud_data() );
		}

		wp_set_script_translations( 'projectsfile-admin', 'projectsfile-restaurant-ordering', PROJECTSFILE_PATH . 'languages' );
	}

	/**
	 * Enqueue the lightweight new-order alert poller.
	 *
	 * @return void
	 */
	private function enqueue_alerts(): void {
		if ( ! current_user_can( 'projectsfile_view_orders' ) ) {
			return;
		}

		$settings = Plugin::instance()->get( \ProjectsFile\Domain\Settings\Settings::class );

		if ( ! $settings->bool( 'notifications.sound_alerts', true ) ) {
			return;
		}

		wp_enqueue_script(
			'projectsfile-alerts',
			PROJECTSFILE_ASSETS_URL . 'admin/js/alerts.js',
			array(),
			PROJECTSFILE_VERSION,
			true
		);

		wp_localize_script(
			'projectsfile-alerts',
			'projectsfileAlerts',
			array(
				'root'      => esc_url_raw( rest_url( 'projectsfile/v1/' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'interval'  => 20000,
				// The starting count, so opening a screen costs no extra request.
				'pending'   => $this->pending_count(),
				// The same alert the kitchen screen plays, so one event makes
				// one sound wherever the restaurant is looking.
				'alert'     => self::alert_settings( $settings ),
				'ordersUrl' => admin_url( 'admin.php?page=projectsfile-orders' ),
				'i18n'      => array(
					/* translators: %d: number of new orders. */
					'newOrders' => __( '%d new order(s)', 'projectsfile-restaurant-ordering' ),
					'view'      => __( 'View orders', 'projectsfile-restaurant-ordering' ),
				),
			)
		);
	}

	/**
	 * The configured new-order alert, as a recipe a browser can synthesise.
	 *
	 * Shared by the site-wide poller and the kitchen board. Clamped here so a
	 * stored value cannot deafen a room or ring without stopping.
	 *
	 * @param Settings $settings Settings.
	 * @return array<string, mixed>
	 */
	public static function alert_settings( Settings $settings ): array {
		$sounds = SettingsPage::alert_sounds();
		$tone   = $settings->string( 'notifications.alert_tone', 'chime' );

		if ( ! isset( $sounds[ $tone ] ) ) {
			$tone = 'chime';
		}

		return array(
			'steps'  => $sounds[ $tone ]['steps'],
			'volume' => max( 0, min( 100, $settings->int( 'notifications.alert_volume', 60 ) ) ) / 100,
			'repeat' => max( 1, min( 10, $settings->int( 'notifications.alert_repeat', 1 ) ) ),
		);
	}

	/**
	 * Data handed to the resource editor.
	 *
	 * @return array<string, mixed>
	 */
	private function crud_data(): array {
		$labels  = \ProjectsFile\Support\Dates::week_day_labels();
		$keys    = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );
		$weekdays = array();

		// Abbreviated, because seven full day names will not fit on one row.
		foreach ( $keys as $index => $key ) {
			$weekdays[ (string) $index ] = mb_substr( $labels[ $key ], 0, 3 );
		}

		return array(
			'root'     => esc_url_raw( rest_url( 'projectsfile/v1/' ) ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'weekdays' => $weekdays,
			'i18n'     => array(
				'search'        => __( 'Search…', 'projectsfile-restaurant-ordering' ),
				/* translators: %s: singular resource name, e.g. Location. */
				'addNew'        => __( 'Add %s', 'projectsfile-restaurant-ordering' ),
				/* translators: %s: singular resource name. */
				'editing'       => __( 'Edit %s', 'projectsfile-restaurant-ordering' ),
				'edit'          => __( 'Edit', 'projectsfile-restaurant-ordering' ),
				'save'          => __( 'Save', 'projectsfile-restaurant-ordering' ),
				'saving'        => __( 'Saving…', 'projectsfile-restaurant-ordering' ),
				'saved'         => __( 'Saved', 'projectsfile-restaurant-ordering' ),
				'cancel'        => __( 'Cancel', 'projectsfile-restaurant-ordering' ),
				'close'         => __( 'Close', 'projectsfile-restaurant-ordering' ),
				'remove'        => __( 'Delete', 'projectsfile-restaurant-ordering' ),
				'deleted'       => __( 'Deleted', 'projectsfile-restaurant-ordering' ),
				'confirmDelete' => __( 'Delete this permanently? This cannot be undone.', 'projectsfile-restaurant-ordering' ),
				'discard'       => __( 'You have unsaved changes. Discard them?', 'projectsfile-restaurant-ordering' ),
				'error'         => __( 'Something went wrong. Please try again.', 'projectsfile-restaurant-ordering' ),
				'none'          => __( '— None —', 'projectsfile-restaurant-ordering' ),
				'yes'           => __( 'Yes', 'projectsfile-restaurant-ordering' ),
				'no'            => __( 'No', 'projectsfile-restaurant-ordering' ),
				'noMatches'     => __( 'Nothing matched your search', 'projectsfile-restaurant-ordering' ),
				/* translators: %s: plural resource name, e.g. locations. */
				'noneYet'       => __( 'No %s yet', 'projectsfile-restaurant-ordering' ),
				/* translators: %d: number of records. */
				'count'         => __( '%d record(s)', 'projectsfile-restaurant-ordering' ),
			),
		);
	}

	/**
	 * Data handed to the admin bundle.
	 *
	 * @return array<string, mixed>
	 */
	private function script_data(): array {
		$license = Plugin::instance()->get( LicenseManager::class );

		return array(
			'root'      => esc_url_raw( rest_url( 'projectsfile/v1/' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'adminUrl'  => admin_url( 'admin.php' ),
			'isPro'     => $license->is_pro(),
			'currency'  => \ProjectsFile\Support\Money::store_currency(),
			'statuses'  => OrderStatus::labels(),
			'tones'     => array_combine(
				OrderStatus::all(),
				array_map( array( OrderStatus::class, 'tone' ), OrderStatus::all() )
			),
			'i18n'      => array(
				'saved'         => __( 'Saved', 'projectsfile-restaurant-ordering' ),
				'saving'        => __( 'Saving…', 'projectsfile-restaurant-ordering' ),
				'error'         => __( 'Something went wrong. Please try again.', 'projectsfile-restaurant-ordering' ),
				'confirmDelete' => __( 'Delete this permanently?', 'projectsfile-restaurant-ordering' ),
				'copied'        => __( 'Copied to clipboard', 'projectsfile-restaurant-ordering' ),
				'proRequired'   => __( 'This feature needs a ProjectsFile Restaurant Ordering Pro license.', 'projectsfile-restaurant-ordering' ),
			),
		);
	}

	/**
	 * Whether the current screen belongs to ProjectsFile Restaurant Ordering.
	 *
	 * @param string $hook_suffix The current screen hook.
	 * @return bool
	 */
	private function is_projectsfile_screen( string $hook_suffix ): bool {
		if ( str_contains( $hook_suffix, 'projectsfile' ) ) {
			return true;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( null === $screen ) {
			return false;
		}

		return in_array(
			$screen->post_type,
			array( 'projectsfile_item', 'projectsfile_category' ),
			true
		);
	}

	/**
	 * Add a body class so the design system can scope itself.
	 *
	 * @param string $classes Existing classes.
	 * @return string
	 */
	public function body_class( string $classes ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( ! str_starts_with( $page, 'projectsfile' ) ) {
			return $classes;
		}

		$classes .= ' projectsfile-admin';

		if ( Plugin::instance()->get( LicenseManager::class )->is_pro() ) {
			$classes .= ' projectsfile-pro';
		}

		return $classes;
	}

	/**
	 * Replace the admin footer credit on ProjectsFile Restaurant Ordering screens.
	 *
	 * @param string $text Existing footer text.
	 * @return string
	 */
	public function footer_text( string $text ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( ! str_starts_with( $page, 'projectsfile' ) ) {
			return $text;
		}

		return sprintf(
			/* translators: %s: plugin version. */
			esc_html__( 'ProjectsFile Restaurant Ordering %s', 'projectsfile-restaurant-ordering' ),
			PROJECTSFILE_VERSION
		);
	}

	/**
	 * Orders waiting to be accepted.
	 *
	 * @return int
	 */
	private function pending_count(): int {
		$cached = get_transient( OrderRepository::PENDING_COUNT_CACHE );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		$count = Plugin::instance()
			->get( OrderRepository::class )
			->count( array( 'status' => array( OrderStatus::PENDING, OrderStatus::CONFIRMED ) ) );

		set_transient( OrderRepository::PENDING_COUNT_CACHE, $count, 30 );

		return $count;
	}

	/**
	 * The menu icon, as an inline data URI.
	 *
	 * @return string
	 */
	private function menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">'
			. '<path d="M4 2a1 1 0 0 1 1 1v5a2 2 0 0 0 1 1.73V17a1 1 0 1 0 2 0V9.73A2 2 0 0 0 9 8V3a1 1 0 1 1 2 0v5a4 4 0 0 1-2 3.46V17a3 3 0 1 1-6 0v-5.54A4 4 0 0 1 1 8V3a1 1 0 0 1 1-1 1 1 0 0 1 1 1v5a2 2 0 0 0 .5 1.32V3a1 1 0 0 1 .5-1Z"/>'
			. '<path d="M15.5 2C17.4 2 19 4.7 19 8c0 2.4-.9 4.5-2.2 5.4V17a1.5 1.5 0 0 1-3 0V3.5A1.5 1.5 0 0 1 15.5 2Z"/>'
			. '</svg>';

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress requires menu icons as a base64 data URI.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}
}
