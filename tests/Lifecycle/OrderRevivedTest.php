<?php
/**
 * İptal edilmiş siparişin sonradan ödenmesi, kısmi iptal ve elle kapıda ödemeye çevirme (1.4.1).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Lifecycle;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Lifecycle\HoldScheduler;
use MhmTemzilo\Lifecycle\PaymentListener;
use MhmTemzilo\Reservation\EventLog;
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

	/** Parası tamamen geri ödenmiş siparişin randevusu, durum elle ilerletilse de kendiliğinden alınmaz; mağaza uyarılır (1.5.0 D). */
	public function test_fully_refunded_order_does_not_get_its_booking_back(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null, array( self::SLOT ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->order( $oid )->update_status( 'cancelled' );
		$this->refund( $oid );
		$this->order( $oid )->update_status( 'completed' );
		$this->assertSame( array( 'conflict' ), $this->statuses( $ids ) );
		$this->assertSame( 0, $this->units( $ids[0] ) );
		$this->assertSame( array( 'refunded_order_active' ), array_column( $this->conflicts, 2 ) );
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

	// ------------------------------------------------- çakışma siparişiyle birlikte kapanır (1.5.0 E)

	/**
	 * Satırı mağazanın gördüğü çakışma durumuna getirir.
	 *
	 * @param int    $id     Rezervasyon.
	 * @param string $reason Neden.
	 */
	private function into_conflict( int $id, string $reason = 'late_paid_taken' ): void {
		$this->assertTrue( ReservationRepository::setStatus( $id, 'conflict', 'paid', array( 'reason' => $reason ) ) );
		$this->assertSame( 0, $this->units( $id ) );
	}

	/**
	 * Son durum olayının nedeni.
	 *
	 * @param int $id Rezervasyon.
	 */
	private function last_reason( int $id ): string {
		$status = array_values( array_filter( EventLog::for( $id ), static fn( array $e ): bool => 'status' === $e['type'] ) );
		return (string) ( end( $status )['data']['reason'] ?? '' );
	}

	/**
	 * Satırların durumları, verilen sırayla.
	 *
	 * @param list<int> $ids Rezervasyonlar.
	 * @return list<string>
	 */
	private function statuses( array $ids ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		return array_map( fn( int $id ): string => $this->row( $id )->status, $ids );
	}

	public function test_cancelled_order_closes_its_conflict(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null, array( self::SLOT ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->into_conflict( $ids[0] );
		$this->sent = array();
		$this->order( $oid )->update_status( 'cancelled' );
		$this->assertSame( array( 'cancelled' ), $this->statuses( $ids ) );
		$this->assertSame( 'order', $this->last_reason( $ids[0] ) );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_cancelled' ) );
	}

	public function test_trashed_order_closes_its_conflict(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null, array( self::SLOT ) );
		$this->into_conflict( $ids[0] );
		$this->sent = array();
		$this->order( $oid )->delete( false );
		$this->assertSame( array( 'cancelled' ), $this->statuses( $ids ) );
		$this->assertSame( 'order_deleted', $this->last_reason( $ids[0] ) );
		$this->assertSame( array(), $this->sent_of( 'mhmappt_customer_cancelled' ) );
	}

	public function test_mixed_order_is_cancelled_whole(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null, array( self::SLOT, '2026-11-18T08:00:00Z' ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->into_conflict( $ids[1] );
		$this->sent = array();
		$this->order( $oid )->update_status( 'cancelled' );
		$this->assertSame( array( 'cancelled', 'cancelled' ), $this->statuses( $ids ) );
		$this->assertSame( 0, $this->units( $ids[0] ) );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_cancelled' ) );
	}

	public function test_completed_booking_stays(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null, array( self::SLOT, '2026-11-18T08:00:00Z' ) );
		$this->order( $oid )->update_status( 'processing' );
		ReservationRepository::setStatus( $ids[0], 'completed' );
		$units = $this->units( $ids[0] );
		$this->assertGreaterThan( 0, $units );
		$this->into_conflict( $ids[1] );
		$this->order( $oid )->update_status( 'cancelled' );
		$this->assertSame( array( 'completed', 'cancelled' ), $this->statuses( $ids ) );
		$this->assertSame( $units, $this->units( $ids[0] ) );
	}

	/**
	 * Eski çakışma nedenleri.
	 *
	 * @dataProvider conflict_reasons
	 *
	 * @param string $reason Çakışmanın ilk nedeni.
	 */
	public function test_conflict_returns_as_conflict( string $reason ): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null, array( self::SLOT ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->into_conflict( $ids[0], $reason );
		$this->order( $oid )->update_status( 'cancelled' );
		$this->order( $oid )->update_status( 'processing' ); // Saat boş, yine de kendiliğinden alınmaz.
		$this->assertSame( array( 'conflict' ), $this->statuses( $ids ) );
		$this->assertSame( 0, $this->units( $ids[0] ) );
		$this->assertSame( array( array( $oid, $ids, $reason ) ), $this->conflicts );
		$this->order( $oid )->update_status( 'completed' );
		$this->assertCount( 1, $this->conflicts, 'ikinci ödendi olayı sessiz' );
	}

	/**
	 * Çakışmanın ilk nedeni.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function conflict_reasons(): array {
		return array(
			'yerine yenisi alınan' => array( 'superseded_paid' ),
			'saati dolan'          => array( 'late_paid_taken' ),
		);
	}

	public function test_conflict_closed_by_the_shop_stays_closed(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null, array( self::SLOT ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->into_conflict( $ids[0] );
		$this->assertTrue( ReservationRepository::release( $ids[0], 'cancelled', array( 'reason' => 'admin' ) ) );
		$this->order( $oid )->update_status( 'completed' );
		$this->assertSame( array( 'cancelled' ), $this->statuses( $ids ) );
		$this->assertSame( array(), $this->conflicts );
	}

	public function test_take_back_leaves_a_conflict_alone(): void {
		[ $oid, $ids ] = $this->booked_order( 'temzilo_card', 'held', 'pending', '+45 minutes', array( self::SLOT, '2026-11-18T08:00:00Z' ) );
		$this->into_conflict( $ids[0] );
		$this->assertTrue( ReservationRepository::release( $ids[1], 'expired' ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->assertSame( array( 'conflict', 'confirmed' ), $this->statuses( $ids ) );
		$this->assertSame( 0, $this->units( $ids[0] ) );
	}

	// ------------------------------------------------- iade edilmiş sipariş yeniden etkinleşir (1.5.0 D)

	/**
	 * Ödenmiş, onaylı randevulu sipariş; satırlar kaleme bağlı, saat başına 100.
	 *
	 * @param int      $hours Saat sayısı.
	 * @param int|null $qty   Kalem adedi (null = saat sayısı).
	 * @param float    $extra Aynı siparişteki öteki ürünün tutarı.
	 * @return array{0:int,1:list<int>}
	 */
	private function paid_order( int $hours = 2, ?int $qty = null, float $extra = 0.0 ): array {
		global $wpdb;
		$slots         = array_slice( array( self::SLOT, '2026-11-18T08:00:00Z', '2026-11-18T09:00:00Z' ), 0, $hours );
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null, $slots );
		$o             = $this->order( $oid );
		$item          = array_values( $o->get_items() )[0];
		$qty           = $qty ?? $hours;
		$item->set_quantity( $qty );
		$item->set_subtotal( (string) ( 100 * $qty ) );
		$item->set_total( (string) ( 100 * $qty ) );
		$item->save();
		if ( $extra > 0 ) {
			$other = new \WC_Order_Item_Product();
			$other->set_name( 'Krem' );
			$other->set_quantity( 1 );
			$other->set_subtotal( (string) $extra );
			$other->set_total( (string) $extra );
			$o->add_item( $other );
		}
		$o->set_total( (string) ( 100 * $qty + $extra ) );
		$o->save();
		foreach ( $ids as $id ) {
			$wpdb->update( Schema::table( 'reservations' ), array( 'order_item_id' => $item->get_id() ), array( 'id' => $id ) );
		}
		$this->order( $oid )->update_status( 'processing' );
		return array( $oid, $ids );
	}

	/**
	 * İade: tutarsız = kalan paranın tamamı; `$units` ya da `$on_line` verilirse randevu kalemine yazılır.
	 *
	 * @param int        $oid     Sipariş.
	 * @param float|null $amount  Tutar.
	 * @param int        $units   İade edilen adet.
	 * @param bool       $on_line Tutar kaleme yazılsın mı.
	 */
	private function refund( int $oid, ?float $amount = null, int $units = 0, bool $on_line = false ): void {
		$o    = $this->order( $oid );
		$args = array(
			'order_id' => $oid,
			'amount'   => (string) ( $amount ?? $o->get_remaining_refund_amount() ),
		);
		if ( $units > 0 || $on_line ) {
			$args['line_items'] = array(
				array_key_first( $o->get_items() ) => array(
					'qty'          => $units,
					'refund_total' => (string) $amount,
				),
			);
		}
		$this->assertInstanceOf( \WC_Order_Refund::class, wc_create_refund( $args ) );
	}

	/**
	 * Beklenen sonuç: durumlar + çakışma nedenleri (sırayla) + Temzilo notu sayısı; ardından ikinci "ödendi" sessizdir.
	 *
	 * @param int          $oid      Sipariş.
	 * @param list<int>    $ids      Rezervasyonlar.
	 * @param list<string> $statuses Durumlar.
	 * @param list<string> $reasons  Çakışma nedenleri.
	 */
	private function assert_outcome( int $oid, array $ids, array $statuses, array $reasons ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$text = array(
			'refunded_order_active'        => 'had been fully refunded',
			'partly_refunded_order_active' => 'part of this order had been refunded',
		);
		for ( $i = 0; $i < 2; $i++ ) {
			$this->assertSame( $statuses, $this->statuses( $ids ) );
			$this->assertSame( $reasons, array_column( $this->conflicts, 2 ) );
			foreach ( $text as $reason => $needle ) {
				$this->assertSame( in_array( $reason, $reasons, true ) ? 1 : 0, $this->noted( $oid, $needle ), $reason );
			}
			$this->assertCount( count( $reasons ), $this->sent_of( 'mhmappt_admin_conflict' ) );
			foreach ( $this->sent_of( 'mhmappt_admin_conflict' ) as $mail ) {
				$this->assertStringContainsString( self::FULL === $reasons ? 'otherwise cancel it' : 'cancel the others', $mail['body'] );
				$this->assertStringNotContainsString( 'Refund the order', $mail['body'], 'parası zaten dönmüş' );
			}
			$this->assertSame( '', (string) $this->order( $oid )->get_meta( PaymentListener::META_REOPENED ) );
			$this->order( $oid )->update_status( 'completed' );
		}
		foreach ( $ids as $k => $id ) {
			$this->assertSame( 'confirmed' === $statuses[ $k ], $this->units( $id ) > 0 );
		}
	}

	private const FULL   = array( 'refunded_order_active' );
	private const PARTLY = array( 'partly_refunded_order_active' );

	public function test_full_refund_after_cancel_warns(): void {
		[ $oid, $ids ] = $this->paid_order();
		$this->order( $oid )->update_status( 'cancelled' );
		$this->refund( $oid );
		$this->order( $oid )->update_status( 'processing' );
		$this->assert_outcome( $oid, $ids, array( 'conflict', 'conflict' ), self::FULL );
	}

	public function test_full_refund_of_active_order_warns(): void {
		[ $oid, $ids ] = $this->paid_order();
		$this->refund( $oid );
		$this->assertSame( 'refunded', $this->order( $oid )->get_status() );
		$this->assertSame( array( 'cancelled', 'cancelled' ), $this->statuses( $ids ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->assert_outcome( $oid, $ids, array( 'conflict', 'conflict' ), self::FULL );
	}

	/** Parası dönmüş randevu çakışmada "ödendi" görünmez; mağaza yeni saat verirse müşteri yeniden ödemiştir (1.5.1). */
	public function test_conflict_of_a_refunded_order_says_refunded_until_a_time_is_set(): void {
		$states = array(
			'bacs' => 'paid',
			'cod'  => 'on_site',
		);
		foreach ( $states as $method => $state ) {
			[ $oid, $ids ] = $this->paid_order( 1 );
			$this->refund( $oid );
			$o = $this->order( $oid );
			$o->set_payment_method( $method );
			$o->save();
			$this->order( $oid )->update_status( 'processing' );
			$r = $this->row( $ids[0] );
			$this->assertSame( array( 'conflict', 'refunded' ), array( $r->status, $r->paymentState ), $method );
			$this->assertSame( $state, PaymentListener::settleState( $oid ), $method );
		}
	}

	/** Saat, müşteri yeniden ödemeden verildiyse ödeme gelince randevu da "ödendi" olur (1.5.1). */
	public function test_time_set_before_the_new_payment_is_paid_when_it_arrives(): void {
		$starts = array(
			'pending' => '2026-11-19T08:00:00Z',
			'on-hold' => '2026-11-20T08:00:00Z',
		);
		foreach ( $starts as $unpaid => $start ) {
			foreach ( array( 'confirmed', 'completed' ) as $i => $now ) {
				[ $oid, $ids ] = $this->paid_order( 1 );
				$this->refund( $oid );
				$this->order( $oid )->update_status( 'processing' );
				$this->order( $oid )->update_status( $unpaid );
				$this->assertNull( PaymentListener::settleState( $oid ) );
				$this->assertTrue( ReservationRepository::reschedule( $ids[0], ( new \DateTimeImmutable( $start ) )->modify( "+{$i} hour" ), false, false ) );
				ReservationRepository::setStatus( $ids[0], $now );
				$r = $this->row( $ids[0] );
				$this->assertSame( array( $now, 'refunded' ), array( $r->status, $r->paymentState ), 'henüz ödenmedi' );
				$events = count( EventLog::for( $ids[0] ) );

				$this->order( $oid )->update_status( 'processing' );
				$r = $this->row( $ids[0] );
				$this->assertSame( array( $now, 'paid' ), array( $r->status, $r->paymentState ), $unpaid );
				$this->assertCount( $events, EventLog::for( $ids[0] ), 'durum değişmedi: olay ve e-posta yok' );
			}
		}
	}

	/** İade kaydı silinmişse para dönmemiştir: "iade edildi" denmez. */
	public function test_conflict_after_the_refund_record_was_deleted_says_paid(): void {
		[ $oid, $ids ] = $this->paid_order( 1 );
		$this->refund( $oid );
		foreach ( $this->order( $oid )->get_refunds() as $refund ) {
			$refund->delete( true );
		}
		$this->order( $oid )->update_status( 'processing' );
		$r = $this->row( $ids[0] );
		$this->assertSame( array( 'conflict', 'paid' ), array( $r->status, $r->paymentState ) );
	}

	public function test_kept_paid_status_after_full_refund_is_silent(): void {
		add_filter( 'woocommerce_order_fully_refunded_status', '__return_empty_string' );
		[ $oid, $ids ] = $this->paid_order();
		$this->refund( $oid );
		remove_filter( 'woocommerce_order_fully_refunded_status', '__return_empty_string' );
		$this->assertSame( 'processing', $this->order( $oid )->get_status() );
		$this->order( $oid )->update_status( 'completed' );
		$this->assert_outcome( $oid, $ids, array( 'cancelled', 'cancelled' ), array() );
	}

	public function test_past_booking_is_not_reported(): void {
		foreach ( array( 'cancelled', '' ) as $first ) {
			Clock::freeze( new \DateTimeImmutable( '2026-11-16T06:00:00Z' ) );
			$this->conflicts = array();
			[ $oid, $ids ]   = $this->paid_order( 1 );
			if ( $first ) {
				$this->order( $oid )->update_status( $first );
			}
			$this->refund( $oid );
			Clock::freeze( new \DateTimeImmutable( '2026-11-19T07:00:00Z' ) );
			$this->order( $oid )->update_status( 'processing' );
			$this->assert_outcome( $oid, $ids, array( 'cancelled' ), array() );
		}
	}

	public function test_one_refunded_unit_books_nothing_and_warns(): void {
		[ $oid, $ids ] = $this->paid_order();
		$this->order( $oid )->update_status( 'cancelled' );
		$this->refund( $oid, 100.0, 1 );
		$this->order( $oid )->update_status( 'processing' );
		$this->assert_outcome( $oid, $ids, array( 'conflict', 'conflict' ), self::PARTLY );
	}

	/** İkinci satır bir kez yazılamazsa yeniden deneme eksik satırla karar vermez: iki saat de tek uyarıda. */
	public function test_unclear_refund_warns_about_every_time_after_a_passing_db_error(): void {
		[ $oid, $ids ] = $this->paid_order();
		$this->order( $oid )->update_status( 'cancelled' );
		$this->refund( $oid, 100.0, 1 );
		$break = $this->break_event( $ids[1], 'status', 1 );
		$this->order( $oid )->update_status( 'processing' );
		remove_filter( 'query', $break );
		$this->assertSame( 1, $this->broken_events, 'kurgu: hata gerçekten oluştu' );
		PaymentListener::sync( $oid, 1 );
		$this->assert_outcome( $oid, $ids, array( 'conflict', 'conflict' ), self::PARTLY );
		$this->assertSame( $ids, $this->conflicts[0][1] );
	}

	public function test_goodwill_refund_still_gives_all_times_back(): void {
		[ $oid, $ids ] = $this->paid_order();
		$this->order( $oid )->update_status( 'cancelled' );
		$this->refund( $oid, 5.0 );
		$this->order( $oid )->update_status( 'processing' );
		$this->assert_outcome( $oid, $ids, array( 'confirmed', 'confirmed' ), array() );
	}

	public function test_refund_paid_in_parts_is_unclear(): void {
		[ $oid, $ids ] = $this->paid_order();
		$this->order( $oid )->update_status( 'cancelled' );
		$this->refund( $oid, 60.0, 0, true );
		$this->refund( $oid, 40.0, 0, true );
		$this->order( $oid )->update_status( 'processing' );
		$this->assert_outcome( $oid, $ids, array( 'conflict', 'conflict' ), self::PARTLY );
	}

	public function test_refund_of_the_hour_the_shop_cancelled_is_not_counted_twice(): void {
		[ $oid, $ids ] = $this->paid_order( 3 );
		$this->assertTrue( ReservationRepository::release( $ids[1], 'cancelled', array( 'reason' => 'admin' ) ) );
		$this->refund( $oid, 100.0, 1 );
		$this->order( $oid )->update_status( 'cancelled' );
		$this->order( $oid )->update_status( 'processing' );
		$this->assert_outcome( $oid, $ids, array( 'confirmed', 'cancelled', 'confirmed' ), array() );
	}

	public function test_refunded_then_pending_then_paid_warns(): void {
		[ $oid, $ids ] = $this->paid_order();
		$this->refund( $oid );
		$this->order( $oid )->update_status( 'pending' );
		$this->assertNotSame( '', (string) $this->order( $oid )->get_meta( PaymentListener::META_REOPENED ) );
		$this->assertSame( array(), $this->conflicts, 'henüz ödenmedi' );
		$this->order( $oid )->update_status( 'processing' );
		$this->assert_outcome( $oid, $ids, array( 'conflict', 'conflict' ), self::FULL );
	}

	public function test_reopened_mark_goes_when_the_order_is_cancelled_instead(): void {
		[ $oid ] = $this->paid_order();
		$this->refund( $oid );
		$this->order( $oid )->update_status( 'pending' );
		$this->order( $oid )->update_status( 'cancelled' );
		$this->assertSame( '', (string) $this->order( $oid )->get_meta( PaymentListener::META_REOPENED ) );
		$this->assertSame( array(), $this->conflicts );
	}

	public function test_expired_row_of_a_refunded_order_is_not_booked(): void {
		[ $oid, $ids ] = $this->booked_order( 'temzilo_card', 'held', 'pending', '+45 minutes', array( self::SLOT ) );
		$this->assertTrue( ReservationRepository::release( $ids[0], 'expired' ) );
		$this->refund( $oid );
		$this->order( $oid )->update_status( 'processing' );
		$this->assert_outcome( $oid, $ids, array( 'conflict' ), self::FULL );
	}

	public function test_plain_product_refund_without_line_is_unclear(): void {
		[ $oid, $ids ] = $this->paid_order( 1, null, 100.0 );
		$this->order( $oid )->update_status( 'cancelled' );
		$this->refund( $oid, 100.0 );
		$this->order( $oid )->update_status( 'processing' );
		$this->assert_outcome( $oid, $ids, array( 'conflict' ), self::PARTLY );
	}

	public function test_fixed_price_line_refunded_is_settled(): void {
		[ $oid, $ids ] = $this->paid_order( 2, 1, 50.0 );
		$this->order( $oid )->update_status( 'cancelled' );
		$this->refund( $oid, 100.0, 1 );
		$this->order( $oid )->update_status( 'processing' );
		$this->assert_outcome( $oid, $ids, array( 'cancelled', 'cancelled' ), array() );
	}

	/** Çakışma siparişle kapandı, sonra para tamamen iade edildi: tam iade kuralı önce gelir. */
	public function test_full_refund_wins_over_the_earlier_conflict(): void {
		[ $oid, $ids ] = $this->paid_order( 1 );
		$this->into_conflict( $ids[0], 'superseded_paid' );
		$this->order( $oid )->update_status( 'cancelled' );
		$this->refund( $oid );
		$this->order( $oid )->update_status( 'processing' );
		$this->assert_outcome( $oid, $ids, array( 'conflict' ), self::FULL );
	}

	// ------------------------------------------------- yeniden iade, ücretsiz sipariş, büyütülmüş toplam (1.5.2)

	/** İkinci iadede kalan tutar 0'dır: WC `woocommerce_order_fully_refunded` tetiklemez, durum değişimi yeter. */
	public function test_order_refunded_again_closes_its_conflict(): void {
		[ $oid, $ids ] = $this->paid_order( 1 );
		$this->refund( $oid );
		$this->order( $oid )->update_status( 'processing' );
		$this->assertSame( array( 'conflict' ), $this->statuses( $ids ) );
		$this->sent = array();
		$this->order( $oid )->update_status( 'refunded' );
		$r = $this->row( $ids[0] );
		$this->assertSame( array( 'cancelled', 'refunded' ), array( $r->status, $r->paymentState ) );
		$this->assertSame( 'refunded', $this->last_reason( $ids[0] ) );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_cancelled' ), 'sipariş iptalindeki gibi tek e-posta' );
	}

	public function test_order_refunded_again_frees_the_time_that_was_set(): void {
		[ $oid, $ids ] = $this->paid_order( 1 );
		$this->refund( $oid );
		$this->order( $oid )->update_status( 'processing' );
		$this->assertTrue( ReservationRepository::reschedule( $ids[0], new \DateTimeImmutable( '2026-11-19T08:00:00Z' ), false, false, null, 'admin', null, 'paid' ) );
		$this->assertGreaterThan( 0, $this->units( $ids[0] ) );
		$this->order( $oid )->update_status( 'refunded' );
		$r = $this->row( $ids[0] );
		$this->assertSame( array( 'cancelled', 'refunded' ), array( $r->status, $r->paymentState ) );
		$this->assertSame( 0, $this->units( $ids[0] ) );
	}

	/** Elle "iade edildi": WC iade kaydını önce kendisi oluşturur, satır bir kez kapanır (tek olay, tek müşteri e-postası). */
	public function test_status_set_to_refunded_by_hand_cancels_once(): void {
		[ $oid, $ids ] = $this->paid_order();
		$this->order( $oid )->update_status( 'refunded' );
		$this->assertSame( array( 'cancelled', 'cancelled' ), $this->statuses( $ids ) );
		foreach ( $ids as $id ) {
			$this->assertCount( 1, array_filter( EventLog::for( $id ), static fn( array $e ): bool => 'status' === $e['type'] && 'cancelled' === $e['data']['to'] ) );
		}
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_cancelled' ) );
	}

	/**
	 * Ücretsiz sipariş (%100 kupon): onaylı, `free` randevu.
	 *
	 * @return array{0:int,1:list<int>}
	 */
	private function free_order(): array {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'free', null, array( self::SLOT ) );
		$o             = $this->order( $oid );
		$o->set_total( '0' );
		$o->save();
		$this->order( $oid )->update_status( 'processing' );
		$this->assertSame( 'free', $this->row( $ids[0] )->paymentState );
		return array( $oid, $ids );
	}

	/** Ücretsiz siparişte iade edilecek tutar yoktur: WC tam iade kancasını hiç tetiklemez. */
	public function test_free_order_set_to_refunded_cancels_its_booking(): void {
		[ $oid, $ids ] = $this->free_order();
		$this->order( $oid )->update_status( 'refunded' );
		$this->assertSame( array( 'cancelled' ), $this->statuses( $ids ) );
		$this->assertSame( 0, $this->units( $ids[0] ) );
	}

	/** Para hiç alınmadı: ne "ödendi" ne "iade edildi". */
	public function test_free_order_stays_free_when_it_becomes_active_again(): void {
		foreach ( array(
			'cancelled' => 'confirmed',
			'refunded'  => 'conflict',
		) as $closed => $status ) {
			[ $oid, $ids ] = $this->free_order();
			$this->order( $oid )->update_status( $closed );
			$this->order( $oid )->update_status( 'processing' );
			$r = $this->row( $ids[0] );
			$this->assertSame( array( $status, 'free' ), array( $r->status, $r->paymentState ), $closed );
			$this->assertSame( 'free', PaymentListener::settleState( $oid ) );
			ReservationRepository::release( $ids[0], 'cancelled', array( 'reason' => 'admin' ) );
		}
	}

	/** İadeden sonra toplam büyütüldü: kalan tutar 0 değil ama randevunun parası dönmüş durumda. */
	public function test_refunded_order_with_a_raised_total_says_refunded(): void {
		[ $oid, $ids ] = $this->paid_order( 1 );
		$this->refund( $oid );
		$o = $this->order( $oid );
		$o->set_total( '150' );
		$o->save();
		$this->order( $oid )->update_status( 'processing' );
		$r = $this->row( $ids[0] );
		$this->assertSame( array( 'conflict', 'refunded' ), array( $r->status, $r->paymentState ) );

		// Siparişle birlikte kapanıp yeniden açılınca da aynı.
		$this->order( $oid )->update_status( 'cancelled' );
		$this->order( $oid )->update_status( 'processing' );
		$r = $this->row( $ids[0] );
		$this->assertSame( array( 'conflict', 'refunded' ), array( $r->status, $r->paymentState ) );
	}
}
