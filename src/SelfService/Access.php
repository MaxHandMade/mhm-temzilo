<?php
/**
 * Müşteri eylem yetkisi: üye oturumu ya da misafir belirteci (spec §3.2.6 yetki tablosu).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\SelfService;

use MhmTemzilo\Reservation\Reservation;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

/**
 * Salt okunur; sipariş anahtarı üye siparişinde ASLA kabul edilmez.
 */
final class Access {

	/**
	 * İstek bu rezervasyon üzerinde işlem yapabilir mi.
	 *
	 * @param Reservation      $r   Rezervasyon.
	 * @param \WC_Order        $o   Sipariş.
	 * @param \WP_REST_Request $req İstek.
	 */
	public static function resolve( Reservation $r, \WC_Order $o, \WP_REST_Request $req ): bool {
		if ( null === $r->orderId || $r->orderId !== $o->get_id() ) {
			return false;
		}
		$customer = (int) $o->get_customer_id();
		if ( $customer > 0 ) {
			$uid = get_current_user_id();
			return $uid > 0 && $uid === $customer;
		}
		$auth = $req->get_param( 'auth' );
		return is_string( $auth ) && Token::verify( $auth, $o );
	}
}
