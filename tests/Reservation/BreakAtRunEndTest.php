<?php
/**
 * Mola yalnız arka arkaya alınan saatlerin sonunda (K-015): alma, iptal, taşıma, yeniden alma ve seçiciler.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Tests\Reservation;

use MhmTemzilo\Availability\Calendars;
use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SlotTakenException;
use MhmTemzilo\Schedule\OwnHours;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Schedule\WeeklySchedule;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test yardımcıları özel tabloları doğrudan okur.

class BreakAtRunEndTest extends TemziloTestCase {

	private const P     = 41;
	private const ORDER = 9201;

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'UTC' );
		update_option( 'time_format', 'H:i' );
		Clock::freeze( new \DateTimeImmutable( '2026-11-10T12:00:00Z' ) );
		$this->rule( 15 );
	}

	private function rule( int $buffer ): void {
		Rules::save(
			array(
				'leadHours'   => 0,
				'horizonDays' => 30,
				'bufferMin'   => $buffer,
			)
		);
	}

	private static function hour( string $time ): \DateTimeImmutable {
		return new \DateTimeImmutable( '2026-11-17 ' . $time . ':00', new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Alır; kimlikleri döner.
	 *
	 * @param array    $times  Saatler ("10:00").
	 * @param int|null $order  Sipariş.
	 * @param string   $status Durum.
	 * @return list<int>
	 */
	private function book( array $times, ?int $order = self::ORDER, string $status = 'confirmed' ): array {
		return ReservationRepository::claim(
			array(
				'product_id'      => self::P,
				'order_id'        => $order,
				'calendars'       => array( 1 ),
				'slots'           => array_map( array( self::class, 'hour' ), $times ),
				'duration'        => 30,
				'buffer'          => Rules::load()->bufferMin,
				'status'          => $status,
				'hold_expires_at' => 'held' === $status ? self::hour( '09:00' ) : null,
			)
		);
	}

	/**
	 * Rezervasyonun birimleri ("10:00 10:15").
	 *
	 * @param int $id Rezervasyon.
	 */
	private function units( int $id ): string {
		global $wpdb;
		return implode( ' ', array_map( static fn( $u ): string => substr( $u, 11, 5 ), $wpdb->get_col( $wpdb->prepare( 'SELECT unit_start FROM %i WHERE reservation_id = %d ORDER BY unit_start', Schema::table( 'occupancy' ), $id ) ) ) );
	}

	private function assertTaken( callable $work ): void {
		try {
			$work();
			$this->fail( 'SlotTakenException bekleniyordu' );
		} catch ( SlotTakenException $e ) {
			$this->assertSame( 'mhmtemzilo_slot_taken', $e->getMessage() );
		}
	}

	public function test_only_the_last_of_three_has_the_break(): void {
		[ $a, $b, $c ] = $this->book( array( '10:00', '10:30', '11:00' ) );
		$this->assertSame( '10:00 10:15', $this->units( $a ) );
		$this->assertSame( '10:30 10:45', $this->units( $b ) );
		$this->assertSame( '11:00 11:15 11:30', $this->units( $c ) );
		$this->assertTaken( fn() => $this->book( array( '11:30' ), 9300 ) );
		$this->assertCount( 1, $this->book( array( '11:45' ), 9301 ) );
	}

	public function test_separate_appointments_keep_their_own_break(): void {
		[ $a, $b ] = $this->book( array( '10:00', '11:00' ) );
		$this->assertSame( '10:00 10:15 10:30', $this->units( $a ) );
		$this->assertSame( '11:00 11:15 11:30', $this->units( $b ) );
	}

	public function test_different_orders_never_share_a_break(): void {
		$this->book( array( '10:00' ), 9300 );
		$this->assertTaken( fn() => $this->book( array( '10:30' ), 9301 ) );
	}

	public function test_no_break_rule_changes_nothing(): void {
		$this->rule( 0 );
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		ReservationRepository::release( $b, 'cancelled' );
		$this->assertSame( '10:00 10:15', $this->units( $a ) );
		$this->assertSame( '', $this->units( $b ) );
	}

	/**
	 * İptal iki yoldan gelir: müşteri/yönetici `release`, ekran durumu `setStatus`.
	 *
	 * @dataProvider cancel_paths
	 * @param string $method Yöntem.
	 */
	public function test_cancelling_the_last_moves_the_break( string $method ): void {
		[ $a, $b, $c ] = $this->book( array( '10:00', '10:30', '11:00' ) );
		ReservationRepository::$method( $c, 'cancelled' );
		$this->assertSame( '10:00 10:15', $this->units( $a ) );
		$this->assertSame( '10:30 10:45 11:00', $this->units( $b ) );
		$this->assertSame( '', $this->units( $c ) );
		$this->assertTaken( fn() => $this->book( array( '11:00' ), 9300 ) );
		$this->assertCount( 1, $this->book( array( '11:15' ), 9301 ) );
	}

	/**
	 * İptal yöntemleri.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function cancel_paths(): array {
		return array(
			'release'   => array( 'release' ),
			'setStatus' => array( 'setStatus' ),
		);
	}

	public function test_cancelling_first_or_middle(): void {
		[ $a, $b, $c ] = $this->book( array( '10:00', '10:30', '11:00' ) );
		ReservationRepository::release( $b, 'cancelled' );
		$this->assertSame( '10:00 10:15 10:30', $this->units( $a ) );
		$this->assertSame( '11:00 11:15 11:30', $this->units( $c ) );
		ReservationRepository::release( $a, 'cancelled' );
		$this->assertSame( '', $this->units( $a ) );
		$this->assertSame( '11:00 11:15 11:30', $this->units( $c ) );
	}

	public function test_break_longer_than_the_slot_grows_as_later_slots_go(): void {
		$this->rule( 60 );
		[ $a, $b, $c ] = $this->book( array( '10:00', '10:30', '11:00' ) );
		ReservationRepository::release( $b, 'cancelled' );
		$this->assertSame( '10:00 10:15 10:30 10:45', $this->units( $a ), 'sıradaki saate kadar' );
		ReservationRepository::release( $c, 'cancelled' );
		$this->assertSame( '10:00 10:15 10:30 10:45 11:00 11:15', $this->units( $a ), 'tam mola' );
	}

	public function test_whole_order_cancellation_leaves_nothing(): void {
		$ids = $this->book( array( '10:00', '10:30', '11:00' ) );
		ReservationRepository::releaseForOrder( self::ORDER, 'cancelled' );
		$this->assertSame( array( '', '', '' ), array_map( array( $this, 'units' ), $ids ) );
	}

	public function test_moving_the_last_leaves_the_break_behind(): void {
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		$this->assertTrue( ReservationRepository::reschedule( $b, self::hour( '14:00' ), true, false ) );
		$this->assertSame( '10:00 10:15 10:30', $this->units( $a ) );
		$this->assertSame( '14:00 14:15 14:30', $this->units( $b ) );
	}

	public function test_moving_the_first_or_middle_takes_a_break_along(): void {
		[ $a, $b, $c ] = $this->book( array( '10:00', '10:30', '11:00' ) );
		$this->assertTrue( ReservationRepository::reschedule( $b, self::hour( '14:00' ), true, false ) );
		$this->assertSame( '10:00 10:15 10:30', $this->units( $a ) );
		$this->assertSame( '14:00 14:15 14:30', $this->units( $b ), 'yeni yerinde molası olmalı' );
		$this->assertSame( '11:00 11:15 11:30', $this->units( $c ) );
	}

	public function test_refused_move_changes_nothing(): void {
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		$this->book( array( '14:00' ), 9300 );
		$this->assertTaken( fn() => ReservationRepository::reschedule( $b, self::hour( '14:00' ), true, false ) );
		$this->assertSame( '10:00 10:15', $this->units( $a ) );
		$this->assertSame( '10:30 10:45 11:00', $this->units( $b ) );
	}

	public function test_moving_to_the_same_time_keeps_the_run(): void {
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		$this->assertTrue( ReservationRepository::reschedule( $a, self::hour( '10:00' ), false, false ) );
		$this->assertTrue( ReservationRepository::reschedule( $b, self::hour( '10:30' ), false, false ) );
		$this->assertSame( '10:00 10:15', $this->units( $a ) );
		$this->assertSame( '10:30 10:45 11:00', $this->units( $b ) );
	}

	public function test_group_seat_of_another_customer_is_not_turned_into_a_break(): void {
		$this->set_capacity( self::P, 2 );
		$this->group_grid();
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		[ $x ]     = $this->book( array( '10:30' ), 9300 );
		ReservationRepository::release( $b, 'cancelled' );
		$this->assertSame( '10:00 10:15', $this->units( $a ), 'o saatte başka müşteri var' );
		$this->assertSame( '10:30 10:45 11:00', $this->units( $x ) );
	}

	public function test_partly_expired_order_gets_the_run_back(): void {
		[ $a, $b, $c ] = $this->book( array( '10:00', '10:30', '11:00' ), self::ORDER, 'held' );
		ReservationRepository::release( $c, 'expired' );
		$this->assertSame( '10:30 10:45 11:00', $this->units( $b ) );
		ReservationRepository::setStatus( $a, 'confirmed', 'paid' );
		ReservationRepository::setStatus( $b, 'confirmed', 'paid' );
		$this->assertTrue( ReservationRepository::reclaim( $c, array( 'payment_state' => 'paid' ) ) );
		$this->assertSame( '10:30 10:45', $this->units( $b ) );
		$this->assertSame( '11:00 11:15 11:30', $this->units( $c ) );
	}

	public function test_refused_reclaim_keeps_the_break(): void {
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		ReservationRepository::release( $b, 'expired' );
		$this->book( array( '10:45' ), 9300 );
		$this->assertTaken( fn() => ReservationRepository::reclaim( $b ) );
		$this->assertSame( '10:00 10:15 10:30', $this->units( $a ) );
		$this->assertSame( '', $this->units( $b ) );
	}

	public function test_reclaimed_run_has_one_break(): void {
		$ids = $this->book( array( '10:00', '10:30' ), self::ORDER, 'held' );
		ReservationRepository::releaseForOrder( self::ORDER, 'expired' );
		$this->assertTrue( ReservationRepository::reclaim( $ids[0] ) );
		$this->assertSame( array( '10:00 10:15', '10:30 10:45 11:00' ), array_map( array( $this, 'units' ), $ids ) );
	}

	/**
	 * Tamamlandı ya da gelmedi diye işaretlenen saat birimini korur: mola ona da geçer, ondan da geri alınır (1.5.0 F1).
	 *
	 * @dataProvider finished
	 * @param string $status Durum.
	 */
	public function test_break_moves_to_a_finished_hour( string $status ): void {
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		ReservationRepository::setStatus( $a, $status );
		ReservationRepository::release( $b, 'expired' );
		$this->assertSame( '10:00 10:15 10:30', $this->units( $a ) );
		$this->assertTrue( ReservationRepository::reclaim( $b, array( 'payment_state' => 'paid' ) ) );
		$this->assertSame( '10:00 10:15', $this->units( $a ) );
		$this->assertSame( '10:30 10:45 11:00', $this->units( $b ) );
	}

	/**
	 * Taşımada da öyle.
	 *
	 * @dataProvider finished
	 * @param string $status Durum.
	 */
	public function test_moving_away_leaves_the_break_to_a_finished_hour( string $status ): void {
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		ReservationRepository::setStatus( $a, $status );
		$this->assertTrue( ReservationRepository::reschedule( $b, self::hour( '14:00' ), false, false ) );
		$this->assertSame( '10:00 10:15 10:30', $this->units( $a ) );
		$this->assertSame( '14:00 14:15 14:30', $this->units( $b ) );
	}

	/**
	 * Bitmiş saat durumları.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function finished(): array {
		return array(
			'tamamlandı' => array( 'completed' ),
			'gelmedi'    => array( 'no_show' ),
		);
	}

	/**
	 * Bilinçli bırakılan sınır (1.5.0 F, "Left as it is"): süresi geçmiş tutmanın ikinci saatini süpürücüden önce başkası
	 * alır, sonra ilk müşteri öder. Boş kalan ilk saati müşteride kalır (arkasında mola olmadan), ikincisi çakışma olur.
	 */
	public function test_late_timer_keeps_the_first_time_and_reports_the_second(): void {
		$order = wc_create_order();
		$this->assertInstanceOf( \WC_Order::class, $order );
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ), $order->get_id(), 'held' );
		Clock::freeze( self::hour( '09:05' ) );
		[ $x ] = $this->book( array( '10:30' ), 9300 );
		$order->update_status( 'processing' );
		$status = static fn( int $id ): ?string => ReservationRepository::find( $id )?->status;
		$this->assertSame( array( 'confirmed', 'conflict', 'confirmed' ), array_map( $status, array( $a, $b, $x ) ) );
		$this->assertSame( array( '10:00 10:15', '', '10:30 10:45 11:00' ), array_map( array( $this, 'units' ), array( $a, $b, $x ) ) );
	}

	/** Taşınan saat kardeşinin yanına döner (1.5.0 F2). */
	public function test_moved_time_goes_back_to_the_end(): void {
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		$this->move( $b, '14:00' );
		$this->move( $b, '10:30' );
		$this->assertSame( array( '10:00 10:15', '10:30 10:45 11:00' ), array_map( array( $this, 'units' ), array( $a, $b ) ) );
	}

	public function test_time_moves_in_front_of_its_sibling(): void {
		[ $a, $b ] = $this->book( array( '10:00', '14:00' ) );
		$this->move( $b, '09:30' );
		$this->assertSame( array( '10:00 10:15 10:30', '09:30 09:45' ), array_map( array( $this, 'units' ), array( $a, $b ) ) );
	}

	public function test_time_goes_back_into_the_middle(): void {
		$ids = $this->book( array( '10:00', '10:30', '11:00' ) );
		$this->move( $ids[1], '14:00' );
		$this->move( $ids[1], '10:30' );
		$this->assertSame( array( '10:00 10:15', '10:30 10:45', '11:00 11:15 11:30' ), array_map( array( $this, 'units' ), $ids ) );
	}

	public function test_joining_with_a_break_longer_than_the_slot(): void {
		$this->rule( 60 );
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		$this->move( $b, '14:00' );
		$this->move( $b, '10:30' );
		$this->assertSame( array( '10:00 10:15', '10:30 10:45 11:00 11:15 11:30 11:45' ), array_map( array( $this, 'units' ), array( $a, $b ) ) );
	}

	public function test_conflict_joins_its_sibling(): void {
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		ReservationRepository::setStatus( $b, 'conflict' );
		$this->assertSame( '10:00 10:15 10:30', $this->units( $a ) );
		$this->move( $b, '10:30' );
		$this->assertSame( array( '10:00 10:15', '10:30 10:45 11:00' ), array_map( array( $this, 'units' ), array( $a, $b ) ) );
	}

	public function test_gap_shorter_than_the_break_stays_refused(): void {
		$this->rule( 30 );
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		$this->assertTaken( fn() => $this->move( $b, '10:45' ) );
		$this->assertSame( array( '10:00 10:15', '10:30 10:45 11:00 11:15' ), array_map( array( $this, 'units' ), array( $a, $b ) ) );
	}

	public function test_refused_join_restores_the_break(): void {
		[ $a, $b ] = $this->book( array( '10:00', '10:30' ) );
		$this->move( $b, '14:00' );
		$this->book( array( '11:00' ), 9300 );
		$this->assertTaken( fn() => $this->move( $b, '10:30' ) );
		$this->assertSame( array( '10:00 10:15 10:30', '14:00 14:15 14:30' ), array_map( array( $this, 'units' ), array( $a, $b ) ) );
	}

	/** Öndeki saatte başka müşteri de var ve onun molası sürüyor: katılım ne sunulur ne kabul edilir. */
	public function test_group_time_joins(): void {
		$this->set_capacity( self::P, 2 );
		$this->group_grid();
		[ $a, $b ] = $this->book( array( '10:00', '14:00' ) );
		$labels    = static fn(): array => array_column( SlotCalculator::adminSlots( 30, 15, '2026-11-17', self::P, array( Calendars::DEFAULT_ID ), $b, 2 ), 'label' );
		$this->assertContains( '10:30', $labels() );
		$this->book( array( '10:00' ), 9300 );
		$this->assertNotContains( '10:30', $labels() );
		$this->assertTaken( fn() => $this->move( $b, '10:30' ) );
		$this->assertSame( '10:00 10:15 10:30', $this->units( $a ) );
	}

	private function move( int $id, string $time ): void {
		$this->assertTrue( ReservationRepository::reschedule( $id, self::hour( $time ), false, false ) );
	}

	/**
	 * Yönetici seçicisinin sunduğu HER saat kabul edilir, sunmadığı hiçbiri kabul edilmez (iki yol aynı kuraldan).
	 *
	 * @dataProvider run_positions
	 * @param int      $index    Taşınan saatin sırası.
	 * @param int      $buffer   Mola (dk).
	 * @param string[] $times    Siparişin saatleri.
	 * @param int|null $finished Tamamlanmış saatin sırası.
	 * @param bool     $own      Saatler ürünün kendi saatleri mi (genel saatler o gün kapalı).
	 */
	public function test_admin_picker_matches_what_the_move_accepts( int $index, int $buffer, array $times = array( '10:00', '10:30', '11:00' ), ?int $finished = null, bool $own = false ): void {
		$this->rule( $buffer );
		$week = array_fill(
			0,
			7,
			array(
				array(
					'from' => '08:00',
					'to'   => '16:00',
				),
			)
		);
		WeeklySchedule::save( $own ? array() : $week );
		if ( $own ) {
			update_post_meta( self::P, OwnHours::META, wp_json_encode( $week ) );
		}
		$start = function () use ( $times, $finished ): array {
			$ids = $this->book( $times );
			if ( null !== $finished ) {
				ReservationRepository::setStatus( $ids[ $finished ], 'completed' );
			}
			return $ids;
		};
		$ids   = $start();
		$this->book( array( '14:00' ), 9300 );
		$offered = array_column( SlotCalculator::adminSlots( 30, $buffer, '2026-11-17', self::P, array( Calendars::DEFAULT_ID ), $ids[ $index ] ), 'label' );
		$this->assertNotSame( array(), $offered );

		$accepted = array();
		for ( $m = 8 * 60; $m <= 15 * 60 + 30; $m += 15 ) {
			$time   = sprintf( '%02d:%02d', intdiv( $m, 60 ), $m % 60 );
			$before = array_map( array( $this, 'units' ), $ids );
			try {
				ReservationRepository::reschedule( $ids[ $index ], self::hour( $time ), false, false );
				$accepted[] = $time;
				foreach ( $ids as $id ) {
					ReservationRepository::release( $id, 'superseded' );
				}
				$ids = $start();
			} catch ( SlotTakenException $e ) {
				$this->assertSame( $before, array_map( array( $this, 'units' ), $ids ) );
			}
		}
		$this->assertSame( $accepted, $offered );
	}

	/** Çakışan randevunun birimi yoktur: kendi saatine de molasıyla sığıyorsa sunulur. */
	public function test_conflict_is_offered_its_own_time_only_with_room_for_the_break(): void {
		WeeklySchedule::save( array_fill( 0, 7, array( array( 'from' => '08:00', 'to' => '16:00' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- kısa düzen.
		[ $id ] = $this->book( array( '10:00' ) );
		ReservationRepository::setStatus( $id, 'conflict' );
		$labels = static fn(): array => array_column( SlotCalculator::adminSlots( 30, 15, '2026-11-17', self::P, array( Calendars::DEFAULT_ID ), $id ), 'label' );
		$this->assertContains( '10:00', $labels() );
		$this->book( array( '10:30' ), 9300 );
		$this->assertNotContains( '10:00', $labels() );
		$this->assertTaken( static fn() => ReservationRepository::reschedule( $id, self::hour( '10:00' ), false, false ) );
	}

	/**
	 * Taşınan saatin sırası, mola, saatler, tamamlanmış saatin sırası.
	 *
	 * @return array<string,array{0:int,1:int,2?:string[],3?:int|null,4?:bool}>
	 */
	public static function run_positions(): array {
		return array(
			'ilk, 15 dk'  => array( 0, 15 ),
			'orta, 15 dk' => array( 1, 15 ),
			'son, 15 dk'  => array( 2, 15 ),
			'ilk, 60 dk'  => array( 0, 60 ),
			'orta, 60 dk' => array( 1, 60 ),
			'son, 60 dk'  => array( 2, 60 ),
			'araya'       => array( 2, 15, array( '10:00', '11:00', '12:30' ) ),
			'arkasına 60' => array( 1, 60, array( '10:00', '12:30' ) ),
			'arkasına'    => array( 1, 15, array( '10:00', '12:30' ) ),
			'önüne'       => array( 0, 15, array( '09:00', '12:30' ) ),
			'dar aralık'  => array( 1, 30, array( '10:00', '10:30' ) ),
			'biten saat'  => array( 1, 15, array( '10:00', '10:30' ), 0 ),
			'biten, uzak' => array( 1, 60, array( '10:00', '12:30' ), 0 ),
			'kendi saati' => array( 1, 15, array( '10:00', '12:30' ), null, true ),
		);
	}

	private function group_grid(): void {
		WeeklySchedule::save(
			array_fill(
				0,
				7,
				array(
					array(
						'from' => '09:00',
						'to'   => '18:00',
					),
				)
			)
		);
	}
}
