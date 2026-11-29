<?php
/**
 * Staff new-order alert.
 *
 * Copy to `yourtheme/projectsfile/emails/admin-new-order.php` to customise.
 *
 * Written to be read on a phone, in a hurry, possibly from a notification
 * preview: the order number, the service type and the time it is needed are
 * the first three things on the page.
 *
 * @package ProjectsFile
 *
 * @var object $order   The order.
 * @var string $subject The email subject.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.

if ( ! isset( $order ) ) {
	return;
}

$due = $order->is_asap()
	? __( 'ASAP', 'projectsfile-restaurant-ordering' )
	: ProjectsFile\Support\Dates::display( $order->scheduled_for() );
?>
<!DOCTYPE html>
<html>
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo esc_html( $subject ?? '' ); ?></title>
</head>
<body style="margin:0;padding:0;background:#f4f2f0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:20px 12px;">
		<tr>
			<td align="center">
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border-radius:12px;overflow:hidden;">

					<tr>
						<td style="background:#1c1917;padding:20px 24px;color:#fff;">
							<div style="font-size:13px;text-transform:uppercase;letter-spacing:.06em;opacity:.75;">
								<?php echo esc_html( $order->service_label() ); ?>
							</div>
							<div style="font-size:26px;font-weight:700;margin-top:2px;">
								<?php echo esc_html( $order->number() ); ?>
							</div>
							<div style="font-size:15px;margin-top:6px;">
								<?php
								printf(
									/* translators: %s: when the order is needed. */
									esc_html__( 'Needed: %s', 'projectsfile-restaurant-ordering' ),
									esc_html( $due )
								);
								?>
							</div>
						</td>
					</tr>

					<tr>
						<td style="padding:20px 24px;">
							<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
								<?php foreach ( $order->items() as $item ) : ?>
									<tr>
										<td style="padding:8px 0;border-bottom:1px solid #efeae6;font-size:16px;">
											<strong><?php echo esc_html( $item->quantity_label() ); ?>&times;</strong>
											<?php echo esc_html( $item->name() ); ?>
											<?php if ( '' !== $item->modifier_summary() ) : ?>
												<div style="font-size:14px;color:#6d635c;">
													<?php echo esc_html( $item->modifier_summary() ); ?>
												</div>
											<?php endif; ?>
											<?php if ( '' !== $item->notes() ) : ?>
												<div style="font-size:14px;color:#9a6212;font-weight:600;">
													<?php echo esc_html( $item->notes() ); ?>
												</div>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</table>

							<p style="margin:18px 0 0;font-size:18px;font-weight:700;">
								<?php echo esc_html( $order->total()->format() ); ?>
								<span style="font-size:14px;font-weight:400;color:#6d635c;">
									<?php echo esc_html( $order->is_paid() ? __( 'paid', 'projectsfile-restaurant-ordering' ) : __( 'unpaid', 'projectsfile-restaurant-ordering' ) ); ?>
								</span>
							</p>

							<p style="margin:16px 0 0;font-size:15px;color:#4a423c;">
								<?php echo esc_html( $order->customer_name() ); ?><br>
								<?php echo esc_html( $order->customer_phone() ); ?>
								<?php if ( 'delivery' === $order->service_type() ) : ?>
									<br><?php echo esc_html( $order->address_line() ); ?>
								<?php endif; ?>
							</p>

							<?php if ( '' !== $order->customer_note() ) : ?>
								<p style="margin:16px 0 0;padding:10px 12px;background:#fdf3e2;border-radius:8px;font-size:15px;color:#9a6212;">
									<?php echo esc_html( $order->customer_note() ); ?>
								</p>
							<?php endif; ?>
						</td>
					</tr>

					<tr>
						<td align="center" style="padding:0 24px 24px;">
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=projectsfile-orders&order=' . $order->id() ) ); ?>"
								style="display:inline-block;padding:12px 26px;background:#c8402f;color:#fff;text-decoration:none;border-radius:8px;font-weight:700;">
								<?php esc_html_e( 'Open this order', 'projectsfile-restaurant-ordering' ); ?>
							</a>
						</td>
					</tr>

				</table>
			</td>
		</tr>
	</table>
</body>
</html>
