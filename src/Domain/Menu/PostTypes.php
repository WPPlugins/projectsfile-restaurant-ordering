<?php
/**
 * Menu post types and taxonomies.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Domain\Menu;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the menu-item post type and its taxonomies.
 *
 * Menu items *are* posts, unlike orders. They are edited by hand, want the
 * block editor, need media, revisions, search and translation plugins, and
 * there are hundreds of them rather than hundreds of thousands. Fighting the
 * post table here would cost a great deal and buy nothing.
 */
final class PostTypes {

	/**
	 * Menu item post type.
	 */
	public const ITEM = 'projectsfile_item';

	/**
	 * Menu category taxonomy.
	 */
	public const CATEGORY = 'projectsfile_category';

	/**
	 * Dietary tag taxonomy.
	 */
	public const DIET = 'projectsfile_diet';

	/**
	 * Allergen taxonomy.
	 */
	public const ALLERGEN = 'projectsfile_allergen';

	/**
	 * Wire hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_post_types' ), 5 );
		add_action( 'init', array( $this, 'register_taxonomies' ), 6 );
		add_action( 'init', array( $this, 'register_meta' ), 7 );
	}

	/**
	 * Register the menu item post type.
	 *
	 * @return void
	 */
	public function register_post_types(): void {
		register_post_type(
			self::ITEM,
			array(
				'labels'              => array(
					'name'                  => __( 'Menu Items', 'projectsfile-restaurant-ordering' ),
					'singular_name'         => __( 'Menu Item', 'projectsfile-restaurant-ordering' ),
					'add_new'               => __( 'Add Item', 'projectsfile-restaurant-ordering' ),
					'add_new_item'          => __( 'Add Menu Item', 'projectsfile-restaurant-ordering' ),
					'edit_item'             => __( 'Edit Menu Item', 'projectsfile-restaurant-ordering' ),
					'new_item'              => __( 'New Menu Item', 'projectsfile-restaurant-ordering' ),
					'view_item'             => __( 'View Menu Item', 'projectsfile-restaurant-ordering' ),
					'search_items'          => __( 'Search Menu Items', 'projectsfile-restaurant-ordering' ),
					'not_found'             => __( 'No menu items yet.', 'projectsfile-restaurant-ordering' ),
					'not_found_in_trash'    => __( 'No menu items in the bin.', 'projectsfile-restaurant-ordering' ),
					'all_items'             => __( 'Menu Items', 'projectsfile-restaurant-ordering' ),
					'menu_name'             => __( 'Menu', 'projectsfile-restaurant-ordering' ),
					'featured_image'        => __( 'Item photo', 'projectsfile-restaurant-ordering' ),
					'set_featured_image'    => __( 'Set item photo', 'projectsfile-restaurant-ordering' ),
					'remove_featured_image' => __( 'Remove item photo', 'projectsfile-restaurant-ordering' ),
				),
				'public'              => true,
				'publicly_queryable'  => true,
				'show_ui'             => true,
				'show_in_menu'        => 'projectsfile',
				'show_in_rest'        => true,
				'rest_base'           => 'projectsfile-items',
				'menu_icon'           => 'dashicons-food',
				'supports'            => array( 'title', 'editor', 'excerpt', 'thumbnail', 'page-attributes', 'revisions', 'custom-fields' ),
				'has_archive'         => false,
				'hierarchical'        => false,
				'exclude_from_search' => false,
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
				/*
				 * The menu is governed by ProjectsFile Restaurant Ordering's own capability, not by the
				 * blog's. Left on the default `post` capabilities, the Restaurant
				 * Manager role this plugin creates could not open the Menu Items
				 * screen at all — it has projectsfile_manage_menu and no edit_posts.
				 * Granting edit_posts instead would have let a manager rewrite the
				 * site's blog, which is not what the role is for.
				 */
				'capabilities'        => self::item_capabilities(),
				'rewrite'             => array(
					'slug'       => 'menu-item',
					'with_front' => false,
				),
			)
		);
	}

	/**
	 * Register the taxonomies.
	 *
	 * @return void
	 */
	public function register_taxonomies(): void {
		register_taxonomy(
			self::CATEGORY,
			array( self::ITEM ),
			array(
				'labels'            => array(
					'name'          => __( 'Menu Categories', 'projectsfile-restaurant-ordering' ),
					'singular_name' => __( 'Menu Category', 'projectsfile-restaurant-ordering' ),
					'add_new_item'  => __( 'Add Category', 'projectsfile-restaurant-ordering' ),
					'edit_item'     => __( 'Edit Category', 'projectsfile-restaurant-ordering' ),
					'menu_name'     => __( 'Categories', 'projectsfile-restaurant-ordering' ),
					'not_found'     => __( 'No categories yet. Starters, Mains, Sides…', 'projectsfile-restaurant-ordering' ),
				),
				'public'            => true,
				'hierarchical'      => true,
				'show_ui'           => true,
				'show_in_menu'      => true,
				'show_admin_column' => true,
				'capabilities'      => self::term_capabilities(),
				'show_in_rest'      => true,
				'rewrite'           => array(
					'slug'       => 'menu',
					'with_front' => false,
				),
			)
		);

		// Dietary tags are their own taxonomy so a customer can filter by
		// them, and so a site can add "halal" or "keto" without a code change.
		register_taxonomy(
			self::DIET,
			array( self::ITEM ),
			array(
				'labels'            => array(
					'name'          => __( 'Dietary Tags', 'projectsfile-restaurant-ordering' ),
					'singular_name' => __( 'Dietary Tag', 'projectsfile-restaurant-ordering' ),
					'menu_name'     => __( 'Dietary', 'projectsfile-restaurant-ordering' ),
				),
				'public'            => true,
				'hierarchical'      => false,
				'show_ui'           => true,
				'show_admin_column' => true,
				'capabilities'      => self::term_capabilities(),
				'show_in_rest'      => true,
				'rewrite'           => false,
			)
		);

		register_taxonomy(
			self::ALLERGEN,
			array( self::ITEM ),
			array(
				'labels'            => array(
					'name'          => __( 'Allergens', 'projectsfile-restaurant-ordering' ),
					'singular_name' => __( 'Allergen', 'projectsfile-restaurant-ordering' ),
					'menu_name'     => __( 'Allergens', 'projectsfile-restaurant-ordering' ),
				),
				'public'            => false,
				'hierarchical'      => false,
				'show_ui'           => true,
				'show_admin_column' => false,
				'capabilities'      => self::term_capabilities(),
				'show_in_rest'      => true,
				'rewrite'           => false,
			)
		);

		$this->seed_default_terms();
	}

	/**
	 * Register meta so the REST API and the block editor can read it.
	 *
	 * @return void
	 */
	public function register_meta(): void {
		$fields = array(
			'_projectsfile_price'          => 'integer',
			'_projectsfile_sale_price'     => 'integer',
			'_projectsfile_cost'           => 'integer',
			'_projectsfile_sku'            => 'string',
			'_projectsfile_prep_minutes'   => 'integer',
			'_projectsfile_calories'       => 'integer',
			'_projectsfile_spice_level'    => 'integer',
			'_projectsfile_station'        => 'string',
			'_projectsfile_course'         => 'string',
			'_projectsfile_is_available'   => 'boolean',
			'_projectsfile_max_per_order'  => 'integer',
			'_projectsfile_serves'         => 'string',
			'_projectsfile_ingredients'    => 'string',
		);

		foreach ( $fields as $key => $type ) {
			register_post_meta(
				self::ITEM,
				$key,
				array(
					'type'              => $type,
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => match ( $type ) {
						'integer' => 'absint',
						'boolean' => static fn( $value ): bool => (bool) $value,
						default   => 'sanitize_text_field',
					},
					'auth_callback'     => static fn(): bool => current_user_can( 'projectsfile_manage_menu' ) || current_user_can( 'edit_posts' ),
				)
			);
		}
	}

	/**
	 * The capabilities that govern menu items.
	 *
	 * Every primitive maps to one ProjectsFile Restaurant Ordering capability. A person who may manage
	 * the menu may do all of it; a person who may not, sees none of it. There
	 * is no useful middle state for a restaurant menu, and inventing ten
	 * capabilities to express one would only be ten things to get wrong.
	 *
	 * @return array<string, string>
	 */
	private static function item_capabilities(): array {
		$cap = 'projectsfile_manage_menu';

		/*
		 * Primitive capabilities only. `edit_post`, `read_post` and
		 * `delete_post` are deliberately absent, and must stay absent.
		 *
		 * Those three are *meta* capabilities. With `map_meta_cap` on,
		 * WordPress records whatever name is given for them in a global
		 * meta-capability map. Naming them `projectsfile_manage_menu` turned
		 * that name into a meta capability too, so every plain
		 * `current_user_can( 'projectsfile_manage_menu' )` was rewritten into
		 * `delete_post` with no post to check against, which WordPress
		 * answers with `do_not_allow` — a capability nobody can hold, an
		 * administrator included. Menu Items and Categories vanished from
		 * the menu for every user, and no role, filter or repair could
		 * bring them back, because the question being asked was no longer
		 * the one written in the code.
		 *
		 * Left out, the slots take the core meta names, which map a check
		 * against a specific dish onto the primitives below — all of them
		 * the one capability that governs the menu.
		 */
		return array(
			'edit_posts'             => $cap,
			'edit_others_posts'      => $cap,
			'edit_private_posts'     => $cap,
			'edit_published_posts'   => $cap,
			'publish_posts'          => $cap,
			'read_private_posts'     => $cap,
			'delete_posts'           => $cap,
			'delete_private_posts'   => $cap,
			'delete_published_posts' => $cap,
			'delete_others_posts'    => $cap,
			'create_posts'           => $cap,
		);
	}

	/**
	 * The capabilities that govern the menu's taxonomies.
	 *
	 * Without these, assigning a category to a dish needs `edit_posts` — the
	 * blog capability again, which the kitchen roles do not have.
	 *
	 * @return array<string, string>
	 */
	private static function term_capabilities(): array {
		$cap = 'projectsfile_manage_menu';

		return array(
			'manage_terms' => $cap,
			'edit_terms'   => $cap,
			'delete_terms' => $cap,
			'assign_terms' => $cap,
		);
	}

	/**
	 * Create the 14 UK/EU regulated allergens on first run.
	 *
	 * These are a legal labelling requirement across the UK and EU, not a
	 * nice-to-have, and every restaurant needs the same list. Making an owner
	 * type them out invites a typo on something that matters.
	 *
	 * @return void
	 */
	private function seed_default_terms(): void {
		if ( get_option( 'projectsfile_seeded_terms' ) ) {
			return;
		}

		$allergens = array(
			__( 'Celery', 'projectsfile-restaurant-ordering' ),
			__( 'Cereals containing gluten', 'projectsfile-restaurant-ordering' ),
			__( 'Crustaceans', 'projectsfile-restaurant-ordering' ),
			__( 'Eggs', 'projectsfile-restaurant-ordering' ),
			__( 'Fish', 'projectsfile-restaurant-ordering' ),
			__( 'Lupin', 'projectsfile-restaurant-ordering' ),
			__( 'Milk', 'projectsfile-restaurant-ordering' ),
			__( 'Molluscs', 'projectsfile-restaurant-ordering' ),
			__( 'Mustard', 'projectsfile-restaurant-ordering' ),
			__( 'Peanuts', 'projectsfile-restaurant-ordering' ),
			__( 'Sesame', 'projectsfile-restaurant-ordering' ),
			__( 'Soya', 'projectsfile-restaurant-ordering' ),
			__( 'Sulphur dioxide and sulphites', 'projectsfile-restaurant-ordering' ),
			__( 'Tree nuts', 'projectsfile-restaurant-ordering' ),
		);

		foreach ( $allergens as $allergen ) {
			if ( ! term_exists( $allergen, self::ALLERGEN ) ) {
				wp_insert_term( $allergen, self::ALLERGEN );
			}
		}

		$diets = array(
			__( 'Vegetarian', 'projectsfile-restaurant-ordering' ),
			__( 'Vegan', 'projectsfile-restaurant-ordering' ),
			__( 'Gluten free', 'projectsfile-restaurant-ordering' ),
			__( 'Dairy free', 'projectsfile-restaurant-ordering' ),
			__( 'Halal', 'projectsfile-restaurant-ordering' ),
			__( 'Kosher', 'projectsfile-restaurant-ordering' ),
			__( 'Spicy', 'projectsfile-restaurant-ordering' ),
		);

		foreach ( $diets as $diet ) {
			if ( ! term_exists( $diet, self::DIET ) ) {
				wp_insert_term( $diet, self::DIET );
			}
		}

		update_option( 'projectsfile_seeded_terms', 1, false );
	}
}
