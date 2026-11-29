<?php
/**
 * Template loading.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Renders templates with theme overrides.
 *
 * Resolution order for `frontend/menu-item.php`:
 *
 *   1. `wp-content/themes/child/projectsfile/frontend/menu-item.php`
 *   2. `wp-content/themes/parent/projectsfile/frontend/menu-item.php`
 *   3. A path registered by a module (so modules ship their own templates)
 *   4. `projectsfile/templates/frontend/menu-item.php`
 *
 * The theme always wins, which is what an agency customising a client's
 * restaurant site expects.
 */
final class Template {

	/**
	 * Extra base paths registered by modules, in search order.
	 *
	 * @var array<int, string>
	 */
	private static array $paths = array();

	/**
	 * Register an additional directory to search before the plugin default.
	 *
	 * @param string $path Absolute directory path.
	 * @return void
	 */
	public static function register_path( string $path ): void {
		$path = trailingslashit( $path );

		if ( ! in_array( $path, self::$paths, true ) ) {
			self::$paths[] = $path;
		}
	}

	/**
	 * Locate a template file.
	 *
	 * @param string $template Relative path, e.g. `frontend/cart.php`.
	 * @return string|null Absolute path, or null when not found anywhere.
	 */
	public static function locate( string $template ): ?string {
		$template = ltrim( $template, '/' );

		if ( ! str_ends_with( $template, '.php' ) ) {
			$template .= '.php';
		}

		// Reject traversal before it reaches the filesystem.
		if ( str_contains( $template, '..' ) ) {
			return null;
		}

		/**
		 * Filter the theme subdirectory ProjectsFile Restaurant Ordering templates are overridden from.
		 *
		 * @since 1.0.0
		 *
		 * @param string $directory Directory name inside the theme.
		 */
		$theme_directory = (string) apply_filters( 'projectsfile_theme_template_directory', 'projectsfile' );

		$theme_override = locate_template(
			array(
				trailingslashit( $theme_directory ) . $template,
			)
		);

		if ( $theme_override ) {
			return $theme_override;
		}

		foreach ( self::$paths as $path ) {
			if ( is_readable( $path . $template ) ) {
				return $path . $template;
			}
		}

		$default = PROJECTSFILE_TEMPLATES_PATH . $template;

		return is_readable( $default ) ? $default : null;
	}

	/**
	 * Render a template to a string.
	 *
	 * @param string               $template Relative path.
	 * @param array<string, mixed> $data     Variables extracted into scope.
	 * @return string Empty string when the template is missing.
	 */
	public static function render( string $template, array $data = array() ): string {
		$file = self::locate( $template );

		if ( null === $file ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				return sprintf(
					'<!-- ProjectsFile Restaurant Ordering: template "%s" not found -->',
					esc_html( $template )
				);
			}

			return '';
		}

		/**
		 * Filter the data passed to a ProjectsFile Restaurant Ordering template.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $data     Template variables.
		 * @param string               $template Relative template path.
		 */
		$data = (array) apply_filters( 'projectsfile_template_data', $data, $template );

		ob_start();

		( static function ( string $projectsfile_template_file, array $projectsfile_template_data ): void {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Deliberate: this is the template scope.
			extract( $projectsfile_template_data, EXTR_SKIP );

			include $projectsfile_template_file;
		} )( $file, $data );

		return (string) ob_get_clean();
	}

	/**
	 * Render a template straight to output.
	 *
	 * The template is responsible for escaping its own output.
	 *
	 * @param string               $template Relative path.
	 * @param array<string, mixed> $data     Variables extracted into scope.
	 * @return void
	 */
	public static function output( string $template, array $data = array() ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Templates escape their own output.
		echo self::render( $template, $data );
	}

	/**
	 * Whether a template can be resolved.
	 *
	 * @param string $template Relative path.
	 * @return bool
	 */
	public static function exists( string $template ): bool {
		return null !== self::locate( $template );
	}
}
