<?php
/**
 * Front-end bootstrap.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Frontend;

use ProjectsFile\Domain\Cart\Cart;
use ProjectsFile\Domain\Menu\MenuItem;
use ProjectsFile\Domain\Menu\PostTypes;
use ProjectsFile\Domain\Order\OrderRepository;
use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Plugin;
use ProjectsFile\Support\Money;
use ProjectsFile\Support\Template;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

/**
 * Everything visitors see.
 *
 * Assets are registered but only enqueued where a ProjectsFile Restaurant Ordering shortcode, block
 * or endpoint is actually present. A restaurant's homepage should not carry
 * the ordering bundle just because the plugin is installed — that is how
 * plugins get blamed for a slow site.
 */
final class FrontendServiceProvider {

	/**
	 * Query var for the customer tracking page.
	 */
	public const TRACK_VAR = 'projectsfile_track';

	/**
	 * The storefront pages.
	 *
	 * @var StorefrontPages
	 */
	private StorefrontPages $pages;

	/**
	 * Whether assets have been enqueued this request.
	 *
	 * @var bool
	 */
	private bool $enqueued = false;

	/**
	 * Constructor.
	 *
	 * @param StorefrontPages $pages The storefront pages.
	 */
	public function __construct( StorefrontPages $pages ) {
		$this->pages = $pages;
	}

	/**
	 * Wire hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_shortcodes' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_for_dish_page' ), 20 );
		add_action( 'template_redirect', array( $this, 'maybe_handle_endpoints' ) );
		add_action( 'admin_post_nopriv_projectsfile_bind_table', array( $this, 'handle_table_bind' ) );
		add_action( 'admin_post_projectsfile_bind_table', array( $this, 'handle_table_bind' ) );
		add_filter( 'query_vars', array( $this, 'register_query_vars' ) );
		add_filter( 'the_content', array( $this, 'render_dish_page' ), 20 );
		add_filter( 'post_thumbnail_html', array( $this, 'hide_theme_dish_photo' ), 10, 2 );
	}

	/**
	 * Register the shortcodes.
	 *
	 * @return void
	 */
	public function register_shortcodes(): void {
		add_shortcode( 'projectsfile_menu', array( $this, 'shortcode_menu' ) );
		add_shortcode( 'projectsfile_cart', array( $this, 'shortcode_cart' ) );
		add_shortcode( 'projectsfile_checkout', array( $this, 'shortcode_checkout' ) );
		add_shortcode( 'projectsfile_order_tracking', array( $this, 'shortcode_tracking' ) );
		add_shortcode( 'projectsfile_hours', array( $this, 'shortcode_hours' ) );
		add_shortcode( 'projectsfile_rewards', array( $this, 'shortcode_rewards' ) );
		add_shortcode( 'projectsfile_order_history', array( $this, 'shortcode_order_history' ) );
		add_shortcode( 'projectsfile_open_status', array( $this, 'shortcode_open_status' ) );
	}

	/**
	 * Register the query vars ProjectsFile Restaurant Ordering reads.
	 *
	 * @param array<int, string> $vars Existing query vars.
	 * @return array<int, string>
	 */
	public function register_query_vars( array $vars ): array {
		$vars[] = self::TRACK_VAR;
		$vars[] = 'projectsfile_table';
		$vars[] = 'projectsfile_kds';

		return $vars;
	}

	/**
	 * Register (but do not enqueue) the front-end assets.
	 *
	 * @return void
	 */
	public function register_assets(): void {
		wp_register_style(
			'projectsfile',
			PROJECTSFILE_ASSETS_URL . 'frontend/css/projectsfile.css',
			array(),
			PROJECTSFILE_VERSION
		);

		$this->add_accent_variables();

		wp_register_script(
			'projectsfile',
			PROJECTSFILE_ASSETS_URL . 'frontend/js/projectsfile.js',
			array(),
			PROJECTSFILE_VERSION,
			true
		);
	}

	/**
	 * Enqueue the ordering bundle, once.
	 *
	 * @return void
	 */
	private function enqueue(): void {
		$this->enqueue_storefront();
	}

	/**
	 * Enqueue the ordering bundle with its settings, once per request.
	 *
	 * Every shortcode, block and module that shows ordering UI goes through
	 * here. On a block theme the page content — and so every shortcode — is
	 * rendered before `wp_enqueue_scripts` fires, so the handles may not be
	 * registered yet. Registering them first is what lets the settings be
	 * attached; without them the script exits and the menu stays on
	 * "Loading the menu…" forever.
	 *
	 * @return void
	 */
	public function enqueue_storefront(): void {
		if ( $this->enqueued ) {
			return;
		}

		if ( ! wp_script_is( 'projectsfile', 'registered' ) || ! wp_style_is( 'projectsfile', 'registered' ) ) {
			$this->register_assets();
		}

		$this->enqueued = true;

		wp_enqueue_style( 'projectsfile' );
		wp_enqueue_script( 'projectsfile' );

		$settings = Plugin::instance()->get( Settings::class );

		wp_localize_script(
			'projectsfile',
			'projectsfileData',
			array(
				'root'     => esc_url_raw( rest_url( 'projectsfile/v1/' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'currency' => array(
					'code'     => Money::store_currency(),
					'symbol'   => Money::symbol( Money::store_currency() ),
					'decimals' => Money::decimals_for( Money::store_currency() ),
				),
				'services' => $settings->enabled_services(),
				'menuUrl'  => Plugin::instance()->get( StorefrontPages::class )->url( 'menu' ),
				'cart'     => Cart::current(),
				'coupons'  => has_filter( 'projectsfile_validate_coupon' ),
				'loyalty'  => self::loyalty_data(),
				'settings' => array(
					'cartStyle'  => $settings->string( 'appearance.cart_style', 'drawer' ),
					'showImages' => $settings->bool( 'appearance.show_images', true ),
					'columns'    => $settings->int( 'appearance.columns', 3 ),
					'layout'     => $settings->string( 'appearance.layout', 'grid' ),
				),
				'i18n'     => array(
					'add'              => __( 'Add', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: dish name. */
					'addNamed'         => __( 'Add %s to your order', 'projectsfile-restaurant-ordering' ),
					'addToCart'        => __( 'Add to order', 'projectsfile-restaurant-ordering' ),
					'addedToOrder'     => __( 'Added to your order.', 'projectsfile-restaurant-ordering' ),
					'added'            => __( 'Added', 'projectsfile-restaurant-ordering' ),
					'soldOut'          => __( 'Sold out', 'projectsfile-restaurant-ordering' ),
					'sale'             => __( 'Offer', 'projectsfile-restaurant-ordering' ),
					'wasPrice'         => __( 'Was', 'projectsfile-restaurant-ordering' ),
					'categories'       => __( 'Menu categories', 'projectsfile-restaurant-ordering' ),
					'menuError'        => __( 'The menu did not load. Check your connection and try again.', 'projectsfile-restaurant-ordering' ),
					'tryAgain'         => __( 'Try again', 'projectsfile-restaurant-ordering' ),
					'emptyMenu'        => __( 'Nothing on the menu yet', 'projectsfile-restaurant-ordering' ),
					'emptyMenuHint'    => __( 'Dishes appear here as soon as the restaurant publishes them.', 'projectsfile-restaurant-ordering' ),
					'yourOrder'        => __( 'Your order', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: table name or number. */
					'tableLabel'       => __( 'Table %s', 'projectsfile-restaurant-ordering' ),
					'emptyCart'        => __( 'Your basket is empty', 'projectsfile-restaurant-ordering' ),
					'promoCode'        => __( 'Promo code', 'projectsfile-restaurant-ordering' ),
					'apply'            => __( 'Apply', 'projectsfile-restaurant-ordering' ),
					'remove'           => __( 'Remove', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: promo code. */
					'removeCode'       => __( 'Remove code %s', 'projectsfile-restaurant-ordering' ),
					'codeApplied'      => __( 'Code applied.', 'projectsfile-restaurant-ordering' ),
					'enterCode'        => __( 'Enter a code.', 'projectsfile-restaurant-ordering' ),
					/* translators: 1: points balance, 2: their value. */
					'pointsBalance'    => __( 'You have %1$s points, worth %2$s.', 'projectsfile-restaurant-ordering' ),
					'pointsToUse'      => __( 'Points to use', 'projectsfile-restaurant-ordering' ),
					'useAll'           => __( 'Use the most', 'projectsfile-restaurant-ordering' ),
					'stopUsing'        => __( 'Stop using points', 'projectsfile-restaurant-ordering' ),
					/* translators: 1: points, 2: money value. */
					'pointsApplied'    => __( '%1$s points used, saving %2$s.', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: minimum number of points. */
					'pointsMinimum'    => __( 'Use at least %s points.', 'projectsfile-restaurant-ordering' ),
					'emptyCartHint'    => __( 'Add a dish from the menu to start your order.', 'projectsfile-restaurant-ordering' ),
					/* translators: %d: number of items. */
					'itemSingular'     => __( '%d item', 'projectsfile-restaurant-ordering' ),
					/* translators: %d: number of items. */
					'itemPlural'       => __( '%d items', 'projectsfile-restaurant-ordering' ),
					'checkout'         => __( 'Checkout', 'projectsfile-restaurant-ordering' ),
					'subtotal'         => __( 'Subtotal', 'projectsfile-restaurant-ordering' ),
					'discount'         => __( 'Discount', 'projectsfile-restaurant-ordering' ),
					'delivery'         => __( 'Delivery', 'projectsfile-restaurant-ordering' ),
					'serviceFee'       => __( 'Service fee', 'projectsfile-restaurant-ordering' ),
					'tax'              => __( 'Tax', 'projectsfile-restaurant-ordering' ),
					'total'            => __( 'Total', 'projectsfile-restaurant-ordering' ),
					'required'         => __( 'Required', 'projectsfile-restaurant-ordering' ),
					'optional'         => __( 'Optional', 'projectsfile-restaurant-ordering' ),
					/* translators: %d: maximum number of choices. */
					'requiredUpTo'     => __( 'Required · up to %d', 'projectsfile-restaurant-ordering' ),
					/* translators: %d: maximum number of choices. */
					'optionalUpTo'     => __( 'Optional · up to %d', 'projectsfile-restaurant-ordering' ),
					/* translators: %d: maximum number of choices. */
					'chooseUpTo'       => __( 'Choose up to %d.', 'projectsfile-restaurant-ordering' ),
					/* translators: %d: minimum number of choices. */
					'chooseAtLeast'    => __( 'Choose at least %d.', 'projectsfile-restaurant-ordering' ),
					'chooseOne'        => __( 'Choose one to continue.', 'projectsfile-restaurant-ordering' ),
					'notes'            => __( 'Notes for the kitchen', 'projectsfile-restaurant-ordering' ),
					'notesPlaceholder' => __( 'e.g. no onions', 'projectsfile-restaurant-ordering' ),
					'quantity'         => __( 'Quantity', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: dish name. */
					'quantityFor'      => __( 'Quantity of %s', 'projectsfile-restaurant-ordering' ),
					'fewer'            => __( 'One fewer', 'projectsfile-restaurant-ordering' ),
					'more'             => __( 'One more', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: dish name. */
					'removeNamed'      => __( 'Remove %s', 'projectsfile-restaurant-ordering' ),
					'close'            => __( 'Close', 'projectsfile-restaurant-ordering' ),
					'genericError'     => __( 'Something went wrong. Please try again.', 'projectsfile-restaurant-ordering' ),
					'loadingTimes'     => __( 'Checking available times…', 'projectsfile-restaurant-ordering' ),
					'asap'             => __( 'As soon as possible', 'projectsfile-restaurant-ordering' ),
					'scheduleLater'    => __( 'Schedule for later', 'projectsfile-restaurant-ordering' ),
					'chooseTime'       => __( 'Choose a time for your order.', 'projectsfile-restaurant-ordering' ),
					'invalidEmail'     => __( 'Enter an email address like name@example.com.', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: field label, such as "name". */
					'enterField'       => __( 'Enter your %s.', 'projectsfile-restaurant-ordering' ),
					'thisField'        => __( 'details here', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: dish name. */
					'removedNamed'     => __( 'Removed %s.', 'projectsfile-restaurant-ordering' ),
					'undo'             => __( 'Undo', 'projectsfile-restaurant-ordering' ),
					'browseMenu'       => __( 'Browse the menu', 'projectsfile-restaurant-ordering' ),
					'laterOnly'        => __( 'We are closed right now, so choose a time for later.', 'projectsfile-restaurant-ordering' ),
					'closed'           => __( 'We are not taking orders at the moment.', 'projectsfile-restaurant-ordering' ),
					'noTimes'          => __( 'No times available', 'projectsfile-restaurant-ordering' ),
					'date'             => __( 'Date', 'projectsfile-restaurant-ordering' ),
					'time'             => __( 'Time', 'projectsfile-restaurant-ordering' ),
					'placing'          => __( 'Placing your order…', 'projectsfile-restaurant-ordering' ),
					'chooseDate'       => __( 'Choose a date to see available times.', 'projectsfile-restaurant-ordering' ),
					'noTables'         => __( 'No tables left for that date and party size. Try another day or fewer people.', 'projectsfile-restaurant-ordering' ),
					'bookingConfirmed' => __( 'Your table is booked', 'projectsfile-restaurant-ordering' ),
					/* translators: 1: party size, 2: date, 3: time. */
					'bookingSummary'   => __( 'Table for %1$s on %2$s at %3$s.', 'projectsfile-restaurant-ordering' ),
					'reference'        => __( 'Reference', 'projectsfile-restaurant-ordering' ),
					'bookingEmail'     => __( 'We have emailed you the details.', 'projectsfile-restaurant-ordering' ),
					'noDelivery'       => __( 'We do not deliver to that address yet.', 'projectsfile-restaurant-ordering' ),
					'deliversHere'     => __( 'We deliver to you from', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: delivery fee. */
					'deliveryFee'      => __( '%s delivery', 'projectsfile-restaurant-ordering' ),
					'freeDelivery'     => __( 'Free delivery', 'projectsfile-restaurant-ordering' ),
					/* translators: %d: minutes. */
					'etaMinutes'       => __( 'About %d min', 'projectsfile-restaurant-ordering' ),
					/* translators: %s: minimum order value. */
					'minimumOrder'     => __( '%s minimum', 'projectsfile-restaurant-ordering' ),
					'orderFromHere'    => __( 'Order from here', 'projectsfile-restaurant-ordering' ),
				),
			)
		);
	}

	/**
	 * Serve the tracking and QR endpoints, and keep the checkout uncached.
	 *
	 * @return void
	 */
	public function maybe_handle_endpoints(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public reads keyed by a secret token, nothing is changed.
		$token = isset( $_GET[ self::TRACK_VAR ] )
			? sanitize_text_field( wp_unslash( (string) $_GET[ self::TRACK_VAR ] ) )
			: '';

		if ( '' !== $token ) {
			$this->render_tracking_page( $token );
			exit;
		}

		$table_token = isset( $_GET['projectsfile_table'] )
			? sanitize_text_field( wp_unslash( (string) $_GET['projectsfile_table'] ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' !== $table_token ) {
			// Read-only: show a confirmation page. The change happens on POST.
			$this->render_table_confirmation( $table_token );
			exit;
		}

		if ( $this->pages->is_showing( 'checkout' ) ) {
			$this->prevent_page_caching();
		}
	}

	/**
	 * Keep this response out of every page cache.
	 *
	 * The checkout is drawn from the visitor's own basket on the server. A
	 * cached copy would show one customer somebody else's basket, or an
	 * empty one with no way to pay. The constant is the convention the
	 * common page caches honour.
	 *
	 * @return void
	 */
	private function prevent_page_caching(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The name page caches look for.
		}

		// LiteSpeed Cache's own switch; it does nothing on a site without it.
		do_action( 'litespeed_control_set_nocache', 'ProjectsFile Restaurant Ordering checkout' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's hook.

		nocache_headers();
	}

	/**
	 * Load the ordering bundle on a dish's own page.
	 *
	 * @return void
	 */
	public function enqueue_for_dish_page(): void {
		if ( is_singular( PostTypes::ITEM ) ) {
			$this->enqueue();
		}
	}

	/**
	 * Turn a dish's page into somewhere it can be ordered from.
	 *
	 * WordPress gives every dish a page of its own, and left alone that page
	 * is the theme's blog-post layout: a title and a description, with no
	 * price and no way to order. This replaces the content with the photo,
	 * price, allergens and an Add to order button — inside the theme's own
	 * single template, so the site's header, footer and title all stay.
	 *
	 * Only for the dish the page is about, and only in the page body. An
	 * excerpt built from the content is left alone.
	 *
	 * @param mixed $content The dish's content, already filtered.
	 * @return mixed
	 */
	public function render_dish_page( mixed $content ): mixed {
		if ( ! is_string( $content ) || doing_filter( 'get_the_excerpt' ) || ! in_the_loop() ) {
			return $content;
		}

		$post_id = (int) get_the_ID();

		if ( ! $this->is_dish_page_for( $post_id ) ) {
			return $content;
		}

		$item = MenuItem::find( $post_id );

		if ( null === $item ) {
			return $content;
		}

		$this->enqueue();

		return Template::render(
			'frontend/single-item.php',
			array(
				'item'     => $item,
				'content'  => $content,
				'menu_url' => $this->pages->url( 'menu' ),
			)
		);
	}

	/**
	 * Keep the theme from printing a dish's photo a second time.
	 *
	 * The dish page shows the photo beside the price, and most themes would
	 * also print it above the title. Only the dish being viewed is affected,
	 * so any other dish shown on the same page keeps its image.
	 *
	 * @param mixed $html    The image markup.
	 * @param mixed $post_id The post it belongs to.
	 * @return mixed
	 */
	public function hide_theme_dish_photo( mixed $html, mixed $post_id ): mixed {
		return $this->is_dish_page_for( (int) $post_id ) ? '' : $html;
	}

	/**
	 * Whether this request is a dish's page, and the post is that dish.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function is_dish_page_for( int $post_id ): bool {
		return $post_id > 0
			&& is_singular( PostTypes::ITEM )
			&& is_main_query()
			&& get_queried_object_id() === $post_id;
	}

	/**
	 * Render the customer-facing tracking page.
	 *
	 * @param string $token Tracking token.
	 * @return void
	 */
	private function render_tracking_page( string $token ): void {
		$order = Plugin::instance()->get( OrderRepository::class )->find_by_token( $token );

		$this->enqueue();

		// Refresh while the order is live so a customer watching the page sees it move. Stops once it is closed.
		if ( null !== $order && ! \ProjectsFile\Domain\Order\OrderStatus::is_terminal( $order->status() ) ) {
			wp_add_inline_script( 'projectsfile', 'window.setTimeout( function () { window.location.reload(); }, 60000 );' );
		}

		status_header( null === $order ? 404 : 200 );
		nocache_headers();

		$body = Template::render(
			'frontend/order-tracking.php',
			array(
				'order' => $order,
				'token' => $token,
			)
		);

		$this->output_in_theme( $body, __( 'Track your order', 'projectsfile-restaurant-ordering' ) );
	}

	/**
	 * Print a full page in the site's own header and footer.
	 *
	 * Classic themes have header.php and footer.php. Block themes have
	 * neither, and get_header() there falls back to WordPress's bare
	 * compatibility header, so the page looked like a different site. For
	 * those, the theme's header and footer template parts are rendered
	 * around the content instead.
	 *
	 * @param string $body  Page content, already escaped.
	 * @param string $title Document title.
	 * @return void
	 */
	private function output_in_theme( string $body, string $title ): void {
		add_filter(
			'pre_get_document_title',
			static fn(): string => $title . ' – ' . get_bloginfo( 'name' )
		);

		if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
			get_header();
			// Classic themes wrap page content in their own padded container,
			// which this page bypasses, so it brings its own.
			echo '<main class="projectsfile-standalone__main">';
			echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the template.
			echo '</main>';
			get_footer();

			return;
		}

		// Rendered before wp_head() so the blocks' styles are enqueued in time.
		$header = do_blocks( '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->' );
		$footer = do_blocks( '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'projectsfile-standalone' ); ?>>
<?php wp_body_open(); ?>
<div class="wp-site-blocks">
	<?php echo $header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered blocks. ?>
	<main class="projectsfile-standalone__main">
		<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the template. ?>
	</main>
	<?php echo $footer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered blocks. ?>
</div>
<?php wp_footer(); ?>
</body>
</html>
		<?php
	}

	/**
	 * Show the confirm-table page for a QR scan. Changes nothing.
	 *
	 * @param string $token The table's QR token.
	 * @return void
	 */
	private function render_table_confirmation( string $token ): void {
		$allowed = array(
			'form'   => array( 'method' => true, 'action' => true ),
			'input'  => array( 'type' => true, 'name' => true, 'value' => true, 'id' => true ),
			'p'      => array(),
			'button' => array( 'type' => true ),
		);

		$body = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="projectsfile_bind_table">'
			. '<input type="hidden" name="table" value="' . esc_attr( $token ) . '">'
			. wp_nonce_field( 'projectsfile_bind_table_' . $token, '_wpnonce', false, false )
			. '<p>' . esc_html__( 'Start your order for this table?', 'projectsfile-restaurant-ordering' ) . '</p>'
			. '<button type="submit">' . esc_html__( 'Start ordering', 'projectsfile-restaurant-ordering' ) . '</button>'
			. '</form>';

		wp_die(
			wp_kses( $body, $allowed ),
			esc_html__( 'Table ordering', 'projectsfile-restaurant-ordering' ),
			array( 'response' => 200 )
		);
	}

	/**
	 * Bind the table after the confirm form is posted with a valid nonce.
	 *
	 * @return void
	 */
	public function handle_table_bind(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below against a token-bound nonce.
		$token = isset( $_POST['table'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['table'] ) ) : '';

		check_admin_referer( 'projectsfile_bind_table_' . $token );

		if ( '' !== $token ) {
			$this->bind_table_session( $token );
		}

		wp_safe_redirect( home_url( '/' ) );
		exit;
	}

	/**
	 * Attach the visitor's cart to a table from a QR scan.
	 *
	 * @param string $token The table's QR token.
	 * @return void
	 */
	private function bind_table_session( string $token ): void {
		global $wpdb;

		$table = \ProjectsFile\Database\Schema::table( 'tables' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, location_id, is_orderable FROM %i WHERE qr_token = %s LIMIT 1",
				$table,
				$token
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) || empty( $row['is_orderable'] ) ) {
			return;
		}

		$cart = Cart::current();

		$cart->set_table( (int) $row['id'] );
		$cart->set_location( (int) $row['location_id'] );
	}

	/**
	 * Attach the accent colour to the front-end stylesheet as CSS custom properties.
	 *
	 * Lets a restaurant match its brand without writing CSS or shipping a
	 * generated stylesheet that has to be regenerated on every save.
	 *
	 * @return void
	 */
	private function add_accent_variables(): void {
		$settings = Plugin::instance()->get( Settings::class );
		$accent   = $settings->string( 'appearance.accent_color', '#c8402f' );

		$accent = sanitize_hex_color( $accent );

		if ( null === $accent ) {
			return;
		}

		wp_add_inline_style(
			'projectsfile',
			sprintf(
				':root{--projectsfile-accent:%1$s;--projectsfile-on-accent:%2$s;}',
				$accent,
				\ProjectsFile\Support\Str::is_dark( $accent ) ? '#ffffff' : '#1c1917'
			)
		);
	}

	/**
	 * `[projectsfile_menu]` — the ordering menu.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode_menu( array|string $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'category' => '',
				'layout'   => '',
				'columns'  => '',
				'search'   => 'yes',
				'location' => '0',
				'limit'    => '0',
			),
			(array) $atts,
			'projectsfile_menu'
		);

		$this->enqueue();

		return Template::render( 'frontend/menu.php', array( 'atts' => $atts ) );
	}

	/**
	 * `[projectsfile_cart]` — a standalone basket.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode_cart( array|string $atts = array() ): string {
		$this->enqueue();

		return Template::render( 'frontend/cart.php', array( 'cart' => Cart::current() ) );
	}

	/**
	 * `[projectsfile_checkout]` — the checkout form.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode_checkout( array|string $atts = array() ): string {
		$this->enqueue();

		return Template::render( 'frontend/checkout.php', array( 'cart' => Cart::current() ) );
	}

	/**
	 * `[projectsfile_order_tracking]` — a tracking lookup form.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode_tracking( array|string $atts = array() ): string {
		$this->enqueue();

		return Template::render( 'frontend/tracking-form.php' );
	}

	/**
	 * `[projectsfile_hours]` — opening hours.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode_hours( array|string $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'location' => '0',
				'service'  => 'all',
			),
			(array) $atts,
			'projectsfile_hours'
		);

		wp_enqueue_style( 'projectsfile' );

		return Template::render( 'frontend/hours.php', array( 'atts' => $atts ) );
	}

	/**
	 * `[projectsfile_rewards]` — points, points history and past orders.
	 *
	 * @param array<string, string>|string $atts Attributes.
	 * @return string
	 */
	public function shortcode_rewards( array|string $atts = array() ): string {
		$this->enqueue_storefront();
		$this->no_page_cache();

		$atts = shortcode_atts(
			array(
				'show'  => 'all',
				'limit' => '20',
			),
			(array) $atts,
			'projectsfile_rewards'
		);

		return Template::render( 'frontend/rewards.php', array( 'atts' => $atts ) );
	}

	/**
	 * `[projectsfile_order_history]` — the signed-in customer's past orders.
	 *
	 * @param array<string, string>|string $atts Attributes.
	 * @return string
	 */
	public function shortcode_order_history( array|string $atts = array() ): string {
		$atts         = shortcode_atts( array( 'limit' => '20' ), (array) $atts, 'projectsfile_order_history' );
		$atts['show'] = 'orders';

		return $this->shortcode_rewards( $atts );
	}

	/**
	 * `[projectsfile_open_status]` — an "Open now" or "Closed now" badge.
	 *
	 * @param array<string, string>|string $atts Attributes.
	 * @return string
	 */
	public function shortcode_open_status( array|string $atts = array() ): string {
		$this->enqueue_storefront();
		$this->no_page_cache();

		$atts = shortcode_atts(
			array(
				'service'     => 'delivery',
				'location'    => '0',
				'open_text'   => __( 'Open now', 'projectsfile-restaurant-ordering' ),
				'closed_text' => __( 'Closed now', 'projectsfile-restaurant-ordering' ),
			),
			(array) $atts,
			'projectsfile_open_status'
		);

		$service = in_array( $atts['service'], array( 'delivery', 'pickup', 'dine_in' ), true ) ? $atts['service'] : 'delivery';
		$open    = ( new \ProjectsFile\Modules\Scheduling\SlotService() )->is_open_now( $service, (int) $atts['location'] );

		return sprintf(
			'<span class="projectsfile-open-status %1$s"><span class="projectsfile-open-status__dot" aria-hidden="true"></span>%2$s</span>',
			$open ? 'is-open' : 'is-closed',
			esc_html( $open ? $atts['open_text'] : $atts['closed_text'] )
		);
	}

	/**
	 * Personal pages must never be served from a page cache.
	 *
	 * @return void
	 */
	private function no_page_cache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The name page caches look for.
		}

		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * Whether the current request is a ProjectsFile Restaurant Ordering ordering screen.
	 *
	 * @return bool
	 */
	public static function is_ordering_page(): bool {
		if ( is_singular( PostTypes::ITEM ) ) {
			return true;
		}

		$post = get_post();

		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		foreach ( array( 'projectsfile_menu', 'projectsfile_cart', 'projectsfile_checkout', 'projectsfile_offers' ) as $shortcode ) {
			if ( has_shortcode( $post->post_content, $shortcode ) ) {
				return true;
			}
		}

		return has_block( 'projectsfile/menu', $post );
	}

	/**
	 * Loyalty details for the signed-in customer, for the checkout.
	 *
	 * @return array<string, mixed>
	 */
	public static function loyalty_data(): array {
		$registry = Plugin::instance()->get( \ProjectsFile\Modules\ModuleRegistry::class );
		$module   = $registry->is_booted( 'loyalty' ) ? $registry->get( 'loyalty' ) : null;

		if ( ! $module instanceof \ProjectsFile\Modules\Loyalty\Module || ! is_user_logged_in() ) {
			return array( 'enabled' => false );
		}

		$customer = $module->customer_for_user( get_current_user_id() );
		$balance  = $customer > 0 ? $module->balance( $customer ) : 0;

		return array(
			'enabled' => true,
			'balance' => $balance,
			'worth'   => $module->value_of( $balance ),
			'minimum' => $module->min_redeem(),
		);
	}
}
