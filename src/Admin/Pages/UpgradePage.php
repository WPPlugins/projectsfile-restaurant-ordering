<?php
/**
 * What ProjectsFile Restaurant Ordering Pro adds, for the free edition.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Pages;

use ProjectsFile\Admin\Layout;

defined( 'ABSPATH' ) || exit;

/**
 * A plain description of ProjectsFile Restaurant Ordering Pro, with a link to where it is sold.
 *
 * Registered only in the free WordPress.org edition, which has no License
 * screen. Nothing here is locked or switched off: it describes a separate
 * plugin, and every free feature keeps working whether or not anyone buys it.
 */
final class UpgradePage extends AbstractPage {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'projectsfile-upgrade';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function page_title(): string {
		return __( 'ProjectsFile Restaurant Ordering Pro', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function menu_title(): string {
		return __( 'Get Pro', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'For restaurants that also run tables, a kitchen or a delivery fleet. Sold separately.', 'projectsfile-restaurant-ordering' );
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
	 * @return array<int, array<string, string>>
	 */
	public function header_actions(): array {
		return array(
			array(
				'label'  => __( 'Get ProjectsFile Restaurant Ordering Pro', 'projectsfile-restaurant-ordering' ),
				'url'    => Layout::upgrade_url(),
				'style'  => 'primary',
				'target' => '_blank',
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function render(): void {
		Layout::notice(
			esc_html__( 'Everything you use today stays free and keeps working. ProjectsFile Restaurant Ordering Pro is a separate plugin that replaces this one and keeps your menu, orders and settings.', 'projectsfile-restaurant-ordering' ),
			'info'
		);

		echo '<div class="projectsfile-grid projectsfile-grid--thirds">';

		foreach ( $this->groups() as $group ) {
			Layout::card_open( $group['title'], $group['subtitle'] );

			echo '<ul class="projectsfile-lock__list">';

			foreach ( $group['items'] as $item ) {
				printf( '<li>%s</li>', esc_html( $item ) );
			}

			echo '</ul>';

			Layout::card_close();
		}

		echo '</div>';

		?>
		<div class="projectsfile-lock">
			<h3 class="projectsfile-lock__title"><?php esc_html_e( 'Buy ProjectsFile Restaurant Ordering Pro from projectsfile.com', 'projectsfile-restaurant-ordering' ); ?></h3>
			<ul class="projectsfile-lock__list">
				<li><?php esc_html_e( 'Buy a licence on projectsfile.com and download ProjectsFile Restaurant Ordering Pro.', 'projectsfile-restaurant-ordering' ); ?></li>
				<li><?php esc_html_e( 'Upload it under Plugins → Add New → Upload Plugin, and choose “Replace current with uploaded”.', 'projectsfile-restaurant-ordering' ); ?></li>
				<li><?php esc_html_e( 'Enter your licence key under Restaurant → License. Your menu, orders and settings carry straight over.', 'projectsfile-restaurant-ordering' ); ?></li>
			</ul>
			<div class="projectsfile-lock__actions">
				<a class="projectsfile-button projectsfile-button--primary" href="<?php echo esc_url( Layout::upgrade_url() ); ?>" target="_blank" rel="noopener">
					<?php esc_html_e( 'Get ProjectsFile Restaurant Ordering Pro', 'projectsfile-restaurant-ordering' ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * What Pro adds, grouped by the part of the restaurant it serves.
	 *
	 * Kept to what Pro actually ships, in the same words as the free readme.
	 *
	 * @return array<int, array{title: string, subtitle: string, items: array<int, string>}>
	 */
	private function groups(): array {
		return array(
			array(
				'title'    => __( 'In the restaurant', 'projectsfile-restaurant-ordering' ),
				'subtitle' => __( 'Tables, the till and the kitchen.', 'projectsfile-restaurant-ordering' ),
				'items'    => array(
					__( 'A kitchen display: a live ticket board for any tablet, with sound alerts.', 'projectsfile-restaurant-ordering' ),
					__( 'A till (point of sale) for counter and phone orders.', 'projectsfile-restaurant-ordering' ),
					__( 'Table QR ordering: guests order and pay from their table.', 'projectsfile-restaurant-ordering' ),
					__( 'A live floor plan of your tables.', 'projectsfile-restaurant-ordering' ),
					__( 'Table bookings and a waitlist.', 'projectsfile-restaurant-ordering' ),
					__( 'Automatic printing of kitchen tickets.', 'projectsfile-restaurant-ordering' ),
				),
			),
			array(
				'title'    => __( 'On the road', 'projectsfile-restaurant-ordering' ),
				'subtitle' => __( 'For restaurants with their own drivers.', 'projectsfile-restaurant-ordering' ),
				'items'    => array(
					__( 'Delivery dispatch: assign orders to drivers.', 'projectsfile-restaurant-ordering' ),
					__( 'SMS updates to customers as their order moves.', 'projectsfile-restaurant-ordering' ),
					__( 'Multiple locations, each with its own hours and delivery area.', 'projectsfile-restaurant-ordering' ),
					__( 'A location finder that sends a customer to the right branch.', 'projectsfile-restaurant-ordering' ),
				),
			),
			array(
				'title'    => __( 'Growing the business', 'projectsfile-restaurant-ordering' ),
				'subtitle' => __( 'Bring customers back, and see what sells.', 'projectsfile-restaurant-ordering' ),
				'items'    => array(
					__( 'Loyalty points customers earn and spend at checkout.', 'projectsfile-restaurant-ordering' ),
					__( 'Combos and meal deals.', 'projectsfile-restaurant-ordering' ),
					__( 'Sales reports: best sellers, busy hours and order values.', 'projectsfile-restaurant-ordering' ),
					__( 'Tipping at checkout.', 'projectsfile-restaurant-ordering' ),
				),
			),
		);
	}
}
