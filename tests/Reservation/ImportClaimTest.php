<?php
/**
 * İçe aktarmanın depo sözleşmesi: `claim()`'in `quiet` / `import` / `line` anahtarları, işlem içindeki tekrar denetimi ve
 * `removeImported()`'ın dokunulmamışlık şartı. Yarışlar gerçek ikinci süreçle (`Support\Race`).
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Reservation;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\DuplicateException;
use MhmTemzilo\Reservation\EventLog;
use MhmTemzilo\Reservation\LockBusyException;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\Race;
use MhmTemzilo\Tests\Support\TemziloTestCase;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test yardımcıları özel tabloları doğrudan okur; tablo adları Schema'dan.
// phpcs:disable WordPress.DB.RestrictedFunctions, WordPress.DB.RestrictedClasses -- bağımsız ikinci bağlantı (mysqli) yalnız kilit testi için.

class ImportClaimTest extends TemziloTestCase {

	private const IMPORT = '0123456789abcdef0123456789abcdef';

	/** Grup hizmeti (kapasite 3). */
	private const GROUP = 31;

	public function set_up(): void {
		parent::set_up();
		Clock::freeze( self::utc( '2026-11-10 12:00:00' ) );
	}

	private static function utc( string $s ): \DateTimeImmutable {
		return new \DateTimeImmutable( $s, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * İçe aktarılan satırın isteği.
	 *
	 * @param array<string,mixed>  $over Ezmeler.
	 * @param array<string,string> $who  Müşteri ezmeleri.
	 * @return array<string,mixed>
	 */
	private static function req( array $over = array(), array $who = array() ): array {
		return $over + array(
			'calendars'     => array( 1 ),
			'product_id'    => 11,
			'product_name'  => 'Saç kesimi',
			'slots'         => array( self::utc( '2026-11-17 07:00:00' ) ),
			'duration'      => 30,
			'buffer'        => 0,
			'status'        => 'confirmed',
			'payment_state' => 'manual',
			'customer'      => $who + array(
				'name'  => 'Elif Aydın',
				'email' => 'elif@example.test',
				'phone' => '0555 010 20 30',
			),
			'quiet'         => true,
			'import'        => self::IMPORT,
			'line'          => 2,
		);
	}

	private static function rows( string $short ): int {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( $short ) );
	}

	public function test_the_creation_event_carries_the_import_and_the_mail_mark_is_in_the_same_write(): void {
		$id     = ReservationRepository::claim( self::req( array( 'notify' => false ) ) )[0];
		$events = EventLog::for( $id );
		$this->assertSame( array( 'status', 'mailed_confirmed' ), array_column( $events, 'type' ) );
		$this->assertSame(
			array(
				'from'   => '',
				'to'     => 'confirmed',
				'notify' => false,
				'import' => self::IMPORT,
				'line'   => 2,
			),
			$events[0]['data']
		);
		$this->assertSame(
			array(
				'sequence' => 0,
				'quiet'    => true,
			),
			$events[1]['data']
		);
	}

	public function test_a_claim_without_the_new_keys_writes_what_it_always_wrote(): void {
		$req = self::req();
		unset( $req['quiet'], $req['import'], $req['line'] );
		$id     = ReservationRepository::claim( $req )[0];
		$events = EventLog::for( $id );
		$this->assertSame(
			array(
				'from'   => '',
				'to'     => 'confirmed',
				'notify' => true,
			),
			$events[0]['data']
		);
		$this->assertNotContains( true, array_column( array_column( $events, 'data' ), 'quiet' ), 'quiet işareti yalnız istenince yazılır' );
	}

	public function test_the_row_is_not_written_when_the_mail_mark_cannot_be(): void {
		$break = static fn( string $q ): string => str_contains( $q, 'mailed_confirmed' ) && str_starts_with( $q, 'INSERT' ) ? 'INSERT INTO yok_boyle_tablo VALUES (1)' : $q;
		add_filter( 'query', $break );
		try {
			ReservationRepository::claim( self::req() );
			$this->fail( 'işaret yazılamadı ama satır yazıldı' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'mhmtemzilo_db_error', $e->getMessage() );
		} finally {
			remove_filter( 'query', $break );
		}
		$this->assertSame( 0, self::rows( 'reservations' ) );
		$this->assertSame( 0, self::rows( 'occupancy' ) );
	}

	/**
	 * Müşteri.
	 *
	 * @param string $name  Ad.
	 * @param string $phone Telefon.
	 * @param string $email E-posta.
	 * @return array<string,string>
	 */
	private static function who( string $name, string $phone, string $email ): array {
		return array(
			'name'  => $name,
			'phone' => $phone,
			'email' => $email,
		);
	}

	/**
	 * Kayıtlı müşteri, gelen müşteri, aynı mı sayılır.
	 *
	 * @return array<string,array{0:array<string,string>,1:array<string,string>,2:bool}>
	 */
	public static function customers(): array {
		$elif = self::who( 'Elif Aydın', '0555 010 20 30', 'elif@example.test' );
		return array(
			'aynı e-posta, büyük harfle'         => array( $elif, self::who( 'Başka', '1', ' ELIF@Example.test' ), true ),
			'başka e-posta, aynı telefon ve ad'  => array( $elif, self::who( 'Elif Aydın', '0555 010 20 30', 'mert@example.test' ), false ),
			'gelende e-posta yok, telefon aynı'  => array( $elif, self::who( 'E. Aydın', '(0555) 0102030', '' ), true ),
			'gelende e-posta yok, telefon başka' => array( $elif, self::who( 'Elif Aydın', '0555 999', '' ), false ),
			'gelende yalnız ad var, aynı'        => array( $elif, self::who( ' ELİF  aydın ', '', '' ), true ),
			'gelende yalnız ad var, başka'       => array( $elif, self::who( 'Elif Aydan', '', '' ), false ),
			'telefon yerine çizgi, ad başka'     => array( self::who( 'Elif Aydın', '-', '' ), self::who( 'Can Er', '-', '' ), false ),
		);
	}

	/**
	 * Grup hizmetinde yer varken aynı müşteri ikinci koltuğu alamaz, başka müşteri alır.
	 *
	 * @dataProvider customers
	 * @param array<string,string> $first  Kayıtlı müşteri.
	 * @param array<string,string> $second Gelen müşteri.
	 * @param bool                 $same   Aynı mı sayılır.
	 */
	public function test_who_counts_as_the_same_customer( array $first, array $second, bool $same ): void {
		$this->set_capacity( self::GROUP, 3 );
		$id = ReservationRepository::claim( self::req( array( 'product_id' => self::GROUP ), $first ) )[0];
		try {
			ReservationRepository::claim(
				self::req(
					array(
						'product_id' => self::GROUP,
						'line'       => 3,
					),
					$second
				)
			);
			$this->assertFalse( $same, 'ikinci kez yazıldı' );
			$this->assertSame( 2, self::rows( 'reservations' ) );
		} catch ( DuplicateException $e ) {
			$this->assertTrue( $same, 'başka müşteri reddedildi' );
			$this->assertSame( $id, $e->reservation );
			$this->assertSame( 1, self::rows( 'reservations' ) );
		}
	}

	public function test_another_service_or_start_or_a_cancelled_one_is_not_a_repeat(): void {
		$this->set_capacity( self::GROUP, 3 );
		$id = ReservationRepository::claim( self::req( array( 'product_id' => self::GROUP ) ) )[0];
		ReservationRepository::claim(
			self::req(
				array(
					'product_id' => self::GROUP,
					'slots'      => array( self::utc( '2026-11-17 08:00:00' ) ),
				)
			)
		);
		ReservationRepository::release( $id, 'cancelled' );
		ReservationRepository::claim( self::req( array( 'product_id' => self::GROUP ) ) );
		ReservationRepository::claim( self::req( array( 'slots' => array( self::utc( '2026-11-17 09:00:00' ) ) ) ) );
		$this->assertSame( 4, self::rows( 'reservations' ) );
	}

	public function test_a_hand_made_appointment_may_repeat_as_before(): void {
		$this->set_capacity( self::GROUP, 3 );
		$req = self::req( array( 'product_id' => self::GROUP ) );
		unset( $req['quiet'], $req['import'], $req['line'] );
		ReservationRepository::claim( $req );
		ReservationRepository::claim( $req );
		$this->assertSame( 2, self::rows( 'reservations' ) );
	}

	/** Aynı satır iki süreçten aynı anda gelir, grup hizmetinde boş koltuk var: yine tek randevu. */
	public function test_the_same_row_sent_twice_at_once_is_written_once(): void {
		$this->set_capacity( self::GROUP, 3 );
		$req           = self::req( array( 'product_id' => self::GROUP ) );
		$wire          = $req;
		$wire['slots'] = array( '2026-11-17 07:00:00' );
		self::rows( 'reservations' );
		$race = Race::start( 'claim', array( $wire ), 1500, 'commit', array( self::GROUP => 3 ) );
		$race->wait_ready();
		try {
			ReservationRepository::claim( $req );
			$this->fail( 'ikinci koltuk alındı' );
		} catch ( DuplicateException $e ) {
			$this->assertGreaterThan( 0, $e->reservation );
		}
		$this->assertTrue( $race->finish()['ok'] );
		$this->assertSame( 1, self::rows( 'reservations' ) );
	}

	public function test_an_untouched_row_leaves_all_three_tables(): void {
		$other = ReservationRepository::claim( self::req( array( 'slots' => array( self::utc( '2026-11-17 09:00:00' ) ) ) ) )[0];
		$id    = ReservationRepository::claim( self::req() )[0];
		$this->assertTrue( ReservationRepository::removeImported( $id, self::IMPORT ) );
		$this->assertNull( ReservationRepository::find( $id ) );
		$this->assertSame( array(), EventLog::for( $id ) );
		$this->assertSame( 2, self::rows( 'occupancy' ), 'yalnız öteki randevunun iki birimi' );
		$this->assertNotNull( ReservationRepository::find( $other ) );
		$this->assertNotSame( array(), ReservationRepository::claim( self::req() ), 'saati yeniden açık' );
	}

	public function test_a_sent_reminder_does_not_count_as_a_change(): void {
		$id = ReservationRepository::claim( self::req() )[0];
		ReservationRepository::recordOnce( $id, 'reminder_sent', array( 'sequence' => 0 ) );
		$this->assertTrue( ReservationRepository::removeImported( $id, self::IMPORT ) );
	}

	/**
	 * Satıra dokunuşlar.
	 *
	 * @return array<string,array{0:callable(int):void}>
	 */
	public static function touches(): array {
		return array(
			'taşındı'                => array(
				static function ( int $id ): void {
					ReservationRepository::reschedule( $id, self::utc( '2026-11-17 08:00:00' ), true, false, 0, 'admin' );
				},
			),
			'iptal edildi'           => array(
				static function ( int $id ): void {
					ReservationRepository::release( $id, 'cancelled' );
				},
			),
			'geldi işaretlendi'      => array(
				static function ( int $id ): void {
					ReservationRepository::setStatus( $id, 'completed' );
				},
			),
			'kişisel verisi silindi' => array(
				static function ( int $id ): void {
					ReservationRepository::scrubPersonal( array( $id ) );
				},
			),
			'başka bir kaydı var'    => array(
				static function ( int $id ): void {
					EventLog::add( $id, 'note_by_add_on' );
				},
			),
			'geçmişi yok'            => array(
				static function ( int $id ): void {
					global $wpdb;
					$wpdb->delete( Schema::table( 'events' ), array( 'reservation_id' => $id ) );
				},
			),
			'geçmişi okunamıyor'     => array(
				static function ( int $id ): void {
					global $wpdb;
					$wpdb->update( Schema::table( 'events' ), array( 'data' => '{' ), array( 'reservation_id' => $id ) );
				},
			),
			'başladı'                => array(
				static function (): void {
					Clock::freeze( self::utc( '2026-11-17 07:00:00' ) );
				},
			),
		);
	}

	/**
	 * Dokunulmuş satır geri almada kalır.
	 *
	 * @dataProvider touches
	 * @param callable(int):void $touch Dokunuş.
	 */
	public function test_a_touched_row_stays( callable $touch ): void {
		$id = ReservationRepository::claim( self::req() )[0];
		$touch( $id );
		$this->assertFalse( ReservationRepository::removeImported( $id, self::IMPORT ) );
		$this->assertNotNull( ReservationRepository::find( $id ) );
	}

	public function test_a_row_of_another_import_or_none_stays(): void {
		$id  = ReservationRepository::claim( self::req() )[0];
		$req = self::req( array( 'slots' => array( self::utc( '2026-11-17 09:00:00' ) ) ) );
		unset( $req['quiet'], $req['import'], $req['line'] );
		$hand = ReservationRepository::claim( $req )[0];
		$this->assertFalse( ReservationRepository::removeImported( $id, str_repeat( 'f', 32 ) ) );
		$this->assertFalse( ReservationRepository::removeImported( $hand, self::IMPORT ) );
		$this->assertFalse( ReservationRepository::removeImported( $hand, '' ) );
		$this->assertFalse( ReservationRepository::removeImported( 999999, self::IMPORT ) );
		$this->assertSame( 2, self::rows( 'reservations' ) );
	}

	/** Tıklama ile kilit arasında taşınan randevu: taşıma işlemini bitirir, geri alma onu bekler ve satırı bırakır. */
	public function test_a_row_moved_while_undo_waits_stays(): void {
		$id = ReservationRepository::claim( self::req() )[0];
		self::rows( 'reservations' );
		$race = Race::start( 'reschedule', array( $id, array( '__dt' => '2026-11-17 08:00:00' ), true, false, 0, 'admin' ), 1500 );
		$race->wait_ready();
		$this->assertFalse( ReservationRepository::removeImported( $id, self::IMPORT ) );
		$this->assertTrue( $race->finish()['ok'] );
		$this->assertSame( 1, self::rows( 'reservations' ) );
	}

	public function test_only_one_request_holds_the_import_lock(): void {
		$short = static fn(): int => 0;
		add_filter( 'mhmtemzilo_lock_timeout', $short );
		$rival = mysqli_connect( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		$this->assertInstanceOf( \mysqli::class, $rival );
		global $wpdb;
		$name = $wpdb->prefix . 'mhmtemzilo_import';
		try {
			$this->assertFalse( ReservationRepository::holdsImportLock() );
			$inside = ReservationRepository::underImportLock(
				static fn(): array => array( ReservationRepository::holdsImportLock(), (string) $rival->query( "SELECT GET_LOCK('{$name}', 0)" )->fetch_row()[0] )
			);
			$this->assertSame( array( true, '0' ), $inside );
			$this->assertFalse( ReservationRepository::holdsImportLock(), 'iş bitince bırakılır' );
			$this->assertSame( '1', (string) $rival->query( "SELECT GET_LOCK('{$name}', 0)" )->fetch_row()[0] );
			$this->expectException( LockBusyException::class );
			ReservationRepository::underImportLock( static fn(): int => 1 );
		} finally {
			mysqli_close( $rival );
			remove_filter( 'mhmtemzilo_lock_timeout', $short );
		}
	}
}
