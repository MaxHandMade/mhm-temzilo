<?php
/**
 * Plugin Name:          MHM Temzilo – Service Appointments for WooCommerce
 * Description:          WooCommerce service appointment booking: time slots chosen at checkout, payment-aware holds, an admin calendar and reminders.
 * Version:              1.5.2
 * Requires at least:    7.0
 * Requires PHP:         8.2
 * Requires Plugins:     woocommerce
 * WC requires at least: 11.2
 * WC tested up to:      11.4
 * Author:               MaxHandMade
 * Author URI:           https://wpalemi.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          mhm-temzilo
 * Domain Path:          /languages
 *
 * @package MhmTemzilo
 */

defined( 'ABSPATH' ) || exit;

define( 'MHMTEMZILO_VERSION', '1.5.2' );
define( 'MHMTEMZILO_FILE', __FILE__ );
define( 'MHMTEMZILO_DIR', __DIR__ );
define( 'MHMTEMZILO_URL', plugin_dir_url( __FILE__ ) );

if ( ! is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	// composer install yapılmadan yüklenmiş paket: ölümcül hata yerine yöneticiye uyarı.
	add_action(
		'admin_notices',
		static function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'MHM Temzilo is missing its dependencies (vendor/). Run composer install.', 'mhm-temzilo' ) . '</p></div>';
			}
		}
	);
	return;
}

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/includes/functions.php';

// ui-core (yönetim kiti + React sayfa yükleyicisi): sürüm farkındalıklı kayıt; plugins_loaded/0'da en yüksek kopya açılır.
// Sayı vendor/mhm/ui-core/bootstrap.php MHMUICORE_VERSION ile aynı olmalı (eksik bildirmek eski kopyayı kazandırır).
if ( is_readable( __DIR__ . '/vendor/mhm/ui-core/register.php' ) ) {
	require_once __DIR__ . '/vendor/mhm/ui-core/register.php';
	mhmuicore_register( '0.29.4', __DIR__ . '/vendor/mhm/ui-core/bootstrap.php' );
}

register_activation_hook(
	MHMTEMZILO_FILE,
	static function ( $network_wide = false ): void {
		MhmTemzilo\Db\Schema::install();
		MhmTemzilo\Setup\ActivationRedirect::arm( (bool) $network_wide );
	}
);

// WooCommerce uyumluluk bildirimi: HPOS + blok tabanlı sepet/ödeme.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MHMTEMZILO_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MHMTEMZILO_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		MhmTemzilo\Plugin::boot();
	}
);
