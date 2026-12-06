<?php
/**
 * WP dışa aktarıcı (spec senaryo 21): alanlar, olaylar, WP zarfı, çok sayfa.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Privacy;

use MhmTemzilo\Privacy\Exporter;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\PrivacyFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- çekirdek kancası.

class ExporterTest extends TemziloTestCase {

	use CheckoutFixtures;
	use PrivacyFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
	}

	public function tear_down(): void {
		$this->tear_down_checkout();
		parent::tear_down();
	}

	/**
	 * Öğe verisini ad => değer eşlemesine çevirir.
	 *
	 * @param array<string,mixed> $item Öğe.
	 * @return array<string,string>
	 */
	private static function fields( array $item ): array {
		$out = array();
		foreach ( $item['data'] as $f ) {
			$out[ $f['name'] ] = $f['value'];
		}
		return $out;
	}

	public function test_registered_with_wp(): void {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$this->assertArrayHasKey( 'mhmtemzilo', $exporters );
		$this->assertIsCallable( $exporters['mhmtemzilo']['callback'] );
		$this->assertNotSame( '', $exporters['mhmtemzilo']['exporter_friendly_name'] );
	}

	public function test_export_contains_reservation_fields(): void {
		$ids = $this->make_bookings( 1, 'ayse@example.test' );
		$this->make_bookings( 1, 'baska@example.test', '2026-12-05T07:00:00Z', 'Başka Kişi' );

		$out = Exporter::export( 'ayse@example.test' );

		$this->assertTrue( $out['done'] );
		$reservation = array_values( array_filter( $out['data'], static fn( $i ) => 'mhmtemzilo-reservations' === $i['group_id'] ) );
		$this->assertCount( 1, $reservation, 'yalnız bu e-postanın randevusu' );
		$this->assertSame( 'mhmtemzilo-reservation-' . $ids[0], $reservation[0]['item_id'] );
		$f = self::fields( $reservation[0] );
		$this->assertSame( '2026-12-01', $f['Date'] );
		$this->assertSame( '10:00', $f['Time'], 'yerel saat (İstanbul)' );
		$this->assertSame( 'Danışmanlık', $f['Service'] );
		$this->assertSame( 'Ayşe Yılmaz', $f['Name'] );
		$this->assertSame( '+905551112233', $f['Phone'] );
		$this->assertSame( 'ayse@example.test', $f['Email'] );
	}

	public function test_export_includes_event_pii(): void {
		$this->make_bookings( 1, 'ayse@example.test' );
		$out    = Exporter::export( 'ayse@example.test' );
		$events = array_values( array_filter( $out['data'], static fn( $i ) => 'mhmtemzilo-events' === $i['group_id'] ) );
		$this->assertGreaterThanOrEqual( 2, count( $events ), 'status + note_added' );
		$details = array();
		foreach ( $events as $e ) {
			$details[] = self::fields( $e )['Details'];
		}
		$this->assertStringContainsString( 'Yönetici Kişi', implode( ' ', $details ), 'olay verisindeki kişisel alanlar dışa aktarılır' );
	}

	public function test_export_paginates_over_150_records_without_gaps(): void {
		$ids = $this->make_bookings( 150, 'cok@example.test' );

		$pages = array();
		for ( $p = 1; $p <= 10; $p++ ) {
			$out     = Exporter::export( 'cok@example.test', $p );
			$pages[] = $out;
			$this->assertLessThanOrEqual( Exporter::PAGE, count( $out['data'] ), 'her çağrı sınırlı' );
			if ( $out['done'] ) {
				break;
			}
		}
		$last = end( $pages );
		$this->assertTrue( $last['done'] );
		foreach ( array_slice( $pages, 0, -1 ) as $page ) {
			$this->assertFalse( $page['done'] );
			$this->assertCount( Exporter::PAGE, $page['data'], 'son sayfa dışında dolu' );
		}
		$this->assertCount( 100, array_filter( $pages[0]['data'], static fn( $i ) => 'mhmtemzilo-reservations' === $i['group_id'] ) );

		$all = array_merge( ...array_column( $pages, 'data' ) );
		$res = array_column( array_filter( $all, static fn( $i ) => 'mhmtemzilo-reservations' === $i['group_id'] ), 'item_id' );
		$this->assertSame( array_map( static fn( $id ) => 'mhmtemzilo-reservation-' . $id, $ids ), array_values( $res ), 'id sırası, tekrar ve atlama yok' );
		$all_ids = array_column( $all, 'item_id' );
		$this->assertCount( count( $all_ids ), array_unique( $all_ids ), 'sayfalar arası tekrar yok' );
		$evt = array_filter( $all, static fn( $i ) => 'mhmtemzilo-events' === $i['group_id'] );
		$this->assertGreaterThanOrEqual( 150, count( $evt ), 'her rezervasyonun olayları (sayfalı) gelir' );
		$this->assertSame( count( $all ), count( $res ) + count( $evt ) );

		$beyond = Exporter::export( 'cok@example.test', count( $pages ) + 1 );
		$this->assertSame( array(), $beyond['data'] );
		$this->assertTrue( $beyond['done'] );
	}

	public function test_unknown_email_exports_nothing(): void {
		$out = Exporter::export( 'yok@example.test' );
		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			$out
		);
	}
}
