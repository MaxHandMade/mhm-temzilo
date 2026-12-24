<?php
/**
 * Yeni ayarların hiçbirini kullanmayan mağazada yazma yolları 1.5.2'deki gibi çalışır: aynı adlı kilitler aynı sırayla, aynı
 * ifadeler aynı sırayla. Kayıttan tek izinli sapma `StatementLog::ALLOWED_READS`'teki okumalardır.
 *
 * Kayıt: MHMTEMZILO_RECORD_FIXTURE=1 (yalnız 1.5.2 davranışındaki kodda). Akışlara yalnız REST uçlarından,
 * `CheckoutFlow`'dan ve WooCommerce sipariş olaylarından girilir.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Reservation;

use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\DefaultsSeed;
use MhmTemzilo\Tests\Support\StatementLog;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\TestCardGateway;

class StatementLogTest extends TemziloTestCase {

	use CheckoutFixtures;

	private const FILE = __DIR__ . '/../fixtures/statements-1.5.2.json';

	/** Pazartesi yerel saatler (UTC ISO). */
	private const T1000 = '2031-07-14T08:00:00Z';
	private const T1030 = '2031-07-14T08:30:00Z';
	private const T1500 = '2031-07-14T13:00:00Z';
	private const T1530 = '2031-07-14T13:30:00Z';

	/** Akışlar: `flow_<ad>` yöntemleri. */
	private const FLOWS = array(
		'checkout_claim',
		'checkout_claim_joins_group',
		'checkout_claim_replaces_session_draft',
		'order_pay_reused',
		'order_pay_not_reusable',
		'admin_add',
		'admin_move',
		'customer_move',
		'order_cancelled_break_0',
		'order_cancelled_break_15',
		'admin_cancels_one_break_0',
		'admin_cancels_one_break_15',
		'hold_expires',
		'late_payment',
		'late_payment_time_taken',
	);

	/**
	 * Çekirdek seçenekleri yedeği.
	 *
	 * @var array<string,mixed>
	 */
	private array $core_options = array();

	/**
	 * Test öncesi ağ geçidi nesneleri.
	 *
	 * @var array<int|string,mixed>
	 */
	private array $gateways_before = array();

	private StatementLog $log;

	public function set_up(): void {
		parent::set_up();
		$this->core_options    = DefaultsSeed::core_options();
		$this->gateways_before = WC()->payment_gateways()->payment_gateways;
		$this->set_up_checkout();
		update_option( 'time_format', 'H:i' );
		$this->log = new StatementLog( $GLOBALS['wpdb']->prefix, DefaultsSeed::MONDAY );
	}

	public function tear_down(): void {
		$this->log->stop();
		wp_set_current_user( 0 );
		$this->tear_down_checkout();
		WC()->payment_gateways()->payment_gateways = $this->gateways_before;
		DefaultsSeed::restore_core_options( $this->core_options );
		parent::tear_down();
	}

	/**
	 * Akış adları.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function flows(): array {
		return array_combine( self::FLOWS, array_map( static fn( string $f ): array => array( $f ), self::FLOWS ) );
	}

	/**
	 * İz kayıtla aynı.
	 *
	 * @dataProvider flows
	 * @param string $flow Akış.
	 */
	public function test_locks_and_statements_equal_1_5_2( string $flow ): void {
		$lines = $this->{'flow_' . $flow}();
		if ( getenv( 'MHMTEMZILO_RECORD_FIXTURE' ) ) {
			DefaultsSeed::record( self::FILE, $flow, $lines, self::FLOWS );
			$this->markTestSkipped( "Fixture recorded: {$flow}" );
		}
		$recorded = DefaultsSeed::recorded( self::FILE );
		$this->assertNotNull( $recorded, self::FILE . ' yok' );
		$this->assertObjectHasProperty( $flow, $recorded );
		$this->assertSame( '', StatementLog::compare( $recorded->$flow, $lines ), $flow );
	}

	// ------------------------------------------------------------------------------------------------ akışlar

	/** Kart ödemesi, arka arkaya iki saat, ara 15: ara yalnız sonuncunun. */
	private function flow_checkout_claim(): array {
		DefaultsSeed::shop( 15 );
		$product = DefaultsSeed::product( 1 );
		$lines   = $this->logged( fn() => $this->buy( $product, array( self::T1000, self::T1030 ) ) );
		$this->assertSame( array( '07-14 10:00 held/pending units 2 seat 1', '07-14 10:30 held/pending units 3 seat 1' ), DefaultsSeed::summary() );
		return $lines;
	}

	/** Bir koltuğu dolu gruba katılım: ikinci koltuk. */
	private function flow_checkout_claim_joins_group(): array {
		DefaultsSeed::shop( 15 );
		$product = DefaultsSeed::product( 5 );
		DefaultsSeed::manual( $product, self::T1000 );
		$lines = $this->logged( fn() => $this->buy( $product, array( self::T1000 ) ) );
		$this->assertSame( array( '07-14 10:00 confirmed/manual units 3 seat 1', '07-14 10:00 held/pending units 3 seat 2' ), DefaultsSeed::summary() );
		return $lines;
	}

	/** Aynı oturum başka ürünle yeni sipariş verir: önceki kart taslağının saati serbest kalır ve yeni sipariş onu alır. */
	private function flow_checkout_claim_replaces_session_draft(): array {
		DefaultsSeed::shop( 15 );
		$first  = $this->buy( DefaultsSeed::product( 1 ), array( self::T1000 ) );
		$other  = DefaultsSeed::product( 1 );
		$second = 0;
		$lines  = $this->logged(
			function () use ( $other, &$second ): void {
				$second = $this->buy( $other, array( self::T1000 ) );
			}
		);
		$this->assertNotSame( $first, $second );
		$this->assertSame( array( '07-14 10:00 superseded/pending units 0 seat -' ), DefaultsSeed::summary( $first ) );
		$this->assertSame( array( '07-14 10:00 held/pending units 3 seat 1' ), DefaultsSeed::summary( $second ) );
		return $lines;
	}

	/** Ödeme sayfasından aynı yöntemle yeniden deneme: satırlar durur, tutma süresi yenilenir. */
	private function flow_order_pay_reused(): array {
		DefaultsSeed::shop( 15 );
		$order  = $this->buy( DefaultsSeed::product( 1 ), array( self::T1000, self::T1030 ) );
		$before = DefaultsSeed::rows( $order );
		Clock::freeze( new \DateTimeImmutable( '2031-07-07T06:20:00Z' ) );
		$lines = $this->logged( fn() => $this->pay( $order, TestCardGateway::ID ) );
		$after = DefaultsSeed::rows( $order );
		$this->assertSame( array_column( $before, 'id' ), array_column( $after, 'id' ), 'aynı satırlar' );
		$this->assertSame( array( '2031-07-07 07:05:00', '2031-07-07 07:05:00' ), array_column( $after, 'hold_expires_at' ) );
		return $lines;
	}

	/** Ödeme sayfasında karttan havaleye geçiş: eski satırlar yerini yenilerine bırakır. */
	private function flow_order_pay_not_reusable(): array {
		DefaultsSeed::shop( 15 );
		$order = $this->buy( DefaultsSeed::product( 1 ), array( self::T1000, self::T1030 ) );
		$lines = $this->logged( fn() => $this->pay( $order, 'bacs' ) );
		$this->assertSame(
			array(
				'07-14 10:00 superseded/pending units 0 seat -',
				'07-14 10:00 held/awaiting_transfer units 2 seat 1',
				'07-14 10:30 superseded/pending units 0 seat -',
				'07-14 10:30 held/awaiting_transfer units 3 seat 1',
			),
			DefaultsSeed::summary( $order )
		);
		return $lines;
	}

	private function flow_admin_add(): array {
		DefaultsSeed::shop( 15 );
		$product = DefaultsSeed::product( 1 );
		$lines   = $this->logged( static fn() => DefaultsSeed::manual( $product, self::T1000 ) );
		$this->assertSame( array( '07-14 10:00 confirmed/manual units 3 seat 1' ), DefaultsSeed::summary() );
		return $lines;
	}

	/** Yönetici arka arkaya iki saatin sonrakini başka güne taşır: arası öndekine kalır. */
	private function flow_admin_move(): array {
		DefaultsSeed::shop( 15 );
		$order = $this->confirmed( array( self::T1000, self::T1030 ) );
		$row   = DefaultsSeed::rows( $order )[1];
		$lines = $this->logged(
			static fn() => DefaultsSeed::admin(
				'POST',
				"/appointments/{$row['id']}/reschedule",
				array(
					'start'           => '2031-07-15T07:00:00Z',
					'expect_sequence' => (int) $row['sequence'],
				)
			)
		);
		$this->assertSame( array( '07-14 10:00 confirmed/on_site units 3 seat 1', '07-15 09:00 confirmed/on_site units 3 seat 1' ), DefaultsSeed::summary() );
		return $lines;
	}

	/** Müşteri ikinci saatini birincinin hemen arkasına taşır: birincinin arası kalkar. */
	private function flow_customer_move(): array {
		DefaultsSeed::shop( 15 );
		$customer = DefaultsSeed::customer();
		$order    = $this->confirmed( array( self::T1000, self::T1500 ), $customer );
		$this->assertSame( array( '07-14 10:00 confirmed/on_site units 3 seat 1', '07-14 15:00 confirmed/on_site units 3 seat 1' ), DefaultsSeed::summary() );
		$row = DefaultsSeed::rows( $order )[1];
		wp_set_current_user( $customer );
		$lines = $this->logged(
			static fn() => DefaultsSeed::request(
				'POST',
				"/manage/{$row['id']}/reschedule",
				array(
					'start'           => self::T1030,
					'expect_sequence' => (int) $row['sequence'],
				)
			)
		);
		$this->assertSame( array( '07-14 10:00 confirmed/on_site units 2 seat 1', '07-14 10:30 confirmed/on_site units 3 seat 1' ), DefaultsSeed::summary() );
		return $lines;
	}

	private function flow_order_cancelled_break_0(): array {
		return $this->order_cancelled( 0 );
	}

	private function flow_order_cancelled_break_15(): array {
		return $this->order_cancelled( 15 );
	}

	/**
	 * Mağaza siparişi iptal eder: iki saat de boşalır.
	 *
	 * @param int $buffer Ara (dk).
	 */
	private function order_cancelled( int $buffer ): array {
		DefaultsSeed::shop( $buffer );
		$order = $this->confirmed( array( self::T1000, self::T1030 ) );
		$lines = $this->logged( static fn() => wc_get_order( $order )->update_status( 'cancelled' ) );
		$this->assertSame( array( '07-14 10:00 cancelled/on_site units 0 seat -', '07-14 10:30 cancelled/on_site units 0 seat -' ), DefaultsSeed::summary() );
		return $lines;
	}

	private function flow_admin_cancels_one_break_0(): array {
		return $this->admin_cancels_one( 0 );
	}

	private function flow_admin_cancels_one_break_15(): array {
		return $this->admin_cancels_one( 15 );
	}

	/**
	 * Yönetici arka arkaya iki saatin yalnız sonrakini iptal eder: ara varsa öndekine geçer.
	 *
	 * @param int $buffer Ara (dk).
	 */
	private function admin_cancels_one( int $buffer ): array {
		DefaultsSeed::shop( $buffer );
		$row   = DefaultsSeed::rows( $this->confirmed( array( self::T1000, self::T1030 ) ) )[1];
		$lines = $this->logged( static fn() => DefaultsSeed::admin( 'POST', "/appointments/{$row['id']}/status", array( 'status' => 'cancelled' ) ) );
		$this->assertSame( array( '07-14 10:00 confirmed/on_site units ' . ( $buffer ? 3 : 2 ) . ' seat 1', '07-14 10:30 cancelled/on_site units 0 seat -' ), DefaultsSeed::summary() );
		return $lines;
	}

	/** Ödenmeyen iki saatin tutma süresi dolar; satırlar tek tek düşer. */
	private function flow_hold_expires(): array {
		DefaultsSeed::shop( 15 );
		$order = $this->buy( DefaultsSeed::product( 1 ), array( self::T1000, self::T1030 ) );
		$jobs  = $this->due_jobs( $order );
		$lines = $this->logged( static fn() => self::run_jobs( $jobs ) );
		$this->assertSame( array( '07-14 10:00 expired/pending units 0 seat -', '07-14 10:30 expired/pending units 0 seat -' ), DefaultsSeed::summary() );
		return $lines;
	}

	/** Süre dolduktan sonra ödeme gelir, saatler hâlâ boştur: ikisi de geri alınır, ara yine yalnız sonuncunun. */
	private function flow_late_payment(): array {
		DefaultsSeed::shop( 15 );
		$order = $this->buy( DefaultsSeed::product( 1 ), array( self::T1000, self::T1030 ) );
		self::run_jobs( $this->due_jobs( $order ) );
		$lines = $this->logged( static fn() => wc_get_order( $order )->payment_complete() );
		$this->assertSame( array( '07-14 10:00 confirmed/paid units 2 seat 1', '07-14 10:30 confirmed/paid units 3 seat 1' ), DefaultsSeed::summary() );
		return $lines;
	}

	/** Süre dolduktan sonra ödeme gelir, saatlerden biri başkasınındır: hiçbiri alınmaz, ikisi de çakışma olur. */
	private function flow_late_payment_time_taken(): array {
		DefaultsSeed::shop( 15 );
		$product = DefaultsSeed::product( 1 );
		$order   = $this->buy( $product, array( self::T1000, self::T1030 ) );
		self::run_jobs( $this->due_jobs( $order ) );
		DefaultsSeed::manual( $product, self::T1030 );
		$lines = $this->logged( static fn() => wc_get_order( $order )->payment_complete() );
		$this->assertSame(
			array(
				'07-14 10:00 conflict/paid units 0 seat -',
				'07-14 10:30 conflict/paid units 0 seat -',
				'07-14 10:30 confirmed/manual units 3 seat 1',
			),
			DefaultsSeed::summary()
		);
		return $lines;
	}

	// ------------------------------------------------------------------------------------------------ yardımcılar

	/**
	 * İşi dinleyerek çalıştırır.
	 *
	 * @param callable():mixed $work İş.
	 * @return list<string>
	 */
	private function logged( callable $work ): array {
		$this->log->start();
		$work();
		return $this->log->stop();
	}

	/**
	 * Ödeme sayfasından kart siparişi (ödeme beklenir).
	 *
	 * @param int      $product Ürün.
	 * @param string[] $slots   Saatler.
	 * @return int Sipariş.
	 */
	private function buy( int $product, array $slots ): int {
		WC()->cart->empty_cart();
		$this->assertIsString( WC()->cart->add_to_cart( $product, count( $slots ) ) );
		$res = $this->checkout( $slots, TestCardGateway::ID );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		return (int) $res->get_data()['order_id'];
	}

	/**
	 * Var olan siparişin ödeme sayfası (Store API `/checkout/{id}`).
	 *
	 * @param int    $order_id Sipariş.
	 * @param string $method   Ödeme yöntemi.
	 */
	private function pay( int $order_id, string $method ): void {
		$order = wc_get_order( $order_id );
		$res   = $this->store(
			'POST',
			'/wc/store/v1/checkout/' . $order_id,
			array(
				'key'             => $order->get_order_key(),
				'billing_email'   => $order->get_billing_email(),
				'billing_address' => $this->billing(),
				'payment_method'  => $method,
			)
		);
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
	}

	/**
	 * Onaylı sipariş (kapıda ödeme).
	 *
	 * @param string[] $slots    Saatler.
	 * @param int      $customer Üye (0 = misafir).
	 * @return int Sipariş.
	 */
	private function confirmed( array $slots, int $customer = 0 ): int {
		$order = DefaultsSeed::order( DefaultsSeed::product( 1 ), $slots, 'cod', $customer );
		$order->update_status( 'processing' );
		return $order->get_id();
	}

	/**
	 * Bir saat sonrası: siparişin vadesi gelen süre dolumu işleri.
	 *
	 * @param int $order_id Sipariş.
	 * @return list<array{0:int,1:int,2:string}> Action Scheduler'ın verdiği bağımsız değişkenler.
	 */
	private function due_jobs( int $order_id ): array {
		Clock::freeze( new \DateTimeImmutable( '2031-07-07T07:00:00Z' ) );
		return array_map( static fn( array $r ): array => array( (int) $r['id'], (int) $r['sequence'], (string) $r['hold_expires_at'] ), DefaultsSeed::rows( $order_id ) );
	}

	/**
	 * İşleri koşturur.
	 *
	 * @param list<array{0:int,1:int,2:string}> $jobs `due_jobs()` sonucu.
	 */
	private static function run_jobs( array $jobs ): void {
		foreach ( $jobs as $args ) {
			do_action( 'mhmappt_hold_expire', ...$args );
		}
	}

	// ------------------------------------------------------------------------------------------------ izin kendisi

	/** Fikstürde her akış var; hiçbiri boş değil. */
	public function test_fixture_covers_every_flow(): void {
		$recorded = DefaultsSeed::recorded( self::FILE );
		$this->assertNotNull( $recorded, self::FILE . ' yok' );
		$this->assertSame( self::FLOWS, array_keys( (array) $recorded ) );
		foreach ( (array) $recorded as $flow => $lines ) {
			$this->assertContains( 'START TRANSACTION', $lines, $flow );
		}
	}

	/** İki satırı kilitleyip birinin arasını öbürüne veren elle yazılmış iz. */
	private const SAMPLE = array(
		"SELECT GET_LOCK('pfx_mhmtemzilo_order_90', 10)",
		"SELECT GET_LOCK('pfx_mhmtemzilo_res_1', 10)",
		'START TRANSACTION',
		'SELECT * FROM `pfx_mhmappt_reservations` WHERE id = 7 FOR UPDATE',
		'SELECT * FROM `pfx_mhmappt_reservations` WHERE id = 8 FOR UPDATE',
		"UPDATE `pfx_mhmappt_occupancy` SET reservation_id = 7 WHERE resource_id = 1 AND reservation_id = 8 AND unit_start IN ('2031-07-14 09:00:00')",
		"INSERT INTO `pfx_mhmappt_events` (`reservation_id`, `type`, `actor`, `data`, `created_at`) VALUES (8, 'status', '5', '{\\\"from\\\":\\\"held\\\",\\\"to\\\":\\\"cancelled\\\"}', '2031-07-07 06:00:00')",
		'COMMIT',
		"DO RELEASE_LOCK('pfx_mhmtemzilo_res_1')",
		"DO RELEASE_LOCK('pfx_mhmtemzilo_order_90')",
	);

	/**
	 * Elle verilen ifadelerin izi.
	 *
	 * @param string[] $queries Ham ifadeler.
	 * @param string   $prefix  Tablo öneki.
	 * @param int[]    $known   Akıştan önce var olan rezervasyonlar.
	 * @return list<string>
	 */
	private static function trace( array $queries, string $prefix = 'pfx_', array $known = array( 7, 8 ) ): array {
		$log = new StatementLog( $prefix, DefaultsSeed::MONDAY );
		foreach ( $known as $id ) {
			$log->know( array( 'reservation_id' => $id ) );
		}
		array_map( array( $log, 'listen' ), $queries );
		return $log->lines();
	}

	/** Önek, kimlik ve üretilen zaman izi değiştirmez; randevu saati, koltuk ve kaynak okunur kalır. */
	public function test_log_does_not_depend_on_prefix_ids_or_clock(): void {
		$expected = array(
			'GET_LOCK {prefix}mhmtemzilo_order_<order1>',
			'GET_LOCK {prefix}mhmtemzilo_res_1',
			'START TRANSACTION',
			'SELECT * FROM `{prefix}mhmappt_reservations` WHERE id = <reservation1> FOR UPDATE',
			'SELECT * FROM `{prefix}mhmappt_reservations` WHERE id = <reservation2> FOR UPDATE',
			"UPDATE `{prefix}mhmappt_occupancy` SET reservation_id = <reservation1> WHERE resource_id = 1 AND reservation_id = <reservation2> AND unit_start IN ('2031-07-14 09:00:00')",
			"INSERT INTO `{prefix}mhmappt_events` (`reservation_id`, `type`, `actor`, `data`, `created_at`) VALUES (<reservation2>, 'status', '<user1>', '{\\\"from\\\":\\\"held\\\",\\\"to\\\":\\\"cancelled\\\"}', '<time1>')",
			'COMMIT',
			'RELEASE_LOCK {prefix}mhmtemzilo_res_1',
			'RELEASE_LOCK {prefix}mhmtemzilo_order_<order1>',
		);
		$this->assertSame( $expected, self::trace( self::SAMPLE ) );

		$moved = str_replace(
			array( 'pfx_', '_order_90', 'id = 7', 'id = 8', '(8,', "'5'", '2031-07-07 06:00:00' ),
			array( 'wpt12_', '_order_1', 'id = 1041', 'id = 1055', '(1055,', "'77'", '2030-01-02 03:04:05' ),
			self::SAMPLE
		);
		$this->assertSame( $expected, self::trace( $moved, 'wpt12_', array( 1041, 1055 ) ) );
	}

	/** Fazla, eksik ve yer değiştirmiş ifade ayrı ayrı yakalanır; başka satıra ya da saate yazan ifade de. */
	public function test_comparison_detects_every_deviation(): void {
		$expected = self::trace( self::SAMPLE );
		$this->assertSame( '', StatementLog::compare( $expected, $expected ) );

		$extra = self::SAMPLE;
		array_splice( $extra, 4, 0, array( 'SELECT resource_id FROM `pfx_mhmappt_reservations` WHERE id = 7' ) );
		$this->assertStringStartsWith( 'satır 5 ', StatementLog::compare( $expected, self::trace( $extra ) ), 'fazla' );

		$last = array_merge( self::SAMPLE, array( 'DELETE FROM `pfx_mhmappt_occupancy` WHERE `reservation_id` = 8' ) );
		$this->assertStringStartsWith( 'satır 11 ', StatementLog::compare( $expected, self::trace( $last ) ), 'sonda fazla' );

		$missing = self::SAMPLE;
		array_splice( $missing, 5, 1 );
		$this->assertStringStartsWith( 'satır 6 ', StatementLog::compare( $expected, self::trace( $missing ) ), 'eksik' );
		$this->assertStringStartsWith( 'satır 10 ', StatementLog::compare( $expected, self::trace( array_slice( self::SAMPLE, 0, 9 ) ) ), 'sonda eksik' );

		foreach ( array(
			'adlı kilitler' => array( 0, 1 ),
			'satırlar'      => array( 3, 4 ),
		) as $what => [ $a, $b ] ) {
			$swapped       = self::SAMPLE;
			$swapped[ $a ] = self::SAMPLE[ $b ];
			$swapped[ $b ] = self::SAMPLE[ $a ];
			$this->assertStringStartsWith( 'satır ' . ( $a + 1 ) . ' ', StatementLog::compare( $expected, self::trace( $swapped ) ), "ters sırada {$what}" );
		}

		foreach ( array(
			'öbür satır'  => array( 'SET reservation_id = 7', 'SET reservation_id = 8' ),
			'öbür kaynak' => array( 'resource_id = 1', 'resource_id = 2' ),
			'öbür saat'   => array( '09:00:00', '09:15:00' ),
		) as $what => [ $from, $to ] ) {
			$this->assertStringStartsWith( 'satır 6 ', StatementLog::compare( $expected, self::trace( str_replace( $from, $to, self::SAMPLE ) ) ), $what );
		}
	}

	/** İzinli düz okuma yok sayılır; aynı kalıba uyan kilitli okuma ya da yazma sayılmaz. */
	public function test_comparison_ignores_only_allowed_plain_reads(): void {
		$expected = self::trace( self::SAMPLE );
		$with     = static function ( string $query ): array {
			$queries = self::SAMPLE;
			array_unshift( $queries, $query );
			return self::trace( $queries );
		};
		$allowed  = array( '/resource_id .*mhmappt_reservations/' );
		$read     = 'SELECT resource_id FROM `pfx_mhmappt_reservations` WHERE id = 8';

		$this->assertSame( '', StatementLog::compare( $expected, $with( $read ), $allowed ) );
		$this->assertNotSame( '', StatementLog::compare( $expected, $with( $read ), array() ), 'listede yok' );
		$this->assertNotSame( '', StatementLog::compare( $expected, $with( $read . ' FOR UPDATE' ), $allowed ), 'kilitli okuma' );
		$this->assertNotSame( '', StatementLog::compare( $expected, $with( 'UPDATE `pfx_mhmappt_occupancy` SET resource_id = 2 WHERE reservation_id IN (SELECT id FROM `pfx_mhmappt_reservations`)' ), $allowed ), 'yazma' );
	}
}
