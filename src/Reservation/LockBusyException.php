<?php
/**
 * Adlı MySQL kilidi (GET_LOCK) zamanında alınamadı: karar VERİLEMEDİ (asla "boş" sayılmaz). Çağıran 409 `mhmtemzilo_busy`.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Reservation;

defined( 'ABSPATH' ) || exit;

/**
 * Kilit meşgul. `lock` = alınamayan kilit adı (ör. `mhmtemzilo_order_42`).
 */
final class LockBusyException extends \RuntimeException {

	/**
	 * Alınamayan kilit adı.
	 *
	 * @var string
	 */
	public readonly string $lock;

	/**
	 * Kurar.
	 *
	 * @param string $lock Kilit adı.
	 */
	public function __construct( string $lock ) {
		parent::__construct( 'mhmtemzilo_busy' );
		$this->lock = $lock;
	}
}
