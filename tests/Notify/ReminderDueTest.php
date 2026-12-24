<?php
/**
 * `mhmtemzilo_reminder_due` eylemi: randevu ve saat başına bir kez, "gönderildi" işareti yazıldıktan ve eklentinin kendi
 * e-postası verildikten sonra. Koşullar e-postanınkilerle aynıdır.
 *
 * @package MhmTemzilo\Tests
 */

namespace MhmTemzilo\Tests\Notify;

use MhmTemzilo\Notify\Reminders;
use MhmTemzilo\Reservation\EventLog;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Tests\Support\CheckoutFixtures;
use MhmTemzilo\Tests\Support\LifecycleFixtures;
use MhmTemzilo\Tests\Support\MailFixtures;
use MhmTemzilo\Tests\Support\TemziloTestCase;
use MhmTemzilo\Tests\Support\TestCardGateway;

class ReminderDueTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;
	use MailFixtures;

	/**
	 * Eylemin her çağrısı: bağımsız değişkenler, o ana kadar verilen e-posta sayısı ve işaretin yazılı olup olmadığı.
	 *
	 * @var list<array{args:array<int,mixed>,mails:int,marked:bool}>
	 */
	private array $due = array();

	/**
	 * Günlüğe yazılanlar.
	 *
	 * @var list<string>
	 */
	private array $logged = array();

	public function set_up(): void {
		parent::set_up();
		$this->set_up_checkout();
		$this->set_up_lifecycle();
		$this->set_up_mail();
		$this->due    = array();
		$this->logged = array();
		add_action( 'mhmtemzilo_reminder_due', array( $this, 'record_due' ), 10, 9 );
		add_filter( 'woocommerce_logger_log_message', array( $this, 'record_log' ) );
	}

	public function tear_down(): void {
		remove_all_actions( 'mhmtemzilo_reminder_due' );
		remove_filter( 'woocommerce_logger_log_message', array( $this, 'record_log' ) );
		$this->tear_down_mail();
		$this->tear_down_lifecycle();
		$this->tear_down_checkout();
		parent::tear_down();
	}

	// phpcs:ignore Squiz.Commenting.FunctionComment.Missing -- kanca geri çağrısı.
	public function record_due( ...$args ): void {
		$this->due[] = array(
			'args'   => $args,
			'mails'  => count( $this->sent_of( 'mhmappt_customer_reminder' ) ),
			'marked' => in_array( 'reminder_sent', array_column( EventLog::for( (int) $args[0] ), 'type' ), true ),
		);
	}

	// phpcs:ignore Squiz.Commenting.FunctionComment.Missing -- kanca geri çağrısı.
	public function record_log( $message ) {
		$this->logged[] = (string) $message;
		return $message;
	}

	/**
	 * Kart siparişi onaylı satır.
	 *
	 * @param string $slot Dilim.
	 */
	private function confirmed_row( string $slot = '2026-11-17T07:00:00Z' ): int {
		[ , $ids ] = $this->booked_order( TestCardGateway::ID, 'held', 'pending', '+45 minutes', array( $slot ) );
		$this->assertTrue( ReservationRepository::setStatus( $ids[0], 'confirmed', 'paid', array( 'expect_status' => array( 'held' ) ) ) );
		return $ids[0];
	}

	/**
	 * Hatırlatma anına geçer ve işleyiciyi koşar.
	 *
	 * @param int    $id       Rezervasyon.
	 * @param int    $sequence İşin sürümü.
	 * @param string $now      Koşu anı.
	 */
	private function remind( int $id, int $sequence = 0, string $now = '2026-11-16T07:00:00Z' ): void {
		Clock::freeze( new \DateTimeImmutable( $now ) );
		Reminders::run( $id, $sequence );
	}

	public function test_fires_once_after_the_email(): void {
		$id         = $this->confirmed_row();
		$this->sent = array();
		$this->remind( $id );
		$this->assertSame(
			array(
				array(
					'args'   => array( $id ),
					'mails'  => 1,
					'marked' => true,
				),
			),
			$this->due
		);
		Reminders::run( $id, 0 ); // Yinelenen iş.
		$this->assertCount( 1, $this->due );
	}

	public function test_moved_booking_fires_again_for_the_new_time(): void {
		$id = $this->confirmed_row();
		$this->remind( $id );
		$this->assertTrue( ReservationRepository::reschedule( $id, new \DateTimeImmutable( '2026-11-17T08:00:00Z' ), true, false ) );
		$this->remind( $id, 0, '2026-11-16T08:00:00Z' ); // Eski saatin işi.
		$this->assertCount( 1, $this->due );
		$this->remind( $id, 1, '2026-11-16T08:00:00Z' );
		$this->remind( $id, 1, '2026-11-16T08:00:00Z' );
		$this->assertCount( 2, $this->due );
		$this->assertSame( array( $id ), $this->due[1]['args'] );
	}

	public function test_email_that_throws_does_not_stop_the_action(): void {
		$id    = $this->confirmed_row();
		$throw = static function (): void {
			throw new \Error( 'posta patladı' );
		};
		add_filter( 'woocommerce_mail_content', $throw );
		$this->remind( $id );
		remove_filter( 'woocommerce_mail_content', $throw );
		$this->assertCount( 1, $this->due );
		$this->assertTrue( $this->due[0]['marked'] );
		$this->assertNotEmpty( preg_grep( '/posta patladı/', $this->logged ) );
		Reminders::run( $id, 0 );
		$this->assertCount( 1, $this->due );
	}

	public function test_callback_that_throws_is_logged_and_keeps_the_mark(): void {
		$id    = $this->confirmed_row();
		$other = $this->confirmed_row( '2026-11-17T08:00:00Z' );
		add_action(
			'mhmtemzilo_reminder_due',
			static function (): void {
				throw new \Error( 'geri çağrı patladı' );
			},
			20
		);
		$this->sent = array();
		$this->remind( $id, 0, '2026-11-16T08:00:00Z' );
		$this->remind( $other, 0, '2026-11-16T08:00:00Z' ); // Aynı süreçteki sonraki iş etkilenmez.
		$this->assertCount( 2, $this->due );
		$this->assertCount( 2, $this->sent_of( 'mhmappt_customer_reminder' ) );
		$this->assertSame(
			array( "temzilo reminder #$id: geri çağrı patladı", "temzilo reminder #$other: geri çağrı patladı" ),
			array_values( array_unique( preg_grep( '/geri çağrı patladı/', $this->logged ) ) ) // Süzgeç günlük işleyicisi başına koşar.
		);
		$this->assertContains( 'reminder_sent', array_column( EventLog::for( $id ), 'type' ) );
		Reminders::run( $id, 0 );
		$this->assertCount( 2, $this->due );
		$this->assertCount( 2, $this->sent_of( 'mhmappt_customer_reminder' ), 'e-posta yeniden gitmez' );
	}

	public function test_never_for_a_booking_that_is_not_confirmed(): void {
		$id = $this->confirmed_row();
		$this->assertTrue( ReservationRepository::release( $id, 'cancelled', array( 'notify' => false ) ) );
		$this->remind( $id );
		[ , $held ] = $this->booked_order( TestCardGateway::ID, 'held', 'pending', '+2 days', array( '2026-11-17T09:00:00Z' ) );
		$this->remind( $held[0] );
		$this->assertSame( array(), $this->due );
	}

	public function test_never_when_reminders_are_off(): void {
		$id = $this->confirmed_row();
		Rules::save( array( 'reminderOn' => false ) );
		$this->remind( $id );
		$this->assertSame( array(), $this->due );
	}

	public function test_never_when_the_customer_is_not_to_be_notified(): void {
		$ids = ReservationRepository::claim(
			array(
				'product_id' => $this->bookable(),
				'calendars'  => array( 1 ),
				'slots'      => array( new \DateTimeImmutable( '2026-11-17T07:00:00Z' ) ),
				'duration'   => 30,
				'status'     => 'confirmed',
				'notify'     => false,
			)
		);
		$this->remind( $ids[0] );
		$this->assertSame( array(), $this->due );
		$this->assertNotContains( 'reminder_sent', array_column( EventLog::for( $ids[0] ), 'type' ) );
	}

	public function test_never_before_the_moment_or_after_the_start(): void {
		$id = $this->confirmed_row();
		$this->remind( $id, 0, '2026-11-16T06:00:00Z' );
		$this->remind( $id, 0, '2026-11-17T07:05:00Z' );
		$this->assertSame( array(), $this->due );
	}
}
