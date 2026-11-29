<?php
/**
 * Menu item editing screens.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Domain\Menu;

use ProjectsFile\Database\Schema;
use ProjectsFile\Support\Money;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

/**
 * Everything that makes a menu item editable from wp-admin.
 *
 * The item's price, kitchen routing and limits live in post meta. Meta whose
 * key begins with an underscore is protected, so WordPress will not show it
 * in the Custom Fields panel and the block editor will not surface it either.
 * Registering the meta for REST is what the API needs; it is not an editing
 * interface, and without the boxes below there was no way to put a price on a
 * dish from the admin at all.
 *
 * The classic editor is used rather than the block editor. A dish description
 * is one paragraph, blocks add nothing to it, and meta boxes are a second
 * class citizen in the block editor — which is the wrong trade when the meta
 * *is* the item and the prose is an afterthought.
 */
final class ItemEditor {

	/**
	 * Nonce action for the meta boxes.
	 */
	private const NONCE = 'projectsfile_item_meta';

	/**
	 * Courses an item can belong to.
	 *
	 * @return array<string, string>
	 */
	public static function courses(): array {
		return array(
			''         => __( '— Not set —', 'projectsfile-restaurant-ordering' ),
			'starter'  => __( 'Starter', 'projectsfile-restaurant-ordering' ),
			'main'     => __( 'Main', 'projectsfile-restaurant-ordering' ),
			'side'     => __( 'Side', 'projectsfile-restaurant-ordering' ),
			'dessert'  => __( 'Dessert', 'projectsfile-restaurant-ordering' ),
			'drink'    => __( 'Drink', 'projectsfile-restaurant-ordering' ),
		);
	}

	/**
	 * Spice levels, from none to hot.
	 *
	 * @return array<int, string>
	 */
	public static function spice_levels(): array {
		return array(
			0 => __( 'None', 'projectsfile-restaurant-ordering' ),
			1 => __( 'Mild', 'projectsfile-restaurant-ordering' ),
			2 => __( 'Medium', 'projectsfile-restaurant-ordering' ),
			3 => __( 'Hot', 'projectsfile-restaurant-ordering' ),
		);
	}

	/**
	 * Wire the admin hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'add_meta_boxes_' . PostTypes::ITEM, array( $this, 'add_meta_boxes' ) );
		add_action( 'save_post_' . PostTypes::ITEM, array( $this, 'save' ), 10, 2 );

		add_filter( 'use_block_editor_for_post_type', array( $this, 'use_classic_editor' ), 10, 2 );
		add_filter( 'enter_title_here', array( $this, 'title_placeholder' ), 10, 2 );

		add_filter( 'manage_' . PostTypes::ITEM . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . PostTypes::ITEM . '_posts_custom_column', array( $this, 'column' ), 10, 2 );
		add_filter( 'manage_edit-' . PostTypes::ITEM . '_sortable_columns', array( $this, 'sortable_columns' ) );
		add_action( 'pre_get_posts', array( $this, 'sort_by_price' ) );
		add_action( 'restrict_manage_posts', array( $this, 'category_filter' ) );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Edit menu items in the classic editor.
	 *
	 * @param bool   $enabled   Whether the block editor is on.
	 * @param string $post_type The post type being edited.
	 * @return bool
	 */
	public function use_classic_editor( bool $enabled, string $post_type ): bool {
		if ( PostTypes::ITEM !== $post_type ) {
			return $enabled;
		}

		/**
		 * Filter whether menu items use the block editor.
		 *
		 * Return true to hand the description back to blocks.
		 *
		 * @since 1.0.3
		 *
		 * @param bool $enabled Whether to use the block editor.
		 */
		return (bool) apply_filters( 'projectsfile_item_block_editor', false );
	}

	/**
	 * A title placeholder that says what belongs in the box.
	 *
	 * @param string  $text The placeholder.
	 * @param WP_Post $post The post being edited.
	 * @return string
	 */
	public function title_placeholder( string $text, WP_Post $post ): string {
		return PostTypes::ITEM === $post->post_type
			? __( 'Dish name, as the customer reads it', 'projectsfile-restaurant-ordering' )
			: $text;
	}

	/* ---------------------------------------------------------------------
	 * Meta boxes
	 * ------------------------------------------------------------------ */

	/**
	 * Register the boxes.
	 *
	 * @return void
	 */
	public function add_meta_boxes(): void {
		add_meta_box(
			'projectsfile-item-price',
			__( 'Price & availability', 'projectsfile-restaurant-ordering' ),
			array( $this, 'render_price_box' ),
			PostTypes::ITEM,
			'normal',
			'high'
		);

		add_meta_box(
			'projectsfile-item-kitchen',
			__( 'Kitchen & service', 'projectsfile-restaurant-ordering' ),
			array( $this, 'render_kitchen_box' ),
			PostTypes::ITEM,
			'normal',
			'default'
		);

		add_meta_box(
			'projectsfile-item-options',
			__( 'Options', 'projectsfile-restaurant-ordering' ),
			array( $this, 'render_options_box' ),
			PostTypes::ITEM,
			'normal',
			'default'
		);
	}

	/**
	 * Price, sale price, cost and stock state.
	 *
	 * @param WP_Post $post The item.
	 * @return void
	 */
	public function render_price_box( WP_Post $post ): void {
		wp_nonce_field( self::NONCE, 'projectsfile_item_nonce' );

		$currency = Money::store_currency();
		$symbol   = Money::symbol( $currency );
		$decimals = Money::decimals_for( $currency );
		$step     = $decimals > 0 ? '0.' . str_repeat( '0', $decimals - 1 ) . '1' : '1';

		echo '<div class="projectsfile-fields">';
		echo '<div class="projectsfile-fields__grid">';

		$this->money_field(
			'price',
			__( 'Price', 'projectsfile-restaurant-ordering' ),
			$this->money_value( $post->ID, '_projectsfile_price' ),
			$symbol,
			$step,
			__( 'What the customer pays. Required before the item can be ordered.', 'projectsfile-restaurant-ordering' )
		);

		$this->money_field(
			'sale_price',
			__( 'Sale price', 'projectsfile-restaurant-ordering' ),
			$this->money_value( $post->ID, '_projectsfile_sale_price' ),
			$symbol,
			$step,
			__( 'Optional. Only applied while it is below the price above.', 'projectsfile-restaurant-ordering' )
		);

		$this->money_field(
			'cost',
			__( 'Cost to make', 'projectsfile-restaurant-ordering' ),
			$this->money_value( $post->ID, '_projectsfile_cost' ),
			$symbol,
			$step,
			__( 'Never shown to customers. Used for margin in reports.', 'projectsfile-restaurant-ordering' )
		);

		$this->text_field(
			'sku',
			__( 'SKU', 'projectsfile-restaurant-ordering' ),
			(string) get_post_meta( $post->ID, '_projectsfile_sku', true ),
			__( 'Your own code for the dish. The till can search on it, so a barcode scanner works.', 'projectsfile-restaurant-ordering' )
		);

		echo '</div>';

		echo '<div class="projectsfile-fields__grid">';

		$available = get_post_meta( $post->ID, '_projectsfile_is_available', true );

		$this->toggle_field(
			'is_available',
			__( 'Available to order', 'projectsfile-restaurant-ordering' ),
			'' === $available ? true : (bool) $available,
			__( 'Turn off to take the dish off the menu without unpublishing it.', 'projectsfile-restaurant-ordering' )
		);

		$this->number_field(
			'max_per_order',
			__( 'Maximum per order', 'projectsfile-restaurant-ordering' ),
			(int) get_post_meta( $post->ID, '_projectsfile_max_per_order', true ),
			0,
			99,
			__( 'Zero means no limit.', 'projectsfile-restaurant-ordering' )
		);

		echo '</div>';
		echo '</div>';
	}

	/**
	 * Where the dish is made, and how it is served.
	 *
	 * @param WP_Post $post The item.
	 * @return void
	 */
	public function render_kitchen_box( WP_Post $post ): void {
		echo '<div class="projectsfile-fields">';

		$this->textarea_field(
			'ingredients',
			__( 'What is in it', 'projectsfile-restaurant-ordering' ),
			(string) get_post_meta( $post->ID, '_projectsfile_ingredients', true ),
			__( 'Shown to customers under the description. Allergens are a separate, exact list — set those in the Allergens box.', 'projectsfile-restaurant-ordering' )
		);

		echo '<div class="projectsfile-fields__grid projectsfile-fields__grid--spaced">';

		$this->text_field(
			'station',
			__( 'Kitchen station', 'projectsfile-restaurant-ordering' ),
			(string) get_post_meta( $post->ID, '_projectsfile_station', true ),
			__( 'Sends the ticket to the right printer and the right column on the kitchen screen.', 'projectsfile-restaurant-ordering' ),
			'projectsfile-stations'
		);

		$this->select_field(
			'course',
			__( 'Course', 'projectsfile-restaurant-ordering' ),
			(string) get_post_meta( $post->ID, '_projectsfile_course', true ),
			self::courses(),
			__( 'Groups the ticket so starters do not leave with the mains.', 'projectsfile-restaurant-ordering' )
		);

		$this->number_field(
			'prep_minutes',
			__( 'Preparation time', 'projectsfile-restaurant-ordering' ),
			(int) get_post_meta( $post->ID, '_projectsfile_prep_minutes', true ),
			0,
			240,
			__( 'Minutes. Used to quote a collection time.', 'projectsfile-restaurant-ordering' )
		);

		$this->text_field(
			'serves',
			__( 'Serves', 'projectsfile-restaurant-ordering' ),
			(string) get_post_meta( $post->ID, '_projectsfile_serves', true ),
			__( 'Free text, e.g. "1–2 people".', 'projectsfile-restaurant-ordering' )
		);

		$this->number_field(
			'calories',
			__( 'Calories', 'projectsfile-restaurant-ordering' ),
			(int) get_post_meta( $post->ID, '_projectsfile_calories', true ),
			0,
			10000,
			__( 'kcal per serving. Leave at zero when not known.', 'projectsfile-restaurant-ordering' )
		);

		$this->spice_field( (int) get_post_meta( $post->ID, '_projectsfile_spice_level', true ) );

		echo '</div>';

		$this->stations_datalist();

		echo '</div>';
	}

	/**
	 * The option groups attached to this item.
	 *
	 * @param WP_Post $post The item.
	 * @return void
	 */
	public function render_options_box( WP_Post $post ): void {
		$attached = $this->attached_groups( $post->ID );

		echo '<div class="projectsfile-fields projectsfile-options" data-projectsfile-options>';

		printf(
			'<p class="projectsfile-fields__intro">%s</p>',
			esc_html__( 'Choices the customer makes when ordering this dish — size, base, extras. Groups are reusable: build one and attach it to every item that needs it.', 'projectsfile-restaurant-ordering' )
		);

		echo '<div class="projectsfile-options__list" data-options-list>';

		if ( empty( $attached ) ) {
			printf(
				'<p class="projectsfile-options__blank">%s</p>',
				esc_html__( 'No option groups on this dish yet.', 'projectsfile-restaurant-ordering' )
			);
		}

		foreach ( $attached as $group ) {
			$this->option_row( $group );
		}

		echo '</div>';

		printf(
			'<p class="projectsfile-options__actions">
				<button type="button" class="button" data-options-add>%1$s</button>
				<a class="projectsfile-options__manage" href="%2$s">%3$s</a>
			</p>',
			esc_html__( 'Attach an option group', 'projectsfile-restaurant-ordering' ),
			esc_url( admin_url( 'admin.php?page=projectsfile-manage&resource=modifier-groups' ) ),
			esc_html__( 'Create and edit groups', 'projectsfile-restaurant-ordering' )
		);

		echo '</div>';
	}

	/**
	 * One attached option group, as a removable row.
	 *
	 * @param array<string, mixed> $group Group row.
	 * @return void
	 */
	private function option_row( array $group ): void {
		printf(
			'<div class="projectsfile-options__row" data-option-row="%1$d">
				<input type="hidden" name="projectsfile_item[option_groups][]" value="%1$d">
				<span class="projectsfile-options__name">%2$s</span>
				<span class="projectsfile-options__meta">%3$s</span>
				<button type="button" class="projectsfile-options__remove" data-options-remove aria-label="%4$s">&times;</button>
			</div>',
			(int) $group['id'],
			esc_html( (string) $group['name'] ),
			esc_html( $this->group_summary( $group ) ),
			esc_attr(
				sprintf(
					/* translators: %s: option group name. */
					__( 'Remove %s', 'projectsfile-restaurant-ordering' ),
					(string) $group['name']
				)
			)
		);
	}

	/**
	 * A one-line summary of how a group behaves.
	 *
	 * @param array<string, mixed> $group Group row.
	 * @return string
	 */
	private function group_summary( array $group ): string {
		$parts = array();

		$parts[] = 'multiple' === (string) ( $group['type'] ?? 'single' )
			? __( 'Choose several', 'projectsfile-restaurant-ordering' )
			: __( 'Choose one', 'projectsfile-restaurant-ordering' );

		if ( ! empty( $group['is_required'] ) ) {
			$parts[] = __( 'required', 'projectsfile-restaurant-ordering' );
		}

		$options = (int) ( $group['option_count'] ?? 0 );

		$parts[] = sprintf(
			/* translators: %d: number of options in the group. */
			_n( '%d option', '%d options', $options, 'projectsfile-restaurant-ordering' ),
			$options
		);

		return implode( ' · ', $parts );
	}

	/* ---------------------------------------------------------------------
	 * Saving
	 * ------------------------------------------------------------------ */

	/**
	 * Persist the boxes.
	 *
	 * @param int     $post_id The item.
	 * @param WP_Post $post    The post object.
	 * @return void
	 */
	public function save( int $post_id, WP_Post $post ): void {
		if ( ! isset( $_POST['projectsfile_item_nonce'] ) ) {
			return;
		}

		check_admin_referer( self::NONCE, 'projectsfile_item_nonce' );

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is sanitised below.
		$raw = isset( $_POST['projectsfile_item'] ) ? (array) wp_unslash( $_POST['projectsfile_item'] ) : array();

		foreach ( array( 'price', 'sale_price', 'cost' ) as $key ) {
			$value = trim( (string) ( $raw[ $key ] ?? '' ) );

			// A blank price is zero, not "leave whatever was there before":
			// clearing a sale price has to actually end the sale.
			update_post_meta(
				$post_id,
				'_projectsfile_' . $key,
				'' === $value ? 0 : max( 0, Money::from_major( $value )->minor() )
			);
		}

		update_post_meta( $post_id, '_projectsfile_sku', sanitize_text_field( (string) ( $raw['sku'] ?? '' ) ) );
		update_post_meta( $post_id, '_projectsfile_station', sanitize_text_field( (string) ( $raw['station'] ?? '' ) ) );
		update_post_meta( $post_id, '_projectsfile_serves', sanitize_text_field( (string) ( $raw['serves'] ?? '' ) ) );
		update_post_meta( $post_id, '_projectsfile_ingredients', sanitize_textarea_field( (string) ( $raw['ingredients'] ?? '' ) ) );

		$course = sanitize_key( (string) ( $raw['course'] ?? '' ) );

		update_post_meta(
			$post_id,
			'_projectsfile_course',
			array_key_exists( $course, self::courses() ) ? $course : ''
		);

		update_post_meta( $post_id, '_projectsfile_prep_minutes', min( 240, absint( $raw['prep_minutes'] ?? 0 ) ) );
		update_post_meta( $post_id, '_projectsfile_calories', min( 10000, absint( $raw['calories'] ?? 0 ) ) );
		update_post_meta( $post_id, '_projectsfile_max_per_order', min( 99, absint( $raw['max_per_order'] ?? 0 ) ) );
		update_post_meta( $post_id, '_projectsfile_spice_level', min( 3, absint( $raw['spice_level'] ?? 0 ) ) );

		// An unchecked checkbox sends nothing, so absence is the "off" signal.
		update_post_meta( $post_id, '_projectsfile_is_available', empty( $raw['is_available'] ) ? 0 : 1 );

		$this->save_option_groups( $post_id, (array) ( $raw['option_groups'] ?? array() ) );
	}

	/**
	 * Rewrite the item's option group links.
	 *
	 * @param int                $post_id The item.
	 * @param array<int, mixed>  $ids     Group ids, in display order.
	 * @return void
	 */
	private function save_option_groups( int $post_id, array $ids ): void {
		global $wpdb;

		$pivot = Schema::table( 'item_modifier_groups' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $pivot, array( 'item_id' => $post_id ), array( '%d' ) );

		$order = 0;

		foreach ( $ids as $id ) {
			$id = absint( $id );

			if ( 0 === $id ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$pivot,
				array(
					'item_id'    => $post_id,
					'group_id'   => $id,
					'sort_order' => $order++,
				),
				array( '%d', '%d', '%d' )
			);
		}
	}

	/* ---------------------------------------------------------------------
	 * The list screen
	 * ------------------------------------------------------------------ */

	/**
	 * Columns that make the list readable as a menu.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function columns( array $columns ): array {
		$out = array();

		foreach ( $columns as $key => $label ) {
			if ( 'title' === $key ) {
				$out['projectsfile_thumb'] = '<span class="screen-reader-text">' . esc_html__( 'Photo', 'projectsfile-restaurant-ordering' ) . '</span>';
			}

			$out[ $key ] = $label;

			if ( 'title' === $key ) {
				$out['projectsfile_price']  = __( 'Price', 'projectsfile-restaurant-ordering' );
				$out['projectsfile_status'] = __( 'On the menu', 'projectsfile-restaurant-ordering' );
			}
		}

		return $out;
	}

	/**
	 * Render one custom column.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id The item.
	 * @return void
	 */
	public function column( string $column, int $post_id ): void {
		if ( 'projectsfile_thumb' === $column ) {
			$thumb = get_the_post_thumbnail( $post_id, array( 40, 40 ) );

			echo $thumb
				? wp_kses_post( $thumb )
				: '<span class="projectsfile-list__nothumb" aria-hidden="true"></span>';

			return;
		}

		if ( 'projectsfile_price' === $column ) {
			$price = (int) get_post_meta( $post_id, '_projectsfile_price', true );
			$sale  = (int) get_post_meta( $post_id, '_projectsfile_sale_price', true );

			if ( 0 === $price ) {
				printf(
					'<span class="projectsfile-list__noprice">%s</span>',
					esc_html__( 'No price set', 'projectsfile-restaurant-ordering' )
				);

				return;
			}

			if ( $sale > 0 && $sale < $price ) {
				printf(
					'<del>%1$s</del> <strong>%2$s</strong>',
					esc_html( Money::from_minor( $price )->format() ),
					esc_html( Money::from_minor( $sale )->format() )
				);

				return;
			}

			echo esc_html( Money::from_minor( $price )->format() );

			return;
		}

		if ( 'projectsfile_status' === $column ) {
			$available = get_post_meta( $post_id, '_projectsfile_is_available', true );
			$on        = '' === $available ? true : (bool) $available;

			printf(
				'<span class="projectsfile-list__state projectsfile-list__state--%1$s">%2$s</span>',
				$on ? 'on' : 'off',
				esc_html( $on ? __( 'Available', 'projectsfile-restaurant-ordering' ) : __( 'Sold out', 'projectsfile-restaurant-ordering' ) )
			);
		}
	}

	/**
	 * Let the price column sort.
	 *
	 * @param array<string, string> $columns Sortable columns.
	 * @return array<string, string>
	 */
	public function sortable_columns( array $columns ): array {
		$columns['projectsfile_price'] = 'projectsfile_price';

		return $columns;
	}

	/**
	 * Order the list by price when that column is clicked.
	 *
	 * @param WP_Query $query The query.
	 * @return void
	 */
	public function sort_by_price( WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}

		if ( PostTypes::ITEM !== $query->get( 'post_type' ) || 'projectsfile_price' !== $query->get( 'orderby' ) ) {
			return;
		}

		$query->set( 'meta_key', '_projectsfile_price' );
		$query->set( 'orderby', 'meta_value_num' );
	}

	/**
	 * A category dropdown above the list.
	 *
	 * @param string $post_type The post type being listed.
	 * @return void
	 */
	public function category_filter( string $post_type ): void {
		if ( PostTypes::ITEM !== $post_type ) {
			return;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => PostTypes::CATEGORY,
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter.
		$current = isset( $_GET[ PostTypes::CATEGORY ] ) ? sanitize_title( wp_unslash( (string) $_GET[ PostTypes::CATEGORY ] ) ) : '';

		printf( '<select name="%s">', esc_attr( PostTypes::CATEGORY ) );
		printf( '<option value="">%s</option>', esc_html__( 'All categories', 'projectsfile-restaurant-ordering' ) );

		foreach ( $terms as $term ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $term->slug ),
				selected( $current, $term->slug, false ),
				esc_html( $term->name )
			);
		}

		echo '</select>';
	}

	/* ---------------------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------------------ */

	/**
	 * Load the editor's script on the item screens only.
	 *
	 * @param string $hook_suffix Current admin screen.
	 * @return void
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php', 'edit.php' ), true ) ) {
			return;
		}

		$screen = get_current_screen();

		if ( null === $screen || PostTypes::ITEM !== $screen->post_type ) {
			return;
		}

		// The dish form picks a photo out of the media library.
		wp_enqueue_media();

		wp_enqueue_script(
			'projectsfile-item',
			PROJECTSFILE_ASSETS_URL . 'admin/js/item.js',
			array(),
			PROJECTSFILE_VERSION,
			true
		);

		wp_localize_script(
			'projectsfile-item',
			'projectsfileItem',
			array(
				'root'     => esc_url_raw( rest_url( 'projectsfile/v1/' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'listUrl'  => admin_url( 'edit.php?post_type=' . PostTypes::ITEM ),
				'groupsUrl' => admin_url( 'admin.php?page=projectsfile-manage&resource=modifier-groups' ),
				'currency' => Money::js_settings(),
				'i18n'     => array(
					'attach'                 => __( 'Attach an option group', 'projectsfile-restaurant-ordering' ),
					'attachHelp'             => __( 'Pick a group to add to this dish. Attaching a group does not change it for other dishes.', 'projectsfile-restaurant-ordering' ),
					'noGroups'               => __( 'No option groups yet', 'projectsfile-restaurant-ordering' ),
					'noGroupsHelp'           => __( 'Build a group first — size, base, extras — then attach it here.', 'projectsfile-restaurant-ordering' ),
					'createGroup'            => __( 'Create a group', 'projectsfile-restaurant-ordering' ),
					'allAttached'            => __( 'Every group is already on this dish.', 'projectsfile-restaurant-ordering' ),
					'add'                    => __( 'Add', 'projectsfile-restaurant-ordering' ),
					'close'                  => __( 'Close', 'projectsfile-restaurant-ordering' ),
					'blank'                  => __( 'No option groups on this dish yet.', 'projectsfile-restaurant-ordering' ),
					'chooseOne'              => __( 'Choose one', 'projectsfile-restaurant-ordering' ),
					'chooseSeveral'          => __( 'Choose several', 'projectsfile-restaurant-ordering' ),
					'required'               => __( 'required', 'projectsfile-restaurant-ordering' ),
					/* translators: %d: number of options in the group. */
					'optionCount'            => __( '%d option(s)', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: option group name. */
					'remove'                 => __( 'Remove %s', 'projectsfile-restaurant-ordering' ),
					'addDish'                => __( 'Add a dish', 'projectsfile-restaurant-ordering' ),
					'addCategory'            => __( 'Add a category', 'projectsfile-restaurant-ordering' ),
					'longWay'                => __( 'Blank editor', 'projectsfile-restaurant-ordering' ),
					'required'               => __( 'required', 'projectsfile-restaurant-ordering' ),
					'name'                   => __( 'Dish name', 'projectsfile-restaurant-ordering' ),
					'namePlaceholder'        => __( 'Margherita pizza', 'projectsfile-restaurant-ordering' ),
					'price'                  => __( 'Price', 'projectsfile-restaurant-ordering' ),
					'priceHelp'              => __( 'A dish with no price cannot be ordered.', 'projectsfile-restaurant-ordering' ),
					'salePrice'              => __( 'Sale price', 'projectsfile-restaurant-ordering' ),
					'category'               => __( 'Category', 'projectsfile-restaurant-ordering' ),
					'categoryHelp'           => __( 'Categories are the sections your menu is grouped into — Starters, Mains, Drinks.', 'projectsfile-restaurant-ordering' ),
					'noCategory'             => __( '— No category —', 'projectsfile-restaurant-ordering' ),
					'newCategory'            => __( 'New', 'projectsfile-restaurant-ordering' ),
					'newCategoryPrompt'      => __( 'Name the new category, e.g. Starters', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: category name. */
					'categoryAdded'          => __( '%s added', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: category name. */
					'categoryExists'         => __( '%s already existed, and is now selected', 'projectsfile-restaurant-ordering' ),
					'categoryFormHelp'       => __( 'Categories are the sections your menu is grouped into. Add as many as you need — the box stays open.', 'projectsfile-restaurant-ordering' ),
					'categoryName'           => __( 'Category name', 'projectsfile-restaurant-ordering' ),
					'categoryPlaceholder'    => __( 'Starters', 'projectsfile-restaurant-ordering' ),
					'categoryRequired'       => __( 'Give the category a name.', 'projectsfile-restaurant-ordering' ),
					'categoryNew'            => __( 'Added', 'projectsfile-restaurant-ordering' ),
					'categoryExisted'        => __( 'Already existed', 'projectsfile-restaurant-ordering' ),
					'addPhoto'               => __( 'Add a photo', 'projectsfile-restaurant-ordering' ),
					'removePhoto'            => __( 'Remove photo', 'projectsfile-restaurant-ordering' ),
					'choosePhoto'            => __( 'Choose a photo for this dish', 'projectsfile-restaurant-ordering' ),
					'usePhoto'               => __( 'Use this photo', 'projectsfile-restaurant-ordering' ),
					'noMedia'                => __( 'The media library did not load. Reload the page and try again.', 'projectsfile-restaurant-ordering' ),
					'aboutTitle'             => __( 'What it is', 'projectsfile-restaurant-ordering' ),
					'aboutHelp'              => __( 'Description, ingredients, calories, prep time', 'projectsfile-restaurant-ordering' ),
					'description'            => __( 'Description', 'projectsfile-restaurant-ordering' ),
					'descriptionPlaceholder' => __( 'One line the customer reads under the name.', 'projectsfile-restaurant-ordering' ),
					'ingredients'            => __( 'Ingredients', 'projectsfile-restaurant-ordering' ),
					'ingredientsPlaceholder' => __( 'Tomato, mozzarella, basil, olive oil', 'projectsfile-restaurant-ordering' ),
					'calories'               => __( 'Calories', 'projectsfile-restaurant-ordering' ),
					'caloriesHelp'           => __( 'kcal per serving', 'projectsfile-restaurant-ordering' ),
					'prepTime'               => __( 'Prep time', 'projectsfile-restaurant-ordering' ),
					'prepHelp'               => __( 'Minutes', 'projectsfile-restaurant-ordering' ),
					'serves'                 => __( 'Serves', 'projectsfile-restaurant-ordering' ),
					'servesPlaceholder'      => __( '1–2 people', 'projectsfile-restaurant-ordering' ),
					'sidesTitle'             => __( 'Sides & extras', 'projectsfile-restaurant-ordering' ),
					'sidesHelp'              => __( 'What the customer can add when they order this', 'projectsfile-restaurant-ordering' ),
					'addSide'                => __( 'Add another side', 'projectsfile-restaurant-ordering' ),
					'sideName'               => __( 'Chips, salad, garlic bread…', 'projectsfile-restaurant-ordering' ),
					'removeSide'             => __( 'Remove this side', 'projectsfile-restaurant-ordering' ),
					'tagsTitle'              => __( 'Dietary & allergens', 'projectsfile-restaurant-ordering' ),
					'tagsHelp'               => __( 'Tick what applies', 'projectsfile-restaurant-ordering' ),
					'dietary'                => __( 'Dietary', 'projectsfile-restaurant-ordering' ),
					'allergens'              => __( 'Allergens', 'projectsfile-restaurant-ordering' ),
					'allergensHelp'          => __( 'Leaving these unticked means "not recorded", not "allergen free".', 'projectsfile-restaurant-ordering' ),
					'noTerms'                => __( 'Nothing set up yet.', 'projectsfile-restaurant-ordering' ),
					'loadingCategories'      => __( 'Loading categories…', 'projectsfile-restaurant-ordering' ),
					'loadFailed'             => __( 'This list could not be loaded. Close the form and open it again to retry.', 'projectsfile-restaurant-ordering' ),
					'saveAndNew'             => __( 'Save & add another', 'projectsfile-restaurant-ordering' ),
					'saveAndClose'           => __( 'Save & close', 'projectsfile-restaurant-ordering' ),
					'saving'                 => __( 'Saving…', 'projectsfile-restaurant-ordering' ),
					'edit'                   => __( 'Edit', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: dish name. */
					'added'                  => __( '%s added to the menu.', 'projectsfile-restaurant-ordering' ),
					/* translators: %d: number of dishes added. */
					'addedCount'             => __( '%d added so far', 'projectsfile-restaurant-ordering' ),
					'nameRequired'           => __( 'Give the dish a name.', 'projectsfile-restaurant-ordering' ),
					'error'                  => __( 'Something went wrong. Please try again.', 'projectsfile-restaurant-ordering' ),
				),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Field helpers
	 *
	 * Plain functions rather than a form abstraction: there are eleven fields
	 * on one screen, and a builder would be more code than the fields.
	 * ------------------------------------------------------------------ */

	/**
	 * A meta value in major units, ready for a text input.
	 *
	 * @param int    $post_id The item.
	 * @param string $key     Meta key.
	 * @return string
	 */
	private function money_value( int $post_id, string $key ): string {
		$minor = (int) get_post_meta( $post_id, $key, true );

		return $minor > 0 ? Money::from_minor( $minor )->to_decimal_string() : '';
	}

	/**
	 * Open a field wrapper.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label text.
	 * @return void
	 */
	private function field_open( string $name, string $label ): void {
		printf(
			'<div class="projectsfile-fields__field"><label for="projectsfile-item-%1$s">%2$s</label>',
			esc_attr( $name ),
			esc_html( $label )
		);
	}

	/**
	 * Close a field wrapper, with optional help text.
	 *
	 * @param string $help Help text.
	 * @return void
	 */
	private function field_close( string $help ): void {
		if ( '' !== $help ) {
			printf( '<p class="projectsfile-fields__help">%s</p>', esc_html( $help ) );
		}

		echo '</div>';
	}

	/**
	 * A currency amount.
	 *
	 * @param string $name   Field name.
	 * @param string $label  Label.
	 * @param string $value  Current value in major units.
	 * @param string $symbol Currency symbol.
	 * @param string $step   Input step.
	 * @param string $help   Help text.
	 * @return void
	 */
	private function money_field( string $name, string $label, string $value, string $symbol, string $step, string $help = '' ): void {
		$this->field_open( $name, $label );

		printf(
			'<span class="projectsfile-fields__money"><span class="projectsfile-fields__symbol">%1$s</span>
			<input type="number" inputmode="decimal" step="%2$s" min="0" id="projectsfile-item-%3$s" name="projectsfile_item[%3$s]" value="%4$s" placeholder="0"></span>',
			esc_html( $symbol ),
			esc_attr( $step ),
			esc_attr( $name ),
			esc_attr( $value )
		);

		$this->field_close( $help );
	}

	/**
	 * A text field, optionally backed by a datalist.
	 *
	 * @param string $name     Field name.
	 * @param string $label    Label.
	 * @param string $value    Current value.
	 * @param string $help     Help text.
	 * @param string $datalist Datalist id, or empty.
	 * @return void
	 */
	private function text_field( string $name, string $label, string $value, string $help = '', string $datalist = '' ): void {
		$this->field_open( $name, $label );

		printf(
			'<input type="text" id="projectsfile-item-%1$s" name="projectsfile_item[%1$s]" value="%2$s"%3$s>',
			esc_attr( $name ),
			esc_attr( $value ),
			'' !== $datalist ? ' list="' . esc_attr( $datalist ) . '"' : ''
		);

		$this->field_close( $help );
	}

	/**
	 * A multi-line text field.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param string $value Current value.
	 * @param string $help  Help text.
	 * @return void
	 */
	private function textarea_field( string $name, string $label, string $value, string $help = '' ): void {
		$this->field_open( $name, $label );

		printf(
			'<textarea id="projectsfile-item-%1$s" name="projectsfile_item[%1$s]" rows="3">%2$s</textarea>',
			esc_attr( $name ),
			esc_textarea( $value )
		);

		$this->field_close( $help );
	}

	/**
	 * A whole number.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param int    $value Current value.
	 * @param int    $min   Minimum.
	 * @param int    $max   Maximum.
	 * @param string $help  Help text.
	 * @return void
	 */
	private function number_field( string $name, string $label, int $value, int $min, int $max, string $help = '' ): void {
		$this->field_open( $name, $label );

		printf(
			'<input type="number" step="1" min="%1$s" max="%2$s" id="projectsfile-item-%3$s" name="projectsfile_item[%3$s]" value="%4$s">',
			esc_attr( (string) $min ),
			esc_attr( (string) $max ),
			esc_attr( $name ),
			esc_attr( (string) $value )
		);

		$this->field_close( $help );
	}

	/**
	 * A dropdown.
	 *
	 * @param string                $name    Field name.
	 * @param string                $label   Label.
	 * @param string                $value   Current value.
	 * @param array<string, string> $choices Options.
	 * @param string                $help    Help text.
	 * @return void
	 */
	private function select_field( string $name, string $label, string $value, array $choices, string $help = '' ): void {
		$this->field_open( $name, $label );

		printf( '<select id="projectsfile-item-%1$s" name="projectsfile_item[%1$s]">', esc_attr( $name ) );

		foreach ( $choices as $key => $text ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( (string) $key ),
				selected( $value, (string) $key, false ),
				esc_html( $text )
			);
		}

		echo '</select>';

		$this->field_close( $help );
	}

	/**
	 * A checkbox styled as a switch.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param bool   $value Whether it is on.
	 * @param string $help  Help text.
	 * @return void
	 */
	private function toggle_field( string $name, string $label, bool $value, string $help = '' ): void {
		printf(
			'<div class="projectsfile-fields__field">
				<label class="projectsfile-switch" for="projectsfile-item-%1$s">
					<input type="checkbox" id="projectsfile-item-%1$s" name="projectsfile_item[%1$s]" value="1"%2$s>
					<span class="projectsfile-switch__track" aria-hidden="true"></span>
					<span class="projectsfile-switch__label">%3$s</span>
				</label>',
			esc_attr( $name ),
			checked( $value, true, false ),
			esc_html( $label )
		);

		$this->field_close( $help );
	}

	/**
	 * Spice level, as a segmented control.
	 *
	 * @param int $value Current level.
	 * @return void
	 */
	private function spice_field( int $value ): void {
		echo '<div class="projectsfile-fields__field">';
		printf( '<span class="projectsfile-fields__label">%s</span>', esc_html__( 'Spice level', 'projectsfile-restaurant-ordering' ) );
		echo '<div class="projectsfile-segmented">';

		foreach ( self::spice_levels() as $level => $label ) {
			printf(
				'<label class="projectsfile-segmented__option">
					<input type="radio" name="projectsfile_item[spice_level]" value="%1$d"%2$s>
					<span>%3$s</span>
				</label>',
				(int) $level,
				checked( $value, $level, false ),
				esc_html( $label )
			);
		}

		echo '</div>';
		$this->field_close( '' );
	}

	/**
	 * Suggest the stations the printers already know about.
	 *
	 * @return void
	 */
	private function stations_datalist(): void {
		global $wpdb;

		$table = Schema::table( 'printers' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT stations FROM %i WHERE stations <> ''", $table ) );

		$stations = array();

		foreach ( (array) $rows as $row ) {
			foreach ( explode( ',', (string) $row ) as $station ) {
				$station = trim( $station );

				if ( '' !== $station ) {
					$stations[ $station ] = true;
				}
			}
		}

		if ( empty( $stations ) ) {
			return;
		}

		echo '<datalist id="projectsfile-stations">';

		foreach ( array_keys( $stations ) as $station ) {
			printf( '<option value="%s"></option>', esc_attr( $station ) );
		}

		echo '</datalist>';
	}

	/**
	 * The option groups attached to an item, with their option counts.
	 *
	 * @param int $post_id The item.
	 * @return array<int, array<string, mixed>>
	 */
	private function attached_groups( int $post_id ): array {
		global $wpdb;

		$pivot  = Schema::table( 'item_modifier_groups' );
		$groups = Schema::table( 'modifier_groups' );
		$mods   = Schema::table( 'modifiers' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT g.id, g.name, g.type, g.is_required,
					( SELECT COUNT(*) FROM %i m WHERE m.group_id = g.id ) AS option_count
				FROM %i p
				INNER JOIN %i g ON g.id = p.group_id
				WHERE p.item_id = %d
				ORDER BY p.sort_order ASC, g.id ASC",
				$mods,
				$pivot,
				$groups,
				$post_id
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}
}
