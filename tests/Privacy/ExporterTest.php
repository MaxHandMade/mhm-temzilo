<?php
/**
 * WP dışa aktarıcı (spec senaryo 21): alanlar, olaylar, WP zarfı, çok sayfa.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Privacy;

use MhmTemzilo\Db\Schema;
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

	/**
	 * Kalan sayfaları okur.
	 *
	 * @param string $email E-posta.
	 * @param int    $page  İlk okunacak sayfa.
	 * @return list<string> Öğe kimlikleri.
	 */
	private static function rest_of( string $email, int $page ): array {
		$ids = array();
		for ( $last = $page + 20; $page < $last; $page++ ) {
			$out = Exporter::export( $email, $page );
			$ids = array_merge( $ids, array_column( $out['data'], 'item_id' ) );
			if ( $out['done'] ) {
				return $ids;
			}
		}
		self::fail( 'dışa aktarma bitmedi' );
	}

	/** İki sayfa arasında silinen randevular kalanları kaydırmaz: ikinci sayfa kaldığı yerden sürer. */
	public function test_a_booking_deleted_between_two_pages_hides_no_other(): void {
		global $wpdb;
		$ids   = $this->make_bookings( 130, 'cok@example.test' );
		$first = Exporter::export( 'cok@example.test', 1 );
		$this->assertFalse( $first['done'] );
		foreach ( array_slice( $ids, 0, 10 ) as $gone ) {
			$wpdb->delete( Schema::table( 'reservations' ), array( 'id' => $gone ) ); // phpcs:ignore WordPress.DB -- test kurgusu.
		}

		$all = array_merge( array_column( $first['data'], 'item_id' ), self::rest_of( 'cok@example.test', 2 ) );
		foreach ( $ids as $id ) {
			$this->assertContains( 'mhmtemzilo-reservation-' . $id, $all );
		}
	}

	/** İki sayfa arasında gelen yeni randevu, verilmiş olayları ikinci kez getirmez. */
	public function test_a_booking_added_between_two_pages_repeats_nothing(): void {
		$this->make_bookings( 60, 'cok@example.test' );
		$first = Exporter::export( 'cok@example.test', 1 );
		$this->assertFalse( $first['done'] );
		$this->make_bookings( 5, 'cok@example.test', '2026-12-20T07:00:00Z' );

		$all = array_merge( array_column( $first['data'], 'item_id' ), self::rest_of( 'cok@example.test', 2 ) );
		$this->assertSame( array_values( array_unique( $all ) ), $all );
	}

	/** Kalınan yer kaybolursa (nesne önbelleği boşaldı) sayfa numarasından bulunur: yine eksiksiz, tekrarsız. */
	public function test_pages_go_on_when_the_position_was_lost(): void {
		$ids   = $this->make_bookings( 60, 'cok@example.test' );
		$whole = array_merge( array_column( Exporter::export( 'cok@example.test', 1 )['data'], 'item_id' ), self::rest_of( 'cok@example.test', 2 ) );
		$lossy = array();
		$page  = 0;
		do {
			$this->drop_positions();
			$out   = Exporter::export( 'cok@example.test', ++$page );
			$lossy = array_merge( $lossy, array_column( $out['data'], 'item_id' ) );
		} while ( ! $out['done'] && $page < 20 );
		$this->assertSame( $whole, $lossy );
		$this->assertGreaterThan( 2 * count( $ids ), count( $whole ) );
	}

	/** Dışa aktarıcının geçici kayıtlarını siler. */
	private function drop_positions(): void {
		global $wpdb;
		foreach ( (array) $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_mhmappt\\_export\\_%'" ) as $name ) { // phpcs:ignore WordPress.DB -- test kurgusu.
			delete_transient( substr( (string) $name, strlen( '_transient_' ) ) );
		}
	}

	/** Aynı adresin iki isteği aynı anda koşar: biri ötekinin kaldığı yeri değiştirmez. */
	public function test_two_requests_for_one_address_keep_their_own_position(): void {
		global $wpdb;
		$ids   = $this->make_bookings( 130, 'cok@example.test' );
		$first = $this->export_as_request( 501, 1 );
		foreach ( array_slice( $ids, 0, 10 ) as $gone ) {
			$wpdb->delete( Schema::table( 'reservations' ), array( 'id' => $gone ) ); // phpcs:ignore WordPress.DB -- test kurgusu.
		}
		$this->export_as_request( 502, 1 );

		$all = array_merge( $first, $this->export_as_request( 501, 2 ) );
		foreach ( $ids as $id ) {
			$this->assertContains( 'mhmtemzilo-reservation-' . $id, $all );
		}
	}

	/**
	 * Bir sayfayı WordPress'in kendi isteği içinden alır.
	 *
	 * @param int $request İstek kimliği.
	 * @param int $page    Sayfa.
	 * @return list<string>
	 */
	private function export_as_request( int $request, int $page ): array {
		$out         = array();
		$call        = static function () use ( &$out, $page ): void {
			$out = array_column( Exporter::export( 'cok@example.test', $page )['data'], 'item_id' );
		};
		$_POST['id'] = (string) $request;
		add_action( 'wp_ajax_wp-privacy-export-personal-data', $call );
		do_action( 'wp_ajax_wp-privacy-export-personal-data' ); // phpcs:ignore WordPress.NamingConventions -- çekirdeğin kancası.
		remove_action( 'wp_ajax_wp-privacy-export-personal-data', $call );
		unset( $_POST['id'] );
		return $out;
	}

	/** Geçici kayıt e-postayı taşımaz. */
	public function test_the_stored_position_holds_no_email(): void {
		global $wpdb;
		$this->make_bookings( 60, 'cok@example.test' );
		Exporter::export( 'cok@example.test', 1 );
		$rows = (array) $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_mhmappt\\_export\\_%'", ARRAY_A ); // phpcs:ignore WordPress.DB -- test okuması.
		$this->assertCount( 1, $rows );
		$this->assertStringNotContainsString( 'example', (string) wp_json_encode( $rows ) );
	}
}
