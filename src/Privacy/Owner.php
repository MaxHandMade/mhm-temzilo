<?php
/**
 * Bir e-posta adresinin rezervasyonları: satırdaki kopyaya ya da siparişin güncel fatura e-postasına göre.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Privacy;

use MhmTemzilo\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Silici ve dışa aktarıcının ortak eşleşmesi. Siparişte adres düzeltildiyse satırdaki kopya eski adresi taşır; yalnız
 * kopyaya bakmak kişinin satırını atlardı. Boşaltılmış satır sipariş üzerinden yeniden eşleşmez.
 */
final class Owner {

	/**
	 * Eşleşen rezervasyon kimlikleri, artan.
	 *
	 * @param string $email E-posta.
	 * @return list<int>
	 */
	public static function ids( string $email ): array {
		global $wpdb;
		return array_map(
			'intval',
			(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz (WP kişisel veri aracı); WordPress API'si yok, taze okuma gerekir.
				$wpdb->prepare(
					"SELECT id FROM %i WHERE customer_email = %s OR ( FIND_IN_SET(order_id, %s) AND ( customer_name <> '' OR customer_email <> '' OR customer_phone <> '' ) ) ORDER BY id ASC",
					Schema::table( 'reservations' ),
					$email,
					implode( ',', self::orders( $email ) )
				)
			)
		);
	}

	/**
	 * Fatura e-postası bu adres olan siparişler.
	 *
	 * @param string $email E-posta.
	 * @return list<int>
	 */
	private static function orders( string $email ): array {
		if ( '' === $email || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		return array_map(
			'intval',
			(array) wc_get_orders(
				array(
					'billing_email' => $email,
					'status'        => Anonymiser::orderStatuses(),
					'limit'         => -1,
					'return'        => 'ids',
				)
			)
		);
	}
}
