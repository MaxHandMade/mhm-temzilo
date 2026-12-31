<?php
/**
 * Son CSV içe aktarmanın durumu: tek seçenek (`mhmappt_last_import`) ve o içe aktarmanın yazma olayları. Hangi randevunun
 * eklendiği yalnız olaylarda durur (randevuyla aynı işlemde yazılırlar); burada kimlik listesi tutulmaz.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Admin;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Yazan her yöntem `ReservationRepository::underImportLock()` altında çağrılır.
 *
 * @phpstan-type Import array{id:string,at:int,user:int,total:int,notify:bool,first_event_id:int,closed:bool}
 */
final class ImportState {

	/** Otomatik yüklenmez; kaldırmada öteki `mhmappt_` seçenekleriyle gider. */
	public const OPTION = 'mhmappt_last_import';

	/** Bir içe aktarmada en çok satır. */
	public const MAX_ROWS = 2000;

	/** Geri alma bu kadar gün önerilir. */
	public const UNDO_DAYS = 30;

	/**
	 * Yeni içe aktarma; öncekinin yerini alır (öncekinin satırları kalır, artık geri alınamaz).
	 *
	 * @param int  $total  Eklenecek satır sayısı (bilgi).
	 * @param bool $notify Müşteriye bildirim tercihi.
	 * @return array|\WP_Error
	 * @phpstan-return Import|\WP_Error
	 */
	public static function start( int $total, bool $notify ) {
		global $wpdb;
		$last = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', Schema::table( 'events' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eklentinin kendi olay tablosu; o anki en büyük kimlik gerekir.
		if ( '' !== $wpdb->last_error ) {
			return Options::failed();
		}
		$import = array(
			'id'             => bin2hex( random_bytes( 16 ) ),
			'at'             => Clock::now()->getTimestamp(),
			'user'           => get_current_user_id(),
			'total'          => $total,
			'notify'         => $notify,
			'first_event_id' => (int) $last,
			'closed'         => false,
		);
		return Options::write( self::OPTION, $import ) ?? $import;
	}

	/**
	 * Bu kullanıcının, süresi geçmemiş, güncel içe aktarması. Seçenek veritabanından okunur: başka sekmede başlayan yeni içe
	 * aktarma bu isteğin önbelleğinde görünmeyebilir.
	 *
	 * @param string|null $id Beklenen kimlik (null = hangisiyse).
	 * @return array|null
	 * @phpstan-return Import|null
	 */
	public static function mine( ?string $id = null ): ?array {
		$import = self::current();
		return null === $import || get_current_user_id() !== $import['user'] || ( null !== $id && ! hash_equals( $import['id'], $id ) ) ? null : $import;
	}

	/** Yeni içe aktarma birinin (başka yöneticinin de olabilir) geri alma hakkını bitirir mi? */
	public static function replaces(): bool {
		$import = self::current();
		return null !== $import && null !== self::offer_of( $import );
	}

	/**
	 * Süresi geçmemiş güncel içe aktarma, kiminse.
	 *
	 * @return array|null
	 * @phpstan-return Import|null
	 */
	private static function current(): ?array {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- önbelleğin değil satırın değeri gerekir.
		$v   = is_string( $raw ) ? maybe_unserialize( $raw ) : null;
		if ( ! is_array( $v ) || ! is_string( $v['id'] ?? null ) || '' === $v['id'] ) {
			return null;
		}
		$import = array(
			'id'             => $v['id'],
			'at'             => (int) ( $v['at'] ?? 0 ),
			'user'           => (int) ( $v['user'] ?? 0 ),
			'total'          => (int) ( $v['total'] ?? 0 ),
			'notify'         => (bool) ( $v['notify'] ?? false ),
			'first_event_id' => (int) ( $v['first_event_id'] ?? 0 ),
			'closed'         => (bool) ( $v['closed'] ?? false ),
		);
		return Clock::now()->getTimestamp() - $import['at'] > self::UNDO_DAYS * DAY_IN_SECONDS ? null : $import;
	}

	/**
	 * Geri alma başladı: bu içe aktarma artık satır yazmaz.
	 *
	 * @param array $import İçe aktarma.
	 * @phpstan-param Import $import
	 */
	public static function close( array $import ): ?\WP_Error {
		if ( $import['closed'] ) {
			return null;
		}
		wp_cache_delete( self::OPTION, 'options' );
		return Options::write( self::OPTION, array( 'closed' => true ) + $import );
	}

	/** Geri alma bitti: teklif kalkar. */
	public static function forget(): void {
		wp_cache_delete( self::OPTION, 'options' );
		delete_option( self::OPTION );
	}

	/**
	 * İçe aktarmanın yazma olayları, kimliğe göre artan.
	 *
	 * @param array $import İçe aktarma.
	 * @phpstan-param Import $import
	 * @param int   $after  Bu olaydan sonrakiler (0 = baştan).
	 * @param int   $limit  En çok.
	 * @return list<array{event:int,reservation:int,line:int}>
	 * @throws \RuntimeException Veritabanı hatası (boş liste "yazılmamış" demek olurdu).
	 */
	public static function written( array $import, int $after = 0, int $limit = PHP_INT_MAX ): array {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( '"import":"' . $import['id'] . '"' ) . '%';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, reservation_id, data FROM %i WHERE id > %d AND type = 'status' AND data LIKE %s ORDER BY id ASC LIMIT %d", Schema::table( 'events' ), max( $after, $import['first_event_id'] ), $like, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eklentinin kendi olay tablosu; sınır ve tekrar kararı taze okumadan gelir.
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'mhmtemzilo_db_error: ' . esc_html( $wpdb->last_error ) );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$data  = json_decode( (string) $row['data'], true );
			$out[] = array(
				'event'       => (int) $row['id'],
				'reservation' => (int) $row['reservation_id'],
				'line'        => is_array( $data ) ? (int) ( $data['line'] ?? 0 ) : 0,
			);
		}
		return $out;
	}

	/**
	 * İçe aktarma ekranının geri alma teklifi: bu kullanıcının son içe aktarması ve ondan kalan randevu sayısı.
	 *
	 * @return array{id:string,at:int,count:int}|null
	 */
	public static function offer(): ?array {
		$import = self::mine();
		return null === $import ? null : self::offer_of( $import );
	}

	/**
	 * İçe aktarmadan kalan randevular (null = kalmadı ya da okunamadı).
	 *
	 * @param array $import İçe aktarma.
	 * @phpstan-param Import $import
	 * @return array{id:string,at:int,count:int}|null
	 */
	private static function offer_of( array $import ): ?array {
		try {
			$count = count( self::written( $import ) );
		} catch ( \RuntimeException $e ) {
			return null;
		}
		return $count ? array(
			'id'    => $import['id'],
			'at'    => $import['at'],
			'count' => $count,
		) : null;
	}
}
