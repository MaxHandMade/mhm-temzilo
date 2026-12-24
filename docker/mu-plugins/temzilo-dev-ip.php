<?php
/**
 * Plugin Name: Temzilo dev — yarış testleri için istemci IP'si
 *
 * Yalnız yerel yığın; docker/ ZIP'e girmez. Yarış betiklerinin (tests/e2e) bütün alıcıları aynı makineden gelir;
 * X-Temzilo-Test-IP başlığındaki geçerli IP, REMOTE_ADDR'ın yerine geçer. Ortam local/development değilse ya da
 * başlık geçerli bir IP değilse hiçbir şey yapmaz.
 */

defined( 'ABSPATH' ) || exit;

( static function (): void {
	if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! isset( $_SERVER['HTTP_X_TEMZILO_TEST_IP'] ) ) {
		return;
	}
	$ip = filter_var( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_TEMZILO_TEST_IP'] ) ), FILTER_VALIDATE_IP );
	if ( false !== $ip ) {
		$_SERVER['REMOTE_ADDR'] = $ip;
	}
} )();
