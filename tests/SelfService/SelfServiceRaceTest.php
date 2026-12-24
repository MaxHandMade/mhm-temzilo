<?php
/**
 * Task 10 yarış kapısı: müşteri taşıması gerçek paralel süreçlerle (ayrı DB bağlantısı, `Support\Race`).
 *
 * A = çocuk süreç depo yolunu çalıştırır, COMMIT'ten hemen önce ~1,5 sn bekler (kaynak kilidi elinde); B = bu süreç,
 * kilitte BEKLER, sonra karar verir. `LockBusyException` (`mhmtemzilo_busy`) her yerde BAŞARISIZLIKTIR (K11). Her adımdan
 * sonra SQL değişmezi: birimde tek (ürün, başlangıç), satır sayısı ≤ en küçük kapasite, siparişte aynı başlangıç yok.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\SelfService;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\LockBusyException;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SameOrderStartException;
use MhmTemzilo\Reservation\SlotTakenException;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\Race;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- test yardımcıları özel tabloları doğrudan okur; tablo adları Schema'dan.

class SelfServiceRaceTest extends TemziloTestCase {

	/** Grup ürünü: kapasite 3, 60 dk. */
	private const P = 41;

	/** Birebir ürün: kapasite 1, 30 dk. */
	private const Q = 42;

	/**
	 * Ürün → kapasite (çocuklara da aktarılır).
	 *
	 * @var array<int,int>
	 */
	private array $caps = array();

	public function set_up(): void {
		parent::set_up();
		$this->caps = array(
			self::P => 3,
			self::Q => 1,
		);
		foreach ( $this->caps as $pid => $cap ) {
			$this->set_capacity( $pid, $cap );
		}
		Clock::freeze( self::utc( '2026-11-10 12:00:00' ) );
	}

	private static function utc( string $s ): \DateTimeImmutable {
		return new \DateTimeImmutable( $s, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Claim isteği.
	 *
	 * @param int      $product Ürün.
	 * @param int      $order   Sipariş.
	 * @param string[] $starts  Başlangıçlar (UTC).
	 * @param int      $dur     Süre (dk).
	 * @return array<string,mixed>
	 */
	private function req( int $product, int $order, array $starts, int $dur ): array {
		return array(
			'product_id'    => $product,
			'product_name'  => 'Ürün ' . $product,
			'order_id'      => $order,
			'order_item_id' => $order * 10,
			'calendars'     => array( 1 ),
			'slots'         => array_map( array( self::class, 'utc' ), $starts ),
			'duration'      => $dur,
			'buffer'        => 0,
			'status'        => 'confirmed',
			'customer'      => array(
				'name'  => 'Müşteri ' . $order,
				'email' => "m{$order}@example.test",
				'phone' => '5550000000',
			),
			'session_hash'  => md5( "sess-{$order}" ),
			'ip_hash'       => md5( "ip-{$order}" ),
		);
	}

	/**
	 * Çocuğa giden JSON biçimi (tarihler dizgi).
	 *
	 * @param array<string,mixed> $req İstek.
	 * @return array<string,mixed>
	 */
	private static function wire( array $req ): array {
		$req['slots'] = array_map( static fn( \DateTimeImmutable $d ): string => $d->format( 'Y-m-d H:i:s' ), $req['slots'] );
		return $req;
	}

	/**
	 * Çocuğun `reschedule( by=customer )` argümanları.
	 *
	 * @param int    $id    Rezervasyon.
	 * @param string $start Yeni başlangıç (UTC).
	 * @return array<int,mixed>
	 */
	private static function customer_args( int $id, string $start ): array {
		return array( $id, array( '__dt' => $start ), true, false, null, 'customer' );
	}

	/**
	 * Üretimdeki gibi autocommit=1 altında çalıştırır.
	 *
	 * @param callable $work İş.
	 */
	private function with_autocommit( callable $work ): void {
		global $wpdb;
		$before = (int) $wpdb->get_var( 'SELECT @@SESSION.autocommit' );
		$wpdb->query( 'SET autocommit = 1' );
		try {
			$work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SET autocommit = %d', $before ? 1 : 0 ) );
		}
	}

	/**
	 * B'nin işlemi: sonuç ya da atılan istisna; `mhmtemzilo_busy` BAŞARISIZLIK.
	 *
	 * @param callable $work İş.
	 * @return array{0:mixed,1:float} [sonuç|istisna, bekleme sn]
	 */
	private function attempt( callable $work ): array {
		$t0 = microtime( true );
		try {
			$out = $work();
		} catch ( LockBusyException $e ) {
			$this->fail( 'K11: mhmtemzilo_busy (LockBusyException ' . $e->lock . ') başarısızlıktır' );
		} catch ( \Throwable $e ) {
			$out = $e;
		}
		return array( $out, microtime( true ) - $t0 );
	}

	/**
	 * A (çocuk) işlemi COMMIT öncesinde tutarken B'yi çalıştırır.
	 *
	 * @param string           $op   Çocuğun depo yöntemi.
	 * @param array<int,mixed> $args Çocuğun bağımsız değişkenleri.
	 * @param callable         $b    B'nin işlemi.
	 * @return array{0:mixed,1:array<string,mixed>} [B sonucu|istisnası, çocuk sonucu]
	 */
	private function hold_then( string $op, array $args, callable $b ): array {
		$out = array( null, array() );
		$this->with_autocommit(
			function () use ( $op, $args, $b, &$out ): void {
				$race = Race::start( $op, $args, 1500, 'commit', $this->caps );
				$race->wait_ready();
				[ $mine, $waited ] = $this->attempt( $b );
				$child             = $race->finish();
				$this->assertNotSame( LockBusyException::class, $child['error'] ?? '', 'K11: çocukta mhmtemzilo_busy: ' . (string) wp_json_encode( $child ) );
				$this->assertGreaterThan( 0.8, $waited, 'B kaynak kilidinde beklemedi — yarış kurulmadı' );
				$out = array( $mine, $child );
			}
		);
		return $out;
	}

	/**
	 * SQL değişmezi: birimde tek (ürün, başlangıç), sahipsiz satır yok, satır sayısı ≤ en küçük kapasite, koltuklar ayrık;
	 * hiçbir siparişte iki etkin satır aynı başlangıçta değil.
	 *
	 * @param string $step Adım adı.
	 */
	private function assert_invariant( string $step ): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$occ  = Schema::table( 'occupancy' );
		$res  = Schema::table( 'reservations' );
		$rows = $wpdb->get_results( "SELECT o.unit_start, COUNT(*) AS n, COUNT(DISTINCT r.product_id, r.starts_at) AS owners, MIN(r.capacity) AS cap, SUM(r.id IS NULL) AS orphans, COUNT(DISTINCT o.seat) AS seats FROM {$occ} o LEFT JOIN {$res} r ON r.id = o.reservation_id GROUP BY o.resource_id, o.unit_start", ARRAY_A );
		$this->assertSame( '', $wpdb->last_error, $step );
		foreach ( (array) $rows as $row ) {
			$where = "{$step} @ {$row['unit_start']}";
			$this->assertSame( 0, (int) $row['orphans'], "{$where}: sahipsiz doluluk satırı" );
			$this->assertSame( 1, (int) $row['owners'], "{$where}: birimde birden çok (ürün, başlangıç)" );
			$this->assertLessThanOrEqual( (int) $row['cap'], (int) $row['n'], "{$where}: satır sayısı en küçük kapasiteyi aşıyor" );
			$this->assertSame( (int) $row['n'], (int) $row['seats'], "{$where}: koltuk çakışması" );
		}
		$dups = (array) $wpdb->get_results( "SELECT order_id, starts_at, COUNT(*) AS n FROM {$res} WHERE order_id IS NOT NULL AND status IN ('held','confirmed') GROUP BY order_id, starts_at HAVING n > 1", ARRAY_A );
		$this->assertSame( array(), $dups, "{$step}: siparişte aynı başlangıç" );
	}

	private function start_of( int $id ): string {
		return (string) ReservationRepository::find( $id )?->startsAt->format( 'Y-m-d H:i:s' );
	}

	/** A: müşteri taşıması son koltuğu COMMIT'siz tutar; B: checkout alması aynı dilimi ister → bekler, tam biri kazanır. */
	public function test_customer_move_vs_checkout_same_last_seat_one_wins(): void {
		$id = ReservationRepository::claim( $this->req( self::Q, 5001, array( '2026-11-17 10:00:00' ), 30 ) )[0];
		$this->assert_invariant( 'kurulum' );
		[ $b, $child ] = $this->hold_then(
			'reschedule',
			self::customer_args( $id, '2026-11-17 11:00:00' ),
			fn() => ReservationRepository::claim( $this->req( self::Q, 5002, array( '2026-11-17 11:00:00' ), 30 ) )
		);
		$this->assertTrue( $child['ok'] && true === $child['result'], (string) wp_json_encode( $child ) );
		$this->assertInstanceOf( SlotTakenException::class, $b, 'checkout son koltuğu alamaz' );
		$this->assertSame( '2026-11-17 11:00:00', $this->start_of( $id ) );
		$this->assert_invariant( 'taşıma kazandı' );

		// Ters yön: A checkout alması (COMMIT'siz), B müşteri taşıması → taşıma SlotTaken, eski saat yerinde.
		$id2             = ReservationRepository::claim( $this->req( self::Q, 5003, array( '2026-11-17 13:00:00' ), 30 ) )[0];
		[ $b2, $child2 ] = $this->hold_then(
			'claim',
			array( self::wire( $this->req( self::Q, 5004, array( '2026-11-17 14:00:00' ), 30 ) ) ),
			fn() => ReservationRepository::reschedule( $id2, self::utc( '2026-11-17 14:00:00' ), true, false, null, 'customer' )
		);
		$this->assertTrue( $child2['ok'], (string) wp_json_encode( $child2 ) );
		$this->assertInstanceOf( SlotTakenException::class, $b2 );
		$this->assertSame( '2026-11-17 13:00:00', $this->start_of( $id2 ) );
		$this->assert_invariant( 'checkout kazandı' );
	}

	/** İki kardeş aynı başlangıca (kapasite 3, tek başına koltuk kısıtı yok) yarışır: biri kazanır, diğeri SameOrderStart. */
	public function test_two_siblings_to_same_start_one_wins(): void {
		$ids = ReservationRepository::claim( $this->req( self::P, 5101, array( '2026-11-17 10:00:00', '2026-11-17 12:00:00' ), 60 ) );
		$this->assert_invariant( 'kurulum' );
		[ $b, $child ] = $this->hold_then(
			'reschedule',
			self::customer_args( $ids[0], '2026-11-17 14:00:00' ),
			fn() => ReservationRepository::reschedule( $ids[1], self::utc( '2026-11-17 14:00:00' ), true, false, null, 'customer' )
		);
		$this->assertTrue( $child['ok'] && true === $child['result'], (string) wp_json_encode( $child ) );
		$this->assertInstanceOf( SameOrderStartException::class, $b );
		$this->assertSame( '2026-11-17 14:00:00', $this->start_of( $ids[0] ) );
		$this->assertSame( '2026-11-17 12:00:00', $this->start_of( $ids[1] ) );
		$this->assert_invariant( 'kardeşler' );
	}
}
