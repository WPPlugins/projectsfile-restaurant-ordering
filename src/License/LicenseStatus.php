<?php
/**
 * License status value object.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\License;

use ProjectsFile\Support\Dates;
use JsonSerializable;

defined( 'ABSPATH' ) || exit;

/**
 * An immutable snapshot of what a license entitles this site to.
 *
 * Produced by a driver, cached by the manager, and read by every feature
 * gate. Nothing else in the plugin talks to a license server.
 */
final class LicenseStatus implements JsonSerializable {

	/** No key has ever been entered. */
	public const STATE_INACTIVE = 'inactive';

	/** Key accepted, within its term. */
	public const STATE_ACTIVE = 'active';

	/** Key was valid; its term has ended. */
	public const STATE_EXPIRED = 'expired';

	/** Key exists but this domain is not one of its activations. */
	public const STATE_NOT_ACTIVATED = 'not_activated';

	/** Activation limit reached on other domains. */
	public const STATE_LIMIT_REACHED = 'limit_reached';

	/** Key was revoked, refunded or disabled at the store. */
	public const STATE_REVOKED = 'revoked';

	/** The server said no, for a reason we do not model. */
	public const STATE_INVALID = 'invalid';

	/** The server could not be reached; cached entitlements still apply. */
	public const STATE_UNREACHABLE = 'unreachable';

	/** Entitlement tier: the free feature set. */
	public const TIER_CORE = 'core';

	/** Entitlement tier: everything. */
	public const TIER_PRO = 'pro';

	/**
	 * One of the `STATE_*` constants.
	 *
	 * @var string
	 */
	private string $state;

	/**
	 * One of the `TIER_*` constants.
	 *
	 * @var string
	 */
	private string $tier;

	/**
	 * Expiry as a UTC MySQL datetime, or null for a perpetual license.
	 *
	 * @var string|null
	 */
	private ?string $expires_at;

	/**
	 * Human-readable explanation from the server, if any.
	 *
	 * @var string
	 */
	private string $message;

	/**
	 * Additional server-supplied detail.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta;

	/**
	 * Constructor.
	 *
	 * @param string               $state      One of the `STATE_*` constants.
	 * @param string               $tier       One of the `TIER_*` constants.
	 * @param string|null          $expires_at UTC MySQL datetime, or null.
	 * @param string               $message    Server message.
	 * @param array<string, mixed> $meta       Extra detail.
	 */
	public function __construct(
		string $state = self::STATE_INACTIVE,
		string $tier = self::TIER_CORE,
		?string $expires_at = null,
		string $message = '',
		array $meta = array()
	) {
		$this->state      = $state;
		$this->tier       = $tier;
		$this->expires_at = $expires_at;
		$this->message    = $message;
		$this->meta       = $meta;
	}

	/**
	 * A status representing "no license entered".
	 *
	 * @return self
	 */
	public static function inactive(): self {
		return new self( self::STATE_INACTIVE, self::TIER_CORE );
	}

	/**
	 * A failure status.
	 *
	 * @param string               $state   One of the `STATE_*` constants.
	 * @param string               $message Explanation for the admin.
	 * @param array<string, mixed> $meta    Extra detail.
	 * @return self
	 */
	public static function failure( string $state, string $message = '', array $meta = array() ): self {
		return new self( $state, self::TIER_CORE, null, $message, $meta );
	}

	/**
	 * Rebuild from the cached array form.
	 *
	 * @param array<string, mixed> $data Previously serialised status.
	 * @return self
	 */
	public static function from_array( array $data ): self {
		return new self(
			(string) ( $data['state'] ?? self::STATE_INACTIVE ),
			(string) ( $data['tier'] ?? self::TIER_CORE ),
			isset( $data['expires_at'] ) && is_string( $data['expires_at'] ) && '' !== $data['expires_at']
				? $data['expires_at']
				: null,
			(string) ( $data['message'] ?? '' ),
			is_array( $data['meta'] ?? null ) ? $data['meta'] : array()
		);
	}

	/**
	 * The raw state.
	 *
	 * @return string
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * The entitlement tier, after expiry is taken into account.
	 *
	 * @return string
	 */
	public function tier(): string {
		return $this->has_expired() ? self::TIER_CORE : $this->tier;
	}

	/**
	 * Expiry as a UTC MySQL datetime, or null for perpetual.
	 *
	 * @return string|null
	 */
	public function expires_at(): ?string {
		return $this->expires_at;
	}

	/**
	 * Server message.
	 *
	 * @return string
	 */
	public function message(): string {
		return $this->message;
	}

	/**
	 * Extra server-supplied detail.
	 *
	 * @return array<string, mixed>
	 */
	public function meta(): array {
		return $this->meta;
	}

	/**
	 * One value from the meta bag.
	 *
	 * @param string $key     Meta key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function get( string $key, mixed $default = null ): mixed {
		return $this->meta[ $key ] ?? $default;
	}

	/**
	 * Whether pro features should be unlocked right now.
	 *
	 * `STATE_UNREACHABLE` counts as valid on purpose. A restaurant must not
	 * lose its kitchen display because the licensing server had an outage
	 * during Friday service. The manager enforces a grace window around this.
	 *
	 * @return bool
	 */
	public function is_valid(): bool {
		if ( $this->has_expired() ) {
			return false;
		}

		return in_array( $this->state, array( self::STATE_ACTIVE, self::STATE_UNREACHABLE ), true );
	}

	/**
	 * Whether the term has ended.
	 *
	 * @return bool
	 */
	public function has_expired(): bool {
		if ( self::STATE_EXPIRED === $this->state ) {
			return true;
		}

		if ( null === $this->expires_at ) {
			return false;
		}

		$expiry = Dates::parse_utc( $this->expires_at );

		return null !== $expiry && $expiry->getTimestamp() < time();
	}

	/**
	 * Whether the license is inside the renewal-reminder window.
	 *
	 * @param int $days How many days ahead counts as "soon".
	 * @return bool
	 */
	public function expires_soon( int $days = 14 ): bool {
		if ( null === $this->expires_at || $this->has_expired() ) {
			return false;
		}

		$expiry = Dates::parse_utc( $this->expires_at );

		if ( null === $expiry ) {
			return false;
		}

		return $expiry->getTimestamp() < ( time() + ( $days * DAY_IN_SECONDS ) );
	}

	/**
	 * Whole days until expiry. Negative once expired.
	 *
	 * @return int|null Null for a perpetual license.
	 */
	public function days_remaining(): ?int {
		if ( null === $this->expires_at ) {
			return null;
		}

		$expiry = Dates::parse_utc( $this->expires_at );

		if ( null === $expiry ) {
			return null;
		}

		return (int) floor( ( $expiry->getTimestamp() - time() ) / DAY_IN_SECONDS );
	}

	/**
	 * A short, translated label for the admin badge.
	 *
	 * @return string
	 */
	public function label(): string {
		if ( $this->has_expired() ) {
			return __( 'Expired', 'projectsfile-restaurant-ordering' );
		}

		return match ( $this->state ) {
			self::STATE_ACTIVE        => __( 'Active', 'projectsfile-restaurant-ordering' ),
			self::STATE_EXPIRED       => __( 'Expired', 'projectsfile-restaurant-ordering' ),
			self::STATE_NOT_ACTIVATED => __( 'Not activated on this site', 'projectsfile-restaurant-ordering' ),
			self::STATE_LIMIT_REACHED => __( 'Activation limit reached', 'projectsfile-restaurant-ordering' ),
			self::STATE_REVOKED       => __( 'Revoked', 'projectsfile-restaurant-ordering' ),
			self::STATE_INVALID       => __( 'Invalid', 'projectsfile-restaurant-ordering' ),
			self::STATE_UNREACHABLE   => __( 'Cannot reach license server', 'projectsfile-restaurant-ordering' ),
			default                   => __( 'Not activated', 'projectsfile-restaurant-ordering' ),
		};
	}

	/**
	 * A tone for the admin badge: `success`, `warning`, `danger` or `neutral`.
	 *
	 * @return string
	 */
	public function tone(): string {
		if ( $this->has_expired() ) {
			return 'danger';
		}

		return match ( $this->state ) {
			self::STATE_ACTIVE      => $this->expires_soon() ? 'warning' : 'success',
			self::STATE_UNREACHABLE => 'warning',
			self::STATE_INACTIVE    => 'neutral',
			default                 => 'danger',
		};
	}

	/**
	 * Array form for caching.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'state'      => $this->state,
			'tier'       => $this->tier,
			'expires_at' => $this->expires_at,
			'message'    => $this->message,
			'meta'       => $this->meta,
		);
	}

	/**
	 * JSON form for the admin UI, with the derived flags pre-computed.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array_merge(
			$this->to_array(),
			array(
				'is_valid'        => $this->is_valid(),
				'has_expired'     => $this->has_expired(),
				'expires_soon'    => $this->expires_soon(),
				'days_remaining'  => $this->days_remaining(),
				'label'           => $this->label(),
				'tone'            => $this->tone(),
				'effective_tier'  => $this->tier(),
			)
		);
	}
}
