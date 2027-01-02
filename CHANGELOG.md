# Changelog

All notable changes to MHM Temzilo. Versions follow [Semantic Versioning](https://semver.org/). Versions before 1.2.0
were released under an earlier name; their entries describe them as they shipped, with the old name removed.

## 1.7.0 — 2026-12-31

### Added
- Import upcoming appointments from a CSV file, from another booking tool or a spreadsheet. Temzilo → Appointments →
  Import CSV. You see for every row whether it can be added before anything is saved. Nobody gets a confirmation
  email, and you can undo the last import for 30 days.

### Changed
- Help links also open the German, Spanish, French, Italian, Dutch, Polish and Brazilian Portuguese documentation.
  Until now they knew only English and Turkish.

### Fixed
- In "Change time", days without a free time are shown as closed.
- A guest who has no changes left is told that the appointment can only be cancelled. Until now the order page still
  offered to change it.
- At checkout, old times can no longer be chosen while new ones load, a new "Place order" attempt removes the message
  of the last one, and the day arrows point the right way in right-to-left languages.
- Raising the capacity of a service removes a warning that no longer applies.
- When a booking could not be saved after several attempts because of an error, the order note no longer says that the
  order was busy.
- The personal data export no longer skips or repeats an appointment when another one is added or deleted while it
  runs.
- Deleting the plugin with its data also removes the booking answers from orders in very large shops.

## 1.6.0 — 2026-12-24

### Added
- Own working hours per service: on the product's Temzilo tab a service can use the general working hours or its own
  week. Closed days still apply to it, extra opening hours do not. The Working hours screen lists these services, and the
  setup counts their hours. When new hours leave booked appointments outside them, you are told; they are not cancelled.

### Changed
- PHP 8.2 or newer is required. Sites on PHP 8.1 see the update but cannot install it, and stay on 1.5.2 until PHP is
  updated.

### Fixed
- On the day the clocks go forward, times in the skipped hour are no longer offered as later times, so no time appears
  twice in the booking calendar or in the admin time list.
- In time zones where the clock change skips midnight (for example Chile), the last day of the booking calendar was
  missing when the shown dates included that day.
- Typing an end time that starts with 0, such as 09:00, no longer turns into 09:59 in the working hours.
- When the next free day is further ahead, the row of days at checkout and in "Change time" moves to it. Before, only
  closed days could be in view.
- A cart with a quantity above 1 of a fixed-price service could not be ordered. The quantity goes back to 1 when a time is
  chosen, and "Sold individually" is kept when the product is saved.

### Developers
- New filters `mhmtemzilo_calendars`, `mhmtemzilo_weekly_hours`, `mhmtemzilo_date_exceptions` and
  `mhmtemzilo_busy_times`, the action `mhmtemzilo_reminder_due`, the window event `mhmtemzilo-refresh-times` and the
  read functions `mhmtemzilo_get_appointment()` and `mhmtemzilo_get_appointments()`. See [docs/hooks.md](docs/hooks.md).

## 1.5.2 — 2026-12-24

### Fixed
- When an order is set to "Refunded" and WooCommerce has nothing left to refund (a free order, or an order that was
  refunded before and became active again), its appointments are cancelled and their times become free.
- When the settings or the working hours cannot be saved, the page says so. Until now it could say they were saved.
- An appointment marked as conflict can get its own time back when that time is free. The time picker used to show it as
  the current time, which cannot be picked.
- The appointment of a free order that becomes active again is shown as "Free" instead of "Paid". The appointment of a
  refunded order is shown as "Refunded", also when the order total was raised after the refund.
- When creating a new calendar address ends with an error, the settings page shows the address that works now.

## 1.5.1 — 2026-12-23

### Fixed
- Turning the calendar subscription on always creates a new secret address. An address that could not be removed when
  the subscription was turned off no longer works after it is turned on again.
- The appointment of a fully refunded order that becomes active again is shown as "Refunded" instead of "Paid". When the
  shop sets a new time for it, it takes the payment status of the order again.
- When the secret calendar address cannot be saved, the settings page says so.
- The settings cannot be saved while a new calendar address is being created; before, the old address could stay on the
  page.
- Screen readers announce that the calendar address was copied.

## 1.5.0 — 2026-12-23

### Added
- Calendar subscription: a secret, read-only address with your confirmed appointments for Google Calendar,
  Thunderbird or another calendar app. It is off by default. The customer's name is included only if you turn that on;
  phone number, email address and booking answers never are. A new address can be created at any time and stops the old one.

### Fixed
- When a break is set, a time that was moved away can be moved back next to the other times of the same order, also in
  front of them or between them. The break stays at the end of the run.
- The break after a completed or no-show appointment stays when the next time of the same order is cancelled or moved.
- When reminders are turned on or the reminder time is changed, appointments that are already booked follow the new
  setting.
- When a fully refunded order becomes active again, its times are not booked again; the shop gets an order note and an
  email. The same happens after a partial refund when it is not clear which times the customer keeps. A small goodwill
  refund changes nothing: all times come back.
- Cancelling or deleting an order also closes its appointments that are marked as conflict.
- Erasing a customer's personal data names the upcoming appointments that stay booked, in the WordPress tool and as an
  order note when WooCommerce erases an order.
- When the email address in an order was corrected, the personal data export and eraser no longer match the appointment
  by the old address. The eraser replaces the old address in the appointment.
- A time that stayed blocked after an interrupted database connection becomes free again by itself.

### Developers
- `mhmtemzilo_conflict` can also carry the reasons `refunded_order_active` and `partly_refunded_order_active`.

## 1.4.1 — 2026-12-22

### Fixed
- When a cancelled order is paid later, its appointment is booked again if the time is still free, with an order note.
  If the time is taken, the shop gets a warning email. An appointment that you or the customer cancelled is never
  booked again, but you are told that money arrived for it, also when only some of the times in the order were
  cancelled.
- An order that the shop switches to cash on delivery keeps its appointment.
- The break between appointments is added once, after the last of the back-to-back times in one order. Until now, two
  times in a row could not be booked together when a break was set. When the last time is cancelled or moved, the
  break moves with the run.
- The setup wizard shows and saves the regular price. A sale price stays as it is.
- Up to 10 orders waiting for a bank transfer can hold times from the same IP address (it was 2), so customers on a
  shared network are not turned away. The limits for card payments and for one visitor stay at 2.
- When the customer's email address, name or phone is corrected in the order, emails, calendar files, the appointments
  screen and the CSV export use the corrected details. The personal data export and eraser also find the appointment
  by the corrected email address.
- On the order payment page, a payment attempt without accepting the terms no longer holds the time.
- After a product is no longer offered for booking, its existing appointments keep that product's own change and
  cancel rules.
- Two change requests sent at the same moment can no longer exceed the number of changes you allow.
- The CSV export includes all appointments; it used to stop at 10,000 rows without saying so.

### Developers
- `mhmtemzilo_conflict` can also carry the reason `released_order_active`.

## 1.4.0 — 2026-12-22

### Added
- After a cancellation, the shop email, the order note and the appointment screen say whether the customer paid, was
  going to pay on site or paid nothing, and name the booking's share of a paid order when it can be worked out. Temzilo
  never creates a refund.
- The screen of a cancelled, paid appointment links to the order until the shop refunds it.

### Fixed
- A policy text or a product name with an HTML entity (for example `&quot;`) no longer hides the customer's change and
  cancel buttons, and such a question no longer opens the question editor empty.
- On sites without an object cache, requests that arrive at the same moment are all counted by the rate limit.
- The setup wizard preview shows start times in the site's time format.
- The first bookable day is looked up only when the customer can open the time picker.
- When a customer picks several times quickly, the cart quantity follows the last choice (the order used to be refused
  once with a quantity message).
- After a customer moves an appointment, the change and cancel section shows the new time and deadline without a reload.
- A time change made by the shop with "Count this as a change (the customer asked)" ticked now uses up one of the
  customer's online changes, as the label says. Untick it when the shop needs the change.
- The cancel dialog and the cancellation email no longer mention refunding a payment when nothing was paid (free, or pay
  on site).
- Order items no longer show an empty "Appointment:" line when all their appointments are cancelled.
- The times in the change-time picker fit their buttons on a phone with a 12-hour clock.
- Long weekday names (for example "Cumartesi") no longer touch the edges of the date box on the appointment card.

## 1.3.1 — 2026-12-17

### Fixed
- Tested with WordPress 7.2.
- Times in the time pickers (checkout, change time, admin) follow the site's time format, like the order page and
  emails.
- The customer's change-time picker opens on the first bookable day (opening hours and lead time) instead of today.
- After a customer cancels online, keyboard focus moves to the confirmation message.
- The "Awaiting payment" counter on the Appointments screen is now called "Awaiting transfer": it counts held bank
  transfers only.

### Developers
- `mhmtemzilo_availability_slot`: `$slot` also holds `end`, the end time in the site's time format.

## 1.3.0 — 2026-12-06

### Added
- Customer self-service: customers can change the time or cancel a confirmed appointment on their order page (guests
  get a one-time link by email, valid for 30 minutes). Off by default; cut-off hours and the number of changes are set under Temzilo → Settings and can
  be overridden per product. The shop is told by email.
- Booking questions: up to 10 questions per product (text, long text, choice, checkbox) at checkout. Answers are shown in
  the shop and customer emails, the appointment detail, the order box, the appointment card and the CSV export.
- Booking answers are covered by the WordPress personal data export, erasure and retention, and are removed by "Delete
  all Temzilo data when the plugin is deleted".

### Changed
- Orders with a zero total show the payment state "Free" instead of "Paid".
- Turkish and Dutch translations follow the WordPress glossaries more closely.
- Updated build tooling.
- Adds one database column (`answers`); no data is moved.
- Hook reference: `Since` values start at 1.2.0, the first release with the `mhmtemzilo` prefix.

Email templates overridden in a theme keep working but do not show the answers until the new
`mhmtemzilo-booking-details.php` is copied.

## 1.2.1 — 2026-11-30

First release on WordPress.org.

### Added
- Bundled French (fr_FR), Portuguese (Brazil, pt_BR), Italian (it_IT), Dutch (nl_NL) and Polish (pl_PL) translations
  next to Turkish, German and Spanish.

## 1.2.0 — 2026-11-30

First public release under the name MHM Temzilo (slug `mhm-temzilo`), published on GitHub. It installs fresh: data of
the earlier versions is not read or carried over.

### Added
- Capacity per product: how many customers can book the same time, from 1 to 50 (default 1). With more than one seat
  the time picker shows the seats left and the Appointments list shows booked and total seats. Lowering the capacity
  keeps existing bookings and blocks new ones above the limit; raising it applies to times that have no bookings yet.
- Bundled German (de_DE) and Spanish (es_ES) translations next to Turkish.

### Changed
- New name, slug and text domain `mhm-temzilo`. Stored data uses neutral names (tables, options, meta and scheduled
  jobs start with `mhmappt`).
- When two customers take the last seat at the same moment, one gets it and the other is told the time was just
  taken (409), never a server error. Insert failures are classified from the database error, with retries on deadlock
  and lock timeout.
- The calendar file attached to emails is written with the WordPress file system API (owner-only file); a failure is
  logged and the email is sent without it.
- Stricter escaping and request handling: CSV and calendar downloads stream through one helper, the calendar link reads
  registered query variables, the appointment detail is its own admin page, and the admin menu order is no longer
  changed.
- Requires `mhm/ui-core` 0.29.

## 1.1.0 — 2026-11-18

Prepared for the WordPress.org directory; it was not published there. Earlier versions were distributed privately.

- New: built for WordPress.org updates; the separate update screen is gone.
- New: documented hooks and filters for developers (PHP and JavaScript), listed in the hooks reference.
- Changed: every code path that writes an appointment now takes the same booking lock, so two customers cannot take
  the same time at the same moment.
- Changed: a WordPress.org language pack is used first; the bundled Turkish translation fills the gaps.
- Changed: the setup wizard's final step counts its own steps.
- Changed: stricter escaping, nonce and capability checks across the admin screens.
- Changed: an appointment can no longer be marked completed or no-show before it starts (the admin status route
  answers 409).

## 1.0.3 — 2026-11-16

### Fixed
- Running the setup wizard again no longer resets an existing bookable product's own length, minimum hours or pricing.
  Step 3 says when a product keeps its own length; the preview and the summary show that length.
- The default service type shows on the wizard summary even when no card was clicked.
- Appointment length is limited to 480 minutes on every save path (settings, product tab, wizard); the wizard rejects
  prices above 10^12 for simple products. An old out-of-range length no longer blocks saving other settings.
- An activation that cannot start the setup wizard (WP-CLI, network-wide, no user) clears an old redirect flag.

### Changed
- Requires `mhm/ui-core` 0.23.
- Update hint names the WordPress 7.1 menu: Plugins → Add Plugin → Upload Plugin.
- Settings → Bookable products says "Per slot", like the product tab; the payment check says where to turn a method on.
- Turkish admin texts use the informal voice used elsewhere in the plugin.

### Added
- Help links to the documentation site: wizard summary ("First-time setup guide") and checkout-check fixes. Turkish
  admins get the Turkish pages.

## 1.0.2 — 2026-11-16

### Added
- A setup wizard that opens after activation: service type and appointment length, working hours, the bookable product,
  a checkout page check, and a summary. It can be skipped and run again from the plugin's Settings page.
- A setup checklist on the Appointments page that shows what is still missing and hides itself once setup is complete.
- A "Bookable products" card on the plugin's Settings page and help text on the product fields.
- Turkish translations for all new texts.

### Changed

### Fixed
- The selected day and time are readable on themes that have no colour palette.
- Pressing Place order without choosing a time now shows the error, scrolls to the time picker and focuses it.
- Links that open in a new tab (Google Calendar on the appointment card, the update notice) now say so to screen
  readers.

## 1.0.1 — 2026-11-11

### Fixed
- Cancelling a booking in conflict (paid, its time taken by another booking) no longer says the time becomes free:
  the appointment detail confirmation and the order note now say it held no time.
- The customer's cancellation email no longer says the time slot was released; it says the booking has been cancelled
  (a bank-deadline cancellation keeps its own wording).
- `readme.txt` has its own changelog section instead of pointing to `CHANGELOG.md`, which is not shipped.
- Version header and tag now agree (1.0.1). Sites on 1.0.0-rc1 (header 1.0.0) see it as newer.

## 1.0.0-rc1 — 2026-11-10

First release candidate.

### Booking at checkout
- Day strip and time grid inside the WooCommerce Checkout block (desktop and 390 px mobile), single or multiple times
  per order, also across days.
- Per-slot pricing keeps the cart quantity equal to the number of chosen times; fixed pricing always has quantity 1.
- The server validates every request: booking window, 15-minute grid, opening hours, overlaps, duplicates, quantity,
  and the slot length always comes from the product, never from the browser.
- Two customers can never hold the same time: unit-level unique keys, named order/session/IP locks and row locks.
  The loser gets a 409 with the taken time and a refreshed list; the customer's details are kept.
- Hold quota: at most two orders awaiting payment per WooCommerce session and per IP address (429 above that).
- Classic checkout cannot sell bookable services (rejected before an order exists); shop managers see a notice.

### Payments and lifecycle
- Card payments hold the time for a configurable window (default 45 minutes, follows the PayTR timeout); a failed payment
  keeps the hold and the order-pay page can retry. Card orders are never cancelled automatically.
- Bank transfer holds until the deadline (default 24 hours, can be extended by the shop); then the order is cancelled
  and the time released.
- Pay on site and free orders confirm at once.
- Late payment after expiry rebooks the time when free, otherwise marks a conflict and emails the shop. Payments for
  superseded or admin-cancelled bookings never rebook silently.
- Full refund cancels the booking with a single cancellation email per order; partial refund changes nothing.
- Trashing or deleting an order releases its times (restoring the order does not bring the booking back).
- The order-pay page follows the shop's changes: a time the shop moved stays moved, a booking the shop cancelled is
  not taken again. Unexpected errors on the payment path show a neutral message, never internal details.
- Scheduled jobs carry the expected sequence and hold end, so stale jobs do nothing.

### Notifications
- WooCommerce emails: new booking (shop), booking conflict (shop), booking confirmed, reminder, time changed, booking
  cancelled (customer). Overridable templates, HTML and plain text.
- Calendar files (.ics) with stable UID and increasing SEQUENCE, including cancellations; Google Calendar link.
- Appointment card on the thank-you page and in My account; a paid booking in conflict shows a neutral note.

### Admin
- Admin menu: Appointments (tabs, stats, CSV export for Turkish Excel), appointment detail (reschedule with
  lock-before-release, cancel, completed, no-show, extend bank hold, history), manual appointments. Bookings in
  conflict can be given a new time or cancelled. CSV keeps the leading 0 of phone numbers.
- Working hours with several ranges per day, closed days and extra hours, booking rules, settings (policy text,
  retention, uninstall behaviour, email settings link). Only administrators can turn on data deletion at uninstall.
- Uninstall removes the plugin's scheduled jobs; with data deletion on, it also removes product settings and email
  settings.
- Product tab: bookable, slot length, minimum/maximum slots, pricing, location, earliest/latest booking, policy.

### Privacy
- Personal data exporter and eraser for appointments and their history.
- Automatic anonymisation after the retention period (default 24 months).

### Translations
- English source strings; complete Turkish (tr_TR) translation: `.po`, `.mo`, `.l10n.php` and JavaScript JSON files.

### Requirements
- WordPress 7.0+, PHP 8.1+, WooCommerce 11.2+ with the Checkout block, InnoDB.
