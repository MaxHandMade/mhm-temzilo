<?php
/**
 * Randevu kartı (kare 4): teşekkür sayfası ve Hesabım → sipariş ayrıntısı.
 *
 * Bu şablon temada `yourtheme/woocommerce/front/appointment-card.php` olarak ezilebilir. Stil şablonda DEĞİL:
 * `mhmtemzilo-appointment` tutamacına `wp_add_inline_style` ile eklenir (Front\OrderDisplay::CARD_CSS). Renkler `--mhmtemzilo-*`
 * özel özelliklerinden okunur (tema `:root`'tan verir); bileşen bunları kendisi TANIMLAMAZ:
 * --mhmtemzilo-accent, --mhmtemzilo-on-accent, --mhmtemzilo-surface, --mhmtemzilo-border, --mhmtemzilo-muted, --mhmtemzilo-radius, --mhmtemzilo-gap
 *
 * @package MhmTemzilo
 *
 * @var list<array<string,mixed>> $bookings Önceden biçimlenmiş satırlar (Front\OrderDisplay::cardData).
 * @var list<string>              $policies Ürün politika metinleri (yinelenmeyen).
 * @var WC_Order                  $order    Sipariş.
 * @var bool                      $first    Bu istekteki ilk kart mı (eski tema kopyalarıyla uyumluluk için; stil artık burada basılmaz).
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="mhmtemzilo-appointment" aria-labelledby="mhmtemzilo-appointment-title-<?php echo esc_attr( (string) $order->get_id() ); ?>">
	<h2 class="mhmtemzilo-appointment__title" id="mhmtemzilo-appointment-title-<?php echo esc_attr( (string) $order->get_id() ); ?>">
		<?php echo esc_html( _n( 'Your appointment', 'Your appointments', count( $bookings ), 'mhm-temzilo' ) ); ?>
	</h2>
	<?php foreach ( $bookings as $mhmtemzilo_b ) : ?>
		<?php $mhmtemzilo_muted = in_array( $mhmtemzilo_b['status'], array( 'cancelled', 'expired', 'conflict' ), true ); ?>
		<div class="mhmtemzilo-appointment__card<?php echo $mhmtemzilo_muted ? ' mhmtemzilo-appointment__card--muted' : ''; ?>">
			<div class="mhmtemzilo-appointment__date" aria-hidden="true">
				<span class="mhmtemzilo-appointment__date-month"><?php echo esc_html( $mhmtemzilo_b['month'] ); ?></span>
				<span class="mhmtemzilo-appointment__date-day"><?php echo esc_html( $mhmtemzilo_b['day'] ); ?></span>
				<span class="mhmtemzilo-appointment__date-weekday"><?php echo esc_html( $mhmtemzilo_b['weekday'] ); ?></span>
			</div>
			<div class="mhmtemzilo-appointment__body">
				<p class="mhmtemzilo-appointment__when"><?php echo esc_html( $mhmtemzilo_b['date'] . ', ' . $mhmtemzilo_b['time'] ); ?></p>
				<p class="mhmtemzilo-appointment__meta"><?php echo esc_html( $mhmtemzilo_b['timezone'] . ' · ' . $mhmtemzilo_b['service'] ); ?></p>
				<?php if ( '' !== $mhmtemzilo_b['location'] ) : ?>
					<p class="mhmtemzilo-appointment__meta">
						<span class="screen-reader-text"><?php esc_html_e( 'Location', 'mhm-temzilo' ); ?>:</span>
						<?php echo esc_html( $mhmtemzilo_b['location'] ); ?>
					</p>
				<?php endif; ?>
				<?php if ( '' !== $mhmtemzilo_b['note'] ) : ?>
					<p class="<?php echo $mhmtemzilo_muted ? 'mhmtemzilo-appointment__status' : 'mhmtemzilo-appointment__note'; ?>"><?php echo esc_html( $mhmtemzilo_b['note'] ); ?></p>
				<?php endif; ?>
				<?php if ( '' !== $mhmtemzilo_b['held_until'] ) : ?>
					<p class="mhmtemzilo-appointment__meta">
						<?php
						/* translators: %s: date and time until which the slot is held. */
						echo esc_html( sprintf( __( 'Held until %s', 'mhm-temzilo' ), $mhmtemzilo_b['held_until'] ) );
						?>
					</p>
				<?php endif; ?>
				<?php if ( '' !== $mhmtemzilo_b['ics_url'] ) : ?>
					<p class="mhmtemzilo-appointment__note"><?php esc_html_e( 'Add it to your calendar:', 'mhm-temzilo' ); ?></p>
					<div class="mhmtemzilo-appointment__actions">
						<a class="mhmtemzilo-appointment__btn" href="<?php echo esc_url( $mhmtemzilo_b['ics_url'] ); ?>"><?php esc_html_e( 'Calendar file (.ics)', 'mhm-temzilo' ); ?></a>
						<a class="mhmtemzilo-appointment__btn" href="<?php echo esc_url( $mhmtemzilo_b['gcal_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Google Calendar', 'mhm-temzilo' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'mhm-temzilo' ); ?></span></a>
					</div>
				<?php endif; ?>
			</div>
		</div>
	<?php endforeach; ?>
	<?php foreach ( $policies as $mhmtemzilo_policy ) : ?>
		<p class="mhmtemzilo-appointment__policy"><?php echo wp_kses( nl2br( esc_html( $mhmtemzilo_policy ) ), array( 'br' => array() ) ); ?></p>
	<?php endforeach; ?>
</section>
