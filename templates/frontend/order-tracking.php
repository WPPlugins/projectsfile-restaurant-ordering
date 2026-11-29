<?php
/**
 * Customer order tracking page.
 *
 * Copy to `yourtheme/projectsfile/frontend/order-tracking.php` to customise.
 *
 * Deliberately shows no address, no totals and no contact details. A
 * tracking link gets forwarded to group chats and shared over the counter;
 * it should reveal where the food is and nothing else.
 *
 * @package ProjectsFile
 *
 * @var \ProjectsFile\Domain\Order\Order|null $order The order, or null if not found.
 * @var string                            $token The token from the URL.
 */

use ProjectsFile\Domain\Order\OrderStatus;
use ProjectsFile\Support\Dates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.
?>
<div class="projectsfile-track">
	<?php $projectsfile_menu_url = \ProjectsFile\Plugin::instance()->get( \ProjectsFile\Frontend\StorefrontPages::class )->url( 'menu' ); ?>
	<?php if ( null === $order ) : ?>

		<h1><?php esc_html_e( 'Order not found', 'projectsfile-restaurant-ordering' ); ?></h1>
		<p><?php esc_html_e( 'That tracking link is not one of ours, or the order has been removed. Check the link in your confirmation email.', 'projectsfile-restaurant-ordering' ); ?></p>
		<p><a class="projectsfile-button" href="<?php echo esc_url( '' !== $projectsfile_menu_url ? $projectsfile_menu_url : home_url( '/' ) ); ?>"><?php esc_html_e( 'Back to the menu', 'projectsfile-restaurant-ordering' ); ?></a></p>

	<?php else : ?>

		<header class="projectsfile-track__head">
		<h1><?php echo esc_html( OrderStatus::customer_label( $order->status() ) ); ?></h1>

		<p class="projectsfile-track__number">
			<?php
			printf(
				/* translators: %s: order number. */
				esc_html__( 'Order %s', 'projectsfile-restaurant-ordering' ),
				esc_html( $order->number() )
			);
			?>
		</p>
		</header>

		<?php
		$is_cancelled = in_array(
			$order->status(),
			array( OrderStatus::CANCELLED, OrderStatus::FAILED ),
			true
		);

		if ( $is_cancelled ) :
			?>
			<p class="projectsfile-notice projectsfile-notice--error"><?php esc_html_e( 'This order was cancelled. If you were charged, a refund is on its way.', 'projectsfile-restaurant-ordering' ); ?></p>
			<?php
		else :
			$steps = array( OrderStatus::CONFIRMED, OrderStatus::PREPARING, OrderStatus::READY );

			if ( 'delivery' === $order->service_type() ) {
				$steps[] = OrderStatus::OUT_FOR_DELIVERY;
			}

			$steps[] = OrderStatus::COMPLETED;

			$position = array_search( $order->status(), $steps, true );
			$position = false === $position ? -1 : (int) $position;
			?>

			<ol class="projectsfile-track__steps">
				<?php foreach ( $steps as $index => $step ) : ?>
					<li class="projectsfile-track__step<?php echo $index <= $position ? ' is-done' : ''; ?><?php echo $index === $position + 1 ? ' is-current' : ''; ?>"<?php echo $index === $position + 1 ? ' aria-current="step"' : ''; ?>>
						<?php echo esc_html( OrderStatus::customer_label( $step ) ); ?>
					</li>
				<?php endforeach; ?>
			</ol>

			<?php if ( ! $order->is_asap() && null !== $order->scheduled_for() ) : ?>
				<p class="projectsfile-track__eta">
					<?php
					printf(
						/* translators: %s: expected time. */
						esc_html__( 'Expected %s', 'projectsfile-restaurant-ordering' ),
						esc_html( Dates::display( $order->scheduled_for() ) )
					);
					?>
				</p>
			<?php endif; ?>
			<?php
		endif;
		?>

		<section class="projectsfile-summary projectsfile-track__items">
			<h2><?php esc_html_e( 'Your items', 'projectsfile-restaurant-ordering' ); ?></h2>

			<ul class="projectsfile-list">
				<?php foreach ( $order->items() as $item ) : ?>
					<li class="projectsfile-list__row">
						<span>
							<strong><?php echo esc_html( $item->quantity_label() ); ?> &times; <?php echo esc_html( $item->name() ); ?></strong>
							<?php if ( '' !== $item->modifier_summary() ) : ?>
								<span class="projectsfile-muted"><?php echo esc_html( $item->modifier_summary() ); ?></span>
							<?php endif; ?>
						</span>
						<span class="projectsfile-track__price"><?php echo esc_html( $item->total()->format() ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>

			<div class="projectsfile-cart__totals">
				<div class="projectsfile-cart__row projectsfile-cart__row--total">
					<span><?php esc_html_e( 'Total', 'projectsfile-restaurant-ordering' ); ?></span>
					<span><?php echo esc_html( $order->total()->format() ); ?></span>
				</div>
			</div>
		</section>

		<p class="projectsfile-track__again">
			<a class="projectsfile-button" href="<?php echo esc_url( '' !== $projectsfile_menu_url ? $projectsfile_menu_url : home_url( '/' ) ); ?>"><?php esc_html_e( 'Order again', 'projectsfile-restaurant-ordering' ); ?></a>
		</p>

	<?php endif; ?>
</div>
