<?php
/**
 * Müsaitlik hesabı: açık saatler + ön süre/ufuk + dolu birimler → sunulan dilimler.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Availability;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\Breaks;
use MhmTemzilo\Reservation\Capacity;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SeatPolicy;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- imzalar sözleşmeyle camelCase.

/**
 * Tüm hesap işletme saat diliminde (`wp_timezone()`) yapılır; çıktı `start` UTC'dir.
 * Dilim ızgarası = ürün süresi adımı, o günün (birleştirilmiş) açık aralığının başından. Açık saatler yalnız `HoursSource`'tan
 * gelir; burada haftalık düzen ve istisna okunmaz.
 */
final class SlotCalculator {

	/** `days()` en çok bu kadar gün döndürür. */
	private const MAX_DAYS = 62;

	/**
	 * Gün başına özet. Aralık `bugün_yerel … bugün_yerel + horizonDays` ile ve en çok 62 günle sınırlanır
	 * (dışı çıktıda yer almaz).
	 *
	 * `open` = takvim (haftalık düzen + istisnalar + ön süre/ufuk) sonrası aday dilim var; doluluktan BAĞIMSIZ.
	 * `free` = en az 1 yeri kalan aday dilim sayısı (kural 8; kapasite 1'de dolu birime değmeyenler). Tam dolu açık gün:
	 * open=true, free=0. Birden çok takvimde `open` = en az birinde aday var, `free` = birleşen saatler (`unite()`). Meşgul saat
	 * yalnız `free`'yi azaltır; takvim başına bütün aralık için bir kez sorulur.
	 *
	 * @param BookableProduct $p         Ürün.
	 * @param list<int>       $calendars Takvimler; boş liste = hiç saat yok.
	 * @param string          $fromDate  Y-m-d (yerel, dahil).
	 * @param string          $toDate    Y-m-d (yerel, dahil).
	 * @param int|null        $capacity  Ürünün şimdiki kapasitesi (istek başına bir kez okunur; null = burada okunur).
	 * @return list<array{date:string,open:bool,free:int}>
	 */
	public static function days( BookableProduct $p, array $calendars, string $fromDate, string $toDate, ?int $capacity = null ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$tz   = wp_timezone();
		$from = \DateTimeImmutable::createFromFormat( '!Y-m-d', $fromDate, $tz );
		$to   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $toDate, $tz );
		if ( ! $from || ! $to ) {
			return array();
		}
		$today = Clock::now()->setTimezone( $tz )->setTime( 0, 0 );
		$from  = max( $from, $today );
		$to    = min( $to, $today->modify( '+' . $p->horizonDays . ' days' ), $from->modify( '+' . ( self::MAX_DAYS - 1 ) . ' days' ) );
		if ( $to < $from ) {
			return array();
		}
		$rules     = Rules::load();
		$source    = new HoursSource( $from->format( 'Y-m-d' ), $to->format( 'Y-m-d' ) );
		$until     = $to->modify( '+1 day' )->modify( '+' . ( $p->durationMin + $rules->bufferMin ) . ' minutes' );
		$hours     = array();
		$occupancy = array();
		foreach ( $calendars as $calendar ) {
			$hours[ $calendar ]     = $source->for( $p->productId, $calendar );
			$occupancy[ $calendar ] = Units::occupancy( $from, $until, $calendar );
		}
		$capacity = $capacity ?? Capacity::forProduct( $p->productId );

		$out   = array();
		$slots = array_fill_keys( $calendars, array() );
		foreach ( self::each_day( $from, $to ) as $d ) {
			$open = false;
			foreach ( $calendars as $calendar ) {
				$candidates = self::candidates( $p, $d, $hours[ $calendar ] );
				$open       = $open || count( $candidates ) > 0;
				array_push( $slots[ $calendar ], ...self::with_seats( $p, $calendar, $rules, $candidates, $occupancy[ $calendar ], $capacity ) );
			}
			$date         = $d->format( 'Y-m-d' );
			$out[ $date ] = array(
				'date' => $date,
				'open' => $open,
				'free' => 0,
			);
		}
		foreach ( $slots as $calendar => $list ) {
			$slots[ $calendar ] = self::without_busy( $list, $p->productId, $calendar, 'customer', null );
		}
		foreach ( self::unite( array_values( $slots ) ) as $slot ) {
			++$out[ $slot[0]->setTimezone( $tz )->format( 'Y-m-d' ) ]['free'];
		}
		return array_values( $out );
	}

	/**
	 * Bir yerel günün sunulan dilimleri ve her birinin kalan yeri (K2: birimlerdeki kalanın en küçüğü). Yalnız en az 1 yeri
	 * kalanlar döner; karar `SeatPolicy::seatsLeft` (kabulle aynı fonksiyon, R18). `seatsLeft` REST yanıtına yalnız ürün
	 * kapasitesi 1'den büyükse girer (K8). Birden çok takvimde saatler birleşir (`unite()`).
	 *
	 * @param BookableProduct $p         Ürün.
	 * @param list<int>       $calendars Takvimler; boş liste = hiç saat yok.
	 * @param string          $localDate Y-m-d (yerel).
	 * @param int|null        $capacity  Ürünün şimdiki kapasitesi (null = burada okunur).
	 * @return list<array{start:string,label:string,seatsLeft:int}>
	 */
	public static function seatSlots( BookableProduct $p, array $calendars, string $localDate, ?int $capacity = null ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $localDate, wp_timezone() );
		if ( ! $day ) {
			return array();
		}
		$rules    = Rules::load();
		$capacity = $capacity ?? Capacity::forProduct( $p->productId );
		$source   = self::day_source( $day );
		$until    = $day->modify( '+1 day' )->modify( '+' . ( $p->durationMin + $rules->bufferMin ) . ' minutes' );
		$slots    = array();
		foreach ( $calendars as $calendar ) {
			$candidates = self::candidates( $p, $day, $source->for( $p->productId, $calendar ) );
			$seats      = self::with_seats( $p, $calendar, $rules, $candidates, Units::occupancy( $day, $until, $calendar ), $capacity );
			$slots[]    = self::without_busy( $seats, $p->productId, $calendar, 'customer', null );
		}
		$utc = new \DateTimeZone( 'UTC' );
		$out = array();
		foreach ( self::unite( $slots ) as $c ) {
			$out[] = array(
				'start'     => $c[0]->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' ),
				'label'     => self::timeLabel( $c[0] ),
				'end'       => self::timeLabel( $c[0]->modify( '+' . $p->durationMin . ' minutes' ) ),
				'seatsLeft' => $c[1],
			);
		}
		return $out;
	}

	/**
	 * Müşteri saat değiştirme ızgarası (1.3.0, spec §3.2.4 adım 2): `$localDate` gününün, ürünün şimdiki süre ızgarası + ön süre +
	 * ufuk içindeki dilimleri (`candidates`); doluluk `reschedule()` ile AYNI birimlerle (`moves`) ve kendi birimleri
	 * sayılmadan ölçülür; sınır satırın `capacity` anlık görüntüsüyle (K4), karar `SeatPolicy::seatsLeft` (kabulle aynı fonksiyon,
	 * K6 denetimi açık). Takvim, randevunun kendi takvimidir. Kendi şimdiki başlangıcı ve aynı siparişin kardeş başlangıçları
	 * çıkar. `seatsLeft` yalnız etkin kapasite 1'den büyükse.
	 *
	 * @param BookableProduct          $p             Ürün.
	 * @param Reservation              $r             Taşınacak rezervasyon.
	 * @param string                   $localDate     Y-m-d (yerel).
	 * @param list<\DateTimeImmutable> $siblingStarts Aynı siparişin diğer satırlarının başlangıçları.
	 * @return list<array{start:string,label:string,seatsLeft?:int}>
	 */
	public static function customerSlots( BookableProduct $p, Reservation $r, string $localDate, array $siblingStarts ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $localDate, wp_timezone() );
		if ( ! $day ) {
			return array();
		}
		$limit = SeatPolicy::limit( $r->capacity, Capacity::forProduct( $p->productId ) );
		$moves = self::moves( $r, $day );
		$skip  = array( $r->startsAt->getTimestamp() => true );
		foreach ( $siblingStarts as $sibling ) {
			$skip[ $sibling->getTimestamp() ] = true;
		}
		$source = self::day_source( $day );
		$free   = array();
		foreach ( self::candidates( $p, $day, $source->for( $p->productId, $r->resourceId ) ) as $start ) {
			if ( isset( $skip[ $start->getTimestamp() ] ) ) {
				continue;
			}
			[ $keys, $occupancy ] = $moves( $start );
			$left                 = SeatPolicy::seatsLeft( $p->productId, $r->resourceId, $start, $keys, $occupancy, $limit, true, $source );
			if ( $left > 0 ) {
				$free[] = array( $start, $left, count( $keys ) * Rules::STEP );
			}
		}
		$utc = new \DateTimeZone( 'UTC' );
		$out = array();
		foreach ( self::without_busy( $free, $p->productId, $r->resourceId, 'customer', $r ) as $c ) {
			$slot = array(
				'start' => $c[0]->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' ),
				'label' => self::timeLabel( $c[0] ),
			);
			if ( $limit > 1 ) {
				$slot['seatsLeft'] = $c[1];
			}
			$out[] = $slot;
		}
		return $out;
	}

	/**
	 * Taşınan satırın o gün bir başlangıçta kaplayacağı birimler ve o başlangıç için sayılacak doluluk — `reschedule()` ile
	 * aynı kural (`Breaks::place` + `Breaks::handover`): satır kalkınca önündeki kardeşe kalan mola doludur; yeni saat bir
	 * kardeşin hemen arkasıysa o kardeşin molası (devredilen dahil) sayılmaz, aynı birimdeki başka müşteri sayılır.
	 *
	 * @param Reservation        $r   Taşınan rezervasyon.
	 * @param \DateTimeImmutable $day Yerel gün başı.
	 * @return \Closure(\DateTimeImmutable):array{0:list<string>,1:array<string,list<array{product_id:?int,starts_at:?string,capacity:?int,seats:int}>>}
	 */
	private static function moves( Reservation $r, \DateTimeImmutable $day ): \Closure {
		global $wpdb;
		$buffer   = Rules::load()->bufferMin;
		$held     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reservation_id = %d', Schema::table( 'occupancy' ), $r->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi doluluk tablomuz; taze okuma gerekir (önbellek birim sayısını bozar).
		$siblings = null === $r->orderId ? array() : ReservationRepository::occupying( $r->orderId );
		$kept     = Breaks::handover( $r, $siblings, $buffer );
		$longest  = max( $held * Rules::STEP, intdiv( $r->endsAt->getTimestamp() - $r->startsAt->getTimestamp(), MINUTE_IN_SECONDS ) + $buffer );
		$until    = $day->modify( '+1 day' )->modify( '+' . $longest . ' minutes' );
		$read     = static function ( ?Reservation $before ) use ( $r, $day, $until, $kept ): array {
			$occupancy = Units::occupancy( $day, $until, $r->resourceId, $r->id, $before );
			if ( null === $kept || ( $before && $before->id === $kept['to']->id ) ) {
				return $occupancy;
			}
			foreach ( $kept['units'] as $unit ) {
				$occupancy[ $unit ][] = array(
					'product_id' => $kept['to']->productId,
					'starts_at'  => $kept['to']->startsAt->format( Units::FORMAT ),
					'capacity'   => $kept['to']->capacity,
					'seats'      => 1,
				);
			}
			return $occupancy;
		};
		$seen     = array();
		return static function ( \DateTimeImmutable $start ) use ( $r, $siblings, $held, $buffer, $read, &$seen ): array {
			$place       = Breaks::place( $r, $siblings, $start, $held, $buffer );
			$id          = $place['before'] ? $place['before']->id : 0;
			$seen[ $id ] = $seen[ $id ] ?? $read( $place['before'] );
			return array( self::unit_keys( $start, $place['minutes'], 0 ), $seen[ $id ] );
		};
	}

	/**
	 * Başlangıç ızgara/düzen/istisna/ön süre/ufuk kurallarına uyuyor mu? Doluluğa BAKMAZ (o `claim()` işi).
	 *
	 * @param BookableProduct    $p        Ürün.
	 * @param int                $calendar Takvim.
	 * @param \DateTimeImmutable $startUtc Dilim başlangıcı.
	 * @param HoursSource|null   $hours    Birden çok saat denetleyenin paylaştığı kaynak (null = o gün burada okunur).
	 */
	public static function isBookable( BookableProduct $p, int $calendar, \DateTimeImmutable $startUtc, ?HoursSource $hours = null ): bool {
		$tz  = wp_timezone();
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $startUtc->setTimezone( $tz )->format( 'Y-m-d' ), $tz );
		if ( ! $day ) {
			return false;
		}
		$ts = $startUtc->getTimestamp();
		foreach ( self::candidates( $p, $day, ( $hours ?? self::day_source( $day ) )->for( $p->productId, $calendar ) ) as $c ) {
			if ( $c->getTimestamp() === $ts ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Yönetici ızgarası (spec §15.10): o yerel günün açık aralıkları içinde, aralık başından 15 dakikalık adımlar; ön süre ve
	 * ufuk UYGULANMAZ (yönetici bugün için de ekler), yalnız şimdiden önceki başlangıçlar çıkar. Kalan yeri olmayan dilim
	 * çıkmaz (`SeatPolicy::seatsLeft`, kabulle aynı karar — R18): kapasite 1'de süre + ara birimlerinden biri doluysa; grup
	 * ürününde aynı ürün + aynı başlangıç olmayan doluluğa değerse (kural 4) ya da katılım ürünün şimdiki ızgarasında
	 * değilse (K6). Birden çok takvimde saatler birleşir (`unite()`). `$excludeReservation` birimleri dolu sayılmaz (o randevunun saatini değiştirirken; K4 taşıma kabulü).
	 *
	 * @param int       $durationMin        Süre (dk).
	 * @param int       $bufferMin          Ara (dk); saat değişiminde kullanılmaz, satırın taşıyacağı mola hesaplanır.
	 * @param string    $localDate          Y-m-d (yerel).
	 * @param int       $productId          Ebeveyn ürün (açık saatler ve K3 sahipliği; 0 = bilinmiyor → her doluluk yabancı).
	 * @param list<int> $calendars          Takvimler (boş = hiç saat yok); saat değişiminde randevunun kendi takvimi geçerlidir.
	 * @param int       $excludeReservation Birimleri yok sayılacak rezervasyon (0 = yok).
	 * @param int|null  $capacity           Gelenin kapasitesi: ekleme = ürünün şimdiki, saat değişimi = rezervasyonun `capacity`'si (null = şimdiki).
	 * @param int|null  $current            Ürünün şimdiki kapasitesi (istek başına bir kez; null = burada okunur).
	 * @return list<array{start:string,label:string,seatsLeft:int}> `start` ISO-8601 UTC (`Z`), `label` yerel saat, site biçiminde.
	 */
	public static function adminSlots( int $durationMin, int $bufferMin, string $localDate, int $productId, array $calendars, int $excludeReservation = 0, ?int $capacity = null, ?int $current = null ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $localDate, wp_timezone() );
		if ( ! $day || $durationMin < Rules::STEP ) {
			return array();
		}
		$moving    = $excludeReservation > 0 ? ReservationRepository::find( $excludeReservation ) : null;
		$moves     = $moving ? self::moves( $moving, $day ) : null;
		$calendars = $moving ? array( $moving->resourceId ) : $calendars;
		$until     = $day->modify( '+1 day' )->modify( '+' . ( $durationMin + $bufferMin ) . ' minutes' );
		$current   = $current ?? ( $productId > 0 ? Capacity::forProduct( $productId ) : 1 );
		$limit     = SeatPolicy::limit( $capacity ?? $current, $current );
		$source    = self::day_source( $day );
		$now       = Clock::now()->getTimestamp();
		$slots     = array();
		foreach ( $calendars as $calendar ) {
			$occupancy = Units::occupancy( $day, $until, $calendar, $excludeReservation );
			$free      = array();
			foreach ( $source->for( $productId, $calendar )->ranges( $day ) as $range ) {
				for ( $m = $range[0]; $m + $durationMin <= $range[1]; $m += Rules::STEP ) {
					$start = OpenHours::at( $day, $m );
					if ( ! $start || $start->getTimestamp() < $now ) {
						continue;
					}
					// Kendi saatinde kalırsa molası değişmez (`reschedule()` ile aynı); çakışan satırın birimi yoktur, mola da ister.
					$stays            = null !== $moving && $moving->isActive() && $start->getTimestamp() === $moving->startsAt->getTimestamp();
					[ $keys, $taken ] = $moves && ! $stays ? $moves( $start ) : array( self::unit_keys( $start, $durationMin, $stays ? 0 : $bufferMin ), $occupancy );
					$left             = SeatPolicy::seatsLeft( $productId, $calendar, $start, $keys, $taken, $limit, true, $source );
					if ( $left > 0 ) {
						$free[] = array( $start, $left, count( $keys ) * Rules::STEP );
					}
				}
			}
			$slots[] = self::without_busy( $free, $productId, $calendar, 'admin', $moving );
		}
		$utc = new \DateTimeZone( 'UTC' );
		$out = array();
		foreach ( self::unite( $slots ) as $c ) {
			$out[] = array(
				'start'     => $c[0]->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' ),
				'label'     => self::timeLabel( $c[0] ),
				'seatsLeft' => $c[1],
			);
		}
		return $out;
	}

	/**
	 * Aralıkta aday başlangıcı olan yerel günler (açık saatler + ön süre + ufuk), artan; doluluk OKUNMAZ — sayfa çiziminde
	 * sorgu yükü olmasın diye. Müşteri "yönet" seçicisi bunların ilkine açılır (G3), ötekileri kapalı gösterir.
	 *
	 * @param BookableProduct $p        Ürün.
	 * @param int             $calendar Takvim.
	 * @param string          $fromDate Y-m-d (yerel, dahil).
	 * @param string          $toDate   Y-m-d (yerel, dahil).
	 * @return list<string>
	 */
	public static function openDays( BookableProduct $p, int $calendar, string $fromDate, string $toDate ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$tz   = wp_timezone();
		$from = \DateTimeImmutable::createFromFormat( '!Y-m-d', $fromDate, $tz );
		$to   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $toDate, $tz );
		if ( ! $from || ! $to || $to < $from ) {
			return array();
		}
		$out   = array();
		$hours = ( new HoursSource( $from->format( 'Y-m-d' ), $to->format( 'Y-m-d' ) ) )->for( $p->productId, $calendar );
		foreach ( self::each_day( $from, $to ) as $d ) {
			if ( self::candidates( $p, $d, $hours ) ) {
				$out[] = $d->format( 'Y-m-d' );
			}
		}
		return $out;
	}

	/**
	 * Dilim saati, siparişteki kart ve e-postalarla aynı site saat biçiminde (G4).
	 *
	 * @param \DateTimeImmutable $at An.
	 */
	private static function timeLabel( \DateTimeImmutable $at ): string {
		$format = (string) get_option( 'time_format', 'H:i' );
		return (string) wp_date( '' !== $format ? $format : 'H:i', $at->getTimestamp() ); // Boş kayıtlı biçim boş düğme vermesin.
	}

	/**
	 * Yönetici ızgarasına uyuyor mu (doluluğa BAKMAZ, o `claim()`/`reschedule()` işi): şimdiden önce değil, yerel saatte
	 * 15 dakikalık birime hizalı ve [başlangıç, başlangıç + süre) o günün tek bir açık aralığının içinde.
	 *
	 * @param int                $durationMin Süre (dk).
	 * @param \DateTimeImmutable $startUtc    Başlangıç.
	 * @param int                $productId   Ebeveyn ürün.
	 * @param int                $calendar    Takvim.
	 * @param HoursSource|null   $hours       Birden çok takvim denetleyenin paylaştığı kaynak (null = o gün burada okunur).
	 */
	public static function isAdminBookable( int $durationMin, \DateTimeImmutable $startUtc, int $productId, int $calendar, ?HoursSource $hours = null ): bool {
		return null === self::adminRefusal( $durationMin, $startUtc, $productId, $calendar, $hours );
	}

	/**
	 * `isAdminBookable()` neden hayır der: `past`, `grid`, `closed` ya da `outside` (`OpenHours::refusal`); null = eklenebilir.
	 *
	 * @param int                $durationMin Süre (dk).
	 * @param \DateTimeImmutable $startUtc    Başlangıç.
	 * @param int                $productId   Ebeveyn ürün.
	 * @param int                $calendar    Takvim.
	 * @param HoursSource|null   $hours       Paylaşılan kaynak (null = o gün burada okunur; geçmiş saatte hiç okunmaz).
	 * @return 'past'|'grid'|'closed'|'outside'|null
	 */
	public static function adminRefusal( int $durationMin, \DateTimeImmutable $startUtc, int $productId, int $calendar, ?HoursSource $hours = null ): ?string {
		if ( $startUtc->getTimestamp() < Clock::now()->getTimestamp() ) {
			return 'past';
		}
		return ( $hours ?? self::day_source( $startUtc->setTimezone( wp_timezone() ) ) )->for( $productId, $calendar )->refusal( $startUtc, $durationMin );
	}

	/**
	 * Başlangıç 15 dk'ya hizalı ve [başlangıç, başlangıç + süre) tek bir açık aralığın içinde mi? Zamana (geçmiş/ön süre/ufuk) ve
	 * doluluğa bakmaz — çalışma saati değişikliği uyarısı (`outside_hours`) da bunu kullanır.
	 *
	 * @param \DateTimeImmutable $startUtc    Başlangıç.
	 * @param int                $durationMin Süre (dk).
	 * @param OpenHours          $hours       Ürünün takvimdeki açık saatleri.
	 */
	public static function withinOpenHours( \DateTimeImmutable $startUtc, int $durationMin, OpenHours $hours ): bool {
		return $hours->contains( $startUtc, $durationMin );
	}

	/**
	 * Tek yerel günün açık saat kaynağı.
	 *
	 * @param \DateTimeImmutable $day Yerel gün (saati önemsiz).
	 */
	private static function day_source( \DateTimeImmutable $day ): HoursSource {
		$date = $day->format( 'Y-m-d' );
		return new HoursSource( $date, $date );
	}

	/**
	 * Aralığın yerel günleri. Tarih karşılaştırılır, an değil: saatin gece yarısını atladığı günden sonra gün 01:00'de başlar
	 * ve 00:00'daki son günü geçmiş görünürdü.
	 *
	 * @param \DateTimeImmutable $from İlk gün (dahil).
	 * @param \DateTimeImmutable $to   Son gün (dahil).
	 * @return \Generator<int,\DateTimeImmutable>
	 */
	private static function each_day( \DateTimeImmutable $from, \DateTimeImmutable $to ): \Generator {
		$last = $to->format( 'Y-m-d' );
		$day  = $from;
		while ( $day->format( 'Y-m-d' ) <= $last ) {
			yield $day;
			$day = $day->modify( '+1 day' );
		}
	}

	/**
	 * Yeri olan saatlerden, takvimi başka yerde meşgul olanları çıkarır (`BusyTimes`). Bir kez, bu saatlerin tuttuğu aralık için
	 * sorulur. Taşınan randevunun kendi saati sorulmaz (`BusyTimes::holds`, yazmayla aynı karar).
	 *
	 * @param list<array{0:\DateTimeImmutable,1:int,2:int}> $slots     [başlangıç, kalan yer, randevunun tutacağı dakika: süre + mola].
	 * @param int                                           $productId Ebeveyn ürün.
	 * @param int                                           $calendar  Takvim.
	 * @param string                                        $purpose   customer|admin.
	 * @param Reservation|null                              $moving    Taşınan randevu.
	 * @return list<array{0:\DateTimeImmutable,1:int,2:int}>
	 */
	private static function without_busy( array $slots, int $productId, int $calendar, string $purpose, ?Reservation $moving ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		if ( ! $slots || ! BusyTimes::known() ) {
			return $slots;
		}
		$ends = array();
		$from = null;
		$to   = null;
		foreach ( $slots as $i => [ $start, , $minutes ] ) {
			if ( $moving && BusyTimes::holds( $moving, $start, $calendar ) ) {
				continue;
			}
			$ends[ $i ] = $start->modify( '+' . $minutes . ' minutes' );
			$from       = null === $from ? $start : min( $from, $start );
			$to         = null === $to ? $ends[ $i ] : max( $to, $ends[ $i ] );
		}
		if ( null === $from || null === $to ) {
			return $slots;
		}
		$busy = BusyTimes::load( $productId, $calendar, $from, $to, $purpose, $moving ? array( $moving->id ) : array() );
		return array_values( array_filter( $slots, static fn( array $slot, int $i ): bool => ! isset( $ends[ $i ] ) || ! $busy->hits( $slot[0], $ends[ $i ] ), ARRAY_FILTER_USE_BOTH ) );
	}

	/**
	 * Takvimlerin yeri olan saatlerini tek listede birleştirir: her saat bir kez, artan. Kalan yer en iyi TEK takvimindir,
	 * toplam değil: bir alım iki takvime bölünmez.
	 *
	 * @param list<list<array{0:\DateTimeImmutable,1:int,2:int}>> $slots Takvim başına [başlangıç, kalan yer, dakika].
	 * @return list<array{0:\DateTimeImmutable,1:int,2:int}>
	 */
	private static function unite( array $slots ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$best = array();
		foreach ( array_merge( ...$slots ) as $slot ) {
			$ts = $slot[0]->getTimestamp();
			if ( ! isset( $best[ $ts ] ) || $slot[1] > $best[ $ts ][1] ) {
				$best[ $ts ] = $slot;
			}
		}
		ksort( $best );
		return array_values( $best );
	}

	/**
	 * Adaylardan en az 1 yeri kalanlar ve kalan yerleri (`SeatPolicy::seatsLeft`). Adaylar zaten şimdiki süre ızgarasından
	 * gelir (`candidates` → `OpenHours::starts`), K6 ayrıca denetlenmez. Kapasite 1'de = süre + ara birimlerinin hiçbiri dolu
	 * olmayanlar (1.0.3).
	 *
	 * @param BookableProduct                                                                      $p          Ürün.
	 * @param int                                                                                  $calendar   Takvim.
	 * @param Rules                                                                                $rules      Genel kurallar.
	 * @param list<\DateTimeImmutable>                                                             $candidates Aday başlangıçlar.
	 * @param array<string,list<array{product_id:?int,starts_at:?string,capacity:?int,seats:int}>> $occupancy  `Units::occupancy`.
	 * @param int                                                                                  $capacity   Ürünün şimdiki kapasitesi.
	 * @return list<array{0:\DateTimeImmutable,1:int,2:int}> [başlangıç, kalan yer, tutacağı dakika].
	 */
	private static function with_seats( BookableProduct $p, int $calendar, Rules $rules, array $candidates, array $occupancy, int $capacity ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$limit = SeatPolicy::limit( $capacity, $capacity );
		$out   = array();
		foreach ( $candidates as $start ) {
			$keys = self::unit_keys( $start, $p->durationMin, $rules->bufferMin );
			$left = SeatPolicy::seatsLeft( $p->productId, $calendar, $start, $keys, $occupancy, $limit, false );
			if ( $left > 0 ) {
				$out[] = array( $start, $left, count( $keys ) * Rules::STEP );
			}
		}
		return $out;
	}

	/**
	 * Dilimin birim anahtarları ('Y-m-d H:i:s' UTC).
	 *
	 * @param \DateTimeImmutable $start       Başlangıç.
	 * @param int                $durationMin Süre (dk).
	 * @param int                $bufferMin   Ara (dk).
	 * @return list<string>
	 */
	private static function unit_keys( \DateTimeImmutable $start, int $durationMin, int $bufferMin ): array {
		$utc = new \DateTimeZone( 'UTC' );
		return array_map( static fn( \DateTimeImmutable $u ): string => $u->setTimezone( $utc )->format( Units::FORMAT ), Units::span( $start, $durationMin, $bufferMin ) );
	}

	/**
	 * Anın yerel günü alınabilir günlerden mi: bugün … bugün + ufuk (ikisi de dahil).
	 *
	 * @param BookableProduct    $p  Ürün.
	 * @param \DateTimeImmutable $at An.
	 */
	public static function withinHorizon( BookableProduct $p, \DateTimeImmutable $at ): bool {
		$tz    = wp_timezone();
		$date  = $at->setTimezone( $tz )->format( 'Y-m-d' );
		$today = Clock::now()->setTimezone( $tz )->setTime( 0, 0 );
		return $date >= $today->format( 'Y-m-d' ) && $date <= $today->modify( '+' . $p->horizonDays . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * Doluluk hariç adaylar: açık aralıklara sığan, ön süre ve ufuk içindeki dilim başlangıçları.
	 *
	 * @param BookableProduct    $p     Ürün.
	 * @param \DateTimeImmutable $day   Yerel gün başı.
	 * @param OpenHours          $hours Ürünün takvimdeki açık saatleri.
	 * @return list<\DateTimeImmutable> Artan, UTC.
	 */
	private static function candidates( BookableProduct $p, \DateTimeImmutable $day, OpenHours $hours ): array {
		if ( ! self::withinHorizon( $p, $day ) ) {
			return array();
		}
		$earliest = Clock::now()->getTimestamp() + $p->leadHours * HOUR_IN_SECONDS;
		return array_values( array_filter( $hours->starts( $p->durationMin, $day ), static fn( \DateTimeImmutable $s ): bool => $s->getTimestamp() >= $earliest ) );
	}
}
