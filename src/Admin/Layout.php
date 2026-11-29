<?php
/**
 * Admin UI components.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin;

use ProjectsFile\Admin\Pages\AbstractPage;
use ProjectsFile\License\Features;
use ProjectsFile\License\LicenseManager;
use ProjectsFile\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * The markup half of ProjectsFile Restaurant Ordering's design system.
 *
 * Every screen is assembled from these primitives rather than hand-written
 * markup, so a change to the card or the status pill lands everywhere at
 * once, and no screen quietly drifts into looking like a different product.
 *
 * All methods echo escaped output.
 */
final class Layout {

	/**
	 * Whether the viewer can open the License (or Get Pro) screen.
	 *
	 * @return bool
	 */
	public static function can_manage_license(): bool {
		return current_user_can( 'projectsfile_manage_settings' ) || current_user_can( 'manage_options' );
	}

	/**
	 * Render the page header: title, description, license badge, actions, tabs.
	 *
	 * @param AbstractPage $page The current page.
	 * @return void
	 */
	public static function header( AbstractPage $page ): void {
		$license = Plugin::instance()->get( LicenseManager::class );
		$status  = $license->status();
		?>
		<header class="projectsfile-header">
			<div class="projectsfile-header__bar">
				<div class="projectsfile-header__identity">
					<span class="projectsfile-header__mark" aria-hidden="true">
						<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
							<path d="M4 3v6a3 3 0 0 0 3 3 3 3 0 0 0 3-3V3"/>
							<path d="M7 12v9"/>
							<path d="M17 3c1.7 0 3 2.7 3 6 0 2.5-.8 4.4-2 5v7"/>
						</svg>
					</span>
					<div>
						<h1 class="projectsfile-header__title"><?php echo esc_html( $page->page_title() ); ?></h1>
						<?php if ( '' !== $page->description() ) : ?>
							<p class="projectsfile-header__description"><?php echo esc_html( $page->description() ); ?></p>
						<?php endif; ?>
					</div>
				</div>

				<div class="projectsfile-header__actions">
					<?php // The plan badge links to the License screen; only show it to people who can open it. ?>
					<?php if ( ! self::can_manage_license() ) : ?>
					<?php elseif ( \ProjectsFile\Plugin::is_pro_edition() ) : ?>
						<a
							class="projectsfile-badge projectsfile-badge--<?php echo esc_attr( $status->tone() ); ?>"
							href="<?php echo esc_url( \ProjectsFile\Plugin::license_url() ); ?>"
							title="<?php echo esc_attr( $status->message() ); ?>"
						>
							<span class="projectsfile-badge__dot" aria-hidden="true"></span>
							<?php echo esc_html( \ProjectsFile\Plugin::plan_label() ); ?>
						</a>
					<?php else : ?>
						<a
							class="projectsfile-badge projectsfile-badge--neutral"
							href="<?php echo esc_url( \ProjectsFile\Plugin::license_url() ); ?>"
							title="<?php esc_attr_e( 'See what ProjectsFile Restaurant Ordering Pro adds', 'projectsfile-restaurant-ordering' ); ?>"
						>
							<span class="projectsfile-badge__dot" aria-hidden="true"></span>
							<?php echo esc_html( \ProjectsFile\Plugin::plan_label() ); ?>
						</a>
					<?php endif; ?>

					<?php foreach ( $page->header_actions() as $action ) : ?>
						<a
							class="projectsfile-button projectsfile-button--<?php echo esc_attr( $action['style'] ?? 'secondary' ); ?>"
							href="<?php echo esc_url( $action['url'] ?? '#' ); ?>"
							<?php if ( ! empty( $action['target'] ) ) : ?>
								target="<?php echo esc_attr( $action['target'] ); ?>" rel="noopener"
							<?php endif; ?>
						>
							<?php echo esc_html( $action['label'] ?? '' ); ?>
						</a>
					<?php endforeach; ?>
				</div>
			</div>

			<?php
			$tabs = $page->tabs();

			if ( ! empty( $tabs ) ) :
				?>
				<nav class="projectsfile-tabs" aria-label="<?php esc_attr_e( 'Sections', 'projectsfile-restaurant-ordering' ); ?>">
					<?php foreach ( $tabs as $tab ) : ?>
						<a
							class="projectsfile-tab<?php echo ! empty( $tab['active'] ) ? ' is-active' : ''; ?>"
							href="<?php echo esc_url( (string) ( $tab['url'] ?? '#' ) ); ?>"
							<?php echo ! empty( $tab['active'] ) ? 'aria-current="page"' : ''; ?>
						>
							<?php echo esc_html( (string) ( $tab['label'] ?? '' ) ); ?>
							<?php if ( isset( $tab['count'] ) && (int) $tab['count'] > 0 ) : ?>
								<span class="projectsfile-tab__count"><?php echo esc_html( number_format_i18n( (int) $tab['count'] ) ); ?></span>
							<?php endif; ?>
						</a>
					<?php endforeach; ?>
				</nav>
			<?php endif; ?>
		</header>
		<?php
	}

	/**
	 * Open a card.
	 *
	 * @param string $title    Card title. Empty for a headerless card.
	 * @param string $subtitle Optional subtitle.
	 * @param string $classes  Extra CSS classes.
	 * @return void
	 */
	public static function card_open( string $title = '', string $subtitle = '', string $classes = '' ): void {
		printf( '<section class="projectsfile-card %s">', esc_attr( $classes ) );

		if ( '' !== $title ) {
			echo '<header class="projectsfile-card__header">';
			printf( '<h2 class="projectsfile-card__title">%s</h2>', esc_html( $title ) );

			if ( '' !== $subtitle ) {
				printf( '<p class="projectsfile-card__subtitle">%s</p>', esc_html( $subtitle ) );
			}

			echo '</header>';
		}

		echo '<div class="projectsfile-card__body">';
	}

	/**
	 * Close a card.
	 *
	 * @return void
	 */
	public static function card_close(): void {
		echo '</div></section>';
	}

	/**
	 * A statistic tile.
	 *
	 * @param string      $label Metric name.
	 * @param string      $value The number, pre-formatted.
	 * @param string      $delta Optional change indicator, e.g. `+12%`.
	 * @param string      $tone  `neutral`, `success`, `warning` or `danger`.
	 * @param string|null $hint  Optional secondary line.
	 * @return void
	 */
	public static function stat( string $label, string $value, string $delta = '', string $tone = 'neutral', ?string $hint = null ): void {
		?>
		<div class="projectsfile-stat projectsfile-stat--<?php echo esc_attr( $tone ); ?>">
			<span class="projectsfile-stat__label"><?php echo esc_html( $label ); ?></span>
			<strong class="projectsfile-stat__value"><?php echo esc_html( $value ); ?></strong>
			<?php if ( '' !== $delta ) : ?>
				<span class="projectsfile-stat__delta"><?php echo esc_html( $delta ); ?></span>
			<?php endif; ?>
			<?php if ( null !== $hint && '' !== $hint ) : ?>
				<span class="projectsfile-stat__hint"><?php echo esc_html( $hint ); ?></span>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * A status pill.
	 *
	 * @param string $label Text.
	 * @param string $tone  `neutral`, `info`, `success`, `warning` or `danger`.
	 * @return void
	 */
	public static function pill( string $label, string $tone = 'neutral' ): void {
		printf(
			'<span class="projectsfile-pill projectsfile-pill--%1$s">%2$s</span>',
			esc_attr( $tone ),
			esc_html( $label )
		);
	}

	/**
	 * An empty state.
	 *
	 * @param string $title   Headline.
	 * @param string $message Explanation.
	 * @param string $action  Optional button label.
	 * @param string $url     Optional button URL.
	 * @return void
	 */
	public static function empty_state( string $title, string $message, string $action = '', string $url = '' ): void {
		?>
		<div class="projectsfile-empty">
			<div class="projectsfile-empty__icon" aria-hidden="true">
				<svg viewBox="0 0 24 24" width="40" height="40" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round">
					<circle cx="12" cy="12" r="9"/>
					<path d="M8 13.5a4.5 4.5 0 0 0 8 0"/>
					<path d="M9 9h.01M15 9h.01"/>
				</svg>
			</div>
			<h3 class="projectsfile-empty__title"><?php echo esc_html( $title ); ?></h3>
			<p class="projectsfile-empty__message"><?php echo esc_html( $message ); ?></p>
			<?php if ( '' !== $action && '' !== $url ) : ?>
				<a class="projectsfile-button projectsfile-button--primary" href="<?php echo esc_url( $url ); ?>">
					<?php echo esc_html( $action ); ?>
				</a>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Open a loading region.
	 *
	 * The label is announced once, so a screen reader says "loading orders"
	 * rather than reading out a wall of empty boxes. Everything inside is
	 * hidden from the accessibility tree for the same reason.
	 *
	 * @param string $label What is being loaded, e.g. `Loading orders`.
	 * @return void
	 */
	private static function loading_open( string $label ): void {
		printf(
			'<div class="projectsfile-loading" role="status" aria-busy="true" aria-live="polite">
				<span class="screen-reader-text">%s</span>',
			esc_html( $label )
		);
	}

	/**
	 * Close a loading region.
	 *
	 * @return void
	 */
	private static function loading_close(): void {
		echo '</div>';
	}

	/**
	 * A placeholder shaped like a table, inside a card.
	 *
	 * Rendered by the server so the screen has the right shape before a line
	 * of JavaScript runs. A card that is empty until a fetch resolves reads
	 * as a broken page for as long as the network takes.
	 *
	 * @param string $label   Announced while loading.
	 * @param int    $rows    How many rows to suggest.
	 * @param bool   $heading Whether to draw a card header too.
	 * @return void
	 */
	public static function skeleton_table( string $label = '', int $rows = 6, bool $heading = true ): void {
		$rows = max( 1, min( 12, $rows ) );

		self::loading_open( '' !== $label ? $label : __( 'Loading', 'projectsfile-restaurant-ordering' ) );

		echo '<div class="projectsfile-card" aria-hidden="true">';

		if ( $heading ) {
			echo '<div class="projectsfile-loading__head">';
			echo '<span class="projectsfile-skeleton projectsfile-skeleton--title" style="width:180px"></span>';
			echo '<span class="projectsfile-skeleton projectsfile-skeleton--pill"></span>';
			echo '</div>';
		}

		echo '<div class="projectsfile-loading__rows">';

		// The widths cycle rather than repeat, so the block reads as content
		// of differing lengths instead of a grid of identical bars.
		$widths = array( 'w90', 'w70', 'w55', 'w40' );

		for ( $row = 0; $row < $rows; $row++ ) {
			echo '<div class="projectsfile-loading__row">';

			for ( $cell = 0; $cell < 4; $cell++ ) {
				printf(
					'<span class="projectsfile-skeleton projectsfile-skeleton--%1$s projectsfile-skeleton--%2$s"></span>',
					0 === $cell ? 'strong' : 'text',
					esc_attr( $widths[ ( $row + $cell ) % 4 ] )
				);
			}

			echo '</div>';
		}

		echo '</div></div>';

		self::loading_close();
	}

	/**
	 * A row of placeholder stat tiles.
	 *
	 * @param string $label Announced while loading.
	 * @param int    $count How many tiles.
	 * @return void
	 */
	public static function skeleton_stats( string $label = '', int $count = 4 ): void {
		$count = max( 1, min( 8, $count ) );

		self::loading_open( '' !== $label ? $label : __( 'Loading', 'projectsfile-restaurant-ordering' ) );

		echo '<div class="projectsfile-loading__grid" aria-hidden="true">';

		for ( $i = 0; $i < $count; $i++ ) {
			echo '<span class="projectsfile-skeleton projectsfile-skeleton--stat"></span>';
		}

		echo '</div>';

		self::loading_close();
	}

	/**
	 * A board of placeholder tickets, for the kitchen screen.
	 *
	 * @param string $label Announced while loading.
	 * @param int    $count How many tickets.
	 * @return void
	 */
	public static function skeleton_board( string $label = '', int $count = 4 ): void {
		$count = max( 1, min( 12, $count ) );

		self::loading_open( '' !== $label ? $label : __( 'Loading', 'projectsfile-restaurant-ordering' ) );

		echo '<div class="projectsfile-loading__board" aria-hidden="true">';

		for ( $i = 0; $i < $count; $i++ ) {
			echo '<span class="projectsfile-skeleton projectsfile-skeleton--ticket"></span>';
		}

		echo '</div>';

		self::loading_close();
	}

	/**
	 * A grid of small placeholder tiles, for a floor plan or a menu grid.
	 *
	 * @param string $label Announced while loading.
	 * @param int    $count How many tiles.
	 * @return void
	 */
	public static function skeleton_tiles( string $label = '', int $count = 10 ): void {
		$count = max( 1, min( 24, $count ) );

		self::loading_open( '' !== $label ? $label : __( 'Loading', 'projectsfile-restaurant-ordering' ) );

		echo '<div class="projectsfile-loading__tiles" aria-hidden="true">';

		for ( $i = 0; $i < $count; $i++ ) {
			echo '<span class="projectsfile-skeleton projectsfile-skeleton--block"></span>';
		}

		echo '</div>';

		self::loading_close();
	}

	/**
	 * An inline notice.
	 *
	 * @param string $message Body text; limited HTML is allowed.
	 * @param string $tone    `info`, `success`, `warning` or `danger`.
	 * @return void
	 */
	public static function notice( string $message, string $tone = 'info' ): void {
		printf(
			'<div class="projectsfile-notice projectsfile-notice--%1$s">%2$s</div>',
			esc_attr( $tone ),
			wp_kses(
				$message,
				array(
					'a'      => array(
						'href'   => array(),
						'target' => array(),
						'rel'    => array(),
					),
					'strong' => array(),
					'em'     => array(),
					'code'   => array(),
					'br'     => array(),
				)
			)
		);
	}

	/**
	 * The upgrade panel shown in place of a locked Pro feature.
	 *
	 * Written to explain what the feature does rather than merely blocking
	 * it: an owner who can see what they are missing can decide whether it
	 * is worth paying for. A bare "Pro only" wall just reads as a nag.
	 *
	 * @param string             $feature  Feature key from `Features`.
	 * @param string             $headline Optional headline override.
	 * @param array<int, string> $bullets  Selling points.
	 * @return void
	 */
	public static function pro_lock( string $feature, string $headline = '', array $bullets = array() ): void {
		$label = Features::label( $feature );

		$headline = '' !== $headline
			? $headline
			: sprintf(
				/* translators: %s: feature name. */
				__( '%s is part of ProjectsFile Restaurant Ordering Pro', 'projectsfile-restaurant-ordering' ),
				$label
			);
		?>
		<div class="projectsfile-lock">
			<div class="projectsfile-lock__badge">
				<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
					<rect x="4" y="10" width="16" height="10" rx="2"/>
					<path d="M8 10V7a4 4 0 0 1 8 0v3"/>
				</svg>
				<?php esc_html_e( 'Pro', 'projectsfile-restaurant-ordering' ); ?>
			</div>

			<h3 class="projectsfile-lock__title"><?php echo esc_html( $headline ); ?></h3>

			<?php if ( ! empty( $bullets ) ) : ?>
				<ul class="projectsfile-lock__list">
					<?php foreach ( $bullets as $bullet ) : ?>
						<li><?php echo esc_html( $bullet ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<div class="projectsfile-lock__actions">
				<?php if ( \ProjectsFile\Plugin::is_pro_edition() && self::can_manage_license() ) : ?>
					<a class="projectsfile-button projectsfile-button--primary" href="<?php echo esc_url( \ProjectsFile\Plugin::license_url() ); ?>">
						<?php esc_html_e( 'Enter a license key', 'projectsfile-restaurant-ordering' ); ?>
					</a>
				<?php endif; ?>
				<?php if ( \ProjectsFile\Plugin::is_pro_edition() ) : ?>
					<a class="projectsfile-button projectsfile-button--ghost" href="<?php echo esc_url( self::upgrade_url( $feature ) ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'See what Pro includes', 'projectsfile-restaurant-ordering' ); ?>
					</a>
				<?php elseif ( self::can_manage_license() ) : ?>
					<a class="projectsfile-button projectsfile-button--primary" href="<?php echo esc_url( \ProjectsFile\Plugin::license_url() ); ?>">
						<?php esc_html_e( 'See what Pro includes', 'projectsfile-restaurant-ordering' ); ?>
					</a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Open a definition-style settings row.
	 *
	 * @param string $label       Field label.
	 * @param string $description Help text below the label.
	 * @param string $for         `id` of the control this labels.
	 * @return void
	 */
	public static function field_open( string $label, string $description = '', string $for = '' ): void {
		echo '<div class="projectsfile-field">';
		echo '<div class="projectsfile-field__label">';

		if ( '' !== $for ) {
			printf( '<label for="%1$s">%2$s</label>', esc_attr( $for ), esc_html( $label ) );
		} else {
			printf( '<span class="projectsfile-field__label-text">%s</span>', esc_html( $label ) );
		}

		if ( '' !== $description ) {
			printf( '<p class="projectsfile-field__description">%s</p>', esc_html( $description ) );
		}

		echo '</div><div class="projectsfile-field__control">';
	}

	/**
	 * Close a settings row.
	 *
	 * @return void
	 */
	public static function field_close(): void {
		echo '</div></div>';
	}

	/**
	 * The marketing URL for a feature.
	 *
	 * @param string $feature Feature key.
	 * @return string
	 */
	public static function upgrade_url( string $feature = '' ): string {
		// Where Pro is sold. This was once a placeholder domain ProjectsFile Restaurant Ordering never owned.
		$url = 'https://projectsfile.com/restaurant-ordering/';

		if ( '' !== $feature ) {
			$url = add_query_arg( 'feature', $feature, $url );
		}

		/**
		 * Filter the upgrade URL.
		 *
		 * White-label installs point this at the reseller's own pricing page.
		 *
		 * @since 1.0.0
		 *
		 * @param string $url     The upgrade URL.
		 * @param string $feature The feature that prompted the upgrade.
		 */
		return (string) apply_filters( 'projectsfile_upgrade_url', $url, $feature );
	}
}
