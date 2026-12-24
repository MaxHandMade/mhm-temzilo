<?php
/**
 * Açık saatlerin tek kaynağı: bir tarih aralığının haftalık düzenini ve istisnalarını bir kez okur, `OpenHours` verir.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Availability;

use MhmTemzilo\Schedule\ExceptionRepository;
use MhmTemzilo\Schedule\WeeklySchedule;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- imzalar sözleşmeyle camelCase.

/**
 * Durağan (static) durumu yoktur: çok randevuyu denetleyen TEK kaynak kurup paylaşır, bir kayıttan sonra yenisi kurulur;
 * böylece geçersiz kılınacak bir önbellek de olmaz.
 */
final class HoursSource {

	/**
	 * Haftalık düzen (0 = Pazartesi).
	 *
	 * @var array<int,list<array{from:string,to:string}>>
	 */
	private array $weekly;

	/**
	 * Yerel tarih → o günün istisnaları.
	 *
	 * @var array<string,list<array<string,mixed>>>
	 */
	private array $exceptions = array();

	/**
	 * Aralığı okur (istisnalar tek sorgu).
	 *
	 * @param string $fromDate Y-m-d (yerel, dahil).
	 * @param string $toDate   Y-m-d (yerel, dahil).
	 */
	public function __construct( private string $fromDate, private string $toDate ) {
		$this->weekly = WeeklySchedule::load();
		foreach ( ExceptionRepository::between( $fromDate, $toDate ) as $e ) {
			$this->exceptions[ $e['date'] ][] = $e;
		}
	}

	/**
	 * Ürünün takvimdeki açık saatleri. Bugün her ürün ve takvim genel çalışma saatlerini izler.
	 *
	 * @param int $productId Ebeveyn ürün (0 = bilinmiyor).
	 * @param int $calendar  Takvim.
	 */
	public function for( int $productId, int $calendar ): OpenHours { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- saatler bugün genel; çağıran yine de hangi ürün ve takvim için sorduğunu söyler.
		return new OpenHours( $this->weekly, $this->exceptions, $this->fromDate, $this->toDate );
	}

	/**
	 * Aynı satırlarla daha dar aralık; sorgu yok.
	 *
	 * @param string $fromDate Y-m-d (yerel, dahil).
	 * @param string $toDate   Y-m-d (yerel, dahil).
	 * @throws \LogicException Okunan aralığın dışına taşıyor.
	 */
	public function narrow( string $fromDate, string $toDate ): self {
		if ( $fromDate < $this->fromDate || $toDate > $this->toDate ) {
			throw new \LogicException( esc_html( sprintf( 'Open hours from %s to %s were not loaded (%s to %s).', $fromDate, $toDate, $this->fromDate, $this->toDate ) ) );
		}
		$out           = clone $this;
		$out->fromDate = $fromDate;
		$out->toDate   = $toDate;
		return $out;
	}
}
