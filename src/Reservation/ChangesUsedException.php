<?php
/**
 * Müşterinin değişiklik hakkı bitti: taşıma reddedildi, hiçbir şey yazılmadı.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Reservation;

defined( 'ABSPATH' ) || exit;

/**
 * Yalnız `reschedule( by = 'customer' )` fırlatır (hak, satır kilidi altında yeniden sayılır).
 */
final class ChangesUsedException extends \RuntimeException {

	/** Kurar. */
	public function __construct() {
		parent::__construct( 'mhmtemzilo_changes_used' );
	}
}
