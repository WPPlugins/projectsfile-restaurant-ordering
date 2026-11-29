<?php
/**
 * Database schema.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Database;

defined( 'ABSPATH' ) || exit;

/**
 * The canonical table definitions.
 *
 * ProjectsFile Restaurant Ordering keeps its operational data in dedicated tables rather than in
 * post meta. A busy restaurant writes an order row, a dozen item rows and a
 * status transition every few seconds during service; the kitchen display
 * then polls for open tickets several times a minute. Meta-table joins
 * collapse under that, and reporting across a year of orders becomes
 * impossible. Purpose-built tables keep both fast.
 *
 * Every definition is written for `dbDelta()`, which is strict about
 * formatting: one column per line, two spaces after `PRIMARY KEY`, `KEY`
 * rather than `INDEX`, and lowercase types.
 */
final class Schema {

	/**
	 * Schema version. Bump when any definition below changes.
	 */
	public const VERSION = '1.0.1';

	/**
	 * Table name suffixes, without the WordPress prefix.
	 *
	 * @var array<int, string>
	 */
	private const TABLES = array(
		'orders',
		'order_items',
		'order_notes',
		'order_status_log',
		'payments',
		'customers',
		'addresses',
		'locations',
		'location_hours',
		'holidays',
		'time_slots',
		'delivery_zones',
		'tables',
		'reservations',
		'reservation_shifts',
		'drivers',
		'deliveries',
		'modifier_groups',
		'modifiers',
		'item_modifier_groups',
		'item_availability',
		'promotions',
		'promotion_usage',
		'loyalty_transactions',
		'notifications',
		'printers',
		'carts',
		'analytics_daily',
		'webhooks',
		'audit_log',
	);

	/**
	 * Fully-qualified name for one of our tables.
	 *
	 * @param string $name Suffix, e.g. `orders`.
	 * @return string
	 */
	public static function table( string $name ): string {
		global $wpdb;

		return $wpdb->prefix . 'projectsfile_' . $name;
	}

	/**
	 * All fully-qualified table names.
	 *
	 * @return array<int, string>
	 */
	public static function all_tables(): array {
		return array_map( array( self::class, 'table' ), self::TABLES );
	}

	/**
	 * Every `CREATE TABLE` statement, in dependency order.
	 *
	 * @return array<int, string>
	 */
	public static function definitions(): array {
		global $wpdb;

		$collate = $wpdb->has_cap( 'collation' ) ? $wpdb->get_charset_collate() : '';

		return array(
			self::orders( $collate ),
			self::order_items( $collate ),
			self::order_notes( $collate ),
			self::order_status_log( $collate ),
			self::payments( $collate ),
			self::customers( $collate ),
			self::addresses( $collate ),
			self::locations( $collate ),
			self::location_hours( $collate ),
			self::holidays( $collate ),
			self::time_slots( $collate ),
			self::delivery_zones( $collate ),
			self::tables( $collate ),
			self::reservations( $collate ),
			self::reservation_shifts( $collate ),
			self::drivers( $collate ),
			self::deliveries( $collate ),
			self::modifier_groups( $collate ),
			self::modifiers( $collate ),
			self::item_modifier_groups( $collate ),
			self::item_availability( $collate ),
			self::promotions( $collate ),
			self::promotion_usage( $collate ),
			self::loyalty_transactions( $collate ),
			self::notifications( $collate ),
			self::printers( $collate ),
			self::carts( $collate ),
			self::analytics_daily( $collate ),
			self::webhooks( $collate ),
			self::audit_log( $collate ),
		);
	}

	/**
	 * Orders.
	 *
	 * Monetary columns are `bigint` minor units, never `decimal`: integers
	 * cannot drift, and they survive a currency change without a migration.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function orders( string $collate ): string {
		$table = self::table( 'orders' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_number varchar(32) NOT NULL DEFAULT '',
			status varchar(32) NOT NULL DEFAULT 'pending',
			service_type varchar(20) NOT NULL DEFAULT 'delivery',
			source varchar(20) NOT NULL DEFAULT 'web',
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			table_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			driver_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_name varchar(191) NOT NULL DEFAULT '',
			customer_email varchar(191) NOT NULL DEFAULT '',
			customer_phone varchar(40) NOT NULL DEFAULT '',
			currency char(3) NOT NULL DEFAULT 'USD',
			subtotal bigint(20) NOT NULL DEFAULT 0,
			discount_total bigint(20) NOT NULL DEFAULT 0,
			delivery_total bigint(20) NOT NULL DEFAULT 0,
			service_fee_total bigint(20) NOT NULL DEFAULT 0,
			tip_total bigint(20) NOT NULL DEFAULT 0,
			tax_total bigint(20) NOT NULL DEFAULT 0,
			total bigint(20) NOT NULL DEFAULT 0,
			paid_total bigint(20) NOT NULL DEFAULT 0,
			refunded_total bigint(20) NOT NULL DEFAULT 0,
			payment_method varchar(50) NOT NULL DEFAULT '',
			payment_status varchar(20) NOT NULL DEFAULT 'unpaid',
			transaction_id varchar(191) NOT NULL DEFAULT '',
			coupon_codes text NULL,
			scheduled_for datetime NULL DEFAULT NULL,
			scheduled_until datetime NULL DEFAULT NULL,
			is_asap tinyint(1) NOT NULL DEFAULT 1,
			prep_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
			service_day date NULL DEFAULT NULL,
			placed_at datetime NULL DEFAULT NULL,
			accepted_at datetime NULL DEFAULT NULL,
			ready_at datetime NULL DEFAULT NULL,
			completed_at datetime NULL DEFAULT NULL,
			cancelled_at datetime NULL DEFAULT NULL,
			customer_note text NULL,
			address_json longtext NULL,
			tracking_token varchar(64) NOT NULL DEFAULT '',
			meta longtext NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY order_number (order_number),
			UNIQUE KEY tracking_token (tracking_token),
			KEY status_scheduled (status,scheduled_for),
			KEY location_status (location_id,status),
			KEY customer_id (customer_id),
			KEY user_id (user_id),
			KEY driver_id (driver_id),
			KEY table_id (table_id),
			KEY service_day (service_day),
			KEY service_type (service_type),
			KEY placed_at (placed_at),
			KEY payment_status (payment_status),
			KEY customer_email (customer_email)
		) {$collate};";
	}

	/**
	 * Order line items.
	 *
	 * `status` here is per-line on purpose: a kitchen with a grill station
	 * and a fryer marks its own items ready independently, and the ticket is
	 * only done when every line is.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function order_items( string $collate ): string {
		$table = self::table( 'order_items' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			item_id bigint(20) unsigned NOT NULL DEFAULT 0,
			parent_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
			name varchar(191) NOT NULL DEFAULT '',
			sku varchar(100) NOT NULL DEFAULT '',
			quantity decimal(10,3) NOT NULL DEFAULT 1.000,
			unit_price bigint(20) NOT NULL DEFAULT 0,
			modifiers_total bigint(20) NOT NULL DEFAULT 0,
			line_subtotal bigint(20) NOT NULL DEFAULT 0,
			line_discount bigint(20) NOT NULL DEFAULT 0,
			line_tax bigint(20) NOT NULL DEFAULT 0,
			line_total bigint(20) NOT NULL DEFAULT 0,
			tax_rate decimal(7,4) NOT NULL DEFAULT 0.0000,
			modifiers longtext NULL,
			notes text NULL,
			course varchar(32) NOT NULL DEFAULT '',
			station varchar(50) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'pending',
			started_at datetime NULL DEFAULT NULL,
			ready_at datetime NULL DEFAULT NULL,
			signature char(32) NOT NULL DEFAULT '',
			sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
			meta longtext NULL,
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY item_id (item_id),
			KEY status (status),
			KEY station (station),
			KEY parent_item_id (parent_item_id)
		) {$collate};";
	}

	/**
	 * Order notes: system trail, customer messages and staff comments.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function order_notes( string $collate ): string {
		$table = self::table( 'order_notes' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			author_id bigint(20) unsigned NOT NULL DEFAULT 0,
			author_name varchar(191) NOT NULL DEFAULT '',
			type varchar(20) NOT NULL DEFAULT 'internal',
			is_customer_visible tinyint(1) NOT NULL DEFAULT 0,
			content text NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY type (type)
		) {$collate};";
	}

	/**
	 * Status transition log.
	 *
	 * Chargebacks and staff disputes both come down to "who marked this
	 * delivered, and when". This table is the answer.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function order_status_log( string $collate ): string {
		$table = self::table( 'order_status_log' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			from_status varchar(32) NOT NULL DEFAULT '',
			to_status varchar(32) NOT NULL DEFAULT '',
			changed_by bigint(20) unsigned NOT NULL DEFAULT 0,
			changed_by_name varchar(191) NOT NULL DEFAULT '',
			context varchar(32) NOT NULL DEFAULT '',
			duration_seconds int(11) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY to_status (to_status),
			KEY created_at (created_at)
		) {$collate};";
	}

	/**
	 * Payment attempts and captures.
	 *
	 * A row per attempt, so a split bill across three cards and a partial
	 * refund all reconcile against one order.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function payments( string $collate ): string {
		$table = self::table( 'payments' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			gateway varchar(50) NOT NULL DEFAULT '',
			type varchar(20) NOT NULL DEFAULT 'payment',
			amount bigint(20) NOT NULL DEFAULT 0,
			currency char(3) NOT NULL DEFAULT 'USD',
			status varchar(20) NOT NULL DEFAULT 'pending',
			transaction_id varchar(191) NOT NULL DEFAULT '',
			idempotency_key varchar(64) NOT NULL DEFAULT '',
			payer_reference varchar(191) NOT NULL DEFAULT '',
			error_code varchar(64) NOT NULL DEFAULT '',
			error_message text NULL,
			response longtext NULL,
			processed_at datetime NULL DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY gateway_status (gateway,status),
			KEY transaction_id (transaction_id),
			UNIQUE KEY idempotency_key (idempotency_key)
		) {$collate};";
	}

	/**
	 * Customers, including guests who never registered.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function customers( string $collate ): string {
		$table = self::table( 'customers' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			email varchar(191) NOT NULL DEFAULT '',
			phone varchar(40) NOT NULL DEFAULT '',
			first_name varchar(100) NOT NULL DEFAULT '',
			last_name varchar(100) NOT NULL DEFAULT '',
			total_orders int(11) unsigned NOT NULL DEFAULT 0,
			total_spent bigint(20) NOT NULL DEFAULT 0,
			loyalty_points int(11) NOT NULL DEFAULT 0,
			loyalty_tier varchar(50) NOT NULL DEFAULT '',
			marketing_opt_in tinyint(1) NOT NULL DEFAULT 0,
			is_blocked tinyint(1) NOT NULL DEFAULT 0,
			preferred_location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			allergen_notes text NULL,
			first_order_at datetime NULL DEFAULT NULL,
			last_order_at datetime NULL DEFAULT NULL,
			meta longtext NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY email (email),
			KEY phone (phone),
			KEY last_order_at (last_order_at)
		) {$collate};";
	}

	/**
	 * Saved delivery addresses.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function addresses( string $collate ): string {
		$table = self::table( 'addresses' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			label varchar(50) NOT NULL DEFAULT '',
			first_name varchar(100) NOT NULL DEFAULT '',
			last_name varchar(100) NOT NULL DEFAULT '',
			company varchar(191) NOT NULL DEFAULT '',
			line1 varchar(191) NOT NULL DEFAULT '',
			line2 varchar(191) NOT NULL DEFAULT '',
			city varchar(100) NOT NULL DEFAULT '',
			state varchar(100) NOT NULL DEFAULT '',
			postcode varchar(20) NOT NULL DEFAULT '',
			postcode_normalized varchar(20) NOT NULL DEFAULT '',
			country char(2) NOT NULL DEFAULT '',
			latitude decimal(10,7) NULL DEFAULT NULL,
			longitude decimal(10,7) NULL DEFAULT NULL,
			instructions text NULL,
			is_default tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY customer_id (customer_id),
			KEY postcode_normalized (postcode_normalized)
		) {$collate};";
	}

	/**
	 * Branches. A single-site restaurant gets exactly one row.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function locations( string $collate ): string {
		$table = self::table( 'locations' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL DEFAULT '',
			slug varchar(191) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'active',
			is_primary tinyint(1) NOT NULL DEFAULT 0,
			description text NULL,
			phone varchar(40) NOT NULL DEFAULT '',
			email varchar(191) NOT NULL DEFAULT '',
			line1 varchar(191) NOT NULL DEFAULT '',
			line2 varchar(191) NOT NULL DEFAULT '',
			city varchar(100) NOT NULL DEFAULT '',
			state varchar(100) NOT NULL DEFAULT '',
			postcode varchar(20) NOT NULL DEFAULT '',
			country char(2) NOT NULL DEFAULT '',
			latitude decimal(10,7) NULL DEFAULT NULL,
			longitude decimal(10,7) NULL DEFAULT NULL,
			timezone varchar(64) NOT NULL DEFAULT '',
			image_id bigint(20) unsigned NOT NULL DEFAULT 0,
			manager_ids text NULL,
			services text NULL,
			prep_minutes smallint(5) unsigned NOT NULL DEFAULT 20,
			delivery_prep_minutes smallint(5) unsigned NOT NULL DEFAULT 45,
			min_order_amount bigint(20) NOT NULL DEFAULT 0,
			accepts_preorders tinyint(1) NOT NULL DEFAULT 1,
			is_paused tinyint(1) NOT NULL DEFAULT 0,
			paused_until datetime NULL DEFAULT NULL,
			pause_reason varchar(191) NOT NULL DEFAULT '',
			settings longtext NULL,
			sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug),
			KEY status (status),
			KEY is_primary (is_primary)
		) {$collate};";
	}

	/**
	 * Opening hours, per location and per service type.
	 *
	 * Close times are stored as minutes past midnight and may exceed 1440,
	 * which is how a 02:00 close is represented without a second row.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function location_hours( string $collate ): string {
		$table = self::table( 'location_hours' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			service_type varchar(20) NOT NULL DEFAULT 'all',
			weekday tinyint(1) unsigned NOT NULL DEFAULT 0,
			open_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
			close_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
			is_closed tinyint(1) NOT NULL DEFAULT 0,
			label varchar(100) NOT NULL DEFAULT '',
			sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY location_service (location_id,service_type),
			KEY weekday (weekday)
		) {$collate};";
	}

	/**
	 * Closures: public holidays, refurbishments, the chef's wedding.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function holidays( string $collate ): string {
		$table = self::table( 'holidays' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			service_type varchar(20) NOT NULL DEFAULT 'all',
			title varchar(191) NOT NULL DEFAULT '',
			start_date date NOT NULL DEFAULT '0000-00-00',
			end_date date NOT NULL DEFAULT '0000-00-00',
			start_minutes smallint(5) unsigned NULL DEFAULT NULL,
			end_minutes smallint(5) unsigned NULL DEFAULT NULL,
			repeats_yearly tinyint(1) NOT NULL DEFAULT 0,
			message text NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY location_service (location_id,service_type),
			KEY date_range (start_date,end_date)
		) {$collate};";
	}

	/**
	 * Bookable time slots.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function time_slots( string $collate ): string {
		$table = self::table( 'time_slots' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			service_type varchar(20) NOT NULL DEFAULT 'delivery',
			label varchar(100) NOT NULL DEFAULT '',
			weekdays varchar(32) NOT NULL DEFAULT '0,1,2,3,4,5,6',
			start_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
			end_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
			interval_minutes smallint(5) unsigned NOT NULL DEFAULT 30,
			lead_minutes smallint(5) unsigned NOT NULL DEFAULT 30,
			cutoff_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
			max_orders smallint(5) unsigned NOT NULL DEFAULT 0,
			max_days_ahead smallint(5) unsigned NOT NULL DEFAULT 14,
			fee_amount bigint(20) NOT NULL DEFAULT 0,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY location_service (location_id,service_type),
			KEY enabled (enabled)
		) {$collate};";
	}

	/**
	 * Delivery zones.
	 *
	 * `definition` holds the postcode list, radius, or polygon vertices,
	 * because those three shapes have nothing in common but their purpose.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function delivery_zones( string $collate ): string {
		$table = self::table( 'delivery_zones' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			name varchar(191) NOT NULL DEFAULT '',
			type varchar(20) NOT NULL DEFAULT 'postcode',
			definition longtext NULL,
			fee_type varchar(20) NOT NULL DEFAULT 'fixed',
			fee_amount bigint(20) NOT NULL DEFAULT 0,
			fee_per_km bigint(20) NOT NULL DEFAULT 0,
			min_order_amount bigint(20) NOT NULL DEFAULT 0,
			free_over_amount bigint(20) NOT NULL DEFAULT 0,
			eta_minutes smallint(5) unsigned NOT NULL DEFAULT 45,
			priority smallint(5) unsigned NOT NULL DEFAULT 10,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY location_id (location_id),
			KEY enabled_priority (enabled,priority)
		) {$collate};";
	}

	/**
	 * Dining tables, including their position on the floor plan.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function tables( string $collate ): string {
		$table = self::table( 'tables' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			name varchar(100) NOT NULL DEFAULT '',
			code varchar(50) NOT NULL DEFAULT '',
			area varchar(100) NOT NULL DEFAULT '',
			seats tinyint(3) unsigned NOT NULL DEFAULT 2,
			min_seats tinyint(3) unsigned NOT NULL DEFAULT 1,
			shape varchar(20) NOT NULL DEFAULT 'square',
			pos_x smallint(6) NOT NULL DEFAULT 0,
			pos_y smallint(6) NOT NULL DEFAULT 0,
			width smallint(6) NOT NULL DEFAULT 80,
			height smallint(6) NOT NULL DEFAULT 80,
			rotation smallint(6) NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'available',
			current_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			seated_at datetime NULL DEFAULT NULL,
			qr_token varchar(64) NOT NULL DEFAULT '',
			is_bookable tinyint(1) NOT NULL DEFAULT 1,
			is_orderable tinyint(1) NOT NULL DEFAULT 1,
			notes text NULL,
			sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY qr_token (qr_token),
			KEY location_status (location_id,status),
			KEY code (code)
		) {$collate};";
	}

	/**
	 * Table reservations.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function reservations( string $collate ): string {
		$table = self::table( 'reservations' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			reference varchar(32) NOT NULL DEFAULT '',
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			table_ids varchar(191) NOT NULL DEFAULT '',
			shift_id bigint(20) unsigned NOT NULL DEFAULT 0,
			name varchar(191) NOT NULL DEFAULT '',
			email varchar(191) NOT NULL DEFAULT '',
			phone varchar(40) NOT NULL DEFAULT '',
			party_size tinyint(3) unsigned NOT NULL DEFAULT 2,
			starts_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			ends_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			status varchar(20) NOT NULL DEFAULT 'pending',
			source varchar(20) NOT NULL DEFAULT 'web',
			occasion varchar(50) NOT NULL DEFAULT '',
			seating_preference varchar(50) NOT NULL DEFAULT '',
			notes text NULL,
			internal_notes text NULL,
			deposit_amount bigint(20) NOT NULL DEFAULT 0,
			deposit_status varchar(20) NOT NULL DEFAULT 'none',
			deposit_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			token varchar(64) NOT NULL DEFAULT '',
			seated_at datetime NULL DEFAULT NULL,
			completed_at datetime NULL DEFAULT NULL,
			cancelled_at datetime NULL DEFAULT NULL,
			reminded_at datetime NULL DEFAULT NULL,
			waitlist_position smallint(5) unsigned NOT NULL DEFAULT 0,
			meta longtext NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY reference (reference),
			UNIQUE KEY token (token),
			KEY location_starts (location_id,starts_at),
			KEY status (status),
			KEY customer_id (customer_id),
			KEY email (email)
		) {$collate};";
	}

	/**
	 * Reservation shifts: lunch, dinner, and their capacity rules.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function reservation_shifts( string $collate ): string {
		$table = self::table( 'reservation_shifts' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			name varchar(100) NOT NULL DEFAULT '',
			weekdays varchar(32) NOT NULL DEFAULT '0,1,2,3,4,5,6',
			start_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
			end_minutes smallint(5) unsigned NOT NULL DEFAULT 0,
			slot_interval smallint(5) unsigned NOT NULL DEFAULT 15,
			turn_minutes smallint(5) unsigned NOT NULL DEFAULT 90,
			buffer_minutes smallint(5) unsigned NOT NULL DEFAULT 15,
			max_covers smallint(5) unsigned NOT NULL DEFAULT 0,
			max_bookings_per_slot smallint(5) unsigned NOT NULL DEFAULT 0,
			min_party tinyint(3) unsigned NOT NULL DEFAULT 1,
			max_party tinyint(3) unsigned NOT NULL DEFAULT 12,
			lead_minutes smallint(5) unsigned NOT NULL DEFAULT 60,
			max_days_ahead smallint(5) unsigned NOT NULL DEFAULT 60,
			deposit_amount bigint(20) NOT NULL DEFAULT 0,
			deposit_party_threshold tinyint(3) unsigned NOT NULL DEFAULT 0,
			auto_confirm tinyint(1) NOT NULL DEFAULT 1,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY location_id (location_id),
			KEY enabled (enabled)
		) {$collate};";
	}

	/**
	 * Delivery drivers.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function drivers( string $collate ): string {
		$table = self::table( 'drivers' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			name varchar(191) NOT NULL DEFAULT '',
			phone varchar(40) NOT NULL DEFAULT '',
			email varchar(191) NOT NULL DEFAULT '',
			vehicle_type varchar(30) NOT NULL DEFAULT '',
			vehicle_plate varchar(30) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'offline',
			max_concurrent tinyint(3) unsigned NOT NULL DEFAULT 3,
			current_latitude decimal(10,7) NULL DEFAULT NULL,
			current_longitude decimal(10,7) NULL DEFAULT NULL,
			last_ping_at datetime NULL DEFAULT NULL,
			total_deliveries int(11) unsigned NOT NULL DEFAULT 0,
			rating decimal(3,2) NOT NULL DEFAULT 0.00,
			color varchar(7) NOT NULL DEFAULT '',
			enabled tinyint(1) NOT NULL DEFAULT 1,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY location_status (location_id,status)
		) {$collate};";
	}

	/**
	 * Delivery assignments and their proof-of-delivery trail.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function deliveries( string $collate ): string {
		$table = self::table( 'deliveries' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			driver_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'unassigned',
			sequence smallint(5) unsigned NOT NULL DEFAULT 0,
			assigned_at datetime NULL DEFAULT NULL,
			accepted_at datetime NULL DEFAULT NULL,
			picked_up_at datetime NULL DEFAULT NULL,
			delivered_at datetime NULL DEFAULT NULL,
			failed_at datetime NULL DEFAULT NULL,
			failure_reason varchar(191) NOT NULL DEFAULT '',
			distance_meters int(11) unsigned NOT NULL DEFAULT 0,
			duration_seconds int(11) unsigned NOT NULL DEFAULT 0,
			eta_at datetime NULL DEFAULT NULL,
			proof_type varchar(20) NOT NULL DEFAULT '',
			proof_data longtext NULL,
			route longtext NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY driver_status (driver_id,status),
			KEY status (status)
		) {$collate};";
	}

	/**
	 * Reusable modifier groups, e.g. "Choose your base", "Add extras".
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function modifier_groups( string $collate ): string {
		$table = self::table( 'modifier_groups' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL DEFAULT '',
			internal_name varchar(191) NOT NULL DEFAULT '',
			description text NULL,
			type varchar(20) NOT NULL DEFAULT 'single',
			display varchar(20) NOT NULL DEFAULT 'radio',
			is_required tinyint(1) NOT NULL DEFAULT 0,
			min_selections tinyint(3) unsigned NOT NULL DEFAULT 0,
			max_selections tinyint(3) unsigned NOT NULL DEFAULT 0,
			free_selections tinyint(3) unsigned NOT NULL DEFAULT 0,
			pricing_mode varchar(20) NOT NULL DEFAULT 'sum',
			conditions longtext NULL,
			condition_logic varchar(10) NOT NULL DEFAULT 'and',
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY enabled (enabled),
			KEY location_id (location_id)
		) {$collate};";
	}

	/**
	 * Individual options within a modifier group.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function modifiers( string $collate ): string {
		$table = self::table( 'modifiers' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			group_id bigint(20) unsigned NOT NULL DEFAULT 0,
			name varchar(191) NOT NULL DEFAULT '',
			description varchar(191) NOT NULL DEFAULT '',
			price_delta bigint(20) NOT NULL DEFAULT 0,
			price_mode varchar(20) NOT NULL DEFAULT 'fixed',
			sku varchar(100) NOT NULL DEFAULT '',
			image_id bigint(20) unsigned NOT NULL DEFAULT 0,
			linked_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
			max_quantity tinyint(3) unsigned NOT NULL DEFAULT 1,
			is_default tinyint(1) NOT NULL DEFAULT 0,
			is_available tinyint(1) NOT NULL DEFAULT 1,
			dietary_tags varchar(191) NOT NULL DEFAULT '',
			allergen_tags varchar(191) NOT NULL DEFAULT '',
			calories int(11) unsigned NOT NULL DEFAULT 0,
			sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY group_id (group_id),
			KEY is_available (is_available)
		) {$collate};";
	}

	/**
	 * Which modifier groups apply to which menu items.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function item_modifier_groups( string $collate ): string {
		$table = self::table( 'item_modifier_groups' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			item_id bigint(20) unsigned NOT NULL DEFAULT 0,
			group_id bigint(20) unsigned NOT NULL DEFAULT 0,
			overrides longtext NULL,
			sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY item_group (item_id,group_id),
			KEY group_id (group_id)
		) {$collate};";
	}

	/**
	 * Per-day, per-location availability — the "86 board".
	 *
	 * When the kitchen runs out of sea bass at 8pm, one row here takes it
	 * off every channel at once.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function item_availability( string $collate ): string {
		$table = self::table( 'item_availability' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			item_id bigint(20) unsigned NOT NULL DEFAULT 0,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			service_day date NULL DEFAULT NULL,
			is_available tinyint(1) NOT NULL DEFAULT 1,
			quantity_remaining int(11) NULL DEFAULT NULL,
			reason varchar(191) NOT NULL DEFAULT '',
			resumes_at datetime NULL DEFAULT NULL,
			updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY item_location_day (item_id,location_id,service_day),
			KEY location_day (location_id,service_day)
		) {$collate};";
	}

	/**
	 * Coupons, meal deals and automatic discounts.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function promotions( string $collate ): string {
		$table = self::table( 'promotions' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			code varchar(64) NULL DEFAULT NULL,
			name varchar(191) NOT NULL DEFAULT '',
			description text NULL,
			type varchar(30) NOT NULL DEFAULT 'percent',
			value bigint(20) NOT NULL DEFAULT 0,
			applies_to varchar(20) NOT NULL DEFAULT 'order',
			target_ids longtext NULL,
			conditions longtext NULL,
			rewards longtext NULL,
			is_automatic tinyint(1) NOT NULL DEFAULT 0,
			min_order_amount bigint(20) NOT NULL DEFAULT 0,
			max_discount_amount bigint(20) NOT NULL DEFAULT 0,
			usage_limit int(11) unsigned NOT NULL DEFAULT 0,
			usage_count int(11) unsigned NOT NULL DEFAULT 0,
			per_customer_limit int(11) unsigned NOT NULL DEFAULT 0,
			first_order_only tinyint(1) NOT NULL DEFAULT 0,
			service_types varchar(100) NOT NULL DEFAULT '',
			location_ids varchar(191) NOT NULL DEFAULT '',
			starts_at datetime NULL DEFAULT NULL,
			ends_at datetime NULL DEFAULT NULL,
			active_weekdays varchar(32) NOT NULL DEFAULT '',
			active_start_minutes smallint(5) unsigned NULL DEFAULT NULL,
			active_end_minutes smallint(5) unsigned NULL DEFAULT NULL,
			stackable tinyint(1) NOT NULL DEFAULT 0,
			priority smallint(5) unsigned NOT NULL DEFAULT 10,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY code (code),
			KEY enabled_automatic (enabled,is_automatic),
			KEY date_range (starts_at,ends_at)
		) {$collate};";
	}

	/**
	 * Redemption history, so per-customer limits can be enforced.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function promotion_usage( string $collate ): string {
		$table = self::table( 'promotion_usage' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			promotion_id bigint(20) unsigned NOT NULL DEFAULT 0,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_email varchar(191) NOT NULL DEFAULT '',
			discount_amount bigint(20) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY promotion_customer (promotion_id,customer_id),
			KEY promotion_email (promotion_id,customer_email),
			KEY order_id (order_id)
		) {$collate};";
	}

	/**
	 * Loyalty ledger. Balances are derived, never stored as the source of truth.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function loyalty_transactions( string $collate ): string {
		$table = self::table( 'loyalty_transactions' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			type varchar(20) NOT NULL DEFAULT 'earn',
			points int(11) NOT NULL DEFAULT 0,
			balance_after int(11) NOT NULL DEFAULT 0,
			description varchar(191) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			expires_at datetime NULL DEFAULT NULL,
			expired tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY customer_type (customer_id,type),
			KEY order_id (order_id),
			KEY expires_at (expires_at)
		) {$collate};";
	}

	/**
	 * Outbound notification queue and delivery record.
	 *
	 * A queue rather than a fire-and-forget call: SMS and print jobs fail,
	 * and an unretried failure at 8pm is a lost order.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function notifications( string $collate ): string {
		$table = self::table( 'notifications' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			channel varchar(20) NOT NULL DEFAULT 'email',
			event varchar(64) NOT NULL DEFAULT '',
			object_type varchar(20) NOT NULL DEFAULT 'order',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			recipient varchar(191) NOT NULL DEFAULT '',
			subject varchar(255) NOT NULL DEFAULT '',
			payload longtext NULL,
			status varchar(20) NOT NULL DEFAULT 'queued',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			last_error text NULL,
			provider_reference varchar(191) NOT NULL DEFAULT '',
			scheduled_at datetime NULL DEFAULT NULL,
			sent_at datetime NULL DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY status_scheduled (status,scheduled_at),
			KEY object (object_type,object_id),
			KEY channel_event (channel,event)
		) {$collate};";
	}

	/**
	 * Configured printers and the stations they serve.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function printers( string $collate ): string {
		$table = self::table( 'printers' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			name varchar(191) NOT NULL DEFAULT '',
			driver varchar(30) NOT NULL DEFAULT 'browser',
			connection longtext NULL,
			stations varchar(191) NOT NULL DEFAULT '',
			paper_width tinyint(3) unsigned NOT NULL DEFAULT 80,
			copies tinyint(3) unsigned NOT NULL DEFAULT 1,
			auto_print_events varchar(191) NOT NULL DEFAULT '',
			template varchar(50) NOT NULL DEFAULT 'receipt',
			enabled tinyint(1) NOT NULL DEFAULT 1,
			last_ok_at datetime NULL DEFAULT NULL,
			last_error text NULL,
			PRIMARY KEY  (id),
			KEY location_id (location_id),
			KEY enabled (enabled)
		) {$collate};";
	}

	/**
	 * Server-side carts.
	 *
	 * Held server-side so a customer can start on their phone at the bus stop
	 * and finish on a laptop, and so a QR table order survives a page reload.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function carts( string $collate ): string {
		$table = self::table( 'carts' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			cart_key varchar(64) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			table_id bigint(20) unsigned NOT NULL DEFAULT 0,
			service_type varchar(20) NOT NULL DEFAULT '',
			contents longtext NULL,
			totals longtext NULL,
			item_count smallint(5) unsigned NOT NULL DEFAULT 0,
			recovery_email varchar(191) NOT NULL DEFAULT '',
			recovery_sent_at datetime NULL DEFAULT NULL,
			converted_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			expires_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY cart_key (cart_key),
			KEY user_id (user_id),
			KEY expires_at (expires_at),
			KEY table_id (table_id)
		) {$collate};";
	}

	/**
	 * Nightly rollups.
	 *
	 * Reporting a year of trading by scanning the orders table gets slower
	 * every month. Rolling each service day up once keeps dashboards instant
	 * however long the restaurant has been open.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function analytics_daily( string $collate ): string {
		$table = self::table( 'analytics_daily' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			service_day date NOT NULL DEFAULT '0000-00-00',
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			orders_count int(11) unsigned NOT NULL DEFAULT 0,
			cancelled_count int(11) unsigned NOT NULL DEFAULT 0,
			items_count int(11) unsigned NOT NULL DEFAULT 0,
			covers_count int(11) unsigned NOT NULL DEFAULT 0,
			gross_revenue bigint(20) NOT NULL DEFAULT 0,
			net_revenue bigint(20) NOT NULL DEFAULT 0,
			discount_total bigint(20) NOT NULL DEFAULT 0,
			tax_total bigint(20) NOT NULL DEFAULT 0,
			tip_total bigint(20) NOT NULL DEFAULT 0,
			delivery_total bigint(20) NOT NULL DEFAULT 0,
			refund_total bigint(20) NOT NULL DEFAULT 0,
			average_ticket bigint(20) NOT NULL DEFAULT 0,
			average_prep_seconds int(11) unsigned NOT NULL DEFAULT 0,
			by_service longtext NULL,
			by_hour longtext NULL,
			by_channel longtext NULL,
			top_items longtext NULL,
			computed_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY day_location (service_day,location_id),
			KEY service_day (service_day)
		) {$collate};";
	}

	/**
	 * Outbound webhooks for third-party integrations.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function webhooks( string $collate ): string {
		$table = self::table( 'webhooks' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL DEFAULT '',
			target_url text NULL,
			events longtext NULL,
			secret varchar(191) NOT NULL DEFAULT '',
			enabled tinyint(1) NOT NULL DEFAULT 1,
			failure_count smallint(5) unsigned NOT NULL DEFAULT 0,
			last_status smallint(5) unsigned NOT NULL DEFAULT 0,
			last_fired_at datetime NULL DEFAULT NULL,
			last_error text NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY enabled (enabled)
		) {$collate};";
	}

	/**
	 * Who changed what.
	 *
	 * @param string $collate Charset and collation clause.
	 * @return string
	 */
	private static function audit_log( string $collate ): string {
		$table = self::table( 'audit_log' );

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_name varchar(191) NOT NULL DEFAULT '',
			action varchar(64) NOT NULL DEFAULT '',
			object_type varchar(30) NOT NULL DEFAULT '',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			summary varchar(255) NOT NULL DEFAULT '',
			changes longtext NULL,
			ip_address varchar(45) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY object (object_type,object_id),
			KEY user_id (user_id),
			KEY created_at (created_at)
		) {$collate};";
	}
}
