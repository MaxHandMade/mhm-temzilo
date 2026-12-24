<?php
/**
 * Bir isteğe hangi takvimler hizmet edebilir? Eklentisiz mağazada tek takvim vardır.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Availability;

defined( 'ABSPATH' ) || exit;

/**
 * Yalnız yeni saat sorarken kullanılır. Kayıtlı randevu için sorulmaz: onun takvimi kendi satırındadır (`Reservation::$resourceId`).
 */
final class Calendars {

	/** Eklentisiz mağazanın takvimi. */
	public const DEFAULT_ID = 1;

	/** Listeden en çok bu kadarı kullanılır. */
	public const MAX = 20;

	/** Bağlamın anahtarları ve verilmeyenlerin değeri. */
	private const CONTEXT = array(
		'product_id'   => 0,
		'variation_id' => 0,
		'purpose'      => 'customer',
		'request'      => null,
		'order'        => null,
	);

	/**
	 * Aday takvimler, tercih sırasıyla. Boş liste = bu isteğe kimse hizmet edemez. Süzgeç dizi döndürmezse varsayılan kalır;
	 * 1 ve üstü tam sayı olmayanlar ile yinelenenler atılır (rakamlı metin sayılır: `$wpdb->get_col()` öyle verir).
	 *
	 * @param array<string,mixed> $context `product_id`, `variation_id`, `purpose` (customer|admin), `request` (\WP_REST_Request|null), `order` (\WC_Order|null).
	 * @return list<int>
	 */
	public static function candidates( array $context ): array {
		$context = array_merge( self::CONTEXT, array_intersect_key( $context, self::CONTEXT ) );
		$answer  = apply_filters( 'mhmtemzilo_calendars', array( self::DEFAULT_ID ), $context );
		if ( ! is_array( $answer ) ) {
			return array( self::DEFAULT_ID );
		}
		$out = array();
		foreach ( $answer as $id ) {
			$id = is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ? (int) $id : 0;
			if ( $id >= 1 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return array_slice( $out, 0, self::MAX );
	}
}
