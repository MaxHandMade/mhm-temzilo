<?php
/**
 * Kupon akışı karakterizasyon testleri (1.3.0 spec §3.1.2, C1–C4): Woo kuponu randevulu satırla nasıl davranır.
 *
 * Kod değişikliği beklenmez; testler bugünkü davranışı kayda geçirir.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Checkout;

use MhmTemzilo\Admin\Csv;
use MhmTemzilo\Notify\Format;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Support\Fresh;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\TestCardGateway;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class CouponFlowTest extends TemziloTestCase {

	use CheckoutFixtures;

	private const T10 = '2026-11-17T07:00:00Z'; // Salı 10:00 İstanbul.
	private const T11 = '2026-11-17T07:30:00Z';
	private const T12 = '2026-11-17T08:00:00Z';

	/**
	 * Test öncesi ağ geçidi nesneleri (testler birbirine ağ geçidi sızdırmaz).
	 *
	 * @var array<int|string,mixed>
	 */
	private array $gateways_before = array();

	public function set_up(): void {
		parent::set_up();
		$this->gateways_before = WC()->payment_gateways()->payment_gateways;
		$this->set_up_checkout();
	}

	public function tear_down(): void {
		try {
			$this->tear_down_checkout();
		} finally {
			WC()->payment_gateways()->payment_gateways = $this->gateways_before;
			parent::tear_down();
		}
	}

	/**
	 * Kupon oluşturur ve sepete uygular.
	 *
	 * @param string $code   Kupon kodu.
	 * @param string $type   percent|fixed_product|fixed_cart.
	 * @param string $amount Tutar.
	 */
	private function apply_coupon( string $code, string $type, string $amount ): void {
		$c = new \WC_Coupon();
		$c->set_code( $code );
		$c->set_discount_type( $type );
		$c->set_amount( $amount );
		$c->save();
		$this->assertTrue( WC()->cart->apply_coupon( $code ), 'kupon uygulandı' );
		WC()->cart->calculate_totals();
	}

	/**
	 * Slot başı fiyatlı (100), 5 saate kadar randevulu ürün sepete `qty` adetle eklenir.
	 *
	 * @param int $qty Adet.
	 */
	private function per_slot_cart( int $qty ): int {
		$pid = $this->bookable(
			array(
				'_mhmappt_pricing'   => 'per_slot',
				'_mhmappt_max_slots' => '5',
			)
		);
		$this->assertIsString( WC()->cart->add_to_cart( $pid, $qty ) );
		return $pid;
	}

	/**
	 * Başarılı ödeme yanıtından sipariş kimliği.
	 *
	 * @param \WP_REST_Response $res Yanıt.
	 */
	private function order_id( \WP_REST_Response $res ): int {
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		return (int) $res->get_data()['order_id'];
	}

	/**
	 * Siparişin rezervasyonları.
	 *
	 * @param int $oid Sipariş.
	 * @return list<Reservation>
	 */
	private function res( int $oid ): array {
		return ReservationRepository::forOrder( $oid, false );
	}

	/**
	 * Rezervasyon durumları.
	 *
	 * @param Reservation[] $rows Satırlar.
	 * @return list<string>
	 */
	private static function statuses( array $rows ): array {
		return array_map( static fn( Reservation $r ): string => $r->status, $rows );
	}

	/**
	 * C1: %20 sepet kuponu, slot başı fiyat, 3 saat → toplam 3 × 100 × 0,8; üç satır tutulur.
	 */
	public function test_c1_percent_cart_coupon_three_slots(): void {
		$this->per_slot_cart( 3 );
		$this->apply_coupon( 'c1-yuzde20', 'percent', '20' );

		$oid = $this->order_id( $this->checkout( array( self::T10, self::T11, self::T12 ), TestCardGateway::ID ) );

		$order = Fresh::order( $oid );
		$this->assertNotNull( $order );
		$this->assertEqualsWithDelta( 240.0, (float) $order->get_total(), 0.001, '3 × 100 × 0,8' );
		$this->assertEqualsWithDelta( 60.0, (float) $order->get_discount_total(), 0.001 );
		$this->assertSame( array( 'held', 'held', 'held' ), self::statuses( $this->res( $oid ) ) );
	}

	/**
	 * C2: `fixed_product` kupon adet başına uygulanır (Woo kuralı): 3 saatlik satırda indirim × 3.
	 */
	public function test_c2_fixed_product_coupon_applies_per_quantity(): void {
		$this->per_slot_cart( 3 );
		$this->apply_coupon( 'c2-sabit10', 'fixed_product', '10' );

		$oid = $this->order_id( $this->checkout( array( self::T10, self::T11, self::T12 ), TestCardGateway::ID ) );

		$order = Fresh::order( $oid );
		$this->assertNotNull( $order );
		$this->assertEqualsWithDelta( 30.0, (float) $order->get_discount_total(), 0.001, '10 × 3 saat' );
		$this->assertEqualsWithDelta( 270.0, (float) $order->get_total(), 0.001 );
		$this->assertSame( array( 'held', 'held', 'held' ), self::statuses( $this->res( $oid ) ) );
	}

	/**
	 * C3: %100 kupon → sipariş ücretsiz, rezervasyon `confirmed`. Kaydedilen `payment_state` ve etiketleri (K-11) ölçülür.
	 */
	public function test_c3_full_coupon_confirms_free_order(): void {
		$this->per_slot_cart( 1 );
		$this->apply_coupon( 'c3-bedava', 'percent', '100' );

		$oid = $this->order_id( $this->checkout( array( self::T10 ), TestCardGateway::ID ) );

		$order = Fresh::order( $oid );
		$this->assertNotNull( $order );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total(), 0.001 );
		$rows = $this->res( $oid );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'confirmed', $rows[0]->status );
		$this->assertNull( $rows[0]->holdExpiresAt );

		// K-11 (Task 4): ücretsiz sipariş `free` yazar; kart/e-posta ve CSV "Free" der (eskiden yanıltıcı "Paid").
		$this->assertSame( 'free', $rows[0]->paymentState );
		$this->assertSame( 'Free', Format::paymentLabel( $rows[0]->paymentState ) );
		$this->assertSame( 'Free', Csv::paymentLabel( $rows[0]->paymentState ) );
	}

	/**
	 * C4: kuponlu sepette saat sayısı 3 → 2 değişir (`cart/extensions`): kupon yeniden hesaplanır, önceki taslağın tutması bırakılır.
	 */
	public function test_c4_slot_count_change_recalculates_coupon_and_releases_draft(): void {
		$this->per_slot_cart( 3 );
		$this->apply_coupon( 'c4-yuzde20', 'percent', '20' );

		$oid = $this->order_id( $this->checkout( array( self::T10, self::T11, self::T12 ), TestCardGateway::ID ) );
		$this->assertSame( array( 'held', 'held', 'held' ), self::statuses( $this->res( $oid ) ) );

		$res = $this->store(
			'POST',
			'/wc/store/v1/cart/extensions',
			array(
				'namespace' => 'mhmtemzilo',
				'data'      => array( 'count' => 2 ),
			)
		);
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );

		$this->assertEqualsWithDelta( 160.0, (float) WC()->cart->get_total( 'edit' ), 0.001, '2 × 100 × 0,8' );
		$this->assertEqualsWithDelta( 40.0, (float) WC()->cart->get_discount_total(), 0.001 );
		$this->assertSame( array( 'superseded', 'superseded', 'superseded' ), self::statuses( $this->res( $oid ) ), 'önceki taslağın tutması bırakıldı' );
		$this->assertSame( 0, self::rows( 'occupancy' ) );
	}
}
