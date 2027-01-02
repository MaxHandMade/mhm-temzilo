<?php
/**
 * Rezervasyon deposu: atomik alma, bırakma, yeniden zamanlama, sorgu. Rezervasyon olaylarının TEK kaynağı.
 *
 * Çakışmayı veritabanı çözer: `mhmappt_occupancy` UNIQUE KEY mhmappt_unit(resource_id, unit_start, seat). Her yazma tek
 * bir InnoDB işleminde yapılır; birimler artan `unit_start` sırasıyla eklenir (kilitlenme önlemi); 1062 → (süresi geçmiş
 * tutma ise tembel bırakma + tek yeniden ekleme, değilse) ROLLBACK + SlotTakenException; 1213/1205 → TÜM işlem bir kez
 * baştan, sonra çakışma. Olaylar yalnız COMMIT'ten SONRA tetiklenir; geri alınan işlem olay üretmez.
 *
 * Serileştirme (spec §15.1, §15.3, §15.8):
 * - YARATMA kararları (yeni sipariş, oturum supersede, kota) adlı MySQL kilitleriyle serileştirilir; sıra her zaman
 *   `{prefix}mhmtemzilo_sess_{hash}` → `{prefix}mhmtemzilo_ip_{hash}` → `{prefix}mhmtemzilo_order_{id}` →
 *   `{prefix}mhmtemzilo_res_{takvim}` (takvimler numara sırasıyla; ad alanı sunucu geneli olduğundan tablo önekiyle; işlemden
 *   ÖNCE alınır, `finally` ile bırakılır). Kilit alınamaz/okunamazsa LockBusyException ("karar verilemedi").
 * - Bir takvime birim EKLEMEK ve birimin SAHİBİNİ DEĞİŞTİRMEK o takvimin kilidini ister; hangi takvimlere dokunulacağı
 *   kilitlerden önce okunur, kilitsiz kalan bir takvime yazmak gerekirse yazılmaz (LockBusyException, `assertLocked`).
 *   Birim SİLMEK takvim kilidi istemez: siparişi bırakan yollar yalnız sipariş kilidiyle çalışır.
 * - Adlı kilit altındaki ARAMALAR (siparişin/oturumun satırları, kota sayımı) DÜZ okumadır: ikincil indekste 0 satıra
 *   `FOR UPDATE` boşluk kilidi alır; boşluk kilitleri birbiriyle uyumlu olduğundan ilgisiz müşterilerin eklemeleri
 *   birbirini bekler ve kilitlenir (1213). Anlık görüntü adlı kilitten SONRA başladığı için düz okuma günceldir.
 * - GEÇİŞLER yalnız VAR OLDUĞU bilinen satırları birincil anahtarla `FOR UPDATE` kilitler (kayıt kilidi) ve durumu/
 *   `sequence`'i YENİDEN okur; durum artık uymuyorsa ya da çağıranın beklentisi (`expect_*`) tutmazsa hiçbir şey
 *   yazılmaz (false). 1213/1205 yeniden denemesi de tükenirse LockBusyException (asla "saat dolu" değil).
 *
 * İç içe işlem yok: WC 11.2.1'de `wc_transaction_query` ödeme yolunda kullanılmaz (yalnız Fulfillments veri deposu);
 * deponun kendi işlemi iç içe açılmaya kalkılırsa LogicException atılır. Bu sınıfta `exit` eden yol yoktur; kilitler
 * `finally`de bırakılır.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Reservation;

use MhmTemzilo\Availability\BusyTimes;
use MhmTemzilo\Availability\Units;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Notify\Contact;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- yöntem, parametre ve Reservation alan ve parametre adları sözleşmeyle camelCase (plan Task 6).
// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- transact() üzerinden dolaylı atılan istisnalar da sözleşme olarak belgelenir.

/**
 * Statik depo (eklentinin diğer depolarıyla aynı kalıp).
 */
final class ReservationRepository {

	/** Etkin durumlar: randevu bekleniyor. */
	public const ACTIVE = array( 'held', 'confirmed' );

	/** Birim tutan durumlar: etkinler + bitmiş randevu (saati geçmişte de doludur). `FREEING`'in tersi. */
	public const OCCUPYING = array( 'held', 'confirmed', 'completed', 'no_show' );

	/** Siparişle birlikte kapanan durumlar: etkinler + mağazanın çözmesini bekleyen çakışma. */
	public const OPEN = array( 'held', 'confirmed', 'conflict' );

	/** Bu durumlara geçen satırın birimleri silinir (setStatus da bu değişmezi korur). */
	public const FREEING = array( 'cancelled', 'expired', 'superseded', 'conflict' );

	/** Tüm geçerli durumlar. */
	public const STATUSES = array( 'held', 'confirmed', 'completed', 'no_show', 'cancelled', 'expired', 'conflict', 'superseded' );

	/** `reclaim()` ile aynı saatte yeniden alınabilen durumlar. */
	public const RECLAIMABLE = array( 'expired', 'conflict' );

	/** Oturum/IP başına en çok etkin `held` sipariş (spec §15.8). */
	public const HOLD_QUOTA = 2;

	/** IP başına en çok havale bekleyen sipariş: tutma bir gün sürer, aynı ağdaki başka müşteriler kart sınırına takılmasın. */
	public const TRANSFER_HOLDS_PER_IP = 10;

	/** Anonimleştirme işaret olayının türü (`scrubPersonal` yazar, `isAnonymised` okur). */
	public const ANONYMISED = 'anonymised';

	/** `replaceForOrder` tarafından `superseded` yapılanlar (süresi dolmuş seçim sonradan yeniden alınmasın). */
	private const REPLACEABLE = array( 'held', 'confirmed', 'expired' );

	/** Oturumun DİĞER siparişlerinde supersede edilenler: ödenmemiş kart taslakları (ayrıca payment_state=pending). `confirmed` ve havale korunur. */
	private const SESSION_SUPERSEDABLE = array( 'held', 'expired' );

	/** Adlı kilit bekleme süresi (sn; `mhmtemzilo_lock_timeout` süzgeciyle 0–60). */
	private const LOCK_TIMEOUT = 10;

	/** MySQL ER_DUP_ENTRY. */
	private const ER_DUP = 1062;

	/** MySQL ER_LOCK_DEADLOCK. */
	private const ER_DEADLOCK = 1213;

	/** MySQL ER_LOCK_WAIT_TIMEOUT (kilitlenme gibi ele alınır: bir yeniden deneme, sonra çakışma). */
	private const ER_LOCK_WAIT = 1205;

	private const FMT = 'Y-m-d H:i:s';

	/**
	 * Açık işlemde biriken, COMMIT sonrası tetiklenecek olaylar: [kanca adı, bağımsız değişkenler].
	 *
	 * @var list<array{0:string,1:list<mixed>}>
	 */
	private static array $pending = array();

	/**
	 * Deponun işlemi açık mı (iç içe BEGIN engeli).
	 *
	 * @var bool
	 */
	private static bool $in_tx = false;

	/**
	 * Açık işlemin kilidini tuttuğu takvimler (`assertLocked`).
	 *
	 * @var array<int,true>
	 */
	private static array $locked = array();

	/**
	 * Dilimleri tek işlemde, hepsi ya da hiçbiri olarak alır. `session_hash` verilmişse AYNI işlemde oturumun diğer
	 * siparişlerinin ödenmemiş satırları `superseded` olur; `held` alımda oturum ve IP kotası denetlenir. Dilimlerin hepsi
	 * tek takvime gider: `calendars` sırasıyla, hepsini kabul eden ilk takvime.
	 *
	 * @param array<string,mixed> $req calendars (list<int>, zorunlu: aday takvimler, tercih sırasıyla),
	 *                                 product_id, product_name, variation_id, order_id, order_item_id,
	 *                                 slots (list<\DateTimeImmutable>), duration, buffer, status (held|confirmed),
	 *                                 payment_state, hold_expires_at, customer {name,email,phone}, location, notify (vars. true),
	 *                                 session_hash, ip_hash (32 hex ya da null), answers (cevap kopyası ya da null;
	 *                                 yalnız `Schema::columnsReady()` iken yazılır), purpose (customer|admin, vars. customer:
	 *                                 meşgul saat süzgecine söylenir), import (içe aktarma kimliği, 32 hex: yazma olayına
	 *                                 girer ve aynı müşterinin aynı randevusu ikinci kez yazılmaz), line (dosyadaki satır),
	 *                                 quiet (onay e-postası işareti aynı işlemde yazılır: ne müşteriye ne mağazaya onay gider).
	 * @return list<int> Yeni rezervasyon kimlikleri, dilim başlangıcına göre artan.
	 * @throws DuplicateException Yalnız `import` ile: müşteri o hizmette, o saatte zaten kayıtlı; hiçbir satır yazılmadı.
	 * @throws SlotTakenException Bir birim dolu; hiçbir satır yazılmadı.
	 * @throws NotTogetherException Her dilim bir takvimde boş, hepsi birden hiçbirinde değil; hiçbir satır yazılmadı.
	 * @throws LockBusyException Oturum/IP/sipariş/takvim kilidi alınamadı (→ 409 mhmtemzilo_busy).
	 * @throws HoldQuotaException Kota aşıldı (→ 429 mhmtemzilo_hold_quota).
	 */
	public static function claim( array $req ): array {
		$req     = self::normalize( $req );
		$except  = (int) ( $req['order_id'] ?? 0 );
		$exclude = self::sessionRowIds( $req, $except );
		$offers  = self::offeredByAll( $req );
		$placed  = null;
		return self::transact(
			static function () use ( $req, $except, $exclude, $offers, &$placed ): array {
				self::sessionPhase( $req, $except );
				self::assertNotRepeated( $req );
				$placed = self::planClaim( $req, self::uniform( $req, $offers ), $offers, null, null, array(), $exclude );
				return self::insertClaim( $req, $placed );
			},
			static function ( string $unit, int $calendar ) use ( $req, $exclude, &$placed ): array {
				return self::takenSlots( $req, $placed, $unit, $calendar, $exclude );
			},
			self::claimLocks( $req ),
			$req['calendars']
		);
	}

	/**
	 * İşlem içinde, takvim kilitleri altında, koltuk seçilmeden önce: içe aktarılan satır zaten kayıtlı mı? Benzersiz anahtar
	 * müşteriyi tanımaz; grup hizmetinde yinelenen istek ikinci koltuğu alırdı.
	 *
	 * @param array<string,mixed> $req Normalleştirilmiş istek.
	 * @throws DuplicateException Kayıtlı.
	 */
	private static function assertNotRepeated( array $req ): void {
		if ( '' === $req['import'] ) {
			return;
		}
		foreach ( $req['slots'] as $slot ) {
			$known = self::sameBooking( $req['product_id'], $req['variation_id'], $slot, $req['customer'] );
			if ( null !== $known ) {
				throw new DuplicateException( (int) $known );
			}
		}
	}

	/**
	 * Müşterinin o hizmette, o saatteki kaydı. İki tarafta da e-posta varsa e-posta karşılaştırılır; yoksa ikisinde de olan
	 * telefon (yalnız rakamlar); o da yoksa ad. Saatini bırakmış satırlar (iptal, süresi dolmuş …) sayılmaz.
	 *
	 * @param int                  $productId   Ebeveyn ürün.
	 * @param int                  $variationId Varyasyon.
	 * @param \DateTimeImmutable   $start       Başlangıç.
	 * @param array<string,string> $customer    name, phone, email.
	 * @return int|null Rezervasyon.
	 * @throws \RuntimeException Veritabanı hatası (kayıt yok sayılmaz).
	 */
	public static function sameBooking( int $productId, int $variationId, \DateTimeImmutable $start, array $customer ): ?int {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, customer_name, customer_phone, customer_email FROM %i WHERE starts_at = %s AND product_id = %d AND variation_id = %d AND NOT FIND_IN_SET(status, %s) ORDER BY id ASC', Schema::table( 'reservations' ), $start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::FMT ), $productId, $variationId, implode( ',', self::FREEING ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'mhmtemzilo_db_error: ' . esc_html( $wpdb->last_error ) );
		}
		$keys = static fn( array $who ): array => array(
			mb_strtolower( trim( (string) ( $who['email'] ?? '' ) ) ),
			(string) preg_replace( '/\D+/', '', (string) ( $who['phone'] ?? '' ) ),
			// "ELİF" ile "Elif", "AYDIN" ile "Aydın" aynı addır: küçültmenin bıraktığı üst nokta atılır, ı ile i bir tutulur.
			strtr(
				mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $who['name'] ?? '' ) ) ) ),
				array(
					"\u{0307}" => '',
					'ı'        => 'i',
				)
			),
		);
		$mine = $keys( $customer );
		foreach ( $rows as $row ) {
			$theirs = $keys(
				array(
					'email' => $row['customer_email'],
					'phone' => $row['customer_phone'],
					'name'  => $row['customer_name'],
				)
			);
			foreach ( $mine as $i => $value ) {
				if ( '' === $value || '' === $theirs[ $i ] ) {
					continue; // Bu bilgi ikisinde birden yok: sıradakine bakılır.
				}
				if ( $value === $theirs[ $i ] ) {
					return (int) $row['id'];
				}
				break;
			}
		}
		return null;
	}

	/**
	 * İçe aktarılan ve o günden beri kimsenin dokunmadığı randevuyu siler (doluluk, olaylar, satır; tek işlem, takvim ve satır
	 * kilidi altında). Dokunulmamış = `confirmed`, `sequence` 0, başlamamış, siparişsiz, geçmişinde yalnız bu içe aktarmanın
	 * yazma olayı ile onay/hatırlatma işaretleri. Eksik ya da okunamayan geçmiş de satırı korur. Olay TETİKLENMEZ (iptal
	 * e-postası gitmesin); hatırlatmayı ve müsaitlik önbelleğini çağıran temizler.
	 *
	 * @param int    $id     Rezervasyon.
	 * @param string $import İçe aktarma.
	 * @return bool Silindi mi (false = kaldı ya da zaten yok).
	 * @throws LockBusyException Takvim kilidi alınamadı.
	 * @throws \RuntimeException Veritabanı hatası: karar verilemedi, satır "kaldı" sayılmaz.
	 */
	public static function removeImported( int $id, string $import ): bool {
		$place = '' === $import ? null : self::placeOf( $id );
		if ( null === $place ) {
			return false;
		}
		return self::transact(
			static function () use ( $id, $import ): bool {
				global $wpdb;
				$r = self::lockById( $id );
				if ( null === $r || null !== $r->orderId || 'confirmed' !== $r->status || 0 !== $r->sequence || $r->startsAt <= Clock::now() ) {
					return false;
				}
				self::assertLocked( $r->resourceId );
				$made = 0;
				foreach ( EventLog::strict( $id ) as $e ) {
					if ( 'status' === $e['type'] && '' === ( $e['data']['from'] ?? null ) && ( $e['data']['import'] ?? null ) === $import ) {
						++$made;
					} elseif ( ! in_array( $e['type'], array( 'mailed_confirmed', 'reminder_sent' ), true ) || array() === $e['data'] ) {
						return false;
					}
				}
				if ( 1 !== $made ) {
					return false;
				}
				// Tek ifade, koşulu içinde: wpdb kopan bağlantıda ifadeyi işlemin ve kilidin dışında yineler; o zaman da üç tablo
				// birlikte gider ve araya giren değişiklik satırı korur.
				$ok = $wpdb->query( $wpdb->prepare( "DELETE r, o, e FROM %i r LEFT JOIN %i o ON o.reservation_id = r.id LEFT JOIN %i e ON e.reservation_id = r.id WHERE r.id = %d AND r.status = 'confirmed' AND r.sequence = 0 AND r.order_id IS NULL AND r.starts_at > %s", Schema::table( 'reservations' ), Schema::table( 'occupancy' ), Schema::table( 'events' ), $id, Clock::now()->format( self::FMT ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi tablolarımıza yazma; WordPress API'si yok.
				self::guard( $ok );
				return 0 < (int) $ok;
			},
			static fn(): array => array(),
			array(),
			array( $place['calendar'] )
		);
	}

	/**
	 * Tek içe aktarma kilidi altında çalıştırır: başlatma, satır yazma ve geri alma birbirini bekler. Kilit sırası: içe aktarma →
	 * takvimler → işlem → satır; depo yazmaları bu kilidi hiç istemez.
	 *
	 * @template T
	 * @param callable():T $work İş.
	 * @return T
	 * @throws LockBusyException Alınamadı.
	 * @throws \Throwable İşten gelen hata (kilit bırakıldıktan sonra).
	 */
	public static function underImportLock( callable $work ) {
		global $wpdb;
		$name = self::lockName( 'mhmtemzilo_import' );
		self::acquire( $name, self::lockTimeout() );
		try {
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- adlandırılmış kilit; WordPress API'si yok.
		}
	}

	/** İçe aktarma kilidi hâlâ bu bağlantıda mı? wpdb kopan bağlantıyı sessizce yeniler; kilit o an kaybolur. */
	public static function holdsImportLock(): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::lockName( 'mhmtemzilo_import' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- adlandırılmış kilit; WordPress API'si yok.
	}

	/**
	 * Siparişin açık (etkin ya da çakışmalı) satırlarını bırakır: birimler silinir, durum yazılır. Sipariş kilidi altında.
	 *
	 * @param int    $orderId Sipariş.
	 * @param string $status  Yeni durum.
	 * @return int Değişen satır sayısı.
	 * @throws LockBusyException Sipariş kilidi alınamadı.
	 */
	public static function releaseForOrder( int $orderId, string $status ): int {
		self::assertReleaseStatus( $status );
		return self::transact(
			static function () use ( $orderId, $status ): int {
				$rows = self::lockOrder( $orderId, self::OPEN, true );
				foreach ( $rows as $r ) {
					self::deleteUnits( $r->id );
					self::writeStatus( $r, $status, null, self::ctx( array( 'reason' => 'order' ), $r->orderId ) );
				}
				return count( $rows );
			},
			static fn(): array => array(),
			array( self::orderLock( $orderId ) ),
			array()
		);
	}

	/**
	 * Sipariş geneli iptal, TEK işlemde ve sipariş kilidi altında: `$from` durumlarındaki satırlar `cancelled` olur
	 * (birimleri silinir; iptal `sequence`'i artırır, §15.11). Olaylar hepsi yazıldıktan sonra (COMMIT sonrası) gelir, bu
	 * yüzden müşteri iptal e-postası sipariş başına bir kez toplanır (final review F6). Yineleme zararsız (0).
	 *
	 * @param int          $orderId      Sipariş.
	 * @param string       $reason       Olay nedeni (ör. `refunded`, `order_deleted`).
	 * @param list<string> $from         İptal edilecek durumlar (varsayılan: etkin olanlar).
	 * @param string|null  $paymentState Yeni ödeme durumu (null = değişmez).
	 * @param bool         $notify       Müşteriye bildirilsin mi (olaya geçer).
	 * @return int İptal edilen satır sayısı.
	 * @throws LockBusyException Sipariş kilidi alınamadı.
	 */
	public static function cancelForOrder( int $orderId, string $reason, array $from = self::ACTIVE, ?string $paymentState = null, bool $notify = true ): int { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		return self::transact(
			static function () use ( $orderId, $reason, $from, $paymentState, $notify ): int {
				$rows = self::lockOrder( $orderId, $from, true );
				foreach ( $rows as $r ) {
					self::deleteUnits( $r->id );
					self::writeStatus(
						$r,
						'cancelled',
						$paymentState,
						self::ctx(
							array(
								'notify' => $notify,
								'reason' => $reason,
							),
							$r->orderId
						)
					);
				}
				return count( $rows );
			},
			static fn(): array => array(),
			array( self::orderLock( $orderId ) ),
			array()
		);
	}

	/**
	 * Kişisel sütunları boşaltır (KVKK/GDPR; `Privacy\Anonymiser` tek çağıranı): ad/e-posta/telefon, oturum ve IP özeti.
	 * Satırlar birincil anahtarla kilitlenir, tek işlemde yazılır; randevu kaydı (tarih, ürün, durum) kalır. Aynı işlemde
	 * (yoksa) `anonymised` işaret olayı yazılır (pre-ZIP gate G5): işaret yalnız boşaltmayla birlikte kalıcılaşır, işaretli
	 * satır kişisel veri taşıyamaz; işaret müşteri e-postalarını keser (`isAnonymised`).
	 *
	 * @param list<int> $ids Rezervasyonlar.
	 * @return int Boşaltılan (var olan) satır sayısı.
	 * @throws \RuntimeException Veritabanı hatası (çağıran satırı "tutuldu" sayar).
	 */
	public static function scrubPersonal( array $ids ): int { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $i ): bool => $i > 0 ) ) );
		if ( ! $ids ) {
			return 0;
		}
		return self::transact(
			static function () use ( $ids ): int {
				global $wpdb;
				$locked = self::lockIds( $ids, static fn(): bool => true );
				if ( ! $locked ) {
					return 0;
				}
				$res  = Schema::table( 'reservations' );
				$keep = array_map( static fn( Reservation $r ): int => $r->id, $locked );
				// `updated_at` bilerek değişmez (süpürücünün havale geriye bakışı ona dayanır).
				// Şema v5 sütunu yalnız göç bittiyse silinir; aksi hâlde 1.2.1 ifadesi aynen (spec §3.0.1).
				if ( Schema::columnsReady() ) {
					self::guard( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET customer_name = \'\', customer_email = \'\', customer_phone = \'\', session_hash = NULL, ip_hash = NULL, answers = NULL WHERE id IN (' . implode( ',', array_fill( 0, count( $keep ), '%d' ) ) . ')', array_merge( array( $res ), $keep ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
				} else {
					self::guard( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET customer_name = \'\', customer_email = \'\', customer_phone = \'\', session_hash = NULL, ip_hash = NULL WHERE id IN (' . implode( ',', array_fill( 0, count( $keep ), '%d' ) ) . ')', array_merge( array( $res ), $keep ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
				}
				$evt = Schema::table( 'events' );
				self::guard( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (reservation_id, type, actor, data, created_at) SELECT r.id, %s, \'system\', \'{}\', %s FROM %i r WHERE r.id IN (' . implode( ',', array_fill( 0, count( $keep ), '%d' ) ) . ') AND NOT EXISTS (SELECT 1 FROM %i x WHERE x.reservation_id = r.id AND x.type = %s)', array_merge( array( $evt, self::ANONYMISED, Clock::now()->format( 'Y-m-d H:i:s' ), $res ), $keep, array( $evt, self::ANONYMISED ) ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
				return count( $locked );
			},
			static fn(): array => array(),
			array(),
			array()
		);
	}

	/**
	 * Satırdaki müşteri kopyasını siparişin güncel bilgisiyle yazar: düzeltilmiş eski adres tablodan çıkar. Boşaltılmış alan
	 * boş kalır (`Contact::of`); `updated_at` bilerek değişmez.
	 *
	 * @param int $id Rezervasyon.
	 * @return bool Yazıldı mı (false = satır yok ya da zaten güncel).
	 * @throws \RuntimeException Veritabanı hatası.
	 */
	public static function refreshContact( int $id ): bool {
		return self::transact(
			static function () use ( $id ): bool {
				global $wpdb;
				$r = self::lockById( $id );
				if ( null === $r ) {
					return false;
				}
				$now = Contact::of( $r );
				if ( array( $r->customerName, $r->customerEmail, $r->customerPhone ) === array_values( $now ) ) {
					return false;
				}
				self::guard( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET customer_name = %s, customer_email = %s, customer_phone = %s WHERE id = %d', Schema::table( 'reservations' ), $now['name'], $now['email'], $now['phone'], $id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuza yazma; WordPress API'si yok.
				return true;
			},
			static fn(): array => array(),
			array(),
			array()
		);
	}

	/**
	 * Tek işlemde: (oturum supersede + kota) → siparişin held|confirmed|expired satırları `superseded` (birimleri
	 * silinir) → yeni dilimler alınır. Çakışmada tamamı geri alınır; eski satırlar olduğu gibi kalır.
	 *
	 * @param int                 $orderId Sipariş.
	 * @param array<string,mixed> $req     `claim()` isteği (order_id bu siparişe zorlanır).
	 * @return list<int> Yeni kimlikler.
	 * @throws SlotTakenException Yeni dilimlerden biri dolu.
	 * @throws NotTogetherException Dilimler birlikte tek takvime sığmıyor.
	 * @throws LockBusyException Kilit alınamadı.
	 * @throws HoldQuotaException Kota aşıldı.
	 */
	public static function replaceForOrder( int $orderId, array $req ): array {
		$req     = self::normalize( array_merge( $req, array( 'order_id' => $orderId ) ) );
		$known   = self::forOrder( $orderId );
		$exclude = array_merge(
			array_map( static fn( Reservation $r ): int => $r->id, $known ),
			self::sessionRowIds( $req, $orderId )
		);
		$offers  = self::offeredByAll( $req );
		$placed  = null;
		return self::transact(
			static function () use ( $orderId, $req, $exclude, $offers, &$placed ): array {
				self::sessionPhase( $req, $orderId );
				$rows = self::lockOrder( $orderId, self::REPLACEABLE, true );
				// Kabul, siparişin satırları silinmeden ÖNCE: aynı başlangıcın yeniden alımı kendi koltuğunu tanır (K5).
				$placed = self::planClaim( $req, self::uniform( $req, $offers ), $offers, $orderId, self::carried( $rows ), $rows, $exclude );
				foreach ( $rows as $r ) {
					self::deleteUnits( $r->id );
					self::writeStatus(
						$r,
						'superseded',
						null,
						self::ctx(
							array(
								'notify' => false,
								'reason' => 'replaced',
							),
							$orderId
						),
						'replace'
					);
				}
				return self::insertClaim( $req, $placed );
			},
			static function ( string $unit, int $calendar ) use ( $req, $exclude, &$placed ): array {
				return self::takenSlots( $req, $placed, $unit, $calendar, $exclude );
			},
			self::claimLocks( $req ),
			array_merge( $req['calendars'], self::calendarsOf( $known ) )
		);
	}

	/**
	 * Order-pay alması (Store API `/checkout/{id}`, klasik form ve varsayılan olarak her diğer çağıran): supersede edilmiş
	 * sipariş REDDEDİLİR (§15.3). Ayrıntı: claimOrder().
	 *
	 * @param int                                                                                                                 $orderId  Sipariş.
	 * @param array<string,mixed>                                                                                                 $req      `claim()` isteği; `slots` = siparişin kayıtlı talebi.
	 * @param callable(list<\DateTimeImmutable>,list<int>|null):array{slots:list<\DateTimeImmutable>,offers:array<int,list<int>>} $validate Yeni alma öncesi doğrulama (bkz. claimOrder()).
	 * @return array{ids:list<int>,reused:bool}
	 * @throws SlotTakenException Yeni dilimlerden biri dolu.
	 * @throws LockBusyException Kilit alınamadı ya da işlem sonucu belirlenemedi.
	 * @throws HoldQuotaException Kota aşıldı.
	 * @throws OrderSupersededException Siparişin son kuşağı supersede edilmiş.
	 * @throws OrderCancelledException Siparişin son kuşağında iptal edilmiş satır var.
	 */
	public static function claimForOrderPay( int $orderId, array $req, callable $validate ): array {
		return self::claimOrder( $orderId, $req, $validate, true );
	}

	/**
	 * Ana ödeme yolunda oturumun GÜNCEL taslağının yerleştirilmesi: supersede edilmiş satırlar geçmiş olarak kalır, dilimler
	 * yeniden alınır (adet değişimi taslağın kendi satırlarını supersede etmiş olabilir). Yalnız CheckoutFlow, siparişi bu
	 * istekte ana ödeme yolundan yakaladıysa çağırır. Ayrıntı: claimOrder().
	 *
	 * @param int                                                                                                                 $orderId  Sipariş.
	 * @param array<string,mixed>                                                                                                 $req      `claim()` isteği; `slots` = siparişin kayıtlı talebi.
	 * @param callable(list<\DateTimeImmutable>,list<int>|null):array{slots:list<\DateTimeImmutable>,offers:array<int,list<int>>} $validate Yeni alma öncesi doğrulama (bkz. claimOrder()).
	 * @return array{ids:list<int>,reused:bool}
	 * @throws SlotTakenException Yeni dilimlerden biri dolu.
	 * @throws LockBusyException Kilit alınamadı ya da işlem sonucu belirlenemedi.
	 * @throws HoldQuotaException Kota aşıldı.
	 */
	public static function claimForCheckoutDraft( int $orderId, array $req, callable $validate ): array {
		return self::claimOrder( $orderId, $req, $validate, false );
	}

	/**
	 * Ödeme yolunun idempotent alması (Store API ödeme + order-pay, klasik order-pay): KARAR ve YAZMA tek işlemde, oturum →
	 * IP → sipariş kilitleri altında; 1213/1205'te karar dahil tamamı baştan (spec §15.1, §15.3, §15.5).
	 *
	 * 1. Siparişin tüm satırları birincil anahtarla kilitlenir ve yeniden okunur.
	 * 2. YALNIZ order-pay yollarında (`$rejectSuperseded`): etkin satır yoksa ve son kuşak (en büyük kimlik) `superseded`
	 *    ise yeniden alma reddedilir (OrderSupersededException; sonradan gelen ödeme PaymentListener'da `conflict` olur,
	 *    §15.3). Ana ödeme yolunda sipariş oturumun GÜNCEL taslağıdır (adet değişimi `supersedeForSession(…, 0)` ile kendi
	 *    satırlarını da supersede etmiş olabilir; sepet özeti geri eşleşince WC aynı taslağı kullanır): bu yeni bir
	 *    yerleştirmedir, supersede satırlar yerinde kalır ve dilimler yeniden alınır.
	 *    Yine yalnız order-pay'de: son kuşakta (en son oluşturma anındaki satırlar) `cancelled` satır varsa reddedilir
	 *    (OrderCancelledException; yöneticinin iptal ettiği saat geri gelmez, final review F2). Etkin satır sayısı talebe
	 *    eşitse dilimler canlı satırlardan alınır (yönetici saat değişimi bayat talebi ezmez, F1).
	 *    Bu durumda takvim de canlı satırlarındır: her dilim kendi satırının takviminde kalır, `calendars` söz sahibi değildir.
	 *    Her iki yolda: kilitli satırlardan biri `confirmed/paid` ise hiçbir şey yazılmaz, etkin satırlar döner (F13).
	 * 3. Etkin satırlar istekle birebir aynıysa (ürün/varyasyon, dilimler, durum, ödeme durumu; `held` ise hepsinin süresi
	 *    geçmemiş; ana ödeme yolunda takvimleri de adaylarda) yeniden kullanılır: `held` ise bitiş yenilenir ve
	 *    `mhmtemzilo_hold_refreshed` COMMIT'ten sonra tetiklenir.
	 * 4. Aksi hâlde `$validate( dilimler, takvimleri )` (çalışma saatleri yeniden doğrulanır; istisnası işlemi geri alır) →
	 *    oturum supersede + kota → siparişin held|confirmed|expired satırları `superseded` → yeni dilimler alınır: dilimler
	 *    satırlarının takviminde kalmıyorsa hepsi, hepsini kabul eden ilk adaya.
	 *
	 * @param int                                                                                                                 $orderId          Sipariş.
	 * @param array<string,mixed>                                                                                                 $req              `claim()` isteği; `slots` = siparişin kayıtlı talebi.
	 * @param callable(list<\DateTimeImmutable>,list<int>|null):array{slots:list<\DateTimeImmutable>,offers:array<int,list<int>>} $validate         Yeni alma öncesi doğrulama: dilimler ve (sipariş satırları yerinde kalıyorsa) dilim başına takvim → artan dilimler ve takvim başına sunulan sıra numaraları (yeniden kullanımda çağrılmaz).
	 * @param bool                                                                                                                $rejectSuperseded Order-pay yolu: supersede edilmiş siparişi reddet.
	 * @return array{ids:list<int>,reused:bool} Etkin kimlikler; reused = mevcut tutma kullanıldı.
	 * @throws SlotTakenException Yeni dilimlerden biri dolu; hiçbir şey değişmedi.
	 * @throws NotTogetherException Dilimler birlikte tek takvime sığmıyor; hiçbir şey değişmedi.
	 * @throws LockBusyException Kilit alınamadı ya da işlem sonucu belirlenemedi.
	 * @throws HoldQuotaException Kota aşıldı.
	 * @throws OrderSupersededException Order-pay yolunda siparişin son kuşağı supersede edilmiş.
	 * @throws OrderCancelledException Order-pay yolunda siparişin son kuşağında iptal edilmiş satır var.
	 */
	private static function claimOrder( int $orderId, array $req, callable $validate, bool $rejectSuperseded ): array {
		$req     = self::normalize( array_merge( $req, array( 'order_id' => $orderId ) ) );
		$known   = self::forOrder( $orderId );
		$exclude = array_merge(
			array_map( static fn( Reservation $r ): int => $r->id, $known ),
			self::sessionRowIds( $req, $orderId )
		);
		$placed  = null;
		$tried   = $req; // Çakışma iletisi, gerçekten denenen dilimleri anlatır.
		return self::transact(
			static function () use ( $orderId, $req, $exclude, $validate, $rejectSuperseded, &$placed, &$tried ): array {
				$rows   = self::lockOrder( $orderId, self::STATUSES, true );
				$active = array_values( array_filter( $rows, static fn( Reservation $r ): bool => in_array( $r->status, self::ACTIVE, true ) ) );
				// Ödenmiş satır asla supersede edilmez (final review F13): bellekteki sipariş ağ geçidi geri çağrısından önce
				// okunmuş olabilir; kilit altında görülen confirmed+paid satır aynen kullanılır.
				foreach ( $active as $r ) {
					if ( 'confirmed' === $r->status && in_array( $r->paymentState, array( 'paid', 'free' ), true ) ) {
						return array(
							'ids'    => array_map( static fn( Reservation $a ): int => $a->id, $active ),
							'reused' => true,
						);
					}
				}
				if ( $rejectSuperseded && ! $active && $rows ) {
					$latest = $rows[0];
					foreach ( $rows as $r ) {
						$latest = $r->id > $latest->id ? $r : $latest;
					}
					if ( 'superseded' === $latest->status ) {
						throw new OrderSupersededException( (int) $orderId );
					}
				}
				if ( $rejectSuperseded && self::latestGenerationCancelled( $rows ) ) {
					throw new OrderCancelledException( (int) $orderId );
				}
				$assigned = null;
				if ( $rejectSuperseded && $active && count( $active ) === count( $req['slots'] ) ) {
					// Order-pay'de müşteri saat seçemez: canlı satırlar (yönetici saati değiştirmiş olabilir) bayat kayıtlı
					// talepten önce gelir (final review F1). Karar kilit altında; eşzamanlı saat değişimi de görülür.
					$req['slots'] = array_map( static fn( Reservation $r ): \DateTimeImmutable => $r->startsAt, $active );
					$assigned     = array_map( static fn( Reservation $r ): int => $r->resourceId, $active );
				}
				if ( self::reusable( $active, $req, $rejectSuperseded ? null : $req['calendars'] ) ) {
					self::refreshLocked( $orderId, $active, $req['status'], $req['hold_expires_at'] );
					self::writeAnswers( $active, $req['answers'] );
					return array(
						'ids'    => array_map( static fn( Reservation $r ): int => $r->id, $active ),
						'reused' => true,
					);
				}
				$valid = $validate( $req['slots'], $assigned );
				$req   = self::normalize( array_merge( $req, array( 'slots' => $valid['slots'] ) ) );
				$tried = $req;
				self::sessionPhase( $req, $orderId );
				// Kabul, siparişin satırları silinmeden ÖNCE (K5); yeniden ekleme mevcut kapasiteyi taşır (K4).
				$placed = self::planClaim( $req, null === $assigned ? self::uniform( $req, $valid['offers'] ) : array( $assigned ), $valid['offers'], $orderId, self::carried( array_values( array_filter( $rows, static fn( Reservation $r ): bool => in_array( $r->status, self::REPLACEABLE, true ) ) ) ), $rows, $exclude );
				foreach ( $rows as $r ) {
					if ( ! in_array( $r->status, self::REPLACEABLE, true ) ) {
						continue;
					}
					self::deleteUnits( $r->id );
					self::writeStatus(
						$r,
						'superseded',
						null,
						self::ctx(
							array(
								'notify' => false,
								'reason' => 'replaced',
							),
							$orderId
						),
						'replace'
					);
				}
				return array(
					'ids'    => self::insertClaim( $req, $placed ),
					'reused' => false,
				);
			},
			static function ( string $unit, int $calendar ) use ( $exclude, &$placed, &$tried ): array {
				return self::takenSlots( $tried, $placed, $unit, $calendar, $exclude );
			},
			self::claimLocks( $req ),
			array_merge( $req['calendars'], self::calendarsOf( $known ) )
		);
	}

	/**
	 * Oturumun `$exceptOrderId` dışındaki siparişlerinin kart taslağı satırlarını (held|expired + payment_state=pending) `superseded`
	 * yapar (birimleri silinir; olay notify=false, reason=session). Oturum kilidi altında, tek işlemde. `confirmed`, havale
	 * (`awaiting_transfer`) ve diğer ödeme durumlarındaki satırlara dokunmaz: onlar verilmiş siparişlerdir.
	 *
	 * @param string $sessionHash   Oturum özeti (32 hex).
	 * @param int    $exceptOrderId Korunacak sipariş (0 = yok).
	 * @return int Supersede edilen satır sayısı.
	 * @throws LockBusyException Oturum kilidi alınamadı.
	 * @throws \InvalidArgumentException Geçersiz özet.
	 */
	public static function supersedeForSession( string $sessionHash, int $exceptOrderId ): int {
		$hash = self::hashOrNull( $sessionHash );
		if ( null === $hash ) {
			throw new \InvalidArgumentException( 'mhmtemzilo_invalid_hash' );
		}
		return self::transact(
			static fn(): int => self::supersedeSessionRows( $hash, $exceptOrderId ),
			static fn(): array => array(),
			array( self::lockName( 'mhmtemzilo_sess_' . $hash ) ),
			array()
		);
	}

	/**
	 * Saati değiştirir: tek işlemde ÖNCE kendi birimleri silinir, SONRA yenileri eklenir (InnoDB silinen anahtarları
	 * işlem bitene dek kilitli tutar). Çakışmada eski durum korunur. `sequence++`; `reschedule_count++` yalnız $countChange.
	 *
	 * `conflict` satır (ödendi ama saati alınamadı; birimi yok) da yeni saate taşınabilir (final review F3, spec §6.4
	 * "yeni saat elle"): yeni saatin birimleri (süre + GÜNCEL ara) alınır ve satır `confirmed` olur (ödeme durumu korunur;
	 * yalnız `refunded` ise `$repaid` yazılır; olay reason=admin_reschedule). Başka randevunun üstüne yazılmaz (1062 → SlotTakenException).
	 *
	 * Randevu takviminde kalır. Siparişin etkin satırlarının takvimleri de kilitlenir: kardeşlerin başlangıçları o kilitlerin
	 * altında karşılaştırılır (`siblingStartsAt`).
	 *
	 * @param int                $id             Rezervasyon.
	 * @param \DateTimeImmutable $newStartUtc    Yeni başlangıç.
	 * @param bool               $countChange    Değişiklik sayılsın mı.
	 * @param bool               $notify         Müşteriye bildirilsin mi (olaya geçer).
	 * @param int|null           $expectSequence Beklenen `sequence` (null = denetleme); tutmazsa no-op.
	 * @param string             $by             Kim taşıdı: admin|customer (olaya `by` olarak yazılır). `customer` iken kilit altında:
	 *                                           durum `confirmed` değilse false; aynı siparişin başka etkin satırı yeni başlangıçtaysa
	 *                                           SameOrderStartException. `admin` yolu denetimsiz (1.2.1 davranışı).
	 * @param int|null           $maxChanges     Müşterinin toplam değişiklik hakkı (null = denetleme); yalnız `customer`.
	 * @param string|null        $repaid         Parası dönmüş çakışmanın yeni ödeme durumu: saat vermek "müşteri yeniden ödedi"
	 *                                           demektir (null = değişmez).
	 * @return bool Uygulandı mı (false = bayat karar, hiçbir şey yazılmadı).
	 * @throws SameOrderStartException Müşteri taşıması: kardeş randevu aynı başlangıçta.
	 * @throws ChangesUsedException Müşteri taşıması: değişiklik hakkı bitti.
	 * @throws SlotTakenException Yeni saat dolu ya da takvim o saatte başka yerde meşgul.
	 * @throws LockBusyException Takvim kilidi alınamadı ya da siparişe bu arada başka takvimde satır eklendi.
	 * @throws StaleReservationException Rezervasyon yok ya da etkin değil.
	 */
	public static function reschedule( int $id, \DateTimeImmutable $newStartUtc, bool $countChange, bool $notify, ?int $expectSequence = null, string $by = 'admin', ?int $maxChanges = null, ?string $repaid = null ): bool {
		$new_start = $newStartUtc->setTimezone( new \DateTimeZone( 'UTC' ) );
		$buffer    = Rules::load()->bufferMin;
		$row       = self::placeOf( $id );
		if ( null === $row ) {
			throw new StaleReservationException( false );
		}
		return self::transact(
			static function () use ( $id, $new_start, $countChange, $notify, $expectSequence, $buffer, $by, $maxChanges, $repaid ): bool {
				global $wpdb;
				$r = self::lockById( $id );
				// Müşteri yalnız onaylı randevuyu taşır; başka durum bayat karardır (yönetici yolu değişmez).
				if ( 'customer' === $by && null !== $r && 'confirmed' !== $r->status ) {
					return false;
				}
				if ( null === $r || ( ! $r->isActive() && 'conflict' !== $r->status ) ) {
					throw new StaleReservationException( false );
				}
				if ( null !== $expectSequence && $expectSequence !== $r->sequence ) {
					return false;
				}
				// Hak kilit altında yeniden sayılır: izin denetimini aynı anda geçen iki istek sınırı aşamaz.
				if ( 'customer' === $by && null !== $maxChanges && EventLog::customerChanges( $id ) >= $maxChanges ) {
					throw new ChangesUsedException();
				}
				foreach ( self::activeCalendars( $r->orderId ) as $calendar ) {
					self::assertLocked( $calendar ); // İlk okumadan sonra eklenmiş satır: başlangıcı kilidimizin altında değil.
				}
				if ( 'customer' === $by && self::siblingStartsAt( $r, $new_start ) ) {
					throw new SameOrderStartException();
				}
				$conflict = 'conflict' === $r->status;
				$duration = (int) ( ( $r->endsAt->getTimestamp() - $r->startsAt->getTimestamp() ) / 60 );
				$occ      = Schema::table( 'occupancy' );
				$held     = (int) self::scalar( $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE reservation_id = %d', $occ, $id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
				if ( $held > 0 && $r->startsAt->getTimestamp() === $new_start->getTimestamp() ) {
					$minutes = $held * Rules::STEP; // Yerinde kalıyor: molası da olduğu gibi kalır.
				} else {
					$place   = Breaks::place( $r, null === $r->orderId ? array() : self::occupying( $r->orderId ), $new_start, $held, $buffer );
					$minutes = $place['minutes'];
					self::handOverBreak( $r ); // Kabulden ÖNCE: yeni saat, önceki saate kalan molaya da çarpmamalı.
					if ( null !== $place['before'] ) {
						self::dropBreak( $place['before'] ); // Ret olursa işlem geri alınır, mola yerinde kalır.
					}
				}
				$units = Units::span( $new_start, $minutes, 0 );
				// Taşımada kabul (K4): kendi satırları sayılmaz, satırın `capacity`'si sınıra girer ve yeniden damgalanmaz.
				$seat = SeatPolicy::admit( $r->resourceId, $r->productId, $new_start, $units, $r->capacity, $id );
				if ( self::isBusy( $r->productId, $r->resourceId, $new_start, $units, 'customer' === $by ? 'customer' : 'admin', array( $r ), array( $id ) ) ) {
					$taken = new SlotTakenException( array( $new_start ) );
					throw $taken;
				}

				self::deleteUnits( $id );
				self::insertUnits( $r->resourceId, $id, $units, $seat );
				self::sweepStale( $r->resourceId, $units, array( $id ) );

				$res = Schema::table( 'reservations' );
				self::guard(
					$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
						$wpdb->prepare(
							'UPDATE %i SET starts_at = %s, ends_at = %s, sequence = sequence + 1, reschedule_count = reschedule_count + %d, updated_at = %s WHERE id = %d',
							$res,
							$new_start->format( self::FMT ),
							$new_start->modify( '+' . $duration . ' minutes' )->format( self::FMT ),
							$countChange ? 1 : 0,
							Clock::now()->format( self::FMT ),
							$id
						)
					)
				);
				self::logEvent(
					$id,
					'rescheduled',
					array(
						'from'    => $r->startsAt->format( 'c' ),
						'to'      => $new_start->format( 'c' ),
						'counted' => $countChange,
						'by'      => $by,
					)
				);
				if ( $conflict ) {
					self::writeStatus(
						$r,
						'confirmed',
						'refunded' === $r->paymentState ? $repaid : null,
						self::ctx(
							array(
								'notify' => $notify,
								'reason' => 'admin_reschedule',
							),
							$r->orderId
						),
						null
					);
				}
				self::$pending[] = array( 'mhmtemzilo_reservation_rescheduled', array( $id, $r->startsAt, $notify ) );
				self::queueSaved( $id, 'reschedule' );
				return true;
			},
			static fn(): array => array( $new_start ),
			array(),
			array_merge( array( $row['calendar'] ), self::activeCalendars( $row['order_id'] ) )
		);
	}

	/**
	 * Satırın takvimi ve siparişi; kilitlerden ÖNCE okunur. İkisi de satır yazıldıktan sonra değişmez, bu yüzden bayatlamaz.
	 *
	 * @param int $id Rezervasyon.
	 * @return array{calendar:int,order_id:?int}|null Satır yoksa null.
	 * @throws \RuntimeException Veritabanı hatası.
	 */
	private static function placeOf( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT resource_id, order_id FROM %i WHERE id = %d', Schema::table( 'reservations' ), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; hangi kilidin alınacağı taze okumadan gelir.
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'mhmtemzilo_db_error: ' . esc_html( $wpdb->last_error ) );
		}
		return null === $row ? null : array(
			'calendar' => (int) $row['resource_id'],
			'order_id' => null === $row['order_id'] ? null : (int) $row['order_id'],
		);
	}

	/**
	 * Siparişin etkin satırlarının takvimleri (düz okuma): kilitlerden önce hangi kilitlerin alınacağı, kilitlerin altında
	 * hepsinin alınmış olduğu.
	 *
	 * @param int|null $orderId Sipariş (null = siparişsiz randevu, kardeşi yok).
	 * @return list<int>
	 * @throws \RuntimeException Veritabanı hatası.
	 */
	private static function activeCalendars( ?int $orderId ): array {
		global $wpdb;
		if ( null === $orderId ) {
			return array();
		}
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT resource_id FROM %i WHERE order_id = %d AND FIND_IN_SET(status, %s) ORDER BY resource_id', Schema::table( 'reservations' ), $orderId, implode( ',', self::ACTIVE ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; hangi kilidin alınacağı taze okumadan gelir.
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'mhmtemzilo_db_error: ' . esc_html( $wpdb->last_error ) );
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Satırların takvimleri.
	 *
	 * @param list<Reservation> $rows Satırlar.
	 * @return list<int>
	 */
	private static function calendarsOf( array $rows ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		return array_map( static fn( Reservation $r ): int => $r->resourceId, $rows );
	}

	/**
	 * Aynı siparişin DİĞER etkin satırlarından biri `$start`'ta başlıyor mu? Düz okuma (satır kilidi yok): başlangıç yazan her
	 * yol satırın takvim kilidini alır; çağıran siparişin etkin satırlarının takvim kilitlerini tutarken kardeşlerin
	 * başlangıçları değişemez. Kardeş hangi takvimde olursa olsun sayılır: müşteri aynı anda iki yerde olamaz.
	 *
	 * @param Reservation        $r     Taşınan rezervasyon.
	 * @param \DateTimeImmutable $start Yeni başlangıç (UTC).
	 */
	private static function siblingStartsAt( Reservation $r, \DateTimeImmutable $start ): bool {
		global $wpdb;
		if ( null === $r->orderId ) {
			return false;
		}
		$n = (int) self::scalar( $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE order_id = %d AND id <> %d AND FIND_IN_SET(status, %s) AND starts_at = %s', Schema::table( 'reservations' ), $r->orderId, $r->id, implode( ',', self::ACTIVE ), $start->format( self::FMT ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; taze okuma gerekir (önbellek kardeş başlangıcını bozar).
		return $n > 0;
	}

	/**
	 * Tek satır bırakan yolların kilitleyeceği takvim. Mola devri birimin sahibini değiştirir: aynı saate o anda katılan başka
	 * müşteri (birden çok koltuk) eski sahibe göre kabul edilmesin diye satırın takvim kilidi istenir. Mola yoksa devir de
	 * yoktur, takvim okunmaz.
	 *
	 * @param int $id Bırakılacak rezervasyon.
	 * @return list<int>
	 * @throws StaleReservationException Rezervasyon yok.
	 */
	private static function handOverCalendars( int $id ): array {
		if ( Rules::load()->bufferMin <= 0 ) {
			return array();
		}
		$row = self::placeOf( $id );
		if ( null === $row ) {
			throw new StaleReservationException( true );
		}
		return array( $row['calendar'] );
	}

	/**
	 * İşlem içinde, satır kilitliyken ve birimleri silinmeden ÖNCE: arka arkaya saatlerin sonrakisi boşalıyorsa molası
	 * öncekine geçer (`Breaks::handover`). Birimler silinip yeniden eklenmez, sahibi değişir; benzersiz anahtar etkilenmez.
	 * Siparişin tamamını bırakan yollar ve tembel süre dolumu (isteyen o birimi alıyor) çağırmaz.
	 *
	 * @param Reservation $freed Boşalan satır.
	 * @throws LockBusyException Satırın takvim kilidi tutulmuyor (mola, kilit kararından sonra açılmış).
	 */
	private static function handOverBreak( Reservation $freed ): void {
		global $wpdb;
		$buffer = Rules::load()->bufferMin;
		if ( null === $freed->orderId || $buffer <= 0 ) {
			return;
		}
		$plan = Breaks::handover( $freed, self::occupying( $freed->orderId ), $buffer );
		if ( null === $plan ) {
			return;
		}
		// Yeni sahip kilit altında yeniden okunur: bu arada bırakıldıysa birimler sahipsiz kalmasın.
		$to = self::lockById( $plan['to']->id );
		if ( null === $to || ! self::isOccupying( $to ) || $to->endsAt->getTimestamp() !== $plan['to']->endsAt->getTimestamp() ) {
			return;
		}
		self::assertLocked( $freed->resourceId );
		$in = implode( ',', array_fill( 0, count( $plan['units'] ), '%s' ) );
		self::guard( $wpdb->query( $wpdb->prepare( "UPDATE %i SET reservation_id = %d WHERE resource_id = %d AND reservation_id = %d AND unit_start IN ({$in})", array_merge( array( Schema::table( 'occupancy' ), $to->id, $freed->resourceId, $freed->id ), $plan['units'] ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- `$in` yalnız yer tutucu; kendi doluluk tablomuza yazma, WordPress API'si yok.
	}

	/**
	 * İşlem içinde: arkasına aynı siparişin saati gelen satırın molasını siler (`Breaks::place`). Satır kilit altında yeniden
	 * okunur; artık yer tutmuyorsa ya da bitişi değiştiyse dokunulmaz (kabul, güncel doluluğa göre karar verir).
	 *
	 * @param Reservation $before Yeni saatin hemen önündeki kardeş.
	 */
	private static function dropBreak( Reservation $before ): void {
		global $wpdb;
		$row = self::lockById( $before->id );
		if ( null === $row || ! self::isOccupying( $row ) || $row->endsAt->getTimestamp() !== $before->endsAt->getTimestamp() ) {
			return;
		}
		self::guard( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE reservation_id = %d AND unit_start >= %s', Schema::table( 'occupancy' ), $row->id, $row->endsAt->format( self::FMT ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi doluluk tablomuza yazma, WordPress API'si yok.
	}

	/**
	 * Durumu (ve isteğe bağlı ödeme durumunu) yazar. `held` dışı durumda tutma süresi temizlenir; FREEING durumuna geçişte
	 * birimler de silinir (birim yalnız etkin satırda kalır). Durum aynıysa olay üretilmez.
	 *
	 * @param int                 $id           Rezervasyon.
	 * @param string              $status       Yeni durum.
	 * @param string|null         $paymentState Yeni ödeme durumu (null = değişmez).
	 * @param array<string,mixed> $ctx          notify, reason; beklenti: expect_status (list), expect_sequence (int),
	 *                                          expect_hold_expires_at (\DateTimeImmutable|null; anahtar varsa denetlenir).
	 * @return bool Uygulandı mı (false = kilit altında yeniden okunan satır beklentiye uymadı; hiçbir şey yazılmadı).
	 * @throws LockBusyException Kaynak kilidi alınamadı (yalnız mola ayarlıyken, birim bırakan geçişte).
	 * @throws StaleReservationException Rezervasyon yok.
	 * @throws \LogicException Birimsiz (FREEING) satır etkin duruma geçirilmek isteniyor (→ reclaim()).
	 */
	public static function setStatus( int $id, string $status, ?string $paymentState = null, array $ctx = array() ): bool {
		self::assertStatus( $status );
		return self::transact(
			static function () use ( $id, $status, $paymentState, $ctx ): bool {
				$r = self::lockById( $id );
				if ( null === $r ) {
					throw new StaleReservationException( true );
				}
				if ( ! self::expected( $r, $ctx ) ) {
					return false;
				}
				if ( in_array( $r->status, self::FREEING, true ) && in_array( $status, self::ACTIVE, true ) ) {
					throw new \LogicException( 'mhmtemzilo_reactivate_requires_claim' );
				}
				if ( in_array( $status, self::FREEING, true ) ) {
					self::handOverBreak( $r );
					self::deleteUnits( $id );
				}
				self::writeStatus( $r, $status, $paymentState, self::ctx( $ctx, $r->orderId ) );
				return true;
			},
			static fn(): array => array(),
			array(),
			in_array( $status, self::FREEING, true ) ? self::handOverCalendars( $id ) : array()
		);
	}

	/**
	 * Birimleri siler ve durumu yazar. Hedef durum etkin (held|confirmed) olamaz.
	 *
	 * @param int                 $id     Rezervasyon.
	 * @param string              $status Yeni durum.
	 * @param array<string,mixed> $ctx    notify, reason, expect_* (bkz. setStatus).
	 * @return bool Uygulandı mı (false = beklentiye uymadı, no-op).
	 * @throws LockBusyException Kaynak kilidi alınamadı (yalnız mola ayarlıyken).
	 * @throws StaleReservationException Rezervasyon yok.
	 */
	public static function release( int $id, string $status, array $ctx = array() ): bool {
		self::assertReleaseStatus( $status );
		return self::transact(
			static function () use ( $id, $status, $ctx ): bool {
				$r = self::lockById( $id );
				if ( null === $r ) {
					throw new StaleReservationException( true );
				}
				if ( ! self::expected( $r, $ctx ) ) {
					return false;
				}
				self::handOverBreak( $r );
				self::deleteUnits( $id );
				self::writeStatus( $r, $status, null, self::ctx( $ctx, $r->orderId ) );
				return true;
			},
			static fn(): array => array(),
			array(),
			self::handOverCalendars( $id )
		);
	}

	/**
	 * Sipariş geneli, atomik yeniden alma (spec §6.4 "süre dolduktan sonra ödeme geldi"): verilen rezervasyonun
	 * siparişindeki TÜM expired|conflict satırları kendi saatlerinde birimlerini geri alır ve `confirmed` olur — ya hepsi
	 * ya hiçbiri. Siparişsiz satırda yalnız o satır. Her satır kendi takvimine döner. Sipariş kilidi + satırların takvim
	 * kilitleri + satır kilitleri altında.
	 *
	 * @param int                 $id  Siparişin herhangi bir rezervasyonu.
	 * @param array<string,mixed> $ctx notify, reason, payment_state (isteğe bağlı), buffer (dk; vars. Rules::bufferMin),
	 *                                 cancelled_ids (list<int>: `cancelled` olsa da geri alınacak satırlar),
	 *                                 ids (list<int>: yalnız bu satırlar; yoksa siparişin uygun tüm satırları),
	 *                                 expect_* (verilen satır için; bkz. setStatus).
	 * @return bool Yeniden alındı mı (false = geri alınacak satır yok ya da beklenti tutmadı; no-op).
	 * @throws SlotTakenException Satırlardan birinin saati dolu; hiçbiri değişmedi (çağıran `conflict` yazabilir).
	 * @throws StaleReservationException Rezervasyon yok.
	 * @throws \LogicException Durumu reclaim'e uygun değil (superseded|cancelled|completed|no_show).
	 * @throws LockBusyException Sipariş kilidi alınamadı.
	 */
	public static function reclaim( int $id, array $ctx = array() ): bool {
		$buffer  = isset( $ctx['buffer'] ) ? max( 0, (int) $ctx['buffer'] ) : Rules::load()->bufferMin;
		$payment = isset( $ctx['payment_state'] ) ? (string) $ctx['payment_state'] : null;
		$row     = self::find( $id );
		if ( null === $row ) {
			throw new StaleReservationException( true );
		}
		$orderId = $row->orderId;
		// Siparişle birlikte iptal edilmiş satırlar yalnız çağıran adıyla isterse geri alınır.
		$revive   = array_map( 'intval', (array) ( $ctx['cancelled_ids'] ?? array() ) );
		$only     = isset( $ctx['ids'] ) ? array_map( 'intval', (array) $ctx['ids'] ) : null;
		$eligible = static fn( Reservation $r ): bool => ( null === $only || in_array( $r->id, $only, true ) )
			&& ( in_array( $r->status, self::RECLAIMABLE, true ) || ( 'cancelled' === $r->status && in_array( $r->id, $revive, true ) ) );
		// Yalnız çakışma iletisi için (ROLLBACK sonrası hangi dilimlerin dolu olduğu).
		$known   = null === $orderId ? array( $row ) : self::forOrder( $orderId );
		$for_err = array_values( array_filter( $known, $eligible ) );
		$stayed  = array_values( array_filter( $known, array( self::class, 'isOccupying' ) ) );
		return self::transact(
			static function () use ( $id, $orderId, $ctx, $buffer, $payment, $eligible ): bool {
				global $wpdb;
				$rows = null === $orderId ? array_filter( array( self::lockById( $id ) ) ) : self::lockOrder( $orderId, self::STATUSES, true );
				$me   = null;
				foreach ( $rows as $r ) {
					if ( $r->id === $id ) {
						$me = $r;
					}
				}
				if ( null === $me ) {
					throw new StaleReservationException( true );
				}
				if ( ! $eligible( $me ) && ! in_array( $me->status, self::ACTIVE, true ) ) {
					throw new \LogicException( 'mhmtemzilo_reservation_not_reclaimable' );
				}
				if ( ! self::expected( $me, $ctx ) ) {
					return false;
				}
				$targets = array_values( array_filter( $rows, $eligible ) );
				if ( ! $targets ) {
					return false;
				}
				// Taşımada kabul (K4; K5 muafiyeti YOK: koltuk bırakılmış): her satır kendi `capacity`'siyle, ürün kapasitesi
				// yazma başına bir kez (D4). Ret → hiçbiri yazılmaz; çağıran `conflict` yazar (D5(b)).
				$units   = array();
				$swept   = array();
				$refused = array();
				$current = array();
				$stay    = array_values( array_filter( $rows, array( self::class, 'isOccupying' ) ) );
				$spans   = Breaks::spans( $targets, $stay, $buffer );
				foreach ( $stay as $r ) {
					// Bu saat boşalınca öndeki kardeşe geçen mola geri çekilir; ret olursa ROLLBACK geri getirir.
					$gap = Breaks::gapAfter( $r, $targets );
					if ( null !== $gap ) {
						self::guard( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE reservation_id = %d AND unit_start >= %s', Schema::table( 'occupancy' ), $r->id, $r->endsAt->modify( '+' . $gap . ' minutes' )->format( self::FMT ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi doluluk tablomuza yazma; WordPress API'si yok.
					}
				}
				foreach ( $targets as $r ) {
					$span                       = $spans[ $r->id ];
					$current[ $r->productId ] ??= Capacity::forProduct( $r->productId );
					self::assertLocked( $r->resourceId ); // Ret de kilit altında görülen doluluktan gelir.
					try {
						$seat = SeatPolicy::admit( $r->resourceId, $r->productId, $r->startsAt, $span, $r->capacity, $r->id, null, $current[ $r->productId ] );
					} catch ( SlotTakenException $e ) {
						$refused = array_merge( $refused, $e->taken );
						continue;
					}
					foreach ( $span as $u ) {
						$units[]                   = array( $r->resourceId, $u, $r->id, $seat );
						$swept[ $r->resourceId ][] = $u;
					}
				}
				if ( $refused ) {
					// İleti sabit kod (`mhmtemzilo_slot_taken`); taşınan veri DateTimeImmutable listesidir, metin değil.
					$taken = new SlotTakenException( $refused );
					throw $taken;
				}
				self::insertSorted( $units );
				self::sweepAll( $swept, array_map( static fn( Reservation $r ): int => $r->id, $targets ) );
				$res = Schema::table( 'reservations' );
				foreach ( $targets as $r ) {
					// `.ics` sürümü: yeniden etkinleşen satırın sonraki REQUEST'i, daha önce gitmiş olabilecek CANCEL'dan
					// kesin büyük SEQUENCE taşımalı (RFC 5546 §2.1.5; Task 11 I1).
					self::guard( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET sequence = sequence + 1 WHERE id = %d', $res, $r->id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
					self::writeStatus( $r, 'confirmed', $payment, self::ctx( $ctx, $r->orderId, 'reclaim' ), 'reclaim' );
				}
				return true;
			},
			static fn( string $unit, int $calendar ): array => self::takenFromSpans( array_map( null, array_map( static fn( Reservation $r ): \DateTimeImmutable => $r->startsAt, $for_err ), Breaks::spans( $for_err, $stayed, $buffer ), self::calendarsOf( $for_err ) ), $unit, $calendar, array_map( static fn( Reservation $r ): int => $r->id, $known ) ),
			null === $orderId ? array() : array( self::orderLock( $orderId ) ),
			self::calendarsOf( $known )
		);
	}

	/**
	 * "Bir kez" işareti (spec §15.7: hatırlatma/onay/iptal e-postası gönderildi): satır kilidi altında satırı yeniden okur,
	 * beklentiyi (`expect_*`) denetler ve aynı türde, `$criteria` alanlarını taşıyan olay yoksa olayı yazar. Yan etkiyi (e-posta)
	 * çağıran COMMIT'ten SONRA yapar; böylece eşzamanlı iki iş en çok bir kez gönderir.
	 *
	 * Doğruluk okuma sırasına bağlıdır: önce KİLİTLİ okuma (`lockById`, InnoDB RR anlık görüntüsünü kurmaz), sonra olayların
	 * düz okuması (anlık görüntü kilitten sonra kurulur, bekleyenin COMMIT'ini görür). Başa düz bir okuma eklemek yarışı açar.
	 *
	 * @param int                      $id           Rezervasyon.
	 * @param string                   $type         Olay türü (ör. `reminder_sent`, `mailed_cancelled`).
	 * @param array<string,mixed>      $data         Yazılacak olay verisi.
	 * @param array<string,mixed>      $ctx          expect_status, expect_sequence, expect_hold_expires_at (bkz. setStatus).
	 * @param array<string,mixed>|null $criteria        "Zaten yapıldı" ölçütü: bu alanları aynı değerle taşıyan aynı türde olay
	 *                                               (null = `$data`'nın tamamı; boş dizi = türün herhangi bir olayı).
	 * @param bool                     $bumpSequence Aynı işlemde `sequence = sequence + 1` (iptal `.ics`'i yeni sürümdür, §15.11).
	 * @param bool                     $perCycle     İşaret sürüm (yeniden etkinleşme döngüsü) başınadır: ölçüte kilitli satırın
	 *                                               `sequence`'i eklenir, olaya işaretten SONRAKİ `sequence` yazılır. Aynı
	 *                                               döngüde yineleme bastırılır; `reclaim`/saat değişimi sayacı artırdıysa yeni
	 *                                               döngü kendi işaretini alır (ör. ikinci CANCEL).
	 * @return Reservation|null Kilit altında okunan (bump'ta güncellenmiş) satır; null = satır yok, beklenti tutmadı ya da zaten işaretli.
	 */
	public static function recordOnce( int $id, string $type, array $data = array(), array $ctx = array(), ?array $criteria = null, bool $bumpSequence = false, bool $perCycle = false ): ?Reservation {
		$criteria = $criteria ?? $data;
		return self::transact(
			static function () use ( $id, $type, $data, $ctx, $criteria, $bumpSequence, $perCycle ): ?Reservation {
				global $wpdb;
				$r = self::lockById( $id );
				if ( null === $r || ! self::expected( $r, $ctx ) ) {
					return null;
				}
				if ( $perCycle ) {
					// Ölçüt = şimdiki sürüm; yazılan = işaretten sonraki sürüm. Böylece aynı döngünün yinelemesi (sayaç
					// değişmedi) önceki işaretle eşleşir, sayaç arada arttıysa eşleşmez.
					$criteria['sequence'] = $r->sequence;
					$data['sequence']     = $r->sequence + ( $bumpSequence ? 1 : 0 );
				}
				// `strict()` değil: okuma hatasında olağan e-postanın hiç gitmemesi, nadir bir yinelemeden kötüdür.
				foreach ( EventLog::for( $id ) as $e ) {
					if ( $e['type'] === $type && array_intersect_key( $e['data'], $criteria ) == $criteria ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- JSON'dan çözülen dizi: anahtar sırası/sayı türü değil içerik karşılaştırılır.
						return null;
					}
				}
				self::logEvent( $id, $type, $data );
				if ( ! $bumpSequence ) {
					return $r;
				}
				$res = Schema::table( 'reservations' );
				self::guard( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET sequence = sequence + 1 WHERE id = %d', $res, $id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
				return self::lockById( $id );
			},
			static fn(): array => array(),
			array(),
			array()
		);
	}

	/**
	 * Ödenmiş siparişin saatini alamayan satırlarını mağazaya TEK uyarıda bildirmek için TEK işlemde işaretler: `$lost`
	 * satırları `conflict` olur, `$cancelled` satırları `cancelled` kalır ve bir kez `admin_cancelled_paid` olayı alır. Hata
	 * olursa hiçbiri işaretlenmez, yeniden deneme hepsini birden bildirir. Arada değişen, silinen ya da zaten işaretli satır
	 * atlanır. Gelen satırlar birim tutmaz (bırakılmış durumdadırlar): takvim kilidi ve mola devri gerekmez.
	 *
	 * @param list<Reservation> $lost         Çakışmaya geçecek satırlar.
	 * @param string            $reason       Çakışma nedeni (olaya yazılır).
	 * @param string            $paymentState Çakışan satırların yeni ödeme durumu.
	 * @param list<Reservation> $cancelled    Ödemeden önce iptal edilmiş satırlar.
	 * @param callable|null     $onHookError  COMMIT sonrası dinleyici hatasını alır (bkz. `transact()`): işaretler kalıcıdır,
	 *                                        çağıran sonucu yine alır ve uyarıyı gönderir.
	 * @return array{lost:list<int>,cancelled:list<int>} Yeni işaretlenenler, verilen sırayla.
	 * @throws LockBusyException İki kez kilitlenme ya da kilit bekleme zaman aşımı.
	 * @throws \RuntimeException Veritabanı hatası.
	 */
	public static function markUnbooked( array $lost, string $reason, string $paymentState, array $cancelled = array(), ?callable $onHookError = null ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		return self::transact(
			static function () use ( $lost, $reason, $paymentState, $cancelled ): array {
				// Önce bütün satırlar kilitlenir, olaylar sonra okunur: bkz. `recordOnce()` okuma sırası.
				$rows = array();
				foreach ( self::lockIds( array_map( static fn( Reservation $r ): int => $r->id, array_merge( $lost, $cancelled ) ), static fn(): bool => true ) as $r ) {
					$rows[ $r->id ] = $r;
				}
				$done = array(
					'lost'      => array(),
					'cancelled' => array(),
				);
				foreach ( $lost as $was ) {
					$r = $rows[ $was->id ] ?? null;
					if ( null === $r || $r->status !== $was->status ) {
						continue;
					}
					self::deleteUnits( $r->id );
					self::writeStatus( $r, 'conflict', $paymentState, self::ctx( array( 'reason' => $reason ), $r->orderId ) );
					$done['lost'][] = $r->id;
				}
				foreach ( $cancelled as $was ) {
					$r = $rows[ $was->id ] ?? null;
					if ( null === $r || 'cancelled' !== $r->status || in_array( 'admin_cancelled_paid', array_column( EventLog::for( $r->id ), 'type' ), true ) ) {
						continue;
					}
					self::logEvent( $r->id, 'admin_cancelled_paid', array( 'order_id' => $r->orderId ) );
					$done['cancelled'][] = $r->id;
				}
				return $done;
			},
			static fn(): array => array(),
			array(),
			array(),
			$onHookError
		);
	}

	/**
	 * Müşteriye bildirim tercihi: alma anında olaya yazılan `notify` (siparişsiz elle eklenende "e-posta gönderme" seçilmiş
	 * olabilir). Kayıt yoksa (eski satır) true.
	 *
	 * @param int $id Rezervasyon.
	 */
	public static function customerNotify( int $id ): bool {
		if ( self::isAnonymised( $id ) ) {
			return false; // Kişisel verisi silinmiş randevuya müşteri e-postası (hatırlatma, saat değişimi, iptal) gitmez.
		}
		foreach ( EventLog::for( $id ) as $e ) {
			if ( 'status' === $e['type'] && '' === ( $e['data']['from'] ?? null ) ) {
				return (bool) ( $e['data']['notify'] ?? true );
			}
		}
		return true;
	}

	/**
	 * Kişisel verisi silinmiş mi (`Privacy\Anonymiser` işaret olayı yazdı).
	 *
	 * @param int $id Rezervasyon.
	 */
	public static function isAnonymised( int $id ): bool {
		global $wpdb;
		$evt = Schema::table( 'events' );
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE reservation_id = %d AND type = %s LIMIT 1', $evt, $id, self::ANONYMISED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eklentinin kendi tablosu (olaylar); anonimleştirme işareti aynı istekte yazılıp okunur, önbellek eskiyi gösterir.
	}

	/**
	 * Tek rezervasyon.
	 *
	 * @param int $id Kimlik.
	 */
	public static function find( int $id ): ?Reservation {
		global $wpdb;
		$res = Schema::table( 'reservations' );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $res, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		return is_array( $row ) ? Reservation::fromRow( $row ) : null;
	}

	/**
	 * Müşteri bağlantısının 32 hex belirteciyle tek rezervasyon (biçim geçersizse sorgu yapılmaz).
	 *
	 * @param string $token Belirteç.
	 */
	public static function findByToken( string $token ): ?Reservation {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $token ) ) {
			return null;
		}
		global $wpdb;
		$res = Schema::table( 'reservations' );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token = %s', $res, $token ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		return is_array( $row ) ? Reservation::fromRow( $row ) : null;
	}

	/**
	 * Siparişin rezervasyonları (başlangıca göre artan).
	 *
	 * @param int  $orderId    Sipariş.
	 * @param bool $activeOnly Yalnız held|confirmed.
	 * @return list<Reservation>
	 */
	public static function forOrder( int $orderId, bool $activeOnly = false ): array {
		global $wpdb;
		$res = Schema::table( 'reservations' );
		if ( $activeOnly ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d AND FIND_IN_SET(status, %s) ORDER BY starts_at ASC, id ASC', $res, $orderId, implode( ',', self::ACTIVE ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY starts_at ASC, id ASC', $res, $orderId ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		}
		return self::hydrate( $rows );
	}

	/**
	 * Siparişin birim tutan satırları (başlangıca göre artan): mola kararı bunlara bakar, biten saat de öndeki saattir.
	 *
	 * @param int $orderId Sipariş.
	 * @return list<Reservation>
	 */
	public static function occupying( int $orderId ): array {
		return array_values( array_filter( self::forOrder( $orderId ), array( self::class, 'isOccupying' ) ) );
	}

	/**
	 * Satır birim tutuyor mu.
	 *
	 * @param Reservation $r Satır.
	 */
	private static function isOccupying( Reservation $r ): bool {
		return in_array( $r->status, self::OCCUPYING, true );
	}

	/**
	 * Siparişin süresi henüz geçmemiş tutulan (held) satırlarının süresini yeniler (süresi geçmiş tutma canlandırılmaz).
	 * Sipariş kilidi + satır kilitleri altında (yeniden kullanım/alma kararlarıyla serileşir, spec §15.1). Olay üretmez.
	 *
	 * @param int                $orderId   Sipariş.
	 * @param \DateTimeImmutable $expiresAt Yeni bitiş.
	 * @return int Yenilenen (kilit altında uygun bulunan) satır sayısı.
	 * @throws LockBusyException Sipariş kilidi alınamadı.
	 * @throws \RuntimeException Veritabanı hatası.
	 */
	public static function refreshHold( int $orderId, \DateTimeImmutable $expiresAt ): int {
		return self::transact(
			static function () use ( $orderId, $expiresAt ): int {
				$now  = Clock::now();
				$live = array_values( array_filter( self::lockOrder( $orderId, array( 'held' ), true ), static fn( Reservation $r ): bool => null === $r->holdExpiresAt || $r->holdExpiresAt > $now ) );
				self::writeHold( $live, $expiresAt );
				return count( $live );
			},
			static fn(): array => array(),
			array( self::orderLock( $orderId ) ),
			array()
		);
	}

	/**
	 * Rezervasyon satırı olmayan doluluk birimlerini siler (süpürücü): alma sırasında kopan bağlantıdan kalırlar ve saati
	 * süresiz dolu gösterirler. Satır ve birimleri aynı işlemde COMMIT'lendiği için süren bir alma ya bütün görünür ya da hiç;
	 * yaş sınırı gerekmez. Yine de her kimlik silinirken yeniden denetlenir, okunan satırların takvim kilitleri altında. Sınır bir
	 * kimliğin iki takviminin arasına düşerse kimliğin birimleri yine hepsinden silinir, okunmayan takvimin kilidi alınmadan:
	 * birim silmek kilit istemez, denetim ile silme de tek ifadededir.
	 *
	 * @param int $limit En çok bu kadar kimlik + takvim (kalanı sonraki tur).
	 * @return int Birimleri silinen kimlik sayısı.
	 * @throws LockBusyException Kaynak kilidi alınamadı.
	 * @throws \RuntimeException Veritabanı hatası.
	 */
	public static function dropOrphanUnits( int $limit = 200 ): int {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT o.reservation_id, o.resource_id FROM %i o LEFT JOIN %i r ON r.id = o.reservation_id WHERE r.id IS NULL ORDER BY o.reservation_id ASC, o.resource_id ASC LIMIT %d', Schema::table( 'occupancy' ), Schema::table( 'reservations' ), $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımız; süpürücü (cron) taze durumu okumalı.
		$ids  = array_values( array_unique( self::ids( array_column( (array) $rows, 'reservation_id' ) ) ) );
		if ( ! $ids ) {
			return 0;
		}
		return self::transact(
			static function () use ( $ids ): int {
				global $wpdb;
				$n = 0;
				foreach ( $ids as $id ) {
					// Denetim ve silme tek ifadede: ayrı bir okuma hata verip boş dönse gerçek randevunun birimleri silinirdi.
					$gone = $wpdb->query( $wpdb->prepare( 'DELETE o FROM %i o LEFT JOIN %i r ON r.id = o.reservation_id WHERE o.reservation_id = %d AND r.id IS NULL', Schema::table( 'occupancy' ), Schema::table( 'reservations' ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
					self::guard( $gone );
					$n += $gone ? 1 : 0;
				}
				return $n;
			},
			static fn(): array => array(),
			array(),
			self::ids( array_column( (array) $rows, 'resource_id' ) )
		);
	}

	/**
	 * Yönetim listesi. Sekmeler yerel güne göre (wp_timezone):
	 * today = bugün başlayan, upcoming = şimdiden itibaren, past = şimdiden önce (üçü de held|confirmed|completed|no_show|conflict);
	 * cancelled = cancelled|expired. `superseded` hiçbir sekmede görünmez.
	 *
	 * @param array<string,mixed> $f tab, page (1+), per_page (1–100, vars. 20), orderby (yalnız starts_at), order (asc|desc).
	 * @return array{items:list<Reservation>,total:int}
	 */
	public static function query( array $f ): array {
		global $wpdb;
		$res = Schema::table( 'reservations' );
		$tab = in_array( $f['tab'] ?? '', array( 'today', 'upcoming', 'past', 'cancelled' ), true ) ? (string) $f['tab'] : 'upcoming';

		$utc   = new \DateTimeZone( 'UTC' );
		$today = Clock::now()->setTimezone( wp_timezone() )->setTime( 0, 0 );
		$start = $today->setTimezone( $utc )->format( self::FMT );
		$end   = $today->modify( '+1 day' )->setTimezone( $utc )->format( self::FMT );
		$now   = Clock::now()->setTimezone( $utc )->format( self::FMT );
		$min   = '1000-01-01 00:00:00';
		$max   = '9999-12-31 23:59:59';

		// [durumlar, starts_at >=, starts_at <, varsayılan yön].
		$listed                         = 'held,confirmed,completed,no_show,conflict';
		$tabs                           = array(
			'today'     => array( $listed, $start, $end, 'asc' ),
			'upcoming'  => array( $listed, $now, $max, 'asc' ),
			'past'      => array( $listed, $min, $now, 'desc' ),
			'cancelled' => array( 'cancelled,expired', $min, $max, 'desc' ),
		);
		[ $statuses, $from, $to, $dir ] = $tabs[ $tab ];
		if ( isset( $f['order'] ) && in_array( strtolower( (string) $f['order'] ), array( 'asc', 'desc' ), true ) ) {
			$dir = strtolower( (string) $f['order'] );
		}
		$per_page = max( 1, min( 100, (int) ( $f['per_page'] ?? 20 ) ) );
		$offset   = ( max( 1, (int) ( $f['page'] ?? 1 ) ) - 1 ) * $per_page;

		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE FIND_IN_SET(status, %s) AND starts_at >= %s AND starts_at < %s', $res, $statuses, $from, $to ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		if ( 'desc' === $dir ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE FIND_IN_SET(status, %s) AND starts_at >= %s AND starts_at < %s ORDER BY starts_at DESC, id DESC LIMIT %d OFFSET %d', $res, $statuses, $from, $to, $per_page, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE FIND_IN_SET(status, %s) AND starts_at >= %s AND starts_at < %s ORDER BY starts_at ASC, id ASC LIMIT %d OFFSET %d', $res, $statuses, $from, $to, $per_page, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		}
		return array(
			'items' => self::hydrate( $rows ),
			'total' => $total,
		);
	}

	/**
	 * Dolu koltuk sayısı: (ürün, başlangıç, takvim) grubu başına, sayılan durumdaki rezervasyonlar (`held` yalnız süresi dolmamışsa).
	 * Yönetim listesi sayfanın gruplarını TEK sorguyla sorar (N+1 yok).
	 *
	 * @param list<array{0:int,1:\DateTimeImmutable,2:int}> $groups   [ürün, başlangıç, takvim] üçlüleri.
	 * @param list<string>                                  $statuses Sayılan durumlar.
	 * @return array<string,array{booked:int,capacity:int}> "ürün|Y-m-d H:i:s (UTC)|takvim" → dolu koltuk ve gruptaki `capacity` anlık görüntülerinin en küçüğü (K4 etkin kapasitenin grup tarafı).
	 */
	public static function seatsBooked( array $groups, array $statuses = array( 'held', 'confirmed', 'completed', 'no_show' ) ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		global $wpdb;
		$groups = array_values( $groups );
		if ( ! $groups || ! $statuses ) {
			return array();
		}
		$res    = Schema::table( 'reservations' );
		$utc    = new \DateTimeZone( 'UTC' );
		$now    = Clock::now()->setTimezone( $utc )->format( self::FMT );
		$pids   = array_values( array_unique( array_map( static fn( array $g ): int => (int) $g[0], $groups ) ) );
		$starts = array_values( array_unique( array_map( static fn( array $g ): string => $g[1]->setTimezone( $utc )->format( self::FMT ), $groups ) ) );
		sort( $starts );
		// Kimlik ve başlangıç kümeleri `FIND_IN_SET` ile bağlanır: sorgu metni sabit kalır (yer tutucu sayısı değişmez); aralık
		// (en küçük/en büyük başlangıç) dizinden daraltır, küme kesin süzgeçtir.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi tablomuz; güncel doluluk gerekir.
			$wpdb->prepare(
				"SELECT product_id, starts_at, resource_id, COUNT(*) AS n, MIN(capacity) AS cap FROM %i WHERE FIND_IN_SET(status, %s) AND NOT ( status = 'held' AND hold_expires_at IS NOT NULL AND hold_expires_at <= %s ) AND starts_at BETWEEN %s AND %s AND FIND_IN_SET(product_id, %s) AND FIND_IN_SET(starts_at, %s) GROUP BY product_id, starts_at, resource_id",
				$res,
				implode( ',', $statuses ),
				$now,
				$starts[0],
				$starts[ count( $starts ) - 1 ],
				implode( ',', $pids ),
				implode( ',', $starts )
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['product_id'] . '|' . $r['starts_at'] . '|' . (int) $r['resource_id'] ] = array(
				'booked'   => (int) $r['n'],
				'capacity' => max( 1, (int) $r['cap'] ),
			);
		}
		return $out;
	}

	/**
	 * Ürünün, şimdiden sonraki saatlerinden kaçının dolu koltuğu `$capacity`'yi aşıyor (kapasite düşürme uyarısı).
	 * Yalnız etkin rezervasyonlar (`held` süresi dolmamış, `confirmed`) sayılır; her takvim ayrı sayılır.
	 *
	 * @param int $productId Ürün (ebeveyn).
	 * @param int $capacity  Yeni kapasite.
	 */
	public static function slotsOverCapacity( int $productId, int $capacity ): int {
		global $wpdb;
		$res = Schema::table( 'reservations' );
		$now = Clock::now()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::FMT );
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi tablomuz; güncel doluluk gerekir.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM ( SELECT starts_at FROM %i WHERE product_id = %d AND FIND_IN_SET(status, %s) AND starts_at >= %s AND NOT ( status = 'held' AND hold_expires_at IS NOT NULL AND hold_expires_at <= %s ) GROUP BY starts_at, resource_id HAVING COUNT(*) > %d ) AS over_capacity",
				$res,
				$productId,
				implode( ',', self::ACTIVE ),
				$now,
				$now,
				$capacity
			)
		);
	}

	/**
	 * Yönetim istatistik kartları (spec §8). Günler yerel (wp_timezone); "bu hafta" = Pazartesi 00:00 – sonraki Pazartesi.
	 * today/week = held|confirmed|completed|no_show (`query()` sekmeleri `conflict`i de listeler; saati olmadığı için sayılmaz);
	 * awaiting_payment = tutulan havale (held + awaiting_transfer); on_site = bugünden itibaren onaylı + işletmede ödenecek.
	 *
	 * @return array{today:int,week:int,awaiting_payment:int,on_site:int}
	 */
	public static function stats(): array {
		global $wpdb;
		$res    = Schema::table( 'reservations' );
		$utc    = new \DateTimeZone( 'UTC' );
		$today  = Clock::now()->setTimezone( wp_timezone() )->setTime( 0, 0 );
		$monday = $today->modify( '-' . ( (int) $today->format( 'N' ) - 1 ) . ' days' );
		$listed = 'held,confirmed,completed,no_show'; // `conflict` listede görünür ama saati alınmadığı için sayılmaz (F3).
		return array(
			'today'            => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE FIND_IN_SET(status, %s) AND starts_at >= %s AND starts_at < %s', $res, $listed, $today->setTimezone( $utc )->format( self::FMT ), $today->modify( '+1 day' )->setTimezone( $utc )->format( self::FMT ) ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
			'week'             => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE FIND_IN_SET(status, %s) AND starts_at >= %s AND starts_at < %s', $res, $listed, $monday->setTimezone( $utc )->format( self::FMT ), $monday->modify( '+7 days' )->setTimezone( $utc )->format( self::FMT ) ) ),
			'awaiting_payment' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s AND payment_state = %s', $res, 'held', 'awaiting_transfer' ) ),
			'on_site'          => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'confirmed' AND payment_state = 'on_site' AND starts_at >= %s", $res, $today->setTimezone( $utc )->format( self::FMT ) ) ),
		);
	}

	/**
	 * Dışa aktarma satırlarının bir sayfası: `superseded` dışındaki tüm satırlar, (starts_at, id) artan. Tarihler yerel ve
	 * uçlar dahil. Toplam sınır yoktur: çağıran son satırı vererek boş sayfaya kadar ilerler (anahtar kümesi sayfalaması).
	 *
	 * @param string|null      $fromLocal Y-m-d (null = sınırsız).
	 * @param string|null      $toLocal   Y-m-d (null = sınırsız).
	 * @param int              $limit     Sayfa boyu.
	 * @param Reservation|null $after     Önceki sayfanın son satırı (null = ilk sayfa).
	 * @return list<Reservation>
	 */
	public static function exportRows( ?string $fromLocal, ?string $toLocal, int $limit = 1000, ?Reservation $after = null ): array {
		global $wpdb;
		$res  = Schema::table( 'reservations' );
		$tz   = wp_timezone();
		$utc  = new \DateTimeZone( 'UTC' );
		$from = '1000-01-01 00:00:00';
		$to   = '9999-12-31 23:59:59';
		if ( null !== $fromLocal ) {
			$d    = \DateTimeImmutable::createFromFormat( '!Y-m-d', $fromLocal, $tz );
			$from = $d ? $d->setTimezone( $utc )->format( self::FMT ) : $from;
		}
		if ( null !== $toLocal ) {
			$d  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $toLocal, $tz );
			$to = $d ? $d->modify( '+1 day' )->setTimezone( $utc )->format( self::FMT ) : $to;
		}
		$last = null === $after ? $from : max( $from, $after->startsAt->format( self::FMT ) );
		return self::hydrate( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status <> 'superseded' AND starts_at >= %s AND starts_at < %s AND (starts_at > %s OR id > %d) ORDER BY starts_at ASC, id ASC LIMIT %d", $res, $last, $to, $last, null === $after ? 0 : $after->id, max( 1, $limit ) ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
	}

	/**
	 * Takvim aboneliğinin bir sayfası: kesin randevular (`confirmed`, `completed`, `no_show`), (starts_at, id) artan. Üst
	 * sınır yoktur; çağıran son satırı vererek kısa sayfaya kadar ilerler (anahtar kümesi sayfalaması).
	 *
	 * @param \DateTimeImmutable $from  En erken başlangıç (dahil).
	 * @param int                $limit Sayfa boyu.
	 * @param Reservation|null   $after Önceki sayfanın son satırı (null = ilk sayfa).
	 * @return list<Reservation>
	 */
	public static function feedRows( \DateTimeImmutable $from, int $limit = 200, ?Reservation $after = null ): array {
		global $wpdb;
		$from = $from->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::FMT );
		$last = null === $after ? $from : max( $from, $after->startsAt->format( self::FMT ) );
		return self::hydrate( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status IN ('confirmed', 'completed', 'no_show') AND starts_at >= %s AND (starts_at > %s OR id > %d) ORDER BY starts_at ASC, id ASC LIMIT %d", Schema::table( 'reservations' ), $last, $last, null === $after ? 0 : $after->id, max( 1, $limit ) ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, takvim güncel listeyi ister.
	}

	/**
	 * Şimdiden sonra başlayan etkin satırların bir sayfası (çalışma saati değişikliği uyarısı), (starts_at, id) artan.
	 * Anahtar kümesi sayfalaması: sonraki sayfa için son satırın başlangıcı ve kimliği verilir; tavan yoktur, çağıran
	 * boş sayfaya kadar ilerler. Süresi dolmuş ama henüz bırakılmamış `held` satırlar dahil değildir (zamanlayıcı bırakır).
	 *
	 * @param int                     $limit      Sayfa boyu.
	 * @param \DateTimeImmutable|null $afterStart Önceki sayfanın son başlangıcı (null = ilk sayfa).
	 * @param int                     $afterId    Önceki sayfanın son kimliği.
	 * @param int|null                $productId  Yalnız bu ebeveyn ürünün randevuları (null = hepsi).
	 * @return list<Reservation>
	 */
	public static function upcomingActive( int $limit = 500, ?\DateTimeImmutable $afterStart = null, int $afterId = 0, ?int $productId = null ): array {
		global $wpdb;
		$res     = Schema::table( 'reservations' );
		$now     = Clock::now()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::FMT );
		$active  = implode( ',', self::ACTIVE );
		$product = $productId ?? 0; // 0 = bütün ürünler.
		if ( null === $afterStart ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE FIND_IN_SET(status, %s) AND starts_at >= %s AND ( 0 = %d OR product_id = %d ) AND NOT ( status = 'held' AND hold_expires_at IS NOT NULL AND hold_expires_at <= %s ) ORDER BY starts_at ASC, id ASC LIMIT %d", $res, $active, $now, $product, $product, $now, max( 1, $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		} else {
			$after = $afterStart->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::FMT );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE FIND_IN_SET(status, %s) AND starts_at >= %s AND ( 0 = %d OR product_id = %d ) AND NOT ( status = 'held' AND hold_expires_at IS NOT NULL AND hold_expires_at <= %s ) AND ( starts_at > %s OR ( starts_at = %s AND id > %d ) ) ORDER BY starts_at ASC, id ASC LIMIT %d", $res, $active, $now, $product, $product, $now, $after, $after, $afterId, max( 1, $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		}
		return self::hydrate( $rows );
	}

	// ----------------------------------------------------------------- iç işleyiş

	/**
	 * İşlem çerçevesi: adlı kilitler (verilen sırayla, sonra takvimler) → START TRANSACTION → iş → COMMIT; çakışmada ROLLBACK. 1213/1205'te
	 * TÜM iş (supersede/kaldırma dahil) bir kez baştan koşar; kilitler denemeler boyunca tutulur ve `finally`de ters
	 * sırayla bırakılır. Her ROLLBACK'in sonucu denetlenir: başarısızsa yeniden deneme yapılmaz, bağlantı atılır ve
	 * LockBusyException (rollback()). Hata gösterimi işlem süresince bastırılır ve önceki hâline döndürülür. Olaylar yalnız COMMIT
	 * başarılıysa, kilitler ve bastırma geri alındıktan sonra tetiklenir.
	 *
	 * Takvim kilitleri HER ZAMAN sondadır ve artan numarayla alınır (oturum → IP → sipariş → takvimler): iki yazma birbirini
	 * ters sırayla bekleyemez. Hepsi tek bekleme süresini paylaşır; aday sayısı müşterinin bekleyişini uzatmaz.
	 *
	 * @template T
	 * @param callable():T                                  $work      İşlem içi iş.
	 * @param callable(string,int):list<\DateTimeImmutable> $taken     Çakışan birim ve takviminden dolu dilim listesini üretir (ROLLBACK sonrası).
	 * @param list<string>                                  $locks     Adlı kilitler, alınma sırasıyla.
	 * @param array<int>                                    $calendars Birim eklenecek ya da sahibi değişecek takvimler (yinelenebilir, sırasız).
	 * @param (callable(\Throwable):void)|null              $onHookError Verilirse COMMIT sonrası bir dinleyicinin hatası buna gider: öteki
	 *                                                                olaylar yine tetiklenir ve sonuç döner (null = hata çağırana çıkar).
	 * @return T
	 * @throws SlotTakenException Birim çakışması (1062).
	 * @throws LockBusyException Adlı kilit alınamadı/okunamadı, iki kez 1213/1205 ya da ROLLBACK başarısız.
	 * @throws \LogicException İç içe işlem.
	 * @throws \RuntimeException İşlem açılamadı, bağlantı değişti ya da COMMIT başarısız.
	 * @throws \Throwable İş içinden gelen diğer hatalar (ROLLBACK sonrası yeniden atılır).
	 */
	private static function transact( callable $work, callable $taken, array $locks, array $calendars, ?callable $onHookError = null ) { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		global $wpdb;
		if ( self::$in_tx ) {
			throw new \LogicException( 'mhmtemzilo_nested_transaction' );
		}
		$suppress    = $wpdb->suppress_errors( true );
		self::$in_tx = true;
		$acquired    = array();
		try {
			// Kilitler bağlantıya özeldir: bağlantı değişirse (wpdb 2006 sonrası sessiz yeniden bağlanma) hem işlem hem
			// kilitler kaybolmuştur → COMMIT öncesi denetlenir.
			$conn = (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- işlem/adlandırılmış kilit denetimi; WordPress API'si yok.
			if ( '' === $conn ) {
				throw new \RuntimeException( 'mhmtemzilo_connection_lost' );
			}
			foreach ( $locks as $name ) {
				self::acquire( $name, self::lockTimeout() );
				$acquired[] = $name;
			}
			$calendars = array_unique( $calendars );
			sort( $calendars );
			$budget = $calendars ? self::lockTimeout() : 0;
			$since  = hrtime( true );
			foreach ( $calendars as $calendar ) {
				// Kalan süre yukarı yuvarlanır: ilk kilit tam süreyi bekler, toplam en çok bir saniye aşar.
				self::acquire( self::resourceLock( $calendar ), (int) ceil( max( 0, $budget - ( hrtime( true ) - $since ) / 1e9 ) ) );
				$acquired[]                = self::resourceLock( $calendar );
				self::$locked[ $calendar ] = true;
			}
			for ( $attempt = 1; ; $attempt++ ) {
				self::$pending = array();
				// İşlem açılamadıysa hiçbir yazma yapılmaz (aksi hâlde her ifade tek tek COMMIT'lenirdi).
				if ( false === $wpdb->query( 'START TRANSACTION' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- işlem/adlandırılmış kilit denetimi; WordPress API'si yok.
					throw new \RuntimeException( 'mhmtemzilo_transaction_start_failed' );
				}
				try {
					$result = $work();
					if ( (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' ) !== $conn ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- işlem/adlandırılmış kilit denetimi; WordPress API'si yok.
						throw new \RuntimeException( 'mhmtemzilo_connection_lost' );
					}
					if ( false === $wpdb->query( 'COMMIT' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- işlem/adlandırılmış kilit denetimi; WordPress API'si yok.
						throw new \RuntimeException( 'mhmtemzilo_commit_failed' );
					}
					break;
				} catch ( UnitConflict $c ) {
					// Sonucu denetlenir: başarısızsa yeniden deneme YOK (LockBusyException), bkz. rollback().
					self::rollback( $c );
					if ( 'retry' === self::errorKind( $c->errno, true ) ) {
						if ( $attempt < 2 ) {
							continue;
						}
						// Kilitlenme/kilit bekleme iki kez: karar verilemedi (409), "saat dolu" DEĞİL.
						throw new LockBusyException( self::ER_DEADLOCK === $c->errno ? 'innodb_deadlock' : 'innodb_lock_wait' );
					}
					$slots = $taken( $c->unit, $c->calendar );
					if ( ! $slots ) {
						throw new \RuntimeException( 'mhmtemzilo_unexpected_conflict' );
					}
					throw new SlotTakenException( $slots );
				} catch ( \Throwable $t ) {
					self::rollback( $t );
					throw $t;
				}
			}
		} finally {
			foreach ( array_reverse( $acquired ) as $name ) {
				$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- işlem/adlandırılmış kilit denetimi; WordPress API'si yok.
			}
			self::$locked = array();
			self::$in_tx  = false;
			$wpdb->suppress_errors( $suppress );
		}

		foreach ( self::takePending() as [ $hook, $args ] ) {
			try {
				do_action( $hook, ...$args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- kanca adları yukarıdaki sabit 'mhmtemzilo_reservation_*' dizgileri.
			} catch ( \Throwable $e ) {
				if ( null === $onHookError ) {
					throw $e;
				}
				$onHookError( $e );
			}
		}
		return $result;
	}

	/**
	 * Adlı kilidi alır. 1 = alındı; 0 (zaman aşımı), NULL ya da hata (ör. 3058 kullanıcı kilidi kilitlenmesi) = karar
	 * verilemedi → LockBusyException. Asla "boş" sayılmaz.
	 *
	 * @param string $name    Kilit adı (≤ 64 karakter).
	 * @param int    $timeout En çok bekleme (sn).
	 * @throws LockBusyException Alınamadı.
	 */
	private static function acquire( string $name, int $timeout ): void {
		global $wpdb;
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- işlem/adlandırılmış kilit denetimi; WordPress API'si yok.
		if ( '' !== $wpdb->last_error || '1' !== (string) $got ) {
			throw new LockBusyException( esc_html( $name ) );
		}
	}

	/**
	 * Adlı kilit bekleme süresi (sn).
	 */
	private static function lockTimeout(): int {
		/**
		 * Adlı kilit bekleme süresi (saniye, 0–60). Varsayılan 10 (spec §15.1). Takvim kilitleri bu süreyi paylaşır.
		 *
		 * @param int $seconds Saniye.
		 */
		return max( 0, min( 60, (int) apply_filters( 'mhmtemzilo_lock_timeout', self::LOCK_TIMEOUT ) ) );
	}

	/**
	 * Takvimin kilidi bu işlemde tutuluyor mu? Kilitlenecek takvimler kilitlerden önce okunur; o okumayla kilit arasında
	 * beliren satır başka takvimdeyse karar verilemez: yazılmaz, çağıran "yeniden dene" der.
	 *
	 * @param int $calendar Takvim.
	 * @throws LockBusyException Tutulmuyor.
	 */
	private static function assertLocked( int $calendar ): void {
		if ( ! isset( self::$locked[ $calendar ] ) ) {
			throw new LockBusyException( esc_html( self::resourceLock( $calendar ) ) );
		}
	}

	/**
	 * Alma/değiştirme kilitleri, sabit sırayla: oturum → IP → sipariş. Takvim kilitlerini `transact` ekler.
	 *
	 * @param array<string,mixed> $req Normalleştirilmiş istek.
	 * @return list<string>
	 */
	private static function claimLocks( array $req ): array {
		$locks = array();
		if ( null !== $req['session_hash'] ) {
			$locks[] = self::lockName( 'mhmtemzilo_sess_' . $req['session_hash'] );
		}
		if ( null !== $req['ip_hash'] ) {
			$locks[] = self::lockName( 'mhmtemzilo_ip_' . $req['ip_hash'] );
		}
		if ( null !== $req['order_id'] ) {
			$locks[] = self::orderLock( (int) $req['order_id'] );
		}
		return $locks;
	}

	/**
	 * Takvim kilidinin adı (K1): birim ekleyen ya da sahibini değiştiren her yol, işlemden ÖNCE ve diğer
	 * kilitlerden SONRA alır; böylece farklı oturumlar aynı dilimde yarışamaz (çok koltuklu kapasite bunun üstüne kurulur).
	 *
	 * @param int $resourceId Takvim.
	 */
	private static function resourceLock( int $resourceId ): string {
		return self::lockName( 'mhmtemzilo_res_' . $resourceId );
	}

	/**
	 * Sipariş kilidinin adı.
	 *
	 * @param int $orderId Sipariş.
	 */
	private static function orderLock( int $orderId ): string {
		return self::lockName( 'mhmtemzilo_order_' . $orderId );
	}

	/**
	 * Adlı kilit ad alanı MySQL SUNUCUSU genelidir: aynı sunucudaki başka sitelerle çakışmasın diye tablo önekiyle
	 * başlar. 64 karakteri aşarsa (uzun önek) önekli ad özetlenir.
	 *
	 * @param string $base `mhmtemzilo_order_42` gibi.
	 */
	private static function lockName( string $base ): string {
		global $wpdb;
		$name = $wpdb->prefix . $base;
		return strlen( $name ) <= 64 ? $name : 'mhmtemzilo_' . md5( $name );
	}

	/**
	 * İşlem içinde, oturum kilidi altında: oturumun diğer siparişlerini supersede eder, sonra kotayı denetler.
	 * Kota supersede'den SONRA sayılır: aynı oturumun yerini alan taslakları sayılmaz. Kota YALNIZ müşteri ödeme alımları
	 * içindir (`held` + sipariş var); siparişsiz (yönetici elle) ve `confirmed` alımlar muaftır.
	 *
	 * @param array<string,mixed> $req    Normalleştirilmiş istek.
	 * @param int                 $except Mevcut sipariş (0 = yok).
	 * @throws HoldQuotaException Kota aşıldı (işlem geri alınır).
	 */
	private static function sessionPhase( array $req, int $except ): void {
		global $wpdb;
		if ( null !== $req['session_hash'] ) {
			self::supersedeSessionRows( $req['session_hash'], $except );
		}
		if ( 'held' !== $req['status'] || null === $req['order_id'] ) {
			return;
		}
		$res = Schema::table( 'reservations' );
		$now = Clock::now()->format( self::FMT );
		// Oturumda her tür tutma birlikte sayılır. IP'de (ortak ağ: mobil operatör, ofis) havale ile diğerleri AYRI sayılır;
		// havale sınırı her alımda denetlenir: kart gibi alınıp sonradan havaleye dönen tutma (özel EFT) sınırı atlatamaz.
		$checks = array(
			array( 'session', 'session_hash', null, self::HOLD_QUOTA ),
			array( 'ip', 'ip_hash', true, self::TRANSFER_HOLDS_PER_IP ),
		);
		if ( 'awaiting_transfer' !== $req['payment_state'] ) {
			$checks[] = array( 'ip', 'ip_hash', false, self::HOLD_QUOTA );
		}
		foreach ( $checks as [ $scope, $col, $transfer, $max ] ) {
			if ( null === $req[ $col ] ) {
				continue;
			}
			// Düz okuma (boşluk kilidi yok): oturum/IP adlı kilidi altındayız, anlık görüntü kilitten sonra başladı.
			// Süresi geçmiş tutma (süpürücü geç kalmış) sayılmaz.
			$n = (int) self::scalar(
				$wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
					$wpdb->prepare(
						"SELECT COUNT(DISTINCT order_id) FROM %i WHERE %i = %s AND status = 'held' AND order_id <> %d AND (hold_expires_at IS NULL OR hold_expires_at > %s) AND (%d = 1 OR (payment_state = 'awaiting_transfer') = %d)",
						$res,
						$col,
						$req[ $col ],
						$except,
						$now,
						null === $transfer ? 1 : 0,
						$transfer ? 1 : 0
					)
				)
			);
			if ( $n >= $max ) {
				throw new HoldQuotaException( esc_html( $scope ), (int) $n );
			}
		}
	}

	/**
	 * İşlem içinde: oturumun `$except` dışındaki siparişlerindeki kart taslağı (held|expired + pending) satırları kilitler ve
	 * supersede eder.
	 *
	 * @param string $hash   Oturum özeti.
	 * @param int    $except Korunacak sipariş.
	 * @return int Satır sayısı.
	 */
	private static function supersedeSessionRows( string $hash, int $except ): int {
		global $wpdb;
		$res    = Schema::table( 'reservations' );
		$ids    = self::ids(
			$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
				$wpdb->prepare(
					"SELECT id FROM %i WHERE session_hash = %s AND FIND_IN_SET(status, %s) AND payment_state = 'pending' AND (order_id IS NULL OR order_id <> %d) ORDER BY id ASC",
					$res,
					$hash,
					implode( ',', self::SESSION_SUPERSEDABLE ),
					$except
				)
			)
		);
		$locked = self::lockIds( $ids, static fn( Reservation $r ): bool => in_array( $r->status, self::SESSION_SUPERSEDABLE, true ) && 'pending' === $r->paymentState );
		foreach ( $locked as $r ) {
			self::deleteUnits( $r->id );
			self::writeStatus(
				$r,
				'superseded',
				null,
				self::ctx(
					array(
						'notify' => false,
						'reason' => 'session',
					),
					$r->orderId
				),
				'replace'
			);
		}
		return count( $locked );
	}

	/**
	 * İşlem DIŞINDA (yalnız çakışma iletisi için): supersede edilecek oturum satırları.
	 *
	 * @param array<string,mixed> $req    Normalleştirilmiş istek.
	 * @param int                 $except Korunacak sipariş.
	 * @return list<int>
	 */
	private static function sessionRowIds( array $req, int $except ): array {
		global $wpdb;
		if ( null === $req['session_hash'] ) {
			return array();
		}
		$res = Schema::table( 'reservations' );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE session_hash = %s AND FIND_IN_SET(status, %s) AND payment_state = 'pending' AND (order_id IS NULL OR order_id <> %d)", $res, $req['session_hash'], implode( ',', self::SESSION_SUPERSEDABLE ), $except ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Kilitli etkin satırlar istekle birebir aynı mı (yeniden kullanım şartı): aynı sayı, ürün/varyasyon, dilim, durum ve
	 * ödeme durumu; hedef `held` ise her satırın süresi geçmemiş olmalı (geçmişse takım yeniden alınır). Ana ödeme yolunda
	 * satırların takvimi hâlâ adaylarda olmalı: müşteri seçimini değiştirdiyse yeni alma gerekir.
	 *
	 * @param list<Reservation>   $active Kilitli etkin satırlar (başlangıca göre artan).
	 * @param array<string,mixed> $req    Normalleştirilmiş istek.
	 * @param list<int>|null      $among  Adaylar (null = takvime bakılmaz: order-pay).
	 */
	private static function reusable( array $active, array $req, ?array $among ): bool { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		if ( ! $active || count( $active ) !== count( $req['slots'] ) ) {
			return false;
		}
		$now = Clock::now();
		foreach ( $active as $i => $r ) {
			if ( $r->productId !== $req['product_id'] || $r->variationId !== $req['variation_id']
				|| $r->startsAt->getTimestamp() !== $req['slots'][ $i ]->getTimestamp()
				|| $r->status !== $req['status'] || $r->paymentState !== $req['payment_state']
				|| ( null !== $among && ! in_array( $r->resourceId, $among, true ) ) ) {
				return false;
			}
			if ( 'held' === $r->status && ( null === $r->holdExpiresAt || $r->holdExpiresAt <= $now ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Siparişin son alma kuşağında iptal edilmiş satır var mı (kilitli satırlar üzerinden). Kuşak = aynı alma işleminde
	 * yazılan satırlar: `insertClaim` hepsine aynı `created_at`'i yazar; son kuşak en büyük `created_at`'li satırlardır.
	 * Eski kuşaktaki iptal (sonradan ana ödeme yolundan yeniden verilmiş sipariş) engel değildir.
	 *
	 * @param list<Reservation> $rows Siparişin kilitli satırları.
	 */
	private static function latestGenerationCancelled( array $rows ): bool { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$latest = null;
		foreach ( $rows as $r ) {
			$latest = null === $latest || $r->createdAt > $latest ? $r->createdAt : $latest;
		}
		foreach ( $rows as $r ) {
			if ( 'cancelled' === $r->status && $r->createdAt == $latest ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- DateTimeImmutable değer karşılaştırması.
				return true;
			}
		}
		return false;
	}

	/**
	 * İşlem içinde: yeniden kullanılan `held` takımın bitişini yeniler ve `mhmtemzilo_hold_refreshed`ı COMMIT sonrasına
	 * kuyruğa alır. Hedef `held` değilse ya da bitiş yoksa hiçbir şey yapmaz.
	 *
	 * @param int                     $orderId   Sipariş.
	 * @param list<Reservation>       $active    Kilitli satırlar.
	 * @param string                  $status    Hedef durum.
	 * @param \DateTimeImmutable|null $expiresAt Yeni bitiş.
	 */
	private static function refreshLocked( int $orderId, array $active, string $status, ?\DateTimeImmutable $expiresAt ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		if ( 'held' !== $status || null === $expiresAt ) {
			return;
		}
		self::writeHold( $active, $expiresAt );
		/**
		 * Aynı siparişin tutması yenilendi (COMMIT sonrası; süre dolumu işleri yeniden kurulur, Task 10).
		 *
		 * @param int                $orderId   Sipariş.
		 * @param \DateTimeImmutable $expiresAt Yeni bitiş (UTC).
		 * @param list<int>          $ids       Rezervasyonlar.
		 */
		self::$pending[] = array( 'mhmtemzilo_hold_refreshed', array( $orderId, $expiresAt, array_map( static fn( Reservation $r ): int => $r->id, $active ) ) );
	}

	/**
	 * İşlem içinde, yeniden kullanım dalı (#7): satırın cevap kopyası istekten farklıysa güncellenir. Müşteri kart hatasından
	 * sonra cevabını düzeltip aynı saatlerle yeniden gönderince sipariş metası ile randevu satırı aynı kalır. Şema göçü
	 * bitmediyse (`columnsReady()` false) hiçbir şey yapmaz.
	 *
	 * @param list<Reservation>           $active  Kilitli etkin satırlar.
	 * @param array<array-key,mixed>|null $answers İstekteki kopya (null = yok).
	 */
	private static function writeAnswers( array $active, ?array $answers ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		global $wpdb;
		if ( ! Schema::columnsReady() ) {
			return;
		}
		$want = self::encodeAnswers( $answers );
		foreach ( $active as $r ) {
			if ( self::encodeAnswers( $r->answers ) === $want ) {
				continue;
			}
			self::guard(
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
					Schema::table( 'reservations' ),
					array( 'answers' => $want ),
					array( 'id' => $r->id ),
					array( '%s' ),
					array( '%d' )
				)
			);
		}
	}

	/**
	 * Cevap kopyasının sütun biçimi: `AnswerValidator::encode` ile aynı bayrak (JSON_UNESCAPED_UNICODE); boşsa NULL.
	 *
	 * @param array<array-key,mixed>|null $answers Kopya.
	 */
	private static function encodeAnswers( ?array $answers ): ?string {
		if ( ! $answers ) {
			return null;
		}
		$json = wp_json_encode( $answers, JSON_UNESCAPED_UNICODE );
		return is_string( $json ) && '' !== $json ? $json : null; // Başarısız kodlama boş dizge değil NULL yazar.
	}

	/**
	 * İşlem içinde kilitli satırların tutma bitişini yazar.
	 *
	 * @param list<Reservation>  $rows      Kilitli satırlar.
	 * @param \DateTimeImmutable $expiresAt Yeni bitiş.
	 */
	private static function writeHold( array $rows, \DateTimeImmutable $expiresAt ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		global $wpdb;
		$until = $expiresAt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::FMT );
		$now   = Clock::now()->format( self::FMT );
		foreach ( $rows as $r ) {
			self::guard(
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
					Schema::table( 'reservations' ),
					array(
						'hold_expires_at' => $until,
						'updated_at'      => $now,
					),
					array( 'id' => $r->id ),
					array( '%s', '%s' ),
					array( '%d' )
				)
			);
		}
	}

	/**
	 * ROLLBACK ve sonucunun denetimi (spec §15.5). Başarısızsa işlemin durumu BİLİNMİYOR: bağlantıda yarım bir deneme
	 * açık kalmış olabilir ve sonraki herhangi bir START TRANSACTION onu örtük COMMIT eder. Bu yüzden yeniden denenmez;
	 * bağlantı atılıp yeniden kurulur (sunucu açık işlemi geri alır, adlı kilitler de bırakılır), olay günlüğe yazılır
	 * ve LockBusyException (409, "karar verilemedi") atılır.
	 *
	 * @param \Throwable $cause ROLLBACK'e yol açan hata (günlük için).
	 * @throws LockBusyException ROLLBACK başarısız.
	 */
	private static function rollback( \Throwable $cause ): void {
		global $wpdb;
		self::$pending = array();
		if ( false !== $wpdb->query( 'ROLLBACK' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- işlem/adlandırılmış kilit denetimi; WordPress API'si yok.
			return;
		}
		$error = (string) $wpdb->last_error;
		$wpdb->close();
		$reconnected = $wpdb->db_connect( false );
		$message     = sprintf( 'temzilo rollback failed after %s: %s; connection discarded (reconnect %s)', $cause->getMessage(), $error, $reconnected ? 'ok' : 'failed' );
		// WooCommerce zorunlu bağımlılıktır (`Requires Plugins`); günlük WooCommerce > Durum > Günlükler, kaynak `mhm-temzilo`.
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( $message, array( 'source' => 'mhm-temzilo' ) );
		}
		throw new LockBusyException( 'mhmtemzilo_rollback_failed' );
	}

	/**
	 * Çağıranın beklentisi kilitli (yeniden okunmuş) satırla tutuyor mu.
	 *
	 * @param Reservation         $r   Kilitli satır.
	 * @param array<string,mixed> $ctx expect_status, expect_sequence, expect_hold_expires_at.
	 */
	private static function expected( Reservation $r, array $ctx ): bool {
		if ( isset( $ctx['expect_status'] ) && ! in_array( $r->status, (array) $ctx['expect_status'], true ) ) {
			return false;
		}
		if ( isset( $ctx['expect_sequence'] ) && (int) $ctx['expect_sequence'] !== $r->sequence ) {
			return false;
		}
		if ( array_key_exists( 'expect_hold_expires_at', $ctx ) ) {
			$want = $ctx['expect_hold_expires_at'];
			$want = $want instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface( $want )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::FMT ) : null;
			if ( $want !== $r->holdExpiresAt?->format( self::FMT ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Kuyruktaki olayları alır ve kuyruğu boşaltır.
	 *
	 * @return list<array{0:string,1:list<mixed>}>
	 */
	private static function takePending(): array {
		$events        = self::$pending;
		self::$pending = array();
		return $events;
	}

	/**
	 * Her aday her dilimi sunuyor (çalışma saatini çağıran denetlemiştir: yönetici).
	 *
	 * @param array<string,mixed> $req Normalleştirilmiş istek.
	 * @return array<int,list<int>> Takvim → sunduğu dilimlerin sıra numaraları.
	 */
	private static function offeredByAll( array $req ): array {
		return array_fill_keys( $req['calendars'], array_keys( $req['slots'] ) );
	}

	/**
	 * Yeni almanın denenecek yerleşimleri: bütün dilimleri sunan her aday için hepsi o takvimde, adayların sırasıyla.
	 *
	 * @param array<string,mixed>  $req    Normalleştirilmiş istek.
	 * @param array<int,list<int>> $offers Takvim → sunduğu dilimlerin sıra numaraları.
	 * @return list<list<int>> Dilim başına takvim listeleri.
	 */
	private static function uniform( array $req, array $offers ): array {
		$count = count( $req['slots'] );
		$out   = array();
		foreach ( $req['calendars'] as $calendar ) {
			if ( count( $offers[ $calendar ] ?? array() ) === $count ) {
				$out[] = array_fill( 0, $count, $calendar );
			}
		}
		return $out;
	}

	/**
	 * İşlem içinde, takvim kilitleri altında: verilen yerleşimlerden her dilimi kabul eden (SeatPolicy, sonra `isBusy`) İLKİ, dilim
	 * başına koltuk ve damgalanacak kapasiteyle. Ürün kapasitesi bu yazmada BİR kez okunur (D4). Hiçbiri kabul etmezse hiçbir şey yazılmadan:
	 * her dilim onu sunan bir takvimde tek başına boşsa NotTogetherException; değilse SlotTakenException, en az reddi olan
	 * yerleşimin dolu dilimleriyle (denenecek yerleşim yoksa hiçbir takvimde boş olmayanlarla).
	 *
	 * @param array<string,mixed>  $req         Normalleştirilmiş istek.
	 * @param list<list<int>>      $assignments Denenecek yerleşimler: dilim başına takvim.
	 * @param array<int,list<int>> $offers      Takvim → sunduğu dilimlerin sıra numaraları.
	 * @param int|null             $sameOrderId Aynı işlemde satırları yerine yenisi yazılan sipariş (K5; null = yeni alma).
	 * @param int|null             $carry       Yeniden eklemede taşınan kapasite (K4; null = yeni katılım, etkin kapasite damgalanır).
	 * @param list<Reservation>    $own         Siparişin kilitli satırları: hâlâ tuttukları saat meşgul mü diye sorulmaz.
	 * @param list<int>            $exclude     Soranın kendi randevuları (siparişin satırları, oturumun yerine geçilecek taslakları).
	 * @return array{assignment:list<int>,plan:list<array{seat:int,capacity:int}>} Dilim sırasıyla.
	 * @throws SlotTakenException Bir ya da daha çok dilim dolu.
	 * @throws NotTogetherException Dilimler tek tek boş, birlikte değil.
	 */
	private static function planClaim( array $req, array $assignments, array $offers, ?int $sameOrderId, ?int $carry, array $own, array $exclude ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$current = Capacity::forProduct( $req['product_id'] );
		// Tek takvimlik yerleşimlerin hepsinde dilimlerin süresi aynıdır; satır satır yerleşim zaten tektir.
		$spans = Units::runs( $req['slots'], $req['duration'], $req['buffer'], $assignments[0] ?? array_fill( 0, count( $req['slots'] ), 0 ) );
		// Kilitlerden sonra yeniden okunan satırlar da soranındır.
		$exclude = array_merge( $exclude, array_map( static fn( Reservation $r ): int => $r->id, $own ) );
		$known   = array();
		$place   = static function ( int $i, int $calendar ) use ( $req, $spans, $current, $sameOrderId, $carry, $own, $exclude, &$known ): ?array {
			$key = $i . '|' . $calendar;
			if ( ! array_key_exists( $key, $known ) ) {
				self::assertLocked( $calendar ); // Ret de kilit altında görülen doluluktan gelir.
				try {
					$p             = SeatPolicy::place( $calendar, $req['product_id'], $req['slots'][ $i ], $spans[ $i ], $carry ?? $current, null, $sameOrderId, $current );
					$known[ $key ] = array(
						'seat'     => $p['seat'],
						'capacity' => null !== $carry && ! $p['exempt'] ? $carry : $p['stamp'],
					);
				} catch ( SlotTakenException $e ) {
					$known[ $key ] = null;
				}
				if ( null !== $known[ $key ] && self::isBusy( $req['product_id'], $calendar, $req['slots'][ $i ], $spans[ $i ], $req['purpose'], $own, $exclude ) ) {
					$known[ $key ] = null;
				}
			}
			return $known[ $key ];
		};
		$least   = null;
		foreach ( $assignments as $assignment ) {
			$plan    = array();
			$refused = array();
			foreach ( $assignment as $i => $calendar ) {
				$seat = $place( $i, $calendar );
				if ( null === $seat ) {
					$refused[] = $req['slots'][ $i ];
				} else {
					$plan[] = $seat;
				}
			}
			if ( ! $refused ) {
				return array(
					'assignment' => $assignment,
					'plan'       => $plan,
				);
			}
			$least = null === $least || count( $refused ) < count( $least ) ? $refused : $least;
		}
		$nowhere = array();
		foreach ( $req['slots'] as $i => $slot ) {
			foreach ( $offers as $calendar => $positions ) {
				if ( in_array( $i, $positions, true ) && null !== $place( $i, $calendar ) ) {
					continue 2;
				}
			}
			$nowhere[] = $slot;
		}
		if ( ! $nowhere ) {
			throw new NotTogetherException();
		}
		// İleti sabit kod (`mhmtemzilo_slot_taken`); taşınan veri DateTimeImmutable listesidir, metin değil.
		$taken = new SlotTakenException( $least ?? $nowhere );
		throw $taken;
	}

	/**
	 * İşlem içinde, takvim kilidi altında, yeri olan YENİ bir başlangıç için: takvim başka yerde meşgul mü (`BusyTimes`)? Soranın o
	 * takvimde zaten tuttuğu saat sorulmaz. Geç ödeme (`reclaim`) bunu hiç çağırmaz: ödenmiş randevu meşgul saat yüzünden
	 * reddedilmez.
	 *
	 * @param int                      $productId Ebeveyn ürün.
	 * @param int                      $calendar  Takvim.
	 * @param \DateTimeImmutable       $start     Başlangıç (UTC).
	 * @param list<\DateTimeImmutable> $units     Yazılacak birimler (süre + randevunun taşıyacağı mola).
	 * @param string                   $purpose   customer|admin.
	 * @param list<Reservation>        $own       Soranın kilitli satırları.
	 * @param list<int>                $exclude   Süzgece bildirilen, soranın kendi randevuları.
	 */
	private static function isBusy( int $productId, int $calendar, \DateTimeImmutable $start, array $units, string $purpose, array $own, array $exclude ): bool { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		if ( ! BusyTimes::known() ) {
			return false;
		}
		self::assertLocked( $calendar );
		foreach ( $own as $r ) {
			if ( BusyTimes::holds( $r, $start, $calendar ) ) {
				return false;
			}
		}
		$end = $start->modify( '+' . ( count( $units ) * Rules::STEP ) . ' minutes' );
		return BusyTimes::load( $productId, $calendar, $start, $end, $purpose, $exclude )->hits( $start, $end );
	}

	/**
	 * Yeniden eklemede taşınan kapasite (K4 "asla yeniden damgalanmaz"): yerine yenisi yazılan satırların en küçüğü; satır
	 * yoksa null (yeni alma).
	 *
	 * @param list<Reservation> $rows Değiştirilen satırlar.
	 */
	private static function carried( array $rows ): ?int { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		return $rows ? min( array_map( static fn( Reservation $r ): int => $r->capacity, $rows ) ) : null;
	}

	/**
	 * İşlem içinde: verilen birimlerde kalan süresi geçmiş `held` tutmaları bırakır (hangi koltukta olursa olsun, K2).
	 * Seçilen koltuktaki tutma 1062 yolunda zaten bırakılmıştır; burada çok koltuklu birimin diğer koltukları kalır.
	 *
	 * @param int                      $resourceId Takvim.
	 * @param list<\DateTimeImmutable> $units      Birimler.
	 * @param list<int>                $except     Bırakılmayacak rezervasyonlar (yazan taraf).
	 */
	private static function sweepStale( int $resourceId, array $units, array $except ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$keys  = array_values( array_unique( array_map( static fn( \DateTimeImmutable $u ): string => $u->format( self::FMT ), $units ) ) );
		$now   = Clock::now()->getTimestamp();
		$stale = array();
		foreach ( Units::occupants( $keys, $resourceId ) as $row ) {
			if ( 'held' === $row['status'] && null !== $row['hold_expires_at'] && $row['hold_expires_at'] < $now && ! in_array( $row['reservation_id'], $except, true ) ) {
				$stale[ $row['reservation_id'] ] = true;
			}
		}
		$ids = array_keys( $stale );
		sort( $ids );
		foreach ( $ids as $owner ) {
			self::expireIfStale( $owner, 0 );
		}
	}

	/**
	 * `sweepStale`, birden çok takvimde.
	 *
	 * @param array<int,list<\DateTimeImmutable>> $units  Takvim → birimler.
	 * @param list<int>                           $except Bırakılmayacak rezervasyonlar.
	 */
	private static function sweepAll( array $units, array $except ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		ksort( $units );
		foreach ( $units as $calendar => $list ) {
			self::sweepStale( $calendar, $list, $except );
		}
	}

	/**
	 * Birimleri dilimden bağımsız, küresel artan sırayla (takvim, birim) ekler: kilitlenme önlemi.
	 *
	 * @param list<array{0:int,1:\DateTimeImmutable,2:int,3:int}> $units Takvim, birim, rezervasyon, koltuk.
	 */
	private static function insertSorted( array $units ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		usort( $units, static fn( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );
		foreach ( $units as [ $calendar, $u, $id, $seat ] ) {
			self::insertUnits( $calendar, $id, array( $u ), $seat );
		}
	}

	/**
	 * İşlem içinde: rezervasyon satırlarını, sonra TÜM birimleri artan sırayla yazar.
	 *
	 * @param array<string,mixed>                                                 $req    Normalleştirilmiş istek.
	 * @param array{assignment:list<int>,plan:list<array{seat:int,capacity:int}>} $placed Kabul (`planClaim`): dilim başına takvim, koltuk, kapasite.
	 * @return list<int>
	 */
	private static function insertClaim( array $req, array $placed ): array {
		global $wpdb;
		$plan     = $placed['plan'];
		$now      = Clock::now()->format( self::FMT );
		$res      = Schema::table( 'reservations' );
		$ids      = array();
		$units    = array();
		$swept    = array();
		$customer = $req['customer'];
		$spans    = Units::runs( $req['slots'], $req['duration'], $req['buffer'], $placed['assignment'] );
		// Şema v5 sütunu yalnız göç bittiyse yazılır; aksi hâlde 1.2.1 sütun kümesi (spec §3.0.1).
		$answers = Schema::columnsReady() ? array( 'answers' => self::encodeAnswers( $req['answers'] ) ) : array();
		foreach ( $req['slots'] as $i => $slot ) {
			$calendar = $placed['assignment'][ $i ];
			self::guard(
				$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
					$res,
					array(
						'resource_id'      => $calendar,
						'product_id'       => $req['product_id'],
						'variation_id'     => $req['variation_id'],
						'order_id'         => $req['order_id'],
						'order_item_id'    => $req['order_item_id'],
						'starts_at'        => $slot->format( self::FMT ),
						'ends_at'          => $slot->modify( '+' . $req['duration'] . ' minutes' )->format( self::FMT ),
						'status'           => $req['status'],
						'payment_state'    => $req['payment_state'],
						'hold_expires_at'  => $req['hold_expires_at'] ? $req['hold_expires_at']->format( self::FMT ) : null,
						'customer_name'    => $customer['name'],
						'customer_email'   => $customer['email'],
						'customer_phone'   => $customer['phone'],
						'location_text'    => $req['location'],
						'reschedule_count' => 0,
						'token'            => bin2hex( random_bytes( 16 ) ),
						'sequence'         => 0,
						'created_at'       => $now,
						'updated_at'       => $now,
						'product_name'     => $req['product_name'],
						'session_hash'     => $req['session_hash'],
						'ip_hash'          => $req['ip_hash'],
						'capacity'         => $plan[ $i ]['capacity'],
					) + $answers,
					array_merge(
						array( '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d' ),
						$answers ? array( '%s' ) : array()
					)
				)
			);
			$id    = (int) $wpdb->insert_id;
			$ids[] = $id;
			foreach ( $spans[ $i ] as $u ) {
				$units[]              = array( $calendar, $u, $id, $plan[ $i ]['seat'] );
				$swept[ $calendar ][] = $u;
			}
			self::logEvent(
				$id,
				'status',
				array(
					'from'   => '',
					'to'     => $req['status'],
					'notify' => $req['notify'], // Müşteri bildirimi tercihi kalıcı (Task 11 I2): hatırlatma/saat değişimi/iptal buna uyar.
				) + ( '' === $req['import'] ? array() : array(
					'import' => $req['import'],
					'line'   => $req['line'],
				) )
			);
			if ( $req['quiet'] ) {
				// Olayın `quiet` işareti onayı o an durdurur; bu kalıcı işaret (döngü başına) sonraki geçişlerde.
				self::logEvent(
					$id,
					'mailed_confirmed',
					array(
						'sequence' => 0,
						'quiet'    => true,
					)
				);
			}
			self::$pending[] = array( 'mhmtemzilo_reservation_status', array( $id, '', $req['status'], self::ctx( array( 'notify' => $req['notify'] ), $req['order_id'], 'claim' ) + ( $req['quiet'] ? array( 'quiet' => true ) : array() ) ) );
			self::queueSaved( $id, 'claim' );
		}

		self::insertSorted( $units );
		self::sweepAll( $swept, $ids );
		return $ids;
	}

	/**
	 * Birimleri artan sırayla, kabulün (SeatPolicy) seçtiği koltukta ekler. 1062 artık "o koltuk dolu" demektir (K2): sahibi
	 * süresi geçmiş bir `held` tutma ise (süpürücü geç kalmış) o tutma aynı işlemde `expired` yapılır ve ekleme BİR kez
	 * yinelenir (tembel süre dolumu); aksi hâlde UnitConflict.
	 *
	 * @param int                      $resourceId Kaynak.
	 * @param int                      $id         Rezervasyon.
	 * @param list<\DateTimeImmutable> $units      Birimler (artan).
	 * @param int                      $seat       Koltuk (kabulün seçtiği; kapasite 1'de hep 1).
	 * @throws UnitConflict Çakışma ya da kilitlenme.
	 * @throws LockBusyException Takvimin kilidi tutulmuyor.
	 */
	private static function insertUnits( int $resourceId, int $id, array $units, int $seat = 1 ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		self::assertLocked( $resourceId );
		foreach ( $units as $u ) {
			$unit = $u->format( self::FMT );
			$ok   = self::insertUnit( $resourceId, $id, $unit, $seat );
			if ( false === $ok && self::ER_DUP === self::lastErrorCode() ) {
				if ( ! self::lazyExpire( $resourceId, $unit, $seat, $id ) ) {
					throw new UnitConflict( (int) self::ER_DUP, esc_html( $unit ), (int) $resourceId );
				}
				$ok = self::insertUnit( $resourceId, $id, $unit, $seat );
			}
			self::guard( $ok, array( $resourceId, $unit ) );
		}
	}

	/**
	 * Tek birim ekler.
	 *
	 * @param int    $resourceId Kaynak.
	 * @param int    $id         Rezervasyon.
	 * @param string $unit       Birim (Y-m-d H:i:s).
	 * @param int    $seat       Koltuk.
	 * @return int|false
	 */
	private static function insertUnit( int $resourceId, int $id, string $unit, int $seat ) {
		global $wpdb;
		return $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
			Schema::table( 'occupancy' ),
			array(
				'resource_id'    => $resourceId,
				'unit_start'     => $unit,
				'seat'           => $seat,
				'reservation_id' => $id,
			),
			array( '%d', '%s', '%d', '%d' )
		);
	}

	/**
	 * Tembel süre dolumu: çakışan (birim, koltuk) sahibini kilitler; süresi geçmiş `held` ise birimlerini siler ve `expired`
	 * yazar (olay reason=lazy_expired, COMMIT sonrası). Koltuk hangisi olursa olsun (K2).
	 *
	 * @param int    $resourceId Kaynak.
	 * @param string $unit       Çakışan birim.
	 * @param int    $seat       Çakışan koltuk.
	 * @param int    $claimant   Birimi isteyen rezervasyon (kendisi bırakılmaz).
	 * @return bool Birim boşaltıldı mı (yeniden eklenebilir).
	 */
	private static function lazyExpire( int $resourceId, string $unit, int $seat, int $claimant ): bool {
		global $wpdb;
		$occ = Schema::table( 'occupancy' );
		// Sahip önce DÜZ okunur, sonra rezervasyon satırı kilitlenir: geçişlerle aynı sıra (reservations → occupancy).
		$owner = self::scalar( $wpdb->get_var( $wpdb->prepare( 'SELECT reservation_id FROM %i WHERE resource_id = %d AND unit_start = %s AND seat = %d', $occ, $resourceId, $unit, $seat ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		if ( null === $owner ) {
			// Birim anlık görüntüden sonra COMMIT'lenmiş: var olan kaydı kilitli okumayla (kayıt kilidi) al.
			$owner = self::scalar( $wpdb->get_var( $wpdb->prepare( 'SELECT reservation_id FROM %i WHERE resource_id = %d AND unit_start = %s AND seat = %d FOR UPDATE', $occ, $resourceId, $unit, $seat ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		}
		if ( null === $owner ) {
			return true; // Bu arada boşaldı: bir kez daha dene.
		}
		return self::expireIfStale( (int) $owner, $claimant );
	}

	/**
	 * Rezervasyonu kilitler; süresi geçmiş `held` ise (ve isteyen kendisi değilse) birimlerini siler, `expired` yazar.
	 *
	 * @param int $owner    Rezervasyon.
	 * @param int $claimant İsteyen rezervasyon (0 = yok).
	 * @return bool Bırakıldı mı.
	 */
	private static function expireIfStale( int $owner, int $claimant ): bool {
		$r = self::lockById( $owner );
		if ( null === $r || $r->id === $claimant || 'held' !== $r->status || null === $r->holdExpiresAt || $r->holdExpiresAt >= Clock::now() ) {
			return false;
		}
		self::deleteUnits( $r->id );
		self::writeStatus( $r, 'expired', null, self::ctx( array( 'reason' => 'lazy_expired' ), $r->orderId ) );
		return true;
	}

	/**
	 * Az önce başarısız olan sorgunun MySQL hata kodu: `SHOW ERRORS` satırının sayısal `Code` alanı (1062/1213/1205 ayrımı,
	 * spec §6.3). Başarısız yazmadan hemen sonra, başka hiçbir `wpdb` çağrısından ÖNCE çağrılır. Hata metni okunmaz
	 * (sunucu diline bağlı).
	 *
	 * Sunucu hatası yoksa (`last_error` boş: ör. wpdb sorguyu hiç göndermedi) 0 döner: MariaDB'de tablo kullanmayan başarılı
	 * ifadeler tanı alanını silmez, bayat kod sınıflamaya sızmasın. Başarılı `SHOW ERRORS` wpdb'nin `last_error`'ını
	 * sıfırlar; çağıranın hata iletisi için geri yazılır. Deneme: dev deposu `docs/qa/temzilo-1.2.0/show-errors-denemesi.md`.
	 *
	 * @internal Testler için açık; depo dışında kullanılmaz.
	 * @return int Hata kodu; yoksa 0.
	 */
	public static function lastErrorCode(): int {
		global $wpdb;
		$error = (string) $wpdb->last_error;
		if ( '' === $error ) {
			return 0;
		}
		// Yalnız `SHOW ERRORS`'a dayanır (wpdb kod API'si sunmaz). `max_error_count = 0` (varsayılan DEĞİL; varsayılan 1024/64)
		// ise satır gelmez → 0 → `error`: çakışma/kilitlenme 500 olur ama asla yanlış "dolu" ya da sonsuz yeniden deneme olmaz.
		// Yukarıdaki `last_error` koşulu MariaDB'nin bayat tanı alanına karşıdır (tablosuz başarılı ifade onu silmez).
		$row              = $wpdb->get_row( 'SHOW ERRORS' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tanı ifadesi; wpdb hata kodu API'si sunmaz.
		$wpdb->last_error = $error;
		return is_object( $row ) && isset( $row->Code ) ? (int) $row->Code : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- sunucunun sütun adı.
	}

	/**
	 * Rezervasyonun birimlerini siler.
	 *
	 * @param int $id Rezervasyon.
	 */
	private static function deleteUnits( int $id ): void {
		global $wpdb;
		self::guard( $wpdb->delete( Schema::table( 'occupancy' ), array( 'reservation_id' => $id ), array( '%d' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
	}

	/**
	 * İşlem içinde durum yazar, geçmişe ekler ve olayı kuyruğa alır (durum aynıysa olay yok).
	 *
	 * @param Reservation                                    $r            Kilitli satır.
	 * @param string                                         $status       Yeni durum.
	 * @param string|null                                    $paymentState Yeni ödeme durumu (null = değişmez).
	 * @param array{notify:bool,reason:string,order_id:?int} $ctx          Olay bağlamı.
	 * @param string|null                                    $saved        `mhmtemzilo_after_booking_saved` bağlamı (null = çağıran kendisi kuyruğa alır).
	 */
	private static function writeStatus( Reservation $r, string $status, ?string $paymentState, array $ctx, ?string $saved = 'status' ): void {
		global $wpdb;
		$data = array(
			'status'     => $status,
			'updated_at' => Clock::now()->format( self::FMT ),
		);
		if ( null !== $paymentState ) {
			$data['payment_state'] = $paymentState;
		}
		if ( 'held' !== $status ) {
			$data['hold_expires_at'] = null;
		}
		self::guard( $wpdb->update( Schema::table( 'reservations' ), $data, array( 'id' => $r->id ), null, array( '%d' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
		if ( $r->status === $status ) {
			self::queueSaved( $r->id, $saved );
			return;
		}
		if ( 'cancelled' === $status ) {
			// İptal `.ics`'in yeni sürümüdür (§15.11): bildirim olsun olmasın iptal işleminde artar (Codex final 4). İptal
			// e-postası ayrıca artırmaz; işaretini bu sürümle yazar.
			$res = Schema::table( 'reservations' );
			self::guard( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET sequence = sequence + 1 WHERE id = %d', $res, $r->id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablolarımıza yazma; WordPress API'si yok.
		}
		self::logEvent(
			$r->id,
			'status',
			array(
				'from'   => $r->status,
				'to'     => $status,
				'reason' => $ctx['reason'],
			)
		);
		self::$pending[] = array( 'mhmtemzilo_reservation_status', array( $r->id, $r->status, $status, $ctx ) );
		self::queueSaved( $r->id, $saved );
	}

	/**
	 * `mhmtemzilo_after_booking_saved` olayını kuyruğa alır; COMMIT'ten sonra tetiklenir, geri alma kuyruğu boşaltır.
	 *
	 * @param int         $id      Rezervasyon.
	 * @param string|null $context Bağlam (claim|replace|reschedule|reclaim|status); null = kuyruğa alma.
	 */
	private static function queueSaved( int $id, ?string $context ): void {
		if ( null !== $context ) {
			self::$pending[] = array( 'mhmtemzilo_after_booking_saved', array( $id, $context ) );
		}
	}

	/**
	 * İşlem içinde tek satırı kilitleyerek okur (SELECT … FOR UPDATE).
	 *
	 * @param int $id Rezervasyon.
	 */
	private static function lockById( int $id ): ?Reservation {
		global $wpdb;
		$res  = Schema::table( 'reservations' );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $res, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		return self::hydrateLocked( $rows )[0] ?? null;
	}

	/**
	 * İşlem içinde siparişin satırlarını kilitleyerek okur: durumu listede olan ($in) ya da olmayan (! $in).
	 *
	 * @param int          $orderId  Sipariş.
	 * @param list<string> $statuses Durumlar.
	 * @param bool         $in       true = listedekiler, false = listede olmayanlar.
	 * @return list<Reservation>
	 */
	private static function lockOrder( int $orderId, array $statuses, bool $in ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		global $wpdb;
		$res    = Schema::table( 'reservations' );
		$ids    = self::ids( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE order_id = %d ORDER BY id ASC', $res, $orderId ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
		$locked = self::lockIds( $ids, static fn( Reservation $r ): bool => in_array( $r->status, $statuses, true ) === $in );
		usort( $locked, static fn( Reservation $a, Reservation $b ): int => array( $a->startsAt, $a->id ) <=> array( $b->startsAt, $b->id ) );
		return $locked;
	}

	/**
	 * İşlem içinde DÜZ okumayla kimlik listesi (boşluk kilidi almaz).
	 *
	 * Sorgu çağıranda (`$wpdb->get_col( $wpdb->prepare( … ) )`) yazılır; bu yardımcı yalnız hata denetimi ve dönüşümdür.
	 *
	 * @param mixed $ids `get_col` sonucu.
	 * @return list<int>
	 */
	private static function ids( $ids ): array {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			self::guard( false );
		}
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Var olduğu bilinen satırları birincil anahtarla, artan kimlik sırasıyla kilitler (kayıt kilidi) ve kilit altında
	 * yeniden okunan durumu `$still` ile süzer (bu arada değişen satır atlanır).
	 *
	 * @param list<int>                  $ids   Kimlikler.
	 * @param callable(Reservation):bool $still Kilitli satır hâlâ uygun mu.
	 * @return list<Reservation>
	 */
	private static function lockIds( array $ids, callable $still ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		sort( $ids );
		$out = array();
		foreach ( $ids as $id ) {
			$r = self::lockById( $id );
			if ( null !== $r && $still( $r ) ) {
				$out[] = $r;
			}
		}
		return $out;
	}

	/**
	 * Kilitli okuma sonucunu denetler (1213/1205 → yeniden deneme) ve nesneye çevirir.
	 *
	 * @param mixed $rows get_results sonucu.
	 * @return list<Reservation>
	 */
	private static function hydrateLocked( $rows ): array {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			self::guard( false );
		}
		return self::hydrate( $rows );
	}

	/**
	 * İşlem içinde tek değer okur; sorgu hatası işlemi düşürür (1213/1205 → yeniden deneme).
	 *
	 * Sorgu çağıranda (`$wpdb->get_var( $wpdb->prepare( … ) )`) yazılır; bu yardımcı yalnız hata denetimi ve dönüşümdür.
	 *
	 * @param mixed $v `get_var` sonucu.
	 */
	private static function scalar( $v ): ?string {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			self::guard( false );
		}
		return null === $v ? null : (string) $v;
	}

	/**
	 * Yazma sonucunu denetler. false ise: 1213/1205 → UnitConflict; 1062 yalnız birim eklemesinde çakışmadır; diğerleri RuntimeException.
	 *
	 * @param int|bool                   $ok   wpdb sonucu.
	 * @param array{0:int,1:string}|null $unit Birim eklemesiyse takvim ve birim (Y-m-d H:i:s).
	 * @throws UnitConflict Çakışma ya da kilitlenme.
	 * @throws \RuntimeException Diğer veritabanı hataları.
	 */
	private static function guard( $ok, ?array $unit = null ): void {
		global $wpdb;
		if ( false !== $ok ) {
			return;
		}
		$errno = self::lastErrorCode();
		if ( 'error' !== self::errorKind( $errno, null !== $unit ) ) {
			throw new UnitConflict( (int) $errno, esc_html( $unit[1] ?? '' ), (int) ( $unit[0] ?? 0 ) );
		}
		throw new \RuntimeException( 'mhmtemzilo_db_error: ' . esc_html( $wpdb->last_error ) );
	}

	/**
	 * MySQL hata kodunun sınıfı: `retry` (1213 kilitlenme, 1205 kilit bekleme zaman aşımı → bir kez yeniden dene, sonra
	 * çakışma), `conflict` (1062, yalnız birim eklemesinde), `error` (diğer her şey → RuntimeException).
	 *
	 * @internal Testler için açık; depo dışında kullanılmaz.
	 * @param int  $errno      MySQL hata kodu.
	 * @param bool $unitInsert Hata bir occupancy birim eklemesinde mi.
	 * @return 'retry'|'conflict'|'error'
	 */
	public static function errorKind( int $errno, bool $unitInsert ): string {
		if ( self::ER_DEADLOCK === $errno || self::ER_LOCK_WAIT === $errno ) {
			return 'retry';
		}
		if ( self::ER_DUP === $errno && $unitInsert ) {
			return 'conflict';
		}
		return 'error';
	}

	/**
	 * ROLLBACK sonrası: istenen dilimlerden hangileri başka bir rezervasyonun birimine çarpıyor?
	 *
	 * @param array<string,mixed>                                                      $req      Normalleştirilmiş istek.
	 * @param array{assignment:list<int>,plan:list<array{seat:int,capacity:int}>}|null $placed   Denenen yerleşim (null = yerleşime gelinmedi).
	 * @param string                                                                   $unit     Çakışan birim ('' = bilinmiyor).
	 * @param int                                                                      $calendar Çakışan birimin takvimi.
	 * @param list<int>                                                                $exclude  Sahibi sayılmayan rezervasyonlar (ör. değiştirilecek kendi satırları).
	 * @return list<\DateTimeImmutable>
	 */
	private static function takenSlots( array $req, ?array $placed, string $unit, int $calendar, array $exclude ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		if ( null === $placed ) {
			return array(); // Birim çakışması yalnız yerleşimden sonra olur; çağıran bunu beklenmeyen çakışma sayar.
		}
		$spans = Units::runs( $req['slots'], $req['duration'], $req['buffer'], $placed['assignment'] );
		return self::takenFromSpans( array_map( null, $req['slots'], $spans, $placed['assignment'] ), $unit, $calendar, $exclude );
	}

	/**
	 * Dilimlerden, kendi takviminde başka bir rezervasyonun birimine çarpanlar. Kimse çarpmıyorsa (istek kendi içinde örtüşüyor ya da
	 * kilitlenme) hatalı birimi içeren dilim(ler), o da yoksa hepsi.
	 *
	 * @param list<array{0:\DateTimeImmutable,1:list<\DateTimeImmutable>,2:int}> $spans    Dilim, birimleri, takvimi.
	 * @param string                                                             $unit     Çakışan birim ('' = bilinmiyor).
	 * @param int                                                                $calendar Çakışan birimin takvimi.
	 * @param list<int>                                                          $exclude  Sahibi sayılmayan rezervasyonlar.
	 * @return list<\DateTimeImmutable>
	 */
	private static function takenFromSpans( array $spans, string $unit, int $calendar, array $exclude ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		global $wpdb;
		$keys = array();
		$all  = array();
		foreach ( $spans as $i => $span ) {
			$keys[ $i ]      = array_map( static fn( \DateTimeImmutable $u ): string => $u->format( self::FMT ), $span[1] );
			$all[ $span[2] ] = array_merge( $all[ $span[2] ] ?? array(), $keys[ $i ] );
		}
		$busy = array();
		foreach ( array_filter( $all ) as $on => $wanted ) {
			sort( $wanted );
			$occ  = Schema::table( 'occupancy' );
			$res  = Schema::table( 'reservations' );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT o.unit_start, o.reservation_id, r.capacity FROM %i o LEFT JOIN %i r ON r.id = o.reservation_id WHERE o.resource_id = %d AND o.unit_start >= %s AND o.unit_start <= %s', $occ, $res, $on, $wanted[0], $wanted[ count( $wanted ) - 1 ] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz; WordPress API'si yok, önbellek doluluk/kilit doğruluğunu bozar (taze okuma).
			$want = array_flip( $wanted );
			// Koltuk farkındalığı (K2): birim, diğer satırların sayısı onların en küçük kapasitesine ulaştıysa doludur (sahipsiz
			// satır kapasite 1 sayılır; kapasite 1'de tek satır yeter, 1.0.3 ile aynı).
			$count = array();
			$cap   = array();
			foreach ( (array) $rows as $row ) {
				$u = (string) $row['unit_start'];
				if ( isset( $want[ $u ] ) && ! in_array( (int) $row['reservation_id'], $exclude, true ) ) {
					$count[ $u ] = ( $count[ $u ] ?? 0 ) + 1;
					$cap[ $u ]   = min( $cap[ $u ] ?? Capacity::MAX, max( 1, (int) ( $row['capacity'] ?? 1 ) ) );
				}
			}
			foreach ( $count as $u => $n ) {
				if ( $n >= $cap[ $u ] ) {
					$busy[ $on ][ $u ] = true;
				}
			}
		}
		$out      = array();
		$fallback = array();
		foreach ( $spans as $i => $span ) {
			if ( array_intersect_key( array_flip( $keys[ $i ] ), $busy[ $span[2] ] ?? array() ) ) {
				$out[] = $span[0];
			}
			if ( $span[2] === $calendar && in_array( $unit, $keys[ $i ], true ) ) {
				$fallback[] = $span[0];
			}
		}
		if ( $out ) {
			return $out;
		}
		return $fallback ? $fallback : array_map( static fn( array $s ): \DateTimeImmutable => $s[0], $spans );
	}

	/**
	 * Oturum/IP özeti: null ya da '' → null; 32 küçük hex → kendisi; diğerleri reddedilir.
	 *
	 * @param mixed $v Değer.
	 * @throws \InvalidArgumentException Geçersiz özet.
	 */
	private static function hashOrNull( $v ): ?string {
		if ( null === $v || '' === $v ) {
			return null;
		}
		if ( ! is_string( $v ) || ! preg_match( '/^[0-9a-f]{32}$/', $v ) ) {
			throw new \InvalidArgumentException( 'mhmtemzilo_invalid_hash' );
		}
		return $v;
	}

	/**
	 * İsteği doğrular/normalleştirir: dilimler UTC'ye çevrilir ve artan sıralanır.
	 *
	 * @param array<string,mixed> $req Ham istek.
	 * @return array{calendars:list<int>,product_id:int,product_name:string,variation_id:int,order_id:?int,order_item_id:?int,slots:list<\DateTimeImmutable>,duration:int,buffer:int,status:string,payment_state:string,hold_expires_at:?\DateTimeImmutable,customer:array{name:string,email:string,phone:string},location:string,notify:bool,session_hash:?string,ip_hash:?string,answers:?array<string,mixed>,purpose:string,quiet:bool,import:string,line:int}
	 * @throws \InvalidArgumentException Geçersiz istek.
	 */
	private static function normalize( array $req ): array {
		$utc   = new \DateTimeZone( 'UTC' );
		$slots = array();
		foreach ( (array) ( $req['slots'] ?? array() ) as $s ) {
			if ( ! $s instanceof \DateTimeImmutable ) {
				throw new \InvalidArgumentException( 'mhmtemzilo_invalid_slot' );
			}
			$slots[] = $s->setTimezone( $utc );
		}
		usort( $slots, static fn( \DateTimeImmutable $a, \DateTimeImmutable $b ): int => $a <=> $b );
		$duration = (int) ( $req['duration'] ?? 0 );
		$buffer   = (int) ( $req['buffer'] ?? 0 );
		$status   = (string) ( $req['status'] ?? 'held' );
		if ( ! $slots || $duration <= 0 || $duration % Rules::STEP || $buffer < 0 || $buffer % Rules::STEP || ! in_array( $status, self::ACTIVE, true ) ) {
			throw new \InvalidArgumentException( 'mhmtemzilo_invalid_claim' );
		}
		// Varsayılan takvim yoktur: takvimini bilmeyen çağıran, yanlış takvime yazmasın diye reddedilir. Boş liste geçerlidir
		// (kimse hizmet edemiyor); ödenmiş ya da order-pay satırlarında listeye bakılmaz.
		$calendars = $req['calendars'] ?? null;
		if ( ! is_array( $calendars ) || ! array_is_list( $calendars ) || array_filter( $calendars, static fn( $c ): bool => ! is_int( $c ) || $c < 1 ) ) {
			throw new \InvalidArgumentException( 'mhmtemzilo_invalid_claim' );
		}
		$hold     = $req['hold_expires_at'] ?? null;
		$customer = (array) ( $req['customer'] ?? array() );
		return array(
			'calendars'       => $calendars,
			'product_id'      => (int) ( $req['product_id'] ?? 0 ),
			'product_name'    => mb_substr( (string) ( $req['product_name'] ?? '' ), 0, 255 ),
			'variation_id'    => (int) ( $req['variation_id'] ?? 0 ),
			'order_id'        => isset( $req['order_id'] ) ? (int) $req['order_id'] : null,
			'order_item_id'   => isset( $req['order_item_id'] ) ? (int) $req['order_item_id'] : null,
			'slots'           => $slots,
			'duration'        => $duration,
			'buffer'          => $buffer,
			'status'          => $status,
			'payment_state'   => (string) ( $req['payment_state'] ?? 'pending' ),
			'hold_expires_at' => 'held' === $status && $hold instanceof \DateTimeImmutable ? $hold->setTimezone( $utc ) : null,
			'customer'        => array(
				'name'  => mb_substr( (string) ( $customer['name'] ?? '' ), 0, 190 ),
				'email' => mb_substr( (string) ( $customer['email'] ?? '' ), 0, 190 ),
				'phone' => mb_substr( (string) ( $customer['phone'] ?? '' ), 0, 60 ),
			),
			'location'        => mb_substr( (string) ( $req['location'] ?? '' ), 0, 255 ),
			'notify'          => (bool) ( $req['notify'] ?? true ),
			'session_hash'    => self::hashOrNull( $req['session_hash'] ?? null ),
			'ip_hash'         => self::hashOrNull( $req['ip_hash'] ?? null ),
			'answers'         => is_array( $req['answers'] ?? null ) ? $req['answers'] : null, // Kırpmaz: sınır doğrulamada (AnswerValidator).
			'purpose'         => 'admin' === ( $req['purpose'] ?? '' ) ? 'admin' : 'customer',
			'quiet'           => true === ( $req['quiet'] ?? false ),
			'import'          => (string) self::hashOrNull( $req['import'] ?? null ),
			'line'            => (int) ( $req['line'] ?? 0 ),
		);
	}

	/**
	 * Olay bağlamı: notify (vars. true), reason, order_id.
	 *
	 * @param array<string,mixed> $ctx     Çağıranın bağlamı.
	 * @param int|null            $orderId Satırın siparişi.
	 * @param string              $reason  Varsayılan neden.
	 * @return array{notify:bool,reason:string,order_id:?int}
	 */
	private static function ctx( array $ctx, ?int $orderId, string $reason = '' ): array {
		return array(
			'notify'   => (bool) ( $ctx['notify'] ?? true ),
			'reason'   => (string) ( $ctx['reason'] ?? $reason ),
			'order_id' => $orderId,
		);
	}

	/**
	 * İşlem içinde geçmiş satırı yazar; başarısızlık (ör. 1213) işlemi düşürür.
	 *
	 * @param int                 $id   Rezervasyon.
	 * @param string              $type Olay türü.
	 * @param array<string,mixed> $data Ek veri.
	 */
	private static function logEvent( int $id, string $type, array $data ): void {
		self::guard( EventLog::insert( $id, $type, $data ) );
	}

	/**
	 * Bırakma hedefi: geçerli ve etkin olmayan bir durum.
	 *
	 * @param string $status Durum.
	 * @throws \InvalidArgumentException Bilinmeyen ya da etkin durum.
	 */
	private static function assertReleaseStatus( string $status ): void {
		self::assertStatus( $status );
		if ( in_array( $status, self::ACTIVE, true ) ) {
			throw new \InvalidArgumentException( 'mhmtemzilo_release_to_active_status' );
		}
	}

	/**
	 * Durum beyaz listesi.
	 *
	 * @param string $status Durum.
	 * @throws \InvalidArgumentException Bilinmeyen durum.
	 */
	private static function assertStatus( string $status ): void {
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			throw new \InvalidArgumentException( 'mhmtemzilo_invalid_status' );
		}
	}

	/**
	 * Satırları nesneye çevirir.
	 *
	 * @param mixed $rows get_results(ARRAY_A) sonucu.
	 * @return list<Reservation>
	 */
	private static function hydrate( $rows ): array {
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = Reservation::fromRow( (array) $row );
		}
		return $out;
	}
}
