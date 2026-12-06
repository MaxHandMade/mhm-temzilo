<?php
/**
 * Cevapların ödeme akışı: yakalama → sipariş metası → alma → randevu satırı; order-pay ve yeniden kullanım (#7)
 * (spec §3.3.3 adım 4–8, §3.0.1).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Checkout;

use MhmTemzilo\Checkout\AnswerValidator;
use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Checkout\StoreApiExtension;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Product\Questions;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Support\Fresh;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\TestCardGateway;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.
// phpcs:disable WordPress.DB -- test DDL ve ham sütun okuması; tablo adı Schema::table() beyaz listesinden.

class CheckoutAnswersFlowTest extends TemziloTestCase {

	use CheckoutFixtures;

	private const T10 = '2026-11-17T07:00:00Z';
	private const T11 = '2026-11-17T08:00:00Z';

	/**
	 * Test öncesi ağ geçidi nesneleri.
	 *
	 * @var array<int|string,mixed>
	 */
	private array $gateways_before = array();

	public function set_up(): void {
		parent::set_up();
		$this->gateways_before = WC()->payment_gateways()->payment_gateways;
		$this->set_up_checkout();
		Schema::flushColumnsReady();
	}

	public function tear_down(): void {
		try {
			$this->tear_down_checkout();
			Schema::install();
			Schema::flushColumnsReady();
		} finally {
			WC()->payment_gateways()->payment_gateways = $this->gateways_before;
			parent::tear_down();
		}
	}

	/**
	 * Soru kümesi.
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function questions(): array {
		return array(
			array(
				'id'       => 'rooms',
				'type'     => 'select',
				'label'    => 'How many rooms?',
				'required' => true,
				'options'  => array( '1', '2', '3' ),
			),
			array(
				'id'    => 'notes',
				'type'  => 'textarea',
				'label' => 'Anything we should know?',
			),
		);
	}

	/**
	 * Sorulu `per_slot` ürün (1–3 dilim).
	 *
	 * @param list<array<string,mixed>>|null $questions Sorular (null = varsayılan).
	 */
	private function product( ?array $questions = null ): int {
		return $this->bookable(
			array(
				'_mhmappt_pricing'   => 'per_slot',
				'_mhmappt_max_slots' => '3',
				Questions::META      => Questions::encode( $questions ?? self::questions() ),
			)
		);
	}

	/**
	 * Cevaplı ödeme isteği.
	 *
	 * @param string[]                 $slots   Dilimler.
	 * @param array<string,mixed>|null $answers Cevaplar (null = alan yok).
	 * @param string                   $gateway Yöntem.
	 */
	private function pay( array $slots, ?array $answers, string $gateway = TestCardGateway::ID ): \WP_REST_Response {
		return $this->checkout( $slots, $gateway, null === $answers ? array() : array( 'answers' => $answers ) );
	}

	/**
	 * Başarılı yanıttan sipariş kimliği.
	 *
	 * @param \WP_REST_Response $res Yanıt.
	 */
	private function order_id( \WP_REST_Response $res ): int {
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		return (int) $res->get_data()['order_id'];
	}

	/**
	 * Siparişin sakladığı cevap metası (ham).
	 *
	 * @param int $oid Sipariş.
	 * @return mixed
	 */
	private static function meta( int $oid ) {
		$order = Fresh::order( $oid );
		return $order ? $order->get_meta( CheckoutFlow::META_ANSWERS ) : null;
	}

	/**
	 * Ham `answers` sütunları.
	 *
	 * @param int $oid Sipariş.
	 * @return list<string|null>
	 */
	private static function raw_answers( int $oid ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SELECT answers FROM %i WHERE order_id = %d ORDER BY id', Schema::table( 'reservations' ), $oid ) );
	}

	/**
	 * Store API order-pay isteği (uzantısız).
	 *
	 * @param int $oid Sipariş.
	 */
	private function order_pay( int $oid ): \WP_REST_Response {
		$order = Fresh::order( $oid );
		$this->assertNotNull( $order );
		return $this->store(
			'POST',
			'/wc/store/v1/checkout/' . $oid,
			array(
				'key'             => $order->get_order_key(),
				'billing_email'   => $order->get_billing_email(),
				'billing_address' => $this->billing(),
				'payment_method'  => TestCardGateway::ID,
			)
		);
	}

	public function test_main_checkout_stores_same_snapshot_on_order_and_every_row(): void {
		$this->assertIsString( WC()->cart->add_to_cart( $this->product(), 2 ) );
		$oid      = $this->order_id(
			$this->pay(
				array( self::T10, self::T11 ),
				array(
					'rooms' => '2',
					'notes' => 'Kapı kodu 1234, kedi var',
				)
			)
		);
		$expected = array(
			array(
				'id'    => 'rooms',
				'label' => 'How many rooms?',
				'type'  => 'select',
				'value' => '2',
			),
			array(
				'id'    => 'notes',
				'label' => 'Anything we should know?',
				'type'  => 'textarea',
				'value' => 'Kapı kodu 1234, kedi var',
			),
		);
		$json     = AnswerValidator::encode( $expected );
		$this->assertSame( $json, self::meta( $oid ), 'sipariş metası JSON_UNESCAPED_UNICODE ile' );
		$this->assertStringContainsString( 'Kapı', $json );
		$this->assertSame( array( $json, $json ), self::raw_answers( $oid ), 'her satır aynı kopya' );
		foreach ( ReservationRepository::forOrder( $oid ) as $r ) {
			$this->assertSame( $expected, $r->answers );
		}

		$order = Fresh::order( $oid );
		$this->assertNotNull( $order );
		foreach ( $order->get_items() as $item ) {
			$this->assertSame( '', $item->get_meta( CheckoutFlow::META_ANSWERS ), 'kalem metasına yazılmaz (K-5)' );
		}
	}

	public function test_main_checkout_without_answers_rejected_when_required(): void {
		$this->assertIsString( WC()->cart->add_to_cart( $this->product(), 1 ) );
		$res = $this->pay( array( self::T10 ), null );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_answer_required', self::code( $res ) );
		$this->assertSame( 'rooms', ( (array) $res->get_data() )['data']['field'] ?? null );
		$this->assertSame( 0, self::rows( 'reservations' ) );

		$res = $this->pay( array( self::T10 ), array( 'rooms' => '7' ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_answer_invalid', self::code( $res ) );
		$this->assertSame( 0, self::rows( 'reservations' ) );
	}

	public function test_product_without_questions_writes_no_meta_and_null_row(): void {
		$this->assertIsString( WC()->cart->add_to_cart( $this->bookable(), 1 ) );
		$oid   = $this->order_id( $this->pay( array( self::T10 ), array( 'ghost' => 'x' ) ) );
		$order = Fresh::order( $oid );
		$this->assertNotNull( $order );
		$this->assertFalse( $order->meta_exists( CheckoutFlow::META_ANSWERS ) );
		$this->assertSame( array( null ), self::raw_answers( $oid ) );
	}

	public function test_order_pay_uses_stored_answers(): void {
		$this->assertIsString( WC()->cart->add_to_cart( $this->product(), 1 ) );
		$oid  = $this->order_id( $this->pay( array( self::T10 ), array( 'rooms' => '3' ) ) );
		$json = self::meta( $oid );
		$this->assertIsString( $json );
		WC()->cart->empty_cart();

		$first = ReservationRepository::forOrder( $oid )[0];
		$res   = $this->order_pay( $oid );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$this->assertSame( $json, self::meta( $oid ), 'saklı cevap korunur' );

		// Süre doldu → yeniden alma (insertClaim) saklı cevabı satıra yazar.
		$this->assertTrue( ReservationRepository::release( $first->id, 'expired' ) );
		$res = $this->order_pay( $oid );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$active = ReservationRepository::forOrder( $oid, true );
		$this->assertCount( 1, $active );
		$this->assertNotSame( $first->id, $active[0]->id );
		$this->assertSame( json_decode( $json, true ), $active[0]->answers );
	}

	public function test_order_pay_accepts_stored_answers_when_product_gained_required_question(): void {
		$pid = $this->bookable();
		$this->assertIsString( WC()->cart->add_to_cart( $pid, 1 ) );
		$oid = $this->order_id( $this->pay( array( self::T10 ), null ) );
		WC()->cart->empty_cart();

		// Sipariş verildikten sonra ürün zorunlu bir soru kazandı.
		update_post_meta( $pid, Questions::META, Questions::encode( self::questions() ) );

		$res = $this->order_pay( $oid );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );

		$first = ReservationRepository::forOrder( $oid )[0];
		$this->assertTrue( ReservationRepository::release( $first->id, 'expired' ) );
		$res = $this->order_pay( $oid );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$this->assertCount( 1, ReservationRepository::forOrder( $oid, true ) );
		$this->assertSame( '', self::meta( $oid ) );
	}

	public function test_reuse_after_card_failure_writes_corrected_answers(): void {
		$this->assertIsString( WC()->cart->add_to_cart( $this->product(), 1 ) );
		$oid   = $this->order_id( $this->pay( array( self::T10 ), array( 'rooms' => '1' ) ) );
		$first = ReservationRepository::forOrder( $oid );
		$this->assertCount( 1, $first );

		// Kart başarısız oldu; müşteri cevabını düzeltip aynı saatle yeniden gönderir.
		$again = $this->order_id(
			$this->pay(
				array( self::T10 ),
				array(
					'rooms' => '3',
					'notes' => 'Zil çalışmıyor',
				)
			)
		);
		$this->assertSame( $oid, $again );
		$rows = ReservationRepository::forOrder( $oid );
		$this->assertCount( 1, $rows, 'yeniden kullanıldı: yeni satır yok' );
		$this->assertSame( $first[0]->id, $rows[0]->id );
		$this->assertSame( 'held', $rows[0]->status );
		$this->assertSame( array( '3', 'Zil çalışmıyor' ), array_column( (array) $rows[0]->answers, 'value' ) );
		$this->assertSame( self::meta( $oid ), self::raw_answers( $oid )[0], 'sipariş metası ve satır aynı' );

		// İsteğe bağlı cevap silindi: satır da düzelir.
		$this->order_id( $this->pay( array( self::T10 ), array( 'rooms' => '3' ) ) );
		$this->assertSame( array( 'rooms' ), array_column( (array) ReservationRepository::forOrder( $oid )[0]->answers, 'id' ) );
	}

	/**
	 * Depolama kipleri.
	 *
	 * @return array<string,array{0:bool}>
	 */
	public function storage_modes(): array {
		return array(
			'legacy' => array( false ),
			'hpos'   => array( true ),
		);
	}

	/**
	 * JSON sipariş metası iki depolamada da kaçış (wp_slash/unslash) katmanlarından bozulmadan geçer; satır aynı JSON'u
	 * taşır; yeniden kullanım dalı ve order-pay onu korur.
	 *
	 * @dataProvider storage_modes
	 *
	 * @param bool $hpos HPOS açık mı.
	 */
	public function test_answers_survive_escaping_in_hpos_and_legacy( bool $hpos ): void {
		$ctrl   = \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class;
		$sync   = \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class;
		$before = array(
			'enabled' => get_option( 'woocommerce_custom_orders_table_enabled' ),
			'sync'    => get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ),
		);
		if ( $hpos ) {
			wc_get_container()->get( $sync )->create_database_tables();
		}
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		try {
			$this->assertSame( $hpos, wc_get_container()->get( $ctrl )->custom_orders_table_usage_is_enabled() );
			$notes   = "Kat 3 şişli\nzil \"bozuk\" C:\yol \n O'Neil";
			$answers = array(
				'rooms' => '2',
				'notes' => $notes,
			);
			$this->assertIsString( WC()->cart->add_to_cart( $this->product(), 1 ) );
			$oid = $this->order_id( $this->pay( array( self::T10 ), $answers ) );
			global $wpdb;
			$in_hpos = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE id = %d", $oid ) );
			$this->assertSame( $hpos ? 1 : 0, $in_hpos, 'sipariş istenen depoda' );

			$expected = AnswerValidator::encode(
				array(
					array(
						'id'    => 'rooms',
						'label' => 'How many rooms?',
						'type'  => 'select',
						'value' => '2',
					),
					array(
						'id'    => 'notes',
						'label' => 'Anything we should know?',
						'type'  => 'textarea',
						'value' => $notes,
					),
				)
			);
			$check    = function () use ( $oid, $expected, $notes ): void {
				$this->assertSame( $expected, self::meta( $oid ), 'sipariş metası (taze okuma) bayt bayt aynı' );
				$this->assertSame( array( $expected ), self::raw_answers( $oid ), 'satır sütunu aynı JSON' );
				$rows = ReservationRepository::forOrder( $oid, true );
				$this->assertCount( 1, $rows );
				$this->assertSame( json_decode( $expected, true ), $rows[0]->answers );
				$this->assertSame( $notes, array_column( (array) $rows[0]->answers, 'value', 'id' )['notes'] );
			};
			$check();
			$first = ReservationRepository::forOrder( $oid )[0]->id;

			// Yeniden kullanım dalı: aynı sipariş, aynı saat, aynı cevap → satır aynı, değer bozulmadı.
			$this->assertSame( $oid, $this->order_id( $this->pay( array( self::T10 ), $answers ) ) );
			$this->assertSame( $first, ReservationRepository::forOrder( $oid, true )[0]->id );
			$check();

			// Order-pay saklı metayı okur ve yeniden kullanır (writeAnswers aynı değeri görür).
			WC()->cart->empty_cart();
			$res = $this->order_pay( $oid );
			$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
			$this->assertSame( $first, ReservationRepository::forOrder( $oid, true )[0]->id );
			$check();
		} finally {
			WC()->cart->empty_cart();
			$ids = wc_get_orders(
				array(
					'limit'  => -1,
					'return' => 'ids',
					'status' => array_keys( wc_get_order_statuses() ),
				)
			);
			foreach ( (array) $ids as $id ) {
				Fresh::order( (int) $id )?->delete( true );
			}
			update_option( 'woocommerce_custom_orders_table_enabled', $before['enabled'] );
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', $before['sync'] );
		}
	}

	public function test_columns_not_ready_skips_answers_and_hides_questions(): void {
		global $wpdb;
		$wpdb->query( 'ALTER TABLE ' . Schema::table( 'reservations' ) . ' DROP COLUMN answers' );
		update_option( 'mhmappt_db_version', '4' );
		Schema::flushColumnsReady();

		$pid = $this->product();
		$key = WC()->cart->add_to_cart( $pid, 1 );
		$this->assertIsString( $key );
		$data = StoreApiExtension::cartItemData( WC()->cart->get_cart_item( $key ) );
		$this->assertSame( array(), $data['questions'], 'göç bitmeden soru özelliği kapalı' );

		$oid   = $this->order_id( $this->pay( array( self::T10 ), null ) );
		$order = Fresh::order( $oid );
		$this->assertNotNull( $order );
		$this->assertFalse( $order->meta_exists( CheckoutFlow::META_ANSWERS ) );
		$this->assertCount( 1, ReservationRepository::forOrder( $oid ) );
		$this->assertInstanceOf( Reservation::class, ReservationRepository::forOrder( $oid )[0] );
		$this->assertNull( ReservationRepository::forOrder( $oid )[0]->answers );
	}
}
