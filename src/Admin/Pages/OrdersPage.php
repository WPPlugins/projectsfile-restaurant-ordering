<?php
/**
 * Orders screen.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Pages;

use ProjectsFile\Admin\Layout;
use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Domain\Order\OrderRepository;
use ProjectsFile\Domain\Order\OrderStatus;
use ProjectsFile\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * The order list, and the single-order view.
 *
 * Both live on one screen because staff move between them constantly during
 * service; a separate edit screen with its own page load is friction nobody
 * has time for at 8pm.
 */
final class OrdersPage extends AbstractPage {

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Constructor.
	 *
	 * @param OrderRepository $orders Orders.
	 */
	public function __construct( OrderRepository $orders ) {
		$this->orders = $orders;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'projectsfile-orders';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function page_title(): string {
		$id = (int) $this->query( 'order' );

		if ( $id > 0 ) {
			$order = $this->orders->find_order( $id );

			if ( null !== $order ) {
				return sprintf(
					/* translators: %s: order number. */
					__( 'Order %s', 'projectsfile-restaurant-ordering' ),
					$order->number()
				);
			}
		}

		return __( 'Orders', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function menu_title(): string {
		return __( 'Orders', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function capability(): string {
		return 'projectsfile_view_orders';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_projectsfile_order_action', array( $this, 'handle_post' ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function tabs(): array {
		if ( (int) $this->query( 'order' ) > 0 ) {
			return array();
		}

		$counts  = $this->orders->status_counts();
		$current = $this->query( 'status' );

		$tabs = array(
			array(
				'label'  => __( 'All', 'projectsfile-restaurant-ordering' ),
				'url'    => $this->url(),
				'active' => '' === $current,
				'count'  => array_sum( $counts ),
			),
		);

		foreach ( array( OrderStatus::PENDING, OrderStatus::CONFIRMED, OrderStatus::PREPARING, OrderStatus::READY, OrderStatus::OUT_FOR_DELIVERY, OrderStatus::COMPLETED, OrderStatus::CANCELLED ) as $status ) {
			$tabs[] = array(
				'label'  => OrderStatus::label( $status ),
				'url'    => $this->url( array( 'status' => $status ) ),
				'active' => $status === $current,
				'count'  => $counts[ $status ] ?? 0,
			);
		}

		return $tabs;
	}

	/**
	 * Handle a status change or a note.
	 *
	 * @return void
	 */
	public function handle_post(): void {
		if ( ! current_user_can( 'projectsfile_edit_orders' ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change orders.', 'projectsfile-restaurant-ordering' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'projectsfile_order_action' );

		$order_id = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
		$action   = isset( $_POST['projectsfile_action'] ) ? sanitize_key( wp_unslash( $_POST['projectsfile_action'] ) ) : '';

		$notice = '';
		$tone   = 'success';

		if ( 'transition' === $action ) {
			$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
			$result = $this->orders->transition( $order_id, $status, array( 'context' => 'admin' ) );

			if ( is_wp_error( $result ) ) {
				$tone   = 'error';
				$notice = $result->get_error_message();
			} else {
				$notice = sprintf(
					/* translators: %s: status label. */
					__( 'Order moved to %s.', 'projectsfile-restaurant-ordering' ),
					OrderStatus::label( $status )
				);
			}
		} elseif ( 'note' === $action ) {
			$content = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';

			if ( '' !== $content ) {
				$this->orders->add_note(
					$order_id,
					$content,
					'internal',
					! empty( $_POST['notify_customer'] )
				);

				$notice = __( 'Note added.', 'projectsfile-restaurant-ordering' );
			}
		}

		$redirect = $this->url( array( 'order' => $order_id ) );

		if ( '' !== $notice ) {
			$redirect = add_query_arg(
				array(
					'projectsfile_notice' => rawurlencode( $notice ),
					'projectsfile_tone'   => $tone,
				),
				$redirect
			);
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function render(): void {
		$message = $this->query( 'projectsfile_notice' );

		if ( '' !== $message ) {
			Layout::notice(
				esc_html( rawurldecode( $message ) ),
				'error' === $this->query( 'projectsfile_tone' ) ? 'danger' : 'success'
			);
		}

		$id = (int) $this->query( 'order' );

		if ( $id > 0 ) {
			$this->render_single( $id );

			return;
		}

		$this->render_list();
	}

	/**
	 * The filtered order list.
	 *
	 * @return void
	 */
	private function render_list(): void {
		$page = max( 1, (int) $this->query( 'paged', '1' ) );

		$result = $this->orders->search(
			array(
				'status'   => $this->query( 'status' ),
				'search'   => $this->query( 's' ),
				'per_page' => 25,
				'page'     => $page,
			)
		);

		Layout::card_open();
		?>
		<form method="get" class="projectsfile-row" style="margin-bottom:16px">
			<input type="hidden" name="page" value="<?php echo esc_attr( $this->slug() ); ?>">
			<?php if ( '' !== $this->query( 'status' ) ) : ?>
				<input type="hidden" name="status" value="<?php echo esc_attr( $this->query( 'status' ) ); ?>">
			<?php endif; ?>
			<input
				type="search"
				name="s"
				value="<?php echo esc_attr( $this->query( 's' ) ); ?>"
				placeholder="<?php esc_attr_e( 'Order number, name, email or phone', 'projectsfile-restaurant-ordering' ); ?>"
				style="min-width:320px;height:34px;padding:6px 10px;border-radius:6px;border:1px solid var(--df-border-strong)"
			>
			<button type="submit" class="projectsfile-button projectsfile-button--secondary">
				<?php esc_html_e( 'Search', 'projectsfile-restaurant-ordering' ); ?>
			</button>
		</form>
		<?php

		if ( empty( $result['orders'] ) ) {
			Layout::empty_state(
				__( 'No orders here yet', 'projectsfile-restaurant-ordering' ),
				__( 'Orders appear the moment a customer checks out. Try clearing the filters above.', 'projectsfile-restaurant-ordering' )
			);

			Layout::card_close();

			return;
		}

		echo '<div class="projectsfile-table-wrap"><table class="projectsfile-table"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Order', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'Placed', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'Service', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'Status', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'Payment', 'projectsfile-restaurant-ordering' ) );
		printf( '<th class="projectsfile-table__numeric">%s</th>', esc_html__( 'Total', 'projectsfile-restaurant-ordering' ) );
		echo '</tr></thead><tbody>';

		foreach ( $result['orders'] as $order ) {
			echo '<tr>';

			printf(
				'<td><a class="projectsfile-table__primary" href="%1$s">%2$s</a><span class="projectsfile-table__meta">%3$s</span></td>',
				esc_url( $this->url( array( 'order' => $order->id() ) ) ),
				esc_html( $order->number() ),
				esc_html( $order->customer_name() ?: __( 'Guest', 'projectsfile-restaurant-ordering' ) )
			);

			printf(
				'<td><span class="projectsfile-nowrap">%1$s</span><span class="projectsfile-table__meta">%2$s</span></td>',
				esc_html( Dates::display( $order->placed_at(), 'time' ) ),
				esc_html( Dates::display( $order->placed_at(), 'date' ) )
			);

			printf( '<td>%s</td>', esc_html( $order->service_label() ) );

			echo '<td>';
			Layout::pill( $order->status_label(), OrderStatus::tone( $order->status() ) );
			echo '</td><td>';
			Layout::pill(
				$order->is_paid() ? __( 'Paid', 'projectsfile-restaurant-ordering' ) : __( 'Unpaid', 'projectsfile-restaurant-ordering' ),
				$order->is_paid() ? 'success' : 'warning'
			);
			echo '</td>';

			printf( '<td class="projectsfile-table__numeric">%s</td>', esc_html( $order->total()->format() ) );

			echo '</tr>';
		}

		echo '</tbody></table></div>';

		$this->render_pagination( $result['total'], $page, 25 );

		Layout::card_close();
	}

	/**
	 * Pagination links.
	 *
	 * @param int $total    Total rows.
	 * @param int $page     Current page.
	 * @param int $per_page Rows per page.
	 * @return void
	 */
	private function render_pagination( int $total, int $page, int $per_page ): void {
		$pages = (int) ceil( $total / max( 1, $per_page ) );

		if ( $pages < 2 ) {
			return;
		}

		echo '<div class="projectsfile-row projectsfile-row--end projectsfile-mt-4">';

		printf(
			'<span class="projectsfile-subtle">%s</span>',
			esc_html(
				sprintf(
					/* translators: 1: current page, 2: total pages, 3: total orders. */
					__( 'Page %1$d of %2$d — %3$s orders', 'projectsfile-restaurant-ordering' ),
					$page,
					$pages,
					number_format_i18n( $total )
				)
			)
		);

		if ( $page > 1 ) {
			printf(
				'<a class="projectsfile-button projectsfile-button--secondary" href="%1$s">%2$s</a>',
				esc_url( $this->url( array( 'paged' => $page - 1, 'status' => $this->query( 'status' ) ) ) ),
				esc_html__( 'Previous', 'projectsfile-restaurant-ordering' )
			);
		}

		if ( $page < $pages ) {
			printf(
				'<a class="projectsfile-button projectsfile-button--secondary" href="%1$s">%2$s</a>',
				esc_url( $this->url( array( 'paged' => $page + 1, 'status' => $this->query( 'status' ) ) ) ),
				esc_html__( 'Next', 'projectsfile-restaurant-ordering' )
			);
		}

		echo '</div>';
	}

	/**
	 * A single order.
	 *
	 * @param int $id Order ID.
	 * @return void
	 */
	private function render_single( int $id ): void {
		$order = $this->orders->find_order( $id );

		if ( null === $order ) {
			Layout::card_open();
			Layout::empty_state(
				__( 'Order not found', 'projectsfile-restaurant-ordering' ),
				__( 'It may have been deleted.', 'projectsfile-restaurant-ordering' ),
				__( 'Back to orders', 'projectsfile-restaurant-ordering' ),
				$this->url()
			);
			Layout::card_close();

			return;
		}

		printf(
			'<p><a class="projectsfile-button projectsfile-button--ghost" href="%1$s">&larr; %2$s</a></p>',
			esc_url( $this->url() ),
			esc_html__( 'All orders', 'projectsfile-restaurant-ordering' )
		);

		$this->render_actions( $order );

		echo '<div class="projectsfile-grid projectsfile-grid--halves">';
		$this->render_items( $order );
		$this->render_details( $order );
		echo '</div>';

		$this->render_timeline( $order );
	}

	/**
	 * Status action buttons.
	 *
	 * @param Order $order The order.
	 * @return void
	 */
	private function render_actions( Order $order ): void {
		$next = OrderStatus::allowed_transitions( $order->status(), $order->service_type() );

		if ( empty( $next ) ) {
			return;
		}

		Layout::card_open( __( 'Move this order on', 'projectsfile-restaurant-ordering' ) );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="projectsfile-row">
			<?php wp_nonce_field( 'projectsfile_order_action' ); ?>
			<input type="hidden" name="action" value="projectsfile_order_action">
			<input type="hidden" name="projectsfile_action" value="transition">
			<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->id() ); ?>">

			<?php foreach ( $next as $index => $status ) : ?>
				<button
					type="submit"
					name="status"
					value="<?php echo esc_attr( $status ); ?>"
					class="projectsfile-button projectsfile-button--<?php echo 0 === $index ? 'primary' : 'secondary'; ?>"
				>
					<?php echo esc_html( OrderStatus::label( $status ) ); ?>
				</button>
			<?php endforeach; ?>
		</form>
		<?php
		Layout::card_close();
	}

	/**
	 * The line items and totals.
	 *
	 * @param Order $order The order.
	 * @return void
	 */
	private function render_items( Order $order ): void {
		Layout::card_open( __( 'Items', 'projectsfile-restaurant-ordering' ) );

		echo '<div class="projectsfile-table-wrap"><table class="projectsfile-table"><tbody>';

		foreach ( $order->items() as $item ) {
			echo '<tr><td>';

			printf(
				'<strong>%1$s × %2$s</strong>',
				esc_html( $item->quantity_label() ),
				esc_html( $item->name() )
			);

			$mods = $item->modifier_summary();

			if ( '' !== $mods ) {
				printf( '<span class="projectsfile-table__meta">%s</span>', esc_html( $mods ) );
			}

			if ( '' !== $item->notes() ) {
				printf(
					'<span class="projectsfile-table__meta"><em>%s</em></span>',
					esc_html( $item->notes() )
				);
			}

			printf(
				'</td><td class="projectsfile-table__numeric">%s</td></tr>',
				esc_html( $item->total()->format() )
			);
		}

		$rows = array(
			array( __( 'Subtotal', 'projectsfile-restaurant-ordering' ), $order->subtotal() ),
			array( __( 'Discount', 'projectsfile-restaurant-ordering' ), $order->discount_total()->negate() ),
			array( __( 'Delivery', 'projectsfile-restaurant-ordering' ), $order->delivery_total() ),
			array( __( 'Service fee', 'projectsfile-restaurant-ordering' ), $order->service_fee_total() ),
			array( __( 'Tip', 'projectsfile-restaurant-ordering' ), $order->tip_total() ),
			array( __( 'Tax', 'projectsfile-restaurant-ordering' ), $order->tax_total() ),
		);

		foreach ( $rows as $row ) {
			if ( $row[1]->is_zero() ) {
				continue;
			}

			printf(
				'<tr><td class="projectsfile-muted">%1$s</td><td class="projectsfile-table__numeric">%2$s</td></tr>',
				esc_html( (string) $row[0] ),
				esc_html( $row[1]->format() )
			);
		}

		printf(
			'<tr><td><strong>%1$s</strong></td><td class="projectsfile-table__numeric"><strong>%2$s</strong></td></tr>',
			esc_html__( 'Total', 'projectsfile-restaurant-ordering' ),
			esc_html( $order->total()->format() )
		);

		echo '</tbody></table></div>';

		Layout::card_close();
	}

	/**
	 * Customer and fulfilment detail.
	 *
	 * @param Order $order The order.
	 * @return void
	 */
	private function render_details( Order $order ): void {
		Layout::card_open( __( 'Details', 'projectsfile-restaurant-ordering' ) );

		echo '<dl class="projectsfile-kv">';

		$pairs = array(
			__( 'Customer', 'projectsfile-restaurant-ordering' ) => $order->customer_name() ?: __( 'Guest', 'projectsfile-restaurant-ordering' ),
			__( 'Email', 'projectsfile-restaurant-ordering' )    => $order->customer_email(),
			__( 'Phone', 'projectsfile-restaurant-ordering' )    => $order->customer_phone(),
			__( 'Service', 'projectsfile-restaurant-ordering' )  => $order->service_label(),
			__( 'Placed', 'projectsfile-restaurant-ordering' )   => Dates::display( $order->placed_at() ),
			__( 'Wanted', 'projectsfile-restaurant-ordering' )   => $order->is_asap()
				? __( 'As soon as possible', 'projectsfile-restaurant-ordering' )
				: Dates::display( $order->scheduled_for() ),
			__( 'Payment', 'projectsfile-restaurant-ordering' )  => $order->payment_method() ?: __( 'Not recorded', 'projectsfile-restaurant-ordering' ),
			__( 'Source', 'projectsfile-restaurant-ordering' )   => $order->source(),
		);

		if ( 'delivery' === $order->service_type() ) {
			$pairs[ __( 'Address', 'projectsfile-restaurant-ordering' ) ] = $order->address_line();
		}

		foreach ( $pairs as $label => $value ) {
			if ( '' === trim( (string) $value ) ) {
				continue;
			}

			printf(
				'<dt>%1$s</dt><dd>%2$s</dd>',
				esc_html( (string) $label ),
				esc_html( (string) $value )
			);
		}

		echo '</dl>';

		if ( '' !== $order->customer_note() ) {
			Layout::notice(
				sprintf(
					'<strong>%1$s</strong><br>%2$s',
					esc_html__( 'Customer note', 'projectsfile-restaurant-ordering' ),
					esc_html( $order->customer_note() )
				),
				'warning'
			);
		}

		Layout::card_close();
	}

	/**
	 * The status history and notes.
	 *
	 * @param Order $order The order.
	 * @return void
	 */
	private function render_timeline( Order $order ): void {
		Layout::card_open( __( 'Timeline', 'projectsfile-restaurant-ordering' ) );

		$history = $this->orders->history_for( $order->id() );
		$notes   = $this->orders->notes_for( $order->id() );

		$events = array();

		foreach ( $history as $entry ) {
			$events[] = array(
				'time'  => (string) $entry['created_at'],
				'label' => '' === $entry['from_status']
					? __( 'Order placed', 'projectsfile-restaurant-ordering' )
					: sprintf(
						/* translators: 1: previous status, 2: new status. */
						__( '%1$s → %2$s', 'projectsfile-restaurant-ordering' ),
						OrderStatus::label( (string) $entry['from_status'] ),
						OrderStatus::label( (string) $entry['to_status'] )
					),
				'who'   => (string) $entry['changed_by_name'],
			);
		}

		foreach ( $notes as $note ) {
			$events[] = array(
				'time'  => (string) $note['created_at'],
				'label' => (string) $note['content'],
				'who'   => (string) $note['author_name'],
			);
		}

		usort( $events, static fn( array $a, array $b ): int => strcmp( $a['time'], $b['time'] ) );

		if ( ! empty( $events ) ) {
			echo '<div class="projectsfile-stack">';

			foreach ( $events as $event ) {
				printf(
					'<div><span class="projectsfile-subtle projectsfile-mono">%1$s</span> %2$s <span class="projectsfile-subtle">— %3$s</span></div>',
					esc_html( Dates::display( $event['time'], 'H:i' ) ),
					esc_html( $event['label'] ),
					esc_html( $event['who'] )
				);
			}

			echo '</div>';
		}

		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="projectsfile-mt-4">
			<?php wp_nonce_field( 'projectsfile_order_action' ); ?>
			<input type="hidden" name="action" value="projectsfile_order_action">
			<input type="hidden" name="projectsfile_action" value="note">
			<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->id() ); ?>">

			<label class="projectsfile-sr-only" for="projectsfile-order-note"><?php esc_html_e( 'Add a note', 'projectsfile-restaurant-ordering' ); ?></label>
			<textarea
				id="projectsfile-order-note"
				name="note"
				rows="2"
				style="width:100%;max-width:none;padding:8px 10px;border-radius:6px;border:1px solid var(--df-border-strong)"
				placeholder="<?php esc_attr_e( 'Add a note for the team…', 'projectsfile-restaurant-ordering' ); ?>"
			></textarea>

			<div class="projectsfile-row projectsfile-mt-4">
				<label class="projectsfile-choice">
					<input type="checkbox" name="notify_customer" value="1">
					<span><?php esc_html_e( 'Send this to the customer', 'projectsfile-restaurant-ordering' ); ?></span>
				</label>
				<button type="submit" class="projectsfile-button projectsfile-button--secondary">
					<?php esc_html_e( 'Add note', 'projectsfile-restaurant-ordering' ); ?>
				</button>
			</div>
		</form>
		<?php

		Layout::card_close();
	}
}
