<?php
/**
 * WP "Kişisel veriyi dışa aktar" kaydı: e-postaya göre rezervasyonlar + olay geçmişi (spec §Kişisel veri).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Privacy;

use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Notify\Format;
use MhmTemzilo\Reservation\ReservationRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- yöntem adları sözleşmeyle camelCase.

/**
 * Sayfa boyutu 100 ÖĞE. Akış sabit sırada üç kümeden oluşur: rezervasyonlar (id), olaylar (id), rezervasyonsuz cevaplı
 * sipariş adayları (sipariş no); sayfa `p` akışın `[(p-1)*100, p*100)` penceresidir, böylece hiçbir çağrı sınırsız veri
 * döndürmez. Dışa aktarma satırları DEĞİŞTİRMEZ, bu yüzden OFFSET sayfalaması kararlıdır. `done` = pencere akışın sonuna
 * ulaştı. Küçük veri kümesinde (≤100 öğe) tek çağrıda 1.2.1 ile aynı öğeler, aynı sırada gelir. Sipariş adaylarından
 * rezervasyon satırı olanlar elenir (cevapları rezervasyon grubunda); bu yüzden son sayfa 100'den az öğe taşıyabilir.
 */
final class Exporter {

	public const PAGE = 100;

	/**
	 * Kanca.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'add' ) );
	}

	/**
	 * Dışa aktarıcıyı kaydeder.
	 *
	 * @param array<string,mixed>|mixed $exporters Kayıtlar.
	 * @return array<string,mixed>
	 */
	public static function add( $exporters ): array {
		$exporters               = (array) $exporters;
		$exporters['mhmtemzilo'] = array(
			'exporter_friendly_name' => __( 'MHM Temzilo appointments', 'mhm-temzilo' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * WP sözleşmesi: `array{data: list<array>, done: bool}`.
	 *
	 * @param string $email E-posta.
	 * @param int    $page  Sayfa (1'den).
	 * @return array{data:list<array<string,mixed>>,done:bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		global $wpdb;
		$res = Schema::table( 'reservations' );
		$evt = Schema::table( 'events' );
		$lo  = ( max( 1, $page ) - 1 ) * self::PAGE;

		[ $where, $args ] = Owner::where( $email );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- `$where` sabit metin ve yer tutuculardan kurulur (Owner); kendi rezervasyon/olay tablolarımız (WP kişisel veri aracı); WordPress API'si yok, sayfalı erişim.
		$n_res = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i r WHERE {$where}", array_merge( array( $res ), $args ) ) );
		$n_evt = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i e INNER JOIN %i r ON r.id = e.reservation_id WHERE {$where}", array_merge( array( $evt, $res ), $args ) ) );
		$n_ans = self::answerCandidateCount( $email );

		$items = array();

		$w = self::window( $lo, 0, $n_res );
		if ( null !== $w ) {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT r.* FROM %i r WHERE {$where} ORDER BY r.id ASC LIMIT %d OFFSET %d", array_merge( array( $res ), $args, array( $w[1], $w[0] ) ) ), ARRAY_A );
			foreach ( $rows as $row ) {
				$items[] = array(
					'group_id'    => 'mhmtemzilo-reservations',
					'group_label' => __( 'Appointments', 'mhm-temzilo' ),
					'item_id'     => 'mhmtemzilo-reservation-' . (int) $row['id'],
					'data'        => self::reservationFields( $row ),
				);
			}
		}

		$w = self::window( $lo, $n_res, $n_evt );
		if ( null !== $w ) {
			$events = (array) $wpdb->get_results( $wpdb->prepare( "SELECT e.id, e.reservation_id, e.type, e.actor, e.data, e.created_at FROM %i e INNER JOIN %i r ON r.id = e.reservation_id WHERE {$where} ORDER BY e.id ASC LIMIT %d OFFSET %d", array_merge( array( $evt, $res ), $args, array( $w[1], $w[0] ) ) ), ARRAY_A );
			foreach ( $events as $e ) {
				$items[] = array(
					'group_id'    => 'mhmtemzilo-events',
					'group_label' => __( 'Appointment history', 'mhm-temzilo' ),
					'item_id'     => 'mhmtemzilo-event-' . (int) $e['id'],
					'data'        => array(
						self::field( __( 'Appointment', 'mhm-temzilo' ), '#' . (int) $e['reservation_id'] ),
						self::field( __( 'Event', 'mhm-temzilo' ), (string) $e['type'] ),
						self::field( __( 'Recorded by', 'mhm-temzilo' ), (string) $e['actor'] ),
						self::field( __( 'Recorded at (UTC)', 'mhm-temzilo' ), (string) $e['created_at'] ),
						self::field( __( 'Details', 'mhm-temzilo' ), self::details( (string) $e['data'] ) ),
					),
				);
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Fatura e-postasına göre, rezervasyon satırı olmayan siparişlerin cevap kopyası (akışın son kümesi).
		$w = self::window( $lo, $n_res + $n_evt, $n_ans );
		if ( null !== $w ) {
			$items = array_merge( $items, self::unbookedAnswers( $email, $w[0], $w[1] ) );
		}

		return array(
			'data' => $items,
			'done' => $lo + self::PAGE >= $n_res + $n_evt + $n_ans,
		);
	}

	/**
	 * Sayfa penceresinin bir kümeyle kesişimi: kümenin akıştaki başlangıcı `$start`, boyutu `$size`.
	 *
	 * @param int $lo    Pencere başı (öğe sırası).
	 * @param int $start Kümenin akıştaki ilk sırası.
	 * @param int $size  Kümenin boyutu.
	 * @return array{0:int,1:int}|null [kümede OFFSET, LIMIT]; kesişim yoksa null.
	 */
	private static function window( int $lo, int $start, int $size ): ?array {
		$from = max( $lo, $start );
		$to   = min( $lo + self::PAGE, $start + $size );
		return $to > $from ? array( $from - $start, $to - $from ) : null;
	}

	/**
	 * Cevap meta anahtarını taşıyan siparişlerin sayısı (rezervasyon satırı olanlar dahil; elemesi sayfada yapılır).
	 *
	 * @param string $email Fatura e-postası.
	 */
	private static function answerCandidateCount( string $email ): int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$found = wc_get_orders( self::orderQuery( $email, 1, 0 ) + array( 'paginate' => true ) );
		return is_object( $found ) && isset( $found->total ) ? (int) $found->total : 0;
	}

	/**
	 * Cevaplı sipariş sorgusu (sipariş no sırası; sabit).
	 *
	 * @param string $email  Fatura e-postası.
	 * @param int    $limit  Sınır.
	 * @param int    $offset Atlama.
	 * @return array<string,mixed>
	 */
	private static function orderQuery( string $email, int $limit, int $offset ): array {
		return array(
			'billing_email' => $email,
			'meta_key'      => CheckoutFlow::META_ANSWERS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- yalnız bu anahtarı taşıyan siparişler.
			'meta_compare'  => 'EXISTS',
			'status'        => Anonymiser::orderStatuses(),
			'limit'         => $limit,
			'offset'        => $offset,
			'orderby'       => 'ID',
			'order'         => 'ASC',
		);
	}

	/**
	 * Rezervasyonu olmayan siparişlerde kalmış cevap kopyaları (spec §3.3.9). Satırlı siparişin cevabı rezervasyon grubunda.
	 *
	 * @param string $email  Fatura e-postası.
	 * @param int    $offset Aday sipariş sırası.
	 * @param int    $limit  En çok aday sayısı.
	 * @return list<array<string,mixed>>
	 */
	private static function unbookedAnswers( string $email, int $offset, int $limit ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders( self::orderQuery( $email, $limit, $offset ) );
		$items  = array();
		foreach ( (array) $orders as $order ) {
			if ( ! $order instanceof \WC_Order || ReservationRepository::forOrder( $order->get_id() ) ) {
				continue;
			}
			$decoded = json_decode( (string) $order->get_meta( CheckoutFlow::META_ANSWERS ), true );
			$text    = self::answersText( is_array( $decoded ) ? $decoded : null );
			if ( '' === $text ) {
				continue;
			}
			$items[] = array(
				'group_id'    => 'mhmtemzilo-unbooked-answers',
				'group_label' => __( 'Appointment answers (order without booking)', 'mhm-temzilo' ),
				'item_id'     => 'mhmtemzilo-unbooked-answers-' . $order->get_id(),
				'data'        => array(
					self::field( __( 'Order no', 'mhm-temzilo' ), '#' . $order->get_id() ),
					self::field( __( 'Answers', 'mhm-temzilo' ), $text ),
				),
			);
		}
		return $items;
	}

	/**
	 * "Etiket: değer | Etiket: değer" (CSV ile aynı biçim).
	 *
	 * @param array<array-key,mixed>|null $answers Anlık kopya.
	 */
	private static function answersText( ?array $answers ): string {
		return implode( ' | ', array_map( static fn( array $a ): string => $a['label'] . ': ' . $a['value'], Format::answers( $answers ) ) );
	}

	/**
	 * Bir rezervasyonun dışa aktarım alanları.
	 *
	 * @param array<string,mixed> $row Satır.
	 * @return list<array{name:string,value:string}>
	 */
	private static function reservationFields( array $row ): array {
		$local  = ( new \DateTimeImmutable( (string) $row['starts_at'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() );
		$fields = array(
			self::field( __( 'Date', 'mhm-temzilo' ), $local->format( 'Y-m-d' ) ),
			self::field( __( 'Time', 'mhm-temzilo' ), $local->format( 'H:i' ) ),
			self::field( __( 'Service', 'mhm-temzilo' ), (string) $row['product_name'] ),
			self::field( __( 'Name', 'mhm-temzilo' ), (string) $row['customer_name'] ),
			self::field( __( 'Phone', 'mhm-temzilo' ), (string) $row['customer_phone'] ),
			self::field( __( 'Email', 'mhm-temzilo' ), (string) $row['customer_email'] ),
			self::field( __( 'Appointment status', 'mhm-temzilo' ), (string) $row['status'] ),
			self::field( __( 'Order no', 'mhm-temzilo' ), null === $row['order_id'] ? '' : (string) $row['order_id'] ),
			self::field( __( 'Created (UTC)', 'mhm-temzilo' ), (string) $row['created_at'] ),
		);
		// Sütun yokken (göç bitmedi) alan eklenmez: 1.2.1 çıktısı aynen.
		if ( Schema::columnsReady() ) {
			$decoded = json_decode( (string) ( $row['answers'] ?? '' ), true );
			$text    = self::answersText( is_array( $decoded ) ? $decoded : null );
			if ( '' !== $text ) {
				$fields[] = self::field( __( 'Answers', 'mhm-temzilo' ), $text );
			}
		}
		return $fields;
	}

	/**
	 * Olay verisi okunur JSON olarak (Unicode kaçışsız).
	 *
	 * @param string $raw Ham JSON.
	 */
	private static function details( string $raw ): string {
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? (string) wp_json_encode( $decoded, JSON_UNESCAPED_UNICODE ) : $raw;
	}

	/**
	 * Ad/değer çifti.
	 *
	 * @param string $name  Ad.
	 * @param string $value Değer.
	 * @return array{name:string,value:string}
	 */
	private static function field( string $name, string $value ): array {
		return array(
			'name'  => $name,
			'value' => $value,
		);
	}
}
