<?php
/**
 * Başka bir yerdeki meşgul saatler (`mhmtemzilo_busy_times`): bir takvimin saatini dolu gösterir, açık saatlere dokunmaz.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Availability;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\Reservation;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- imzalar sözleşmeyle camelCase.

/**
 * Seçiciler (`SlotCalculator`) ile yazma (`ReservationRepository`, takvim kilidi altında) aynı aralığı sorar: süre + randevunun
 * gerçekten taşıyacağı mola. Çekirdekte meşgul saat yoktur; süzgeç bağlı değilken hiçbir şey sorulmaz ve okunmaz (`known`).
 */
final class BusyTimes {

	/**
	 * Yalnız `load()` kurar.
	 *
	 * @param list<array{0:int,1:int}> $periods Meşgul aralıklar [baş, son), zaman damgası.
	 */
	private function __construct( private array $periods ) {}

	/** Meşgul saat bildiren var mı. */
	public static function known(): bool {
		return false !== has_filter( 'mhmtemzilo_busy_times' );
	}

	/**
	 * Aralığın meşgul saatlerini bir kez sorar. Baş ve sonu `DateTimeImmutable` olmayan ya da ters olan kayıtlar atılır.
	 *
	 * @param int                $productId           Ebeveyn ürün.
	 * @param int                $calendar            Takvim.
	 * @param \DateTimeImmutable $from                Aralık başı (dahil).
	 * @param \DateTimeImmutable $to                  Aralık sonu (hariç).
	 * @param string             $purpose             customer|admin.
	 * @param list<int>          $excludeReservations Soranın kendi randevuları: onları kopyalayan bir takvimde meşgul sayılmaz.
	 */
	public static function load( int $productId, int $calendar, \DateTimeImmutable $from, \DateTimeImmutable $to, string $purpose, array $excludeReservations ): self { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$utc     = new \DateTimeZone( 'UTC' );
		$answer  = apply_filters(
			'mhmtemzilo_busy_times',
			array(),
			array(
				'product_id'           => $productId,
				'calendar'             => $calendar,
				'from'                 => $from->setTimezone( $utc ),
				'to'                   => $to->setTimezone( $utc ),
				'purpose'              => $purpose,
				'exclude_reservations' => array_values( array_unique( $excludeReservations ) ),
			)
		);
		$periods = array();
		foreach ( is_array( $answer ) ? $answer : array() as $entry ) {
			$start = is_array( $entry ) ? ( $entry['from'] ?? null ) : null;
			$end   = is_array( $entry ) ? ( $entry['to'] ?? null ) : null;
			if ( ! $start instanceof \DateTimeImmutable || ! $end instanceof \DateTimeImmutable || $start->getTimestamp() >= $end->getTimestamp() ) {
				continue;
			}
			if ( $start->getTimestamp() < $to->getTimestamp() && $end->getTimestamp() > $from->getTimestamp() ) { // Sorulan aralığın dışı atılır.
				$periods[] = array( $start->getTimestamp(), $end->getTimestamp() );
			}
		}
		return new self( $periods );
	}

	/**
	 * [from, to) bir meşgul aralığa değiyor mu; bitişik uçlar değmez.
	 *
	 * @param \DateTimeImmutable $from Baş.
	 * @param \DateTimeImmutable $to   Son.
	 */
	public function hits( \DateTimeImmutable $from, \DateTimeImmutable $to ): bool {
		foreach ( $this->periods as [ $start, $end ] ) {
			if ( $start < $to->getTimestamp() && $end > $from->getTimestamp() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Randevu bu saati bu takvimde zaten tutuyor mu? Tutuyorsa meşgul saat sorulmaz: yerinde kalan randevu sonradan gelen bir
	 * meşgul saat yüzünden reddedilmez. Yer tutmak = doluluk tablosunda birimi olmak; çakışmalı randevunun birimi yoktur.
	 *
	 * @param Reservation        $r        Randevu.
	 * @param \DateTimeImmutable $startUtc Sorulan başlangıç.
	 * @param int                $calendar Sorulan takvim.
	 * @throws \RuntimeException Veritabanı hatası.
	 */
	public static function holds( Reservation $r, \DateTimeImmutable $startUtc, int $calendar ): bool {
		global $wpdb;
		if ( $r->resourceId !== $calendar || $r->startsAt->getTimestamp() !== $startUtc->getTimestamp() ) {
			return false;
		}
		$unit = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE reservation_id = %d AND resource_id = %d LIMIT 1', Schema::table( 'occupancy' ), $r->id, $calendar ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi doluluk tablomuz; yazma yolunda kilit altında taze okuma gerekir.
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'mhmtemzilo_db_error: ' . esc_html( $wpdb->last_error ) );
		}
		return null !== $unit;
	}
}
