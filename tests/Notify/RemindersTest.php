<?php
/**
 * Hatırlatma (spec §7, §15.7): onayda `starts_at − reminderHours` işi (grup `mhmappt`, argüman `reservation_id` + beklenen
 * `sequence`); iptal/süre dolumunda kaldırılır; saat değişince yeniden kurulur; işleyici satır kilidi altında yeniden doğrular,
 * "gönderildi" işareti olay tablosunda; randevuya N saatten az kala onaylanırsa kurulmaz.
 *
 * İşleyici doğrudan çağrılır: `Clock::freeze` Action Scheduler'ın saatini değiştirmez.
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

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

class RemindersTest extends TemziloTestCase {

	use CheckoutFixtures;
	use LifecycleFixtures;
	use MailFixtures;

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
	 * Kart siparişi onaylı satır.
	 *
	 * @param string $slot Dilim.
	 */
	private function confirmed_row( string $slot = '2026-11-17T07:00:00Z' ): int {
		[ , $ids ] = $this->booked_order( TestCardGateway::ID, 'held', 'pending', '+45 minutes', array( $slot ) );
		$this->assertTrue(
			ReservationRepository::setStatus(
				$ids[0],
				'confirmed',
				'paid',
				array(
					'expect_status' => array( 'held' ),
					'reason'        => 'paid',
				)
			)
		);
		return $ids[0];
	}

	/**
	 * İşleyiciyi bekleyen işin argümanlarıyla çağırır.
	 *
	 * @param array<string,mixed> $args Argümanlar.
	 */
	private function run_reminder( array $args ): void {
		Reminders::run( $args['reservation_id'], $args['sequence'] );
	}

	public function test_reminder_scheduled_and_unscheduled(): void {
		[ , $held ] = $this->booked_order( TestCardGateway::ID, 'held', 'pending', '+45 minutes', array( '2026-11-18T07:00:00Z' ) );
		$this->assertSame( array(), $this->reminder_jobs( $held[0] ), 'tutulan satıra hatırlatma kurulmaz' );

		$id   = $this->confirmed_row();
		$jobs = $this->reminder_jobs( $id );
		$this->assertCount( 1, $jobs );
		$this->assertSame(
			array(
				'reservation_id' => $id,
				'sequence'       => 0,
			),
			$jobs[0]['args']
		);
		$this->assertSame( ( new \DateTimeImmutable( '2026-11-16T07:00:00Z' ) )->getTimestamp(), $jobs[0]['ts'], 'starts_at − 24 sa' );

		// Yinelenen onay olayı ikinci iş kurmaz.
		do_action(
			'mhmtemzilo_reservation_status',
			$id,
			'held',
			'confirmed',
			array(
				'notify'   => true,
				'reason'   => 'paid',
				'order_id' => null,
			)
		);
		$this->assertCount( 1, $this->reminder_jobs( $id ) );

		$this->assertTrue( ReservationRepository::release( $id, 'cancelled' ) );
		$this->assertSame( array(), $this->reminder_jobs( $id ), 'iptalde kaldırıldı' );
	}

	public function test_reminder_unscheduled_on_expired_and_completed(): void {
		$a = $this->confirmed_row();
		$this->assertTrue( ReservationRepository::release( $a, 'expired' ) );
		$this->assertSame( array(), $this->reminder_jobs( $a ) );

		$b = $this->confirmed_row( '2026-11-18T07:00:00Z' );
		$this->assertTrue( ReservationRepository::setStatus( $b, 'completed' ) );
		$this->assertSame( array(), $this->reminder_jobs( $b ), 'confirmed dışı her durumda kaldırılır' );
	}

	public function test_reminder_not_scheduled_when_confirmed_too_close(): void {
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T07:30:00Z' ) ); // Randevuya 23,5 sa.
		$id = $this->confirmed_row();
		$this->assertSame( array(), $this->reminder_jobs( $id ), 'N saatten az kala onay → hatırlatma yok (§15.7)' );
	}

	public function test_reminder_not_scheduled_when_disabled(): void {
		Rules::save( array( 'reminderOn' => false ) );
		$id = $this->confirmed_row();
		$this->assertSame( array(), $this->reminder_jobs( $id ) );
	}

	public function test_reminder_sends_once(): void {
		$id   = $this->confirmed_row();
		$args = $this->reminder_jobs( $id )[0]['args'];
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T07:00:00Z' ) );
		$this->sent = array();
		$this->run_reminder( $args );
		$this->run_reminder( $args ); // Yinelenen iş (AS yeniden deneme).

		$mail = $this->sent_of( 'mhmappt_customer_reminder' );
		$this->assertCount( 1, $mail, 'bir kez' );
		$this->assertSame( 'ayse@example.test', $mail[0]['to'] );
		$this->assertStringContainsString( '10:00–10:30', $mail[0]['body'] );
		$sent = array_values( array_filter( EventLog::for( $id ), static fn( array $e ): bool => 'reminder_sent' === $e['type'] ) );
		$this->assertCount( 1, $sent, 'gönderildi işareti olay tablosunda' );
		$this->assertSame( 0, $sent[0]['data']['sequence'] );
	}

	public function test_reminder_skips_cancelled(): void {
		$id   = $this->confirmed_row();
		$args = $this->reminder_jobs( $id )[0]['args'];
		$this->assertTrue( ReservationRepository::release( $id, 'cancelled', array( 'notify' => false ) ) );
		$this->sent = array();
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T07:00:00Z' ) );
		$this->run_reminder( $args ); // İş kaldırılmış olsa da koşmuş olabilir (yarış): işleyici yeniden doğrular.
		$this->assertSame( array(), $this->sent_of( 'mhmappt_customer_reminder' ) );
		$this->assertNotContains( 'reminder_sent', array_column( EventLog::for( $id ), 'type' ) );
	}

	public function test_stale_reminder_job_noop_after_reschedule(): void {
		$id    = $this->confirmed_row();
		$stale = $this->reminder_jobs( $id )[0]['args'];
		$this->assertTrue( ReservationRepository::reschedule( $id, new \DateTimeImmutable( '2026-11-17T08:00:00Z' ), true, false ) );
		$fresh = $this->reminder_jobs( $id );
		$this->assertCount( 1, $fresh, 'bayat iş kaldırıldı' );
		$this->assertSame( 1, $fresh[0]['args']['sequence'] );
		$this->assertSame( ( new \DateTimeImmutable( '2026-11-16T08:00:00Z' ) )->getTimestamp(), $fresh[0]['ts'] );

		Clock::freeze( new \DateTimeImmutable( '2026-11-16T08:00:00Z' ) );
		$this->sent = array();
		$this->run_reminder( $stale ); // Kaldırılmadan önce koşmaya başlamış bayat iş.
		$this->assertSame( array(), $this->sent_of( 'mhmappt_customer_reminder' ), 'beklenen sequence tutmuyor → no-op' );
		$this->run_reminder( $fresh[0]['args'] );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_reminder' ) );
		$this->assertStringContainsString( '11:00–11:30', $this->sent_of( 'mhmappt_customer_reminder' )[0]['body'] );
	}

	public function test_reminder_after_start_is_noop(): void {
		$id   = $this->confirmed_row();
		$args = $this->reminder_jobs( $id )[0]['args'];
		Clock::freeze( new \DateTimeImmutable( '2026-11-17T07:05:00Z' ) ); // İş çok geç koştu.
		$this->sent = array();
		$this->run_reminder( $args );
		$this->assertSame( array(), $this->sent_of( 'mhmappt_customer_reminder' ) );
	}

	// ------------------------------------------------- ayar değişince (1.5.0 C); randevu 2026-11-21 07:00Z, şimdi 11-16 06:00Z

	public function test_switching_on_plans_reminders_for_existing_bookings(): void {
		Rules::save( array( 'reminderOn' => false ) );
		$id = $this->confirmed_row( self::FAR );
		$this->assertSame( array(), $this->reminder_jobs( $id ) );
		Rules::save( array( 'reminderOn' => true ) );
		$this->assertSame( 1, $this->run_sync() );
		$this->assertSame( array( '2026-11-20 07:00' ), $this->reminder_times( $id ) );
	}

	public function test_new_hours_add_the_reminder(): void {
		$id = $this->confirmed_row( self::FAR );
		Rules::save( array( 'reminderHours' => 48 ) );
		$this->run_sync();
		$this->assertSame( array( '2026-11-19 07:00', '2026-11-20 07:00' ), $this->reminder_times( $id ) );
		$args       = $this->reminder_jobs( $id )[0]['args'];
		$this->sent = array();
		Clock::freeze( new \DateTimeImmutable( '2026-11-19T07:00:00Z' ) );
		$this->run_reminder( $args );
		Clock::freeze( new \DateTimeImmutable( '2026-11-20T07:00:00Z' ) );
		$this->run_reminder( $args );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_reminder' ), 'iki iş, tek e-posta' );
	}

	public function test_lowered_hours_do_not_send_early(): void {
		Rules::save( array( 'reminderHours' => 48 ) );
		$id = $this->confirmed_row( self::FAR );
		$this->assertSame( array( '2026-11-19 07:00' ), $this->reminder_times( $id ) );
		$args = $this->reminder_jobs( $id )[0]['args'];
		Rules::save( array( 'reminderHours' => 24 ) ); // Zincir bilerek koşturulmaz: bu randevuya geç ulaşabilir.
		$this->sent = array();
		Clock::freeze( new \DateTimeImmutable( '2026-11-19T07:00:00Z' ) );
		$this->run_reminder( $args );
		$this->assertSame( array(), $this->sent_of( 'mhmappt_customer_reminder' ), 'erken gitmez' );
		$this->assertContains( '2026-11-20 07:00', $this->reminder_times( $id ), 'doğru anın işi var' );
		Clock::freeze( new \DateTimeImmutable( '2026-11-20T07:00:00Z' ) );
		$this->run_reminder( $args );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_reminder' ) );
	}

	public function test_same_save_twice_adds_no_second_job(): void {
		$id = $this->confirmed_row( self::FAR );
		Rules::save( array( 'reminderHours' => 48 ) );
		Rules::save( array( 'reminderHours' => 48 ) );
		$this->run_sync();
		Reminders::sync( 48 );
		$this->assertSame( array( '2026-11-19 07:00', '2026-11-20 07:00' ), $this->reminder_times( $id ) );
	}

	public function test_raised_hours_do_not_lose_a_near_reminder(): void {
		$id = $this->confirmed_row( '2026-11-17T12:00:00Z' ); // 30 saat sonra.
		$this->assertSame( array( '2026-11-16 12:00' ), $this->reminder_times( $id ) );
		$args = $this->reminder_jobs( $id )[0]['args'];
		Rules::save( array( 'reminderHours' => 48 ) );
		$this->run_sync();
		$this->assertSame( array( '2026-11-16 12:00' ), $this->reminder_times( $id ), '24 saatlik iş duruyor' );
		$this->sent = array();
		Clock::freeze( new \DateTimeImmutable( '2026-11-16T12:00:00Z' ) );
		$this->run_reminder( $args );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_reminder' ) );
	}

	public function test_sent_reminder_is_not_sent_again(): void {
		Rules::save( array( 'reminderHours' => 48 ) );
		$id   = $this->confirmed_row( self::FAR );
		$args = $this->reminder_jobs( $id )[0]['args'];
		Clock::freeze( new \DateTimeImmutable( '2026-11-19T07:00:00Z' ) );
		$this->sent = array();
		$this->run_reminder( $args );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_reminder' ) );
		Rules::save( array( 'reminderHours' => 24 ) );
		$this->run_sync();
		$this->assertContains( '2026-11-20 07:00', $this->reminder_times( $id ) );
		Clock::freeze( new \DateTimeImmutable( '2026-11-20T07:00:00Z' ) );
		$this->run_reminder( $args );
		$this->assertCount( 1, $this->sent_of( 'mhmappt_customer_reminder' ), 'ikinci kez gitmez' );
	}

	public function test_older_chain_stops(): void {
		Rules::save( array( 'reminderOn' => false ) );
		$id = $this->confirmed_row( self::FAR );
		Rules::save(
			array(
				'reminderOn'    => true,
				'reminderHours' => 48,
			)
		);
		Reminders::sync( 24 );
		$this->assertSame( array(), $this->reminder_jobs( $id ), 'eski ayarın zinciri hiçbir şey kurmaz' );
		Rules::save( array( 'reminderOn' => false ) );
		Reminders::sync( 48 );
		$this->assertSame( array(), $this->reminder_jobs( $id ), 'kapalıyken de' );
	}

	/** Kuyruk süreci uzun yaşar: başka süreçte yapılan kaydı bayat kopyadan değil veritabanından okumalı. */
	public function test_chain_reads_the_settings_fresh(): void {
		global $wpdb;
		$id = $this->confirmed_row( self::FAR );
		Rules::save( array( 'reminderHours' => 24 ) );
		$stored = array_merge( (array) get_option( Rules::OPTION ), array( 'reminderHours' => 48 ) );
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $stored ) ), array( 'option_name' => Rules::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- başka sürecin kaydı.
		Reminders::sync( 48 );
		$this->assertContains( '2026-11-19 07:00', $this->reminder_times( $id ) );
	}

	public function test_more_than_one_page(): void {
		Rules::save( array( 'reminderOn' => false ) );
		$pid = $this->bookable();
		for ( $i = 0; $i < 101; $i++ ) {
			ReservationRepository::claim(
				array(
					'product_id'    => $pid,
					'slots'         => array( ( new \DateTimeImmutable( '2026-11-20T00:00:00Z' ) )->modify( '+' . ( 30 * $i ) . ' minutes' ) ),
					'duration'      => 30,
					'buffer'        => 0,
					'status'        => 'confirmed',
					'payment_state' => 'manual',
				)
			);
		}
		Rules::save( array( 'reminderOn' => true ) );
		$this->assertSame( 2, $this->run_sync(), 'iki sayfa' );
		$jobs = array_map( static fn( array $j ): int => (int) $j['args']['reservation_id'], $this->reminder_jobs() );
		$this->assertCount( 101, $jobs );
		$this->assertCount( 101, array_unique( $jobs ) );
	}

	public function test_unrelated_save_queues_nothing(): void {
		Rules::save( array( 'leadHours' => 5 ) );
		$this->assertSame( array(), $this->sync_jobs() );
		Rules::save( array( 'reminderOn' => false ) );
		Rules::save( array( 'reminderHours' => 48 ) );
		$this->assertSame( array(), $this->sync_jobs(), 'kapalıyken saat değişimi' );
	}

	public function test_switching_off_queues_nothing(): void {
		Rules::save( array( 'reminderOn' => false ) );
		$this->assertSame( array(), $this->sync_jobs() );
	}

	/** Beş gün sonraki randevu. */
	private const FAR = '2026-11-21T07:00:00Z';

	/**
	 * Randevunun bekleyen hatırlatma anları (UTC, artan).
	 *
	 * @param int $id Rezervasyon.
	 * @return list<string>
	 */
	private function reminder_times( int $id ): array {
		$out = array_map( static fn( array $j ): string => gmdate( 'Y-m-d H:i', $j['ts'] ), $this->reminder_jobs( $id ) );
		sort( $out );
		return $out;
	}

	/**
	 * Bekleyen ayar zinciri işlerinin kimlikleri.
	 *
	 * @return list<int>
	 */
	private function sync_jobs(): array {
		return array_map(
			'intval',
			array_keys(
				as_get_scheduled_actions(
					array(
						'hook'     => Reminders::SYNC_HOOK,
						'group'    => 'mhmappt',
						'status'   => \ActionScheduler_Store::STATUS_PENDING,
						'per_page' => -1,
					)
				)
			)
		);
	}

	/**
	 * Zinciri bitene dek kendi saklı argümanlarıyla koşar.
	 *
	 * @return int Koşan iş sayısı.
	 */
	private function run_sync(): int {
		$n    = 0;
		$jobs = $this->sync_jobs();
		while ( $jobs && $n < 20 ) {
			foreach ( $jobs as $job ) {
				\ActionScheduler_QueueRunner::instance()->process_action( $job );
				$this->assertSame( \ActionScheduler_Store::STATUS_COMPLETE, \ActionScheduler::store()->get_status( (string) $job ) );
				++$n;
			}
			$jobs = $this->sync_jobs();
		}
		return $n;
	}
}
