<?php
/**
 * Randevuların başka eklentiler için okunması (`includes/functions.php` işlevlerinin gövdesi).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Reservation;

use MhmTemzilo\Admin\RestController as AdminRest;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Notify\Contact;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

/**
 * Verilen alanlar `item()`'da tek tek sayılır (beyaz liste): satıra eklenen yeni sütun kendiliğinden dışarı çıkmaz.
 * Belirteç, oturum ve IP özetleri ile soru cevapları hiç verilmez.
 */
final class Appointments {

	private const TIME_FMT = 'Y-m-d\TH:i:s\Z';

	private const DEFAULT_LIMIT = 50;

	private const MAX_LIMIT = 200;

	/**
	 * Tek randevu.
	 *
	 * @param int $id Rezervasyon.
	 * @return array<string,mixed>|null
	 */
	public static function get( int $id ): ?array {
		$r = $id > 0 ? ReservationRepository::find( $id ) : null;
		return null === $r ? null : self::item( $r );
	}

	/**
	 * Randevu listesi: başlangıca, sonra kimliğe göre. Bilinmeyen argüman yok sayılır. Verilmiş ama türü tutmayan (null
	 * dahil) bir süzgeç hiçbir şeyle eşleşmez: yok saymak çağıranın istemediği randevuları (ve kişileri) döndürürdü.
	 *
	 * @param array<string,mixed> $args status (vars. confirmed), product_id, calendar, order_id, from, to (hariç), limit, page.
	 * @return list<array<string,mixed>>
	 */
	public static function find( array $args ): array {
		global $wpdb;
		$statuses = array_key_exists( 'status', $args ) ? (array) $args['status'] : array( 'confirmed' );
		$statuses = array_values( array_filter( $statuses, 'is_string' ) );
		if ( array() === $statuses ) {
			return array(); // `IN ()` geçerli SQL değildir.
		}
		$values  = array_merge( array( Schema::table( 'reservations' ) ), $statuses );
		$where   = 'status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
		$columns = array(
			'product_id' => 'product_id',
			'calendar'   => 'resource_id',
			'order_id'   => 'order_id',
		);
		foreach ( $columns as $arg => $column ) {
			if ( array_key_exists( $arg, $args ) ) {
				$where   .= ' AND %i = %d';
				$values[] = $column;
				$values[] = is_numeric( $args[ $arg ] ) && $args[ $arg ] > 0 ? (int) $args[ $arg ] : -1; // -1: hiçbir satır.
			}
		}
		foreach ( array(
			'from' => ' AND starts_at >= %s',
			'to'   => ' AND starts_at < %s',
		) as $arg => $sql ) {
			if ( ! array_key_exists( $arg, $args ) ) {
				continue;
			}
			if ( ! $args[ $arg ] instanceof \DateTimeInterface ) {
				return array();
			}
			$where   .= $sql;
			$values[] = \DateTimeImmutable::createFromInterface( $args[ $arg ] )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		}
		$limit    = isset( $args['limit'] ) && is_numeric( $args['limit'] ) ? max( 1, min( self::MAX_LIMIT, (int) $args['limit'] ) ) : self::DEFAULT_LIMIT;
		$page     = isset( $args['page'] ) && is_numeric( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$values[] = $limit;
		$values[] = ( min( $page, intdiv( PHP_INT_MAX, self::MAX_LIMIT ) ) - 1 ) * $limit;

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY starts_at ASC, id ASC LIMIT %d OFFSET %d", $values ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- kendi rezervasyon tablomuz; $where yalnız yukarıdaki sabit parçalardan kurulur, değerlerin hepsi yer tutucuyla geçer.

		return array_map( static fn( array $row ): array => self::item( Reservation::fromRow( $row ) ), array_values( (array) $rows ) );
	}

	/**
	 * Satırın dışarı verilen biçimi; anahtarlar ve sıraları belgelidir. İletişim bilgisi `Contact::of()`'tan gelir: silinmiş
	 * kişi silinmiş kalır.
	 *
	 * @param Reservation $r Satır.
	 * @return array<string,mixed>
	 */
	private static function item( Reservation $r ): array {
		$utc     = new \DateTimeZone( 'UTC' );
		$time    = static fn( \DateTimeImmutable $t ): string => $t->setTimezone( $utc )->format( self::TIME_FMT );
		$contact = Contact::of( $r );
		return array(
			'id'             => $r->id,
			'status'         => $r->status,
			'payment_state'  => $r->paymentState,
			'product_id'     => $r->productId,
			'variation_id'   => $r->variationId,
			'product_name'   => AdminRest::productName( $r ),
			'order_id'       => $r->orderId,
			'calendar'       => $r->resourceId,
			'starts_at'      => $time( $r->startsAt ),
			'ends_at'        => $time( $r->endsAt ),
			'created_at'     => $time( $r->createdAt ),
			'updated_at'     => $time( $r->updatedAt ),
			'sequence'       => $r->sequence,
			'capacity'       => $r->capacity,
			'location'       => $r->locationText,
			'customer_name'  => $contact['name'],
			'customer_email' => $contact['email'],
			'customer_phone' => $contact['phone'],
		);
	}
}
