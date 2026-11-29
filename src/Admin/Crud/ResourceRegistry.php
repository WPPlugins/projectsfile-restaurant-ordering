<?php
/**
 * CRUD resource registry.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Crud;

use ProjectsFile\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Every editable resource, declared in one place.
 *
 * Reading this file tells you the whole editable surface of ProjectsFile Restaurant Ordering: what
 * can be changed, by whom, and with what validation. That is deliberately
 * one file rather than scattered across nine screens.
 */
final class ResourceRegistry {

	/**
	 * Memoised resources.
	 *
	 * @var array<string, Resource>|null
	 */
	private ?array $resources = null;

	/**
	 * Every registered resource.
	 *
	 * @return array<string, Resource>
	 */
	public function all(): array {
		if ( null !== $this->resources ) {
			return $this->resources;
		}

		$resources = array(
			$this->locations(),
			$this->hours(),
			$this->slots(),
			$this->zones(),
			$this->tables(),
			$this->shifts(),
			$this->drivers(),
			$this->printers(),
			$this->promotions(),
			$this->modifier_groups(),
			$this->modifiers(),
		);

		$keyed = array();

		foreach ( $resources as $resource ) {
			$keyed[ $resource->key() ] = $resource;
		}

		/**
		 * Filter the editable resources.
		 *
		 * Add a `Resource` here and it gains a list screen, an edit form and
		 * REST endpoints with no further work.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, Resource> $keyed Resources keyed by key.
		 */
		$filtered = (array) apply_filters( 'projectsfile_crud_resources', $keyed );

		$this->resources = array_filter(
			$filtered,
			static fn( $resource ): bool => $resource instanceof Resource
		);

		return $this->resources;
	}

	/**
	 * One resource by key.
	 *
	 * @param string $key Resource key.
	 * @return Resource|null
	 */
	public function get( string $key ): ?Resource {
		return $this->all()[ $key ] ?? null;
	}

	/**
	 * Branches.
	 *
	 * @return Resource
	 */
	private function locations(): Resource {
		return ( new Resource(
			'locations',
			'locations',
			array(
				'singular' => __( 'Location', 'projectsfile-restaurant-ordering' ),
				'plural'   => __( 'Locations', 'projectsfile-restaurant-ordering' ),
			),
			'projectsfile_manage_locations'
		) )
			->describe( __( 'Each branch keeps its own hours, prices, delivery zones and tables.', 'projectsfile-restaurant-ordering' ) )
			->order_by( 'sort_order' )
			->slug( 'slug', 'name' )
			->field( Field::make( 'name', 'text', __( 'Name', 'projectsfile-restaurant-ordering' ), array( 'required' => true, 'column' => true ) ) )
			->field( Field::make( 'slug', 'text', __( 'Slug', 'projectsfile-restaurant-ordering' ), array( 'help' => __( 'Used in the branch URL. Lowercase, no spaces.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field(
				Field::make(
					'status',
					'select',
					__( 'Status', 'projectsfile-restaurant-ordering' ),
					array(
						'column'  => true,
						'default' => 'active',
						'choices' => array(
							'active'   => __( 'Active', 'projectsfile-restaurant-ordering' ),
							'inactive' => __( 'Hidden', 'projectsfile-restaurant-ordering' ),
						),
					)
				)
			)
			->field( Field::make( 'phone', 'text', __( 'Phone', 'projectsfile-restaurant-ordering' ), array( 'column' => true ) ) )
			->field( Field::make( 'email', 'email', __( 'Email', 'projectsfile-restaurant-ordering' ) ) )
			->field( Field::make( 'line1', 'text', __( 'Address', 'projectsfile-restaurant-ordering' ) ) )
			->field( Field::make( 'line2', 'text', __( 'Address line 2', 'projectsfile-restaurant-ordering' ) ) )
			->field( Field::make( 'city', 'text', __( 'Town or city', 'projectsfile-restaurant-ordering' ), array( 'column' => true ) ) )
			->field( Field::make( 'postcode', 'text', __( 'Postcode', 'projectsfile-restaurant-ordering' ) ) )
			->field(
				Field::make(
					'latitude',
					'decimal',
					__( 'Latitude', 'projectsfile-restaurant-ordering' ),
					array( 'help' => __( 'Needed for radius delivery zones and the nearest-branch finder.', 'projectsfile-restaurant-ordering' ), 'step' => '0.0000001' )
				)
			)
			->field( Field::make( 'longitude', 'decimal', __( 'Longitude', 'projectsfile-restaurant-ordering' ), array( 'step' => '0.0000001' ) ) )
			->field(
				Field::make(
					'prep_minutes',
					'number',
					__( 'Collection prep time', 'projectsfile-restaurant-ordering' ),
					array( 'suffix' => __( 'minutes', 'projectsfile-restaurant-ordering' ), 'default' => 20, 'min' => 0, 'max' => 480 )
				)
			)
			->field(
				Field::make(
					'delivery_prep_minutes',
					'number',
					__( 'Delivery prep time', 'projectsfile-restaurant-ordering' ),
					array( 'suffix' => __( 'minutes', 'projectsfile-restaurant-ordering' ), 'default' => 45, 'min' => 0, 'max' => 480 )
				)
			)
			->field( Field::make( 'min_order_amount', 'money', __( 'Minimum order', 'projectsfile-restaurant-ordering' ) ) )
			->field(
				Field::make(
					'is_paused',
					'toggle',
					__( 'Pause orders', 'projectsfile-restaurant-ordering' ),
					array( 'column' => true, 'help' => __( 'Stops this branch taking new orders immediately. Use it when the kitchen is drowning.', 'projectsfile-restaurant-ordering' ) )
				)
			)
			->field( Field::make( 'pause_reason', 'text', __( 'Pause message', 'projectsfile-restaurant-ordering' ), array( 'help' => __( 'Shown to customers while paused.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'sort_order', 'number', __( 'Order', 'projectsfile-restaurant-ordering' ), array( 'min' => 0 ) ) );
	}

	/**
	 * Opening hours.
	 *
	 * @return Resource
	 */
	private function hours(): Resource {
		return ( new Resource(
			'hours',
			'location_hours',
			array(
				'singular' => __( 'Opening time', 'projectsfile-restaurant-ordering' ),
				'plural'   => __( 'Opening hours', 'projectsfile-restaurant-ordering' ),
			),
			'projectsfile_manage_settings'
		) )
			->describe( __( 'One row per shift. A kitchen that closes for the afternoon gets two rows for that day. A close time after midnight is written as 25:00 or 26:00.', 'projectsfile-restaurant-ordering' ) )
			->order_by( 'weekday' )
			->field( Field::make( 'location_id', 'select_id', __( 'Branch', 'projectsfile-restaurant-ordering' ), array( 'source' => 'locations' ) ) )
			->field(
				Field::make(
					'weekday',
					'select',
					__( 'Day', 'projectsfile-restaurant-ordering' ),
					array( 'column' => true, 'required' => true, 'choices' => self::weekday_choices() )
				)
			)
			->field(
				Field::make(
					'service_type',
					'select',
					__( 'Service', 'projectsfile-restaurant-ordering' ),
					array( 'column' => true, 'default' => 'all', 'choices' => self::service_choices( true ) )
				)
			)
			->field( Field::make( 'open_minutes', 'time', __( 'Opens', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => 660 ) ) )
			->field( Field::make( 'close_minutes', 'time', __( 'Closes', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => 1320 ) ) )
			->field( Field::make( 'is_closed', 'toggle', __( 'Closed all day', 'projectsfile-restaurant-ordering' ), array( 'column' => true ) ) );
	}

	/**
	 * Time-slot rules.
	 *
	 * @return Resource
	 */
	private function slots(): Resource {
		return ( new Resource(
			'slots',
			'time_slots',
			array(
				'singular' => __( 'Time slot rule', 'projectsfile-restaurant-ordering' ),
				'plural'   => __( 'Time slots', 'projectsfile-restaurant-ordering' ),
			),
			'projectsfile_manage_settings'
		) )
			->describe( __( 'Rules that generate the times a customer can choose. Cap the orders per slot to stop the kitchen being handed twelve tickets for 7:15.', 'projectsfile-restaurant-ordering' ) )
			->order_by( 'start_minutes' )
			->field( Field::make( 'location_id', 'select_id', __( 'Branch', 'projectsfile-restaurant-ordering' ), array( 'source' => 'locations' ) ) )
			->field(
				Field::make(
					'service_type',
					'select',
					__( 'Service', 'projectsfile-restaurant-ordering' ),
					array( 'column' => true, 'required' => true, 'default' => 'delivery', 'choices' => self::service_choices() )
				)
			)
			->field( Field::make( 'label', 'text', __( 'Label', 'projectsfile-restaurant-ordering' ), array( 'help' => __( 'Optional. Overrides the generated time range, e.g. "Lunch sitting".', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'weekdays', 'weekdays', __( 'Days', 'projectsfile-restaurant-ordering' ), array( 'default' => array( '0', '1', '2', '3', '4', '5', '6' ) ) ) )
			->field( Field::make( 'start_minutes', 'time', __( 'From', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => 660 ) ) )
			->field( Field::make( 'end_minutes', 'time', __( 'Until', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => 1320 ) ) )
			->field(
				Field::make(
					'interval_minutes',
					'number',
					__( 'Slot length', 'projectsfile-restaurant-ordering' ),
					array( 'column' => true, 'suffix' => __( 'minutes', 'projectsfile-restaurant-ordering' ), 'default' => 15, 'min' => 5, 'max' => 240 )
				)
			)
			->field(
				Field::make(
					'lead_minutes',
					'number',
					__( 'Lead time', 'projectsfile-restaurant-ordering' ),
					array( 'suffix' => __( 'minutes', 'projectsfile-restaurant-ordering' ), 'default' => 30, 'min' => 0, 'help' => __( 'How far ahead the first bookable slot sits.', 'projectsfile-restaurant-ordering' ) )
				)
			)
			->field(
				Field::make(
					'cutoff_minutes',
					'number',
					__( 'Cut-off', 'projectsfile-restaurant-ordering' ),
					array( 'suffix' => __( 'minutes', 'projectsfile-restaurant-ordering' ), 'min' => 0, 'help' => __( 'Closes a slot this long before it starts.', 'projectsfile-restaurant-ordering' ) )
				)
			)
			->field(
				Field::make(
					'max_orders',
					'number',
					__( 'Max orders per slot', 'projectsfile-restaurant-ordering' ),
					array( 'column' => true, 'min' => 0, 'help' => __( 'Zero means unlimited.', 'projectsfile-restaurant-ordering' ) )
				)
			)
			->field( Field::make( 'max_days_ahead', 'number', __( 'Bookable days ahead', 'projectsfile-restaurant-ordering' ), array( 'default' => 14, 'min' => 0, 'max' => 365 ) ) )
			->field( Field::make( 'enabled', 'toggle', __( 'Enabled', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => true ) ) );
	}

	/**
	 * Delivery zones.
	 *
	 * @return Resource
	 */
	private function zones(): Resource {
		return ( new Resource(
			'zones',
			'delivery_zones',
			array(
				'singular' => __( 'Delivery zone', 'projectsfile-restaurant-ordering' ),
				'plural'   => __( 'Delivery zones', 'projectsfile-restaurant-ordering' ),
			),
			'projectsfile_manage_settings'
		) )
			->describe( __( 'Zones are matched in priority order, lowest first, so put your tightest zone at the top.', 'projectsfile-restaurant-ordering' ) )
			->order_by( 'priority' )
			->field( Field::make( 'name', 'text', __( 'Name', 'projectsfile-restaurant-ordering' ), array( 'required' => true, 'column' => true ) ) )
			->field( Field::make( 'location_id', 'select_id', __( 'Branch', 'projectsfile-restaurant-ordering' ), array( 'source' => 'locations' ) ) )
			->field(
				Field::make(
					'type',
					'select',
					__( 'Match by', 'projectsfile-restaurant-ordering' ),
					array(
						'column'  => true,
						'default' => 'postcode',
						'choices' => array(
							'postcode' => __( 'Postcode', 'projectsfile-restaurant-ordering' ),
							'radius'   => __( 'Distance from the branch', 'projectsfile-restaurant-ordering' ),
						),
					)
				)
			)
			->field(
				Field::make(
					'definition',
					'textarea',
					__( 'Definition', 'projectsfile-restaurant-ordering' ),
					array(
						'help' => __( 'Postcodes: a JSON list such as {"postcodes":["SW1","SW2"]}. A prefix matches everything inside it. Radius: {"radius_km":5}.', 'projectsfile-restaurant-ordering' ),
						'mono' => true,
					)
				)
			)
			->field( Field::make( 'fee_amount', 'money', __( 'Delivery fee', 'projectsfile-restaurant-ordering' ), array( 'column' => true ) ) )
			->field( Field::make( 'min_order_amount', 'money', __( 'Minimum order', 'projectsfile-restaurant-ordering' ) ) )
			->field( Field::make( 'free_over_amount', 'money', __( 'Free delivery over', 'projectsfile-restaurant-ordering' ), array( 'help' => __( 'Zero disables free delivery.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field(
				Field::make(
					'eta_minutes',
					'number',
					__( 'Estimated delivery', 'projectsfile-restaurant-ordering' ),
					array( 'suffix' => __( 'minutes', 'projectsfile-restaurant-ordering' ), 'default' => 45, 'min' => 0 )
				)
			)
			->field( Field::make( 'priority', 'number', __( 'Priority', 'projectsfile-restaurant-ordering' ), array( 'default' => 10, 'min' => 0 ) ) )
			->field( Field::make( 'enabled', 'toggle', __( 'Enabled', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => true ) ) );
	}

	/**
	 * Dining tables.
	 *
	 * @return Resource
	 */
	private function tables(): Resource {
		return ( new Resource(
			'tables',
			'tables',
			array(
				'singular' => __( 'Table', 'projectsfile-restaurant-ordering' ),
				'plural'   => __( 'Tables', 'projectsfile-restaurant-ordering' ),
			),
			'projectsfile_manage_tables'
		) )
			->describe( __( 'Each table gets a QR code that opens the menu with that table already selected.', 'projectsfile-restaurant-ordering' ) )
			->order_by( 'sort_order' )
			->token( 'qr_token', 16 )
			->field( Field::make( 'name', 'text', __( 'Name', 'projectsfile-restaurant-ordering' ), array( 'required' => true, 'column' => true ) ) )
			->field( Field::make( 'code', 'text', __( 'Short code', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'help' => __( 'Printed on the ticket, e.g. T12.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'location_id', 'select_id', __( 'Branch', 'projectsfile-restaurant-ordering' ), array( 'source' => 'locations' ) ) )
			->field( Field::make( 'area', 'text', __( 'Area', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'help' => __( 'Groups tables on the floor plan, e.g. Terrace.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'seats', 'number', __( 'Seats', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => 2, 'min' => 1, 'max' => 40 ) ) )
			->field( Field::make( 'min_seats', 'number', __( 'Minimum party', 'projectsfile-restaurant-ordering' ), array( 'default' => 1, 'min' => 1 ) ) )
			->field(
				Field::make(
					'shape',
					'select',
					__( 'Shape', 'projectsfile-restaurant-ordering' ),
					array(
						'default' => 'square',
						'choices' => array(
							'square' => __( 'Square', 'projectsfile-restaurant-ordering' ),
							'round'  => __( 'Round', 'projectsfile-restaurant-ordering' ),
							'long'   => __( 'Long', 'projectsfile-restaurant-ordering' ),
						),
					)
				)
			)
			->field(
				Field::make(
					'status',
					'select',
					__( 'Status', 'projectsfile-restaurant-ordering' ),
					array(
						'column'  => true,
						'default' => 'available',
						'choices' => array(
							'available' => __( 'Available', 'projectsfile-restaurant-ordering' ),
							'seated'    => __( 'Seated', 'projectsfile-restaurant-ordering' ),
							'reserved'  => __( 'Reserved', 'projectsfile-restaurant-ordering' ),
							'dirty'     => __( 'Needs clearing', 'projectsfile-restaurant-ordering' ),
						),
					)
				)
			)
			->field( Field::make( 'is_bookable', 'toggle', __( 'Bookable', 'projectsfile-restaurant-ordering' ), array( 'default' => true ) ) )
			->field( Field::make( 'is_orderable', 'toggle', __( 'QR ordering', 'projectsfile-restaurant-ordering' ), array( 'default' => true ) ) )
			->field( Field::make( 'sort_order', 'number', __( 'Order', 'projectsfile-restaurant-ordering' ), array( 'min' => 0 ) ) );
	}

	/**
	 * Reservation shifts.
	 *
	 * @return Resource
	 */
	private function shifts(): Resource {
		return ( new Resource(
			'shifts',
			'reservation_shifts',
			array(
				'singular' => __( 'Shift', 'projectsfile-restaurant-ordering' ),
				'plural'   => __( 'Reservation shifts', 'projectsfile-restaurant-ordering' ),
			),
			'projectsfile_manage_reservations'
		) )
			->describe( __( 'Capacity is counted in covers, not bookings: a party of eight and a party of two fill a room four couples would not.', 'projectsfile-restaurant-ordering' ) )
			->order_by( 'start_minutes' )
			->field( Field::make( 'name', 'text', __( 'Name', 'projectsfile-restaurant-ordering' ), array( 'required' => true, 'column' => true, 'help' => __( 'For example Lunch or Dinner.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'location_id', 'select_id', __( 'Branch', 'projectsfile-restaurant-ordering' ), array( 'source' => 'locations' ) ) )
			->field( Field::make( 'weekdays', 'weekdays', __( 'Days', 'projectsfile-restaurant-ordering' ), array( 'default' => array( '0', '1', '2', '3', '4', '5', '6' ) ) ) )
			->field( Field::make( 'start_minutes', 'time', __( 'From', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => 1080 ) ) )
			->field( Field::make( 'end_minutes', 'time', __( 'Until', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => 1290 ) ) )
			->field( Field::make( 'slot_interval', 'number', __( 'Booking every', 'projectsfile-restaurant-ordering' ), array( 'suffix' => __( 'minutes', 'projectsfile-restaurant-ordering' ), 'default' => 15, 'min' => 5 ) ) )
			->field(
				Field::make(
					'turn_minutes',
					'number',
					__( 'Table turn', 'projectsfile-restaurant-ordering' ),
					array( 'column' => true, 'suffix' => __( 'minutes', 'projectsfile-restaurant-ordering' ), 'default' => 90, 'min' => 15, 'help' => __( 'How long a table is held for one booking.', 'projectsfile-restaurant-ordering' ) )
				)
			)
			->field( Field::make( 'buffer_minutes', 'number', __( 'Buffer between bookings', 'projectsfile-restaurant-ordering' ), array( 'suffix' => __( 'minutes', 'projectsfile-restaurant-ordering' ), 'default' => 15, 'min' => 0 ) ) )
			->field(
				Field::make(
					'max_covers',
					'number',
					__( 'Max covers', 'projectsfile-restaurant-ordering' ),
					array( 'column' => true, 'min' => 0, 'help' => __( 'Total seats bookable across the shift. Zero means unlimited.', 'projectsfile-restaurant-ordering' ) )
				)
			)
			->field( Field::make( 'min_party', 'number', __( 'Smallest party', 'projectsfile-restaurant-ordering' ), array( 'default' => 1, 'min' => 1 ) ) )
			->field( Field::make( 'max_party', 'number', __( 'Largest party', 'projectsfile-restaurant-ordering' ), array( 'default' => 12, 'min' => 1 ) ) )
			->field( Field::make( 'lead_minutes', 'number', __( 'Lead time', 'projectsfile-restaurant-ordering' ), array( 'suffix' => __( 'minutes', 'projectsfile-restaurant-ordering' ), 'default' => 60, 'min' => 0 ) ) )
			->field( Field::make( 'max_days_ahead', 'number', __( 'Bookable days ahead', 'projectsfile-restaurant-ordering' ), array( 'default' => 60, 'min' => 1 ) ) )
			->field( Field::make( 'deposit_amount', 'money', __( 'Deposit', 'projectsfile-restaurant-ordering' ) ) )
			->field( Field::make( 'deposit_party_threshold', 'number', __( 'Deposit from party size', 'projectsfile-restaurant-ordering' ), array( 'min' => 0, 'help' => __( 'Only take a deposit for parties this size or larger. Zero means never.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'auto_confirm', 'toggle', __( 'Confirm automatically', 'projectsfile-restaurant-ordering' ), array( 'default' => true ) ) )
			->field( Field::make( 'enabled', 'toggle', __( 'Enabled', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => true ) ) );
	}

	/**
	 * Drivers.
	 *
	 * @return Resource
	 */
	private function drivers(): Resource {
		return ( new Resource(
			'drivers',
			'drivers',
			array(
				'singular' => __( 'Driver', 'projectsfile-restaurant-ordering' ),
				'plural'   => __( 'Drivers', 'projectsfile-restaurant-ordering' ),
			),
			'projectsfile_manage_drivers'
		) )
			->describe( __( 'Link a driver to a WordPress user to give them a run sheet on their phone. They only ever see their own deliveries.', 'projectsfile-restaurant-ordering' ) )
			->order_by( 'name' )
			->field( Field::make( 'name', 'text', __( 'Name', 'projectsfile-restaurant-ordering' ), array( 'required' => true, 'column' => true ) ) )
			->field( Field::make( 'phone', 'text', __( 'Phone', 'projectsfile-restaurant-ordering' ), array( 'column' => true ) ) )
			->field( Field::make( 'email', 'email', __( 'Email', 'projectsfile-restaurant-ordering' ) ) )
			->field( Field::make( 'user_id', 'select_id', __( 'WordPress user', 'projectsfile-restaurant-ordering' ), array( 'source' => 'drivers_users', 'help' => __( 'Needed for the driver run sheet.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'location_id', 'select_id', __( 'Branch', 'projectsfile-restaurant-ordering' ), array( 'source' => 'locations' ) ) )
			->field(
				Field::make(
					'vehicle_type',
					'select',
					__( 'Vehicle', 'projectsfile-restaurant-ordering' ),
					array(
						'column'  => true,
						'default' => 'car',
						'choices' => array(
							'bicycle'    => __( 'Bicycle', 'projectsfile-restaurant-ordering' ),
							'motorcycle' => __( 'Motorcycle', 'projectsfile-restaurant-ordering' ),
							'car'        => __( 'Car', 'projectsfile-restaurant-ordering' ),
							'van'        => __( 'Van', 'projectsfile-restaurant-ordering' ),
							'foot'       => __( 'On foot', 'projectsfile-restaurant-ordering' ),
						),
					)
				)
			)
			->field( Field::make( 'vehicle_plate', 'text', __( 'Registration', 'projectsfile-restaurant-ordering' ) ) )
			->field(
				Field::make(
					'status',
					'select',
					__( 'Status', 'projectsfile-restaurant-ordering' ),
					array(
						'column'  => true,
						'default' => 'offline',
						'choices' => array(
							'offline'      => __( 'Off shift', 'projectsfile-restaurant-ordering' ),
							'available'    => __( 'Available', 'projectsfile-restaurant-ordering' ),
							'on_delivery'  => __( 'On a delivery', 'projectsfile-restaurant-ordering' ),
						),
					)
				)
			)
			->field( Field::make( 'max_concurrent', 'number', __( 'Max runs at once', 'projectsfile-restaurant-ordering' ), array( 'default' => 3, 'min' => 1, 'max' => 20 ) ) )
			->field( Field::make( 'enabled', 'toggle', __( 'Enabled', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => true ) ) );
	}

	/**
	 * Printers.
	 *
	 * @return Resource
	 */
	private function printers(): Resource {
		return ( new Resource(
			'printers',
			'printers',
			array(
				'singular' => __( 'Printer', 'projectsfile-restaurant-ordering' ),
				'plural'   => __( 'Printers', 'projectsfile-restaurant-ordering' ),
			),
			'projectsfile_manage_settings'
		) )
			->describe( __( 'Print jobs are queued and retried, so a printer that is asleep or out of paper never loses a ticket.', 'projectsfile-restaurant-ordering' ) )
			->order_by( 'name' )
			->field( Field::make( 'name', 'text', __( 'Name', 'projectsfile-restaurant-ordering' ), array( 'required' => true, 'column' => true ) ) )
			->field( Field::make( 'location_id', 'select_id', __( 'Branch', 'projectsfile-restaurant-ordering' ), array( 'source' => 'locations' ) ) )
			->field(
				Field::make(
					'driver',
					'select',
					__( 'Connection', 'projectsfile-restaurant-ordering' ),
					array(
						'column'  => true,
						'default' => 'printnode',
						'choices' => array(
							'printnode' => __( 'PrintNode (USB or Bluetooth)', 'projectsfile-restaurant-ordering' ),
							'escpos'    => __( 'Network printer (ESC/POS)', 'projectsfile-restaurant-ordering' ),
							'browser'   => __( 'Browser print dialogue', 'projectsfile-restaurant-ordering' ),
						),
					)
				)
			)
			->field(
				Field::make(
					'connection',
					'textarea',
					__( 'Connection details', 'projectsfile-restaurant-ordering' ),
					array(
						'mono' => true,
						'help' => __( 'PrintNode: {"api_key":"...","printer_id":"12345"}. Network: {"host":"192.168.1.50","port":9100}.', 'projectsfile-restaurant-ordering' ),
					)
				)
			)
			->field( Field::make( 'stations', 'text', __( 'Stations', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'help' => __( 'Comma separated, e.g. grill,fryer. Leave blank to print the whole ticket.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field(
				Field::make(
					'template',
					'select',
					__( 'Prints', 'projectsfile-restaurant-ordering' ),
					array(
						'default' => 'ticket',
						'choices' => array(
							'ticket'  => __( 'Kitchen ticket', 'projectsfile-restaurant-ordering' ),
							'receipt' => __( 'Customer receipt', 'projectsfile-restaurant-ordering' ),
							'both'    => __( 'Both', 'projectsfile-restaurant-ordering' ),
						),
					)
				)
			)
			->field(
				Field::make(
					'paper_width',
					'select',
					__( 'Paper', 'projectsfile-restaurant-ordering' ),
					array(
						'default' => '80',
						'choices' => array(
							'80' => __( '80mm', 'projectsfile-restaurant-ordering' ),
							'58' => __( '58mm', 'projectsfile-restaurant-ordering' ),
						),
					)
				)
			)
			->field( Field::make( 'copies', 'number', __( 'Copies', 'projectsfile-restaurant-ordering' ), array( 'default' => 1, 'min' => 1, 'max' => 5 ) ) )
			->field( Field::make( 'enabled', 'toggle', __( 'Enabled', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => true ) ) );
	}

	/**
	 * Promotions.
	 *
	 * @return Resource
	 */
	private function promotions(): Resource {
		return ( new Resource(
			'promotions',
			'promotions',
			array(
				'singular' => __( 'Offer', 'projectsfile-restaurant-ordering' ),
				'plural'   => __( 'Offers & coupons', 'projectsfile-restaurant-ordering' ),
			),
			'projectsfile_manage_promotions'
		) )
			->describe( __( 'An automatic offer applies itself when the basket qualifies. A coupon needs the customer to type the code.', 'projectsfile-restaurant-ordering' ) )
			->nullable( 'code' )
			->exclude( 'type', array( 'combo', 'bogo', 'bundle', 'dish_percent' ) )
			->order_by( 'priority' )
			->field( Field::make( 'name', 'text', __( 'Name', 'projectsfile-restaurant-ordering' ), array( 'required' => true, 'column' => true ) ) )
			->field( Field::make( 'code', 'text', __( 'Code', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'help' => __( 'What the customer types. Leave blank for an automatic offer.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field(
				Field::make(
					'type',
					'select',
					__( 'Discount type', 'projectsfile-restaurant-ordering' ),
					array(
						'column'  => true,
						'default' => 'percent',
						'choices' => array(
							'percent'       => __( 'Percentage off', 'projectsfile-restaurant-ordering' ),
							'fixed'         => __( 'Fixed amount off', 'projectsfile-restaurant-ordering' ),
							'free_delivery' => __( 'Free delivery', 'projectsfile-restaurant-ordering' ),
						),
					)
				)
			)
			->field( Field::make( 'value', 'number', __( 'Value', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'min' => 0, 'help' => __( 'A percentage for percentage offers, or minor units (pence, cents) for fixed amounts. Buy-one-get-one, bundles and dish discounts are under Restaurant → Deals.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'is_automatic', 'toggle', __( 'Apply automatically', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'help' => __( 'Gives the offer to every order that meets its conditions, with no code. Ignored when the offer has a code: a code always has to be typed.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'min_order_amount', 'money', __( 'Minimum order', 'projectsfile-restaurant-ordering' ) ) )
			->field( Field::make( 'max_discount_amount', 'money', __( 'Maximum discount', 'projectsfile-restaurant-ordering' ), array( 'help' => __( 'Caps a percentage offer. Zero means no cap.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'usage_limit', 'number', __( 'Total uses', 'projectsfile-restaurant-ordering' ), array( 'min' => 0, 'help' => __( 'Zero means unlimited.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'per_customer_limit', 'number', __( 'Uses per customer', 'projectsfile-restaurant-ordering' ), array( 'min' => 0 ) ) )
			->field( Field::make( 'first_order_only', 'toggle', __( 'First order only', 'projectsfile-restaurant-ordering' ) ) )
			->field( Field::make( 'service_types', 'multiselect', __( 'Valid for', 'projectsfile-restaurant-ordering' ), array( 'choices' => self::service_choices() ) ) )
			->field( Field::make( 'active_weekdays', 'weekdays', __( 'Valid on', 'projectsfile-restaurant-ordering' ), array( 'help' => __( 'Leave all unticked for every day.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'stackable', 'toggle', __( 'Combines with other offers', 'projectsfile-restaurant-ordering' ) ) )
			->field( Field::make( 'priority', 'number', __( 'Priority', 'projectsfile-restaurant-ordering' ), array( 'default' => 10, 'min' => 0 ) ) )
			->field( Field::make( 'enabled', 'toggle', __( 'Enabled', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => true ) ) );
	}

	/**
	 * Modifier groups.
	 *
	 * @return Resource
	 */
	private function modifier_groups(): Resource {
		return ( new Resource(
			'modifier-groups',
			'modifier_groups',
			array(
				'singular' => __( 'Option group', 'projectsfile-restaurant-ordering' ),
				'plural'   => __( 'Option groups', 'projectsfile-restaurant-ordering' ),
			),
			'projectsfile_manage_menu'
		) )
			->describe( __( 'Reusable choices attached to menu items, such as size, base or extras.', 'projectsfile-restaurant-ordering' ) )
			->order_by( 'sort_order' )
			->field( Field::make( 'name', 'text', __( 'Name', 'projectsfile-restaurant-ordering' ), array( 'required' => true, 'column' => true, 'help' => __( 'What the customer sees, e.g. Choose your size.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'internal_name', 'text', __( 'Internal name', 'projectsfile-restaurant-ordering' ), array( 'help' => __( 'Only shown to you, for telling similar groups apart.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'description', 'textarea', __( 'Description', 'projectsfile-restaurant-ordering' ) ) )
			->field(
				Field::make(
					'type',
					'select',
					__( 'Selection', 'projectsfile-restaurant-ordering' ),
					array(
						'column'  => true,
						'default' => 'single',
						'choices' => array(
							'single'   => __( 'Choose one', 'projectsfile-restaurant-ordering' ),
							'multiple' => __( 'Choose several', 'projectsfile-restaurant-ordering' ),
						),
					)
				)
			)
			->field( Field::make( 'is_required', 'toggle', __( 'Required', 'projectsfile-restaurant-ordering' ), array( 'column' => true ) ) )
			->field( Field::make( 'min_selections', 'number', __( 'Minimum choices', 'projectsfile-restaurant-ordering' ), array( 'min' => 0, 'max' => 50 ) ) )
			->field( Field::make( 'max_selections', 'number', __( 'Maximum choices', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'min' => 0, 'max' => 50, 'help' => __( 'Zero means no limit.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field(
				Field::make(
					'free_selections',
					'number',
					__( 'Free choices', 'projectsfile-restaurant-ordering' ),
					array( 'min' => 0, 'help' => __( 'The cheapest this many options are not charged, for offers like "first two toppings free".', 'projectsfile-restaurant-ordering' ) )
				)
			)
			->field( Field::make( 'sort_order', 'number', __( 'Order', 'projectsfile-restaurant-ordering' ), array( 'min' => 0 ) ) )
			->field( Field::make( 'enabled', 'toggle', __( 'Enabled', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => true ) ) );
	}

	/**
	 * Individual options within a group.
	 *
	 * @return Resource
	 */
	private function modifiers(): Resource {
		return ( new Resource(
			'modifiers',
			'modifiers',
			array(
				'singular' => __( 'Option', 'projectsfile-restaurant-ordering' ),
				'plural'   => __( 'Options', 'projectsfile-restaurant-ordering' ),
			),
			'projectsfile_manage_menu'
		) )
			->describe( __( 'The individual choices inside an option group.', 'projectsfile-restaurant-ordering' ) )
			->order_by( 'sort_order' )
			->field( Field::make( 'group_id', 'select_id', __( 'Group', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'required' => true, 'source' => 'modifier-groups' ) ) )
			->field( Field::make( 'name', 'text', __( 'Name', 'projectsfile-restaurant-ordering' ), array( 'required' => true, 'column' => true ) ) )
			->field( Field::make( 'description', 'text', __( 'Description', 'projectsfile-restaurant-ordering' ) ) )
			->field( Field::make( 'price_delta', 'money', __( 'Extra cost', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'help' => __( 'Added to the item price. Leave at zero for a free choice.', 'projectsfile-restaurant-ordering' ) ) ) )
			->field( Field::make( 'sku', 'text', __( 'SKU', 'projectsfile-restaurant-ordering' ) ) )
			->field( Field::make( 'max_quantity', 'number', __( 'Max quantity', 'projectsfile-restaurant-ordering' ), array( 'default' => 1, 'min' => 1, 'max' => 20 ) ) )
			->field( Field::make( 'calories', 'number', __( 'Calories', 'projectsfile-restaurant-ordering' ), array( 'min' => 0 ) ) )
			->field( Field::make( 'is_default', 'toggle', __( 'Selected by default', 'projectsfile-restaurant-ordering' ) ) )
			->field( Field::make( 'is_available', 'toggle', __( 'Available', 'projectsfile-restaurant-ordering' ), array( 'column' => true, 'default' => true ) ) )
			->field( Field::make( 'sort_order', 'number', __( 'Order', 'projectsfile-restaurant-ordering' ), array( 'min' => 0 ) ) );
	}

	/**
	 * Weekday choices, keyed by the integer the schema stores.
	 *
	 * @return array<string, string>
	 */
	private static function weekday_choices(): array {
		$labels = Dates::week_day_labels();
		$keys   = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );

		$choices = array();

		foreach ( $keys as $index => $key ) {
			$choices[ (string) $index ] = $labels[ $key ];
		}

		return $choices;
	}

	/**
	 * Service type choices.
	 *
	 * @param bool $with_all Whether to include an "all services" option.
	 * @return array<string, string>
	 */
	private static function service_choices( bool $with_all = false ): array {
		$choices = array(
			'delivery' => __( 'Delivery', 'projectsfile-restaurant-ordering' ),
			'pickup'   => __( 'Collection', 'projectsfile-restaurant-ordering' ),
			'dine_in'  => __( 'Dine in', 'projectsfile-restaurant-ordering' ),
		);

		if ( $with_all ) {
			return array_merge( array( 'all' => __( 'All services', 'projectsfile-restaurant-ordering' ) ), $choices );
		}

		return $choices;
	}
}
