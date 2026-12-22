<?php
/**
 * Yönetici: çakışma (ödenmiş sipariş saatini alamadı; `mhmtemzilo_conflict`).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Notify\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Şablon: `templates/emails/mhmtemzilo-admin-conflict.php` (+ `plain/`); temada `woocommerce/emails/mhmtemzilo-admin-conflict.php` ile ezilir.
 */
final class AdminConflict extends BookingEmail {

	/**
	 * Kimlik, başlık ve şablonlar.
	 */
	public function __construct() {
		$this->title       = __( 'Booking conflict', 'mhm-temzilo' );
		$this->description = __( 'Sent to the shop when a paid order could not keep its time slot. Refund or set a new time manually.', 'mhm-temzilo' );
		$this->ics_method  = '';
		$this->setup( 'mhmappt_admin_conflict', 'mhmtemzilo-admin-conflict', false );
	}

	/**
	 * Çakışma nedeninin yöneticiye açıklaması (şablonlar kullanır).
	 *
	 * @param string $reason late_paid_taken | superseded_paid | admin_cancelled_paid | superseded_admin_cancelled_paid | released_order_active |
	 *                       refunded_order_active | partly_refunded_order_active.
	 */
	public static function reasonText( string $reason ): string {
		if ( 'superseded_paid' === $reason ) {
			return __( 'Payment arrived for a booking that had been replaced by a newer order, so the time slot was not booked again.', 'mhm-temzilo' );
		}
		if ( 'superseded_admin_cancelled_paid' === $reason ) {
			return __( 'Payment arrived for bookings that had been replaced by a newer order or cancelled by an administrator, so the time slots were not booked again.', 'mhm-temzilo' );
		}
		if ( 'admin_cancelled_paid' === $reason ) {
			return __( 'Payment arrived for a booking that was cancelled by an administrator, so the time slot was not booked again.', 'mhm-temzilo' );
		}
		if ( 'released_order_active' === $reason ) {
			return __( 'The order became active again after its booking had been released, but the time slot is no longer available.', 'mhm-temzilo' );
		}
		if ( 'refunded_order_active' === $reason ) {
			return __( 'The order had been fully refunded and is active again, so its time slot was not booked again.', 'mhm-temzilo' );
		}
		if ( 'partly_refunded_order_active' === $reason ) {
			return __( 'Part of the order had been refunded before it became active again, so none of its time slots was booked again.', 'mhm-temzilo' );
		}
		return __( 'Payment arrived after the booking hold expired and the time slot is now taken by another booking.', 'mhm-temzilo' );
	}

	/**
	 * Mağazanın yapacağı iş (açıklamadan sonraki cümle). Parası dönmüş siparişte "iade et" denmez.
	 *
	 * @param string $reason Bkz. reasonText().
	 */
	public static function adviceText( string $reason ): string {
		if ( 'refunded_order_active' === $reason ) {
			return __( 'If the customer has paid again, set a time for the booking; otherwise cancel it.', 'mhm-temzilo' );
		}
		if ( 'partly_refunded_order_active' === $reason ) {
			return __( 'Set a time for the ones that stay and cancel the others.', 'mhm-temzilo' );
		}
		return __( 'Refund the order or set a new time manually.', 'mhm-temzilo' );
	}

	/**
	 * Varsayılan konu.
	 */
	public function get_default_subject() {
		return __( '[{site_title}] Booking conflict: set a new time manually (order #{order_number})', 'mhm-temzilo' );
	}

	/**
	 * Varsayılan başlık.
	 */
	public function get_default_heading() {
		return __( 'Booking conflict', 'mhm-temzilo' );
	}
}
