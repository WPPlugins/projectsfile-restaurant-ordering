<?php
/**
 * Order tracking lookup.
 *
 * Copy to `yourtheme/projectsfile/frontend/tracking-form.php` to customise.
 *
 * @package ProjectsFile
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.
?>
<form class="projectsfile-track-form" method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>">
	<label for="projectsfile-track-token">
		<?php esc_html_e( 'Enter the tracking code from your confirmation email', 'projectsfile-restaurant-ordering' ); ?>
	</label>

	<input
		type="text"
		id="projectsfile-track-token"
		name="projectsfile_track"
		required
		autocomplete="off"
		spellcheck="false"
	>

	<button type="submit" class="projectsfile-button projectsfile-button--primary">
		<?php esc_html_e( 'Track my order', 'projectsfile-restaurant-ordering' ); ?>
	</button>
</form>
