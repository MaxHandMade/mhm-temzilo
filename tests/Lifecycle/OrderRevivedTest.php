<?php
/**
 * İptal edilmiş siparişin sonradan ödenmesi, kısmi iptal ve elle kapıda ödemeye çevirme (1.4.1).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Lifecycle;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Lifecycle\HoldScheduler;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\MailFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test yardımcıları özel tabloları doğrudan okur/yazar.

class OrderRevivedTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;
	use MailFixtures;

	private const SLOT = '2026-11-18T07:00:00Z';

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
		$this->set_up_mail();
	}

	public function tear_down(): void {
		$this->tear_down_mail();
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	private function units( int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reservation_id = %d', Schema::table( 'occupancy' ), $id ) );
	}

	/**
	 * `MHM Temzilo` ile başlayan ve `$text` içeren not sayısı.
	 *
	 * @param int    $oid  Sipariş.
	 * @param string $text Aranan.
	 */
	private function noted( int $oid, string $text ): int {
		return count( array_filter( $this->notes( $oid ), static fn( $n ): bool => str_contains( $n, 'MHM Temzilo' ) && str_contains( $n, $text ) ) );
	}

	public function test_cancelled_order_paid_later_gets_its_free_time_back(): void {
		foreach ( array( 'processing', 'payment_complete' ) as $how ) {
			$slot          = 'processing' === $how ? self::SLOT : '2026-11-18T08:00:00Z';
			[ $oid, $ids ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours', array( $slot ) );
			$this->order( $oid )->update_status( 'cancelled' );
			$this->assertSame( 'cancelled', $this->row( $ids[0] )->status );
			if ( 'processing' === $how ) {
				$this->order( $oid )->update_status( 'processing' );
			} else {
				$this->order( $oid )->payment_complete( 'tx1' );
			}
			$r = $this->row( $ids[0] );
			$this->assertSame( array( 'confirmed', 'paid', 2 ), array( $r->status, $r->paymentState, $this->units( $r->id ) ), $how );
			$this->order( $oid )->update_status( 'completed' );
			$this->assertSame( 1, $this->noted( $oid, 'booked again' ), 'tek not' );
		}
		$this->assertSame( array(), $this->conflicts );
		$this->assertNotEmpty( $this->sent_of( 'mhmappt_customer_confirmed' ), 'müşteriye onay gider' );
	}

	public function test_cancelled_order_paid_later_and_time_taken_is_a_conflict(): void {
		[ $oid, $ids, $pid ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours', array( self::SLOT ) );
		$this->order( $oid )->update_status( 'cancelled' );
		$rival = $this->rival( $pid, self::SLOT );
		$this->order( $oid )->update_status( 'processing' );
		$this->order( $oid )->update_status( 'completed' );
		$this->assertSame( 'conflict', $this->row( $ids[0] )->status );
		$this->assertSame( 'confirmed', $this->row( $rival )->status );
		$this->assertCount( 1, $this->conflicts );
		$this->assertSame( 'released_order_active', $this->conflicts[0][2] );
		$this->assertSame( 1, $this->noted( $oid, 'no longer available' ) );
	}

	public function test_past_time_is_not_booked_again(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours', array( self::SLOT ) );
		$this->order( $oid )->update_status( 'cancelled' );
		Clock::freeze( new \DateTimeImmutable( '2026-11-19T07:00:00Z' ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->assertSame( 'conflict', $this->row( $ids[0] )->status );
		$this->assertCount( 1, $this->conflicts );
	}

	public function test_reactivated_paid_order_gets_its_booking_back(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null, array( self::SLOT ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->order( $oid )->update_status( 'cancelled' );
		$this->order( $oid )->update_status( 'processing' );
		$this->assertSame( 'confirmed', $this->row( $ids[0] )->status );
	}

	/** Parası tamamen geri ödenmiş siparişin randevusu, durum elle ilerletilse de geri alınmaz. */
	public function test_fully_refunded_order_does_not_get_its_booking_back(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null, array( self::SLOT ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->order( $oid )->update_status( 'cancelled' );
		wc_create_refund(
			array(
				'order_id' => $oid,
				'amount'   => $this->order( $oid )->get_total(),
			)
		);
		$this->order( $oid )->update_status( 'completed' );
		$this->assertSame( 'cancelled', $this->row( $ids[0] )->status );
		$this->assertSame( array(), $this->conflicts );
	}

	public function test_booking_cancelled_by_a_person_stays_cancelled(): void {
		foreach ( array( 'admin', 'customer' ) as $i => $who ) {
			[ $oid, $ids ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours', array( '2026-11-18T0' . ( 7 + $i ) . ':00:00Z' ) );
			ReservationRepository::release( $ids[0], 'cancelled', array( 'reason' => $who ) );
			$this->order( $oid )->update_status( 'cancelled' );
			$this->order( $oid )->update_status( 'processing' );
			$this->assertSame( 'cancelled', $this->row( $ids[0] )->status, $who );
			$this->assertCount( $i + 1, $this->conflicts, $who . ': mağaza uyarılır' );
		}
	}

	/**
	 * Üç saatten biri ödemeden önce iptal edilir, siparişin tamamı ödenir.
	 *
	 * @param callable(int):void $before Ödemeden önce siparişe yapılan (sipariş no).
	 * @return array{0:int,1:list<int>}
	 */
	private function partly_cancelled( callable $before ): array {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours', array( self::SLOT, '2026-11-18T08:00:00Z', '2026-11-18T09:00:00Z' ) );
		$o             = $this->order( $oid );
		foreach ( $o->get_items() as $item ) {
			$item->set_quantity( 3 );
			$item->save();
		}
		$o->update_status( 'on-hold' );
		ReservationRepository::release( $ids[1], 'cancelled', array( 'reason' => 'admin' ) );
		$before( $oid );
		$this->order( $oid )->update_status( 'processing' );
		$this->order( $oid )->update_status( 'completed' );
		return array( $oid, $ids );
	}

	public function test_partly_cancelled_order_paid_in_full_warns_once(): void {
		[ $oid, $ids ] = $this->partly_cancelled( static function (): void {} );
		$this->assertSame( array( 'confirmed', 'cancelled', 'confirmed' ), array_map( fn( int $i ): string => $this->row( $i )->status, $ids ) );
		$this->assertCount( 1, $this->conflicts );
		$this->assertSame( 1, $this->noted( $oid, 'cancelled by an administrator' ) );
	}

	public function test_taken_back_order_still_warns_about_the_time_the_admin_cancelled(): void {
		[ $oid, $ids ] = $this->partly_cancelled(
			function ( int $oid ): void {
				$this->order( $oid )->update_status( 'cancelled' );
			}
		);
		$this->order( $oid )->update_status( 'completed' );
		$status = array_count_values( array_map( fn( int $id ): string => $this->row( $id )->status, $ids ) );
		$this->assertSame( array( 1, 2 ), array( $status['cancelled'] ?? 0, $status['confirmed'] ?? 0 ) );
		$this->assertCount( 1, $this->conflicts, 'yalnız iptal edilen saat için, bir kez' );
		$this->assertSame( 'admin_cancelled_paid', $this->conflicts[0][2] );
	}

	public function test_partly_cancelled_order_with_lowered_quantity_is_silent(): void {
		$this->partly_cancelled(
			function ( int $oid ): void {
				foreach ( $this->order( $oid )->get_items() as $item ) {
					$item->set_quantity( 2 );
					$item->save();
				}
			}
		);
		$this->assertSame( array(), $this->conflicts, 'müşteri yalnız iki saatin parasını ödedi' );
	}

	public function test_order_paid_long_ago_does_not_warn_after_the_update(): void {
		$this->partly_cancelled(
			function ( int $oid ): void {
				$o = $this->order( $oid );
				$o->set_date_paid( time() - 3 * DAY_IN_SECONDS );
				$o->save();
			}
		);
		$this->assertSame( array(), $this->conflicts );
	}

	public function test_card_order_turned_into_pay_on_site_is_confirmed(): void {
		global $wpdb;
		[ $oid, $ids ] = $this->booked_order( 'temzilo_card', 'held', 'pending', '+45 minutes', array( self::SLOT ) );
		$this->order( $oid )->update_status( 'failed' );
		$o = $this->order( $oid );
		$o->set_payment_method( 'cod' );
		$o->set_status( 'processing' );
		$o->save();
		$r = $this->row( $ids[0] );
		$this->assertSame( array( 'confirmed', 'on_site', null ), array( $r->status, $r->paymentState, $r->holdExpiresAt ) );

		// Güncellemeden önce çevrilmiş sipariş: süre dolumu düşürmez, onaylar.
		$wpdb->update(
			Schema::table( 'reservations' ),
			array(
				'status'          => 'held',
				'payment_state'   => 'pending',
				'hold_expires_at' => Clock::now()->modify( '-1 minute' )->format( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $ids[0] )
		);
		HoldScheduler::sweep();
		$this->assertSame( array( 'confirmed', 'on_site' ), array( $this->row( $ids[0] )->status, $this->row( $ids[0] )->paymentState ) );
		$this->assertSame( 0, $this->noted( $oid, 'payment arrived' ), 'kapıda ödemede "ödeme geldi" denmez' );
	}
}
