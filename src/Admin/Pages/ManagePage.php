<?php
/**
 * Manage screen.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Pages;

use ProjectsFile\Admin\Crud\ResourceRegistry;
use ProjectsFile\Admin\Layout;
use ProjectsFile\License\Features;

defined( 'ABSPATH' ) || exit;

/**
 * One screen hosting every editable resource, behind tabs.
 *
 * Eleven separate admin menu items would bury the things people use daily
 * under the things they configure once. Setup lives here; service lives on
 * the dashboard, the kitchen display and the floor plan.
 */
final class ManagePage extends AbstractPage {

	/**
	 * Registry.
	 *
	 * @var ResourceRegistry
	 */
	private ResourceRegistry $registry;

	/**
	 * Constructor.
	 *
	 * @param ResourceRegistry $registry Registry.
	 */
	public function __construct( ResourceRegistry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'projectsfile-manage';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function page_title(): string {
		$resource = $this->registry->get( $this->current() );

		return null === $resource
			? __( 'Manage', 'projectsfile-restaurant-ordering' )
			: $resource->labels()['plural'];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function menu_title(): string {
		return __( 'Manage', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		$resource = $this->registry->get( $this->current() );

		return null === $resource ? '' : $resource->description();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function capability(): string {
		return 'projectsfile_access_admin';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function tabs(): array {
		$current = $this->current();
		$tabs    = array();

		foreach ( $this->visible_resources() as $key => $resource ) {
			$tabs[] = array(
				'label'  => $resource->labels()['plural'],
				'url'    => $this->url( array( 'resource' => $key ) ),
				'active' => $key === $current,
			);
		}

		return $tabs;
	}

	/**
	 * The resource being edited.
	 *
	 * @return string
	 */
	private function current(): string {
		$requested = $this->query( 'resource' );
		$visible   = $this->visible_resources();

		if ( '' !== $requested && isset( $visible[ $requested ] ) ) {
			return $requested;
		}

		return (string) array_key_first( $visible );
	}

	/**
	 * Resources the current user may see.
	 *
	 * A tab the user cannot act on is noise, and clicking it only to be
	 * refused is worse than never seeing it.
	 *
	 * @return array<string, \ProjectsFile\Admin\Crud\Resource>
	 */
	private function visible_resources(): array {
		$gates = array(
			'tables'   => 'table_management',
			'shifts'   => 'reservations',
			'drivers'  => 'dispatch',
			'printers' => 'thermal_printing',
		);

		return array_filter(
			$this->registry->all(),
			static function ( $resource, $key ) use ( $gates ): bool {
				if ( ! $resource->can_edit() ) {
					return false;
				}

				return ! isset( $gates[ $key ] ) || Features::enabled( $gates[ $key ] );
			},
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function render(): void {
		$resources = $this->visible_resources();

		if ( empty( $resources ) ) {
			Layout::card_open();
			Layout::empty_state(
				__( 'Nothing to manage', 'projectsfile-restaurant-ordering' ),
				__( 'Your account does not have permission to change any settings here.', 'projectsfile-restaurant-ordering' )
			);
			Layout::card_close();

			return;
		}

		$key = $this->current();
		?>
		<div
			class="projectsfile-crud"
			data-projectsfile-crud
			data-resource="<?php echo esc_attr( $key ); ?>"
		>
			<?php
			Layout::skeleton_table(
				sprintf(
					/* translators: %s: plural resource name, e.g. locations. */
					__( 'Loading %s', 'projectsfile-restaurant-ordering' ),
					strtolower( $resources[ $key ]->labels()['plural'] )
				)
			);
			?>
		</div>
		<?php
	}
}
