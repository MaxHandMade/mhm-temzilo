<?php
/**
 * Müşteri: randevu iptal edildi.
 *
 * Bu şablon temada `yourtheme/woocommerce/emails/mhmtemzilo-customer-cancelled.php` olarak ezilebilir.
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

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WC kancası.
?>
<?php if ( 'customer' === $reason ) : ?>
<p><?php esc_html_e( 'You cancelled your booking.', 'mhm-temzilo' ); ?></p>
	<?php if ( $refund_note ?? true ) : ?>
<p><?php esc_html_e( 'Your payment is not refunded automatically. Please contact the shop about any refund.', 'mhm-temzilo' ); ?></p>
	<?php endif; ?>
<?php else : ?>
<p><?php echo esc_html( 'bank_expired' === $reason ? __( 'The bank transfer was not received before the deadline, so your booking has been cancelled and the time slot released.', 'mhm-temzilo' ) : __( 'Your booking has been cancelled.', 'mhm-temzilo' ) ); ?></p>
<?php endif; ?>
<?php
wc_get_template(
	'emails/mhmtemzilo-booking-details.php',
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
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WC kancası.
