<?php
/**
 * Bildirim tetikleri (spec §7, §15.3, §15.11): depo olayları → WC e-postaları.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Notify;

use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Notify\Email\BookingEmail;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Support\Fresh;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- imzalar sözleşmeyle camelCase.

/**
 * Olaylar yalnız COMMIT sonrası gelir (Task 6 deposu). Kararlar olaydaki değere değil satırın GÜNCEL okumasına göre verilir.
 *
 * - Onay + yönetici "yeni randevu": siparişin tüm etkin satırları `confirmed` olunca sipariş başına bir kez, toplu (bayrak sipariş
 *   metası `_mhmappt_mailed_confirmed` = gönderilmiş rezervasyon kimlikleri, sipariş posta kilidi altında). Siparişsiz (elle)
 *   randevuda rezervasyon başına bir kez (`mailed_confirmed` olayı); müşteriye yalnız `notify`.
 * - Müşteri iptal: `→ cancelled` ya da havale son tarihi (`→ expired`, `bank_expired`; havale satırının tembel süre dolumu da).
 *   Siparişin aynı anda aynı duruma geçmiş satırları tek e-postada (`mailed_cancelled` olayı satır başına). Kart tutma dolumu ve
 *   `superseded` e-posta üretmez.
 * - Saat değişimi + `notify`: müşteriye yeni `.ics` (artmış SEQUENCE).
 * - `mhmtemzilo_conflict`: yöneticiye çakışma.
 */
final class Emails {

	public const META_MAILED = '_mhmappt_mailed_confirmed';

	/** WC e-posta anahtarları → sınıflar. */
	public const CLASSES = array(
		'Temzilo_Customer_Confirmed'    => Email\CustomerConfirmed::class,
		'Temzilo_Customer_Rescheduled'  => Email\CustomerRescheduled::class,
		'Temzilo_Customer_Cancelled'    => Email\CustomerCancelled::class,
		'Temzilo_Customer_Reminder'     => Email\CustomerReminder::class,
		'Temzilo_Admin_New'             => Email\AdminNew::class,
		'Temzilo_Admin_Conflict'        => Email\AdminConflict::class,
		'Temzilo_Admin_Customer_Change' => Email\AdminCustomerChange::class,
		'Temzilo_Customer_Manage_Link'  => Email\CustomerManageLink::class,
	);

	/** Sipariş posta kilidi bekleme süresi (sn). */
	private const LOCK_TIMEOUT = 10;

	/**
	 * Kancalar.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_email_classes', array( self::class, 'classes' ) );
		add_action( 'mhmtemzilo_reservation_status', array( self::class, 'onStatus' ), 20, 4 );
		add_action( 'mhmtemzilo_reservation_rescheduled', array( self::class, 'onRescheduled' ), 20, 3 );
		add_action( 'mhmtemzilo_conflict', array( self::class, 'onConflict' ), 10, 3 );
	}

	/**
	 * `woocommerce_email_classes`.
	 *
	 * @param array<string,mixed>|mixed $emails WC e-postaları.
	 * @return array<string,mixed>
	 */
	public static function classes( $emails ): array {
		$emails = is_array( $emails ) ? $emails : array();
		foreach ( self::CLASSES as $key => $class ) {
			$emails[ $key ] = new $class();
		}
		return $emails;
	}

	/**
	 * Durum geçişi (COMMIT sonrası).
	 *
	 * @param int|mixed                 $id  Rezervasyon.
	 * @param string|mixed              $old Eski durum.
	 * @param string|mixed              $to  Yeni durum.
	 * @param array<string,mixed>|mixed $ctx notify, reason, order_id, quiet.
	 */
	public static function onStatus( $id, $old, $to, $ctx = array() ): void {
		$ctx = is_array( $ctx ) ? $ctx : array();
		if ( ! empty( $ctx['quiet'] ) ) {
			return; // İçe aktarma: ne müşteriye ne mağazaya e-posta.
		}
		$notify = (bool) ( $ctx['notify'] ?? true );
		$reason = (string) ( $ctx['reason'] ?? '' );
		$r      = ReservationRepository::find( (int) $id );
		if ( null === $r || $r->status !== $to ) {
			return; // Arada yine değişti: o geçişin olayı kendi kararını verir.
		}
		try {
			if ( 'confirmed' === $to && 'admin_reschedule' === $reason ) {
				// Çakışmalı randevuya yönetici yeni saat verdi (final review F3): müşteriye yeni saati "saat değişti"
				// e-postası (onRescheduled, `notify`'a uyar) götürür; onay/yeni randevu e-postası ayrıca gitmez, yalnız
				// "gönderildi" sayılır (sonraki toplu onay bu satırı yeniden göndermesin).
				self::markConfirmedMailed( $r );
			} elseif ( 'confirmed' === $to ) {
				self::confirmed( $r, $notify );
			} elseif ( $notify && ( 'cancelled' === $to || ( 'expired' === $to && self::isBankDeadline( $r, $reason ) ) ) ) {
				self::cancelled( $r, $reason );
			}
		} catch ( \Throwable $e ) {
			self::log( 'status', $r->id, $e ); // E-posta hatası ödeme/durum akışını asla düşürmez.
		}
	}

	/**
	 * Saat değişti (COMMIT sonrası).
	 *
	 * @param int|mixed  $id       Rezervasyon.
	 * @param mixed      $oldStart Eski başlangıç.
	 * @param bool|mixed $notify   Müşteriye bildirilsin mi.
	 */
	public static function onRescheduled( $id, $oldStart = null, $notify = true ): void {
		unset( $oldStart );
		$r = ReservationRepository::find( (int) $id );
		// Yalnız onaylı satır: tutulan (ödenmemiş) satıra REQUEST `.ics` gitmez; tutma sessizce dolarsa takvimde hayalet
		// randevu kalırdı. Yeni saat onay e-postasında güncel SEQUENCE ile gelir.
		if ( ! $notify || null === $r || 'confirmed' !== $r->status || ! ReservationRepository::customerNotify( $r->id ) ) {
			return;
		}
		self::safeSend( 'Temzilo_Customer_Rescheduled', array( $r ), self::orderOf( $r ) );
	}

	/**
	 * Müşteri kendi randevusunu iptal etti ya da taşıdı: yöneticiye bildirim (COMMIT sonrası; hata akışı düşürmez).
	 *
	 * @param Reservation             $r      Satır (taşımada yeni saatiyle).
	 * @param string                  $action `cancel` | `reschedule`.
	 * @param \DateTimeImmutable|null $from   Taşımada eski başlangıç.
	 */
	public static function customerChanged( Reservation $r, string $action, ?\DateTimeImmutable $from ): void {
		try {
			$email = function_exists( 'WC' ) ? ( WC()->mailer()->get_emails()['Temzilo_Admin_Customer_Change'] ?? null ) : null;
			if ( $email instanceof Email\AdminCustomerChange ) {
				$email->action = $action;
				$email->from   = $from;
				$email->trigger( array( $r ), self::orderOf( $r ), $action );
			}
		} catch ( \Throwable $e ) {
			self::log( 'customer_changed', $r->id, $e );
		}
	}

	/**
	 * Müşteriye yönetim bağlantısı e-postası (siparişin fatura adresine).
	 *
	 * @param \WC_Order $o   Sipariş.
	 * @param string    $url Bağlantı (belirteç içerir; saklanmaz, günlüğe yazılmaz).
	 * @return bool Gönderildi mi (e-posta kapalıysa false).
	 */
	public static function manageLink( \WC_Order $o, string $url ): bool {
		if ( ! self::isEnabled( 'Temzilo_Customer_Manage_Link' ) ) {
			return false;
		}
		try {
			$email = WC()->mailer()->get_emails()['Temzilo_Customer_Manage_Link'];
			$rows  = ReservationRepository::forOrder( $o->get_id(), true );
			if ( ! $email instanceof Email\CustomerManageLink || ! $rows ) {
				return false;
			}
			$email->manageUrl = $url;
			return $email->trigger( $rows, $o );
		} catch ( \Throwable $e ) {
			self::log( 'manage_link', $o->get_id(), $e );
			return false;
		}
	}

	/**
	 * E-posta WC ayarlarında açık mı.
	 *
	 * @param string $key `CLASSES` anahtarı.
	 */
	public static function isEnabled( string $key ): bool {
		if ( ! function_exists( 'WC' ) ) {
			return false;
		}
		$email = WC()->mailer()->get_emails()[ $key ] ?? null;
		return $email instanceof \WC_Email && $email->is_enabled();
	}

	/**
	 * Ödenmiş sipariş saatini alamadı (Task 10 `mhmtemzilo_conflict`).
	 *
	 * @param int|mixed       $orderId Sipariş.
	 * @param list<int>|mixed $ids     Çakışmaya geçen rezervasyonlar.
	 * @param string|mixed    $reason  late_paid_taken | superseded_paid.
	 */
	public static function onConflict( $orderId, $ids, $reason = '' ): void {
		$rows = array();
		foreach ( (array) $ids as $id ) {
			$r = ReservationRepository::find( (int) $id );
			if ( $r ) {
				$rows[] = $r;
			}
		}
		self::safeSend( 'Temzilo_Admin_Conflict', $rows, Fresh::order( (int) $orderId ), (string) $reason );
	}

	/**
	 * E-postayı WC postacısından alıp tetikler.
	 *
	 * @param string            $key    `CLASSES` anahtarı.
	 * @param list<Reservation> $rows   Rezervasyonlar.
	 * @param \WC_Order|null    $order  Sipariş.
	 * @param string            $reason Bağlam.
	 * @return bool Gönderildi mi.
	 */
	public static function send( string $key, array $rows, ?\WC_Order $order = null, string $reason = '' ): bool { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		if ( ! $rows || ! function_exists( 'WC' ) ) {
			return false;
		}
		$email = WC()->mailer()->get_emails()[ $key ] ?? null;
		return $email instanceof BookingEmail && $email->trigger( $rows, $order, $reason );
	}

	/**
	 * `send()`; hata günlüğe yazılır, sonraki gönderimi engellemez (müşteri ve yönetici e-postaları birbirinden bağımsız).
	 *
	 * @param string            $key    `CLASSES` anahtarı.
	 * @param list<Reservation> $rows   Rezervasyonlar.
	 * @param \WC_Order|null    $order  Sipariş.
	 * @param string            $reason Bağlam.
	 */
	private static function safeSend( string $key, array $rows, ?\WC_Order $order = null, string $reason = '' ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		try {
			self::send( $key, $rows, $order, $reason );
		} catch ( \Throwable $e ) {
			self::log( $key, $rows ? $rows[0]->id : 0, $e );
		}
	}

	/**
	 * Onay: elle eklenende satır başına, siparişte toplu bir kez.
	 *
	 * @param Reservation $r      Onaylanan satır.
	 * @param bool        $notify Müşteriye (elle eklenen için).
	 */
	private static function confirmed( Reservation $r, bool $notify ): void {
		if ( null === $r->orderId ) {
			// Döngü başına: süresi dolup yeniden alınan (reclaim → sequence++) elle randevu yeniden onay alır.
			$locked = ReservationRepository::recordOnce( $r->id, 'mailed_confirmed', array(), array( 'expect_status' => array( 'confirmed' ) ), null, false, true );
			if ( null === $locked ) {
				return;
			}
			if ( $notify ) {
				self::safeSend( 'Temzilo_Customer_Confirmed', array( $locked ) );
			}
			self::safeSend( 'Temzilo_Admin_New', array( $locked ) );
			return;
		}
		$orderId = $r->orderId;
		$rows    = self::underOrderLock(
			$orderId,
			static function () use ( $orderId ): array {
				$active = ReservationRepository::forOrder( $orderId, true );
				if ( ! $active ) {
					return array();
				}
				foreach ( $active as $row ) {
					if ( 'confirmed' !== $row->status ) {
						return array(); // Siparişin bir dilimi hâlâ tutuluyor: son onayda toplu gider.
					}
				}
				$order = Fresh::order( $orderId );
				if ( ! $order ) {
					return array();
				}
				$raw    = $order->get_meta( self::META_MAILED );
				$mailed = is_array( $raw ) ? array_map( 'intval', $raw ) : array();
				$new    = array_values( array_filter( $active, static fn( Reservation $row ): bool => ! in_array( $row->id, $mailed, true ) ) );
				if ( $new ) {
					$order->update_meta_data( self::META_MAILED, array_values( array_unique( array_merge( $mailed, array_map( static fn( Reservation $row ): int => $row->id, $new ) ) ) ) );
					$order->save_meta_data();
				}
				return $new;
			}
		);
		if ( ! $rows ) {
			return;
		}
		$order = Fresh::order( $orderId );
		self::safeSend( 'Temzilo_Customer_Confirmed', $rows, $order );
		self::safeSend( 'Temzilo_Admin_New', $rows, $order );
	}

	/**
	 * Onay e-postası göndermeden "gönderildi" işareti (elle eklenende `mailed_confirmed` olayı, siparişte META_MAILED).
	 *
	 * @param Reservation $r Onaylanan satır.
	 */
	private static function markConfirmedMailed( Reservation $r ): void {
		if ( null === $r->orderId ) {
			ReservationRepository::recordOnce( $r->id, 'mailed_confirmed', array(), array( 'expect_status' => array( 'confirmed' ) ), null, false, true );
			return;
		}
		$orderId = $r->orderId;
		$id      = $r->id;
		self::underOrderLock(
			$orderId,
			static function () use ( $orderId, $id ): array {
				$order = Fresh::order( $orderId );
				if ( ! $order ) {
					return array();
				}
				$raw    = $order->get_meta( self::META_MAILED );
				$mailed = is_array( $raw ) ? array_map( 'intval', $raw ) : array();
				if ( ! in_array( $id, $mailed, true ) ) {
					$mailed[] = $id;
					$order->update_meta_data( self::META_MAILED, $mailed );
					$order->save_meta_data();
				}
				return array();
			}
		);
	}

	/**
	 * Müşteri iptal: siparişin aynı duruma geçmiş, henüz bildirilmemiş satırları tek e-postada.
	 *
	 * @param Reservation $r      Geçen satır.
	 * @param string      $reason Olay nedeni; `customer` iken yalnız tetikleyen satır (kardeşler kendi olaylarıyla ayrı e-posta alır).
	 */
	private static function cancelled( Reservation $r, string $reason = '' ): void {
		if ( ! ReservationRepository::customerNotify( $r->id ) ) {
			return; // Elle eklenirken "e-posta gönderme" seçildi: müşteri bu randevudan hiç haberdar edilmedi.
		}
		$candidates = array( $r );
		if ( null !== $r->orderId && 'customer' !== $reason ) {
			foreach ( ReservationRepository::forOrder( $r->orderId ) as $row ) {
				if ( $row->id !== $r->id && $row->status === $r->status && ( 'cancelled' === $row->status || 'awaiting_transfer' === $row->paymentState ) ) {
					$candidates[] = $row;
				}
			}
		}
		$order = self::orderOf( $r ); // İşaretlerden ÖNCE: okuma hata verirse hiçbir satır işaretli ama e-postasız kalmaz.
		$rows  = array();
		foreach ( $candidates as $row ) {
			// İptal `.ics`'i yeni bir sürümdür (§15.11, I1): `cancelled` geçişi sequence'i iptal işleminde zaten artırdı
			// (bildirimden bağımsız, Codex final 4); havale son tarihi (`expired`) ise işaretle aynı işlemde artırır. İşaret
			// döngü başına: CANCEL → reclaim (sequence++) → REQUEST → yeniden iptal kendi CANCEL'ını alır; aynı döngüde
			// yineleme bastırılır.
			try {
				$locked = ReservationRepository::recordOnce( $row->id, 'mailed_cancelled', array(), array( 'expect_status' => array( $r->status ) ), null, 'cancelled' !== $r->status, true );
			} catch ( \Throwable $e ) {
				// Hata e-postayı düşürmez: önceki satırların işareti yazıldı, e-postaları şimdi gitmezse bir daha gitmez.
				// Kalan satırlar burada beklenmez (kilitli satır başına süre birikir): her biri kendi olayında ilk sırada denenir.
				self::log( 'cancelled', $row->id, $e );
				break;
			}
			if ( $locked ) {
				$rows[] = $locked;
			}
		}
		self::safeSend( 'Temzilo_Customer_Cancelled', $rows, $order, 'expired' === $r->status ? 'bank_expired' : ( 'customer' === $reason ? 'customer' : 'cancelled' ) );
	}

	/**
	 * Havale son tarihi mi: `bank_expired` ya da havale/çek siparişinin `awaiting_transfer` satırı tembel süre dolumuyla düştü
	 * (aynı iş olayı; iş henüz koşmadan başka bir alma birimi istedi). Kart tutması (`hold_expired`, kart `on-hold`) sessizdir.
	 *
	 * @param Reservation $r      Satır.
	 * @param string      $reason Olay nedeni.
	 */
	private static function isBankDeadline( Reservation $r, string $reason ): bool {
		if ( 'bank_expired' === $reason ) {
			return true;
		}
		if ( 'lazy_expired' !== $reason || 'awaiting_transfer' !== $r->paymentState || null === $r->orderId ) {
			return false;
		}
		$order = Fresh::order( $r->orderId );
		return $order && in_array( (string) $order->get_payment_method(), CheckoutFlow::transferMethods(), true );
	}

	/**
	 * Satırın siparişi (taze).
	 *
	 * @param Reservation $r Satır.
	 */
	private static function orderOf( Reservation $r ): ?\WC_Order {
		return null === $r->orderId ? null : Fresh::order( $r->orderId );
	}

	/**
	 * Sipariş posta kilidi (`GET_LOCK`) altında çalıştırır: eşzamanlı iki onay olayı aynı bayrağı birlikte okuyamaz.
	 * Kilit alınamazsa hiçbir şey yapılmaz (kilidi tutan istek aynı kararı güncel veriyle verir) ve günlüğe yazılır.
	 *
	 * @param int                          $orderId Sipariş.
	 * @param callable():list<Reservation> $work İş.
	 * @return list<Reservation>
	 */
	private static function underOrderLock( int $orderId, callable $work ): array {
		global $wpdb;
		$name = $wpdb->prefix . 'mhmtemzilo_mail_' . $orderId;
		$name = strlen( $name ) <= 64 ? $name : 'mhmtemzilo_' . md5( $name );
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_TIMEOUT ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL adlı kilidi (GET_LOCK): veri sorgusu değil, önbelleklenemez; WordPress'te karşılığı yok.
		if ( '1' !== (string) $got ) {
			self::log( 'lock', $orderId, new \RuntimeException( 'mhmtemzilo_mail_lock_busy' ) );
			return array();
		}
		try {
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL adlı kilidinin bırakılması (RELEASE_LOCK): veri sorgusu değil, önbelleklenemez.
		}
	}

	/**
	 * WC günlüğü.
	 *
	 * @param string     $what Ne.
	 * @param int        $id   Kimlik.
	 * @param \Throwable $e    Hata.
	 */
	private static function log( string $what, int $id, \Throwable $e ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( sprintf( 'temzilo notify %s #%d: %s', $what, $id, $e->getMessage() ), array( 'source' => 'mhm-temzilo' ) );
		}
	}
}
