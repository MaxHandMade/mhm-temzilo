<?php
/**
 * Okuma işlevleri `mhmtemzilo_get_appointment()` ve `mhmtemzilo_get_appointments()`: anahtarlar ve sıraları, hiç verilmeyen
 * alanlar, argümanlar ve sayfalama.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Hooks;

use MhmTemzilo\Privacy\Anonymiser;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class ReadFunctionsTest extends TemziloTestCase {

	private const KEYS = array( 'id', 'status', 'payment_state', 'product_id', 'variation_id', 'product_name', 'order_id', 'calendar', 'starts_at', 'ends_at', 'created_at', 'updated_at', 'sequence', 'capacity', 'location', 'customer_name', 'customer_email', 'customer_phone' );

	public function set_up(): void {
		parent::set_up();
		Clock::freeze( new \DateTimeImmutable( '2026-11-10T06:00:00Z' ) );
	}

	/**
	 * Bir randevu.
	 *
	 * @param string              $slot Dilim.
	 * @param array<string,mixed> $over Ezmeler.
	 */
	private function book( string $slot, array $over = array() ): int {
		return ReservationRepository::claim(
			array_merge(
				array(
					'product_id'    => 11,
					'product_name'  => 'Danışmanlık',
					'calendars'     => array( 1 ),
					'slots'         => array( new \DateTimeImmutable( $slot ) ),
					'duration'      => 30,
					'status'        => 'confirmed',
					'payment_state' => 'paid',
					'customer'      => array(
						'name'  => 'Ayşe Test',
						'email' => 'ayse@example.test',
						'phone' => '5550000000',
					),
					'location'      => 'Atölye',
				),
				$over
			)
		)[0];
	}

	/**
	 * Kimlikler.
	 *
	 * @param array<string,mixed> $args Argümanlar.
	 * @return list<int>
	 */
	private static function ids( array $args = array() ): array {
		return array_column( mhmtemzilo_get_appointments( $args ), 'id' );
	}

	public function test_keys_are_exactly_the_documented_ones(): void {
		$id  = $this->book( '2026-11-17T07:00:00Z' );
		$one = mhmtemzilo_get_appointment( $id );
		$this->assertSame( self::KEYS, array_keys( $one ) );
		$this->assertSame( array( $one ), mhmtemzilo_get_appointments() );
		$this->assertSame(
			array( $id, 'confirmed', 'paid', 11, 0, 'Danışmanlık', null, 1 ),
			array_slice( array_values( $one ), 0, 8 )
		);
		$this->assertSame(
			array( 0, 1, 'Atölye', 'Ayşe Test', 'ayse@example.test', '5550000000' ),
			array_slice( array_values( $one ), 12 )
		);
	}

	public function test_times_are_utc_iso(): void {
		update_option( 'timezone_string', 'Europe/Istanbul' );
		$one = mhmtemzilo_get_appointment( $this->book( '2026-11-17T10:00:00+03:00' ) );
		$this->assertSame( '2026-11-17T07:00:00Z', $one['starts_at'] );
		$this->assertSame( '2026-11-17T07:30:00Z', $one['ends_at'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $one['created_at'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $one['updated_at'] );
	}

	public function test_never_leaks(): void {
		$id   = $this->book(
			'2026-11-17T07:00:00Z',
			array(
				'session_hash' => str_repeat( 'ab', 16 ),
				'ip_hash'      => str_repeat( 'cd', 16 ),
				'answers'      => array(
					array(
						'id'    => 'q1',
						'label' => 'GizliSoru',
						'type'  => 'text',
						'value' => 'GizliCevap',
					),
				),
			)
		);
		$row  = ReservationRepository::find( $id );
		$json = (string) wp_json_encode( array( mhmtemzilo_get_appointment( $id ), mhmtemzilo_get_appointments( array( 'token' => $row->token ) ) ) );
		$this->assertStringContainsString( 'ayse@example.test', $json, 'yanıt boş değil' );
		$this->assertSame( array( str_repeat( 'ab', 16 ), str_repeat( 'cd', 16 ) ), array( $row->sessionHash, $row->ipHash ), 'satırda gerçekten var' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- sözleşme.
		$this->assertNotEmpty( $row->answers );
		foreach ( array( $row->token, str_repeat( 'ab', 16 ), str_repeat( 'cd', 16 ), 'GizliSoru', 'GizliCevap' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}
	}

	public function test_erased_person_stays_erased(): void {
		$order = wc_create_order();
		$order->set_billing_first_name( 'Eski' );
		$order->set_billing_last_name( 'Kişi' );
		$order->set_billing_email( 'eski@example.test' );
		$order->set_billing_phone( '5551112233' );
		$order->save();
		$id  = $this->book( '2026-11-17T07:00:00Z', array( 'order_id' => $order->get_id() ) );
		$one = mhmtemzilo_get_appointment( $id );
		$this->assertSame( array( 'Eski Kişi', 'eski@example.test', '5551112233' ), array( $one['customer_name'], $one['customer_email'], $one['customer_phone'] ), 'siparişteki güncel bilgi' );
		$this->assertSame( $order->get_id(), $one['order_id'] );

		$this->assertTrue( Anonymiser::reservations( array( $id ) ) );
		$order = wc_get_order( $order->get_id() );
		$order->set_billing_email( 'geri@example.test' ); // Siparişte kalan ya da sonradan yazılan bilgi geri gelmez.
		$order->save();
		foreach ( array( mhmtemzilo_get_appointment( $id ), mhmtemzilo_get_appointments()[0] ) as $got ) {
			$this->assertSame( array( '', '', '' ), array( $got['customer_name'], $got['customer_email'], $got['customer_phone'] ) );
		}
	}

	public function test_unknown_id_is_null(): void {
		$this->book( '2026-11-17T07:00:00Z' );
		$this->assertNull( mhmtemzilo_get_appointment( 999999 ) );
		$this->assertNull( mhmtemzilo_get_appointment( 0 ) );
		$this->assertNull( mhmtemzilo_get_appointment( -1 ) );
	}

	public function test_arguments(): void {
		$late  = $this->book(
			'2026-11-18T07:00:00Z',
			array(
				'product_id' => 12,
				'order_id'   => 801,
			)
		);
		$early = $this->book( '2026-11-17T07:00:00Z' );
		$other = $this->book( '2026-11-17T09:00:00Z', array( 'calendars' => array( 2 ) ) );
		$held  = $this->book(
			'2026-11-19T07:00:00Z',
			array(
				'status'          => 'held',
				'payment_state'   => 'pending',
				'hold_expires_at' => Clock::now()->modify( '+1 day' ),
			)
		);
		$gone  = $this->book( '2026-11-16T07:00:00Z' );
		$this->assertTrue( ReservationRepository::release( $gone, 'cancelled' ) );

		$this->assertSame( array( $early, $other, $late ), self::ids(), 'varsayılan: onaylılar, başlangıca göre' );
		$this->assertSame( array( $gone, $held ), self::ids( array( 'status' => array( 'held', 'cancelled' ) ) ) );
		$this->assertSame( array( $held ), self::ids( array( 'status' => 'held' ) ) );
		$this->assertSame( array(), self::ids( array( 'status' => array() ) ) );
		$this->assertSame( array(), self::ids( array( 'status' => array( 'yok', 'held,confirmed' ) ) ) );
		$this->assertSame( array( $late ), self::ids( array( 'product_id' => 12 ) ) );
		$this->assertSame( array( $other ), self::ids( array( 'calendar' => 2 ) ) );
		$this->assertSame( array( $late ), self::ids( array( 'order_id' => 801 ) ) );
		$this->assertSame(
			array( $early, $other ),
			self::ids(
				array(
					'from' => new \DateTimeImmutable( '2026-11-17T10:00:00+03:00' ), // 07:00Z.
					'to'   => new \DateTime( '2026-11-18T07:00:00Z' ),
				)
			),
			'başlangıca göre; from dahil, to hariç'
		);
		$unknown = array(
			'bilinmeyen' => 1,
			'token'      => 'x',
			'orderby'    => 'id DESC',
		);
		$this->assertSame( array( $early, $other, $late ), self::ids( $unknown ) );
		// Verilmiş ama okunamayan bir süzgeç hiçbir şeyle eşleşmez: süzgeçsiz (herkesin) liste dönmez.
		$this->assertSame( array(), self::ids( array( 'order_id' => 0 ) ) );
		$this->assertSame( array(), self::ids( array( 'product_id' => array( 11 ) ) ) );
		$this->assertSame( array(), self::ids( array( 'from' => '2026-11-17' ) ) );
		// Anahtar verilmiş, değeri null: siparişsiz randevunun `order_id`'si gibi. "Süzgeç yok" sayılmaz.
		foreach ( array( 'status', 'product_id', 'calendar', 'order_id', 'from', 'to' ) as $filter ) {
			$this->assertSame( array(), self::ids( array( $filter => null ) ), $filter );
		}
		$defaults = array(
			'limit' => null,
			'page'  => null,
		);
		$this->assertSame( array( $early, $other, $late ), self::ids( $defaults ) );
	}

	public function test_limit_and_page(): void {
		$ids = array();
		for ( $calendar = 1; $calendar <= 5; $calendar++ ) { // Aynı başlangıç, beş takvim.
			$ids[] = $this->book( '2026-11-17T07:00:00Z', array( 'calendars' => array( $calendar ) ) );
		}
		$seen = array();
		for ( $page = 1; $page <= 3; $page++ ) {
			$args = array(
				'limit' => 2,
				'page'  => $page,
			);
			$seen = array_merge( $seen, self::ids( $args ) );
		}
		$this->assertSame( $ids, $seen, 'eşit başlangıçta kimlik sırası; boşluk ve yineleme yok' );
		$this->assertSame( array( $ids[0] ), self::ids( array( 'limit' => 0 ) ) );
		$first = array(
			'page'  => 0,
			'limit' => 1,
		);
		$this->assertSame( array( $ids[0] ), self::ids( $first ) );
		$this->assertSame( array(), self::ids( array( 'page' => PHP_INT_MAX ) ) );

		$start = new \DateTimeImmutable( '2026-11-17T07:00:00Z' );
		for ( $i = 1; $i <= 200; $i++ ) {
			$this->book( $start->modify( "+$i hours" )->format( 'Y-m-d\TH:i:s\Z' ) );
		}
		$this->assertCount( 50, mhmtemzilo_get_appointments() );
		$this->assertCount( 200, mhmtemzilo_get_appointments( array( 'limit' => 500 ) ) );
	}
}
