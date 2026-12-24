<?php
/**
 * Task 9: müşteri saat değiştirme ızgarası (`SlotCalculator::customerSlots`, spec §3.2.4 adım 2).
 *
 * Takvim: hafta içi 10:00–12:00 İstanbul, süre 30 dk, ara 0; Çarşamba 2026-11-18 10:00 yerel = 07:00Z.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Availability;

use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SlotTakenException;
use MhmTemzilo\Schedule\OwnHours;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Schedule\WeeklySchedule;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- değer nesneleri camelCase.

class CustomerSlotsTest extends TemziloTestCase {

	private const DAY = '2026-11-18';

	/**
	 * Test öncesi saat dilimi seçenekleri.
	 *
	 * @var array<string,mixed>
	 */
	private array $tz_backup = array();

	public function set_up(): void {
		parent::set_up();
		$this->tz_backup = array(
			'timezone_string' => get_option( 'timezone_string' ),
			'gmt_offset'      => get_option( 'gmt_offset' ),
		);
		update_option( 'timezone_string', 'Europe/Istanbul' );
		update_option( 'gmt_offset', 0 );
		update_option( 'time_format', 'H:i' ); // Etiketler site saat biçimini izler (1.3.1); bu sınıf 24 sa ile yazıldı.
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T06:00:00Z' ) );
		$day  = array(
			array(
				'from' => '10:00',
				'to'   => '12:00',
			),
		);
		$week = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$week[ $i ] = $day;
		}
		WeeklySchedule::save( $week );
		Rules::save(
			array(
				'leadHours'   => 24,
				'horizonDays' => 30,
				'bufferMin'   => 0,
			)
		);
	}

	public function tear_down(): void {
		update_option( 'timezone_string', $this->tz_backup['timezone_string'] );
		update_option( 'gmt_offset', $this->tz_backup['gmt_offset'] );
		parent::tear_down();
	}

	private function product( int $duration = 30, int $capacity = 1 ): BookableProduct {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Ders' );
		$p->set_regular_price( '100' );
		$p->set_status( 'publish' );
		$p->update_meta_data( '_mhmappt_enabled', 'yes' );
		$p->update_meta_data( '_mhmappt_duration', (string) $duration );
		$p->update_meta_data( '_mhmappt_horizon_days', '30' );
		$id = $p->save();
		$this->set_capacity( $id, $capacity );
		$bp = BookableProduct::from( wc_get_product( $id ) );
		$this->assertNotNull( $bp );
		return $bp;
	}

	private function book( BookableProduct $p, string $start, int $duration = 30, int $buffer = 0 ): Reservation {
		$ids = ReservationRepository::claim(
			array(
				'product_id' => $p->productId,
				'calendars'  => array( 1 ),
				'slots'      => array( new \DateTimeImmutable( $start ) ),
				'duration'   => $duration,
				'buffer'     => $buffer,
				'status'     => 'confirmed',
			)
		);
		$r   = ReservationRepository::find( $ids[0] );
		$this->assertNotNull( $r );
		return $r;
	}

	/**
	 * Dilim etiketleri.
	 *
	 * @param list<array<string,mixed>> $slots Dilimler.
	 * @return list<string>
	 */
	private function labels( array $slots ): array {
		return array_column( $slots, 'label' );
	}

	public function test_excludes_own_units(): void {
		$p = $this->product();
		$r = $this->book( $p, '2026-11-18T07:30:00Z', 60 ); // 10:30–11:30, 4 birim.
		$this->book( $p, '2026-11-18T08:30:00Z' ); // Yabancı 11:30.

		$slots = SlotCalculator::customerSlots( $p, $r, self::DAY, array() );
		// 10:00 süre+ara 60 dk: 10:00–11:00 kendi birimlerine değer (sayılmaz); 11:00 ve 11:30 yabancıya değer; 10:30 kendi başlangıcı.
		$this->assertSame( array( '10:00' ), $this->labels( $slots ) );
	}

	public function test_lead_and_horizon_applied(): void {
		$p = $this->product();
		$r = $this->book( $p, '2026-11-18T07:00:00Z' );
		$this->assertSame( array(), SlotCalculator::customerSlots( $p, $r, '2026-11-16', array() ), 'ön süre (24 sa) içindeki gün' );
		$this->assertSame( array(), SlotCalculator::customerSlots( $p, $r, '2027-03-01', array() ), 'ufuk (30 gün) dışı' );
		$this->assertNotSame( array(), SlotCalculator::customerSlots( $p, $r, '2026-11-17', array() ) );
	}

	public function test_seats_left_only_above_capacity_one(): void {
		$p1 = $this->product( 30, 1 );
		$r1 = $this->book( $p1, '2026-11-19T07:00:00Z' ); // Tek kaynak: ikinci ürün için ayrı gün.
		foreach ( SlotCalculator::customerSlots( $p1, $r1, '2026-11-19', array() ) as $s ) {
			$this->assertArrayNotHasKey( 'seatsLeft', $s );
		}

		$p3 = $this->product( 30, 3 );
		$r3 = $this->book( $p3, '2026-11-18T08:00:00Z' );
		$this->book( $p3, '2026-11-18T07:30:00Z' );
		$this->book( $p3, '2026-11-18T07:30:00Z' );
		$by = array();
		foreach ( SlotCalculator::customerSlots( $p3, $r3, self::DAY, array() ) as $s ) {
			$this->assertArrayHasKey( 'seatsLeft', $s );
			$by[ $s['label'] ] = $s['seatsLeft'];
		}
		$this->assertSame(
			array(
				'10:00' => 3,
				'10:30' => 1,
				'11:30' => 3,
			),
			$by
		);
	}

	public function test_excludes_sibling_starts(): void {
		$p     = $this->product();
		$r     = $this->book( $p, '2026-11-18T07:00:00Z' );
		$slots = SlotCalculator::customerSlots( $p, $r, self::DAY, array( new \DateTimeImmutable( '2026-11-18T08:00:00Z' ) ) );
		$this->assertSame( array( '10:30', '11:30' ), $this->labels( $slots ) );
	}

	public function test_excludes_own_current_start(): void {
		$p     = $this->product();
		$r     = $this->book( $p, '2026-11-18T07:30:00Z' );
		$slots = SlotCalculator::customerSlots( $p, $r, self::DAY, array() );
		$this->assertSame( array( '10:00', '11:00', '11:30' ), $this->labels( $slots ) );
	}

	public function test_capacity_snapshot_limits(): void {
		$p = $this->product( 30, 1 );
		$r = $this->book( $p, '2026-11-18T07:00:00Z' ); // Anlık görüntü capacity = 1.
		$this->set_capacity( $p->productId, 3 );
		$this->book( $p, '2026-11-18T07:30:00Z' ); // 10:30 grubu 1/3 dolu (capacity = 3).

		$slots = SlotCalculator::customerSlots( $p, $r, self::DAY, array() );
		$this->assertSame( array( '11:00', '11:30' ), $this->labels( $slots ), 'capacity=1 satır dolu gruba sunulmaz' );
		foreach ( $slots as $s ) {
			$this->assertArrayNotHasKey( 'seatsLeft', $s, 'etkin kapasite 1' );
		}
	}

	public function test_customer_slots_on_dst_day_round_trip(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		Clock::freeze( new \DateTimeImmutable( '2027-03-20T06:00:00Z' ) );
		$day  = array(
			array(
				'from' => '08:00',
				'to'   => '11:00',
			),
		);
		$week = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$week[ $i ] = $day;
		}
		WeeklySchedule::save( $week );

		$p = $this->product( 60 );
		$r = $this->book( $p, '2027-03-30T08:00:00Z', 60 );

		$slots = SlotCalculator::customerSlots( $p, $r, '2027-03-28', array() );
		$this->assertSame( array( '08:00', '09:00', '10:00' ), $this->labels( $slots ) );
		$tz = new \DateTimeZone( 'Europe/Berlin' );
		foreach ( $slots as $s ) {
			$start = new \DateTimeImmutable( $s['start'] );
			$this->assertSame( $s['label'], $start->setTimezone( $tz )->format( 'H:i' ) );
			$this->assertTrue( SlotCalculator::isBookable( $p, $r->resourceId, $start ), $s['start'] );
		}
		$this->assertSame( '2027-03-28T06:00:00Z', $slots[0]['start'], 'DST sonrası CEST = UTC+2' );
	}

	public function test_labels_follow_site_time_format(): void {
		update_option( 'time_format', 'g:i a' );
		$p = $this->product();
		$r = $this->book( $p, '2026-11-19T07:00:00Z' );
		$this->assertSame( '10:00 am', SlotCalculator::customerSlots( $p, $r, self::DAY, array() )[0]['label'] );
	}

	/**
	 * Müşteriye sunulan her saat kabul edilir, sunulmayan ızgara saatlerinin hiçbiri kabul edilmez (1.5.0 F).
	 *
	 * @dataProvider runs
	 * @param int      $index    Taşınan saatin sırası.
	 * @param int      $buffer   Mola (dk).
	 * @param string[] $times    Siparişin saatleri (yerel).
	 * @param string   $joins    Sunulması gereken, kardeşine bitişik saat.
	 * @param int|null $finished Tamamlanmış saatin sırası.
	 * @param bool     $own      Saatler ürünün kendi saatleri mi (genel saatler hep kapalı).
	 */
	public function test_customer_picker_matches_what_the_move_accepts( int $index, int $buffer, array $times, string $joins, ?int $finished = null, bool $own = false ): void {
		Rules::save( array( 'bufferMin' => $buffer ) );
		$week = array_fill( 0, 7, array( array( 'from' => '08:00', 'to' => '16:00' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- kısa düzen.
		WeeklySchedule::save( $own ? array() : $week );
		$p = $this->product();
		if ( $own ) {
			update_post_meta( $p->productId, OwnHours::META, wp_json_encode( $week ) );
		}
		$at    = static fn( string $time ): \DateTimeImmutable => new \DateTimeImmutable( self::DAY . ' ' . $time, new \DateTimeZone( 'Europe/Istanbul' ) );
		$claim = static fn( int $order, array $times ): array => ReservationRepository::claim(
			array(
				'product_id' => $p->productId,
				'order_id'   => $order,
				'calendars'  => array( 1 ),
				'slots'      => array_map( $at, $times ),
				'duration'   => 30,
				'buffer'     => $buffer,
				'status'     => 'confirmed',
			)
		);
		$start = static function () use ( $claim, $times, $finished ): array {
			$ids = $claim( 9201, $times );
			if ( null !== $finished ) {
				ReservationRepository::setStatus( $ids[ $finished ], 'completed' );
			}
			return $ids;
		};
		$ids   = $start();
		$claim( 9300, array( '14:00' ) );
		$r = ReservationRepository::find( $ids[ $index ] );
		$this->assertNotNull( $r );
		$offered = $this->labels( SlotCalculator::customerSlots( $p, $r, self::DAY, array_map( $at, $times ) ) );
		$this->assertContains( $joins, $offered );

		$accepted = array();
		for ( $m = 8 * 60; $m <= 15 * 60 + 30; $m += 30 ) {
			$time = sprintf( '%02d:%02d', intdiv( $m, 60 ), $m % 60 );
			if ( in_array( $time, $times, true ) ) {
				continue; // Kendi ve kardeş başlangıçları müşteriye hiç sunulmaz.
			}
			try {
				ReservationRepository::reschedule( $ids[ $index ], $at( $time ), true, false, null, 'customer' );
				$accepted[] = $time;
				foreach ( $ids as $id ) {
					ReservationRepository::release( $id, 'superseded' );
				}
				$ids = $start();
			} catch ( SlotTakenException $e ) {
				continue;
			}
		}
		$this->assertSame( $accepted, $offered );
	}

	/**
	 * Sipariş düzenleri.
	 *
	 * @return array<string,array{0:int,1:int,2:string[],3:string,4?:int|null,5?:bool}>
	 */
	public static function runs(): array {
		return array(
			'ilk'        => array( 0, 15, array( '10:00', '10:30', '11:00' ), '11:30' ),
			'orta'       => array( 1, 15, array( '10:00', '10:30', '11:00' ), '11:30' ),
			'son'        => array( 2, 15, array( '10:00', '10:30', '11:00' ), '09:30' ),
			'araya'      => array( 2, 15, array( '10:00', '11:00', '12:30' ), '10:30' ),
			'arkasına'   => array( 1, 60, array( '10:00', '12:30' ), '10:30' ),
			'önüne'      => array( 0, 60, array( '09:00', '12:30' ), '12:00' ),
			'biten saat' => array( 1, 15, array( '10:00', '12:30' ), '10:30', 0 ),
			'kendi saat' => array( 1, 15, array( '10:00', '12:30' ), '10:30', null, true ),
		);
	}
}
