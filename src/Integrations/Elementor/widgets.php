<?php
/**
 * Elementor widget classes.
 *
 * Loaded only after Elementor has booted, because every class here extends
 * `\Elementor\Widget_Base` — which does not exist otherwise, and extending a
 * missing class is a fatal, not a warning.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
	return;
}

if ( ! class_exists( 'ProjectsFile_Elementor_Widget' ) ) {
	/**
	 * A widget that renders one ProjectsFile Restaurant Ordering shortcode.
	 *
	 * One class handles every widget: they differ only in name, icon and
	 * controls, all of which come from the definition array. Five near-identical
	 * subclasses would be five places to fix the same bug.
	 */
	class ProjectsFile_Elementor_Widget extends \Elementor\Widget_Base {

		/**
		 * Widget key.
		 *
		 * @var string
		 */
		private string $key;

		/**
		 * Widget definition.
		 *
		 * @var array<string, mixed>
		 */
		private array $definition;

		/**
		 * Constructor.
		 *
		 * @param array<string, mixed> $data       Elementor element data.
		 * @param array<string, mixed>|null $args  Elementor arguments.
		 * @param string               $key        Widget key.
		 * @param array<string, mixed> $definition Widget definition.
		 */
		public function __construct( $data = array(), $args = null, string $key = '', array $definition = array() ) {
			$this->key        = $key;
			$this->definition = $definition;

			parent::__construct( $data, $args );
		}

		/**
		 * Widget name.
		 *
		 * @return string
		 */
		public function get_name(): string {
			return $this->key;
		}

		/**
		 * Widget title.
		 *
		 * @return string
		 */
		public function get_title(): string {
			return (string) ( $this->definition['title'] ?? 'ProjectsFile Restaurant Ordering' );
		}

		/**
		 * Widget icon.
		 *
		 * @return string
		 */
		public function get_icon(): string {
			return (string) ( $this->definition['icon'] ?? 'eicon-food' );
		}

		/**
		 * Panel categories.
		 *
		 * @return array<int, string>
		 */
		public function get_categories(): array {
			return array( 'projectsfile' );
		}

		/**
		 * Search keywords.
		 *
		 * @return array<int, string>
		 */
		public function get_keywords(): array {
			return array( 'projectsfile', 'restaurant', 'menu', 'food', 'order' );
		}

		/**
		 * Register the controls declared in the definition.
		 *
		 * @return void
		 */
		protected function register_controls(): void {
			$this->start_controls_section(
				'content',
				array(
					'label' => __( 'Settings', 'projectsfile-restaurant-ordering' ),
					'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
				)
			);

			foreach ( (array) ( $this->definition['controls'] ?? array() ) as $name => $control ) {
				$type = 'select' === ( $control['type'] ?? 'text' )
					? \Elementor\Controls_Manager::SELECT
					: \Elementor\Controls_Manager::TEXT;

				$args = array(
					'label'   => (string) $control['label'],
					'type'    => $type,
					'default' => (string) ( $control['default'] ?? '' ),
				);

				if ( isset( $control['options'] ) ) {
					$args['options'] = (array) $control['options'];
				}

				$this->add_control( (string) $name, $args );
			}

			// Nothing to configure? Say so, rather than showing an empty panel.
			if ( empty( $this->definition['controls'] ) ) {
				$this->add_control(
					'notice',
					array(
						'type'            => \Elementor\Controls_Manager::RAW_HTML,
						'raw'             => esc_html__( 'This widget has no settings. It uses your ProjectsFile Restaurant Ordering settings.', 'projectsfile-restaurant-ordering' ),
						'content_classes' => 'elementor-descriptor',
					)
				);
			}

			$this->end_controls_section();
		}

		/**
		 * Render the widget by running its shortcode.
		 *
		 * @return void
		 */
		protected function render(): void {
			$settings  = $this->get_settings_for_display();
			$shortcode = (string) ( $this->definition['shortcode'] ?? '' );

			if ( '' === $shortcode ) {
				return;
			}

			$attributes = '';

			foreach ( (array) ( $this->definition['controls'] ?? array() ) as $name => $control ) {
				$value = $settings[ $name ] ?? '';

				if ( '' === $value ) {
					continue;
				}

				$attributes .= sprintf( ' %1$s="%2$s"', sanitize_key( (string) $name ), esc_attr( (string) $value ) );
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Shortcode output escapes itself.
			echo do_shortcode( '[' . $shortcode . $attributes . ']' );
		}
	}
}

if ( ! function_exists( 'projectsfile_elementor_widgets' ) ) {
	/**
	 * Build one widget instance per definition.
	 *
	 * @return array<int, ProjectsFile_Elementor_Widget>
	 */
	function projectsfile_elementor_widgets(): array {
		$widgets = array();

		$modules = \ProjectsFile\Plugin::instance()->get( \ProjectsFile\Modules\ModuleRegistry::class );

		foreach ( \ProjectsFile\Integrations\Elementor\ElementorIntegration::definitions() as $key => $definition ) {
			if ( ! empty( $definition['module'] ) && ! $modules->is_booted( (string) $definition['module'] ) ) {
				continue;
			}

			$widgets[] = new ProjectsFile_Elementor_Widget( array(), null, $key, $definition );
		}

		return $widgets;
	}
}
