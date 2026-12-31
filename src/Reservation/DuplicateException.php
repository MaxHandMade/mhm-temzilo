<?php
/**
 * İçe aktarılan satırın müşterisi o hizmette, o saatte zaten kayıtlı: hiçbir şey yazılmadı.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Reservation;

defined( 'ABSPATH' ) || exit;

/**
 * Yalnız `claim()` fırlatır, yalnız `import` verilmişse.
 */
final class DuplicateException extends \RuntimeException {

	/**
	 * Kurar.
	 *
	 * @param int $reservation Kayıtlı randevu.
	 */
	public function __construct( public readonly int $reservation ) {
		parent::__construct( 'mhmtemzilo_duplicate' );
	}
}
