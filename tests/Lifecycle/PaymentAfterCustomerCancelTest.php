<?php
/**
 * Task 10 savunması (spec §3.2.2): müşteri ödemeden önce iptal ettiği randevunun siparişi sonradan ödenirse saat geri alınmaz.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Lifecycle;

use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class PaymentAfterCustomerCancelTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
	}

	public function tear_down(): void {
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	public function test_late_payment_after_customer_cancel_goes_conflict(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours', array( '2026-11-18T07:00:00Z' ) );
		$this->order( $oid )->update_status( 'on-hold' );
		ReservationRepository::release( $ids[0], 'cancelled', array( 'reason' => 'customer' ) );

		$this->order( $oid )->update_status( 'processing' ); // Havale geldi.
		$this->assertCount( 1, $this->conflicts, 'ödenmemiş tutmayı müşteri iptal etti: çakışma' );
		$this->assertSame( array( $ids[0] ), $this->conflicts[0][1] );
		$this->assertSame( 'cancelled', $this->row( $ids[0] )->status, 'saat geri alınmaz' );
		$this->assertSame( 0, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE reservation_id = %d', \MhmTemzilo\Db\Schema::table( 'occupancy' ), $ids[0] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test.
	}

	public function test_customer_cancel_of_paid_booking_is_not_conflict(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours', array( '2026-11-18T07:00:00Z' ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->assertSame( array(), $this->conflicts );
		ReservationRepository::release( $ids[0], 'cancelled', array( 'reason' => 'customer' ) );
		\MhmTemzilo\Lifecycle\PaymentListener::onPaid( $oid );
		$this->assertSame( array(), $this->conflicts, 'ödenmiş randevunun müşteri iptali çakışma sayılmaz' );
	}

	public function test_late_payment_note_does_not_blame_an_administrator(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours', array( '2026-11-18T07:00:00Z' ) );
		$this->order( $oid )->update_status( 'on-hold' );
		ReservationRepository::release( $ids[0], 'cancelled', array( 'reason' => 'customer' ) );
		$this->order( $oid )->update_status( 'processing' );
		$notes = implode( "\n", $this->notes( $oid ) );
		$this->assertStringContainsString( 'payment arrived for a booking that was cancelled before the payment arrived', $notes );
		$this->assertStringNotContainsString( 'by an administrator', $notes );
		$this->assertSame( 'admin_cancelled_paid', $this->conflicts[0][2], 'neden kodu aynı' );
	}
}
