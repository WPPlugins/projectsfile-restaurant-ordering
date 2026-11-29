<?php
/**
 * Notifications module.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Modules\Notifications;

use ProjectsFile\Database\Schema;
use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Domain\Order\OrderRepository;
use ProjectsFile\Domain\Order\OrderStatus;
use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Modules\AbstractModule;
use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Logger;
use ProjectsFile\Support\Template;
use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() and are never user input; every value goes through $wpdb->prepare().

/**
 * Tells people what is happening with their food.
 *
 * Everything is queued rather than sent inline. A slow SMTP server must
 * never make a customer wait on the thank-you page, and a transient failure
 * at 8pm has to be retried rather than lost. The queue is drained by cron
 * with exponential backoff.
 *
 * Email is core. SMS, WhatsApp and push are Pro channels that register
 * themselves against the same queue.
 */
final class Module extends AbstractModule {

	/**
	 * Maximum delivery attempts before a notification is abandoned.
	 */
	private const MAX_ATTEMPTS = 4;

	/**
	 * How many to send per cron run.
	 */
	private const BATCH_SIZE = 25;

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'notifications';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function name(): string {
		return __( 'Notifications', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Order confirmations and status updates by email, queued and retried so nothing is silently lost.', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function feature(): string {
		return 'email_notifications';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function boot(): void {
		$this->register_templates();

		add_action( 'projectsfile_order_created', array( $this, 'on_order_created' ) );
		add_action( 'projectsfile_order_status_changed', array( $this, 'on_status_changed' ), 10, 3 );
		add_action( 'projectsfile_process_notification_queue', array( $this, 'process_queue' ) );

	}

	/**
	 * Queue the confirmation and the staff alert.
	 *
	 * @param Order $order The new order.
	 * @return void
	 */
	public function on_order_created( Order $order ): void {
		if ( '' !== $order->customer_email() ) {
			$this->queue( 'email', 'order_placed', $order->id(), $order->customer_email() );
		}

		$settings = $this->resolve( Settings::class );

		foreach ( $this->admin_recipients( $settings ) as $recipient ) {
			$this->queue( 'email', 'admin_new_order', $order->id(), $recipient );
		}
	}

	/**
	 * Queue a status update for the customer.
	 *
	 * @param Order  $order The order.
	 * @param string $from  Previous status.
	 * @param string $to    New status.
	 * @return void
	 */
	public function on_status_changed( Order $order, string $from, string $to ): void {
		if ( '' === $order->customer_email() ) {
			return;
		}

		$settings = $this->resolve( Settings::class );
		$wanted   = $settings->list(
			'notifications.customer_emails',
			array( 'confirmed', 'ready', 'out_for_delivery', 'completed', 'cancelled' )
		);

		if ( ! in_array( $to, array_map( 'strval', $wanted ), true ) ) {
			return;
		}

		$this->queue( 'email', 'order_' . $to, $order->id(), $order->customer_email() );
	}

	/**
	 * Add a notification to the queue.
	 *
	 * @param string               $channel   `email`, `sms`, `whatsapp`, `push`, `print`.
	 * @param string               $event     Event key.
	 * @param int                  $order_id  Related order.
	 * @param string               $recipient Address, number or device.
	 * @param array<string, mixed> $payload   Extra data for the channel.
	 * @return int Queue row ID.
	 */
	public function queue( string $channel, string $event, int $order_id, string $recipient, array $payload = array() ): int {
		global $wpdb;

		/**
		 * Filter whether a notification should be queued at all.
		 *
		 * @since 1.0.0
		 *
		 * @param bool   $send      Whether to queue it.
		 * @param string $channel   The channel.
		 * @param string $event     The event key.
		 * @param int    $order_id  The order.
		 */
		if ( ! apply_filters( 'projectsfile_should_notify', true, $channel, $event, $order_id ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			Schema::table( 'notifications' ),
			array(
				'channel'      => $channel,
				'event'        => $event,
				'object_type'  => 'order',
				'object_id'    => $order_id,
				'recipient'    => $recipient,
				'payload'      => (string) wp_json_encode( $payload ),
				'status'       => 'queued',
				'scheduled_at' => Dates::now_utc()->format( Dates::MYSQL ),
				'created_at'   => Dates::now_utc()->format( Dates::MYSQL ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Send everything that is due.
	 *
	 * @return void
	 */
	public function process_queue(): void {
		global $wpdb;

		$table = Schema::table( 'notifications' );
		$now   = Dates::now_utc()->format( Dates::MYSQL );

		// A send whose PHP process died (timeout, crash) is left 'sending'
		// forever; hand it back after 15 minutes while attempts remain.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'retrying' WHERE status = 'sending' AND scheduled_at < %s AND attempts < %d",
				$table,
				Dates::now_utc()->modify( '-15 minutes' )->format( Dates::MYSQL ),
				self::MAX_ATTEMPTS
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE status IN ('queued', 'retrying') AND scheduled_at <= %s
				ORDER BY id ASC LIMIT %d",
				$table,
				$now,
				self::BATCH_SIZE
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$this->deliver( $row );
			}
		}
	}

	/**
	 * Attempt one delivery.
	 *
	 * @param array<string, mixed> $row Queue row.
	 * @return void
	 */
	private function deliver( array $row ): void {
		global $wpdb;

		$id       = (int) $row['id'];
		$attempts = (int) $row['attempts'] + 1;

		// Claim it first, so a second cron run cannot send the same thing twice.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$claimed = $wpdb->update(
			Schema::table( 'notifications' ),
			array(
				'status'       => 'sending',
				'attempts'     => $attempts,
				// Claim time, so a send that dies half-way can be picked up again.
				'scheduled_at' => Dates::now_utc()->format( Dates::MYSQL ),
			),
			array(
				'id'     => $id,
				'status' => (string) $row['status'],
			),
			array( '%s', '%d', '%s' ),
			array( '%d', '%s' )
		);

		if ( ! $claimed ) {
			return;
		}

		$sent  = false;
		$error = '';

		try {
			/**
			 * Filter delivery of one notification.
			 *
			 * Pro channels — SMS, WhatsApp, push, printing — hook here and
			 * return true once they have sent it.
			 *
			 * @since 1.0.0
			 *
			 * @param bool|null            $sent Null to let the core handler try.
			 * @param array<string, mixed> $row  The queue row.
			 */
			$handled = apply_filters( 'projectsfile_deliver_notification', null, $row );

			if ( is_bool( $handled ) ) {
				$sent = $handled;
			} elseif ( 'email' === $row['channel'] ) {
				$sent = $this->send_email( $row );
			} else {
				$error = sprintf( 'No handler for the "%s" channel.', (string) $row['channel'] );
			}
		} catch ( Throwable $e ) {
			$error = $e->getMessage();
		}

		if ( $sent ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				Schema::table( 'notifications' ),
				array(
					'status'  => 'sent',
					'sent_at' => Dates::now_utc()->format( Dates::MYSQL ),
				),
				array( 'id' => $id ),
				array( '%s', '%s' ),
				array( '%d' )
			);

			return;
		}

		$give_up = $attempts >= self::MAX_ATTEMPTS;

		// Back off 2, 8, 32 minutes rather than hammering a struggling server.
		$delay = (int) ( 2 * ( 4 ** ( $attempts - 1 ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Schema::table( 'notifications' ),
			array(
				'status'       => $give_up ? 'failed' : 'retrying',
				'last_error'   => $error,
				'scheduled_at' => Dates::now_utc()->modify( '+' . $delay . ' minutes' )->format( Dates::MYSQL ),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);

		if ( $give_up ) {
			$this->resolve( Logger::class )->error(
				'Notification abandoned after {attempts} attempts.',
				array(
					'attempts'  => $attempts,
					'channel'   => $row['channel'],
					'event'     => $row['event'],
					'object_id' => $row['object_id'],
					'error'     => $error,
				)
			);
		}
	}

	/**
	 * Send one email.
	 *
	 * @param array<string, mixed> $row Queue row.
	 * @return bool
	 */
	private function send_email( array $row ): bool {
		$order = $this->resolve( OrderRepository::class )->find_order( (int) $row['object_id'] );

		if ( null === $order ) {
			return false;
		}

		$event   = (string) $row['event'];
		$subject = $this->subject_for( $event, $order );

		$body = Template::render(
			'emails/' . str_replace( '_', '-', $event ) . '.php',
			array(
				'order'   => $order,
				'subject' => $subject,
			)
		);

		// Fall back to the generic status template for events with no bespoke one.
		if ( '' === trim( $body ) ) {
			$body = Template::render(
				'emails/order-status.php',
				array(
					'order'   => $order,
					'subject' => $subject,
				)
			);
		}

		if ( '' === trim( $body ) ) {
			return false;
		}

		// The sender override applies to this plugin's emails only, never to
		// the rest of the site's mail (password resets, shop receipts).
		add_filter( 'wp_mail_from', array( $this, 'mail_from' ) );
		add_filter( 'wp_mail_from_name', array( $this, 'mail_from_name' ) );

		$sent = wp_mail(
			(string) $row['recipient'],
			$subject,
			$body,
			array( 'Content-Type: text/html; charset=UTF-8' )
		);

		remove_filter( 'wp_mail_from', array( $this, 'mail_from' ) );
		remove_filter( 'wp_mail_from_name', array( $this, 'mail_from_name' ) );

		return $sent;
	}

	/**
	 * The subject line for an event.
	 *
	 * @param string $event Event key.
	 * @param Order  $order The order.
	 * @return string
	 */
	private function subject_for( string $event, Order $order ): string {
		$site = get_bloginfo( 'name' );

		$subjects = array(
			'order_placed'           => sprintf(
				/* translators: 1: order number, 2: site name. */
				__( 'Order %1$s confirmed — %2$s', 'projectsfile-restaurant-ordering' ),
				$order->number(),
				$site
			),
			'admin_new_order'        => sprintf(
				/* translators: 1: order number, 2: service type. */
				__( 'New %2$s order %1$s', 'projectsfile-restaurant-ordering' ),
				$order->number(),
				strtolower( $order->service_label() )
			),
			'order_confirmed'        => sprintf(
				/* translators: %s: order number. */
				__( 'We have started your order %s', 'projectsfile-restaurant-ordering' ),
				$order->number()
			),
			'order_ready'            => 'pickup' === $order->service_type()
				? sprintf(
					/* translators: %s: order number. */
					__( 'Order %s is ready to collect', 'projectsfile-restaurant-ordering' ),
					$order->number()
				)
				: sprintf(
					/* translators: %s: order number. */
					__( 'Order %s is ready', 'projectsfile-restaurant-ordering' ),
					$order->number()
				),
			'order_out_for_delivery' => sprintf(
				/* translators: %s: order number. */
				__( 'Order %s is on its way', 'projectsfile-restaurant-ordering' ),
				$order->number()
			),
			'order_completed'        => sprintf(
				/* translators: %s: order number. */
				__( 'Thanks for ordering — %s', 'projectsfile-restaurant-ordering' ),
				$order->number()
			),
			'order_cancelled'        => sprintf(
				/* translators: %s: order number. */
				__( 'Order %s was cancelled', 'projectsfile-restaurant-ordering' ),
				$order->number()
			),
		);

		/**
		 * Filter notification subject lines.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $subjects Event => subject.
		 * @param Order                 $order    The order.
		 */
		$subjects = (array) apply_filters( 'projectsfile_email_subjects', $subjects, $order );

		return $subjects[ $event ] ?? sprintf(
			/* translators: 1: order number, 2: status label. */
			__( 'Order %1$s — %2$s', 'projectsfile-restaurant-ordering' ),
			$order->number(),
			OrderStatus::customer_label( $order->status() )
		);
	}

	/**
	 * Staff addresses that receive new-order alerts.
	 *
	 * @param Settings $settings Settings.
	 * @return array<int, string>
	 */
	private function admin_recipients( Settings $settings ): array {
		$raw = $settings->string( 'notifications.admin_email', (string) get_option( 'admin_email' ) );

		$addresses = array_filter(
			array_map( 'trim', explode( ',', $raw ) ),
			static fn( string $address ): bool => is_email( $address ) !== false
		);

		return array_values( $addresses );
	}

	/**
	 * The from address for ProjectsFile Restaurant Ordering email.
	 *
	 * @param string $from Current from address.
	 * @return string
	 */
	public function mail_from( string $from ): string {
		$configured = $this->resolve( Settings::class )->string( 'notifications.from_email', '' );

		return is_email( $configured ) ? $configured : $from;
	}

	/**
	 * The from name for ProjectsFile Restaurant Ordering email.
	 *
	 * @param string $name Current from name.
	 * @return string
	 */
	public function mail_from_name( string $name ): string {
		$configured = $this->resolve( Settings::class )->string( 'notifications.from_name', '' );

		return '' !== $configured ? $configured : $name;
	}
}
