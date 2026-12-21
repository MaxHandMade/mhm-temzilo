<?php
/**
 * Support\RateLimit testleri.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Support;

use MhmTemzilo\Support\Clock;
use MhmTemzilo\Support\RateLimit;

class RateLimitTest extends TemziloTestCase {

	public function set_up(): void {
		parent::set_up();
		// Pzt 2026-11-16 09:00 İstanbul; pencere sınırına denk gelmesin diye dondurulur.
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T06:00:10Z' ) );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 1, 254 );
	}

	public function tear_down(): void {
		Clock::freeze( null );
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
		parent::tear_down();
	}

	public function test_limit_enforced_within_window(): void {
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->assertTrue( RateLimit::hit( 'unit', 'subj-a', 3, 60 ), "istek $i" );
		}
		$this->assertFalse( RateLimit::hit( 'unit', 'subj-a', 3, 60 ) );
		// Başka özne etkilenmez.
		$this->assertTrue( RateLimit::hit( 'unit', 'subj-b', 3, 60 ) );
		// Yeni pencerede sayaç sıfırlanır.
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T06:01:10Z' ) );
		$this->assertTrue( RateLimit::hit( 'unit', 'subj-a', 3, 60 ) );
	}

	public function test_peek_does_not_increment(): void {
		RateLimit::hit( 'unit', 'subj-p', 2, 60 );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertTrue( RateLimit::peek( 'unit', 'subj-p', 2, 60 ) );
		}
		// Sayaç hâlâ 1: ikinci vuruş geçer, üçüncüsü geçmez.
		$this->assertTrue( RateLimit::hit( 'unit', 'subj-p', 2, 60 ) );
		$this->assertFalse( RateLimit::hit( 'unit', 'subj-p', 2, 60 ) );
	}

	public function test_peek_false_after_limit(): void {
		$this->assertTrue( RateLimit::peek( 'unit', 'subj-q', 2, 60 ) );
		RateLimit::hit( 'unit', 'subj-q', 2, 60 );
		RateLimit::hit( 'unit', 'subj-q', 2, 60 );
		$this->assertTrue( RateLimit::peek( 'unit', 'subj-q', 2, 60 ), 'sınırda (2/2) hâlâ geçer' );
		RateLimit::hit( 'unit', 'subj-q', 2, 60 );
		$this->assertFalse( RateLimit::peek( 'unit', 'subj-q', 2, 60 ) );
	}

	public function test_forwarded_for_ignored(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
		$this->assertSame( '203.0.113.50', RateLimit::ip() );
		RateLimit::hit( 'unit', RateLimit::ip(), 1, 60 );
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9';
		$this->assertSame( '203.0.113.50', RateLimit::ip() );
		$this->assertFalse( RateLimit::hit( 'unit', RateLimit::ip(), 1, 60 ) );
		unset( $_SERVER['REMOTE_ADDR'] );
		$this->assertSame( '', RateLimit::ip() );
	}

	public function test_transient_path(): void {
		$this->assertFalse( (bool) wp_using_ext_object_cache() );
		RateLimit::hit( 'unit', 'subj-t', 5, 60 );
		RateLimit::hit( 'unit', 'subj-t', 5, 60 );
		$key = 'mhmappt_unit_' . md5( 'subj-t' ) . '_' . (int) floor( Clock::now()->getTimestamp() / 60 );
		$this->assertSame( 2, (int) get_transient( $key ) );
	}

	private static function transient_key( string $subject ): string {
		return 'mhmappt_unit_' . md5( $subject ) . '_' . (int) floor( Clock::now()->getTimestamp() / 60 );
	}

	/**
	 * (1.4.0) Aynı anda gelen başka isteğin artışı kaybolmaz: bu sürecin bellekteki eski değeri değil, tablodaki değer artar.
	 */
	public function test_a_parallel_hit_is_not_lost(): void {
		global $wpdb;
		$key = self::transient_key( 'subj-r' );
		RateLimit::hit( 'unit', 'subj-r', 5, 60 );
		$this->assertSame( 1, (int) get_transient( $key ) ); // Değer artık süreç belleğinde.
		$wpdb->update( $wpdb->options, array( 'option_value' => '5' ), array( 'option_name' => '_transient_' . $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test: başka süreç.

		$this->assertFalse( RateLimit::hit( 'unit', 'subj-r', 5, 60 ), 'altıncı istek' );
		$this->assertSame( 6, (int) get_transient( $key ) );
		$this->assertFalse( RateLimit::peek( 'unit', 'subj-r', 5, 60 ) );
	}

	/**
	 * (1.4.0) Başka süreç satırı bu süreç "yok" diye bellediğinde açmışsa da sayaç kaldığı yerden sürer.
	 */
	public function test_a_row_opened_by_another_request_is_continued(): void {
		global $wpdb;
		$key = self::transient_key( 'subj-n' );
		$this->assertTrue( RateLimit::peek( 'unit', 'subj-n', 1, 60 ) ); // "Yok" bilgisi bellekte.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test: başka süreç.
			$wpdb->options,
			array(
				'option_name'  => '_transient_' . $key,
				'option_value' => '1',
				'autoload'     => 'off',
			)
		);
		$this->assertFalse( RateLimit::hit( 'unit', 'subj-n', 1, 60 ) );
		$this->assertFalse( RateLimit::peek( 'unit', 'subj-n', 1, 60 ) );
	}

	/**
	 * (1.4.0) Satırlar WordPress'in kendi süreli temizliğiyle silinebilir: süre satırı var, ikisi de otomatik yüklenmez.
	 */
	public function test_rows_expire_like_a_transient(): void {
		global $wpdb;
		$key = self::transient_key( 'subj-x' );
		RateLimit::hit( 'unit', 'subj-x', 5, 60 );
		RateLimit::hit( 'unit', 'subj-x', 5, 60 );
		$timeout = (int) get_option( '_transient_timeout_' . $key );
		$this->assertGreaterThan( time() + 60, $timeout );
		$this->assertLessThanOrEqual( time() + 120, $timeout );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, autoload FROM %i WHERE option_name LIKE %s', $wpdb->options, '%' . $wpdb->esc_like( $key ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test.
		$this->assertCount( 2, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( 'off', $row->autoload, $row->option_name );
		}
		update_option( '_transient_timeout_' . $key, time() - 1 );
		delete_expired_transients( true );
		wp_cache_flush();
		$this->assertFalse( get_option( '_transient_' . $key ) );
	}

	/**
	 * (1.4.0) Sayaç yazılamıyorsa istek geçer: hız sınırı müşteriyi veritabanı hatası yüzünden dışarıda bırakmaz.
	 */
	public function test_database_error_lets_the_request_through(): void {
		global $wpdb;
		$break = static fn( string $sql ): string => false !== strpos( $sql, 'mhmappt_unit_' ) && 0 === stripos( ltrim( $sql ), 'INSERT' ) ? 'INSERT INTO no_such_table_x VALUES (1)' : $sql;
		add_filter( 'query', $break );
		$quiet = $wpdb->suppress_errors( true );
		try {
			$this->assertTrue( RateLimit::hit( 'unit', 'subj-e', 1, 60 ) );
			$this->assertTrue( RateLimit::hit( 'unit', 'subj-e', 1, 60 ) );
		} finally {
			$wpdb->suppress_errors( $quiet );
			remove_filter( 'query', $break );
		}
	}

	public function test_object_cache_path(): void {
		wp_using_ext_object_cache( true );
		try {
			RateLimit::hit( 'unit', 'subj-o', 5, 60 );
			RateLimit::hit( 'unit', 'subj-o', 5, 60 );
			$key = 'mhmappt_unit_' . md5( 'subj-o' ) . '_' . (int) floor( Clock::now()->getTimestamp() / 60 );
			$this->assertSame( 2, (int) wp_cache_get( $key, 'mhmappt' ) );
			$this->assertFalse( get_transient( $key ) );
			$this->assertTrue( RateLimit::peek( 'unit', 'subj-o', 2, 60 ) );
			$this->assertFalse( RateLimit::hit( 'unit', 'subj-o', 2, 60 ) );
		} finally {
			wp_using_ext_object_cache( false );
		}
	}

	public function test_availability_key_format_unchanged(): void {
		global $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- çekirdek küresel.
		$wp_rest_server = new \WP_REST_Server(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- çekirdek kancası.
		$addr = RateLimit::ip();
		$key  = 'mhmappt_avail_' . md5( $addr ) . '_' . (int) floor( Clock::now()->getTimestamp() / 60 );

		// Ürün yok → 404; hız sınırı ürün aramasından önce çalışır.
		for ( $i = 1; $i <= 60; $i++ ) {
			$req = new \WP_REST_Request( 'GET', '/mhmtemzilo/v1/availability' );
			$req->set_param( 'product', 99999999 );
			$this->assertSame( 404, rest_do_request( $req )->get_status(), "istek $i" );
		}
		$this->assertSame( 60, (int) get_transient( $key ) );
		$req = new \WP_REST_Request( 'GET', '/mhmtemzilo/v1/availability' );
		$req->set_param( 'product', 99999999 );
		$this->assertSame( 429, rest_do_request( $req )->get_status() );
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
	}

	public function test_long_windows_change_key_only_at_boundary(): void {
		foreach ( array(
			600  => '06:10:00',
			3600 => '07:00:00',
		) as $window => $boundary ) {
			$subj = 'subj-w' . $window;
			Clock::freeze( new \DateTimeImmutable( '2026-11-16T06:00:00Z' ) ); // Pencere başı (6 sa = 600 ve 3600'ün katı).
			$this->assertTrue( RateLimit::hit( 'unit', $subj, 1, $window ), "{$window}: ilk" );
			$last = ( new \DateTimeImmutable( '2026-11-16T' . $boundary . 'Z' ) )->modify( '-1 second' );
			Clock::freeze( $last );
			$this->assertFalse( RateLimit::hit( 'unit', $subj, 1, $window ), "{$window}: sınırdan 1 sn önce aynı pencere" );
			$this->assertFalse( RateLimit::peek( 'unit', $subj, 1, $window ) );
			Clock::freeze( new \DateTimeImmutable( '2026-11-16T' . $boundary . 'Z' ) );
			$this->assertTrue( RateLimit::peek( 'unit', $subj, 1, $window ), "{$window}: sınırda yeni anahtar" );
			$this->assertTrue( RateLimit::hit( 'unit', $subj, 1, $window ) );
		}
	}
}
