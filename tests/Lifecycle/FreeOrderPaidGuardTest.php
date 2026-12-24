<?php
/**
 * `free` ödeme durumu (1.3.0 spec §3.1.3, K-11): ücretsiz sipariş "ödenmiş" gibi korunur, etiketi "Free" olur.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Lifecycle;

use MhmTemzilo\Admin\Csv;
use MhmTemzilo\Notify\Format;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class FreeOrderPaidGuardTest extends TemziloTestCase {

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

	/**
	 * `confirmed/free` satır `confirmed/paid` gibi asla supersede edilmez (final review F13): yeniden kullanılır.
	 */
	public function test_free_row_not_superseded_by_claim_order(): void {
		[ $oid, $ids, $pid ] = $this->booked_order( 'bacs', 'confirmed', 'free', null );

		$out = ReservationRepository::claimForCheckoutDraft(
			$oid,
			array(
				'product_id'      => $pid,
				'calendars'       => array( 1 ),
				'slots'           => array( new \DateTimeImmutable( '2026-11-17T08:00:00Z' ) ),
				'duration'        => 30,
				'buffer'          => 0,
				'status'          => 'confirmed',
				'payment_state'   => 'free',
				'hold_expires_at' => null,
			),
			static fn( array $slots ): array => self::offered( $slots )
		);

		$this->assertTrue( $out['reused'] );
		$this->assertSame( $ids, $out['ids'] );
		$this->assertSame( 'confirmed', $this->row( $ids[0] )->status );
		$this->assertSame( 'free', $this->row( $ids[0] )->paymentState );
	}

	/**
	 * Ödenmemiş tutmanın yönetici iptalinden sonra gelen "ödendi" çakışma sayılır; `free` ödenmiş sayılır → sayılmaz.
	 */
	public function test_free_counts_as_paid_in_cancelled_while_unpaid(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'held', 'free', '+24 hours' );
		$this->assertTrue( ReservationRepository::setStatus( $ids[0], 'cancelled', null, array( 'reason' => 'admin' ) ) );
		$this->assertSame( 'free', $this->row( $ids[0] )->paymentState );

		$this->order( $oid )->update_status( 'processing' );

		$this->assertSame( array(), $this->conflicts, 'ücretsiz satır için yönetici-iptali çakışması yok' );
	}

	public function test_free_label_in_email_and_csv(): void {
		$this->assertSame( 'Free', Format::paymentLabel( 'free' ) );
		$this->assertSame( 'Free', Csv::paymentLabel( 'free' ) );
	}
}
