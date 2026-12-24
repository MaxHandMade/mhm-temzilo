<?php
/**
 * İki takvim uçtan uca, dışarıdan yazılmış bir eklentiyle (`tests/fixtures/two-calendars`): seçici ve ödeme yalnız REST üzerinden.
 *
 * Mağaza (`DefaultsSeed`): Berlin, süre 30 dk, ara 15 dk; Pazartesi 2031-07-14. 1. takvim mağazanın saatlerinde açık: 09:00–12:00
 * ve 13:00–17:00. 2. takvim eklentinin saatlerinde: 11:00–13:00 ve 14:15–19:15 (öğleden sonra ızgarası da başka). Saatler yerel.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Reservation;

use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Support\Fresh;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\DefaultsSeed;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\TestCardGateway;

class TwoCalendarsTest extends TemziloTestCase {

	use CheckoutFixtures;

	private const HOOK = 'woocommerce_store_api_checkout_update_order_from_request';

	/** Seçici isteğinin parametresi: müşterinin seçtiği takvim. */
	private const CHOICE = 'two_calendars_choice';

	/**
	 * Çekirdek seçenekleri yedeği.
	 *
	 * @var array<string,mixed>
	 */
	private array $core_options = array();

	/**
	 * Eklentinin takvim yanıtları: [istek var mı, yanıt].
	 *
	 * @var list<array{0:bool,1:int[]}>
	 */
	private array $answers = array();

	private int $product;

	public function set_up(): void {
		parent::set_up();
		$this->core_options = DefaultsSeed::core_options();
		$this->set_up_checkout();
		DefaultsSeed::shop( 15 );
		$this->product = DefaultsSeed::product( 1 );
		require_once dirname( __DIR__ ) . '/fixtures/two-calendars/two-calendars.php';
		two_calendars_hooks(); // Test kütüphanesi her testten sonra kancaları kaldırır.
		add_filter(
			'mhmtemzilo_calendars',
			function ( $calendars, $context ) {
				$this->answers[] = array( null !== $context['request'], $calendars );
				return $calendars;
			},
			99,
			2
		);
	}

	public function tear_down(): void {
		$this->tear_down_checkout();
		DefaultsSeed::restore_core_options( $this->core_options );
		parent::tear_down();
	}

	// ------------------------------------------------------------------------------------------------ yardımcılar

	/**
	 * Yerel saat → `Y-m-dTH:i:sZ`.
	 *
	 * @param string $time "10:00".
	 */
	private static function iso( string $time ): string {
		return ( new \DateTimeImmutable( DefaultsSeed::MONDAY . ' ' . $time, new \DateTimeZone( DefaultsSeed::TIMEZONE ) ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Yeni alıcı: sepete ekler ve ödeme düğmesine basar. Kapıda ödeme: randevu hemen onaylıdır, sonraki alıcı onu düşürmez.
	 *
	 * @param string[] $times  Yerel saatler.
	 * @param int      $choice Seçilen takvim (0 = fark etmez).
	 * @param string   $method Ödeme yöntemi.
	 */
	private function buy( array $times, int $choice = 0, string $method = 'cod' ): \WP_REST_Response {
		WC()->session->set( 'store_api_draft_order', null );
		WC()->session->set( 'order_awaiting_payment', null );
		WC()->cart->empty_cart();
		$this->assertIsString( WC()->cart->add_to_cart( $this->product, count( $times ) ) );
		return $this->submit( $times, $choice, $method );
	}

	/**
	 * Ödeme düğmesine basar; sepet ve (reddedilmişse) sipariş aynı kalır.
	 *
	 * @param string[] $times  Yerel saatler.
	 * @param int      $choice Seçilen takvim (0 = fark etmez).
	 * @param string   $method Ödeme yöntemi.
	 */
	private function submit( array $times, int $choice, string $method = 'cod' ): \WP_REST_Response {
		$this->settle_session();
		$this->answers = array();
		return $this->store(
			'POST',
			'/wc/store/v1/checkout',
			array(
				'billing_address' => $this->billing(),
				'payment_method'  => $method,
				'extensions'      => array(
					'mhmtemzilo'    => array( 'slots' => array_map( array( self::class, 'iso' ), $times ) ),
					'two-calendars' => array( 'calendar' => $choice ),
				),
			)
		);
	}

	/**
	 * Yanıtın özeti: alındıysa "200 on 2" (saat başına bir takvim), değilse "409 mhmtemzilo_slot_taken 11:00".
	 *
	 * @param \WP_REST_Response $res Yanıt.
	 */
	private static function outcome( \WP_REST_Response $res ): string {
		$data = json_decode( (string) wp_json_encode( $res->get_data() ), true );
		if ( 200 === $res->get_status() ) {
			return '200 on ' . implode( ',', array_column( DefaultsSeed::rows( (int) $data['order_id'] ), 'resource_id' ) );
		}
		$taken = array_map( static fn( string $t ): string => ( new \DateTimeImmutable( $t ) )->setTimezone( new \DateTimeZone( DefaultsSeed::TIMEZONE ) )->format( 'H:i' ), $data['data']['taken'] ?? array() );
		return implode( ' ', array( $res->get_status(), $data['code'], ...$taken ) );
	}

	/**
	 * Seçicinin Pazartesi saatleri (yerel).
	 *
	 * @param int $choice Seçilen takvim (0 = fark etmez).
	 * @return string[]
	 */
	private function picker( int $choice ): array {
		$slots = DefaultsSeed::request(
			'GET',
			'/availability',
			array(
				'product'    => $this->product,
				'day'        => DefaultsSeed::MONDAY,
				self::CHOICE => $choice,
			)
		)['slots'];
		return array_column( $slots, 'label' );
	}

	// ------------------------------------------------------------------------------------------------ seçim

	/**
	 * Seçim siparişe öncelik 5'te yazılınca doğrulama da alma da onu görür. Aynı geri çağrı 10'da geç kalır: doğrulama eski
	 * yanıtı alır ve fikrini değiştiren müşteri, seçtiği takvimin sunduğu saatte reddedilir.
	 */
	public function test_capture_and_claim_get_the_same_answer(): void {
		$this->assertSame( '200 on 2', self::outcome( $this->buy( array( '11:00' ), 2 ) ) );
		$this->assertSame( array( array( true, array( 2 ) ), array( false, array( 2 ) ) ), $this->answers );
		$this->assertSame( '200 on 1', self::outcome( $this->buy( array( '11:30' ) ) ), 'seçim olmadan 1. takvim önce gelir' );
		$this->assertSame( array( array( true, array( 1, 2 ) ), array( false, array( 1, 2 ) ) ), $this->answers );

		// 2. takvimde 11:00 dolu; müşteri aynı siparişte 1. takvime ve onun saatine geçer.
		$this->assertSame( '409 mhmtemzilo_slot_taken 11:00', self::outcome( $this->buy( array( '11:00' ), 2 ) ) );
		$this->assertSame( '200 on 1', self::outcome( $this->submit( array( '09:00' ), 1 ) ) );

		remove_action( self::HOOK, 'two_calendars_remember', 5 );
		add_action( self::HOOK, 'two_calendars_remember', 10, 2 );
		$this->assertSame( '200 on 2', self::outcome( $this->buy( array( '15:15' ), 2 ) ) );
		$this->assertSame( array( array( true, array( 1, 2 ) ), array( false, array( 2 ) ) ), $this->answers, 'doğrulama seçimi görmedi' );
		$this->assertSame( '409 mhmtemzilo_slot_taken 11:00', self::outcome( $this->buy( array( '11:00' ), 2 ) ) );
		$this->assertSame( '400 mhmtemzilo_not_bookable', self::outcome( $this->submit( array( '10:00' ), 1 ) ) );
		$this->assertSame( array( array( true, array( 2 ) ) ), $this->answers, 'doğrulama önceki seçime göre' );
	}

	/** Tutması düşmüş siparişin ödenmesi seçim taşımaz: siparişteki seçim kalır, saat yine o takvimden alınır. */
	public function test_paying_an_existing_order_keeps_the_choice(): void {
		$res = $this->buy( array( '11:00' ), 2, TestCardGateway::ID );
		$this->assertSame( '200 on 2', self::outcome( $res ) );
		$order = Fresh::order( (int) $res->get_data()['order_id'] );
		$this->assertNotNull( $order );
		Clock::freeze( Clock::now()->modify( '+2 hours' ) );
		$this->assertSame( 1, ReservationRepository::releaseForOrder( $order->get_id(), 'expired' ) );
		$this->answers = array();
		$res           = $this->store(
			'POST',
			'/wc/store/v1/checkout/' . $order->get_id(),
			array(
				'key'             => $order->get_order_key(),
				'billing_email'   => $order->get_billing_email(),
				'billing_address' => $this->billing(),
				'payment_method'  => TestCardGateway::ID,
			)
		);
		$this->assertSame( '200 on 2,2', self::outcome( $res ), 'düşen ve yeni satır' );
		$this->assertSame( array( array( false, array( 2 ) ) ), $this->answers, 'bir kez, istek olmadan sorulur' );
	}

	// ------------------------------------------------------------------------------------------------ birlikte olmaz

	/** 09:00 yalnız 1. takvimde, 18:15 yalnız 2. takvimde var: ikisi birlikte olmaz, tek tek olur. */
	public function test_not_together_by_hours(): void {
		$this->assertSame( '409 mhmtemzilo_not_together', self::outcome( $this->buy( array( '09:00', '18:15' ) ) ) );
		$this->assertSame( array(), DefaultsSeed::rows() );
		$this->assertSame( '400 mhmtemzilo_not_bookable', self::outcome( $this->buy( array( '09:00', '18:15' ), 1 ) ), 'tek takvim seçilmişse saat orada yoktur' );
		$this->assertSame( '200 on 1', self::outcome( $this->buy( array( '09:00' ) ) ) );
		$this->assertSame( '200 on 2', self::outcome( $this->buy( array( '18:15' ) ) ) );
	}

	/** 09:00 2. takvimin saatlerinde yok, 11:00 1. takvimde dolu: nedenler ayrı, sonuç aynı. */
	public function test_not_together_with_mixed_reasons(): void {
		$this->assertSame( '200 on 1', self::outcome( $this->buy( array( '11:00' ), 1 ) ) );
		$before = DefaultsSeed::rows();
		$this->assertSame( '409 mhmtemzilo_not_together', self::outcome( $this->buy( array( '09:00', '11:00' ) ) ) );
		// 11:00 2. takvimde de gidince artık hiçbir yerde yoktur: o saat dolu.
		two_calendars_save_busy(
			array(
				array(
					'from' => self::iso( '11:10' ),
					'to'   => self::iso( '11:20' ),
				),
			)
		);
		$this->assertSame( '409 mhmtemzilo_slot_taken 11:00', self::outcome( $this->buy( array( '09:00', '11:00' ) ) ) );
		$this->assertSame( $before, DefaultsSeed::rows() );
		$this->assertSame( '200 on 2,2', self::outcome( $this->buy( array( '12:00', '14:15' ) ) ), 'birlikte olanlar tek takvimde' );
	}

	// ------------------------------------------------------------------------------------------------ seçici = yazma

	/**
	 * Seçicinin sunduğu her saat alınır, çeyrek saatlik ızgaranın kalan her saati reddedilir; seçim yokken de, her takvim tek başına
	 * seçiliyken de. İki takvimde birer randevu, 2. takvimde bir meşgul aralık var.
	 */
	public function test_picker_equals_write_on_both(): void {
		$this->assertSame( '200 on 1', self::outcome( $this->buy( array( '11:00' ), 1 ) ) );
		$this->assertSame( '200 on 2', self::outcome( $this->buy( array( '12:00' ), 2 ) ) );
		two_calendars_save_busy(
			array(
				array(
					'from' => self::iso( '16:00' ),
					'to'   => self::iso( '16:20' ),
				),
			)
		);
		$kept   = DefaultsSeed::rows();
		$picker = array_map( fn( int $choice ): array => $this->picker( $choice ), array( 0, 1, 2 ) );
		// 30 dk + 15 dk ara: dolu ya da meşgul aralığa değen komşu saatler de gider.
		$this->assertSame( array( '09:00', '09:30', '10:00', '13:00', '13:30', '14:00', '14:30', '15:00', '15:30', '16:00', '16:30' ), $picker[1] );
		$this->assertSame( array( '11:00', '14:15', '14:45', '15:15', '16:45', '17:15', '17:45', '18:15', '18:45' ), $picker[2] );
		$both = array_unique( array_merge( $picker[1], $picker[2] ) );
		sort( $both );
		$this->assertSame( $both, $picker[0], 'seçim yokken iki takvimin birleşimi' );

		foreach ( $picker as $choice => $offered ) {
			$written = array();
			for ( $t = 8 * 60; $t < 20 * 60; $t += 15 ) {
				$time    = sprintf( '%02d:%02d', intdiv( $t, 60 ), $t % 60 );
				$res     = $this->buy( array( $time ), $choice );
				$outcome = self::outcome( $res );
				if ( 200 !== $res->get_status() ) {
					$this->assertContains( $outcome, array( '400 mhmtemzilo_not_bookable', '409 mhmtemzilo_slot_taken ' . $time ), $time );
					continue;
				}
				$this->assertSame( '200 on ' . ( in_array( $time, $picker[1], true ) && 2 !== $choice ? 1 : 2 ), $outcome, $time );
				$written[] = $time;
				ReservationRepository::releaseForOrder( (int) $res->get_data()['order_id'], 'cancelled' );
			}
			$this->assertSame( $offered, $written, "seçim {$choice}" );
		}
		$active = array_values( array_filter( DefaultsSeed::rows(), static fn( array $r ): bool => 'confirmed' === $r['status'] ) );
		$this->assertSame( array_column( $kept, 'id' ), array_column( $active, 'id' ), 'yalnız baştaki iki randevu kaldı' );
	}
}
