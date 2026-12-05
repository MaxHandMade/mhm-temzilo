<?php
/**
 * Self-servis hız kovaları (1.3.0, spec §3.2.6 "Hız sınırları", r3 Ş-A).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\SelfService;

use MhmTemzilo\Support\RateLimit;
use MhmTemzilo\Tests\Support\SelfServiceFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

class SelfServiceRateLimitTest extends TemziloTestCase {

	use SelfServiceFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_self_service();
	}

	public function tear_down(): void {
		$this->tear_down_self_service();
		parent::tear_down();
	}

	public function test_keyless_cancels_do_not_touch_owner_mwrite(): void {
		[ $oid, $ids ] = $this->guest_booking();
		for ( $i = 1; $i <= 30; $i++ ) {
			$status = $this->cancel( $ids[0] )->get_status();
			$this->assertContains( $status, array( 404, 429 ), "deneme $i" );
		}
		$this->assertSame( 0, self::bucket( 'mwrite', (string) $ids[0], 3600 ), 'sahiplik tutmadan mwrite sayılmaz' );
		$this->assertSame( 200, $this->cancel( $ids[0], array( 'auth' => $this->token( $oid ) ) )->get_status() );
		$this->assertSame( 1, self::bucket( 'mwrite', (string) $ids[0], 3600 ) );
	}

	public function test_21st_failed_attempt_is_429(): void {
		[ , $ids ] = $this->guest_booking();
		for ( $i = 1; $i <= 20; $i++ ) {
			$res = $this->cancel( $ids[0] );
			$this->assertSame( 404, $res->get_status(), "deneme $i" );
		}
		$res = $this->cancel( $ids[0] );
		$this->assertSame( 429, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_rate_limited', self::err( $res ) );
		// Var olmayan kimlik de aynı sınırı görür (varlıktan bağımsız).
		$this->assertSame( 429, $this->cancel( 999999 )->get_status() );
	}

	public function test_full_mfail_does_not_block_owner_or_valid_guest(): void {
		$u                = self::factory()->user->create();
		[ , $member_ids ] = $this->member_booking( $u );
		[ $goid, $gids ]  = $this->guest_booking( array( '2026-11-18T07:00:00Z' ) );
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->cancel( 999999 );
		}
		$this->assertFalse( RateLimit::peek( 'mfail', RateLimit::ip(), 20, 600 ), 'mfail dolu' );
		$this->assertSame( 200, $this->cancel( $gids[0], array( 'auth' => $this->token( $goid ) ) )->get_status(), 'geçerli belirteçli misafir' );
		wp_set_current_user( $u );
		$this->assertSame( 200, $this->cancel( $member_ids[0] )->get_status(), 'oturumlu sahip' );
	}

	public function test_sixth_write_is_429(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$auth          = $this->token( $oid );
		for ( $i = 1; $i <= 5; $i++ ) {
			// Bayat `expect_sequence`: hiçbir şey yazılmaz, belirteç yaşar, ama yazma denemesi sayılır.
			$res = $this->manage(
				'POST',
				$ids[0],
				'cancel',
				array(
					'auth'            => $auth,
					'expect_sequence' => 999,
				)
			);
			$this->assertSame( 409, $res->get_status(), "yazma $i" );
			$this->assertSame( 'mhmtemzilo_stale', self::err( $res ) );
		}
		$res = $this->cancel( $ids[0], array( 'auth' => $auth ) );
		$this->assertSame( 429, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_rate_limited', self::err( $res ) );
		$this->assertSame( 'confirmed', $this->row( $ids[0] )->status );
	}

	public function test_mlink_per_order_three_per_hour(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$key           = $this->order( $oid )->get_order_key();
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->assertSame( 202, $this->manage( 'POST', $ids[0], 'link', array( 'key' => $key ) )->get_status(), "bağlantı $i" );
		}
		$res = $this->manage( 'POST', $ids[0], 'link', array( 'key' => $key ) );
		$this->assertSame( 429, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_rate_limited', self::err( $res ) );
		$this->assertCount( 3, $this->sent_of( 'mhmappt_customer_manage_link' ) );
		$this->assertSame( 0, self::bucket( 'mfail', RateLimit::ip(), 600 ), 'doğru anahtar mfail saymaz' );
	}

	public function test_mlinkip_per_ip_ten_per_hour(): void {
		$sent = 0;
		$day  = 17;
		for ( $o = 0; $o < 4; $o++ ) {
			[ $oid, $ids ] = $this->guest_booking( array( sprintf( '2026-11-%02dT07:00:00Z', $day + $o ) ) );
			$key           = $this->order( $oid )->get_order_key();
			for ( $i = 0; $i < 3 && $sent < 10; $i++, $sent++ ) {
				$this->assertSame( 202, $this->manage( 'POST', $ids[0], 'link', array( 'key' => $key ) )->get_status(), "bağlantı $sent" );
			}
		}
		$this->assertSame( 10, $sent );
		// 4. siparişin mlink'i 1/3, ama IP kovası doldu.
		$res = $this->manage( 'POST', $ids[0], 'link', array( 'key' => $key ) );
		$this->assertSame( 429, $res->get_status() );
		$this->assertSame( 11, self::bucket( 'mlinkip', RateLimit::ip(), 3600 ) );
	}

	public function test_wrong_link_key_does_not_count_mlink(): void {
		[ $oid, $ids ] = $this->guest_booking();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->manage( 'POST', $ids[0], 'link', array( 'key' => 'wc_order_nope' . $i ) );
		}
		$this->assertSame( 0, self::bucket( 'mlink', (string) $oid, 3600 ) );
		$this->assertSame( 0, self::bucket( 'mlinkip', RateLimit::ip(), 3600 ) );
		$this->assertSame( 5, self::bucket( 'mfail', RateLimit::ip(), 600 ) );
	}

	public function test_mslots_sixty_per_minute(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$params        = array(
			'day'  => '2026-11-17',
			'auth' => $this->token( $oid ),
		);
		for ( $i = 1; $i <= 60; $i++ ) {
			$this->assertSame( 200, $this->manage( 'GET', $ids[0], 'slots', $params )->get_status(), "istek $i" );
		}
		$res = $this->manage( 'GET', $ids[0], 'slots', $params );
		$this->assertSame( 429, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_rate_limited', self::err( $res ) );
	}
}
