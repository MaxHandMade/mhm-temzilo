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
 * Harici nesne önbelleği varsa wp_cache_add + wp_cache_incr (grup mhmappt), yoksa transient.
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
			$n = (int) get_transient( $key ) + 1;
			set_transient( $key, $n, $ttl );
		}
		return $n <= $limit;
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
