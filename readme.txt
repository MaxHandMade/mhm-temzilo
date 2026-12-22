=== MHM Temzilo – Service Appointments for WooCommerce ===
Contributors: maxhandmade
Tags: woocommerce, appointments, booking, scheduling, time slots
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.1
Requires Plugins: woocommerce
WC requires at least: 11.2
WC tested up to: 11.4
Stable tag: 1.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Service appointment booking for WooCommerce: customers pick a day and time on the Checkout block and pay in the same order.

== Description ==

MHM Temzilo turns a WooCommerce product into a bookable service. The customer chooses a day and time inside the
Checkout block and pays for the order in one step. The time slot is held while the payment is pending, so a time is
never booked by more customers than the product allows (one by default).

= For customers =

* Day strip and time grid inside the WooCommerce Checkout block, on desktop and mobile.
* One time or several times (also on different days) per order. For per-slot pricing the cart quantity follows the
  number of chosen times.
* Clear messages when a time was just taken, when no time is free in the booking window, or while times are loading.
* Appointment card on the thank-you page and in My account, with a calendar file (.ics) and a Google Calendar link.
* Emails: booking confirmed, reminder before the appointment, time changed, booking cancelled. Each email carries a
  calendar file.
* Change or cancel by yourself (when the shop allows it): on the order page, a logged-in customer can move a confirmed
  appointment to another free time or cancel it, within the shop's rules. A guest asks for a one-time link by email
  ("Send me a link", valid for 30 minutes).
* Short questions at checkout (for example "Any allergies?" or "Which room?"). The answers are saved with the booking and
  shown on the appointment card and in the emails.

= For the shop =

* Appointments list with Today / Upcoming / Past / Cancelled tabs, payment badges and CSV export that opens correctly in
  Excel with Turkish settings (UTF-8 BOM, `;` separator, formula-safe cells).
* Appointment detail: change the time (the new time is locked before the old one is released), cancel, mark completed or
  no-show, extend a bank-transfer payment window, full history.
* Add appointments by hand (phone or walk-in bookings).
* Working hours per weekday with several ranges, closed days and extra opening hours, booking rules (length, earliest and
  latest booking, break between appointments, payment hold times, reminder time).
* Per-product settings on the product's Temzilo tab: slot length, minimum and maximum number of slots, per-slot or fixed
  pricing, location, policy text.
* Customer self-service rules: let customers change the time or cancel on their own, set how many hours before the
  appointment this stops and how many changes one booking may have, and override the rules per product. Off by default;
  you turn it on in the settings. You get an email when a customer changes or cancels.
* Booking questions per product: up to 10 simple questions (short text, long text, choice, checkbox), each optional or
  required. Answers appear in the shop and customer emails, the appointment detail, the order box, the appointment card
  and the CSV export.
* Capacity per product: how many customers can book the same time, from 1 to 50 (default 1). With more than one seat the
  time picker shows the seats left and the Appointments list shows booked and total seats. Lowering the capacity never
  cancels existing bookings.

= Payments =

MHM Temzilo works with any payment method that supports the WooCommerce Checkout block.

* Card payments (any card gateway that supports the Checkout block): the time is held for the payment window; a failed payment keeps the hold so the
  customer can retry from the order-pay page. Card orders are never cancelled automatically.
* Bank transfer: the time is held until the transfer deadline; when it passes, the order is cancelled and the time opens
  again.
* Pay on site (cash on delivery) and free orders: the appointment is confirmed at once. Orders with a zero total (for
  example a 100 % coupon) show the payment state "Free" instead of "Paid".
* Late payments are handled safely: if the time is still free it is booked again, otherwise the shop gets a conflict email.

= Privacy =

* WordPress personal data export and erasure include appointments and their history.
* Personal details of past appointments are anonymised after a retention period you choose (default 24 months).
* Deleting the plugin keeps your data unless you turn on "Delete all Temzilo data when the plugin is deleted".
* Booking answers are personal data: they are stored on the order and with the booking, are included in the WordPress
  export, and are erased or anonymised together with the booking (including after the retention period). Please do not
  ask for sensitive data such as health information.
* Deleting all Temzilo data also removes booking answers stored on orders; the booking line on the order (date and time) stays as order history. Delete the plugin while WooCommerce is active so the answers are removed through WooCommerce.

== Requirements ==

* WordPress 7.0 or later, PHP 8.1 or later.
* WooCommerce 11.2 or later, with the Checkout block on the checkout page (the classic checkout shortcode cannot sell
  bookable services; the plugin shows a notice).
* MySQL or MariaDB with InnoDB.

== Installation ==

1. Install and activate WooCommerce, then install and activate MHM Temzilo from Plugins → Add Plugin.
2. The setup wizard opens after activation and walks you through your working hours, your bookable product and your checkout page. (You can skip it and run it again later from Temzilo → Settings.)
3. Fine-tune working hours and booking rules in Temzilo → Working hours.
4. To make another product bookable, tick "Bookable product" on its Temzilo tab and set the slot length. Set its capacity there if more than one customer can book the same time.
5. Make sure the checkout page uses the Checkout block.

== Frequently Asked Questions ==

= Does Temzilo work with coupons? =

Yes. Percentage coupons and fixed-amount-per-product coupons are applied by WooCommerce on top of the slot price. A
fixed-amount-per-product coupon follows WooCommerce's rule: the discount is multiplied by the quantity, which here is
the number of chosen times, so it applies once per chosen time, not once per order. A 100 % coupon makes the order free: the appointment is confirmed at once and
the payment state shows "Free".

= Can customers change or cancel their appointment? =

Only if you allow it. Turn on customer changes in Temzilo → Settings, then set the cut-off (hours before the
appointment) and the number of changes allowed. Logged-in customers use the buttons on their order page. Guests press "Send me a link" there and get a one-time link
by email, valid for 30 minutes. The emails themselves only link to the order page. Rules can be overridden per product.

A customer cancellation frees the time but never changes the WooCommerce order. It does not refund anything: the shop
refunds in WooCommerce if it wants to. The shop is told by email.

= A customer cancelled. Do I have to refund? =

That is your decision; Temzilo never moves money. The email to the shop, the order note and the appointment screen tell
you where you stand: the customer paid, was going to pay on site, or the booking was free. For a paid booking they also
name its share of the order (after discounts, tax included) when it can be worked out, so you know how much to refund
when the order holds several bookings. Open the order and use WooCommerce's own Refund button. Refunding the whole order cancels
all of its bookings.

= I customised the email templates. Will the booking answers show up? =

Not until you copy the new template. Overridden templates keep working as they are, but the answers are printed by the
updated `mhmtemzilo-booking-details.php` (HTML and plain text) in `templates/emails/`. Copy it to your theme's
`woocommerce/emails/` folder again and re-apply your changes.

== Screenshots ==

1. The time picker at checkout: the customer picks a day, then one or more free times, and sees the total.
2. The Appointments list in the admin, with today, this week, awaiting payment and pay-on-site counts.
3. An appointment's details, history and status actions, with a grid to move it to another time.
4. Working hours: a weekly schedule with a lunch break, closed days and extra open hours, and booking rules.
5. The setup wizard asks when you work and shows what customers will see at checkout.
6. Settings: your bookable products, the cancellation policy and how long personal details are kept.

== External services ==

MHM Temzilo makes no server-side calls to external services. Nothing is sent from your server to a third party, and the plugin loads no remote scripts, fonts or images.

One link goes to a third party, and only when a customer clicks it: the "Google Calendar" button on the appointment card (thank-you page and My account). It opens https://calendar.google.com/calendar/render in a new tab, with the appointment in the address so Google can pre-fill an event:

* the service name (event title),
* the start and end time of the appointment,
* the site name (event details),
* the appointment location, if you set one on the product.

No customer name, email address or phone number is part of the link. Nothing is sent until the customer clicks, and the customer then decides in Google Calendar whether to save the event. This is a service of Google LLC: [Terms of Service](https://policies.google.com/terms) · [Privacy Policy](https://policies.google.com/privacy).

The calendar file (.ics) in the emails and on the appointment card is created on your own site and is not sent to any service.

== Languages ==

English source strings with complete Turkish (tr_TR), German (de_DE), Spanish (es_ES), French (fr_FR), Portuguese (Brazil, pt_BR), Italian (it_IT), Dutch (nl_NL) and Polish (pl_PL) translations included. The German, Spanish, French, Portuguese, Italian, Dutch and Polish translations are machine translations awaiting native review; corrections are welcome on translate.wordpress.org. If a WordPress.org language pack exists for your language it is used first; the bundled translation fills any text the pack lacks. Dates, times and prices follow the
WordPress and WooCommerce settings.

== For developers ==

MHM Temzilo offers general extension points: PHP actions and filters (for example after a booking is saved, when working hours, booking rules or a product's schedule settings change, for each free time sent to the time picker, for the card hold time) and JavaScript filters for the time picker and the admin screens. Names, arguments and return values are listed in the hooks reference: https://github.com/MaxHandMade/mhm-temzilo/blob/main/docs/hooks.md

== Source code ==

The plugin ships compiled JavaScript and CSS. The full source, including the unminified React sources, is public at https://github.com/MaxHandMade/mhm-temzilo

To build the plugin from source, from a clean checkout run:

`composer install --no-dev && npm ci && npm run build`

== Changelog ==

= 1.4.1 - 2026-12-22 =
* Fixed: when a cancelled order is paid later, its appointment is booked again if the time is still free, with an order note. If the time is taken, the shop gets a warning email. An appointment that you or the customer cancelled is never booked again, but you are told that money arrived for it, also when only some of the times in the order were cancelled.
* Fixed: an order that the shop switches to cash on delivery keeps its appointment.
* Fixed: the break between appointments is added once, after the last of the back-to-back times in one order. Until now, two times in a row could not be booked together when a break was set. When the last time is cancelled or moved, the break moves with the run.
* Fixed: the setup wizard shows and saves the regular price. A sale price stays as it is.
* Fixed: up to 10 orders waiting for a bank transfer can hold times from the same IP address (it was 2), so customers on a shared network are not turned away. The limits for card payments and for one visitor stay at 2.
* Fixed: when the customer's email address, name or phone is corrected in the order, emails, calendar files, the appointments screen and the CSV export use the corrected details. The personal data export and eraser also find the appointment by the corrected email address.
* Fixed: on the order payment page, a payment attempt without accepting the terms no longer holds the time.
* Fixed: after a product is no longer offered for booking, its existing appointments keep that product's own change and cancel rules.
* Fixed: two change requests sent at the same moment can no longer exceed the number of changes you allow.
* Fixed: the CSV export includes all appointments; it used to stop at 10,000 rows without saying so.
* Developers: `mhmtemzilo_conflict` can also carry the reason `released_order_active`.

= 1.4.0 - 2026-12-22 =
* New: after a cancellation, the shop email, the order note and the appointment screen say whether the customer paid, was going to pay on site or paid nothing, and name the booking's share of a paid order when it can be worked out. Temzilo never creates a refund.
* New: the screen of a cancelled, paid appointment links to the order until you refund it.
* Fixed: a policy text or a product name with an HTML entity (for example `&quot;`) no longer hides the customer's change and cancel buttons, and such a question no longer opens the question editor empty.
* Fixed: on sites without an object cache, requests that arrive at the same moment are all counted by the rate limit.
* Fixed: the setup wizard preview shows start times in the site's time format.
* Fixed: when a customer picks several times quickly, the cart quantity follows the last choice.
* Fixed: after a customer moves an appointment, the change and cancel section shows the new time and deadline without a reload.
* Fixed: a time change made by the shop with "Count this as a change (the customer asked)" ticked now uses up one of the customer's online changes.
* Fixed: when nothing was paid (free or pay on site), the customer who cancels online is no longer told about refunding a payment.
* Fixed: order items no longer show an empty "Appointment:" line when all their appointments are cancelled.

= 1.3.1 - 2026-12-17 =
* Fixed: tested with WordPress 7.2.
* Fixed: times in the time pickers (checkout, change time, admin) follow the site's time format, like the order page and emails.
* Fixed: the customer's change-time picker opens on the first bookable day (opening hours and lead time) instead of today.
* Fixed: after a customer cancels online, keyboard focus moves to the confirmation message.
* Fixed: the "Awaiting payment" counter on the Appointments screen is now called "Awaiting transfer"; it counts held bank transfers only.
* Developers: the `mhmtemzilo_availability_slot` filter also receives `end`, the end time in the site's time format.

= 1.3.0 - 2026-12-06 =
* New: customers can change the time or cancel a confirmed appointment on their order page (guests get a one-time link by email). Off by default; you set the cut-off hours and the number of changes under Temzilo → Settings, and can override them per product. The shop is told by email.
* New: booking questions. Add up to 10 questions to a product (text, long text, choice, checkbox). Answers are saved with the booking and shown in the shop and customer emails, the appointment detail, the order box, the appointment card and the CSV export.
* New: booking answers are covered by the WordPress personal data export, erasure and the retention period, and are removed when "Delete all Temzilo data when the plugin is deleted" is on.
* Changed: orders with a zero total show the payment state "Free" instead of "Paid".
* Changed: Turkish and Dutch translations follow the WordPress glossaries more closely.
* Changed: updated build tooling (no change for the shop).
* Note: email templates overridden in a theme keep working but do not show the answers until you copy the new `mhmtemzilo-booking-details.php`.

= 1.2.1 - 2026-11-30 =
* New: first release on WordPress.org.
* New: French (fr_FR), Portuguese (Brazil, pt_BR), Italian (it_IT), Dutch (nl_NL) and Polish (pl_PL) translations bundled next to Turkish, German and Spanish.

= 1.2.0 - 2026-11-30 =
* New: first public release as MHM Temzilo (slug mhm-temzilo), published on GitHub.
* New: capacity per product. Up to 50 customers can book the same time; the time picker shows the seats left, and the Appointments list shows booked and total seats. Lowering the capacity keeps existing bookings and blocks new ones above the limit.
* New: German (de_DE) and Spanish (es_ES) translations bundled next to Turkish.
* Changed: when two customers take the last seat at the same moment, one gets it and the other sees that the time was just taken, never an error page.
* Changed: the calendar file attached to emails is written with the WordPress file system API; a failure is logged and the email is still sent.
* Changed: stricter escaping and request handling on the admin screens and the calendar file link.

Earlier versions were distributed privately under a different name. Version 1.2.0 and later install fresh: they do not read their data.

== Upgrade Notice ==

= 1.4.1 =
Customers can book back-to-back times when you use a break, and a cancelled order that is paid later gets its appointment back or a warning. No database change.

= 1.4.0 =
After a cancellation the shop sees whether money has to go back and how much. Also fixes missing change and cancel buttons when a policy text contains an HTML entity.

= 1.3.1 =
WordPress 7.2 compatibility and small time-picker fixes. No database change.

= 1.3.0 =
Adds one database column (answers); no data is moved.

= 1.2.1 =
First WordPress.org release of MHM Temzilo, with five more bundled translations.

= 1.2.0 =
First public release of MHM Temzilo.
