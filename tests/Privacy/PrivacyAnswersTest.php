<?php
/**
 * Cevaplar kişisel veridir: dışa aktarma, silme, saklama süresi ve WC anonimleştirme tek yoldan (spec §3.3.9),
 * HPOS açık ve kapalı iki depolamada.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Privacy;

use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Privacy\Anonymiser;
use MhmTemzilo\Privacy\Eraser;
use MhmTemzilo\Privacy\Exporter;
use MhmTemzilo\Privacy\Retention;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Fresh;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\PrivacyFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- çekirdek/WC kancaları.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.
// phpcs:disable WordPress.DB -- test okuması; tablo adı Schema::table() beyaz listesinden.

class PrivacyAnswersTest extends TemziloTestCase {

	use CheckoutFixtures;
	use PrivacyFixtures;

	private const OLD = '2024-10-01T07:00:00Z';

	/**
	 * Depolama seçenekleri (geri yüklenir).
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $storage_before = null;

	/**
	 * Test sırasında kurulan sipariş kimlikleri.
	 *
	 * @var list<int>
	 */
	private array $orders = array();

	/**
	 * Yakalanan WC günlük iletileri.
	 *
	 * @var list<string>
	 */
	private array $logged = array();

	/**
	 * Kalıcı hata verilecek sipariş kimlikleri.
	 *
	 * @var list<int>
	 */
	private array $poison = array();

	/**
	 * Silme sonrası metayı sessizce geri yazılacak sipariş kimlikleri (hata atmadan başarısız silme).
	 *
	 * @var list<int>
	 */
	private array $restore = array();

	/**
	 * HPOS kipi (geri yazma hedef tablosu).
	 *
	 * @var bool
	 */
	private bool $hpos_mode = false;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		Rules::save( array( 'retentionMonths' => 24 ) );
		Schema::flushColumnsReady();
	}

	public function tear_down(): void {
		try {
			remove_action( 'deleted_order_meta', array( $this, 'poison_hook' ), 10 );
			$this->restore = array();
			remove_filter( 'woocommerce_logger_log_message', array( $this, 'capture_log' ), 10 );
			foreach ( $this->orders as $id ) {
				Fresh::order( $id )?->delete( true );
			}
			if ( null !== $this->storage_before ) {
				update_option( 'woocommerce_custom_orders_table_enabled', $this->storage_before['enabled'] );
				update_option( 'woocommerce_custom_orders_table_data_sync_enabled', $this->storage_before['sync'] );
			}
			$this->tear_down_checkout();
			Schema::install();
			Schema::flushColumnsReady();
		} finally {
			parent::tear_down();
		}
	}

	/**
	 * Depolama kipleri.
	 *
	 * @return array<string,array{0:bool}>
	 */
	public function storage_modes(): array {
		return array(
			'legacy' => array( false ),
			'hpos'   => array( true ),
		);
	}

	/**
	 * Sipariş deposunu seçer ve doğrular.
	 *
	 * @param bool $hpos HPOS açık mı.
	 */
	private function use_storage( bool $hpos ): void {
		$ctrl                 = \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class;
		$sync                 = \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class;
		$this->hpos_mode      = $hpos;
		$this->storage_before = array(
			'enabled' => get_option( 'woocommerce_custom_orders_table_enabled' ),
			'sync'    => get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ),
		);
		if ( $hpos ) {
			wc_get_container()->get( $sync )->create_database_tables();
		}
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		$this->assertSame( $hpos, wc_get_container()->get( $ctrl )->custom_orders_table_usage_is_enabled() );
	}

	/**
	 * Örnek cevap kopyası.
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function answers(): array {
		return array(
			array(
				'id'    => 'notes',
				'label' => 'Anything we should know?',
				'type'  => 'textarea',
				'value' => 'Kapıda zil bozuk',
			),
		);
	}

	/**
	 * Cevap metalı (ya da metasız) sipariş.
	 *
	 * @param string $email   Fatura e-postası.
	 * @param string $created Oluşturulma (ISO).
	 * @param bool   $meta    Meta yazılsın mı.
	 */
	private function make_order( string $email, string $created = self::OLD, bool $meta = true ): int {
		$order = wc_create_order();
		$order->set_billing_email( $email );
		$order->set_date_created( ( new \DateTimeImmutable( $created ) )->getTimestamp() );
		if ( $meta ) {
			$order->update_meta_data( CheckoutFlow::META_ANSWERS, (string) wp_json_encode( self::answers() ) );
		}
		$order->update_meta_data( '_mhmappt_label', 'Danışmanlık, 1 Aralık' );
		$order->save();
		$this->orders[] = $order->get_id();
		return $order->get_id();
	}

	/**
	 * Siparişe bağlı, cevaplı rezervasyon satırı.
	 *
	 * @param int    $order Sipariş.
	 * @param string $email Müşteri e-postası.
	 * @param string $start Başlangıç (UTC ISO).
	 * @param int    $nth   Dilim sırası (çakışmasın).
	 */
	private function make_row( int $order, string $email, string $start = self::OLD, int $nth = 0 ): int {
		return ReservationRepository::claim(
			array(
				'product_id'    => $this->bookable(),
				'product_name'  => 'Danışmanlık',
				'order_id'      => $order > 0 ? $order : null,
				'calendars'     => array( 1 ),
				'slots'         => array( ( new \DateTimeImmutable( $start ) )->modify( '+' . ( 30 * $nth ) . ' minutes' ) ),
				'duration'      => 30,
				'status'        => 'confirmed',
				'payment_state' => 'manual',
				'customer'      => array(
					'name'  => 'Ayşe Yılmaz',
					'email' => $email,
					'phone' => '+905551112233',
				),
				'answers'       => self::answers(),
				'notify'        => false,
			)
		)[0];
	}

	/**
	 * Siparişin cevap metası (taze okuma; boş = yok).
	 *
	 * @param int $id Sipariş.
	 */
	private static function meta( int $id ): string {
		$order = Fresh::order( $id );
		return $order ? (string) $order->get_meta( CheckoutFlow::META_ANSWERS ) : '';
	}

	/**
	 * Ham `answers` sütunu.
	 *
	 * @param int $id Satır.
	 */
	private function raw_answers( int $id ): ?string {
		$v = $this->raw_row( $id )['answers'];
		return null === $v ? null : (string) $v;
	}

	/**
	 * Verilen siparişlerde metayı sildirirken kalıcı hata (istisna) kurar.
	 *
	 * @param list<int> $ids Siparişler.
	 */
	private function poison( array $ids ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$this->poison = $ids;
		add_action( 'deleted_order_meta', array( $this, 'poison_hook' ), 10, 4 );
	}

	/**
	 * `deleted_order_meta` kancası: zehirli siparişte istisna.
	 *
	 * @param int    $meta_id   Meta.
	 * @param int    $object_id Sipariş.
	 * @param string $meta_key  Anahtar.
	 * @throws \RuntimeException Zehirli siparişte.
	 */
	public function poison_hook( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );
		if ( CheckoutFlow::META_ANSWERS !== $meta_key ) {
			return;
		}
		if ( in_array( (int) $object_id, $this->poison, true ) ) {
			throw new \RuntimeException( 'kalıcı hata' );
		}
		if ( in_array( (int) $object_id, $this->restore, true ) ) {
			// Sessiz başarısızlık: silme "başarılı" döner, ama meta depoda kalır (kopya geri yazılır).
			global $wpdb;
			if ( $this->hpos_mode ) {
				$wpdb->insert( $wpdb->prefix . 'wc_orders_meta', array( 'order_id' => (int) $object_id, 'meta_key' => CheckoutFlow::META_ANSWERS, 'meta_value' => (string) wp_json_encode( self::answers() ) ) ); // phpcs:ignore Universal.Arrays.MixedKeyedUnkeyedArray,WordPress.Arrays.ArrayDeclarationSpacing
			} else {
				$wpdb->insert( $wpdb->postmeta, array( 'post_id' => (int) $object_id, 'meta_key' => CheckoutFlow::META_ANSWERS, 'meta_value' => (string) wp_json_encode( self::answers() ) ) ); // phpcs:ignore Universal.Arrays.MixedKeyedUnkeyedArray,WordPress.Arrays.ArrayDeclarationSpacing
			}
		}
	}

	/**
	 * Verilen siparişlerde silme sessizce geri alınır (hata yok, meta kalır).
	 *
	 * @param list<int> $ids Siparişler.
	 */
	private function restore_after_delete( array $ids ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$this->restore = $ids;
		add_action( 'deleted_order_meta', array( $this, 'poison_hook' ), 10, 4 );
	}

	/**
	 * WC günlüğü yakalayıcısı.
	 *
	 * @param string $message İleti.
	 * @return string
	 */
	public function capture_log( $message ): string {
		$this->logged[] = (string) $message;
		return (string) $message;
	}

	/**
	 * Satırın işaret olayı sayısı.
	 *
	 * @param int $row Satır.
	 */
	private function marker_count( int $row ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reservation_id = %d AND type = %s', Schema::table( 'events' ), $row, ReservationRepository::ANONYMISED ) );
	}

	/**
	 * Her iki depolamada çalışır.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_export_has_answers_field_and_unbooked_group( bool $hpos ): void {
		$this->use_storage( $hpos );
		$oid  = $this->make_order( 'ayse@example.test' );
		$row  = $this->make_row( $oid, 'ayse@example.test' );
		$lone = $this->make_order( 'ayse@example.test' );
		$this->make_order( 'baska@example.test' );

		$out = Exporter::export( 'ayse@example.test' );

		$this->assertTrue( $out['done'] );
		$res = array_values( array_filter( $out['data'], static fn( $i ) => 'mhmtemzilo-reservations' === $i['group_id'] ) );
		$this->assertCount( 1, $res );
		$this->assertSame( 'mhmtemzilo-reservation-' . $row, $res[0]['item_id'] );
		$fields = array_column( $res[0]['data'], 'value', 'name' );
		$this->assertSame( 'Anything we should know?: Kapıda zil bozuk', $fields['Answers'] );

		$un = array_values( array_filter( $out['data'], static fn( $i ) => 'mhmtemzilo-unbooked-answers' === $i['group_id'] ) );
		$this->assertCount( 1, $un, 'yalnız satırsız sipariş (satırlı olan rezervasyon grubunda)' );
		$this->assertSame( 'Appointment answers (order without booking)', $un[0]['group_label'] );
		$ufields = array_column( $un[0]['data'], 'value', 'name' );
		$this->assertSame( '#' . $lone, $ufields['Order no'] );
		$this->assertSame( 'Anything we should know?: Kapıda zil bozuk', $ufields['Answers'] );
	}

	/**
	 * Cevaplı, satırsız siparişler sayfalanır: sayfa başına en çok PAGE, tekrar yok, son sayfada done.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_export_pages_answer_only_orders( bool $hpos ): void {
		$this->use_storage( $hpos );
		$email = 'cok-cevap@example.test';
		$want  = array();
		for ( $i = 0; $i < Exporter::PAGE + 1; $i++ ) {
			$want[] = 'mhmtemzilo-unbooked-answers-' . $this->make_order( $email );
		}
		// Satırlı sipariş (en yüksek no): aday sayılır ama elenir; satırın kişi bilgisi silinmiş, akışı kaydırmaz.
		$booked = $this->make_order( $email );
		$row    = $this->make_row( $booked, $email );
		$GLOBALS['wpdb']->update(
			Schema::table( 'reservations' ),
			array(
				'customer_name'  => '',
				'customer_email' => '',
				'customer_phone' => '',
			),
			array( 'id' => $row )
		);

		$p1 = Exporter::export( $email, 1 );
		$this->assertFalse( $p1['done'] );
		$this->assertCount( Exporter::PAGE, $p1['data'] );

		$p2 = Exporter::export( $email, 2 );
		$this->assertTrue( $p2['done'] );
		$this->assertCount( 1, $p2['data'] );

		$got = array_column( array_merge( $p1['data'], $p2['data'] ), 'item_id' );
		$this->assertSame( $want, $got, 'sipariş no sırası, tekrar ve atlama yok' );

		$p3 = Exporter::export( $email, 3 );
		$this->assertSame( array(), $p3['data'] );
		$this->assertTrue( $p3['done'] );
	}

	/**
	 * Her iki depolamada çalışır.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_erase_clears_row_and_order_meta_without_woo_anonymisation( bool $hpos ): void {
		$this->use_storage( $hpos );
		update_option( 'woocommerce_erasure_request_removes_order_data', 'no' );
		$oid  = $this->make_order( 'ayse@example.test' );
		$row  = $this->make_row( $oid, 'ayse@example.test' );
		$lone = $this->make_order( 'ayse@example.test' );
		$keep = $this->make_order( 'baska@example.test' );

		$out = Eraser::erase( 'ayse@example.test' );

		$this->assertTrue( $out['items_removed'] );
		$this->assertFalse( $out['items_retained'] );
		$this->assertTrue( $out['done'] );
		$this->assertNull( $this->raw_answers( $row ) );
		$this->assertSame( '', $this->raw_row( $row )['customer_email'] );
		$this->assertSame( '', self::meta( $oid ) );
		$this->assertSame( '', self::meta( $lone ), 'satırsız sipariş de fatura e-postasıyla bulunur' );
		$this->assertNotSame( '', self::meta( $keep ), 'başkasının siparişi kalır' );
		$this->assertSame( 'Danışmanlık, 1 Aralık', Fresh::order( $oid )->get_meta( '_mhmappt_label' ), 'sipariş geçmişi kalır' );

		$again = Eraser::erase( 'ayse@example.test' );
		$this->assertFalse( $again['items_removed'] );
		$this->assertTrue( $again['done'], 'iki liste de boşalınca done' );
	}

	/**
	 * Her iki depolamada çalışır.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_erase_reports_persistent_failure_and_finishes( bool $hpos ): void {
		$this->use_storage( $hpos );
		$bad  = $this->make_order( 'ayse@example.test' );
		$good = $this->make_order( 'ayse@example.test' );
		$this->poison( array( $bad ) );

		$out = Eraser::erase( 'ayse@example.test' );

		$this->assertTrue( $out['items_retained'] );
		$this->assertTrue( $out['done'], 'WP aracı sonsuza dek sayfa istemez' );
		$this->assertStringContainsString( '#' . $bad, implode( ' ', $out['messages'] ) );
		$this->assertStringContainsString( 'Remove them manually', implode( ' ', $out['messages'] ) );
		$this->assertSame( '', self::meta( $good ), 'sağlam sipariş yine de temizlenir' );
	}

	/**
	 * Her iki depolamada çalışır.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_retention_clears_row_meta_and_orphan_but_not_order_of_recent_row( bool $hpos ): void {
		$this->use_storage( $hpos );
		$oid    = $this->make_order( 'eski@example.test' );
		$row    = $this->make_row( $oid, 'eski@example.test' );
		$orphan = $this->make_order( 'yetim@example.test' );
		$fresh  = $this->make_order( 'yeni@example.test', '2026-11-01T07:00:00Z' );
		// Satırı yeni, siparişi eski: 1. tur dokunmaz, 2. tur satırı olan siparişe dokunmaz.
		$held_order = $this->make_order( 'tutulan@example.test' );
		$held_row   = $this->make_row( $held_order, 'tutulan@example.test', '2026-12-05T07:00:00Z', 1 );

		Retention::run();

		$this->assertNull( $this->raw_answers( $row ) );
		$this->assertSame( '', $this->raw_row( $row )['customer_email'] );
		$this->assertSame( '', self::meta( $oid ), '1. tur siparişin metasını da siler' );
		$this->assertSame( '', self::meta( $orphan ), '2. tur: satırsız eski sipariş' );
		$this->assertNotSame( '', self::meta( $fresh ), 'eşiği geçmemiş sipariş' );
		$this->assertNotSame( '', self::meta( $held_order ), 'satırı olan siparişin metasına 2. tur dokunmaz' );
		$this->assertNotNull( $this->raw_answers( $held_row ) );
		$this->assertSame( 'Danışmanlık, 1 Aralık', Fresh::order( $oid )->get_meta( '_mhmappt_label' ) );
	}

	/**
	 * Her iki depolamada çalışır.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_retention_orphan_round_skips_failed_orders_and_advances( bool $hpos ): void {
		$this->use_storage( $hpos );
		$bad = array();
		for ( $i = 0; $i < 100; $i++ ) {
			$bad[] = $this->make_order( 'yetim@example.test' );
		}
		$tail = array( $this->make_order( 'yetim@example.test' ), $this->make_order( 'yetim@example.test' ) );
		$this->poison( $bad );

		$cleared = Retention::run();

		foreach ( $tail as $id ) {
			$this->assertSame( '', self::meta( $id ), 'başarısız 100 sipariş turu tıkamaz' );
		}
		$this->assertSame( 2, $cleared );
	}

	/**
	 * Her iki depolamada çalışır.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_failed_meta_removal_keeps_row_full_and_retries_next_run( bool $hpos ): void {
		$this->use_storage( $hpos );
		$oid = $this->make_order( 'eski@example.test' );
		$row = $this->make_row( $oid, 'eski@example.test' );
		$this->poison( array( $oid ) );

		Retention::run();

		$this->assertNotNull( $this->raw_answers( $row ), 'satır dolu' );
		$this->assertSame( 'eski@example.test', $this->raw_row( $row )['customer_email'] );
		$this->assertSame( 0, $this->marker_count( $row ), 'işaret olayı da yazılmadı' );

		remove_action( 'deleted_order_meta', array( $this, 'poison_hook' ), 10 );
		Retention::run();

		$this->assertNull( $this->raw_answers( $row ) );
		$this->assertSame( '', $this->raw_row( $row )['customer_email'] );
		$this->assertSame( 1, $this->marker_count( $row ), 'işaret, scrubPersonal ile aynı işlemde' );
	}

	/**
	 * Bekleyen devam işi sayısı.
	 */
	private function pending_more(): int {
		return count(
			as_get_scheduled_actions(
				array(
					'hook'     => Retention::HOOK_MORE,
					'group'    => 'mhmappt',
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 5,
				),
				'ids'
			)
		);
	}

	/**
	 * Her satır yazımı kalıcı olarak başarısızken tur sınırı aşılsa da devam işi kurulmaz (5 dakikada bir sonsuz döngü yok).
	 */
	public function test_no_continuation_job_when_every_write_fails(): void {
		$this->make_bookings( 2001, 'eski@example.test', self::OLD );
		$break = static function ( $query ) {
			return str_contains( (string) $query, 'SET customer_name' ) ? 'SELECT * FROM mhmappt_no_such_table' : $query;
		};
		add_filter( 'query', $break );
		try {
			$this->assertSame( 0, Retention::run() );
		} finally {
			remove_filter( 'query', $break );
		}
		$this->assertSame( 0, $this->pending_more(), 'ilerleme yokken devam işi yok' );
	}

	/**
	 * Tersi (1.2.1 davranışı): ilerleme varken tur sınırı aşılırsa devam işi kurulur.
	 */
	public function test_continuation_job_is_scheduled_when_progress_was_made_and_cap_hit(): void {
		global $wpdb;
		$this->make_bookings( 2001, 'eski@example.test', self::OLD );
		// Bir kez yük altında 1569 sayıldı (12-17, nedeni bulunamadı): düşerse satır mı eksik, yazım mı başarısız ayrılsın.
		$left = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE customer_name <> '' AND ends_at < '2024-11-16 06:00:00'", Schema::table( 'reservations' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test ölçümü.
		$this->assertSame( 2001, $left(), 'kurulum: eşik öncesi dolu satır' );

		$done = Retention::run();

		$this->assertSame( 1, $left(), "kalan dolu satır; run() = {$done}; son DB hatası: {$wpdb->last_error}" );
		$this->assertSame( 2000, $done );

		$this->assertSame( 1, $this->pending_more() );
	}

	/**
	 * Her iki depolamada çalışır.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_deleted_order_row_is_anonymised( bool $hpos ): void {
		$this->use_storage( $hpos );
		$oid = $this->make_order( 'eski@example.test' );
		$row = $this->make_row( $oid, 'eski@example.test' );
		Fresh::order( $oid )?->delete( true );

		$this->assertTrue( Anonymiser::scrubOrderAnswers( $oid ), 'sipariş yok = başarı' );
		Retention::run();

		$this->assertSame( '', $this->raw_row( $row )['customer_email'] );
		$this->assertNull( $this->raw_answers( $row ) );
	}

	/**
	 * 100'den fazla sipariş hata atmadan metasını KORUR (eşleşmede kalır): koşu biter, sonraki siparişler temizlenir.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_retention_orphan_round_survives_orders_that_silently_keep_their_meta( bool $hpos ): void {
		$this->use_storage( $hpos );
		$bad = array();
		for ( $i = 0; $i < 105; $i++ ) {
			$bad[] = $this->make_order( 'yetim@example.test' );
		}
		$tail = array( $this->make_order( 'yetim@example.test' ), $this->make_order( 'yetim@example.test' ), $this->make_order( 'yetim@example.test' ) );
		$this->restore_after_delete( $bad );

		$cleared = Retention::run();

		foreach ( $tail as $id ) {
			$this->assertSame( '', self::meta( $id ), 'meta\'sını koruyan 105 sipariş turu tıkamaz' );
		}
		$this->assertNotSame( '', self::meta( $bad[0] ), 'başarısız sipariş metasını korur (sessizce)' );
		$this->assertNotSame( '', self::meta( $bad[104] ) );
		$this->assertSame( 3, $cleared );
	}

	/**
	 * Her iki depolamada çalışır.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_poison_order_does_not_block_the_batch_or_later_batches( bool $hpos ): void {
		$this->use_storage( $hpos );
		$bad     = $this->make_order( 'eski@example.test' );
		$bad_row = $this->make_row( $bad, 'eski@example.test', self::OLD, 0 );
		$ids     = array();
		for ( $i = 1; $i <= 101; $i++ ) {
			$ids[] = $this->make_row( 0, 'eski@example.test', self::OLD, $i );
		}
		$this->poison( array( $bad ) );
		add_filter( 'woocommerce_logger_log_message', array( $this, 'capture_log' ) );

		Retention::run();

		$this->assertSame( 'eski@example.test', $this->raw_row( $bad_row )['customer_email'], 'yalnız zehirli siparişin satırı dolu' );
		foreach ( $ids as $id ) {
			$this->assertSame( '', $this->raw_row( $id )['customer_email'], 'sonraki partiler de anonimleşir' );
		}
		$log = implode( "\n", $this->logged );
		$this->assertStringContainsString( (string) $bad, $log );
		$this->assertStringNotContainsString( 'eski@example.test', $log );
		$this->assertStringNotContainsString( 'Kapıda', $log );
	}

	/**
	 * Her iki depolamada çalışır.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos HPOS.
	 */
	public function test_on_order_removes_meta_with_and_without_rows( bool $hpos ): void {
		$this->use_storage( $hpos );
		$with = $this->make_order( 'ayse@example.test' );
		$row  = $this->make_row( $with, 'ayse@example.test', '2026-12-05T07:00:00Z' );
		$none = $this->make_order( 'ayse@example.test' );

		do_action( 'woocommerce_privacy_remove_order_personal_data', Fresh::order( $with ) );
		do_action( 'woocommerce_privacy_remove_order_personal_data', Fresh::order( $none ) );

		$this->assertSame( '', self::meta( $with ) );
		$this->assertSame( '', self::meta( $none ) );
		$this->assertNull( $this->raw_answers( $row ) );
		$this->assertSame( '', $this->raw_row( $row )['customer_email'] );
	}
}
