<?php
/**
 * Müşteri: randevu saati değişti (yeni SEQUENCE'li `.ics`).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Notify\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Şablon: `templates/emails/mhmtemzilo-customer-rescheduled.php` (+ `plain/`); temada `woocommerce/emails/mhmtemzilo-customer-rescheduled.php` ile ezilir.
 */
final class CustomerRescheduled extends BookingEmail {

	/**
	 * Kimlik, başlık ve şablonlar.
	 */
	public function __construct() {
		$this->title       = __( 'Booking time changed', 'mhm-temzilo' );
		$this->description = __( 'Sent to the customer when the time of a booking is changed with notification. The updated calendar file (.ics) is attached.', 'mhm-temzilo' );
		$this->ics_method  = 'REQUEST';
		$this->setup( 'mhmappt_customer_rescheduled', 'mhmtemzilo-customer-rescheduled', true );
	}

	/**
	 * Varsayılan konu.
	 */
	public function get_default_subject() {
		return __( 'Your booking time has changed: {booking_date}', 'mhm-temzilo' );
	}

	/**
	 * Varsayılan başlık.
	 */
	public function get_default_heading() {
		return __( 'New time for your booking', 'mhm-temzilo' );
	}
}
