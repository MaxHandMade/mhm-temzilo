<?php
/**
 * Task 9: müşteri ızgarasının süresi `reschedule()`'ın yazdığı birimlerle aynı (spec §3.2.4 adım 2).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\SelfService;

use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Schedule\WeeklySchedule;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class SelfServiceDurationTest extends TemziloTestCase {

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
		update_option( 'time_format', 'H:i' ); // Etiketler site saat biçimini izler (1.3.1); bu sınıf 24 sa ile yazıldı.
		update_option( 'gmt_offset', 0 );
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
				'bufferMin'   => 15,
			)
		);
	}

	public function tear_down(): void {
		update_option( 'timezone_string', $this->tz_backup['timezone_string'] );
		update_option( 'gmt_offset', $this->tz_backup['gmt_offset'] );
		parent::tear_down();
	}

	public function test_buffer_changed_after_booking_units_match(): void {
		$wc = new \WC_Product_Simple();
		$wc->set_name( 'Ders' );
		$wc->set_regular_price( '100' );
		$wc->set_status( 'publish' );
		$wc->update_meta_data( '_mhmappt_enabled', 'yes' );
		$wc->update_meta_data( '_mhmappt_duration', '30' );
		$wc->update_meta_data( '_mhmappt_horizon_days', '30' );
		$pid = $wc->save();
		$p   = BookableProduct::from( wc_get_product( $pid ) );
		$this->assertNotNull( $p );

		$claim = static fn( string $start, int $buffer ): int => ReservationRepository::claim(
			array(
				'product_id' => $pid,
				'slots'      => array( new \DateTimeImmutable( $start ) ),
				'duration'   => 30,
				'buffer'     => $buffer,
				'status'     => 'confirmed',
			)
		)[0];
		// Önce ara 15 dk ile alındı (3 birim, 45 dk); sonra genel ara 0 yapıldı.
		$id = $claim( '2026-11-18T08:00:00Z', 15 ); // 11:00 yerel.
		$claim( '2026-11-18T07:30:00Z', 0 ); // Yabancı kişi, 10:30 ve 10:45 birimleri.
		Rules::save(
			array(
				'leadHours'   => 24,
				'horizonDays' => 30,
				'bufferMin'   => 0,
			)
		);

		$r = ReservationRepository::find( $id );
		$this->assertNotNull( $r );
		$this->assertSame( 45, SlotCalculator::customerUnits( $r ) );

		$labels = array_column( SlotCalculator::customerSlots( $p, $r, '2026-11-18', array() ), 'label' );
		$this->assertNotContains( '10:00', $labels, '45 dk (10:00–10:45) yabancı 10:30 birimine değer; 30 dk varsayımı yanlışlıkla gösterirdi' );
		$this->assertSame( array( '11:30' ), $labels );

		// Gösterilen boş saate taşıma 409 almaz ve reschedule() aynı sayıda birim yazar.
		$this->assertTrue( ReservationRepository::reschedule( $id, new \DateTimeImmutable( '2026-11-18T08:30:00Z' ), true, false ) );
		global $wpdb;
		$held = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reservation_id = %d', Schema::table( 'occupancy' ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test.
		$this->assertSame( 3, $held );
	}
}
