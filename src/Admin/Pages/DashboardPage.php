<?php
/**
 * Dashboard screen.
 *
 * @package ProjectsFile
 */

declare( strict_types=1 );

namespace ProjectsFile\Admin\Pages;

use ProjectsFile\Admin\Layout;
use ProjectsFile\Database\Installer;
use ProjectsFile\Database\Schema;
use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Domain\Order\OrderRepository;
use ProjectsFile\Domain\Order\OrderStatus;
use ProjectsFile\Frontend\StorefrontPages;
use ProjectsFile\License\Features;
use ProjectsFile\Plugin;
use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * The screen a manager leaves open during service.
 *
 * It answers the four questions someone running a restaurant actually asks
 * between covers: how much have we taken today, what is in the kitchen right
 * now, is anything late, and what needs a decision. Everything else is a
 * click away.
 */
final class DashboardPage extends AbstractPage {

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * The orders in service, loaded once per screen.
	 *
	 * @var array<int, Order>|null
	 */
	private ?array $queue = null;

	/**
	 * The orders in service.
	 *
	 * Both the live list and "Needs attention" read it; loading it twice
	 * fetched up to 200 orders and their items twice on every visit.
	 *
	 * @return array<int, Order>
	 */
	private function queue(): array {
		if ( null === $this->queue ) {
			$this->queue = $this->orders->kitchen_queue();
		}

		return $this->queue;
	}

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
		return 'projectsfile';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function page_title(): string {
		return __( 'Dashboard', 'projectsfile-restaurant-ordering' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function description(): string {
		return sprintf(
			/* translators: %s: today's date. */
			__( 'Service for %s', 'projectsfile-restaurant-ordering' ),
			Dates::display( Dates::now(), 'date' )
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<int, array<string, string>>
	 */
	public function header_actions(): array {
		$actions = array();

		if ( Features::enabled( 'kds' ) && self::can( 'projectsfile_view_kitchen' ) ) {
			$actions[] = array(
				'label' => __( 'Kitchen display', 'projectsfile-restaurant-ordering' ),
				'url'   => admin_url( 'admin.php?page=projectsfile-kitchen' ),
				'style' => 'secondary',
			);
		}

		if ( self::can( 'projectsfile_view_orders' ) ) {
			$actions[] = array(
				'label' => __( 'View orders', 'projectsfile-restaurant-ordering' ),
				'url'   => admin_url( 'admin.php?page=projectsfile-orders' ),
				'style' => 'primary',
			);
		}

		return $actions;
	}

	/**
	 * Whether the current user holds a capability (administrators hold all).
	 *
	 * @param string $cap Capability.
	 * @return bool
	 */
	private static function can( string $cap ): bool {
		return current_user_can( $cap ) || current_user_can( 'manage_options' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	public function render(): void {
		// Setting the restaurant up is for whoever can change its settings.
		if ( get_option( Installer::ONBOARDING_OPTION ) && self::can( 'projectsfile_manage_settings' ) ) {
			$this->render_onboarding();
		}

		// Takings and orders are for staff allowed to see orders. Staff
		// access may have removed that from a role; the dashboard must not
		// show what the Orders screen would refuse.
		if ( ! self::can( 'projectsfile_view_orders' ) ) {
			Layout::empty_state(
				__( 'Welcome', 'projectsfile-restaurant-ordering' ),
				__( 'The screens you work with are in the menu.', 'projectsfile-restaurant-ordering' )
			);
			return;
		}

		$this->render_stats();

		echo '<div class="projectsfile-grid projectsfile-grid--halves">';
		$this->render_live_orders();
		$this->render_needs_attention();
		echo '</div>';
	}

	/**
	 * First-run progress.
	 *
	 * A summary of the real checklist rather than a second copy of it: the
	 * count, a bar, and the next few things actually outstanding. The full
	 * list, with the detail for each step, lives on the Help screen.
	 *
	 * @return void
	 */
	private function render_onboarding(): void {
		$steps = Plugin::instance()->get( HelpPage::class )->setup_steps();
		$total = count( $steps );

		$outstanding = array_values(
			array_filter( $steps, static fn( array $step ): bool => empty( $step['done'] ) )
		);

		$done = $total - count( $outstanding );

		Layout::card_open(
			__( 'Get your restaurant online', 'projectsfile-restaurant-ordering' ),
			__( 'What is left before you can take a real order.', 'projectsfile-restaurant-ordering' )
		);

		$percent = $total > 0 ? (int) round( ( $done / $total ) * 100 ) : 0;
		?>
		<div class="projectsfile-progress">
			<div class="projectsfile-progress__meta">
				<strong class="projectsfile-progress__count">
					<?php
					printf(
						/* translators: 1: steps completed, 2: total steps. */
						esc_html__( '%1$d of %2$d done', 'projectsfile-restaurant-ordering' ),
						(int) $done,
						(int) $total
					);
					?>
				</strong>
				<span class="projectsfile-progress__percent"><?php echo esc_html( $percent . '%' ); ?></span>
			</div>

			<div
				class="projectsfile-progress__track"
				role="progressbar"
				aria-valuenow="<?php echo esc_attr( (string) $done ); ?>"
				aria-valuemin="0"
				aria-valuemax="<?php echo esc_attr( (string) $total ); ?>"
			>
				<span class="projectsfile-progress__fill" style="width:<?php echo esc_attr( (string) $percent ); ?>%"></span>
			</div>
		</div>
		<?php

		if ( empty( $outstanding ) ) {
			Layout::notice(
				esc_html__( 'Setup is complete. Place a test order yourself before you go live — it is the only way to know the whole chain works, including the confirmation email.', 'projectsfile-restaurant-ordering' ),
				'success'
			);
		} else {
			echo '<ul class="projectsfile-todo">';

			foreach ( array_slice( $outstanding, 0, 3 ) as $step ) {
				printf(
					'<li class="projectsfile-todo__item"><a href="%1$s">%2$s</a><span>%3$s</span></li>',
					esc_url( (string) $step['url'] ),
					esc_html( (string) $step['title'] ),
					esc_html( (string) $step['text'] )
				);
			}

			echo '</ul>';
		}

		echo '<div class="projectsfile-row">';

		// The one step that takes a single click gets a button of its own,
		// rather than waiting its turn in the list above.
		if ( ! empty( Plugin::instance()->get( StorefrontPages::class )->missing( true ) ) ) {
			printf(
				'<a class="projectsfile-button projectsfile-button--primary" href="%1$s">%2$s</a>',
				esc_url( SettingsPage::create_pages_url() ),
				esc_html__( 'Create my storefront pages', 'projectsfile-restaurant-ordering' )
			);
		}

		printf(
			'<a class="projectsfile-button projectsfile-button--secondary" href="%1$s">%2$s</a>
			<a class="projectsfile-button projectsfile-button--ghost" href="%3$s">%4$s</a>',
			esc_url( admin_url( 'admin.php?page=projectsfile-help' ) ),
			esc_html__( 'See the full checklist', 'projectsfile-restaurant-ordering' ),
			esc_url( wp_nonce_url( add_query_arg( 'projectsfile_dismiss_onboarding', '1' ), 'projectsfile_dismiss_onboarding' ) ),
			esc_html__( 'Hide this', 'projectsfile-restaurant-ordering' )
		);

		echo '</div>';

		Layout::card_close();
	}

	/**
	 * Today's headline numbers.
	 *
	 * @return void
	 */
	private function render_stats(): void {
		$today     = $this->totals_for_day( Dates::service_day() );
		$yesterday = $this->totals_for_day(
			Dates::service_day( Dates::now()->modify( '-1 day' ) )
		);

		$in_kitchen = $this->orders->count( array( 'status' => array( OrderStatus::CONFIRMED, OrderStatus::PREPARING ) ) );
		$awaiting   = $this->orders->count( array( 'status' => OrderStatus::PENDING ) );

		echo '<div class="projectsfile-grid projectsfile-grid--stats">';

		Layout::stat(
			__( 'Revenue today', 'projectsfile-restaurant-ordering' ),
			Money::from_minor( $today['revenue'] )->format(),
			$this->delta( $today['revenue'], $yesterday['revenue'] ),
			'success',
			__( 'Compared with yesterday', 'projectsfile-restaurant-ordering' )
		);

		Layout::stat(
			__( 'Orders today', 'projectsfile-restaurant-ordering' ),
			number_format_i18n( $today['count'] ),
			$this->delta( $today['count'], $yesterday['count'] ),
			'info'
		);

		Layout::stat(
			__( 'Average ticket', 'projectsfile-restaurant-ordering' ),
			$today['count'] > 0
				? Money::from_minor( (int) round( $today['revenue'] / $today['count'] ) )->format()
				: Money::zero()->format(),
			'',
			'neutral'
		);

		Layout::stat(
			__( 'In the kitchen', 'projectsfile-restaurant-ordering' ),
			number_format_i18n( $in_kitchen ),
			'',
			$in_kitchen > 0 ? 'warning' : 'neutral',
			$awaiting > 0
				/* translators: %d: number of orders. */
				? sprintf( _n( '%d awaiting acceptance', '%d awaiting acceptance', $awaiting, 'projectsfile-restaurant-ordering' ), $awaiting )
				: __( 'Nothing waiting', 'projectsfile-restaurant-ordering' )
		);

		echo '</div>';
	}

	/**
	 * The live order list.
	 *
	 * @return void
	 */
	private function render_live_orders(): void {
		$orders = $this->queue();

		Layout::card_open(
			__( 'Live orders', 'projectsfile-restaurant-ordering' ),
			__( 'Everything currently in service, soonest first.', 'projectsfile-restaurant-ordering' ),
			'projectsfile-card--live'
		);

		if ( empty( $orders ) ) {
			Layout::empty_state(
				__( 'Nothing in service', 'projectsfile-restaurant-ordering' ),
				__( 'New orders appear here the moment they are placed.', 'projectsfile-restaurant-ordering' )
			);

			Layout::card_close();

			return;
		}

		echo '<div class="projectsfile-table-wrap"><table class="projectsfile-table"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Order', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'Service', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'Due', 'projectsfile-restaurant-ordering' ) );
		printf( '<th>%s</th>', esc_html__( 'Status', 'projectsfile-restaurant-ordering' ) );
		printf( '<th class="projectsfile-table__numeric">%s</th>', esc_html__( 'Total', 'projectsfile-restaurant-ordering' ) );
		echo '</tr></thead><tbody>';

		foreach ( array_slice( $orders, 0, 12 ) as $order ) {
			$this->render_order_row( $order );
		}

		echo '</tbody></table></div>';

		Layout::card_close();
	}

	/**
	 * One row of the live order table.
	 *
	 * @param Order $order The order.
	 * @return void
	 */
	private function render_order_row( Order $order ): void {
		$url = admin_url( 'admin.php?page=projectsfile-orders&order=' . $order->id() );

		echo '<tr>';

		printf(
			'<td><a class="projectsfile-table__primary" href="%1$s">%2$s</a><span class="projectsfile-table__meta">%3$s</span></td>',
			esc_url( $url ),
			esc_html( $order->number() ),
			esc_html( $order->customer_name() )
		);

		printf( '<td>%s</td>', esc_html( $order->service_label() ) );

		$due = $order->minutes_until_due();

		echo '<td>';

		if ( null === $due ) {
			printf( '<span class="projectsfile-muted">%s</span>', esc_html__( 'ASAP', 'projectsfile-restaurant-ordering' ) );
		} elseif ( $due < 0 ) {
			printf(
				'<span class="projectsfile-pill projectsfile-pill--danger">%s</span>',
				esc_html(
					sprintf(
						/* translators: %d: number of minutes. */
						_n( '%d min late', '%d mins late', abs( $due ), 'projectsfile-restaurant-ordering' ),
						abs( $due )
					)
				)
			);
		} else {
			printf(
				'<span class="projectsfile-nowrap">%s</span>',
				esc_html(
					sprintf(
						/* translators: %d: number of minutes. */
						_n( 'in %d min', 'in %d mins', $due, 'projectsfile-restaurant-ordering' ),
						$due
					)
				)
			);
		}

		echo '</td><td>';
		Layout::pill( $order->status_label(), OrderStatus::tone( $order->status() ) );
		echo '</td>';

		printf(
			'<td class="projectsfile-table__numeric">%s</td>',
			esc_html( $order->total()->format() )
		);

		echo '</tr>';
	}

	/**
	 * Things that need a human decision.
	 *
	 * @return void
	 */
	private function render_needs_attention(): void {
		Layout::card_open( __( 'Needs attention', 'projectsfile-restaurant-ordering' ) );

		$items = array();

		$pending = $this->orders->search(
			array(
				'status'   => OrderStatus::PENDING,
				'per_page' => 5,
			)
		);

		foreach ( $pending['orders'] as $order ) {
			$items[] = array(
				'tone'  => 'warning',
				'label' => sprintf(
					/* translators: 1: order number, 2: customer name. */
					__( '%1$s from %2$s is waiting to be accepted', 'projectsfile-restaurant-ordering' ),
					$order->number(),
					$order->customer_name() ?: __( 'a guest', 'projectsfile-restaurant-ordering' )
				),
				'url'   => admin_url( 'admin.php?page=projectsfile-orders&order=' . $order->id() ),
			);
		}

		$late = array_filter(
			$this->queue(),
			static fn( Order $order ): bool => $order->is_late()
		);

		foreach ( array_slice( $late, 0, 5 ) as $order ) {
			$items[] = array(
				'tone'  => 'danger',
				'label' => sprintf(
					/* translators: 1: order number, 2: minutes late. */
					__( '%1$s is %2$d minutes past its promised time', 'projectsfile-restaurant-ordering' ),
					$order->number(),
					abs( (int) $order->minutes_until_due() )
				),
				'url'   => admin_url( 'admin.php?page=projectsfile-orders&order=' . $order->id() ),
			);
		}

		if ( empty( $items ) ) {
			Layout::empty_state(
				__( 'All clear', 'projectsfile-restaurant-ordering' ),
				__( 'No late tickets and nothing waiting on a decision.', 'projectsfile-restaurant-ordering' )
			);

			Layout::card_close();

			return;
		}

		echo '<div class="projectsfile-stack">';

		foreach ( $items as $item ) {
			printf(
				'<a class="projectsfile-notice projectsfile-notice--%1$s projectsfile-mb-0" href="%2$s" style="text-decoration:none;display:block">%3$s</a>',
				esc_attr( (string) $item['tone'] ),
				esc_url( (string) $item['url'] ),
				esc_html( (string) $item['label'] )
			);
		}

		echo '</div>';

		Layout::card_close();
	}

	/**
	 * Order count and revenue for a service day.
	 *
	 * @param string $day `Y-m-d`.
	 * @return array{count: int, revenue: int}
	 */
	private function totals_for_day( string $day ): array {
		global $wpdb;

		$table    = Schema::table( 'orders' );
		$statuses = OrderStatus::revenue();

		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- IN () holds one placeholder per status, built above.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS order_count, COALESCE(SUM(total), 0) AS revenue
				FROM %i
				WHERE service_day = %s AND status IN ({$placeholders})",
				$table,
				$day,
				...$statuses
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array(
			'count'   => is_array( $row ) ? (int) $row['order_count'] : 0,
			'revenue' => is_array( $row ) ? (int) $row['revenue'] : 0,
		);
	}

	/**
	 * A percentage change label.
	 *
	 * @param int|float $current  Current value.
	 * @param int|float $previous Comparison value.
	 * @return string
	 */
	private function delta( int|float $current, int|float $previous ): string {
		if ( $previous <= 0 ) {
			return $current > 0 ? __( 'New', 'projectsfile-restaurant-ordering' ) : '';
		}

		$change = ( ( $current - $previous ) / $previous ) * 100;

		if ( abs( $change ) < 0.5 ) {
			return __( 'Level with yesterday', 'projectsfile-restaurant-ordering' );
		}

		return sprintf(
			'%1$s%2$s%%',
			$change > 0 ? '▲ +' : '▼ ',
			number_format_i18n( abs( $change ), 0 )
		);
	}
}
