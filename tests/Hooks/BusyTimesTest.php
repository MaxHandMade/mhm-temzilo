<?php
/**
 * Dışarıdan gelen meşgul saatler (`mhmtemzilo_busy_times`): tek tek saatleri kaldırır, ızgarayı kaydırmaz; seçici ile yazma
 * aynı saati aynı aralıkla sorar.
 *
 * Mağaza (`DefaultsSeed`): Berlin (yazın UTC+2), hafta içi 09:00–12:00 ve 13:00–17:00, süre 30 dk, ara 15 dk; Pazartesi 2031-07-14.
 * Saatler yerel yazılır.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Hooks;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MhmTemzilo\Availability\BusyTimes;
use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Checkout\SlotValidator;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\NotTogetherException;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SlotTakenException;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\DefaultsSeed;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\TestCardGateway;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- test yardımcıları özel tabloları doğrudan okur; tablo adları Schema'dan.

class BusyTimesTest extends TemziloTestCase {

	use CheckoutFixtures;

	/**
	 * Çekirdek seçenekleri yedeği.
	 *
	 * @var array<string,mixed>
	 */
	private array $core_options = array();

	/**
	 * Süzgece gelen bağlamlar.
	 *
	 * @var list<array<string,mixed>>
	 */
	private array $asked = array();

	private int $product;

	public function set_up(): void {
		parent::set_up();
		$this->core_options = DefaultsSeed::core_options();
		$this->set_up_checkout();
		DefaultsSeed::shop( 15 );
		$this->product = DefaultsSeed::product( 1 );
		$this->asked   = array();
	}

	public function tear_down(): void {
		remove_all_filters( 'mhmtemzilo_calendars' );
		remove_all_filters( 'mhmtemzilo_busy_times' );
		wp_set_current_user( 0 );
		$this->tear_down_checkout();
		DefaultsSeed::restore_core_options( $this->core_options );
		parent::tear_down();
	}

	// ------------------------------------------------------------------------------------------------ yardımcılar

	/**
	 * Yerel saat → an (UTC nesnesi).
	 *
	 * @param string $time "10:00".
	 */
	private static function moment( string $time ): \DateTimeImmutable {
		return ( new \DateTimeImmutable( DefaultsSeed::MONDAY . ' ' . $time, new \DateTimeZone( DefaultsSeed::TIMEZONE ) ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
	}

	private static function iso( string $time ): string {
		return SlotValidator::iso( self::moment( $time ) );
	}

	/**
	 * An → yerel saat.
	 *
	 * @param \DateTimeImmutable $at An.
	 */
	private static function clock( \DateTimeImmutable $at ): string {
		return $at->setTimezone( new \DateTimeZone( DefaultsSeed::TIMEZONE ) )->format( 'H:i' );
	}

	/**
	 * Süzgecin yanıtını belirler; önceki yanıtın yerine geçer.
	 *
	 * @param callable(array<string,mixed>):mixed $answer Bağlam → yanıt.
	 */
	private function answer( callable $answer ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- callable() sözdizimi.
		remove_all_filters( 'mhmtemzilo_busy_times' );
		$this->asked = array();
		add_filter(
			'mhmtemzilo_busy_times',
			function ( $busy, $context ) use ( $answer ) {
				$this->assertSame( array(), $busy );
				$this->asked[] = $context;
				return $answer( $context );
			},
			10,
			2
		);
	}

	/**
	 * Meşgul saatler.
	 *
	 * @param string   $from     Başlangıç (yerel).
	 * @param string   $to       Bitiş (yerel).
	 * @param int|null $calendar Yalnız bu takvimde (null = hepsinde).
	 */
	private function busy( string $from, string $to, ?int $calendar = null ): void {
		$this->answer( static fn( array $c ): array => null === $calendar || $c['calendar'] === $calendar ? array( self::period( $from, $to ) ) : array() );
	}

	/**
	 * Tek meşgul aralık.
	 *
	 * @param string $from Başlangıç (yerel).
	 * @param string $to   Bitiş (yerel).
	 * @return array{from:\DateTimeImmutable,to:\DateTimeImmutable}
	 */
	private static function period( string $from, string $to ): array {
		return array(
			'from' => self::moment( $from ),
			'to'   => self::moment( $to ),
		);
	}

	/** Randevuları yabancı takvime kopyalayan eklenti: `exclude_reservations` dışındaki her kayıtlı randevu meşguldür. */
	private function mirror(): void {
		$this->answer(
			static function ( array $c ): array {
				$out = array();
				foreach ( DefaultsSeed::rows() as $r ) {
					if ( ! in_array( (int) $r['id'], $c['exclude_reservations'], true ) ) {
						$out[] = array(
							'from' => new \DateTimeImmutable( $r['starts_at'], new \DateTimeZone( 'UTC' ) ),
							'to'   => new \DateTimeImmutable( $r['ends_at'], new \DateTimeZone( 'UTC' ) ),
						);
					}
				}
				return $out;
			}
		);
	}

	private function bp(): BookableProduct {
		return BookableProduct::from( wc_get_product( $this->product ) );
	}

	/**
	 * Saatleri doğrudan alır (onaylı).
	 *
	 * @param string[]            $times Yerel saatler.
	 * @param array<string,mixed> $over  Ezmeler.
	 * @return list<int>
	 */
	private function book( array $times, array $over = array() ): array {
		return ReservationRepository::claim(
			array_merge(
				array(
					'product_id'    => $this->product,
					'calendars'     => array( 1 ),
					'slots'         => array_map( array( self::class, 'moment' ), $times ),
					'duration'      => 30,
					'buffer'        => Rules::load()->bufferMin,
					'status'        => 'confirmed',
					'payment_state' => 'on_site',
				),
				$over
			)
		);
	}

	/**
	 * Ödeme bloğundan sipariş.
	 *
	 * @param string[] $times   Yerel saatler.
	 * @param string   $method  Ödeme yöntemi.
	 * @param int|null $product Ürün (null = testin ürünü).
	 */
	private function buy( array $times, string $method = TestCardGateway::ID, ?int $product = null ): \WP_REST_Response {
		WC()->cart->empty_cart();
		$this->assertIsString( WC()->cart->add_to_cart( $product ?? $this->product, count( $times ) ) );
		$this->settle_session();
		return $this->checkout( array_map( array( self::class, 'iso' ), $times ), $method );
	}

	/**
	 * Aynı sepetle ödeme düğmesine yeniden basar: WC aynı siparişi kullanır.
	 *
	 * @param string $time   Yerel saat.
	 * @param string $method Ödeme yöntemi.
	 */
	private function resubmit( string $time, string $method ): \WP_REST_Response {
		$this->settle_session();
		return $this->checkout( array( self::iso( $time ) ), $method );
	}

	/**
	 * Kapıda ödemeli, onaylı üye siparişi (müşteri taşıyabilir).
	 *
	 * @param string[] $times Yerel saatler.
	 * @return list<int> Rezervasyonlar.
	 */
	private function member_order( array $times ): array {
		$order = DefaultsSeed::order( $this->product, array_map( array( self::class, 'iso' ), $times ), 'cod', DefaultsSeed::customer() );
		$order->update_status( 'processing' );
		return array_map( static fn( array $r ): int => (int) $r['id'], DefaultsSeed::rows( $order->get_id() ) );
	}

	/**
	 * Mağazanın REST ucu.
	 *
	 * @param string              $method Yöntem.
	 * @param string              $path   Yol.
	 * @param array<string,mixed> $params Parametreler.
	 */
	private function rest( string $method, string $path, array $params ): \WP_REST_Response {
		$req = new \WP_REST_Request( $method, '/mhmtemzilo/v1' . $path );
		if ( 'GET' === $method ) {
			$req->set_query_params( $params );
		} else {
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body( (string) wp_json_encode( $params ) );
		}
		return rest_do_request( $req );
	}

	private function as_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function admin_add( string $time ): \WP_REST_Response {
		$this->as_admin();
		return $this->rest(
			'POST',
			'/admin/appointments',
			array(
				'product_id' => $this->product,
				'slot'       => self::iso( $time ),
				'customer'   => array( 'name' => 'Fixture Müşteri' ),
			)
		);
	}

	private function admin_move( int $id, string $time ): \WP_REST_Response {
		$this->as_admin();
		return $this->rest(
			'POST',
			"/admin/appointments/{$id}/reschedule",
			array(
				'start'           => self::iso( $time ),
				'expect_sequence' => ReservationRepository::find( $id )->sequence,
			)
		);
	}

	private function customer_move( int $id, string $time ): \WP_REST_Response {
		wp_set_current_user( DefaultsSeed::customer() );
		return $this->rest(
			'POST',
			"/manage/{$id}/reschedule",
			array(
				'start'           => self::iso( $time ),
				'expect_sequence' => ReservationRepository::find( $id )->sequence,
			)
		);
	}

	/**
	 * Seçicinin saatleri (yerel): müşteri, yönetici ekleme (`$moving` yoksa) ya da taşıma.
	 *
	 * @param string $who    customer|admin.
	 * @param int    $moving Taşınan randevu (0 = yok).
	 * @return string[]
	 */
	private function offered_to( string $who, int $moving = 0 ): array {
		if ( 'admin' === $who ) {
			$this->as_admin();
			$res = $this->rest( 'GET', '/admin/availability', array( 'day' => DefaultsSeed::MONDAY ) + ( $moving ? array( 'exclude_reservation' => $moving ) : array( 'product' => $this->product ) ) );
		} elseif ( $moving ) {
			wp_set_current_user( DefaultsSeed::customer() );
			$res = $this->rest( 'GET', "/manage/{$moving}/slots", array( 'day' => DefaultsSeed::MONDAY ) );
		} else {
			do_action( 'mhmtemzilo_flush_availability' );
			$res = $this->rest(
				'GET',
				'/availability',
				array(
					'product' => $this->product,
					'day'     => DefaultsSeed::MONDAY,
				)
			);
		}
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		return array_column( $res->get_data()['slots'], 'label' );
	}

	/**
	 * Tüm satırların ve birimlerin ham hâli (hiçbir şey yazılmadı denetimi).
	 *
	 * @return array<string,mixed>
	 */
	private static function everything(): array {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		return array(
			'reservations' => DefaultsSeed::rows(),
			'occupancy'    => $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'occupancy' ) . ' ORDER BY resource_id, unit_start, seat', ARRAY_A ),
			'events'       => $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'events' ) . ' ORDER BY id', ARRAY_A ),
		);
	}

	/**
	 * Beklenen istisna.
	 *
	 * @template T of \Throwable
	 * @param class-string<T> $type İstisna.
	 * @param callable        $work İş.
	 * @return T
	 */
	private function thrown( string $type, callable $work ): \Throwable { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- class-string sözdizimi.
		try {
			$work();
		} catch ( \Throwable $e ) {
			$this->assertInstanceOf( $type, $e, $e->getMessage() );
			return $e;
		}
		$this->fail( $type . ' bekleniyordu' );
	}

	private static function on( int $id ): int {
		return (int) ReservationRepository::find( $id )?->resourceId;
	}

	/**
	 * Soruların aralıkları (yerel).
	 *
	 * @return string[]
	 */
	private function asked_spans(): array {
		return array_map( static fn( array $c ): string => self::clock( $c['from'] ) . '-' . self::clock( $c['to'] ), $this->asked );
	}

	// ------------------------------------------------------------------------------------------------ nesne

	/** Aralık karşılaştırması ve bozuk kayıtlar. */
	public function test_hits_and_rubbish(): void {
		$load = fn(): BusyTimes => BusyTimes::load( $this->product, 1, self::moment( '09:00' ), self::moment( '12:00' ), 'customer', array( 5, 7, 5 ) );
		$this->assertFalse( $load()->hits( self::moment( '09:00' ), self::moment( '12:00' ) ), 'süzgeç yok' );

		$this->busy( '10:00', '10:10' );
		$busy = $load();
		$this->assertTrue( $busy->hits( self::moment( '09:30' ), self::moment( '10:05' ) ) );
		$this->assertTrue( $busy->hits( self::moment( '10:05' ), self::moment( '10:06' ) ) );
		$this->assertTrue( $busy->hits( self::moment( '09:00' ), self::moment( '12:00' ) ) );
		$this->assertFalse( $busy->hits( self::moment( '09:30' ), self::moment( '10:00' ) ), 'bitişik uç' );
		$this->assertFalse( $busy->hits( self::moment( '10:10' ), self::moment( '11:00' ) ), 'bitişik uç' );
		$this->assertCount( 1, $this->asked, 'bir kez sorulur' );
		$this->assertSame( array( 'product_id', 'calendar', 'from', 'to', 'purpose', 'exclude_reservations' ), array_keys( $this->asked[0] ) );
		$this->assertSame( array( 5, 7 ), $this->asked[0]['exclude_reservations'] );

		$this->answer( static fn(): array => array( self::period( '08:00', '09:00' ), self::period( '12:00', '13:00' ), self::period( '08:50', '09:05' ) ) );
		$busy = $load();
		$this->assertFalse( $busy->hits( self::moment( '08:00' ), self::moment( '08:30' ) ), 'sorulan aralığın dışı' );
		$this->assertFalse( $busy->hits( self::moment( '12:00' ), self::moment( '12:30' ) ), 'sorulan aralığın dışı' );
		$this->assertTrue( $busy->hits( self::moment( '09:00' ), self::moment( '09:30' ) ), 'aralığa taşan' );

		$good = self::period( '11:00', '11:10' );
		$this->answer(
			static fn(): array => array(
				array(
					'from' => self::moment( '10:10' ),
					'to'   => self::moment( '10:00' ),
				),
				array(
					'from' => self::moment( '10:00' ),
					'to'   => self::moment( '10:00' ),
				),
				array(
					'from' => '2031-07-14T08:00:00Z',
					'to'   => '2031-07-14T09:00:00Z',
				),
				array(
					'from' => new \DateTime( '2031-07-14T08:00:00Z' ),
					'to'   => self::moment( '11:00' ),
				),
				array( 'from' => self::moment( '10:00' ) ),
				array( self::moment( '10:00' ), self::moment( '10:30' ) ),
				'10:00',
				null,
				$good,
			)
		);
		$busy = $load();
		$this->assertFalse( $busy->hits( self::moment( '09:00' ), self::moment( '11:00' ) ) );
		$this->assertTrue( $busy->hits( self::moment( '11:00' ), self::moment( '11:30' ) ) );
		foreach ( array( null, false, 'x', $good['from'] ) as $answer ) {
			$this->answer( static fn() => $answer );
			$this->assertFalse( $load()->hits( self::moment( '09:00' ), self::moment( '12:00' ) ) );
		}
	}

	// ------------------------------------------------------------------------------------------------ seçiciler

	/** Kapalı saat ızgarayı kaydırır, meşgul saat kaydırmaz; günün açıklığına ve saat uyarısına karışmaz. */
	public function test_busy_removes_single_times_and_keeps_the_grid(): void {
		Rules::save( array( 'bufferMin' => 0 ) );
		$week = array_fill(
			0,
			7,
			array(
				array(
					'from' => '09:00',
					'to'   => '12:00',
				),
			)
		);
		DefaultsSeed::admin( 'PUT', '/schedule', array( 'days' => $week ) );
		$this->product = DefaultsSeed::product( 1, 45 );
		$manual        = DefaultsSeed::manual( DefaultsSeed::product( 1 ), '2031-07-21T07:00:00Z' );
		$day           = fn(): array => SlotCalculator::days( $this->bp(), array( 1 ), DefaultsSeed::MONDAY, DefaultsSeed::MONDAY )[0];
		$first         = fn(): string => SlotCalculator::openDays( $this->bp(), 1, DefaultsSeed::MONDAY, DefaultsSeed::SUNDAY )[0] ?? '';
		$this->assertSame( array( '09:00', '09:45', '10:30', '11:15' ), $this->offered_to( 'customer' ) );
		$this->assertSame( 4, $day()['free'] );
		$opens = $first();

		$this->busy( '10:00', '10:10' );
		$this->assertSame( array( '09:00', '10:30', '11:15' ), $this->offered_to( 'customer' ) );
		$this->assertSame(
			array(
				'date' => DefaultsSeed::MONDAY,
				'open' => true,
				'free' => 3,
			),
			$day()
		);
		$this->assertSame( array( '09:00', '09:15', '10:15', '10:30', '10:45', '11:00', '11:15' ), $this->offered_to( 'admin' ) );

		$this->asked = array();
		$this->assertTrue( SlotCalculator::isBookable( $this->bp(), 1, self::moment( '09:45' ) ) );
		$this->assertTrue( SlotCalculator::isAdminBookable( 45, self::moment( '09:45' ), $this->product, 1 ) );
		$this->assertSame( $opens, $first() );
		$this->busy( '00:00', '23:59' );
		$this->assertSame( $opens, $first() );
		$this->assertSame( array(), DefaultsSeed::admin( 'PUT', '/schedule', array( 'days' => $week ) )['outside_hours'] );
		$this->assertSame( array(), $this->asked );
		$this->assertSame( array( true, 0 ), array( $day()['open'], $day()['free'] ), 'bütün gün meşgul: açık, yeri yok' );
		$this->assertGreaterThan( 0, $manual );
	}

	/** Bir sayfa için takvim başına tek soru; boş yeri olmayan ya da kapalı gün için hiç. */
	public function test_pickers_ask_once_per_calendar(): void {
		$this->answer( static fn(): array => array() );
		SlotCalculator::days( $this->bp(), array( 1, 2 ), DefaultsSeed::MONDAY, DefaultsSeed::SUNDAY );
		$this->assertSame( array( 1, 2 ), array_column( $this->asked, 'calendar' ) );
		$this->assertEquals( self::moment( '09:00' ), $this->asked[0]['from'] );
		$this->assertSame( '2031-07-19 13:15', $this->asked[0]['to']->setTimezone( wp_timezone() )->format( 'Y-m-d H:i' ), 'son saat + süre + ara' );

		$this->asked = array();
		SlotCalculator::seatSlots( $this->bp(), array( 2 ), DefaultsSeed::MONDAY );
		SlotCalculator::seatSlots( $this->bp(), array( 2 ), DefaultsSeed::WEDNESDAY );
		$this->offered_to( 'admin' );
		$this->assertSame( array( '09:00-17:15', '09:00-17:15' ), $this->asked_spans() );
		foreach ( $this->asked as $context ) {
			$this->assertSame( 'UTC', $context['from']->getTimezone()->getName() );
			$this->assertSame( 'UTC', $context['to']->getTimezone()->getName() );
		}
	}

	/** Randevunun gerçekten taşıyacağı mola sayılır; aynı siparişin saatinden önce mola yoktur. */
	public function test_busy_counts_the_break(): void {
		$this->busy( '10:35', '10:40' );
		$this->assertNotContains( '10:00', $this->offered_to( 'customer' ) );
		$this->thrown( SlotTakenException::class, fn() => $this->book( array( '10:00' ) ) );
		$this->assertSame( array( '10:00-10:45' ), array_slice( $this->asked_spans(), -1 ) );
		remove_all_filters( 'mhmtemzilo_busy_times' );
		$ids = $this->member_order( array( '10:30', '15:00' ) );

		foreach ( array( 'customer', 'admin' ) as $who ) {
			$this->busy( '10:35', '10:40' );
			$this->assertContains( '10:00', $this->offered_to( $who, $ids[1] ), $who );
			$this->asked = array();
			$res         = 'admin' === $who ? $this->admin_move( $ids[1], '10:00' ) : $this->customer_move( $ids[1], '10:00' );
			$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
			$this->assertSame( array( '10:00-10:30' ), $this->asked_spans(), 'kardeş sorulmaz' );
			remove_all_filters( 'mhmtemzilo_busy_times' );
			$this->assertTrue( ReservationRepository::reschedule( $ids[1], self::moment( '15:00' ), false, false ) );
		}
	}

	/**
	 * Seçicinin sunduğu her saat yazılır, sunmadığı hiçbiri yazılmaz. Taşınan randevunun molası bugünkünden uzundur (ara 30'dan
	 * 15'e indi): yazma eski birim sayısını korur, seçici de onu sormalıdır.
	 */
	public function test_picker_and_write_agree(): void {
		Rules::save( array( 'bufferMin' => 30 ) );
		$id = $this->member_order( array( '09:00' ) )[0];
		Rules::save( array( 'bufferMin' => 15 ) );
		$busy = static fn(): array => array( self::period( '10:20', '10:25' ), self::period( '11:50', '12:05' ), self::period( '14:00', '14:01' ), self::period( '15:59', '16:00' ) );

		foreach ( array(
			'admin'    => 15,
			'customer' => 30,
		) as $who => $step ) {
			foreach ( array( 0, $id ) as $moving ) {
				$this->answer( $busy );
				$offered = $this->offered_to( $who, $moving );
				$this->assertNotEmpty( $offered );
				$written = array();
				$last    = self::moment( '17:00' );
				for ( $t = self::moment( '09:00' ); $t < $last; $t = $t->modify( "+{$step} minutes" ) ) {
					$time = self::clock( $t );
					if ( ! SlotCalculator::isAdminBookable( 30, $t, $this->product, 1 ) || ( $moving && 'customer' === $who && '09:00' === $time ) ) {
						continue;
					}
					$this->answer( $busy );
					try {
						if ( $moving ) {
							ReservationRepository::reschedule( $moving, $t, false, false, null, $who );
							remove_all_filters( 'mhmtemzilo_busy_times' );
							ReservationRepository::reschedule( $moving, self::moment( '09:00' ), false, false );
						} else {
							$new = $this->book( array( $time ), array( 'purpose' => $who ) );
							ReservationRepository::release( $new[0], 'cancelled' );
						}
						$written[] = $time;
					} catch ( SlotTakenException $e ) {
						unset( $e );
					}
				}
				$this->assertSame( $written, $offered, $who . ( $moving ? ' taşıma' : ' ekleme' ) );
			}
		}
	}

	// ------------------------------------------------------------------------------------------------ yazma

	/**
	 * Yazma yolları.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function writing_paths(): array {
		$paths = array( 'checkout', 'order_pay', 'admin_add', 'admin_move', 'customer_move' );
		return array_combine( $paths, array_map( static fn( string $p ): array => array( $p ), $paths ) );
	}

	/**
	 * Meşgul saat her yolda dolu saattir ve hiçbir şey yazılmaz.
	 *
	 * @dataProvider writing_paths
	 * @param string $path Yol.
	 */
	public function test_busy_is_refused_when_writing( string $path ): void {
		$id = $this->member_order( array( '15:00' ) )[0];
		$this->busy( '10:00', '10:10' );
		$before = self::everything();
		if ( 'order_pay' === $path ) {
			$e = $this->thrown( RouteException::class, fn() => DefaultsSeed::order( $this->product, array( self::iso( '10:00' ) ) ) );
			$this->assertSame( array( 409, 'mhmtemzilo_slot_taken' ), array( $e->getCode(), $e->getErrorCode() ) );
			$this->assertSame( array( 'taken' => array( self::iso( '10:00' ) ) ), $e->getAdditionalData() );
		} else {
			$res = match ( $path ) {
				'checkout'      => $this->buy( array( '10:00' ) ),
				'admin_add'     => $this->admin_add( '10:00' ),
				'admin_move'    => $this->admin_move( $id, '10:00' ),
				'customer_move' => $this->customer_move( $id, '10:00' ),
			};
			$this->assertSame( array( 409, 'mhmtemzilo_slot_taken' ), array( $res->get_status(), self::code( $res ) ) );
		}
		$this->assertSame( array( '10:00-10:45' ), $this->asked_spans() );
		$this->assertSame( str_starts_with( $path, 'admin' ) ? 'admin' : 'customer', $this->asked[0]['purpose'] );
		$this->assertSame( $before, self::everything() );
	}

	public function test_next_calendar_when_the_first_is_busy(): void {
		$this->busy( '10:00', '10:10', 1 );
		$both = array( 'calendars' => array( 1, 2 ) );
		$this->assertSame( 2, self::on( $this->book( array( '10:00' ), $both )[0] ) );
		$this->assertSame( array( 1, 2 ), array_column( $this->asked, 'calendar' ) );
		$this->thrown( SlotTakenException::class, fn() => $this->book( array( '10:00' ), $both ) );

		// Meşgul olmayan ilk takvim varken ikinciye sorulmaz; iki saat birlikte kalır.
		$this->asked = array();
		$ids         = $this->book( array( '14:00', '15:00' ), $both );
		$this->assertSame( array( 1, 1 ), array_map( array( self::class, 'on' ), $ids ) );
		$this->assertSame( array( 1, 1 ), array_column( $this->asked, 'calendar' ) );
	}

	public function test_not_together_by_busy(): void {
		$this->answer( static fn( array $c ): array => array( 1 === $c['calendar'] ? self::period( '10:00', '10:10' ) : self::period( '11:00', '11:10' ) ) );
		$before = self::everything();
		$both   = array( 'calendars' => array( 1, 2 ) );
		$this->thrown( NotTogetherException::class, fn() => $this->book( array( '10:00', '11:00' ), $both ) );
		$this->assertCount( 4, $this->asked, 'saat ve takvim başına bir kez' );

		add_filter( 'mhmtemzilo_calendars', static fn(): array => array( 1, 2 ) );
		$res = $this->buy( array( '10:00', '11:00' ) );
		$this->assertSame( array( 409, 'mhmtemzilo_not_together' ), array( $res->get_status(), self::code( $res ) ) );
		$this->assertSame( $before, self::everything() );

		// Biri her yerde meşgulse yalnız o saat bildirilir.
		$this->busy( '10:00', '10:10' );
		$e = $this->thrown( SlotTakenException::class, fn() => $this->book( array( '10:00', '11:00' ), $both ) );
		$this->assertSame( array( '10:00' ), array_map( array( self::class, 'clock' ), $e->taken ) );
	}

	// ------------------------------------------------------------------------------------------------ kendi kopyaları

	/**
	 * Kopyası sayılmayacak kendi randevuları olan yollar.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function own_copies(): array {
		$paths = array( 'failed_card_then_transfer', 'lapsed_card_then_transfer', 'other_order_of_the_session', 'order_pay_after_expiry', 'order_pay_new_method', 'admin_move_15_minutes' );
		return array_combine( $paths, array_map( static fn( string $p ): array => array( $p ), $paths ) );
	}

	/**
	 * Eklenti randevuları yabancı takvime kopyalar: müşteri kendi tuttuğu saate, randevu kendi eski saatine takılmaz.
	 *
	 * @dataProvider own_copies
	 * @param string $path Yol.
	 */
	public function test_mirrored_copy_does_not_block( string $path ): void {
		$this->mirror();
		$ok = function ( \WP_REST_Response $res ): void {
			$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		};
		if ( 'admin_move_15_minutes' === $path ) {
			$id = $this->book( array( '10:00' ) )[0];
			$this->assertContains( '10:15', $this->offered_to( 'admin', $id ) );
			$ok( $this->admin_move( $id, '10:15' ) );
			$this->assertSame( '10:15', self::clock( ReservationRepository::find( $id )->startsAt ) );
			$this->assertSame( array( $id ), end( $this->asked )['exclude_reservations'] );
			return;
		}

		$first = $this->buy( array( '10:00' ) );
		$ok( $first );
		$order = wc_get_order( (int) $first->get_data()['order_id'] );
		$old   = (int) DefaultsSeed::rows()[0]['id'];
		if ( 'failed_card_then_transfer' === $path ) {
			$order->update_status( 'failed' );
			$again = $this->resubmit( '10:00', 'bacs' );
			$ok( $again );
			$this->assertSame( $order->get_id(), $again->get_data()['order_id'], 'aynı sipariş' );
		} elseif ( 'lapsed_card_then_transfer' === $path ) {
			$this->assertTrue( ReservationRepository::release( $old, 'expired' ) );
			$ok( $this->buy( array( '10:00' ), 'bacs' ) );
		} elseif ( 'other_order_of_the_session' === $path ) {
			$ok( $this->buy( array( '10:00' ), 'bacs', DefaultsSeed::product( 1 ) ) );
			$this->assertCount( 1, DefaultsSeed::rows( $order->get_id() ), 'başka sipariş' );
		} else {
			if ( 'order_pay_after_expiry' === $path ) {
				$this->assertTrue( ReservationRepository::release( $old, 'expired' ) );
			}
			$order->set_payment_method( 'bacs' );
			$order->save();
			CheckoutFlow::claim( $order );
		}
		$rows = DefaultsSeed::rows();
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'superseded', 'held' ), array_column( $rows, 'status' ) );
		foreach ( $this->asked as $i => $context ) {
			$this->assertSame( $i ? array( $old ) : array(), $context['exclude_reservations'] );
		}
		// Başkasının kopyası sayılır.
		WC()->session->set( 'store_api_draft_order', null );
		$this->thrown( SlotTakenException::class, fn() => $this->book( array( '10:00' ), array( 'calendars' => array( 2 ) ) ) );
	}

	// ------------------------------------------------------------------------------------------------ sorulmayanlar

	/** Yerinde kalan randevu meşgul saate rağmen kalır: yönetici aynı saati yazar, müşteri ödeme yöntemini değiştirir. */
	public function test_unchanged_start_is_not_asked(): void {
		$id    = $this->book( array( '10:00' ) )[0];
		$order = $this->buy( array( '14:00' ) );
		$this->assertSame( 200, $order->get_status() );
		$this->answer( static fn(): array => array( self::period( '10:00', '10:10' ), self::period( '14:00', '14:10' ) ) );

		$this->assertTrue( BusyTimes::holds( ReservationRepository::find( $id ), self::moment( '10:00' ), 1 ) );
		$this->assertFalse( BusyTimes::holds( ReservationRepository::find( $id ), self::moment( '10:00' ), 2 ) );
		$this->assertFalse( BusyTimes::holds( ReservationRepository::find( $id ), self::moment( '10:15' ), 1 ) );

		$this->assertContains( '10:00', $this->offered_to( 'admin', $id ) );
		$this->asked = array();
		$this->assertSame( 200, $this->admin_move( $id, '10:00' )->get_status() );
		$this->assertSame( array(), $this->asked );

		$paid = wc_get_order( (int) $order->get_data()['order_id'] );
		$paid->set_payment_method( 'bacs' );
		$paid->save();
		CheckoutFlow::claim( $paid );
		wp_set_current_user( 0 );
		$again = $this->resubmit( '14:00', 'cod' );
		$this->assertSame( 200, $again->get_status(), (string) wp_json_encode( $again->get_data() ) );
		$this->assertSame( $paid->get_id(), $again->get_data()['order_id'], 'aynı sipariş' );
		$this->assertSame( array(), $this->asked );
		$last = array_filter( DefaultsSeed::rows( $paid->get_id() ), static fn( array $r ): bool => in_array( $r['status'], ReservationRepository::ACTIVE, true ) );
		$this->assertSame( array( 'confirmed' ), array_values( array_column( $last, 'status' ) ) );

		// Aynı siparişin tuttuğu saatin yanına eklenen yeni saat sorulur.
		$this->answer( static fn(): array => array( self::period( '14:00', '14:10' ) ) );
		$two = DefaultsSeed::order( $this->product, array( self::iso( '15:00' ) ), TestCardGateway::ID );
		$this->assertSame( array( '15:00-15:45' ), $this->asked_spans() );
		$this->assertInstanceOf( \WC_Order::class, $two );
	}

	/** Çakışmalı randevu birim tutmaz: kendi saatine dönerken de sorulur. */
	public function test_conflict_booking_is_asked(): void {
		$id = $this->book( array( '10:00' ), array( 'payment_state' => 'paid' ) )[0];
		$this->assertTrue( ReservationRepository::setStatus( $id, 'conflict' ) );
		$this->assertFalse( BusyTimes::holds( ReservationRepository::find( $id ), self::moment( '10:00' ), 1 ) );
		$this->busy( '10:00', '10:10' );
		$this->assertNotContains( '10:00', $this->offered_to( 'admin', $id ) );
		$before = self::everything();
		$res    = $this->admin_move( $id, '10:00' );
		$this->assertSame( array( 409, 'mhmtemzilo_slot_taken' ), array( $res->get_status(), self::code( $res ) ) );
		$this->assertSame( $before, self::everything() );

		$this->busy( '10:35', '10:40' );
		$this->assertNotContains( '10:00', $this->offered_to( 'admin', $id ), 'güncel molasıyla' );
		$this->assertSame( 409, $this->admin_move( $id, '10:00' )->get_status() );
		$this->busy( '10:45', '10:50' );
		$this->assertContains( '10:00', $this->offered_to( 'admin', $id ) );
		$this->assertSame( 200, $this->admin_move( $id, '10:00' )->get_status() );
		$this->assertSame( 'confirmed', ReservationRepository::find( $id )->status );
	}

	/** Ödenmiş randevu meşgul saat yüzünden reddedilmez: ne zamanında gelen ne de geç gelen ödeme sorar. */
	public function test_late_payment_is_not_asked(): void {
		foreach ( array(
			'zamanında' => array( '10:00', false ),
			'geç'       => array( '14:00', true ),
		) as $what => [ $time, $late ] ) {
			remove_all_filters( 'mhmtemzilo_busy_times' );
			$order = (int) $this->buy( array( $time ) )->get_data()['order_id'];
			$id    = (int) DefaultsSeed::rows( $order )[0]['id'];
			if ( $late ) {
				$this->assertTrue( ReservationRepository::release( $id, 'expired' ) );
			}
			$this->busy( '09:00', '17:00' );
			wc_get_order( $order )->payment_complete();
			$r = ReservationRepository::find( $id );
			$this->assertSame( array( 'confirmed', 'paid' ), array( $r->status, $r->paymentState ), $what );
			$this->assertSame( array(), $this->asked, $what );
			WC()->session->set( 'store_api_draft_order', null );
			WC()->session->set( 'order_awaiting_payment', null );
		}
	}

	// ------------------------------------------------------------------------------------------------ bağlam ve hata

	/** Her yol kim için sorduğunu ve kendi randevularını söyler. */
	public function test_purpose_and_context(): void {
		$id = $this->member_order( array( '15:00' ) )[0];
		$this->answer( static fn(): array => array() );
		$steps = array(
			array( fn() => $this->offered_to( 'customer' ), 'customer', array() ),
			array( fn() => $this->offered_to( 'admin' ), 'admin', array() ),
			array( fn() => $this->offered_to( 'customer', $id ), 'customer', array( $id ) ),
			array( fn() => $this->offered_to( 'admin', $id ), 'admin', array( $id ) ),
			array( fn() => $this->buy( array( '09:00' ) ), 'customer', array() ),
			array( fn() => $this->admin_add( '11:00' ), 'admin', array() ),
			array( fn() => $this->admin_move( $id, '14:00' ), 'admin', array( $id ) ),
			array( fn() => $this->customer_move( $id, '16:00' ), 'customer', array( $id ) ),
		);
		foreach ( $steps as $i => [ $work, $purpose, $exclude ] ) {
			$this->asked = array();
			$work();
			$this->assertNotEmpty( $this->asked, 'adım ' . $i );
			foreach ( $this->asked as $c ) {
				$this->assertSame( array( $this->product, 1, $purpose, $exclude ), array( $c['product_id'], $c['calendar'], $c['purpose'], $c['exclude_reservations'] ), 'adım ' . $i );
				$this->assertInstanceOf( \DateTimeImmutable::class, $c['from'] );
				$this->assertInstanceOf( \DateTimeImmutable::class, $c['to'] );
				$this->assertLessThan( $c['to'], $c['from'] );
			}
		}
	}

	/**
	 * Süzgecin atabildikleri.
	 *
	 * @return array<string,array{0:\Throwable}>
	 */
	public static function errors(): array {
		return array(
			'RuntimeException'         => array( new \RuntimeException( 'uzak hizmet' ) ),
			'Exception'                => array( new \Exception( 'uzak hizmet' ) ),
			'TypeError'                => array( new \TypeError( 'uzak hizmet' ) ),
			'LogicException'           => array( new \LogicException( 'uzak hizmet' ) ),
			'InvalidArgumentException' => array( new \InvalidArgumentException( 'uzak hizmet' ) ),
		);
	}

	/**
	 * Süzgeç kilitler tutulurken hata verir: yazı yok, kilit yok; sonraki alım olağan.
	 *
	 * @dataProvider errors
	 * @param \Throwable $error Hata.
	 */
	public function test_throwing_callback_leaves_nothing_behind( \Throwable $error ): void {
		global $wpdb;
		$id     = $this->member_order( array( '15:00', '15:30' ) )[1];
		$before = self::everything();
		$during = array();
		$locks  = array();
		$listen = static function ( $query ) use ( &$locks ) {
			if ( preg_match( "/GET_LOCK\\('([^']+)'/", (string) $query, $m ) ) {
				$locks[ $m[1] ] = true;
			}
			return $query;
		};
		add_filter( 'query', $listen );
		$this->answer(
			static function () use ( $error, $wpdb, &$locks, &$during ): void {
				$during[] = count( array_filter( array_keys( $locks ), static fn( string $n ): bool => null !== $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $n ) ) ) );
				throw $error;
			}
		);
		$check = function ( string $what ) use ( $before, $wpdb, &$locks, &$during ): void {
			$this->assertSame( array( count( $locks ) ), $during, $what . ': kilitler tutulurken soruldu' );
			$this->assertGreaterThan( 0, count( $locks ), $what );
			foreach ( array_keys( $locks ) as $name ) {
				$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $name ) ), $what . ': ' . $name );
			}
			$this->assertSame( $before, self::everything(), $what );
			$locks  = array();
			$during = array();
		};

		$res = $this->buy( array( '10:00' ) );
		$this->assertSame( array( 503, 'mhmtemzilo_busy' ), array( $res->get_status(), self::code( $res ) ) );
		$this->assertStringNotContainsString( 'uzak hizmet', (string) wp_json_encode( $res->get_data() ) );
		$check( 'ödeme' );

		$e = $this->thrown( RouteException::class, fn() => DefaultsSeed::order( $this->product, array( self::iso( '10:00' ) ) ) );
		$this->assertSame( array( 503, 'mhmtemzilo_busy' ), array( $e->getCode(), $e->getErrorCode() ) );
		$check( 'ödeme sayfası' );

		// Taşıma: mola devri ve kardeşin mola silinmesi geri alınır; hata bugünkü gibi yukarı gider.
		foreach ( array( 'admin', 'customer' ) as $by ) {
			$this->assertSame( $error, $this->thrown( \Throwable::class, static fn() => ReservationRepository::reschedule( $id, self::moment( '10:00' ), false, false, null, $by ) ) );
			$check( $by );
		}

		remove_filter( 'query', $listen );
		remove_all_filters( 'mhmtemzilo_busy_times' );
		$this->assertSame( 200, $this->buy( array( '10:00' ) )->get_status() );
		$this->assertTrue( ReservationRepository::reschedule( $id, self::moment( '14:00' ), false, false ) );
	}

	/** Yönetici taşıması: süzgecin hatası "bu durumda değiştirilemez" diye yanıtlanmaz; kaybolan satır öyle yanıtlanır. */
	public function test_admin_move_does_not_hide_a_callback_error(): void {
		global $wpdb;
		$id    = $this->book( array( '10:00' ) )[0];
		$error = new \InvalidArgumentException( 'uzak hizmet' );
		$this->answer(
			static function () use ( $error ): void {
				throw $error;
			}
		);
		$this->assertSame( $error, $this->thrown( \InvalidArgumentException::class, fn() => $this->admin_move( $id, '14:00' ) ) );
		$this->assertSame( '10:00', self::clock( ReservationRepository::find( $id )->startsAt ) );

		remove_all_filters( 'mhmtemzilo_busy_times' );
		$vanish = static function ( $seconds ) use ( $id, $wpdb ) {
			$wpdb->delete( Schema::table( 'occupancy' ), array( 'reservation_id' => $id ) );
			$wpdb->delete( Schema::table( 'reservations' ), array( 'id' => $id ) );
			return $seconds;
		};
		add_filter( 'mhmtemzilo_lock_timeout', $vanish );
		$res = $this->admin_move( $id, '14:00' );
		remove_filter( 'mhmtemzilo_lock_timeout', $vanish );
		$this->assertSame( array( 409, 'mhmtemzilo_invalid_state' ), array( $res->get_status(), self::code( $res ) ) );
	}

	/** Süzgeç yokken hiçbir yolda fazladan sorgu yoktur (yerinde kalan saatte de). */
	public function test_no_callback_costs_nothing(): void {
		$id    = $this->book( array( '10:00' ) )[0];
		$count = static function ( callable $work ): int {
			$before = $GLOBALS['wpdb']->num_queries;
			$work();
			return $GLOBALS['wpdb']->num_queries - $before;
		};
		$move  = static fn() => ReservationRepository::reschedule( $id, self::moment( '10:00' ), false, false );
		$slots = fn() => SlotCalculator::adminSlots( 30, 15, DefaultsSeed::MONDAY, $this->product, array( 1 ), $id );
		$plain = array( $count( $move ), $count( $slots ) );
		$this->answer( static fn(): array => array() );
		$this->assertSame( array( $plain[0] + 1, $plain[1] + 1 ), array( $count( $move ), $count( $slots ) ), 'yalnız "yerini tutuyor mu" okuması' );
		$this->assertInstanceOf( Reservation::class, ReservationRepository::find( $id ) );
	}
}
