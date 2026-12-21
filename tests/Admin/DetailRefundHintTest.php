<?php
/**
 * Yönetici iptalinden sonra iade yönlendirmesi: sipariş notu ve ayrıntı yanıtındaki `refund_hint` (1.4.0).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Admin;

use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class DetailRefundHintTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;

	private const NS   = '/mhmtemzilo/v1/admin';
	private const PAID = 'The customer paid for this booking. Refund it in WooCommerce if your policy allows it.';

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	/**
	 * Ayrıntı yanıtı.
	 *
	 * @param int $id Rezervasyon.
	 * @return array<string,mixed>
	 */
	private function detail( int $id ): array {
		$res = rest_do_request( new \WP_REST_Request( 'GET', self::NS . '/appointments/' . $id ) );
		$this->assertSame( 200, $res->get_status() );
		$data = (array) json_decode( (string) wp_json_encode( $res->get_data() ), true );
		$this->assertArrayHasKey( 'refund_hint', $data );
		return $data;
	}

	/**
	 * Yöneticinin iptali; dönen yanıt ayrıntı biçimindedir.
	 *
	 * @param int $id Rezervasyon.
	 * @return array<string,mixed>
	 */
	private function cancel( int $id ): array {
		$req = new \WP_REST_Request( 'POST', self::NS . '/appointments/' . $id . '/status' );
		$req->set_param( 'status', 'cancelled' );
		$res = rest_do_request( $req );
		$this->assertSame( 200, $res->get_status() );
		return (array) json_decode( (string) wp_json_encode( $res->get_data() ), true );
	}

	private function notes( int $order_id ): string {
		return implode( "\n", array_map( static fn( $n ): string => (string) $n->content, wc_get_order_notes( array( 'order_id' => $order_id ) ) ) );
	}

	private function refund( int $order_id, float $amount, string $date ): void {
		$refund = wc_create_refund(
			array(
				'order_id'     => $order_id,
				'amount'       => (string) $amount,
				'date_created' => $date,
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
	}

	public function test_hint_appears_only_after_a_paid_booking_is_cancelled(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null );
		$this->assertNull( $this->detail( $ids[0] )['refund_hint'], 'etkin randevuda ipucu yok' );

		$this->assertSame( self::PAID, $this->cancel( $ids[0] )['refund_hint']['text'], 'iptal yanıtı ipucunu hemen taşır' );
		$this->assertSame( self::PAID, $this->detail( $ids[0] )['refund_hint']['text'] );
		$notes = $this->notes( $oid );
		$this->assertStringContainsString( 'The time slot is free again. ' . self::PAID, $notes );
		$this->assertSame( array(), wc_get_order( $oid )->get_refunds(), 'eklenti iade oluşturmaz' );
	}

	public function test_on_site_booking_is_never_told_to_refund(): void {
		[ $oid, $ids ] = $this->booked_order( 'cod', 'confirmed', 'on_site', null );
		$this->assertNull( $this->cancel( $ids[0] )['refund_hint'] );
		$notes = $this->notes( $oid );
		$this->assertStringContainsString( 'The time slot is free again. No payment will be collected on site.', $notes );
		$this->assertStringNotContainsStringIgnoringCase( 'refund', $notes );
	}

	public function test_hint_disappears_once_the_shop_refunds(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null );
		$this->cancel( $ids[0] ); // Donuk saat: 2026-11-16 06:00Z.
		$this->refund( $oid, 1.0, '2026-11-16T06:05:00+00:00' );
		$this->assertNull( $this->detail( $ids[0] )['refund_hint'] );
	}

	public function test_an_earlier_refund_does_not_hide_the_hint(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null );
		$this->refund( $oid, 1.0, '2026-11-15T06:00:00+00:00' );
		$this->assertSame( self::PAID, $this->cancel( $ids[0] )['refund_hint']['text'] );
	}

	public function test_no_hint_when_nothing_is_left_to_refund(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'confirmed', 'paid', null );
		$this->cancel( $ids[0] );
		$order = wc_get_order( $oid );
		$order->set_total( '0' );
		$order->save();
		$this->assertNull( $this->detail( $ids[0] )['refund_hint'] );
	}
}
