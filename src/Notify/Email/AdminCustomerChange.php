<?php
/**
 * Yönetici: müşteri kendi randevusunu iptal etti ya da taşıdı (1.3.0, spec §3.2.9).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Notify\Email;

use MhmTemzilo\Notify\Format;
use MhmTemzilo\Reservation\RefundHint;
use MhmTemzilo\Reservation\Reservation;

defined( 'ABSPATH' ) || exit;

/**
 * Şablon: `templates/emails/mhmtemzilo-admin-customer-change.php` (+ `plain/`); temada `woocommerce/emails/` ile ezilir.
 */
final class AdminCustomerChange extends BookingEmail {

	/**
	 * `cancel` | `reschedule`.
	 *
	 * @var string
	 */
	public string $action = 'cancel';

	/**
	 * Taşımada eski başlangıç.
	 *
	 * @var \DateTimeImmutable|null
	 */
	public ?\DateTimeImmutable $from = null;

	/**
	 * Kimlik, başlık ve şablonlar.
	 */
	public function __construct() {
		$this->title       = __( 'Customer changed booking', 'mhm-temzilo' );
		$this->description = __( 'Sent to the shop when a customer cancels or moves their own booking.', 'mhm-temzilo' );
		$this->ics_method  = '';
		$this->setup( 'mhmappt_admin_customer_change', 'mhmtemzilo-admin-customer-change', false );
		$this->placeholders['{change_type}'] = '';
	}

	/**
	 * Gönderir; `{change_type}` eylemden gelir.
	 *
	 * @param list<Reservation> $reservations Rezervasyonlar.
	 * @param \WC_Order|null    $order        Sipariş.
	 * @param string            $reason       Eylem (`cancel` | `reschedule`).
	 * @return bool
	 */
	public function trigger( array $reservations, ?\WC_Order $order = null, string $reason = '' ): bool { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$this->placeholders['{change_type}'] = 'reschedule' === $this->action ? __( 'moved', 'mhm-temzilo' ) : __( 'cancelled', 'mhm-temzilo' );
		return parent::trigger( $reservations, $order, $reason );
	}

	/**
	 * Gövdenin ilk cümlesi (şablonlar kullanır).
	 */
	public function bodyText(): string {
		if ( 'reschedule' === $this->action && $this->from && $this->reservations ) {
			/* translators: 1: previous date and time, 2: new date and time. */
			return sprintf( __( 'The customer moved this booking from %1$s to %2$s.', 'mhm-temzilo' ), Format::whenAt( $this->from ), Format::when( $this->reservations[0] ) );
		}
		$text = __( 'The customer cancelled this booking.', 'mhm-temzilo' );
		if ( $this->reservations ) {
			$order = $this->object instanceof \WC_Order ? $this->object : null;
			$text .= ' ' . RefundHint::sentence( $this->reservations[0], $order );
		}
		return $text;
	}

	/**
	 * Varsayılan konu.
	 */
	public function get_default_subject() {
		return __( '[{site_title}] Customer {change_type}: {booking_date} (order #{order_number})', 'mhm-temzilo' );
	}

	/**
	 * Varsayılan başlık.
	 */
	public function get_default_heading() {
		return __( 'Customer changed a booking', 'mhm-temzilo' );
	}
}
