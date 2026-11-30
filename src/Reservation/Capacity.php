<?php
/**
 * Kapasite kaynağı: ürün başına koltuk sayısının tek okuma noktası.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Reservation;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- imzalar ve yöntem adları sözleşmeyle camelCase.

/**
 * Kapasite yalnız ürünün `_mhmappt_capacity` alanından (Temzilo sekmesi) gelir; 1..MAX aralığına sıkıştırılır.
 */
final class Capacity {

	/**
	 * Üst sınır.
	 */
	public const MAX = 50;

	/**
	 * Ürün meta anahtarı.
	 */
	public const META = '_mhmappt_capacity';

	/**
	 * Ürünün güncel kapasitesi (alan yok ya da geçersizse 1).
	 *
	 * @param int $productId Ürün kimliği.
	 */
	public static function forProduct( int $productId ): int {
		// `get_metadata` (get_post_meta ile aynı okuma): yarış testinin SHORTINIT çocuk sürecinde de var.
		$value = (int) get_metadata( 'post', $productId, self::META, true );
		return max( 1, min( self::MAX, $value ) );
	}
}
