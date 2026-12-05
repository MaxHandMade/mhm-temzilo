<?php
/**
 * Self-servis REST yetkisi (1.3.0, spec §3.2.6 yetki tablosu + yanıt sözleşmesi 0–1. sıra, §5.1 "F2 · yetki").
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\SelfService;

use MhmTemzilo\Front\OrderDisplay;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\SelfService\Token;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Support\RateLimit;
use MhmTemzilo\Tests\Support\SelfServiceFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class SelfServiceAccessTest extends TemziloTestCase {

	use SelfServiceFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_self_service();
	}

	public function tear_down(): void {
		remove_all_filters( 'salt' );
		$this->tear_down_self_service();
		parent::tear_down();
	}

	public function test_routes_registered(): void {
		$routes = rest_get_server()->get_routes();
		foreach ( array( 'link', 'slots', 'cancel', 'reschedule' ) as $a ) {
			$this->assertArrayHasKey( '/mhmtemzilo/v1/manage/(?P<id>\d+)/' . $a, $routes, $a );
		}
	}

	public function test_member_key_without_session_write_404(): void {
		$u             = self::factory()->user->create();
		[ $oid, $ids ] = $this->member_booking( $u );
		$key           = $this->order( $oid )->get_order_key();
		$res           = $this->cancel( $ids[0], array( 'key' => $key ) );
		$this->assertSame( 404, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_not_found', self::err( $res ) );
		$res = $this->cancel( $ids[0], array( 'auth' => $this->token( $oid ) ) );
		$this->assertSame( 404, $res->get_status(), 'üye siparişinde belirteç de yetki vermez' );
		$this->assertSame( 'confirmed', $this->row( $ids[0] )->status );
	}

	public function test_member_session_200(): void {
		$u             = self::factory()->user->create();
		[ $oid, $ids ] = $this->member_booking( $u );
		wp_set_current_user( $u );
		$res = $this->cancel( $ids[0] );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'cancelled', $this->row( $ids[0] )->status );
		unset( $oid );
	}

	public function test_other_member_404(): void {
		$u         = self::factory()->user->create();
		[ , $ids ] = $this->member_booking( $u );
		wp_set_current_user( self::factory()->user->create() );
		$res = $this->cancel( $ids[0] );
		$this->assertSame( 404, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_not_found', self::err( $res ) );
	}

	public function test_guest_key_cancel_404_but_link_202(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$key           = $this->order( $oid )->get_order_key();
		$res           = $this->cancel( $ids[0], array( 'key' => $key ) );
		$this->assertSame( 404, $res->get_status() );
		$res = $this->manage( 'POST', $ids[0], 'link', array( 'key' => $key ) );
		$this->assertSame( 202, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$this->assertArrayHasKey( 'message', $res->get_data() );
		$mail = $this->sent_of( 'mhmappt_customer_manage_link' );
		$this->assertCount( 1, $mail );
		$this->assertStringContainsString( 'mhmappt_auth=', $mail[0]['body'] );
	}

	public function test_member_order_link_404(): void {
		$u             = self::factory()->user->create();
		[ $oid, $ids ] = $this->member_booking( $u );
		$res           = $this->manage( 'POST', $ids[0], 'link', array( 'key' => $this->order( $oid )->get_order_key() ) );
		$this->assertSame( 404, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_not_found', self::err( $res ) );
		$this->assertSame( array(), $this->sent_of( 'mhmappt_customer_manage_link' ) );
	}

	public function test_guest_valid_auth_200(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$res           = $this->cancel( $ids[0], array( 'auth' => $this->token( $oid ) ) );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$data = $res->get_data();
		$this->assertSame( array( 'booking', 'message' ), array_keys( $data ) );
		$this->assertSame( $ids[0], $data['booking']['id'] );
		$this->assertSame( 'cancelled', $data['booking']['status'] );
		$this->assertSame( $this->seq( $ids[0] ), $data['booking']['sequence'] );
		$this->assertArrayHasKey( 'manage', $data['booking'] );
		$this->assertFalse( $data['booking']['manage']['cancel']['allowed'] );
		$flat = (string) wp_json_encode( $data );
		$this->assertStringNotContainsString( 'ayse@example.test', $flat, 'e-posta dönmez' );
		$this->assertStringNotContainsString( '5550000000', $flat, 'telefon dönmez' );
	}

	public function test_one_token_opens_both_then_dies_after_one_cancel(): void {
		[ $oid, $ids ] = $this->guest_booking( array( '2026-11-17T07:00:00Z', '2026-11-17T08:00:00Z' ) );
		$auth          = $this->token( $oid );
		$slots         = $this->manage(
			'GET',
			$ids[1],
			'slots',
			array(
				'day'  => '2026-11-17',
				'auth' => $auth,
			)
		);
		$this->assertSame( 200, $slots->get_status(), 'aynı belirteç ikinci randevuyu da açar' );
		$this->assertSame( 200, $this->cancel( $ids[0], array( 'auth' => $auth ) )->get_status() );
		$res = $this->cancel( $ids[1], array( 'auth' => $auth ) );
		$this->assertSame( 404, $res->get_status(), 'işlemden sonra belirteç ölür' );
		$this->assertSame( 'confirmed', $this->row( $ids[1] )->status );
	}

	public function test_every_not_found_cause_is_identical(): void {
		[ $oid, $ids ]  = $this->guest_booking();
		[ $oid2 ]       = $this->guest_booking( array( '2026-11-18T07:00:00Z' ) );
		$valid          = $this->token( $oid );
		$responses      = array();
		$responses['x'] = $this->cancel( $ids[0] ); // Belirteç yok.

		// Süresi geçmiş.
		$now = Clock::now();
		Clock::freeze( $now->modify( '-31 minutes' ) );
		$expired = $this->token( $oid );
		Clock::freeze( $now );
		$responses['expired'] = $this->cancel( $ids[0], array( 'auth' => $expired ) );

		// İmza bozuk (son karakter değişir, biçim aynı kalır).
		$raw                   = base64_decode( strtr( $valid, '-_', '+/' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- test.
		$raw                   = substr( $raw, 0, -1 ) . ( '0' === substr( $raw, -1 ) ? '1' : '0' );
		$responses['tampered'] = $this->cancel( $ids[0], array( 'auth' => rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- test.
		$responses['other']    = $this->cancel( $ids[0], array( 'auth' => $this->token( $oid2 ) ) );
		$responses['garbage']  = $this->cancel( $ids[0], array( 'auth' => 'not-a-token' ) );
		$responses['no_such']  = $this->cancel( 999999, array( 'auth' => $valid ) );

		// Başka anahtarla (başka sır) üretilmiş.
		add_filter( 'salt', static fn(): string => 'another-secret', 10, 0 );
		$foreign = $this->token( $oid );
		remove_all_filters( 'salt' );
		$responses['foreign_secret'] = $this->cancel( $ids[0], array( 'auth' => $foreign ) );

		// `sequence` değişmiş (başka bir yazma satırı ilerletti).
		ReservationRepository::recordOnce( $ids[0], 'test_bump', array(), array(), null, true );
		$responses['sequence'] = $this->cancel( $ids[0], array( 'auth' => $valid ) );

		// Siparişsiz (elle) randevu.
		$manual              = $this->rival( $this->bookable(), '2026-11-18T08:00:00Z' );
		$responses['manual'] = $this->cancel( $manual, array( 'auth' => $valid ) );

		$first = null;
		foreach ( $responses as $why => $res ) {
			$this->assertSame( 404, $res->get_status(), $why );
			$body    = $res->get_data();
			$first ??= $body;
			$this->assertSame( $first, $body, "{$why}: gövde birebir aynı" );
		}
		$this->assertSame( 'mhmtemzilo_not_found', $first['code'] );
		$this->assertSame( 'confirmed', $this->row( $ids[0] )->status );
	}

	public function test_ics_still_works_with_order_key(): void {
		$u             = self::factory()->user->create();
		[ $oid, $ids ] = $this->member_booking( $u );
		$r             = $this->row( $ids[0] );
		$this->assertNotNull( OrderDisplay::icsFor( $r->token, $this->order( $oid )->get_order_key() ), '.ics salt okuma: 1.2.1 davranışı' );
	}

	public function test_link_wrong_key_counts_mfail(): void {
		[ , $ids ] = $this->guest_booking();
		$ip        = RateLimit::ip();
		$this->assertSame( 0, self::bucket( 'mfail', $ip, 600 ) );
		$this->assertSame( 404, $this->manage( 'POST', $ids[0], 'link', array( 'key' => 'wc_order_WRONGkey1' ) )->get_status() );
		$this->assertSame( 404, $this->manage( 'POST', $ids[0], 'link', array( 'key' => '../bad key' ) )->get_status() );
		$this->assertSame( 2, self::bucket( 'mfail', $ip, 600 ) );
		$this->assertSame( array(), $this->sent_of( 'mhmappt_customer_manage_link' ) );
	}

	public function test_past_cutoff_after_ownership_409_with_reason(): void {
		[ $oid, $ids ] = $this->guest_booking();
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T08:00:00Z' ) ); // Kesim Pzt 07:00Z geçti.
		$res = $this->cancel( $ids[0], array( 'auth' => $this->token( $oid ) ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_not_allowed', self::err( $res ) );
		$this->assertSame( 'past_cutoff', $res->get_data()['data']['reason'] );
		$this->assertSame( 'confirmed', $this->row( $ids[0] )->status );
	}

	public function test_missing_expect_sequence_400_before_permission(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$res           = $this->manage( 'POST', $ids[0], 'cancel', array( 'auth' => $this->token( $oid ) ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'rest_missing_callback_param', self::err( $res ) );
		$res = $this->manage( 'POST', 999999, 'reschedule', array( 'start' => '2026-11-17T07:30:00Z' ) );
		$this->assertSame( 400, $res->get_status(), 'varlıktan bağımsız' );
		$this->assertSame( 'rest_missing_callback_param', self::err( $res ) );
		$this->assertSame( 0, self::bucket( 'mfail', RateLimit::ip(), 600 ), 'izin denetimi hiç çalışmadı' );
	}

	public function test_link_409_when_no_booking_allowed(): void {
		[ $oid, $ids ] = $this->guest_booking();
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T08:00:00Z' ) );
		$res = $this->manage( 'POST', $ids[0], 'link', array( 'key' => $this->order( $oid )->get_order_key() ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_not_allowed', self::err( $res ) );
		$this->assertSame( array(), $this->sent_of( 'mhmappt_customer_manage_link' ) );
	}

	public function test_link_when_email_disabled_returns_409_email_disabled(): void {
		[ $oid, $ids ]  = $this->guest_booking();
		$this->sent     = array();
		$email          = WC()->mailer()->get_emails()['Temzilo_Customer_Manage_Link'];
		$email->enabled = 'no';
		try {
			$res = $this->manage( 'POST', $ids[0], 'link', array( 'key' => $this->order( $oid )->get_order_key() ) );
		} finally {
			$email->enabled = 'yes';
		}
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_not_allowed', self::err( $res ) );
		$this->assertSame( 'email_disabled', $res->get_data()['data']['reason'] );
		$this->assertSame( array(), $this->sent, 'posta gitmez' );
	}

	public function test_link_token_in_mail_opens_writes(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$this->assertSame( 202, $this->manage( 'POST', $ids[0], 'link', array( 'key' => $this->order( $oid )->get_order_key() ) )->get_status() );
		$body = $this->sent_of( 'mhmappt_customer_manage_link' )[0]['body'];
		$this->assertSame( 1, preg_match( '/mhmappt_auth=([A-Za-z0-9_-]+)/', $body, $m ) );
		$this->assertSame( $oid, Token::orderIdOf( $m[1] ) );
		$this->assertSame( 200, $this->cancel( $ids[0], array( 'auth' => $m[1] ) )->get_status() );
	}

	public function test_post_auth_in_query_string_only_is_404(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$req           = new \WP_REST_Request( 'POST', '/mhmtemzilo/v1/manage/' . $ids[0] . '/cancel' );
		$req->set_query_params( array( 'auth' => $this->token( $oid ) ) );
		$req->set_body_params( array( 'expect_sequence' => $this->seq( $ids[0] ) ) );
		$res = rest_do_request( $req );
		$this->assertSame( 404, $res->get_status(), 'yazmada sorgu dizgesi belirteci yok sayılır' );
		$this->assertSame( 'confirmed', $this->row( $ids[0] )->status );
	}

	public function test_post_auth_in_json_body_200(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$req           = new \WP_REST_Request( 'POST', '/mhmtemzilo/v1/manage/' . $ids[0] . '/cancel' );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body(
			(string) wp_json_encode(
				array(
					'auth'            => $this->token( $oid ),
					'expect_sequence' => $this->seq( $ids[0] ),
				)
			)
		);
		$this->assertSame( 200, rest_do_request( $req )->get_status() );
	}

	public function test_link_mail_failure_has_own_message(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$boom          = static function () {
			throw new \RuntimeException( 'mail transport down' );
		};
		add_filter( 'woocommerce_email_recipient_mhmappt_customer_manage_link', $boom );
		try {
			$res = $this->manage( 'POST', $ids[0], 'link', array( 'key' => $this->order( $oid )->get_order_key() ) );
		} finally {
			remove_filter( 'woocommerce_email_recipient_mhmappt_customer_manage_link', $boom );
		}
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'mhmtemzilo_not_allowed', self::err( $res ) );
		$this->assertSame( 'email_failed', $res->get_data()['data']['reason'] );
		$this->assertSame( 'We could not send the email. Please contact the shop.', $res->get_data()['message'] );
	}
}
