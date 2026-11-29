<?php
/**
 * Customer order email.
 *
 * The generic template used for every customer-facing order event. Copy this
 * file to `yourtheme/projectsfile/emails/order-status.php` to customise it, or
 * add a per-event file such as `emails/order-ready.php` to override just one.
 *
 * Email clients are the least capable rendering environment there is, so this
 * is a table layout with inline styles. Outlook still uses Word to render
 * HTML; a flexbox layout would collapse for a meaningful share of customers.
 *
 * @package ProjectsFile
 *
 * @var \ProjectsFile\Domain\Order\Order $order   The order.
 * @var string                       $subject The email subject.
 */

use ProjectsFile\Domain\Order\OrderStatus;
use ProjectsFile\Support\Dates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.

if ( ! isset( $order ) ) {
	return;
}

/*
 * Guarded because this template is included once per email sent, and a bare
 * function declaration would fatal on the second one in a queue run.
 */
if ( ! function_exists( 'projectsfile_status_sentence' ) ) {
	/**
	 * A sentence explaining the current status to the customer.
	 *
	 * Lives here rather than in a class because it is purely presentational,
	 * and a theme overriding this template will want to change the wording.
	 *
	 * @param \ProjectsFile\Domain\Order\Order $order The order.
	 * @return string
	 */
	function projectsfile_status_sentence( $order ): string {
		$is_pickup = 'pickup' === $order->service_type();

		switch ( $order->status() ) {
			case OrderStatus::PENDING:
				return __( 'We have received your order and will confirm it shortly.', 'projectsfile-restaurant-ordering' );

			case OrderStatus::CONFIRMED:
				return __( 'Your order is confirmed and the kitchen has started on it.', 'projectsfile-restaurant-ordering' );

			case OrderStatus::PREPARING:
				return __( 'Your food is being prepared right now.', 'projectsfile-restaurant-ordering' );

			case OrderStatus::READY:
				return $is_pickup
					? __( 'Your order is ready and waiting for you to collect.', 'projectsfile-restaurant-ordering' )
					: __( 'Your order is ready and about to leave us.', 'projectsfile-restaurant-ordering' );

			case OrderStatus::OUT_FOR_DELIVERY:
				return __( 'Your order has left the kitchen and is on its way to you.', 'projectsfile-restaurant-ordering' );

			case OrderStatus::COMPLETED:
				return __( 'Thanks for your order. We hope you enjoyed it.', 'projectsfile-restaurant-ordering' );

			case OrderStatus::CANCELLED:
				return __( 'Your order has been cancelled. If you were charged, the refund is on its way.', 'projectsfile-restaurant-ordering' );

			default:
				return __( 'Here is the latest on your order.', 'projectsfile-restaurant-ordering' );
		}
	}
}

$accent  = get_option( 'projectsfile_settings' )['appearance']['accent_color'] ?? '#c8402f';
$accent  = sanitize_hex_color( (string) $accent ) ?? '#c8402f';
$site    = get_bloginfo( 'name' );
$heading = OrderStatus::customer_label( $order->status() );
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo esc_html( $subject ?? $heading ); ?></title>
</head>
<body style="margin:0;padding:0;background:#f4f2f0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1c1917;">

	<!-- Preheader: the grey text a mail client shows next to the subject. -->
	<div style="display:none;max-height:0;overflow:hidden;opacity:0;">
		<?php
		printf(
			/* translators: 1: order number, 2: status. */
			esc_html__( 'Order %1$s — %2$s', 'projectsfile-restaurant-ordering' ),
			esc_html( $order->number() ),
			esc_html( $heading )
		);
		?>
	</div>

	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f2f0;padding:24px 12px;">
		<tr>
			<td align="center">
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:14px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.08);">

					<tr>
						<td style="background:<?php echo esc_attr( $accent ); ?>;padding:24px 28px;">
							<div style="color:#ffffff;font-size:13px;letter-spacing:.06em;text-transform:uppercase;opacity:.85;">
								<?php echo esc_html( $site ); ?>
							</div>
							<div style="color:#ffffff;font-size:22px;font-weight:700;margin-top:4px;">
								<?php echo esc_html( $heading ); ?>
							</div>
						</td>
					</tr>

					<tr>
						<td style="padding:26px 28px 8px;">
							<p style="margin:0 0 16px;font-size:16px;line-height:1.55;">
								<?php
								printf(
									/* translators: %s: customer first name. */
									esc_html__( 'Hi %s,', 'projectsfile-restaurant-ordering' ),
									esc_html( explode( ' ', $order->customer_name() )[0] ?: __( 'there', 'projectsfile-restaurant-ordering' ) )
								);
								?>
							</p>

							<p style="margin:0 0 20px;font-size:16px;line-height:1.55;color:#4a423c;">
								<?php echo esc_html( projectsfile_status_sentence( $order ) ); ?>
							</p>

							<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#faf8f7;border-radius:10px;margin-bottom:20px;">
								<tr>
									<td style="padding:14px 16px;font-size:14px;color:#6d635c;">
										<?php esc_html_e( 'Order', 'projectsfile-restaurant-ordering' ); ?>
									</td>
									<td align="right" style="padding:14px 16px;font-size:14px;font-weight:700;">
										<?php echo esc_html( $order->number() ); ?>
									</td>
								</tr>
								<tr>
									<td style="padding:0 16px 14px;font-size:14px;color:#6d635c;">
										<?php echo esc_html( $order->service_label() ); ?>
									</td>
									<td align="right" style="padding:0 16px 14px;font-size:14px;font-weight:600;">
										<?php
										echo esc_html(
											$order->is_asap()
												? __( 'As soon as possible', 'projectsfile-restaurant-ordering' )
												: Dates::display( $order->scheduled_for() )
										);
										?>
									</td>
								</tr>
							</table>
						</td>
					</tr>

					<tr>
						<td style="padding:0 28px;">
							<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
								<?php foreach ( $order->items() as $item ) : ?>
									<tr>
										<td style="padding:10px 0;border-bottom:1px solid #efeae6;font-size:15px;">
											<strong><?php echo esc_html( $item->quantity_label() ); ?>&times;</strong>
											<?php echo esc_html( $item->name() ); ?>
											<?php if ( '' !== $item->modifier_summary() ) : ?>
												<div style="font-size:13px;color:#6d635c;margin-top:2px;">
													<?php echo esc_html( $item->modifier_summary() ); ?>
												</div>
											<?php endif; ?>
											<?php if ( '' !== $item->notes() ) : ?>
												<div style="font-size:13px;color:#9a6212;margin-top:2px;font-style:italic;">
													<?php echo esc_html( $item->notes() ); ?>
												</div>
											<?php endif; ?>
										</td>
										<td align="right" style="padding:10px 0;border-bottom:1px solid #efeae6;font-size:15px;white-space:nowrap;">
											<?php echo esc_html( $item->total()->format() ); ?>
										</td>
									</tr>
								<?php endforeach; ?>

								<?php
								$rows = array(
									__( 'Subtotal', 'projectsfile-restaurant-ordering' )    => $order->subtotal(),
									__( 'Discount', 'projectsfile-restaurant-ordering' )    => $order->discount_total()->negate(),
									__( 'Delivery', 'projectsfile-restaurant-ordering' )    => $order->delivery_total(),
									__( 'Service fee', 'projectsfile-restaurant-ordering' ) => $order->service_fee_total(),
									__( 'Tip', 'projectsfile-restaurant-ordering' )         => $order->tip_total(),
									__( 'Tax', 'projectsfile-restaurant-ordering' )         => $order->tax_total(),
								);

								foreach ( $rows as $label => $amount ) :
									if ( $amount->is_zero() ) {
										continue;
									}
									?>
									<tr>
										<td style="padding:6px 0;font-size:14px;color:#6d635c;"><?php echo esc_html( $label ); ?></td>
										<td align="right" style="padding:6px 0;font-size:14px;color:#6d635c;">
											<?php echo esc_html( $amount->format() ); ?>
										</td>
									</tr>
								<?php endforeach; ?>

								<tr>
									<td style="padding:12px 0 0;border-top:2px solid #1c1917;font-size:17px;font-weight:700;">
										<?php esc_html_e( 'Total', 'projectsfile-restaurant-ordering' ); ?>
									</td>
									<td align="right" style="padding:12px 0 0;border-top:2px solid #1c1917;font-size:17px;font-weight:700;">
										<?php echo esc_html( $order->total()->format() ); ?>
									</td>
								</tr>
							</table>
						</td>
					</tr>

					<?php if ( 'delivery' === $order->service_type() && '' !== $order->address_line() ) : ?>
						<tr>
							<td style="padding:22px 28px 0;">
								<div style="font-size:13px;color:#6d635c;text-transform:uppercase;letter-spacing:.04em;margin-bottom:4px;">
									<?php esc_html_e( 'Delivering to', 'projectsfile-restaurant-ordering' ); ?>
								</div>
								<div style="font-size:15px;line-height:1.5;">
									<?php echo esc_html( $order->address_line() ); ?>
								</div>
							</td>
						</tr>
					<?php endif; ?>

					<?php if ( '' !== $order->tracking_url() && ! OrderStatus::is_terminal( $order->status() ) ) : ?>
						<tr>
							<td align="center" style="padding:26px 28px 6px;">
								<a href="<?php echo esc_url( $order->tracking_url() ); ?>"
									style="display:inline-block;padding:13px 28px;background:<?php echo esc_attr( $accent ); ?>;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:700;font-size:15px;">
									<?php esc_html_e( 'Track your order', 'projectsfile-restaurant-ordering' ); ?>
								</a>
							</td>
						</tr>
					<?php endif; ?>

					<tr>
						<td style="padding:26px 28px 28px;">
							<p style="margin:0;font-size:13px;line-height:1.6;color:#928a83;text-align:center;">
								<?php echo esc_html( $site ); ?><br>
								<a href="<?php echo esc_url( home_url( '/' ) ); ?>" style="color:#928a83;">
									<?php echo esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ); ?>
								</a>
							</p>
						</td>
					</tr>

				</table>
			</td>
		</tr>
	</table>
</body>
</html>
