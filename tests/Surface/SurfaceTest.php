<?php
/**
 * Sevk edilen yüzey: lisans istemcisi ağaçta yok (sınıf, rota, menü, kurulum maddesi, başlık, zamanlanmış iş).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Surface;

use MhmTemzilo\Admin\Menu;
use MhmTemzilo\Lifecycle\HoldScheduler;
use MhmTemzilo\Setup\SetupStatus;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class SurfaceTest extends TemziloTestCase {

	public function test_no_license_classes_or_routes(): void {
		$this->assertFalse( class_exists( 'MhmTemzilo\License\LicenseManager' ) );
		foreach ( array_keys( rest_get_server()->get_routes() ) as $route ) {
			if ( false === strpos( $route, 'mhm-temzilo' ) ) {
				continue;
			}
			$this->assertStringNotContainsString( 'license', $route );
			$this->assertStringNotContainsString( 'verify', $route );
		}
	}

	public function test_no_license_admin_page_or_setup_item(): void {
		$this->assertSame( array( 'hours', 'checkout', 'product', 'timezone', 'payment' ), array_keys( SetupStatus::checks() ) );
		foreach ( array_keys( Menu::pages() ) as $slug ) {
			$this->assertStringNotContainsString( 'license', $slug );
		}
	}

	public function test_header_has_no_update_uri(): void {
		$this->assertSame( '', get_file_data( MHMTEMZILO_FILE, array( 'u' => 'Update URI' ) )['u'] );
	}

	public function test_no_license_crons(): void {
		as_schedule_recurring_action( time() + 3600, 3600, HoldScheduler::SWEEP_HOOK, array(), 'mhmappt' );
		$actions = as_get_scheduled_actions(
			array(
				'group'    => 'mhmappt',
				'per_page' => -1,
			)
		);
		$this->assertNotEmpty( $actions );
		foreach ( $actions as $action ) {
			$this->assertStringNotContainsString( 'license', $action->get_hook() );
			$this->assertStringNotContainsString( 'checkin', $action->get_hook() );
		}
	}
}
