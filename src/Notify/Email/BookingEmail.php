<?php
/**
 * Temzilo e-postalarının ortak tabanı (spec §7).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Notify\Email;

use MhmTemzilo\Notify\Contact;
use MhmTemzilo\Notify\Format;
use MhmTemzilo\Notify\Ics;
use MhmTemzilo\Reservation\RefundHint;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\SelfService\Policy as SelfServicePolicy;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

/**
 * WC e-posta ayarlarından açılır/kapanır; şablonlar WC şablon yükleyicisiyle ezilir:
 * `{tema}/woocommerce/emails/mhmtemzilo-*.php` (ve `emails/plain/…`), varsayılan `{eklenti}/templates/`.
 * Takvim dosyaları geçici dosya olarak eklenir (`woocommerce_email_attachments` süzgeci korunur) ve gönderimden sonra silinir.
 */
abstract class BookingEmail extends \WC_Email {

	/**
	 * Bu gönderimin rezervasyonları (başlangıca göre artan).
	 *
	 * @var list<Reservation>
	 */
	public array $reservations = array();

	/**
	 * Sipariş (elle eklenende null).
	 *
	 * @var \WC_Order|null
	 */
	public ?\WC_Order $order = null;

	/**
	 * Bağlam (ör. çakışma nedeni).
	 *
	 * @var string
	 */
	public string $reason = '';

	/**
	 * Eklenecek takvim yöntemi; '' = ek yok.
	 *
	 * @var string
	 */
	protected string $ics_method = '';

	/**
	 * Bu gönderimde yazılan geçici dosyalar.
	 *
	 * @var list<string>
	 */
	private array $tmp_files = array();

	/**
	 * Alt sınıf kimliği, başlığı ve şablon adını verir.
	 *
	 * @param string $id       E-posta kimliği (`mhmtemzilo_…`).
	 * @param string $slug     Şablon adı (`mhmtemzilo-customer-confirmed`).
	 * @param bool   $customer Müşteriye mi.
	 */
	protected function setup( string $id, string $slug, bool $customer ): void {
		$this->id             = $id;
		$this->customer_email = $customer;
		$this->template_base  = trailingslashit( MHMTEMZILO_DIR ) . 'templates/';
		$this->template_html  = 'emails/' . $slug . '.php';
		$this->template_plain = 'emails/plain/' . $slug . '.php';
		$this->placeholders   = array(
			'{booking_date}' => '',
			'{order_number}' => '',
		);
		parent::__construct();
		if ( ! $customer ) {
			$this->recipient = (string) $this->get_option( 'recipient', (string) get_option( 'admin_email' ) );
		}
	}

	/**
	 * Gönderir.
	 *
	 * @param list<Reservation> $reservations Rezervasyonlar.
	 * @param \WC_Order|null    $order        Sipariş.
	 * @param string            $reason       Bağlam.
	 * @return bool Gönderildi mi.
	 */
	public function trigger( array $reservations, ?\WC_Order $order = null, string $reason = '' ): bool { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		if ( ! $reservations ) {
			return false;
		}
		usort( $reservations, static fn( Reservation $a, Reservation $b ): int => array( $a->startsAt, $a->id ) <=> array( $b->startsAt, $b->id ) );
		$this->setup_locale();
		try {
			$this->reservations = $reservations;
			$this->order        = $order;
			$this->object       = $order;
			$this->reason       = $reason;
			if ( $this->customer_email ) {
				$this->recipient = $this->customerAddress();
			}
			$this->placeholders['{booking_date}'] = Format::when( $this->reservations[0] );
			$this->placeholders['{order_number}'] = $order ? (string) $order->get_order_number() : '';
			return $this->send_notification();
		} finally {
			$this->restore_locale();
		}
	}

	/**
	 * Müşteri adresi: siparişte düzeltilmiş adres dahil güncel adres (`Contact`), yoksa siparişin fatura e-postası.
	 */
	protected function customerAddress(): string {
		foreach ( $this->reservations as $r ) {
			if ( ReservationRepository::isAnonymised( $r->id ) ) {
				return ''; // Silinmiş kişi: fatura e-postasına düşülmez.
			}
		}
		foreach ( $this->reservations as $r ) {
			$email = Contact::of( $r, $this->order )['email'];
			if ( is_email( $email ) ) {
				return $email;
			}
		}
		return $this->order ? (string) $this->order->get_billing_email() : '';
	}

	/**
	 * Yönetici e-postalarına "alıcı" alanı.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		parent::init_form_fields();
		if ( $this->customer_email ) {
			return;
		}
		$recipient         = array(
			'recipient' => array(
				'title'       => __( 'Recipient(s)', 'mhm-temzilo' ),
				'type'        => 'text',
				/* translators: %s: default recipient address. */
				'description' => sprintf( __( 'Enter recipients (comma separated) for this email. Defaults to %s.', 'mhm-temzilo' ), '<code>' . esc_attr( (string) get_option( 'admin_email' ) ) . '</code>' ),
				'placeholder' => '',
				'default'     => '',
				'desc_tip'    => true,
			),
		);
		$this->form_fields = array_slice( $this->form_fields, 0, 1, true ) + $recipient + array_slice( $this->form_fields, 1, null, true );
	}

	/**
	 * Şablona giden değişkenler.
	 *
	 * @param bool $plain Düz metin mi.
	 * @return array<string,mixed>
	 */
	protected function template_args( bool $plain ): array {
		$order = $this->order;
		$url   = '';
		if ( $order ) {
			if ( $this->customer_email ) {
				$url = $order->get_customer_id() ? $order->get_view_order_url() : $order->get_checkout_order_received_url();
			} else {
				$url = $order->get_edit_order_url();
			}
		}
		return array(
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'bookings'           => $this->bookingRows( $order ),
			'order'              => $order,
			'order_number'       => $order ? (string) $order->get_order_number() : '',
			'order_url'          => $url,
			'reason'             => $this->reason,
			'refund_note'        => $this->refundNote( $order ),
			'has_ics'            => '' !== $this->ics_method,
			'sent_to_admin'      => ! $this->customer_email,
			'plain_text'         => $plain,
			'email'              => $this,
		);
	}

	/**
	 * Müşteriye "ödemen otomatik iade edilmez" denecek mi: bu e-postadaki randevulardan biri için bile ödeme söz konusuysa evet.
	 *
	 * @param \WC_Order|null $order Sipariş.
	 */
	private function refundNote( ?\WC_Order $order ): bool {
		foreach ( $this->reservations as $r ) {
			if ( RefundHint::customerNote( $r, $order ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Şablon satırları. `can_manage` yalnız müşteri e-postasında ve burada hesaplanır: `Format::row()` saf kalır (spec §3.2.9).
	 *
	 * @param \WC_Order|null $order Sipariş.
	 * @return list<array<string,mixed>>
	 */
	private function bookingRows( ?\WC_Order $order ): array {
		$rows = array();
		foreach ( $this->reservations as $r ) {
			$row = Format::row( $r, $order );
			if ( $this->customer_email ) {
				$row['can_manage'] = SelfServicePolicy::canManage( $r, $order );
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * HTML gövde.
	 */
	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), '', $this->template_base );
	}

	/**
	 * Düz metin gövde.
	 */
	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), '', $this->template_base );
	}

	/**
	 * Ekler: süzgeçten gelenler + her rezervasyona ayrı `.ics` (§15.11). Geçici dosya `get_temp_dir()` altında yerel bir
	 * `WP_Filesystem_Direct` ile yazılır (genel `$wp_filesystem`'e dokunulmaz; geçici dizin PHP'nin kendi yazdığı yerdir,
	 * sitenin eklenti/çekirdek dosyaları için seçtiği FTP/SSH yöntemi burada anlamsızdır). Dosya kısa süre müşteri
	 * bilgisi taşır: kip 0600. Ekin adı dizi anahtarıdır (`wp_mail` dizgi anahtarını ek adı yapar). Yazılamazsa
	 * WooCommerce günlüğüne yazılır ve e-posta eksiz gider. Dosyalar `send()` sonunda `wp_delete_file()` ile silinir.
	 *
	 * @return array<int|string,string>
	 */
	public function get_attachments() {
		$files = (array) parent::get_attachments();
		if ( '' === $this->ics_method || ! $this->reservations ) {
			return $files;
		}
		$fs  = self::filesystem();
		$dir = trailingslashit( self::tempDir() );
		foreach ( $this->reservations as $r ) {
			$name = Ics::filename( $r );
			$path = $dir . 'mhmtemzilo-' . wp_generate_password( 20, false, false ) . '-' . $name;
			if ( $fs->put_contents( $path, Ics::build( $r, $this->ics_method ), 0600 ) ) {
				$files[ $name ]    = $path;
				$this->tmp_files[] = $path;
			} else {
				// put_contents() kısa yazımda dosyayı oluşturup false dönebilir; müşteri bilgisi taşıyan yarım dosya kalmasın.
				if ( file_exists( $path ) ) {
					wp_delete_file( $path );
				}
				if ( function_exists( 'wc_get_logger' ) ) {
					wc_get_logger()->error(
						sprintf( 'calendar attachment %s could not be written to the temp directory; email %s sent without it', $name, (string) $this->id ),
						array( 'source' => 'mhm-temzilo' )
					);
				}
			}
		}
		return $files;
	}

	/**
	 * Yalnız test: geçici dizin ezmesi (`MHMTEMZILO_TESTING` iken etkili; yazılamayan yol hatası sınamak için).
	 *
	 * @var string|null
	 */
	private static ?string $test_temp_dir = null;

	/**
	 * Yalnız test: geçici dizini ezer (null = `get_temp_dir()`).
	 *
	 * @param string|null $dir Dizin.
	 */
	public static function overrideTempDirForTesting( ?string $dir ): void {
		if ( defined( 'MHMTEMZILO_TESTING' ) && true === constant( 'MHMTEMZILO_TESTING' ) ) {
			self::$test_temp_dir = $dir;
		}
	}

	/** Geçici dizin. */
	private static function tempDir(): string {
		return null !== self::$test_temp_dir ? self::$test_temp_dir : get_temp_dir();
	}

	/**
	 * Geçici dosya için yerel doğrudan dosya sistemi nesnesi (genel `$wp_filesystem` ve `get_filesystem_method()`
	 * kullanılmaz).
	 */
	private static function filesystem(): \WP_Filesystem_Direct {
		if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		}
		return new \WP_Filesystem_Direct( null );
	}

	/**
	 * Gönderir, sonra geçici `.ics` dosyalarını siler.
	 *
	 * @param string       $to          Alıcı.
	 * @param string       $subject     Konu.
	 * @param string       $message     Gövde.
	 * @param string       $headers     Başlıklar.
	 * @param array<mixed> $attachments Ekler.
	 * @return bool
	 */
	public function send( $to, $subject, $message, $headers, $attachments ) {
		try {
			return (bool) parent::send( $to, $subject, $message, $headers, $attachments );
		} finally {
			foreach ( $this->tmp_files as $path ) {
				wp_delete_file( $path );
			}
			$this->tmp_files = array();
		}
	}
}
