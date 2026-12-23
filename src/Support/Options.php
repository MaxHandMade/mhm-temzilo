<?php
/**
 * Sonucu okunan ayar yazımı (1.5.2).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * `update_option()` hem "değer zaten aynı" hem "yazılamadı" için false döndürür; burada ikisi ayrılır.
 */
final class Options {

	/**
	 * Seçeneği yazar (otomatik yüklenmez).
	 *
	 * @param string $name  Seçenek.
	 * @param mixed  $value Değer.
	 * @return \WP_Error|null null = seçenek şimdi bu değeri taşıyor; hata = yazılamadı, eski değer duruyor.
	 */
	public static function write( string $name, $value ): ?\WP_Error {
		if ( update_option( $name, $value, false ) || maybe_serialize( get_option( $name ) ) === maybe_serialize( $value ) ) {
			return null;
		}
		return self::failed();
	}

	/**
	 * Ayar yazılamadı: 500 (doğrulama hatası değildir).
	 */
	public static function failed(): \WP_Error {
		return new \WP_Error( 'mhmtemzilo_db_error', __( 'Saving failed. Please try again.', 'mhm-temzilo' ), array( 'status' => 500 ) );
	}
}
