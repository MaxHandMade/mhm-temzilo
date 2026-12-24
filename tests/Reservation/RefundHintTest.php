<?php
/**
 * Reservation\RefundHint testleri: iptal sonrası iade cümlesi ve randevunun payı (1.4.0).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Reservation;

use MhmTemzilo\Reservation\RefundHint;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class RefundHintTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;

	private const SLOTS = array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z', '2026-11-17T08:00:00Z' );

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
		update_option( 'woocommerce_price_num_decimals', '2' );
	}

	public function tear_down(): void {
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	/**
	 * Kalemi `$total` tutarlı, `$slots` kadar adetli sipariş + kaleme bağlı onaylı satırlar.
	 *
	 * @param float    $total   Kalem toplamı (indirim sonrası, vergi hariç).
	 * @param string[] $slots   Dilimler (UTC ISO).
	 * @param float    $tax     Kalem vergisi.
	 * @param string   $payment Ödeme durumu.
	 * @param int|null $qty     Kalem adedi (null = dilim sayısı).
	 * @return array{0:\WC_Order,1:Reservation,2:\WC_Order_Item_Product}
	 */
	private function paid( float $total, array $slots, float $tax = 0.0, string $payment = 'paid', ?int $qty = null ): array {
		$pid  = $this->bookable();
		$item = new \WC_Order_Item_Product();
		$item->set_product_id( $pid );
		$item->set_name( 'Hizmet' );
		$item->set_quantity( $qty ?? count( $slots ) );
		$item->set_subtotal( (string) $total );
		$item->set_total( (string) $total );
		if ( $tax > 0 ) {
			$item->set_taxes(
				array(
					'total'    => array( 1 => (string) $tax ),
					'subtotal' => array( 1 => (string) $tax ),
				)
			);
		}
		$order = wc_create_order();
		$this->assertInstanceOf( \WC_Order::class, $order );
		$order->add_item( $item );
		$order->set_total( (string) ( $total + $tax ) );
		$order->save();
		$ids = $this->claim( $order, $pid, $item->get_id(), $slots, $payment );
		return array( $order, $this->must( $ids[0] ), $item );
	}

	/**
	 * Kaleme bağlı onaylı satırlar.
	 *
	 * @param \WC_Order $order   Sipariş.
	 * @param int       $pid     Ürün.
	 * @param int       $item_id Kalem.
	 * @param string[]  $slots   Dilimler.
	 * @param string    $payment Ödeme durumu.
	 * @return list<int>
	 */
	private function claim( \WC_Order $order, int $pid, int $item_id, array $slots, string $payment ): array {
		return ReservationRepository::claim(
			array(
				'product_id'    => $pid,
				'order_id'      => $order->get_id(),
				'order_item_id' => $item_id,
				'calendars'     => array( 1 ),
				'slots'         => array_map( static fn( string $s ): \DateTimeImmutable => new \DateTimeImmutable( $s ), $slots ),
				'duration'      => 30,
				'buffer'        => 0,
				'status'        => 'confirmed',
				'payment_state' => $payment,
			)
		);
	}

	private function must( int $id ): Reservation {
		$r = ReservationRepository::find( $id );
		$this->assertNotNull( $r );
		return $r;
	}

	private function amount( Reservation $r, ?\WC_Order $o ): ?float {
		return RefundHint::for( $r, $o )['amount'];
	}

	public function test_single_paid_booking_suggests_the_line_total(): void {
		[ $o, $r ] = $this->paid( 500.0, array( self::SLOTS[0] ) );
		$this->assertSame(
			array(
				'kind'   => 'refund',
				'amount' => 500.0,
			),
			RefundHint::for( $r, $o )
		);
	}

	public function test_three_times_suggest_one_third_rounded_down_never_the_total(): void {
		[ $o, $r ] = $this->paid( 100.0, self::SLOTS );
		$this->assertSame( 33.33, $this->amount( $r, $o ) );
		[ $o, $r ] = $this->paid( 200.0, array( '2026-11-18T07:00:00Z', '2026-11-18T07:30:00Z', '2026-11-18T08:00:00Z' ) );
		$this->assertSame( 66.66, $this->amount( $r, $o ), '66,67 değil: aşağı yuvarlanır' );
	}

	public function test_exact_share_is_not_lowered_by_float_noise(): void {
		[ $o, $r ] = $this->paid( 59.7, self::SLOTS );
		$this->assertSame( 19.9, $this->amount( $r, $o ) );
	}

	public function test_zero_decimal_currency(): void {
		update_option( 'woocommerce_price_num_decimals', '0' );
		[ $o, $r ] = $this->paid( 1000.0, self::SLOTS );
		$this->assertSame( 333.0, $this->amount( $r, $o ) );
	}

	public function test_tax_is_included(): void {
		[ $o, $r ] = $this->paid( 100.0, array( self::SLOTS[0], self::SLOTS[1] ), 20.0 );
		$this->assertSame( 60.0, $this->amount( $r, $o ) );
	}

	public function test_coupon_is_already_in_the_line_total(): void {
		[ $o, $r, $item ] = $this->paid( 80.0, array( self::SLOTS[0] ) );
		$item->set_subtotal( '100' );
		$item->save();
		$this->assertSame( 80.0, $this->amount( $r, wc_get_order( $o->get_id() ) ) );
	}

	public function test_other_products_and_fees_are_not_included(): void {
		[ $o, $r ] = $this->paid( 100.0, array( self::SLOTS[0] ) );
		$other     = new \WC_Order_Item_Product();
		$other->set_name( 'Krem' );
		$other->set_quantity( 1 );
		$other->set_total( '40' );
		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( 'Fee' );
		$fee->set_total( '10' );
		$o->add_item( $other );
		$o->add_item( $fee );
		$o->set_total( '150' );
		$o->save();
		$this->assertSame( 100.0, $this->amount( $r, wc_get_order( $o->get_id() ) ) );
	}

	public function test_replaced_rows_of_an_earlier_attempt_do_not_count(): void {
		global $wpdb;
		[ $o, $r, $item ] = $this->paid( 100.0, array( self::SLOTS[0] ) );
		$old              = $this->claim( $o, $item->get_product_id(), $item->get_id(), array( self::SLOTS[2] ), 'pending' );
		$wpdb->update( \MhmTemzilo\Db\Schema::table( 'reservations' ), array( 'status' => 'superseded' ), array( 'id' => $old[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- önceki deneme.
		$this->assertSame( 100.0, $this->amount( $r, $o ) );
	}

	public function test_no_amount_when_it_cannot_be_proven(): void {
		[ $o, $r ] = $this->paid( 100.0, array( self::SLOTS[0], self::SLOTS[1] ), 0.0, 'paid', 3 );
		$this->assertNull( $this->amount( $r, $o ), 'adet ile satır sayısı farklı' );

		[ $o, $r, $item ] = $this->paid( 100.0, array( '2026-11-18T07:00:00Z' ) );
		$o->remove_item( $item->get_id() );
		$o->save();
		$this->assertNull( $this->amount( $r, wc_get_order( $o->get_id() ) ), 'kalem yok' );

		[ $o, $r ] = $this->paid( 100.0, array( '2026-11-18T08:00:00Z' ) );
		$o->set_total( '60' ); // Örneğin negatif ücret: ödenen tutar kalemden az.
		$o->save();
		$this->assertNull( $this->amount( $r, $o ), 'iade edilebilir tutardan büyük' );
	}

	public function test_no_amount_after_an_earlier_refund(): void {
		[ $o, $r ] = $this->paid( 100.0, self::SLOTS );
		$refund    = wc_create_refund(
			array(
				'order_id' => $o->get_id(),
				'amount'   => '10',
			)
		);
		$this->assertNotWPError( $refund );
		$this->assertSame(
			array(
				'kind'   => 'refund',
				'amount' => null,
			),
			RefundHint::for( $r, wc_get_order( $o->get_id() ) )
		);
	}

	/**
	 * Sipariş düzeyindeki indirim (eksi ücret) kaleme yansımaz: 2 x 100 - 40 ödeyen müşteriye randevu başına 100 önerilmez.
	 */
	public function test_no_amount_when_the_order_has_a_negative_fee(): void {
		[ $o, $r ] = $this->paid( 200.0, array( self::SLOTS[0], self::SLOTS[1] ) );
		$fee       = new \WC_Order_Item_Fee();
		$fee->set_name( 'Discount' );
		$fee->set_total( '-40' );
		$o->add_item( $fee );
		$o->set_total( '160' );
		$o->save();
		$this->assertSame(
			array(
				'kind'   => 'refund',
				'amount' => null,
			),
			RefundHint::for( $r, wc_get_order( $o->get_id() ) )
		);
	}

	public function test_an_already_refunded_booking_gets_the_neutral_sentence(): void {
		[ $o, $r ] = $this->paid( 100.0, array( self::SLOTS[0] ) );
		$o->set_total( '150' ); // Siparişte başka tutar da var: tam iade değil.
		$o->save();
		$this->assertNotWPError(
			wc_create_refund(
				array(
					'order_id' => $o->get_id(),
					'amount'   => '100',
				)
			)
		);
		$this->assertSame( array( 'check', null ), array_values( RefundHint::for( $r, wc_get_order( $o->get_id() ) ) ) );
	}

	/**
	 * Adet dilim sayısından azsa (ör. siparişte elle değiştirilmiş adet) satılan adedin tamamı iade edilince bütün satırlar kapanır:
	 * satılandan fazla adet iade edilemez.
	 */
	public function test_refunding_every_sold_unit_settles_all_bookings_of_the_line(): void {
		[ $o, $r, $item ] = $this->paid( 100.0, array( self::SLOTS[0], self::SLOTS[1] ), 0.0, 'paid', 1 );
		$ids              = array_map( static fn( Reservation $x ): int => $x->id, ReservationRepository::forOrder( $o->get_id() ) );
		$this->assertCount( 2, $ids );
		foreach ( $ids as $id ) {
			$this->assertTrue( ReservationRepository::setStatus( $id, 'cancelled', null, array( 'reason' => 'admin', 'notify' => false ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
		// Siparişte başka iade edilebilir tutar kalır: sipariş `refunded` olmaz.
		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( 'Ek' );
		$fee->set_total( '50' );
		$o->add_item( $fee );
		$o->set_total( '150' );
		$o->save();
		$this->assertFalse( RefundHint::settled( $this->must( $ids[0] ), $o ), 'iade yok' );
		$refund = wc_create_refund(
			array(
				'order_id'   => $o->get_id(),
				'amount'     => '100',
				'line_items' => array(
					$item->get_id() => array(
						'qty'          => 1,
						'refund_total' => '100',
					),
				),
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$o = wc_get_order( $o->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $o );
		foreach ( $ids as $id ) {
			$this->assertTrue( RefundHint::settled( $this->must( $id ), $o ) );
		}
		$this->assertSame( RefundHint::CHECK, RefundHint::for( $this->must( $r->id ), $o )['kind'] );
	}

	public function test_kinds_other_than_paid_have_no_amount(): void {
		[ $o, $r ] = $this->paid( 100.0, array( self::SLOTS[0] ), 0.0, 'on_site' );
		$this->assertSame( array( 'on_site', null ), array_values( RefundHint::for( $r, $o ) ) );
		[ $o, $r ] = $this->paid( 0.0, array( self::SLOTS[1] ), 0.0, 'free' );
		$this->assertSame( array( 'none', null ), array_values( RefundHint::for( $r, $o ) ) );
		[ $o, $r ] = $this->paid( 50.0, array( self::SLOTS[2] ), 0.0, 'free' );
		$this->assertSame( array( 'check', null ), array_values( RefundHint::for( $r, $o ) ), 'tutarı olan sipariş ücretsiz sayılmaz' );
		[ $o, $r ] = $this->paid( 100.0, array( '2026-11-18T07:00:00Z' ), 0.0, 'awaiting_transfer' );
		$this->assertSame( array( 'check', null ), array_values( RefundHint::for( $r, $o ) ) );
		[ , $r ] = $this->paid( 100.0, array( '2026-11-18T08:00:00Z' ) );
		$this->assertSame( array( 'check', null ), array_values( RefundHint::for( $r, null ) ), 'sipariş yok' );
	}

	public function test_sentence_is_plain_text_with_the_order_currency(): void {
		[ $o, $r ] = $this->paid( 500.0, array( self::SLOTS[0] ) );
		$o->set_currency( 'EUR' );
		$o->save();
		$s = RefundHint::sentence( $r, $o );
		$this->assertStringContainsString( 'The customer paid for this booking. Refund it in WooCommerce if your policy allows it.', $s );
		$this->assertStringContainsString( '500', $s );
		$this->assertStringContainsString( '€', $s );
		$this->assertStringNotContainsString( '<', $s );
		$this->assertStringNotContainsString( '&', $s );
	}

	// ------------------------------------------------- covers(): sipariş yeniden etkinleşince hangi saatler geri gelir (1.5.0)

	/**
	 * Tablo sırasıyla: ilk uyan satır karar verir. Kalem 100'lük adetlerden oluşur; siparişte 500'lük başka ürün de var.
	 *
	 * @dataProvider covers_rows
	 *
	 * @param string                       $want    Beklenen.
	 * @param int                          $hours   Satır sayısı.
	 * @param int                          $qty     Kalem adedi.
	 * @param int                          $closed  Mağazanın önceden iptal ettiği satır.
	 * @param list<array{0:?int,1:string}> $refunds [adet (null = kalemsiz), tutar].
	 * @param bool                         $known   Kalem duruyor mu.
	 */
	public function test_covers( string $want, int $hours, int $qty, int $closed, array $refunds, bool $known = true ): void {
		[ $o, , $item ] = $this->paid( 100.0 * $qty, array_slice( self::SLOTS, 0, $hours ), 0.0, 'paid', $qty );
		$other          = new \WC_Order_Item_Product();
		$other->set_name( 'Krem' );
		$other->set_quantity( 1 );
		$other->set_subtotal( '500' );
		$other->set_total( '500' );
		$o->add_item( $other );
		$o->set_total( (string) ( 100 * $qty + 500 ) );
		$o->save();
		$rows = ReservationRepository::forOrder( $o->get_id() );
		foreach ( $rows as $i => $r ) {
			$this->assertTrue( ReservationRepository::release( $r->id, 'cancelled', array( 'reason' => $i < $closed ? 'admin' : 'order' ) ) );
		}
		foreach ( $refunds as [ $units, $amount ] ) {
			$args = array(
				'order_id' => $o->get_id(),
				'amount'   => $amount,
			);
			if ( null !== $units ) {
				$args['line_items'] = array(
					$item->get_id() => array(
						'qty'          => $units,
						'refund_total' => $amount,
					),
				);
			}
			$this->assertInstanceOf( \WC_Order_Refund::class, wc_create_refund( $args ) );
		}
		$o = wc_get_order( $o->get_id() );
		if ( ! $known ) {
			$o->remove_item( $item->get_id() );
			$o->save();
			$o = wc_get_order( $o->get_id() );
		}
		$candidates = array_values( array_map( fn( Reservation $r ): Reservation => $this->must( $r->id ), array_slice( $rows, $closed ) ) );
		$this->assertSame( $want, RefundHint::covers( $candidates, $o ) );
	}

	/**
	 * Karar tablosu.
	 *
	 * @return array<string,array{0:string,1:int,2:int,3:int,4:list<array{0:?int,1:string}>,5?:bool}>
	 */
	public static function covers_rows(): array {
		return array(
			'1 iade yok'                          => array( 'none', 2, 2, 0, array() ),
			'2 kalem bilinmiyor'                  => array( 'unclear', 2, 2, 0, array( array( null, '5' ) ), false ),
			'3 satılan adedin tamamı'             => array( 'all', 2, 2, 0, array( array( 2, '200' ) ) ),
			'3 sabit fiyat, bir adet iki saat'    => array( 'all', 2, 1, 0, array( array( 1, '100' ) ) ),
			'3 tamamı, adetsiz yazılmış'          => array( 'all', 2, 2, 0, array( array( 0, '150' ), array( 0, '50' ) ) ),
			'3 ve 4 birlikte'                     => array( 'all', 2, 2, 0, array( array( 2, '200' ), array( null, '100' ) ) ),
			'3 adet tam, tutar iki iadede tamam'  => array( 'all', 1, 1, 0, array( array( 1, '40' ), array( 0, '60' ) ) ),
			'3 adet tam, tutarın çoğu kesilmiş'   => array( 'unclear', 1, 1, 0, array( array( 1, '10' ) ) ),
			'6 kişinin saati, kesintili iade'     => array( 'none', 3, 3, 1, array( array( 1, '90' ) ) ),
			'4 kalemsiz tutar bir saati karşılar' => array( 'unclear', 2, 2, 0, array( array( null, '100' ) ) ),
			'5 jest iadesi'                       => array( 'none', 2, 2, 0, array( array( null, '5' ), array( 0, '10' ) ) ),
			'6 iade kişinin iptal ettiği saatin'  => array( 'none', 3, 3, 1, array( array( 1, '100' ) ) ),
			'8 birinin parası, hangisi belirsiz'  => array( 'unclear', 2, 2, 0, array( array( 1, '100' ) ) ),
			'8 kişinin iptalinden fazlası'        => array( 'unclear', 3, 3, 1, array( array( 2, '200' ) ) ),
			'8 adet satır sayısına uymuyor'       => array( 'unclear', 3, 2, 0, array( array( 1, '100' ) ) ),
		);
	}

	/** 7. satır: bir saat tamamlanmış, kalan iki adayın parası dönmüş → ikisi de kapanmıştır. */
	public function test_covers_all_when_only_the_candidates_were_refunded(): void {
		[ $o, , $item ] = $this->paid( 300.0, self::SLOTS );
		$rows           = ReservationRepository::forOrder( $o->get_id() );
		ReservationRepository::setStatus( $rows[0]->id, 'completed' );
		foreach ( array( 1, 2 ) as $i ) {
			ReservationRepository::release( $rows[ $i ]->id, 'cancelled', array( 'reason' => 'order' ) );
		}
		wc_create_refund(
			array(
				'order_id'   => $o->get_id(),
				'amount'     => '200',
				'line_items' => array(
					$item->get_id() => array(
						'qty'          => 2,
						'refund_total' => '200',
					),
				),
			)
		);
		$this->assertSame( 'all', RefundHint::covers( array( $this->must( $rows[1]->id ), $this->must( $rows[2]->id ) ), wc_get_order( $o->get_id() ) ) );
	}

	/** Ücretsiz randevu: öteki ürünün iadesi onu ilgilendirmez. */
	public function test_covers_ignores_refunds_when_the_booking_was_free(): void {
		[ $o ] = $this->paid( 0.0, array( self::SLOTS[0] ), 0.0, 'free' );
		$o->set_total( '80' );
		$o->save();
		wc_create_refund(
			array(
				'order_id' => $o->get_id(),
				'amount'   => '30',
			)
		);
		$this->assertSame( 'none', RefundHint::covers( ReservationRepository::forOrder( $o->get_id() ), wc_get_order( $o->get_id() ) ) );
	}
}
