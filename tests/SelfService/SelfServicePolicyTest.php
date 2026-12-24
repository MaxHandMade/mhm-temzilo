<?php
/**
 * Müşteri kendi kendine hizmet politikası testleri (1.3.0, spec §3.2.2).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\SelfService;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\SelfService\Policy;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test yardımcıları özel tabloları doğrudan yazar.

class SelfServicePolicyTest extends TemziloTestCase {

	private const START = '2026-12-20 10:00:00';

	public function tear_down(): void {
		remove_all_filters( 'mhmtemzilo_self_service_allowed' );
		Clock::freeze( null );
		parent::tear_down();
	}

	private static function utc( string $s ): \DateTimeImmutable {
		return new \DateTimeImmutable( $s, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Randevulu ürün.
	 *
	 * @param array<string,string> $meta Ek meta.
	 */
	private function product( array $meta = array() ): \WC_Product_Simple {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Danışmanlık' );
		$p->set_regular_price( '100' );
		$p->update_meta_data( '_mhmappt_enabled', 'yes' );
		$p->update_meta_data( '_mhmappt_duration', '60' );
		foreach ( $meta as $k => $v ) {
			$p->update_meta_data( $k, $v );
		}
		$p->save();
		return $p;
	}

	/**
	 * Onaylı rezervasyon.
	 *
	 * @param int                 $product_id Ürün.
	 * @param array<string,mixed> $over       Ezmeler.
	 */
	private function reservation( int $product_id, array $over = array() ): \MhmTemzilo\Reservation\Reservation {
		static $seq = 600;
		++$seq;
		$res = ReservationRepository::claim(
			array_merge(
				array(
					'product_id'      => $product_id,
					'variation_id'    => 0,
					'order_id'        => $seq,
					'order_item_id'   => 1,
					'calendars'       => array( 1 ),
					'slots'           => array( self::utc( self::START ) ),
					'duration'        => 60,
					'buffer'          => 0,
					'status'          => 'confirmed',
					'payment_state'   => 'paid',
					'hold_expires_at' => null,
					'customer'        => array(
						'name'  => 'Ayşe Test',
						'email' => 'ayse@example.test',
						'phone' => '5550000000',
					),
					'location'        => 'Atölye',
				),
				$over
			)
		);
		$r   = ReservationRepository::find( (int) $res[0] );
		$this->assertNotNull( $r );
		return $r;
	}

	private function set_status( int $id, string $status ): \MhmTemzilo\Reservation\Reservation {
		global $wpdb;
		$wpdb->update( Schema::table( 'reservations' ), array( 'status' => $status ), array( 'id' => $id ) );
		return ReservationRepository::find( $id );
	}

	private function order( string $status = 'processing' ): \WC_Order {
		$o = wc_create_order();
		$o->set_status( $status );
		$o->save();
		return $o;
	}

	private function on( array $extra = array() ): void {
		Rules::save(
			array_merge(
				array(
					'selfServiceOn'          => true,
					'selfCancelOn'           => true,
					'cancelCutoffHours'      => 24,
					'rescheduleCutoffHours'  => 24,
					'maxCustomerReschedules' => 1,
				),
				$extra
			)
		);
	}

	public function test_off_by_default_and_product_override_both_ways(): void {
		$p = $this->product();
		$r = $this->reservation( $p->get_id() );
		$o = $this->order();
		Clock::freeze( self::utc( '2026-12-01 00:00:00' ) );
		Rules::save( array( 'selfServiceOn' => false ) );
		$this->assertSame( 'disabled', Policy::decide( $r, Policy::CANCEL, $o )->reason );

		$yes = $this->product( array( '_mhmappt_self_service' => 'yes' ) );
		$r2  = $this->reservation( $yes->get_id(), array( 'slots' => array( self::utc( '2026-12-22 10:00:00' ) ) ) );
		Rules::save(
			array(
				'selfServiceOn' => false,
				'selfCancelOn'  => true,
			)
		);
		$this->assertTrue( Policy::decide( $r2, Policy::CANCEL, $o )->allowed );

		$this->on();
		$no = $this->product( array( '_mhmappt_self_service' => 'no' ) );
		$r3 = $this->reservation( $no->get_id(), array( 'slots' => array( self::utc( '2026-12-23 10:00:00' ) ) ) );
		$this->assertFalse( Policy::decide( $r3, Policy::CANCEL, $o )->allowed );
		$this->assertTrue( Policy::decide( $r, Policy::CANCEL, $o )->allowed );
	}

	public function test_cutoff_boundary(): void {
		$this->on();
		$r        = $this->reservation( $this->product()->get_id() );
		$o        = $this->order();
		$deadline = self::utc( '2026-12-19 10:00:00' );
		Clock::freeze( $deadline );
		$d = Policy::decide( $r, Policy::CANCEL, $o );
		$this->assertTrue( $d->allowed );
		$this->assertEquals( $deadline, $d->deadline );
		$this->assertTrue( Policy::decide( $r, Policy::RESCHEDULE, $o )->allowed );
		Clock::freeze( $deadline->modify( '+1 second' ) );
		$d = Policy::decide( $r, Policy::CANCEL, $o );
		$this->assertSame( 'past_cutoff', $d->reason );
		$this->assertEquals( $deadline, $d->deadline );
		$this->assertSame( 'past_cutoff', Policy::decide( $r, Policy::RESCHEDULE, $o )->reason );
	}

	public function test_cancel_toggle_off(): void {
		$this->on( array( 'selfCancelOn' => false ) );
		$r = $this->reservation( $this->product()->get_id() );
		Clock::freeze( self::utc( '2026-12-01 00:00:00' ) );
		$this->assertSame( 'disabled', Policy::decide( $r, Policy::CANCEL, $this->order() )->reason );
		$this->assertTrue( Policy::decide( $r, Policy::RESCHEDULE, $this->order() )->allowed );
	}

	public function test_status_order_and_anonymised_gates(): void {
		$this->on();
		Clock::freeze( self::utc( '2026-12-01 00:00:00' ) );
		$pid = $this->product()->get_id();
		$o   = $this->order();
		foreach ( array( 'held', 'conflict', 'completed' ) as $i => $st ) {
			$r = $this->set_status( $this->reservation( $pid, array( 'slots' => array( self::utc( '2026-12-2' . $i . ' 10:00:00' ) ) ) )->id, $st );
			$this->assertSame( 'not_confirmed', Policy::decide( $r, Policy::CANCEL, $o )->reason, $st );
			$this->assertFalse( Policy::decide( $r, Policy::RESCHEDULE, $o )->allowed, $st );
		}
		$r = $this->reservation( $pid, array( 'slots' => array( self::utc( '2026-12-25 10:00:00' ) ) ) );
		$this->assertSame( 'no_order', Policy::decide( $r, Policy::CANCEL, null )->reason );
		foreach ( array( 'cancelled', 'refunded', 'failed' ) as $st ) {
			$this->assertSame( 'disabled', Policy::decide( $r, Policy::CANCEL, $this->order( $st ) )->reason, $st );
		}
		$this->assertTrue( Policy::decide( $r, Policy::CANCEL, $o )->allowed );
		\MhmTemzilo\Privacy\Anonymiser::reservations( array( $r->id ) );
		$this->assertSame( 'disabled', Policy::decide( ReservationRepository::find( $r->id ), Policy::CANCEL, $o )->reason );
	}

	public function test_admin_move_counts_only_when_ticked(): void {
		$this->on( array( 'maxCustomerReschedules' => 1 ) );
		Clock::freeze( self::utc( '2026-12-01 00:00:00' ) );
		$r = $this->reservation( $this->product()->get_id() );
		$o = $this->order();
		ReservationRepository::reschedule( $r->id, self::utc( '2026-12-21 10:00:00' ), false, false );
		$this->assertSame( 0, Policy::customerChanges( $r->id ), 'mağazanın kendi taşıması müşterinin hakkını yemez' );
		$this->assertTrue( Policy::decide( ReservationRepository::find( $r->id ), Policy::RESCHEDULE, $o )->allowed );
		ReservationRepository::reschedule( $r->id, self::utc( '2026-12-22 10:00:00' ), true, false );
		$this->assertSame( 1, Policy::customerChanges( $r->id ), 'müşteri istedi: hak düşer' );
		$this->assertSame( 'changes_used', Policy::decide( ReservationRepository::find( $r->id ), Policy::RESCHEDULE, $o )->reason );
		$this->assertTrue( Policy::decide( ReservationRepository::find( $r->id ), Policy::CANCEL, $o )->allowed );
	}

	public function test_only_customer_changes_count_and_limit(): void {
		$this->on();
		Clock::freeze( self::utc( '2026-12-01 00:00:00' ) );
		$r = $this->reservation( $this->product()->get_id() );
		$o = $this->order();
		ReservationRepository::reschedule( $r->id, self::utc( '2026-12-21 10:00:00' ), false, false );
		$this->assertSame( 0, Policy::customerChanges( $r->id ) );
		$this->assertTrue( Policy::decide( ReservationRepository::find( $r->id ), Policy::RESCHEDULE, $o )->allowed );
		ReservationRepository::reschedule( $r->id, self::utc( '2026-12-22 10:00:00' ), true, false, null, 'customer' );
		$this->assertSame( 1, Policy::customerChanges( $r->id ) );
		$this->assertSame( 'changes_used', Policy::decide( ReservationRepository::find( $r->id ), Policy::RESCHEDULE, $o )->reason );
		$this->assertTrue( Policy::decide( ReservationRepository::find( $r->id ), Policy::CANCEL, $o )->allowed );
	}

	public function test_max_zero_is_changes_used(): void {
		$this->on( array( 'maxCustomerReschedules' => 0 ) );
		Clock::freeze( self::utc( '2026-12-01 00:00:00' ) );
		$r = $this->reservation( $this->product()->get_id() );
		$this->assertSame( 'changes_used', Policy::decide( $r, Policy::RESCHEDULE, $this->order() )->reason );
	}

	public function test_product_unavailable_and_changed_keep_cancel(): void {
		$this->on();
		Clock::freeze( self::utc( '2026-12-01 00:00:00' ) );
		$p = $this->product();
		$r = $this->reservation( $p->get_id() );
		$o = $this->order();

		$p->update_meta_data( '_mhmappt_duration', '30' );
		$p->save();
		$this->assertSame( 'product_changed', Policy::decide( $r, Policy::RESCHEDULE, $o )->reason );
		$this->assertTrue( Policy::decide( $r, Policy::CANCEL, $o )->allowed );

		$p->update_meta_data( '_mhmappt_enabled', 'no' );
		$p->save();
		$this->assertSame( 'product_unavailable', Policy::decide( $r, Policy::RESCHEDULE, $o )->reason );
		$this->assertTrue( Policy::decide( $r, Policy::CANCEL, $o )->allowed );
	}

	public function test_filter_only_narrows(): void {
		$this->on();
		Clock::freeze( self::utc( '2026-12-01 00:00:00' ) );
		$pid = $this->product()->get_id();
		$o   = $this->order();
		$r   = $this->reservation( $pid );
		add_filter( 'mhmtemzilo_self_service_allowed', '__return_true' );
		$held = $this->set_status( $this->reservation( $pid, array( 'slots' => array( self::utc( '2026-12-26 10:00:00' ) ) ) )->id, 'held' );
		$this->assertFalse( Policy::decide( $held, Policy::CANCEL, $o )->allowed );
		$this->assertTrue( Policy::decide( $r, Policy::CANCEL, $o )->allowed );
		remove_all_filters( 'mhmtemzilo_self_service_allowed' );
		add_filter( 'mhmtemzilo_self_service_allowed', '__return_false' );
		$this->assertFalse( Policy::decide( $r, Policy::CANCEL, $o )->allowed );
	}

	public function test_any_allowed(): void {
		$this->on();
		Clock::freeze( self::utc( '2026-12-01 00:00:00' ) );
		$o = $this->order();
		$this->reservation( $this->product()->get_id(), array( 'order_id' => $o->get_id() ) );
		$this->assertTrue( Policy::anyAllowed( $o ) );
		Clock::freeze( self::utc( '2026-12-20 09:00:00' ) );
		$this->assertFalse( Policy::anyAllowed( $o ) );
	}

	/**
	 * Randevuya kapatılan ürün kendi müşteri kurallarını korur; silinen üründe genel kurallar geçer.
	 */
	public function test_closed_product_keeps_its_own_customer_rules(): void {
		Rules::save(
			array(
				'selfServiceOn'     => true,
				'selfCancelOn'      => true,
				'cancelCutoffHours' => 1,
			)
		);
		Clock::freeze( self::utc( '2026-12-19 10:00:00' ) ); // 24 saat önce.
		$o = wc_create_order();

		$no = $this->product( array( '_mhmappt_self_service' => 'no' ) );
		$r1 = $this->reservation( $no->get_id(), array( 'order_id' => $o->get_id() ) );
		$no->update_meta_data( '_mhmappt_enabled', 'no' );
		$no->save();
		$this->assertSame( 'disabled', Policy::decide( $r1, Policy::CANCEL, $o )->reason );
		$this->assertFalse( Policy::canManage( $r1, $o ) );

		$late = $this->product( array( '_mhmappt_cancel_cutoff_hours' => '48' ) );
		$r2   = $this->reservation(
			$late->get_id(),
			array(
				'order_id' => $o->get_id(),
				'slots'    => array( self::utc( '2026-12-20 12:00:00' ) ),
			)
		);
		$late->update_meta_data( '_mhmappt_enabled', 'no' );
		$late->save();
		$this->assertSame( 'past_cutoff', Policy::decide( $r2, Policy::CANCEL, $o )->reason, 'ürünün 48 saati geçerli' );
		$late->delete( true );
		$this->assertTrue( Policy::decide( $r2, Policy::CANCEL, $o )->allowed, 'silinen ürün: genel kural (1 saat)' );
	}
}
