<?php
/**
 * Ödeme algılama (spec §6.4, §15.1, §15.2, §15.3).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Lifecycle;

use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\EventLog;
use MhmTemzilo\Reservation\LockBusyException;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SlotTakenException;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Support\Fresh;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- imzalar sözleşmeyle camelCase.

/**
 * Ana dinleyici `woocommerce_order_status_changed` (WC 11.2.1 `class-wc-order.php:478`): kurulu PayTR başarıda
 * `payment_complete()` ÇAĞIRMAZ, yalnız `update_status($options['paytr_order_status'])` yapar. `woocommerce_payment_complete`
 * (`class-wc-order.php:186`) ikincil yol; ikisi aynı idempotent işleyiciye (`onPaid`) gider.
 *
 * Karar her seferinde siparişin TAZE okunmuş durumundan ve satırların kilit altında yeniden okunmuş durumundan verilir
 * (depo `expect_status`): aynı bildirimin iki kez gelmesi tek onay üretir.
 */
final class PaymentListener {

	/** Kilit meşgul/veritabanı hatasında siparişi yeniden değerlendiren iş (`['order_id' => …, 'attempt' => n]`). */
	public const SYNC_HOOK = 'mhmappt_order_sync';

	/** Yeniden deneme gecikmesi (sn). */
	private const RETRY_DELAY = 60;

	/** En fazla yeniden deneme; sonra yönetici notu düşülür ve zincir durur. */
	public const MAX_ATTEMPTS = 10;

	/**
	 * Koşan `mhmappt_order_sync` işinin deneme numarası (0 = kanca/ilk karar). `retryLater` bir sonrakini kurar.
	 *
	 * @var int
	 */
	private static int $attempt = 0;

	/** `on-hold`a geçişte havale süresinin bağlandığı kaynak durumlar. */
	private const TRANSFER_FROM = array( 'pending', 'failed', 'checkout-draft' );

	/**
	 * Kancalar.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_status_changed', array( self::class, 'onStatusChanged' ), 10, 3 );
		add_action( 'woocommerce_payment_complete', array( self::class, 'onPaid' ) );
		add_action( 'woocommerce_order_fully_refunded', array( self::class, 'onFullyRefunded' ) );
		add_action( 'woocommerce_before_trash_order', array( self::class, 'onOrderRemoved' ) );
		add_action( 'woocommerce_before_delete_order', array( self::class, 'onOrderRemoved' ) );
		add_action( 'wp_trash_post', array( self::class, 'onPostRemoved' ) );
		add_action( 'before_delete_post', array( self::class, 'onPostRemoved' ) );
		add_action( self::SYNC_HOOK, array( self::class, 'sync' ), 10, 2 );
	}

	/**
	 * Durum değişimi: ödenmiş durum → onay; `cancelled` → bırak; `pending|failed → on-hold` → havale süresi.
	 * `failed` tutmaya dokunmaz (tutma süresi dolana kadar dilim bu siparişindir, spec senaryo 5).
	 *
	 * @param int|mixed    $orderId Sipariş.
	 * @param string|mixed $from    Eski durum.
	 * @param string|mixed $to      Yeni durum.
	 */
	public static function onStatusChanged( $orderId, $from, $to ): void {
		$orderId = (int) $orderId;
		if ( in_array( $to, wc_get_is_paid_statuses(), true ) ) {
			self::onPaid( $orderId );
		} elseif ( 'cancelled' === $to ) {
			self::onCancelled( $orderId );
		} elseif ( 'on-hold' === $to && in_array( $from, self::TRANSFER_FROM, true ) ) {
			self::onTransfer( $orderId );
		}
	}

	/**
	 * Sipariş ödenmiş duruma geçti (idempotent). Kapıda ödemede (`cod`) ödeme durumu `paid` değil `on_site` olur.
	 * 1. `held` satırlar → `confirmed`.
	 * 2. `expired` ya da SİPARİŞLE birlikte iptal edilmiş satır varsa (etkin satır olsa da): sipariş geneli yeniden alma →
	 *    `confirmed`; dolu ya da saati geçmiş → `conflict` + `mhmtemzilo_conflict` (geç ödeme, spec senaryo 8). Başka
	 *    randevunun üstüne asla yazılmaz.
	 * 3. Etkin ve geri alınacak satır yok, yalnız `superseded` varsa (aynı oturumun yeni siparişi aldı): yeniden alınmaz →
	 *    `conflict` (§15.3). Etkin satır varken `superseded` satırlar yeniden gönderimin eskileridir, yok sayılır.
	 *
	 * @param int|mixed $orderId Sipariş.
	 */
	public static function onPaid( $orderId ): void {
		$orderId = (int) $orderId;
		$state   = self::settleState( $orderId );
		if ( null === $state ) {
			return;
		}
		try {
			// Kilit altında tutmayan bir yeniden okuma kararı bayatlarsa (satır arada değişti) bir kez daha karar verilir.
			for ( $attempt = 0; $attempt < 2; $attempt++ ) {
				if ( self::settlePaid( $orderId, $state ) ) {
					return;
				}
			}
		} catch ( LockBusyException | \RuntimeException $e ) {
			self::retryLater( $orderId, $e );
		} catch ( \LogicException $e ) {
			self::log( $orderId, $e );
		}
	}

	/**
	 * Sipariş iptal edildi: etkin ya da çakışmalı satırlar `cancelled`, birimler silinir. Son durumdaki (`expired` dahil)
	 * satırlar ezilmez.
	 *
	 * @param int $orderId Sipariş.
	 */
	public static function onCancelled( int $orderId ): void {
		if ( ! self::hasOpen( $orderId ) ) {
			return;
		}
		try {
			ReservationRepository::releaseForOrder( $orderId, 'cancelled' );
		} catch ( LockBusyException | \RuntimeException $e ) {
			self::retryLater( $orderId, $e );
		}
	}

	/**
	 * Tam iade (`woocommerce_order_fully_refunded`, `wc-order-functions.php:726`): etkin ya da çakışmalı satırlar TEK
	 * işlemde `cancelled/refunded`. Kısmi iade randevuya dokunmaz (kanca bağlanmaz; yönetici karar verir).
	 *
	 * @param int|mixed $orderId Sipariş.
	 */
	public static function onFullyRefunded( $orderId ): void {
		$orderId = (int) $orderId;
		try {
			// Tek işlem (final review F6): olaylar hepsi yazıldıktan sonra gelir, müşteri iptal e-postası sipariş başına bir.
			ReservationRepository::cancelForOrder( $orderId, 'refunded', ReservationRepository::OPEN, 'refunded' );
		} catch ( LockBusyException | \RuntimeException $e ) {
			self::retryLater( $orderId, $e );
		}
	}

	/**
	 * Sipariş çöpe atıldı ya da kalıcı silindi (final review F9): etkin ya da çakışmalı satırlar depo yolundan `cancelled` (reason
	 * `order_deleted`, müşteriye e-posta yok); saat boşalır. İdempotent (açık satır yoksa hiçbir şey).
	 *
	 * Kancalar: `woocommerce_before_trash_order` / `woocommerce_before_delete_order` (HPOS ve eski depolama, `$order->delete()`),
	 * eski depolamanın yazı listesi `wp_trash_post` / `before_delete_post` (WC sipariş kancası tetiklenmez). Çöpten geri alma
	 * satırı canlandırmaz (bilinçli): saat bu arada başkasına verilmiş olabilir; yönetici gerekirse yeni randevu ekler.
	 *
	 * @param int|mixed $orderId Sipariş (ya da yazı) kimliği.
	 */
	public static function onOrderRemoved( $orderId ): void {
		$orderId = (int) $orderId;
		if ( $orderId <= 0 || ! self::hasOpen( $orderId ) ) {
			return;
		}
		try {
			ReservationRepository::cancelForOrder( $orderId, 'order_deleted', ReservationRepository::OPEN, null, false );
		} catch ( \Throwable $e ) {
			// Pre-ZIP gate G4: hiçbir istisna (LogicException, \Error dahil) sipariş silmeyi durdurmaz.
			self::log( $orderId, $e ); // Sipariş gidiyor: yeniden deneme işi siparişi bulamaz; satır yönetici listesinde kalır.
		}
	}

	/**
	 * Siparişle birlikte kapanacak satır var mı.
	 *
	 * @param int $orderId Sipariş.
	 */
	private static function hasOpen( int $orderId ): bool {
		foreach ( ReservationRepository::forOrder( $orderId ) as $r ) {
			if ( in_array( $r->status, ReservationRepository::OPEN, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Eski depolama yazı listesi (`wp_trash_post`, `before_delete_post`): yalnız sipariş yazı türlerinde.
	 *
	 * @param int|mixed $postId Yazı.
	 */
	public static function onPostRemoved( $postId ): void {
		$postId = (int) $postId;
		if ( $postId > 0 && in_array( get_post_type( $postId ), wc_get_order_types(), true ) ) {
			self::onOrderRemoved( $postId );
		}
	}

	/**
	 * Havale süresi ödeme yöntemine değil `pending → on-hold` geçişine bağlanır (bacs, çek, özel EFT): tutma
	 * `şimdi + bankHoldHours`, `payment_state=awaiting_transfer`; işler yeniden kurulur.
	 *
	 * @param int $orderId Sipariş.
	 */
	public static function onTransfer( int $orderId ): void {
		$held = array_filter( ReservationRepository::forOrder( $orderId, true ), static fn( Reservation $r ): bool => 'held' === $r->status );
		if ( ! $held ) {
			return;
		}
		try {
			ReservationRepository::refreshHold( $orderId, Clock::now()->modify( '+' . Rules::load()->bankHoldHours . ' hours' ) );
			foreach ( $held as $r ) {
				if ( 'awaiting_transfer' !== $r->paymentState ) {
					ReservationRepository::setStatus(
						$r->id,
						'held',
						'awaiting_transfer',
						array(
							'expect_status' => array( 'held' ),
							'reason'        => 'transfer',
						)
					);
				}
			}
		} catch ( LockBusyException | \RuntimeException $e ) {
			self::log( $orderId, $e ); // Tutma kart süresiyle sürer; yönetici süreyi uzatabilir.
		}
		HoldScheduler::rescheduleOrder( $orderId );
	}

	/**
	 * Yeniden deneme işi: siparişin GÜNCEL durumuna göre aynı işleyiciler.
	 *
	 * @param int|mixed $orderId Sipariş.
	 * @param int|mixed $attempt Bu işin deneme numarası (1..MAX_ATTEMPTS).
	 */
	public static function sync( $orderId, $attempt = 1 ): void {
		$orderId = (int) $orderId;
		$order   = Fresh::order( $orderId );
		if ( ! $order ) {
			return;
		}
		$previous      = self::$attempt;
		self::$attempt = max( 1, (int) $attempt );
		try {
			if ( null !== self::settleState( $orderId ) ) {
				self::onPaid( $orderId );
			} elseif ( $order->has_status( 'cancelled' ) ) {
				self::onCancelled( $orderId );
			} elseif ( $order->has_status( 'refunded' ) ) {
				self::onFullyRefunded( $orderId );
			}
		} finally {
			self::$attempt = $previous;
		}
	}

	/**
	 * Sipariş (taze okunmuş) ödenmiş durumdaysa randevunun alacağı ödeme durumu: kapıda ödeme `on_site`, diğerleri `paid`;
	 * ödenmiş durumda değilse null. Mağazanın elle kapıda ödemeye çevirdiği kart siparişi de böylece onaylanır.
	 *
	 * @param int $orderId Sipariş.
	 */
	public static function settleState( int $orderId ): ?string {
		$order = Fresh::order( $orderId );
		if ( ! $order || ! in_array( $order->get_status(), wc_get_is_paid_statuses(), true ) ) {
			return null;
		}
		return 'cod' === $order->get_payment_method() ? 'on_site' : 'paid';
	}

	/**
	 * Temzilo siparişi mi: rezervasyonu, saklı talebi ya da randevulu kalemi var (409 sonrası rezervasyonsuz ara sipariş dahil).
	 *
	 * @param \WC_Order $order Sipariş.
	 */
	public static function isTemziloOrder( \WC_Order $order ): bool {
		if ( $order->get_meta( CheckoutFlow::META_REQUESTED ) || ReservationRepository::forOrder( $order->get_id() ) ) {
			return true;
		}
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
			if ( $product instanceof \WC_Product && BookableProduct::from( $product ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Tek karar turu. true = karar uygulandı ya da yapılacak bir şey yok; false = satır arada değişti, yeniden oku.
	 *
	 * @param int    $orderId Sipariş.
	 * @param string $state   Yazılacak ödeme durumu: paid | on_site.
	 * @throws LockBusyException Sipariş kilidi alınamadı.
	 * @throws \LogicException Satır yeniden almaya uygun değil (arada iptal edildi).
	 */
	private static function settlePaid( int $orderId, string $state ): bool {
		$rows = ReservationRepository::forOrder( $orderId );
		if ( ! $rows ) {
			return true;
		}
		$by = static function ( string ...$statuses ) use ( &$rows ): array {
			return array_values( array_filter( $rows, static fn( Reservation $r ): bool => in_array( $r->status, $statuses, true ) ) );
		};

		$stable = true;
		foreach ( $by( 'held' ) as $r ) {
			$stable = ReservationRepository::setStatus(
				$r->id,
				'confirmed',
				$state,
				array(
					'expect_status' => array( 'held' ),
					'reason'        => 'paid',
				)
			) && $stable;
		}

		// Siparişin HER `expired` satırı ödenmiş dilimdir (etkin satır olsa da): çok dilimli siparişte tembel süre dolumu
		// satır başınadır, bir kısmı düşmüş olabilir. Yeniden gönderilen eski dilimler `expired` değil `superseded` olur
		// (`replaceForOrder`), onlar burada yok sayılır. Siparişle birlikte iptal edilen satır da sipariş yeniden
		// etkinleşince müşterinindir; kişinin (yönetici/müşteri) iptal ettiği ya da parası tamamen iade edilmiş randevu
		// geri alınmaz.
		$expired = $by( 'expired' );
		$undone  = array_values( array_filter( $by( 'cancelled' ), static fn( Reservation $r ): bool => 'order' === ( self::lastCancel( $r->id )['reason'] ?? null ) ) );
		$undone  = $undone && self::fullyRefunded( $orderId ) ? array() : $undone;
		// Siparişle birlikte kapanmış çakışma yine çakışma olur, saati boş olsa da alınmaz: yerine yeni sipariş geçmiş bir
		// randevu bu kapıdan geri gelmemeli.
		$was_open = array_values( array_filter( $undone, static fn( Reservation $r ): bool => 'conflict' === ( self::lastCancel( $r->id )['from'] ?? null ) ) );
		$undone   = array_values( array_udiff( $undone, $was_open, static fn( Reservation $a, Reservation $b ): int => $a->id <=> $b->id ) );
		if ( $was_open ) {
			self::reopenConflicts( $orderId, $was_open, $state );
			$rows = ReservationRepository::forOrder( $orderId );
			if ( ! $expired && ! $undone && ! $by( 'held', 'confirmed' ) ) {
				return $stable;
			}
		}
		if ( $expired || $undone ) {
			$stable = self::takeBack( $orderId, $expired, $undone, $state ) && $stable;
			$rows   = ReservationRepository::forOrder( $orderId );
			if ( ! $stable || ! $by( 'held', 'confirmed' ) ) {
				return $stable;
			}
		}
		if ( 'paid' !== $state ) {
			return $stable; // Kapıda ödemede para gelmedi: aşağıdaki "ödeme geldi" uyarıları geçersiz.
		}

		// Yönetici ya da müşteri ÖDEMEDEN ÖNCE iptal ettiği randevunun siparişi sonradan ödendi (Task 13 I1): saat yeniden
		// ALINMAZ, sessizce de yutulmaz → not + çakışma e-postası. Satır başına bir kez. Ödenmiş randevunun yönetici iptali
		// sonraki "ödendi" olaylarında (completed, payment_complete yinelemesi, sync) çakışma SAYILMAZ (Task 13 N1).
		$cancelled = array_values( array_filter( $by( 'cancelled' ), static fn( Reservation $r ): bool => ! in_array( $r->paymentState, array( 'paid', 'free' ), true ) && self::cancelledWhileUnpaid( $r->id ) ) );
		$active    = $by( 'held', 'confirmed' );
		if ( $active ) {
			// Yeniden gönderimin `superseded` eski satırları yok sayılır. Kısmi iptalde yalnız iptal edilen saatin parası da
			// alındıysa uyarılır.
			if ( $cancelled && self::paidForMore( $orderId, count( $active ) ) ) {
				$ids = self::flagAdminCancelled( $orderId, $cancelled );
				if ( $ids ) {
					self::fireConflict( $orderId, $ids, 'admin_cancelled_paid' );
				}
			}
			return $stable;
		}

		// Yalnız `superseded` satır (aynı oturumun yeni siparişi aldı): yeniden alınmaz → çakışma (§15.3).
		$superseded = $by( 'superseded' );
		$sup_ids    = $superseded ? self::markConflict( $orderId, $superseded, 'superseded_paid', $state, false ) : array();
		$adm_ids    = $cancelled ? self::flagAdminCancelled( $orderId, $cancelled ) : array();

		// Aynı siparişte iki tür birden: tek birleşik çakışma (tek e-posta).
		if ( $sup_ids && $adm_ids ) {
			$ids = array_merge( $sup_ids, $adm_ids );
			sort( $ids );
			self::fireConflict( $orderId, $ids, 'superseded_admin_cancelled_paid' );
		} elseif ( $sup_ids ) {
			self::fireConflict( $orderId, $sup_ids, 'superseded_paid' );
		} elseif ( $adm_ids ) {
			self::fireConflict( $orderId, $adm_ids, 'admin_cancelled_paid' );
		}
		return true;
	}

	/**
	 * Siparişle birlikte kapanmış çakışmaları önceki nedenleriyle yeniden açar (not + e-posta; neden başına bir kez).
	 *
	 * @param int               $orderId Sipariş.
	 * @param list<Reservation> $rows    Satırlar.
	 * @param string            $state   Yazılacak ödeme durumu.
	 */
	private static function reopenConflicts( int $orderId, array $rows, string $state ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$groups = array();
		foreach ( $rows as $r ) {
			$reason = 'released_order_active';
			foreach ( EventLog::for( $r->id ) as $e ) {
				if ( 'status' === $e['type'] && 'conflict' === ( $e['data']['to'] ?? null ) && '' !== (string) ( $e['data']['reason'] ?? '' ) ) {
					$reason = (string) $e['data']['reason'];
				}
			}
			$groups[ $reason ][] = $r;
		}
		foreach ( $groups as $reason => $group ) {
			self::markConflict( $orderId, $group, (string) $reason, $state );
		}
	}

	/**
	 * Bırakılmış dilimleri siparişe geri verir: hepsi ya da hiçbiri. Dolu ya da saati geçmiş olanlar `conflict` olur.
	 *
	 * @param int               $orderId Sipariş.
	 * @param list<Reservation> $expired Süresi dolmuş satırlar.
	 * @param list<Reservation> $undone  Siparişle birlikte iptal edilmiş satırlar.
	 * @param string            $state   Yazılacak ödeme durumu.
	 * @return bool false = satır arada değişti, yeniden oku.
	 * @throws LockBusyException Sipariş kilidi alınamadı.
	 * @throws \LogicException Satır yeniden almaya uygun değil (arada iptal edildi).
	 */
	private static function takeBack( int $orderId, array $expired, array $undone, string $state ): bool { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$now    = Clock::now();
		$past   = array_values( array_filter( $undone, static fn( Reservation $r ): bool => $r->startsAt < $now ) );
		$undone = array_values( array_filter( $undone, static fn( Reservation $r ): bool => $r->startsAt >= $now ) );
		$late   = 'paid' === $state && ! $undone && ! $past; // Yalnız süresi dolmuş tutma + ödeme: 1.4.0 metinleri ve nedeni.
		$reason = $late ? 'late_paid_taken' : 'released_order_active';
		$back   = array_merge( $expired, $undone );
		$lost   = self::recentlyPaid( $orderId ) ? $past : array(); // Eski siparişin geçmiş randevusu sonradan uyarı üretmez.
		$done   = true;
		if ( $back ) {
			try {
				$done = ReservationRepository::reclaim(
					$back[0]->id,
					array(
						'expect_status' => array( $back[0]->status ),
						'ids'           => array_map( static fn( Reservation $r ): int => $r->id, $back ), // Çakışma kendiliğinden saat almaz.
						'cancelled_ids' => array_map( static fn( Reservation $r ): int => $r->id, $undone ),
						'payment_state' => $state,
						'reason'        => 'late_paid',
					)
				);
				if ( $done ) {
					self::note(
						$orderId,
						$late
							? __( 'MHM Temzilo: payment arrived after the booking hold expired. The time slot was still free and has been booked again.', 'mhm-temzilo' )
							: __( 'MHM Temzilo: the order became active again after its booking had been released. The time slot was still free and has been booked again.', 'mhm-temzilo' )
					);
				}
			} catch ( SlotTakenException $e ) {
				$lost = array_merge( $lost, $back );
			}
		}
		if ( $lost ) {
			self::markConflict( $orderId, $lost, $reason, $state );
		}
		return $done;
	}

	/**
	 * Kısmen iptal edilmiş siparişte etkin saatlerden fazlasının parası mı alındı. İade yapılmışsa, kalem adedi düşürülmüşse
	 * ya da ödeme yeni değilse (güncelleme öncesinden kalan sipariş) hayır.
	 *
	 * @param int $orderId Sipariş.
	 * @param int $active  Etkin randevu sayısı.
	 */
	private static function paidForMore( int $orderId, int $active ): bool {
		$order = Fresh::order( $orderId );
		if ( ! $order || (float) $order->get_total_refunded() > 0 || ! self::recentlyPaid( $orderId ) ) {
			return false;
		}
		$paid = 0;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
			if ( $product instanceof \WC_Product && BookableProduct::from( $product ) ) {
				$paid += (int) $item->get_quantity();
			}
		}
		return $paid > $active;
	}

	/**
	 * Siparişin parası tamamen geri ödendi mi.
	 *
	 * @param int $orderId Sipariş.
	 */
	private static function fullyRefunded( int $orderId ): bool {
		$order = Fresh::order( $orderId );
		return $order && (float) $order->get_total_refunded() > 0 && (float) $order->get_remaining_refund_amount() <= 0;
	}

	/**
	 * Sipariş son bir gün içinde mi ödendi (ödeme tarihi yoksa evet: geçiş şu anda oluyor).
	 *
	 * @param int $orderId Sipariş.
	 */
	private static function recentlyPaid( int $orderId ): bool {
		$order = Fresh::order( $orderId );
		$date  = $order ? $order->get_date_paid() : null;
		return ! $date || $date->getTimestamp() > time() - DAY_IN_SECONDS;
	}

	/**
	 * Son `cancelled` geçişi yöneticinin (`reason=admin`) ya da müşterinin (`reason=customer`) ödenmemiş tutmayı (`from=held`)
	 * iptali mi? (`free` ödenmiş sayılır: süzgeç çağıranda.)
	 *
	 * @param int $id Rezervasyon.
	 */
	private static function cancelledWhileUnpaid( int $id ): bool {
		$last = self::lastCancel( $id );
		return null !== $last && in_array( $last['reason'] ?? null, array( 'admin', 'customer' ), true ) && 'held' === ( $last['from'] ?? null );
	}

	/**
	 * Son `cancelled` geçişinin olay verisi (yoksa null).
	 *
	 * @param int $id Rezervasyon.
	 * @return array<string,mixed>|null
	 */
	private static function lastCancel( int $id ): ?array {
		$last = null;
		foreach ( EventLog::for( $id ) as $e ) {
			if ( 'status' === $e['type'] && 'cancelled' === ( $e['data']['to'] ?? null ) ) {
				$last = (array) $e['data'];
			}
		}
		return $last;
	}

	/**
	 * Yönetici iptali + ödeme: satırlar `cancelled` kalır (birim yok); her satır için bir kez işaret (`recordOnce`),
	 * en az biri yeni işaretlendiyse not. Kancayı çağıran (`settlePaid`) tetikler.
	 *
	 * @param int               $orderId Sipariş.
	 * @param list<Reservation> $rows    Yönetici iptali satırlar.
	 * @return list<int> Yeni işaretlenenler.
	 */
	private static function flagAdminCancelled( int $orderId, array $rows ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$ids      = array();
		$by_admin = true;
		foreach ( $rows as $r ) {
			$marked = ReservationRepository::recordOnce( $r->id, 'admin_cancelled_paid', array( 'order_id' => $orderId ), array( 'expect_status' => array( 'cancelled' ) ), array() );
			if ( null !== $marked ) {
				$ids[]    = $r->id;
				$by_admin = $by_admin && 'admin' === ( self::lastCancel( $r->id )['reason'] ?? null );
			}
		}
		if ( $ids ) {
			// Müşteri iptalinde (ya da karışık) "yönetici" denmez; çakışma neden kodu aynı kalır.
			self::note(
				$orderId,
				$by_admin
					? __( 'MHM Temzilo: payment arrived for a booking that was cancelled by an administrator before the payment arrived. The time slot was not booked again. Refund the order or set a new time manually.', 'mhm-temzilo' )
					: __( 'MHM Temzilo: payment arrived for a booking that was cancelled before the payment arrived. The time slot was not booked again. Refund the order or set a new time manually.', 'mhm-temzilo' )
			);
		}
		return $ids;
	}

	/**
	 * Satırları `conflict` yapar; en az biri gerçekten geçtiyse (yinelenen bildirimde değil) not + `mhmtemzilo_conflict`.
	 *
	 * @param int               $orderId Sipariş.
	 * @param list<Reservation> $rows    Satırlar.
	 * @param string            $reason  late_paid_taken | superseded_paid | released_order_active.
	 * @param string            $state   Yazılacak ödeme durumu.
	 * @param bool              $fire    `mhmtemzilo_conflict` burada tetiklensin mi (false = çağıran birleştirir).
	 * @return list<int> Çakışmaya geçenler.
	 */
	private static function markConflict( int $orderId, array $rows, string $reason, string $state, bool $fire = true ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$ids = array();
		foreach ( $rows as $r ) {
			$changed = ReservationRepository::setStatus(
				$r->id,
				'conflict',
				$state,
				array(
					'expect_status' => array( $r->status ), // Kilit altında yeniden doğrulanır.
					'reason'        => $reason,
				)
			);
			if ( $changed ) {
				$ids[] = $r->id;
			}
		}
		if ( ! $ids ) {
			return array();
		}
		$texts = array(
			'superseded_paid'       => __( 'MHM Temzilo: payment arrived for a booking that had been replaced by a newer order. The time slot was not booked again. Refund or reschedule manually.', 'mhm-temzilo' ),
			'released_order_active' => __( 'MHM Temzilo: the order became active again after its booking had been released, but the time slot is no longer available. Refund or reschedule manually.', 'mhm-temzilo' ),
		);
		self::note( $orderId, $texts[ $reason ] ?? __( 'MHM Temzilo: payment arrived after the booking hold expired and the time slot is taken by another booking. Refund or reschedule manually.', 'mhm-temzilo' ) );
		if ( $fire ) {
			self::fireConflict( $orderId, $ids, $reason );
		}
		return $ids;
	}

	/**
	 * Yöneticiye çakışma kancası.
	 *
	 * @param int       $orderId Sipariş.
	 * @param list<int> $ids     Rezervasyonlar.
	 * @param string    $reason  Neden.
	 */
	private static function fireConflict( int $orderId, array $ids, string $reason ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		/**
		 * Ödenmiş sipariş saatini alamadı (yönetici çakışma e-postası, Task 11).
		 *
		 * @param int       $orderId Sipariş.
		 * @param list<int> $ids     Çakışmaya geçen rezervasyonlar.
		 * @param string    $reason  late_paid_taken | superseded_paid | admin_cancelled_paid | superseded_admin_cancelled_paid | released_order_active.
		 */
		do_action( 'mhmtemzilo_conflict', $orderId, $ids, $reason );
	}

	/**
	 * Sipariş notu (yöneticiye).
	 *
	 * @param int    $orderId Sipariş.
	 * @param string $text    Metin.
	 */
	private static function note( int $orderId, string $text ): void {
		$order = Fresh::order( $orderId );
		if ( $order ) {
			$order->add_order_note( $text );
		}
	}

	/**
	 * Karar verilemedi (kilit meşgul / veritabanı hatası): sipariş bir dakika sonra yeniden değerlendirilir. Tutma bu
	 * arada dolarsa süre dolumu işi ödenmiş siparişi düşürmez, onayı dener (`HoldScheduler::expire`).
	 *
	 * Yineleme denetimi yalnız BEKLEYEN işlere bakar: `as_has_scheduled_action` koşan (RUNNING) işi de sayar, bu yüzden
	 * yeniden deneme işinin içinden kurulamazdı (zincir ilk tekrarda kopardı). Deneme sayısı `MAX_ATTEMPTS` ile sınırlı;
	 * sınırda yönetici notu düşülür.
	 *
	 * @param int        $orderId Sipariş.
	 * @param \Throwable $e       Neden.
	 */
	private static function retryLater( int $orderId, \Throwable $e ): void {
		self::log( $orderId, $e );
		if ( ! function_exists( 'as_schedule_single_action' ) || self::pendingSync( $orderId ) ) {
			return;
		}
		$next = self::$attempt + 1;
		if ( $next > self::MAX_ATTEMPTS ) {
			self::note( $orderId, __( 'MHM Temzilo: the booking could not be updated after repeated attempts because the order was busy. Check the booking of this order manually.', 'mhm-temzilo' ) );
			return;
		}
		as_schedule_single_action(
			time() + self::RETRY_DELAY,
			self::SYNC_HOOK,
			array(
				'order_id' => $orderId,
				'attempt'  => $next,
			),
			HoldScheduler::GROUP
		);
	}

	/**
	 * Sipariş için BEKLEYEN (koşan değil) bir yeniden deneme işi var mı.
	 *
	 * @param int $orderId Sipariş.
	 */
	private static function pendingSync( int $orderId ): bool {
		$actions = as_get_scheduled_actions(
			array(
				'hook'                  => self::SYNC_HOOK,
				'group'                 => HoldScheduler::GROUP,
				'status'                => \ActionScheduler_Store::STATUS_PENDING,
				'args'                  => array( 'order_id' => $orderId ),
				'partial_args_matching' => 'like',
				'per_page'              => -1,
			)
		);
		foreach ( $actions as $action ) {
			if ( (int) ( $action->get_args()['order_id'] ?? 0 ) === $orderId ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * WC günlüğü.
	 *
	 * @param int        $orderId Sipariş.
	 * @param \Throwable $e       Hata.
	 */
	private static function log( int $orderId, \Throwable $e ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( sprintf( 'temzilo order #%d: %s', $orderId, $e->getMessage() ), array( 'source' => 'mhm-temzilo' ) );
		}
	}
}
