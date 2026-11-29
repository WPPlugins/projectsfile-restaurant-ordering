<?php
/**
 * Storefront pages.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Frontend;

use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Modules\ModuleRegistry;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * The pages customers order through, and the one click that creates them.
 *
 * A shortcode on its own is not a shop. The menu has to know where the
 * checkout is, the checkout where the menu is, and every link between them
 * has to reach a page that still exists. Before 1.0.11 nothing recorded
 * which page held the checkout, so the basket drawer never offered one.
 *
 * Pages are stored by ID in the `pages` settings group. Anything that links
 * to one asks this class instead of reading the option, because this class
 * also checks the page is still published: a link to a page in the bin is a
 * 404 for every customer who follows it.
 */
final class StorefrontPages {

	/**
	 * Post meta marking a page ProjectsFile Restaurant Ordering created itself.
	 *
	 * A full uninstall removes only these, never a page the owner chose.
	 */
	public const OWNER_META = '_projectsfile_page';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Modules, which decide the optional pages.
	 *
	 * @var ModuleRegistry
	 */
	private ModuleRegistry $modules;

	/**
	 * Constructor.
	 *
	 * @param Settings       $settings Settings.
	 * @param ModuleRegistry $modules  Modules.
	 */
	public function __construct( Settings $settings, ModuleRegistry $modules ) {
		$this->settings = $settings;
		$this->modules  = $modules;
	}

	/**
	 * The pages a storefront needs, in the order they are created.
	 *
	 * A module's page is listed only while the module runs: a booking page
	 * for a restaurant that takes no bookings is a dead end.
	 *
	 * @return array<string, array{title: string, shortcode: string, block: string, required: bool, purpose: string}>
	 */
	public function definitions(): array {
		$pages = array(
			'menu'     => array(
				'title'     => __( 'Menu', 'projectsfile-restaurant-ordering' ),
				'shortcode' => 'projectsfile_menu',
				'block'     => 'projectsfile/menu',
				'required'  => true,
				'purpose'   => __( 'Every dish, with an Add to order button on each.', 'projectsfile-restaurant-ordering' ),
			),
			'checkout' => array(
				'title'     => __( 'Checkout', 'projectsfile-restaurant-ordering' ),
				'shortcode' => 'projectsfile_checkout',
				'block'     => 'projectsfile/checkout',
				'required'  => true,
				'purpose'   => __( 'Where the basket is paid for. The basket’s Checkout button leads here.', 'projectsfile-restaurant-ordering' ),
			),
			'tracking' => array(
				'title'     => __( 'Track your order', 'projectsfile-restaurant-ordering' ),
				'shortcode' => 'projectsfile_order_tracking',
				'block'     => 'projectsfile/tracking',
				'required'  => false,
				'purpose'   => __( 'Lets a customer look up an order with the code from their confirmation email.', 'projectsfile-restaurant-ordering' ),
			),
		);

		$pages['rewards'] = array(
			'title'     => $this->modules->is_booted( 'loyalty' ) ? __( 'My rewards', 'projectsfile-restaurant-ordering' ) : __( 'My orders', 'projectsfile-restaurant-ordering' ),
			'shortcode' => 'projectsfile_rewards',
			'block'     => '',
			'required'  => false,
			'purpose'   => __( 'A signed-in customer’s points, points history and past orders.', 'projectsfile-restaurant-ordering' ),
		);

		if ( $this->modules->is_booted( 'combos' ) ) {
			$pages['offers'] = array(
				'title'     => __( 'Offers', 'projectsfile-restaurant-ordering' ),
				'shortcode' => 'projectsfile_offers',
				'block'     => '',
				'required'  => false,
				'purpose'   => __( 'Every deal running today, with an Add button on each dish.', 'projectsfile-restaurant-ordering' ),
			);
		}

		if ( $this->modules->is_booted( 'reservations' ) ) {
			$pages['reservations'] = array(
				'title'     => __( 'Book a table', 'projectsfile-restaurant-ordering' ),
				'shortcode' => 'projectsfile_reservations',
				'block'     => 'projectsfile/reservations',
				'required'  => false,
				'purpose'   => __( 'The table booking form, offering only times you can seat.', 'projectsfile-restaurant-ordering' ),
			);
		}

		if ( $this->modules->is_booted( 'multi-location' ) ) {
			$pages['locations'] = array(
				'title'     => __( 'Our locations', 'projectsfile-restaurant-ordering' ),
				'shortcode' => 'projectsfile_locations',
				'block'     => '',
				'required'  => false,
				'purpose'   => __( 'A branch finder that matches a customer on postcode or distance.', 'projectsfile-restaurant-ordering' ),
			);
		}

		/**
		 * Filter the storefront pages ProjectsFile Restaurant Ordering creates and links to.
		 *
		 * @since 1.0.11
		 *
		 * @param array<string, array<string, mixed>> $pages Pages keyed by their `pages` settings key.
		 */
		return (array) apply_filters( 'projectsfile_storefront_pages', $pages );
	}

	/**
	 * The page recorded for a job, if it is still a published page.
	 *
	 * @param string $key Page key, such as `checkout`.
	 * @return int Page ID, or 0.
	 */
	public function page_id( string $key ): int {
		$id = $this->settings->int( 'pages.' . $key, 0 );

		if ( $id <= 0 ) {
			return 0;
		}

		$post = get_post( $id );

		if ( ! $post instanceof WP_Post || 'page' !== $post->post_type || 'publish' !== $post->post_status ) {
			return 0;
		}

		return $id;
	}

	/**
	 * The address of the page doing a job.
	 *
	 * @param string $key Page key, such as `checkout`.
	 * @return string URL, or '' when there is no such page.
	 */
	public function url( string $key ): string {
		$id = $this->page_id( $key );

		if ( 0 === $id ) {
			return '';
		}

		$url = get_permalink( $id );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * The pages not yet in place.
	 *
	 * @param bool $required_only Only the pages ordering cannot work without.
	 * @return array<int, string> Page keys.
	 */
	public function missing( bool $required_only = false ): array {
		$missing = array();

		foreach ( $this->definitions() as $key => $page ) {
			if ( $required_only && empty( $page['required'] ) ) {
				continue;
			}

			if ( 0 === $this->page_id( (string) $key ) ) {
				$missing[] = (string) $key;
			}
		}

		return $missing;
	}

	/**
	 * Whether this request is showing a page that does a given job.
	 *
	 * True for the recorded page, and for any other published page carrying
	 * the same shortcode or block: a second checkout is still a checkout.
	 *
	 * @param string $key Page key, such as `checkout`.
	 * @return bool
	 */
	public function is_showing( string $key ): bool {
		if ( ! is_page() ) {
			return false;
		}

		$post = get_queried_object();

		if ( ! $post instanceof WP_Post ) {
			return false;
		}

		if ( (int) $post->ID === $this->page_id( $key ) ) {
			return true;
		}

		$page = $this->definitions()[ $key ] ?? null;

		return is_array( $page ) && $this->carries( (string) $post->post_content, $page );
	}

	/**
	 * Put every storefront page in place, reusing what already exists.
	 *
	 * For each page, in order: the page already recorded is kept; failing
	 * that, a published page that already carries the shortcode or block is
	 * adopted, so a menu page the owner built by hand is not duplicated; only
	 * then is a page created. Running it twice changes nothing.
	 *
	 * @return array<string, array{id: int, status: string}> Status is `kept`, `adopted`, `created` or `failed`.
	 */
	public function ensure(): array {
		$report = array();

		foreach ( $this->definitions() as $key => $page ) {
			$key    = (string) $key;
			$id     = $this->page_id( $key );
			$status = 'kept';

			if ( 0 === $id ) {
				$id     = $this->find( (array) $page );
				$status = 'adopted';
			}

			if ( 0 === $id ) {
				$id     = $this->create( $key, (array) $page );
				$status = $id > 0 ? 'created' : 'failed';
			}

			if ( $id > 0 && 'kept' !== $status ) {
				$this->settings->set( 'pages.' . $key, $id );
			}

			$report[ $key ] = array(
				'id'     => $id,
				'status' => $status,
			);
		}

		/*
		 * Every dish has its own page under /menu-item/. On a site whose
		 * rewrite rules were never flushed after install, each of those is a
		 * 404 — and this is the moment the owner goes to look at one.
		 */
		flush_rewrite_rules( false );

		return $report;
	}

	/**
	 * A published page that already carries a page's shortcode or block.
	 *
	 * The oldest wins: when there are two menu pages, the one the owner made
	 * first is the one their navigation already links to.
	 *
	 * @param array<string, mixed> $page Page definition.
	 * @return int Page ID, or 0.
	 */
	private function find( array $page ): int {
		global $wpdb;

		$shortcode = '[' . (string) ( $page['shortcode'] ?? '' );
		$block     = '' !== (string) ( $page['block'] ?? '' ) ? '<!-- wp:' . (string) $page['block'] : $shortcode;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts}
				WHERE post_type = 'page' AND post_status = 'publish'
				AND ( post_content LIKE %s OR post_content LIKE %s )
				ORDER BY ID ASC
				LIMIT 20",
				'%' . $wpdb->esc_like( $shortcode ) . '%',
				'%' . $wpdb->esc_like( $block ) . '%'
			)
		);

		foreach ( (array) $rows as $row ) {
			if ( is_object( $row ) && $this->carries( (string) $row->post_content, $page ) ) {
				return (int) $row->ID;
			}
		}

		return 0;
	}

	/**
	 * Create one page, published, holding its shortcode.
	 *
	 * The shortcode goes in a Shortcode block, which the block editor shows
	 * as itself and the classic editor as plain text, so the page stays
	 * recognisable and editable whichever editor the site uses.
	 *
	 * @param string               $key  Page key.
	 * @param array<string, mixed> $page Page definition.
	 * @return int The new page's ID, or 0.
	 */
	private function create( string $key, array $page ): int {
		$id = wp_insert_post(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_title'     => (string) ( $page['title'] ?? $key ),
				'post_content'   => "<!-- wp:shortcode -->\n[" . (string) ( $page['shortcode'] ?? '' ) . "]\n<!-- /wp:shortcode -->",
				'post_author'    => get_current_user_id(),
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			),
			true
		);

		if ( is_wp_error( $id ) || (int) $id <= 0 ) {
			return 0;
		}

		update_post_meta( (int) $id, self::OWNER_META, $key );

		return (int) $id;
	}

	/**
	 * Whether some content holds a page's shortcode or block.
	 *
	 * A pattern rather than has_shortcode(), which only knows shortcodes
	 * registered on this request. The storefront's are not registered inside
	 * wp-admin, which is exactly where pages are set up.
	 *
	 * @param string               $content Post content.
	 * @param array<string, mixed> $page    Page definition.
	 * @return bool
	 */
	private function carries( string $content, array $page ): bool {
		$shortcode = (string) ( $page['shortcode'] ?? '' );
		$block     = (string) ( $page['block'] ?? '' );

		if ( '' !== $shortcode && 1 === preg_match( '/\[' . preg_quote( $shortcode, '/' ) . '[\s\]\/]/', $content ) ) {
			return true;
		}

		return '' !== $block && 1 === preg_match( '/<!--\s+wp:' . preg_quote( $block, '/' ) . '[\s\/]/', $content );
	}
}
