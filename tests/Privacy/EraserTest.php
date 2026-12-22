<?php
/**
 * WP silici + WC sipariş anonimleştirme (spec senaryo 21): kişisel alanlar boşalır, randevu satırı kalır; çok sayfada
 * satır atlanmaz; yönetim listesi/CSV boş müşteri alanlarını kaldırır.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Privacy;

use MhmTemzilo\Admin\Csv;
use MhmTemzilo\Admin\RestController;
use MhmTemzilo\Notify\Format;
use MhmTemzilo\Privacy\Eraser;
use MhmTemzilo\Privacy\Exporter;
use MhmTemzilo\Reservation\EventLog;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\PrivacyFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\TestCardGateway;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- çekirdek/WC kancaları.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class EraserTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;
	use PrivacyFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
	}

	public function tear_down(): void {
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	public function test_registered_with_wp(): void {
		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$this->assertArrayHasKey( 'mhmtemzilo', $erasers );
		$this->assertIsCallable( $erasers['mhmtemzilo']['callback'] );
	}

	public function test_erase_blanks_pii_keeps_row(): void {
		$ids    = $this->make_bookings( 1, 'ayse@example.test' );
		$other  = $this->make_bookings( 1, 'baska@example.test', '2026-12-05T07:00:00Z', 'Başka Kişi' );
		$before = $this->raw_row( $ids[0] );

		$out = Eraser::erase( 'ayse@example.test' );

		$this->assertSame(
			array(
				'items_removed'  => true,
				'items_retained' => false,
				'messages'       => array( $this->still_booked( $ids[0] ) ),
				'done'           => true,
			),
			$out
		);
		$row = $this->raw_row( $ids[0] );
		$this->assertSame( '', $row['customer_name'] );
		$this->assertSame( '', $row['customer_email'] );
		$this->assertSame( '', $row['customer_phone'] );
		$this->assertNull( $row['session_hash'] );
		$this->assertNull( $row['ip_hash'] );
		foreach ( array( 'starts_at', 'ends_at', 'product_id', 'product_name', 'status', 'payment_state', 'token' ) as $keep ) {
			$this->assertSame( $before[ $keep ], $row[ $keep ], "$keep kalır" );
		}
		$this->assertNotNull( ReservationRepository::find( $ids[0] ), 'randevu satırı kalır' );

		$text = $this->all_event_text();
		$this->assertStringNotContainsString( 'Yönetici Kişi', $text );
		$this->assertStringNotContainsString( 'ayse@example.test', $text );
		$this->assertStringNotContainsString( 'Ayşe', $text, 'metin içinde geçen ad da silinir' );
		$this->assertStringContainsString( '"reason":"admin"', $text, 'işlevsel alanlar kalır' );
		$this->assertStringContainsString( '"notify":false', $text, 'bildirim tercihi kalır' );

		$this->assertSame( 'Başka Kişi', $this->raw_row( $other[0] )['customer_name'], 'başkasına dokunulmaz' );
	}

	public function test_erase_unknown_email_is_a_noop(): void {
		$out = Eraser::erase( 'yok@example.test' );
		$this->assertFalse( $out['items_removed'] );
		$this->assertTrue( $out['done'] );
	}

	public function test_erase_over_150_records_skips_no_row(): void {
		$ids = $this->make_bookings( 150, 'cok@example.test' );

		$p1 = Eraser::erase( 'cok@example.test', 1 );
		$this->assertFalse( $p1['done'] );
		$this->assertTrue( $p1['items_removed'] );
		$this->assertSame( 100, $this->count_blank( $ids ), 'ilk çağrı tam 100 satır' );

		// WP bir sonraki çağrıda page=2 gönderir; OFFSET kullanılsaydı kalan 50'nin 50'si de atlanırdı.
		$p2 = Eraser::erase( 'cok@example.test', 2 );
		$this->assertTrue( $p2['done'] );
		$this->assertSame( 150, $this->count_blank( $ids ), 'hiçbir satır atlanmadı' );

		$p3 = Eraser::erase( 'cok@example.test', 3 );
		$this->assertTrue( $p3['done'] );
		$this->assertFalse( $p3['items_removed'] );
		$this->assertStringNotContainsString( 'cok@example.test', $this->all_event_text() );
		$this->assertStringNotContainsString( 'Yönetici Kişi', $this->all_event_text() );
	}

	public function test_erase_scrubs_actor_of_the_matching_user(): void {
		$uid = self::factory()->user->create( array( 'user_email' => 'ayse@example.test' ) );
		$ids = $this->make_bookings( 1, 'ayse@example.test' );
		global $wpdb;
		$table = \MhmTemzilo\Db\Schema::table( 'events' );
		$wpdb->update( $table, array( 'actor' => (string) $uid ), array( 'reservation_id' => $ids[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test kurgusu.

		Eraser::erase( 'ayse@example.test' );

		$this->assertSame( array( 'system' ), array_values( array_unique( (array) $wpdb->get_col( $wpdb->prepare( "SELECT actor FROM {$table} WHERE reservation_id = %d", $ids[0] ) ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- test kurgusu.
	}

	public function test_name_like_a_functional_value_does_not_destroy_the_audit_trail(): void {
		$ids = $this->make_bookings( 1, 'can@example.test', '2026-12-01T07:00:00Z', 'Can' );
		EventLog::add(
			$ids[0],
			'status',
			array(
				'from'   => 'confirmed',
				'to'     => 'cancelled',
				'reason' => 'admin',
			)
		);

		Eraser::erase( 'can@example.test' );

		$text = $this->all_event_text();
		$this->assertStringContainsString( '"to":"cancelled"', $text, '"Can" adı "cancelled" değerini silmez' );
		$this->assertStringContainsString( '"from":"confirmed"', $text );
		$this->assertStringNotContainsString( 'can@example.test', $text );
		$this->assertStringNotContainsString( 'text_copy', $text, 'serbest metin alanı yine silinir' );
	}

	public function test_only_the_subjects_actor_is_replaced_admins_stay(): void {
		global $wpdb;
		$uid   = self::factory()->user->create( array( 'user_email' => 'ayse@example.test' ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$ids   = $this->make_bookings( 1, 'ayse@example.test' );
		$table = \MhmTemzilo\Db\Schema::table( 'events' );
		$evs   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE reservation_id = %d ORDER BY id", $ids[0] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- test kurgusu.
		$wpdb->update( $table, array( 'actor' => (string) $uid ), array( 'id' => (int) $evs[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test kurgusu.
		$wpdb->update( $table, array( 'actor' => (string) $admin ), array( 'id' => (int) $evs[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test kurgusu.

		Eraser::erase( 'ayse@example.test' );

		$this->assertSame( 'system', $wpdb->get_var( $wpdb->prepare( "SELECT actor FROM {$table} WHERE id = %d", (int) $evs[0] ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- test kurgusu.
		$this->assertSame( (string) $admin, $wpdb->get_var( $wpdb->prepare( "SELECT actor FROM {$table} WHERE id = %d", (int) $evs[1] ) ), 'yönetici denetim izi kalır' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- test kurgusu.
	}

	public function test_failed_event_write_keeps_the_row_matchable_and_retry_succeeds(): void {
		global $wpdb;
		$ids      = $this->make_bookings( 1, 'ayse@example.test' );
		$table    = \MhmTemzilo\Db\Schema::table( 'events' );
		$break    = static fn( $q ) => str_starts_with( ltrim( (string) $q ), "UPDATE `{$table}`" ) ? 'SELECT broken syntax FROM' : $q;
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );

		$out = Eraser::erase( 'ayse@example.test' );

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );
		$this->assertTrue( $out['items_retained'] );
		$this->assertFalse( $out['items_removed'] );
		$this->assertTrue( $out['done'] );
		$this->assertNotEmpty( $out['messages'] );
		$this->assertSame( 'ayse@example.test', $this->raw_row( $ids[0] )['customer_email'], 'satır hâlâ eşleşir' );

		$retry = Eraser::erase( 'ayse@example.test' );
		$this->assertTrue( $retry['items_removed'] );
		$this->assertSame( '', $this->raw_row( $ids[0] )['customer_email'] );
		$this->assertStringNotContainsString( 'Yönetici Kişi', $this->all_event_text() );
	}

	/**
	 * (Pre-ZIP gate G5) Satır boşaltma (scrubPersonal) başarısızsa satır "anonimleşti" İŞARETİ almaz: işaretli satır
	 * kişisel veri taşıyamaz. Yeniden deneme hem boşaltır hem işaretler.
	 */
	public function test_failed_row_scrub_leaves_no_anonymised_marker(): void {
		global $wpdb;
		$ids      = $this->make_bookings( 1, 'ayse@example.test' );
		$notify   = ReservationRepository::customerNotify( $ids[0] );
		$table    = \MhmTemzilo\Db\Schema::table( 'reservations' );
		$break    = static fn( $q ) => str_starts_with( ltrim( (string) $q ), "UPDATE `{$table}` SET customer_name = ''" ) ? 'SELECT broken syntax FROM' : $q;
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );

		$out = Eraser::erase( 'ayse@example.test' );

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );
		$this->assertTrue( $out['items_retained'] );
		$this->assertSame( 'ayse@example.test', $this->raw_row( $ids[0] )['customer_email'], 'satır boşalmadı' );
		$this->assertFalse( ReservationRepository::isAnonymised( $ids[0] ), 'boşalmamış satır işaretlenmez' );
		$this->assertSame( $notify, ReservationRepository::customerNotify( $ids[0] ), 'bildirim tercihi değişmez' );

		$retry = Eraser::erase( 'ayse@example.test' );
		$this->assertTrue( $retry['items_removed'] );
		$this->assertSame( '', $this->raw_row( $ids[0] )['customer_email'] );
		$this->assertTrue( ReservationRepository::isAnonymised( $ids[0] ) );
		$this->assertFalse( ReservationRepository::customerNotify( $ids[0] ) );
	}

	public function test_exactly_100_records_needs_one_more_empty_call(): void {
		$ids = $this->make_bookings( 100, 'yuz@example.test' );

		$p1 = Eraser::erase( 'yuz@example.test', 1 );
		$this->assertFalse( $p1['done'], 'sayfa tam doldu: bitti denemez' );
		$this->assertSame( 100, $this->count_blank( $ids ) );

		$p2 = Eraser::erase( 'yuz@example.test', 2 );
		$this->assertTrue( $p2['done'] );
		$this->assertFalse( $p2['items_removed'] );
	}

	public function test_order_anonymisation_blanks_snapshot(): void {
		[ $order_id, $ids ] = $this->booked_order( TestCardGateway::ID );
		global $wpdb;
		$table = \MhmTemzilo\Db\Schema::table( 'reservations' );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test kurgusu: anlık kopyayı doldur.
			$table,
			array(
				'customer_name'  => 'Ayşe Yılmaz',
				'customer_email' => 'ayse@example.test',
				'customer_phone' => '+905551112233',
				'session_hash'   => str_repeat( 'a', 32 ),
				'ip_hash'        => str_repeat( 'b', 32 ),
			),
			array( 'id' => $ids[0] )
		);
		$this->assertSame( 'ayse@example.test', ReservationRepository::find( $ids[0] )->customerEmail, 'kurgu: kopya dolu' );

		$order = wc_get_order( $order_id );
		$this->assertInstanceOf( \WC_Order::class, $order );
		do_action( 'woocommerce_privacy_remove_order_personal_data', $order );

		$r = ReservationRepository::find( $ids[0] );
		$this->assertNotNull( $r, 'satır kalır' );
		$this->assertSame( '', $r->customerName );
		$this->assertSame( '', $r->customerEmail );
		$this->assertSame( '', $r->customerPhone );
		$this->assertNull( $r->sessionHash );
		$this->assertNull( $r->ipHash );
	}

	public function test_erasing_an_upcoming_booking_is_reported(): void {
		$ahead     = $this->make_bookings( 1, 'ayse@example.test' )[0];
		$past      = $this->make_bookings( 1, 'ayse@example.test', '2026-11-10T07:00:00Z' )[0];
		$cancelled = $this->make_bookings( 1, 'ayse@example.test', '2026-12-02T07:00:00Z' )[0];
		ReservationRepository::setStatus( $cancelled, 'cancelled' );

		$out = Eraser::erase( 'ayse@example.test' );

		$this->assertSame( array( $this->still_booked( $ahead ) ), $out['messages'] );
		$this->assertFalse( $out['items_retained'] );
		$this->assertSame( 3, $this->count_blank( array( $ahead, $past, $cancelled ) ) );
	}

	public function test_failed_erasure_does_not_claim_the_details_are_gone(): void {
		$this->make_bookings( 1, 'ayse@example.test' );
		$break = static fn( string $q ): string => str_contains( $q, "customer_name = ''" ) && str_starts_with( $q, 'UPDATE' ) ? 'BOZUK SORGU' : $q;
		$quiet = $GLOBALS['wpdb']->suppress_errors( true );
		add_filter( 'query', $break );
		$out = Eraser::erase( 'ayse@example.test' );
		remove_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( $quiet );
		$this->assertTrue( $out['items_retained'] );
		$this->assertStringNotContainsString( 'still booked', implode( ' ', $out['messages'] ) );
	}

	public function test_order_erasure_leaves_a_note(): void {
		[ $order_id, $ids ] = $this->booked_order( TestCardGateway::ID, 'confirmed', 'paid', null, array( '2026-11-10T07:00:00Z', '2026-11-25T07:00:00Z' ) );
		$order              = wc_get_order( $order_id );
		$this->assertInstanceOf( \WC_Order::class, $order );
		do_action( 'woocommerce_privacy_remove_order_personal_data', $order );
		$notes = array_values( array_filter( $this->notes( $order_id ), static fn( string $n ): bool => str_contains( $n, 'still booked' ) ) );
		$this->assertSame( array( $this->still_booked( $ids[1] ) ), $notes );
	}

	/** Siparişte düzeltilen adresin eskisi başkasınındır: o kişi ne randevuyu görür ne siler; eski kopya tablodan çıkar. */
	public function test_old_address_does_not_reach_the_new_owner(): void {
		[ $order_id, $ids ] = $this->booked_order( TestCardGateway::ID, 'confirmed', 'paid', null, array( '2026-11-25T07:00:00Z' ) );
		$this->copy( $ids[0], 'eski@example.test' );
		$this->bill( $order_id, 'yeni@example.test' );
		$found = static fn( string $email ): bool => in_array( 'mhmtemzilo-reservation-' . $ids[0], array_column( Exporter::export( $email )['data'], 'item_id' ), true );
		$this->assertFalse( $found( 'eski@example.test' ) );

		$out = Eraser::erase( 'eski@example.test' );

		$this->assertSame( array( array(), false, true ), array( $out['messages'], $out['items_retained'], $out['done'] ) );
		$this->assertFalse( ReservationRepository::isAnonymised( $ids[0] ) );
		$row = $this->raw_row( $ids[0] );
		$this->assertSame( array( 'yeni@example.test', 'Ayşe Yılmaz', '+905551112233' ), array( $row['customer_email'], $row['customer_name'], $row['customer_phone'] ) );
		$this->assertTrue( $found( 'yeni@example.test' ) );
		Eraser::erase( 'yeni@example.test' );
		$this->assertSame( 1, $this->count_blank( $ids ) );
	}

	/** Siparişi olmayan, silinmiş ya da anonimleştirilmiş randevuda satırdaki adres tek kayıttır: 1.4.1'deki gibi eşleşir. */
	public function test_old_address_still_matches_without_an_order(): void {
		$manual         = $this->make_bookings( 1, 'ayse@example.test' )[0];
		[ $gone, $a ]   = $this->booked_order( TestCardGateway::ID, 'confirmed', 'paid', null, array( '2026-11-25T07:00:00Z' ) );
		[ $hidden, $b ] = $this->booked_order( TestCardGateway::ID, 'confirmed', 'paid', null, array( '2026-11-26T07:00:00Z' ) );
		foreach ( array( $a[0], $b[0] ) as $id ) {
			$this->copy( $id, 'ayse@example.test' );
		}
		global $wpdb;
		$wpdb->update( \MhmTemzilo\Db\Schema::table( 'reservations' ), array( 'order_id' => 999999 ), array( 'id' => $a[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test kurgusu: siparişi kalmamış satır.
		$this->bill( $gone, 'baska@example.test' );
		$this->bill( $hidden, 'deleted@site.invalid', 'yes' );

		$out = Eraser::erase( 'ayse@example.test' );

		$this->assertCount( 3, $out['messages'] );
		$this->assertSame( 3, $this->count_blank( array( $manual, $a[0], $b[0] ) ) );
	}

	/**
	 * İletinin beklenen metni.
	 *
	 * @param int $id Rezervasyon.
	 */
	private function still_booked( int $id ): string {
		$r = ReservationRepository::find( $id );
		$this->assertNotNull( $r );
		return sprintf( 'MHM Temzilo: appointment #%1$d (%2$s) is still booked. Its customer details were erased, so the customer gets no more emails about it. Cancel it if it should not take place.', $id, Format::when( $r ) );
	}

	/**
	 * Satırdaki kopyayı doldurur.
	 *
	 * @param int    $id    Rezervasyon.
	 * @param string $email E-posta.
	 */
	private function copy( int $id, string $email ): void {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test kurgusu.
			\MhmTemzilo\Db\Schema::table( 'reservations' ),
			array(
				'customer_name'  => 'Ayşe Yılmaz',
				'customer_email' => $email,
				'customer_phone' => '+905551112233',
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Siparişin fatura bilgisini yazar.
	 *
	 * @param int    $order_id   Sipariş.
	 * @param string $email      E-posta.
	 * @param string $anonymised WooCommerce'in `_anonymized` değeri.
	 */
	private function bill( int $order_id, string $email, string $anonymised = '' ): void {
		$o = $this->order( $order_id );
		$o->set_billing_first_name( 'Ayşe' );
		$o->set_billing_last_name( 'Yılmaz' );
		$o->set_billing_phone( '+905551112233' );
		$o->set_billing_email( $email );
		if ( '' !== $anonymised ) {
			$o->update_meta_data( '_anonymized', $anonymised );
		}
		$o->save();
	}

	public function test_admin_list_and_csv_handle_blank_customer_fields(): void {
		$ids = $this->make_bookings( 1, 'ayse@example.test' );
		Eraser::erase( 'ayse@example.test' );

		$csv = Csv::build( array() );
		$this->assertStringContainsString( ';;;', $csv, 'boş ad/telefon/e-posta hücreleri' );
		$this->assertStringContainsString( '2026-12-01;10:00;', $csv );
		$this->assertStringNotContainsString( 'ayse@example.test', $csv );

		$data = RestController::dto( ReservationRepository::find( $ids[0] ) );
		$this->assertSame(
			array(
				'name'  => '',
				'phone' => '',
				'email' => '',
			),
			$data['customer']
		);
		$this->assertSame( 'confirmed', $data['status'] );
	}

	/**
	 * Kişisel alanı tamamen boş satır sayısı.
	 *
	 * @param list<int> $ids Kimlikler.
	 */
	private function count_blank( array $ids ): int { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$n = 0;
		foreach ( $ids as $id ) {
			$r = $this->raw_row( $id );
			if ( '' === $r['customer_name'] && '' === $r['customer_email'] && '' === $r['customer_phone'] ) {
				++$n;
			}
		}
		return $n;
	}
}
