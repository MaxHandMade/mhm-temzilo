<?php
/**
 * SlotValidator: biçim, sayı, adet, örtüşme, takvim — doluluk HARİÇ.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Checkout;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MhmTemzilo\Checkout\SlotValidator;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\ExceptionRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Schedule\WeeklySchedule;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation/BookableProduct alanları sözleşmeyle camelCase.

class SlotValidatorTest extends TemziloTestCase {

	use CheckoutFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
	}

	public function tear_down(): void {
		$this->tear_down_checkout();
		parent::tear_down();
	}

	/**
	 * Ürün görünümü.
	 *
	 * @param array<string,mixed> $meta Meta.
	 */
	private function bp( array $meta = array() ): BookableProduct {
		$bp = BookableProduct::from( wc_get_product( $this->bookable( $meta ) ) );
		$this->assertNotNull( $bp );
		return $bp;
	}

	/**
	 * Beklenen hata kodunu ölçer.
	 *
	 * @param string           $code  Kod.
	 * @param callable():mixed $call Çağrı.
	 */
	private function assert_route_error( string $code, callable $call ): RouteException {
		try {
			$call();
		} catch ( RouteException $e ) {
			$this->assertSame( $code, $e->getErrorCode() );
			$this->assertSame( 400, $e->getCode() );
			return $e;
		}
		$this->fail( "RouteException {$code} bekleniyordu." );
	}

	public function test_valid_slot_returns_utc_datetimes(): void {
		$out = SlotValidator::validate( $this->bp(), array( '2026-11-17T10:00:00+03:00' ), 1, array( 1 ) )['slots'];
		$this->assertCount( 1, $out );
		$this->assertSame( '2026-11-17T07:00:00Z', SlotValidator::iso( $out[0] ) );
	}

	public function test_empty_is_no_slots(): void {
		$this->assert_route_error( 'mhmtemzilo_no_slots', fn() => SlotValidator::validate( $this->bp(), array(), 1, array( 1 ) ) );
	}

	public function test_bad_format_rejected(): void {
		$bp = $this->bp();
		foreach ( array( 'yarın 10:00', '2026-11-17 07:00:00', '2026-02-30T07:00:00Z', 1763362800, array( 'x' ) ) as $bad ) {
			$this->assert_route_error( 'mhmtemzilo_bad_format', fn() => SlotValidator::validate( $bp, array( $bad ), 1, array( 1 ) ) );
		}
	}

	public function test_fixed_qty_is_one(): void {
		$bp = $this->bp();
		$this->assertCount( 1, SlotValidator::validate( $bp, array( '2026-11-17T07:00:00Z' ), 1, array( 1 ) )['slots'] );
		$e = $this->assert_route_error( 'mhmtemzilo_qty_mismatch', fn() => SlotValidator::validate( $bp, array( '2026-11-17T07:00:00Z' ), 2, array( 1 ) ) );
		$this->assertSame( 1, $e->getAdditionalData()['expected'] );
		$this->assert_route_error( 'mhmtemzilo_count_range', fn() => SlotValidator::validate( $bp, array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z' ), 1, array( 1 ) ) );
	}

	public function test_per_slot_count_range(): void {
		$bp = $this->bp(
			array(
				'_mhmappt_pricing'   => 'per_slot',
				'_mhmappt_min_slots' => '2',
				'_mhmappt_max_slots' => '3',
			)
		);
		$this->assert_route_error( 'mhmtemzilo_count_range', fn() => SlotValidator::validate( $bp, array( '2026-11-17T07:00:00Z' ), 1, array( 1 ) ) );
		$this->assertCount( 2, SlotValidator::validate( $bp, array( '2026-11-17T07:30:00Z', '2026-11-17T07:00:00Z' ), 2, array( 1 ) )['slots'] );
		$this->assert_route_error( 'mhmtemzilo_count_range', fn() => SlotValidator::validate( $bp, array_fill( 0, 11, '2026-11-17T07:00:00Z' ), 11, array( 1 ) ) );
	}

	public function test_duplicate_slots_rejected(): void {
		$bp = $this->bp(
			array(
				'_mhmappt_pricing'   => 'per_slot',
				'_mhmappt_max_slots' => '3',
			)
		);
		// Aynı an, farklı yazım.
		$this->assert_route_error( 'mhmtemzilo_duplicate', fn() => SlotValidator::validate( $bp, array( '2026-11-17T07:00:00Z', '2026-11-17T10:00:00+03:00' ), 2, array( 1 ) ) );
	}

	public function test_overlapping_slots_rejected(): void {
		Rules::save( array( 'bufferMin' => 15 ) );
		$bp = $this->bp(
			array(
				'_mhmappt_pricing'   => 'per_slot',
				'_mhmappt_max_slots' => '3',
			)
		);
		// Arka arkaya saatlerin arasına mola girmez (K-015).
		$this->assertCount( 2, SlotValidator::validate( $bp, array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z' ), 2, array( 1 ) )['slots'] );
		// Boşluk moladan kısaysa ayrı randevudur ve sığmaz (aksi hâlde kendi 1062'si → yanlış 409).
		Rules::save( array( 'bufferMin' => 45 ) );
		$this->assert_route_error( 'mhmtemzilo_overlap', fn() => SlotValidator::validate( $bp, array( '2026-11-17T07:00:00Z', '2026-11-17T08:00:00Z' ), 2, array( 1 ) ) );
		Rules::save( array( 'bufferMin' => 15 ) );
		$this->assertCount( 2, SlotValidator::validate( $bp, array( '2026-11-17T07:00:00Z', '2026-11-17T08:00:00Z' ), 2, array( 1 ) )['slots'] );
	}

	public function test_offgrid_and_outside_schedule_rejected(): void {
		$bp = $this->bp();
		$this->assert_route_error( 'mhmtemzilo_not_bookable', fn() => SlotValidator::validate( $bp, array( '2026-11-17T07:10:00Z' ), 1, array( 1 ) ) ); // 10:10.
		$this->assert_route_error( 'mhmtemzilo_not_bookable', fn() => SlotValidator::validate( $bp, array( '2026-11-17T06:00:00Z' ), 1, array( 1 ) ) ); // 09:00 kapalı.
		$this->assert_route_error( 'mhmtemzilo_not_bookable', fn() => SlotValidator::validate( $bp, array( '2026-11-16T07:00:00Z' ), 1, array( 1 ) ) ); // Ön süre içinde.
		$this->assert_route_error( 'mhmtemzilo_not_bookable', fn() => SlotValidator::validate( $bp, array( '2026-12-15T07:00:00Z' ), 1, array( 1 ) ) ); // Ufuk dışı.
	}

	/** Yerel gece yarısından hemen sonraki saat UTC'de önceki gündedir: açık saatler yerel günlere göre okunur. */
	public function test_slots_just_after_local_midnight_use_the_local_day(): void {
		WeeklySchedule::save(
			array_fill(
				0,
				7,
				array(
					array(
						'from' => '00:00',
						'to'   => '02:00',
					),
					array(
						'from' => '10:00',
						'to'   => '12:00',
					),
				)
			)
		);
		$bp    = $this->bp(
			array(
				'_mhmappt_pricing'   => 'per_slot',
				'_mhmappt_max_slots' => '3',
			)
		);
		$first = array( '2026-11-17T21:00:00Z', '2026-11-17T21:30:00Z' ); // Çarşamba gece yarısı ve yarım saat sonrası.
		$last  = array( '2026-11-17T07:00:00Z', '2026-11-17T21:00:00Z' ); // Salı sabahı ve çarşamba gece yarısı.
		$this->assertCount( 2, SlotValidator::validate( $bp, $first, 2, array( 1 ) )['slots'] );
		$this->assertCount( 2, SlotValidator::validate( $bp, $last, 2, array( 1 ) )['slots'] );

		$closed = ExceptionRepository::add(
			array(
				'date' => '2026-11-17',
				'type' => 'closed',
			)
		);
		$this->assertIsInt( $closed );
		$this->assertCount( 2, SlotValidator::validate( $bp, $first, 2, array( 1 ) )['slots'], 'UTC günü kapalı, yerel gün açık' );
		ExceptionRepository::delete( $closed );
		ExceptionRepository::add(
			array(
				'date' => '2026-11-18',
				'type' => 'closed',
			)
		);
		foreach ( array( $first, $last ) as $slots ) {
			$e = $this->assert_route_error( 'mhmtemzilo_not_bookable', fn() => SlotValidator::validate( $bp, $slots, 2, array( 1 ) ) );
			$this->assertSame( '2026-11-17T21:00:00Z', $e->getAdditionalData()['slot'], 'yerel gün kapalı' );
		}
	}

	/** Saat süzgeçleri yalnız alınabilir günler (bugün … bugün + ufuk, yerel) için sorulur: aralığı ziyaretçi belirleyemez. */
	public function test_hours_are_asked_only_for_bookable_dates(): void {
		WeeklySchedule::save(
			array_fill(
				0,
				7,
				array(
					array(
						'from' => '00:00',
						'to'   => '02:00',
					),
				)
			)
		);
		$bp    = $this->bp(
			array(
				'_mhmappt_pricing'   => 'per_slot',
				'_mhmappt_max_slots' => '3',
			)
		);
		$asked = array();
		$spy   = static function ( $rows, $context ) use ( &$asked ) {
			$asked[] = array( $context['from'], $context['to'] );
			return $rows;
		};
		add_filter( 'mhmtemzilo_date_exceptions', $spy, 10, 2 );
		$near  = '2026-11-18T21:00:00Z'; // Yerel 19 Kasım 00:00.
		$last  = '2026-11-29T21:00:00Z'; // Yerel 30 Kasım 00:00 = bugün + 14, son alınabilir gün.
		$after = '2026-11-30T21:00:00Z'; // UTC günü ufkun içinde, yerel günü (1 Aralık) dışında.
		try {
			$this->assertCount( 2, SlotValidator::validate( $bp, array( $near, $last ), 2, array( 1 ) )['slots'] );
			$this->assertSame( array( array( '2026-11-19', '2026-11-30' ) ), $asked );

			// [seçim, adı geçen dilim, sorulan aralık].
			foreach ( array(
				array( array( $last, $after ), $after, array( array( '2026-11-30', '2026-11-30' ) ) ),
				array( array( $near, '9999-12-30T21:00:00Z' ), '9999-12-30T21:00:00Z', array( array( '2026-11-19', '2026-11-19' ) ) ),
				array( array( '2026-11-19T10:00:00Z', '9999-12-30T21:00:00Z' ), '2026-11-19T10:00:00Z', array( array( '2026-11-19', '2026-11-19' ) ) ),
				array( array( $after, '9999-12-30T21:00:00Z' ), $after, array() ),
				array( array( '2020-01-01T21:00:00Z', $near ), '2020-01-01T21:00:00Z', array() ),
			) as [ $slots, $named, $range ] ) {
				$asked = array();
				$e     = $this->assert_route_error( 'mhmtemzilo_not_bookable', fn() => SlotValidator::validate( $bp, $slots, 2, array( 1 ) ) );
				$this->assertSame( $named, $e->getAdditionalData()['slot'] );
				$this->assertSame( $range, $asked, $named );
			}

			// Hataların sırası değişmez: tekrar, sayı ve örtüşme ufuktan önce gelir.
			$asked = array();
			$far   = '9999-12-30T21:00:00Z';
			$this->assert_route_error( 'mhmtemzilo_duplicate', fn() => SlotValidator::validate( $bp, array( $far, $far ), 2, array( 1 ) ) );
			$this->assert_route_error( 'mhmtemzilo_count_range', fn() => SlotValidator::validate( $bp, array( $near, $last, $after, $far ), 4, array( 1 ) ) );
			$this->assert_route_error( 'mhmtemzilo_qty_mismatch', fn() => SlotValidator::validate( $bp, array( $far ), 2, array( 1 ) ) );
			$this->assert_route_error( 'mhmtemzilo_overlap', fn() => SlotValidator::validate( $bp, array( $far, '9999-12-30T21:15:00Z' ), 2, array( 1 ) ) );
			$this->assertSame( array(), $asked );
		} finally {
			remove_filter( 'mhmtemzilo_date_exceptions', $spy );
		}
	}

	public function test_validator_ignores_occupancy(): void {
		$bp = $this->bp();
		ReservationRepository::claim(
			array(
				'product_id' => $bp->productId,
				'calendars'  => array( 1 ),
				'slots'      => array( new \DateTimeImmutable( '2026-11-17T07:00:00Z' ) ),
				'duration'   => 30,
				'status'     => 'confirmed',
			)
		);
		$this->assertCount( 1, SlotValidator::validate( $bp, array( '2026-11-17T07:00:00Z' ), 1, array( 1 ) )['slots'] );
	}

	/** Hangi adayın hangi dilimleri sunduğu, `slots` sırasıyla döner; boş listede hiçbir saat alınamaz. */
	public function test_offers_name_the_calendars(): void {
		$bp  = $this->bp(
			array(
				'_mhmappt_pricing'   => 'per_slot',
				'_mhmappt_max_slots' => '3',
			)
		);
		$two = array( '2026-11-17T07:30:00Z', '2026-11-17T07:00:00Z' );
		$out = SlotValidator::validate( $bp, $two, 2, array( 3, 1 ) );
		$this->assertSame(
			array(
				3 => array( 0, 1 ),
				1 => array( 0, 1 ),
			),
			$out['offers']
		);
		$this->assertSame( array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z' ), array_map( array( SlotValidator::class, 'iso' ), $out['slots'] ) );
		$this->assert_route_error( 'mhmtemzilo_not_bookable', fn() => SlotValidator::validate( $bp, $two, 2, array() ) );
	}

	/** Takvimi belli dilimler yalnız kendi takvimlerinde denetlenir; tekrar, örtüşme ve mola da takvim başınadır. */
	public function test_assigned_times_are_checked_per_calendar(): void {
		Rules::save( array( 'bufferMin' => 45 ) );
		$bp   = $this->bp(
			array(
				'_mhmappt_pricing'   => 'per_slot',
				'_mhmappt_max_slots' => '3',
			)
		);
		$same = array( '2026-11-17T07:00:00Z', '2026-11-17T07:00:00Z' );
		$near = array( '2026-11-17T08:00:00Z', '2026-11-17T07:00:00Z' );

		$this->assertCount( 2, SlotValidator::validate( $bp, $same, 2, array(), array( 1, 2 ) )['slots'] );
		$this->assert_route_error( 'mhmtemzilo_duplicate', fn() => SlotValidator::validate( $bp, $same, 2, array( 1, 2 ), array( 2, 2 ) ) );
		$this->assert_route_error( 'mhmtemzilo_overlap', fn() => SlotValidator::validate( $bp, $near, 2, array( 1, 2 ), array( 2, 2 ) ) );
		$this->assertSame(
			array(
				2 => array( 0 ),
				5 => array( 1 ),
			),
			SlotValidator::validate( $bp, $near, 2, array( 1 ), array( 5, 2 ) )['offers'],
			'takvim, dilimiyle birlikte sıralanır'
		);
	}
}
