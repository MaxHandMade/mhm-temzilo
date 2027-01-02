<?php
/**
 * Çok saatli siparişin yönetici uyarısı: satırlardan birinde veritabanı hatası olursa uyarı eksik saatle gitmez, kaybolmaz.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Lifecycle;

use MhmTemzilo\Lifecycle\PaymentListener;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\MailFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\WcLogCapture;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class ConflictWarningTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;
	use MailFixtures;
	use WcLogCapture;

	private const SLOTS = array( '2026-11-18T07:00:00Z', '2026-11-18T08:00:00Z', '2026-11-18T09:00:00Z' );

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
		$this->set_up_mail();
	}

	public function tear_down(): void {
		$this->tear_down_mail();
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	/**
	 * Ödeme beklenirken saatleri bırakılmış üç saatli sipariş.
	 *
	 * @param list<array{0:string,1:string}> $released Saat sırasıyla yeni durum ve neden.
	 * @return array{0:int,1:list<int>}
	 */
	private function released_order( array $released ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		[ $oid, $ids ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '+24 hours', self::SLOTS );
		$this->order( $oid )->update_status( 'on-hold' );
		foreach ( $released as $i => [ $status, $reason ] ) {
			ReservationRepository::release( $ids[ $i ], $status, array( 'reason' => $reason ) );
		}
		$this->sent = array();
		return array( $oid, $ids );
	}

	/**
	 * Ödeme gelir, satır bir kez yazılamaz; sonra yeniden deneme işi koşar.
	 *
	 * @param int    $oid    Sipariş.
	 * @param int    $broken Yazılamayan satır.
	 * @param string $type   Yazılamayan olay türü.
	 */
	private function pay_with_passing_error( int $oid, int $broken, string $type ): void {
		$break = $this->break_event( $broken, $type, 1 );
		$this->order( $oid )->update_status( 'processing' );
		remove_filter( 'query', $break );
		$this->assertSame( 1, $this->broken_events, 'kurgu: hata gerçekten oluştu' );
		PaymentListener::sync( $oid, 1 );
		PaymentListener::onPaid( $oid ); // Yineleme: yeni uyarı yok.
	}

	/**
	 * Tek uyarı: bütün saatler, tek kanca, tek e-posta.
	 *
	 * @param int       $oid    Sipariş.
	 * @param list<int> $ids    Uyarıda geçmesi gereken rezervasyonlar.
	 * @param string    $reason Neden.
	 */
	private function assert_one_full_warning( int $oid, array $ids, string $reason ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$this->assertSame( array( array( $oid, $ids, $reason ) ), $this->conflicts );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_admin_conflict' ) );
	}

	/**
	 * Ödemeden önce iptal edilen üç saat: hata hangisinde olursa olsun uyarı üçünü de anar.
	 *
	 * @dataProvider provide_row_positions
	 * @param int $broken Hata veren satırın sırası.
	 */
	public function test_cancelled_times_are_all_named_after_a_passing_db_error( int $broken ): void {
		[ $oid, $ids ] = $this->released_order( array_fill( 0, 3, array( 'cancelled', 'admin' ) ) );
		$this->pay_with_passing_error( $oid, $ids[ $broken ], 'admin_cancelled_paid' );

		$this->assert_one_full_warning( $oid, $ids, 'admin_cancelled_paid' );
		$this->assertCount( 1, preg_grep( '/cancelled by an administrator before the payment arrived/', $this->notes( $oid ) ), 'tek not' );
	}

	/**
	 * Yerine yeni sipariş geçmiş üç saat (satırlar `conflict` olur): aynı kural.
	 *
	 * @dataProvider provide_row_positions
	 * @param int $broken Hata veren satırın sırası.
	 */
	public function test_replaced_times_are_all_named_after_a_passing_db_error( int $broken ): void {
		[ $oid, $ids ] = $this->released_order( array_fill( 0, 3, array( 'superseded', 'session' ) ) );
		$this->pay_with_passing_error( $oid, $ids[ $broken ], 'status' );

		$this->assert_one_full_warning( $oid, $ids, 'superseded_paid' );
		foreach ( $ids as $id ) {
			$r = $this->row( $id );
			$this->assertSame( array( 'conflict', 'paid' ), array( $r->status, $r->paymentState ) );
		}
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
	 * İki tür birden: ikinci türdeki hata birincinin uyarısını yutmaz, uyarı yine tek ve birleşiktir.
	 */
	public function test_mixed_warning_stays_combined_after_a_passing_db_error(): void {
		[ $oid, $ids ] = $this->released_order( array( array( 'superseded', 'session' ), array( 'cancelled', 'admin' ), array( 'cancelled', 'admin' ) ) );
		$this->pay_with_passing_error( $oid, $ids[1], 'admin_cancelled_paid' );

		$this->assert_one_full_warning( $oid, $ids, 'superseded_admin_cancelled_paid' );
	}

	/**
	 * Hata kalıcıysa yarım işaret kalmaz; denemeler bitince yönetici siparişe bakması gerektiğini nottan öğrenir.
	 */
	public function test_lasting_db_error_leaves_no_half_marked_rows_and_a_note(): void {
		[ $oid, $ids ] = $this->released_order( array_fill( 0, 3, array( 'superseded', 'session' ) ) );
		$break         = $this->break_event( $ids[1], 'status', PHP_INT_MAX );
		$this->order( $oid )->update_status( 'processing' );
		as_unschedule_all_actions( PaymentListener::SYNC_HOOK );
		PaymentListener::sync( $oid, PaymentListener::MAX_ATTEMPTS );
		remove_filter( 'query', $break );

		$this->assertSame( array( 'superseded', 'superseded', 'superseded' ), array_map( fn( int $id ): string => $this->row( $id )->status, $ids ) );
		$this->assertSame( array(), $this->conflicts );
		$this->assertCount( 1, preg_grep( '/repeated attempts because of an error/', $this->notes( $oid ) ) );
	}

	/**
	 * Satırlardan biri kilitten hemen önce silinirse kalanlar yine bildirilir.
	 */
	public function test_warning_names_the_remaining_times_when_one_row_is_deleted(): void {
		[ $oid, $ids ] = $this->released_order( array_fill( 0, 3, array( 'superseded', 'session' ) ) );
		$deleted       = 0;
		$race          = static function ( $sql ) use ( &$deleted, $ids ) {
			global $wpdb;
			if ( 0 === $deleted && 1 === preg_match( '/mhmappt_reservations\b.* WHERE id = ' . $ids[1] . ' FOR UPDATE/s', (string) $sql ) ) {
				$deleted = -1; // Alttaki silme sorgusu bu süzgece yeniden girer.
				$deleted = (int) $wpdb->delete( \MhmTemzilo\Db\Schema::table( 'reservations' ), array( 'id' => $ids[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test.
			}
			return $sql;
		};
		add_filter( 'query', $race );
		$this->order( $oid )->update_status( 'processing' );
		remove_filter( 'query', $race );

		$this->assertSame( 1, $deleted, 'kurgu: satır gerçekten silindi' );
		$this->assert_one_full_warning( $oid, array( $ids[0], $ids[2] ), 'superseded_paid' );
	}

	/**
	 * Başka bir eklentinin durum dinleyicisi hata verirse işaretler kalıcıdır, uyarı yine bütün saatlerle gider.
	 */
	public function test_warning_goes_out_when_a_status_listener_fails(): void {
		[ $oid, $ids ] = $this->released_order( array_fill( 0, 3, array( 'superseded', 'session' ) ) );
		$boom          = static function (): never {
			throw new \Error( 'dinleyici hatası' );
		};
		$logger        = self::capture_wc_log();
		add_action( 'mhmtemzilo_reservation_status', $boom, 1 );
		try {
			$this->order( $oid )->update_status( 'processing' );
		} finally {
			remove_action( 'mhmtemzilo_reservation_status', $boom, 1 );
			self::release_wc_log();
		}
		PaymentListener::sync( $oid, 1 );

		$this->assert_one_full_warning( $oid, $ids, 'superseded_paid' );
		$this->assertStringContainsString( 'dinleyici hatası', implode( "\n", array_column( $logger->lines, 'message' ) ), 'hata günlükte' );
	}

	/**
	 * Sipariş notu yazılamazsa satırlar işaretli kalır ama uyarı e-postası yine gider.
	 */
	public function test_warning_goes_out_when_the_order_note_fails(): void {
		[ $oid, $ids ] = $this->released_order( array_fill( 0, 3, array( 'cancelled', 'admin' ) ) );
		$thrown        = 0;
		$break         = static function ( $data ) use ( &$thrown ) {
			if ( str_contains( (string) $data['comment_content'], 'MHM Temzilo: payment arrived' ) ) {
				++$thrown;
				throw new \Error( 'not yazılamadı' );
			}
			return $data;
		};
		add_filter( 'woocommerce_new_order_note_data', $break );
		$this->order( $oid )->update_status( 'processing' );
		remove_filter( 'woocommerce_new_order_note_data', $break );
		PaymentListener::sync( $oid, 1 );

		$this->assertSame( 1, $thrown, 'kurgu: hata gerçekten oluştu' );
		$this->assert_one_full_warning( $oid, $ids, 'admin_cancelled_paid' );
	}
}
