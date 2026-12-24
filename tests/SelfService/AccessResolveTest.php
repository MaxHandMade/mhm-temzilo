<?php
/**
 * Yetki çözücü testleri (1.3.0, spec §3.2.6 yetki tablosu).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\SelfService;

use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\SelfService\Access;
use MhmTemzilo\SelfService\Token;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class AccessResolveTest extends TemziloTestCase {

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function order( int $customer_id ): \WC_Order {
		$o = wc_create_order();
		$o->set_customer_id( $customer_id );
		$o->save();
		return $o;
	}

	private function reservation( ?int $order_id ): Reservation {
		static $n = 0;
		++$n;
		$res = ReservationRepository::claim(
			array(
				'product_id'    => 9300,
				'order_id'      => $order_id,
				'order_item_id' => 1,
				'calendars'     => array( 1 ),
				'slots'         => array( new \DateTimeImmutable( sprintf( '2027-01-%02d 10:00:00', $n ), new \DateTimeZone( 'UTC' ) ) ),
				'duration'      => 60,
				'buffer'        => 0,
				'status'        => 'confirmed',
				'payment_state' => 'paid',
			)
		);
		$r   = ReservationRepository::find( (int) $res[0] );
		$this->assertNotNull( $r );
		return $r;
	}

	private function req( array $params = array() ): \WP_REST_Request {
		$req = new \WP_REST_Request( 'POST', '/mhm-temzilo/v1/x' );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return $req;
	}

	public function test_member_key_without_session_denied(): void {
		$u = self::factory()->user->create();
		$o = $this->order( $u );
		$r = $this->reservation( $o->get_id() );
		$this->assertFalse( Access::resolve( $r, $o, $this->req( array( 'key' => $o->get_order_key() ) ) ) );
		$this->assertFalse( Access::resolve( $r, $o, $this->req( array( 'auth' => Token::issue( $o ) ) ) ) );
	}

	public function test_member_own_session_allowed(): void {
		$u = self::factory()->user->create();
		$o = $this->order( $u );
		$r = $this->reservation( $o->get_id() );
		wp_set_current_user( $u );
		$this->assertTrue( Access::resolve( $r, $o, $this->req() ) );
	}

	public function test_other_member_denied(): void {
		$u     = self::factory()->user->create();
		$other = self::factory()->user->create();
		$o     = $this->order( $u );
		$r     = $this->reservation( $o->get_id() );
		wp_set_current_user( $other );
		$this->assertFalse( Access::resolve( $r, $o, $this->req() ) );
	}

	public function test_guest_key_only_denied(): void {
		$o = $this->order( 0 );
		$r = $this->reservation( $o->get_id() );
		$this->assertFalse( Access::resolve( $r, $o, $this->req( array( 'key' => $o->get_order_key() ) ) ) );
		$this->assertFalse( Access::resolve( $r, $o, $this->req() ) );
	}

	public function test_guest_valid_token_allowed(): void {
		$o = $this->order( 0 );
		$r = $this->reservation( $o->get_id() );
		$this->assertTrue( Access::resolve( $r, $o, $this->req( array( 'auth' => Token::issue( $o ) ) ) ) );
		$other = $this->order( 0 );
		$this->assertFalse( Access::resolve( $r, $o, $this->req( array( 'auth' => Token::issue( $other ) ) ) ) );
	}

	public function test_no_order_denied(): void {
		$o = $this->order( 0 );
		$r = $this->reservation( null );
		$this->assertFalse( Access::resolve( $r, $o, $this->req( array( 'auth' => Token::issue( $o ) ) ) ) );
		$r2 = $this->reservation( $o->get_id() + 1000 );
		$this->assertFalse( Access::resolve( $r2, $o, $this->req( array( 'auth' => Token::issue( $o ) ) ) ) );
	}

	public function test_array_auth_denied_without_warning(): void {
		$o = $this->order( 0 );
		$r = $this->reservation( $o->get_id() );
		$this->assertFalse( Access::resolve( $r, $o, $this->req( array( 'auth' => array( 'x' ) ) ) ) );
	}

	public function test_logged_in_non_owner_on_guest_order_without_token_denied(): void {
		$o = $this->order( 0 );
		$r = $this->reservation( $o->get_id() );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertFalse( Access::resolve( $r, $o, $this->req() ) );
	}
}
