<?php
/**
 * `Schema::columnsReady()`: v5 sütunları yokken yazma yolları 1.2.1 kümesiyle çalışır (spec §3.0.1).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Db;

use MhmTemzilo\Db\PendingSchemaNotice;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\ReservationRepository;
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

		// Koruma gerçekten sınanır: cevap TAŞIYAN alma v4 tabloda (sütun yok) başarılı olur ve cevap yazmaz.
		$ids = ReservationRepository::claim( self::claim_req( '2026-11-17T08:00:00Z', self::answers() ) );
		$this->assertCount( 1, $ids );
		$this->assertSame( 2, self::rows( 'reservations' ) );
		$row = ReservationRepository::find( $ids[0] );
		$this->assertNotNull( $row );
		$this->assertNull( $row->answers );
	}

	public function test_claim_with_answers_column_stores_answers(): void {
		$this->assertTrue( Schema::columnsReady() );
		$ids = ReservationRepository::claim( self::claim_req( '2026-11-17T08:00:00Z', self::answers() ) );
		$row = ReservationRepository::find( $ids[0] );
		$this->assertNotNull( $row );
		$this->assertSame( self::answers(), $row->answers );
	}

	public function test_normalize_drops_non_array_answers(): void {
		$ids = ReservationRepository::claim( self::claim_req( '2026-11-17T08:00:00Z', 'not-an-array' ) );
		$row = ReservationRepository::find( $ids[0] );
		$this->assertNotNull( $row );
		$this->assertNull( $row->answers );
		$this->assertNull( self::raw_answers( $ids[0] ) );
	}

	public function test_broken_answers_json_reads_as_null(): void {
		global $wpdb;
		$ids = ReservationRepository::claim( self::claim_req( '2026-11-17T08:00:00Z', self::answers() ) );
		$wpdb->update( Schema::table( 'reservations' ), array( 'answers' => '[{"id":' ), array( 'id' => $ids[0] ) );
		$row = ReservationRepository::find( $ids[0] );
		$this->assertNotNull( $row );
		$this->assertNull( $row->answers );
	}

	/**
	 * Örnek anlık kopya.
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function answers(): array {
		return array(
			array(
				'id'    => 'pets',
				'label' => 'Evde evcil hayvan var',
				'type'  => 'checkbox',
				'value' => true,
			),
		);
	}

	/**
	 * Doğrudan depo alma isteği.
	 *
	 * @param string $iso     Dilim.
	 * @param mixed  $answers Cevaplar.
	 * @return array<string,mixed>
	 */
	private static function claim_req( string $iso, $answers ): array {
		return array(
			'product_id' => 1,
			'slots'      => array( new \DateTimeImmutable( $iso ) ),
			'duration'   => 30,
			'status'     => 'confirmed',
			'answers'    => $answers,
		);
	}

	/**
	 * Ham `answers` sütunu.
	 *
	 * @param int $id Rezervasyon.
	 */
	private static function raw_answers( int $id ): ?string {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( 'SELECT answers FROM %i WHERE id = %d', Schema::table( 'reservations' ), $id ) );
		return null === $v ? null : (string) $v;
	}

	public function test_pending_notice_renders_only_when_not_ready(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		update_option( 'mhmappt_db_version', '5' );
		Schema::flushColumnsReady();
		ob_start();
		PendingSchemaNotice::render();
		$this->assertSame( '', (string) ob_get_clean(), 'hazırken uyarı yok' );

		update_option( 'mhmappt_db_version', '4' );
		Schema::flushColumnsReady();
		ob_start();
		PendingSchemaNotice::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Database update pending', $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		ob_start();
		PendingSchemaNotice::render();
		$this->assertSame( '', (string) ob_get_clean(), 'yönetici olmayana gösterilmez' );
		$this->assertSame( 10, has_action( 'admin_notices', array( PendingSchemaNotice::class, 'render' ) ) );
	}
}
