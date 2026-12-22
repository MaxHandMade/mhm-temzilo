<?php
/**
 * Müşteri: randevu iptal edildi. (düz metin)
 *
 * Bu şablon temada `yourtheme/woocommerce/emails/plain/mhmtemzilo-customer-cancelled.php` olarak ezilebilir.
 *
 * @package MhmTemzilo
 *
 * @var string                    $email_heading      Başlık.
 * @var string                    $additional_content Ek içerik (ayarlardan).
 * @var list<array<string,mixed>> $bookings           Biçimlenmiş satırlar (Notify\Format::row).
 * @var \WC_Order|null            $order              Sipariş (elle eklenende null).
 * @var string                    $order_number       Sipariş numarası.
 * @var string                    $order_url          Sipariş bağlantısı.
 * @var string                    $reason             Bağlam (ör. bank_expired, customer).
 * @var bool                      $refund_note        Müşteriye iade cümlesi yazılsın mı (ödeme alınmadıysa false).
 * @var bool                      $has_ics            Takvim dosyası ekli mi.
 * @var bool                      $sent_to_admin      Yöneticiye mi.
 * @var bool                      $plain_text         Düz metin mi.
 * @var \WC_Email                 $email              E-posta.
 */

defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";
if ( 'customer' === $reason ) {
	echo esc_html( __( 'You cancelled your booking.', 'mhm-temzilo' ) ) . "\n\n";
	if ( $refund_note ?? true ) {
		echo esc_html( __( 'Your payment is not refunded automatically. Please contact the shop about any refund.', 'mhm-temzilo' ) ) . "\n\n";
	}
} else {
	echo esc_html( wp_strip_all_tags( 'bank_expired' === $reason ? __( 'The bank transfer was not received before the deadline, so your booking has been cancelled and the time slot released.', 'mhm-temzilo' ) : __( 'Your booking has been cancelled.', 'mhm-temzilo' ) ) ) . "\n\n";
}

wc_get_template(
	'emails/plain/mhmtemzilo-booking-details.php',
	array(
		'bookings'      => $bookings,
		'sent_to_admin' => $sent_to_admin,
		'order_number'  => $order_number,
		'order_url'     => $order_url,
		'has_ics'       => $has_ics,
	),
	'',
	$email->template_base
);

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WC süzgeci.
