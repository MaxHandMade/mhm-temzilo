<?php
/**
 * Self-servis uçları ve yönetim bağlantısı e-postası hiçbir dış HTTP isteği yapmaz (1.3.0, spec §5.1).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Surface;

use MhmTemzilo\Tests\Support\SelfServiceFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class NoOutboundRequestTest extends TemziloTestCase {

	use SelfServiceFixtures;

	/**
	 * Engellenen istek adresleri.
	 *
	 * @var list<string>
	 */
	private array $outbound = array();

	public function set_up(): void {
		parent::set_up();
		$this->set_up_self_service();
		$this->outbound = array();
		add_filter( 'pre_http_request', array( $this, 'block' ), 1, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'block' ), 1 );
		$this->tear_down_self_service();
		parent::tear_down();
	}

	/**
	 * Her dış isteği kaydeder ve başarısız sayar.
	 *
	 * @param false|array<string,mixed>|\WP_Error $pre  Ön yanıt.
	 * @param array<string,mixed>                 $args İstek ayarları.
	 * @param string                              $url  Adres.
	 */
	public function block( $pre, $args, $url ): \WP_Error {
		unset( $pre, $args );
		$this->outbound[] = (string) $url;
		return new \WP_Error( 'blocked', 'outbound request in test' );
	}

	public function test_four_endpoints_and_link_mail_make_no_http_calls(): void {
		[ $oid, $ids ] = $this->guest_booking( array( '2026-11-17T07:00:00Z', '2026-11-17T08:00:00Z' ) );
		$key           = $this->order( $oid )->get_order_key();

		$this->assertSame( 202, $this->manage( 'POST', $ids[0], 'link', array( 'key' => $key ) )->get_status() );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_manage_link' ) );

		$auth = $this->token( $oid );
		$this->assertSame(
			200,
			$this->manage(
				'GET',
				$ids[0],
				'slots',
				array(
					'day'  => '2026-11-17',
					'auth' => $auth,
				)
			)->get_status()
		);
		$this->assertSame(
			200,
			$this->manage(
				'POST',
				$ids[0],
				'reschedule',
				array(
					'start'           => '2026-11-17T07:30:00Z',
					'expect_sequence' => $this->seq( $ids[0] ),
					'auth'            => $auth,
				)
			)->get_status()
		);
		// Taşıma belirteci öldürdü; iptal yeni belirteçle.
		$this->assertSame( 200, $this->cancel( $ids[1], array( 'auth' => $this->token( $oid ) ) )->get_status() );
		// Başarısız yollar da (404) dışarı çıkmaz.
		$this->assertSame( 404, $this->cancel( $ids[1] )->get_status() );

		$this->assertSame( array(), $this->outbound );
	}
}
