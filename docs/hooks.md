# MHM Temzilo hooks reference

MHM Temzilo exposes a small set of WordPress actions and filters so other plugins can read booking data and adjust a few values. Names, argument lists and return types listed here are a stable developer API.

## Hooks fired by Temzilo

One row per hook. `Since` is the first plugin version that fires the hook. Names with the `mhmtemzilo` prefix first shipped in 1.2.0 (earlier versions were released under a different name).

| Hook | Type | Arguments | Returns | Fires | Since |
| --- | --- | --- | --- | --- | --- |
| `mhmtemzilo_availability_slot` | filter | `array $slot`, `int $seats_left`, `int $capacity`, `int $product_id` | `array` | For every time returned by the availability REST route. `$slot` holds `start` and `label` (the time in the site's time format), plus `end` for customer-facing times (the end time in the same format, since 1.3.1; not present for admin times), plus `seatsLeft` and `capacity` when the product's capacity is above 1; extra keys you add are returned to the browser. A non-array return value is ignored and the original `$slot` is used. | 1.2.0 |
| `mhmtemzilo_after_booking_saved` | action | `int $reservation_id`, `string $context` | none | After the database transaction has committed, once for each reservation that was written. It never fires for a rolled-back change. `$context` is one of `claim`, `replace`, `reschedule`, `reclaim`, `status` (see below). | 1.2.0 |
| `mhmtemzilo_reservation_status` | action | `int $reservation_id`, `string $from`, `string $to`, `array $context` | none | After commit, when a reservation changes status (`$from` is an empty string for a new reservation). `$context` holds `notify` (bool), `reason` (string), `order_id` (int or null). For an appointment added by the CSV import it also holds `quiet` (`true`, since 1.7.0): do not notify anyone about it. Undoing an import deletes its untouched appointments without firing any hook. | 1.2.0 |
| `mhmtemzilo_reservation_rescheduled` | action | `int $reservation_id`, `\DateTimeImmutable $previous_start`, `bool $notify` | none | After commit, when a reservation was moved to another time. | 1.2.0 |
| `mhmtemzilo_hold_refreshed` | action | `int $order_id`, `\DateTimeImmutable $expires_at`, `list<int> $reservation_ids` | none | After commit, when the hold of an unpaid order was extended. | 1.2.0 |
| `mhmtemzilo_conflict` | action | `int $order_id`, `list<int> $reservation_ids`, `string $reason` | none | When a paid order could not get its time. `$reason` is `late_paid_taken`, `superseded_paid`, `admin_cancelled_paid`, `superseded_admin_cancelled_paid`, `released_order_active` (since 1.4.1), `refunded_order_active` or `partly_refunded_order_active` (both since 1.5.0). | 1.2.0 |
| `mhmtemzilo_schedule_changed` | action | none | none | After the weekly hours, the date exceptions, the booking rules or a product's schedule settings changed. | 1.2.0 |
| `mhmtemzilo_admin_page_data` | filter | `array $data`, `string $bundle` | `array` | Before the data for an admin screen is printed as `window.mhmTemziloAdmin`. `$bundle` is the screen name. | 1.2.0 |
| `mhmtemzilo_calendars` | filter | `list<int> $calendars`, `array $context` | `list<int>` | When times are listed for a new booking, when an order is placed on the checkout and when a booking is added on the admin screen: which calendars can serve the request, in order of preference. Every booking belongs to one calendar number; the default is `array( 1 )`. A time is offered when at least one calendar in the list is open and has a seat, and the seats shown are those of the best single calendar. Only whole numbers from 1 up count (digits as text too); other entries and repeats are dropped and the first 20 are kept. All times of one order are booked on the same calendar: the first in the list that has a seat for every one of them. An empty list means no times, and a new booking is refused. A return value that is not an array is ignored. `$context` always holds `product_id`, `variation_id` (0 for none), `purpose` (`customer` or `admin`), `request` (`\WP_REST_Request` or null) and `order` (`\WC_Order` or null). Placing an order asks twice, and both must get the same answer: first with `request` and `order`, then, right before the times are taken, with `order` only. If your answer depends on what the customer chose, write the choice to the order on `woocommerce_store_api_checkout_update_order_from_request` with a **priority below 10** and read it here from `order`: the first question is asked on that action at priority 10, so a callback at 10 or later is too late. See [A calendar chosen by the customer](#a-calendar-chosen-by-the-customer). Do not read the choice from `request` alone: paying for an existing order, on its classic payment page or through the Store API, asks only once, with `order` and no `request`. There the answer is ignored while the order still holds its times, and used when its hold has run out. Not asked for a stored booking, which keeps its own calendar. | 1.6.0 |
| `mhmtemzilo_weekly_hours` | filter | `array $week`, `array $context` | `array` | When the open hours of a service on a calendar are worked out: listing times, checking a chosen time, and finding bookings outside working hours. `$week` holds the working hours of the service: its own hours when it has them, the shop's working hours otherwise. It is a list of exactly seven days, `0` = Monday to `6` = Sunday; each day is a list of `array( 'from' => '09:00', 'to' => '12:00' )`, and an empty list is a closed day. Times are local, on a 15-minute step, up to `24:00`; ranges of a day must not overlap. An answer that breaks any of these rules is ignored as a whole and the original week is used. `$context` holds `product_id` and `calendar`. See [Rules for hours and busy times](#rules-for-hours-and-busy-times). | 1.6.0 |
| `mhmtemzilo_date_exceptions` | filter | `array $exceptions`, `array $context` | `array` | Together with `mhmtemzilo_weekly_hours`, for the dates being looked at. `$exceptions` is a list of `array( 'date' => '2031-07-14', 'from_time' => '10:00', 'to_time' => '11:00', 'type' => 'closed' )`. `type` is `open` or `closed`; both times `null` means the whole day; a closed entry wins over an open one. For a service with its own hours the list holds only the shop's `closed` entries: extra opening hours of the shop do not apply to it. `$context` holds `product_id`, `calendar`, and `from` and `to`: the first and last local date (`Y-m-d`, both included). Your list replaces the original one, so add to it to keep the shop's own dates. Entries that are not valid, or whose date is outside `from` to `to`, are dropped one by one; a return value that is not an array is ignored. See [Rules for hours and busy times](#rules-for-hours-and-busy-times). | 1.6.0 |
| `mhmtemzilo_busy_times` | filter | `array $busy`, `array $context` | `array` | When times are listed, and again right before a new start is written (placing an order, paying for an order whose time has to be taken again, adding or moving a booking): when is this calendar busy elsewhere? `$busy` starts empty; return a list of `array( 'from' => \DateTimeImmutable, 'to' => \DateTimeImmutable )`. Entries of any other form, that do not start before they end, or that lie outside the asked range are dropped. A time whose appointment, including the break it will carry, overlaps a busy period is not offered, and it is refused like a time that was just taken; periods that only touch do not overlap. Busy times do not change the opening hours: the other times of the day stay where they are, a day without a free time still counts as open, and bookings outside working hours are counted without them. `$context` holds `product_id`, `calendar`, `from` and `to` (`\DateTimeImmutable`, UTC), `purpose` (`customer` or `admin`) and `exclude_reservations` (`list<int>`): bookings of the asker that are being moved or replaced. If you copy bookings made by this plugin to another calendar, leave out **all** of those copies: the plugin already counts its own bookings, and in a service with several seats the copy of one customer's booking would close the time for the others. `exclude_reservations` is not enough for that: it names only the asker's own bookings. Not asked for a time the booking already holds, and never for a late payment: a paid booking is not refused because of a busy time. See [Rules for hours and busy times](#rules-for-hours-and-busy-times). | 1.6.0 |
| `mhmtemzilo_outside_hours_batch` | filter | `int $batch` | `int` | Page size (default `500`) used when bookings outside working hours are looked for: on the schedule screen, and when saving a product changes the hours of a service. | 1.2.0 |
| `mhmtemzilo_contact_url` | filter | `string $url` | `string` | Link shown when the booking horizon has no free times. Default is a `mailto:` link to the WooCommerce sender address, or an empty string. | 1.2.0 |
| `mhmtemzilo_card_hold_minutes` | filter | `int $minutes` | `int` | Minutes a card payment holds its time (minimum 15). | 1.2.0 |
| `mhmtemzilo_transfer_methods` | filter | `list<string> $gateway_ids` | `list<string>` | Payment gateway ids treated as bank-transfer style (on-hold with a deadline). | 1.2.0 |
| `mhmtemzilo_lock_timeout` | filter | `int $seconds` | `int` | Seconds to wait for a booking lock (default `10`; clamped to 0-60). A write that touches several calendars locks them one after another within this one wait; it is not counted again for each calendar. | 1.2.0 |
| `mhmtemzilo_self_service_allowed` | filter | `bool $allowed`, `\MhmTemzilo\Reservation\Reservation $reservation`, `string $action`, `string $reason` | `bool` | When a customer's cancel or reschedule request is checked. `$action` is `cancel` or `reschedule`; `$reason` is empty when the request is allowed, otherwise a short code. Returning `false` refuses the request; returning `true` never allows a request the built-in rules refused (only confirmed appointments can pass). | 1.3.0 |
| `mhmtemzilo_customer_changed` | action | `int $reservation_id`, `string $action`, `array $data` | none | After commit, when a customer cancelled or moved their own appointment from the order page. `$action` is `cancel` or `reschedule`. For `reschedule`, `$data` holds `from` and `to` (ISO 8601 times); for `cancel` it is empty. Informational only: it does not change what the customer may do. | 1.3.0 |
| `mhmtemzilo_product_questions` | filter | `array $questions`, `int $productId` | `array` | The list of questions a service asks the customer (up to 10; the parent product's list for variations). The returned list is sanitized again: invalid entries, duplicate ids and everything past the tenth are dropped. It cannot add questions the validation would reject. | 1.3.0 |
| `mhmtemzilo_validate_answers` | filter | `?\WP_Error $error`, `array $snapshot`, `\MhmTemzilo\Product\BookableProduct $product` | `?\WP_Error` | At checkout, after the built-in checks of the customer's answers passed. `$snapshot` is the list that will be stored (`id`, `label`, `type`, `value`). Return a `WP_Error` to stop the order with a 400 error (its code and message are shown to the customer); return `null` to accept. It can only add an error: it cannot change the answers. | 1.3.0 |
| `mhmtemzilo_csv_columns` | filter | `array $columns` | `array` | The appointment CSV export. `$columns` starts empty; add entries of the form `'Column header' => callable( \MhmTemzilo\Reservation\Reservation $reservation ): string`. They are appended after the built-in columns (the last built-in one is "Answers"). A return value that is not an array is ignored, entries whose value is not callable are dropped, and every cell goes through the same spreadsheet-formula protection as the built-in cells. | 1.3.0 |
| `mhmtemzilo_reminder_due` | action | `int $reservation_id` | none | In the background task that sends the reminder, when the reminder moment of a booking has come: once per booking and time, after the booking was recorded as reminded and the plugin's own reminder email was handed over. A moved booking fires again for its new time. It follows the conditions of that email: the booking is confirmed, reminders are switched on, the customer is to be notified and the start is still ahead; a booking confirmed after its reminder moment gets none. It fires also when that email is switched off in WooCommerce or fails to send. It runs after the database transaction has committed, with no booking locks held. An exception thrown by a callback is written to the WooCommerce log; the booking stays recorded as reminded and nothing is sent or fired again. | 1.6.0 |

### Rules for hours and busy times

These apply to `mhmtemzilo_weekly_hours`, `mhmtemzilo_date_exceptions` and `mhmtemzilo_busy_times`.

- Your answer may depend only on the arguments. Listed times are cached for up to 60 seconds and shared between visitors, so do not look at the current user or the session. When your answer changes, call `do_action( 'mhmtemzilo_flush_availability' )`.
- Answer from data you already have. A callback may run while booking locks are held and a database transaction is open: do not make remote requests, do not write bookings and do not change the database in it. Fetch remote calendars in a background task and store the result.
- `mhmtemzilo_date_exceptions` and `mhmtemzilo_busy_times` ask about one range. Return only what falls into it.
- Do not throw. An exception stops a booking that is being written; nothing is saved. When times are listed (the checkout picker, a change by the admin or the customer), that request fails and no times are shown. When a booking is moved, it keeps its old time.

### A calendar chosen by the customer

`mhmtemzilo_calendars` does not know what a customer chose on your own field. The choice has to reach it in two places.

- **When times are listed**, `order` is null and `request` is the `GET /mhmtemzilo/v1/availability` request. The picker sends it with `wp.apiFetch`, so a middleware of yours can add a query parameter, and your callback reads it from `request`.
- **When the order is placed**, send the choice with the checkout request as extension data and copy it to the order. Register the data with `woocommerce_store_api_register_endpoint_data()` for the `checkout` endpoint: WooCommerce drops extension data that is not registered, without an error, and your action then sees nothing.
- The same action also runs for requests that carry no choice, for example when an existing order is paid through the Store API. Leave the stored choice as it is then. You do not have to save the order; WooCommerce does.

```php
add_action( 'woocommerce_blocks_loaded', function () {
	woocommerce_store_api_register_endpoint_data( array(
		'endpoint'        => 'checkout',
		'namespace'       => 'my-plugin',
		'schema_type'     => ARRAY_A,
		'schema_callback' => fn() => array( 'calendar' => array( 'type' => array( 'integer', 'null' ) ) ),
	) );
} );

add_action( 'woocommerce_store_api_checkout_update_order_from_request', function ( $order, $request ) {
	$choice = $request['extensions']['my-plugin']['calendar'] ?? null;
	if ( null !== $choice ) {
		$order->update_meta_data( '_my_plugin_calendar', (int) $choice );
	}
}, 5, 2 ); // Below 10.

add_filter( 'mhmtemzilo_calendars', function ( $calendars, $context ) {
	$choice = $context['order'] ? $context['order']->get_meta( '_my_plugin_calendar' ) : ( $context['request']['my_plugin_calendar'] ?? 0 );
	return in_array( (int) $choice, array( 1, 2 ), true ) ? array( (int) $choice ) : array( 1, 2 );
}, 10, 2 );
```

### `mhmtemzilo_after_booking_saved` context values

| Context | Written by |
| --- | --- |
| `claim` | A new reservation was created (first booking, or the new reservations that replace an earlier attempt of the same order). |
| `replace` | An earlier reservation was superseded by a new booking of the same order or of the same browser session. |
| `reschedule` | A reservation was moved to another time. |
| `reclaim` | An expired or conflicting reservation took its time back. |
| `status` | Any other status or payment-state change (cancel, complete, expire, release, manual change). It also fires, once, for a write that leaves the status unchanged (for example a payment-state update on a confirmed reservation). In that case no `mhmtemzilo_reservation_status` fires and no history entry is added, so do not treat this context as proof that the status changed: compare with the stored status yourself. |

Extending a hold (`mhmtemzilo_hold_refreshed`) does not fire `mhmtemzilo_after_booking_saved`.

## Actions Temzilo listens to

| Hook | Type | Arguments | Effect | Since |
| --- | --- | --- | --- | --- |
| `mhmtemzilo_flush_availability` | action | none | Invalidates the cached availability. Call it after you change a product's `_mhmappt_capacity` or `_mhmappt_hours` value outside the product screen (saving the product already does it). Also call it when the answer of one of your callbacks for `mhmtemzilo_calendars`, `mhmtemzilo_weekly_hours`, `mhmtemzilo_date_exceptions` or `mhmtemzilo_busy_times` changes. | 1.2.0 |

## JavaScript filters

The slot picker (checkout block) and the admin screens apply four filters with `wp.hooks.applyFilters`. Add yours with `wp.hooks.addFilter` in a script that depends on `wp-hooks` and is loaded before Temzilo's script runs on that page. With no callback registered, the screens render exactly as without the filters.

| Filter | Arguments | Expected return | Renders | Since |
| --- | --- | --- | --- | --- |
| `mhmtemzilo.picker.slotMeta` | `null $meta`, `{ start: string, label: string } $slot` | `string` | Small text under the label inside each time button. | 1.2.0 |
| `mhmtemzilo.picker.selectionLine` | `null $line`, `{ start: string, label: string, long: string, range: string }[] $selection` | `string` | One extra paragraph under the chosen time (single choice) or at the end of the selection summary (several times). Called also when nothing is chosen (`$selection` is empty). | 1.2.0 |
| `mhmtemzilo.admin.listColumns` | `[] $columns` | `{ id: string, label: string, render: ( appointment ) => string or ReactElement }[]` | One extra column per entry in the appointments table, placed before the actions column. `render` gets the appointment object of the row and returns the cell content: a string (shown as text) or a React element (shown as is). | 1.2.0 |
| `mhmtemzilo.admin.detailPanels` | `[] $panels`, `object $appointment` | `{ id: string, title: string, content: string or ReactElement }[]` | One extra sub-heading per entry on the appointment detail screen, after the history. `title` is text. `content` is a string (shown as a paragraph of text) or a React element (shown as is under the heading, for example a table). | 1.2.0 |

Rules that apply to every filter:

- The two picker filters accept strings only. The two admin filters accept a string or a React element (`wp.element.isValidElement`) for the cell or panel content. Strings are shown as plain text; markup in a string is escaped, never interpreted. Temzilo never inserts HTML strings.
- Anything that does not match the expected return is ignored: a picker meta or line that is not a string, content or a cell value that is neither a string nor a React element (numbers, plain objects, functions, arrays), a non-array list, entries that are not objects, entries without a non-blank string `id` and `label`/`title`, a column without a `render` function, a panel without valid `content`, and entries that repeat an earlier `id`. A column whose `render` throws, or returns something that is neither a string nor a React element, shows an empty cell. A callback that throws is ignored.
- `$appointment` and `$selection` are read-only views of the screen state; do not modify them.

```js
wp.hooks.addFilter( 'mhmtemzilo.admin.listColumns', 'my-plugin/columns', ( columns ) => [
	...columns,
	{ id: 'my-plugin-ref', label: 'Reference', render: ( appointment ) => `R-${ appointment.id }` },
] );
```

## Window events

The slot picker (checkout block) listens to one event on `window`. Temzilo never sends it itself.

| Event | Effect | Since |
| --- | --- | --- |
| `mhmtemzilo-refresh-times` | The chosen times are cleared and the free times are loaded again, without the loading state. Send it when something your own code added to the page changes which times are free, for example a choice that your `mhmtemzilo_calendars` callback reads. | 1.6.0 |

```js
window.dispatchEvent( new Event( 'mhmtemzilo-refresh-times' ) );
```

## Reading appointments

Two PHP functions, available since 1.6.0. Call them on the `init` action or later. There is no REST route for them.

**They return personal data and do not check who is asking.** Check the permissions of the current user before you show or send any of it.

- `mhmtemzilo_get_appointment( int $id ): ?array` returns one appointment, or null when there is none with this id.
- `mhmtemzilo_get_appointments( array $args = array() ): array` returns a list of appointments, ordered by start and then by id. An empty array can also mean that the database query failed.

An appointment is an array with these keys, in this order:

| Key | Value |
| --- | --- |
| `id` | `int`, the reservation id. |
| `status` | `string`: `held`, `confirmed`, `completed`, `no_show`, `cancelled`, `expired`, `conflict` or `superseded`. |
| `payment_state` | `string`: `pending`, `paid`, `free`, `on_site`, `awaiting_transfer`, `refunded` or `manual`. |
| `product_id` | `int`, the service. |
| `variation_id` | `int`, `0` for none. |
| `product_name` | `string`, the name at the time of booking; for a booking without a stored name, the product's current name, else "Product #id". |
| `order_id` | `int`, or null for a booking without an order. |
| `calendar` | `int`, the calendar number. |
| `starts_at` | `string`, ISO 8601 in UTC, for example `2031-07-14T08:00:00Z`. |
| `ends_at` | `string`, the same form; the break after the appointment is not included. |
| `created_at` | `string`, the same form. |
| `updated_at` | `string`, the same form. |
| `sequence` | `int`, the version of the booking: it grows when the booking is moved, among other changes. |
| `capacity` | `int`, the seats the time had when it was booked. |
| `location` | `string`. |
| `customer_name` | `string`. |
| `customer_email` | `string`. |
| `customer_phone` | `string`. |

The three customer fields are the current ones (a correction made on the order counts). They are empty once the personal data of the booking was erased. The token of the customer's calendar file, the session and IP hashes and the answers to booking questions are never returned.

Arguments of `mhmtemzilo_get_appointments()`, all optional:

| Argument | Meaning |
| --- | --- |
| `status` | List of statuses (one string also works). Default: `array( 'confirmed' )`. An empty list matches nothing. A `held` booking is listed as stored, also after its hold has run out. |
| `product_id` | `int`, the service. |
| `calendar` | `int`, the calendar number. |
| `order_id` | `int`, the order. |
| `from` | `DateTimeInterface`: appointments that start at this moment or later. |
| `to` | `DateTimeInterface`: appointments that start before this moment (not included). |
| `limit` | `int`, `1` to `200`; other numbers are brought into this range. Default `50`. |
| `page` | `int`, from `1`. Default `1`. |

Unknown arguments are ignored. A value of the wrong kind for `status`, `product_id`, `calendar`, `order_id`, `from` or `to` (for example `null`, such as the `order_id` of a booking without an order, an id of `0`, or a date given as text) matches nothing: it is never treated as "no filter".
