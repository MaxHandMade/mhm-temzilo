<?php
/**
 * Task 12 (K8): kapasite 1 üründe 1.1.0 müsaitlik yanıtı, kaydedilmiş 1.0.3 fikstürüyle bayt bayt aynı.
 *
 * Fikstür Task 8'de 1.0.3 kodunda kaydedildi (`Cap1FixtureRecorderTest`); burada YENİDEN KAYDEDİLMEZ.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Availability;

use MhmTemzilo\Tests\Support\AvailabilityFixtureSeed;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class Cap1ByteIdenticalTest extends TemziloTestCase {

	private const FILE = __DIR__ . '/../fixtures/availability-cap1-1.0.3.json';

	public function set_up(): void {
		parent::set_up();
		update_option( 'time_format', 'H:i' ); // Fikstür 24 sa biçimiyle kaydedildi; etiketler 1.3.1'den beri site biçimini izler.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.78';
		global $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- çekirdek küresel.
		$wp_rest_server = new \WP_REST_Server(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- çekirdek kancası.
	}

	public function tear_down(): void {
		global $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- çekirdek küresel.
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tear_down();
	}

	/**
	 * Tohumlanmış günün ham JSON gövdesi (kaydedicideki kodlamayla).
	 *
	 * @param int|null $capacity Verilirse ürünün kapasite alanına yazılır.
	 */
	private function body( ?int $capacity = null ): string {
		$pid = AvailabilityFixtureSeed::seed();
		if ( null !== $capacity ) {
			$this->set_capacity( $pid, $capacity );
		}
		$req = new \WP_REST_Request( 'GET', '/mhmtemzilo/v1/availability' );
		$req->set_query_params(
			array(
				'product' => $pid,
				'from'    => AvailabilityFixtureSeed::TARGET_DAY,
				'to'      => AvailabilityFixtureSeed::RANGE_TO,
				'day'     => AvailabilityFixtureSeed::TARGET_DAY,
			)
		);
		$res = rest_do_request( $req );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		// 1.3.1 dilimlere `end` ekledi (bitiş, site saat biçiminde); 1.0.3 fikstüründe yok, eşitlik onun dışında aranır.
		$data['slots'] = array_map( static fn( array $s ): array => array_diff_key( $s, array( 'end' => true ) ), $data['slots'] );
		return (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
	}

	public function test_default_capacity_response_equals_recorded_1_0_3_bytes(): void {
		$this->assertFileExists( self::FILE );
		$this->assertSame( file_get_contents( self::FILE ), $this->body() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- yerel fikstür.
	}

	public function test_explicit_capacity_1_meta_response_equals_recorded_1_0_3_bytes(): void {
		$this->assertSame( file_get_contents( self::FILE ), $this->body( 1 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- yerel fikstür.
	}
}
