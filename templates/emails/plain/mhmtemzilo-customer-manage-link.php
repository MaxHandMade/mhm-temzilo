<?php
/**
 * Müşteri: randevuyu değiştirme/iptal bağlantısı.
 *
 * Bu şablon temada `yourtheme/woocommerce/emails/plain/mhmtemzilo-customer-manage-link.php` olarak ezilebilir.
 *
 * @package MhmTemzilo
 *
 * @var string                    $email_heading      Başlık.
 * @var string                    $additional_content Ek içerik (ayarlardan).
 * @var list<array<string,mixed>> $bookings           Biçimlenmiş satırlar (Notify\Format::row).
 * @var string                    $order_number       Sipariş numarası.
 * @var string                    $order_url          Sipariş bağlantısı.
 * @var bool                      $has_ics            Takvim dosyası ekli mi.
 * @var bool                      $sent_to_admin      Yöneticiye mi.
 * @var string                    $manage_url         Tek kullanımlık yönetim bağlantısı.
 * @var \WC_Email                 $email              E-posta.
 */

defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";
echo esc_html( __( 'Change or cancel your booking', 'mhm-temzilo' ) ) . ': ' . esc_url_raw( $manage_url ) . "\n\n";
echo esc_html( __( 'The link works for 30 minutes and only once.', 'mhm-temzilo' ) ) . "\n\n";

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
