=== ProjectsFile Restaurant Ordering ===
Contributors: hamedsanei
Tags: restaurant, online ordering, food ordering, takeaway, delivery
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.0.26
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Commission-free online ordering for restaurants and takeaways: menu, basket, checkout, delivery or collection times and order tracking.

== Description ==

ProjectsFile Restaurant Ordering turns your WordPress site into your restaurant's own ordering system. Customers browse your menu, choose options, pay at checkout and follow their order live. You keep every order and every customer, and you pay no commission to anyone.

It works on its own and with any theme, including block themes. WooCommerce is not required.

= What customers get =

* **A fast menu** with photos, categories, a sticky category bar and dietary labels. On phones it becomes a one-thumb list, the way delivery apps work.
* **Options and extras** on each dish (sizes, toppings, sides) with the price updating as they choose.
* **A basket** that stays with them across visits, with an undo when they remove something by mistake.
* **One-page checkout**: delivery, collection or dine-in, then name, contact, address only when delivering, a time slot and payment.
* **Promo codes** at checkout.
* **Order tracking** with a live progress timeline, linked from the confirmation email.
* **A "My orders" page** where signed-in customers see every order they have placed.

= What the restaurant gets =

* **An orders screen** that refreshes itself, with a sound alert for new orders and one-click status changes.
* **Opening hours and time slots**, separately for delivery and collection, with lead times so the kitchen is never booked beyond what it can cook.
* **Minimum order amounts**, set separately for delivery and collection.
* **Payments**: cash on delivery, bank transfer, and card payments through Stripe.
* **Coupons and automatic offers**: percentage or fixed amount off, minimum spend, usage limits, start and end dates, and happy-hour windows.
* **Emails** for order confirmation and every status change.
* **Shortcodes, blocks and Elementor widgets** for the menu, basket, checkout, tracking, opening hours and an "Open now" badge.
* **Accessible by design**: keyboard operable, screen-reader labelled and reduced-motion aware.

= ProjectsFile Restaurant Ordering Pro =

Restaurants that also run tables, a kitchen or a delivery fleet can upgrade to [ProjectsFile Restaurant Ordering Pro](https://projectsfile.com/restaurant-ordering/), sold separately. It adds a till (point of sale), a kitchen display, table QR ordering, a live floor plan, table bookings, loyalty points, deals such as buy-one-get-one and meal bundles, multiple locations, delivery dispatch, SMS, automatic printing and sales reports. Everything in this free plugin keeps working on its own; nothing here is time-limited or locked.

== Installation ==

1. In your dashboard, go to **Plugins → Add New**, search for **ProjectsFile Restaurant Ordering** and click **Install Now**, then **Activate**.
2. ProjectsFile Restaurant Ordering creates the **Menu**, **Checkout**, **Track your order** and **My orders** pages for you. You can change them under **Restaurant → Settings → Pages**.
3. Add your dishes under **Restaurant → Menu Items**, and your categories under **Restaurant → Categories**.
4. Set your opening hours under **Restaurant → Manage → Opening hours**, then minimum orders under **Restaurant → Settings → Services** and how customers pay under **Restaurant → Settings → Payments**.
5. Visit your Menu page and place a test order.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No. ProjectsFile Restaurant Ordering has its own basket, checkout and orders. If you already run WooCommerce, ProjectsFile Restaurant Ordering can copy its orders into WooCommerce for your reporting, but it never needs it.

= Does ProjectsFile Restaurant Ordering take a commission? =

No. ProjectsFile Restaurant Ordering charges nothing per order. If you accept cards, Stripe charges its usual card fees to your own Stripe account.

= Which payment methods are included? =

Cash on delivery (or on collection), bank transfer, and card payments through Stripe. Each can be switched on or off under Restaurant → Settings → Payments.

= Will it work with my theme? =

Yes. ProjectsFile Restaurant Ordering uses its own scoped styles and has been tested with block themes such as Twenty Twenty-Five and with classic themes such as Astra. You can copy any template into `yourtheme/projectsfile/` to change its markup.

= Can I put the menu on any page? =

Yes. Use the `[projectsfile_menu]` shortcode or the Food Menu block. Restaurant → Help → Shortcodes & blocks lists every shortcode and its options.

= Is it translatable? =

Yes. Every string uses the `projectsfile-restaurant-ordering` text domain.

== Screenshots ==

1. The menu on a phone: categories, photos and a one-tap add button.
2. A dish with options, the price updating as the customer chooses.
3. One-page checkout with delivery, collection or dine-in, time slot, promo code and payment.
4. Live order tracking for the customer.
5. The orders screen for the restaurant.
6. Payment methods: cash, bank transfer and card payments through Stripe.

== External services ==

This plugin connects to one external service, and only if you turn it on.

**Stripe** (card payments). When you enable the Stripe payment method under Restaurant → Settings → Payments and enter your Stripe keys, and a customer chooses to pay by card, ProjectsFile Restaurant Ordering sends the order total, currency, order number, your site name and the customer's email address to Stripe's API (`https://api.stripe.com`). The customer is then taken to Stripe's secure payment page to enter their card, and returned to your site afterwards. Refunds you issue from the order screen are also sent to Stripe. Nothing is sent to Stripe while the Stripe method is switched off. Stripe is provided by Stripe, Inc.: [Terms of service](https://stripe.com/legal/ssa), [Privacy policy](https://stripe.com/privacy).

ProjectsFile Restaurant Ordering does not track you or your customers and does not contact any other server. The "ProjectsFile Restaurant Ordering Pro" links in the dashboard are plain links to the Pro page; following them is your choice.

== Changelog ==

= 1.0.26 =
* New: a Dark mode switch in the app's top bar. Each user's choice is saved and covers every Restaurant screen, including the dish editor.
* Fixed: after updating, the app could keep showing the old dark colours because the browser reused cached style files. Raising the version loads the new light theme.

= 1.0.25 =
* New: clicking Restaurant opens a full-screen restaurant app with its own sidebar, a title bar and an Exit to WordPress button. Every Restaurant screen opens inside it, in a light warm theme.
* New (Pro): Staff access. Choose which screens each staff role can use; unticking a box removes the permission itself, not only the menu link.
* Fixed: the buttons in the Add a dish drawer were unstyled.
* Fixed: staff without access to orders no longer see order totals or revenue on the Dashboard, and links to screens they cannot open are hidden.
* Fixed: a Manager could not open the Add a dish screen.
* Fixed: dishes with no price no longer appear on the menu with an Add button.

= 1.0.24 =
* Changed: receipt header and footer are now editable under Settings → Receipts.
* Fixed: the currency symbol in the dish price boxes is now clear and readable.
* Fixed: quantities must be whole portions in the basket; fractional dish quantities are refused.
* Fixed: the checkout page is available at its usual address again.
* Changed: the basket shows which table it is bound to.
* Fixed: the price symbol sits level with the price field.
* Fixed: per-customer coupon limits now apply to guest checkouts too.
* Fixed: a coupon's total-use cap can no longer be exceeded by simultaneous orders.
* Fixed: a tampered tip cookie could turn a percentage tip into a discount.
* Fixed: two simultaneous status changes on one order no longer send duplicate emails or points.
* Fixed: table bookings and wallet credit are protected against double use at the same moment.
* Fixed: a booking that failed to save no longer reports success.
* Fixed: orders can only be assigned to existing drivers.
* Fixed: deactivating or deleting the plugin clears all of its scheduled tasks.
* Fixed: a dish without a price (or with a negative one) can no longer be ordered; money fields refuse negative values.
* Fixed: an open basket now uses current prices for extras, and drops extras that were withdrawn.
* Fixed: webhook headers were malformed, so receivers could not read the event or verify the signature.
* Fixed: the plugin no longer changes the sender of every email the site sends, only its own.
* Fixed: the white-label setting now actually renames the plugin.
* Fixed: reservations and the waitlist show evening bookings on the right day.
* Fixed: the hourly sales chart uses the restaurant's timezone.
* Fixed: two orders placed at the same moment no longer clash on order number; daily numbers use the restaurant's date.
* Fixed: switching off an order type, QR ordering for a table, or rotating a table's QR code now takes effect on open baskets.
* Fixed: an email interrupted mid-send is retried instead of lost.
* Fixed: POS tickets use whole portions; the kitchen display refuses signed-in users without kitchen access.
* Changed: new installs number orders PF-.

= 1.0.23 =
* Fixed: a QR table scan no longer changes the cart on page load. It shows a confirmation page, and the table is set only when the customer presses Start ordering.
* Fixed: the Author URI resolves to the live site.

= 1.0.22 =
* Changed: all internal names now use ProjectsFile: shortcodes (projectsfile_menu, projectsfile_cart, etc.), CSS classes, option and capability names, and the PHP namespace.
* Changed: template overrides now live in yourtheme/projectsfile/.

= 1.0.21 =
* Changed: the plugin folder is now projectsfile-restaurant-ordering, so the Pro version replaces the free version in place instead of running beside it.

= 1.0.20 =
* Changed: renamed to ProjectsFile Restaurant Ordering. Your menu, orders and settings are untouched.
* Improved: the accent colour and the order-tracking refresh now load through the standard WordPress script and style queue.

= 1.0.19 =
* Improved: passes WordPress.org Plugin Check. Database queries name their tables through `%i` placeholders, and the remaining notices are explained in the code.
* Fixed: the readme title now matches the plugin name.

= 1.0.18 =
* Fixed: the Kitchen menu is back; it describes the kitchen display in ProjectsFile Restaurant Ordering Pro.
* Faster: the new-order alert no longer makes an extra request every time an admin screen opens, and pauses in hidden tabs.

= 1.0.17 =
* Fixed: on a site that had used ProjectsFile Restaurant Ordering Pro, the free plugin called itself "Pro" and showed a Kitchen screen that never loaded. The free plugin now ignores a leftover Pro licence.
* Fixed: the Table Booking block and Elementor widget no longer appear in the free plugin, where they showed an empty box or raw shortcode text.
* Fixed: the Help page and setup steps no longer list Pro-only shortcodes, links or a licence key.
* Fixed: three background jobs that only Pro uses are no longer scheduled.
* New: Restaurant → Get Pro describes what ProjectsFile Restaurant Ordering Pro adds and where to get it.

= 1.0.16 =
* Fixed: an offer with a code was given to every order when "Apply automatically" was also switched on.
* Fixed: a typed code could lose to a smaller automatic offer; the customer now gets the bigger saving.
* New: the order summary names the offer behind a discount.

= 1.0.15 =
* New: promo code box at checkout.
* New: "My orders" page and `[projectsfile_order_history]` shortcode for signed-in customers.
* New: Settings → Payments tab to switch cash, bank transfer and Stripe on or off and enter their details.
* New: `[projectsfile_open_status]` shortcode, an "Open now / Closed now" badge.
* Fix: percentage offers were applied as a hundredth of their value (20% off gave 0.2% off).
* Fix: on hosts with a server cache, a visitor could be shown another visitor's basket. Basket and checkout responses are now never cached.
* Fix: on themes that widen `alignwide` blocks (such as Astra), the menu touched the edges of the phone screen.
* Fix: entering a code without a promotions module no longer pretends to apply it.
* Improved: on phones, the dish price sits directly under the name.

= 1.0.14 =
* Redesigned storefront: menu, options sheet, basket drawer, checkout and order tracking.
* Inline form validation and an undo when removing a dish from the basket.

== Upgrade Notice ==

= 1.0.21 =
No change to how it works. Update recommended.

= 1.0.20 =
New name, same plugin. Nothing to do.

= 1.0.19 =
Code-quality release for the WordPress.org review. No change to how ProjectsFile Restaurant Ordering works.

= 1.0.18 =
Restores the Kitchen menu and makes wp-admin lighter on shared hosting.

= 1.0.17 =
Fixes the Kitchen screen that never loaded and the "Pro" label on sites that had used ProjectsFile Restaurant Ordering Pro. Update recommended.

= 1.0.16 =
Fixes percentage offers (they gave a hundredth of the intended discount), stops server caches from mixing up baskets, and stops offers with a code being applied without it. Update recommended.
