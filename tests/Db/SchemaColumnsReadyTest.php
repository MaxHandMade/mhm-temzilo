<?php
/**
 * `Schema::columnsReady()`: v5 sütunları yokken yazma yolları 1.2.1 kümesiyle çalışır (spec §3.0.1).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Db;

use MhmTemzilo\Db\PendingUpgradeNotice;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.DB -- test DDL; tablo adı Schema::table() beyaz listesinden.

class SchemaColumnsReadyTest extends TemziloTestCase {

	use CheckoutFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		Schema::flushColumnsReady();
	}

	public function tear_down(): void {
		try {
			$this->tear_down_checkout();
			Schema::install();
			Schema::flushColumnsReady();
		} finally {
			parent::tear_down();
		}
	}

	public function test_v4_option_reports_not_ready(): void {
		update_option( 'mhmappt_db_version', '4' );
		Schema::flushColumnsReady();
		$this->assertFalse( Schema::columnsReady() );
	}

	public function test_v6_option_reports_ready(): void {
		update_option( 'mhmappt_db_version', '6' );
		Schema::flushColumnsReady();
		$this->assertTrue( Schema::columnsReady() );
	}

	public function test_claim_without_answers_column_succeeds(): void {
		global $wpdb;
		$res = Schema::table( 'reservations' );
		$wpdb->query( "ALTER TABLE {$res} DROP COLUMN answers" );
		update_option( 'mhmappt_db_version', '4' );
		Schema::flushColumnsReady();

		$pid = $this->bookable();
		$this->assertIsString( WC()->cart->add_to_cart( $pid, 1 ) );
		$r = $this->checkout( array( '2026-11-17T07:00:00Z' ) );
		$this->assertSame( 200, $r->get_status(), (string) wp_json_encode( $r->get_data() ) );
		$this->assertSame( 1, self::rows( 'reservations' ) );
	}

	public function test_pending_notice_renders_only_when_not_ready(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		update_option( 'mhmappt_db_version', '5' );
		Schema::flushColumnsReady();
		ob_start();
		PendingUpgradeNotice::render();
		$this->assertSame( '', (string) ob_get_clean(), 'hazırken uyarı yok' );

		update_option( 'mhmappt_db_version', '4' );
		Schema::flushColumnsReady();
		ob_start();
		PendingUpgradeNotice::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Database update pending', $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		ob_start();
		PendingUpgradeNotice::render();
		$this->assertSame( '', (string) ob_get_clean(), 'yönetici olmayana gösterilmez' );
		$this->assertSame( 10, has_action( 'admin_notices', array( PendingUpgradeNotice::class, 'render' ) ) );
	}
}
