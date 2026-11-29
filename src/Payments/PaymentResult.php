<?php
/**
 * Payment result value object.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * The outcome of a payment attempt.
 *
 * Three outcomes, not two. "Pending" is its own state because a bank
 * transfer, a cash order and a 3-D Secure redirect are all legitimately
 * neither success nor failure at the moment the call returns, and collapsing
 * them into a boolean is how orders end up either double-charged or lost.
 */
final class PaymentResult {

	/** Money is captured. */
	public const SUCCESS = 'success';

	/** Awaiting something: a redirect, a transfer, or the customer's cash. */
	public const PENDING = 'pending';

	/** Declined or errored. */
	public const FAILURE = 'failure';

	/**
	 * One of the class constants.
	 *
	 * @var string
	 */
	private string $status;

	/**
	 * Gateway transaction reference.
	 *
	 * @var string
	 */
	private string $transaction_id;

	/**
	 * Message shown to the customer.
	 *
	 * @var string
	 */
	private string $message;

	/**
	 * URL the customer must be sent to, if any.
	 *
	 * @var string
	 */
	private string $redirect_url;

	/**
	 * Raw gateway payload, for the audit trail.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Constructor.
	 *
	 * @param string               $status         One of the class constants.
	 * @param string               $transaction_id Gateway reference.
	 * @param string               $message        Customer-facing message.
	 * @param string               $redirect_url   Redirect target.
	 * @param array<string, mixed> $data           Raw payload.
	 */
	public function __construct(
		string $status = self::PENDING,
		string $transaction_id = '',
		string $message = '',
		string $redirect_url = '',
		array $data = array()
	) {
		$this->status         = $status;
		$this->transaction_id = $transaction_id;
		$this->message        = $message;
		$this->redirect_url   = $redirect_url;
		$this->data           = $data;
	}

	/**
	 * A captured payment.
	 *
	 * @param string               $transaction_id Gateway reference.
	 * @param array<string, mixed> $data           Raw payload.
	 * @return self
	 */
	public static function success( string $transaction_id = '', array $data = array() ): self {
		return new self( self::SUCCESS, $transaction_id, '', '', $data );
	}

	/**
	 * A payment awaiting something.
	 *
	 * @param string               $message      Customer-facing message.
	 * @param string               $redirect_url Redirect target.
	 * @param array<string, mixed> $data         Raw payload.
	 * @return self
	 */
	public static function pending( string $message = '', string $redirect_url = '', array $data = array() ): self {
		return new self( self::PENDING, '', $message, $redirect_url, $data );
	}

	/**
	 * A declined or errored payment.
	 *
	 * @param string               $message Customer-facing message.
	 * @param array<string, mixed> $data    Raw payload.
	 * @return self
	 */
	public static function failure( string $message, array $data = array() ): self {
		return new self( self::FAILURE, '', $message, '', $data );
	}

	/**
	 * The outcome.
	 *
	 * @return string
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Whether money was captured.
	 *
	 * @return bool
	 */
	public function is_success(): bool {
		return self::SUCCESS === $this->status;
	}

	/**
	 * Whether the attempt is still open.
	 *
	 * @return bool
	 */
	public function is_pending(): bool {
		return self::PENDING === $this->status;
	}

	/**
	 * Whether the attempt failed.
	 *
	 * @return bool
	 */
	public function is_failure(): bool {
		return self::FAILURE === $this->status;
	}

	/**
	 * Gateway transaction reference.
	 *
	 * @return string
	 */
	public function transaction_id(): string {
		return $this->transaction_id;
	}

	/**
	 * Customer-facing message.
	 *
	 * @return string
	 */
	public function message(): string {
		return $this->message;
	}

	/**
	 * Redirect target, if the customer must leave the site.
	 *
	 * @return string
	 */
	public function redirect_url(): string {
		return $this->redirect_url;
	}

	/**
	 * Raw gateway payload.
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		return $this->data;
	}
}
