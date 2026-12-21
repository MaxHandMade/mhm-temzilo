<?php
/**
 * Sabit pencereli hız sınırı sayacı.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Kova + özne başına sabit pencere sayacı. Anahtar: mhmappt_{kova}_{md5(özne)}_{floor(zaman/pencere)}.
 * Harici nesne önbelleği varsa wp_cache_add + wp_cache_incr (grup mhmappt), yoksa transient satırında tek ifadelik artış.
 */
final class RateLimit {

	/** Nesne önbelleği grubu. */
	private const CACHE_GROUP = 'mhmappt';

	/**
	 * Sayacı bir artırır; sınır aşılmadıysa true, aşıldıysa false döndürür.
	 *
	 * @param string $bucket  Kova adı (ör. avail).
	 * @param string $subject Özne (ör. IP).
	 * @param int    $limit   Pencere başına en çok istek.
	 * @param int    $window  Pencere uzunluğu (sn).
	 */
	public static function hit( string $bucket, string $subject, int $limit, int $window ): bool {
		$key = self::key( $bucket, $subject, $window );
		// Anahtar pencere sınırında değişir; 2 pencere ömrü eski anahtarın sınırda erken silinmesini önler (0/negatif pencereye karşı en az 2 sn).
		$ttl = 2 * max( 1, $window );

		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::CACHE_GROUP, $ttl );
			$n = wp_cache_incr( $key, 1, self::CACHE_GROUP );
			$n = false === $n ? 1 : (int) $n;
		} else {
			$n = self::increment( $key, $ttl );
		}
		return $n <= $limit;
	}

	/**
	 * Nesne önbelleği yokken tek ifadede artırır (1.4.0): "oku, bir ekle, yaz" aynı anda gelen istekleri tek sayardı.
	 * Satırlar WordPress transient biçimindedir; `get_transient()` okur, süresi dolunca WordPress siler.
	 *
	 * @param string $key Anahtar.
	 * @param int    $ttl Ömür (sn).
	 * @return int Yeni değer; veritabanı hatasında 0 (istek geçer).
	 */
	private static function increment( string $key, int $ttl ): int {
		global $wpdb;
		$name = '_transient_' . $key;
		$done = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, \'1\', \'off\') ON DUPLICATE KEY UPDATE option_value = LAST_INSERT_ID(CAST(option_value AS UNSIGNED) + 1)', $wpdb->options, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomik artış; WordPress API'sinde karşılığı yok, önbellek aşağıda güncellenir.
		if ( ! $done ) {
			return 0;
		}
		// Etkilenen satır: 1 = yeni satır, 2 = var olan artırıldı (yeni değer LAST_INSERT_ID ile döner).
		$n = 1 === $done ? 1 : (int) $wpdb->insert_id;
		if ( 1 === $done ) {
			add_option( '_transient_timeout_' . $key, time() + $ttl, '', false );
		}
		// Bu sürecin seçenek önbelleği eski değeri ya da "yok" bilgisini tutuyor olabilir.
		wp_cache_set( $name, (string) $n, 'options' );
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && isset( $missing[ $name ] ) ) {
			unset( $missing[ $name ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
		return $n;
	}

	/**
	 * Sayacı artırmadan sınırın içinde olup olmadığına bakar.
	 *
	 * Sınır: sayaç `$limit`'e EŞİTKEN hâlâ true döner (`hit` ile aynı `<=`); yani `peek` "bir sonraki `hit` geçer mi" değil,
	 * "şu ana kadar sınır aşıldı mı" sorusunu yanıtlar. Sayaç tam `$limit`'teyken `peek` true der ama sonraki `hit` false döner.
	 *
	 * @param string $bucket  Kova adı.
	 * @param string $subject Özne.
	 * @param int    $limit   Pencere başına en çok istek.
	 * @param int    $window  Pencere uzunluğu (sn).
	 */
	public static function peek( string $bucket, string $subject, int $limit, int $window ): bool {
		$key = self::key( $bucket, $subject, $window );
		if ( wp_using_ext_object_cache() ) {
			$n = (int) wp_cache_get( $key, self::CACHE_GROUP );
		} else {
			$n = (int) get_transient( $key );
		}
		return $n <= $limit;
	}

	/**
	 * İstemci IP'si: yalnız REMOTE_ADDR; X-Forwarded-For okunmaz (sahtelenebilir). Yoksa ''.
	 */
	public static function ip(): string {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/**
	 * Pencere anahtarı.
	 *
	 * @param string $bucket  Kova.
	 * @param string $subject Özne.
	 * @param int    $window  Pencere (sn).
	 */
	private static function key( string $bucket, string $subject, int $window ): string {
		return 'mhmappt_' . $bucket . '_' . md5( $subject ) . '_' . (int) floor( Clock::now()->getTimestamp() / max( 1, $window ) );
	}
}
