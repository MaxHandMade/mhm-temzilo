<?php
/**
 * Randevunun güncel iletişim bilgisi: siparişte düzeltilmişse siparişinki, yoksa rezervasyonun kopyası.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Notify;

use MhmTemzilo\Reservation\Reservation;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

/**
 * Rezervasyon satırı alındığı andaki bilgiyi taşır; mağaza siparişte adresi düzeltince satır eskir. Okuyan her yer
 * (e-posta, takvim dosyası, yönetici ekranı, CSV) bu tek yerden sorar.
 */
final class Contact {

	/**
	 * Güncel ad, e-posta ve telefon. Satırda BOŞ olan alan boş kalır: silinmiş kişinin bilgisi siparişten geri gelmez.
	 * WooCommerce'in anonimleştirdiği siparişin yer tutucuları (`deleted@site.invalid`) kullanılmaz.
	 *
	 * @param Reservation    $r     Rezervasyon.
	 * @param \WC_Order|null $order Sipariş (null = satırın siparişi okunur).
	 * @return array{name:string,email:string,phone:string}
	 */
	public static function of( Reservation $r, ?\WC_Order $order = null ): array {
		$own = array(
			'name'  => $r->customerName,
			'email' => $r->customerEmail,
			'phone' => $r->customerPhone,
		);
		if ( '' === implode( '', $own ) ) {
			return $own;
		}
		if ( null === $order && null !== $r->orderId ) {
			$found = wc_get_order( $r->orderId );
			$order = $found instanceof \WC_Order ? $found : null;
		}
		if ( null === $order || 'yes' === $order->get_meta( '_anonymized' ) ) {
			return $own;
		}
		$email = (string) $order->get_billing_email();
		$now   = array(
			'name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'email' => is_email( $email ) ? $email : '',
			'phone' => (string) $order->get_billing_phone(),
		);
		foreach ( $own as $key => $value ) {
			if ( '' !== $value && '' !== $now[ $key ] ) {
				$own[ $key ] = $now[ $key ];
			}
		}
		return $own;
	}
}
