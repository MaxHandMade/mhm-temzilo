<?php
/**
 * Randevu kartının "yönet" parçası (1.3.0): düğmeler / bağlantı isteği (JS, `build/front/manage.js`) ya da mağazayla iletişim.
 *
 * Temada `yourtheme/woocommerce/front/appointment-manage.php` olarak ezilebilir. Satır içi betik/stil yok: veri `data-`
 * özniteliklerinde; stil `mhmtemzilo-appointment` tutamacında.
 *
 * @package MhmTemzilo
 *
 * @var list<array<string,mixed>> $items       Her randevunun yönet durumu (Front\OrderDisplay::manageItems).
 * @var list<list<array<string,string>>> $answers  Müşterinin cevap kümeleri (etiket + değer); boş olabilir. Öz hizmetten bağımsız.
 * @var WC_Order                  $order       Sipariş.
 * @var string                    $contact_url Mağaza iletişim bağlantısı ('' olabilir).
 */

defined( 'ABSPATH' ) || exit;

$mhmtemzilo_contact_text = __( 'Changes are no longer possible online. Please contact the shop.', 'mhm-temzilo' );
?>
<?php foreach ( $items as $mhmtemzilo_i ) : ?>
	<?php if ( 'contact' === $mhmtemzilo_i['state'] ) : ?>
		<div class="mhmtemzilo-manage mhmtemzilo-manage--contact" role="group" aria-label="<?php echo esc_attr( $mhmtemzilo_i['when'] ); ?>">
			<?php if ( $mhmtemzilo_i['multi'] ) : ?>
				<p class="mhmtemzilo-manage__for"><?php echo esc_html( $mhmtemzilo_i['when'] ); ?></p>
			<?php endif; ?>
			<p><?php echo esc_html( $mhmtemzilo_contact_text ); ?></p>
			<?php if ( '' !== $contact_url ) : ?>
				<p><a class="mhmtemzilo-appointment__btn" href="<?php echo esc_url( $contact_url, array( 'http', 'https', 'mailto', 'tel' ) ); ?>"><?php esc_html_e( 'Contact the shop', 'mhm-temzilo' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php continue; ?>
	<?php endif; ?>
	<?php
	$mhmtemzilo_data = array(
		'id'             => $mhmtemzilo_i['id'],
		'index'          => $mhmtemzilo_i['index'],
		'multi'          => $mhmtemzilo_i['multi'],
		'when'           => $mhmtemzilo_i['when'],
		'service'        => $mhmtemzilo_i['service'],
		'timezone'       => $mhmtemzilo_i['timezone'],
		'policy'         => $mhmtemzilo_i['policy'],
		'days'           => $mhmtemzilo_i['days'],
		'firstDay'       => $mhmtemzilo_i['firstDay'] ?? '',
		'closed'         => $mhmtemzilo_i['closed'] ?? array(),
		'current'        => $mhmtemzilo_i['current'],
		'deadline'       => $mhmtemzilo_i['deadline'],
		'cancelDeadline' => $mhmtemzilo_i['cancelDeadline'] ?? '',
		'refundNote'     => $mhmtemzilo_i['refundNote'] ?? true,
		'contactUrl'     => $contact_url,
	);
	// The script prints these as plain text, so entities ("A &amp; B") become characters first. JSON_HEX_AMP keeps any "&" out
	// of the attribute: the browser would turn "&quot;" into a bare quote and the JSON would no longer parse.
	$mhmtemzilo_data = array_map(
		static fn( $mhmtemzilo_v ) => is_string( $mhmtemzilo_v ) ? html_entity_decode( $mhmtemzilo_v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $mhmtemzilo_v,
		$mhmtemzilo_data
	);
	?>
	<div class="mhmtemzilo-manage" role="group" aria-label="<?php echo esc_attr( $mhmtemzilo_i['when'] ); ?>"
		data-mode="<?php echo esc_attr( 'link' === $mhmtemzilo_i['state'] ? 'link' : 'manage' ); ?>"
		data-booking="<?php echo esc_attr( (string) wp_json_encode( $mhmtemzilo_data, JSON_HEX_AMP ) ); ?>"
		data-sequence="<?php echo esc_attr( (string) $mhmtemzilo_i['sequence'] ); ?>"
		data-actions="<?php echo esc_attr( (string) wp_json_encode( $mhmtemzilo_i['actions'] ) ); ?>"
		data-root="<?php echo esc_url( rest_url() ); ?>"
		<?php if ( is_user_logged_in() && 'link' !== $mhmtemzilo_i['state'] ) : ?>
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
		<?php endif; ?>
		<?php if ( ! empty( $mhmtemzilo_i['auth'] ) ) : ?>
			data-auth="<?php echo esc_attr( $mhmtemzilo_i['auth'] ); ?>"
		<?php endif; ?>
		<?php if ( ! empty( $mhmtemzilo_i['key'] ) ) : ?>
			data-key="<?php echo esc_attr( $mhmtemzilo_i['key'] ); ?>"
		<?php endif; ?>
		<?php if ( $mhmtemzilo_i['expired'] ) : ?>
			data-expired="1"
		<?php endif; ?>>
		<?php if ( $mhmtemzilo_i['multi'] ) : ?>
			<p class="mhmtemzilo-manage__for"><?php echo esc_html( $mhmtemzilo_i['when'] ); ?></p>
		<?php endif; ?>
		<?php if ( $mhmtemzilo_i['expired'] ) : ?>
			<p class="mhmtemzilo-manage__notice" role="status"><?php esc_html_e( 'This link has expired or is not valid. Request a new one.', 'mhm-temzilo' ); ?></p>
		<?php endif; ?>
		<p>
			<?php
			$mhmtemzilo_can_cancel = in_array( 'cancel', (array) $mhmtemzilo_i['actions'], true );
			$mhmtemzilo_can_move   = in_array( 'reschedule', (array) $mhmtemzilo_i['actions'], true );
			if ( $mhmtemzilo_can_cancel && ! $mhmtemzilo_can_move ) {
				/* translators: %s: date and time, e.g. "December 14, 2026, 10:00". */
				echo esc_html( sprintf( __( 'You can cancel this appointment until %s.', 'mhm-temzilo' ), $mhmtemzilo_i['deadline'] ) );
			} elseif ( $mhmtemzilo_can_move && ! $mhmtemzilo_can_cancel ) {
				/* translators: %s: date and time, e.g. "December 14, 2026, 10:00". */
				echo esc_html( sprintf( __( 'You can change the time of this appointment until %s.', 'mhm-temzilo' ), $mhmtemzilo_i['deadline'] ) );
			} else {
				/* translators: %s: date and time, e.g. "December 14, 2026, 10:00". */
				echo esc_html( sprintf( __( 'You can change or cancel this appointment until %s.', 'mhm-temzilo' ), $mhmtemzilo_i['deadline'] ) );
			}
			?>
		</p>
	</div>
	<noscript>
		<div class="mhmtemzilo-manage mhmtemzilo-manage--contact">
			<p><?php echo esc_html( $mhmtemzilo_contact_text ); ?></p>
			<?php if ( '' !== $contact_url ) : ?>
				<p><a class="mhmtemzilo-appointment__btn" href="<?php echo esc_url( $contact_url, array( 'http', 'https', 'mailto', 'tel' ) ); ?>"><?php esc_html_e( 'Contact the shop', 'mhm-temzilo' ); ?></a></p>
			<?php endif; ?>
		</div>
	</noscript>
<?php endforeach; ?>
<?php foreach ( $answers ?? array() as $mhmtemzilo_set ) : ?>
	<details class="mhmtemzilo-appointment__answers" open>
		<summary><?php esc_html_e( 'Your answers', 'mhm-temzilo' ); ?></summary>
		<dl>
			<?php foreach ( $mhmtemzilo_set as $mhmtemzilo_a ) : ?>
				<dt><?php echo esc_html( $mhmtemzilo_a['label'] ); ?></dt><dd><?php echo wp_kses( nl2br( esc_html( $mhmtemzilo_a['value'] ) ), array( 'br' => array() ) ); ?></dd>
			<?php endforeach; ?>
		</dl>
	</details>
<?php endforeach; ?>
