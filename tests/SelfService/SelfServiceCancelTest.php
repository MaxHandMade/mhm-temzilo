<?php
/**
 * Self-servis iptal ucu (1.3.0, spec §3.2.3, §3.2.2 sipariş notu).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\SelfService;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\EventLog;
use MhmTemzilo\Reservation\LockBusyException;
use MhmTemzilo\Tests\Support\SelfServiceFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test yardımcıları özel tabloları doğrudan okur.

class SelfServiceCancelTest extends TemziloTestCase {

	use SelfServiceFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_self_service();
	}

	public function tear_down(): void {
		remove_all_filters( 'query' );
		$this->tear_down_self_service();
		parent::tear_down();
	}

	private function units( int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reservation_id = %d', Schema::table( 'occupancy' ), $id ) );
	}

	public function test_paid_cancel_full_effects(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$id            = $ids[0];
		$status_before = $this->order( $oid )->get_status();
		$seq           = $this->seq( $id );
		$this->assertGreaterThan( 0, $this->units( $id ) );
		$this->assertCount( 1, $this->reminder_jobs( $id ), 'kurulumda hatırlatma var' );
		$this->sent = array();

		$res = $this->cancel( $id, array( 'auth' => $this->token( $oid ) ) );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$this->assertIsString( $res->get_data()['message'] );

		$r = $this->row( $id );
		$this->assertSame( 'cancelled', $r->status );
		$this->assertSame( 'paid', $r->paymentState );
		$this->assertSame( 0, $this->units( $id ), 'birimler silinir' );
		$this->assertSame( $seq + 1, $r->sequence, 'sequence++' );
		$this->assertSame( array(), $this->reminder_jobs( $id ), 'hatırlatma kalkar' );
		$this->assertSame( $status_before, $this->order( $oid )->get_status(), 'sipariş durumu aynı' );

		$last = null;
		foreach ( EventLog::for( $id ) as $e ) {
			if ( 'status' === $e['type'] ) {
				$last = $e['data'];
			}
		}
		$this->assertSame( 'customer', $last['reason'] ?? null );

		$this->assertCount( 1, $this->sent_of( 'mhmappt_admin_customer_change' ), 'yöneticiye AdminCustomerChange' );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_cancelled' ), 'müşteriye iptal e-postası' );

		$notes = implode( "\n", $this->notes( $oid ) );
		$this->assertStringContainsString( 'was cancelled by the customer. The customer paid for this booking. Refund it in WooCommerce if your policy allows it.', $notes );
		$this->assertStringNotContainsString( 'Ayşe', $notes, 'ad yazılmaz' );

		$this->assertSame( array( array( $id, 'cancel', array() ) ), $this->changed );
	}

	public function test_on_site_note(): void {
		[ $oid, $ids ] = $this->guest_booking( array( '2026-11-17T07:00:00Z' ), 'cod', 'on_site' );
		$this->assertSame( 200, $this->cancel( $ids[0], array( 'auth' => $this->token( $oid ) ) )->get_status() );
		$notes = implode( "\n", $this->notes( $oid ) );
		$this->assertStringContainsString( 'No payment will be collected on site', $notes );
		$this->assertStringNotContainsStringIgnoringCase( 'refund it in WooCommerce', $notes );
	}

	/**
	 * İzin geçtikten sonra satır kilitten önce silinirse 500 değil 409 `stale` (LogicException eşlenir).
	 */
	public function test_row_vanishing_before_lock_is_409_stale_for_cancel(): void {
		global $wpdb;
		[ $oid, $ids ] = $this->guest_booking();
		$id            = $ids[0];
		$auth          = $this->token( $oid );
		$seq           = $this->seq( $id );
		add_filter(
			'mhmtemzilo_self_service_allowed',
			static function ( $allowed, $r, $act ) use ( $id, $wpdb ) {
				if ( 'cancel' === $act && $r->id === $id ) {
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
			'cancel',
			array(
				'expect_sequence' => $seq,
				'auth'            => $auth,
			)
		);
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_stale', self::err( $res ) );
	}

	public function test_stale_expect_sequence_writes_nothing(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$id            = $ids[0];
		$seq           = $this->seq( $id );
		$units         = $this->units( $id );
		$notes         = $this->notes( $oid );
		$this->sent    = array();
		$res           = $this->manage(
			'POST',
			$id,
			'cancel',
			array(
				'auth'            => $this->token( $oid ),
				'expect_sequence' => $seq - 1,
			)
		);
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_stale', self::err( $res ) );
		$this->assertSame( 'confirmed', $this->row( $id )->status );
		$this->assertSame( $seq, $this->seq( $id ) );
		$this->assertSame( $units, $this->units( $id ) );
		$this->assertSame( $notes, $this->notes( $oid ), 'not yazılmaz' );
		$this->assertSame( array(), $this->sent, 'e-posta gitmez' );
		$this->assertSame( array(), $this->changed );
	}

	public function test_lock_busy_is_409_busy(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$auth          = $this->token( $oid );
		add_filter(
			'query',
			static function ( $sql ) {
				if ( is_string( $sql ) && str_contains( $sql, 'FOR UPDATE' ) ) {
					throw new LockBusyException( 'innodb_lock_wait' );
				}
				return $sql;
			}
		);
		$res = $this->cancel( $ids[0], array( 'auth' => $auth ) );
		remove_all_filters( 'query' );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_busy', self::err( $res ) );
		$this->assertSame( 'confirmed', $this->row( $ids[0] )->status );
		$this->assertSame( array(), $this->changed );
	}

	public function test_cancel_disabled_setting_409(): void {
		[ $oid, $ids ] = $this->guest_booking();
		\MhmTemzilo\Schedule\Rules::save( array( 'selfCancelOn' => false ) );
		$res = $this->cancel( $ids[0], array( 'auth' => $this->token( $oid ) ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'disabled', $res->get_data()['data']['reason'] );
	}

	/**
	 * COMMIT sonrası kancada üçüncü taraf `LogicException` fırlatırsa 409 `stale`e ÇEVRİLMEZ. `rest_do_request` yakalanmamış
	 * istisnayı sarmaz: istisna olduğu gibi yayılır (üretimde WP 500 verir).
	 */
	public function test_unrelated_logic_exception_is_not_mapped_to_stale_for_cancel(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$id            = $ids[0];
		$auth          = $this->token( $oid );
		$seq           = $this->seq( $id );
		add_action(
			'mhmtemzilo_reservation_status',
			static function () {
				throw new \LogicException( 'mhmtemzilo_reservation_not_found' ); // Depomuzun koduyla aynı yazı: sınıf ayırır, metin değil.
			}
		);
		$this->expectException( \LogicException::class );
		$this->expectExceptionMessage( 'mhmtemzilo_reservation_not_found' );
		$this->manage(
			'POST',
			$id,
			'cancel',
			array(
				'expect_sequence' => $seq,
				'auth'            => $auth,
			)
		);
	}
}
