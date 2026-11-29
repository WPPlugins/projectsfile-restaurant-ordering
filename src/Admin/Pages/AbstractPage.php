<?php
/**
 * Admin page base class.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Pages;

defined( 'ABSPATH' ) || exit;

/**
 * Shared behaviour for every ProjectsFile Restaurant Ordering admin screen.
 *
 * A page declares its slug, titles and capability; the provider handles
 * registration, routing and chrome. Concrete pages therefore contain markup
 * and nothing else.
 */
abstract class AbstractPage {

	/**
	 * Menu slug for this page.
	 *
	 * @return string
	 */
	abstract public function slug(): string;

	/**
	 * Title shown in the browser tab and page header.
	 *
	 * @return string
	 */
	abstract public function page_title(): string;

	/**
	 * Render the page body.
	 *
	 * @return void
	 */
	abstract public function render(): void;

	/**
	 * Title shown in the admin menu.
	 *
	 * @return string
	 */
	public function menu_title(): string {
		return $this->page_title();
	}

	/**
	 * A one-line description shown under the page title.
	 *
	 * @return string
	 */
	public function description(): string {
		return '';
	}

	/**
	 * Capability required to view the page.
	 *
	 * @return string
	 */
	public function capability(): string {
		return 'projectsfile_access_admin';
	}

	/**
	 * Whether the page appears in the menu.
	 *
	 * @return bool
	 */
	public function show_in_menu(): bool {
		return true;
	}

	/**
	 * Whether the current user may view the page.
	 *
	 * @return bool
	 */
	public function can_view(): bool {
		return current_user_can( $this->capability() ) || current_user_can( 'manage_options' );
	}

	/**
	 * Actions rendered in the page header, right-aligned.
	 *
	 * Each entry: `label`, `url`, and optionally `style` (`primary`,
	 * `secondary`, `ghost`), `icon` and `target`.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function header_actions(): array {
		return array();
	}

	/**
	 * Tabs rendered below the page header.
	 *
	 * Each entry: `label`, `url`, `active` and optionally `count`.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function tabs(): array {
		return array();
	}

	/**
	 * Register hooks this page needs, e.g. form handlers.
	 *
	 * @return void
	 */
	public function register(): void {}

	/**
	 * A URL to this page, with optional extra query arguments.
	 *
	 * @param array<string, string|int> $args Extra query arguments.
	 * @return string
	 */
	protected function url( array $args = array() ): string {
		return add_query_arg(
			array_merge( array( 'page' => $this->slug() ), $args ),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * The current value of a query argument.
	 *
	 * @param string $key     Query key.
	 * @param string $default Fallback.
	 * @return string
	 */
	protected function query( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state.
		if ( ! isset( $_GET[ $key ] ) ) {
			return $default;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) );
	}
}
