<?php
/**
 * Task 10: müşteri taşımasında kilit altı korumalar (spec §3.2.4 adım 5): bayat durum ve kardeş başlangıç.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\SelfService;

use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SameOrderStartException;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test yardımcıları özel tabloları doğrudan okur.

class SelfServiceSameOrderStartTest extends TemziloTestCase {

	/** Grup ürünü (kapasite 3, 60 dk). */
	private const P = 31;

	public function set_up(): void {
		parent::set_up();
		$this->set_capacity( self::P, 3 );
		Clock::freeze( new \DateTimeImmutable( '2026-11-10T12:00:00Z' ) );
	}

	private static function utc( string $s ): \DateTimeImmutable {
		return new \DateTimeImmutable( $s, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Aynı siparişte iki onaylı randevu (10:00 ve 12:00).
	 *
	 * @return array{0:int,1:int}
	 */
	private function two_siblings(): array {
		$ids = ReservationRepository::claim(
			array(
				'product_id' => self::P,
				'order_id'   => 9101,
				'calendars'  => array( 1 ),
				'slots'      => array( self::utc( '2026-11-17 10:00:00' ), self::utc( '2026-11-17 12:00:00' ) ),
				'duration'   => 60,
				'buffer'     => 0,
				'status'     => 'confirmed',
			)
		);
		return array( $ids[0], $ids[1] );
	}

	private function units( int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reservation_id = %d', Schema::table( 'occupancy' ), $id ) );
	}

	private function start_of( int $id ): string {
		return (string) ReservationRepository::find( $id )?->startsAt->format( 'Y-m-d H:i:s' );
	}

	public function test_customer_move_onto_sibling_start_rejected(): void {
		[ $a, $b ] = $this->two_siblings();
		$units_b   = $this->units( $b );
		$this->assertSame( 4, $units_b );
		$seq = ReservationRepository::find( $b )?->sequence;
		try {
			ReservationRepository::reschedule( $b, self::utc( '2026-11-17 10:00:00' ), true, false, null, 'customer' );
			$this->fail( 'SameOrderStartException bekleniyordu' );
		} catch ( SameOrderStartException $e ) {
			$this->assertSame( 'mhmtemzilo_same_order_start', $e->getMessage() );
		}
		$this->assertSame( '2026-11-17 12:00:00', $this->start_of( $b ) );
		$this->assertSame( $units_b, $this->units( $b ), 'birimler yerinde' );
		$this->assertSame( $seq, ReservationRepository::find( $b )?->sequence );
		$this->assertSame( '2026-11-17 10:00:00', $this->start_of( $a ) );

		// Sibling olmayan başlangıca taşıma sürer.
		$this->assertTrue( ReservationRepository::reschedule( $b, self::utc( '2026-11-17 14:00:00' ), true, false, null, 'customer' ) );
	}

	public function test_cancelled_sibling_does_not_block(): void {
		[ $a, $b ] = $this->two_siblings();
		ReservationRepository::release( $a, 'cancelled', array( 'reason' => 'customer' ) );
		$this->assertTrue( ReservationRepository::reschedule( $b, self::utc( '2026-11-17 10:00:00' ), true, false, null, 'customer' ) );
	}

	public function test_admin_path_keeps_121_behaviour(): void {
		[ , $b ] = $this->two_siblings();
		$this->assertTrue( ReservationRepository::reschedule( $b, self::utc( '2026-11-17 10:00:00' ), true, false ) );
		$this->assertSame( '2026-11-17 10:00:00', $this->start_of( $b ) );
		$this->assertSame( 4, $this->units( $b ) );
	}

	public function test_customer_on_completed_returns_false(): void {
		[ , $b ] = $this->two_siblings();
		ReservationRepository::setStatus( $b, 'completed' );
		$this->assertFalse( ReservationRepository::reschedule( $b, self::utc( '2026-11-17 14:00:00' ), true, false, null, 'customer' ) );
		$this->assertSame( '2026-11-17 12:00:00', $this->start_of( $b ) );
		// Yönetici yolu aynı durumda eskisi gibi LogicException atar.
		$this->expectException( \LogicException::class );
		ReservationRepository::reschedule( $b, self::utc( '2026-11-17 14:00:00' ), true, false );
	}

	public function test_customer_on_held_returns_false(): void {
		$id = ReservationRepository::claim(
			array(
				'product_id'      => self::P,
				'order_id'        => 9102,
				'calendars'       => array( 1 ),
				'slots'           => array( self::utc( '2026-11-17 10:00:00' ) ),
				'duration'        => 60,
				'buffer'          => 0,
				'status'          => 'held',
				'hold_expires_at' => self::utc( '2026-11-10 12:45:00' ),
			)
		)[0];
		$this->assertFalse( ReservationRepository::reschedule( $id, self::utc( '2026-11-17 14:00:00' ), true, false, null, 'customer' ) );
	}

	public function test_customer_units_zero_unit_row_mirrors_reschedule_without_conflict_buffer(): void {
		global $wpdb;
		Rules::save(
			array(
				'leadHours'   => 24,
				'horizonDays' => 30,
				'bufferMin'   => 15,
			)
		);
		[ , $b ] = $this->two_siblings();
		// Birimi olmayan ama `conflict` OLMAYAN satır (kasıtlı bozuk durum): reschedule() ara eklemez.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE reservation_id = %d', Schema::table( 'occupancy' ), $b ) );
		$r = ReservationRepository::find( $b );
		$this->assertNotNull( $r );
		$this->assertTrue( ReservationRepository::reschedule( $b, self::utc( '2026-11-17 14:00:00' ), true, false, null, 'customer' ) );
		$this->assertSame( 60 / Rules::STEP, $this->units( $b ) );
	}
}
