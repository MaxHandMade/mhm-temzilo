<?php
/**
 * Temzilo e-postalarının ortak randevu ayrıntıları (düz metin).
 *
 * Bu şablon temada `yourtheme/woocommerce/emails/plain/mhmtemzilo-booking-details.php` olarak ezilebilir.
 *
 * @package MhmTemzilo
 *
 * @var list<array<string,mixed>> $bookings      Biçimlenmiş satırlar (Notify\Format::row).
 * @var bool                      $sent_to_admin Yöneticiye mi.
 * @var string                    $order_number  Sipariş numarası ('' = elle eklenen).
 * @var string                    $order_url     Sipariş bağlantısı ('' = yok).
 * @var bool                      $has_ics       Takvim dosyası ekli mi.
 */

defined( 'ABSPATH' ) || exit;

foreach ( $bookings as $mhmtemzilo_booking ) {
	echo esc_html( wp_strip_all_tags( $mhmtemzilo_booking['date'] . ' · ' . $mhmtemzilo_booking['time'] ) ) . "\n";
	echo esc_html( wp_strip_all_tags( __( 'Service', 'mhm-temzilo' ) . ': ' . $mhmtemzilo_booking['service'] ) ) . "\n";
	echo esc_html( wp_strip_all_tags( __( 'Time zone', 'mhm-temzilo' ) . ': ' . $mhmtemzilo_booking['timezone'] ) ) . "\n";
	if ( '' !== $mhmtemzilo_booking['location'] ) {
		echo esc_html( wp_strip_all_tags( __( 'Location', 'mhm-temzilo' ) . ': ' . $mhmtemzilo_booking['location'] ) ) . "\n";
	}
	if ( $sent_to_admin ) {
		echo esc_html( wp_strip_all_tags( __( 'Customer', 'mhm-temzilo' ) . ': ' . $mhmtemzilo_booking['customer_name'] ) ) . "\n";
		echo esc_html( wp_strip_all_tags( __( 'Email / Phone', 'mhm-temzilo' ) . ': ' . implode( ' · ', array_filter( array( $mhmtemzilo_booking['customer_email'], $mhmtemzilo_booking['customer_phone'] ) ) ) ) ) . "\n";
		echo esc_html( wp_strip_all_tags( __( 'Payment', 'mhm-temzilo' ) . ': ' . $mhmtemzilo_booking['payment'] ) ) . "\n";
	}
	foreach ( $mhmtemzilo_booking['answers'] ?? array() as $mhmtemzilo_answer ) {
		echo esc_html( wp_strip_all_tags( $mhmtemzilo_answer['label'] . ': ' . $mhmtemzilo_answer['value'] ) ) . "\n";
	}
	echo "\n";
}

$mhmtemzilo_can_manage = ! $sent_to_admin && in_array( true, array_column( $bookings, 'can_manage' ), true );
if ( '' !== $order_url ) {
	echo esc_html(
		$sent_to_admin
			/* translators: %s: order number. */
			? sprintf( __( 'Open order #%s in the dashboard', 'mhm-temzilo' ), $order_number )
			/* translators: %s: order number. */
			: ( $mhmtemzilo_can_manage
			/* translators: %s: order number. */
			? sprintf( __( 'View or change your booking #%s', 'mhm-temzilo' ), $order_number )
			/* translators: %s: order number. */
			: sprintf( __( 'View order #%s', 'mhm-temzilo' ), $order_number ) )
	) . ': ' . esc_url_raw( $order_url ) . "\n\n";
}

if ( $has_ics ) {
	echo esc_html( 1 < count( $bookings ) ? __( 'The calendar files (.ics) are attached, one per booking.', 'mhm-temzilo' ) : __( 'The calendar file (.ics) is attached.', 'mhm-temzilo' ) ) . "\n\n";
}
