<?php
/**
 * Store API uzantıları: sepet öğesi verisi ve `cart/extensions` adet geri çağrısı.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Checkout;

use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\TestCardGateway;

class StoreApiExtensionTest extends TemziloTestCase {

	use CheckoutFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
	}

	public function tear_down(): void {
		$this->tear_down_checkout();
		parent::tear_down();
	}

	/**
	 * `per_slot` ürün.
	 *
	 * @param int $min En az.
	 * @param int $max En çok.
	 */
	private function per_slot( int $min = 1, int $max = 5 ): int {
		return $this->bookable(
			array(
				'_mhmappt_pricing'   => 'per_slot',
				'_mhmappt_min_slots' => (string) $min,
				'_mhmappt_max_slots' => (string) $max,
				'_mhmappt_policy'    => '24 saat öncesine kadar ücretsiz değiştirebilirsin.',
			)
		);
	}

	private function update_count( $count ): \WP_REST_Response {
		return $this->store(
			'POST',
			'/wc/store/v1/cart/extensions',
			array(
				'namespace' => 'mhmtemzilo',
				'data'      => array( 'count' => $count ),
			)
		);
	}

	private function qty(): int {
		$lines = array_values( WC()->cart->get_cart() );
		return (int) $lines[0]['quantity'];
	}

	public function test_cart_item_extension_exposes_bookable_meta(): void {
		$pid   = $this->per_slot( 2, 4 );
		$plain = $this->plain_product();
		WC()->cart->add_to_cart( $pid, 2 );
		WC()->cart->add_to_cart( $plain, 1 );

		$res = $this->store( 'GET', '/wc/store/v1/cart' );
		$this->assertSame( 200, $res->get_status() );
		$by_id = array();
		foreach ( $res->get_data()['items'] as $item ) {
			$by_id[ (int) $item['id'] ] = (array) $item['extensions'];
		}
		$this->assertSame(
			array(
				'bookable'   => true,
				'min'        => 2,
				'max'        => 4,
				'pricing'    => 'per_slot',
				'duration'   => 30,
				'product_id' => $pid,
				'policy'     => '24 saat öncesine kadar ücretsiz değiştirebilirsin.',
				'questions'  => array(), // 1.3.0 (spec §3.3.3 adım 1): sorusuz üründe boş liste.
			),
			(array) $by_id[ $pid ]['mhmtemzilo']
		);
		$this->assertFalse( ( (array) $by_id[ $plain ]['mhmtemzilo'] )['bookable'] );
	}

	public function test_update_callback_sets_quantity(): void {
		WC()->cart->add_to_cart( $this->per_slot(), 1 );
		$res = $this->update_count( 3 );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$this->assertSame( 3, $this->qty() );
		$this->assertSame( 3, (int) $res->get_data()['items'][0]['quantity'] );
	}

	public function test_update_callback_clamps_count(): void {
		WC()->cart->add_to_cart( $this->per_slot( 2, 4 ), 2 );
		$this->update_count( 0 );
		$this->assertSame( 2, $this->qty(), '0 satırı silmez, min\'e kırpılır' );
		$this->update_count( 99 );
		$this->assertSame( 4, $this->qty() );
		$this->update_count( 'abc' );
		$this->assertSame( 2, $this->qty() );
		$this->assertCount( 1, WC()->cart->get_cart() );
	}

	/** A fixed price buys one appointment: the line goes back to 1, whatever count is sent. */
	public function test_update_callback_sets_fixed_pricing_back_to_one(): void {
		WC()->cart->add_to_cart( $this->bookable(), 2 );
		$res = $this->update_count( 3 );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$this->assertSame( 1, $this->qty() );
		$this->assertSame( 1, (int) $res->get_data()['items'][0]['quantity'] );
	}

	/** Already 1: the cart is not written and the draft keeps its hold. */
	public function test_update_callback_leaves_a_fixed_line_of_one_alone(): void {
		WC()->cart->add_to_cart( $this->bookable(), 1 );
		$res = $this->checkout( array( '2026-11-17T07:00:00Z' ), TestCardGateway::ID );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$oid    = (int) $res->get_data()['order_id'];
		$writes = 0;
		$count  = static function () use ( &$writes ): void {
			++$writes;
		};
		add_action( 'woocommerce_after_cart_item_quantity_update', $count );
		try {
			$this->update_count( 5 );
		} finally {
			remove_action( 'woocommerce_after_cart_item_quantity_update', $count );
		}
		$this->assertSame( 0, $writes );
		$this->assertSame( 1, $this->qty() );
		$this->assertCount( 1, ReservationRepository::forOrder( $oid, true ) );
	}

	public function test_quantity_change_supersedes_previous_draft_hold(): void {
		WC()->cart->add_to_cart( $this->per_slot(), 2 );
		$res = $this->checkout( array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z' ), TestCardGateway::ID );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$oid = (int) $res->get_data()['order_id'];
		$this->assertCount( 2, ReservationRepository::forOrder( $oid, true ) );
		$this->assertSame( $oid, (int) WC()->session->get( 'store_api_draft_order' ) );

		$this->update_count( 3 );
		$this->assertSame( 3, $this->qty() );
		$this->assertSame( array(), ReservationRepository::forOrder( $oid, true ) );
		foreach ( ReservationRepository::forOrder( $oid ) as $r ) {
			$this->assertSame( 'superseded', $r->status );
		}
		$this->assertSame( 0, self::rows( 'occupancy' ) );

		// Aynı adet: hiçbir şey değişmez (ve yeni tutma bozulmaz).
		$res = $this->checkout( array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z', '2026-11-17T08:00:00Z' ), TestCardGateway::ID );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$new = (int) $res->get_data()['order_id'];
		$this->assertNotSame( $oid, $new, 'sepet özeti değişti → yeni sipariş' );
		$this->update_count( 3 );
		$this->assertCount( 3, ReservationRepository::forOrder( $new, true ) );
	}
}
