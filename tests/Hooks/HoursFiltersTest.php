<?php
/**
 * Çalışma saatlerini değiştiren süzgeçler: `mhmtemzilo_weekly_hours` ve `mhmtemzilo_date_exceptions`.
 *
 * Mağaza (`DefaultsSeed`): Berlin (yazın UTC+2), hafta içi 09:00–12:00 ve 13:00–17:00, süre 30 dk, ara 15 dk; Pazartesi 2031-07-14.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Hooks;

use Automattic\WooCommerce\StoreApi\Exceptions\InvalidCartException;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MhmTemzilo\Availability\HoursSource;
use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Lifecycle\HoldScheduler;
use MhmTemzilo\Lifecycle\PaymentListener;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\DefaultsSeed;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\TestCardGateway;
use MhmTemzilo\Tests\Support\WcLogCapture;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class HoursFiltersTest extends TemziloTestCase {

	use CheckoutFixtures;
	use WcLogCapture;

	/** Pazartesi ve Salı. */
	private const MON = DefaultsSeed::MONDAY;
	private const TUE = DefaultsSeed::TUESDAY;

	/**
	 * Çekirdek seçenekleri yedeği.
	 *
	 * @var array<string,mixed>
	 */
	private array $core_options = array();

	/**
	 * Süzgeçlere gelenler: [kanca, değer, bağlam].
	 *
	 * @var list<array{0:string,1:mixed,2:array<string,mixed>}>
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
		foreach ( array( 'calendars', 'weekly_hours', 'date_exceptions' ) as $hook ) {
			remove_all_filters( 'mhmtemzilo_' . $hook );
		}
		$this->tear_down_checkout();
		DefaultsSeed::restore_core_options( $this->core_options );
		parent::tear_down();
	}

	// ------------------------------------------------------------------------------------------------ yardımcılar

	/**
	 * Süzgecin yanıtını belirler; önceki yanıtın yerine geçer.
	 *
	 * @param string         $hook   Öneksiz ad.
	 * @param callable|mixed $answer Yanıt; Closure ise (değer, bağlam) ile çağrılır.
	 */
	private function answer( string $hook, $answer ): void {
		remove_all_filters( 'mhmtemzilo_' . $hook );
		add_filter(
			'mhmtemzilo_' . $hook,
			function ( $value, $context ) use ( $hook, $answer ) {
				$this->asked[] = array( $hook, $value, $context );
				return $answer instanceof \Closure ? $answer( $value, $context ) : $answer;
			},
			10,
			2
		);
	}

	/**
	 * Her gün aynı aralıklar.
	 *
	 * @param array{0:string,1:string} ...$ranges Aralıklar.
	 * @return list<list<array{from:string,to:string}>>
	 */
	private static function week( array ...$ranges ): array {
		return array_fill(
			0,
			7,
			array_map(
				static fn( array $r ): array => array(
					'from' => $r[0],
					'to'   => $r[1],
				),
				$ranges
			)
		);
	}

	/**
	 * Yeni kaynaktan günün açık aralıkları ("09:00-12:00").
	 *
	 * @param string $date     Yerel gün.
	 * @param int    $calendar Takvim.
	 * @return string[]
	 */
	private function open( string $date, int $calendar = 1 ): array {
		$clock = static fn( int $m ): string => sprintf( '%02d:%02d', intdiv( $m, 60 ), $m % 60 );
		return array_map(
			static fn( array $r ): string => $clock( $r[0] ) . '-' . $clock( $r[1] ),
			( new HoursSource( $date, $date ) )->for( $this->product, $calendar )->ranges( new \DateTimeImmutable( $date, wp_timezone() ) )
		);
	}

	private function bp(): BookableProduct {
		return BookableProduct::from( wc_get_product( $this->product ) );
	}

	/**
	 * Ödeme bloğundan sipariş.
	 *
	 * @param string[] $times  UTC saatler, Pazartesi ("08:00").
	 * @param string   $method Ödeme yöntemi.
	 */
	private function buy( array $times, string $method = TestCardGateway::ID ): \WP_REST_Response {
		WC()->cart->empty_cart();
		$this->assertIsString( WC()->cart->add_to_cart( $this->product, count( $times ) ) );
		$this->settle_session();
		return $this->checkout( array_map( static fn( string $t ): string => self::MON . "T{$t}:00Z", $times ), $method );
	}

	/** Takvim 1 öğleden önce, takvim 2 öğleden sonra açık. */
	private function split_hours(): void {
		$this->answer( 'calendars', array( 1, 2 ) );
		$this->answer( 'weekly_hours', static fn( $week, $c ) => 1 === $c['calendar'] ? self::week( array( '09:00', '12:00' ) ) : self::week( array( '13:00', '17:00' ) ) );
	}

	// ------------------------------------------------------------------------------------------------ haftalık saatler

	/** Geçerli hafta düzenin yerine geçer; eksik ya da bozuk hafta hiç yokmuş gibidir. */
	public function test_weekly_hours_filter(): void {
		$own = array( '09:00-12:00', '13:00-17:00' );
		$this->assertSame( $own, $this->open( self::MON ) );

		// Aralıklar sırasız ve tek haneli yazılabilir; `validate()` düzeltir.
		$this->answer( 'weekly_hours', self::week( array( '14:00', '15:00' ), array( '8:00', '10:00' ) ) );
		$this->assertSame( array( '08:00-10:00', '14:00-15:00' ), $this->open( self::MON, 3 ) );
		$this->assertSame(
			array(
				'product_id' => $this->product,
				'calendar'   => 3,
			),
			$this->asked[0][2]
		);
		$this->assertSame( range( 0, 6 ), array_keys( $this->asked[0][1] ), 'yedi gün verilir' );
		$this->assertSame( $own, array_map( static fn( array $r ): string => $r['from'] . '-' . $r['to'], $this->asked[0][1][0] ) );

		$week = self::week( array( '08:00', '10:00' ) );
		foreach ( array(
			'altı gün'          => array_slice( $week, 0, 6 ),
			'sekiz gün'         => array_merge( $week, array( array() ) ),
			'günler sırasız'    => array_reverse( $week, true ),
			'ters aralık'       => self::week( array( '10:00', '08:00' ) ),
			'çakışan aralıklar' => self::week( array( '08:00', '10:00' ), array( '09:00', '11:00' ) ),
			'çeyrek değil'      => self::week( array( '08:05', '10:00' ) ),
			'aralık dizi değil' => array_fill( 0, 7, array( '08:00-10:00' ) ),
			'saat metin değil'  => array_fill(
				0,
				7,
				array(
					array(
						'from' => new \stdClass(),
						'to'   => array(),
					),
				)
			),
			'metin'             => '08:00-10:00',
			'boş'               => array(),
			'null'              => null,
			'hata nesnesi'      => new \WP_Error( 'x' ),
		) as $what => $bad ) {
			$this->answer( 'weekly_hours', $bad );
			$this->assertSame( $own, $this->open( self::MON ), $what );
		}

		// Yedi boş gün geçerli bir yanıttır: hiç açık değil.
		$this->answer( 'weekly_hours', array_fill( 0, 7, array() ) );
		$this->assertSame( array(), $this->open( self::MON ) );
	}

	// ------------------------------------------------------------------------------------------------ istisnalar

	/** Eklenen istisna geçerlidir; bozuk kayıtlar tek tek atılır. */
	public function test_exceptions_filter(): void {
		$closed = static fn( $date, array $over = array() ): array => array_merge(
			array(
				'date'      => $date,
				'from_time' => null,
				'to_time'   => null,
				'type'      => 'closed',
			),
			$over
		);
		$this->answer( 'date_exceptions', static fn( $rows ) => array_merge( $rows, array( $closed( self::MON ) ) ) );
		$this->assertSame( array(), $this->open( self::MON ), 'eklenen kapalı gün kapatır' );
		$this->assertSame(
			array(
				'product_id' => $this->product,
				'calendar'   => 1,
				'from'       => self::MON,
				'to'         => self::MON,
			),
			$this->asked[0][2]
		);
		$this->assertSame( array( '09:00-10:00', '11:00-12:00', '13:00-17:00' ), $this->open( self::TUE ), 'kayıtlı istisna durur; başka günün istisnası sayılmaz' );
		$this->assertSame(
			array(
				array(
					'date'      => self::TUE,
					'from_time' => '10:00',
					'to_time'   => '11:00',
					'type'      => 'closed',
				),
			),
			$this->asked[1][1],
			'kimlik ve not verilmez'
		);

		$bad = array(
			$closed( self::MON, array( 'type' => 'holiday' ) ),
			$closed( self::MON, array( 'type' => null ) ),
			$closed( self::MON, array( 'from_time' => '09:00' ) ),
			$closed(
				self::MON,
				array(
					'from_time' => '09:07',
					'to_time'   => '10:00',
				)
			),
			$closed(
				self::MON,
				array(
					'from_time' => '11:00',
					'to_time'   => '10:00',
				)
			),
			$closed(
				self::MON,
				array(
					'from_time' => array(),
					'to_time'   => new \stdClass(),
				)
			),
			$closed( '2031-07-32' ),
			$closed( '14.07.2031' ),
			$closed( null ),
			$closed( new \DateTimeImmutable( self::MON ) ),
			array( 'type' => 'closed' ),
			'kapalı',
			null,
		);
		$this->answer( 'date_exceptions', $bad );
		$this->assertSame( array( '09:00-12:00', '13:00-17:00' ), $this->open( self::MON ), 'hepsi atılır' );

		$good = $closed(
			self::MON,
			array(
				'from_time' => '9:00',
				'to_time'   => '10:00',
			)
		);
		$this->answer( 'date_exceptions', array_merge( $bad, array( $good ) ) );
		$this->assertSame( array( '10:00-12:00', '13:00-17:00' ), $this->open( self::MON ), 'gerisi sayılır' );

		// Aralık dışı günler: kaynağın kendi günleri değişmez.
		$this->answer( 'date_exceptions', array( $closed( '2031-07-13' ), $closed( self::TUE ) ) );
		$source = ( new HoursSource( self::MON, self::MON ) )->for( $this->product, 1 );
		$this->assertCount( 2, $source->ranges( new \DateTimeImmutable( self::MON, wp_timezone() ) ) );

		$this->answer( 'date_exceptions', 'kapalı' );
		$this->assertSame( array( '09:00-10:00', '11:00-12:00', '13:00-17:00' ), $this->open( self::TUE ), 'dizi değilse özgün liste' );
		$this->answer( 'date_exceptions', array() );
		$this->assertSame( array( '09:00-12:00', '13:00-17:00' ), $this->open( self::TUE ), 'istisna kaldırılabilir' );
	}

	/** 501 randevu, iki sayfa: süzgeç randevu başına değil sayfa başına, yalnız o sayfanın günleri için sorulur. */
	public function test_exceptions_are_asked_only_for_the_page(): void {
		global $wpdb;
		$start  = new \DateTimeImmutable( self::MON . 'T07:00:00Z' );
		$values = array();
		for ( $i = 0; $i < 501; $i++ ) {
			$at       = $start->modify( '+' . intdiv( $i, 10 ) . ' days' )->modify( '+' . ( $i % 10 * 15 ) . ' minutes' );
			$values[] = $wpdb->prepare( "(%d, %d, %s, %s, 'confirmed', 'manual', %s, %s, %s)", 1, $this->product, $at->format( 'Y-m-d H:i:s' ), $at->modify( '+30 minutes' )->format( 'Y-m-d H:i:s' ), md5( (string) $i ), '2031-07-07 06:00:00', '2031-07-07 06:00:00' );
			$last     = $at->format( 'Y-m-d' );
		}
		$this->assertSame( 501, $wpdb->query( 'INSERT INTO ' . Schema::table( 'reservations' ) . ' (resource_id, product_id, starts_at, ends_at, status, payment_state, token, created_at, updated_at) VALUES ' . implode( ',', $values ) ) ); // phpcs:ignore WordPress.DB -- test verisi; değerler hazırlanmış.
		$ids = array_map( 'intval', $wpdb->get_col( 'SELECT id FROM ' . Schema::table( 'reservations' ) . ' ORDER BY starts_at, id' ) ); // phpcs:ignore WordPress.DB -- test.

		$this->answer( 'weekly_hours', self::week( array( '09:00', '17:00' ) ) );
		$this->answer(
			'date_exceptions',
			static fn( $rows, $c ) => array(
				array(
					'date' => $c['to'],
					'type' => 'closed',
				),
			)
		);
		$week  = self::week( array( '09:00', '17:00' ) );
		$out   = DefaultsSeed::admin( 'PUT', '/schedule', array( 'days' => $week ) )['outside_hours'];
		$asked = array_column( array_filter( $this->asked, static fn( array $a ): bool => 'date_exceptions' === $a[0] ), 2 );
		$this->assertSame(
			array( array( self::MON, '2031-09-01' ), array( '2031-09-02', '2031-09-02' ) ),
			array_map( static fn( array $c ): array => array( $c['from'], $c['to'] ), $asked )
		);
		$this->assertSame( '2031-09-02', $last );
		$this->assertCount( 4, $this->asked, 'sayfa başına bir kez' );
		$this->assertSame( array_slice( $ids, 490 ), $out, 'her sayfanın kapatılan son günü' );
	}

	/** Süzgeç ürün ve takvim başına bir kez sorulur; daraltılan kaynak kendi günleri için yeniden sorar. */
	public function test_answers_are_remembered_per_product_and_calendar(): void {
		$this->answer( 'weekly_hours', static fn( $week ) => $week );
		$this->answer( 'date_exceptions', static fn( $rows ) => $rows );
		$source = new HoursSource( self::MON, self::TUE );
		foreach ( array( array( 11, 1 ), array( 11, 1 ), array( 11, 2 ), array( 12, 1 ), array( 11, 2 ) ) as [ $product, $calendar ] ) {
			$source->for( $product, $calendar );
		}
		$this->assertCount( 6, $this->asked );
		$source->narrow( self::TUE, self::TUE )->for( 11, 1 );
		$this->assertCount( 8, $this->asked );
		$this->assertSame( array( self::TUE, self::TUE ), array( $this->asked[7][2]['from'], $this->asked[7][2]['to'] ) );
		$source->for( 11, 1 );
		$this->assertCount( 8, $this->asked );
	}

	// ------------------------------------------------------------------------------------------------ takvime göre ayrı saatler

	/** Biri kapalı, biri açık: gün açıktır, hangisi sonda gelirse gelsin. */
	public function test_day_is_open_when_one_calendar_is(): void {
		$this->answer( 'weekly_hours', static fn( $week, $c ) => 1 === $c['calendar'] ? array_fill( 0, 7, array() ) : $week );
		foreach ( array( array( 1, 2 ), array( 2, 1 ) ) as $calendars ) {
			$this->assertSame(
				array(
					array(
						'date' => self::MON,
						'open' => true,
						'free' => 14,
					),
				),
				SlotCalculator::days( $this->bp(), $calendars, self::MON, self::MON )
			);
			$this->assertCount( 14, SlotCalculator::seatSlots( $this->bp(), $calendars, self::MON ) );
		}
		$this->assertFalse( SlotCalculator::days( $this->bp(), array( 1 ), self::MON, self::MON )[0]['open'] );
	}

	/** Süzgeçten gelen gerçek saatlerle: her saat bir takvimde var, ikisi birlikte hiçbirinde. */
	public function test_not_together_by_hours_of_the_filter(): void {
		$this->split_hours();
		$this->assertCount( 14, SlotCalculator::seatSlots( $this->bp(), array( 1, 2 ), self::MON ), 'seçici ikisini birleştirir' );
		$res = $this->buy( array( '08:00', '12:00' ) );
		$this->assertSame( array( 409, 'mhmtemzilo_not_together' ), array( $res->get_status(), self::code( $res ) ) );
		$this->assertSame( array(), DefaultsSeed::rows() );

		foreach ( array(
			'08:00' => 1,
			'12:00' => 2,
		) as $time => $calendar ) {
			$res = $this->buy( array( $time ) );
			$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
			$rows = DefaultsSeed::rows( (int) $res->get_data()['order_id'] );
			$this->assertSame( $calendar, (int) end( $rows )['resource_id'] );
			WC()->session->set( 'store_api_draft_order', null );
			WC()->session->set( 'order_awaiting_payment', null );
		}
		$res = $this->buy( array( '06:30' ) );
		$this->assertSame( array( 400, 'mhmtemzilo_not_bookable' ), array( $res->get_status(), self::code( $res ) ) );
	}

	/** Yönetici ekleme ve taşıma da takvimin kendi saatlerine bağlıdır. */
	public function test_admin_follows_the_hours_of_the_calendar(): void {
		$this->split_hours();
		$morning = DefaultsSeed::manual( $this->product, self::MON . 'T08:00:00Z' );
		$evening = DefaultsSeed::manual( $this->product, self::MON . 'T13:00:00Z' );
		$this->assertSame( array( 1, 2 ), array( ReservationRepository::find( $morning )->resourceId, ReservationRepository::find( $evening )->resourceId ) );
		$this->assertFalse( SlotCalculator::isAdminBookable( 30, new \DateTimeImmutable( self::MON . 'T13:00:00Z' ), $this->product, 1 ) );
		$slots = DefaultsSeed::admin(
			'GET',
			'/availability',
			array(
				'day'                 => self::MON,
				'exclude_reservation' => $evening,
			)
		)['slots'];
		$this->assertSame( '13:00', $slots[0]['label'] );
	}

	// ------------------------------------------------------------------------------------------------ hata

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
	 * Seçim doğrulanırken süzgeç hata verir: alma ile aynı yanıt, hatanın metni müşteriye gitmez.
	 *
	 * @dataProvider errors
	 * @param \Throwable $error Hata.
	 */
	public function test_checkout_answers_busy_when_a_callback_throws( \Throwable $error ): void {
		foreach ( array( 'weekly_hours', 'calendars' ) as $hook ) {
			$log = self::capture_wc_log();
			$this->answer(
				$hook,
				static function () use ( $error ): void {
					throw $error;
				}
			);
			$res = $this->buy( array( '08:00' ) );
			remove_all_filters( 'mhmtemzilo_' . $hook );
			self::release_wc_log();
			$this->assertSame( array( 503, 'mhmtemzilo_busy' ), array( $res->get_status(), self::code( $res ) ), $hook );
			$this->assertStringNotContainsString( 'uzak hizmet', (string) wp_json_encode( $res->get_data() ) );
			$this->assertStringContainsString( 'uzak hizmet', (string) wp_json_encode( $log->lines ), 'ayrıntı günlükte' );
			$this->assertSame( array(), DefaultsSeed::rows() );
		}
	}

	/** WooCommerce'in beklediği istisnalar olduğu gibi geçer. */
	public function test_route_exceptions_of_a_callback_pass_through(): void {
		foreach ( array(
			'my_rule' => new RouteException( 'my_rule', 'Kendi iletim', 418 ),
			'my_cart' => new InvalidCartException( 'my_cart', new \WP_Error( 'my_cart', 'Sepet iletim' ) ),
		) as $code => $error ) {
			$this->answer(
				'weekly_hours',
				static function () use ( $error ): void {
					throw $error;
				}
			);
			$res = $this->buy( array( '08:00' ) );
			$this->assertSame( $code, self::code( $res ) );
			$this->assertNotSame( 503, $res->get_status() );
		}
	}

	/** Geçmiş saatte elle ekleme: saatlere bakmadan ret. */
	public function test_admin_add_in_the_past_reads_no_hours(): void {
		$this->answer( 'date_exceptions', static fn( $rows ) => $rows );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$reads  = 0;
		$table  = Schema::table( 'exceptions' );
		$listen = static function ( $query ) use ( &$reads, $table ) {
			$reads += str_contains( (string) $query, $table ) ? 1 : 0;
			return $query;
		};
		foreach ( array(
			'2031-07-07T05:45:00Z' => 0, // Şimdi 06:00Z.
			'2031-07-07T06:10:00Z' => 1, // Izgarada değil.
		) as $slot => $expected ) {
			$req = new \WP_REST_Request( 'POST', '/mhmtemzilo/v1/admin/appointments' );
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body(
				(string) wp_json_encode(
					array(
						'product_id' => $this->product,
						'slot'       => $slot,
						'customer'   => array( 'name' => 'Fixture Müşteri' ),
					)
				)
			);
			$this->asked = array();
			$reads       = 0;
			add_filter( 'query', $listen );
			$res = rest_do_request( $req );
			remove_filter( 'query', $listen );
			$this->assertSame( array( 400, 'mhmtemzilo_invalid_slot' ), array( $res->get_status(), self::code( $res ) ) );
			$this->assertSame( array( $expected, $expected ), array( $reads, count( $this->asked ) ), $slot );
		}
	}

	/**
	 * Geç ödeme dolu bir gruba dönerken saatler sorulur (katılım ızgarası) ve süzgeç hata verir: ödenmiş randevu kaybolmaz,
	 * sipariş yeniden denenir.
	 *
	 * @dataProvider errors
	 * @param \Throwable $error Hata.
	 */
	public function test_late_payment_is_retried_when_a_callback_throws( \Throwable $error ): void {
		$this->product = DefaultsSeed::product( 5 );
		$res           = $this->buy( array( '08:00' ) );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$order = (int) $res->get_data()['order_id'];
		$id    = (int) DefaultsSeed::rows( $order )[0]['id'];
		$this->assertTrue( ReservationRepository::release( $id, 'expired' ) );
		DefaultsSeed::manual( $this->product, self::MON . 'T08:00:00Z' );
		$this->answer(
			'weekly_hours',
			static function () use ( $error ): void {
				throw $error;
			}
		);
		wc_get_order( $order )->payment_complete();
		$this->assertSame( 'expired', ReservationRepository::find( $id )->status );
		$this->assertTrue(
			as_has_scheduled_action(
				PaymentListener::SYNC_HOOK,
				array(
					'order_id' => $order,
					'attempt'  => 1,
				),
				HoldScheduler::GROUP
			)
		);
		remove_all_filters( 'mhmtemzilo_weekly_hours' );
		PaymentListener::sync( $order, 1 );
		$this->assertSame( array( 'confirmed', 'paid' ), array( ReservationRepository::find( $id )->status, ReservationRepository::find( $id )->paymentState ) );
	}
}
