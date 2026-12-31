<?php
/**
 * Self-servis saat değiştirme ve saat ızgarası uçları (1.3.0, spec §3.2.4).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\SelfService;

use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\EventLog;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Tests\Support\SelfServiceFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test yardımcıları özel tabloları doğrudan okur.

class SelfServiceRescheduleTest extends TemziloTestCase {

	use SelfServiceFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_self_service();
	}

	public function tear_down(): void {
		$this->tear_down_self_service();
		parent::tear_down();
	}

	/**
	 * Taşıma isteği.
	 *
	 * @param int    $id    Rezervasyon.
	 * @param string $start Yeni başlangıç.
	 * @param string $auth  Belirteç.
	 */
	private function move( int $id, string $start, string $auth ): \WP_REST_Response {
		return $this->manage(
			'POST',
			$id,
			'reschedule',
			array(
				'start'           => $start,
				'expect_sequence' => $this->seq( $id ),
				'auth'            => $auth,
			)
		);
	}

	/**
	 * Birim başlangıçları (UTC).
	 *
	 * @param int $id Rezervasyon.
	 * @return list<string>
	 */
	private function unit_starts( int $id ): array {
		global $wpdb;
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT unit_start FROM %i WHERE reservation_id = %d ORDER BY unit_start', Schema::table( 'occupancy' ), $id ) ) );
	}

	public function test_slots_grid_for_customer(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$res           = $this->manage(
			'GET',
			$ids[0],
			'slots',
			array(
				'day'  => '2026-11-17',
				'auth' => $this->token( $oid ),
			)
		);
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$data = $res->get_data();
		$this->assertSame( array( 'timezone', 'tz_label', 'day', 'slots' ), array_keys( $data ) );
		$this->assertSame( '2026-11-17', $data['day'] );
		$starts = array_column( $data['slots'], 'start' );
		$this->assertNotContains( '2026-11-17T07:00:00Z', $starts, 'kendi başlangıcı listelenmez' );
		$this->assertContains( '2026-11-17T07:30:00Z', $starts );
		foreach ( $data['slots'] as $s ) {
			$this->assertSame( array( 'start', 'label' ), array_keys( $s ), 'kapasite 1: seatsLeft yok, kimlik yok' );
		}
	}

	public function test_slots_bad_day_400_and_denied_404(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$res           = $this->manage(
			'GET',
			$ids[0],
			'slots',
			array(
				'day'  => '2026-02-30',
				'auth' => $this->token( $oid ),
			)
		);
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 404, $this->manage( 'GET', $ids[0], 'slots', array( 'day' => '2026-11-17' ) )->get_status() );
	}

	public function test_move_to_free_slot(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$id            = $ids[0];
		$seq           = $this->seq( $id );
		$this->sent    = array();
		$res           = $this->move( $id, '2026-11-17T07:30:00Z', $this->token( $oid ) );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );

		$r = $this->row( $id );
		$this->assertSame( '2026-11-17 07:30:00', $r->startsAt->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( 1, $r->rescheduleCount, 'reschedule_count++' );
		$this->assertSame( $seq + 1, $r->sequence );
		$this->assertSame( $r->sequence, $res->get_data()['booking']['sequence'] );
		$this->assertFalse( $res->get_data()['booking']['manage']['reschedule']['allowed'], 'tek değişiklik hakkı kullanıldı' );
		$booking = $res->get_data()['booking'];
		$this->assertSame( $booking['date'] . ', ' . $booking['time'], $booking['when'], 'sayfadaki blok yeni saati gösterir' );
		$this->assertSame( $booking['when'], $booking['current'] );
		$this->assertStringContainsString( 'November 16, 2026', $booking['cancelDeadline'], 'iptal son anı yeni saatten' );
		$this->assertSame( $booking['cancelDeadline'], $booking['deadline'], 'yalnız iptal kaldı' );

		$moved = array_values( array_filter( EventLog::for( $id ), static fn( array $e ): bool => 'rescheduled' === $e['type'] ) );
		$this->assertCount( 1, $moved );
		$this->assertSame( 'customer', $moved[0]['data']['by'] );

		$requested = $this->order( $oid )->get_meta( CheckoutFlow::META_REQUESTED );
		$this->assertSame( array( '2026-11-17T07:30:00Z' ), array_values( (array) $requested ), 'syncRequested' );

		$mail = $this->sent_of( 'mhmappt_customer_rescheduled' );
		$this->assertCount( 1, $mail );
		$ics = implode( "\n", $mail[0]['ics'] );
		$this->assertStringContainsString( 'SEQUENCE:' . $r->sequence, $ics, 'yeni SEQUENCE' );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_admin_customer_change' ) );

		$notes = implode( "\n", $this->notes( $oid ) );
		$this->assertStringContainsString( 'Customer moved booking #' . $id . ' from ', $notes );
		$this->assertStringNotContainsString( 'Ayşe', $notes );

		$this->assertSame(
			array(
				array(
					$id,
					'reschedule',
					array(
						'from' => '2026-11-17T07:00:00+00:00',
						'to'   => '2026-11-17T07:30:00+00:00',
					),
				),
			),
			$this->changed
		);
	}

	public function test_taken_slot_409_old_units_stay(): void {
		[ $oid, $ids, $pid ] = $this->guest_booking();
		$id                  = $ids[0];
		$this->rival( $pid, '2026-11-17T07:30:00Z' );
		$before = $this->unit_starts( $id );
		$seq    = $this->seq( $id );
		$res    = $this->move( $id, '2026-11-17T07:30:00Z', $this->token( $oid ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_slot_taken', self::err( $res ) );
		$this->assertSame( $before, $this->unit_starts( $id ), 'eski birimler yerinde' );
		$this->assertSame( $seq, $this->seq( $id ) );
		$this->assertSame( array(), $this->changed );
	}

	public function test_inside_lead_time_400(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$res           = $this->move( $ids[0], '2026-11-16T07:30:00Z', $this->token( $oid ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_not_bookable', self::err( $res ) );
	}

	public function test_bad_format_400(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$res           = $this->move( $ids[0], 'tomorrow 10am', $this->token( $oid ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_bad_format', self::err( $res ) );
	}

	public function test_own_start_400_no_count_no_mail(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$id            = $ids[0];
		$this->sent    = array();
		$res           = $this->move( $id, '2026-11-17T07:00:00Z', $this->token( $oid ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_not_bookable', self::err( $res ) );
		$this->assertSame( 0, $this->row( $id )->rescheduleCount );
		$this->assertSame( array(), $this->sent );
		// Saniye/biçim farkı aynı anı değiştirmez.
		$res = $this->move( $id, '2026-11-17T10:00:00+03:00', $this->token( $oid ) );
		$this->assertSame( 'mhmtemzilo_not_bookable', self::err( $res ) );
	}

	public function test_sibling_start_409_same_order_start(): void {
		[ $oid, $ids ] = $this->guest_booking( array( '2026-11-17T07:00:00Z', '2026-11-17T08:00:00Z' ) );
		$res           = $this->move( $ids[1], '2026-11-17T07:00:00Z', $this->token( $oid ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_same_order_start', self::err( $res ) );
		$this->assertSame( '2026-11-17 08:00:00', $this->row( $ids[1] )->startsAt->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * İzin geçtikten sonra satır kilitten önce silinirse 500 değil 409 `stale` (LogicException eşlenir).
	 */
	public function test_row_vanishing_before_lock_is_409_stale_for_reschedule(): void {
		global $wpdb;
		[ $oid, $ids ] = $this->guest_booking();
		$id            = $ids[0];
		$auth          = $this->token( $oid );
		$seq           = $this->seq( $id );
		add_filter(
			'mhmtemzilo_self_service_allowed',
			static function ( $allowed, $r, $act ) use ( $id, $wpdb ) {
				if ( 'reschedule' === $act && $r->id === $id ) {
					$wpdb->delete( Schema::table( 'occupancy' ), array( 'reservation_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- yarışı taklit.
					$wpdb->delete( Schema::table( 'reservations' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- yarışı taklit.
				}
				return $allowed;
			},
			10,
			3
		);
		$res = $this->manage(
			'POST',
			$id,
			'reschedule',
			array(
				'start'           => '2026-11-17T07:30:00Z',
				'expect_sequence' => $seq,
				'auth'            => $auth,
			)
		);
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_stale', self::err( $res ) );
	}

	public function test_completed_in_between_409_stale(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$id            = $ids[0];
		$auth          = $this->token( $oid );
		$seq           = $this->seq( $id );
		// Karar verildikten SONRA (süzgeç karar anında çalışır) yönetici tamamlandı yapar.
		add_filter(
			'mhmtemzilo_self_service_allowed',
			static function ( $allowed, $r, $action ) use ( $id ) {
				if ( 'reschedule' === $action && $r->id === $id && 'confirmed' === ReservationRepository::find( $id )?->status ) {
					ReservationRepository::setStatus( $id, 'completed' );
				}
				return $allowed;
			},
			10,
			3
		);
		$res = $this->manage(
			'POST',
			$id,
			'reschedule',
			array(
				'start'           => '2026-11-17T07:30:00Z',
				'expect_sequence' => $seq,
				'auth'            => $auth,
			)
		);
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_stale', self::err( $res ) );
		$this->assertSame( '2026-11-17 07:00:00', $this->row( $id )->startsAt->format( 'Y-m-d H:i:s' ) );
	}

	public function test_member_session_reschedule(): void {
		$u         = self::factory()->user->create();
		[ , $ids ] = $this->member_booking( $u );
		wp_set_current_user( $u );
		$res = $this->move( $ids[0], '2026-11-17T08:00:00Z', '' );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
	}

	/**
	 * COMMIT sonrası kancada üçüncü taraf `LogicException` fırlatırsa 409 `stale`e ÇEVRİLMEZ. `rest_do_request` yakalanmamış
	 * istisnayı sarmaz: istisna olduğu gibi yayılır (üretimde WP 500 verir).
	 */
	public function test_unrelated_logic_exception_is_not_mapped_to_stale_for_reschedule(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$id            = $ids[0];
		$auth          = $this->token( $oid );
		$seq           = $this->seq( $id );
		add_action(
			'mhmtemzilo_reservation_rescheduled',
			static function () {
				throw new \LogicException( 'mhmtemzilo_reservation_not_found' ); // Depomuzun koduyla aynı yazı: sınıf ayırır, metin değil.
			}
		);
		$this->expectException( \LogicException::class );
		$this->expectExceptionMessage( 'mhmtemzilo_reservation_not_found' );
		$this->manage(
			'POST',
			$id,
			'reschedule',
			array(
				'start'           => '2026-11-17T07:30:00Z',
				'expect_sequence' => $seq,
				'auth'            => $auth,
			)
		);
	}

	/**
	 * Hak kilit altında yeniden sayılır: izin denetimini aynı anda geçen ikinci taşıma yazılmaz.
	 */
	public function test_change_limit_is_rechecked_under_the_lock(): void {
		\MhmTemzilo\Schedule\Rules::save( array( 'maxCustomerReschedules' => 1 ) );
		[ , $ids ] = $this->guest_booking();
		$s         = $this->seq( $ids[0] );
		$this->assertTrue( ReservationRepository::reschedule( $ids[0], new \DateTimeImmutable( '2026-11-17T08:00:00Z' ), true, false, $s, 'customer', 1 ) );
		try {
			ReservationRepository::reschedule( $ids[0], new \DateTimeImmutable( '2026-11-17T09:00:00Z' ), true, false, $s + 1, 'customer', 1 );
			$this->fail( 'ikinci müşteri taşıması reddedilmeliydi' );
		} catch ( \MhmTemzilo\Reservation\ChangesUsedException $e ) {
			$this->assertSame( '2026-11-17 08:00:00', ReservationRepository::find( $ids[0] )->startsAt->format( 'Y-m-d H:i:s' ) );
		}
		$this->assertTrue( ReservationRepository::reschedule( $ids[0], new \DateTimeImmutable( '2026-11-17T09:00:00Z' ), false, false ), 'yönetici sınırsız' );
	}
}
