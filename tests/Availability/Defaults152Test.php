<?php
/**
 * Yeni ayarların hiçbirini kullanmayan mağaza fark görmez: sunulan saatler 1.5.2'de kaydedilen yanıtlarla bayt bayt aynıdır.
 *
 * Kayıt: MHMTEMZILO_RECORD_FIXTURE=1 (yalnız 1.5.2 davranışındaki kodda). Yalnız REST uçları kullanılır.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Availability;

use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\DefaultsSeed;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class Defaults152Test extends TemziloTestCase {

	private const FILE = __DIR__ . '/../fixtures/defaults-1.5.2.json';

	private const DAYS = array( DefaultsSeed::MONDAY, DefaultsSeed::TUESDAY, DefaultsSeed::WEDNESDAY, DefaultsSeed::THURSDAY, DefaultsSeed::SATURDAY );

	/**
	 * Çekirdek seçenekleri yedeği.
	 *
	 * @var array<string,mixed>
	 */
	private array $core_options = array();

	public function set_up(): void {
		parent::set_up();
		$this->core_options     = DefaultsSeed::core_options();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.79';
		update_option( 'time_format', 'H:i' );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- rotalar bu testte yeniden kaydedilsin.
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		unset( $_SERVER['REMOTE_ADDR'] );
		wp_set_current_user( 0 );
		DefaultsSeed::restore_core_options( $this->core_options );
		parent::tear_down();
	}

	/**
	 * Tohumlar: kapasite, ara.
	 *
	 * @return array<string,array{0:string,1:int,2:int}>
	 */
	public static function seeds(): array {
		$out = array();
		foreach ( array( 1, 5 ) as $capacity ) {
			foreach ( array( 0, 15 ) as $buffer ) {
				$key         = "capacity {$capacity}, break {$buffer}";
				$out[ $key ] = array( $key, $capacity, $buffer );
			}
		}
		return $out;
	}

	/**
	 * Mağazayı kurar ve üç ucun yanıtlarını toplar.
	 *
	 * @param int $capacity Kapasite.
	 * @param int $buffer   Ara (dk).
	 * @return array<string,array<string,mixed>> İstek → yanıt gövdesi.
	 */
	private function answers( int $capacity, int $buffer ): array {
		DefaultsSeed::shop( $buffer );
		$product = DefaultsSeed::product( $capacity );
		$other   = DefaultsSeed::product( 1, 60 );

		// Salı 14:00: süresi bir gün önce geçmiş, henüz bırakılmamış havale tutması.
		Clock::freeze( new \DateTimeImmutable( '2031-07-05T06:00:00Z' ) );
		DefaultsSeed::order( $product, array( '2031-07-15T12:00:00Z' ), 'bacs' );
		Clock::freeze( new \DateTimeImmutable( DefaultsSeed::NOW_UTC ) );

		// Pazartesi 10:00 grubun bir koltuğu; 11:00 iptal edilmiş; 14:00-15:00 başka hizmet; 15:30 ve 16:00 aynı sipariş.
		$group     = DefaultsSeed::manual( $product, '2031-07-14T08:00:00Z' );
		$cancelled = DefaultsSeed::manual( $product, '2031-07-14T09:00:00Z' );
		DefaultsSeed::admin( 'POST', "/appointments/{$cancelled}/status", array( 'status' => 'cancelled' ) );
		DefaultsSeed::manual( $other, '2031-07-14T12:00:00Z' );
		$customer = DefaultsSeed::customer();
		$order    = DefaultsSeed::order( $product, array( '2031-07-14T13:30:00Z', '2031-07-14T14:00:00Z' ), 'cod', $customer );
		$order->update_status( 'processing' );

		$mid = $buffer ? 3 : 2; // 30 dakika + ara, 15 dakikalık birimle.
		$this->assertSame(
			array(
				"07-14 10:00 confirmed/manual units {$mid} seat 1",
				'07-14 11:00 cancelled/manual units 0 seat -',
				'07-14 14:00 confirmed/manual units ' . ( $buffer ? 5 : 4 ) . ' seat 1',
				'07-14 15:30 confirmed/on_site units 2 seat 1',
				"07-14 16:00 confirmed/on_site units {$mid} seat 1",
				"07-15 14:00 held/awaiting_transfer units {$mid} seat 1",
			),
			DefaultsSeed::summary(),
			'tohum'
		);
		[ $first, $second ] = array_map( static fn( array $r ): int => (int) $r['id'], DefaultsSeed::rows( $order->get_id() ) );

		$out = array(
			'public range' => DefaultsSeed::request(
				'GET',
				'/availability',
				array(
					'product' => $product,
					'from'    => DefaultsSeed::MONDAY,
					'to'      => DefaultsSeed::SUNDAY,
				)
			),
		);
		foreach ( self::DAYS as $day ) {
			$out[ "public {$day}" ] = DefaultsSeed::request(
				'GET',
				'/availability',
				array(
					'product' => $product,
					'day'     => $day,
				)
			);
		}
		foreach ( self::DAYS as $day ) {
			$out[ "admin add {$day}" ] = DefaultsSeed::admin(
				'GET',
				'/availability',
				array(
					'product' => $product,
					'day'     => $day,
				)
			);
		}
		foreach ( array(
			'group seat'      => $group,
			'first of order'  => $first,
			'second of order' => $second,
		) as $name => $id ) {
			foreach ( self::DAYS as $day ) {
				$out[ "admin move {$name} {$day}" ] = DefaultsSeed::admin(
					'GET',
					'/availability',
					array(
						'day'                 => $day,
						'exclude_reservation' => $id,
					)
				);
			}
		}
		wp_set_current_user( $customer );
		foreach ( array(
			'first of order'  => $first,
			'second of order' => $second,
		) as $name => $id ) {
			foreach ( self::DAYS as $day ) {
				$out[ "customer move {$name} {$day}" ] = DefaultsSeed::request( 'GET', "/manage/{$id}/slots", array( 'day' => $day ) );
			}
		}
		return $out;
	}

	/**
	 * Yanıtlar kayıtla aynı.
	 *
	 * @dataProvider seeds
	 * @param string $key      Tohum.
	 * @param int    $capacity Kapasite.
	 * @param int    $buffer   Ara (dk).
	 */
	public function test_answers_equal_1_5_2( string $key, int $capacity, int $buffer ): void {
		$answers = $this->answers( $capacity, $buffer );
		if ( getenv( 'MHMTEMZILO_RECORD_FIXTURE' ) ) {
			DefaultsSeed::record( self::FILE, $key, $answers, array_keys( self::seeds() ) );
			$this->markTestSkipped( "Fixture recorded: {$key}" );
		}
		$recorded = DefaultsSeed::recorded( self::FILE );
		$this->assertNotNull( $recorded, self::FILE . ' yok' );
		$this->assertObjectHasProperty( $key, $recorded );
		$this->assertSame( DefaultsSeed::json( $recorded->$key ), DefaultsSeed::json( $answers ) );
	}

	/**
	 * Kayıt gerçekten söylediği durumları içeriyor: boş ya da tekdüze bir fikstür hiçbir şeyi korumaz.
	 */
	public function test_fixture_shows_the_seeded_states(): void {
		$recorded = DefaultsSeed::recorded( self::FILE );
		$this->assertNotNull( $recorded, self::FILE . ' yok' );
		$this->assertSame( array_keys( self::seeds() ), array_keys( (array) $recorded ) );
		$slots  = static fn( string $seed, string $request ): array => array_column( $recorded->$seed->$request->slots, 'seatsLeft', 'label' );
		$labels = static fn( string $seed, string $request ): array => array_column( $recorded->$seed->$request->slots, 'label' );

		$one = $labels( 'capacity 1, break 0', 'public 2031-07-14' );
		$this->assertNotContains( '10:00', $one, 'dolu saat' );
		$this->assertContains( '11:00', $one, 'iptal edilen saat yeniden boş' );
		$this->assertNotContains( '14:30', $one, 'başka hizmetin saati' );
		$this->assertContains( '15:00', $one );
		$this->assertNotContains( '15:00', $labels( 'capacity 1, break 15', 'public 2031-07-14' ), 'ara iki yanda da yer ister' );

		$five = $slots( 'capacity 5, break 0', 'public 2031-07-14' );
		$this->assertSame( 4, $five['10:00'], 'gruba katılınabilir' );
		$this->assertSame( 5, $five['11:00'] );
		$this->assertSame( 4, $five['16:00'] );
		$this->assertArrayNotHasKey( '14:30', $five );

		$this->assertNotContains( '10:30', $labels( 'capacity 1, break 0', 'public 2031-07-15' ), 'kapalı saat' );
		$this->assertNotContains( '14:00', $labels( 'capacity 1, break 0', 'public 2031-07-15' ), 'süresi geçmiş tutma bırakılana dek dolu' );
		$this->assertSame( array(), $labels( 'capacity 1, break 0', 'public 2031-07-16' ), 'kapalı gün' );
		$this->assertContains( '18:30', $labels( 'capacity 1, break 0', 'public 2031-07-17' ), 'ek açık saat' );
		$this->assertSame( array( '10:00', '10:30', '11:00', '11:30', '12:00', '12:30' ), $labels( 'capacity 1, break 0', 'public 2031-07-19' ) );
		$this->assertContains( '10:00', $labels( 'capacity 1, break 0', 'admin move group seat 2031-07-14' ), 'taşınan kendi saatini görür' );
		$this->assertContains( '11:15', $labels( 'capacity 1, break 0', 'admin add 2031-07-14' ), 'yönetici ızgarası 15 dakikadır' );
		$this->assertNotContains( '16:00', $labels( 'capacity 5, break 15', 'customer move first of order 2031-07-14' ), 'kardeş saat sunulmaz' );
		$this->assertNotEmpty( $labels( 'capacity 1, break 15', 'customer move second of order 2031-07-15' ) );
	}
}
