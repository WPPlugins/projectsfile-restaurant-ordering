<?php
/**
 * Rewards: points balance, points history and past orders.
 *
 * Copy to `yourtheme/projectsfile/frontend/rewards.php` to customise.
 *
 * @package ProjectsFile
 *
 * @var array<string, string> $atts Shortcode attributes: `show` (all, points, orders) and `limit`.
 */

use ProjectsFile\Database\Schema;
use ProjectsFile\Domain\Order\Order;
use ProjectsFile\Domain\Order\OrderStatus;
use ProjectsFile\Frontend\StorefrontPages;
use ProjectsFile\Modules\ModuleRegistry;
use ProjectsFile\Plugin;
use ProjectsFile\Support\Dates;
use ProjectsFile\Support\Money;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.

$atts  = isset( $atts ) && is_array( $atts ) ? $atts : array();
$show  = in_array( $atts['show'] ?? 'all', array( 'all', 'points', 'orders' ), true ) ? (string) ( $atts['show'] ?? 'all' ) : 'all';
$limit = max( 1, min( 100, (int) ( $atts['limit'] ?? 20 ) ) );

$menu_url = Plugin::instance()->get( StorefrontPages::class )->url( 'menu' );

$has_loyalty = Plugin::instance()->get( ModuleRegistry::class )->is_booted( 'loyalty' );

if ( ! is_user_logged_in() ) : ?>
	<div class="projectsfile-rewards alignwide">
		<div class="projectsfile-empty">
			<?php if ( $has_loyalty ) : ?>
				<p class="projectsfile-empty__title"><?php esc_html_e( 'Sign in to see your rewards', 'projectsfile-restaurant-ordering' ); ?></p>
				<p><?php esc_html_e( 'Your points, what you earned them on, and every order you have placed.', 'projectsfile-restaurant-ordering' ); ?></p>
			<?php else : ?>
				<p class="projectsfile-empty__title"><?php esc_html_e( 'Sign in to see your orders', 'projectsfile-restaurant-ordering' ); ?></p>
				<p><?php esc_html_e( 'Every order you have placed, with a link to track it.', 'projectsfile-restaurant-ordering' ); ?></p>
			<?php endif; ?>
			<p>
				<a class="projectsfile-button projectsfile-button--primary" href="<?php echo esc_url( wp_login_url( (string) get_permalink() ) ); ?>"><?php esc_html_e( 'Sign in', 'projectsfile-restaurant-ordering' ); ?></a>
				<?php if ( get_option( 'users_can_register' ) ) : ?>
					<a class="projectsfile-button" href="<?php echo esc_url( wp_registration_url() ); ?>"><?php esc_html_e( 'Create an account', 'projectsfile-restaurant-ordering' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
	</div>
	<?php
	return;
endif;

$registry = Plugin::instance()->get( ModuleRegistry::class );
$loyalty  = $registry->is_booted( 'loyalty' ) ? $registry->get( 'loyalty' ) : null;
$loyalty  = $loyalty instanceof \ProjectsFile\Modules\Loyalty\Module ? $loyalty : null;
$user_id  = get_current_user_id();
$customer = $loyalty ? $loyalty->customer_for_user( $user_id ) : 0;

if ( 0 === $customer ) {
	// Without loyalty, still find the customer record for the order list.
	global $wpdb;
	$customers = Schema::table( 'customers' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$customer = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE user_id = %d LIMIT 1", $customers, $user_id ) );
}

$balance = $loyalty && $customer ? $loyalty->balance( $customer ) : 0;

global $wpdb;
$orders_table = Schema::table( 'orders' );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE user_id = %d OR ( customer_id > 0 AND customer_id = %d ) ORDER BY id DESC LIMIT %d", $orders_table, $user_id, $customer, $limit ), ARRAY_A );
$orders = array_map( static fn( array $row ): Order => new Order( $row ), is_array( $rows ) ? $rows : array() );

$entry_labels = array(
	'earn'   => __( 'Earned', 'projectsfile-restaurant-ordering' ),
	'redeem' => __( 'Spent', 'projectsfile-restaurant-ordering' ),
	'adjust' => __( 'Adjusted', 'projectsfile-restaurant-ordering' ),
	'expire' => __( 'Expired', 'projectsfile-restaurant-ordering' ),
	'signup' => __( 'Welcome bonus', 'projectsfile-restaurant-ordering' ),
	'return' => __( 'Returned', 'projectsfile-restaurant-ordering' ),
);
?>
<div class="projectsfile-rewards alignwide">

	<?php if ( $loyalty && 'orders' !== $show ) : ?>
		<section class="projectsfile-rewards__hero" aria-labelledby="projectsfile-rewards-balance">
			<div>
				<p class="projectsfile-rewards__eyebrow"><?php esc_html_e( 'Your points', 'projectsfile-restaurant-ordering' ); ?></p>
				<p class="projectsfile-rewards__balance" id="projectsfile-rewards-balance"><?php echo esc_html( number_format_i18n( $balance ) ); ?></p>
				<p class="projectsfile-rewards__worth">
					<?php
					printf(
						/* translators: %s: money value of the points. */
						esc_html__( 'Worth %s off your next order.', 'projectsfile-restaurant-ordering' ),
						esc_html( $loyalty->value_of( $balance )->format() )
					);
					?>
				</p>
			</div>
			<div class="projectsfile-rewards__how">
				<p class="projectsfile-rewards__how-title"><?php esc_html_e( 'How it works', 'projectsfile-restaurant-ordering' ); ?></p>
				<ul>
					<li>
						<?php
						printf(
							/* translators: 1: points, 2: one unit of money. */
							esc_html( _n( 'Earn %1$s point for every %2$s spent on food, once your order is complete.', 'Earn %1$s points for every %2$s spent on food, once your order is complete.', (int) ceil( $loyalty->earn_rate() ), 'projectsfile-restaurant-ordering' ) ),
							esc_html( number_format_i18n( $loyalty->earn_rate(), $loyalty->earn_rate() < 1 ? 2 : 0 ) ),
							esc_html( Money::from_major( 1 )->format() )
						);
						?>
					</li>
					<li><?php esc_html_e( 'At checkout, choose how many points to use. Use some or all of them.', 'projectsfile-restaurant-ordering' ); ?></li>
					<?php if ( $loyalty->min_redeem() > 0 ) : ?>
						<li>
							<?php
							printf(
								/* translators: %s: minimum points. */
								esc_html__( 'Spend at least %s points at a time.', 'projectsfile-restaurant-ordering' ),
								esc_html( number_format_i18n( $loyalty->min_redeem() ) )
							);
							?>
						</li>
					<?php endif; ?>
				</ul>
				<?php if ( '' !== $menu_url ) : ?>
					<a class="projectsfile-button projectsfile-button--primary" href="<?php echo esc_url( $menu_url ); ?>"><?php esc_html_e( 'Order now', 'projectsfile-restaurant-ordering' ); ?></a>
				<?php endif; ?>
			</div>
		</section>

		<section class="projectsfile-rewards__section" aria-labelledby="projectsfile-rewards-history">
			<h2 class="projectsfile-rewards__title" id="projectsfile-rewards-history"><?php esc_html_e( 'Points history', 'projectsfile-restaurant-ordering' ); ?></h2>
			<?php $history = $customer ? $loyalty->history( $customer, $limit ) : array(); ?>
			<?php if ( empty( $history ) ) : ?>
				<p class="projectsfile-muted"><?php esc_html_e( 'No points yet. They appear here once your first order is complete.', 'projectsfile-restaurant-ordering' ); ?></p>
			<?php else : ?>
				<ul class="projectsfile-ledger">
					<?php foreach ( $history as $entry ) : ?>
						<?php
						$points = (int) $entry['points'];
						$when   = Dates::parse_utc( (string) $entry['created_at'] );
						?>
						<li class="projectsfile-ledger__row">
							<span class="projectsfile-ledger__what">
								<strong><?php echo esc_html( $entry_labels[ $entry['type'] ] ?? ucfirst( (string) $entry['type'] ) ); ?></strong>
								<span><?php echo esc_html( (string) $entry['description'] ); ?></span>
							</span>
							<span class="projectsfile-ledger__when">
								<?php echo null !== $when ? esc_html( wp_date( (string) get_option( 'date_format' ), $when->getTimestamp() ) ) : ''; ?>
							</span>
							<span class="projectsfile-ledger__points <?php echo $points < 0 ? 'is-negative' : 'is-positive'; ?>">
								<?php echo esc_html( ( $points > 0 ? '+' : '−' ) . number_format_i18n( abs( $points ) ) ); ?>
							</span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</section>
	<?php endif; ?>

	<?php if ( 'points' !== $show ) : ?>
		<section class="projectsfile-rewards__section" aria-labelledby="projectsfile-rewards-orders">
			<h2 class="projectsfile-rewards__title" id="projectsfile-rewards-orders"><?php esc_html_e( 'Your orders', 'projectsfile-restaurant-ordering' ); ?></h2>
			<?php if ( empty( $orders ) ) : ?>
				<p class="projectsfile-muted"><?php esc_html_e( 'You have not ordered yet.', 'projectsfile-restaurant-ordering' ); ?></p>
				<?php if ( '' !== $menu_url ) : ?>
					<p><a class="projectsfile-button" href="<?php echo esc_url( $menu_url ); ?>"><?php esc_html_e( 'Browse the menu', 'projectsfile-restaurant-ordering' ); ?></a></p>
				<?php endif; ?>
			<?php else : ?>
				<div class="projectsfile-table-scroll">
					<table class="projectsfile-orders">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Order', 'projectsfile-restaurant-ordering' ); ?></th>
								<th scope="col" class="projectsfile-orders__date"><?php esc_html_e( 'Date', 'projectsfile-restaurant-ordering' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Status', 'projectsfile-restaurant-ordering' ); ?></th>
								<th scope="col" class="projectsfile-orders__num"><?php esc_html_e( 'Total', 'projectsfile-restaurant-ordering' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $orders as $order ) : ?>
								<?php $placed = $order->placed_at(); ?>
								<tr>
									<td>
										<?php if ( '' !== $order->tracking_url() ) : ?>
											<a href="<?php echo esc_url( $order->tracking_url() ); ?>"><?php echo esc_html( $order->number() ); ?></a>
										<?php else : ?>
											<?php echo esc_html( $order->number() ); ?>
										<?php endif; ?>
									</td>
									<td class="projectsfile-orders__date"><?php echo null !== $placed ? esc_html( wp_date( (string) get_option( 'date_format' ), $placed->getTimestamp() ) ) : ''; ?></td>
									<td><span class="projectsfile-status projectsfile-status--<?php echo esc_attr( OrderStatus::tone( $order->status() ) ); ?>"><?php echo esc_html( OrderStatus::customer_label( $order->status() ) ); ?></span></td>
									<td class="projectsfile-orders__num"><?php echo esc_html( $order->total()->format() ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
	<?php endif; ?>
</div>
