<?php
/**
 * Çalışma saati uyarısı: hizmetin saatleri ürün ekranında değişince yeni saatlerin dışında kalan gelecek randevular
 * (iptal edilmez, aynen kalır) yöneticiye ürün düzenleme ekranında bir kez gösterilir.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Product;

use MhmTemzilo\Admin\Menu;

defined( 'ABSPATH' ) || exit;

/**
 * `CapacityNotice` ile aynı yol: kayıt isteğinden yönlendirilen sayfaya kullanıcı başına kısa ömürlü transient. Kişisel veri
 * taşımaz: yalnız ürün, hizmet adı, sayı ve saatler.
 */
final class HoursNotice {

	/** Transient anahtar öneki (arkasına kullanıcı kimliği gelir). */
	public const KEY_PREFIX = 'mhmappt_hours_warn_';

	/** Gösterilen en çok saat. */
	public const MAX_TIMES = 3;

	/** Ömür (sn): kayıttan sonraki yönlendirmeyi karşılar. */
	private const TTL = 300;

	/**
	 * Kancayı bağlar.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
	}

	/**
	 * Geçerli kullanıcı için uyarıyı işaretler; dışarıda kalan yoksa AYNI ürünün henüz gösterilmemiş eski uyarısını siler.
	 *
	 * @param int      $product_id Ürün.
	 * @param string   $service    Hizmet adı.
	 * @param int|null $count      Yeni saatlerin dışında kalan randevu sayısı (null = karşılaştırılamadı).
	 * @param string[] $times      İlk saatler, okunur biçimde.
	 */
	public static function flag( int $product_id, string $service, ?int $count, array $times ): void {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return;
		}
		if ( null !== $count && $count < 1 ) {
			$pending = get_transient( self::KEY_PREFIX . $user );
			if ( is_array( $pending ) && ( $pending['product'] ?? 0 ) === $product_id ) {
				delete_transient( self::KEY_PREFIX . $user );
			}
		} else {
			set_transient(
				self::KEY_PREFIX . $user,
				array(
					'product' => $product_id,
					'service' => $service,
					'count'   => $count,
					'times'   => array_slice( $times, 0, self::MAX_TIMES ),
				),
				self::TTL
			);
		}
	}

	/**
	 * Bekleyen uyarıyı (varsa) ürün düzenleme ekranında basar ve tüketir.
	 */
	public static function render(): void {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && 'product' !== $screen->post_type ) {
			return;
		}
		$notice = get_transient( self::KEY_PREFIX . $user );
		if ( ! is_array( $notice ) || ! isset( $notice['service'], $notice['times'] ) || ! array_key_exists( 'count', $notice ) ) {
			return;
		}
		delete_transient( self::KEY_PREFIX . $user );
		if ( null === $notice['count'] ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p><strong>MHM Temzilo:</strong> %1$s <a href="%2$s">%3$s</a></p></div>',
				/* translators: %s: name of the service. */
				esc_html( sprintf( __( 'The bookings of %s could not be compared with the new hours. Please check them yourself.', 'mhm-temzilo' ), (string) $notice['service'] ) ),
				esc_url( Menu::listUrl() ),
				esc_html__( 'Open appointments', 'mhm-temzilo' )
			);
			return;
		}
		$count = (int) $notice['count'];
		$times = array_map( 'strval', (array) $notice['times'] );
		printf(
			'<div class="notice notice-warning is-dismissible"><p><strong>MHM Temzilo:</strong> %1$s %2$s</p><p>%3$s — <a href="%4$s">%5$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: 1: number of bookings; 2: name of the service. */
					_n( '%1$d booking for %2$s is outside the new hours.', '%1$d bookings for %2$s are outside the new hours.', $count, 'mhm-temzilo' ),
					$count,
					(string) $notice['service']
				)
			),
			esc_html__( 'Bookings were not cancelled.', 'mhm-temzilo' ),
			esc_html( implode( ' · ', $times ) . ( $count > count( $times ) ? ' …' : '' ) ),
			esc_url( Menu::listUrl() ),
			esc_html__( 'Open appointments', 'mhm-temzilo' )
		);
	}
}
