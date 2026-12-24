<?php
/**
 * Mola (randevular arası ara) kuralı: aynı siparişin arka arkaya saatlerinde yalnız sonuncusu mola taşır.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Reservation;

use MhmTemzilo\Availability\Units;
use MhmTemzilo\Schedule\Rules;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, Squiz.Commenting.FunctionComment.IncorrectTypeHint -- sözleşmeyle camelCase; list<> sözdizimi.

/**
 * Yazma (`ReservationRepository`) ve gösterim (`SlotCalculator`) kararı buradan alır; ikisi ayrışırsa seçici, kabulün
 * reddedeceği saati sunar. Hiçbir şey yazmaz. Mola tek takvime aittir: başka takvimdeki kardeşler hiçbir kararda sayılmaz.
 */
final class Breaks {

	/**
	 * Taşınan rezervasyon `$start`'ta ne kaplar? Kardeş saatin hemen önüne gelirse molasızdır (molayı o saat taşır); hemen
	 * arkasına gelirse öndekinin molası kalkar, mola kendisine geçer (K-015). Yanında kardeş yoksa eski birim sayısı korunur
	 * (`alone`). Tam bitişik değilse (arada molasından kısa boşluk) katılım sayılmaz, saat dolu kalır.
	 *
	 * @param Reservation        $r        Taşınan rezervasyon.
	 * @param list<Reservation>  $siblings Siparişin birim tutan satırları (kendisi olabilir, sayılmaz).
	 * @param \DateTimeImmutable $start    Yeni başlangıç.
	 * @param int                $held     Tuttuğu birim sayısı.
	 * @param int                $buffer   Güncel ara (dk).
	 * @return array{minutes:int,before:?Reservation} Kaplayacağı süre (dk) ve molası kalkacak öndeki kardeş.
	 */
	public static function place( Reservation $r, array $siblings, \DateTimeImmutable $start, int $held, int $buffer ): array {
		$duration = self::minutes( $r );
		$from     = $start->getTimestamp();
		$before   = null;
		$next     = false;
		foreach ( $siblings as $s ) {
			if ( $s->id === $r->id || $s->resourceId !== $r->resourceId ) {
				continue;
			}
			$next   = $next || $s->startsAt->getTimestamp() === $from + $duration * MINUTE_IN_SECONDS;
			$before = $before ?? ( $s->endsAt->getTimestamp() === $from ? $s : null );
		}
		$minutes = $before ? max( $held * Rules::STEP, $duration + $buffer ) : self::alone( $r, $siblings, $held, $buffer );
		return array(
			'minutes' => $next ? $duration : $minutes,
			'before'  => $before,
		);
	}

	/**
	 * Yeni yerinde yanında kardeş saat olmayan satırın süresi (dk). Eski birim sayısı korunur; arkasında aynı siparişin saati
	 * olduğu için molasız (ya da kısa molalı) duran satır yeni yerinde güncel molayı alır. Birimi olmayan satır: süre, yalnız
	 * `conflict` satırda güncel mola ile.
	 *
	 * @param Reservation       $r        Taşınan rezervasyon.
	 * @param list<Reservation> $siblings Siparişin birim tutan satırları.
	 * @param int               $held     Tuttuğu birim sayısı.
	 * @param int               $buffer   Güncel ara (dk).
	 */
	private static function alone( Reservation $r, array $siblings, int $held, int $buffer ): int {
		$duration = self::minutes( $r );
		if ( $held <= 0 ) {
			return $duration + ( 'conflict' === $r->status ? $buffer : 0 );
		}
		$gap = self::gapAfter( $r, $siblings );
		return null !== $gap && $gap < $buffer ? max( $held * Rules::STEP, $duration + $buffer ) : $held * Rules::STEP;
	}

	/**
	 * Boşalan satırın birimlerinden, önündeki kardeş saate mola olarak KALACAK olanlar. Mola yeni son saate geçer: birimler
	 * silinmez, sahibi değişir. Kesintisiz ilerler; başkasının oturduğu ya da boş birimde durur.
	 *
	 * @param Reservation       $freed    Boşalan (iptal edilen ya da taşınan) satır; birimleri henüz yerinde.
	 * @param list<Reservation> $siblings Siparişin birim tutan satırları.
	 * @param int               $buffer   Güncel ara (dk).
	 * @return array{to:Reservation,units:list<string>}|null Yeni sahip ve birimler ('Y-m-d H:i:s' UTC).
	 */
	public static function handover( Reservation $freed, array $siblings, int $buffer ): ?array {
		$previous = null;
		foreach ( $siblings as $s ) {
			if ( $s->id !== $freed->id && $s->resourceId === $freed->resourceId && $s->endsAt <= $freed->startsAt && ( null === $previous || $s->endsAt > $previous->endsAt ) ) {
				$previous = $s;
			}
		}
		if ( null === $previous || $freed->startsAt->getTimestamp() - $previous->endsAt->getTimestamp() >= $buffer * MINUTE_IN_SECONDS ) {
			return null;
		}
		$window = self::keys( Units::span( $previous->endsAt, 0, $buffer ) );
		$owners = array();
		foreach ( Units::occupants( $window, $freed->resourceId ) as $row ) {
			$owners[ $row['unit_start'] ][] = $row['reservation_id'];
		}
		$units = array();
		foreach ( $window as $unit ) {
			$own = $owners[ $unit ] ?? array();
			if ( in_array( $previous->id, $own, true ) ) {
				continue;
			}
			if ( array( $freed->id ) !== $own ) {
				break;
			}
			$units[] = $unit;
		}
		return $units ? array(
			'to'    => $previous,
			'units' => $units,
		) : null;
	}

	/**
	 * Yeniden alınacak satırların birimleri: süre + mola; mola siparişin sıradaki saatine kadar kısalır.
	 *
	 * @param list<Reservation> $targets Yeniden alınacak satırlar.
	 * @param list<Reservation> $rows    Siparişin yerinde kalan, birim tutan satırları (hedefler de olabilir).
	 * @param int               $buffer  Ara (dk).
	 * @return array<int,list<\DateTimeImmutable>> Rezervasyon kimliği → birimler (artan).
	 */
	public static function spans( array $targets, array $rows, int $buffer ): array {
		$all = array_merge( $targets, $rows );
		$out = array();
		foreach ( $targets as $r ) {
			$gap           = self::gapAfter( $r, $all );
			$out[ $r->id ] = Units::span( $r->startsAt, self::minutes( $r ), null === $gap ? $buffer : min( $buffer, $gap ) );
		}
		return $out;
	}

	/**
	 * Bitişten sonra başlayan ilk kardeşe kadar geçen süre (dk); yoksa null.
	 *
	 * @param Reservation       $r        Satır.
	 * @param list<Reservation> $siblings Siparişin satırları.
	 */
	public static function gapAfter( Reservation $r, array $siblings ): ?int {
		$gap = null;
		foreach ( $siblings as $s ) {
			if ( $s->id !== $r->id && $s->resourceId === $r->resourceId && $s->startsAt >= $r->endsAt ) {
				$minutes = intdiv( $s->startsAt->getTimestamp() - $r->endsAt->getTimestamp(), MINUTE_IN_SECONDS );
				$gap     = null === $gap ? $minutes : min( $gap, $minutes );
			}
		}
		return $gap;
	}

	/**
	 * Satırın süresi (dk, ara hariç).
	 *
	 * @param Reservation $r Satır.
	 */
	private static function minutes( Reservation $r ): int {
		return intdiv( $r->endsAt->getTimestamp() - $r->startsAt->getTimestamp(), MINUTE_IN_SECONDS );
	}

	/**
	 * Birim anahtarları.
	 *
	 * @param list<\DateTimeImmutable> $units Birimler (UTC).
	 * @return list<string>
	 */
	private static function keys( array $units ): array {
		return array_map( static fn( \DateTimeImmutable $u ): string => $u->format( Units::FORMAT ), $units );
	}
}
