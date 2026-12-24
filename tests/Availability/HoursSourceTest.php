<?php
/**
 * Açık saatlerin tek kaynağı: `HoursSource` bir kez okur, `OpenHours` ürünün açık aralıklarını ve ızgarasını verir.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Availability;

use MhmTemzilo\Availability\HoursSource;
use MhmTemzilo\Schedule\ExceptionRepository;
use MhmTemzilo\Schedule\WeeklySchedule;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class HoursSourceTest extends TemziloTestCase {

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
		update_option( 'timezone_string', 'Europe/Berlin' );
		update_option( 'gmt_offset', 0 );
	}

	public function tear_down(): void {
		update_option( 'timezone_string', $this->tz_backup['timezone_string'] );
		update_option( 'gmt_offset', $this->tz_backup['gmt_offset'] );
		parent::tear_down();
	}

	/**
	 * Her gün aynı tek aralık.
	 *
	 * @param string $from Başlangıç.
	 * @param string $to   Bitiş.
	 */
	private function every_day( string $from, string $to ): void {
		WeeklySchedule::save(
			array_fill(
				0,
				7,
				array(
					array(
						'from' => $from,
						'to'   => $to,
					),
				)
			)
		);
	}

	private function exception( string $date, string $type, string $from = '', string $to = '' ): void {
		$this->assertIsInt(
			ExceptionRepository::add(
				array(
					'date'      => $date,
					'type'      => $type,
					'from_time' => $from,
					'to_time'   => $to,
				)
			)
		);
	}

	private function day( string $date ): \DateTimeImmutable {
		return new \DateTimeImmutable( $date, wp_timezone() );
	}

	/**
	 * Izgara, UTC 'H:i' olarak.
	 *
	 * @param string $date     Yerel gün.
	 * @param int    $duration Süre (dk).
	 * @return string[]
	 */
	private function utc_starts( string $date, int $duration = 30 ): array {
		return array_map(
			static fn( \DateTimeImmutable $s ): string => $s->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'H:i' ),
			( new HoursSource( $date, $date ) )->for( 11, 1 )->starts( $duration, $this->day( $date ) )
		);
	}

	public function test_one_source_reads_once(): void {
		$this->every_day( '09:00', '17:00' );
		update_meta_cache( 'post', array( 11, 12, 13 ) );
		$source = new HoursSource( '2031-07-14', '2031-07-20' );
		$before = $GLOBALS['wpdb']->num_queries;
		foreach ( array( 11, 12, 13 ) as $pid ) {
			$this->assertNotEmpty( $source->for( $pid, 1 )->starts( 45, new \DateTimeImmutable( '2031-07-15', wp_timezone() ) ) );
		}
		$source->narrow( '2031-07-15', '2031-07-15' )->for( 11, 1 );
		$this->assertSame( $before, $GLOBALS['wpdb']->num_queries );
	}

	public function test_ranges_merge_extra_hours_then_cut_closed_ones(): void {
		$this->every_day( '09:00', '12:00' );
		$this->exception( '2031-07-15', 'open', '11:00', '15:00' );
		$this->exception( '2031-07-15', 'closed', '10:00', '10:30' );
		$this->exception( '2031-07-16', 'closed' );
		$hours = ( new HoursSource( '2031-07-14', '2031-07-16' ) )->for( 11, 1 );
		$this->assertSame( array( array( 540, 720 ) ), $hours->ranges( $this->day( '2031-07-14' ) ) );
		$this->assertSame( array( array( 540, 600 ), array( 630, 900 ) ), $hours->ranges( $this->day( '2031-07-15' ) ) );
		$this->assertSame( array(), $hours->ranges( $this->day( '2031-07-16' ) ) );
	}

	public function test_contains_needs_the_quarter_and_grid_needs_the_step(): void {
		$this->every_day( '09:00', '11:00' );
		$hours = ( new HoursSource( '2031-07-15', '2031-07-15' ) )->for( 11, 1 );
		$at    = static fn( string $utc ): \DateTimeImmutable => new \DateTimeImmutable( '2031-07-15T' . $utc . ':00Z' ); // Berlin = UTC+2.
		$this->assertTrue( $hours->contains( $at( '07:15' ), 45 ) );
		$this->assertFalse( $hours->contains( $at( '07:10' ), 45 ), '15 dakikaya hizalı değil' );
		$this->assertFalse( $hours->contains( $at( '08:30' ), 45 ), 'aralığın sonunu aşar' );
		$this->assertFalse( $hours->contains( $at( '07:00' ), 0 ) );
		$this->assertTrue( $hours->onGrid( $at( '07:45' ), 45 ) );
		$this->assertFalse( $hours->onGrid( $at( '07:15' ), 45 ) );
		$this->assertFalse( $hours->onGrid( $at( '07:00' ), 0 ) );
	}

	/** Aralığın dışındaki günün kapalı günü okunmamıştır: yanlış "açık" yerine hata. */
	public function test_day_outside_the_range_is_refused(): void {
		$this->every_day( '09:00', '11:00' );
		$this->exception( '2031-07-16', 'closed' );
		$source = new HoursSource( '2031-07-14', '2031-07-20' );
		$this->assertSame( array(), $source->narrow( '2031-07-15', '2031-07-16' )->for( 11, 1 )->ranges( $this->day( '2031-07-16' ) ), 'daraltılan kaynak aynı satırları görür' );
		foreach ( array(
			static fn() => $source->narrow( '2031-07-14', '2031-07-21' ),
			fn() => $source->for( 11, 1 )->ranges( $this->day( '2031-07-21' ) ),
			fn() => $source->narrow( '2031-07-15', '2031-07-15' )->for( 11, 1 )->ranges( $this->day( '2031-07-16' ) ),
		) as $i => $call ) {
			try {
				$call();
				$this->fail( 'istisna bekleniyordu: ' . $i );
			} catch ( \LogicException $e ) {
				$this->assertStringContainsString( '2031-07-', $e->getMessage() );
			}
		}
	}

	public function test_clock_change_days(): void {
		$this->every_day( '00:00', '06:00' );
		// O gün olmayan 02:00 ve 02:30 sunulmaz; 03:00 ve 03:30 (01:00Z, 01:30Z) bir kez gelir.
		$march = array( '23:00', '23:30', '00:00', '00:30', '01:00', '01:30', '02:00', '02:30', '03:00', '03:30' );
		$this->assertSame( $march, $this->utc_starts( '2031-03-30' ) );
		// İki kez yaşanan 02:00–03:00 saatinin ilki (yaz saati, 00:00Z ve 00:30Z) sunulmaz.
		$october = array( '22:00', '22:30', '23:00', '23:30', '01:00', '01:30', '02:00', '02:30', '03:00', '03:30', '04:00', '04:30' );
		$this->assertSame( $october, $this->utc_starts( '2031-10-26' ) );

		foreach ( array( '2031-03-30', '2031-10-26' ) as $date ) {
			$hours  = ( new HoursSource( $date, $date ) )->for( 11, 1 );
			$starts = $hours->starts( 30, $this->day( $date ) );
			$stamps = array_map( static fn( \DateTimeImmutable $s ): int => $s->getTimestamp(), $starts );
			$this->assertSame( array_values( array_unique( $stamps ) ), $stamps, 'her saat bir kez: ' . $date );
			foreach ( $starts as $start ) {
				$this->assertTrue( $hours->contains( $start, 30 ), $start->format( 'c' ) );
				$this->assertTrue( $hours->onGrid( $start, 30 ), $start->format( 'c' ) );
				if ( '2031-03-30' === $date ) {
					$this->assertNotSame( '02', $start->setTimezone( wp_timezone() )->format( 'H' ), 'atlanan saat' );
				}
			}
		}
	}

	/** 45 dakikada atlanan 02:15, 03:15'e kayıp ızgaraya girmez. */
	public function test_length_that_does_not_divide_the_hour_skips_the_missing_time(): void {
		$this->every_day( '00:00', '06:00' );
		$march = array( '23:00', '23:45', '00:30', '01:00', '01:45', '02:30', '03:15' );
		$this->assertSame( $march, $this->utc_starts( '2031-03-30', 45 ), 'yerel 00:00 00:45 01:30 03:00 03:45 04:30 05:15' );
		$starts = ( new HoursSource( '2031-03-30', '2031-03-30' ) )->for( 11, 1 )->starts( 45, $this->day( '2031-03-30' ) );
		$close  = array();
		foreach ( $starts as $i => $start ) {
			$minutes = $i ? intdiv( $start->getTimestamp() - $starts[ $i - 1 ]->getTimestamp(), 60 ) : 45;
			if ( $minutes < 45 ) {
				$close[ $start->format( 'H:i' ) ] = $minutes;
			}
		}
		// Bilerek korunan tek istisna: 01:30 atlanan saatten önce başlar, 03:15'te biter; 03:00 ondan 30 dakika sonradır.
		$this->assertSame( array( '01:00' => 30 ), $close );
	}
}
