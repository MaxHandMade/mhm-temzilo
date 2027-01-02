<?php
/**
 * Bildirim e-postaları (spec §7, §15.3, §15.11; kare 4): onay + yönetici "yeni randevu" sipariş başına bir kez, toplu;
 * iptal/havale süresi dolumu → müşteri iptal; supersede ve kart tutma dolumu sessiz; çakışma → yönetici; saat değişimi →
 * müşteri (yeni `.ics`).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Notify;

use MhmTemzilo\Lifecycle\PaymentListener;
use MhmTemzilo\Notify\Email\BookingEmail;
use MhmTemzilo\Notify\Emails;
use MhmTemzilo\Reservation\EventLog;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\MailFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\TestCardGateway;
use MhmTemzilo\Tests\Support\WcLogCapture;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class EmailsTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;
	use MailFixtures;
	use WcLogCapture;

	private const ADMIN = 'admin@example.org';

	/**
	 * `break_cancel_mark()`'ın bozduğu sorgu sayısı.
	 *
	 * @var int
	 */
	private int $broken_marks = 0;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
		$this->set_up_mail();
		update_option( 'admin_email', self::ADMIN );
	}

	public function tear_down(): void {
		BookingEmail::overrideTempDirForTesting( null );
		$this->tear_down_mail();
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	/**
	 * Tutulan satırı ödeme gibi onaylar.
	 *
	 * @param int $id Rezervasyon.
	 */
	private function confirm( int $id ): void {
		$this->assertTrue(
			ReservationRepository::setStatus(
				$id,
				'confirmed',
				'paid',
				array(
					'expect_status' => array( 'held' ),
					'reason'        => 'paid',
				)
			)
		);
	}

	/**
	 * Siparişsiz (yönetici elle) onaylı randevu.
	 *
	 * @param bool   $notify Müşteriye e-posta.
	 * @param string $slot   Dilim.
	 */
	private function manual( bool $notify, string $slot = '2026-11-17T07:00:00Z' ): int {
		return ReservationRepository::claim(
			array(
				'product_id'    => $this->bookable(),
				'product_name'  => 'Danışmanlık <b>özel</b>',
				'calendars'     => array( 1 ),
				'slots'         => array( new \DateTimeImmutable( $slot ) ),
				'duration'      => 30,
				'status'        => 'confirmed',
				'payment_state' => 'manual',
				'customer'      => array(
					'name'  => 'Ali <script>alert(1)</script>',
					'email' => 'ali@example.test',
					'phone' => '05550000000',
				),
				'location'      => 'Atölye & Moda',
				'notify'        => $notify,
			)
		)[0];
	}

	/**
	 * Satır içi stil sonrası HTML'deki bağlantı biçimi (`&` → `&amp;`).
	 *
	 * @param string $url Bağlantı.
	 */
	private static function html_url( string $url ): string {
		return str_replace( '&', '&amp;', $url );
	}

	/**
	 * R19: `.ics` geçici dosyası sitenin dosya sistemi yönteminden bağımsız yazılır (yerel WP_Filesystem_Direct); genel
	 * `$wp_filesystem` değişmez; dosya 0600 kipindedir.
	 */
	public function test_ics_attached_when_site_filesystem_method_is_not_direct_and_global_untouched(): void {
		$force_ftp                = static fn() => 'ftpext';
		add_filter( 'filesystem_method', $force_ftp );
		$saved                    = $GLOBALS['wp_filesystem'] ?? null;
		$sentinel                 = new \stdClass();
		$GLOBALS['wp_filesystem'] = $sentinel; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test: genel nesnenin değişmediğini sınar, geri yüklenir.
		$modes                    = array();
		$probe                    = static function ( $phpmailer ) use ( &$modes ): void {
			foreach ( $phpmailer->getAttachments() as $a ) {
				$modes[] = fileperms( (string) $a[0] ) & 0777;
			}
		};
		add_action( 'phpmailer_init', $probe, 1000 );
		try {
			[ , $ids ] = $this->booked_order( TestCardGateway::ID );
			$this->confirm( $ids[0] );
			$this->assertSame( $sentinel, $GLOBALS['wp_filesystem'], 'genel $wp_filesystem dokunulmadı' );
		} finally {
			remove_action( 'phpmailer_init', $probe, 1000 );
			remove_filter( 'filesystem_method', $force_ftp );
			$GLOBALS['wp_filesystem'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- geri yükleme.
		}
		$customer = $this->sent_of( 'mhmappt_customer_confirmed' );
		$this->assertCount( 1, $customer );
		$this->assertCount( 1, $customer[0]['ics'], 'FTP yöntemli sitede de takvim eki gider' );
		$this->assertStringContainsString( 'BEGIN:VCALENDAR', (string) reset( $customer[0]['ics'] ) );
		$this->assertNotEmpty( $modes );
		$this->assertSame( array( 0600 ), array_values( array_unique( $modes ) ), 'geçici dosya yalnız sahibine açık' );
	}

	/** R19: geçici dosya yazılamazsa e-posta eksiz gider ve WooCommerce günlüğüne yazılır. */
	public function test_ics_write_failure_is_logged_and_mail_still_sent(): void {
		BookingEmail::overrideTempDirForTesting( '/nonexistent-mhmtemzilo-' . wp_generate_password( 8, false ) . '/' );
		$logger = self::capture_wc_log();
		try {
			[ , $ids ] = $this->booked_order( TestCardGateway::ID );
			$this->confirm( $ids[0] );
		} finally {
			self::release_wc_log();
			BookingEmail::overrideTempDirForTesting( null );
		}
		$customer = $this->sent_of( 'mhmappt_customer_confirmed' );
		$this->assertCount( 1, $customer, 'e-posta yine gider' );
		$this->assertSame( array(), $customer[0]['ics'], 'ek yok' );
		$ours = array_values( array_filter( $logger->lines, static fn( array $l ): bool => 'mhm-temzilo' === ( $l['context']['source'] ?? null ) ) );
		$this->assertNotEmpty( $ours, 'günlük kaydı var' );
		$this->assertSame( 'error', $ours[0]['level'] );
		$this->assertStringContainsString( 'calendar attachment booking-' . $ids[0] . '.ics', $ours[0]['message'] );
	}

	/** Kısa yazımda (dosya oluştu ama eksik yazıldı) yarım dosya geçici dizinde bırakılmaz. */
	public function test_ics_short_write_removes_the_partial_file(): void {
		PartialWriteStream::$files   = array();
		PartialWriteStream::$created = 0;
		stream_wrapper_register( PartialWriteStream::SCHEME, PartialWriteStream::class );
		BookingEmail::overrideTempDirForTesting( PartialWriteStream::SCHEME . '://tmp/' );
		$logger = self::capture_wc_log();
		try {
			[ , $ids ] = $this->booked_order( TestCardGateway::ID );
			$this->confirm( $ids[0] );
		} finally {
			self::release_wc_log();
			BookingEmail::overrideTempDirForTesting( null );
			stream_wrapper_unregister( PartialWriteStream::SCHEME );
		}
		$customer = $this->sent_of( 'mhmappt_customer_confirmed' );
		$this->assertCount( 1, $customer, 'e-posta yine gider' );
		$this->assertSame( array(), $customer[0]['ics'], 'ek yok' );
		$this->assertGreaterThan( 0, PartialWriteStream::$created, 'yarım dosya gerçekten oluşturuldu' );
		$this->assertSame( array(), PartialWriteStream::$files, 'yarım dosya silindi' );
		$ours = array_values( array_filter( $logger->lines, static fn( array $l ): bool => 'mhm-temzilo' === ( $l['context']['source'] ?? null ) ) );
		$this->assertNotEmpty( $ours, 'günlük kaydı korunur' );
	}

	public function test_email_classes_registered_with_overridable_templates(): void {
		$emails = WC()->mailer()->get_emails();
		foreach ( Emails::CLASSES as $key => $class ) {
			$this->assertArrayHasKey( $key, $emails );
			$this->assertInstanceOf( $class, $emails[ $key ] );
			$this->assertInstanceOf( \WC_Email::class, $emails[ $key ] );
			$this->assertSame( trailingslashit( MHMTEMZILO_DIR ) . 'templates/', $emails[ $key ]->template_base );
			$this->assertStringStartsWith( 'emails/mhmtemzilo-', (string) $emails[ $key ]->template_html );
			$this->assertStringStartsWith( 'emails/plain/mhmtemzilo-', (string) $emails[ $key ]->template_plain );
			$this->assertFileExists( $emails[ $key ]->template_base . $emails[ $key ]->template_html );
			$this->assertFileExists( $emails[ $key ]->template_base . $emails[ $key ]->template_plain );
		}
	}

	public function test_confirmed_sends_customer_and_admin_once(): void {
		[ $oid, $ids ] = $this->booked_order( TestCardGateway::ID );
		$this->assertSame( array(), $this->sent, 'tutmada e-posta yok' );
		$this->confirm( $ids[0] );
		// İkinci tetik (yinelenen ödeme bildirimi / olay).
		do_action(
			'mhmtemzilo_reservation_status',
			$ids[0],
			'held',
			'confirmed',
			array(
				'notify'   => true,
				'reason'   => 'paid',
				'order_id' => $oid,
			)
		);
		PaymentListener::onPaid( $oid );

		$customer = $this->sent_of( 'mhmappt_customer_confirmed' );
		$admin    = $this->sent_of( 'mhmappt_admin_new' );
		$this->assertCount( 1, $customer, 'müşteri onayı bir kez' );
		$this->assertCount( 1, $admin, 'yönetici yeni randevu bir kez' );
		$this->assertSame( 'ayse@example.test', $customer[0]['to'], 'anlık kopya boşsa sipariş e-postası' );
		$this->assertSame( self::ADMIN, $admin[0]['to'] );
		$this->assertSame( array( $ids[0] ), array_map( 'intval', (array) $this->order( $oid )->get_meta( Emails::META_MAILED ) ) );

		// Kare 4 içeriği: tarih, saat aralığı, saat dilimi adı, yer, sipariş bağlantısı.
		$body = $customer[0]['body'];
		$this->assertStringContainsString( '10:00–10:30', $body );
		$this->assertStringContainsString( 'Europe/Istanbul', $body );
		$this->assertStringContainsString( 'GMT+3', $body );
		$this->assertStringContainsString( 'November 17, 2026', $body );
		$this->assertStringContainsString( self::html_url( $this->order( $oid )->get_checkout_order_received_url() ), $body );
		$this->assertStringContainsString( self::html_url( $this->order( $oid )->get_edit_order_url() ), $admin[0]['body'], 'yönetici: sipariş yönetimde aç' );

		$this->assertCount( 1, $customer[0]['ics'] );
		$ics = (string) reset( $customer[0]['ics'] );
		$this->assertStringContainsString( "METHOD:REQUEST\r\n", $ics );
		$this->assertStringContainsString( 'UID:' . $this->row( $ids[0] )->token . '@', $ics );
		$this->assertStringEndsWith( '.ics', (string) array_key_first( $customer[0]['ics'] ) );
		$this->assertCount( 1, $admin[0]['ics'], 'kare 4: yöneticiye de takvim dosyası' );

		$mock = tests_retrieve_phpmailer_instance();
		$this->assertNotFalse( $mock );
		$this->assertStringContainsString( 'text/calendar', (string) end( $mock->mock_sent )['body'], 'ek MIME türü' );
	}

	public function test_templates_escape_output(): void {
		$this->manual( true );
		$customer = $this->sent_of( 'mhmappt_customer_confirmed' );
		$admin    = $this->sent_of( 'mhmappt_admin_new' );
		$this->assertCount( 1, $customer );
		$this->assertStringNotContainsString( '<b>özel</b>', $customer[0]['body'] );
		$this->assertStringContainsString( '&lt;b&gt;özel&lt;/b&gt;', $customer[0]['body'] );
		$this->assertStringNotContainsString( '<script>', $admin[0]['body'] );
		$this->assertStringContainsString( 'Atölye &amp; Moda', $customer[0]['body'], 'kare 4: yer (anlık kopya)' );
	}

	public function test_plain_text_email(): void {
		WC()->mailer()->get_emails()['Temzilo_Customer_Confirmed']->email_type = 'plain';
		$this->manual( true );
		$customer = $this->sent_of( 'mhmappt_customer_confirmed' );
		$this->assertCount( 1, $customer );
		$this->assertStringNotContainsString( '<table', $customer[0]['body'] );
		$this->assertStringContainsString( '10:00–10:30', $customer[0]['body'] );
		WC()->mailer()->get_emails()['Temzilo_Customer_Confirmed']->email_type = 'html';
	}

	public function test_cod_confirmed_sends_mails(): void {
		[ $oid, $ids ] = $this->booked_order( 'cod', 'confirmed', 'on_site', null );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_confirmed' ) );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_admin_new' ) );
		$this->assertStringContainsString( 'UID:' . $this->row( $ids[0] )->token . '@', (string) reset( $this->sent_of( 'mhmappt_customer_confirmed' )[0]['ics'] ) );
		$this->assertNotEmpty( $this->order( $oid )->get_meta( Emails::META_MAILED ) );
	}

	public function test_manual_create_mails_only_when_notify(): void {
		$silent = $this->manual( false );
		$this->assertCount( 0, $this->sent_of( 'mhmappt_customer_confirmed' ), 'notify=false → müşteriye yok' );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_admin_new' ), 'yönetici yeni randevu her zaman' );
		$types = array_column( EventLog::for( $silent ), 'type' );
		$this->assertContains( 'mailed_confirmed', $types, 'bayrak olay tablosunda' );

		$this->sent = array();
		$this->manual( true, '2026-11-17T08:00:00Z' );
		$customer = $this->sent_of( 'mhmappt_customer_confirmed' );
		$this->assertCount( 1, $customer );
		$this->assertSame( 'ali@example.test', $customer[0]['to'] );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_admin_new' ) );

		// Aynı olay yeniden: bayrak tekrar göndermez.
		do_action(
			'mhmtemzilo_reservation_status',
			$silent,
			'',
			'confirmed',
			array(
				'notify'   => true,
				'reason'   => 'claim',
				'order_id' => null,
			)
		);
		$this->assertCount( 1, $this->sent_of( 'mhmappt_admin_new' ) );
	}

	public function test_multi_slot_order_one_aggregate_mail(): void {
		[ $oid, $ids ] = $this->booked_order( TestCardGateway::ID, 'held', 'pending', '+45 minutes', array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z' ) );
		$this->confirm( $ids[0] );
		$this->assertSame( array(), $this->sent, 'bir dilim hâlâ tutuluyor: henüz e-posta yok' );
		$this->confirm( $ids[1] );

		$customer = $this->sent_of( 'mhmappt_customer_confirmed' );
		$this->assertCount( 1, $customer, 'tek toplu müşteri e-postası' );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_admin_new' ), 'tek toplu yönetici e-postası' );
		$this->assertStringContainsString( '10:00–10:30', $customer[0]['body'] );
		$this->assertStringContainsString( '10:30–11:00', $customer[0]['body'] );
		$this->assertCount( 2, $customer[0]['ics'], 'her rezervasyon ayrı .ics (§15.11)' );
		$uids = array();
		foreach ( $customer[0]['ics'] as $ics ) {
			preg_match( '/UID:([0-9a-f]{32})@/', $ics, $m );
			$uids[] = $m[1] ?? '';
		}
		sort( $uids );
		$want = array( $this->row( $ids[0] )->token, $this->row( $ids[1] )->token );
		sort( $want );
		$this->assertSame( $want, $uids );
		$mailed = array_map( 'intval', (array) $this->order( $oid )->get_meta( Emails::META_MAILED ) );
		sort( $mailed );
		$this->assertSame( $ids, $mailed );
	}

	public function test_paid_via_listener_sends_once_for_multi_slot(): void {
		[ $oid ] = $this->booked_order( TestCardGateway::ID, 'held', 'pending', '+45 minutes', array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z' ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->order( $oid )->payment_complete();
		PaymentListener::onPaid( $oid );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_confirmed' ) );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_admin_new' ) );
	}

	public function test_order_cancel_sends_customer_cancelled_once_with_cancel_ics(): void {
		[ $oid, $ids ] = $this->booked_order( 'cod', 'confirmed', 'on_site', null, array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z' ) );
		$this->sent    = array();
		$this->order( $oid )->update_status( 'cancelled' );
		$cancelled = $this->sent_of( 'mhmappt_customer_cancelled' );
		$this->assertCount( 1, $cancelled, 'sipariş iptali tek toplu e-posta' );
		$this->assertSame( 'ayse@example.test', $cancelled[0]['to'] );
		$this->assertCount( 2, $cancelled[0]['ics'] );
		foreach ( $cancelled[0]['ics'] as $ics ) {
			$this->assertStringContainsString( "METHOD:CANCEL\r\n", $ics );
			$this->assertStringContainsString( "SEQUENCE:1\r\n", $ics );
		}
		$this->assertSame( 'cancelled', $this->row( $ids[0] )->status );
		PaymentListener::onCancelled( $oid );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_cancelled' ), 'yinelenen iptal yeniden göndermez' );
	}

	public function test_bank_expired_sends_customer_cancelled(): void {
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours' );
		$this->order( $oid )->update_status( 'on-hold' );
		Clock::freeze( new \DateTimeImmutable( '2026-11-17T06:01:00Z' ) );
		$this->run_expiry( $this->row( $ids[0] ) );
		$this->assertSame( 'cancelled', $this->order( $oid )->get_status(), 'kurgu: havale siparişi iptal' );

		$cancelled = $this->sent_of( 'mhmappt_customer_cancelled' );
		$this->assertCount( 1, $cancelled, 'bank_expired → müşteri iptal, sipariş iptali ikinci kez göndermez' );
		$this->assertSame( 'ayse@example.test', $cancelled[0]['to'] );
		$this->assertStringContainsString( "METHOD:CANCEL\r\n", (string) reset( $cancelled[0]['ics'] ) );
		$this->assertCount( 0, $this->sent_of( 'mhmappt_customer_confirmed' ) );
	}

	public function test_lazily_expired_bank_hold_sends_customer_cancelled(): void {
		[ $oid, $ids, $pid ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours' );
		$this->order( $oid )->update_status( 'on-hold' );
		Clock::freeze( new \DateTimeImmutable( '2026-11-17T06:01:00Z' ) );
		$this->rival( $pid ); // Tembel süre dolumu (iş koşmadı).
		$this->assertSame( 'expired', $this->row( $ids[0] )->status );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_cancelled' ), 'havale son tarihi geçti: aynı iş olayı' );
	}

	public function test_card_hold_expired_sends_no_mail(): void {
		[ , $ids, $pid ] = $this->booked_order( TestCardGateway::ID );
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T06:46:00Z' ) );
		$this->run_expiry( $this->row( $ids[0] ) );
		$this->assertSame( 'expired', $this->row( $ids[0] )->status );
		$this->rival( $pid, '2026-11-17T07:30:00Z' );
		$this->assertCount( 0, $this->sent_of( 'mhmappt_customer_cancelled' ) );
		$this->assertCount( 0, $this->sent_of( 'mhmappt_customer_confirmed' ) );

		// Kartın `on-hold` (PayTR yetkilendirme) tutması da sessiz düşer.
		[ $oid2, $ids2 ] = $this->booked_order( TestCardGateway::ID, 'held', 'pending', '+45 minutes', array( '2026-11-18T07:00:00Z' ) );
		$this->order( $oid2 )->update_status( 'on-hold' );
		Clock::freeze( new \DateTimeImmutable( '2026-11-17T06:50:00Z' ) );
		$this->run_expiry( $this->row( $ids2[0] ) );
		$this->assertSame( 'expired', $this->row( $ids2[0] )->status );
		$this->assertCount( 0, $this->sent_of( 'mhmappt_customer_cancelled' ) );
	}

	public function test_cancel_then_reconfirm_ics_sequence_strictly_increases(): void {
		// I1: havale son tarihi → CANCEL (SEQUENCE n) → geç ödeme → reclaim → onay REQUEST aynı UID, SEQUENCE > n.
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours' );
		$this->order( $oid )->update_status( 'on-hold' );
		Clock::freeze( new \DateTimeImmutable( '2026-11-17T06:01:00Z' ) );
		$this->run_expiry( $this->row( $ids[0] ) );
		$cancel = (string) reset( $this->sent_of( 'mhmappt_customer_cancelled' )[0]['ics'] );
		$this->assertSame( 1, preg_match( '/\r\nSEQUENCE:(\d+)\r\n/', $cancel, $c ) );
		$this->assertSame( (int) $c[1], $this->row( $ids[0] )->sequence, 'iptal sürümü kalıcı' );

		$this->order( $oid )->update_status( 'processing' ); // Geç gelen havale elle onaylandı.
		$this->assertSame( 'confirmed', $this->row( $ids[0] )->status, 'kurgu: saat boştu, yeniden alındı' );
		$confirmed = $this->sent_of( 'mhmappt_customer_confirmed' );
		$this->assertCount( 1, $confirmed );
		$request = (string) reset( $confirmed[0]['ics'] );
		$this->assertStringContainsString( "METHOD:REQUEST\r\n", $request );
		$this->assertSame( 1, preg_match( '/\r\nSEQUENCE:(\d+)\r\n/', $request, $q ) );
		$this->assertGreaterThan( (int) $c[1], (int) $q[1], 'aynı UID için REQUEST, önceki CANCEL\'dan kesin büyük SEQUENCE' );
		$uid = 'UID:' . $this->row( $ids[0] )->token . '@';
		$this->assertStringContainsString( $uid, $cancel );
		$this->assertStringContainsString( $uid, $request );
	}

	public function test_second_cancel_after_reconfirm_gets_higher_sequence(): void {
		// Yeniden inceleme: CANCEL(n) → geç ödeme reclaim → REQUEST(>n) → yönetici iptali → ikinci CANCEL (> REQUEST).
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours' );
		$this->order( $oid )->update_status( 'on-hold' );
		Clock::freeze( new \DateTimeImmutable( '2026-11-17T06:01:00Z' ) );
		$this->run_expiry( $this->row( $ids[0] ) );
		$this->order( $oid )->update_status( 'processing' );
		$this->assertSame( 'confirmed', $this->row( $ids[0] )->status, 'kurgu: yeniden alındı' );
		$this->order( $oid )->update_status( 'cancelled' );
		$this->assertSame( 'cancelled', $this->row( $ids[0] )->status );

		$seq     = static function ( array $mail ): int {
			preg_match( '/\r\nSEQUENCE:(\d+)\r\n/', (string) reset( $mail['ics'] ), $m );
			return (int) ( $m[1] ?? -1 );
		};
		$cancels = $this->sent_of( 'mhmappt_customer_cancelled' );
		$this->assertCount( 2, $cancels, 'her etkinlik döngüsü kendi CANCEL\'ını alır' );
		$request = $this->sent_of( 'mhmappt_customer_confirmed' );
		$this->assertCount( 1, $request );
		$this->assertStringContainsString( "METHOD:CANCEL\r\n", (string) reset( $cancels[1]['ics'] ) );
		$this->assertGreaterThan( $seq( $cancels[0] ), $seq( $request[0] ) );
		$this->assertGreaterThan( $seq( $request[0] ), $seq( $cancels[1] ), 'ikinci CANCEL, REQUEST\'ten kesin büyük' );
		$this->assertSame( $seq( $cancels[1] ), $this->row( $ids[0] )->sequence, 'kalıcı' );

		// Aynı döngüde yinelenen olay: üçüncü CANCEL yok.
		do_action(
			'mhmtemzilo_reservation_status',
			$ids[0],
			'confirmed',
			'cancelled',
			array(
				'notify'   => true,
				'reason'   => 'order',
				'order_id' => $oid,
			)
		);
		PaymentListener::onCancelled( $oid );
		$this->assertCount( 2, $this->sent_of( 'mhmappt_customer_cancelled' ) );
	}

	public function test_manual_without_notify_gets_no_customer_reminder_reschedule_or_cancel(): void {
		// I2: "e-posta gönderme" ile elle eklenen randevu: tercih alma olayında kalıcı; yalnız yönetici e-postaları gider.
		$id = $this->manual( false );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_admin_new' ) );
		$this->assertSame( array(), $this->reminder_jobs( $id ), 'müşteri hatırlatması kurulmaz' );
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T07:00:00Z' ) );
		\MhmTemzilo\Notify\Reminders::run( $id, 0 ); // İş yine de koşsa.
		$this->assertTrue( ReservationRepository::reschedule( $id, new \DateTimeImmutable( '2026-11-17T08:30:00Z' ), true, true ) );
		$this->assertTrue( ReservationRepository::release( $id, 'cancelled' ) ); // Bağlam notify varsayılanı true.
		$this->assertCount( 0, $this->sent_of( 'mhmappt_customer_reminder' ) );
		$this->assertCount( 0, $this->sent_of( 'mhmappt_customer_rescheduled' ) );
		$this->assertCount( 0, $this->sent_of( 'mhmappt_customer_cancelled' ) );
		$this->assertCount( 0, $this->sent_of( 'mhmappt_customer_confirmed' ) );
	}

	public function test_held_row_reschedule_sends_no_customer_mail(): void {
		// I3: onaylanmamış satıra REQUEST `.ics` gitmez (tutma sessizce dolarsa takvimde hayalet randevu kalırdı).
		[ , $ids ] = $this->booked_order( TestCardGateway::ID );
		$this->assertTrue( ReservationRepository::reschedule( $ids[0], new \DateTimeImmutable( '2026-11-17T08:00:00Z' ), true, true ) );
		$this->assertCount( 0, $this->sent_of( 'mhmappt_customer_rescheduled' ) );
		$this->assertSame( array(), $this->sent );
	}

	public function test_card_on_hold_lazy_expired_sends_no_cancel_mail(): void {
		// M6: kart `on-hold` (PayTR yetkilendirme) → `awaiting_transfer`; tembel dolum `lazy_expired`. Yalnız ödeme yöntemi
		// denetimi bunu havaleden ayırır.
		[ $oid, $ids, $pid ] = $this->booked_order( TestCardGateway::ID );
		$this->order( $oid )->update_status( 'on-hold' );
		$this->assertSame( 'awaiting_transfer', $this->row( $ids[0] )->paymentState, 'kurgu' );
		Clock::freeze( new \DateTimeImmutable( '2026-11-17T06:01:00Z' ) );
		$this->rival( $pid ); // Aynı dilim: tembel süre dolumu.
		$this->assertSame( 'expired', $this->row( $ids[0] )->status );
		$reasons = array_column( array_column( EventLog::for( $ids[0] ), 'data' ), 'reason' );
		$this->assertContains( 'lazy_expired', $reasons, 'kurgu: tembel yol' );
		$this->assertCount( 0, $this->sent_of( 'mhmappt_customer_cancelled' ) );
	}

	public function test_superseded_sends_no_mail(): void {
		$session   = md5( 'oturum-a' );
		[ , $a ]   = $this->booked_order( TestCardGateway::ID, 'held', 'pending', '+45 minutes', array( '2026-11-17T07:00:00Z' ), $session );
		[ $b_oid ] = $this->booked_order( TestCardGateway::ID, 'held', 'pending', '+45 minutes', array( '2026-11-17T07:00:00Z' ), $session );
		$this->assertSame( 'superseded', $this->row( $a[0] )->status );
		ReservationRepository::replaceForOrder(
			$b_oid,
			array(
				'product_id' => $this->bookable(),
				'calendars'  => array( 1 ),
				'slots'      => array( new \DateTimeImmutable( '2026-11-17T08:00:00Z' ) ),
				'duration'   => 30,
				'status'     => 'held',
			)
		);
		$this->assertSame( array(), $this->sent, 'supersede ve yeniden gönderim sessiz' );
	}

	public function test_conflict_mail_to_admin(): void {
		[ $oid, $ids, $pid ] = $this->booked_order( TestCardGateway::ID );
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T07:00:00Z' ) );
		$this->run_expiry( $this->row( $ids[0] ) );
		$this->rival( $pid );
		$this->sent = array();

		$this->order( $oid )->update_status( 'processing' );
		PaymentListener::onPaid( $oid ); // Yinelenen bildirim: yeni çakışma yok.

		$this->assertSame( 'conflict', $this->row( $ids[0] )->status );
		$conflict = $this->sent_of( 'mhmappt_admin_conflict' );
		$this->assertCount( 1, $conflict );
		$this->assertSame( self::ADMIN, $conflict[0]['to'] );
		$this->assertStringContainsString( (string) $this->order( $oid )->get_order_number(), $conflict[0]['subject'] );
		$this->assertStringContainsString( '10:00–10:30', $conflict[0]['body'] );
		$this->assertStringContainsString( self::html_url( $this->order( $oid )->get_edit_order_url() ), $conflict[0]['body'] );
		$this->assertCount( 0, $this->sent_of( 'mhmappt_customer_confirmed' ), 'çakışmada müşteriye onay gitmez' );
	}

	public function test_rescheduled_mail_and_reminder_moved(): void {
		[ , $ids ] = $this->booked_order( 'cod', 'confirmed', 'on_site', null );
		$this->assertSame( 0, $this->reminder_jobs( $ids[0] )[0]['args']['sequence'] );
		$this->sent = array();

		$this->assertTrue( ReservationRepository::reschedule( $ids[0], new \DateTimeImmutable( '2026-11-18T08:00:00Z' ), true, true ) );
		$mail = $this->sent_of( 'mhmappt_customer_rescheduled' );
		$this->assertCount( 1, $mail );
		$this->assertSame( 'ayse@example.test', $mail[0]['to'] );
		$this->assertStringContainsString( '11:00–11:30', $mail[0]['body'] );
		$ics = (string) reset( $mail[0]['ics'] );
		$this->assertStringContainsString( "METHOD:REQUEST\r\n", $ics );
		$this->assertStringContainsString( "SEQUENCE:1\r\n", $ics );
		$this->assertStringContainsString( "DTSTART:20261118T080000Z\r\n", $ics );

		$jobs = $this->reminder_jobs( $ids[0] );
		$this->assertCount( 1, $jobs, 'eski hatırlatma kaldırıldı, yenisi kuruldu' );
		$this->assertSame( 1, $jobs[0]['args']['sequence'] );
		$this->assertSame( ( new \DateTimeImmutable( '2026-11-17T08:00:00Z' ) )->getTimestamp(), $jobs[0]['ts'] );

		// notify=false: e-posta yok, hatırlatma yine taşınır.
		$this->assertTrue( ReservationRepository::reschedule( $ids[0], new \DateTimeImmutable( '2026-11-18T08:30:00Z' ), false, false ) );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_rescheduled' ) );
		$this->assertSame( 2, $this->reminder_jobs( $ids[0] )[0]['args']['sequence'] );
	}

	/**
	 * (Final review F6 / T11 M5) Tam iade çok dilimli siparişte dilim başına değil, sipariş başına TEK iptal e-postası
	 * gönderir (her rezervasyon kendi CANCEL `.ics`'iyle); iade tek işlemde yazılır.
	 */
	public function test_full_refund_sends_one_cancel_mail_per_order(): void {
		[ $oid, $ids ] = $this->booked_order( TestCardGateway::ID, 'confirmed', 'paid', null, array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z', '2026-11-17T08:00:00Z' ) );
		$this->sent    = array();

		PaymentListener::onFullyRefunded( $oid );

		$cancelled = $this->sent_of( 'mhmappt_customer_cancelled' );
		$this->assertCount( 1, $cancelled, 'tek toplu iptal e-postası' );
		$this->assertCount( 3, $cancelled[0]['ics'] );
		foreach ( $ids as $id ) {
			$this->assertSame( 'cancelled', $this->row( $id )->status );
			$this->assertSame( 'refunded', $this->row( $id )->paymentState );
		}
		PaymentListener::onFullyRefunded( $oid );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_cancelled' ), 'yinelenen iade yeniden göndermez' );
	}

	/**
	 * Bir rezervasyonun `mailed_cancelled` işaretini yazan sorguyu bozar.
	 *
	 * @param int $id    Rezervasyon.
	 * @param int $times Kaç kez bozulsun.
	 * @return \Closure Süzgeç (çağıran kaldırır); bozma sayısı `$broken_marks`'ta.
	 */
	private function break_cancel_mark( int $id, int $times ): \Closure {
		$this->broken_marks = 0;

		$break = function ( $sql ) use ( $id, $times ) {
			if ( $this->broken_marks < $times && preg_match( '/^\s*INSERT INTO\s+\S*mhmappt_events\b.*VALUES \(' . $id . ", 'mailed_cancelled'/s", (string) $sql ) ) {
				++$this->broken_marks;
				return 'INSERT INTO mhmappt_no_such_table VALUES (1)';
			}
			return $sql;
		};
		add_filter( 'query', $break );
		return $break;
	}

	/**
	 * Gönderilen iptal e-postalarında her rezervasyonun kaç kez yer aldığı (`.ics` UID'inden).
	 *
	 * @param list<int> $ids Rezervasyonlar.
	 * @return array<int,int>
	 */
	private function cancel_counts( array $ids ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$all = '';
		foreach ( $this->sent_of( 'mhmappt_customer_cancelled' ) as $mail ) {
			$all .= implode( '', $mail['ics'] );
		}
		$counts = array();
		foreach ( $ids as $id ) {
			$counts[ $id ] = substr_count( $all, 'UID:' . $this->row( $id )->token . '@' );
		}
		return $counts;
	}

	/**
	 * Çok satırlı iptalde bir satırın işareti geçici bir veritabanı hatasıyla yazılamazsa: daha önce işaretlenen satırlar
	 * e-postasız kalmaz, hata veren satır kendi olayında yeniden denenir; her randevu tam bir kez bildirilir.
	 *
	 * @dataProvider provide_row_positions
	 * @param int $broken Hata veren satırın sırası.
	 */
	public function test_cancel_mail_survives_a_passing_db_error_on_one_row( int $broken ): void {
		[ $oid, $ids ] = $this->booked_order( TestCardGateway::ID, 'confirmed', 'paid', null, array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z', '2026-11-17T08:00:00Z' ) );
		$this->sent    = array();
		$break         = $this->break_cancel_mark( $ids[ $broken ], 1 );
		$this->order( $oid )->update_status( 'cancelled' );
		remove_filter( 'query', $break );

		$this->assertSame( 1, $this->broken_marks, 'kurgu: hata gerçekten oluştu' );
		$this->assertSame( array_fill_keys( $ids, 1 ), $this->cancel_counts( $ids ), 'her randevu tam bir kez bildirilir' );
	}

	/**
	 * Hata veren satırın siparişteki sırası.
	 *
	 * @return array<string,array{int}>
	 */
	public static function provide_row_positions(): array {
		return array(
			'ilk'  => array( 0 ),
			'orta' => array( 1 ),
			'son'  => array( 2 ),
		);
	}

	/**
	 * Hata kalıcıysa yalnız o satır bildirilemez (günlüğe yazılır); ötekilerin e-postası yine gider, bir kez.
	 */
	public function test_cancel_mail_reports_the_other_rows_when_one_row_keeps_failing(): void {
		[ $oid, $ids ] = $this->booked_order( TestCardGateway::ID, 'confirmed', 'paid', null, array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z', '2026-11-17T08:00:00Z' ) );
		$this->sent    = array();
		$break         = $this->break_cancel_mark( $ids[1], PHP_INT_MAX );
		$logger        = self::capture_wc_log();
		try {
			$this->order( $oid )->update_status( 'cancelled' );
		} finally {
			self::release_wc_log();
			remove_filter( 'query', $break );
		}

		$this->assertGreaterThan( 0, $this->broken_marks, 'kurgu: hata gerçekten oluştu' );
		$this->assertSame(
			array(
				$ids[0] => 1,
				$ids[1] => 0,
				$ids[2] => 1,
			),
			$this->cancel_counts( $ids )
		);
		$this->assertStringContainsString( 'temzilo notify cancelled #' . $ids[1], implode( "\n", array_column( $logger->lines, 'message' ) ) );
		$this->assertSame( 'cancelled', $this->row( $ids[1] )->status, 'iptalin kendisi etkilenmez' );
	}

	/**
	 * Sipariş bir an okunamazsa satırlar "bildirildi" diye işaretlenip e-postasız kalmaz: sonraki satırın olayı hepsini
	 * tek e-postada bildirir.
	 */
	public function test_cancel_mail_survives_a_passing_error_while_loading_the_order(): void {
		[ $oid, $ids ] = $this->booked_order( TestCardGateway::ID, 'confirmed', 'paid', null, array( '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z', '2026-11-17T08:00:00Z' ) );
		$this->sent    = array();
		$thrown        = 0;
		$break         = static function ( $name ) use ( &$thrown ) {
			$callers = array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ), 'function' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- yalnız iptal e-postasının sipariş okuması bozulur.
			if ( 0 === $thrown && in_array( 'orderOf', $callers, true ) ) {
				++$thrown;
				throw new \Error( 'sipariş okunamadı' );
			}
			return $name;
		};
		add_filter( 'woocommerce_order_class', $break );
		$this->order( $oid )->update_status( 'cancelled' );
		remove_filter( 'woocommerce_order_class', $break );

		$this->assertSame( 1, $thrown, 'kurgu: hata gerçekten oluştu' );
		$this->assertSame( array_fill_keys( $ids, 1 ), $this->cancel_counts( $ids ) );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_cancelled' ), 'tek toplu e-posta' );
	}

	/**
	 * (Final review F14) Bildirimli iptalde de sequence iptal başına YALNIZ bir artar (iptal işleminde; e-posta ikinci
	 * kez artırmaz) ve CANCEL `.ics` o sürümü taşır.
	 */
	public function test_notified_cancel_bumps_sequence_once(): void {
		[ , $ids ]  = $this->booked_order( 'cod', 'confirmed', 'on_site', null );
		$this->sent = array();
		$before     = $this->row( $ids[0] )->sequence;
		$this->assertTrue( ReservationRepository::release( $ids[0], 'cancelled', array( 'reason' => 'admin' ) ) );
		$this->assertSame( $before + 1, $this->row( $ids[0] )->sequence );
		$ics = (string) reset( $this->sent_of( 'mhmappt_customer_cancelled' )[0]['ics'] );
		$this->assertStringContainsString( "\r\nSEQUENCE:" . ( $before + 1 ) . "\r\n", $ics );
	}
}

/**
 * Test akış sarmalayıcısı: dosya oluşur ama yazım hep yarım kalır (kısa yazım). Yolları `$files` içinde izler;
 * `unlink()` ile silinenler listeden düşer.
 *
 * phpcs:disable Generic.Files.OneObjectStructurePerFile, WordPress.NamingConventions.ValidVariableName, WordPress.WP.AlternativeFunctions
 */
final class PartialWriteStream {
	public const SCHEME = 'mhmtemzilotest';

	/**
	 * Var olan yarım dosyalar.
	 *
	 * @var array<string,true>
	 */
	public static array $files = array();

	/**
	 * Oluşturulan dosya sayısı.
	 *
	 * @var int
	 */
	public static int $created = 0;

	/**
	 * Akış bağlamı (PHP doldurur).
	 *
	 * @var resource|null
	 */
	public $context;

	private string $path = '';

	/**
	 * Açar (oluşturur).
	 *
	 * @param string $path Yol.
	 * @param string $mode Kip.
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- akış arayüzü imzası.
	public function stream_open( string $path, string $mode ): bool {
		$this->path           = $path;
		self::$files[ $path ] = true;
		++self::$created;
		return true;
	}

	/**
	 * Yazım hep yarım kalır.
	 *
	 * @param string $data Veri.
	 */
	public function stream_write( string $data ): int {
		return intdiv( strlen( $data ), 2 );
	}

	public function stream_close(): void {}

	/**
	 * Siler.
	 *
	 * @param string $path Yol.
	 */
	public function unlink( string $path ): bool {
		unset( self::$files[ $path ] );
		return true;
	}

	/**
	 * Varlık sorgusu.
	 *
	 * @param string $path  Yol.
	 * @param int    $flags Bayraklar.
	 * @return array<string,int>|false
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- akış arayüzü imzası.
	public function url_stat( string $path, int $flags ) {
		return isset( self::$files[ $path ] ) ? array(
			'mode' => 0100600,
			'size' => 1,
		) : false;
	}
}
