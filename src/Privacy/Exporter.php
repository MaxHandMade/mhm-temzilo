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
 * sipariş adayları (sipariş no). WordPress her sayfayı ayrı istekte, yalnız numarasıyla ister; her sayfa sonrakinin
 * başlangıcını (her kümede verilen son kimlik) kısa ömürlü bir kayda yazar. Böylece iki sayfa arasında silinen ya da eklenen
 * randevu kalanları kaydırmaz: hiçbir öğe atlanmaz ve yinelenmez. Kayıt kaybolduysa yer, sayfa numarasından bulunur.
 * Küçük veri kümesinde (≤100 öğe) her şey tek çağrıda gelir. Sipariş adaylarından rezervasyon satırı olanlar elenir (cevapları
 * rezervasyon grubunda); bu yüzden bir sayfa 100'den az öğe taşıyabilir.
 */
final class Exporter {

	public const PAGE = 100;

	/** Geçici kayıt öneki (arkasına e-postanın anahtarlı özeti gelir; adresin kendisi saklanmaz). */
	private const POSITION = 'mhmappt_export_';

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

		$ids  = Owner::ids( $email );
		$own  = implode( ',', $ids );
		$cand = self::answerCandidates( $email );
		$at   = self::position( $email, max( 1, $page ), $ids, $cand );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon/olay tablolarımız (WP kişisel veri aracı); WordPress API'si yok, sayfalı erişim.
		$items = array();

		$left = array_values( array_filter( $ids, static fn( int $id ): bool => $id > $at['res'] ) );
		$take = array_slice( $left, 0, self::PAGE );
		$room = self::PAGE - count( $take );
		$more = count( $left ) > count( $take );
		if ( $take ) {
			$at['res'] = $take[ count( $take ) - 1 ];
			$rows      = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE FIND_IN_SET(id, %s) ORDER BY id ASC', $res, implode( ',', $take ) ), ARRAY_A );
			foreach ( $rows as $row ) {
				$items[] = array(
					'group_id'    => 'mhmtemzilo-reservations',
					'group_label' => __( 'Appointments', 'mhm-temzilo' ),
					'item_id'     => 'mhmtemzilo-reservation-' . (int) $row['id'],
					'data'        => self::reservationFields( $row ),
				);
			}
		}

		if ( ! $more ) {
			// Bir fazlası okunur: sonraki sayfa var mı.
			$events = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, reservation_id, type, actor, data, created_at FROM %i WHERE id > %d AND FIND_IN_SET(reservation_id, %s) ORDER BY id ASC LIMIT %d', $evt, $at['evt'], $own, $room + 1 ), ARRAY_A );
			$more   = count( $events ) > $room;
			$events = array_slice( $events, 0, $room );
			$room  -= count( $events );
			foreach ( $events as $e ) {
				$at['evt'] = (int) $e['id'];
				$items[]   = array(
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
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Fatura e-postasına göre, rezervasyon satırı olmayan siparişlerin cevap kopyası (akışın son kümesi).
		if ( ! $more ) {
			$left = array_values( array_filter( $cand, static fn( int $id ): bool => $id > $at['ord'] ) );
			$take = array_slice( $left, 0, $room );
			$more = count( $left ) > count( $take );
			if ( $take ) {
				$at['ord'] = $take[ count( $take ) - 1 ];
				$items     = array_merge( $items, self::unbookedAnswers( $take ) );
			}
		}

		if ( $more ) {
			self::remember( $email, max( 1, $page ) + 1, $at );
		}
		return array(
			'data' => $items,
			'done' => ! $more,
		);
	}

	/**
	 * Sayfanın başladığı yer: her kümede verilmiş son kimlik.
	 *
	 * @param string    $email E-posta.
	 * @param int       $page  Sayfa (1'den).
	 * @param list<int> $ids   Kişinin rezervasyonları, artan.
	 * @param list<int> $cand  Cevaplı sipariş adayları, artan.
	 * @return array{res:int,evt:int,ord:int}
	 */
	private static function position( string $email, int $page, array $ids, array $cand ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		global $wpdb;
		$at = array(
			'res' => 0,
			'evt' => 0,
			'ord' => 0,
		);
		if ( 1 === $page ) {
			return $at;
		}
		$saved = get_transient( self::positionKey( $email ) );
		if ( is_array( $saved ) && is_array( $saved[ $page ] ?? null ) ) {
			return array_map( 'intval', array_merge( $at, array_intersect_key( $saved[ $page ], $at ) ) );
		}

		// Kayıt yok (nesne önbelleği boşaldı ya da istekler arası uzadı): önceki sayfalar dolu sayılır.
		$given = ( $page - 1 ) * self::PAGE;
		if ( $ids ) {
			$at['res'] = $ids[ min( $given, count( $ids ) ) - 1 ];
		}
		$given -= count( $ids );
		if ( $given <= 0 ) {
			return $at;
		}
		$evt = Schema::table( 'events' );
		$own = implode( ',', $ids );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi olay tablomuz (WP kişisel veri aracı); WordPress API'si yok.
		$total     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE FIND_IN_SET(reservation_id, %s)', $evt, $own ) );
		$at['evt'] = $total ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE FIND_IN_SET(reservation_id, %s) ORDER BY id ASC LIMIT 1 OFFSET %d', $evt, $own, min( $given, $total ) - 1 ) ) : 0;
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$given -= $total;
		if ( $given > 0 && $cand ) {
			$at['ord'] = $cand[ min( $given, count( $cand ) ) - 1 ];
		}
		return $at;
	}

	/**
	 * Sonraki sayfanın başlangıcını yazar. Sayfa numarasına göre tutulur: yinelenen istek aynı sayfayı verir.
	 *
	 * @param string                         $email E-posta.
	 * @param int                            $page  Sonraki sayfa.
	 * @param array{res:int,evt:int,ord:int} $at    Başladığı yer.
	 */
	private static function remember( string $email, int $page, array $at ): void {
		$key            = self::positionKey( $email );
		$saved          = get_transient( $key );
		$saved          = is_array( $saved ) ? $saved : array();
		$saved[ $page ] = $at;
		set_transient( $key, $saved, HOUR_IN_SECONDS );
	}

	/**
	 * Geçici kaydın adı. Aynı adres için iki istek aynı anda koşabilir; çekirdek istek kimliğini dışa aktarıcıya vermez, bu yüzden
	 * kendi isteğinden okunur.
	 *
	 * @param string $email E-posta.
	 */
	private static function positionKey( string $email ): string {
		$request = doing_action( 'wp_ajax_wp-privacy-export-personal-data' ) && isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- çekirdek bu istekte nonce'ı dışa aktarıcıyı çağırmadan önce doğrular; değer yalnız ad üretir.
		return self::POSITION . wp_hash( strtolower( $email ) . '|' . $request );
	}

	/**
	 * Cevap meta anahtarını taşıyan siparişlerin kimlikleri, artan (rezervasyon satırı olanlar dahil; elemesi sayfada yapılır).
	 *
	 * @param string $email Fatura e-postası.
	 * @return list<int>
	 */
	private static function answerCandidates( string $email ): array {
		if ( '' === $email || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$ids = array_map(
			'intval',
			(array) wc_get_orders(
				array(
					'billing_email' => $email,
					'meta_key'      => CheckoutFlow::META_ANSWERS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- yalnız bu anahtarı taşıyan siparişler.
					'meta_compare'  => 'EXISTS',
					'status'        => Anonymiser::orderStatuses(),
					'limit'         => -1,
					'orderby'       => 'ID',
					'order'         => 'ASC',
					'return'        => 'ids', // Yalnız kimlik: sipariş nesneleri sayfa sayfa yüklenir.
				)
			)
		);
		sort( $ids );
		return $ids;
	}

	/**
	 * Rezervasyonu olmayan siparişlerde kalmış cevap kopyaları (spec §3.3.9). Satırlı siparişin cevabı rezervasyon grubunda.
	 *
	 * @param list<int> $ids Bu sayfanın aday siparişleri.
	 * @return list<array<string,mixed>>
	 */
	private static function unbookedAnswers( array $ids ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$items = array();
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order || ReservationRepository::forOrder( $id ) ) {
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
