<?php
/**
 * Saklama süresi: geçmiş randevuların kişisel alanlarını günlük işle anonimleştirir (spec §Kişisel veri).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Privacy;

use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- yöntem adları sözleşmeyle camelCase.

/**
 * `ends_at < şimdi - retentionMonths` ve kişisel alanı hâlâ dolu satırlar. Anonimleşen satır eşleşmeden düştüğü için her
 * tur kalanın İLK sayfasını alır (satır atlanmaz). Bir koşuda en çok `BATCHES` tur; kalan varsa kısa gecikmeli tek iş.
 */
final class Retention {

	public const HOOK  = 'mhmappt_retention';
	public const GROUP = 'mhmappt';

	/** Tur sınırına varılınca kalanı sürdüren tek seferlik iş. */
	public const HOOK_MORE = 'mhmappt_retention_more';

	/** `init` başına sorgu yememek için kurulum denetimi en çok bu sıklıkla yapılır (saniye). */
	private const ENSURE_EVERY = 3600;

	/** Seçenek: son kurulum denetimi (otomatik yüklenir: ek sorgu yok). */
	private const ENSURED_OPTION = 'mhmappt_retention_checked';

	private const BATCH_SIZE = 100;
	private const BATCHES    = 20;
	private const FMT        = 'Y-m-d H:i:s';

	/**
	 * Kancalar.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'ensureRecurring' ) );
		add_action( self::HOOK, array( self::class, 'handle' ) );
		add_action( self::HOOK_MORE, array( self::class, 'handle' ) );
	}

	/**
	 * Günlük işi bir kez kurar; denetim saatte en çok bir kez sorgu yapar.
	 */
	public static function ensureRecurring(): void {
		if ( ! self::ready() || time() - (int) get_option( self::ENSURED_OPTION, 0 ) < self::ENSURE_EVERY ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, array(), self::GROUP );
		}
		update_option( self::ENSURED_OPTION, time() );
	}

	/**
	 * Action Scheduler girişi (dönüş değeri yok).
	 */
	public static function handle(): void {
		self::run();
	}

	/**
	 * İş: eşik geçmiş ve kişisel alanı (ya da cevabı) dolu satırları anonimleştirir; ardından satırı olmayan eski
	 * siparişlerde kalmış cevap metasını siler.
	 *
	 * @return int Anonimleştirilen satır ve temizlenen satırsız sipariş sayısı.
	 */
	public static function run(): int {
		$months    = max( 1, min( 120, Rules::load()->retentionMonths ) );
		$threshold = Clock::now()->modify( '-' . $months . ' months' )->format( self::FMT );

		$rows   = self::rowsRound( $threshold );
		$orders = self::orphanRound( $threshold );

		// Tur sınırına varıldıysa kalan olabilir: kısa gecikmeyle devam. Yalnız BEKLEYEN devam işine bakılır:
		// `as_has_scheduled_action` koşan (RUNNING) işi de sayar; devam işi kendi içinden zinciri sürdüremezdi.
		// Süregelen kalıcı hatada (ilerleme yok) devam işi kurulmaz: sonraki günlük koşu yeniden dener (1.2.1 davranışı).
		$progress = $rows['count'] + $orders['count'] > 0;
		if ( ( $rows['capped'] || $orders['capped'] ) && $progress && self::ready() && ! self::pendingMore() ) {
			as_schedule_single_action( time() + 300, self::HOOK_MORE, array(), self::GROUP );
		}
		return $rows['count'] + $orders['count'];
	}

	/**
	 * 1. tur: eşik geçmiş satırlar. Seçim `id > son görülen` imleciyle ilerler: kalıcı hatalı satır kuyruğu tıkamaz,
	 * ertesi günkü koşuda yeniden denenir.
	 *
	 * @param string $threshold Eşik (UTC).
	 * @return array{count:int,capped:bool}
	 */
	private static function rowsRound( string $threshold ): array {
		global $wpdb;
		$res    = Schema::table( 'reservations' );
		$total  = 0;
		$cursor = 0;
		// Sütun yokken 1.2.1 seçimi aynen (spec §3.0.1): iki tam sorgu, hiçbiri birleştirilmez.
		$with_answers = Schema::columnsReady();

		for ( $i = 0; $i < self::BATCHES; $i++ ) {
			if ( $with_answers ) {
				$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE id > %d AND ends_at < %s AND (customer_name <> '' OR customer_email <> '' OR customer_phone <> '' OR session_hash IS NOT NULL OR ip_hash IS NOT NULL OR answers IS NOT NULL) ORDER BY id ASC LIMIT %d", $res, $cursor, $threshold, self::BATCH_SIZE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz, saklama süresi işi (cron); WordPress API'si yok.
			} else {
				$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE id > %d AND ends_at < %s AND (customer_name <> '' OR customer_email <> '' OR customer_phone <> '' OR session_hash IS NOT NULL OR ip_hash IS NOT NULL) ORDER BY id ASC LIMIT %d", $res, $cursor, $threshold, self::BATCH_SIZE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon tablomuz, saklama süresi işi (cron); WordPress API'si yok.
			}
			$ids = array_map( 'intval', $ids );
			if ( ! $ids ) {
				return array(
					'count'  => $total,
					'capped' => false,
				);
			}
			$cursor = max( $ids );
			// Yazım hatasında tur bırakılmaz: imleç ilerler, atlanan satırlar sonraki koşuda yeniden denenir.
			if ( Anonymiser::reservations( $ids ) ) {
				$total += count( $ids );
			}
			if ( count( $ids ) < self::BATCH_SIZE ) {
				return array(
					'count'  => $total,
					'capped' => false,
				);
			}
		}
		return array(
			'count'  => $total,
			'capped' => true,
		);
	}

	/**
	 * 2. tur: rezervasyon satırı olmayan eski siparişlerin cevap metasını siler (spec §3.3.9).
	 *
	 * @param string $threshold Eşik (UTC, `Y-m-d H:i:s`).
	 * @return int Temizlenen sipariş sayısı.
	 */
	public static function orphanAnswers( string $threshold ): int {
		return self::orphanRound( $threshold )['count'];
	}

	/**
	 * 2. tur gövdesi. Metası silinemeyen ya da satırı olan siparişler `$skip`te tutulur. Sorgu `ID ASC` sıralıdır ve atlananların sayısı kadar
	 * fazla sipariş çeker; atlananlar PHP'de süzülür (silinememiş bir sipariş eşleşmeden düşmüş olsa bile sonraki siparişler
	 * atlanmaz): tur aynı siparişleri döndürmez, sonraki partilere ilerler (ertesi gün yeniden denenir). Liste en çok
	 * `BATCHES * BATCH_SIZE` büyüklüğündedir.
	 *
	 * @param string $threshold Eşik (UTC).
	 * @return array{count:int,capped:bool}
	 */
	private static function orphanRound( string $threshold ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array(
				'count'  => 0,
				'capped' => false,
			);
		}
		$before = ( new \DateTimeImmutable( $threshold, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$skip   = array(); // Koşu içinde atlanacak (silinemeyen ya da satırlı) sipariş kimlikleri.
		$total  = 0;
		for ( $i = 0; $i < self::BATCHES; $i++ ) {
			$ids = wc_get_orders(
				array(
					'meta_key'     => CheckoutFlow::META_ANSWERS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- yalnız bu anahtarı taşıyan eski siparişler; HPOS'ta dizinli.
					'meta_compare' => 'EXISTS',
					'date_created' => '<' . $before,
					'status'       => Anonymiser::orderStatuses(),
					'limit'        => self::BATCH_SIZE + count( $skip ),
					'orderby'      => 'ID',
					'order'        => 'ASC',
					'return'       => 'ids',
				)
			);
			$ids = array_slice( array_values( array_diff( array_map( 'intval', (array) $ids ), $skip ) ), 0, self::BATCH_SIZE );
			if ( ! $ids ) {
				return array(
					'count'  => $total,
					'capped' => false,
				);
			}
			foreach ( $ids as $id ) {
				if ( ! ReservationRepository::forOrder( $id ) && Anonymiser::scrubOrderAnswers( $id ) ) {
					++$total;
				} else {
					$skip[] = $id; // Silinemeyen ve satırlı sipariş aynı koşuda yeniden gelmesin.
				}
			}
			if ( count( $ids ) < self::BATCH_SIZE ) {
				return array(
					'count'  => $total,
					'capped' => false,
				);
			}
		}
		return array(
			'count'  => $total,
			'capped' => true,
		);
	}

	/**
	 * Bekleyen (koşmayan) bir devam işi var mı.
	 */
	private static function pendingMore(): bool {
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK_MORE,
				'args'     => array(),
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		return ! empty( $ids );
	}

	/**
	 * Action Scheduler hazır mı.
	 */
	private static function ready(): bool {
		return function_exists( 'as_schedule_recurring_action' ) && class_exists( \ActionScheduler::class ) && \ActionScheduler::is_initialized();
	}
}
