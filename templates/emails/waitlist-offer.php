<?php
/**
 * Waitlist table offer.
 *
 * Copy to `yourtheme/projectsfile/emails/waitlist-offer.php` to customise.
 *
 * The hold window is stated plainly and repeated, because the whole point of
 * this email is urgency: the table goes to the next party if nobody replies.
 *
 * @package ProjectsFile
 *
 * @var array<string, mixed> $reservation The waitlist entry.
 * @var int                  $minutes     How long the table is held.
 */

use ProjectsFile\Support\Dates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.

if ( ! isset( $reservation ) || ! is_array( $reservation ) ) {
	return;
}

$when = Dates::display( (string) $reservation['starts_at'] );
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php esc_html_e( 'A table has come free', 'projectsfile-restaurant-ordering' ); ?></title>
</head>
<body style="margin:0;padding:0;background:#f4f2f0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1c1917;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:24px 12px;">
		<tr>
			<td align="center">
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:12px;padding:28px;">
					<tr>
						<td>
							<h1 style="margin:0 0 12px;font-size:20px;">
								<?php
								printf(
									/* translators: %s: guest first name. */
									esc_html__( 'Good news, %s', 'projectsfile-restaurant-ordering' ),
									esc_html( explode( ' ', (string) $reservation['name'] )[0] )
								);
								?>
							</h1>

							<p style="margin:0 0 18px;font-size:16px;line-height:1.55;color:#4a423c;">
								<?php
								printf(
									/* translators: 1: party size, 2: date and time, 3: restaurant name. */
									esc_html__( 'A table for %1$d has come free at %2$s, at %3$s.', 'projectsfile-restaurant-ordering' ),
									(int) $reservation['party_size'],
									esc_html( $when ),
									esc_html( get_bloginfo( 'name' ) )
								);
								?>
							</p>

							<p style="margin:0 0 20px;padding:12px 14px;background:#fdf3e2;border-radius:8px;font-size:15px;color:#9a6212;font-weight:600;">
								<?php
								printf(
									/* translators: %d: number of minutes. */
									esc_html__( 'We are holding it for %d minutes. After that it goes to the next party on the list.', 'projectsfile-restaurant-ordering' ),
									(int) $minutes
								);
								?>
							</p>

							<p style="margin:0 0 18px;font-size:15px;line-height:1.55;color:#4a423c;">
								<?php esc_html_e( 'Reply to this email or call us to confirm.', 'projectsfile-restaurant-ordering' ); ?>
							</p>

							<p style="margin:0;font-size:13px;color:#928a83;">
								<?php
								printf(
									/* translators: %s: booking reference. */
									esc_html__( 'Reference: %s', 'projectsfile-restaurant-ordering' ),
									esc_html( (string) $reservation['reference'] )
								);
								?>
							</p>
						</td>
					</tr>
				</table>
			</td>
		</tr>
	</table>
</body>
</html>
