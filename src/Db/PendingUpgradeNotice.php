<?php
/**
 * Yönetici uyarısı: şema v5 göçü bitmediyse (`answers` sütunu yok) soru özelliği kapalıdır (spec §3.0.1).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Db;

defined( 'ABSPATH' ) || exit;

/**
 * `GatewayNotice` deseni: yalnız mağaza yöneticisine, yalnız `Schema::columnsReady()` false iken.
 */
final class PendingUpgradeNotice {

	/**
	 * Kancalar.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
	}

	/**
	 * Uyarıyı yalnız mağaza yöneticisine ve göç bitmediyse gösterir.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || Schema::columnsReady() ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p><strong>MHM Temzilo:</strong> %s</p></div>',
			esc_html__( 'Database update pending. Booking questions are switched off until the update finishes; bookings keep working.', 'mhm-temzilo' )
		);
	}
}
