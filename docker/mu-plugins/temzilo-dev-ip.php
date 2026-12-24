<?php
/**
 * Plugin Name: Temzilo dev — yaris testleri icin istemci IP'si
 *
 * Yalniz yerel yigin; docker/ ZIP'e girmez. Yaris betiklerinin (tests/e2e) butun alicilari ayni makineden gelir;
 * X-Temzilo-Test-IP basligindaki gecerli IP, REMOTE_ADDR'in yerine gecer. Ortam local/development degilse ya da
 * baslik gecerli bir IP degilse hicbir sey yapmaz.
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
