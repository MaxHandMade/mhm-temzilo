<?php
/**
 * Ödemede gelen dilim seçiminin sunucu doğrulaması (spec §6.3).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Checkout;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MhmTemzilo\Availability\HoursSource;
use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Availability\Units;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Schedule\Rules;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- imzalar sözleşmeyle camelCase.

/**
 * DOLULUĞA BAKMAZ: doluluğu yalnız `claim()` söyler (409). Aksi hâlde açık kalmış eski sayfa 409 yerine 400 alır ve aynı
 * siparişin yeniden gönderimi kendi tutmasını dolu görür. Süre her zaman ürün metasından gelir; istemcinin gönderdiği
 * başka alanlar (ör. `duration`) okunmaz.
 */
final class SlotValidator {

	/** Şemadaki üst sınırla aynı. */
	public const MAX_SLOTS = 10;

	/**
	 * Dilimleri doğrular; artan, UTC `DateTimeImmutable` listesini ve hangi takvimin hangilerini sunduğunu döner.
	 *
	 * Sıra: boş → biçim → tekrar → sayı aralığı → adet → örtüşme → takvim (ızgara/düzen/istisna/ön süre/ufuk).
	 *
	 * Adaylardan hiçbirinin sunmadığı dilim reddedilir. Dilimlerin hepsini birden sunan aday bulunmaması burada ret değildir:
	 * kararı doluluğu da gören alma verir (`ReservationRepository::planClaim`). Siparişin satırları yerinde kalıyorsa
	 * (`$assigned`) her dilim yalnız kendi takviminde denetlenir, adaylara bakılmaz; tekrar, örtüşme ve mola da takvim başınadır.
	 *
	 * @param BookableProduct $p         Sepetteki/siparişteki randevulu satırın ürünü.
	 * @param array<mixed>    $isoSlots  İstemciden gelen ISO-8601 dizgiler.
	 * @param int             $lineQty   Satır adedi.
	 * @param list<int>       $calendars Aday takvimler, tercih sırasıyla.
	 * @param list<int>|null  $assigned  Dilim başına takvim, `$isoSlots` sırasıyla (null = adaylardan biri).
	 * @return array{slots:list<\DateTimeImmutable>,offers:array<int,list<int>>} `offers`: takvim → sunduğu dilimlerin `slots`
	 *                                                                           içindeki sıra numaraları.
	 * @throws RouteException 400: mhmtemzilo_no_slots | mhmtemzilo_bad_format | mhmtemzilo_duplicate | mhmtemzilo_count_range |
	 *                        mhmtemzilo_qty_mismatch | mhmtemzilo_overlap | mhmtemzilo_not_bookable.
	 */
	public static function validate( BookableProduct $p, array $isoSlots, int $lineQty, array $calendars, ?array $assigned = null ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$isoSlots = array_values( $isoSlots );
		if ( ! $isoSlots ) {
			throw self::fail( 'mhmtemzilo_no_slots', esc_html__( 'Please choose a time for your appointment.', 'mhm-temzilo' ) );
		}
		if ( count( $isoSlots ) > self::MAX_SLOTS ) {
			throw self::count_range( (int) $p->minSlots, (int) $p->maxSlots );
		}

		$places = array(); // Dilim + takvimi (0 = henüz belli değil).
		$seen   = array();
		foreach ( $isoSlots as $i => $iso ) {
			$dt = self::parse( $iso );
			if ( ! $dt ) {
				throw self::fail( 'mhmtemzilo_bad_format', esc_html__( 'The chosen time could not be read. Please choose the time again.', 'mhm-temzilo' ) );
			}
			$on = $assigned[ $i ] ?? 0;
			$ts = $dt->getTimestamp();
			if ( isset( $seen[ $on ][ $ts ] ) ) {
				throw self::fail( 'mhmtemzilo_duplicate', esc_html__( 'The same time was chosen more than once.', 'mhm-temzilo' ) );
			}
			$seen[ $on ][ $ts ] = true;
			$places[]           = array( $dt, $on );
		}
		usort( $places, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		$slots = array_column( $places, 0 );
		$on    = array_column( $places, 1 );

		$count = count( $slots );
		if ( $count < $p->minSlots || $count > $p->maxSlots ) {
			throw self::count_range( (int) $p->minSlots, (int) $p->maxSlots );
		}
		self::assertQuantity( $p, $count, $lineQty );

		$units = array();
		foreach ( Units::runs( $slots, $p->durationMin, Rules::load()->bufferMin, $on ) as $i => $span ) {
			foreach ( $span as $unit ) {
				$key = $unit->format( Units::FORMAT );
				if ( isset( $units[ $on[ $i ] ][ $key ] ) ) {
					throw self::fail( 'mhmtemzilo_overlap', esc_html__( 'The chosen times overlap each other.', 'mhm-temzilo' ) );
				}
				$units[ $on[ $i ] ][ $key ] = true;
			}
		}

		// Saatler yalnız alınabilir günler için sorulur: aralığı ziyaretçinin gönderdiği tarih belirlemez.
		$tz     = wp_timezone();
		$dates  = array_map( static fn( \DateTimeImmutable $s ): string => $s->setTimezone( $tz )->format( 'Y-m-d' ), array_filter( $slots, static fn( \DateTimeImmutable $s ): bool => SlotCalculator::withinHorizon( $p, $s ) ) );
		$hours  = isset( $dates[0] ) ? new HoursSource( $dates[0], end( $dates ) ) : null; // İlk saat dışarıdaysa ret kesindir.
		$offers = array();
		foreach ( $slots as $i => $slot ) {
			$offered = false;
			$asked   = null === $assigned ? $calendars : array( $on[ $i ] );
			foreach ( null !== $hours && isset( $dates[ $i ] ) ? $asked : array() as $calendar ) {
				if ( SlotCalculator::isBookable( $p, $calendar, $slot, $hours ) ) {
					$offers[ $calendar ][] = $i;
					$offered               = true;
				}
			}
			if ( ! $offered ) {
				throw self::fail(
					'mhmtemzilo_not_bookable',
					esc_html__( 'The chosen time is no longer offered. Please choose another time.', 'mhm-temzilo' ),
					array( 'slot' => esc_html( self::iso( $slot ) ) )
				);
			}
		}
		return array(
			'slots'  => $slots,
			'offers' => $offers,
		);
	}

	/**
	 * Satır adedi dilim sayısıyla uyuşuyor mu: `per_slot` → adet = dilim sayısı, `fixed` → adet = 1. Yeni almada ve
	 * mevcut tutmanın HER yeniden kullanımında (order-pay dahil: kalem adedi sonradan değişmiş olabilir) denetlenir.
	 *
	 * @param BookableProduct $p       Ürün.
	 * @param int             $count   Dilim sayısı (istek ya da kayıtlı talep).
	 * @param int             $lineQty  Satır (sepet ya da sipariş kalemi) adedi.
	 * @param bool            $orderPay Order-pay yolu (sepet yok): iletide sipariş anılır.
	 * @throws RouteException 400 mhmtemzilo_qty_mismatch.
	 */
	public static function assertQuantity( BookableProduct $p, int $count, int $lineQty, bool $orderPay = false ): void {
		$expected = 'fixed' === $p->pricing ? 1 : $count;
		if ( $lineQty !== $expected ) {
			throw self::fail(
				'mhmtemzilo_qty_mismatch',
				$orderPay
					? esc_html__( 'The quantity in this order does not match the number of booked times, so the order cannot be paid as it is. Please place a new order on the checkout page.', 'mhm-temzilo' )
					: esc_html__( 'The quantity in your cart does not match the number of chosen times. Please reload the page and try again.', 'mhm-temzilo' ),
				array(
					'expected' => (int) $expected,
					'quantity' => (int) $lineQty,
				)
			);
		}
	}

	/**
	 * Yalnız biçim: ISO-8601 (saat dilimi zorunlu) → UTC. Geçersiz takvim tarihi (2026-02-30) reddedilir.
	 *
	 * @param mixed $iso Ham değer.
	 */
	public static function parse( $iso ): ?\DateTimeImmutable {
		if ( ! is_string( $iso ) || ! preg_match( '/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})(?::\d{2})?(?:\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $iso, $m ) ) {
			return null;
		}
		try {
			$dt = new \DateTimeImmutable( $iso );
		} catch ( \Exception $e ) {
			return null;
		}
		if ( $dt->format( 'Y-m-d\TH:i' ) !== $m[1] . 'T' . $m[2] ) {
			return null;
		}
		return $dt->setTimezone( new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Saklama/yanıt biçimi: `2026-11-17T07:00:00Z`.
	 *
	 * @param \DateTimeImmutable $dt An.
	 */
	public static function iso( \DateTimeImmutable $dt ): string {
		return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Sayı aralığı hatası.
	 *
	 * @param int $min Ürünün en az dilim sayısı.
	 * @param int $max Ürünün en çok dilim sayısı.
	 */
	private static function count_range( int $min, int $max ): RouteException {
		return self::fail(
			'mhmtemzilo_count_range',
			$min === $max
				/* translators: %d: number of time slots. */
				? esc_html( sprintf( _n( 'Choose %d time for this service.', 'Choose %d times for this service.', $max, 'mhm-temzilo' ), $max ) )
				/* translators: 1: minimum number of slots, 2: maximum number of slots. */
				: esc_html( sprintf( __( 'Choose between %1$d and %2$d times for this service.', 'mhm-temzilo' ), $min, $max ) ),
			array(
				'min' => $min,
				'max' => $max,
			)
		);
	}

	/**
	 * 400 RouteException.
	 *
	 * @param string              $code    Hata kodu.
	 * @param string              $message Müşteri iletisi (esc_html'li: OrderPayGuard bunu wc_add_notice ile basar).
	 * @param array<string,mixed> $data    Ek veri.
	 */
	private static function fail( string $code, string $message, array $data = array() ): RouteException {
		return new RouteException( $code, $message, 400, $data );
	}
}
