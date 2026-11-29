<?php
/**
 * CRUD field definition.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Crud;

use ProjectsFile\Support\Money;
use JsonSerializable;

defined( 'ABSPATH' ) || exit;

/**
 * One editable field on a resource.
 *
 * A field describes itself once and that description drives everything: the
 * table column, the form control, client-side validation, server-side
 * sanitising and the database format specifier. Nine admin screens built by
 * hand would be nine places for those five things to drift apart.
 */
final class Field implements JsonSerializable {

	/**
	 * Field key, matching the database column.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Field type.
	 *
	 * @var string
	 */
	private string $type;

	/**
	 * Label shown in the form and the table header.
	 *
	 * @var string
	 */
	private string $label;

	/**
	 * Extra options.
	 *
	 * @var array<string, mixed>
	 */
	private array $options;

	/**
	 * Constructor.
	 *
	 * @param string               $key     Field key.
	 * @param string               $type    Field type.
	 * @param string               $label   Human label.
	 * @param array<string, mixed> $options Extra options.
	 */
	public function __construct( string $key, string $type, string $label, array $options = array() ) {
		$this->key     = $key;
		$this->type    = $type;
		$this->label   = $label;
		$this->options = $options;
	}

	/**
	 * Build a field.
	 *
	 * @param string               $key     Field key.
	 * @param string               $type    Field type.
	 * @param string               $label   Human label.
	 * @param array<string, mixed> $options Extra options.
	 * @return self
	 */
	public static function make( string $key, string $type, string $label, array $options = array() ): self {
		return new self( $key, $type, $label, $options );
	}

	/**
	 * The field key.
	 *
	 * @return string
	 */
	public function key(): string {
		return $this->key;
	}

	/**
	 * The field type.
	 *
	 * @return string
	 */
	public function type(): string {
		return $this->type;
	}

	/**
	 * Whether the field appears as a table column.
	 *
	 * @return bool
	 */
	public function in_table(): bool {
		return ! empty( $this->options['column'] );
	}

	/**
	 * The `$wpdb` format specifier for this field.
	 *
	 * @return string
	 */
	public function format(): string {
		return match ( $this->type ) {
			'number', 'money', 'toggle', 'select_id', 'time' => '%d',
			'decimal' => '%f',
			default   => '%s',
		};
	}

	/**
	 * Sanitise a submitted value for storage.
	 *
	 * Every write goes through here. A field that cannot describe how to
	 * clean its own input has no business being editable.
	 *
	 * @param mixed $raw Raw submitted value.
	 * @return mixed
	 */
	public function sanitize( mixed $raw ): mixed {
		return match ( $this->type ) {
			'toggle'      => ! empty( $raw ) ? 1 : 0,
			'number', 'select_id' => (int) $raw,
			'decimal'     => (float) $raw,
			'money'       => Money::from_major( is_scalar( $raw ) ? (string) $raw : '0' )->minor(),
			// Times are stored as minutes past midnight so a 2am close can
			// be expressed as 26:00 without a second row.
			'time'        => \ProjectsFile\Support\Dates::time_to_minutes( (string) $raw ) ?? 0,
			'color'       => sanitize_hex_color( (string) $raw ) ?? '',
			'email'       => sanitize_email( (string) $raw ),
			'url'         => esc_url_raw( (string) $raw ),
			'textarea'    => sanitize_textarea_field( (string) $raw ),
			'weekdays', 'multiselect' => implode(
				',',
				array_map( 'sanitize_key', array_filter( (array) $raw, 'is_scalar' ) )
			),
			'json'        => (string) wp_json_encode( is_array( $raw ) ? $raw : array() ),
			'select'      => array_key_exists( (string) $raw, (array) ( $this->options['choices'] ?? array() ) )
				? (string) $raw
				: (string) array_key_first( (array) ( $this->options['choices'] ?? array( '' => '' ) ) ),
			default       => sanitize_text_field( is_scalar( $raw ) ? (string) $raw : '' ),
		};
	}

	/**
	 * Prepare a stored value for the editor.
	 *
	 * @param mixed $stored Raw database value.
	 * @return mixed
	 */
	public function present( mixed $stored ): mixed {
		return match ( $this->type ) {
			'toggle'   => (bool) $stored,
			'number', 'select_id' => (int) $stored,
			'decimal'  => (float) $stored,
			'money'    => Money::from_minor( (int) $stored )->to_decimal_string(),
			'time'     => \ProjectsFile\Support\Dates::minutes_to_time( (int) $stored, false ),
			'weekdays', 'multiselect' => array_values(
				array_filter( explode( ',', (string) $stored ), static fn( $v ): bool => '' !== $v )
			),
			'json'     => json_decode( (string) $stored, true ) ?: array(),
			default    => (string) $stored,
		};
	}

	/**
	 * A human-readable value for the table cell.
	 *
	 * @param mixed $stored Raw database value.
	 * @return string
	 */
	public function display( mixed $stored ): string {
		return match ( $this->type ) {
			'toggle' => $stored ? __( 'Yes', 'projectsfile-restaurant-ordering' ) : __( 'No', 'projectsfile-restaurant-ordering' ),
			'money'  => Money::from_minor( (int) $stored )->format(),
			'time'   => \ProjectsFile\Support\Dates::display_minutes( (int) $stored ),
			'select' => (string) ( ( (array) ( $this->options['choices'] ?? array() ) )[ (string) $stored ] ?? $stored ),
			default  => (string) $stored,
		};
	}

	/**
	 * Whether a value is acceptable.
	 *
	 * @param mixed $value Sanitised value.
	 * @return true|string True, or the reason it was rejected.
	 */
	public function validate( mixed $value ): bool|string {
		if ( ! empty( $this->options['required'] ) ) {
			$empty = is_array( $value ) ? empty( $value ) : ( '' === trim( (string) $value ) );

			if ( $empty ) {
				return sprintf(
					/* translators: %s: field label. */
					__( '%s is required.', 'projectsfile-restaurant-ordering' ),
					$this->label
				);
			}
		}

		if ( 'email' === $this->type && '' !== (string) $value && ! is_email( (string) $value ) ) {
			return sprintf(
				/* translators: %s: field label. */
				__( '%s must be a valid email address.', 'projectsfile-restaurant-ordering' ),
				$this->label
			);
		}

		// Prices, fees and limits are never negative: that would be a hidden discount.
		if ( 'money' === $this->type && is_numeric( $value ) && $value < 0 ) {
			return sprintf(
				/* translators: %s: field label. */
				__( '%s cannot be negative.', 'projectsfile-restaurant-ordering' ),
				$this->label
			);
		}

		if ( isset( $this->options['min'] ) && is_numeric( $value ) && $value < $this->options['min'] ) {
			return sprintf(
				/* translators: 1: field label, 2: minimum value. */
				__( '%1$s cannot be below %2$s.', 'projectsfile-restaurant-ordering' ),
				$this->label,
				$this->options['min']
			);
		}

		if ( isset( $this->options['max'] ) && is_numeric( $value ) && $value > $this->options['max'] ) {
			return sprintf(
				/* translators: 1: field label, 2: maximum value. */
				__( '%1$s cannot be above %2$s.', 'projectsfile-restaurant-ordering' ),
				$this->label,
				$this->options['max']
			);
		}

		return true;
	}

	/**
	 * The default for a new record.
	 *
	 * @return mixed
	 */
	public function default(): mixed {
		if ( array_key_exists( 'default', $this->options ) ) {
			return $this->options['default'];
		}

		return match ( $this->type ) {
			'toggle'  => false,
			'number', 'money', 'select_id' => 0,
			'decimal' => 0.0,
			'weekdays', 'multiselect', 'json' => array(),
			default   => '',
		};
	}

	/**
	 * The shape handed to the JavaScript form builder.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array_merge(
			array(
				'key'     => $this->key,
				'type'    => $this->type,
				'label'   => $this->label,
				'default' => $this->default(),
			),
			$this->options
		);
	}
}
