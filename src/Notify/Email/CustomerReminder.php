<?php
/**
 * Müşteri: hatırlatma (`starts_at − reminderHours`).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Notify\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Şablon: `templates/emails/mhmtemzilo-customer-reminder.php` (+ `plain/`); temada `woocommerce/emails/mhmtemzilo-customer-reminder.php` ile ezilir.
 */
final class CustomerReminder extends BookingEmail {

	/**
	 * Kimlik, başlık ve şablonlar.
	 */
	public function __construct() {
		$this->title       = __( 'Booking reminder', 'mhm-temzilo' );
		$this->description = __( 'Sent to the customer before a confirmed booking (the number of hours is set in the Temzilo rules).', 'mhm-temzilo' );
		$this->ics_method  = '';
		$this->setup( 'mhmappt_customer_reminder', 'mhmtemzilo-customer-reminder', true );
	}

	/**
	 * Varsayılan konu.
	 */
	public function get_default_subject() {
		return __( 'Reminder: your booking on {booking_date}', 'mhm-temzilo' );
	}

	/**
	 * Varsayılan başlık.
	 */
	public function get_default_heading() {
		return __( 'See you soon', 'mhm-temzilo' );
	}
}
