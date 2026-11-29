<?php
/**
 * CRUD resource definition.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Crud;

use ProjectsFile\Database\Schema;
use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Str;
use JsonSerializable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

/**
 * An editable database resource, described once.
 *
 * A resource declares its table, its fields and who may edit it. From that
 * one declaration ProjectsFile Restaurant Ordering derives the list screen, the edit form, the REST
 * endpoints, validation and persistence.
 *
 * The alternative — nine hand-written screens with their own forms, their
 * own sanitising and their own SQL — is nine times the surface area for a
 * missing capability check or an unescaped write.
 */
final class Resource implements JsonSerializable {

	/**
	 * Resource key, used in the REST route.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Database table suffix.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Singular and plural labels.
	 *
	 * @var array{singular: string, plural: string}
	 */
	private array $labels;

	/**
	 * Fields, keyed by field key.
	 *
	 * @var array<string, Field>
	 */
	private array $fields = array();

	/**
	 * Capability required to edit.
	 *
	 * @var string
	 */
	private string $capability;

	/**
	 * Default ordering column.
	 *
	 * @var string
	 */
	private string $order_by = 'id';

	/**
	 * Optional description shown above the table.
	 *
	 * @var string
	 */
	private string $description = '';

	/**
	 * Constructor.
	 *
	 * @param string                                  $key        Resource key.
	 * @param string                                  $table      Table suffix.
	 * @param array{singular: string, plural: string} $labels     Labels.
	 * @param string                                  $capability Required capability.
	 */
	/**
	 * Columns filled with a generated token on insert, as column => length.
	 *
	 * @var array<string, int>
	 */
	private array $tokens = array();

	/**
	 * Slug columns derived from another field, as column => source field.
	 *
	 * @var array<string, string>
	 */
	private array $slugs = array();

	/**
	 * Columns stored as NULL when left blank.
	 *
	 * @var array<int, string>
	 */
	private array $nullable = array();

	/**
	 * Rows this resource never lists: column => values. Other screens own them.
	 *
	 * @var array<string, array<int, string>>
	 */
	private array $exclude = array();

	public function __construct( string $key, string $table, array $labels, string $capability ) {
		$this->key        = $key;
		$this->table      = $table;
		$this->labels     = $labels;
		$this->capability = $capability;
	}

	/**
	 * Add a field.
	 *
	 * @param Field $field The field.
	 * @return self
	 */
	/**
	 * Register a column filled with a generated token when a row is created.
	 *
	 * Some columns carry a UNIQUE index but no form field — a table's QR
	 * token, for one. Left alone, every row the editor creates inserts the
	 * same empty string, and the second one is refused by the database with
	 * nothing on screen to explain why.
	 *
	 * @param string $column Column name.
	 * @param int    $length Token length.
	 * @return self
	 */
	public function token( string $column, int $length = 16 ): self {
		$this->tokens[ $column ] = $length;

		return $this;
	}

	/**
	 * Register a slug column derived from another field when left blank.
	 *
	 * Same failure as a missing token: a UNIQUE slug that nobody filled in is
	 * fine once and refused thereafter.
	 *
	 * @param string $column Slug column.
	 * @param string $source Field to derive it from.
	 * @return self
	 */
	public function slug( string $column, string $source ): self {
		$this->slugs[ $column ] = $source;

		return $this;
	}

	/**
	 * Register a column that stores NULL rather than an empty string.
	 *
	 * For an optional column under a UNIQUE index. MySQL allows any number of
	 * NULLs there but only one empty string, so a second blank row is refused
	 * — and a lookup for the empty value matches a row that only meant
	 * "not set".
	 *
	 * @param string $column Column name.
	 * @return self
	 */
	public function nullable( string $column ): self {
		$this->nullable[] = $column;

		return $this;
	}

	public function field( Field $field ): self {
		$this->fields[ $field->key() ] = $field;

		return $this;
	}

	/**
	 * Set the default ordering column.
	 *
	 * @param string $column Column name.
	 * @return self
	 */
	/**
	 * Leave rows out of the list, for rows another screen manages.
	 *
	 * @param string             $column Column.
	 * @param array<int, string> $values Values to leave out.
	 * @return self
	 */
	public function exclude( string $column, array $values ): self {
		$this->exclude = array( $column => array_map( 'strval', $values ) );

		return $this;
	}

	/**
	 * Sort column.
	 *
	 * @param string $column Column.
	 * @return self
	 */
	public function order_by( string $column ): self {
		$this->order_by = $column;

		return $this;
	}

	/**
	 * Set the screen description.
	 *
	 * @param string $description Description text.
	 * @return self
	 */
	public function describe( string $description ): self {
		$this->description = $description;

		return $this;
	}

	/**
	 * The resource key.
	 *
	 * @return string
	 */
	public function key(): string {
		return $this->key;
	}

	/**
	 * The fully-qualified table name.
	 *
	 * @return string
	 */
	public function table(): string {
		return Schema::table( $this->table );
	}

	/**
	 * The labels.
	 *
	 * @return array{singular: string, plural: string}
	 */
	public function labels(): array {
		return $this->labels;
	}

	/**
	 * The description.
	 *
	 * @return string
	 */
	public function description(): string {
		return $this->description;
	}

	/**
	 * The fields.
	 *
	 * @return array<string, Field>
	 */
	public function fields(): array {
		return $this->fields;
	}

	/**
	 * Whether the current user may edit this resource.
	 *
	 * @return bool
	 */
	public function can_edit(): bool {
		return current_user_can( $this->capability ) || current_user_can( 'manage_options' );
	}

	/**
	 * List every row.
	 *
	 * @param array<string, mixed> $filters Optional column filters.
	 * @return array<int, array<string, mixed>>
	 */
	public function all( array $filters = array() ): array {
		global $wpdb;

		$table  = $this->table();
		$column = isset( $this->fields[ $this->order_by ] ) || 'id' === $this->order_by
			? $this->order_by
			: 'id';

		$where  = array( '1 = 1' );
		$params = array();

		foreach ( $this->exclude as $excluded => $values ) {
			$where[] = '`' . preg_replace( '/[^a-z_]/', '', $excluded ) . '` NOT IN (' . implode( ',', array_fill( 0, count( $values ), '%s' ) ) . ')';
			$params  = array_merge( $params, $values );
		}

		foreach ( $filters as $key => $value ) {
			if ( ! isset( $this->fields[ $key ] ) ) {
				continue;
			}

			$where[]  = '`' . $key . '` = ' . $this->fields[ $key ]->format();
			$params[] = $value;
		}

		$clause = implode( ' AND ', $where );
		// Columns in the clause are whitelisted field keys and every value is a placeholder.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE {$clause} ORDER BY %i ASC LIMIT 500",
				array_merge( array( $table ), $params, array( $column ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array_map( array( $this, 'present' ), (array) $rows );
	}

	/**
	 * Fetch one row, shaped for the editor.
	 *
	 * @param int $id Row ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		$table = $this->table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $table, $id ), ARRAY_A );

		return is_array( $row ) ? $this->present( $row ) : null;
	}

	/**
	 * Create or update a row.
	 *
	 * @param array<string, mixed> $input Raw submitted values.
	 * @param int                  $id    Row ID, or 0 to create.
	 * @return array<string, mixed>|WP_Error
	 */
	public function save( array $input, int $id = 0 ): array|WP_Error {
		global $wpdb;

		$data    = array();
		$formats = array();
		$errors  = array();

		foreach ( $this->fields as $key => $field ) {
			// A field absent from the payload keeps its stored value on an
			// update, rather than being blanked by an omission.
			if ( ! array_key_exists( $key, $input ) ) {
				if ( $id > 0 ) {
					continue;
				}

				$input[ $key ] = $field->default();
			}

			$value  = $field->sanitize( $input[ $key ] );
			$verdict = $field->validate( $value );

			if ( true !== $verdict ) {
				$errors[ $key ] = $verdict;
				continue;
			}

			$data[ $key ]  = $value;
			$formats[]     = $field->format();
		}

		if ( ! empty( $errors ) ) {
			return new WP_Error(
				'projectsfile_validation_failed',
				(string) reset( $errors ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}

		if ( empty( $data ) ) {
			return new WP_Error(
				'projectsfile_nothing_to_save',
				__( 'There was nothing to save.', 'projectsfile-restaurant-ordering' ),
				array( 'status' => 400 )
			);
		}

		$table = $this->table();

		$this->fill_generated( $data, $formats, $id );

		if ( $id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->update( $table, $data, array( 'id' => $id ), $formats, array( '%d' ) );

			if ( false === $result ) {
				return new WP_Error(
					'projectsfile_save_failed',
					__( 'The database rejected that change.', 'projectsfile-restaurant-ordering' ),
					array( 'status' => 500 )
				);
			}
		} else {
			$this->stamp_created( $data, $formats );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->insert( $table, $data, $formats );

			if ( false === $result ) {
				return new WP_Error(
					'projectsfile_save_failed',
					__( 'The database rejected that record.', 'projectsfile-restaurant-ordering' ),
					array( 'status' => 500 )
				);
			}

			$id = (int) $wpdb->insert_id;
		}

		/**
		 * Fires after a CRUD resource row is saved.
		 *
		 * @since 1.0.0
		 *
		 * @param string               $key  Resource key.
		 * @param int                  $id   Row ID.
		 * @param array<string, mixed> $data The saved data.
		 */
		do_action( 'projectsfile_resource_saved', $this->key, $id, $data );

		return $this->find( $id ) ?? array();
	}

	/**
	 * Fill any generated column that has been left empty.
	 *
	 * @param array<string, mixed> $data    Row data, by reference.
	 * @param array<int, string>   $formats Placeholder formats, by reference.
	 * @param int                  $id      Row being updated, or 0 on insert.
	 * @return void
	 */
	private function fill_generated( array &$data, array &$formats, int $id ): void {
		foreach ( $this->nullable as $column ) {
			if ( array_key_exists( $column, $data ) && '' === (string) $data[ $column ] ) {
				$data[ $column ] = null;
			}
		}

		foreach ( $this->tokens as $column => $length ) {
			if ( '' !== (string) ( $data[ $column ] ?? '' ) ) {
				continue;
			}

			// A token already in the table would fail the same UNIQUE index it
			// exists to satisfy. Collisions are vanishingly unlikely; looping
			// is cheaper than reasoning about how unlikely.
			do {
				$candidate = Str::token( $length );
			} while ( $this->value_taken( $column, $candidate, $id ) );

			$this->put( $data, $formats, $column, $candidate );
		}

		foreach ( $this->slugs as $column => $source ) {
			if ( '' !== (string) ( $data[ $column ] ?? '' ) ) {
				continue;
			}

			$base = sanitize_title( (string) ( $data[ $source ] ?? '' ) );

			if ( '' === $base ) {
				$base = $this->key;
			}

			$candidate = $base;
			$suffix    = 1;

			while ( $this->value_taken( $column, $candidate, $id ) ) {
				++$suffix;
				$candidate = $base . '-' . $suffix;
			}

			$this->put( $data, $formats, $column, $candidate );
		}
	}

	/**
	 * Set a column, appending a format only when the column is new.
	 *
	 * `$formats` is positional, so a value that replaces an existing key must
	 * not add a second placeholder or every column after it is written with
	 * the wrong type.
	 *
	 * @param array<string, mixed> $data    Row data, by reference.
	 * @param array<int, string>   $formats Placeholder formats, by reference.
	 * @param string               $column  Column name.
	 * @param string               $value   Value to set.
	 * @return void
	 */
	private function put( array &$data, array &$formats, string $column, string $value ): void {
		if ( ! array_key_exists( $column, $data ) ) {
			$formats[] = '%s';
		}

		$data[ $column ] = $value;
	}

	/**
	 * Whether another row already holds this value.
	 *
	 * @param string $column Column name, from our own declarations.
	 * @param string $value  Candidate value.
	 * @param int    $ignore Row to exclude, for an update.
	 * @return bool
	 */
	private function value_taken( string $column, string $value, int $ignore ): bool {
		global $wpdb;

		// Only our own identifiers pass.
		if ( 1 !== preg_match( '/^[a-z_]+$/', $column ) ) {
			return false;
		}

		$table = $this->table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE %i = %s AND id <> %d LIMIT 1',
				$table,
				$column,
				$value,
				$ignore
			)
		);
	}

	/**
	 * Delete a row.
	 *
	 * @param int $id Row ID.
	 * @return bool
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		if ( $id < 1 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = (bool) $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );

		if ( $deleted ) {
			/**
			 * Fires after a CRUD resource row is deleted.
			 *
			 * @since 1.0.0
			 *
			 * @param string $key Resource key.
			 * @param int    $id  Row ID.
			 */
			do_action( 'projectsfile_resource_deleted', $this->key, $id );
		}

		return $deleted;
	}

	/**
	 * Add a creation timestamp when the table has one.
	 *
	 * @param array<string, mixed> $data    Row data, by reference.
	 * @param array<int, string>   $formats Format specifiers, by reference.
	 * @return void
	 */
	private function stamp_created( array &$data, array &$formats ): void {
		global $wpdb;

		$table = $this->table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$columns = $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $table ) );

		if ( in_array( 'created_at', (array) $columns, true ) && ! isset( $data['created_at'] ) ) {
			$data['created_at'] = Dates::now_utc()->format( Dates::MYSQL );
			$formats[]          = '%s';
		}
	}

	/**
	 * Shape a stored row for the editor and the table.
	 *
	 * Sends both the raw value the form binds to and a formatted string the
	 * table cell renders, so the client never has to reimplement currency or
	 * time formatting.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return array<string, mixed>
	 */
	private function present( array $row ): array {
		$out = array( 'id' => (int) ( $row['id'] ?? 0 ) );

		foreach ( $this->fields as $key => $field ) {
			$stored = $row[ $key ] ?? null;

			$out[ $key ]                = $field->present( $stored );
			$out[ '_display_' . $key ]  = $field->display( $stored );
		}

		return $out;
	}

	/**
	 * The definition handed to the JavaScript admin.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		$columns = array();

		foreach ( $this->fields as $key => $field ) {
			if ( $field->in_table() ) {
				$columns[] = $key;
			}
		}

		return array(
			'key'         => $this->key,
			'labels'      => $this->labels,
			'description' => $this->description,
			'fields'      => array_values( $this->fields ),
			'columns'     => $columns,
			'canEdit'     => $this->can_edit(),
		);
	}
}
