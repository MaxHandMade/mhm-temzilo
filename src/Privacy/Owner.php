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
 * kopyaya bakmak kişinin satırını atlar, eski adresin sahibine de başkasının randevusunu verirdi (`outdated`). Boşaltılmış
 * satır sipariş üzerinden yeniden eşleşmez.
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
		$ids = array_map(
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
		return array_values( array_diff( $ids, self::outdated( $email ) ) );
	}

	/**
	 * Adresi yalnız satırdaki kopyada kalmış randevular: siparişi duruyor, anonimleştirilmemiş ve başka geçerli bir fatura
	 * adresi taşıyor. Bu adresin sahibine ait değildir.
	 *
	 * @param string $email E-posta.
	 * @return list<int>
	 */
	public static function outdated( string $email ): array {
		global $wpdb;
		if ( '' === $email || ! function_exists( 'wc_get_order' ) ) {
			return array();
		}
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, order_id FROM %i WHERE customer_email = %s AND order_id IS NOT NULL ORDER BY id ASC', Schema::table( 'reservations' ), $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz (WP kişisel veri aracı); WordPress API'si yok, taze okuma gerekir.
		$moved = array();
		$ids   = array();
		foreach ( $rows as $row ) {
			$order_id           = (int) $row['order_id'];
			$moved[ $order_id ] = $moved[ $order_id ] ?? self::moved( $order_id, $email );
			if ( $moved[ $order_id ] ) {
				$ids[] = (int) $row['id'];
			}
		}
		return $ids;
	}

	/**
	 * Sipariş artık başka bir kişinin adresini mi taşıyor?
	 *
	 * @param int    $order_id Sipariş.
	 * @param string $email    Satırdaki adres.
	 */
	private static function moved( int $order_id, string $email ): bool {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || 'yes' === $order->get_meta( '_anonymized' ) ) {
			return false;
		}
		$now = (string) $order->get_billing_email();
		return (bool) is_email( $now ) && 0 !== strcasecmp( $now, $email );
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
