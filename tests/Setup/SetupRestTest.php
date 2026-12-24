<?php
/**
 * `GET mhmtemzilo/v1/admin/setup` (1.0.2).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Setup;

use MhmTemzilo\Setup\SetupRest;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class SetupRestTest extends TemziloTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- çekirdek küresel.
		$wp_rest_server = new \WP_REST_Server(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- çekirdek kancası.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		global $wp_rest_server; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		$wp_rest_server = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		parent::tear_down();
	}

	private function fetch(): \WP_REST_Response {
		return rest_do_request( new \WP_REST_Request( 'GET', '/mhmtemzilo/v1/admin/setup' ) );
	}

	private function simple( string $name, bool $bookable ): int {
		$p = new \WC_Product_Simple();
		$p->set_name( $name );
		$p->set_regular_price( '50' );
		if ( $bookable ) {
			$p->update_meta_data( '_mhmappt_enabled', 'yes' );
			$p->update_meta_data( '_mhmappt_duration', '45' );
			$p->update_meta_data( '_mhmappt_pricing', 'per_slot' );
			$p->update_meta_data( '_mhmappt_min_slots', '1' );
			$p->update_meta_data( '_mhmappt_max_slots', '3' );
		}
		return $p->save();
	}

	public function test_get_setup_requires_manage_woocommerce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->fetch()->get_status() );
	}

	public function test_setup_summary_carries_the_week_for_the_checklist(): void {
		$s = SetupRest::setupSummary();
		$this->assertSame( array( 'complete', 'dismissed', 'checks', 'schedule' ), array_keys( $s ) );
		$this->assertCount( 7, $s['schedule']['days'] );
	}

	public function test_get_setup_shape(): void {
		$bookable = $this->simple( 'Seans', true );
		$plain    = $this->simple( 'Kitap', false );
		$grouped  = new \WC_Product_Grouped();
		$grouped->set_name( 'Grup' );
		$grouped_id = $grouped->save();

		$res = $this->fetch();
		$this->assertSame( 200, $res->get_status() );
		$d = $res->get_data();
		$this->assertSame(
			array( 'complete', 'dismissed', 'checks', 'products', 'candidates', 'currency', 'rules', 'schedule' ),
			array_keys( $d )
		);
		$this->assertSame( array( 'hours', 'checkout', 'product', 'timezone', 'payment' ), array_keys( $d['checks'] ) );
		$this->assertCount( 7, $d['schedule']['days'] );
		$this->assertArrayHasKey( 'durationDefault', $d['rules'] );
		$this->assertSame(
			array( 'symbol', 'decimals', 'decimalSep', 'thousandSep', 'position' ),
			array_keys( $d['currency'] )
		);

		$this->assertCount( 1, $d['products'] );
		$p = $d['products'][0];
		$this->assertSame( $bookable, $p['id'] );
		$this->assertSame( 45, $p['durationMin'] );
		$this->assertSame( 3, $p['maxSlots'] );
		$this->assertSame( 'per_slot', $p['pricing'] );
		$this->assertSame( 'publish', $p['status'] );
		$this->assertSame( 'simple', $p['type'] );
		foreach ( array( 'name', 'minSlots', 'editUrl', 'permalink', 'price' ) as $k ) {
			$this->assertArrayHasKey( $k, $p );
		}

		$cand_ids = array_column( $d['candidates'], 'id' );
		$this->assertContains( $plain, $cand_ids );
		$this->assertNotContains( $grouped_id, $cand_ids );
		$this->assertNotContains( $bookable, $cand_ids );
		$cand = $d['candidates'][ array_search( $plain, $cand_ids, true ) ];
		$this->assertSame( 'simple', $cand['type'] );
		// Seçicide yayımlanmamış ürünün durumu gösterilir ("Bu ürün yayınlanacak.").
		$this->assertSame( 'publish', $cand['status'] );
	}

	/** Yalnız hizmete özel saatleri olan mağaza: denetim ve ürün listesi bunu söyler. */
	public function test_own_hours_in_checks_and_products(): void {
		$own     = $this->simple( 'Özel', true );
		$general = $this->simple( 'Genel', true );
		$never   = $this->simple( 'Hiç', true );
		update_post_meta( $never, '_mhmappt_hours', '[[],[],[],[],[],[],[]]' ); // Kendi haftası var, açık günü yok.
		update_post_meta( $own, '_mhmappt_hours', '[[],[{"from":"14:00","to":"18:00"}],[],[],[],[],[]]' );
		delete_option( \MhmTemzilo\Schedule\WeeklySchedule::OPTION );
		$d = $this->fetch()->get_data();
		$this->assertSame( array( 'ok', true ), array( $d['checks']['hours']['state'], $d['checks']['hours']['own_only'] ) );
		$this->assertSame(
			array(
				$general => false,
				$never   => false,
				$own     => true,
			),
			array_column( $d['products'], 'own_hours', 'id' )
		);
		$this->assertTrue( SetupRest::setupSummary()['checks']['hours']['own_only'] );
	}

	/** Rentiva T7 #4 sınıfı: sihirbaz durum kaydı yalnız bilinen anahtarları yazar; gövdedeki diğer anahtarlar depoya gitmez. */
	public function test_save_state_drops_injected_keys(): void {
		delete_option( \MhmTemzilo\Setup\SetupStatus::OPTION );
		$req = new \WP_REST_Request( 'POST', '/mhmtemzilo/v1/admin/setup/state' );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body(
			(string) wp_json_encode(
				array(
					'dismissed'                    => true,
					'<img src=x onerror=alert(1)>' => 'x',
					'completed_at'                 => 1,
				)
			)
		);
		$this->assertSame( 200, rest_do_request( $req )->get_status() );
		$this->assertSame( array( 'dismissed' ), array_keys( (array) get_option( \MhmTemzilo\Setup\SetupStatus::OPTION ) ) );
	}
}
