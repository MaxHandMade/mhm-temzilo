<?php
/**
 * Müşteri: randevuyu değiştirme/iptal bağlantısı (1.3.0, spec §3.2.6 / §3.2.9).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Notify\Email;

use MhmTemzilo\Reservation\ReservationRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `manageUrl` sözleşmeyle camelCase (spec §3.2.6).

/**
 * Şablon: `templates/emails/mhmtemzilo-customer-manage-link.php` (+ `plain/`). Takvim eki yoktur.
 */
final class CustomerManageLink extends BookingEmail {

	/**
	 * Gönderimden önce `Emails::manageLink()` kurar.
	 *
	 * @var string
	 */
	public string $manageUrl = '';

	/**
	 * Kimlik, başlık ve şablonlar.
	 */
	public function __construct() {
		$this->title       = __( 'Booking manage link', 'mhm-temzilo' );
		$this->description = __( 'Sent to the customer on request: a one-time link to change or cancel their booking.', 'mhm-temzilo' );
		$this->ics_method  = '';
		$this->setup( 'mhmappt_customer_manage_link', 'mhmtemzilo-customer-manage-link', true );
	}

	/**
	 * Alıcı her zaman siparişin fatura e-postasıdır (rezervasyon kopyası değil); silinmiş kişide boş.
	 */
	protected function customerAddress(): string {
		foreach ( $this->reservations as $r ) {
			if ( ReservationRepository::isAnonymised( $r->id ) ) {
				return '';
			}
		}
		return $this->order ? (string) $this->order->get_billing_email() : '';
	}

	/**
	 * Şablon değişkenleri (+ bağlantı).
	 *
	 * @param bool $plain Düz metin mi.
	 * @return array<string,mixed>
	 */
	protected function template_args( bool $plain ): array {
		return parent::template_args( $plain ) + array( 'manage_url' => $this->manageUrl );
	}

	/**
	 * Varsayılan konu.
	 */
	public function get_default_subject() {
		return __( 'Your link to change or cancel your booking', 'mhm-temzilo' );
	}

	/**
	 * Varsayılan başlık.
	 */
	public function get_default_heading() {
		return __( 'Change or cancel your booking', 'mhm-temzilo' );
	}
}
