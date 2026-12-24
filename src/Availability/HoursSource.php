<?php
/**
 * Açık saatlerin tek kaynağı: bir tarih aralığının haftalık düzenini ve istisnalarını bir kez okur, `OpenHours` verir.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Availability;

use MhmTemzilo\Schedule\ExceptionRepository;
use MhmTemzilo\Schedule\OwnHours;
use MhmTemzilo\Schedule\WeeklySchedule;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- imzalar sözleşmeyle camelCase.

/**
 * Durağan (static) durumu yoktur: çok randevuyu denetleyen TEK kaynak kurup paylaşır, bir kayıttan sonra yenisi kurulur;
 * böylece geçersiz kılınacak bir önbellek de olmaz.
 */
final class HoursSource {

	/**
	 * Genel haftalık düzen (0 = Pazartesi).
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
	 * Verilmiş yanıtlar, "ürün|takvim" → açık saatler: süzgeçler kaynak başına bir kez sorulur, randevu başına değil.
	 *
	 * @var array<string,OpenHours>
	 */
	private array $answers = array();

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
	 * Ürünün takvimdeki açık saatleri: hizmetin kendi saatleri, yoksa genel saatler; tarih istisnaları ve varsa süzgeçlerin
	 * yanıtıyla. Kapalı gün ve saatler her hizmete uygulanır, ek saatler yalnız genel saatlerle çalışanlara.
	 *
	 * @param int $productId Ebeveyn ürün, varyasyonda da (0 = bilinmiyor → genel saatler).
	 * @param int $calendar  Takvim.
	 */
	public function for( int $productId, int $calendar ): OpenHours {
		return $this->answers[ $productId . '|' . $calendar ] ??= $this->hours( $productId, $calendar );
	}

	/**
	 * `for()`'un hesabı.
	 *
	 * @param int $productId Ebeveyn ürün.
	 * @param int $calendar  Takvim.
	 */
	private function hours( int $productId, int $calendar ): OpenHours {
		$context = array(
			'product_id' => $productId,
			'calendar'   => $calendar,
		);
		$own     = OwnHours::of( $productId );
		$rows    = null === $own ? $this->exceptions : array_map( static fn( array $day ): array => array_values( array_filter( $day, static fn( array $e ): bool => 'open' !== $e['type'] ) ), $this->exceptions );
		return new OpenHours( self::weekly( $own ?? $this->weekly, $context ), $this->exceptions( $rows, $context ), $this->fromDate, $this->toDate );
	}

	/**
	 * Haftalık düzen, `mhmtemzilo_weekly_hours`'tan geçmiş. Yanıt yedi günün hepsini sırasıyla (0 = Pazartesi) taşımalı ve
	 * ekrandaki kurallardan geçmelidir; yoksa süzülmemiş düzen geçerlidir.
	 *
	 * @param array<int,list<array{from:string,to:string}>> $weekly  Süzülmemiş düzen.
	 * @param array{product_id:int,calendar:int}            $context Ürün ve takvim.
	 * @return array<int,list<array{from:string,to:string}>>
	 */
	private static function weekly( array $weekly, array $context ): array {
		$answer = apply_filters( 'mhmtemzilo_weekly_hours', $weekly, $context );
		if ( $answer === $weekly || ! is_array( $answer ) || ! array_is_list( $answer ) || 7 !== count( $answer ) ) {
			return $weekly;
		}
		$clean = WeeklySchedule::validate( $answer );
		return is_wp_error( $clean ) ? $weekly : $clean;
	}

	/**
	 * Aralığın istisnaları, `mhmtemzilo_date_exceptions`'tan geçmiş. Dizi olmayan yanıt yok sayılır; geçersiz ya da aralık
	 * dışı kayıtlar tek tek atılır.
	 *
	 * @param array<string,list<array<string,mixed>>> $exceptions Hizmete uygulanan istisnalar, yerel tarihe göre.
	 * @param array{product_id:int,calendar:int}      $context    Ürün ve takvim.
	 * @return array<string,list<array<string,mixed>>> Yerel tarih → istisnalar.
	 */
	private function exceptions( array $exceptions, array $context ): array {
		$list = array();
		foreach ( $exceptions as $date => $rows ) {
			if ( $date < $this->fromDate || $date > $this->toDate ) {
				continue;
			}
			foreach ( $rows as $row ) {
				$list[] = array(
					'date'      => $row['date'],
					'from_time' => $row['from_time'],
					'to_time'   => $row['to_time'],
					'type'      => $row['type'],
				);
			}
		}
		$answer = apply_filters(
			'mhmtemzilo_date_exceptions',
			$list,
			$context + array(
				'from' => $this->fromDate,
				'to'   => $this->toDate,
			)
		);
		if ( $answer === $list || ! is_array( $answer ) ) {
			return $exceptions;
		}
		$out = array();
		foreach ( $answer as $entry ) {
			$clean = is_array( $entry ) ? $this->clean( $entry ) : null;
			if ( null !== $clean ) {
				$out[ $clean['date'] ][] = $clean;
			}
		}
		return $out;
	}

	/**
	 * Süzgecin tek istisnası, ekrandan eklenenle aynı kurallarla; geçersizse null.
	 *
	 * @param array<array-key,mixed> $entry Ham kayıt.
	 * @return array{date:string,from_time:?string,to_time:?string,type:string}|null
	 */
	private function clean( array $entry ): ?array {
		$date = $entry['date'] ?? null;
		$type = $entry['type'] ?? null;
		if ( ! is_string( $date ) || ! in_array( $type, array( 'open', 'closed' ), true ) || $date < $this->fromDate || $date > $this->toDate ) {
			return null;
		}
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
		if ( ! $day || $day->format( 'Y-m-d' ) !== $date ) {
			return null;
		}
		$from = $entry['from_time'] ?? '';
		$to   = $entry['to_time'] ?? '';
		if ( '' === $from && '' === $to ) {
			$from = null; // Tüm gün.
			$to   = null;
		} else {
			$from = is_string( $from ) ? WeeklySchedule::normalize_time( $from ) : null;
			$to   = is_string( $to ) ? WeeklySchedule::normalize_time( $to ) : null;
			if ( null === $from || null === $to || $from >= $to ) {
				return null;
			}
		}
		return array(
			'date'      => $date,
			'from_time' => $from,
			'to_time'   => $to,
			'type'      => $type,
		);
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
		$out->answers  = array(); // Süzgeçlere aralık da söylenir.
		return $out;
	}
}
