<?php
/**
 * Menu item model.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Domain\Menu;

use ProjectsFile\Database\Schema;
use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Money;
use JsonSerializable;
use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

/**
 * One thing a customer can order.
 *
 * Wraps the post and its meta so the rest of the plugin never touches
 * `get_post_meta()` with a magic string, and so availability — which depends
 * on the 86 board, the schedule and stock — is answered in one place.
 */
final class MenuItem implements JsonSerializable {

	/**
	 * The underlying post.
	 *
	 * @var WP_Post
	 */
	private WP_Post $post;

	/**
	 * Memoised meta.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $meta = null;

	/**
	 * Constructor.
	 *
	 * @param WP_Post $post The post.
	 */
	public function __construct( WP_Post $post ) {
		$this->post = $post;
	}

	/**
	 * Build from a post ID.
	 *
	 * @param int $id Post ID.
	 * @return self|null
	 */
	public static function find( int $id ): ?self {
		$post = get_post( $id );

		if ( ! $post instanceof WP_Post || PostTypes::ITEM !== $post->post_type ) {
			return null;
		}

		return new self( $post );
	}

	/**
	 * Post ID.
	 *
	 * @return int
	 */
	public function id(): int {
		return (int) $this->post->ID;
	}

	/**
	 * Item name.
	 *
	 * @return string
	 */
	public function name(): string {
		return get_the_title( $this->post );
	}

	/**
	 * Short description shown on the menu card.
	 *
	 * @return string
	 */
	public function description(): string {
		$excerpt = $this->post->post_excerpt;

		if ( '' !== trim( $excerpt ) ) {
			return $excerpt;
		}

		return wp_trim_words( wp_strip_all_tags( $this->post->post_content ), 24 );
	}

	/**
	 * SKU.
	 *
	 * @return string
	 */
	public function sku(): string {
		return (string) $this->meta( '_projectsfile_sku', '' );
	}

	/**
	 * List price.
	 *
	 * @return Money
	 */
	public function regular_price(): Money {
		return Money::from_minor( (int) $this->meta( '_projectsfile_price', 0 ) );
	}

	/**
	 * Sale price, if one is set and lower than the list price.
	 *
	 * @return Money|null
	 */
	public function sale_price(): ?Money {
		$sale = (int) $this->meta( '_projectsfile_sale_price', 0 );

		if ( $sale <= 0 || $sale >= $this->regular_price()->minor() ) {
			return null;
		}

		return Money::from_minor( $sale );
	}

	/**
	 * The price a customer actually pays.
	 *
	 * @return Money
	 */
	public function price(): Money {
		$price = $this->sale_price() ?? $this->regular_price();

		/**
		 * Filter a menu item's effective price.
		 *
		 * Per-location pricing and happy-hour rules hook here.
		 *
		 * @since 1.0.0
		 *
		 * @param Money    $price The price.
		 * @param MenuItem $item  The item.
		 */
		return apply_filters( 'projectsfile_item_price', $price, $this );
	}

	/**
	 * Whether the item is discounted.
	 *
	 * @return bool
	 */
	public function is_on_sale(): bool {
		return null !== $this->sale_price();
	}

	/**
	 * What is in the dish, as the kitchen writes it.
	 *
	 * Free text rather than a list of linked records: a kitchen describes a
	 * dish in its own words, and forcing that into a controlled vocabulary
	 * gets it left blank. Allergens are the taxonomy, because those are a
	 * legal labelling matter and have to be exact.
	 *
	 * @return string
	 */
	public function ingredients(): string {
		return (string) $this->meta( '_projectsfile_ingredients', '' );
	}

	/**
	 * Featured image URL at a given size.
	 *
	 * @param string $size Image size.
	 * @return string
	 */
	public function image( string $size = 'medium_large' ): string {
		$url = get_the_post_thumbnail_url( $this->post, $size );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * The dish's own page.
	 *
	 * @return string
	 */
	public function url(): string {
		$url = get_permalink( $this->post );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Minutes this item takes to cook.
	 *
	 * @return int
	 */
	public function prep_minutes(): int {
		return (int) $this->meta( '_projectsfile_prep_minutes', 0 );
	}

	/**
	 * Kitchen station responsible for it.
	 *
	 * @return string
	 */
	public function station(): string {
		return (string) $this->meta( '_projectsfile_station', '' );
	}

	/**
	 * Course: starter, main, dessert.
	 *
	 * @return string
	 */
	public function course(): string {
		return (string) $this->meta( '_projectsfile_course', '' );
	}

	/**
	 * Calories per serving, or 0 when not recorded.
	 *
	 * @return int
	 */
	public function calories(): int {
		return (int) $this->meta( '_projectsfile_calories', 0 );
	}

	/**
	 * Heat level, 0-3.
	 *
	 * @return int
	 */
	public function spice_level(): int {
		return min( 3, max( 0, (int) $this->meta( '_projectsfile_spice_level', 0 ) ) );
	}

	/**
	 * Maximum units per order, or 0 for unlimited.
	 *
	 * @return int
	 */
	public function max_per_order(): int {
		return (int) $this->meta( '_projectsfile_max_per_order', 0 );
	}

	/**
	 * Category terms.
	 *
	 * @return array<int, \WP_Term>
	 */
	public function categories(): array {
		$terms = get_the_terms( $this->post, PostTypes::CATEGORY );

		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * Dietary tag names.
	 *
	 * @return array<int, string>
	 */
	public function dietary_tags(): array {
		return $this->term_names( PostTypes::DIET );
	}

	/**
	 * Allergen names.
	 *
	 * @return array<int, string>
	 */
	public function allergens(): array {
		return $this->term_names( PostTypes::ALLERGEN );
	}

	/**
	 * Modifier groups attached to this item, in order.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function modifier_groups(): array {
		global $wpdb;

		$pivot  = Schema::table( 'item_modifier_groups' );
		$groups = Schema::table( 'modifier_groups' );
		$mods   = Schema::table( 'modifiers' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT g.*, p.sort_order AS pivot_order, p.overrides
				FROM %i p
				INNER JOIN %i g ON g.id = p.group_id
				WHERE p.item_id = %d AND g.enabled = 1
				ORDER BY p.sort_order ASC, g.id ASC",
				$pivot,
				$groups,
				$this->id()
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return array();
		}

		$group_ids    = array_map( static fn( array $row ): int => (int) $row['id'], $rows );
		$placeholders = implode( ', ', array_fill( 0, count( $group_ids ), '%d' ) );

		// One %d placeholder per ID, built above.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$option_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE group_id IN ({$placeholders}) ORDER BY sort_order ASC, id ASC",
				$mods,
				...$group_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$by_group = array();

		foreach ( (array) $option_rows as $option ) {
			if ( is_array( $option ) ) {
				$by_group[ (int) $option['group_id'] ][] = $option;
			}
		}

		$result = array();

		foreach ( $rows as $row ) {
			$id = (int) $row['id'];

			$result[] = array(
				'id'           => $id,
				'name'         => (string) $row['name'],
				'description'  => (string) $row['description'],
				'type'         => (string) $row['type'],
				'display'      => (string) $row['display'],
				'required'     => (bool) $row['is_required'],
				'min'          => (int) $row['min_selections'],
				'max'          => (int) $row['max_selections'],
				'free'         => (int) $row['free_selections'],
				'pricing_mode' => (string) $row['pricing_mode'],
				'options'      => array_map(
					static fn( array $option ): array => array(
						'id'          => (int) $option['id'],
						'name'        => (string) $option['name'],
						'description' => (string) $option['description'],
						'price'       => Money::from_minor( (int) $option['price_delta'] ),
						'is_default'  => (bool) $option['is_default'],
						'available'   => (bool) $option['is_available'],
						'max_qty'     => (int) $option['max_quantity'],
						'calories'    => (int) $option['calories'],
					),
					$by_group[ $id ] ?? array()
				),
			);
		}

		return $result;
	}

	/**
	 * Whether this item can be ordered right now.
	 *
	 * Checks, in order: the manual switch, today's 86 board, and remaining
	 * stock. The 86 board wins because it is what the kitchen actually
	 * touches mid-service.
	 *
	 * @param int $location_id Branch, or 0 for the default.
	 * @return bool
	 */
	public function is_available( int $location_id = 0 ): bool {
		if ( 'publish' !== $this->post->post_status ) {
			return false;
		}

		$manual = $this->meta( '_projectsfile_is_available', true );

		if ( ! $manual ) {
			return false;
		}

		$override = $this->availability_row( $location_id );

		if ( null !== $override ) {
			if ( ! (bool) $override['is_available'] ) {
				return false;
			}

			if ( null !== $override['quantity_remaining'] && (int) $override['quantity_remaining'] < 1 ) {
				return false;
			}
		}

		/**
		 * Filter whether a menu item is currently orderable.
		 *
		 * Time-limited menus hook here.
		 *
		 * @since 1.0.0
		 *
		 * @param bool     $available   Whether it can be ordered.
		 * @param MenuItem $item        The item.
		 * @param int      $location_id The branch.
		 */
		return (bool) apply_filters( 'projectsfile_item_is_available', true, $this, $location_id );
	}

	/**
	 * Why an item is unavailable, for the customer-facing badge.
	 *
	 * @param int $location_id Branch, or 0 for the default.
	 * @return string
	 */
	public function unavailable_reason( int $location_id = 0 ): string {
		$override = $this->availability_row( $location_id );

		if ( null !== $override && '' !== (string) $override['reason'] ) {
			return (string) $override['reason'];
		}

		return __( 'Sold out', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * Today's availability override for this item, if any.
	 *
	 * @param int $location_id Branch.
	 * @return array<string, mixed>|null
	 */
	private function availability_row( int $location_id ): ?array {
		global $wpdb;

		$table = Schema::table( 'item_availability' );
		$day   = Dates::service_day();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE item_id = %d AND location_id = %d AND (service_day = %s OR service_day IS NULL)
				ORDER BY service_day DESC LIMIT 1",
				$table,
				$this->id(),
				$location_id,
				$day
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Term names for a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return array<int, string>
	 */
	private function term_names( string $taxonomy ): array {
		$terms = get_the_terms( $this->post, $taxonomy );

		if ( ! is_array( $terms ) ) {
			return array();
		}

		return array_values( array_map( static fn( \WP_Term $term ): string => $term->name, $terms ) );
	}

	/**
	 * Read one meta value.
	 *
	 * @param string $key     Meta key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	private function meta( string $key, mixed $default = null ): mixed {
		if ( null === $this->meta ) {
			$raw = get_post_meta( $this->id() );

			$this->meta = is_array( $raw ) ? $raw : array();
		}

		if ( ! isset( $this->meta[ $key ][0] ) ) {
			return $default;
		}

		$value = $this->meta[ $key ][0];

		return '' === $value ? $default : maybe_unserialize( $value );
	}

	/**
	 * The underlying post.
	 *
	 * @return WP_Post
	 */
	public function post(): WP_Post {
		return $this->post;
	}

	/**
	 * JSON shape for the ordering front end.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'            => $this->id(),
			'name'          => $this->name(),
			'description'   => $this->description(),
			'sku'           => $this->sku(),
			'ingredients'   => $this->ingredients(),
			'price'         => $this->price(),
			'regularPrice'  => $this->regular_price(),
			'isOnSale'      => $this->is_on_sale(),
			'image'         => $this->image(),
			'thumbnail'     => $this->image( 'thumbnail' ),
			'url'           => $this->url(),
			'categories'    => array_map(
				static fn( \WP_Term $term ): array => array(
					'id'   => $term->term_id,
					'name' => $term->name,
					'slug' => $term->slug,
				),
				$this->categories()
			),
			'dietary'       => $this->dietary_tags(),
			'allergens'     => $this->allergens(),
			'calories'      => $this->calories(),
			'spiceLevel'    => $this->spice_level(),
			'prepMinutes'   => $this->prep_minutes(),
			'maxPerOrder'   => $this->max_per_order(),
			'isAvailable'   => $this->is_available(),
			'modifierGroups'=> $this->modifier_groups(),
		);
	}
}
