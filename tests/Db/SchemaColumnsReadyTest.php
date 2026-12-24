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
			'calendars'  => array( 1 ),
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

	/**
	 * Sütun yokken (v4) saklama, silme ve dışa aktarma 1.2.1 gibi çalışır (spec §3.0.1).
	 */
	private function drop_answers_column(): void {
		global $wpdb;
		$wpdb->query( 'ALTER TABLE ' . Schema::table( 'reservations' ) . ' DROP COLUMN answers' );
		update_option( 'mhmappt_db_version', '4' );
		Schema::flushColumnsReady();
	}

	public function test_privacy_paths_work_without_answers_column(): void {
		$this->drop_answers_column();
		foreach ( array(
			array( '2024-10-01T07:00:00Z', 'ayse@example.test' ),
			array( '2024-10-01T08:00:00Z', 'ayse@example.test' ),
			array( '2026-12-01T07:00:00Z', 'bob@example.test' ),
		) as $case ) { // phpcs:ignore Universal.Arrays.MixedKeyedUnkeyedArray,WordPress.Arrays.ArrayDeclarationSpacing
			ReservationRepository::claim(
				array(
					'product_id' => 1,
					'calendars'  => array( 1 ),
					'slots'      => array( new \DateTimeImmutable( $case[0] ) ),
					'duration'   => 30,
					'status'     => 'confirmed',
					'customer'   => array(
						'name'  => 'Kişi',
						'email' => $case[1],
						'phone' => '5551112233',
					),
				)
			);
		}

		$export = \MhmTemzilo\Privacy\Exporter::export( 'ayse@example.test' );
		$items  = array_values( array_filter( $export['data'], static fn( $i ) => 'mhmtemzilo-reservations' === $i['group_id'] ) );
		$this->assertCount( 2, $items );
		$this->assertNotContains( 'Answers', array_column( $items[0]['data'], 'name' ) );

		$this->assertSame( 2, \MhmTemzilo\Privacy\Retention::run(), 'saklama 1.2.1 SQL ile çalışır' );
		$out = \MhmTemzilo\Privacy\Eraser::erase( 'bob@example.test' );
		$this->assertTrue( $out['items_removed'] );
		$this->assertFalse( $out['items_retained'] );
		$this->assertTrue( $out['done'] );
	}

	public function test_failed_answers_encode_stores_null_not_empty_string(): void {
		$deep = 'x';
		for ( $i = 0; $i < 600; $i++ ) { // JSON derinlik sınırını (512) aşar: kodlama başarısız olur.
			$deep = array( $deep );
		}
		$this->assertFalse( wp_json_encode( $deep ), 'önkoşul: kodlama gerçekten başarısız' );
		$encode = new \ReflectionMethod( ReservationRepository::class, 'encodeAnswers' );
		$this->assertNull( $encode->invoke( null, array( $deep ) ), 'kodlama başarısızsa boş dizge değil NULL' );
		$this->assertNull( $encode->invoke( null, array() ) );
		$this->assertSame( '[1]', $encode->invoke( null, array( 1 ) ) );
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
