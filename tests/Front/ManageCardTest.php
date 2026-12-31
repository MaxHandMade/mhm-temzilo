<?php
/**
 * Randevu kartının "yönet" parçası (1.3.0 Task 13, spec §3.2.5, §3.2.6 "Belirteçli dönüş").
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Front;

use MhmTemzilo\Front\OrderDisplay;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\SelfServiceFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\WcLogCapture;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class ManageCardTest extends TemziloTestCase {

	use SelfServiceFixtures;
	use WcLogCapture;

	private const CONTACT = 'Changes are no longer possible online. Please contact the shop.';

	/**
	 * `$_GET` yedeği.
	 *
	 * @var array<string,mixed>
	 */
	private array $get_backup = array();

	public function set_up(): void {
		parent::set_up();
		$this->set_up_self_service();
		$this->get_backup = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test: yedek.
		$this->set_auth( '' );
		update_option( 'woocommerce_email_from_address', 'shop@example.test' );
		wp_dequeue_script( 'mhmtemzilo-manage' );
		wp_deregister_script( 'mhmtemzilo-manage' );
	}

	public function tear_down(): void {
		$_GET = $this->get_backup;
		$this->set_auth( '' );
		wp_set_current_user( 0 );
		$this->tear_down_self_service();
		parent::tear_down();
	}

	/**
	 * İstekteki `mhmappt_auth` sorgu değişkeni.
	 *
	 * @param string $value Değer ('' = yok).
	 */
	private function set_auth( string $value ): void {
		set_query_var( OrderDisplay::AUTH_VAR, $value );
	}

	/**
	 * Kartın tüm çıktısı (kart + yönet parçası).
	 *
	 * @param int $order_id Sipariş.
	 */
	private function page( int $order_id ): string {
		ob_start();
		OrderDisplay::render( $this->order( $order_id ) );
		return (string) ob_get_clean();
	}

	/**
	 * Yalnız yönet parçası (kart `</section>`ından sonrası).
	 *
	 * @param int $order_id Sipariş.
	 */
	private function manage_html( int $order_id ): string {
		$html = $this->page( $order_id );
		$pos  = strrpos( $html, '</section>' );
		return false === $pos ? '' : trim( substr( $html, $pos + strlen( '</section>' ) ) );
	}

	public function test_disabled_prints_nothing(): void {
		Rules::save( array( 'selfServiceOn' => false ) );
		[ $oid ] = $this->guest_booking();
		$html    = $this->page( $oid );
		$this->assertStringContainsString( 'mhmtemzilo-appointment__card', $html );
		$css = implode( ' ', (array) wp_styles()->get_data( OrderDisplay::STYLE_HANDLE, 'after' ) );
		$this->assertStringNotContainsString( 'mhmtemzilo-manage', $css, 'kart CSS değişmedi: yönet kuralları ayrı stil dosyasında' );
		$this->assertStringEndsWith( "</section>\n", $html, '1.2.1 ile bayt eşit: karttan sonra hiçbir şey' );
		$this->assertStringNotContainsString( 'mhmtemzilo-manage', $html );
		$this->assertStringNotContainsString( 'noscript', $html );
		$this->assertFalse( wp_script_is( 'mhmtemzilo-manage', 'enqueued' ) );
	}

	public function test_member_session_shows_buttons_and_deadline(): void {
		$u       = self::factory()->user->create();
		[ $oid ] = $this->member_booking( $u );
		wp_set_current_user( $u );
		$html = $this->manage_html( $oid );
		$this->assertStringContainsString( 'data-mode="manage"', $html );
		$this->assertStringContainsString( 'data-actions="[&quot;cancel&quot;,&quot;reschedule&quot;]"', $html );
		$this->assertStringContainsString( 'You can change or cancel this appointment until November 16, 2026, 10:00.', $html );
		$this->assertStringContainsString( 'data-sequence="', $html );
		$this->assertStringContainsString( 'data-nonce="' . wp_create_nonce( 'wp_rest' ) . '"', $html );
		$this->assertStringNotContainsString( 'data-auth="', $html, 'üyede belirteç yok' );
		$this->assertStringNotContainsString( 'data-key=', $html, 'üyede sipariş anahtarı hiç yok' );
		$this->assertStringContainsString( '<noscript>', $html );
		$this->assertStringContainsString( self::CONTACT, $html );
	}

	public function test_fallback_sentence_follows_allowed_actions(): void {
		$u       = self::factory()->user->create();
		[ $oid ] = $this->member_booking( $u );
		wp_set_current_user( $u );
		Rules::save( array( 'selfCancelOn' => false ) );
		$html = $this->manage_html( $oid );
		$this->assertStringContainsString( 'data-actions="[&quot;reschedule&quot;]"', $html );
		$this->assertStringContainsString( 'You can change the time of this appointment until November 16, 2026, 10:00.', $html );
		$this->assertStringNotContainsString( 'change or cancel', $html );
	}

	public function test_guest_without_auth_shows_send_link(): void {
		[ $oid ] = $this->guest_booking();
		$html    = $this->manage_html( $oid );
		$this->assertStringContainsString( 'data-mode="link"', $html );
		$this->assertStringContainsString( 'data-key="' . esc_attr( $this->order( $oid )->get_order_key() ) . '"', $html );
		$this->assertStringContainsString( 'You can change or cancel this appointment until November 16, 2026, 10:00.', $html );
		$this->assertStringNotContainsString( 'data-auth="', $html );
		$this->assertStringNotContainsString( 'mhmtemzilo-manage__notice', $html, 'süresi dolmuş bildirimi yok' );
	}

	public function test_guest_with_valid_auth_shows_buttons(): void {
		[ $oid ] = $this->guest_booking();
		$token   = $this->token( $oid );
		$this->set_auth( $token );
		$html = $this->manage_html( $oid );
		$this->assertStringContainsString( 'data-mode="manage"', $html );
		$this->assertStringContainsString( 'data-auth="' . $token . '"', $html );
		$this->assertStringContainsString( 'data-actions="[&quot;cancel&quot;,&quot;reschedule&quot;]"', $html );
		$this->assertStringNotContainsString( 'data-nonce=', $html, 'misafirde nonce yok' );
		$this->assertStringContainsString( 'data-key="' . esc_attr( $this->order( $oid )->get_order_key() ) . '"', $html, 'oturum ortasında dolarsa yeni bağlantı istenebilsin' );
		$this->assertTrue( wp_script_is( 'mhmtemzilo-manage', 'enqueued' ) );
	}

	public function test_past_cutoff_shows_contact_shop(): void {
		[ $oid ] = $this->guest_booking();
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T08:00:00Z' ) ); // Kesim (Pzt 07:00Z) geçti.
		$html = $this->manage_html( $oid );
		$this->assertStringContainsString( self::CONTACT, $html );
		$this->assertStringContainsString( 'href="mailto:shop@example.test"', $html );
		$this->assertStringContainsString( 'Contact the shop', $html );
		$this->assertStringNotContainsString( 'data-mode=', $html );
		$this->assertFalse( wp_script_is( 'mhmtemzilo-manage', 'enqueued' ), 'eylem yok: betik yok' );
	}

	public function test_email_disabled_guest_shows_contact_shop(): void {
		[ $oid ] = $this->guest_booking();
		$email   = WC()->mailer()->get_emails()['Temzilo_Customer_Manage_Link'];

		$email->enabled = 'no';
		try {
			$html = $this->manage_html( $oid );
		} finally {
			$email->enabled = 'yes';
		}
		$this->assertStringContainsString( self::CONTACT, $html );
		$this->assertStringNotContainsString( 'data-mode=', $html );
		$this->assertFalse( wp_script_is( 'mhmtemzilo-manage', 'enqueued' ) );
	}

	public function test_member_key_url_without_session_shows_no_buttons(): void {
		$u           = self::factory()->user->create();
		[ $oid ]     = $this->member_booking( $u );
		$_GET['key'] = $this->order( $oid )->get_order_key();
		$this->set_auth( $this->token( $oid ) );
		$this->assertSame( '', $this->manage_html( $oid ), 'oturum yok: ne düğme ne bağlantı isteği' );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( '', $this->manage_html( $oid ), 'başka üye de aynı' );
		$this->assertFalse( wp_script_is( 'mhmtemzilo-manage', 'enqueued' ) );
	}

	public function test_expired_token_page_shows_neutral_notice_and_link_button(): void {
		[ $oid ] = $this->guest_booking();
		$token   = $this->token( $oid );
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T06:31:00Z' ) ); // 30 dk geçti, kesim (07:00Z) değil.
		$this->set_auth( $token );
		$html = $this->manage_html( $oid );
		$this->assertStringContainsString( 'This link has expired or is not valid. Request a new one.', $html );
		$this->assertStringContainsString( 'data-mode="link"', $html );
		$this->assertStringContainsString( 'data-expired="1"', $html );
		$this->assertStringNotContainsString( 'data-auth="', $html, 'geçersiz belirteç istemciye verilmez' );
		$this->assertStringContainsString( 'You can change or cancel this appointment until', $html );
	}

	public function test_referrer_policy_header_with_auth(): void {
		$wp             = new \WP();
		$wp->query_vars = array( OrderDisplay::AUTH_VAR => 'abc' );
		$this->assertTrue( OrderDisplay::sendsNoReferrer( $wp ) );
		$wp->query_vars = array( OrderDisplay::AUTH_VAR => '' );
		$this->assertFalse( OrderDisplay::sendsNoReferrer( $wp ) );
		$wp->query_vars = array();
		$this->assertFalse( OrderDisplay::sendsNoReferrer( $wp ) );
		$this->assertSame( 10, has_action( 'send_headers', array( OrderDisplay::class, 'noReferrer' ) ) );
		$this->assertContains( OrderDisplay::AUTH_VAR, OrderDisplay::queryVars( array() ) );
		$this->assertNotFalse( has_filter( 'woocommerce_order_email_verification_required', array( OrderDisplay::class, 'verificationRequired' ) ) );

		// Başlık: CLI'de header() başlık listesine yazılır (çıktı başlamadıysa); yazılamıyorsa yalnız karar sınanır.
		$wp->query_vars = array( OrderDisplay::AUTH_VAR => 'abc' );
		OrderDisplay::noReferrer( $wp );
		if ( function_exists( 'xdebug_get_headers' ) ) {
			$this->assertContains( 'Referrer-Policy: no-referrer', xdebug_get_headers() );
		}
	}

	public function test_verification_filter_four_conditions(): void {
		[ $oid ]     = $this->guest_booking();
		$order       = $this->order( $oid );
		$token       = $this->token( $oid );
		$key         = $order->get_order_key();
		$ctx         = 'order-received';
		$_GET['key'] = $key;
		$this->set_auth( $token );

		$this->assertFalse( OrderDisplay::verificationRequired( true, $order, $ctx ), 'dört koşul tutar' );
		$this->assertFalse( apply_filters( 'woocommerce_order_email_verification_required', true, $order, $ctx ), 'kanca bağlı' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce kancası.

		$this->assertTrue( OrderDisplay::verificationRequired( true, $order, 'order-pay' ), 'order-pay bağlamı' );
		$this->assertTrue( OrderDisplay::verificationRequired( true, $order ), 'bağlam yok' );
		$this->assertTrue( OrderDisplay::verificationRequired( true, $order, 'something-else' ) );
		$this->assertFalse( OrderDisplay::verificationRequired( false, $order, 'order-pay' ), 'gelen değer aynen (false)' );

		$this->set_auth( 'bozuk' );
		$this->assertTrue( OrderDisplay::verificationRequired( true, $order, $ctx ), 'geçersiz belirteç' );
		$this->set_auth( '' );
		$this->assertTrue( OrderDisplay::verificationRequired( true, $order, $ctx ), 'belirteç yok' );

		[ $other ] = $this->guest_booking( array( '2026-11-17T08:00:00Z' ) );
		$this->set_auth( $this->token( $other ) );
		$this->assertTrue( OrderDisplay::verificationRequired( true, $order, $ctx ), 'başka siparişin belirteci' );

		$this->set_auth( $token );
		unset( $_GET['key'] );
		$this->assertTrue( OrderDisplay::verificationRequired( true, $order, $ctx ), 'anahtar yok' );
		$_GET['key'] = 'wc_order_yanlis';
		$this->assertTrue( OrderDisplay::verificationRequired( true, $order, $ctx ), 'anahtar yanlış' );

		$_GET['key'] = $key;
		$u           = self::factory()->user->create();
		$order->set_customer_id( $u );
		$order->save();
		$this->set_auth( $token );
		$this->assertTrue( OrderDisplay::verificationRequired( true, $this->order( $oid ), $ctx ), 'üye siparişi: değer değişmez' );
		$this->assertFalse( OrderDisplay::verificationRequired( false, $this->order( $oid ), $ctx ) );

		$this->assertTrue( OrderDisplay::verificationRequired( true, 'sipariş değil', $ctx ), 'sipariş nesnesi değil' );
	}

	public function test_script_enqueued_only_when_actions(): void {
		[ $oid ] = $this->guest_booking();
		$this->page( $oid );
		$this->assertTrue( wp_script_is( 'mhmtemzilo-manage', 'enqueued' ) );
		$deps = wp_scripts()->registered['mhmtemzilo-manage']->deps;
		$this->assertContains( 'wp-api-fetch', $deps );
		$this->assertSame( 1, wp_scripts()->get_data( 'mhmtemzilo-manage', 'group' ), 'altbilgide' );
		$this->assertStringContainsString( 'build/front/manage.js', (string) wp_scripts()->registered['mhmtemzilo-manage']->src );

		wp_dequeue_script( 'mhmtemzilo-manage' );
		wp_deregister_script( 'mhmtemzilo-manage' );
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T08:00:00Z' ) );
		$this->page( $oid );
		$this->assertFalse( wp_script_is( 'mhmtemzilo-manage', 'enqueued' ), 'eylem yok: betik kuyrukta değil' );
		if ( is_readable( MHMTEMZILO_DIR . '/build/front/style-manage.css' ) ) {
			$this->assertTrue( wp_style_is( 'mhmtemzilo-manage', 'enqueued' ), 'contact durumu da biçimlenir: stil kuyrukta' );
		}
	}

	public function test_template_overridable(): void {
		[ $oid ] = $this->guest_booking();
		$theme   = trailingslashit( get_temp_dir() ) . 'mhmtemzilo-theme-manage-' . wp_generate_password( 6, false ) . '.php';
		file_put_contents( $theme, '<?php echo "THEME-MANAGE:" . count( $items );' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test: sahte tema şablonu.
		$filter = static fn( $located, $name ) => 'front/appointment-manage.php' === $name ? $theme : $located;
		add_filter( 'wc_get_template', $filter, 10, 2 );
		$html   = $this->manage_html( $oid );
		remove_filter( 'wc_get_template', $filter, 10 );
		unlink( $theme ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test: geçici dosya.
		$this->assertSame( 'THEME-MANAGE:1', $html, 'tema şablonu kazanır' );
	}

	public function test_card_data_carries_sequence(): void {
		[ $oid, $ids ] = $this->guest_booking();
		$data          = OrderDisplay::cardData( $this->row( $ids[0] ), $this->order( $oid ) );
		$this->assertSame( $this->row( $ids[0] )->sequence, $data['sequence'] );
	}

	public function test_cancel_only_fallback_sentence(): void {
		$u       = self::factory()->user->create();
		[ $oid ] = $this->member_booking( $u );
		wp_set_current_user( $u );
		Rules::save( array( 'maxCustomerReschedules' => 0 ) );
		$html = $this->manage_html( $oid );
		$this->assertStringContainsString( 'data-actions="[&quot;cancel&quot;]"', $html );
		$this->assertStringContainsString( 'You can cancel this appointment until November 16, 2026, 10:00.', $html );
		$this->assertStringNotContainsString( 'change or cancel', $html );
		$this->assertStringNotContainsString( 'change the time', $html );
	}

	/**
	 * `data-booking`, tarayıcının okuduğu gibi: önce HTML ayrıştırıcı, sonra JSON.
	 *
	 * @param string $html Çıktı.
	 * @return array<string,mixed>
	 */
	private function booking_data( string $html ): array {
		$doc = new \DOMDocument();
		$old = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8">' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $old );
		$node = ( new \DOMXPath( $doc ) )->query( '//*[@data-booking]' )->item( 0 );
		$this->assertInstanceOf( \DOMElement::class, $node );
		$data = json_decode( $node->getAttribute( 'data-booking' ), true );
		$this->assertIsArray( $data, 'data-booking geçerli JSON olmalı: ' . $node->getAttribute( 'data-booking' ) );
		return $data;
	}

	/**
	 * HTML varlığı içeren metin JSON'u bozmaz (1.4.0): `esc_attr` var olan `&quot;`u yeniden kodlamaz, tarayıcı onu çıplak
	 * tırnağa çevirir ve düğmeler hiç çizilmezdi.
	 */
	public function test_entities_in_texts_do_not_break_the_booking_data(): void {
		$u               = self::factory()->user->create();
		[ $oid, , $pid ] = $this->member_booking( $u );
		wp_set_current_user( $u );
		update_post_meta( $pid, '_mhmappt_policy', 'Say &quot;hi&quot; at the door' );
		$product = wc_get_product( $pid );
		$product->set_name( 'Cut &amp; colour' );
		$product->save();
		$data = $this->booking_data( $this->manage_html( $oid ) );
		$this->assertSame( 'Say "hi" at the door', $data['policy'] );
		$this->assertSame( 'Cut & colour', $data['service'] );
	}

	/**
	 * (1.4.0) İlk açık gün yalnız saat seçicinin açılabildiği satırda hesaplanır: bağlantı isteyen misafir ve yalnız iptal
	 * edebilen müşteri için takvim taranmaz.
	 */
	public function test_first_open_day_is_computed_only_when_the_picker_can_open(): void {
		$scans     = 0;
		$table     = \MhmTemzilo\Db\Schema::table( 'exceptions' );
		$count     = static function ( $sql ) use ( &$scans, $table ) {
			$scans += str_contains( (string) $sql, $table ) ? 1 : 0;
			return $sql;
		};
		[ $guest ] = $this->guest_booking();
		$u         = self::factory()->user->create();
		[ $mine ]  = $this->member_booking( $u, array( '2026-11-17T08:00:00Z' ) );

		add_filter( 'query', $count );
		try {
			$link  = $this->booking_data( $this->manage_html( $guest ) );
			$scan1 = $scans;
			wp_set_current_user( $u );
			$both  = $this->booking_data( $this->manage_html( $mine ) );
			$scan2 = $scans;
			Rules::save( array( 'maxCustomerReschedules' => 0 ) );
			$scans  = 0;
			$cancel = $this->booking_data( $this->manage_html( $mine ) );
		} finally {
			remove_filter( 'query', $count );
		}
		$this->assertSame( '', $link['firstDay'], 'misafir önce bağlantı ister' );
		$this->assertSame( 0, $scan1 );
		$this->assertSame( '2026-11-17', $both['firstDay'] );
		$this->assertGreaterThan( 0, $scan2, 'sayaç gerçekten takvim sorgusunu sayıyor' );
		$this->assertSame( '', $cancel['firstDay'], 'yalnız iptal' );
		$this->assertSame( 0, $scans );
	}

	public function test_refund_sentence_flag_is_off_only_when_nothing_was_paid(): void {
		$u             = self::factory()->user->create();
		[ $oid, $ids ] = $this->member_booking( $u );
		wp_set_current_user( $u );
		$this->assertTrue( $this->booking_data( $this->manage_html( $oid ) )['refundNote'] );
		global $wpdb;
		$wpdb->update( \MhmTemzilo\Db\Schema::table( 'reservations' ), array( 'payment_state' => 'free' ), array( 'id' => $ids[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test: ücretsiz satır.
		$o = wc_get_order( $oid );
		$o->set_total( '0' );
		$o->save();
		$this->assertFalse( $this->booking_data( $this->manage_html( $oid ) )['refundNote'] );
	}

	/**
	 * A callback on an hours filter that throws must not cost the customer the order page: the card and the booking block are
	 * drawn, the picker opens on the first day of the strip and the error goes to the WooCommerce log only.
	 */
	public function test_a_throwing_hours_callback_does_not_break_the_order_page(): void {
		$u       = self::factory()->user->create();
		[ $oid ] = $this->member_booking( $u );
		wp_set_current_user( $u );
		$logger = self::capture_wc_log();
		$level  = ob_get_level();
		try {
			foreach ( array( 'mhmtemzilo_weekly_hours', 'mhmtemzilo_date_exceptions' ) as $hook ) {
				$logger->lines = array();
				$boom          = static function () use ( $hook ): never {
					throw new \Error( 'secret detail from ' . $hook ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test: hata metni çıktı değil.
				};
				add_filter( $hook, $boom );
				try {
					$html = $this->page( $oid );
				} finally {
					remove_filter( $hook, $boom );
				}
				$this->assertStringContainsString( 'mhmtemzilo-appointment__card', $html, $hook );
				$this->assertSame( '', $this->booking_data( $html )['firstDay'], $hook );
				$this->assertSame( array(), $this->booking_data( $html )['closed'], 'bilinmeyen gün kapalı sayılmaz' );
				$this->assertStringNotContainsString( 'secret detail', $html, $hook );
				$this->assertCount( 1, $logger->lines, $hook );
				$this->assertSame( 'error', $logger->lines[0]['level'] );
				$this->assertStringContainsString( 'secret detail from ' . $hook, $logger->lines[0]['message'] );
				$this->assertSame( 'mhm-temzilo', $logger->lines[0]['context']['source'] );
			}
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			self::release_wc_log();
		}
	}

	public function test_manage_data_names_the_first_open_day(): void {
		$u       = self::factory()->user->create();
		[ $oid ] = $this->member_booking( $u );
		wp_set_current_user( $u );
		$html = $this->manage_html( $oid );
		$this->assertSame( 1, preg_match( '/data-booking="([^"]*)"/', $html, $m ) );
		$data = json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true );
		$this->assertSame( '2026-11-16', $data['days'][0], 'gün şeridi bugünden başlar' );
		$this->assertSame( '2026-11-17', $data['firstDay'], 'seçici ön süreden sonraki ilk açık güne açılır' );
	}

	/** Saat verilemeyen günler (kapalı gün, ön süre) ayrıca bildirilir: şerit onları düğme yapmaz. */
	public function test_manage_data_names_the_closed_days(): void {
		$u       = self::factory()->user->create();
		[ $oid ] = $this->member_booking( $u );
		\MhmTemzilo\Schedule\ExceptionRepository::add( array( 'date' => '2026-11-18', 'type' => 'closed' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		wp_set_current_user( $u );
		$data = $this->booking_data( $this->manage_html( $oid ) );
		$this->assertContains( '2026-11-16', $data['closed'], 'ön süre' );
		$this->assertContains( '2026-11-18', $data['closed'], 'kapalı gün' );
		$this->assertNotContains( '2026-11-17', $data['closed'] );
		$this->assertSame( array(), array_diff( $data['closed'], $data['days'] ) );
	}
}
