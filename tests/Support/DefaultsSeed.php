<?php
/**
 * 1.5.2 davranışının kaydı (`Defaults152Test`, `StatementLogTest`) için sabit mağaza: donuk saat, Europe/Berlin, kapasite 1 ve 5,
 * ara 0 ve 15, kapalı gün, kapalı gün parçası, ek açık saat, bir koltuğu dolu grup, arka arkaya iki saatli sipariş.
 *
 * Yalnız dışarıdan girer: REST uçları, `CheckoutFlow` ve WooCommerce siparişi. Depo, hesaplayıcı ya da mola sınıflarını
 * çağırmaz, tabloları düz SQL ile okur: iç imzalar değişince kayıt da tohum da olduğu gibi kalır.
 *
 * Belirlilik: `time()`'a bakılmaz; tablo öneki, otomatik artan kimlikler ve koşu sırası sonucu etkilemez.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Support;

use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Support\Clock;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test; tablo adı önek + sabit ad.

final class DefaultsSeed {

	/** Sabit "şimdi" (UTC): randevu haftasından bir hafta önce. */
	public const NOW_UTC = '2031-07-07T06:00:00Z';

	/** Sabit site saat dilimi (yazın UTC+02:00). */
	public const TIMEZONE = 'Europe/Berlin';

	/** Randevu haftası: her randevu bu günden itibaren, kayıt sırasında üretilen her zaman bundan önce. */
	public const MONDAY = '2031-07-14';

	/** 10:00-11:00 kapalı. */
	public const TUESDAY = '2031-07-15';

	/** Tüm gün kapalı. */
	public const WEDNESDAY = '2031-07-16';

	/** Olağan saatlere 17:00-19:00 eklenir. */
	public const THURSDAY = '2031-07-17';

	/** Haftalık düzende kapalı, 10:00-13:00 ek açık. */
	public const SATURDAY = '2031-07-19';

	/** Aralık sonu. */
	public const SUNDAY = '2031-07-20';

	/** Değiştirilen çekirdek seçenekleri (`TemziloTestCase` yalnız `mhmappt_*` seçeneklerini geri yükler). */
	private const CORE_OPTIONS = array( 'timezone_string', 'gmt_offset', 'time_format' );

	private const ADMIN = 'defaults-seed-admin';

	/**
	 * Çekirdek seçeneklerinin şimdiki değerleri (`set_up`'ta alınır).
	 *
	 * @return array<string,mixed>
	 */
	public static function core_options(): array {
		return array_combine( self::CORE_OPTIONS, array_map( 'get_option', self::CORE_OPTIONS ) );
	}

	/**
	 * Çekirdek seçeneklerini geri yazar (`tear_down`).
	 *
	 * @param array<string,mixed> $options `core_options()` sonucu.
	 */
	public static function restore_core_options( array $options ): void {
		foreach ( $options as $name => $value ) {
			update_option( $name, $value );
		}
	}

	/**
	 * Saati dondurur; saat dilimini, haftalık düzeni, kuralları ve istisnaları kurar.
	 *
	 * @param int $buffer_min Randevular arası ara (dk).
	 */
	public static function shop( int $buffer_min ): void {
		update_option( 'timezone_string', self::TIMEZONE );
		update_option( 'gmt_offset', 0 );
		update_option( 'time_format', 'H:i' );
		Clock::freeze( new \DateTimeImmutable( self::NOW_UTC ) );

		$day = array(
			array(
				'from' => '09:00',
				'to'   => '12:00',
			),
			array(
				'from' => '13:00',
				'to'   => '17:00',
			),
		);
		self::admin( 'PUT', '/schedule', array( 'days' => array( $day, $day, $day, $day, $day, array(), array() ) ) );
		self::admin(
			'PUT',
			'/rules',
			array(
				'leadHours'              => 2,
				'horizonDays'            => 62,
				'bufferMin'              => $buffer_min,
				'cardHoldMin'            => 45,
				'bankHoldHours'          => 24,
				'selfServiceOn'          => true,
				'maxCustomerReschedules' => 3,
			)
		);
		foreach ( array(
			array( self::TUESDAY, 'closed', '10:00', '11:00' ),
			array( self::WEDNESDAY, 'closed', null, null ),
			array( self::THURSDAY, 'open', '17:00', '19:00' ),
			array( self::SATURDAY, 'open', '10:00', '13:00' ),
		) as [ $date, $type, $from, $to ] ) {
			self::admin(
				'POST',
				'/exceptions',
				array_filter(
					array(
						'date'      => $date,
						'type'      => $type,
						'from_time' => $from,
						'to_time'   => $to,
					)
				)
			);
		}
	}

	/**
	 * Randevulu ürün; bir siparişte en çok üç saat alınabilir.
	 *
	 * @param int $capacity Koltuk sayısı.
	 * @param int $duration Süre (dk).
	 */
	public static function product( int $capacity, int $duration = 30 ): int {
		$p = new \WC_Product_Simple();
		$p->set_name( 'Fixture Danışmanlık' );
		$p->set_regular_price( '100' );
		$p->set_virtual( true );
		$p->set_status( 'publish' );
		foreach ( array(
			'_mhmappt_enabled'      => 'yes',
			'_mhmappt_duration'     => (string) $duration,
			'_mhmappt_pricing'      => 'per_slot',
			'_mhmappt_min_slots'    => '1',
			'_mhmappt_max_slots'    => '3',
			'_mhmappt_horizon_days' => '62',
			'_mhmappt_capacity'     => (string) $capacity,
		) as $key => $value ) {
			$p->update_meta_data( $key, $value );
		}
		return $p->save();
	}

	/**
	 * Yöneticinin elle eklediği randevu.
	 *
	 * @param int    $product_id Ürün.
	 * @param string $slot       Başlangıç (UTC ISO).
	 * @return int Rezervasyon.
	 */
	public static function manual( int $product_id, string $slot ): int {
		$data = self::admin(
			'POST',
			'/appointments',
			array(
				'product_id' => $product_id,
				'slot'       => $slot,
				'customer'   => array( 'name' => 'Fixture Müşteri' ),
			)
		);
		return (int) $data['id'];
	}

	/**
	 * Randevulu sipariş: talep siparişe yazılır, saatleri `CheckoutFlow::claim` alır. Kapıda ödemede randevu hemen onaylıdır.
	 *
	 * @param int      $product_id Ürün.
	 * @param string[] $slots      Başlangıçlar (UTC ISO).
	 * @param string   $method     Ödeme yöntemi.
	 * @param int      $customer   Üye (0 = misafir).
	 * @throws \RuntimeException Sipariş oluşturulamadı.
	 */
	public static function order( int $product_id, array $slots, string $method = 'cod', int $customer = 0 ): \WC_Order {
		$order = wc_create_order( array( 'customer_id' => $customer ) );
		if ( ! $order instanceof \WC_Order ) {
			throw new \RuntimeException( 'Sipariş oluşturulamadı.' );
		}
		$order->add_product( wc_get_product( $product_id ), count( $slots ) );
		$order->set_created_via( 'store-api' );
		$order->set_payment_method( $method );
		$order->set_billing_first_name( 'Fixture' );
		$order->set_billing_last_name( 'Müşteri' );
		$order->set_billing_email( 'fixture@example.test' );
		$order->update_meta_data( CheckoutFlow::META_REQUESTED, $slots );
		$order->calculate_totals();
		$order->save();
		CheckoutFlow::claim( $order );
		return $order;
	}

	/** Müşteri hesabı (kendi randevusunu oturumuyla yönetir). */
	public static function customer(): int {
		return self::user( 'defaults-seed-customer', 'customer' );
	}

	/**
	 * Yönetici isteği (`mhmtemzilo/v1/admin`); önceki kullanıcı geri gelir. Başarısız yanıt testi düşürür.
	 *
	 * @param string              $method Yöntem.
	 * @param string              $path   Yol.
	 * @param array<string,mixed> $params Sorgu ya da JSON gövde.
	 * @return array<string,mixed>
	 */
	public static function admin( string $method, string $path, array $params = array() ): array {
		$before = get_current_user_id();
		wp_set_current_user( self::user( self::ADMIN, 'administrator' ) );
		try {
			return self::request( $method, '/admin' . $path, $params );
		} finally {
			wp_set_current_user( $before );
		}
	}

	/**
	 * `mhmtemzilo/v1` isteği, şimdiki kullanıcıyla. Başarısız yanıt testi düşürür: yanlışlıkla alınan bir ret kayda girmez.
	 *
	 * @param string              $method Yöntem.
	 * @param string              $path   Yol.
	 * @param array<string,mixed> $params Sorgu (GET) ya da JSON gövde.
	 * @return array<string,mixed>
	 * @throws \RuntimeException Yanıt 2xx değil.
	 */
	public static function request( string $method, string $path, array $params = array() ): array {
		$req = new \WP_REST_Request( $method, '/mhmtemzilo/v1' . $path );
		if ( 'GET' === $method ) {
			$req->set_query_params( $params );
		} else {
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body( (string) wp_json_encode( $params ) );
		}
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			throw new \RuntimeException( esc_html( "{$method} {$path}: " . wp_json_encode( $res->get_data() ) ) );
		}
		return (array) $res->get_data();
	}

	/**
	 * Rezervasyon satırları (başlangıca göre artan), tablodan.
	 *
	 * @param int|null $order_id Yalnız bu sipariş (null = hepsi).
	 * @return list<array<string,string|null>>
	 */
	public static function rows( ?int $order_id = null ): array {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}mhmappt_reservations ORDER BY starts_at, id", ARRAY_A );
		return array_values( array_filter( $rows, static fn( array $r ): bool => null === $order_id || (int) $r['order_id'] === $order_id ) );
	}

	/**
	 * Tabloların okunur özeti, ör. `07-14 10:00 held/pending units 3 seat 1` (saatler yerel).
	 *
	 * @param int|null $order_id Yalnız bu sipariş (null = hepsi).
	 * @return list<string>
	 */
	public static function summary( ?int $order_id = null ): array {
		global $wpdb;
		$out = array();
		foreach ( self::rows( $order_id ) as $r ) {
			$units = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, GROUP_CONCAT(DISTINCT seat ORDER BY seat) AS seats FROM {$wpdb->prefix}mhmappt_occupancy WHERE reservation_id = %d", $r['id'] ), ARRAY_A );
			$start = ( new \DateTimeImmutable( (string) $r['starts_at'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( self::TIMEZONE ) );
			$out[] = sprintf( '%s %s/%s units %d seat %s', $start->format( 'm-d H:i' ), $r['status'], $r['payment_state'], $units['n'], $units['seats'] ?? '-' );
		}
		return $out;
	}

	/**
	 * Kaydedilmiş fikstür; dosya yoksa null (çağıran test düşer, atlamaz).
	 *
	 * @param string $file Dosya.
	 */
	public static function recorded( string $file ): ?object {
		return is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), false, 512, JSON_THROW_ON_ERROR ) : null;
	}

	/**
	 * Kayıt: `$key`'i fikstüre yazar, diğer anahtarları korur. Anahtar sırası `$keys`; listede olmayan eski anahtar düşer.
	 *
	 * @param string   $file  Dosya.
	 * @param string   $key   Anahtar.
	 * @param mixed    $value Kayıt.
	 * @param string[] $keys  Tüm anahtarlar.
	 */
	public static function record( string $file, string $key, $value, array $keys ): void {
		$all         = (array) ( self::recorded( $file ) ?? array() );
		$all[ $key ] = $value;
		$out         = array();
		foreach ( $keys as $k ) {
			if ( array_key_exists( $k, $all ) ) {
				$out[ $k ] = $all[ $k ];
			}
		}
		file_put_contents( $file, self::json( $out ) );
	}

	/**
	 * Hafta düzeni.
	 *
	 * @param array<int,string[]> $days Gün (0 = Pazartesi) → aralıklar ("09:00-17:00"); verilmeyen gün kapalı.
	 * @return list<list<array{from:string,to:string}>>
	 */
	public static function week( array $days ): array {
		$out = array_fill( 0, 7, array() );
		foreach ( $days as $day => $ranges ) {
			foreach ( $ranges as $range ) {
				[ $from, $to ] = explode( '-', $range );
				$out[ $day ][] = array(
					'from' => $from,
					'to'   => $to,
				);
			}
		}
		return $out;
	}

	/**
	 * Fikstürün kodlaması.
	 *
	 * @param mixed $value Değer.
	 */
	public static function json( $value ): string {
		return wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
	}

	/**
	 * Kullanıcı (yoksa kurulur; test sonunda `TemziloTestCase` siler).
	 *
	 * @param string $login Ad.
	 * @param string $role  Rol.
	 */
	private static function user( string $login, string $role ): int {
		$user = get_user_by( 'login', $login );
		return $user ? $user->ID : (int) wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => 'x',
				'user_email' => $login . '@example.test',
				'role'       => $role,
			)
		);
	}
}
