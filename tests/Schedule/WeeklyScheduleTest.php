<?php
/**
 * Haftalık düzen testleri.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Schedule;

use MhmTemzilo\Schedule\WeeklySchedule;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class WeeklyScheduleTest extends TemziloTestCase {

	/**
	 * Aralık dizisi kurar.
	 *
	 * @param string $from Başlangıç.
	 * @param string $to   Bitiş.
	 * @return array{from:string,to:string}
	 */
	private function range( string $from, string $to ): array {
		return array(
			'from' => $from,
			'to'   => $to,
		);
	}

	public function test_weekly_rejects_overlap(): void {
		$res = WeeklySchedule::save(
			array(
				0 => array( $this->range( '10:00', '12:00' ), $this->range( '11:00', '13:00' ) ),
			)
		);
		$this->assertWPError( $res );
	}

	public function test_weekly_rejects_reversed_and_bad_format_and_bad_day(): void {
		$this->assertWPError( WeeklySchedule::save( array( 1 => array( $this->range( '12:00', '10:00' ) ) ) ) );
		$this->assertWPError( WeeklySchedule::save( array( 1 => array( $this->range( '9am', '10:00' ) ) ) ) );
		$this->assertWPError( WeeklySchedule::save( array( 7 => array( $this->range( '09:00', '10:00' ) ) ) ) );
		$this->assertWPError( WeeklySchedule::save( array( 1 => array( $this->range( '09:10', '10:00' ) ) ) ) );
	}

	public function test_weekly_roundtrip_sorted_and_all_days_present(): void {
		$this->assertTrue(
			WeeklySchedule::save(
				array(
					2 => array( $this->range( '14:00', '18:00' ), $this->range( '09:00', '12:00' ) ),
				)
			)
		);
		$s = WeeklySchedule::load();
		$this->assertSame( array( 0, 1, 2, 3, 4, 5, 6 ), array_keys( $s ) );
		$this->assertSame( '09:00', $s[2][0]['from'] );
		$this->assertSame( '14:00', $s[2][1]['from'] );
		$this->assertSame( array(), $s[0] );
	}

	public function test_validate_names_the_day(): void {
		$week    = array_fill( 0, 7, array() );
		$week[3] = array( $this->range( '10:00', '09:00' ) );
		$error   = WeeklySchedule::validate( $week );
		$this->assertWPError( $error );
		$this->assertSame( 3, $error->get_error_data()['day'] );
	}

	public function test_validate_returns_seven_sorted_days_and_stores_nothing(): void {
		$before = get_option( WeeklySchedule::OPTION );
		$week   = WeeklySchedule::validate( array( '2' => array( $this->range( '14:00', '18:00' ), $this->range( '9:00', '12:00' ) ) ) );
		$this->assertIsArray( $week );
		$this->assertSame( array( 0, 1, 2, 3, 4, 5, 6 ), array_keys( $week ) );
		$this->assertSame( array( $this->range( '09:00', '12:00' ), $this->range( '14:00', '18:00' ) ), $week[2] );
		$this->assertSame( $before, get_option( WeeklySchedule::OPTION ) );
	}

	public function test_saves_fire_schedule_changed(): void {
		$n = 0;
		add_action(
			'mhmtemzilo_schedule_changed',
			static function () use ( &$n ) {
				++$n;
			}
		);
		WeeklySchedule::save( array( 0 => array( $this->range( '09:00', '10:00' ) ) ) );
		$this->assertSame( 1, $n );
		WeeklySchedule::save( array( 0 => array( $this->range( '10:00', '09:00' ) ) ) );
		$this->assertSame( 1, $n );
	}
}
