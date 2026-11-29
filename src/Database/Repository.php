<?php
/**
 * Base repository.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Database;

use ProjectsFile\Support\Dates;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Shared CRUD and query building for ProjectsFile Restaurant Ordering's custom tables.
 *
 * Everything goes through `$wpdb->prepare()`. Column and table names cannot
 * be bound as parameters, so identifiers are validated against the concrete
 * repository's own column map before they reach a query — a whitelist, not
 * an escape.
 */
abstract class Repository {

	/**
	 * WordPress database handle.
	 *
	 * @var wpdb
	 */
	protected wpdb $db;

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;

		$this->db = $wpdb;
	}

	/**
	 * Table suffix this repository owns, e.g. `orders`.
	 *
	 * @return string
	 */
	abstract protected function table_name(): string;

	/**
	 * Column name to `$wpdb` format specifier.
	 *
	 * Doubles as the whitelist for every identifier used in a query.
	 *
	 * @return array<string, string>
	 */
	abstract protected function columns(): array;

	/**
	 * Fully-qualified table name.
	 *
	 * @return string
	 */
	public function table(): string {
		return Schema::table( $this->table_name() );
	}

	/**
	 * Whether a column exists on this table.
	 *
	 * @param string $column Column name.
	 * @return bool
	 */
	protected function has_column( string $column ): bool {
		return isset( $this->columns()[ $column ] );
	}

	/**
	 * Format specifiers for a data array, in matching order.
	 *
	 * @param array<string, mixed> $data Column => value.
	 * @return array<int, string>
	 */
	protected function formats( array $data ): array {
		$columns = $this->columns();
		$formats = array();

		foreach ( array_keys( $data ) as $column ) {
			$formats[] = $columns[ $column ] ?? '%s';
		}

		return $formats;
	}

	/**
	 * Drop keys that are not real columns.
	 *
	 * @param array<string, mixed> $data Candidate data.
	 * @return array<string, mixed>
	 */
	protected function only_columns( array $data ): array {
		return array_intersect_key( $data, $this->columns() );
	}

	/**
	 * Insert a row.
	 *
	 * @param array<string, mixed> $data Column => value.
	 * @return int New row ID, or 0 on failure.
	 */
	public function insert( array $data ): int {
		$data = $this->only_columns( $this->with_timestamps( $data, true ) );

		if ( empty( $data ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $this->db->insert( $this->table(), $data, $this->formats( $data ) );

		return false === $result ? 0 : (int) $this->db->insert_id;
	}

	/**
	 * Update a row by primary key.
	 *
	 * @param int                  $id   Row ID.
	 * @param array<string, mixed> $data Column => value.
	 * @return bool
	 */
	public function update( int $id, array $data ): bool {
		$data = $this->only_columns( $this->with_timestamps( $data, false ) );

		if ( empty( $data ) || $id < 1 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $this->db->update(
			$this->table(),
			$data,
			array( 'id' => $id ),
			$this->formats( $data ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Delete a row by primary key.
	 *
	 * @param int $id Row ID.
	 * @return bool
	 */
	public function delete( int $id ): bool {
		if ( $id < 1 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return false !== $this->db->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Fetch one row by primary key.
	 *
	 * @param int $id Row ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		if ( $id < 1 ) {
			return null;
		}

		$table = $this->table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $this->db->get_row(
			$this->db->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Fetch one row matching a single column.
	 *
	 * @param string $column Column name; must be a real column.
	 * @param mixed  $value  Value to match.
	 * @return array<string, mixed>|null
	 */
	public function find_by( string $column, mixed $value ): ?array {
		if ( ! $this->has_column( $column ) ) {
			return null;
		}

		$table  = $this->table();
		$format = $this->columns()[ $column ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $this->db->get_row(
			$this->db->prepare( "SELECT * FROM {$table} WHERE `{$column}` = {$format} LIMIT 1", $value ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Query rows with simple equality filters.
	 *
	 * Deliberately narrow. Anything needing joins, ranges or `OR` gets a
	 * purpose-written method on the concrete repository, where the SQL is
	 * visible and reviewable rather than assembled from strings.
	 *
	 * @param array<string, mixed> $where    Column => value, ANDed together.
	 *                                       An array value becomes an `IN` clause.
	 * @param array<string, mixed> $args     Query options.
	 * @return array<int, array<string, mixed>>
	 */
	public function query( array $where = array(), array $args = array() ): array {
		$args = wp_parse_args(
			$args,
			array(
				'orderby' => 'id',
				'order'   => 'DESC',
				'limit'   => 50,
				'offset'  => 0,
				'select'  => '*',
			)
		);

		$table  = $this->table();
		$clause = $this->build_where( $where );

		$orderby = $this->has_column( (string) $args['orderby'] ) ? (string) $args['orderby'] : 'id';
		$order   = 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';
		$limit   = max( 1, min( 1000, (int) $args['limit'] ) );
		$offset  = max( 0, (int) $args['offset'] );
		$select  = '*' === $args['select'] ? '*' : $this->build_select( (array) $args['select'] );

		$sql = "SELECT {$select} FROM {$table} {$clause['sql']} ORDER BY `{$orderby}` {$order} LIMIT %d OFFSET %d";

		$params = array_merge( $clause['params'], array( $limit, $offset ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->db->get_results( $this->db->prepare( $sql, ...$params ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count rows matching simple equality filters.
	 *
	 * @param array<string, mixed> $where Column => value.
	 * @return int
	 */
	public function count( array $where = array() ): int {
		$table  = $this->table();
		$clause = $this->build_where( $where );

		$sql = "SELECT COUNT(*) FROM {$table} {$clause['sql']}";

		if ( empty( $clause['params'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			return (int) $this->db->get_var( $sql );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $this->db->get_var( $this->db->prepare( $sql, ...$clause['params'] ) );
	}

	/**
	 * Whether any row matches.
	 *
	 * @param array<string, mixed> $where Column => value.
	 * @return bool
	 */
	public function exists( array $where ): bool {
		return $this->count( $where ) > 0;
	}

	/**
	 * Delete every row matching simple equality filters.
	 *
	 * @param array<string, mixed> $where Column => value. Must not be empty.
	 * @return int Rows removed.
	 */
	public function delete_where( array $where ): int {
		if ( empty( $where ) ) {
			return 0;
		}

		$table  = $this->table();
		$clause = $this->build_where( $where );

		if ( empty( $clause['params'] ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $this->db->query(
			$this->db->prepare( "DELETE FROM {$table} {$clause['sql']}", ...$clause['params'] )
		);
	}

	/**
	 * Insert many rows in one statement.
	 *
	 * Seeding a week of time slots or a floor plan of forty tables should be
	 * one round trip, not forty.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows sharing the same keys.
	 * @return int Rows inserted.
	 */
	public function insert_many( array $rows ): int {
		if ( empty( $rows ) ) {
			return 0;
		}

		$first   = $this->only_columns( $this->with_timestamps( reset( $rows ), true ) );
		$columns = array_keys( $first );

		if ( empty( $columns ) ) {
			return 0;
		}

		$column_sql   = '`' . implode( '`, `', $columns ) . '`';
		$placeholders = array();
		$params       = array();
		$specifiers   = $this->formats( $first );

		foreach ( $rows as $row ) {
			$row = $this->only_columns( $this->with_timestamps( $row, true ) );

			$values = array();

			foreach ( $columns as $index => $column ) {
				$values[] = $specifiers[ $index ];
				$params[] = $row[ $column ] ?? null;
			}

			$placeholders[] = '(' . implode( ', ', $values ) . ')';
		}

		$table = $this->table();
		$sql   = "INSERT INTO {$table} ({$column_sql}) VALUES " . implode( ', ', $placeholders );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $this->db->query( $this->db->prepare( $sql, ...$params ) );
	}

	/**
	 * Build a `WHERE` clause from equality filters.
	 *
	 * @param array<string, mixed> $where Column => value or array of values.
	 * @return array{sql: string, params: array<int, mixed>}
	 */
	protected function build_where( array $where ): array {
		$parts   = array();
		$params  = array();
		$columns = $this->columns();

		foreach ( $where as $column => $value ) {
			if ( ! isset( $columns[ $column ] ) ) {
				continue;
			}

			$format = $columns[ $column ];

			if ( null === $value ) {
				$parts[] = "`{$column}` IS NULL";
				continue;
			}

			if ( is_array( $value ) ) {
				if ( empty( $value ) ) {
					// An empty IN() matches nothing; say so explicitly.
					$parts[] = '1 = 0';
					continue;
				}

				$set     = implode( ', ', array_fill( 0, count( $value ), $format ) );
				$parts[] = "`{$column}` IN ({$set})";
				$params  = array_merge( $params, array_values( $value ) );
				continue;
			}

			$parts[]  = "`{$column}` = {$format}";
			$params[] = $value;
		}

		return array(
			'sql'    => empty( $parts ) ? '' : 'WHERE ' . implode( ' AND ', $parts ),
			'params' => $params,
		);
	}

	/**
	 * Build a validated select list.
	 *
	 * @param array<int, string> $fields Requested columns.
	 * @return string
	 */
	protected function build_select( array $fields ): string {
		$valid = array_filter( $fields, fn( $field ): bool => is_string( $field ) && $this->has_column( $field ) );

		if ( empty( $valid ) ) {
			return '*';
		}

		return '`' . implode( '`, `', $valid ) . '`';
	}

	/**
	 * Stamp `created_at` and `updated_at` when the table has them.
	 *
	 * @param array<string, mixed> $data      Row data.
	 * @param bool                 $is_insert Whether this is an insert.
	 * @return array<string, mixed>
	 */
	protected function with_timestamps( array $data, bool $is_insert ): array {
		$now = Dates::now_utc()->format( Dates::MYSQL );

		if ( $is_insert && $this->has_column( 'created_at' ) && empty( $data['created_at'] ) ) {
			$data['created_at'] = $now;
		}

		if ( $this->has_column( 'updated_at' ) ) {
			$data['updated_at'] = $now;
		}

		return $data;
	}

	/**
	 * Decode a JSON column into an array.
	 *
	 * @param mixed $value Raw column value.
	 * @return array<mixed>
	 */
	protected function decode_json( mixed $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}

		if ( ! is_string( $value ) || '' === $value ) {
			return array();
		}

		$decoded = json_decode( $value, true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Encode a value for a JSON column.
	 *
	 * @param mixed $value Value to encode.
	 * @return string
	 */
	protected function encode_json( mixed $value ): string {
		if ( is_string( $value ) ) {
			return $value;
		}

		return (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}
}
