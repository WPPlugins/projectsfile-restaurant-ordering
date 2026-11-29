<?php
/**
 * Menu endpoints.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Rest\Controllers;

use ProjectsFile\Database\Schema;
use ProjectsFile\Domain\Menu\ItemEditor;
use ProjectsFile\Domain\Menu\MenuItem;
use ProjectsFile\Domain\Menu\PostTypes;
use ProjectsFile\Rest\AbstractController;
use ProjectsFile\Support\Money;
use WP_Error;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the public menu.
 *
 * The response is cached per location and per category selection because a
 * busy lunchtime means hundreds of people loading the same menu within
 * minutes of each other. The cache is invalidated whenever an item, category
 * or availability row changes, so an 86'd dish disappears immediately rather
 * than after a timeout.
 */
final class MenuController extends AbstractController {

	/**
	 * Cache group.
	 */
	private const CACHE_GROUP = 'projectsfile_menu';

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function rest_base(): string {
		return 'menu';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$this->route(
			'',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'allow_public' ),
				'args'                => array(
					'location_id' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'category'    => array( 'type' => 'string' ),
					'search'      => array( 'type' => 'string' ),
					'diet'        => array( 'type' => 'string' ),
				),
			)
		);

		$this->route(
			'items/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'show' ),
				'permission_callback' => array( $this, 'allow_public' ),
			)
		);

		$this->route(
			'items',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create' ),
				'permission_callback' => $this->require_capability( 'projectsfile_manage_menu' ),
				'args'                => array(
					'name'         => array(
						'type'     => 'string',
						'required' => true,
					),
					'description'  => array(
						'type'    => 'string',
						'default' => '',
					),
					'ingredients'  => array(
						'type'    => 'string',
						'default' => '',
					),
					'price'        => array(
						'type'    => 'string',
						'default' => '',
					),
					'sale_price'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'category'     => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'image_id'     => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'calories'     => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'prep_minutes' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'spice_level'  => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'serves'       => array(
						'type'    => 'string',
						'default' => '',
					),
					'station'      => array(
						'type'    => 'string',
						'default' => '',
					),
					'course'       => array(
						'type'    => 'string',
						'default' => '',
					),
					'is_available' => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'dietary'      => array(
						'type'    => 'array',
						'default' => array(),
					),
					'allergens'    => array(
						'type'    => 'array',
						'default' => array(),
					),
					'sides'        => array(
						'type'    => 'array',
						'default' => array(),
					),
				),
			)
		);

		$this->route(
			'categories',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create_category' ),
				'permission_callback' => $this->require_capability( 'projectsfile_manage_menu' ),
				'args'                => array(
					'name' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		$this->route(
			'categories',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'categories' ),
				'permission_callback' => array( $this, 'allow_public' ),
			)
		);

		$this->route(
			'terms/(?P<group>[a-z]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'terms' ),
				'permission_callback' => $this->require_capability( 'projectsfile_manage_menu' ),
			)
		);

		$this->route(
			'availability',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'set_availability' ),
				'permission_callback' => $this->require_capability( 'projectsfile_manage_availability' ),
				'args'                => array(
					'item_id'   => array(
						'type'     => 'integer',
						'required' => true,
					),
					'available' => array(
						'type'     => 'boolean',
						'required' => true,
					),
					'reason'    => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * The whole menu, grouped by category.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$location = $this->int_param( $request, 'location_id' );
		$category = $this->string_param( $request, 'category' );
		$search   = $this->string_param( $request, 'search' );
		$diet     = $this->string_param( $request, 'diet' );

		$cache_key = 'menu_' . md5( (string) wp_json_encode( array( $location, $category, $search, $diet ) ) );

		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return $this->ok( $cached );
		}

		$args = array(
			'post_type'      => PostTypes::ITEM,
			'post_status'    => 'publish',
			'posts_per_page' => 500,
			'orderby'        => array(
				'menu_order' => 'ASC',
				'title'      => 'ASC',
			),
			'no_found_rows'  => true,
			'tax_query'      => array(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		);

		if ( '' !== $category ) {
			$args['tax_query'][] = array(
				'taxonomy' => PostTypes::CATEGORY,
				'field'    => 'slug',
				'terms'    => array_map( 'sanitize_title', explode( ',', $category ) ),
			);
		}

		if ( '' !== $diet ) {
			$args['tax_query'][] = array(
				'taxonomy' => PostTypes::DIET,
				'field'    => 'slug',
				'terms'    => array_map( 'sanitize_title', explode( ',', $diet ) ),
			);
		}

		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		$query = new WP_Query( $args );

		$grouped    = array();
		$categories = array();

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			$item = new MenuItem( $post );

			// A dish with no price cannot be ordered, so it is not listed.
			if ( ! $item->price()->is_positive() ) {
				continue;
			}

			$terms = $item->categories();

			// An item with no category still has to be orderable.
			if ( empty( $terms ) ) {
				$terms = array( null );
			}

			foreach ( $terms as $term ) {
				$slug = $term instanceof WP_Term ? $term->slug : 'uncategorised';

				if ( ! isset( $categories[ $slug ] ) ) {
					$categories[ $slug ] = array(
						'slug'        => $slug,
						'name'        => $term instanceof WP_Term ? $term->name : __( 'Other', 'projectsfile-restaurant-ordering' ),
						'description' => $term instanceof WP_Term ? $term->description : '',
						'order'       => $term instanceof WP_Term ? (int) get_term_meta( $term->term_id, 'projectsfile_order', true ) : 999,
					);
				}

				$grouped[ $slug ][] = $item;
			}
		}

		uasort(
			$categories,
			static fn( array $a, array $b ): int => $a['order'] <=> $b['order'] ?: strcmp( $a['name'], $b['name'] )
		);

		$sections = array();

		foreach ( $categories as $slug => $category_data ) {
			$sections[] = array(
				'category' => $category_data,
				'items'    => array_values( $grouped[ $slug ] ?? array() ),
			);
		}

		$payload = array(
			'sections' => $sections,
			'count'    => count( $query->posts ),
		);

		wp_cache_set( $cache_key, $payload, self::CACHE_GROUP, 5 * MINUTE_IN_SECONDS );

		return $this->ok( $payload );
	}

	/**
	 * One menu item, with its modifier groups.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$item = MenuItem::find( $this->int_param( $request, 'id' ) );

		if ( null === $item ) {
			return $this->fail( 'projectsfile_not_found', __( 'That item is not on the menu.', 'projectsfile-restaurant-ordering' ), 404 );
		}

		return $this->ok( $item );
	}

	/**
	 * Put a dish on the menu.
	 *
	 * Takes the whole dish in one call — photo, price, what is in it, what
	 * comes with it — because the alternative is a half-entered menu. A
	 * kitchen writing up forty dishes will not come back later to fill in
	 * the calories, so the moment to ask is while they are typing.
	 *
	 * Only the name is genuinely required. Everything else may be blank and
	 * added afterwards from the item's own screen.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$name = trim( $this->string_param( $request, 'name' ) );

		if ( '' === $name ) {
			return $this->fail(
				'projectsfile_item_no_name',
				__( 'Give the dish a name.', 'projectsfile-restaurant-ordering' ),
				400
			);
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => PostTypes::ITEM,
				'post_status'  => 'publish',
				'post_title'   => $name,
				'post_content' => wp_kses_post( $this->string_param( $request, 'description' ) ),
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $this->fail( 'projectsfile_item_failed', $post_id->get_error_message(), 500 );
		}

		$this->apply_meta( $post_id, $request );
		$this->apply_terms( $post_id, $request );
		$this->apply_image( $post_id, $this->int_param( $request, 'image_id' ) );
		$this->apply_sides( $post_id, $name, (array) $request->get_param( 'sides' ) );

		$item = MenuItem::find( $post_id );

		if ( null === $item ) {
			return $this->fail(
				'projectsfile_item_failed',
				__( 'The dish was created but could not be read back.', 'projectsfile-restaurant-ordering' ),
				500
			);
		}

		wp_cache_flush_group( self::CACHE_GROUP );

		return $this->ok(
			array(
				'id'        => $item->id(),
				'name'      => $item->name(),
				'price'     => $item->price(),
				'thumbnail' => $item->image( 'thumbnail' ),
				'editUrl'   => get_edit_post_link( $post_id, 'raw' ),
			),
			201
		);
	}

	/**
	 * Store the dish's own numbers and text.
	 *
	 * @param int                                   $post_id The dish.
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return void
	 */
	private function apply_meta( int $post_id, WP_REST_Request $request ): void {
		foreach ( array( 'price', 'sale_price' ) as $key ) {
			$value = trim( $this->string_param( $request, $key ) );

			update_post_meta(
				$post_id,
				'_projectsfile_' . $key,
				'' === $value ? 0 : Money::from_major( $value )->minor()
			);
		}

		update_post_meta( $post_id, '_projectsfile_ingredients', sanitize_textarea_field( $this->string_param( $request, 'ingredients' ) ) );
		update_post_meta( $post_id, '_projectsfile_serves', sanitize_text_field( $this->string_param( $request, 'serves' ) ) );
		update_post_meta( $post_id, '_projectsfile_station', sanitize_text_field( $this->string_param( $request, 'station' ) ) );
		update_post_meta( $post_id, '_projectsfile_calories', min( 10000, absint( $request->get_param( 'calories' ) ) ) );
		update_post_meta( $post_id, '_projectsfile_prep_minutes', min( 240, absint( $request->get_param( 'prep_minutes' ) ) ) );
		update_post_meta( $post_id, '_projectsfile_spice_level', min( 3, absint( $request->get_param( 'spice_level' ) ) ) );

		$course = sanitize_key( $this->string_param( $request, 'course' ) );

		update_post_meta(
			$post_id,
			'_projectsfile_course',
			array_key_exists( $course, ItemEditor::courses() ) ? $course : ''
		);

		// A dish added by hand is on the menu unless it is said otherwise.
		update_post_meta( $post_id, '_projectsfile_is_available', null === $request->get_param( 'is_available' ) || $request->get_param( 'is_available' ) ? 1 : 0 );
	}

	/**
	 * File the dish under its category, diets and allergens.
	 *
	 * @param int                                   $post_id The dish.
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return void
	 */
	private function apply_terms( int $post_id, WP_REST_Request $request ): void {
		$category = $this->int_param( $request, 'category' );

		if ( $category > 0 && ! is_wp_error( get_term( $category, PostTypes::CATEGORY ) ) && null !== get_term( $category, PostTypes::CATEGORY ) ) {
			wp_set_object_terms( $post_id, array( $category ), PostTypes::CATEGORY );
		}

		$taxonomies = array(
			'dietary'   => PostTypes::DIET,
			'allergens' => PostTypes::ALLERGEN,
		);

		foreach ( $taxonomies as $param => $taxonomy ) {
			$ids = array_values(
				array_filter( array_map( 'absint', (array) $request->get_param( $param ) ) )
			);

			if ( ! empty( $ids ) ) {
				wp_set_object_terms( $post_id, $ids, $taxonomy );
			}
		}
	}

	/**
	 * Attach an existing media library image as the dish's photo.
	 *
	 * @param int $post_id  The dish.
	 * @param int $image_id Attachment ID.
	 * @return void
	 */
	private function apply_image( int $post_id, int $image_id ): void {
		if ( $image_id < 1 || 'attachment' !== get_post_type( $image_id ) ) {
			return;
		}

		set_post_thumbnail( $post_id, $image_id );
	}

	/**
	 * Turn the sides typed on the form into an option group.
	 *
	 * Sides are modelled as a normal option group so the kitchen screen, the
	 * basket and the printed ticket handle them exactly as they handle any
	 * other choice. The group belongs to this dish rather than being shared,
	 * because "what comes with it" differs per dish; a reusable group is
	 * still built the usual way under Manage.
	 *
	 * @param int                $post_id The dish.
	 * @param string             $name    Dish name, for the group's own name.
	 * @param array<int, mixed>  $sides   Rows of `name` and `price`.
	 * @return void
	 */
	private function apply_sides( int $post_id, string $name, array $sides ): void {
		global $wpdb;

		$rows = array();

		foreach ( $sides as $side ) {
			if ( ! is_array( $side ) ) {
				continue;
			}

			$label = sanitize_text_field( (string) ( $side['name'] ?? '' ) );

			if ( '' === $label ) {
				continue;
			}

			$price = trim( (string) ( $side['price'] ?? '' ) );

			$rows[] = array(
				'name'  => $label,
				'price' => '' === $price ? 0 : Money::from_major( $price )->minor(),
			);
		}

		if ( empty( $rows ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			Schema::table( 'modifier_groups' ),
			array(
				'name'           => __( 'Choose a side', 'projectsfile-restaurant-ordering' ),
				/* translators: %s: dish name. */
				'internal_name'  => sprintf( __( '%s — sides', 'projectsfile-restaurant-ordering' ), $name ),
				'type'           => 'single',
				'is_required'    => 0,
				'min_selections' => 0,
				'max_selections' => 1,
				'enabled'        => 1,
			),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%d' )
		);

		$group_id = (int) $wpdb->insert_id;

		if ( $group_id < 1 ) {
			return;
		}

		$sort = 0;

		foreach ( $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				Schema::table( 'modifiers' ),
				array(
					'group_id'     => $group_id,
					'name'         => $row['name'],
					'price_delta'  => $row['price'],
					'is_available' => 1,
					'max_quantity' => 1,
					'sort_order'   => $sort++,
				),
				array( '%d', '%s', '%d', '%d', '%d', '%d' )
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			Schema::table( 'item_modifier_groups' ),
			array(
				'item_id'    => $post_id,
				'group_id'   => $group_id,
				'sort_order' => 0,
			),
			array( '%d', '%d', '%d' )
		);
	}

	/**
	 * Create a menu category without leaving the dish form.
	 *
	 * Sending someone to the taxonomy screen mid-way through entering a dish
	 * loses the dish, so the category is made here and returned ready to
	 * select.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_category( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$name = trim( $this->string_param( $request, 'name' ) );

		if ( '' === $name ) {
			return $this->fail(
				'projectsfile_category_no_name',
				__( 'Give the category a name.', 'projectsfile-restaurant-ordering' ),
				400
			);
		}

		$existing = get_term_by( 'name', $name, PostTypes::CATEGORY );

		if ( $existing instanceof WP_Term ) {
			return $this->ok(
				array(
					'id'       => $existing->term_id,
					'name'     => $existing->name,
					'existing' => true,
				)
			);
		}

		$created = wp_insert_term( $name, PostTypes::CATEGORY );

		if ( is_wp_error( $created ) ) {
			return $this->fail( 'projectsfile_category_failed', $created->get_error_message(), 400 );
		}

		wp_cache_flush_group( self::CACHE_GROUP );

		return $this->ok(
			array(
				'id'       => (int) $created['term_id'],
				'name'     => $name,
				'existing' => false,
			),
			201
		);
	}

	/**
	 * The category list.
	 *
	 * @return WP_REST_Response
	 */
	public function categories(): WP_REST_Response {
		$terms = get_terms(
			array(
				'taxonomy'   => PostTypes::CATEGORY,
				'hide_empty' => true,
			)
		);

		if ( is_wp_error( $terms ) ) {
			return $this->ok( array() );
		}

		return $this->ok(
			array_map(
				static fn( WP_Term $term ): array => array(
					'id'          => $term->term_id,
					'name'        => $term->name,
					'slug'        => $term->slug,
					'description' => $term->description,
					'count'       => $term->count,
				),
				$terms
			)
		);
	}

	/**
	 * The categories, dietary tags or allergen list, for the dish form.
	 *
	 * Categories are served here as well as publicly because the two lists
	 * differ on purpose: the storefront hides a category with no dishes in it,
	 * and the dish form must not. Borrowing the public list meant a category
	 * created a moment ago could not be chosen for the very first dish meant
	 * to go in it. Everything here is behind the menu capability; the
	 * allergen vocabulary is an operational list, not menu content.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response
	 */
	public function terms( WP_REST_Request $request ): WP_REST_Response {
		$groups = array(
			'categories' => PostTypes::CATEGORY,
			'dietary'    => PostTypes::DIET,
			'allergens'  => PostTypes::ALLERGEN,
		);

		$taxonomy = $groups[ (string) $request->get_param( 'group' ) ] ?? '';

		if ( '' === $taxonomy ) {
			return $this->ok( array() );
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $terms ) ) {
			return $this->ok( array() );
		}

		return $this->ok(
			array_map(
				static fn( WP_Term $term ): array => array(
					'id'   => $term->term_id,
					'name' => $term->name,
				),
				$terms
			)
		);
	}

	/**
	 * Mark an item sold out, or bring it back.
	 *
	 * The single most-used control during service, so it is one call with
	 * no ceremony: item, on or off, optional reason.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_availability( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;

		$item_id   = $this->int_param( $request, 'item_id' );
		$available = (bool) $request->get_param( 'available' );
		$reason    = $this->string_param( $request, 'reason' );
		$location  = $this->int_param( $request, 'location_id' );

		if ( null === MenuItem::find( $item_id ) ) {
			return $this->fail( 'projectsfile_not_found', __( 'That item is not on the menu.', 'projectsfile-restaurant-ordering' ), 404 );
		}

		$table = \ProjectsFile\Database\Schema::table( 'item_availability' );
		$day   = \ProjectsFile\Support\Dates::service_day();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->replace(
			$table,
			array(
				'item_id'      => $item_id,
				'location_id'  => $location,
				'service_day'  => $day,
				'is_available' => $available ? 1 : 0,
				'reason'       => $reason,
				'updated_by'   => get_current_user_id(),
				'updated_at'   => \ProjectsFile\Support\Dates::now_utc()->format( \ProjectsFile\Support\Dates::MYSQL ),
			),
			array( '%d', '%d', '%s', '%d', '%s', '%d', '%s' )
		);

		wp_cache_flush_group( self::CACHE_GROUP );

		/**
		 * Fires when an item is taken off or put back on the menu.
		 *
		 * @since 1.0.0
		 *
		 * @param int  $item_id   The item.
		 * @param bool $available Whether it is now orderable.
		 */
		do_action( 'projectsfile_item_availability_changed', $item_id, $available );

		return $this->ok(
			array(
				'item_id'   => $item_id,
				'available' => $available,
			)
		);
	}
}
