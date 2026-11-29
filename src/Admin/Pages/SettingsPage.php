<?php
/**
 * Settings screen.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Pages;

use ProjectsFile\Admin\Layout;
use ProjectsFile\Database\Installer;
use ProjectsFile\Domain\Menu\PostTypes;
use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Frontend\StorefrontPages;
use ProjectsFile\Payments\GatewayRegistry;
use ProjectsFile\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * The settings screen.
 *
 * Fields are declared as data, not markup, so a module can add a tab or a
 * field with a filter and get correct rendering, sanitising and saving for
 * free. That is what keeps twenty feature modules from each inventing their
 * own settings UI.
 */
final class SettingsPage extends AbstractPage {

	/**
	 * Settings store.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The storefront pages.
	 *
	 * @var StorefrontPages
	 */
	private StorefrontPages $pages;

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Settings store.
	 * @param StorefrontPages $pages    The storefront pages.
	 */
	public function __construct( Settings $settings, StorefrontPages $pages ) {
		$this->settings = $settings;
		$this->pages    = $pages;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'projectsfile-settings';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function page_title(): string {
		return __( 'Settings', 'projectsfile-restaurant-ordering' );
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
		add_action( 'admin_post_projectsfile_settings', array( $this, 'handle_post' ) );
		add_action( 'admin_post_projectsfile_create_pages', array( $this, 'handle_create_pages' ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function tabs(): array {
		$current = $this->current_tab();
		$tabs    = array();

		foreach ( $this->schema() as $key => $section ) {
			$tabs[] = array(
				'label'  => (string) $section['label'],
				'url'    => $this->url( array( 'tab' => $key ) ),
				'active' => $key === $current,
			);
		}

		return $tabs;
	}

	/**
	 * The settings schema.
	 *
	 * @return array<string, array{label: string, description?: string, fields: array<string, array<string, mixed>>}>
	 */
	private function schema(): array {
		$schema = array(
			'general'       => array(
				'label'       => __( 'General', 'projectsfile-restaurant-ordering' ),
				'description' => __( 'Currency, timezone and how orders are numbered.', 'projectsfile-restaurant-ordering' ),
				'fields'      => array(
					'general.currency'           => array(
						'label'   => __( 'Currency', 'projectsfile-restaurant-ordering' ),
						'type'    => 'select',
						'options' => Money::currency_choices(),
					),
					'general.currency_position'  => array(
						'label'   => __( 'Symbol position', 'projectsfile-restaurant-ordering' ),
						'type'    => 'select',
						'options' => array(
							'left'        => __( 'Left ($10.00)', 'projectsfile-restaurant-ordering' ),
							'right'       => __( 'Right (10.00$)', 'projectsfile-restaurant-ordering' ),
							'left_space'  => __( 'Left with space ($ 10.00)', 'projectsfile-restaurant-ordering' ),
							'right_space' => __( 'Right with space (10.00 $)', 'projectsfile-restaurant-ordering' ),
						),
					),
					'general.thousand_separator' => array(
						'label' => __( 'Thousand separator', 'projectsfile-restaurant-ordering' ),
						'type'  => 'text',
					),
					'general.decimal_separator'  => array(
						'label' => __( 'Decimal separator', 'projectsfile-restaurant-ordering' ),
						'type'  => 'text',
					),
					'general.timezone'           => array(
						'label'       => __( 'Timezone', 'projectsfile-restaurant-ordering' ),
						'type'        => 'select',
						'options'     => $this->timezone_choices(),
						'description' => __( 'Used for opening hours, time slots and reports.', 'projectsfile-restaurant-ordering' ),
					),
					'general.order_prefix'       => array(
						'label'       => __( 'Order number prefix', 'projectsfile-restaurant-ordering' ),
						'type'        => 'text',
						'description' => __( 'Printed on every ticket and receipt.', 'projectsfile-restaurant-ordering' ),
					),
					'general.order_number_style' => array(
						'label'   => __( 'Numbering', 'projectsfile-restaurant-ordering' ),
						'type'    => 'select',
						'options' => array(
							'sequential' => __( 'Sequential (PF-01001)', 'projectsfile-restaurant-ordering' ),
							'daily'      => __( 'Reset daily (PF-260830-001)', 'projectsfile-restaurant-ordering' ),
							'random'     => __( 'Random code (PF-K7M2QX4P)', 'projectsfile-restaurant-ordering' ),
						),
					),
					'general.service_day_cutoff' => array(
						'label'       => __( 'Service day starts at', 'projectsfile-restaurant-ordering' ),
						'type'        => 'number',
						'suffix'      => __( 'minutes past midnight', 'projectsfile-restaurant-ordering' ),
						'description' => __( 'Orders before this time count toward the previous night. 240 means 4am, so a 1:30am order belongs to the night before.', 'projectsfile-restaurant-ordering' ),
					),
				),
			),
			'services'      => array(
				'label'       => __( 'Services', 'projectsfile-restaurant-ordering' ),
				'description' => __( 'How customers can order from you.', 'projectsfile-restaurant-ordering' ),
				'fields'      => array(
					'services.enabled'            => array(
						'label'   => __( 'Order types', 'projectsfile-restaurant-ordering' ),
						'type'    => 'checkboxes',
						'options' => array(
							'delivery' => __( 'Delivery', 'projectsfile-restaurant-ordering' ),
							'pickup'   => __( 'Pickup / collection', 'projectsfile-restaurant-ordering' ),
							'dine_in'  => __( 'Dine in', 'projectsfile-restaurant-ordering' ),
						),
					),
					'services.default'            => array(
						'label'   => __( 'Default selection', 'projectsfile-restaurant-ordering' ),
						'type'    => 'select',
						'options' => array(
							'delivery' => __( 'Delivery', 'projectsfile-restaurant-ordering' ),
							'pickup'   => __( 'Pickup', 'projectsfile-restaurant-ordering' ),
							'dine_in'  => __( 'Dine in', 'projectsfile-restaurant-ordering' ),
						),
					),
					'services.allow_scheduling'   => array(
						'label'       => __( 'Allow scheduled orders', 'projectsfile-restaurant-ordering' ),
						'type'        => 'toggle',
						'description' => __( 'Customers can choose a future time slot.', 'projectsfile-restaurant-ordering' ),
					),
					'services.allow_asap'         => array(
						'label' => __( 'Allow ASAP orders', 'projectsfile-restaurant-ordering' ),
						'type'  => 'toggle',
					),
					'services.auto_accept_orders' => array(
						'label'       => __( 'Accept orders automatically', 'projectsfile-restaurant-ordering' ),
						'type'        => 'toggle',
						'description' => __( 'Paid orders go straight to the kitchen without a manager pressing accept.', 'projectsfile-restaurant-ordering' ),
					),
					'services.guest_checkout'     => array(
						'label' => __( 'Allow guest checkout', 'projectsfile-restaurant-ordering' ),
						'type'  => 'toggle',
					),
					'services.require_phone'      => array(
						'label'       => __( 'Require a phone number', 'projectsfile-restaurant-ordering' ),
						'type'        => 'toggle',
						'description' => __( 'Strongly recommended: a driver who cannot find the door needs to call.', 'projectsfile-restaurant-ordering' ),
					),
					'services.min_order_delivery' => array(
						'label'  => __( 'Delivery minimum', 'projectsfile-restaurant-ordering' ),
						'type'   => 'money',
						'suffix' => Money::store_currency(),
					),
					'services.min_order_pickup'   => array(
						'label'  => __( 'Pickup minimum', 'projectsfile-restaurant-ordering' ),
						'type'   => 'money',
						'suffix' => Money::store_currency(),
					),
				),
			),
			'pages'         => array(
				'label'       => __( 'Pages', 'projectsfile-restaurant-ordering' ),
				'description' => __( 'Which page does which job. Every link ProjectsFile Restaurant Ordering prints — the basket’s Checkout button, “Back to the menu” on a dish — points at these.', 'projectsfile-restaurant-ordering' ),
				'fields'      => $this->page_fields(),
			),
			'checkout'      => array(
				'label'  => __( 'Checkout', 'projectsfile-restaurant-ordering' ),
				'fields' => array(
					'checkout.show_order_notes'   => array(
						'label' => __( 'Show an order notes field', 'projectsfile-restaurant-ordering' ),
						'type'  => 'toggle',
					),
					'checkout.show_cutlery_optin' => array(
						'label'       => __( 'Ask about cutlery', 'projectsfile-restaurant-ordering' ),
						'type'        => 'toggle',
						'description' => __( 'Opt-in rather than opt-out, which cuts waste noticeably.', 'projectsfile-restaurant-ordering' ),
					),
					'checkout.terms_page_id'      => array(
						'label' => __( 'Terms page', 'projectsfile-restaurant-ordering' ),
						'type'  => 'page',
					),
				),
			),
			'receipt'       => array(
				'label'       => __( 'Receipts', 'projectsfile-restaurant-ordering' ),
				'description' => __( 'The text printed at the top and bottom of every receipt.', 'projectsfile-restaurant-ordering' ),
				'fields'      => array(
					'receipt.header' => array(
						'label'       => __( 'Header', 'projectsfile-restaurant-ordering' ),
						'type'        => 'text',
						'description' => __( 'Shown at the top. Leave empty to use the site name.', 'projectsfile-restaurant-ordering' ),
					),
					'receipt.footer' => array(
						'label'       => __( 'Footer', 'projectsfile-restaurant-ordering' ),
						'type'        => 'text',
						'description' => __( 'Shown at the bottom. Leave empty to hide it.', 'projectsfile-restaurant-ordering' ),
					),
				),
			),
			'notifications' => array(
				'label'  => __( 'Notifications', 'projectsfile-restaurant-ordering' ),
				'fields' => array(
					'notifications.from_name'    => array(
						'label' => __( 'Email from name', 'projectsfile-restaurant-ordering' ),
						'type'  => 'text',
					),
					'notifications.from_email'   => array(
						'label' => __( 'Email from address', 'projectsfile-restaurant-ordering' ),
						'type'  => 'email',
					),
					'notifications.admin_email'  => array(
						'label'       => __( 'Send new orders to', 'projectsfile-restaurant-ordering' ),
						'type'        => 'text',
						'description' => __( 'Separate several addresses with commas.', 'projectsfile-restaurant-ordering' ),
					),
					'notifications.sound_alerts' => array(
						'label'       => __( 'Play a sound for new orders', 'projectsfile-restaurant-ordering' ),
						'type'        => 'toggle',
						'description' => __( 'Audible anywhere in wp-admin, so a busy counter does not miss a ticket.', 'projectsfile-restaurant-ordering' ),
					),
					'notifications.alert_tone'   => array(
						'label'       => __( 'Alert sound', 'projectsfile-restaurant-ordering' ),
						'type'        => 'select',
						'options'     => self::alert_tones(),
						'description' => __( 'Preview each one from the Kitchen screen — a sound that carries over an extractor fan is not the one that sounds best at a desk.', 'projectsfile-restaurant-ordering' ),
					),
					'notifications.alert_volume' => array(
						'label'       => __( 'Alert volume', 'projectsfile-restaurant-ordering' ),
						'type'        => 'number',
						'description' => __( 'Per cent, 0 to 100. A phone or tablet still obeys its own volume control on top of this.', 'projectsfile-restaurant-ordering' ),
					),
					'notifications.alert_repeat' => array(
						'label'       => __( 'Repeat the alert', 'projectsfile-restaurant-ordering' ),
						'type'        => 'number',
						'description' => __( 'How many times to sound it for one new ticket, 1 to 10. Raise it for a kitchen where nobody is standing next to the screen.', 'projectsfile-restaurant-ordering' ),
					),
				),
			),
			'appearance'    => array(
				'label'  => __( 'Appearance', 'projectsfile-restaurant-ordering' ),
				'fields' => array(
					'appearance.accent_color' => array(
						'label' => __( 'Accent colour', 'projectsfile-restaurant-ordering' ),
						'type'  => 'color',
					),
					'appearance.layout'       => array(
						'label'   => __( 'Menu layout', 'projectsfile-restaurant-ordering' ),
						'type'    => 'select',
						'options' => array(
							'grid'      => __( 'Grid', 'projectsfile-restaurant-ordering' ),
							'list'      => __( 'List', 'projectsfile-restaurant-ordering' ),
							'tabs'      => __( 'Category tabs', 'projectsfile-restaurant-ordering' ),
							'accordion' => __( 'Accordion', 'projectsfile-restaurant-ordering' ),
						),
					),
					'appearance.columns'      => array(
						'label' => __( 'Grid columns', 'projectsfile-restaurant-ordering' ),
						'type'  => 'number',
					),
					'appearance.show_images'  => array(
						'label' => __( 'Show item images', 'projectsfile-restaurant-ordering' ),
						'type'  => 'toggle',
					),
					'appearance.cart_style'   => array(
						'label'   => __( 'Cart style', 'projectsfile-restaurant-ordering' ),
						'type'    => 'select',
						'options' => array(
							'drawer' => __( 'Slide-out drawer', 'projectsfile-restaurant-ordering' ),
							'inline' => __( 'Inline panel', 'projectsfile-restaurant-ordering' ),
							'page'   => __( 'Separate page', 'projectsfile-restaurant-ordering' ),
						),
					),
				),
			),
			'advanced'      => array(
				'label'  => __( 'Advanced', 'projectsfile-restaurant-ordering' ),
				'fields' => array(
					'advanced.rest_api_enabled'         => array(
						'label'       => __( 'Enable the REST API', 'projectsfile-restaurant-ordering' ),
						'type'        => 'toggle',
						'description' => __( 'Needed by the kitchen display, the ordering front end and any external integration.', 'projectsfile-restaurant-ordering' ),
					),
					'advanced.debug_mode'               => array(
						'label'       => __( 'Verbose logging', 'projectsfile-restaurant-ordering' ),
						'type'        => 'toggle',
						'description' => __( 'Writes far more detail to the ProjectsFile Restaurant Ordering log. Leave off in normal service.', 'projectsfile-restaurant-ordering' ),
					),
					'advanced.delete_data_on_uninstall' => array(
						'label'       => __( 'Delete everything on uninstall', 'projectsfile-restaurant-ordering' ),
						'type'        => 'toggle',
						'description' => __( 'Off by default. When on, deleting the plugin permanently destroys every order, customer and reservation.', 'projectsfile-restaurant-ordering' ),
					),
				),
			),
		);

		$schema['payments'] = array(
			'label'       => __( 'Payments', 'projectsfile-restaurant-ordering' ),
			'description' => __( 'Choose how customers can pay at checkout. Switch on at least one method.', 'projectsfile-restaurant-ordering' ),
			'fields'      => $this->payment_fields(),
		);

		/**
		 * Filter the settings schema.
		 *
		 * Modules register their own tab or fields here.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, array<string, mixed>> $schema The schema.
		 */
		return (array) apply_filters( 'projectsfile_settings_schema', $schema );
	}

	/**
	 * The alert sounds, as label and synthesis recipe.
	 *
	 * Synthesised rather than shipped as audio files: no binary assets, no
	 * extra requests, and a tone that is generated can be previewed the
	 * instant it is chosen. Each entry is a list of steps, and a step is a
	 * frequency in hertz and a length in seconds.
	 *
	 * @return array<string, array{label: string, steps: array<int, array{0: int, 1: float}>}>
	 */
	public static function alert_sounds(): array {
		return array(
			'chime'  => array(
				'label' => __( 'Chime', 'projectsfile-restaurant-ordering' ),
				'steps' => array( array( 880, 0.18 ), array( 1320, 0.34 ) ),
			),
			'bell'   => array(
				'label' => __( 'Bell', 'projectsfile-restaurant-ordering' ),
				'steps' => array( array( 1568, 0.55 ) ),
			),
			'double' => array(
				'label' => __( 'Double beep', 'projectsfile-restaurant-ordering' ),
				'steps' => array( array( 990, 0.12 ), array( 0, 0.06 ), array( 990, 0.12 ) ),
			),
			'rise'   => array(
				'label' => __( 'Rising', 'projectsfile-restaurant-ordering' ),
				'steps' => array( array( 660, 0.12 ), array( 880, 0.12 ), array( 1100, 0.24 ) ),
			),
			'buzz'   => array(
				'label' => __( 'Buzzer', 'projectsfile-restaurant-ordering' ),
				'steps' => array( array( 220, 0.22 ), array( 0, 0.05 ), array( 220, 0.22 ) ),
			),
			'knock'  => array(
				'label' => __( 'Knock', 'projectsfile-restaurant-ordering' ),
				'steps' => array( array( 320, 0.07 ), array( 0, 0.09 ), array( 320, 0.07 ), array( 0, 0.09 ), array( 320, 0.07 ) ),
			),
		);
	}

	/**
	 * Just the labels, for the settings dropdown.
	 *
	 * @return array<string, string>
	 */
	private static function alert_tones(): array {
		return array_map(
			static fn( array $sound ): string => $sound['label'],
			self::alert_sounds()
		);
	}

	/**
	 * The tab currently being viewed.
	 *
	 * @return string
	 */
	private function current_tab(): string {
		$tab    = $this->query( 'tab', 'general' );
		$schema = $this->schema();

		return isset( $schema[ $tab ] ) ? $tab : (string) array_key_first( $schema );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function render(): void {
		if ( '1' === $this->query( 'updated' ) ) {
			Layout::notice( esc_html__( 'Settings saved.', 'projectsfile-restaurant-ordering' ), 'success' );
		}

		$tab     = $this->current_tab();
		$schema  = $this->schema();
		$section = $schema[ $tab ];

		if ( 'pages' === $tab ) {
			$this->render_pages_overview();
		}

		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'projectsfile_settings' ); ?>
			<input type="hidden" name="action" value="projectsfile_settings">
			<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">

			<?php
			Layout::card_open(
				(string) $section['label'],
				(string) ( $section['description'] ?? '' )
			);

			foreach ( (array) $section['fields'] as $path => $field ) {
				$this->render_field( (string) $path, (array) $field );
			}

			Layout::card_close();
			?>

			<div class="projectsfile-row projectsfile-row--end">
				<button type="submit" class="projectsfile-button projectsfile-button--primary">
					<?php esc_html_e( 'Save settings', 'projectsfile-restaurant-ordering' ); ?>
				</button>
			</div>
		</form>
		<?php
	}

	/**
	 * Render one field.
	 *
	 * @param string               $path  Dotted settings path.
	 * @param array<string, mixed> $field Field definition.
	 * @return void
	 */
	private function render_field( string $path, array $field ): void {
		$type  = (string) ( $field['type'] ?? 'text' );
		$id    = 'projectsfile-' . str_replace( '.', '-', $path );
		$name  = 'settings[' . $path . ']';
		$value = str_starts_with( $path, 'gw.' ) ? $this->gateway_value( $path ) : $this->settings->get( $path );
		$value = $value ?? ( $field['default'] ?? null );

		if ( 'heading' === $type ) {
			printf( '<h3 class="projectsfile-settings-heading">%s</h3>', esc_html( (string) ( $field['label'] ?? '' ) ) );

			if ( ! empty( $field['description'] ) ) {
				printf( '<p class="projectsfile-subtle">%s</p>', esc_html( (string) $field['description'] ) );
			}

			return;
		}

		Layout::field_open(
			(string) ( $field['label'] ?? '' ),
			(string) ( $field['description'] ?? '' ),
			'checkboxes' === $type ? '' : $id
		);

		switch ( $type ) {
			case 'toggle':
				printf(
					'<label class="projectsfile-toggle"><input type="checkbox" id="%1$s" name="%2$s" value="1" %3$s><span class="projectsfile-toggle__track"></span></label>',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( str_starts_with( $path, 'gw.' ) ? (bool) $value : $this->settings->bool( $path ), true, false )
				);
				break;

			case 'select':
				printf( '<select id="%1$s" name="%2$s">', esc_attr( $id ), esc_attr( $name ) );

				foreach ( (array) ( $field['options'] ?? array() ) as $option_value => $label ) {
					printf(
						'<option value="%1$s" %2$s>%3$s</option>',
						esc_attr( (string) $option_value ),
						selected( (string) $value, (string) $option_value, false ),
						esc_html( (string) $label )
					);
				}

				echo '</select>';
				break;

			case 'checkboxes':
				echo '<div class="projectsfile-choices">';

				$selected = is_array( $value ) ? $value : array();

				foreach ( (array) ( $field['options'] ?? array() ) as $option_value => $label ) {
					printf(
						'<label class="projectsfile-choice"><input type="checkbox" name="%1$s[]" value="%2$s" %3$s> <span>%4$s</span></label>',
						esc_attr( $name ),
						esc_attr( (string) $option_value ),
						checked( in_array( (string) $option_value, array_map( 'strval', $selected ), true ), true, false ),
						esc_html( (string) $label )
					);
				}

				echo '</div>';
				break;

			case 'page':
				wp_dropdown_pages(
					array(
						'name'              => esc_attr( $name ),
						'id'                => esc_attr( $id ),
						'selected'          => (int) $value,
						'show_option_none'  => esc_html__( '— None —', 'projectsfile-restaurant-ordering' ),
						'option_none_value' => '0',
					)
				);
				break;

			case 'money':
				printf(
					'<input type="number" step="0.01" min="0" id="%1$s" name="%2$s" value="%3$s" style="max-width:180px">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) Money::from_minor( (int) $value )->to_decimal_string() )
				);
				break;

			case 'color':
				printf(
					'<input type="color" id="%1$s" name="%2$s" value="%3$s" style="max-width:80px;height:34px;padding:2px">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) ( $value ?: '#c8402f' ) )
				);
				break;

			case 'number':
				printf(
					'<input type="number" id="%1$s" name="%2$s" value="%3$s" step="%4$s"%5$s style="max-width:180px">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value ),
					esc_attr( (string) ( $field['step'] ?? '1' ) ),
					isset( $field['min'] ) ? ' min="' . esc_attr( (string) $field['min'] ) . '"' : ''
				);
				break;

			case 'textarea':
				printf(
					'<textarea id="%1$s" name="%2$s" rows="3">%3$s</textarea>',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_textarea( is_scalar( $value ) ? (string) $value : '' )
				);
				break;

			case 'password':
				// A saved secret is never printed back into the page.
				printf(
					'<input type="password" id="%1$s" name="%2$s" value="" autocomplete="new-password" placeholder="%3$s">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( '' !== (string) $value ? __( 'Saved. Leave blank to keep it.', 'projectsfile-restaurant-ordering' ) : (string) ( $field['placeholder'] ?? '' ) )
				);
				break;

			default:
				if ( ! empty( $field['placeholder'] ) ) {
					printf(
						'<input type="%1$s" id="%2$s" name="%3$s" value="%4$s" placeholder="%5$s">',
						esc_attr( 'email' === $type ? 'email' : 'text' ),
						esc_attr( $id ),
						esc_attr( $name ),
						esc_attr( is_scalar( $value ) ? (string) $value : '' ),
						esc_attr( (string) $field['placeholder'] )
					);
					break;
				}

				printf(
					'<input type="%1$s" id="%2$s" name="%3$s" value="%4$s">',
					esc_attr( 'email' === $type ? 'email' : 'text' ),
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( is_scalar( $value ) ? (string) $value : '' )
				);
		}

		if ( ! empty( $field['suffix'] ) ) {
			printf( ' <span class="projectsfile-subtle">%s</span>', esc_html( (string) $field['suffix'] ) );
		}

		Layout::field_close();
	}

	/**
	 * One page picker per storefront page.
	 *
	 * Built from the same list the one-click setup uses, so the two can never
	 * disagree about which pages there are.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function page_fields(): array {
		$fields = array();

		foreach ( $this->pages->definitions() as $key => $page ) {
			$fields[ 'pages.' . $key ] = array(
				'label'       => (string) $page['title'],
				'type'        => 'page',
				'description' => (string) $page['purpose'],
			);
		}

		return $fields;
	}

	/**
	 * The address that creates the missing storefront pages.
	 *
	 * A plain link with a nonce, like WordPress's own Trash links, so it can
	 * sit in a checklist or on the Dashboard as well as on this screen.
	 *
	 * @return string
	 */
	public static function create_pages_url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=projectsfile_create_pages' ), 'projectsfile_create_pages' );
	}

	/**
	 * Create whichever storefront pages are missing.
	 *
	 * @return void
	 */
	public function handle_create_pages(): void {
		$allowed = current_user_can( $this->capability() ) || current_user_can( 'manage_options' );

		// Publishing a page is a WordPress permission as well, whatever
		// ProjectsFile Restaurant Ordering's own roles allow.
		if ( ! $allowed || ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'You do not have permission to create pages.', 'projectsfile-restaurant-ordering' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'projectsfile_create_pages' );

		set_transient( self::report_key(), $this->pages->ensure(), 10 * MINUTE_IN_SECONDS );

		wp_safe_redirect( $this->url( array( 'tab' => 'pages' ) ) );
		exit;
	}

	/**
	 * Where the outcome of the last setup waits for this user.
	 *
	 * @return string
	 */
	private static function report_key(): string {
		return 'projectsfile_pages_report_' . get_current_user_id();
	}

	/**
	 * The storefront pages at a glance, with the one-click setup.
	 *
	 * @return void
	 */
	private function render_pages_overview(): void {
		$report = get_transient( self::report_key() );

		if ( is_array( $report ) ) {
			delete_transient( self::report_key() );
		} else {
			$report = array();
		}

		$failed = array_filter(
			$report,
			static fn( $row ): bool => is_array( $row ) && 'failed' === ( $row['status'] ?? '' )
		);

		if ( ! empty( $failed ) ) {
			Layout::notice(
				esc_html__( 'Some pages could not be created. Check that your account can publish pages, then try again.', 'projectsfile-restaurant-ordering' ),
				'danger'
			);
		} elseif ( ! empty( $report ) ) {
			$menu = $this->pages->url( 'menu' );

			Layout::notice(
				sprintf(
					/* translators: %s: link to the menu page. */
					esc_html__( 'Your storefront is ready. %s and place a test order to walk the whole journey.', 'projectsfile-restaurant-ordering' ),
					'' !== $menu
						? '<a href="' . esc_url( $menu ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open the menu', 'projectsfile-restaurant-ordering' ) . '</a>'
						: esc_html__( 'Open the menu', 'projectsfile-restaurant-ordering' )
				),
				'success'
			);
		}

		$missing = $this->pages->missing();

		Layout::card_open(
			__( 'Your storefront pages', 'projectsfile-restaurant-ordering' ),
			empty( $missing )
				? __( 'Everything a customer needs is in place.', 'projectsfile-restaurant-ordering' )
				: __( 'One click creates whatever is missing and links it all together. Pages you already have are reused, never duplicated.', 'projectsfile-restaurant-ordering' )
		);

		echo '<div class="projectsfile-table-wrap"><table class="projectsfile-table"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Page', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'Status', 'projectsfile-restaurant-ordering' ) );
		printf( '<th class="projectsfile-table__numeric">%s</th>', esc_html__( 'Actions', 'projectsfile-restaurant-ordering' ) );
		echo '</tr></thead><tbody>';

		foreach ( $this->pages->definitions() as $key => $page ) {
			$id      = $this->pages->page_id( (string) $key );
			$outcome = (string) ( $report[ $key ]['status'] ?? '' );

			[ $label, $tone ] = match ( true ) {
				'created' === $outcome       => array( __( 'Created just now', 'projectsfile-restaurant-ordering' ), 'success' ),
				'adopted' === $outcome       => array( __( 'Existing page linked', 'projectsfile-restaurant-ordering' ), 'info' ),
				'failed' === $outcome        => array( __( 'Could not create', 'projectsfile-restaurant-ordering' ), 'danger' ),
				$id > 0                      => array( __( 'Ready', 'projectsfile-restaurant-ordering' ), 'success' ),
				! empty( $page['required'] ) => array( __( 'Missing — needed to take orders', 'projectsfile-restaurant-ordering' ), 'danger' ),
				default                      => array( __( 'Not created', 'projectsfile-restaurant-ordering' ), 'neutral' ),
			};

			echo '<tr><td>';
			printf(
				'<span class="projectsfile-table__primary">%1$s</span><span class="projectsfile-table__meta">%2$s</span>',
				esc_html( (string) $page['title'] ),
				esc_html( (string) $page['purpose'] )
			);
			echo '</td><td>';
			Layout::pill( $label, $tone );
			echo '</td><td class="projectsfile-table__numeric">';

			if ( $id > 0 ) {
				printf(
					'<span class="projectsfile-row projectsfile-row--end"><a class="projectsfile-button projectsfile-button--ghost" href="%1$s" target="_blank" rel="noopener">%2$s</a><a class="projectsfile-button projectsfile-button--ghost" href="%3$s">%4$s</a></span>',
					esc_url( (string) get_permalink( $id ) ),
					esc_html__( 'View', 'projectsfile-restaurant-ordering' ),
					esc_url( (string) get_edit_post_link( $id ) ),
					esc_html__( 'Edit', 'projectsfile-restaurant-ordering' )
				);
			}

			echo '</td></tr>';
		}

		// Dish pages need no setting up, but an owner looking for them should
		// find them here rather than wonder whether they exist.
		$dishes = (int) ( wp_count_posts( PostTypes::ITEM )->publish ?? 0 );
		$sample = get_posts(
			array(
				'post_type'      => PostTypes::ITEM,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		echo '<tr><td>';
		printf(
			'<span class="projectsfile-table__primary">%1$s</span><span class="projectsfile-table__meta">%2$s</span>',
			esc_html__( 'Dish pages', 'projectsfile-restaurant-ordering' ),
			esc_html__( 'Every published dish gets its own page, with its photo, price, allergens and an Add to order button.', 'projectsfile-restaurant-ordering' )
		);
		echo '</td><td>';
		Layout::pill(
			sprintf(
				/* translators: %d: number of dishes. */
				_n( 'Automatic — %d dish', 'Automatic — %d dishes', $dishes, 'projectsfile-restaurant-ordering' ),
				$dishes
			),
			'info'
		);
		echo '</td><td class="projectsfile-table__numeric">';

		if ( ! empty( $sample ) ) {
			printf(
				'<a class="projectsfile-button projectsfile-button--ghost" href="%1$s" target="_blank" rel="noopener">%2$s</a>',
				esc_url( (string) get_permalink( (int) $sample[0] ) ),
				esc_html__( 'View one', 'projectsfile-restaurant-ordering' )
			);
		}

		echo '</td></tr></tbody></table></div>';

		if ( ! empty( $missing ) ) {
			printf(
				'<div class="projectsfile-row projectsfile-row--end" style="margin-top:16px"><a class="projectsfile-button projectsfile-button--primary" href="%1$s">%2$s</a></div>',
				esc_url( self::create_pages_url() ),
				esc_html(
					sprintf(
						/* translators: %d: number of pages. */
						_n( 'Create %d missing page', 'Create %d missing pages', count( $missing ), 'projectsfile-restaurant-ordering' ),
						count( $missing )
					)
				)
			);
		}

		Layout::card_close();
	}

	/**
	 * Save the submitted tab.
	 *
	 * @return void
	 */
	public function handle_post(): void {
		if ( ! current_user_can( $this->capability() ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change settings.', 'projectsfile-restaurant-ordering' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'projectsfile_settings' );

		$tab    = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'general';
		$schema = $this->schema();

		if ( ! isset( $schema[ $tab ] ) ) {
			wp_safe_redirect( $this->url() );
			exit;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised per field below.
		$submitted = isset( $_POST['settings'] ) ? (array) wp_unslash( $_POST['settings'] ) : array();

		$gateways = get_option( 'projectsfile_gateways', array() );
		$gateways = is_array( $gateways ) ? $gateways : array();

		foreach ( (array) $schema[ $tab ]['fields'] as $path => $field ) {
			$path = (string) $path;
			$type = (string) ( $field['type'] ?? 'text' );

			if ( 'heading' === $type ) {
				continue;
			}

			$raw   = $submitted[ $path ] ?? null;
			$value = $this->sanitize( $type, $raw, (array) $field );

			if ( str_starts_with( $path, 'gw.' ) ) {
				list( , $gateway, $key ) = explode( '.', $path, 3 );

				// A blank secret means "keep the saved one".
				if ( 'password' === $type && '' === $value ) {
					continue;
				}

				$gateways[ $gateway ][ $key ] = $value;

				continue;
			}

			$this->settings->set( $path, $value );
		}

		if ( 'payments' === $tab ) {
			update_option( 'projectsfile_gateways', $gateways, false );
		}

		$this->settings->flush();

		/*
		 * Repair the roles while we are here. Capabilities live in a stored
		 * option that a role editor, a migration or a restored backup can
		 * leave incomplete, and the symptom is a screen quietly missing from
		 * the menu rather than an error. Saving settings is the one action an
		 * administrator reliably reaches when something looks wrong, so it is
		 * the right place to put the repair.
		 */
		Installer::register_roles();

		wp_safe_redirect(
			add_query_arg(
				array(
					'tab'     => $tab,
					'updated' => '1',
				),
				$this->url()
			)
		);
		exit;
	}

	/**
	 * Sanitise one submitted value by field type.
	 *
	 * @param string               $type  Field type.
	 * @param mixed                $raw   Raw submitted value.
	 * @param array<string, mixed> $field Field definition.
	 * @return mixed
	 */
	private function sanitize( string $type, mixed $raw, array $field ): mixed {
		return match ( $type ) {
			'toggle'     => ! empty( $raw ),
			'number'     => 'any' === ( $field['step'] ?? '' ) ? max( 0.0, (float) $raw ) : (int) $raw,
			'page'       => (int) $raw,
			'money'      => Money::from_major( is_scalar( $raw ) ? (string) $raw : '0' )->minor(),
			'email'      => sanitize_text_field( (string) $raw ),
			'textarea'   => sanitize_textarea_field( is_scalar( $raw ) ? (string) $raw : '' ),
			'color'      => sanitize_hex_color( (string) $raw ) ?? '#c8402f',
			'checkboxes' => array_values(
				array_intersect(
					array_map( 'sanitize_key', (array) $raw ),
					array_map( 'strval', array_keys( (array) ( $field['options'] ?? array() ) ) )
				)
			),
			'select'     => array_key_exists( (string) $raw, (array) ( $field['options'] ?? array() ) )
				? (string) $raw
				: (string) array_key_first( (array) ( $field['options'] ?? array() ) ),
			default      => sanitize_text_field( is_scalar( $raw ) ? (string) $raw : '' ),
		};
	}

	/**
	 * Fields for every payment method, from each method's own definition.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function payment_fields(): array {
		$fields = array();

		foreach ( \ProjectsFile\Plugin::instance()->get( GatewayRegistry::class )->all() as $gateway ) {
			$id = $gateway->id();

			$fields[ 'gw.' . $id . '.heading' ] = array(
				'type'        => 'heading',
				'label'       => match ( $id ) {
					'cash'          => __( 'Cash', 'projectsfile-restaurant-ordering' ),
					'bank_transfer' => __( 'Bank transfer', 'projectsfile-restaurant-ordering' ),
					'stripe'        => __( 'Card payments (Stripe)', 'projectsfile-restaurant-ordering' ),
					default         => $gateway->title(),
				},
				'description' => 'stripe' === $id
					? __( 'Customers pay on Stripe’s secure page and come back to your site. Needs a free Stripe account; Stripe charges its usual card fees.', 'projectsfile-restaurant-ordering' )
					: '',
			);

			foreach ( $gateway->settings_fields() as $key => $field ) {
				// "Available for" is not enforced at checkout yet; offering it would mislead.
				if ( 'services' === $key ) {
					continue;
				}

				if ( 'title' === $key ) {
					$field['placeholder'] = $gateway->title();
				}

				$fields[ 'gw.' . $id . '.' . $key ] = $field;
			}
		}

		return $fields;
	}

	/**
	 * A stored payment method setting.
	 *
	 * @param string $path `gw.{gateway}.{key}`.
	 * @return mixed
	 */
	private function gateway_value( string $path ): mixed {
		list( , $gateway, $key ) = array_pad( explode( '.', $path, 3 ), 3, '' );

		$all    = get_option( 'projectsfile_gateways', array() );
		$stored = is_array( $all ) && isset( $all[ $gateway ] ) && is_array( $all[ $gateway ] ) ? $all[ $gateway ] : array();

		if ( 'enabled' === $key && ! array_key_exists( 'enabled', $stored ) ) {
			// Cash is on until someone switches it off.
			return 'cash' === $gateway;
		}

		return $stored[ $key ] ?? '';
	}

	/**
	 * Timezone choices, with "follow the site" first.
	 *
	 * @return array<string, string>
	 */
	private function timezone_choices(): array {
		$choices = array(
			'site' => sprintf(
				/* translators: %s: the site's timezone string. */
				__( 'Same as WordPress (%s)', 'projectsfile-restaurant-ordering' ),
				wp_timezone_string()
			),
		);

		foreach ( timezone_identifiers_list() as $identifier ) {
			$choices[ $identifier ] = $identifier;
		}

		unset( $identifier );

		return $choices;
	}
}
