<?php
/**
 * The full-screen restaurant app.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Opens every Restaurant screen inside one full-screen app.
 *
 * Opening a Restaurant screen from the WordPress menu serves the app: its
 * own sidebar, header and an Exit button. The screen itself loads inside
 * the app's frame, where WordPress's own menus are hidden ("embedded").
 *
 * The sidebar is built from the Restaurant submenu WordPress has already
 * filtered for the current user, so it shows exactly the screens that user
 * is allowed to open, and every screen still checks its own capability
 * when it loads. The app adds no permission of its own.
 */
final class AppShell {

	/**
	 * Query flag the app puts on the first screen it loads.
	 *
	 * Later navigation inside the frame is recognised from the browser's
	 * Sec-Fetch-Dest header instead.
	 */
	public const VIEW_VAR = 'projectsfile_view';

	/**
	 * User meta holding the app's colour theme: 'light' or 'dark'.
	 */
	public const THEME_META = 'projectsfile_app_theme';

	/**
	 * Ajax action that saves the theme.
	 */
	public const THEME_ACTION = 'projectsfile_app_theme';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'current_screen', array( $this, 'maybe_render' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_embedded' ), 20 );
		add_action( 'wp_ajax_' . self::THEME_ACTION, array( $this, 'save_theme' ) );
		add_filter( 'tiny_mce_before_init', array( $this, 'dark_editor' ) );
	}

	/**
	 * Darken the text editor's writing area on a screen shown in dark mode.
	 *
	 * The writing area is a separate page inside the editor, out of reach of
	 * the app's stylesheet.
	 *
	 * @param array<string, mixed> $settings TinyMCE settings.
	 * @return array<string, mixed>
	 */
	public function dark_editor( $settings ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! is_array( $settings ) || 'dark' !== self::theme() || ! self::is_plugin_screen( $screen ) || ! $this->is_embedded() ) {
			return $settings;
		}

		$css = 'body.mce-content-body{background:#1d1915;color:#f3ece4;}body.mce-content-body a{color:#e3a052;}';

		$settings['content_style'] = trim( ( isset( $settings['content_style'] ) ? (string) $settings['content_style'] : '' ) . ' ' . $css );

		return $settings;
	}

	/**
	 * The current user's app theme. Light unless they chose dark.
	 *
	 * @return string 'light' or 'dark'.
	 */
	public static function theme(): string {
		return 'dark' === get_user_meta( get_current_user_id(), self::THEME_META, true ) ? 'dark' : 'light';
	}

	/**
	 * Save the theme chosen with the top bar switch.
	 *
	 * @return void
	 */
	public function save_theme(): void {
		check_ajax_referer( self::THEME_ACTION );

		if ( ! current_user_can( 'projectsfile_access_admin' ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}

		$theme = isset( $_POST['theme'] ) && 'dark' === sanitize_key( wp_unslash( $_POST['theme'] ) ) ? 'dark' : 'light';

		update_user_meta( get_current_user_id(), self::THEME_META, $theme );

		wp_send_json_success( array( 'theme' => $theme ) );
	}

	/**
	 * Whether this request is a Restaurant screen loaded inside the app.
	 *
	 * @return bool
	 */
	public function is_embedded(): bool {
		$dest = isset( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ? sanitize_key( wp_unslash( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display mode; nothing is changed.
		$flag = isset( $_GET[ self::VIEW_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ self::VIEW_VAR ] ) ) : '';

		return 'iframe' === $dest || 'embed' === $flag;
	}

	/**
	 * Whether a screen belongs to the plugin.
	 *
	 * @param \WP_Screen|null $screen The screen.
	 * @return bool
	 */
	public static function is_plugin_screen( $screen ): bool {
		if ( ! $screen instanceof \WP_Screen ) {
			return false;
		}

		return str_contains( (string) $screen->id, 'projectsfile' )
			|| str_starts_with( (string) $screen->post_type, 'projectsfile_' )
			|| str_starts_with( (string) $screen->taxonomy, 'projectsfile_' );
	}

	/**
	 * Serve the app instead of the classic screen.
	 *
	 * @param \WP_Screen $screen The screen being loaded.
	 * @return void
	 */
	public function maybe_render( $screen ): void {
		if ( ! self::is_plugin_screen( $screen ) || $this->is_embedded() ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		// Only a plain page view becomes the app: never a form post, an Ajax
		// call, or a screen that sends its own output without the header.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check.
		if ( 'GET' !== $method || wp_doing_ajax() || isset( $_GET['noheader'] ) || headers_sent() ) {
			return;
		}

		if ( ! current_user_can( 'projectsfile_access_admin' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$items = $this->nav_items();

		if ( empty( $items ) ) {
			return;
		}

		$this->render( $items );
		exit;
	}

	/**
	 * Mark embedded screens so they can drop the WordPress chrome.
	 *
	 * @param string $classes Body classes.
	 * @return string
	 */
	public function body_class( string $classes ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( self::is_plugin_screen( $screen ) && $this->is_embedded() ) {
			$classes .= ' projectsfile-embedded pf-theme-' . self::theme();
		}

		return $classes;
	}

	/**
	 * Styles for a screen shown inside the app.
	 *
	 * @return void
	 */
	public function enqueue_embedded(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! self::is_plugin_screen( $screen ) || ! $this->is_embedded() ) {
			return;
		}

		// Load after WordPress's page-transition rule (WordPress 7+), which
		// embedded.css switches off inside the app's frame.
		$deps = wp_style_is( 'wp-view-transitions-admin', 'registered' ) ? array( 'wp-view-transitions-admin' ) : array();

		wp_enqueue_style(
			'projectsfile-embedded',
			PROJECTSFILE_ASSETS_URL . 'admin/css/embedded.css',
			$deps,
			PROJECTSFILE_VERSION
		);
	}

	/**
	 * The Restaurant submenu, as this user may see it.
	 *
	 * @return array<int, array{label: string, url: string, badge: int, icon: string}>
	 */
	private function nav_items(): array {
		global $submenu;

		$rows  = $submenu[ AdminServiceProvider::MENU_SLUG ] ?? array();
		$items = array();

		foreach ( (array) $rows as $row ) {
			$cap  = isset( $row[1] ) ? (string) $row[1] : '';
			$slug = isset( $row[2] ) ? (string) $row[2] : '';

			// "Add a dish" is registered only so WordPress allows the screen.
			if ( '' === $slug || str_starts_with( $slug, 'post-new.php' ) || ( '' !== $cap && ! current_user_can( $cap ) ) ) {
				continue;
			}

			$raw   = isset( $row[0] ) ? (string) $row[0] : '';
			$label = trim( wp_strip_all_tags( preg_replace( '/<span[^>]*class="[^"]*update-plugins[^"]*".*$/s', '', $raw ) ?? $raw ) );
			$badge = preg_match( '/plugin-count">\s*([\d,.]+)/', $raw, $m ) ? (int) preg_replace( '/\D/', '', $m[1] ) : 0;

			if ( '' === $label ) {
				continue;
			}

			$url = str_contains( $slug, '.php' )
				? admin_url( $slug )
				: add_query_arg( 'page', $slug, admin_url( 'admin.php' ) );

			$items[] = array(
				'label' => $label,
				'url'   => $url,
				'badge' => $badge,
				'icon'  => $this->icon_for( $label, $slug ),
			);
		}

		return $items;
	}

	/**
	 * A line icon for a screen, matched on its name first, then its slug.
	 *
	 * Matching the name first matters: a slug such as
	 * edit.php?post_type=projectsfile_item contains "pos" and "type".
	 *
	 * @param string $label Screen name.
	 * @param string $slug  Menu slug.
	 * @return string SVG path data.
	 */
	private function icon_for( string $label, string $slug ): string {
		$icons = array(
			'kitchen'     => 'M6 3v7a3 3 0 0 0 6 0V3M9 3v18M17 3c-1.7 1.6-2 4-2 6.5V13h3V21',
			'kds'         => 'M6 3v7a3 3 0 0 0 6 0V3M9 3v18M17 3c-1.7 1.6-2 4-2 6.5V13h3V21',
			'order'       => 'M7 3h10l2 4v13a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V7l2-4ZM5 7h14M9 11h6M9 15h4',
			'pos'         => 'M4 5h16v10H4zM8 19h8M12 15v4M8 9h3',
			'till'        => 'M4 5h16v10H4zM8 19h8M12 15v4M8 9h3',
			'item'        => 'M4 6h16M4 12h16M4 18h10',
			'menu'        => 'M4 6h16M4 12h16M4 18h10',
			'categor'     => 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z',
			'table'       => 'M3 9h18M5 9v10M19 9v10M8 5h8',
			'floor'       => 'M3 9h18M5 9v10M19 9v10M8 5h8',
			'reserv'      => 'M5 5h14v15H5zM5 10h14M9 3v4M15 3v4',
			'book'        => 'M5 5h14v15H5zM5 10h14M9 3v4M15 3v4',
			'deliver'     => 'M3 7h11v9H3zM14 10h4l3 3v3h-7M7 19a2 2 0 1 0 0-.1M17 19a2 2 0 1 0 0-.1',
			'driver'      => 'M3 7h11v9H3zM14 10h4l3 3v3h-7M7 19a2 2 0 1 0 0-.1M17 19a2 2 0 1 0 0-.1',
			'customer'    => 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM4 21a8 8 0 0 1 16 0',
			'access'      => 'M12 3l7 3v5c0 4.5-3 8.5-7 10-4-1.5-7-5.5-7-10V6l7-3ZM9 12l2 2 4-4',
			'report'      => 'M5 20V10M12 20V4M19 20v-7',
			'analytic'    => 'M5 20V10M12 20V4M19 20v-7',
			'promo'       => 'M4 12V4h8l8 8-8 8-8-8ZM8 8h.01',
			'deal'        => 'M4 12V4h8l8 8-8 8-8-8ZM8 8h.01',
			'location'    => 'M12 21s7-6.2 7-12a7 7 0 1 0-14 0c0 5.8 7 12 7 12ZM12 11a2 2 0 1 0 0-4 2 2 0 0 0 0 4Z',
			'modules'     => 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM16.5 13v7M13 16.5h7',
			'feature'     => 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM16.5 13v7M13 16.5h7',
			'setting'     => 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM19 12a7 7 0 0 0-.1-1.2l2-1.5-2-3.4-2.3.9a7 7 0 0 0-2-1.2L14.2 3h-4.4l-.4 2.6a7 7 0 0 0-2 1.2l-2.3-.9-2 3.4 2 1.5a7 7 0 0 0 0 2.4l-2 1.5 2 3.4 2.3-.9a7 7 0 0 0 2 1.2l.4 2.6h4.4l.4-2.6a7 7 0 0 0 2-1.2l2.3.9 2-3.4-2-1.5c.1-.4.1-.8.1-1.2Z',
			'status'      => 'M3 12h4l2-6 4 12 2-6h6',
			'license'     => 'M15 7a4 4 0 1 1-3.9 5H3v3h3v3h3v-3h2.1A4 4 0 0 1 15 7Z',
			'upgrade'     => 'M12 4l7 7h-4v9H9v-9H5l7-7Z',
			'help'        => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18ZM9.5 9a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6V14M12 17h.01',
			'dashboard'   => 'M4 13h6V4H4zM14 20h6v-9h-6zM14 8h6V4h-6zM4 20h6v-3H4z',
			'manage'      => 'M4 7h10M18 7h2M4 17h4M12 17h8M14 5v4M8 15v4',
		);

		// The screen's own name, then the part of the slug after the plugin prefix.
		$candidates = array(
			strtolower( $label ),
			(string) preg_replace( '/^.*projectsfile[-_]/', '', strtolower( $slug ) ),
		);

		foreach ( $candidates as $key ) {
			foreach ( $icons as $needle => $path ) {
				if ( str_contains( $key, $needle ) ) {
					return $path;
				}
			}
		}

		return 'M12 12h.01M12 7h.01M12 17h.01';
	}

	/**
	 * Print the app page.
	 *
	 * @param array<int, array{label: string, url: string, badge: int, icon: string}> $items Navigation.
	 * @return void
	 */
	private function render( array $items ): void {
		// A path relative to the host, so a site in a subfolder keeps its
		// path once. The current request is a Restaurant screen, so it is
		// the first thing shown in the frame.
		$request = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$request = '' !== $request && '/' === $request[0] ? $request : admin_url( 'admin.php?page=' . AdminServiceProvider::MENU_SLUG );
		$frame   = add_query_arg( self::VIEW_VAR, 'embed', remove_query_arg( self::VIEW_VAR, $request ) );
		$exit  = admin_url( 'index.php' );
		$user  = wp_get_current_user();
		$site  = (string) get_bloginfo( 'name' );
		$theme = self::theme();

		wp_register_style( 'projectsfile-app', PROJECTSFILE_ASSETS_URL . 'admin/css/app.css', array(), PROJECTSFILE_VERSION );
		wp_register_script( 'projectsfile-app', PROJECTSFILE_ASSETS_URL . 'admin/js/app.js', array(), PROJECTSFILE_VERSION, true );
		wp_localize_script(
			'projectsfile-app',
			'projectsfileApp',
			array(
				'viewVar' => self::VIEW_VAR,
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'theme'   => array(
					'action' => self::THEME_ACTION,
					'nonce'  => wp_create_nonce( self::THEME_ACTION ),
				),
				'i18n'    => array(
					/* translators: %s: screen name. */
					'loaded'  => __( '%s loaded', 'projectsfile-restaurant-ordering' ),
					'loading' => __( 'Loading…', 'projectsfile-restaurant-ordering' ),
				),
			)
		);

		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );

		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<?php // Inline and first, so the browser knows the app takes part in WordPress's page transition before any stylesheet loads. ?>
<style>@media (prefers-reduced-motion: no-preference) { @view-transition { navigation: auto; } }</style>
<title><?php echo esc_html( sprintf( /* translators: %s: site name. */ __( 'Restaurant — %s', 'projectsfile-restaurant-ordering' ), $site ) ); ?></title>
		<?php wp_site_icon(); ?>
		<?php wp_print_styles( 'projectsfile-app' ); ?>
</head>
<body class="pf-app" data-pf-theme="<?php echo esc_attr( $theme ); ?>">
<a class="pf-skip" href="#pf-frame"><?php esc_html_e( 'Skip to screen', 'projectsfile-restaurant-ordering' ); ?></a>

<aside class="pf-sidebar" id="pf-sidebar" aria-label="<?php esc_attr_e( 'Restaurant', 'projectsfile-restaurant-ordering' ); ?>">
	<div class="pf-brand">
		<span class="pf-brand__mark" aria-hidden="true">
			<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M4 14h16M6 14v-3a6 6 0 0 1 12 0v3M3 18h18M12 5V4"/></svg>
		</span>
		<span class="pf-brand__text">
			<span class="pf-brand__name"><?php echo esc_html( '' !== $site ? $site : __( 'Restaurant', 'projectsfile-restaurant-ordering' ) ); ?></span>
			<span class="pf-brand__sub"><?php esc_html_e( 'Restaurant', 'projectsfile-restaurant-ordering' ); ?></span>
		</span>
	</div>

	<nav class="pf-nav" aria-label="<?php esc_attr_e( 'Restaurant screens', 'projectsfile-restaurant-ordering' ); ?>">
		<ul>
			<?php foreach ( $items as $item ) : ?>
				<li>
					<a class="pf-nav__link" href="<?php echo esc_url( $item['url'] ); ?>" data-pf-nav>
						<svg class="pf-nav__icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?php echo esc_attr( $item['icon'] ); ?>"/></svg>
						<span class="pf-nav__label"><?php echo esc_html( $item['label'] ); ?></span>
						<?php if ( $item['badge'] > 0 ) : ?>
							<span class="pf-nav__badge"><?php echo esc_html( number_format_i18n( $item['badge'] ) ); ?><span class="screen-reader-text"> <?php esc_html_e( 'waiting', 'projectsfile-restaurant-ordering' ); ?></span></span>
						<?php endif; ?>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
	</nav>

	<div class="pf-user">
		<?php echo get_avatar( $user->ID, 32, '', '', array( 'class' => 'pf-user__avatar' ) ); ?>
		<span class="pf-user__name"><?php echo esc_html( $user->display_name ); ?></span>
	</div>
</aside>

<div class="pf-main">
	<header class="pf-topbar">
		<button type="button" class="pf-icon-button pf-menu-toggle" aria-controls="pf-sidebar" aria-expanded="false">
			<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
			<span class="screen-reader-text"><?php esc_html_e( 'Show menu', 'projectsfile-restaurant-ordering' ); ?></span>
		</button>
		<h1 class="pf-topbar__title" id="pf-title"><?php esc_html_e( 'Restaurant', 'projectsfile-restaurant-ordering' ); ?></h1>
		<button type="button" class="pf-theme-toggle" aria-pressed="<?php echo 'dark' === $theme ? 'true' : 'false'; ?>" data-pf-theme-toggle>
			<svg class="pf-theme-toggle__moon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z"/></svg>
			<span class="pf-theme-toggle__label"><?php esc_html_e( 'Dark mode', 'projectsfile-restaurant-ordering' ); ?></span>
			<span class="pf-theme-toggle__track" aria-hidden="true"></span>
		</button>
		<a class="pf-exit" href="<?php echo esc_url( $exit ); ?>" target="_top">
			<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4M10 16l-4-4 4-4M6 12h10"/></svg>
			<span><?php esc_html_e( 'Exit to WordPress', 'projectsfile-restaurant-ordering' ); ?></span>
		</a>
	</header>

	<div class="pf-progress" aria-hidden="true"></div>
	<p class="screen-reader-text" role="status" aria-live="polite" id="pf-announce"></p>

	<iframe class="pf-frame" id="pf-frame" name="projectsfile-app-frame" src="<?php echo esc_url( $frame ); ?>" title="<?php esc_attr_e( 'Restaurant screen', 'projectsfile-restaurant-ordering' ); ?>"></iframe>
</div>

<div class="pf-scrim" hidden></div>
		<?php wp_print_scripts( 'projectsfile-app' ); ?>
</body>
</html>
		<?php
	}
}
