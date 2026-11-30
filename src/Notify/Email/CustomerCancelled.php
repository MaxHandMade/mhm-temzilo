<?php
/**
 * Müşteri: randevu iptal edildi (iptal ya da havale süresi doldu; METHOD:CANCEL `.ics`).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Notify\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Şablon: `templates/emails/mhmtemzilo-customer-cancelled.php` (+ `plain/`); temada `woocommerce/emails/mhmtemzilo-customer-cancelled.php` ile ezilir.
 */
final class CustomerCancelled extends BookingEmail {

	/**
	 * Kimlik, başlık ve şablonlar.
	 */
	public function __construct() {
		$this->title       = __( 'Booking cancelled', 'mhm-temzilo' );
		$this->description = __( 'Sent to the customer when a booking is cancelled or a bank transfer deadline passes. A calendar cancellation (.ics) is attached.', 'mhm-temzilo' );
		$this->ics_method  = 'CANCEL';
		$this->setup( 'mhmappt_customer_cancelled', 'mhmtemzilo-customer-cancelled', true );
	}

	/**
	 * Varsayılan konu.
	 */
	public function get_default_subject() {
		return __( 'Your booking has been cancelled', 'mhm-temzilo' );
	}

	/**
	 * Varsayılan başlık.
	 */
	public function get_default_heading() {
		return __( 'Booking cancelled', 'mhm-temzilo' );
	}
}
