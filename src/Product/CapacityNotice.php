<?php
/**
 * Kapasite düşürme uyarısı: ürün kaydında yeni kapasite, gelecekteki bir saatin dolu koltuğundan küçükse (mevcut
 * rezervasyonlar aynen kalır) yöneticiye ürün düzenleme ekranında bir kez gösterilir.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Product;

defined( 'ABSPATH' ) || exit;

/**
 * Kayıt isteği ile ardından gelen yönlendirmeli sayfa yüklemesi ayrı isteklerdir; sayı kullanıcı başına kısa ömürlü bir
 * transient'te taşınır ve ilk gösterimde silinir.
 */
final class CapacityNotice {

	/** Transient anahtar öneki (arkasına kullanıcı kimliği gelir). */
	public const KEY_PREFIX = 'mhmappt_cap_warn_';

	/** Ömür (sn): kayıttan sonraki yönlendirmeyi karşılar. */
	private const TTL = 300;

	/**
	 * Kancayı bağlar.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
	}

	/**
	 * Geçerli kullanıcı için uyarıyı işaretler.
	 *
	 * @param int $slots Yeni kapasiteyi aşan gelecek saat sayısı.
	 */
	public static function flag( int $slots ): void {
		$user = get_current_user_id();
		if ( $user > 0 && $slots > 0 ) {
			set_transient( self::KEY_PREFIX . $user, $slots, self::TTL );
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
		$slots = (int) get_transient( self::KEY_PREFIX . $user );
		if ( $slots < 1 ) {
			return;
		}
		delete_transient( self::KEY_PREFIX . $user );
		printf(
			'<div class="notice notice-warning is-dismissible"><p><strong>MHM Temzilo:</strong> %s</p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of upcoming times. */
					_n(
						'The new capacity is lower than the bookings already made for %d upcoming time. Existing bookings are kept, and that time takes no new bookings until seats free up.',
						'The new capacity is lower than the bookings already made for %d upcoming times. Existing bookings are kept, and those times take no new bookings until seats free up.',
						$slots,
						'mhm-temzilo'
					),
					$slots
				)
			)
		);
	}
}
