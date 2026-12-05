<?php
/**
 * Aynı siparişin başka bir etkin randevusu zaten bu başlangıçta: müşteri taşıması reddedildi, hiçbir şey yazılmadı.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Reservation;

defined( 'ABSPATH' ) || exit;

/**
 * Yalnız `reschedule( by = 'customer' )` fırlatır (kardeş başlangıç denetimi, spec §3.2.4 adım 5).
 */
final class SameOrderStartException extends \RuntimeException {

	/** Kurar. */
	public function __construct() {
		parent::__construct( 'mhmtemzilo_same_order_start' );
	}
}
