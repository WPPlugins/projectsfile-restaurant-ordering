<?php
/**
 * Modules screen.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Pages;

use ProjectsFile\Admin\Layout;
use ProjectsFile\License\Features;
use ProjectsFile\License\LicenseManager;
use ProjectsFile\License\LicenseStatus;
use ProjectsFile\Modules\ModuleInterface;
use ProjectsFile\Modules\ModuleRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Turn individual features on and off.
 *
 * A restaurant that never delivers should not carry dispatch code, and a
 * site owner debugging a conflict needs a way to isolate one feature without
 * deactivating the whole plugin. Locked Pro modules stay listed rather than
 * hidden, so the upgrade path is discoverable instead of a mystery.
 */
final class ModulesPage extends AbstractPage {

	/**
	 * Registry.
	 *
	 * @var ModuleRegistry
	 */
	private ModuleRegistry $modules;

	/**
	 * License.
	 *
	 * @var LicenseManager
	 */
	private LicenseManager $license;

	/**
	 * Constructor.
	 *
	 * @param ModuleRegistry $modules Registry.
	 * @param LicenseManager $license License.
	 */
	public function __construct( ModuleRegistry $modules, LicenseManager $license ) {
		$this->modules = $modules;
		$this->license = $license;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'projectsfile-modules';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function page_title(): string {
		return __( 'Features', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Switch off anything you do not use. Disabled features load no code at all.', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function capability(): string {
		return 'projectsfile_manage_settings';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_projectsfile_modules', array( $this, 'handle_post' ) );
	}

	/**
	 * Save the enabled/disabled selection.
	 *
	 * @return void
	 */
	public function handle_post(): void {
		if ( ! current_user_can( $this->capability() ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change features.', 'projectsfile-restaurant-ordering' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'projectsfile_modules' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised per element below.
		$enabled = isset( $_POST['modules'] ) ? (array) wp_unslash( $_POST['modules'] ) : array();
		$enabled = array_map( 'sanitize_key', $enabled );

		foreach ( $this->modules->all() as $slug => $module ) {
			if ( ! $module->is_optional() ) {
				continue;
			}

			$this->modules->set_enabled( $slug, in_array( $slug, $enabled, true ) );
		}

		wp_safe_redirect( add_query_arg( 'updated', '1', $this->url() ) );
		exit;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function render(): void {
		if ( '1' === $this->query( 'updated' ) ) {
			Layout::notice( esc_html__( 'Features updated.', 'projectsfile-restaurant-ordering' ), 'success' );
		}

		$modules  = $this->modules->all();
		$disabled = $this->modules->disabled_slugs();

		if ( empty( $modules ) ) {
			Layout::card_open();
			Layout::empty_state(
				__( 'No features found', 'projectsfile-restaurant-ordering' ),
				__( 'ProjectsFile Restaurant Ordering could not find any feature modules. Try reinstalling the plugin.', 'projectsfile-restaurant-ordering' )
			);
			Layout::card_close();

			return;
		}

		// Group so the free set reads as a complete product, not leftovers.
		$core = array();
		$pro  = array();

		foreach ( $modules as $slug => $module ) {
			$feature = $module->feature();

			if ( '' === $feature || LicenseStatus::TIER_CORE === Features::required_tier( $feature ) ) {
				$core[ $slug ] = $module;
			} else {
				$pro[ $slug ] = $module;
			}
		}

		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'projectsfile_modules' ); ?>
			<input type="hidden" name="action" value="projectsfile_modules">

			<?php
			$this->render_group( __( 'Included in Core', 'projectsfile-restaurant-ordering' ), '', $core, $disabled );

			$this->render_group(
				__( 'ProjectsFile Restaurant Ordering Pro', 'projectsfile-restaurant-ordering' ),
				$this->license->is_pro()
					? __( 'Unlocked by your license.', 'projectsfile-restaurant-ordering' )
					: __( 'Locked. Activate a license to switch these on.', 'projectsfile-restaurant-ordering' ),
				$pro,
				$disabled
			);
			?>

			<div class="projectsfile-row projectsfile-row--end">
				<button type="submit" class="projectsfile-button projectsfile-button--primary">
					<?php esc_html_e( 'Save changes', 'projectsfile-restaurant-ordering' ); ?>
				</button>
			</div>
		</form>
		<?php
	}

	/**
	 * Render one group of modules.
	 *
	 * @param string                         $title    Group title.
	 * @param string                         $subtitle Group subtitle.
	 * @param array<string, ModuleInterface> $modules  Modules in the group.
	 * @param array<int, string>             $disabled Slugs switched off.
	 * @return void
	 */
	private function render_group( string $title, string $subtitle, array $modules, array $disabled ): void {
		if ( empty( $modules ) ) {
			return;
		}

		Layout::card_open( $title, $subtitle, 'projectsfile-card--modules' );

		echo '<div class="projectsfile-card__body--flush">';

		foreach ( $modules as $slug => $module ) {
			$feature   = $module->feature();
			$entitled  = '' === $feature || Features::enabled( $feature );
			$is_on     = $entitled && ! in_array( $slug, $disabled, true );
			$locked    = ! $entitled;
			$mandatory = ! $module->is_optional();

			?>
			<div class="projectsfile-module">
				<div>
					<h3 class="projectsfile-module__name">
						<?php echo esc_html( $module->name() ); ?>

						<?php if ( $locked ) : ?>
							<span class="projectsfile-pill"><?php esc_html_e( 'Pro', 'projectsfile-restaurant-ordering' ); ?></span>
						<?php elseif ( $mandatory ) : ?>
							<span class="projectsfile-pill projectsfile-pill--info"><?php esc_html_e( 'Always on', 'projectsfile-restaurant-ordering' ); ?></span>
						<?php elseif ( $this->modules->is_booted( $slug ) ) : ?>
							<span class="projectsfile-pill projectsfile-pill--success"><?php esc_html_e( 'Running', 'projectsfile-restaurant-ordering' ); ?></span>
						<?php endif; ?>
					</h3>

					<p class="projectsfile-module__description"><?php echo esc_html( $module->description() ); ?></p>
				</div>

				<div class="projectsfile-module__control">
					<?php if ( $locked ) : ?>
						<a class="projectsfile-button projectsfile-button--secondary" href="<?php echo esc_url( \ProjectsFile\Plugin::license_url() ); ?>">
							<?php esc_html_e( 'Unlock', 'projectsfile-restaurant-ordering' ); ?>
						</a>
					<?php else : ?>
						<label class="projectsfile-toggle">
							<span class="projectsfile-sr-only">
								<?php
								printf(
									/* translators: %s: feature name. */
									esc_html__( 'Enable %s', 'projectsfile-restaurant-ordering' ),
									esc_html( $module->name() )
								);
								?>
							</span>
							<input
								type="checkbox"
								name="modules[]"
								value="<?php echo esc_attr( $slug ); ?>"
								<?php checked( $is_on ); ?>
								<?php disabled( $mandatory ); ?>
							>
							<span class="projectsfile-toggle__track"></span>
						</label>

						<?php if ( $mandatory ) : ?>
							<input type="hidden" name="modules[]" value="<?php echo esc_attr( $slug ); ?>">
						<?php endif; ?>
					<?php endif; ?>
				</div>
			</div>
			<?php
		}

		echo '</div>';

		Layout::card_close();
	}
}
