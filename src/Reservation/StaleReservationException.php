<?php
/**
 * Karar ile yazma arasında rezervasyon kayboldu ya da artık etkin değil. Hiçbir şey yazılmadı; çağıran 409 verir ya da
 * vazgeçer. Kendi sınıfı vardır: başka bir eklentinin aynı metni taşıyan hatası bununla karışmaz.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Reservation;

defined( 'ABSPATH' ) || exit;

/**
 * Bayat rezervasyon.
 */
final class StaleReservationException extends \LogicException {

	/**
	 * Satır hiç yok mu (false = satır etkin değil).
	 *
	 * @var bool
	 */
	public readonly bool $missing;

	/**
	 * Kurar.
	 *
	 * @param bool $missing Satır yok (true) ya da etkin değil (false).
	 */
	public function __construct( bool $missing ) {
		parent::__construct( $missing ? 'mhmtemzilo_reservation_not_found' : 'mhmtemzilo_reservation_not_active' );
		$this->missing = $missing;
	}
}
