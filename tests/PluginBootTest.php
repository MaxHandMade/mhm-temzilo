<?php
/**
 * Eklenti açılış testi.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests;

use WP_UnitTestCase;

class PluginBootTest extends WP_UnitTestCase {

	public function test_plugin_boots_and_defines_version(): void {
		$this->assertTrue( did_action( 'plugins_loaded' ) > 0 );
		$this->assertSame( '1.2.0', MHMTEMZILO_VERSION );
		$this->assertTrue( class_exists( \MhmTemzilo\Plugin::class ) );
	}

	public function test_boots_with_new_identifiers(): void {
		$this->assertTrue( defined( 'MHMTEMZILO_VERSION' ) );
		$this->assertTrue( defined( 'MHMTEMZILO_FILE' ) );
		$this->assertTrue( defined( 'MHMTEMZILO_DIR' ) );
		$this->assertTrue( defined( 'MHMTEMZILO_URL' ) );
		$this->assertTrue( class_exists( \MhmTemzilo\Plugin::class ) );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$header = get_plugin_data( MHMTEMZILO_FILE, false, false );
		$this->assertSame( 'mhm-temzilo', $header['TextDomain'] );
		// Plugin Check mismatched_plugin_name: the header name and the readme.txt title must be the same text.
		$readme = (string) file_get_contents( dirname( MHMTEMZILO_FILE ) . '/readme.txt' );
		$this->assertSame( 1, preg_match( '/^=== (.+) ===\s*$/m', $readme, $m ) );
		$this->assertSame( $m[1], $header['Name'] );
		$this->assertSame( 'mhm-temzilo.php', basename( MHMTEMZILO_FILE ) );
	}

	public function test_woocommerce_loaded_in_tests(): void {
		$this->assertTrue( function_exists( 'WC' ) );
	}
}
