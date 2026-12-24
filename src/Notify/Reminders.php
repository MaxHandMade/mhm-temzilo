<?php
/**
 * Hatırlatma işleri (spec §7, §15.7).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Notify;

use MhmTemzilo\Lifecycle\HoldScheduler;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Support\Fresh;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- imzalar sözleşmeyle camelCase.

/**
 * `confirmed` satır başına tek Action Scheduler işi `mhmappt_reminder` (grup `mhmappt`), `starts_at − reminderHours` anında.
 * Argümanlar §15.7 biçiminde `{reservation_id, sequence}` (Task 10 süre dolumu işiyle aynı kalıp). İşleyici satır kilidi
 * altında durum = `confirmed` ve `sequence` = beklenen mi diye yeniden doğrular ve "gönderildi" işaretini (`reminder_sent`
 * olayı, veri `{sequence}`) aynı işlemde yazar; uymazsa ya da işaret varsa hiçbir şey yapmaz. Randevuya N saatten az kala
 * onaylanan satıra iş kurulmaz.
 *
 * İşaret yazılıp e-posta verildikten sonra `mhmtemzilo_reminder_due` eylemi tetiklenir: randevu ve saat başına bir kez.
 *
 * Ayar değişince (1.5.0) `mhmappt_reminders_sync` zinciri yaklaşan randevulara yeni andaki işi EKLER; eskiler silinmez:
 * erken koşan iş hiçbir şey göndermez, geç kalan iş güvenlik ağıdır, işaret ikinci e-postayı engeller.
 */
final class Reminders {

	public const HOOK      = 'mhmappt_reminder';
	public const SYNC_HOOK = 'mhmappt_reminders_sync';

	/** Ayar zincirinin sayfa boyu. */
	private const SYNC_PAGE = 100;

	/**
	 * Kancalar.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 2 );
		add_action( 'mhmtemzilo_reservation_status', array( self::class, 'onStatus' ), 10, 3 );
		add_action( 'mhmtemzilo_reservation_rescheduled', array( self::class, 'onRescheduled' ) );
		add_action( self::SYNC_HOOK, array( self::class, 'sync' ), 10, 3 );
		Rules::onChange( array( self::class, 'onRules' ) );
	}

	/**
	 * Hatırlatma açıldı ya da saati değişti → var olan randevular için zincir. Kapatmak iş gerektirmez (`run()` ayara bakar).
	 *
	 * @param Rules $old   Eski kurallar.
	 * @param Rules $rules Yeni kurallar.
	 */
	public static function onRules( Rules $old, Rules $rules ): void {
		if ( $rules->reminderOn && ( ! $old->reminderOn || $old->reminderHours !== $rules->reminderHours ) ) {
			self::queueSync( $rules->reminderHours, '', 0 );
		}
	}

	/**
	 * Zincirin bir sayfası: yaklaşan onaylı randevulara güncel ayarın işini ekler, sonraki sayfayı kuyruğa alır. Ayar artık
	 * `$hours` değilse durur: yeni kaydın kendi zinciri vardır.
	 *
	 * @param int|mixed    $hours      Zinciri başlatan kaydın saati.
	 * @param string|mixed $afterStart Önceki sayfanın son başlangıcı (UTC, Y-m-d H:i:s; '' = ilk sayfa).
	 * @param int|mixed    $afterId    Önceki sayfanın son kimliği.
	 */
	public static function sync( $hours, $afterStart = '', $afterId = 0 ): void {
		wp_cache_delete( Rules::OPTION, 'options' ); // Kuyruk süreci eski ayarın kopyasını taşıyor olabilir.
		$rules = Rules::load();
		if ( ! $rules->reminderOn || $rules->reminderHours !== (int) $hours ) {
			return;
		}
		$after = '' === (string) $afterStart ? null : new \DateTimeImmutable( (string) $afterStart, new \DateTimeZone( 'UTC' ) );
		$page  = ReservationRepository::upcomingActive( self::SYNC_PAGE, $after, (int) $afterId );
		foreach ( $page as $r ) {
			self::schedule( $r );
		}
		if ( count( $page ) === self::SYNC_PAGE ) {
			$last = $page[ self::SYNC_PAGE - 1 ];
			self::queueSync( (int) $hours, $last->startsAt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ), $last->id );
		}
	}

	/**
	 * Zincirin bir sayfasını hemen koşacak biçimde kuyruğa alır.
	 *
	 * @param int    $hours      Saat.
	 * @param string $afterStart Önceki sayfanın son başlangıcı ('' = ilk sayfa).
	 * @param int    $afterId    Önceki sayfanın son kimliği.
	 */
	private static function queueSync( int $hours, string $afterStart, int $afterId ): void {
		if ( ! self::ready() ) {
			return;
		}
		as_enqueue_async_action(
			self::SYNC_HOOK,
			array(
				'hours'       => $hours,
				'after_start' => $afterStart,
				'after_id'    => $afterId,
			),
			HoldScheduler::GROUP
		);
	}

	/**
	 * `confirmed`e geçiş → kur; `confirmed`den çıkış → kaldır.
	 *
	 * @param int|mixed    $id  Rezervasyon.
	 * @param string|mixed $old Eski durum.
	 * @param string|mixed $to  Yeni durum.
	 */
	public static function onStatus( $id, $old, $to ): void {
		if ( 'confirmed' === $to ) {
			$r = ReservationRepository::find( (int) $id );
			if ( $r ) {
				self::schedule( $r );
			}
		} elseif ( 'confirmed' === $old ) {
			self::unschedule( (int) $id );
		}
	}

	/**
	 * Saat değişti (sequence arttı): eski iş kaldırılır, yeni sequence/zamanla yeniden kurulur.
	 *
	 * @param int|mixed $id Rezervasyon.
	 */
	public static function onRescheduled( $id ): void {
		self::unschedule( (int) $id );
		$r = ReservationRepository::find( (int) $id );
		if ( $r ) {
			self::schedule( $r );
		}
	}

	/**
	 * İşleyici.
	 *
	 * @param int|mixed $reservationId Rezervasyon.
	 * @param int|mixed $sequence      Beklenen sequence.
	 */
	public static function run( $reservationId, $sequence ): void {
		$id    = (int) $reservationId;
		$r     = ReservationRepository::find( $id );
		$rules = Rules::load();
		if ( null === $r || 'confirmed' !== $r->status || $r->sequence !== (int) $sequence || ! $rules->reminderOn || $r->startsAt <= Clock::now()
			|| ! ReservationRepository::customerNotify( $id ) ) {
			return;
		}
		if ( Clock::now()->getTimestamp() < self::moment( $r, $rules ) ) {
			self::schedule( $r ); // Saat kısaltıldı: bu iş erken. Doğru anın işi yoksa kur (ayar zinciri henüz gelmemiş olabilir).
			return;
		}
		try {
			$locked = ReservationRepository::recordOnce(
				$id,
				'reminder_sent',
				array( 'sequence' => (int) $sequence ),
				array(
					'expect_status'   => array( 'confirmed' ),
					'expect_sequence' => (int) $sequence,
				)
			);
		} catch ( \Throwable $e ) {
			self::log( $id, $e );
			return;
		}
		if ( null === $locked ) {
			return;
		}
		try {
			Emails::send( 'Temzilo_Customer_Reminder', array( $locked ), null === $locked->orderId ? null : Fresh::order( $locked->orderId ) );
		} catch ( \Throwable $e ) {
			self::log( $id, $e ); // E-postanın hatası eylemi durdurmaz.
		}
		try {
			do_action( 'mhmtemzilo_reminder_due', $id );
		} catch ( \Throwable $e ) {
			self::log( $id, $e ); // İşaret kalır: e-posta yeniden gitmez, aynı süreçteki sonraki iş etkilenmez.
		}
	}

	/**
	 * İşleyicinin yuttuğu hata günlüğe yazılır.
	 *
	 * @param int        $id Rezervasyon.
	 * @param \Throwable $e  Hata.
	 */
	private static function log( int $id, \Throwable $e ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( sprintf( 'temzilo reminder #%d: %s', $id, $e->getMessage() ), array( 'source' => 'mhm-temzilo' ) );
		}
	}

	/**
	 * `confirmed` satırın işini kurar (aynı argümanlı ve aynı anda koşacak bekleyen iş varsa yinelemez). Hatırlatma anı geçmişse kurulmaz.
	 *
	 * @param Reservation $r Satır.
	 */
	public static function schedule( Reservation $r ): void {
		$rules = Rules::load();
		if ( 'confirmed' !== $r->status || ! $rules->reminderOn || ! self::ready() || ! ReservationRepository::customerNotify( $r->id ) ) {
			return;
		}
		$at = self::moment( $r, $rules );
		if ( $at <= Clock::now()->getTimestamp() ) {
			return; // §15.7: randevuya N saatten az kala onay → hatırlatma yok.
		}
		$args = array(
			'reservation_id' => $r->id,
			'sequence'       => $r->sequence,
		);
		foreach ( self::pending( $r->id ) as $action ) {
			$when = $action->get_schedule();
			if ( $action->get_args() === $args && $when instanceof \ActionScheduler_Abstract_Schedule && $when->get_date()?->getTimestamp() === $at ) {
				return;
			}
		}
		as_schedule_single_action( $at, self::HOOK, $args, HoldScheduler::GROUP );
	}

	/**
	 * Hatırlatma anı (zaman damgası).
	 *
	 * @param Reservation $r     Satır.
	 * @param Rules       $rules Kurallar.
	 */
	private static function moment( Reservation $r, Rules $rules ): int {
		return $r->startsAt->getTimestamp() - $rules->reminderHours * HOUR_IN_SECONDS;
	}

	/**
	 * Satırın bekleyen tüm hatırlatma işlerini kaldırır.
	 *
	 * @param int $id Rezervasyon.
	 */
	public static function unschedule( int $id ): void {
		if ( ! self::ready() ) {
			return;
		}
		foreach ( array_keys( self::pending( $id ) ) as $actionId ) {
			\ActionScheduler::store()->cancel_action( (string) $actionId );
		}
	}

	/**
	 * Satırın BEKLEYEN hatırlatma işleri (kimlik tam eşleşir; kısmi eşleme yalnız aday listesi).
	 *
	 * @param int $id Rezervasyon.
	 * @return array<int|string,\ActionScheduler_Action>
	 */
	private static function pending( int $id ): array {
		$out     = array();
		$actions = as_get_scheduled_actions(
			array(
				'hook'                  => self::HOOK,
				'group'                 => HoldScheduler::GROUP,
				'status'                => \ActionScheduler_Store::STATUS_PENDING,
				'args'                  => array( 'reservation_id' => $id ),
				'partial_args_matching' => 'like',
				'per_page'              => -1,
			)
		);
		foreach ( $actions as $actionId => $action ) {
			if ( (int) ( $action->get_args()['reservation_id'] ?? 0 ) === $id ) {
				$out[ $actionId ] = $action;
			}
		}
		return $out;
	}

	/**
	 * Action Scheduler hazır mı.
	 */
	private static function ready(): bool {
		return function_exists( 'as_schedule_single_action' ) && class_exists( \ActionScheduler::class ) && \ActionScheduler::is_initialized();
	}
}
