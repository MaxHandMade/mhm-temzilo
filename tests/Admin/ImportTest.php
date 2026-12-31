<?php
/**
 * CSV içe aktarma uçları (`POST /admin/import`, `POST /admin/import/rows`, `DELETE /admin/import/{id}`).
 *
 * Takvim (CheckoutFixtures): donuk saat Pzt 2026-11-16 09:00 İstanbul (06:00Z); hafta içi 10:00–12:00; hizmet 30 dk.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Admin;

use MhmTemzilo\Admin\Csv;
use MhmTemzilo\Admin\ImportState;
use MhmTemzilo\Availability\RestController as Availability;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\EventLog;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\ExceptionRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\MailFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test yardımcıları özel tabloları doğrudan okur; tablo adları Schema'dan.

class ImportTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;
	use MailFixtures;

	private const NS = '/mhmtemzilo/v1/admin/import';

	private int $admin = 0;

	private int $pid = 0;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
		$this->set_up_mail();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->pid = $this->bookable();
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		$this->tear_down_mail();
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	/**
	 * İstek (gövde JSON; `api-fetch` DELETE'i de JSON gövdeyle gönderir).
	 *
	 * @param string              $method Yöntem.
	 * @param string              $path   Yol.
	 * @param array<string,mixed> $params Gövde.
	 */
	private function call( string $method, string $path, array $params = array() ): \WP_REST_Response {
		$r = new \WP_REST_Request( $method, self::NS . $path );
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( (string) wp_json_encode( $params ) );
		return rest_do_request( $r );
	}

	private function begin( int $total, bool $notify = true ): \WP_REST_Response {
		return $this->call(
			'POST',
			'',
			array(
				'total'  => $total,
				'notify' => $notify,
			)
		);
	}

	private function start( int $total = 10, bool $notify = true ): string {
		$res = $this->begin( $total, $notify );
		$this->assertSame( 201, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		return (string) $res->get_data()['import_id'];
	}

	/**
	 * Dosya satırı.
	 *
	 * @param int                 $line  Satır numarası.
	 * @param string              $start Başlangıç.
	 * @param array<string,mixed> $over  Ezmeler.
	 * @return array<string,mixed>
	 */
	private function row( int $line, string $start, array $over = array() ): array {
		return $over + array(
			'line'       => $line,
			'product_id' => $this->pid,
			'start'      => $start,
			'name'       => 'Kişi ' . $line,
			'phone'      => '0555 000 00 ' . $line,
			'email'      => "kisi{$line}@example.test",
		);
	}

	/**
	 * Satırları gönderir.
	 *
	 * @param list<array<string,mixed>> $rows   Satırlar.
	 * @param string|null               $import İçe aktarma (null = deneme).
	 */
	private function send( array $rows, ?string $import = null ): \WP_REST_Response {
		return $this->call(
			'POST',
			'/rows',
			array(
				'dry_run' => null === $import,
				'rows'    => $rows,
			) + ( null === $import ? array() : array( 'import_id' => $import ) )
		);
	}

	/**
	 * Satırların sonucu: satır → "sonuç" ya da "sonuç:neden".
	 *
	 * @param list<array<string,mixed>> $rows   Satırlar.
	 * @param string|null               $import İçe aktarma (null = deneme).
	 * @return array<int,string>
	 */
	private function results( array $rows, ?string $import = null ): array {
		$res = $this->send( $rows, $import );
		$this->assertSame( 200, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$out = array();
		foreach ( $res->get_data()['rows'] as $r ) {
			$out[ $r['line'] ] = $r['result'] . ( '' === $r['reason'] ? '' : ':' . $r['reason'] );
		}
		return $out;
	}

	private function undo( string $import, int $after = 0 ): \WP_REST_Response {
		return $this->call( 'DELETE', '/' . $import, array( 'after' => $after ) );
	}

	public function test_only_the_shop_manager_may_import(): void {
		$import = $this->start();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->assertSame( 403, $this->begin( 1 )->get_status() );
		$this->assertSame( 403, $this->send( array( $this->row( 2, '2026-11-17T10:00' ) ), $import )->get_status() );
		$this->assertSame( 403, $this->send( array( $this->row( 2, '2026-11-17T10:00' ) ) )->get_status() );
		$this->assertSame( 403, $this->undo( $import )->get_status() );
		$this->assertSame( 0, self::rows( 'reservations' ) );
	}

	public function test_limits_of_one_request_and_one_import(): void {
		$rows = array();
		for ( $i = 2; $i <= 27; $i++ ) {
			$rows[] = $this->row( $i, '2026-11-17T10:00' );
		}
		$this->assertSame( 400, $this->send( $rows )->get_status(), '26 satır' );
		$this->assertSame( 400, $this->send( array() )->get_status(), 'boş' );
		$this->assertSame( 413, $this->send( array( $this->row( 2, '2026-11-17T10:00', array( 'name' => str_repeat( 'a', 65536 ) ) ) ) )->get_status() );
		$this->assertSame( 400, $this->begin( 2001 )->get_status() );
	}

	public function test_a_dry_run_names_every_reason_and_writes_nothing(): void {
		ExceptionRepository::add(
			array(
				'date' => '2026-11-18',
				'type' => 'closed',
			)
		);
		$this->rival( $this->pid, '2026-11-17T07:00:00Z' );
		$before = self::rows( 'reservations' );
		$events = self::rows( 'events' );
		$cases  = array(
			'ok'           => $this->row( 2, '2026-11-17T10:30' ),
			'ok '          => $this->row( 3, '2026-11-17T08:00:00Z' ),
			'skip:past'    => $this->row( 4, '2026-11-13T10:00', array( 'name' => '' ) ),
			'bad:taken'    => $this->row( 5, '2026-11-17T10:00' ),
			'bad:outside'  => $this->row( 6, '2026-11-17T13:00' ),
			'bad:closed'   => $this->row( 7, '2026-11-18T10:00' ),
			'bad:grid'     => $this->row( 8, '2026-11-17T10:10' ),
			'bad:name'     => $this->row( 9, '2026-11-17T10:30', array( 'name' => ' ' ) ),
			'bad:email'    => $this->row( 10, '2026-11-17T10:30', array( 'email' => 'a b@example.com' ) ),
			'bad:text'     => $this->row( 11, '2026-11-17T10:30', array( 'name' => 'Ali <b>Veli</b>' ) ),
			'bad:text '    => $this->row( 12, '2026-11-17T10:30', array( 'phone' => str_repeat( '5', 61 ) ) ),
			'bad:text  '   => $this->row( 13, '2026-11-17T10:30', array( 'name' => str_repeat( 'ş', 191 ) ) ),
			'bad:time'     => $this->row( 14, '2026-02-31T10:30' ),
			'bad:time '    => $this->row( 15, '17.11.2026 10:30' ),
			'bad:end'      => $this->row( 16, '2026-11-17T10:30', array( 'end' => '2026-11-17T10:00' ) ),
			'bad:longer'   => $this->row( 17, '2026-11-17T10:30', array( 'end' => '2026-11-17T11:15' ) ),
			'ok   '        => $this->row( 18, '2026-11-17T10:30', array( 'end' => '2026-11-17T10:45' ) ),
			'bad:service'  => $this->row( 19, '2026-11-17T10:30', array( 'product_id' => 999999 ) ),
			'bad:service ' => $this->row( 20, '2026-11-17T10:30', array( 'product_id' => $this->plain_product() ) ),
		);
		$this->assertSame( array_map( 'trim', array_keys( $cases ) ), array_values( $this->results( array_values( $cases ) ) ) );
		$this->assertSame( $before, self::rows( 'reservations' ) );
		$this->assertSame( $events, self::rows( 'events' ) );
		$this->assertFalse( get_option( ImportState::OPTION ) );
	}

	public function test_the_answer_carries_the_site_time_and_the_lengths(): void {
		$rows = $this->send(
			array(
				$this->row( 2, '2026-11-17T10:30', array( 'end' => '2026-11-17T10:45' ) ),
				$this->row( 3, '2026-11-17T09:00:00+01:00' ),
				$this->row( 4, '2026-11-17T10:30', array( 'end' => '2026-11-17T11:15' ) ),
			)
		)->get_data()['rows'];
		$this->assertSame( array( '2026-11-17T07:30:00Z', '2026-11-17T10:30', 15, 30 ), array( $rows[0]['start'], $rows[0]['local'], $rows[0]['file_minutes'], $rows[0]['minutes'] ) );
		$this->assertSame( array( '2026-11-17T08:00:00Z', '2026-11-17T11:00' ), array( $rows[1]['start'], $rows[1]['local'] ) );
		$this->assertSame( array( 45, 30 ), array( $rows[2]['file_minutes'], $rows[2]['minutes'] ) );
	}

	/** Saatlerin değiştiği gün: olmayan ve iki kez yaşanan yerel saat okunamaz, kesin an okunur. */
	public function test_clock_change_days(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->assertSame(
			array(
				2 => 'bad:time',
				3 => 'bad:time',
				4 => 'bad:outside',
				5 => 'bad:closed',
			),
			$this->results(
				array(
					$this->row( 2, '2027-03-28T02:30' ),
					$this->row( 3, '2027-10-31T02:30' ),
					$this->row( 4, '2027-10-29T02:30' ),
					$this->row( 5, '2027-10-31T00:30:00Z' ),
				)
			)
		);
	}

	public function test_rows_are_written_without_mails_and_with_a_reminder(): void {
		Rules::save( array( 'reminderOn' => true ) );
		$import = $this->start();
		$res    = $this->send( array( $this->row( 2, '2026-11-18T10:00' ), $this->row( 3, '2026-11-18T10:30', array( 'email' => '' ) ) ), $import )->get_data()['rows'];
		$this->assertSame( array( 'ok', 'ok' ), array_column( $res, 'result' ) );
		$r = ReservationRepository::find( $res[0]['id'] );
		$this->assertSame( array( 'confirmed', 'manual', null, 'Kişi 2', 'kisi2@example.test' ), array( $r->status, $r->paymentState, $r->orderId, $r->customerName, $r->customerEmail ) );
		$this->assertSame( array(), $this->sent, 'ne müşteriye ne mağazaya onay' );
		$this->assertCount( 1, $this->reminder_jobs( $res[0]['id'] ) );
		$this->assertTrue( ReservationRepository::customerNotify( $res[0]['id'] ) );
	}

	public function test_without_the_box_no_reminder_and_no_later_mail(): void {
		Rules::save( array( 'reminderOn' => true ) );
		$import = $this->start( 1, false );
		$id     = $this->send( array( $this->row( 2, '2026-11-18T10:00' ) ), $import )->get_data()['rows'][0]['id'];
		$this->assertFalse( ReservationRepository::customerNotify( $id ) );
		$this->assertSame( array(), $this->sent );
	}

	public function test_the_same_file_twice_adds_nothing_the_second_time(): void {
		$rows   = array( $this->row( 2, '2026-11-17T10:00' ), $this->row( 3, '2026-11-17T10:30' ) );
		$first  = array(
			2 => 'ok',
			3 => 'ok',
		);
		$second = array(
			2 => 'skip:exists',
			3 => 'skip:exists',
		);
		$this->assertSame( $first, $this->results( $rows, $this->start() ) );
		$this->assertSame( $second, $this->results( $rows ), 'denemede de' );
		$this->assertSame( $second, $this->results( $rows, $this->start() ) );
		$this->assertSame( 2, self::rows( 'reservations' ) );
	}

	/** Yanıtı kaybolan parti yinelenir: aynı satırlar kendi kimlikleriyle "eklendi" döner, ikinci kez yazılmaz. */
	public function test_a_repeated_batch_answers_with_what_it_already_wrote(): void {
		$rows   = array( $this->row( 2, '2026-11-17T10:00' ), $this->row( 3, '2026-11-17T10:30' ) );
		$import = $this->start();
		$first  = $this->send( $rows, $import )->get_data();
		$this->assertSame( $first, $this->send( $rows, $import )->get_data() );
		$this->assertSame( 2, self::rows( 'reservations' ) );
	}

	/** COMMIT'ten sonra ölen istek: satır yazılmış, içe aktarma kimliğini taşıyor; yineleme onu bulur, geri alma da. */
	public function test_a_request_that_dies_after_commit_leaves_a_marked_row(): void {
		$import = $this->start();
		$die    = static function (): void {
			throw new \RuntimeException( 'öldü' );
		};
		add_action( 'mhmtemzilo_reservation_status', $die, 1 );
		$this->assertSame( array( 2 => 'ok' ), $this->results( array( $this->row( 2, '2026-11-17T10:00' ) ), $import ) );
		remove_action( 'mhmtemzilo_reservation_status', $die, 1 );
		$this->assertSame( array( 2 => 'ok' ), $this->results( array( $this->row( 2, '2026-11-17T10:00' ) ), $import ) );
		$this->assertSame( 1, self::rows( 'reservations' ) );
		$this->assertSame( 1, $this->undo( $import )->get_data()['deleted'] );
	}

	/** Bir satırın kendisi hata verirse öteki satırlar yazılır. */
	public function test_one_failing_row_does_not_stop_the_batch(): void {
		$import = $this->start();
		$break  = static fn( string $q ): string => str_starts_with( $q, 'INSERT' ) && str_contains( $q, 'kisi2@' ) ? 'INSERT INTO yok_boyle_tablo VALUES (1)' : $q;
		add_filter( 'query', $break );

		$got = $this->results( array( $this->row( 2, '2026-11-17T10:00' ), $this->row( 3, '2026-11-17T10:30' ) ), $import );
		remove_filter( 'query', $break );
		$this->assertSame(
			array(
				2 => 'bad:failed',
				3 => 'ok',
			),
			$got
		);
	}

	public function test_two_rows_on_one_time(): void {
		$rows = array( $this->row( 2, '2026-11-17T10:00' ), $this->row( 3, '2026-11-17T10:00' ), $this->row( 4, '2026-11-17T10:00' ) );
		$this->assertSame(
			array(
				2 => 'ok',
				3 => 'bad:taken',
				4 => 'bad:taken',
			),
			$this->results( $rows, $this->start() )
		);
		$this->pid = $this->bookable();
		$this->set_capacity( $this->pid, 2 );
		$rows = array( $this->row( 2, '2026-11-17T11:00' ), $this->row( 3, '2026-11-17T11:00' ), $this->row( 4, '2026-11-17T11:00' ) );
		$this->assertSame(
			array(
				2 => 'ok',
				3 => 'ok',
				4 => 'bad:taken',
			),
			$this->results( $rows, $this->start() )
		);
	}

	/** Denetim ile yazma arasında müşteri saati alır: satır reddedilir, müşterinin randevusu durur. */
	public function test_a_customer_who_was_faster_keeps_the_time(): void {
		$rows = array( $this->row( 2, '2026-11-17T10:00' ) );
		$this->assertSame( array( 2 => 'ok' ), $this->results( $rows ) );
		$import = $this->start();
		$rival  = $this->rival( $this->pid, '2026-11-17T07:00:00Z' );
		$this->assertSame( array( 2 => 'bad:taken' ), $this->results( $rows, $import ) );
		$this->assertSame( 'confirmed', $this->row_status( $rival ) );
	}

	private function row_status( int $id ): string {
		$r = ReservationRepository::find( $id );
		return null === $r ? '' : $r->status;
	}

	public function test_a_formula_is_stored_as_text_and_leaves_protected(): void {
		$name   = '=HYPERLINK("http://example.test","x")';
		$import = $this->start();
		$id     = $this->send( array( $this->row( 2, '2026-11-17T10:00', array( 'name' => $name ) ) ), $import )->get_data()['rows'][0]['id'];
		$this->assertSame( $name, ReservationRepository::find( $id )->customerName );
		$this->assertStringContainsString( '"\'=HYPERLINK(""http://example.test"",""x"")"', Csv::build( array() ) );
	}

	/** Süresi geçmiş havale tutması aynı saatte: sahibine olağan süre doldu e-postası, içe aktarılana hiçbir şey. */
	public function test_an_expired_transfer_hold_gives_way(): void {
		[ $order ] = $this->booked_order( 'bacs', 'held', 'awaiting_transfer', '-1 minute' );

		$this->sent = array();
		$this->assertSame( array( 2 => 'ok' ), $this->results( array( $this->row( 2, '2026-11-17T10:00' ) ), $this->start() ) );
		$this->assertSame( array( 'expired' ), array_map( static fn( $r ): string => $r->status, ReservationRepository::forOrder( $order ) ) );
		$this->assertNotContains( 'kisi2@example.test', array_column( $this->sent, 'to' ) );
		$this->assertSame( array(), $this->sent_of( 'mhmappt_customer_confirmed' ) );
	}

	public function test_a_newer_import_or_another_user_ends_this_one(): void {
		$rows = array( $this->row( 2, '2026-11-17T10:00' ) );
		$old  = $this->start();
		$new  = $this->start();
		$this->assertSame( 409, $this->send( $rows, $old )->get_status() );
		$this->assertSame( 409, $this->undo( $old )->get_status() );
		$this->assertSame( 400, $this->send( $rows, '' )->get_status(), 'kimliksiz yazma' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 409, $this->send( $rows, $new )->get_status() );
		$this->assertSame( 409, $this->undo( $new )->get_status() );
		$this->assertSame( 0, self::rows( 'reservations' ) );
	}

	/** Önbelleği bayat bir istek de güncel içe aktarmayı görür: seçenek veritabanından okunur. */
	public function test_the_current_import_is_read_from_the_database(): void {
		$old = $this->start();
		$raw = get_option( ImportState::OPTION );
		$this->start();
		wp_cache_set( ImportState::OPTION, $raw, 'options' );
		$this->assertSame( 409, $this->send( array( $this->row( 2, '2026-11-17T10:00' ) ), $old )->get_status() );
	}

	public function test_a_busy_lock_is_503_and_writes_nothing(): void {
		$import = $this->start();
		$busy   = static fn( string $q ): string => str_contains( $q, 'GET_LOCK' ) && str_contains( $q, 'mhmtemzilo_import' ) ? 'SELECT 0' : $q;
		add_filter( 'query', $busy );

		$codes = array(
			$this->begin( 1 )->get_status(),
			$this->send( array( $this->row( 2, '2026-11-17T10:00' ) ), $import )->get_status(),
			$this->undo( $import )->get_status(),
		);
		$this->assertSame( 200, $this->send( array( $this->row( 2, '2026-11-17T10:00' ) ) )->get_status(), 'deneme kilit istemez' );
		remove_filter( 'query', $busy );
		$this->assertSame( array( 503, 503, 503 ), $codes );
		$this->assertSame( 0, self::rows( 'reservations' ) );
	}

	/** Takvim kilidi meşgulse de 503: ekran partiyi yineler, yazılmış satırlar iki kez sayılmaz. */
	public function test_a_busy_calendar_is_503(): void {
		$import = $this->start();
		$busy   = static fn( string $q ): string => str_contains( $q, 'GET_LOCK' ) && str_contains( $q, 'mhmtemzilo_res_' ) ? 'SELECT 0' : $q;
		add_filter( 'query', $busy );

		$res = $this->send( array( $this->row( 2, '2026-11-17T10:00' ) ), $import );
		remove_filter( 'query', $busy );
		$this->assertSame( 503, $res->get_status() );
		$this->assertSame( array( 2 => 'ok' ), $this->results( array( $this->row( 2, '2026-11-17T10:00' ) ), $import ) );
	}

	public function test_row_2001_is_refused_by_what_was_written(): void {
		$import = $this->start( 2000 );
		$this->fake_events( $import, 1999 );
		$this->assertSame(
			array(
				5000 => 'ok',
				5001 => 'bad:limit',
			),
			$this->results( array( $this->row( 5000, '2026-11-17T10:00' ), $this->row( 5001, '2026-11-17T10:30' ) ), $import )
		);
	}

	/**
	 * Satırı olmayan yazma olayları (sayım ve imleç denemeleri).
	 *
	 * @param string $import İçe aktarma.
	 * @param int    $count  Sayı.
	 */
	private function fake_events( string $import, int $count ): void {
		global $wpdb;
		$values = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$data     = wp_json_encode(
				array(
					'from'   => '',
					'to'     => 'confirmed',
					'notify' => true,
					'import' => $import,
					'line'   => 10 + $i,
				)
			);
			$values[] = $wpdb->prepare( '(%d, %s, %s, %s, %s)', 900000 + $i, 'status', '1', $data, '2026-11-16 06:00:00' );
		}
		$wpdb->query( 'INSERT INTO ' . Schema::table( 'events' ) . ' (reservation_id, type, actor, data, created_at) VALUES ' . implode( ',', $values ) );
	}

	public function test_undo_deletes_the_untouched_rows_and_their_reminders(): void {
		Rules::save( array( 'reminderOn' => true ) );
		$hand       = $this->rival( $this->pid, '2026-11-18T07:00:00Z' );
		$this->sent = array(); // Elle eklenenin kendi onayı.
		$import     = $this->start();
		$ids        = array_column( $this->send( array( $this->row( 2, '2026-11-18T10:30' ), $this->row( 3, '2026-11-18T11:00' ) ), $import )->get_data()['rows'], 'id' );
		ReservationRepository::reschedule( $ids[1], new \DateTimeImmutable( '2026-11-18T08:30:00Z' ), true, false, 0, 'admin' );
		$version = get_option( Availability::VERSION_OPTION );
		$res     = $this->undo( $import );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( array( 1, 1, true ), array( $data['deleted'], $data['kept'], $data['done'] ) );
		$this->assertNull( ReservationRepository::find( $ids[0] ) );
		$this->assertSame( array(), EventLog::for( $ids[0] ) );
		$this->assertSame( array(), $this->reminder_jobs( $ids[0] ) );
		$this->assertNotNull( ReservationRepository::find( $ids[1] ) );
		$this->assertNotNull( ReservationRepository::find( $hand ) );
		$this->assertNotSame( $version, get_option( Availability::VERSION_OPTION ), 'müsaitlik önbelleği' );
		$this->assertFalse( get_option( ImportState::OPTION ), 'bitince teklif de kalkar' );
		$this->assertSame( array(), $this->sent, 'geri alma e-posta göndermez' );
	}

	/** Önde 30 kalan satır: imleç üstlerinden geçer, geri alma sona varır. */
	public function test_undo_passes_over_kept_rows(): void {
		$import = $this->start();
		$this->fake_events( $import, 30 );
		$id    = $this->send( array( $this->row( 2, '2026-11-17T10:00' ) ), $import )->get_data()['rows'][0]['id'];
		$first = $this->undo( $import )->get_data();
		$this->assertSame( array( 0, 25, false ), array( $first['deleted'], $first['kept'], $first['done'] ) );
		$this->assertSame( 409, $this->send( array( $this->row( 3, '2026-11-17T10:30' ) ), $import )->get_status(), 'geri alma başladı: artık yazılmaz' );
		$second = $this->undo( $import, $first['after'] )->get_data();
		$this->assertSame( array( 1, 5, true ), array( $second['deleted'], $second['kept'], $second['done'] ) );
		$this->assertNull( ReservationRepository::find( $id ) );
	}

	/** Bağlantı yenilenip kilit düştüyse seçenek başka bir içe aktarmanın olabilir: silinmez, boş kayıt da teklif edilmez. */
	public function test_undo_without_the_lock_leaves_the_option(): void {
		$import = $this->start();
		$this->send( array( $this->row( 2, '2026-11-18T10:30' ) ), $import );
		$lost = static fn( string $q ): string => str_contains( $q, 'IS_USED_LOCK' ) && str_contains( $q, 'mhmtemzilo_import' ) ? 'SELECT 0' : $q;
		add_filter( 'query', $lost );
		$this->undo( $import );
		remove_filter( 'query', $lost );
		$this->assertIsArray( get_option( ImportState::OPTION ) );
		$this->assertNull( ImportState::offer() );
	}

	/** Olay geçmişini okuyan sorguyu bozar (yazma ve `written()` okuması sağlam kalır). */
	private function break_history(): \Closure {
		$break = static fn( string $q ): string => str_starts_with( $q, 'SELECT id, reservation_id, type, actor' ) ? 'SELECT 1 FROM yok_boyle_tablo' : $q;
		add_filter( 'query', $break );
		return $break;
	}

	/** Geçmiş okunamadıysa satır "dokunulmuş" sayılmaz: hata döner, geri alma hakkı durur. */
	public function test_undo_with_an_unreadable_history_can_be_repeated(): void {
		$import = $this->start();
		$id     = $this->send( array( $this->row( 2, '2026-11-18T10:30' ) ), $import )->get_data()['rows'][0]['id'];
		$break  = $this->break_history();
		$res    = $this->undo( $import );
		remove_filter( 'query', $break );
		$this->assertSame( 500, $res->get_status() );
		$this->assertNotNull( ReservationRepository::find( $id ) );
		$this->assertIsArray( get_option( ImportState::OPTION ) );
		$this->assertSame( 1, $this->undo( $import )->get_data()['deleted'] );
	}

	/** "Onay gitti" işareti okunamadıysa e-posta gönderilmez. */
	public function test_an_unreadable_history_sends_no_mail(): void {
		$import = $this->start();
		$seen   = array();
		$listen = static function ( $id, $from, $to, $ctx ) use ( &$seen ): void {
			$seen[] = $ctx['quiet'] ?? null;
		};
		add_action( 'mhmtemzilo_reservation_status', $listen, 10, 4 );
		$break = $this->break_history();
		$got   = $this->results( array( $this->row( 2, '2026-11-18T10:30' ) ), $import );
		remove_filter( 'query', $break );
		$this->rival( $this->pid, '2026-11-18T07:00:00Z' );
		remove_action( 'mhmtemzilo_reservation_status', $listen );
		$this->assertSame( array( 2 => 'ok' ), $got );
		$this->assertSame( array( true, null ), $seen, 'kanca içe aktarmayı ayırt eder' );
		$this->assertNotContains( 'kisi2@example.test', array_column( $this->sent, 'to' ) );
		$this->assertCount( 1, $this->sent, 'yalnız elle eklenenin mağaza bildirimi' );
	}

	/**
	 * Okumayla silme arasına giren değişiklikler.
	 *
	 * @return array<string,array{array<string,mixed>}>
	 */
	public static function late_changes(): array {
		return array(
			'taşındı'  => array( array( 'sequence' => 1 ) ),
			'iptal'    => array( array( 'status' => 'cancelled' ) ),
			'başladı'  => array( array( 'starts_at' => '2026-01-01 08:00:00' ) ),
			'siparişe' => array( array( 'order_id' => 5 ) ),
		);
	}

	/**
	 * Geri alma tek ifadedir ve koşulunu kendi taşır: araya giren değişiklik satırı da doluluğu da korur.
	 *
	 * @dataProvider late_changes
	 * @param array<string,mixed> $change Değişen sütun.
	 */
	public function test_undo_is_one_statement_that_checks_the_row_again( array $change ): void {
		global $wpdb;
		$import  = $this->start();
		$id      = $this->send( array( $this->row( 2, '2026-11-18T10:30' ) ), $import )->get_data()['rows'][0]['id'];
		$deletes = array();
		$race    = static function ( string $q ) use ( &$deletes, &$race, $id, $wpdb, $change ): string {
			if ( str_starts_with( $q, 'DELETE' ) && str_contains( $q, Schema::table( 'occupancy' ) ) ) {
				$deletes[] = $q;
				remove_filter( 'query', $race );
				$wpdb->update( Schema::table( 'reservations' ), $change, array( 'id' => $id ) );
				add_filter( 'query', $race );
			}
			return $q;
		};
		add_filter( 'query', $race );
		$data = $this->undo( $import )->get_data();
		remove_filter( 'query', $race );
		$this->assertSame( array( 0, 1 ), array( $data['deleted'], $data['kept'] ) );
		$this->assertCount( 1, $deletes );
		$this->assertStringContainsString( Schema::table( 'reservations' ), $deletes[0] );
		$this->assertStringContainsString( Schema::table( 'events' ), $deletes[0] );
		$this->assertNotNull( ReservationRepository::find( $id ) );
		$this->assertNotSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reservation_id = %d', Schema::table( 'occupancy' ), $id ) ) );
	}

	public function test_undo_is_offered_for_thirty_days_to_the_same_user(): void {
		$import = $this->start();
		$this->assertNull( ImportState::offer(), 'hiç satır yazılmadı' );
		$this->assertFalse( ImportState::replaces() );
		$this->send( array( $this->row( 2, '2026-11-17T10:00' ) ), $import );
		$offer = ImportState::offer();
		$this->assertSame( array( $import, 1 ), array( $offer['id'], $offer['count'] ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNull( ImportState::offer() );
		$this->assertTrue( ImportState::replaces(), 'başka yöneticininki de uyarı ister' );
		wp_set_current_user( $this->admin );
		Clock::freeze( new \DateTimeImmutable( '2026-12-17T06:00:00Z' ) );
		$this->assertNull( ImportState::offer() );
		$this->assertFalse( ImportState::replaces() );
		$this->assertSame( 409, $this->undo( $import )->get_status() );
	}

	/** Elle ekleme ile içe aktarma aynı girdiye aynı yanıtı verir. */
	public function test_import_and_add_appointment_agree(): void {
		$this->rival( $this->pid, '2026-11-17T07:00:00Z' );
		$other = $this->bookable( array( '_mhmappt_duration' => '60' ) );
		foreach ( array( '2026-11-13T07:00:00Z', '2026-11-17T07:00:00Z', '2026-11-17T07:30:00Z', '2026-11-17T07:40:00Z', '2026-11-17T08:30:00Z', '2026-11-17T09:00:00Z', '2026-11-21T07:00:00Z' ) as $start ) {
			foreach ( array( $this->pid, $other ) as $pid ) {
				$dry  = $this->results( array( $this->row( 2, $start, array( 'product_id' => $pid ) ) ) )[2];
				$req  = new \WP_REST_Request( 'POST', '/mhmtemzilo/v1/admin/appointments' );
				$body = array(
					'product_id' => $pid,
					'slot'       => $start,
					'customer'   => array( 'name' => 'Elle' ),
					'notify'     => false,
				);
				$req->set_header( 'Content-Type', 'application/json' );
				$req->set_body( (string) wp_json_encode( $body ) );
				$res = rest_do_request( $req );
				$this->assertSame( 201 === $res->get_status(), 'ok' === $dry, "{$start} / {$dry} / " . $res->get_status() );
				if ( 201 === $res->get_status() ) {
					ReservationRepository::release( (int) $res->get_data()['id'], 'cancelled' );
				}
			}
		}
	}
}
