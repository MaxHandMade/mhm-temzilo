<?php
/**
 * Dilimlerin her biri tek başına bir takvimde boş, hepsi birden hiçbirinde değil. Hiçbir şey yazılmadı; çağıran 409
 * `mhmtemzilo_not_together`: müşteri başka saat seçer. Tek takvimde oluşmaz (orada dolu saat `SlotTakenException`'dır).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Reservation;

defined( 'ABSPATH' ) || exit;

/**
 * Saatler birlikte alınamıyor.
 */
final class NotTogetherException extends \RuntimeException {

	/**
	 * Kurar.
	 */
	public function __construct() {
		parent::__construct( 'mhmtemzilo_not_together' );
	}
}
