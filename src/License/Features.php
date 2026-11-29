<?php
/**
 * Feature gating.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\License;

use ProjectsFile\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * The single source of truth for what is free and what is Pro.
 *
 * Feature gating lives in one table rather than scattered `is_pro()` calls,
 * so the answer to "what does the free version actually do?" is one file,
 * and moving a feature between tiers is a one-line change.
 *
 * The free tier is deliberately a *complete, usable ordering system*, not a
 * demo. A single-site takeaway can run on it forever. Pro sells the things a
 * growing operation needs — multiple branches, a kitchen display, dispatch,
 * SMS, analytics — which is where the willingness to pay actually is.
 */
final class Features {

	/**
	 * Feature key => required tier.
	 *
	 * @var array<string, string>
	 */
	private const MATRIX = array(

		// ---- Core: a complete single-site ordering system. ----
		'menu'                 => LicenseStatus::TIER_CORE,
		'menu_layouts'         => LicenseStatus::TIER_CORE,
		'modifiers'            => LicenseStatus::TIER_CORE,
		'cart'                 => LicenseStatus::TIER_CORE,
		'checkout'             => LicenseStatus::TIER_CORE,
		'orders'               => LicenseStatus::TIER_CORE,
		'order_tracking'       => LicenseStatus::TIER_CORE,
		'opening_hours'        => LicenseStatus::TIER_CORE,
		'time_slots'           => LicenseStatus::TIER_CORE,
		'delivery_zones'       => LicenseStatus::TIER_CORE,
		'email_notifications'  => LicenseStatus::TIER_CORE,
		'payments_offline'     => LicenseStatus::TIER_CORE,
		'payments_stripe'      => LicenseStatus::TIER_CORE,
		'coupons'              => LicenseStatus::TIER_CORE,
		'qr_menu'              => LicenseStatus::TIER_CORE,
		'customers'            => LicenseStatus::TIER_CORE,
		'blocks'               => LicenseStatus::TIER_CORE,
		'dietary_labels'       => LicenseStatus::TIER_CORE,

		// ---- Pro: kitchen and service operations. ----
		'kds'                  => LicenseStatus::TIER_PRO,
		'pos'                  => LicenseStatus::TIER_PRO,
		'table_management'     => LicenseStatus::TIER_PRO,
		'table_ordering'       => LicenseStatus::TIER_PRO,
		'floor_plan'           => LicenseStatus::TIER_PRO,
		'reservations'         => LicenseStatus::TIER_PRO,
		'reservation_deposits' => LicenseStatus::TIER_PRO,
		'waitlist'             => LicenseStatus::TIER_PRO,
		'course_management'    => LicenseStatus::TIER_PRO,
		'split_bill'           => LicenseStatus::TIER_PRO,

		// ---- Pro: delivery operations and notifications. ----
		'drivers'              => LicenseStatus::TIER_PRO,
		'dispatch'             => LicenseStatus::TIER_PRO,
		'driver_tracking'      => LicenseStatus::TIER_PRO,
		'route_optimisation'   => LicenseStatus::TIER_PRO,
		'zones_radius'         => LicenseStatus::TIER_PRO,
		'zones_polygon'        => LicenseStatus::TIER_PRO,
		'distance_pricing'     => LicenseStatus::TIER_PRO,
		'sms_notifications'    => LicenseStatus::TIER_PRO,
		'whatsapp'             => LicenseStatus::TIER_PRO,
		'push_notifications'   => LicenseStatus::TIER_PRO,
		'thermal_printing'     => LicenseStatus::TIER_PRO,

		// ---- Pro: growth and multi-site. ----
		'multi_location'       => LicenseStatus::TIER_PRO,
		'location_finder'      => LicenseStatus::TIER_PRO,
		'per_location_pricing' => LicenseStatus::TIER_PRO,
		'advanced_modifiers'   => LicenseStatus::TIER_PRO,
		'conditional_addons'   => LicenseStatus::TIER_PRO,
		'combos'               => LicenseStatus::TIER_PRO,
		'upsells'              => LicenseStatus::TIER_PRO,
		'cart_bumps'           => LicenseStatus::TIER_PRO,
		'timed_menus'          => LicenseStatus::TIER_PRO,
		'availability_86'      => LicenseStatus::TIER_PRO,
		'loyalty'              => LicenseStatus::TIER_PRO,
		'wallet'               => LicenseStatus::TIER_PRO,
		'analytics'            => LicenseStatus::TIER_PRO,
		'nutrition'            => LicenseStatus::TIER_PRO,
		'allergens'            => LicenseStatus::TIER_PRO,
		'custom_statuses'      => LicenseStatus::TIER_PRO,
		'tips'                 => LicenseStatus::TIER_PRO,
		'service_fees'         => LicenseStatus::TIER_PRO,
		'webhooks'             => LicenseStatus::TIER_PRO,
		'white_label'          => LicenseStatus::TIER_PRO,
		'multi_vendor'         => LicenseStatus::TIER_PRO,
	);

	/**
	 * Human-readable names, used in upgrade prompts and the feature table.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'kds'                  => __( 'Kitchen Display System', 'projectsfile-restaurant-ordering' ),
			'pos'                  => __( 'Point of Sale', 'projectsfile-restaurant-ordering' ),
			'table_management'     => __( 'Table management', 'projectsfile-restaurant-ordering' ),
			'table_ordering'       => __( 'QR table ordering', 'projectsfile-restaurant-ordering' ),
			'floor_plan'           => __( 'Floor plan editor', 'projectsfile-restaurant-ordering' ),
			'reservations'         => __( 'Table reservations', 'projectsfile-restaurant-ordering' ),
			'reservation_deposits' => __( 'Reservation deposits', 'projectsfile-restaurant-ordering' ),
			'waitlist'             => __( 'Waitlist', 'projectsfile-restaurant-ordering' ),
			'course_management'    => __( 'Course management', 'projectsfile-restaurant-ordering' ),
			'split_bill'           => __( 'Split the bill', 'projectsfile-restaurant-ordering' ),
			'drivers'              => __( 'Driver management', 'projectsfile-restaurant-ordering' ),
			'dispatch'             => __( 'Delivery dispatch', 'projectsfile-restaurant-ordering' ),
			'driver_tracking'      => __( 'Live driver tracking', 'projectsfile-restaurant-ordering' ),
			'route_optimisation'   => __( 'Route optimisation', 'projectsfile-restaurant-ordering' ),
			'zones_radius'         => __( 'Radius delivery zones', 'projectsfile-restaurant-ordering' ),
			'zones_polygon'        => __( 'Map-drawn delivery zones', 'projectsfile-restaurant-ordering' ),
			'distance_pricing'     => __( 'Distance-based delivery pricing', 'projectsfile-restaurant-ordering' ),
			'sms_notifications'    => __( 'SMS notifications', 'projectsfile-restaurant-ordering' ),
			'whatsapp'             => __( 'WhatsApp notifications', 'projectsfile-restaurant-ordering' ),
			'push_notifications'   => __( 'Browser push notifications', 'projectsfile-restaurant-ordering' ),
			'thermal_printing'     => __( 'Automatic kitchen printing', 'projectsfile-restaurant-ordering' ),
			'multi_location'       => __( 'Multiple locations', 'projectsfile-restaurant-ordering' ),
			'location_finder'      => __( 'Location finder', 'projectsfile-restaurant-ordering' ),
			'per_location_pricing' => __( 'Per-location menus and pricing', 'projectsfile-restaurant-ordering' ),
			'advanced_modifiers'   => __( 'Advanced modifier rules', 'projectsfile-restaurant-ordering' ),
			'conditional_addons'   => __( 'Conditional add-ons', 'projectsfile-restaurant-ordering' ),
			'combos'               => __( 'Combos and meal deals', 'projectsfile-restaurant-ordering' ),
			'upsells'              => __( 'Upsells', 'projectsfile-restaurant-ordering' ),
			'cart_bumps'           => __( 'Cart bumps', 'projectsfile-restaurant-ordering' ),
			'timed_menus'          => __( 'Time-limited menus', 'projectsfile-restaurant-ordering' ),
			'availability_86'      => __( 'Sold-out board', 'projectsfile-restaurant-ordering' ),
			'loyalty'              => __( 'Loyalty points', 'projectsfile-restaurant-ordering' ),
			'wallet'               => __( 'Customer wallet', 'projectsfile-restaurant-ordering' ),
			'analytics'            => __( 'Sales analytics', 'projectsfile-restaurant-ordering' ),
			'nutrition'            => __( 'Nutritional information', 'projectsfile-restaurant-ordering' ),
			'allergens'            => __( 'Allergen management', 'projectsfile-restaurant-ordering' ),
			'custom_statuses'      => __( 'Custom order statuses', 'projectsfile-restaurant-ordering' ),
			'tips'                 => __( 'Tipping', 'projectsfile-restaurant-ordering' ),
			'service_fees'         => __( 'Service fees', 'projectsfile-restaurant-ordering' ),
			'webhooks'             => __( 'Webhooks', 'projectsfile-restaurant-ordering' ),
			'white_label'          => __( 'White labelling', 'projectsfile-restaurant-ordering' ),
			'multi_vendor'         => __( 'Multi-vendor food courts', 'projectsfile-restaurant-ordering' ),
		);
	}

	/**
	 * Whether a feature is available on this install.
	 *
	 * @param string $feature Feature key.
	 * @return bool
	 */
	public static function enabled( string $feature ): bool {
		$required = self::required_tier( $feature );

		if ( LicenseStatus::TIER_CORE === $required ) {
			return true;
		}

		$enabled = Plugin::instance()->get( LicenseManager::class )->is_pro();

		/**
		 * Filter whether a specific feature is enabled.
		 *
		 * @since 1.0.0
		 *
		 * @param bool   $enabled Whether the feature is available.
		 * @param string $feature The feature key.
		 */
		return (bool) apply_filters( 'projectsfile_feature_enabled', $enabled, $feature );
	}

	/**
	 * The tier a feature requires.
	 *
	 * Unknown keys default to Pro: a feature added without a matrix entry
	 * should fail closed, never accidentally ship free.
	 *
	 * @param string $feature Feature key.
	 * @return string
	 */
	public static function required_tier( string $feature ): string {
		return self::MATRIX[ $feature ] ?? LicenseStatus::TIER_PRO;
	}

	/**
	 * Whether a feature is Pro-only.
	 *
	 * @param string $feature Feature key.
	 * @return bool
	 */
	public static function is_pro_feature( string $feature ): bool {
		return LicenseStatus::TIER_PRO === self::required_tier( $feature );
	}

	/**
	 * Every feature key, grouped by tier.
	 *
	 * @return array<string, array<int, string>>
	 */
	public static function by_tier(): array {
		$grouped = array(
			LicenseStatus::TIER_CORE => array(),
			LicenseStatus::TIER_PRO  => array(),
		);

		foreach ( self::MATRIX as $feature => $tier ) {
			$grouped[ $tier ][] = $feature;
		}

		return $grouped;
	}

	/**
	 * A display label for a feature key.
	 *
	 * @param string $feature Feature key.
	 * @return string
	 */
	public static function label( string $feature ): string {
		$labels = self::labels();

		return $labels[ $feature ] ?? ucwords( str_replace( '_', ' ', $feature ) );
	}

	/**
	 * Stop execution unless a feature is available.
	 *
	 * The guard for REST callbacks and admin-post handlers: a Pro endpoint
	 * must reject an unlicensed request, not merely be hidden from the menu.
	 *
	 * @param string $feature Feature key.
	 * @return true|\WP_Error
	 */
	public static function guard( string $feature ): bool|\WP_Error {
		if ( self::enabled( $feature ) ) {
			return true;
		}

		return new \WP_Error(
			'projectsfile_pro_required',
			sprintf(
				/* translators: %s: feature name. */
				__( '%s requires a ProjectsFile Restaurant Ordering Pro license.', 'projectsfile-restaurant-ordering' ),
				self::label( $feature )
			),
			array( 'status' => 402 )
		);
	}
}
