<?php
/**
 * WooCommerce bridge.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Integrations\WooCommerce;

use ProjectsFile\Domain\Menu\MenuItem;
use ProjectsFile\Domain\Menu\PostTypes;
use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Support\Logger;
use ProjectsFile\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Optional two-way bridge to WooCommerce.
 *
 * ProjectsFile Restaurant Ordering does not need WooCommerce, and this file exists for the sites that
 * already have it — usually because they sell merchandise, gift cards or
 * subscriptions alongside food, and want one place to look at revenue.
 *
 * The bridge is deliberately *one-directional for orders*: a ProjectsFile Restaurant Ordering order
 * can be mirrored into WooCommerce for reporting and accounting, but
 * WooCommerce never becomes the source of truth. Two systems both believing
 * they own the order status is how a cancelled order gets cooked.
 *
 * Menu import is the other direction: existing WooCommerce products can be
 * pulled in as menu items so a site migrating from a Woo-based food plugin
 * does not retype its menu.
 */
final class WooCommerceBridge {

	/**
	 * Order meta key holding the mirrored WooCommerce order ID.
	 */
	private const WC_ORDER_META = '_projectsfile_wc_order_id';

	/**
	 * Product meta key linking a WooCommerce product to a menu item.
	 */
	private const LINK_META = '_projectsfile_item_id';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param Logger   $logger   Logger.
	 */
	public function __construct( Settings $settings, Logger $logger ) {
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	/**
	 * Wire hooks, if WooCommerce is active.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( ! $this->is_woocommerce_active() ) {
			return;
		}

		add_filter( 'projectsfile_settings_schema', array( $this, 'register_settings' ) );

		// Declare HPOS compatibility so WooCommerce does not warn about us.
		add_action( 'before_woocommerce_init', array( $this, 'declare_compatibility' ) );

		if ( $this->settings->bool( 'woocommerce.mirror_orders', false ) ) {
			add_action( 'projectsfile_order_status_completed', array( $this, 'mirror_order' ), 10, 2 );
		}

		add_action( 'projectsfile_import_woocommerce_products', array( $this, 'import_products' ) );
	}

	/**
	 * Whether WooCommerce is loaded.
	 *
	 * @return bool
	 */
	public function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
	}

	/**
	 * Tell WooCommerce we are compatible with High-Performance Order Storage.
	 *
	 * ProjectsFile Restaurant Ordering keeps its own order tables and never touches WooCommerce
	 * order storage directly, so this is true by construction.
	 *
	 * @return void
	 */
	public function declare_compatibility(): void {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}

		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			PROJECTSFILE_FILE,
			true
		);
	}

	/**
	 * Mirror a completed ProjectsFile Restaurant Ordering order into WooCommerce.
	 *
	 * For reporting only. The WooCommerce order is created already-complete
	 * and carries a note saying where it came from, so nobody tries to
	 * fulfil it a second time from the WooCommerce screen.
	 *
	 * @param Order  $order The ProjectsFile Restaurant Ordering order.
	 * @param string $from  Previous status.
	 * @return void
	 */
	public function mirror_order( Order $order, string $from ): void {
		if ( ! $this->is_woocommerce_active() ) {
			return;
		}

		// Never mirror twice, however many times an order is re-completed.
		if ( $order->meta( 'wc_order_id' ) ) {
			return;
		}

		try {
			$wc_order = wc_create_order(
				array(
					'status'      => 'completed',
					'customer_id' => $order->user_id(),
					'created_via' => 'projectsfile',
				)
			);

			if ( is_wp_error( $wc_order ) ) {
				throw new \RuntimeException( $wc_order->get_error_message() );
			}

			foreach ( $order->items() as $item ) {
				$wc_order->add_fee(
					(object) array(
						'name'      => $item->quantity_label() . ' x ' . $item->name(),
						'amount'    => $item->total()->major(),
						'total'     => $item->total()->major(),
						'tax_class' => '',
						'tax_status'=> 'none',
					)
				);
			}

			$wc_order->set_billing_first_name( $order->customer_name() );
			$wc_order->set_billing_email( $order->customer_email() );
			$wc_order->set_billing_phone( $order->customer_phone() );
			$wc_order->set_payment_method_title( $order->payment_method() );

			$wc_order->add_order_note(
				sprintf(
					/* translators: %s: ProjectsFile Restaurant Ordering order number. */
					__( 'Mirrored from ProjectsFile Restaurant Ordering order %s. Manage it in ProjectsFile Restaurant Ordering, not here.', 'projectsfile-restaurant-ordering' ),
					$order->number()
				)
			);

			$wc_order->update_meta_data( self::WC_ORDER_META, $order->id() );
			$wc_order->calculate_totals( false );
			$wc_order->save();

			$this->logger->info(
				'Mirrored order {number} into WooCommerce as #{wc}.',
				array(
					'number' => $order->number(),
					'wc'     => $wc_order->get_id(),
				)
			);
		} catch ( \Throwable $e ) {
			// A reporting mirror must never break the real order.
			$this->logger->error(
				'Could not mirror an order into WooCommerce: {error}',
				array( 'error' => $e->getMessage() )
			);
		}
	}

	/**
	 * Import WooCommerce products as menu items.
	 *
	 * For sites moving off a WooCommerce-based food plugin. Idempotent: an
	 * already-imported product updates its menu item rather than creating a
	 * duplicate, so the import can be re-run safely.
	 *
	 * @param int $limit How many products to process.
	 * @return array{created: int, updated: int, skipped: int}
	 */
	public function import_products( int $limit = 200 ): array {
		$result = array(
			'created' => 0,
			'updated' => 0,
			'skipped' => 0,
		);

		if ( ! $this->is_woocommerce_active() ) {
			return $result;
		}

		$products = wc_get_products(
			array(
				'status' => 'publish',
				'limit'  => $limit,
			)
		);

		foreach ( $products as $product ) {
			$existing = (int) $product->get_meta( self::LINK_META );

			$data = array(
				'post_title'   => $product->get_name(),
				'post_content' => $product->get_description(),
				'post_excerpt' => $product->get_short_description(),
				'post_status'  => 'publish',
				'post_type'    => PostTypes::ITEM,
			);

			if ( $existing > 0 && null !== MenuItem::find( $existing ) ) {
				$data['ID'] = $existing;

				wp_update_post( $data );

				++$result['updated'];

				$item_id = $existing;
			} else {
				$item_id = wp_insert_post( $data );

				if ( is_wp_error( $item_id ) || 0 === $item_id ) {
					++$result['skipped'];
					continue;
				}

				++$result['created'];

				$product->update_meta_data( self::LINK_META, $item_id );
				$product->save();
			}

			// Prices convert to minor units: ProjectsFile Restaurant Ordering never stores a float.
			update_post_meta(
				$item_id,
				'_projectsfile_price',
				Money::from_major( (string) $product->get_regular_price() )->minor()
			);

			if ( '' !== (string) $product->get_sale_price() ) {
				update_post_meta(
					$item_id,
					'_projectsfile_sale_price',
					Money::from_major( (string) $product->get_sale_price() )->minor()
				);
			}

			update_post_meta( $item_id, '_projectsfile_sku', $product->get_sku() );

			$thumbnail = $product->get_image_id();

			if ( $thumbnail ) {
				set_post_thumbnail( $item_id, (int) $thumbnail );
			}

			// Carry the product categories across as menu categories.
			$terms = wp_get_object_terms( $product->get_id(), 'product_cat', array( 'fields' => 'names' ) );

			if ( is_array( $terms ) && ! empty( $terms ) ) {
				wp_set_object_terms( $item_id, $terms, PostTypes::CATEGORY );
			}
		}

		$this->logger->info(
			'WooCommerce import finished: {created} created, {updated} updated, {skipped} skipped.',
			$result
		);

		return $result;
	}

	/**
	 * Add the WooCommerce settings tab.
	 *
	 * @param array<string, array<string, mixed>> $schema The settings schema.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_settings( array $schema ): array {
		$schema['woocommerce'] = array(
			'label'       => __( 'WooCommerce', 'projectsfile-restaurant-ordering' ),
			'description' => __( 'Optional. ProjectsFile Restaurant Ordering works without WooCommerce; these settings only matter if you already run it.', 'projectsfile-restaurant-ordering' ),
			'fields'      => array(
				'woocommerce.mirror_orders' => array(
					'label'       => __( 'Mirror completed orders', 'projectsfile-restaurant-ordering' ),
					'type'        => 'toggle',
					'description' => __( 'Copy each completed order into WooCommerce for reporting. ProjectsFile Restaurant Ordering stays in charge of fulfilment.', 'projectsfile-restaurant-ordering' ),
				),
				'woocommerce.import_help'   => array(
					'label'       => __( 'Import products', 'projectsfile-restaurant-ordering' ),
					'type'        => 'text',
					'description' => __( 'Moving from a WooCommerce food plugin? Run wp projectsfile import-woo to bring your products across as menu items. Re-running it updates rather than duplicates.', 'projectsfile-restaurant-ordering' ),
				),
			),
		);

		return $schema;
	}
}
