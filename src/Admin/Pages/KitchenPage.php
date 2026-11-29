<?php
/**
 * Kitchen display screen.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Pages;

use ProjectsFile\Admin\Layout;
use ProjectsFile\License\Features;

defined( 'ABSPATH' ) || exit;

/**
 * The kitchen display.
 *
 * A Pro feature, but the screen exists on every install: an unlicensed site
 * sees exactly what it would get, which sells the upgrade far better than a
 * hidden menu item ever could.
 *
 * The board itself is client-rendered and polls the REST API, because a
 * kitchen screen sits untouched for hours and must never need a refresh.
 */
final class KitchenPage extends AbstractPage {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'projectsfile-kitchen';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function page_title(): string {
		return __( 'Kitchen', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Live tickets, oldest first. Updates on its own — no need to refresh.', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function capability(): string {
		return 'projectsfile_view_kitchen';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<int, array<string, string>>
	 */
	public function header_actions(): array {
		// The full-screen route is served by the same module as the board.
		if ( ! self::board_available() ) {
			return array();
		}

		return array(
			array(
				'label' => __( 'Open full screen', 'projectsfile-restaurant-ordering' ),
				'url'   => add_query_arg( 'projectsfile_kds', '1', home_url( '/' ) ),
				'style' => 'secondary',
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
		/*
		 * The board is drawn by the module that also loads its script, so it
		 * can only appear where something will fill it. Drawn here instead,
		 * it showed a loading placeholder forever wherever that module was
		 * not running: in the free edition, and in Pro with it switched off.
		 */
		if ( self::board_available() ) {
			/**
			 * Draw the live kitchen board.
			 *
			 * @since 1.0.17
			 */
			do_action( 'projectsfile_kitchen_board' );

			return;
		}

		// Licensed, but the owner switched the module off under Features.
		if ( Features::enabled( 'kds' ) ) {
			Layout::card_open();
			Layout::empty_state(
				__( 'The kitchen display is switched off', 'projectsfile-restaurant-ordering' ),
				__( 'Turn on Kitchen Display System under Restaurant → Features to use this screen.', 'projectsfile-restaurant-ordering' ),
				__( 'Open Features', 'projectsfile-restaurant-ordering' ),
				admin_url( 'admin.php?page=projectsfile-modules' )
			);
			Layout::card_close();

			return;
		}

		Layout::pro_lock(
			'kds',
			__( 'Put a live ticket board in your kitchen', 'projectsfile-restaurant-ordering' ),
			array(
				__( 'Every open order on one screen, ordered by when it actually has to leave.', 'projectsfile-restaurant-ordering' ),
				__( 'Tickets change colour as they age, so a late order is impossible to miss.', 'projectsfile-restaurant-ordering' ),
				__( 'Bump individual items as each station finishes them.', 'projectsfile-restaurant-ordering' ),
				__( 'Runs on any tablet or old monitor with a browser — no extra hardware.', 'projectsfile-restaurant-ordering' ),
				__( 'Updates itself; nobody has to touch it during service.', 'projectsfile-restaurant-ordering' ),
			)
		);
	}

	/**
	 * Whether the module that draws and drives the board is running.
	 *
	 * @return bool
	 */
	public static function board_available(): bool {
		return (bool) has_action( 'projectsfile_kitchen_board' );
	}
}
