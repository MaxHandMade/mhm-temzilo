<?php
/**
 * Bir e-posta adresinin rezervasyonları: satırdaki kopyaya ya da siparişin güncel fatura e-postasına göre.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Silici ve dışa aktarıcının ortak eşleşmesi. Siparişte adres düzeltildiyse satırdaki kopya eski adresi taşır; yalnız
 * kopyaya bakmak kişinin satırını atlardı. Boşaltılmış satır sipariş üzerinden yeniden eşleşmez.
 */
final class Owner {

	/**
	 * `WHERE` koşulu ve değerleri (`$wpdb->prepare` için; `r` rezervasyon tablosunun takma adı).
	 *
	 * @param string $email E-posta.
	 * @return array{0:string,1:list<int|string>}
	 */
	public static function where( string $email ): array {
		$orders = self::orders( $email );
		if ( ! $orders ) {
			return array( 'r.customer_email = %s', array( $email ) );
		}
		$in = implode( ',', array_fill( 0, count( $orders ), '%d' ) );
		return array(
			"(r.customer_email = %s OR (r.order_id IN ({$in}) AND (r.customer_name <> '' OR r.customer_email <> '' OR r.customer_phone <> '')))",
			array_merge( array( $email ), $orders ),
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
