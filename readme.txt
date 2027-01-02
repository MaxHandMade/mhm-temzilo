=== MHM Temzilo – Appointment Booking for WooCommerce ===
Contributors: maxhandmade
Tags: woocommerce, appointments, booking, scheduling, appointment booking
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.2
Requires Plugins: woocommerce
WC requires at least: 11.2
WC tested up to: 11.4
Stable tag: 1.7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Appointment booking for WooCommerce: customers pick a day and time at checkout and pay in the same order. Reminders, calendar file, self-service.

== Description ==

MHM Temzilo turns a WooCommerce product into a bookable service. The customer chooses a day and time inside the
Checkout block and pays for the order in one step. The time slot is held while the payment is pending, so a time is
never booked by more customers than the product allows (one by default).

It is made for small businesses that work from one calendar, such as a hairdresser, a consultant or a tutor. Two different
services are never booked for the same moment; one service can take several customers at once if you allow it.

Setup guide and help in nine languages: [MHM Temzilo documentation](https://maxhandmade.github.io/mhm-temzilo-docs/).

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
* Short questions at checkout (for example "Any allergies?"). The answers are shown on the
  appointment card and in the emails.

= For the shop =

* Appointments list with Today / Upcoming / Past / Cancelled tabs, payment badges and CSV export that opens correctly in
  Excel with Turkish settings (formula-safe cells).
* CSV import: bring your upcoming appointments from another booking tool. Every row is checked before anything is added,
  and the import can be undone.
* Appointment detail: change the time (the new time is locked before the old one is released), cancel, mark completed or
  no-show, extend a bank-transfer payment window, full history.
* Add appointments by hand (phone or walk-in bookings).
* Calendar subscription: see your confirmed appointments in Google Calendar, Thunderbird or another calendar app through a secret
  address (off by default).
* Working hours per weekday with several ranges, closed days and extra opening hours, booking rules (length, earliest and
  latest booking, break between appointments, payment hold times, reminder time).
* Own working hours per service: general hours or its own week. Closed days still apply to it, extra opening hours do not.
* Per-product settings on the product's Temzilo tab: slot length, minimum and maximum number of slots, per-slot or fixed
  pricing, location, policy text.
* Customer self-service (off by default): let customers change the time or cancel, up to how many hours before and how
  many times, with other rules per product. You get an email each time.
* Booking questions per product: up to 10 questions (short text, long text, choice, checkbox), each optional or
  required. Answers appear in the emails, the appointment detail, the order, the appointment card and the CSV export.
* Capacity per product: how many customers can book the same time, from 1 to 50 (default 1). With more than one seat the
  time picker shows the seats left and the Appointments list shows booked and total seats. Lowering the capacity never
  cancels existing bookings.

= Payments =

MHM Temzilo works with any payment method that supports the WooCommerce Checkout block.

* Card payments: the time is held for the payment window; a failed payment keeps the hold so the
  customer can retry from the order-pay page. Card orders are never cancelled automatically.
* Bank transfer: the time is held until the transfer deadline; when it passes, the order is cancelled and the time opens
  again.
* Pay on site (cash on delivery) and free orders: the appointment is confirmed at once. Orders with a zero total (for
  example a 100 % coupon) show the payment state "Free" instead of "Paid".
* Late payments are handled safely: if the time is still free it is booked again, otherwise the shop gets a conflict email.

= Privacy =

* WordPress personal data export and erasure include appointments and their history.
* Personal details of past appointments are anonymised after a retention period you choose (default 24 months).
* When you erase a customer who still has an upcoming appointment, WordPress shows you which one stays booked.
* Booking answers are personal data: they are stored on the order and with the booking, are included in the WordPress
  export, and are erased or anonymised together with the booking (including after the retention period). Please do not
  ask for sensitive data such as health information.

== Requirements ==

* WordPress 7.0 or later, PHP 8.2 or later.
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

= Can two services be booked at the same time? =

No. Two different services cannot be booked for the same moment, also when each has its own working hours.

= What happens to my data when I delete the plugin? =

It is kept unless you turn on "Delete all Temzilo data when the plugin is deleted". Deleting all Temzilo data also
removes booking answers stored on orders; the booking line on the order (date and time) stays as order history. Delete
the plugin while WooCommerce is active so the answers are removed through WooCommerce.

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

The calendar subscription is off by default. If you turn it on in Temzilo → Settings, your site offers a list of your appointments at a secret address. If you give that address to a calendar service or app (for example Google Calendar or Thunderbird), that service fetches the list from your site, on its own schedule. The list covers appointments from the last 30 days on and contains:

* the service name, the start and end time, and the location, if you set one on the product,
* the order number and your site name,
* the customer's name, only if you turn on "Also show the customer's name".

Phone numbers, email addresses and booking answers are never part of the list. Anyone who knows the address can see the list, so keep it private. Your site sends nothing by itself; the terms of the calendar service you choose apply to what it fetches. You can create a new address at any time, which stops the old one, or turn the subscription off.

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

= 1.7.0 - 2026-12-31 =
* New: import upcoming appointments from a CSV file, from another booking tool or a spreadsheet. Temzilo → Appointments → Import CSV. You see for every row whether it can be added before anything is saved. Nobody gets a confirmation email, and you can undo the last import for 30 days.
* Changed: help links also open the German, Spanish, French, Italian, Dutch, Polish and Brazilian Portuguese documentation. Until now they knew only English and Turkish.
* Fixed: in "Change time", days without a free time are shown as closed.
* Fixed: a guest who has no changes left is told that the appointment can only be cancelled. Until now the order page still offered to change it.
* Fixed: at checkout, old times can no longer be chosen while new ones load, a new "Place order" attempt removes the message of the last one, and the day arrows point the right way in right-to-left languages.
* Fixed: raising the capacity of a service removes a warning that no longer applies.
* Fixed: when a booking could not be saved after several attempts because of an error, the order note no longer says that the order was busy.
* Fixed: the personal data export no longer skips or repeats an appointment when another one is added or deleted while it runs.
* Fixed: deleting the plugin with its data also removes the booking answers from orders in very large shops.

Older versions are listed in the [full changelog](https://github.com/MaxHandMade/mhm-temzilo/blob/main/CHANGELOG.md).

== Upgrade Notice ==

= 1.7.0 =
Import upcoming appointments from a CSV file, and small fixes at checkout and in the admin. No database change.
