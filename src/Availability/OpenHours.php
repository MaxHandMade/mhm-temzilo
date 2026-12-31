<?php
/**
 * Bir ürünün bir takvimdeki açık saatleri: haftalık düzen + tarih istisnaları → açık aralıklar ve süre ızgarası.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Availability;

use MhmTemzilo\Schedule\Rules;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- imzalar sözleşmeyle camelCase.

/**
 * `HoursSource::for()` verir; veritabanına bakmaz. Ön süre, ufuk ve doluluk burada YOK (`SlotCalculator`, `SeatPolicy`).
 */
final class OpenHours {

	/**
	 * Yalnız `HoursSource` kurar.
	 *
	 * @param array<int,list<array{from:string,to:string}>> $weekly     Haftalık düzen (0 = Pazartesi).
	 * @param array<string,list<array<string,mixed>>>       $exceptions Yerel tarih → o günün istisnaları.
	 * @param string                                        $fromDate   Bilinen ilk gün (Y-m-d, yerel, dahil).
	 * @param string                                        $toDate     Bilinen son gün (Y-m-d, yerel, dahil).
	 */
	public function __construct( private array $weekly, private array $exceptions, private string $fromDate, private string $toDate ) {}

	/**
	 * O yerel günün açık aralıkları, dakika cinsinden birleşik [başlangıç, bitiş). Haftalık aralıklara açık istisnalar eklenir,
	 * sonra kapalılar çıkarılır: çakışan kapalı istisna HER ZAMAN açık istisnaya baskındır (sıra: önce birleştirme, sonra kesme).
	 *
	 * @param \DateTimeImmutable $day Yerel gün başı.
	 * @return list<array{0:int,1:int}>
	 * @throws \LogicException Gün, kaynağın okuduğu aralığın dışında: istisnaları bilinmez, sessizce "açık" denmez.
	 */
	public function ranges( \DateTimeImmutable $day ): array {
		$date = $day->format( 'Y-m-d' );
		if ( $date < $this->fromDate || $date > $this->toDate ) {
			throw new \LogicException( esc_html( sprintf( 'Open hours of %s were not loaded (%s to %s).', $date, $this->fromDate, $this->toDate ) ) );
		}
		$exceptions = $this->exceptions[ $date ] ?? array();
		$ranges     = array();
		foreach ( $this->weekly[ (int) $day->format( 'N' ) - 1 ] ?? array() as $r ) {
			$ranges[] = array( self::minutes( $r['from'] ), self::minutes( $r['to'] ) );
		}
		foreach ( $exceptions as $e ) {
			if ( 'open' === $e['type'] ) {
				$ranges[] = self::exception_range( $e );
			}
		}
		$ranges = self::merge( $ranges );

		foreach ( $exceptions as $e ) {
			if ( 'closed' !== $e['type'] ) {
				continue;
			}
			$cut  = self::exception_range( $e );
			$next = array();
			foreach ( $ranges as $r ) {
				if ( $cut[1] <= $r[0] || $cut[0] >= $r[1] ) {
					$next[] = $r;
					continue;
				}
				if ( $cut[0] > $r[0] ) {
					$next[] = array( $r[0], $cut[0] );
				}
				if ( $cut[1] < $r[1] ) {
					$next[] = array( $cut[1], $r[1] );
				}
			}
			$ranges = $next;
		}
		return $ranges;
	}

	/**
	 * Süre ızgarası: o yerel günün birleşik açık aralıklarının başından süre adımlarıyla, aralığa sığan başlangıçlar. Müşteri
	 * adayları (`SlotCalculator`) ve grup katılım ızgarası (K6, `onGrid`) bu TEK kaynaktan.
	 *
	 * @param int                $durationMin Süre (dk).
	 * @param \DateTimeImmutable $day         Yerel gün başı.
	 * @return list<\DateTimeImmutable> Artan, UTC.
	 */
	public function starts( int $durationMin, \DateTimeImmutable $day ): array {
		if ( $durationMin <= 0 ) {
			return array();
		}
		$utc = new \DateTimeZone( 'UTC' );
		$out = array();
		foreach ( $this->ranges( $day ) as $range ) {
			for ( $m = $range[0]; $m + $durationMin <= $range[1]; $m += $durationMin ) {
				$start = self::at( $day, $m );
				if ( $start ) {
					$out[] = $start->setTimezone( $utc );
				}
			}
		}
		return $out;
	}

	/**
	 * Yerel günün verilen dakikasındaki an; o saat o gün yoksa null. Saatlerin ileri alındığı gün PHP 02:30'u 03:30'a
	 * kaydırır: kayan saat ızgarada ikinci kez ya da adımların arasında çıkardı. Müşteri ve yönetici ızgarası bunu kullanır.
	 *
	 * @param \DateTimeImmutable $day    Yerel gün.
	 * @param int                $minute Günün dakikası (0–1439).
	 */
	public static function at( \DateTimeImmutable $day, int $minute ): ?\DateTimeImmutable {
		$time = sprintf( '%02d:%02d', intdiv( $minute, 60 ), $minute % 60 );
		$at   = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $day->format( 'Y-m-d' ) . ' ' . $time, $day->getTimezone() );
		return $at && $at->format( 'H:i' ) === $time ? $at : null;
	}

	/**
	 * Başlangıç 15 dk'ya hizalı ve [başlangıç, başlangıç + süre) o yerel günün tek bir açık aralığının içinde mi?
	 *
	 * @param \DateTimeImmutable $startUtc    Başlangıç.
	 * @param int                $durationMin Süre (dk).
	 */
	public function contains( \DateTimeImmutable $startUtc, int $durationMin ): bool {
		return null === $this->refusal( $startUtc, $durationMin );
	}

	/**
	 * `contains()` neden hayır der: `grid` (15 dk'ya hizalı değil), `closed` (o gün hiç açık saat yok), `outside` (açık
	 * saatlere sığmıyor); null = içinde.
	 *
	 * @param \DateTimeImmutable $startUtc    Başlangıç.
	 * @param int                $durationMin Süre (dk).
	 * @return 'grid'|'closed'|'outside'|null
	 */
	public function refusal( \DateTimeImmutable $startUtc, int $durationMin ): ?string {
		$local = $startUtc->setTimezone( wp_timezone() );
		$m     = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		if ( 0 !== (int) $local->format( 's' ) || 0 !== $m % Rules::STEP || $durationMin <= 0 ) {
			return 'grid';
		}
		$ranges = $this->ranges( $local );
		foreach ( $ranges as $range ) {
			if ( $m >= $range[0] && $m + $durationMin <= $range[1] ) {
				return null;
			}
		}
		return $ranges ? 'outside' : 'closed';
	}

	/**
	 * Başlangıç verilen sürenin ızgarasında mı (`starts`)? Grup katılımı (K6) bunu kullanır.
	 *
	 * @param \DateTimeImmutable $startUtc    Başlangıç.
	 * @param int                $durationMin Süre (dk).
	 */
	public function onGrid( \DateTimeImmutable $startUtc, int $durationMin ): bool {
		$ts = $startUtc->getTimestamp();
		foreach ( $this->starts( $durationMin, $startUtc->setTimezone( wp_timezone() ) ) as $s ) {
			if ( $s->getTimestamp() === $ts ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * İstisna satırının dakika aralığı; saat yoksa tüm gün.
	 *
	 * @param array<string,mixed> $e İstisna satırı.
	 * @return array{0:int,1:int}
	 */
	private static function exception_range( array $e ): array {
		if ( empty( $e['from_time'] ) || empty( $e['to_time'] ) ) {
			return array( 0, 1440 );
		}
		return array( self::minutes( (string) $e['from_time'] ), self::minutes( (string) $e['to_time'] ) );
	}

	/**
	 * Çakışan/bitişik aralıkları birleştirir.
	 *
	 * @param list<array{0:int,1:int}> $ranges Aralıklar.
	 * @return list<array{0:int,1:int}>
	 */
	private static function merge( array $ranges ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		usort( $ranges, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		$out = array();
		foreach ( $ranges as $r ) {
			$n = count( $out );
			if ( $n && $r[0] <= $out[ $n - 1 ][1] ) {
				$out[ $n - 1 ][1] = max( $out[ $n - 1 ][1], $r[1] );
			} else {
				$out[] = $r;
			}
		}
		return $out;
	}

	/**
	 * "HH:MM" → günün dakikası.
	 *
	 * @param string $t Saat.
	 */
	private static function minutes( string $t ): int {
		return (int) substr( $t, 0, 2 ) * 60 + (int) substr( $t, 3, 2 );
	}
}
