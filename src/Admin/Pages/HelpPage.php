<?php
/**
 * Help screen.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Pages;

use ProjectsFile\Admin\Layout;
use ProjectsFile\Database\Installer;
use ProjectsFile\Database\Schema;
use ProjectsFile\Domain\Menu\PostTypes;
use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Frontend\StorefrontPages;
use ProjectsFile\License\Features;
use ProjectsFile\License\LicenseManager;
use ProjectsFile\Payments\GatewayRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Setup guidance and reference.
 *
 * The getting-started checklist is **live**: each step queries the site and
 * reports whether it is actually done. A static list of instructions cannot
 * tell someone which step they are stuck on, and "I followed the guide but it
 * does not work" is the most expensive support ticket there is.
 */
final class HelpPage extends AbstractPage {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * License.
	 *
	 * @var LicenseManager
	 */
	private LicenseManager $license;

	/**
	 * Gateways.
	 *
	 * @var GatewayRegistry
	 */
	private GatewayRegistry $gateways;

	/**
	 * The storefront pages.
	 *
	 * @var StorefrontPages
	 */
	private StorefrontPages $pages;

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Settings.
	 * @param LicenseManager  $license  License.
	 * @param GatewayRegistry $gateways Gateways.
	 * @param StorefrontPages $pages    The storefront pages.
	 */
	public function __construct( Settings $settings, LicenseManager $license, GatewayRegistry $gateways, StorefrontPages $pages ) {
		$this->settings = $settings;
		$this->license  = $license;
		$this->gateways = $gateways;
		$this->pages    = $pages;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'projectsfile-help';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function page_title(): string {
		return __( 'Help', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Setting up, shortcodes, staff accounts and what to try when something looks wrong.', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function tabs(): array {
		$current = $this->current_tab();

		$tabs = array(
			'start'     => __( 'Getting started', 'projectsfile-restaurant-ordering' ),
			'shortcuts' => __( 'Shortcodes & blocks', 'projectsfile-restaurant-ordering' ),
			'staff'     => __( 'Staff & roles', 'projectsfile-restaurant-ordering' ),
			'fixing'    => __( 'Troubleshooting', 'projectsfile-restaurant-ordering' ),
			'developers'=> __( 'Developers', 'projectsfile-restaurant-ordering' ),
		);

		if ( ! $this->can_setup() ) {
			// The setup checklist links to screens only an owner can open.
			unset( $tabs['start'] );
		}

		$out = array();

		foreach ( $tabs as $key => $label ) {
			$out[] = array(
				'label'  => $label,
				'url'    => $this->url( array( 'tab' => $key ) ),
				'active' => $key === $current,
			);
		}

		return $out;
	}

	/**
	 * The tab being viewed.
	 *
	 * @return string
	 */
	private function current_tab(): string {
		$home  = $this->can_setup() ? 'start' : 'staff';
		$tab   = $this->query( 'tab', $home );
		$valid = array( 'start', 'shortcuts', 'staff', 'fixing', 'developers' );

		if ( 'start' === $tab && ! $this->can_setup() ) {
			return $home;
		}

		return in_array( $tab, $valid, true ) ? $tab : $home;
	}

	/**
	 * Whether the viewer can act on setup steps (they link to Settings).
	 *
	 * @return bool
	 */
	private function can_setup(): bool {
		return current_user_can( 'projectsfile_manage_settings' ) || current_user_can( 'manage_options' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function render(): void {
		match ( $this->current_tab() ) {
			'shortcuts'  => $this->render_shortcuts(),
			'staff'      => $this->render_staff(),
			'fixing'     => $this->render_troubleshooting(),
			'developers' => $this->render_developers(),
			default      => $this->render_getting_started(),
		};
	}

	/* ---------------------------------------------------------------------
	 * Getting started
	 * ------------------------------------------------------------------ */

	/**
	 * The live setup checklist.
	 *
	 * @return void
	 */
	private function render_getting_started(): void {
		$steps = $this->setup_steps();

		$done  = count( array_filter( $steps, static fn( array $s ): bool => $s['done'] ) );
		$total = count( $steps );

		Layout::card_open(
			sprintf(
				/* translators: 1: completed steps, 2: total steps. */
				__( 'Setup — step %1$d of %2$d', 'projectsfile-restaurant-ordering' ),
				min( $done + 1, $total ),
				$total
			),
			__( 'Each step checks your site, so this shows what is genuinely still outstanding.', 'projectsfile-restaurant-ordering' )
		);

		echo '<div class="projectsfile-steps">';

		$index = 0;

		foreach ( $steps as $step ) {
			++$index;
			?>
			<div class="projectsfile-step<?php echo $step['done'] ? ' is-done' : ''; ?>">
				<div class="projectsfile-step__marker" aria-hidden="true">
					<?php echo $step['done'] ? '&#10003;' : esc_html( (string) $index ); ?>
				</div>

				<div class="projectsfile-step__body">
					<h3 class="projectsfile-step__title">
						<?php echo esc_html( $step['title'] ); ?>
						<?php if ( ! empty( $step['pro'] ) ) : ?>
							<span class="projectsfile-pill"><?php esc_html_e( 'Pro', 'projectsfile-restaurant-ordering' ); ?></span>
						<?php endif; ?>
					</h3>

					<p class="projectsfile-step__text"><?php echo esc_html( $step['text'] ); ?></p>

					<?php if ( ! empty( $step['detail'] ) ) : ?>
						<p class="projectsfile-subtle"><?php echo esc_html( $step['detail'] ); ?></p>
					<?php endif; ?>

					<?php if ( ! $step['done'] && ! empty( $step['action'] ) ) : ?>
						<a class="projectsfile-button projectsfile-button--<?php echo $step['done'] ? 'ghost' : 'primary'; ?>"
							href="<?php echo esc_url( (string) $step['url'] ); ?>">
							<?php echo esc_html( (string) $step['action'] ); ?>
						</a>
					<?php elseif ( ! empty( $step['action'] ) ) : ?>
						<a class="projectsfile-button projectsfile-button--ghost" href="<?php echo esc_url( (string) $step['url'] ); ?>">
							<?php echo esc_html( (string) $step['action'] ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>
			<?php
		}

		echo '</div>';

		if ( $done === $total ) {
			Layout::notice(
				esc_html__( 'Setup is complete. Place a test order yourself before you go live — it is the only way to know the whole chain works, including the confirmation email.', 'projectsfile-restaurant-ordering' ),
				'success'
			);
		}

		Layout::card_close();

		$this->render_first_order_tips();
	}

	/**
	 * The steps, each with a live completion check.
	 *
	 * Public because the Dashboard shows the same progress in summary. Two
	 * checklists computing "is setup done" separately is how one of them ends
	 * up lying — which is exactly what the Dashboard's copy used to do, with
	 * three of its four steps hardcoded as never finished.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function setup_steps(): array {
		$items = (int) ( wp_count_posts( PostTypes::ITEM )->publish ?? 0 );

		// wp_count_terms() returns a WP_Error if the taxonomy is not
		// registered yet; casting that to int would emit a warning.
		$counted    = wp_count_terms(
			array(
				'taxonomy'   => PostTypes::CATEGORY,
				'hide_empty' => false,
			)
		);
		$categories = is_wp_error( $counted ) ? 0 : (int) $counted;

		// Ordering works once the menu and checkout pages exist. The others
		// are welcome but optional, so they do not hold this step open.
		$pages_ready = empty( $this->pages->missing( true ) );

		$steps = array(
			array(
				'title'  => __( 'Set your currency and timezone', 'projectsfile-restaurant-ordering' ),
				'text'   => __( 'Everything else depends on these: prices, opening hours, time slots and every report.', 'projectsfile-restaurant-ordering' ),
				'detail' => sprintf(
					/* translators: 1: currency code, 2: timezone. */
					__( 'Currently %1$s, %2$s.', 'projectsfile-restaurant-ordering' ),
					\ProjectsFile\Support\Money::store_currency(),
					\ProjectsFile\Support\Dates::timezone()->getName()
				),
				'done'   => ! get_option( Installer::ONBOARDING_OPTION ),
				'action' => __( 'Open settings', 'projectsfile-restaurant-ordering' ),
				'url'    => admin_url( 'admin.php?page=projectsfile-settings&tab=general' ),
			),
			array(
				'title'  => __( 'Add your menu categories', 'projectsfile-restaurant-ordering' ),
				'text'   => __( 'Starters, Mains, Sides, Drinks. Categories are what the menu groups dishes under.', 'projectsfile-restaurant-ordering' ),
				'detail' => $categories > 0
					? sprintf(
						/* translators: %d: number of categories. */
						_n( '%d category created.', '%d categories created.', $categories, 'projectsfile-restaurant-ordering' ),
						$categories
					)
					: '',
				'done'   => $categories > 0,
				'action' => __( 'Add categories', 'projectsfile-restaurant-ordering' ),
				'url'    => admin_url( 'edit-tags.php?taxonomy=' . PostTypes::CATEGORY . '&post_type=' . PostTypes::ITEM ),
			),
			array(
				'title'  => __( 'Add your dishes', 'projectsfile-restaurant-ordering' ),
				'text'   => __( 'Each dish needs a name and a price. A photo and a short description sell it; allergens keep you compliant.', 'projectsfile-restaurant-ordering' ),
				'detail' => $items > 0
					? sprintf(
						/* translators: %d: number of items. */
						_n( '%d dish published.', '%d dishes published.', $items, 'projectsfile-restaurant-ordering' ),
						$items
					)
					: '',
				'done'   => $items > 0,
				'action' => __( 'Add a dish', 'projectsfile-restaurant-ordering' ),
				'url'    => admin_url( 'post-new.php?post_type=' . PostTypes::ITEM ),
			),
			array(
				'title'  => __( 'Choose how customers can order', 'projectsfile-restaurant-ordering' ),
				'text'   => __( 'Delivery, collection, dine in, or any combination. Switch off what you do not offer.', 'projectsfile-restaurant-ordering' ),
				'detail' => sprintf(
					/* translators: %s: comma-separated service names. */
					__( 'Currently offering: %s.', 'projectsfile-restaurant-ordering' ),
					implode( ', ', $this->settings->enabled_services() ) ?: __( 'nothing', 'projectsfile-restaurant-ordering' )
				),
				'done'   => ! empty( $this->settings->enabled_services() ),
				'action' => __( 'Choose services', 'projectsfile-restaurant-ordering' ),
				'url'    => admin_url( 'admin.php?page=projectsfile-settings&tab=services' ),
			),
			array(
				'title'  => __( 'Set your opening hours', 'projectsfile-restaurant-ordering' ),
				'text'   => __( 'Customers can only order during these. A shift that runs past midnight is written as 25:00 or 26:00.', 'projectsfile-restaurant-ordering' ),
				'done'   => $this->has_rows( 'location_hours' ),
				'action' => __( 'Set hours', 'projectsfile-restaurant-ordering' ),
				'url'    => admin_url( 'admin.php?page=projectsfile-manage&resource=hours' ),
			),
			array(
				'title'  => __( 'Set your delivery area', 'projectsfile-restaurant-ordering' ),
				'text'   => __( 'Add a zone per postcode area you deliver to, with its fee and minimum order. Skip this if you are collection only.', 'projectsfile-restaurant-ordering' ),
				'done'   => $this->has_rows( 'delivery_zones' ) || ! $this->settings->service_enabled( 'delivery' ),
				'action' => __( 'Add a zone', 'projectsfile-restaurant-ordering' ),
				'url'    => admin_url( 'admin.php?page=projectsfile-manage&resource=zones' ),
			),
			array(
				'title'  => __( 'Turn on a payment method', 'projectsfile-restaurant-ordering' ),
				'text'   => __( 'Cash on delivery is on by default. Add Stripe to take cards, or bank transfer for catering orders.', 'projectsfile-restaurant-ordering' ),
				'done'   => ! empty(
					array_filter(
						$this->gateways->all(),
						static fn( $gateway ): bool => $gateway->is_enabled()
					)
				),
				'action' => __( 'Open settings', 'projectsfile-restaurant-ordering' ),
				'url'    => admin_url( 'admin.php?page=projectsfile-settings' ),
			),
			array(
				'title'  => __( 'Create your storefront pages', 'projectsfile-restaurant-ordering' ),
				'text'   => __( 'One click makes the Menu, Checkout and Track your order pages and links them together, so the basket gets its Checkout button. Every dish also gets a page of its own. Pages you already have are reused, never duplicated.', 'projectsfile-restaurant-ordering' ),
				'done'   => $pages_ready,
				'action' => $pages_ready ? __( 'Review pages', 'projectsfile-restaurant-ordering' ) : __( 'Create my pages', 'projectsfile-restaurant-ordering' ),
				'url'    => $pages_ready
					? admin_url( 'admin.php?page=projectsfile-settings&tab=pages' )
					: SettingsPage::create_pages_url(),
			),
		);

		// The free build has no licence to enter.
		if ( \ProjectsFile\Plugin::is_pro_edition() ) {
			$steps[] = array(
				'title'  => __( 'Enter your licence key', 'projectsfile-restaurant-ordering' ),
				'text'   => __( 'Unlocks the kitchen display, reservations, table ordering, dispatch, SMS and reporting.', 'projectsfile-restaurant-ordering' ),
				'done'   => $this->license->is_pro(),
				'pro'    => true,
				'action' => __( 'Enter key', 'projectsfile-restaurant-ordering' ),
				'url'    => \ProjectsFile\Plugin::license_url(),
			);
		}

		return $steps;
	}

	/**
	 * Advice for the first real service.
	 *
	 * @return void
	 */
	private function render_first_order_tips(): void {
		Layout::card_open( __( 'Before your first real service', 'projectsfile-restaurant-ordering' ) );

		echo '<ul class="projectsfile-lock__list">';

		$tips = array(
			__( 'Place a test order end to end, and check the confirmation email actually arrives. Email is the step most likely to fail silently on a new site.', 'projectsfile-restaurant-ordering' ),
			__( 'If the email does not arrive, install an SMTP plugin. WordPress sends mail through the server by default and most hosts get filtered as spam.', 'projectsfile-restaurant-ordering' ),
			__( 'Set a realistic prep time. It is what customers are promised, and what the kitchen display counts against.', 'projectsfile-restaurant-ordering' ),
			__( 'Cap the orders per time slot. Without a cap, a busy Friday hands the kitchen twelve tickets for the same fifteen minutes.', 'projectsfile-restaurant-ordering' ),
			__( 'Leave the new-order sound on. Whoever is on the counter will not be watching the dashboard.', 'projectsfile-restaurant-ordering' ),
			__( 'Give staff their own logins rather than sharing yours. The order timeline records who did what.', 'projectsfile-restaurant-ordering' ),
		);

		foreach ( $tips as $tip ) {
			printf( '<li>%s</li>', esc_html( $tip ) );
		}

		echo '</ul>';

		Layout::card_close();
	}

	/* ---------------------------------------------------------------------
	 * Shortcodes and blocks
	 * ------------------------------------------------------------------ */

	/**
	 * The shortcode and block reference.
	 *
	 * @return void
	 */
	private function render_shortcuts(): void {
		Layout::card_open(
			__( 'Shortcodes', 'projectsfile-restaurant-ordering' ),
			__( 'Paste any of these into a page, a post or a text widget. Click one to copy it.', 'projectsfile-restaurant-ordering' )
		);

		echo '<div class="projectsfile-table-wrap"><table class="projectsfile-table"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Shortcode', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'What it puts on the page', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'Options', 'projectsfile-restaurant-ordering' ) );
		echo '</tr></thead><tbody>';

		foreach ( $this->shortcodes() as $shortcode ) {
			$locked = ! empty( $shortcode['feature'] ) && ! Features::enabled( (string) $shortcode['feature'] );

			// The free build does not register Pro shortcodes at all.
			if ( $locked && ! \ProjectsFile\Plugin::is_pro_edition() ) {
				continue;
			}

			echo '<tr>';

			printf(
				'<td><button type="button" class="projectsfile-copy" data-projectsfile-copy="%1$s" title="%2$s">%1$s</button>%3$s</td>',
				esc_attr( (string) $shortcode['tag'] ),
				esc_attr__( 'Copy to clipboard', 'projectsfile-restaurant-ordering' ),
				$locked
					? ' <span class="projectsfile-pill">' . esc_html__( 'Pro', 'projectsfile-restaurant-ordering' ) . '</span>'
					: ''
			);

			printf( '<td>%s</td>', esc_html( (string) $shortcode['does'] ) );

			echo '<td>';

			if ( empty( $shortcode['atts'] ) ) {
				printf( '<span class="projectsfile-subtle">%s</span>', esc_html__( 'None', 'projectsfile-restaurant-ordering' ) );
			} else {
				echo '<ul class="projectsfile-atts">';

				foreach ( (array) $shortcode['atts'] as $name => $help ) {
					printf(
						'<li><code>%1$s</code> %2$s</li>',
						esc_html( (string) $name ),
						esc_html( (string) $help )
					);
				}

				echo '</ul>';
			}

			echo '</td></tr>';
		}

		echo '</tbody></table></div>';

		Layout::notice(
			esc_html__( 'A worked example: [projectsfile_menu category="pizza" columns="2"] shows only the Pizza category, two across.', 'projectsfile-restaurant-ordering' ),
			'info'
		);

		Layout::card_close();

		$this->render_blocks();
		$this->render_links();
	}

	/**
	 * The shortcode reference data.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function shortcodes(): array {
		return array(
			array(
				'tag'  => '[projectsfile_menu]',
				'does' => __( 'Your orderable menu, with an add-to-basket button and a floating basket.', 'projectsfile-restaurant-ordering' ),
				'atts' => array(
					'category' => __( '— show one category only, by slug. Separate several with commas.', 'projectsfile-restaurant-ordering' ),
					'columns'  => __( '— how many across on wide screens, 1 to 4. Phones always show a list.', 'projectsfile-restaurant-ordering' ),
					'cart'     => __( '— inline hides the floating basket, for pages that also have [projectsfile_cart].', 'projectsfile-restaurant-ordering' ),
					'location' => __( '— branch ID, for multi-branch sites.', 'projectsfile-restaurant-ordering' ),
				),
			),
			array(
				'tag'  => '[projectsfile_cart]',
				'does' => __( 'The basket on its own, with totals. Only needed if you do not want the floating one.', 'projectsfile-restaurant-ordering' ),
				'atts' => array(),
			),
			array(
				'tag'  => '[projectsfile_checkout]',
				'does' => __( 'The checkout: order type, details, address, time, promo code, reward points and payment. Put this on its own page.', 'projectsfile-restaurant-ordering' ),
				'atts' => array(),
			),
			array(
				'tag'  => '[projectsfile_order_tracking]',
				'does' => __( 'A box where a customer types their tracking code to see where their order is. Opened from the confirmation email, it shows the order straight away.', 'projectsfile-restaurant-ordering' ),
				'atts' => array(),
			),
			array(
				'tag'  => '[projectsfile_rewards]',
				'does' => __( 'The customer’s own page: points balance and what it is worth, points history and past orders. Asks them to sign in first.', 'projectsfile-restaurant-ordering' ),
				'atts' => array(
					'show'  => __( '— all, points or orders.', 'projectsfile-restaurant-ordering' ),
					'limit' => __( '— how many rows to list, 1 to 100. Default 20.', 'projectsfile-restaurant-ordering' ),
				),
			),
			array(
				'tag'  => '[projectsfile_order_history]',
				'does' => __( 'Only the signed-in customer’s past orders, each linked to its tracking page.', 'projectsfile-restaurant-ordering' ),
				'atts' => array(
					'limit' => __( '— how many orders to list. Default 20.', 'projectsfile-restaurant-ordering' ),
				),
			),
			array(
				'tag'  => '[projectsfile_hours]',
				'does' => __( 'Your opening hours, with today highlighted.', 'projectsfile-restaurant-ordering' ),
				'atts' => array(
					'service'  => __( '— all, delivery, pickup or dine_in.', 'projectsfile-restaurant-ordering' ),
					'location' => __( '— branch ID.', 'projectsfile-restaurant-ordering' ),
				),
			),
			array(
				'tag'  => '[projectsfile_open_status]',
				'does' => __( 'A small “Open now” or “Closed now” badge. Good in a header or next to the menu title.', 'projectsfile-restaurant-ordering' ),
				'atts' => array(
					'service'     => __( '— delivery, pickup or dine_in. Default delivery.', 'projectsfile-restaurant-ordering' ),
					'location'    => __( '— branch ID.', 'projectsfile-restaurant-ordering' ),
					'open_text'   => __( '— your own wording when open.', 'projectsfile-restaurant-ordering' ),
					'closed_text' => __( '— your own wording when closed.', 'projectsfile-restaurant-ordering' ),
				),
			),
			array(
				'tag'     => '[projectsfile_offers]',
				'does'    => __( 'Every deal running right now, with an Add button on each dish. Set deals up under Restaurant → Deals.', 'projectsfile-restaurant-ordering' ),
				'atts'    => array(
					'service' => __( '— delivery, pickup or dine_in: show only deals for that order type.', 'projectsfile-restaurant-ordering' ),
				),
				'feature' => 'combos',
			),
			array(
				'tag'     => '[projectsfile_reservations]',
				'does'    => __( 'A table booking form that only offers times you can actually seat. Add your booking hours under Manage → Reservation shifts first.', 'projectsfile-restaurant-ordering' ),
				'atts'    => array(
					'location' => __( '— branch ID. Leave out to offer every branch’s hours.', 'projectsfile-restaurant-ordering' ),
				),
				'feature' => 'reservations',
			),
			array(
				'tag'     => '[projectsfile_locations]',
				'does'    => __( 'A branch finder: the customer enters a postcode and gets the branch that delivers to them.', 'projectsfile-restaurant-ordering' ),
				'atts'    => array(),
				'feature' => 'multi_location',
			),
		);
	}

	/**
	 * The block equivalents.
	 *
	 * @return void
	 */
	private function render_blocks(): void {
		Layout::card_open(
			__( 'Blocks', 'projectsfile-restaurant-ordering' ),
			__( 'The same features, in the block editor. Add a block and search for ProjectsFile Restaurant Ordering.', 'projectsfile-restaurant-ordering' )
		);

		$blocks = array(
			__( 'Food Menu', 'projectsfile-restaurant-ordering' )      => __( 'Same as [projectsfile_menu], with category and columns in the sidebar.', 'projectsfile-restaurant-ordering' ),
			__( 'Basket', 'projectsfile-restaurant-ordering' )         => __( 'Same as [projectsfile_cart].', 'projectsfile-restaurant-ordering' ),
			__( 'Checkout', 'projectsfile-restaurant-ordering' )       => __( 'Same as [projectsfile_checkout].', 'projectsfile-restaurant-ordering' ),
			__( 'Opening Hours', 'projectsfile-restaurant-ordering' )  => __( 'Same as [projectsfile_hours].', 'projectsfile-restaurant-ordering' ),
			__( 'Table Booking', 'projectsfile-restaurant-ordering' )  => __( 'Same as [projectsfile_reservations].', 'projectsfile-restaurant-ordering' ),
			__( 'Order Tracking', 'projectsfile-restaurant-ordering' ) => __( 'Same as [projectsfile_order_tracking].', 'projectsfile-restaurant-ordering' ),
		);

		// Registered only while Reservations runs; see BlockRegistrar.
		if ( ! \ProjectsFile\Plugin::instance()->get( \ProjectsFile\Modules\ModuleRegistry::class )->is_booted( 'reservations' ) ) {
			unset( $blocks[ __( 'Table Booking', 'projectsfile-restaurant-ordering' ) ] );
		}

		echo '<dl class="projectsfile-kv">';

		foreach ( $blocks as $name => $does ) {
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html( (string) $name ), esc_html( (string) $does ) );
		}

		echo '</dl>';

		Layout::notice(
			esc_html__( 'Using Elementor instead? The same ones appear in the widget panel under a ProjectsFile Restaurant Ordering category.', 'projectsfile-restaurant-ordering' ),
			'info'
		);

		Layout::card_close();
	}

	/**
	 * The special URLs ProjectsFile Restaurant Ordering answers on.
	 *
	 * @return void
	 */
	private function render_links(): void {
		$home = trailingslashit( home_url() );

		Layout::card_open(
			__( 'Special links', 'projectsfile-restaurant-ordering' ),
			__( 'These work anywhere on your site without a page or a shortcode.', 'projectsfile-restaurant-ordering' )
		);

		$links = array(
			array(
				'url'     => $home . '?projectsfile_kds=1',
				'what'    => __( 'The kitchen display, full screen. Bookmark this on the kitchen tablet.', 'projectsfile-restaurant-ordering' ),
				'feature' => 'kds',
			),
			array(
				'url'  => $home . '?projectsfile_track=CODE',
				'what' => __( 'Order tracking. ProjectsFile Restaurant Ordering puts this link in every confirmation email itself.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'url'     => $home . '?projectsfile_table=CODE',
				'what'    => __( 'Opens the menu with a table already selected. This is what a table QR code points at.', 'projectsfile-restaurant-ordering' ),
				'feature' => 'table_ordering',
			),
		);

		echo '<div class="projectsfile-table-wrap"><table class="projectsfile-table"><tbody>';

		foreach ( $links as $link ) {
			// Served by Pro modules: listed as Pro when locked, left out of the free build.
			$locked = ! empty( $link['feature'] ) && ! Features::enabled( (string) $link['feature'] );

			if ( $locked && ! \ProjectsFile\Plugin::is_pro_edition() ) {
				continue;
			}

			printf(
				'<tr><td><button type="button" class="projectsfile-copy" data-projectsfile-copy="%1$s">%1$s</button>%3$s</td><td>%2$s</td></tr>',
				esc_html( (string) $link['url'] ),
				esc_html( (string) $link['what'] ),
				$locked ? ' <span class="projectsfile-pill">' . esc_html__( 'Pro', 'projectsfile-restaurant-ordering' ) . '</span>' : ''
			);
		}

		echo '</tbody></table></div>';

		Layout::card_close();
	}

	/* ---------------------------------------------------------------------
	 * Staff
	 * ------------------------------------------------------------------ */

	/**
	 * Who can do what.
	 *
	 * @return void
	 */
	private function render_staff(): void {
		Layout::card_open(
			__( 'Staff accounts', 'projectsfile-restaurant-ordering' ),
			__( 'Add staff under Users, and give them one of these roles instead of Administrator.', 'projectsfile-restaurant-ordering' )
		);

		$roles = array(
			array(
				'role' => __( 'Restaurant Manager', 'projectsfile-restaurant-ordering' ),
				'for'  => __( 'Whoever runs the shift.', 'projectsfile-restaurant-ordering' ),
				'can'  => __( 'Everything except WordPress itself: orders, refunds, menu, tables, bookings, drivers, reports and settings.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'role' => __( 'Kitchen Staff', 'projectsfile-restaurant-ordering' ),
				'for'  => __( 'The pass and the sections.', 'projectsfile-restaurant-ordering' ),
				'can'  => __( 'See the kitchen display, mark items ready, and mark a dish sold out. No prices, no customer details.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'role' => __( 'Front of House', 'projectsfile-restaurant-ordering' ),
				'for'  => __( 'Counter and floor staff.', 'projectsfile-restaurant-ordering' ),
				'can'  => __( 'Take orders on the till, seat tables, manage bookings and see the kitchen display.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'role' => __( 'Delivery Driver', 'projectsfile-restaurant-ordering' ),
				'for'  => __( 'Drivers, including contractors.', 'projectsfile-restaurant-ordering' ),
				'can'  => __( 'See only the deliveries assigned to them, and mark them delivered. Deliberately cannot browse your customer list.', 'projectsfile-restaurant-ordering' ),
			),
		);

		echo '<div class="projectsfile-table-wrap"><table class="projectsfile-table"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Role', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'Give it to', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'They can', 'projectsfile-restaurant-ordering' ) );
		echo '</tr></thead><tbody>';

		foreach ( $roles as $row ) {
			printf(
				'<tr><td><strong>%1$s</strong></td><td>%2$s</td><td>%3$s</td></tr>',
				esc_html( (string) $row['role'] ),
				esc_html( (string) $row['for'] ),
				esc_html( (string) $row['can'] )
			);
		}

		echo '</tbody></table></div>';

		Layout::notice(
			esc_html__( 'Give people the narrowest role that lets them do their job. A driver account with access to every customer address is a data protection problem waiting to happen.', 'projectsfile-restaurant-ordering' ),
			'warning'
		);

		Layout::card_close();

		Layout::card_open( __( 'Where each person works', 'projectsfile-restaurant-ordering' ) );

		echo '<dl class="projectsfile-kv">';

		$where = array(
			__( 'Manager', 'projectsfile-restaurant-ordering' )  => __( 'Dashboard — takings, live orders and anything running late.', 'projectsfile-restaurant-ordering' ),
			__( 'Kitchen', 'projectsfile-restaurant-ordering' )  => __( 'Kitchen — the ticket board. Open it full screen on a tablet.', 'projectsfile-restaurant-ordering' ),
			__( 'Counter', 'projectsfile-restaurant-ordering' )  => __( 'Till — for phone and walk-in orders.', 'projectsfile-restaurant-ordering' ),
			__( 'Host', 'projectsfile-restaurant-ordering' )     => __( 'Floor — the room, live, for seating people.', 'projectsfile-restaurant-ordering' ),
			__( 'Driver', 'projectsfile-restaurant-ordering' )   => __( 'Their phone — the run sheet, with addresses and phone numbers.', 'projectsfile-restaurant-ordering' ),
		);

		foreach ( $where as $who => $screen ) {
			printf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html( (string) $who ), esc_html( (string) $screen ) );
		}

		echo '</dl>';

		Layout::card_close();
	}

	/* ---------------------------------------------------------------------
	 * Troubleshooting
	 * ------------------------------------------------------------------ */

	/**
	 * Common problems, most frequent first.
	 *
	 * @return void
	 */
	private function render_troubleshooting(): void {
		$problems = array(
			array(
				'q' => __( 'The menu page is blank, or says "Loading the menu…" forever', 'projectsfile-restaurant-ordering' ),
				'a' => __( 'Something is blocking the REST API — usually a security plugin or a caching layer. Open Status and check the REST API row. Also confirm you have published at least one dish; a menu with no items renders empty.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'q' => __( 'Customers are not receiving confirmation emails', 'projectsfile-restaurant-ordering' ),
				'a' => __( 'Almost always the host, not ProjectsFile Restaurant Ordering. WordPress sends mail through the server by default and it gets filtered as spam. Install an SMTP plugin and send through a real mail service. Check Status → Recent log to confirm ProjectsFile Restaurant Ordering queued the message.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'q' => __( 'No time slots are offered at checkout', 'projectsfile-restaurant-ordering' ),
				'a' => __( 'Work through: opening hours exist for that day; a time slot rule exists for that service; the lead time is not pushing every slot past closing; and the branch is not paused. A slot cap that is already full also hides the slot.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'q' => __( 'Orders arrive but nothing prints and no alert sounds', 'projectsfile-restaurant-ordering' ),
				'a' => __( 'Check Status → Scheduled jobs. If they say "Not scheduled", WP-Cron is disabled on your host — notifications and printing are queued, so they need it. Ask your host to run wp-cron.php on a real system cron.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'q' => __( 'The licence will not activate', 'projectsfile-restaurant-ordering' ),
				'a' => __( 'Use Test connection on the Licence screen. It shows the exact request and reply, with secrets hidden, and names the specific reason — wrong product, seats used up, expired, or the server not answering.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'q' => __( 'Pro features disappeared', 'projectsfile-restaurant-ordering' ),
				'a' => __( 'Open Licence. If it says the server is unreachable, ProjectsFile Restaurant Ordering keeps Pro running for 14 days while it retries, so nothing is lost yet. If it says expired, renew and press Re-check now — your data is untouched and comes straight back.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'q' => __( 'The kitchen display is stuck or says "Reconnecting"', 'projectsfile-restaurant-ordering' ),
				'a' => __( 'The tablet lost the network. The board keeps counting its timers and reconnects on its own; no refresh is needed. If it persists, check the tablet can reach the site at all.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'q' => __( 'Prices look wrong by a penny', 'projectsfile-restaurant-ordering' ),
				'a' => __( 'They should not be — ProjectsFile Restaurant Ordering stores money as whole pence and never as a decimal. If a total looks off, check the currency decimal and thousand separators in Settings → General first.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'q' => __( 'A dish sold out but is still orderable', 'projectsfile-restaurant-ordering' ),
				'a' => __( 'Marking an item unavailable applies to today only, per branch. Confirm you marked it on the right branch. The menu is cached for five minutes but that cache is cleared the moment availability changes.', 'projectsfile-restaurant-ordering' ),
			),
			array(
				'q' => __( 'I deleted something by accident', 'projectsfile-restaurant-ordering' ),
				'a' => __( 'Orders and customers are never deleted by ProjectsFile Restaurant Ordering, including on deactivation. Deleting the plugin only destroys data if you explicitly ticked "Delete everything on uninstall" in Settings → Advanced first.', 'projectsfile-restaurant-ordering' ),
			),
		);

		Layout::card_open(
			__( 'Common problems', 'projectsfile-restaurant-ordering' ),
			__( 'In rough order of how often they come up.', 'projectsfile-restaurant-ordering' )
		);

		echo '<div class="projectsfile-faq">';

		foreach ( $problems as $problem ) {
			?>
			<details class="projectsfile-faq__item">
				<summary><?php echo esc_html( (string) $problem['q'] ); ?></summary>
				<p><?php echo esc_html( (string) $problem['a'] ); ?></p>
			</details>
			<?php
		}

		echo '</div>';

		Layout::card_close();

		Layout::card_open( __( 'Still stuck?', 'projectsfile-restaurant-ordering' ) );

		Layout::notice(
			sprintf(
				/* translators: %s: link to the status screen. */
				esc_html__( 'Open %s and send a screenshot with your question. It carries your versions, table health, scheduled jobs and the recent log — which is usually enough to answer without any back and forth.', 'projectsfile-restaurant-ordering' ),
				$this->can_setup()
					? '<a href="' . esc_url( admin_url( 'admin.php?page=projectsfile-status' ) ) . '">' . esc_html__( 'Status', 'projectsfile-restaurant-ordering' ) . '</a>'
					: esc_html__( 'Status (your administrator can open it)', 'projectsfile-restaurant-ordering' )
			),
			'info'
		);

		Layout::card_close();
	}

	/* ---------------------------------------------------------------------
	 * Developers
	 * ------------------------------------------------------------------ */

	/**
	 * Extension points.
	 *
	 * @return void
	 */
	private function render_developers(): void {
		Layout::card_open(
			__( 'Customising templates', 'projectsfile-restaurant-ordering' ),
			__( 'Copy any ProjectsFile Restaurant Ordering template into your theme and it takes over. Updates never overwrite it.', 'projectsfile-restaurant-ordering' )
		);

		printf(
			'<pre class="projectsfile-code">%s</pre>',
			esc_html(
				"wp-content/plugins/projectsfile/templates/frontend/menu.php\n" .
				"        ↓  copy to\n" .
				"wp-content/themes/your-theme/projectsfile/frontend/menu.php"
			)
		);

		Layout::card_close();

		Layout::card_open( __( 'Useful hooks', 'projectsfile-restaurant-ordering' ) );

		$hooks = array(
			'projectsfile_order_created'        => __( 'An order was placed. The hook for anything that reacts to a new order.', 'projectsfile-restaurant-ordering' ),
			'projectsfile_order_status_changed' => __( 'An order moved. Receives the order, the old status and the new one.', 'projectsfile-restaurant-ordering' ),
			'projectsfile_checkout_completed'   => __( 'Checkout finished, with the payment result.', 'projectsfile-restaurant-ordering' ),
			'projectsfile_item_price'           => __( 'Filter a dish price — per-branch pricing and happy hour use this.', 'projectsfile-restaurant-ordering' ),
			'projectsfile_cart_discount'        => __( 'Filter the basket discount.', 'projectsfile-restaurant-ordering' ),
			'projectsfile_cart_delivery_fee'    => __( 'Filter the delivery charge.', 'projectsfile-restaurant-ordering' ),
			'projectsfile_time_slots'           => __( 'Filter the times offered for a date.', 'projectsfile-restaurant-ordering' ),
			'projectsfile_register_gateways'    => __( 'Add your own payment method.', 'projectsfile-restaurant-ordering' ),
			'projectsfile_modules'              => __( 'Add or remove a feature module.', 'projectsfile-restaurant-ordering' ),
			'projectsfile_crud_resources'       => __( 'Add your own editable resource to the Manage screen.', 'projectsfile-restaurant-ordering' ),
		);

		echo '<div class="projectsfile-table-wrap"><table class="projectsfile-table"><tbody>';

		foreach ( $hooks as $hook => $does ) {
			printf(
				'<tr><td><code class="projectsfile-mono">%1$s</code></td><td>%2$s</td></tr>',
				esc_html( (string) $hook ),
				esc_html( (string) $does )
			);
		}

		echo '</tbody></table></div>';

		Layout::card_close();

		Layout::card_open(
			__( 'Command line', 'projectsfile-restaurant-ordering' ),
			__( 'For agencies and hosts running several sites.', 'projectsfile-restaurant-ordering' )
		);

		$commands = array(
			'wp projectsfile status'                    => __( 'Version, plan, table health and active features.', 'projectsfile-restaurant-ordering' ),
			'wp projectsfile license activate --key=…'  => __( 'Activate a licence without opening the admin.', 'projectsfile-restaurant-ordering' ),
			'wp projectsfile license check'             => __( 'Re-check the licence now.', 'projectsfile-restaurant-ordering' ),
			'wp projectsfile install'                   => __( 'Recreate missing tables and roles. Safe on a live site.', 'projectsfile-restaurant-ordering' ),
			'wp projectsfile cleanup'                   => __( 'Remove expired baskets and old log files.', 'projectsfile-restaurant-ordering' ),
			'wp projectsfile rollup --days=365'         => __( 'Rebuild reporting data after an import or a cron outage.', 'projectsfile-restaurant-ordering' ),
			'wp projectsfile import-woo'                => __( 'Import WooCommerce products as menu items.', 'projectsfile-restaurant-ordering' ),
		);

		echo '<div class="projectsfile-table-wrap"><table class="projectsfile-table"><tbody>';

		foreach ( $commands as $command => $does ) {
			printf(
				'<tr><td><button type="button" class="projectsfile-copy" data-projectsfile-copy="%1$s">%1$s</button></td><td>%2$s</td></tr>',
				esc_html( (string) $command ),
				esc_html( (string) $does )
			);
		}

		echo '</tbody></table></div>';

		Layout::card_close();

		Layout::card_open( __( 'REST API', 'projectsfile-restaurant-ordering' ) );

		printf(
			'<p>%s</p><pre class="projectsfile-code">%s</pre>',
			esc_html__( 'Everything the front end and the kitchen display do goes through one namespace:', 'projectsfile-restaurant-ordering' ),
			esc_html( rest_url( 'projectsfile/v1/' ) )
		);

		Layout::notice(
			esc_html__( 'Reads need the matching capability; writes also need a REST nonce. Pro endpoints refuse an unlicensed request even for an administrator.', 'projectsfile-restaurant-ordering' ),
			'info'
		);

		Layout::card_close();
	}

	/* ---------------------------------------------------------------------
	 * Live checks
	 * ------------------------------------------------------------------ */

	/**
	 * Whether one of ProjectsFile Restaurant Ordering's tables has any rows.
	 *
	 * @param string $table Table suffix.
	 * @return bool
	 */
	private function has_rows( string $table ): bool {
		global $wpdb;

		$name = Schema::table( $table );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $name ) ) > 0;
	}
}
