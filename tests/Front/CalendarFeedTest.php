<?php
/**
 * Takvim aboneliği (1.5.0, tasarım A): gizli adres anahtarı izler, yalnız geçerli adres okunur, kişisel veri çıkmaz.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Front;

use MhmTemzilo\Front\CalendarFeed;
use MhmTemzilo\Privacy\Anonymiser;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class CalendarFeedTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;

	/**
	 * Randevulu ürün (test başına bir tane).
	 *
	 * @var int
	 */
	private int $pid = 0;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout(); // Saat donuk: 2026-11-16 06:00Z.
		update_option( 'time_format', 'H:i' );
		$this->pid = $this->bookable();
	}

	public function tear_down(): void {
		$this->tear_down_checkout();
		parent::tear_down();
	}

	private function on( bool $names = false ): void {
		Rules::save(
			array(
				'calendarFeedOn'    => true,
				'calendarFeedNames' => $names,
			)
		);
	}

	/**
	 * Onaylı randevu.
	 *
	 * @param string              $start Başlangıç (UTC ISO).
	 * @param array<string,mixed> $more  `claim()` alanları.
	 */
	private function book( string $start, array $more = array() ): int {
		return ReservationRepository::claim(
			$more + array(
				'product_id'    => $this->pid,
				'product_name'  => 'Danışmanlık',
				'calendars'     => array( 1 ),
				'slots'         => array( new \DateTimeImmutable( $start ) ),
				'duration'      => 30,
				'status'        => 'confirmed',
				'payment_state' => 'manual',
				'notify'        => false,
			)
		)[0];
	}

	/**
	 * Siparişli, müşterisi ve cevapları olan randevu.
	 *
	 * @return array{0:\WC_Order,1:int}
	 */
	private function booked_by_customer(): array {
		$order = wc_create_order();
		$this->assertInstanceOf( \WC_Order::class, $order );
		$order->set_billing_first_name( 'Ayşe' );
		$order->set_billing_last_name( 'Yılmaz' );
		$order->set_billing_email( 'ayse@example.test' );
		$order->set_billing_phone( '05551112233' );
		$order->save();
		$id = $this->book(
			'2026-11-17T07:00:00Z',
			array(
				'order_id' => $order->get_id(),
				'customer' => array(
					'name'  => 'Ayşe Yılmaz',
					'email' => 'ayse@example.test',
					'phone' => '05551112233',
				),
				'location' => 'Atölye, Kadıköy',
				'answers'  => array(
					array(
						'label' => 'Alerjiniz var mı?',
						'value' => 'Fıstık alerjisi',
					),
				),
			)
		);
		return array( $order, $id );
	}

	/** Katlaması açılmış takvim metni. */
	private static function body(): string {
		return str_replace( "\r\n ", '', CalendarFeed::body() );
	}

	public function test_secret_follows_the_switch(): void {
		$this->assertSame( '', CalendarFeed::address() );
		$this->on();
		$first = (string) get_option( CalendarFeed::OPTION );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $first );
		$this->assertSame( add_query_arg( 'mhmappt_feed', $first, home_url( '/' ) ), CalendarFeed::address() );
		Rules::save( array( 'policyText' => 'x' ) );
		$this->assertSame( $first, get_option( CalendarFeed::OPTION ) );
		Rules::save( array( 'calendarFeedOn' => false ) );
		$this->assertFalse( get_option( CalendarFeed::OPTION ) );
		$this->assertSame( '', CalendarFeed::address() );
		$this->assertSame( '', CalendarFeed::renew(), 'kapalıyken yeni adres üretilmez' );
		$this->assertFalse( get_option( CalendarFeed::OPTION ) );
		$this->on();
		$this->assertNotSame( $first, get_option( CalendarFeed::OPTION ) );
	}

	public function test_only_the_current_secret_is_accepted(): void {
		$this->assertFalse( CalendarFeed::accepts( '' ) );
		$this->on();
		$old = (string) get_option( CalendarFeed::OPTION );
		$this->assertTrue( CalendarFeed::accepts( $old ) );
		CalendarFeed::renew();
		$this->assertFalse( CalendarFeed::accepts( $old ) );
		$now = (string) get_option( CalendarFeed::OPTION );
		$this->assertTrue( CalendarFeed::accepts( $now ) );
		foreach ( array( '', null, 0, array( $now ), strtoupper( $now ) . 'A', substr( $now, 1 ), $now . "\n" ) as $bad ) {
			$this->assertFalse( CalendarFeed::accepts( $bad ) );
		}
		update_option( CalendarFeed::OPTION, '' );
		$this->assertFalse( CalendarFeed::accepts( '' ), 'boş anahtar hiçbir şeyle eşleşmez' );
		$query  = wp_parse_args( (string) wp_parse_url( CalendarFeed::address(), PHP_URL_QUERY ) );
		$secret = (string) $query['mhmappt_feed'];
		$this->assertTrue( CalendarFeed::accepts( $secret ), 'silinmiş anahtar adres sorulunca yeniden oluşur' );
		update_option( Rules::OPTION, array( 'calendarFeedOn' => false ) );
		update_option( CalendarFeed::OPTION, $secret );
		$this->assertFalse( CalendarFeed::accepts( $secret ), 'kapalı ayar duran anahtarı geçersiz kılar' );
	}

	/** Kapatırken silme başarısız olursa duran anahtar, yeniden açınca eski adresi canlandırmaz (1.5.1). */
	public function test_secret_left_behind_by_a_failed_delete_does_not_come_back(): void {
		$this->on();
		$old   = (string) get_option( CalendarFeed::OPTION );
		$break = static fn( $q ) => preg_match( '/^\s*DELETE\b.*mhmappt_feed_secret/is', (string) $q ) ? 'SELECT broken syntax FROM' : $q;
		add_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( true );
		Rules::save( array( 'calendarFeedOn' => false ) );
		$GLOBALS['wpdb']->suppress_errors( false );
		remove_filter( 'query', $break );
		wp_cache_flush(); // Sonraki istek: çekirdek, satır dursa da bu istekte seçeneği "yok" sayar.
		$this->assertSame( $old, get_option( CalendarFeed::OPTION ), 'önkoşul: silme başarısız' );
		$this->assertFalse( CalendarFeed::accepts( $old ), 'kapalıyken çalışmaz' );
		$this->on();
		$this->assertFalse( CalendarFeed::accepts( $old ), 'eski adres yeniden açınca çalışmaz' );
		$this->assertStringContainsString( 'mhmappt_feed=', CalendarFeed::address() );
	}

	/** Geç gelen geri çağrı daha yeni kaydı bozmaz: karar bağımsız değişkene değil, duran seçeneğe bakar. */
	public function test_late_callback_does_not_delete_a_newer_secret(): void {
		$this->on();
		$secret = get_option( CalendarFeed::OPTION );
		do_action( 'update_option_' . Rules::OPTION, array( 'calendarFeedOn' => true ), array( 'calendarFeedOn' => false ), Rules::OPTION ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- çekirdek kancası.
		$this->assertSame( $secret, get_option( CalendarFeed::OPTION ) );
	}

	public function test_statuses_and_window(): void {
		$ids = array();
		foreach ( ReservationRepository::STATUSES as $i => $status ) {
			$ids[ $status ] = $this->book( sprintf( '2026-11-%02dT07:00:00Z', 18 + $i ) );
			if ( 'confirmed' !== $status ) {
				$this->assertTrue( ReservationRepository::setStatus( $ids[ $status ], $status ) );
			}
		}
		$recent = $this->book( '2026-10-18T06:00:00Z' ); // 29 gün önce.
		$old    = $this->book( '2026-10-16T06:00:00Z' ); // 31 gün önce.
		$this->on();
		preg_match_all( '/^UID:temzilo-(\d+)@example\.org\r$/m', self::body(), $m );
		$seen = array_map( 'intval', $m[1] );
		$this->assertSame( array( $recent, $ids['confirmed'], $ids['completed'], $ids['no_show'] ), $seen );
		$this->assertNotContains( $old, $seen );
	}

	public function test_nothing_personal_without_the_option(): void {
		[ $order, $id ] = $this->booked_by_customer();
		$this->on();
		$body = self::body();
		foreach ( array( 'Ayşe', 'Yılmaz', 'ayse@example.test', '05551112233', 'Fıstık', 'Alerjiniz', $this->row( $id )->token, 'ATTENDEE', 'ORGANIZER', 'METHOD' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $body );
		}
		$this->assertStringContainsString( "\r\nSUMMARY:Danışmanlık\r\n", $body );
		$this->assertStringContainsString( "\r\nLOCATION:Atölye\\, Kadıköy\r\n", $body );
		$this->assertStringContainsString( "\r\nDESCRIPTION:Order #{$order->get_order_number()}\r\n", $body );
		$this->assertStringContainsString( "\r\nDTSTART:20261117T070000Z\r\n", $body );
		$this->assertStringContainsString( "\r\nDTEND:20261117T073000Z\r\n", $body );
		$this->assertStringContainsString( "\r\nSTATUS:CONFIRMED\r\nTRANSP:OPAQUE\r\n", $body );
	}

	public function test_name_option(): void {
		[ $order, $id ] = $this->booked_by_customer();
		$this->on( true );
		$body = self::body();
		$this->assertStringContainsString( "\r\nSUMMARY:Danışmanlık · Ayşe Yılmaz\r\n", $body );
		$this->assertStringContainsString( "\r\nDESCRIPTION:Customer: Ayşe Yılmaz\\nOrder #{$order->get_order_number()}\r\n", $body );
		foreach ( array( 'ayse@example.test', '05551112233', 'Fıstık' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $body );
		}

		$order->set_billing_last_name( 'Yıldız' );
		$order->save();
		$this->assertStringContainsString( "\r\nSUMMARY:Danışmanlık · Ayşe Yıldız\r\n", self::body(), 'siparişte düzeltilen ad geçerlidir' );

		$this->assertTrue( Anonymiser::reservations( array( $id ) ) );
		$body = self::body();
		$this->assertStringNotContainsString( 'Ayşe', $body );
		$this->assertStringContainsString( "\r\nSUMMARY:Danışmanlık\r\n", $body );
		$this->assertStringContainsString( "\r\nDESCRIPTION:Order #{$order->get_order_number()}\r\n", $body );
	}

	public function test_manual_booking_has_no_description_without_the_name_option(): void {
		$this->book( '2026-11-17T07:00:00Z', array( 'customer' => array( 'name' => 'Ali Veli' ) ) );
		$this->on();
		$this->assertStringNotContainsString( 'DESCRIPTION', self::body() );
		$this->on( true );
		$this->assertStringContainsString( "\r\nDESCRIPTION:Customer: Ali Veli\r\n", self::body() );
	}

	/** Fable pre-ZIP: adı müşteri yazar; bazı programlar bu karakterleri satır sonu sayar, takvime satır sokulabilirdi. */
	public function test_a_name_cannot_break_out_of_its_line(): void {
		$name = "Ali\u{2028}END:VEVENT\u{2029}\u{0085}\x0B\x0C\x1C\x7FVeli";
		$this->book( '2026-11-17T07:00:00Z', array( 'customer' => array( 'name' => $name ) ) );
		$this->on( true );
		$body = self::body();
		$this->assertDoesNotMatchRegularExpression( '/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]|\x{0085}|\x{2028}|\x{2029}/u', $body );
		$this->assertStringContainsString( "\r\nSUMMARY:Danışmanlık · Ali END:VEVENT Veli\r\n", $body );
	}

	/** Bozuk kodlu metin (eski veri) satırı boşaltmaz; boş satır tüm takvimi geçersiz kılar. */
	public function test_broken_encoding_does_not_leave_an_empty_line(): void {
		add_filter( 'pre_option_blogname', static fn(): string => "Caf\xE9 " . str_repeat( 'uzun ad ', 12 ) );
		$this->on();
		$body = CalendarFeed::body();
		$this->assertStringNotContainsString( "\r\n\r\n", $body );
		$this->assertStringContainsString( "\r\nX-WR-CALNAME:Caf", $body );
		$this->assertTrue( wp_is_valid_utf8( $body ) );
	}

	/** RFC 5545 en az bir bileşen ister; yeni mağazanın randevusu yoktur. */
	public function test_empty_calendar_is_valid(): void {
		update_option( 'blogname', 'Ayşe&#039;nin Atölyesi, Kadıköy' );
		$this->on();
		$empty = CalendarFeed::body();
		$this->assertStringStartsWith( "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $empty );
		$this->assertStringEndsWith( "END:VCALENDAR\r\n", $empty );
		$this->assertStringContainsString( "\r\nX-WR-CALNAME:Ayşe'nin Atölyesi\\, Kadıköy\r\n", $empty );
		$this->assertStringContainsString( "\r\nBEGIN:VTIMEZONE\r\nTZID:UTC\r\nBEGIN:STANDARD\r\n", $empty );
		$this->assertStringNotContainsString( 'BEGIN:VEVENT', $empty );

		$this->book( '2026-11-17T07:00:00Z' );
		$full = CalendarFeed::body();
		$this->assertStringContainsString( 'BEGIN:VEVENT', $full );
		$this->assertStringNotContainsString( 'VTIMEZONE', $full );
		$this->assertDoesNotMatchRegularExpression( '/(?<!\r)\n/', $full, 'çıplak LF yok' );
	}

	public function test_pages_do_not_lose_or_repeat(): void {
		$this->pid = $this->bookable( array( '_mhmappt_capacity' => '3' ) );
		$ids       = array( $this->book( '2026-11-17T07:00:00Z' ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = $this->book( '2026-11-17T08:00:00Z' );
		}
		$ids[] = $this->book( '2026-11-18T07:00:00Z' );
		$seen  = array();
		$after = null;
		do {
			$page = ReservationRepository::feedRows( Clock::now()->modify( '-30 days' ), 2, $after );
			$seen = array_merge( $seen, array_map( static fn( Reservation $r ): int => $r->id, $page ) );
			$this->assertLessThanOrEqual( 2, count( $page ) );
			$after = $page ? end( $page ) : null;
		} while ( $after );
		$this->assertSame( $ids, $seen );
	}

	public function test_moved_booking_keeps_uid_and_raises_sequence(): void {
		$id = $this->book( '2026-11-17T07:00:00Z' );
		$this->on();
		$this->assertStringContainsString( "UID:temzilo-{$id}@example.org\r\n", self::body() );
		$this->assertStringContainsString( "\r\nSEQUENCE:0\r\n", self::body() );
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T09:00:00Z' ) );
		$this->assertTrue( ReservationRepository::reschedule( $id, new \DateTimeImmutable( '2026-11-17T08:00:00Z' ), true, false ) );
		$body = self::body();
		$this->assertStringContainsString( "UID:temzilo-{$id}@example.org\r\n", $body );
		$this->assertStringContainsString( "\r\nSEQUENCE:1\r\n", $body );
		$this->assertStringContainsString( "\r\nDTSTART:20261117T080000Z\r\n", $body );
		$this->assertStringContainsString( "\r\nDTSTAMP:20261116T090000Z\r\n", $body );
	}

	public function test_wrong_address_is_a_plain_404(): void {
		$this->on();
		$this->assertContains( 'mhmappt_feed', apply_filters( 'query_vars', array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- çekirdek kancası.
		$this->go_to( add_query_arg( CalendarFeed::QUERY_VAR, str_repeat( 'c', 32 ), home_url( '/' ) ) );
		@CalendarFeed::serve(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- test: başlıklar zaten gönderilmiş olabilir.
		$this->assertTrue( $GLOBALS['wp_query']->is_404() );
	}

	public function test_other_pages_are_left_alone(): void {
		$this->on();
		$this->go_to( home_url( '/' ) );
		CalendarFeed::serve();
		$this->assertFalse( $GLOBALS['wp_query']->is_404() );
	}
}
