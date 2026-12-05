<?php
/**
 * Store API şeması: sepet öğesinde salt okunur `questions`, ödeme isteğinde `answers` (spec §3.3.3 adım 1 ve 3, §7.2-9).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Checkout;

use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Checkout\StoreApiExtension;
use MhmTemzilo\Product\Questions;
use MhmTemzilo\Support\Fresh;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class StoreApiSchemaTest extends TemziloTestCase {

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
	 * Sorulu ürün.
	 */
	private function with_questions(): int {
		return $this->bookable(
			array(
				Questions::META => Questions::encode(
					array(
						array(
							'id'       => 'rooms',
							'type'     => 'select',
							'label'    => 'How many rooms?',
							'required' => true,
							'options'  => array( '1', '2' ),
							'help'     => 'Bedrooms only',
						),
						array(
							'id'    => 'pets',
							'type'  => 'checkbox',
							'label' => 'Pets',
						),
						array(
							'id'    => 'word',
							'type'  => 'text',
							'label' => 'A word',
							'max'   => 10,
						),
					)
				),
			)
		);
	}

	/**
	 * Sepet yanıtındaki ürünün `mhmtemzilo` verisi.
	 *
	 * @param int $pid Ürün.
	 * @return array<string,mixed>
	 */
	private function cart_ext( int $pid ): array {
		$res = $this->store( 'GET', '/wc/store/v1/cart' );
		$this->assertSame( 200, $res->get_status() );
		foreach ( $res->get_data()['items'] as $item ) {
			if ( (int) $item['id'] === $pid ) {
				return (array) ( (array) $item['extensions'] )['mhmtemzilo'];
			}
		}
		$this->fail( 'ürün sepette yok' );
	}

	public function test_cart_item_questions_empty_without_questions(): void {
		$pid   = $this->bookable();
		$plain = $this->plain_product();
		WC()->cart->add_to_cart( $pid, 1 );
		WC()->cart->add_to_cart( $plain, 1 );
		$this->assertSame( array(), $this->cart_ext( $pid )['questions'] );
		$this->assertSame( array(), $this->cart_ext( $plain )['questions'] );
	}

	public function test_cart_item_questions_are_read_only_definitions(): void {
		$pid = $this->with_questions();
		WC()->cart->add_to_cart( $pid, 1 );
		$this->assertSame(
			array(
				array(
					'id'       => 'rooms',
					'type'     => 'select',
					'label'    => 'How many rooms?',
					'required' => true,
					'help'     => 'Bedrooms only',
					'options'  => array( '1', '2' ),
					'max'      => 0,
				),
				array(
					'id'       => 'pets',
					'type'     => 'checkbox',
					'label'    => 'Pets',
					'required' => false,
					'help'     => '',
					'options'  => array(),
					'max'      => 0,
				),
				array(
					'id'       => 'word',
					'type'     => 'text',
					'label'    => 'A word',
					'required' => false,
					'help'     => '',
					'options'  => array(),
					'max'      => 10,
				),
			),
			$this->cart_ext( $pid )['questions']
		);
		$schema = StoreApiExtension::cartItemSchema();
		$this->assertTrue( $schema['questions']['readonly'] );
	}

	public function test_checkout_schema_answers_type_order(): void {
		$schema = StoreApiExtension::checkoutSchema()['answers'];
		$this->assertSame( array( 'object', 'null' ), $schema['type'] );
		$this->assertSame( array( 'string', 'boolean' ), $schema['additionalProperties']['type'], 'sıra: "1" boolean olmasın' );
	}

	public function test_string_one_stays_string_and_true_stays_boolean(): void {
		WC()->cart->add_to_cart( $this->with_questions(), 1 );
		$res = $this->checkout(
			array( '2026-11-17T07:00:00Z' ),
			'bacs',
			array(
				'answers' => array(
					'rooms' => '1',
					'pets'  => true,
					'word'  => 'true',
				),
			)
		);
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$order = Fresh::order( (int) $res->get_data()['order_id'] );
		$this->assertNotNull( $order );
		$snap = json_decode( (string) $order->get_meta( CheckoutFlow::META_ANSWERS ), true );
		$this->assertSame( array( '1', true, 'true' ), array_column( $snap, 'value' ) );
	}

	public function test_non_scalar_answer_rejected_by_schema(): void {
		WC()->cart->add_to_cart( $this->with_questions(), 1 );
		$res = $this->checkout(
			array( '2026-11-17T07:00:00Z' ),
			'bacs',
			array( 'answers' => array( 'rooms' => array( '1' ) ) )
		);
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 0, self::rows( 'reservations' ) );
	}
}
