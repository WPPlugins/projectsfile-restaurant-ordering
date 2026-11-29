<?php
/**
 * Reservation reminder.
 *
 * Copy to `yourtheme/projectsfile/emails/reservation-reminder.php` to customise.
 *
 * @package ProjectsFile
 *
 * @var array<string, mixed> $reservation The reservation row.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.

if ( ! isset( $reservation ) || ! is_array( $reservation ) ) {
	return;
}

$when = ProjectsFile\Support\Dates::display( (string) $reservation['starts_at'] );
?>
<!DOCTYPE html>
<html>
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php esc_html_e( 'Your table today', 'projectsfile-restaurant-ordering' ); ?></title>
</head>
<body style="margin:0;padding:0;background:#f4f2f0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1c1917;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:24px 12px;">
		<tr>
			<td align="center">
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#fff;border-radius:12px;padding:28px;">
					<tr>
						<td>
							<h1 style="margin:0 0 12px;font-size:20px;">
								<?php
								printf(
									/* translators: %s: guest first name. */
									esc_html__( 'See you later, %s', 'projectsfile-restaurant-ordering' ),
									esc_html( explode( ' ', (string) $reservation['name'] )[0] )
								);
								?>
							</h1>

							<p style="margin:0 0 18px;font-size:16px;line-height:1.55;color:#4a423c;">
								<?php
								printf(
									/* translators: 1: party size, 2: date and time, 3: restaurant name. */
									esc_html__( 'This is a reminder of your table for %1$d at %2$s, at %3$s.', 'projectsfile-restaurant-ordering' ),
									(int) $reservation['party_size'],
									esc_html( $when ),
									esc_html( get_bloginfo( 'name' ) )
								);
								?>
							</p>

							<p style="margin:0 0 18px;font-size:15px;color:#6d635c;">
								<?php
								printf(
									/* translators: %s: booking reference. */
									esc_html__( 'Reference: %s', 'projectsfile-restaurant-ordering' ),
									esc_html( (string) $reservation['reference'] )
								);
								?>
							</p>

							<p style="margin:0;font-size:15px;line-height:1.55;color:#4a423c;">
								<?php esc_html_e( 'If your plans have changed, please let us know so we can offer the table to someone else.', 'projectsfile-restaurant-ordering' ); ?>
							</p>
						</td>
					</tr>
				</table>
			</td>
		</tr>
	</table>
</body>
</html>
