<?php
/**
 * Checkout.
 *
 * Copy to `yourtheme/projectsfile/frontend/checkout.php` to customise.
 *
 * One page, no steps. Restaurant checkout abandonment is overwhelmingly
 * caused by asking for things nobody wants to type while hungry — so this
 * asks for a name, a way to be contacted, a delivery address only when the
 * order is being delivered, and payment. Nothing else.
 *
 * @package ProjectsFile
 *
 * @var \ProjectsFile\Domain\Cart\Cart $cart The current basket.
 */

use ProjectsFile\Domain\Settings\Settings;
use ProjectsFile\Frontend\StorefrontPages;
use ProjectsFile\Payments\GatewayRegistry;
use ProjectsFile\Plugin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Templates are included inside Template::render(), so these variables are local to it.

if ( ! isset( $cart ) ) {
	return;
}

$settings = Plugin::instance()->get( Settings::class );
$services = $settings->enabled_services();
$user     = wp_get_current_user();
$menu_url = Plugin::instance()->get( StorefrontPages::class )->url( 'menu' );
$back_url = '' !== $menu_url ? $menu_url : home_url( '/' );

$gateways = array_filter(
	Plugin::instance()->get( GatewayRegistry::class )->all(),
	static fn( $gateway ): bool => $gateway->is_enabled()
);

$service_labels = array(
	'delivery' => array( __( 'Delivery', 'projectsfile-restaurant-ordering' ), __( 'To your door', 'projectsfile-restaurant-ordering' ) ),
	'pickup'   => array( __( 'Collection', 'projectsfile-restaurant-ordering' ), __( 'Pick it up yourself', 'projectsfile-restaurant-ordering' ) ),
	'dine_in'  => array( __( 'Dine in', 'projectsfile-restaurant-ordering' ), __( 'Eat at the restaurant', 'projectsfile-restaurant-ordering' ) ),
);
?>
<div class="projectsfile-checkout alignwide">

	<?php if ( $cart->is_empty() ) : ?>

		<div class="projectsfile-empty">
			<p class="projectsfile-empty__title"><?php esc_html_e( 'Your basket is empty', 'projectsfile-restaurant-ordering' ); ?></p>
			<p><?php esc_html_e( 'Add a dish from the menu, then come back here to order.', 'projectsfile-restaurant-ordering' ); ?></p>
			<p><a class="projectsfile-button projectsfile-button--primary" href="<?php echo esc_url( $back_url ); ?>">
				<?php esc_html_e( 'Browse the menu', 'projectsfile-restaurant-ordering' ); ?>
			</a></p>
		</div>

	<?php else : ?>

		<form class="projectsfile-checkout__form" method="post" data-projectsfile-checkout data-service="<?php echo esc_attr( $cart->service_type() ); ?>" novalidate>
			<?php wp_nonce_field( 'projectsfile_checkout', 'projectsfile_checkout_nonce' ); ?>

			<div class="projectsfile-checkout__main">

				<?php if ( count( $services ) > 1 ) : ?>
					<fieldset class="projectsfile-step">
						<legend class="projectsfile-step__title"><?php esc_html_e( 'How would you like it?', 'projectsfile-restaurant-ordering' ); ?></legend>

						<div class="projectsfile-choices">
							<?php foreach ( $services as $service ) : ?>
								<label class="projectsfile-choice">
									<input
										type="radio"
										name="service_type"
										value="<?php echo esc_attr( $service ); ?>"
										<?php checked( $service, $cart->service_type() ); ?>
										data-projectsfile-service
									>
									<span class="projectsfile-choice__title"><?php echo esc_html( $service_labels[ $service ][0] ?? $service ); ?></span>
									<?php if ( isset( $service_labels[ $service ][1] ) ) : ?>
										<span class="projectsfile-choice__meta"><?php echo esc_html( $service_labels[ $service ][1] ); ?></span>
									<?php endif; ?>
								</label>
							<?php endforeach; ?>
						</div>
					</fieldset>
				<?php endif; ?>

				<fieldset class="projectsfile-step">
					<legend class="projectsfile-step__title"><?php esc_html_e( 'Your details', 'projectsfile-restaurant-ordering' ); ?></legend>

					<div class="projectsfile-fields">
						<div class="projectsfile-field projectsfile-field--full">
							<label for="projectsfile-name"><?php esc_html_e( 'Name', 'projectsfile-restaurant-ordering' ); ?></label>
							<input type="text" id="projectsfile-name" name="customer_name" required autocomplete="name"
								value="<?php echo esc_attr( $user->ID ? $user->display_name : '' ); ?>">
						</div>

						<div class="projectsfile-field">
							<label for="projectsfile-email"><?php esc_html_e( 'Email', 'projectsfile-restaurant-ordering' ); ?></label>
							<input type="email" id="projectsfile-email" name="customer_email" required autocomplete="email" inputmode="email"
								value="<?php echo esc_attr( $user->ID ? $user->user_email : '' ); ?>">
							<span class="projectsfile-field__hint"><?php esc_html_e( 'We send your receipt and tracking link here.', 'projectsfile-restaurant-ordering' ); ?></span>
						</div>

						<div class="projectsfile-field">
							<?php $phone_required = $settings->bool( 'services.require_phone', true ); ?>
							<label for="projectsfile-phone">
								<?php esc_html_e( 'Phone', 'projectsfile-restaurant-ordering' ); ?>
								<?php if ( ! $phone_required ) : ?>
									<small><?php esc_html_e( 'optional', 'projectsfile-restaurant-ordering' ); ?></small>
								<?php endif; ?>
							</label>
							<input type="tel" id="projectsfile-phone" name="customer_phone" autocomplete="tel" inputmode="tel"
								<?php echo $phone_required ? 'required' : ''; ?>>
							<span class="projectsfile-field__hint"><?php esc_html_e( 'Only used if we need to reach you about this order.', 'projectsfile-restaurant-ordering' ); ?></span>
						</div>
					</div>
				</fieldset>

				<fieldset class="projectsfile-step" data-projectsfile-address<?php echo 'delivery' === $cart->service_type() ? '' : ' hidden'; ?>>
					<legend class="projectsfile-step__title"><?php esc_html_e( 'Delivery address', 'projectsfile-restaurant-ordering' ); ?></legend>

					<div class="projectsfile-fields">
						<div class="projectsfile-field projectsfile-field--full">
							<label for="projectsfile-line1"><?php esc_html_e( 'Address', 'projectsfile-restaurant-ordering' ); ?></label>
							<input type="text" id="projectsfile-line1" name="address[line1]" autocomplete="address-line1" data-required-for-delivery
								<?php echo 'delivery' === $cart->service_type() ? 'required' : ''; ?>>
						</div>

						<div class="projectsfile-field projectsfile-field--full">
							<label for="projectsfile-line2"><?php esc_html_e( 'Flat, floor or building', 'projectsfile-restaurant-ordering' ); ?> <small><?php esc_html_e( 'optional', 'projectsfile-restaurant-ordering' ); ?></small></label>
							<input type="text" id="projectsfile-line2" name="address[line2]" autocomplete="address-line2">
						</div>

						<div class="projectsfile-field">
							<label for="projectsfile-city"><?php esc_html_e( 'Town or city', 'projectsfile-restaurant-ordering' ); ?></label>
							<input type="text" id="projectsfile-city" name="address[city]" autocomplete="address-level2">
						</div>

						<div class="projectsfile-field">
							<label for="projectsfile-postcode"><?php esc_html_e( 'Postcode', 'projectsfile-restaurant-ordering' ); ?></label>
							<input type="text" id="projectsfile-postcode" name="address[postcode]" autocomplete="postal-code">
						</div>

						<div class="projectsfile-field projectsfile-field--full">
							<label for="projectsfile-instructions"><?php esc_html_e( 'Delivery notes', 'projectsfile-restaurant-ordering' ); ?> <small><?php esc_html_e( 'optional', 'projectsfile-restaurant-ordering' ); ?></small></label>
							<input type="text" id="projectsfile-instructions" name="address[instructions]"
								placeholder="<?php esc_attr_e( 'e.g. buzzer is broken, knock loudly', 'projectsfile-restaurant-ordering' ); ?>">
						</div>
					</div>
				</fieldset>

				<fieldset class="projectsfile-step">
					<legend class="projectsfile-step__title"><?php esc_html_e( 'When', 'projectsfile-restaurant-ordering' ); ?></legend>

					<div data-projectsfile-slots aria-live="polite">
						<p class="projectsfile-loading"><?php esc_html_e( 'Checking available times…', 'projectsfile-restaurant-ordering' ); ?></p>
					</div>
				</fieldset>

				<?php if ( $settings->bool( 'checkout.show_order_notes', true ) || $settings->bool( 'checkout.show_cutlery_optin', true ) ) : ?>
					<fieldset class="projectsfile-step">
						<legend class="projectsfile-step__title"><?php esc_html_e( 'Anything else?', 'projectsfile-restaurant-ordering' ); ?></legend>

						<?php if ( $settings->bool( 'checkout.show_order_notes', true ) ) : ?>
							<div class="projectsfile-field">
								<label for="projectsfile-note"><?php esc_html_e( 'Note for the restaurant', 'projectsfile-restaurant-ordering' ); ?> <small><?php esc_html_e( 'optional', 'projectsfile-restaurant-ordering' ); ?></small></label>
								<textarea id="projectsfile-note" name="customer_note" rows="2" maxlength="500"></textarea>
							</div>
						<?php endif; ?>

						<?php if ( $settings->bool( 'checkout.show_cutlery_optin', true ) ) : ?>
							<label class="projectsfile-check">
								<input type="checkbox" name="wants_cutlery" value="1">
								<span><?php esc_html_e( 'Send cutlery and napkins', 'projectsfile-restaurant-ordering' ); ?></span>
							</label>
						<?php endif; ?>
					</fieldset>
				<?php endif; ?>

				<fieldset class="projectsfile-step">
					<legend class="projectsfile-step__title"><?php esc_html_e( 'Payment', 'projectsfile-restaurant-ordering' ); ?></legend>

					<?php if ( empty( $gateways ) ) : ?>
						<p class="projectsfile-notice projectsfile-notice--warning"><?php esc_html_e( 'Online payment is not available right now. Please call the restaurant to order.', 'projectsfile-restaurant-ordering' ); ?></p>
					<?php else : ?>
						<div class="projectsfile-choices projectsfile-choices--stack">
							<?php
							/*
							 * Gateways are resolved against a draft order, so a method
							 * that does not support this service type never appears.
							 */
							$first = true;

							foreach ( $gateways as $gateway ) :
								?>
								<label class="projectsfile-choice">
									<input type="radio" name="payment_method" value="<?php echo esc_attr( $gateway->id() ); ?>" required <?php checked( $first ); ?>>
									<span class="projectsfile-choice__title"><?php echo esc_html( $gateway->title() ); ?></span>
									<?php if ( '' !== $gateway->description() ) : ?>
										<span class="projectsfile-choice__meta"><?php echo esc_html( $gateway->description() ); ?></span>
									<?php endif; ?>
								</label>
								<?php
								$first = false;
							endforeach;
							?>
						</div>
					<?php endif; ?>
				</fieldset>
			</div>

			<aside class="projectsfile-checkout__summary" aria-labelledby="projectsfile-summary-title">
				<div class="projectsfile-summary">
					<header class="projectsfile-summary__head">
						<h2 id="projectsfile-summary-title"><?php esc_html_e( 'Your order', 'projectsfile-restaurant-ordering' ); ?></h2>
						<a href="<?php echo esc_url( $back_url ); ?>"><?php esc_html_e( 'Add more', 'projectsfile-restaurant-ordering' ); ?></a>
					</header>

					<div class="projectsfile-cart" data-projectsfile-cart></div>

					<?php
					$loyalty = \ProjectsFile\Frontend\FrontendServiceProvider::loyalty_data();

					if ( has_filter( 'projectsfile_validate_coupon' ) ) :
						?>
						<div class="projectsfile-savings">
							<details class="projectsfile-savings__panel" data-projectsfile-promo<?php echo $cart->coupons() ? ' open' : ''; ?>>
								<summary><?php esc_html_e( 'Have a promo code?', 'projectsfile-restaurant-ordering' ); ?></summary>
								<div class="projectsfile-field">
									<label for="projectsfile-promo"><?php esc_html_e( 'Promo code', 'projectsfile-restaurant-ordering' ); ?></label>
									<div class="projectsfile-inline">
										<input type="text" id="projectsfile-promo" autocomplete="off" autocapitalize="characters" spellcheck="false" data-projectsfile-promo-input aria-describedby="projectsfile-promo-error">
										<button type="button" class="projectsfile-button" data-projectsfile-promo-apply><?php esc_html_e( 'Apply', 'projectsfile-restaurant-ordering' ); ?></button>
									</div>
									<p class="projectsfile-savings__error" id="projectsfile-promo-error" data-projectsfile-promo-error role="alert" hidden></p>
								</div>
							</details>
							<ul class="projectsfile-codes" data-projectsfile-promo-codes></ul>
						</div>
					<?php endif; ?>

					<?php if ( ! empty( $loyalty['enabled'] ) && $loyalty['balance'] > 0 ) : ?>
						<div class="projectsfile-savings" data-projectsfile-points data-balance="<?php echo esc_attr( (string) $loyalty['balance'] ); ?>" data-minimum="<?php echo esc_attr( (string) $loyalty['minimum'] ); ?>">
							<p class="projectsfile-savings__title"><?php esc_html_e( 'Reward points', 'projectsfile-restaurant-ordering' ); ?></p>
							<p class="projectsfile-savings__meta">
								<?php
								printf(
									/* translators: 1: points balance, 2: their value. */
									esc_html__( 'You have %1$s points, worth %2$s.', 'projectsfile-restaurant-ordering' ),
									esc_html( number_format_i18n( (int) $loyalty['balance'] ) ),
									esc_html( $loyalty['worth']->format() )
								);
								?>
							</p>
							<div class="projectsfile-field">
								<label for="projectsfile-points"><?php esc_html_e( 'Points to use', 'projectsfile-restaurant-ordering' ); ?></label>
								<div class="projectsfile-inline">
									<input type="number" id="projectsfile-points" min="0" max="<?php echo esc_attr( (string) $loyalty['balance'] ); ?>" step="1" inputmode="numeric" value="<?php echo esc_attr( (string) ( $cart->points() ?: '' ) ); ?>" data-projectsfile-points-input aria-describedby="projectsfile-points-status">
									<button type="button" class="projectsfile-button" data-projectsfile-points-apply><?php esc_html_e( 'Apply', 'projectsfile-restaurant-ordering' ); ?></button>
								</div>
								<p class="projectsfile-field__hint" id="projectsfile-points-status" data-projectsfile-points-status aria-live="polite"></p>
								<div class="projectsfile-savings__actions">
									<button type="button" class="projectsfile-link" data-projectsfile-points-max><?php esc_html_e( 'Use the most', 'projectsfile-restaurant-ordering' ); ?></button>
									<button type="button" class="projectsfile-link" data-projectsfile-points-clear><?php esc_html_e( 'Stop using points', 'projectsfile-restaurant-ordering' ); ?></button>
								</div>
							</div>
						</div>
					<?php elseif ( ! empty( \ProjectsFile\Plugin::instance()->get( \ProjectsFile\Modules\ModuleRegistry::class )->is_booted( 'loyalty' ) ) && ! is_user_logged_in() ) : ?>
						<p class="projectsfile-savings__meta projectsfile-savings">
							<a href="<?php echo esc_url( wp_login_url( (string) get_permalink() ) ); ?>"><?php esc_html_e( 'Sign in', 'projectsfile-restaurant-ordering' ); ?></a>
							<?php esc_html_e( 'to earn reward points and spend them on this order.', 'projectsfile-restaurant-ordering' ); ?>
						</p>
					<?php endif; ?>

					<button type="submit" class="projectsfile-button projectsfile-button--primary projectsfile-button--block projectsfile-button--lg" <?php disabled( empty( $gateways ) ); ?>>
						<span data-label><?php esc_html_e( 'Place order', 'projectsfile-restaurant-ordering' ); ?></span>
						<span data-projectsfile-cart-total></span>
					</button>

					<?php
					$terms = (int) $settings->int( 'checkout.terms_page_id', 0 );

					if ( $terms > 0 ) :
						?>
						<p class="projectsfile-summary__terms">
							<?php
							printf(
								/* translators: %s: link to the terms page. */
								esc_html__( 'By ordering you agree to our %s.', 'projectsfile-restaurant-ordering' ),
								'<a href="' . esc_url( (string) get_permalink( $terms ) ) . '">' .
									esc_html__( 'terms', 'projectsfile-restaurant-ordering' ) . '</a>'
							);
							?>
						</p>
					<?php endif; ?>
				</div>
			</aside>
		</form>

	<?php endif; ?>
</div>
