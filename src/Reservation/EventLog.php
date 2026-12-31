<?php
/**
 * Rezervasyon geçmişi (`mhmappt_events`): ayrıntı ekranındaki "Geçmiş".
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Reservation;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Support\Clock;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- imzalar ve yöntem adları sözleşmeyle camelCase.

/**
 * Olay satırı ekler/okur. `actor` = oturumdaki kullanıcı kimliği, yoksa `system`.
 */
final class EventLog {

	/**
	 * Olay ekler. Açık bir işlemin içinde çağrılırsa o işlemle birlikte yazılır/geri alınır.
	 *
	 * @param int                 $reservationId Rezervasyon.
	 * @param string              $type          Olay türü (en çok 40 karakter).
	 * @param array<string,mixed> $data          JSON'a çevrilecek ek veri.
	 */
	public static function add( int $reservationId, string $type, array $data = array() ): void {
		self::insert( $reservationId, $type, $data );
	}

	/**
	 * `add()` ile aynı; sonucu döndürür (depo işlem içinde başarısızlığı denetler).
	 *
	 * @param int                 $reservationId Rezervasyon.
	 * @param string              $type          Olay türü (en çok 40 karakter).
	 * @param array<string,mixed> $data          JSON'a çevrilecek ek veri.
	 * @return bool Yazıldı mı.
	 */
	public static function insert( int $reservationId, string $type, array $data = array() ): bool {
		global $wpdb;
		$user = get_current_user_id();
		return false !== $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- eklentinin kendi tablosu (olaylar) için $wpdb->insert; WordPress API'si yok.
			Schema::table( 'events' ),
			array(
				'reservation_id' => $reservationId,
				'type'           => substr( $type, 0, 40 ),
				'actor'          => $user > 0 ? (string) $user : 'system',
				'data'           => (string) wp_json_encode( $data ),
				'created_at'     => Clock::now()->format( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Son `cancelled` geçişinin olay verisi: `from`, `reason`… (yoksa null).
	 *
	 * @param int $reservationId Rezervasyon.
	 * @return array<string,mixed>|null
	 */
	public static function lastCancel( int $reservationId ): ?array {
		$last = null;
		foreach ( self::for( $reservationId ) as $e ) {
			if ( 'status' === $e['type'] && 'cancelled' === ( $e['data']['to'] ?? null ) ) {
				$last = (array) $e['data'];
			}
		}
		return $last;
	}

	/**
	 * Bir rezervasyonun olayları, eskiden yeniye.
	 *
	 * @param int $reservationId Rezervasyon.
	 * @return list<array{id:int,reservation_id:int,type:string,actor:string,data:array<string,mixed>,created_at:string}>
	 */
	public static function for( int $reservationId ): array {
		global $wpdb;
		$table = Schema::table( 'events' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eklentinin kendi olay tablosu (yalnız ekleme); WordPress API'si yok, yönetici ayrıntısı tek seferlik okur.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, reservation_id, type, actor, data, created_at FROM %i WHERE reservation_id = %d ORDER BY id ASC',
				$table,
				$reservationId
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $r ) {
			$data  = json_decode( (string) $r['data'], true );
			$out[] = array(
				'id'             => (int) $r['id'],
				'reservation_id' => (int) $r['reservation_id'],
				'type'           => (string) $r['type'],
				'actor'          => (string) $r['actor'],
				'data'           => is_array( $data ) ? $data : array(),
				'created_at'     => (string) $r['created_at'],
			);
		}
		return $out;
	}

	/**
	 * `for()`; geçmiş okunamadıysa boş liste değil hata ("hiç olay yok" kararı yanlış e-posta ya da yanlış silme demektir).
	 *
	 * @param int $reservationId Rezervasyon.
	 * @return list<array{id:int,reservation_id:int,type:string,actor:string,data:array<string,mixed>,created_at:string}>
	 * @throws \RuntimeException Veritabanı hatası.
	 */
	public static function strict( int $reservationId ): array {
		global $wpdb;
		$out = self::for( $reservationId );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'mhmtemzilo_db_error: ' . esc_html( $wpdb->last_error ) );
		}
		return $out;
	}

	/**
	 * Müşterinin kullandığı değişiklik hakkı: kendi taşımaları ve yöneticinin "müşteri istedi" diye saydığı taşımalar.
	 *
	 * @param int $id Rezervasyon.
	 */
	public static function customerChanges( int $id ): int {
		$n = 0;
		foreach ( self::for( $id ) as $e ) {
			if ( 'rescheduled' === $e['type'] && ( 'customer' === ( $e['data']['by'] ?? '' ) || ! empty( $e['data']['counted'] ) ) ) {
				++$n;
			}
		}
		return $n;
	}
}
