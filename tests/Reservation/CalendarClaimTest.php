<?php
/**
 * Birden çok takvim, yazma tarafı: alım hangi takvime gider, hangi kilitler alınır, kayıtlı randevu takviminde kalır.
 *
 * Mağaza (`DefaultsSeed`): Berlin, hafta içi 09:00–12:00 ve 13:00–17:00, süre 30 dk, ara 15 dk; gün Pazartesi 2031-07-14.
 * Saatler yerel yazılır. Alımlar `SlotValidator`'ın kendisiyle doğrulanır.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Reservation;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Checkout\SlotValidator;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Lifecycle\OrderPayGuard;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\LockBusyException;
use MhmTemzilo\Reservation\NotTogetherException;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SameOrderStartException;
use MhmTemzilo\Reservation\SlotTakenException;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\DefaultsSeed;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\TestCardGateway;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- test yardımcıları özel tabloları doğrudan okur; tablo adları Schema'dan.
// phpcs:disable WordPress.DB.RestrictedFunctions -- bağımsız bağlantılar (mysqli) yalnız test için.

class CalendarClaimTest extends TemziloTestCase {

	use CheckoutFixtures;

	private const ORDER = 501;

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
		remove_all_filters( 'mhmtemzilo_lock_timeout' );
		wp_set_current_user( 0 );
		$this->tear_down_checkout();
		DefaultsSeed::restore_core_options( $this->core_options );
		parent::tear_down();
	}

	// ------------------------------------------------------------------------------------------------ yardımcılar

	/**
	 * Yerel saat → an.
	 *
	 * @param string $time "10:00".
	 */
	private static function local( string $time ): \DateTimeImmutable {
		return new \DateTimeImmutable( DefaultsSeed::MONDAY . ' ' . $time, new \DateTimeZone( DefaultsSeed::TIMEZONE ) );
	}

	/**
	 * Yerel saat → `Y-m-dTH:i:sZ`.
	 *
	 * @param string $time "10:00".
	 */
	private static function iso( string $time ): string {
		return SlotValidator::iso( self::local( $time ) );
	}

	/**
	 * Alım isteği: onaylı, işletmede ödenecek.
	 *
	 * @param string[]            $times     Yerel saatler.
	 * @param int[]               $calendars Aday takvimler.
	 * @param array<string,mixed> $over      Ezmeler.
	 * @return array<string,mixed>
	 */
	private function req( array $times, array $calendars, array $over = array() ): array {
		return array_merge(
			array(
				'product_id'    => $this->product,
				'calendars'     => $calendars,
				'slots'         => array_map( array( self::class, 'local' ), $times ),
				'duration'      => 30,
				'buffer'        => 15,
				'status'        => 'confirmed',
				'payment_state' => 'on_site',
			),
			$over
		);
	}

	/**
	 * Kart tutması olarak ezmeler.
	 *
	 * @return array<string,mixed>
	 */
	private static function held(): array {
		return array(
			'status'          => 'held',
			'payment_state'   => 'pending',
			'hold_expires_at' => Clock::now()->modify( '+45 minutes' ),
		);
	}

	/**
	 * Takvimdeki saatleri, siparişin satırlarına dokunmadan alır.
	 *
	 * @param string[]            $times    Yerel saatler.
	 * @param int                 $calendar Takvim.
	 * @param array<string,mixed> $over     Ezmeler.
	 * @return list<int>
	 */
	private function book( array $times, int $calendar, array $over = array() ): array {
		return ReservationRepository::claim( $this->req( $times, array( $calendar ), $over ) );
	}

	/**
	 * Ödemedeki gibi doğrulayan geri çağrı.
	 *
	 * @param array<string,mixed> $req İstek.
	 */
	private function validator( array $req ): callable {
		$p = BookableProduct::from( wc_get_product( $req['product_id'] ) );
		$this->assertNotNull( $p );
		return static fn( array $slots, ?array $assigned ): array => SlotValidator::validate( $p, array_map( array( SlotValidator::class, 'iso' ), $slots ), count( $slots ), $req['calendars'], $assigned );
	}

	/**
	 * Ana ödeme yolu.
	 *
	 * @param array<string,mixed> $req İstek.
	 * @return array{ids:list<int>,reused:bool}
	 */
	private function checkout_claim( array $req ): array {
		return ReservationRepository::claimForCheckoutDraft( self::ORDER, $req, $this->validator( $req ) );
	}

	/**
	 * Ödeme sayfası yolu.
	 *
	 * @param array<string,mixed> $req İstek.
	 * @return array{ids:list<int>,reused:bool}
	 */
	private function pay_claim( array $req ): array {
		return ReservationRepository::claimForOrderPay( self::ORDER, $req, $this->validator( $req ) );
	}

	/**
	 * Randevunun takvimi.
	 *
	 * @param int $id Rezervasyon.
	 */
	private static function on( int $id ): int {
		return (int) ReservationRepository::find( $id )?->resourceId;
	}

	/**
	 * Satırların özeti: "10:00 confirmed on 2, 3 units on 2" (yerel saat, başlangıca göre).
	 *
	 * @param int|null $order Yalnız bu sipariş (null = hepsi).
	 * @return list<string>
	 */
	private static function table( ?int $order = null ): array {
		global $wpdb;
		$out = array();
		foreach ( DefaultsSeed::rows( $order ) as $r ) {
			$units = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, GROUP_CONCAT(DISTINCT resource_id ORDER BY resource_id) AS calendars FROM ' . Schema::table( 'occupancy' ) . ' WHERE reservation_id = %d', $r['id'] ), ARRAY_A );
			$start = ( new \DateTimeImmutable( (string) $r['starts_at'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( DefaultsSeed::TIMEZONE ) );
			$out[] = sprintf( '%s %s on %d', $start->format( 'H:i' ), $r['status'], $r['resource_id'] ) . ( $units['n'] ? sprintf( ', %d units on %s', $units['n'], $units['calendars'] ) : '' );
		}
		return $out;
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
	 * Takvimin birimleri: "birim|rezervasyon".
	 *
	 * @param int $calendar Takvim.
	 * @return string[]
	 */
	private static function units_of( int $calendar ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( "SELECT CONCAT(unit_start, '|', reservation_id) FROM " . Schema::table( 'occupancy' ) . ' WHERE resource_id = %d ORDER BY unit_start, seat', $calendar ) );
	}

	/**
	 * Deponun iş sırasında aldığı adlı kilitler, sırayla: ad (öneksiz) ve bekleme süresi. Her biri sonunda boştur. COMMIT'ten
	 * sonra e-posta gönderiminin aldığı sipariş başına `mail_` kilidi sayılmaz.
	 *
	 * @param callable $work İş.
	 * @return list<array{0:string,1:int}>
	 */
	private function locks( callable $work ): array {
		global $wpdb;
		$seen   = array();
		$listen = static function ( $query ) use ( &$seen ) {
			if ( preg_match( "/GET_LOCK\\('([^']+)', (\\d+)\\)/", (string) $query, $m ) && ! str_contains( $m[1], '_mail_' ) ) {
				$seen[] = array( $m[1], (int) $m[2] );
			}
			return $query;
		};
		add_filter( 'query', $listen );
		try {
			$work();
		} finally {
			remove_filter( 'query', $listen );
		}
		$out = array();
		foreach ( $seen as [ $name, $wait ] ) {
			$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $name ) ), $name . ' bırakılmadı' );
			$out[] = array( substr( $name, strlen( $wpdb->prefix . 'mhmtemzilo_' ) ), $wait );
		}
		return $out;
	}

	/** Bağımsız bağlantı. */
	private function rival(): \mysqli {
		$rival = mysqli_init();
		$this->assertTrue( @mysqli_real_connect( $rival, DB_HOST, DB_USER, DB_PASSWORD, DB_NAME ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- test bağlantısı.
		return $rival;
	}

	/**
	 * Takvim kilidini başka bağlantıyla alır.
	 *
	 * @param int $calendar Takvim.
	 */
	private function hold_calendar( int $calendar ): \mysqli {
		$rival = $this->rival();
		$got   = mysqli_query( $rival, sprintf( "SELECT GET_LOCK('%s', 0)", self::lock_name( $calendar ) ) );
		$this->assertSame( '1', (string) mysqli_fetch_row( $got )[0] );
		return $rival;
	}

	private static function lock_name( int $calendar ): string {
		return $GLOBALS['wpdb']->prefix . 'mhmtemzilo_res_' . $calendar;
	}

	/**
	 * Siparişin adlı kilidi istenirken (ilk okumadan sonra, işlemden önce) bir kez iş yapar.
	 *
	 * @param string   $lock Kilit adının sonu.
	 * @param callable $work İş.
	 */
	private static function when_locking( string $lock, callable $work ): void {
		$done = false;
		add_filter(
			'query',
			static function ( $query ) use ( $lock, $work, &$done ) {
				if ( ! $done && str_contains( (string) $query, "GET_LOCK('" . $GLOBALS['wpdb']->prefix . 'mhmtemzilo_' . $lock . "'" ) ) {
					$done = true;
					$work();
				}
				return $query;
			}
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

	/**
	 * Dolu saatler (yerel).
	 *
	 * @param SlotTakenException $e İstisna.
	 * @return string[]
	 */
	private static function taken( SlotTakenException $e ): array {
		return array_map( static fn( \DateTimeImmutable $t ): string => $t->setTimezone( new \DateTimeZone( DefaultsSeed::TIMEZONE ) )->format( 'H:i' ), $e->taken );
	}

	/**
	 * Süzgecin yanıtını belirler; önceki yanıtın yerine geçer.
	 *
	 * @param mixed $answer Yanıt.
	 */
	private function answer( $answer ): void {
		remove_all_filters( 'mhmtemzilo_calendars' );
		add_filter(
			'mhmtemzilo_calendars',
			function ( $calendars, $context ) use ( $answer ) {
				$this->asked[] = $context;
				return $answer;
			},
			10,
			2
		);
	}

	/**
	 * Ödeme bloğundan sipariş.
	 *
	 * @param string[] $times  Yerel saatler.
	 * @param string   $method Ödeme yöntemi.
	 */
	private function buy( array $times, string $method = TestCardGateway::ID ): \WP_REST_Response {
		WC()->cart->empty_cart();
		$this->assertIsString( WC()->cart->add_to_cart( $this->product, count( $times ) ) );
		return $this->checkout( array_map( array( self::class, 'iso' ), $times ), $method );
	}

	// ------------------------------------------------------------------------------------------------ hangi takvim

	/** İki hizmet aynı anda, iki takvimde; üçüncüsüne yer yok. */
	public function test_two_services_same_moment(): void {
		$this->book( array( '10:00' ), 1 );
		$other = DefaultsSeed::product( 1 );
		$b     = ReservationRepository::claim( $this->req( array( '10:00' ), array( 1, 2 ), array( 'product_id' => $other ) ) );
		$this->assertSame( 2, self::on( $b[0] ) );
		$this->assertSame( array( '10:00 confirmed on 1, 3 units on 1', '10:00 confirmed on 2, 3 units on 2' ), self::table() );
		$before = self::everything();
		$e      = $this->thrown( SlotTakenException::class, fn() => ReservationRepository::claim( $this->req( array( '10:00' ), array( 1, 2 ), array( 'product_id' => DefaultsSeed::product( 1 ) ) ) ) );
		$this->assertSame( array( '10:00' ), self::taken( $e ) );
		$this->assertSame( $before, self::everything() );
	}

	public function test_preference_order(): void {
		$this->assertSame( 2, self::on( $this->checkout_claim( $this->req( array( '10:00' ), array( 2, 1 ) ) )['ids'][0] ) );
		$this->assertSame( 3, self::on( ReservationRepository::claim( $this->req( array( '10:00' ), array( 3, 2 ) ) )[0] ) );
	}

	public function test_several_times_stay_together(): void {
		$this->book( array( '10:00' ), 1 );
		$out = $this->checkout_claim( $this->req( array( '10:00', '11:00' ), array( 1, 2 ) ) );
		$this->assertFalse( $out['reused'] );
		$this->assertSame( array( 2, 2 ), array_map( array( self::class, 'on' ), $out['ids'] ) );
	}

	public function test_not_together_by_seats(): void {
		$this->book( array( '10:00' ), 1 );
		$this->book( array( '11:00' ), 2 );
		$before = self::everything();
		$req    = $this->req( array( '10:00', '11:00' ), array( 1, 2 ) );
		$this->thrown( NotTogetherException::class, fn() => $this->checkout_claim( $req ) );
		$this->thrown( NotTogetherException::class, fn() => $this->pay_claim( $req ) );
		$this->thrown( NotTogetherException::class, fn() => ReservationRepository::replaceForOrder( self::ORDER, $req ) );
		$this->assertSame( $before, self::everything() );
	}

	/** Çalışma saatleri ayrı: hiçbir takvim ikisini birden sunmaz. Her saat bir yerde boşsa "birlikte olmaz", değilse "dolu". */
	public function test_not_together_by_hours(): void {
		$req    = $this->req( array( '10:00', '11:00' ), array( 1, 2 ) );
		$offers = static fn( array $offers ): callable => static fn( array $slots ): array => array(
			'slots'  => $slots,
			'offers' => $offers,
		);
		$claim  = fn( array $o ): callable => static fn() => ReservationRepository::claimForCheckoutDraft( self::ORDER, $req, $offers( $o ) );
		$split  = array(
			1 => array( 0 ),
			2 => array( 1 ),
		);
		$this->thrown( NotTogetherException::class, $claim( $split ) );

		$this->book( array( '11:00' ), 2 );
		$this->assertSame( array( '11:00' ), self::taken( $this->thrown( SlotTakenException::class, $claim( $split ) ) ) );

		// 1. takvim ikisini de sunar ama 10:00 orada dolu; 2. takvim yalnız 10:00'ı sunar ve boş: karışık nedenler.
		$this->book( array( '10:00' ), 1 );
		$mixed = array(
			1 => array( 0, 1 ),
			2 => array( 0 ),
		);
		$this->thrown( NotTogetherException::class, $claim( $mixed ) );
		$this->assertCount( 2, self::table() );
	}

	public function test_one_time_full_everywhere_is_taken(): void {
		$this->book( array( '10:00' ), 1 );
		$this->book( array( '10:00' ), 2 );
		$e = $this->thrown( SlotTakenException::class, fn() => $this->checkout_claim( $this->req( array( '10:00', '11:00' ), array( 1, 2 ) ) ) );
		$this->assertSame( array( '10:00' ), self::taken( $e ) );
	}

	/** Hiçbiri sığmazsa en az reddi olan takvimin dolu saatleri bildirilir. */
	public function test_fewest_refusals_are_reported(): void {
		$this->book( array( '10:00', '11:00' ), 1 );
		$this->book( array( '11:00' ), 2 );
		$e = $this->thrown( SlotTakenException::class, fn() => $this->checkout_claim( $this->req( array( '10:00', '11:00' ), array( 1, 2 ) ) ) );
		$this->assertSame( array( '11:00' ), self::taken( $e ) );
	}

	public function test_missing_calendars_are_refused(): void {
		$req = $this->req( array( '10:00' ), array( 1 ) );
		foreach ( array( null, 1, '1', array( 'a' => 1 ), array( 0 ), array( '2' ) ) as $bad ) {
			$e = $this->thrown( \InvalidArgumentException::class, static fn() => ReservationRepository::claim( array_merge( $req, array( 'calendars' => $bad ) ) ) );
			$this->assertSame( 'mhmtemzilo_invalid_claim', $e->getMessage() );
		}
		unset( $req['calendars'] );
		$this->thrown( \InvalidArgumentException::class, static fn() => ReservationRepository::claim( $req ) );
		$this->assertSame( array(), self::table() );
	}

	// ------------------------------------------------------------------------------------------------ ödeme yolları

	/** Kimse hizmet edemiyor: ödeme reddedilir. */
	public function test_empty_list_is_refused(): void {
		$this->answer( array() );
		$res = $this->buy( array( '10:00' ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_not_bookable', self::code( $res ) );

		// Yalnız alma sırasında boş (yakalama geçmiş): aynı ret.
		$e = $this->thrown( RouteException::class, fn() => DefaultsSeed::order( $this->product, array( self::iso( '10:00' ) ) ) );
		$this->assertSame( 'mhmtemzilo_not_bookable', $e->getErrorCode() );
		$this->assertSame( 400, $e->getCode() );
		$this->assertSame( array(), self::table() );
	}

	/** Yakalama isteği ve siparişi, alma yalnız siparişi verir. */
	public function test_checkout_asks_with_request_and_order(): void {
		$this->answer( array( 2, 1 ) );
		$res = $this->buy( array( '10:00', '10:30' ) );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$this->assertSame( array( '10:00 held on 2, 2 units on 2', '10:30 held on 2, 3 units on 2' ), self::table() );
		$this->assertCount( 2, $this->asked );
		foreach ( $this->asked as $context ) {
			$this->assertSame( array( $this->product, 0, 'customer' ), array( $context['product_id'], $context['variation_id'], $context['purpose'] ) );
			$this->assertInstanceOf( \WC_Order::class, $context['order'] );
			$this->assertSame( (int) $res->get_data()['order_id'], $context['order']->get_id() );
		}
		$this->assertInstanceOf( \WP_REST_Request::class, $this->asked[0]['request'] );
		$this->assertNull( $this->asked[1]['request'] );
	}

	/** 409 ve kendi iletisi; ödeme sayfasında düz bildirim. */
	public function test_not_together_reaches_the_customer(): void {
		$this->book( array( '10:00' ), 1 );
		$this->book( array( '11:00' ), 2 );
		$this->answer( array( 1, 2 ) );
		$text = 'These times cannot be booked together. Please choose other times.';
		$res  = $this->buy( array( '10:00', '11:00' ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_not_together', self::code( $res ) );
		$this->assertSame( $text, $res->get_data()['message'] );
		$this->assertCount( 2, self::table() );

		$order = wc_create_order();
		$order->add_product( wc_get_product( $this->product ), 2 );
		$order->set_payment_method( 'cod' );
		$order->update_meta_data( CheckoutFlow::META_REQUESTED, array( self::iso( '10:00' ), self::iso( '11:00' ) ) );
		$order->calculate_totals();
		$order->save();
		wc_clear_notices();
		OrderPayGuard::beforePay( $order );
		$this->assertSame( array( $text ), array_column( wc_get_notices( 'error' ), 'notice' ) );
		$this->assertCount( 2, self::table() );
	}

	public function test_admin_add_uses_the_list(): void {
		$add = function (): \WP_REST_Response {
			$req = new \WP_REST_Request( 'POST', '/mhmtemzilo/v1/admin/appointments' );
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body(
				(string) wp_json_encode(
					array(
						'product_id' => $this->product,
						'slot'       => self::iso( '10:00' ),
						'customer'   => array( 'name' => 'Fixture Müşteri' ),
					)
				)
			);
			return rest_do_request( $req );
		};
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->answer( array( 2, 1 ) );
		$this->assertSame( 2, $add()->get_data()['calendar'] );
		$this->assertSame( 1, $add()->get_data()['calendar'] );
		$this->assertSame( array( 'admin', 'admin' ), array_column( $this->asked, 'purpose' ) );
		$this->assertInstanceOf( \WP_REST_Request::class, $this->asked[0]['request'] );
		$full = $add();
		$this->assertSame( array( 409, 'mhmtemzilo_slot_taken' ), array( $full->get_status(), self::code( $full ) ) );
		$this->answer( array() );
		$none = $add();
		$this->assertSame( array( 400, 'mhmtemzilo_invalid_slot' ), array( $none->get_status(), self::code( $none ) ) );
		$this->assertCount( 2, self::table() );
	}

	public function test_paid_row_is_returned(): void {
		$ids = $this->book(
			array( '10:00' ),
			2,
			array(
				'order_id'      => self::ORDER,
				'payment_state' => 'paid',
			)
		);
		$req = $this->req( array( '10:00' ), array( 1 ), self::held() );
		foreach ( array( $this->pay_claim( $req ), $this->checkout_claim( $req ) ) as $out ) {
			$this->assertSame(
				array(
					'ids'    => $ids,
					'reused' => true,
				),
				$out
			);
		}
		$this->assertSame( array( '10:00 confirmed on 2, 3 units on 2' ), self::table() );
	}

	public function test_order_pay_keeps_calendar_outside_the_list(): void {
		$ids = $this->book( array( '10:00' ), 2, array( 'order_id' => self::ORDER ) + self::held() );
		$out = $this->pay_claim( $this->req( array( '10:00' ), array( 1 ), self::held() ) );
		$this->assertTrue( $out['reused'] );
		$this->assertSame( $ids, $out['ids'] );
		$this->assertSame( 2, self::on( $ids[0] ) );
	}

	/** Süre dolmuş ama satır hâlâ etkin: saat de takvim de satırınkidir; liste ve kayıtlı talep söz sahibi değildir. */
	public function test_order_pay_not_reusable_stays(): void {
		$old = $this->book( array( '10:00' ), 2, array( 'order_id' => self::ORDER ) + self::held() );
		Clock::freeze( Clock::now()->modify( '+1 hour' ) );
		$out = $this->pay_claim( $this->req( array( '11:00' ), array( 1 ), self::held() ) );
		$this->assertFalse( $out['reused'] );
		$this->assertNotSame( $old, $out['ids'] );
		$this->assertSame( array( '10:00 superseded on 2', '10:00 held on 2, 3 units on 2' ), self::table() );
	}

	/** Aynı durumda satırın takviminde yer yoksa başka takvime kaymaz. */
	public function test_order_pay_never_changes_the_calendar(): void {
		$old = $this->book( array( '10:00' ), 2, array( 'order_id' => self::ORDER ) + self::held() );
		Clock::freeze( Clock::now()->modify( '+1 hour' ) );
		$GLOBALS['wpdb']->delete( Schema::table( 'occupancy' ), array( 'reservation_id' => $old[0] ) );
		$this->book( array( '10:00' ), 2 );
		$e = $this->thrown( SlotTakenException::class, fn() => $this->pay_claim( $this->req( array( '10:00' ), array( 1, 2 ), self::held() ) ) );
		$this->assertSame( array( '10:00' ), self::taken( $e ) );
	}

	public function test_order_pay_with_one_of_two_lapsed_is_a_new_claim(): void {
		$ids = $this->book( array( '10:00', '11:00' ), 2, array( 'order_id' => self::ORDER ) + self::held() );
		$this->assertTrue( ReservationRepository::setStatus( $ids[0], 'expired' ) );
		$out = $this->pay_claim( $this->req( array( '10:00', '11:00' ), array( 3, 1 ), self::held() ) );
		$this->assertFalse( $out['reused'] );
		$this->assertSame( array( 3, 3 ), array_map( array( self::class, 'on' ), $out['ids'] ) );
		$this->assertSame( array(), self::units_of( 2 ) );
	}

	public function test_changed_choice_makes_a_new_claim(): void {
		$old = $this->checkout_claim( $this->req( array( '10:00' ), array( 1 ), self::held() ) );
		$new = $this->checkout_claim( $this->req( array( '10:00' ), array( 2 ), self::held() ) );
		$this->assertFalse( $new['reused'] );
		$this->assertNotSame( $old['ids'], $new['ids'] );
		$this->assertSame( array( '10:00 superseded on 1', '10:00 held on 2, 3 units on 2' ), self::table() );

		$same = $this->checkout_claim( $this->req( array( '10:00' ), array( 1, 2 ), self::held() ) );
		$this->assertTrue( $same['reused'], 'takvim hâlâ adaylarda: yer değiştirmez' );
		$this->assertSame( $new['ids'], $same['ids'] );
	}

	public function test_order_pay_on_two_calendars_keeps_each_break(): void {
		$this->book( array( '10:00' ), 1, array( 'order_id' => self::ORDER ) + self::held() );
		$this->book( array( '10:30' ), 2, array( 'order_id' => self::ORDER ) + self::held() );
		$out   = array();
		$locks = $this->locks(
			function () use ( &$out ): void {
				$out = $this->pay_claim( $this->req( array( '10:00', '10:30' ), array( 1 ) ) );
			}
		);
		$this->assertFalse( $out['reused'] );
		$this->assertSame( array( 'order_501', 'res_1', 'res_2' ), array_column( $locks, 0 ) );
		$this->assertSame(
			array(
				'10:00 superseded on 1',
				'10:00 confirmed on 1, 3 units on 1',
				'10:30 superseded on 2',
				'10:30 confirmed on 2, 3 units on 2',
			),
			self::table()
		);
	}

	public function test_same_start_on_two_calendars_in_order_pay(): void {
		$this->book( array( '10:00' ), 1, array( 'order_id' => self::ORDER ) + self::held() );
		$this->book( array( '10:00' ), 2, array( 'order_id' => self::ORDER ) + self::held() );
		$out = $this->pay_claim( $this->req( array( '10:00', '10:00' ), array( 1 ) ) );
		$this->assertFalse( $out['reused'] );
		$this->assertSame( array( 1, 2 ), array_map( array( self::class, 'on' ), $out['ids'] ) );
		$this->assertCount( 3, self::units_of( 1 ) );
		$this->assertCount( 3, self::units_of( 2 ) );
	}

	// ------------------------------------------------------------------------------------------------ kayıtlı randevu

	/** Saat değişince takvim değişmez; öteki takvimin aynı saatinin dolu olması engel değildir. */
	public function test_move_stays_on_its_calendar(): void {
		$this->book( array( '10:00', '14:00' ), 1 );
		$one = self::units_of( 1 );
		$id  = $this->book( array( '10:00' ), 2 )[0];
		$this->assertTrue( ReservationRepository::reschedule( $id, self::local( '14:00' ), false, false ) );
		$this->assertSame( $one, self::units_of( 1 ) );
		$this->assertSame( array( '10:00 confirmed on 1, 3 units on 1', '14:00 confirmed on 1, 3 units on 1', '14:00 confirmed on 2, 3 units on 2' ), self::table() );

		$this->book( array( '15:00' ), 2 );
		$this->thrown( SlotTakenException::class, static fn() => ReservationRepository::reschedule( $id, self::local( '15:00' ), false, false ) );
	}

	public function test_two_moves_in_one_order_across_calendars(): void {
		$a     = $this->book( array( '10:00' ), 1, array( 'order_id' => self::ORDER ) )[0];
		$b     = $this->book( array( '11:00' ), 2, array( 'order_id' => self::ORDER ) )[0];
		$move  = static fn( int $id ): bool => ReservationRepository::reschedule( $id, self::local( '15:00' ), true, false, null, 'customer', 3 );
		$locks = $this->locks( fn() => $this->assertTrue( $move( $b ) ) );
		$this->assertSame( array( 'res_1', 'res_2' ), array_column( $locks, 0 ) );
		$this->thrown( SameOrderStartException::class, static fn() => $move( $a ) );
		$this->assertSame( array( '10:00 confirmed on 1, 3 units on 1', '15:00 confirmed on 2, 3 units on 2' ), self::table() );
	}

	/** Kardeşin takvimi ilk okumadan sonra belirdi: kilidi yoktur, başlangıcı da korunmaz. */
	public function test_move_with_an_unlocked_sibling_is_refused(): void {
		$id    = $this->book( array( '10:00' ), 1, array( 'order_id' => self::ORDER ) )[0];
		$new   = $this->book( array( '15:00' ), 2, array( 'order_id' => 777 ) )[0];
		$rival = $this->rival();
		self::when_locking( 'res_1', static fn() => mysqli_query( $rival, 'UPDATE ' . Schema::table( 'reservations' ) . ' SET order_id = ' . self::ORDER . ' WHERE id = ' . $new ) );
		$e = $this->thrown( LockBusyException::class, static fn() => ReservationRepository::reschedule( $id, self::local( '15:00' ), true, false, null, 'customer', 3 ) );
		$this->assertSame( self::lock_name( 2 ), $e->lock );
		$this->assertSame( array( '10:00 confirmed on 1, 3 units on 1', '15:00 confirmed on 2, 3 units on 2' ), self::table() );
		mysqli_close( $rival );
	}

	/** Arka arkaya iki saatin sonrakisi boşalınca mola, 2. takvimdeki öncekine geçer; 1. takvimdeki aynı saatler değişmez. */
	public function test_cancel_hands_the_break_over_on_calendar_2(): void {
		$this->book( array( '10:00', '10:30' ), 1, array( 'order_id' => 777 ) );
		$one  = self::units_of( 1 );
		$free = array(
			'iptal'        => static fn( int $id ): bool => ReservationRepository::release( $id, 'cancelled' ),
			'durum'        => static fn( int $id ): bool => ReservationRepository::setStatus( $id, 'cancelled' ),
			'saat değişti' => static fn( int $id ): bool => ReservationRepository::reschedule( $id, self::local( '14:00' ), false, false ),
		);
		foreach ( $free as $how => $release ) {
			$ids = $this->book( array( '10:00', '10:30' ), 2, array( 'order_id' => self::ORDER ) );
			$this->assertSame( array( '10:00 confirmed on 2, 2 units on 2', '10:30 confirmed on 2, 3 units on 2' ), array_slice( self::table( self::ORDER ), -2 ), $how );
			$this->assertTrue( $release( $ids[1] ), $how );
			$kept = array_values( array_filter( self::units_of( 2 ), static fn( string $u ): bool => str_ends_with( $u, '|' . $ids[0] ) ) );
			$this->assertSame( array( '08:00:00', '08:15:00', '08:30:00' ), array_map( static fn( string $u ): string => substr( $u, 11, 8 ), $kept ), $how . ': mola öndekinde' );
			$this->assertSame( $one, self::units_of( 1 ), $how );
			$GLOBALS['wpdb']->query( 'DELETE FROM ' . Schema::table( 'occupancy' ) . ' WHERE resource_id = 2' );
			$GLOBALS['wpdb']->query( 'DELETE FROM ' . Schema::table( 'reservations' ) . ' WHERE order_id = ' . self::ORDER );
		}
	}

	public function test_late_payment_returns_to_calendar_2(): void {
		$id = $this->book( array( '10:00' ), 2, array( 'order_id' => self::ORDER ) + self::held() )[0];
		$this->assertTrue( ReservationRepository::setStatus( $id, 'expired' ) );
		$this->book( array( '10:00' ), 1 );
		$one   = self::units_of( 1 );
		$locks = $this->locks( fn() => $this->assertTrue( ReservationRepository::reclaim( $id, array( 'payment_state' => 'paid' ) ) ) );
		$this->assertSame( array( 'order_501', 'res_2' ), array_column( $locks, 0 ) );
		$this->assertSame( array( '10:00 confirmed on 2, 3 units on 2' ), self::table( self::ORDER ) );
		$this->assertSame( $one, self::units_of( 1 ) );
	}

	/** Siparişin iki satırı iki takvimde: ikisi de kendi takvimine döner; biri doluysa hiçbiri. */
	public function test_late_payment_on_two_calendars(): void {
		$a = $this->book( array( '10:00' ), 2, array( 'order_id' => self::ORDER ) + self::held() )[0];
		$b = $this->book( array( '10:30' ), 1, array( 'order_id' => self::ORDER ) + self::held() )[0];
		foreach ( array( $a, $b ) as $id ) {
			$this->assertTrue( ReservationRepository::setStatus( $id, 'expired' ) );
		}
		$block = $this->book( array( '10:30' ), 1 )[0];
		$e     = $this->thrown( SlotTakenException::class, static fn() => ReservationRepository::reclaim( $a ) );
		$this->assertSame( array( '10:30' ), self::taken( $e ) );
		$this->assertSame( array( '10:00 expired on 2', '10:30 expired on 1' ), self::table( self::ORDER ) );

		$this->assertTrue( ReservationRepository::release( $block, 'cancelled' ) );
		$locks = $this->locks( fn() => $this->assertTrue( ReservationRepository::reclaim( $a ) ) );
		$this->assertSame( array( 'order_501', 'res_1', 'res_2' ), array_column( $locks, 0 ) );
		$this->assertSame( array( '10:00 confirmed on 2, 3 units on 2', '10:30 confirmed on 1, 3 units on 1' ), self::table( self::ORDER ) );
	}

	/**
	 * Mola süreleri.
	 *
	 * @return array<string,array{0:int}>
	 */
	public static function breaks(): array {
		return array(
			'ara 0'  => array( 0 ),
			'ara 15' => array( 15 ),
		);
	}

	/**
	 * Siparişin tamamını bırakan yollar takvim kilidini beklemez.
	 *
	 * @dataProvider breaks
	 * @param int $buffer Ara (dk).
	 */
	public function test_order_cancel_needs_no_calendar_lock( int $buffer ): void {
		Rules::save( array( 'bufferMin' => $buffer ) );
		$rival = $this->hold_calendar( 1 );
		mysqli_query( $rival, sprintf( "SELECT GET_LOCK('%s', 0)", self::lock_name( 2 ) ) );
		foreach ( array(
			static fn(): int => ReservationRepository::cancelForOrder( self::ORDER, 'refunded' ),
			static fn(): int => ReservationRepository::releaseForOrder( self::ORDER, 'cancelled' ),
		) as $cancel ) {
			// Satırlar kilitsiz kurulur: rakip iki takvimi de tutuyor.
			mysqli_query( $rival, 'SELECT RELEASE_ALL_LOCKS()' );
			$this->book( array( '10:00' ), 1, array( 'order_id' => self::ORDER ) );
			$this->book( array( '10:30' ), 2, array( 'order_id' => self::ORDER ) );
			mysqli_query( $rival, sprintf( "SELECT GET_LOCK('%s', 0), GET_LOCK('%s', 0)", self::lock_name( 1 ), self::lock_name( 2 ) ) );
			$from  = microtime( true );
			$locks = $this->locks( fn() => $this->assertSame( 2, $cancel() ) );
			$this->assertLessThan( 1.0, microtime( true ) - $from );
			$this->assertSame( array( 'order_501' ), array_column( $locks, 0 ) );
			$this->assertSame( array(), array_merge( self::units_of( 1 ), self::units_of( 2 ) ) );
		}
		mysqli_close( $rival );
	}

	// ------------------------------------------------------------------------------------------------ kilitler

	/** Siparişin 2. takvimdeki satırı ilk okumadan sonra belirir: listede de okunan satırlarda da 2 yoktur. */
	public function test_insert_without_lock_is_refused(): void {
		$id     = $this->book( array( '10:00' ), 2, array( 'order_id' => 777 ) + self::held() )[0];
		$rival  = $this->rival();
		$adopt  = static fn( int $order ) => mysqli_query( $rival, 'UPDATE ' . Schema::table( 'reservations' ) . " SET order_id = {$order} WHERE id = {$id}" );
		$before = self::everything();
		self::when_locking( 'order_501', static fn() => $adopt( self::ORDER ) );
		$e = $this->thrown( LockBusyException::class, fn() => $this->pay_claim( $this->req( array( '10:00' ), array( 1 ) ) ) );
		$this->assertSame( self::lock_name( 2 ), $e->lock );
		$adopt( 777 );
		mysqli_close( $rival );
		$this->assertSame( $before, self::everything() );
	}

	/** Molanın sahibi de kilitsiz takvimde değişmez: mola, kilit kararından sonra açıldıysa iptal "yeniden dene" der. */
	public function test_hand_over_without_lock_is_refused(): void {
		$ids = $this->book( array( '10:00', '10:30' ), 2, array( 'order_id' => self::ORDER ) );
		Rules::save( array( 'bufferMin' => 0 ) );
		$before = self::everything();
		$on     = static function ( $query ) {
			if ( 'START TRANSACTION' === $query ) {
				Rules::save( array( 'bufferMin' => 15 ) );
			}
			return $query;
		};
		add_filter( 'query', $on );
		$e = $this->thrown( LockBusyException::class, static fn() => ReservationRepository::release( $ids[1], 'cancelled' ) );
		remove_filter( 'query', $on );
		$this->assertSame( self::lock_name( 2 ), $e->lock );
		$this->assertSame( $before, self::everything() );
	}

	public function test_locks_are_ascending(): void {
		$req   = $this->req(
			array( '10:00' ),
			array( 2, 1 ),
			array(
				'session_hash' => md5( 'oturum' ),
				'ip_hash'      => md5( 'adres' ),
			)
		);
		$locks = $this->locks( fn() => $this->checkout_claim( $req ) );
		$this->assertSame( array( 'sess_' . md5( 'oturum' ), 'ip_' . md5( 'adres' ), 'order_501', 'res_1', 'res_2' ), array_column( $locks, 0 ) );

		$locks = $this->locks( fn() => ReservationRepository::claim( $this->req( array( '14:00' ), array( 10, 9, 2 ) ) ) );
		$this->assertSame( array( 'res_2', 'res_9', 'res_10' ), array_column( $locks, 0 ), 'sayıya göre, metne göre değil' );
	}

	/** Tek takvimde 1.5.2'deki gibi: aynı adlar, aynı sıra, her biri 10 saniye. */
	public function test_one_calendar_locks_and_waits_as_before(): void {
		$req   = $this->req(
			array( '10:00' ),
			array( 1 ),
			array(
				'session_hash' => md5( 'oturum' ),
				'ip_hash'      => md5( 'adres' ),
			) + self::held()
		);
		$claim = array( array( 'sess_' . md5( 'oturum' ), 10 ), array( 'ip_' . md5( 'adres' ), 10 ), array( 'order_501', 10 ), array( 'res_1', 10 ) );
		$this->assertSame( $claim, $this->locks( fn() => $this->checkout_claim( $req ) ) );
		$this->assertSame( $claim, $this->locks( fn() => $this->pay_claim( $req ) ), 'yeniden kullanım' );
		$id = (int) DefaultsSeed::rows()[0]['id'];
		$this->assertSame( array( array( 'res_1', 10 ) ), $this->locks( static fn() => ReservationRepository::reschedule( $id, self::local( '11:00' ), false, false ) ) );
		$this->assertSame( array( array( 'res_1', 10 ) ), $this->locks( static fn() => ReservationRepository::setStatus( $id, 'expired' ) ) );
		$this->assertSame( array( array( 'order_501', 10 ), array( 'res_1', 10 ) ), $this->locks( static fn() => ReservationRepository::reclaim( $id ) ) );
		$this->assertSame( array( array( 'res_1', 10 ) ), $this->locks( static fn() => ReservationRepository::release( $id, 'cancelled' ) ) );
	}

	/** Takvim kilitten önce okunur; siparişin takvimleri kilidin altında bir kez daha, saat yazılmadan önce. */
	public function test_calendars_are_read_before_their_locks(): void {
		$ids   = $this->book( array( '10:00', '11:00' ), 2, array( 'order_id' => self::ORDER ) );
		$order = function ( callable $work ): array {
			$seen   = array();
			$listen = static function ( $query ) use ( &$seen ) {
				foreach ( array(
					'takvim'  => 'SELECT resource_id, order_id FROM',
					'sipariş' => 'SELECT DISTINCT resource_id FROM',
					'kilit'   => 'mhmtemzilo_res_2',
					'işlem'   => 'START TRANSACTION',
					'yazma'   => 'UPDATE `' . Schema::table( 'reservations' ),
				) as $name => $part ) {
					if ( str_contains( (string) $query, $part ) && ! str_contains( (string) $query, 'RELEASE_LOCK' ) ) {
						$seen[] = $name;
					}
				}
				return $query;
			};
			add_filter( 'query', $listen );
			$this->assertTrue( $work() );
			remove_filter( 'query', $listen );
			return array_slice( $seen, 0, 1 + (int) array_search( 'yazma', $seen, true ) ); // İlk yazmaya kadar.
		};
		$this->assertSame( array( 'takvim', 'sipariş', 'kilit', 'işlem', 'sipariş', 'yazma' ), $order( static fn(): bool => ReservationRepository::reschedule( $ids[0], self::local( '14:00' ), false, false ) ) );
		$this->assertSame( array( 'takvim', 'kilit', 'işlem', 'yazma' ), $order( static fn(): bool => ReservationRepository::release( $ids[0], 'cancelled' ) ) );
		$this->assertSame( array( 'takvim', 'kilit', 'işlem', 'yazma' ), $order( static fn(): bool => ReservationRepository::setStatus( $ids[1], 'cancelled' ) ) );
	}

	/** Birinci kilit süre dolmadan boşalır, ikincisi hiç: toplam bekleme yine tek süredir. */
	public function test_waiting_budget_is_shared(): void {
		add_filter( 'mhmtemzilo_lock_timeout', static fn(): int => 2 );
		$first  = $this->hold_calendar( 1 );
		$second = $this->hold_calendar( 2 );
		$claim  = fn() => ReservationRepository::claim( $this->req( array( '10:00' ), array( 1, 2 ) ) );

		$from = microtime( true );
		$this->assertSame( self::lock_name( 1 ), $this->thrown( LockBusyException::class, $claim )->lock );
		$this->assertLessThan( 3.0, microtime( true ) - $from, 'ikisi de dolu' );

		mysqli_query( $first, sprintf( "SELECT SLEEP(1.4), RELEASE_LOCK('%s')", self::lock_name( 1 ) ), MYSQLI_ASYNC );
		$from = microtime( true );
		$this->assertSame( self::lock_name( 2 ), $this->thrown( LockBusyException::class, $claim )->lock );
		$took = microtime( true ) - $from;
		$this->assertGreaterThan( 1.3, $took, 'birinci beklendi' );
		$this->assertLessThan( 3.0, $took, 'süreler toplanmadı' );
		$this->assertSame( array(), self::table() );
		mysqli_close( $first );
		mysqli_close( $second );
	}

	public function test_orphan_sweep_locks_its_calendars(): void {
		global $wpdb;
		$kept = $this->book( array( '10:00' ), 2 );
		foreach ( array(
			9003 => 3,
			9001 => 1,
		) as $id => $calendar ) {
			$wpdb->insert(
				Schema::table( 'occupancy' ),
				array(
					'resource_id'    => $calendar,
					'unit_start'     => '2031-07-14 08:00:00',
					'seat'           => 1,
					'reservation_id' => $id,
				)
			);
		}
		$locks = $this->locks( fn() => $this->assertSame( 2, ReservationRepository::dropOrphanUnits() ) );
		$this->assertSame( array( 'res_1', 'res_3' ), array_column( $locks, 0 ) );
		$this->assertSame( array(), array_merge( self::units_of( 1 ), self::units_of( 3 ) ) );
		$this->assertCount( 3, self::units_of( 2 ) );
		$this->assertCount( 1, $kept );
	}

	// ------------------------------------------------------------------------------------------------ süresi geçmiş tutma ve 1062

	/** Süresi geçmiş tutma yalnız kendi takviminde düşer. */
	public function test_lapsed_hold_is_swept_on_its_calendar(): void {
		$product = DefaultsSeed::product( 5 );
		$over    = array( 'product_id' => $product ) + self::held();
		$lapsed  = array();
		foreach ( array( 1, 2 ) as $calendar ) {
			$first               = $this->book( array( '10:00' ), $calendar, array( 'product_id' => $product ) )[0];
			$lapsed[ $calendar ] = $this->book( array( '10:00' ), $calendar, $over )[0]; // İkinci koltuk.
			$this->assertTrue( ReservationRepository::release( $first, 'cancelled' ) );
		}
		Clock::freeze( Clock::now()->modify( '+1 hour' ) );
		$this->book( array( '10:00' ), 2, array( 'product_id' => $product ) );
		$this->assertSame( 'held', ReservationRepository::find( $lapsed[1] )?->status );
		$this->assertSame( 'expired', ReservationRepository::find( $lapsed[2] )?->status );
	}

	/** Kabulden sonra başkası birimi yazar (1062): dolu saat, denenen takvimde aranır. */
	public function test_unit_conflict_names_the_time_on_its_calendar(): void {
		$this->book( array( '10:00' ), 1 ); // 1. takvimin dolu saati yanıta karışmaz.
		$owner = $this->book( array( '14:00' ), 2 )[0];
		$rival = $this->rival();
		$done  = false;
		$spy   = static function ( $query ) use ( $rival, $owner, &$done ) {
			if ( ! $done && str_starts_with( (string) $query, 'INSERT INTO `' . Schema::table( 'reservations' ) . '`' ) ) {
				$done = true;
				mysqli_query( $rival, 'INSERT INTO ' . Schema::table( 'occupancy' ) . " (resource_id, unit_start, seat, reservation_id) VALUES (2, '2031-07-14 09:00:00', 1, {$owner})" );
			}
			return $query;
		};
		add_filter( 'query', $spy );
		$e = $this->thrown( SlotTakenException::class, fn() => $this->checkout_claim( $this->req( array( '10:00', '11:00' ), array( 1, 2 ) ) ) );
		remove_filter( 'query', $spy );
		mysqli_close( $rival );
		$this->assertTrue( $done );
		$this->assertSame( array( '11:00' ), self::taken( $e ) );
	}
}
