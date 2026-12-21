<?php
/**
 * Yönetici iptalinden sonra iade yönlendirmesi: sipariş notu ve ayrıntı yanıtındaki `refund_hint` (1.4.0).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Admin;

use MhmTemzilo\Reservation\ReservationRepository;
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

	/**
	 * İki hizmetli siparişte ikisi de iptal: yalnız birinin kalemi iade edilince ötekinin ipucu kalır, yoksa ikinci iade unutulur.
	 */
	public function test_a_refund_of_another_line_does_not_hide_the_hint(): void {
		$order = wc_create_order();
		$this->assertInstanceOf( \WC_Order::class, $order );
		$items = array();
		$ids   = array();
		foreach ( array( '2026-11-17T07:00:00Z', '2026-11-18T07:00:00Z' ) as $slot ) {
			$pid  = $this->bookable();
			$item = new \WC_Order_Item_Product();
			$item->set_product_id( $pid );
			$item->set_quantity( 1 );
			$item->set_subtotal( '50' );
			$item->set_total( '50' );
			$order->add_item( $item );
			$order->set_total( (string) ( 50 * ( count( $items ) + 1 ) ) );
			$order->save();
			$items[] = $item->get_id();
			$ids[]   = ReservationRepository::claim(
				array(
					'product_id'    => $pid,
					'order_id'      => $order->get_id(),
					'order_item_id' => $item->get_id(),
					'slots'         => array( new \DateTimeImmutable( $slot ) ),
					'duration'      => 30,
					'status'        => 'confirmed',
					'payment_state' => 'paid',
				)
			)[0];
		}
		$this->cancel( $ids[0] );
		$this->cancel( $ids[1] );

		$refund = wc_create_refund(
			array(
				'order_id'     => $order->get_id(),
				'amount'       => '50',
				'date_created' => '2026-11-16T06:05:00+00:00',
				'line_items'   => array(
					$items[0] => array(
						'qty'          => 1,
						'refund_total' => 50,
					),
				),
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$this->assertNull( $this->detail( $ids[0] )['refund_hint'], 'iade edilen randevu' );
		$this->assertStringContainsString( self::PAID, $this->detail( $ids[1] )['refund_hint']['text'] ?? '', 'iade edilmeyen randevu' );

		// Kalem belirtmeyen iade hangi randevuya ait bilinemez: çift iade önermemek için ikisi de susar.
		$this->refund( $order->get_id(), 1.0, '2026-11-16T06:06:00+00:00' );
		$this->assertNull( $this->detail( $ids[1] )['refund_hint'] );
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
