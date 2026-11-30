<?php
/**
 * Müşteri: randevu onaylandı (sipariş başına bir kez, toplu).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Notify\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Şablon: `templates/emails/mhmtemzilo-customer-confirmed.php` (+ `plain/`); temada `woocommerce/emails/mhmtemzilo-customer-confirmed.php` ile ezilir.
 */
final class CustomerConfirmed extends BookingEmail {

	/**
	 * Kimlik, başlık ve şablonlar.
	 */
	public function __construct() {
		$this->title       = __( 'Booking confirmed', 'mhm-temzilo' );
		$this->description = __( 'Sent to the customer once, when every booking of the order is confirmed. The calendar file (.ics) is attached.', 'mhm-temzilo' );
		$this->ics_method  = 'REQUEST';
		$this->setup( 'mhmappt_customer_confirmed', 'mhmtemzilo-customer-confirmed', true );
	}

	/**
	 * Varsayılan konu.
	 */
	public function get_default_subject() {
		return __( 'Your booking is confirmed: {booking_date}', 'mhm-temzilo' );
	}

	/**
	 * Varsayılan başlık.
	 */
	public function get_default_heading() {
		return __( 'Your booking is confirmed', 'mhm-temzilo' );
	}
}
