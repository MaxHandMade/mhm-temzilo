<?php
/**
 * WP "Kişisel veriyi sil" kaydı ve WC sipariş anonimleştirme kancası.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Privacy;

use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Db\Schema;
use MhmTemzilo\Reservation\ReservationRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- yöntem adları sözleşmeyle camelCase.

/**
 * Boşaltma, e-posta eşleşmesini bozar; bu yüzden `$page` YOK SAYILIR ve her çağrı kalan eşleşmelerin İLK 100'ünü alır
 * (OFFSET kullanılsaydı sonraki sayfa satır atlardı). `done` = bu çağrı sayfayı doldurmadı (kalan yok).
 */
final class Eraser {

	public const PAGE = 100;

	/**
	 * Kancalar.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'add' ) );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( self::class, 'onOrder' ) );
	}

	/**
	 * Silicinin kaydı.
	 *
	 * @param array<string,mixed>|mixed $erasers Kayıtlar.
	 * @return array<string,mixed>
	 */
	public static function add( $erasers ): array {
		$erasers               = (array) $erasers;
		$erasers['mhmtemzilo'] = array(
			'eraser_friendly_name' => __( 'MHM Temzilo appointments', 'mhm-temzilo' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * WP sözleşmesi: `items_removed`, `items_retained`, `messages`, `done`.
	 *
	 * @param string $email E-posta.
	 * @param int    $page  Sayfa (yok sayılır: kalanın ilk sayfası).
	 * @return array{items_removed:bool,items_retained:bool,messages:list<string>,done:bool}
	 */
	public static function erase( string $email, int $page = 1 ): array {
		global $wpdb;
		unset( $page );
		$res              = Schema::table( 'reservations' );
		[ $where, $args ] = Owner::where( $email );
		$ids              = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT r.id FROM %i r WHERE {$where} ORDER BY r.id ASC LIMIT %d", array_merge( array( $res ), $args, array( self::PAGE ) ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- kendi rezervasyon/olay tablolarımız (WP kişisel veri aracı); WordPress API'si yok, tek seferlik sayfalı erişim.

		$removed  = false;
		$retained = false;
		$failed   = array();
		if ( $ids ) {
			$user = get_user_by( 'email', $email );
			$r    = Anonymiser::scrubRows( $ids, $user instanceof \WP_User ? $user->ID : null );
			if ( $r['ok'] ) {
				$removed = true;
			} else {
				// Başarısız yazımda döngüye girmemek için biter; WP iletiyi gösterir.
				$retained = true;
				$failed   = $r['orders'];
				if ( ! $failed ) {
					return array(
						'items_removed'  => false,
						'items_retained' => true,
						'messages'       => array( __( 'MHM Temzilo: some appointment records could not be anonymised. Please try again.', 'mhm-temzilo' ) ),
						'done'           => true,
					);
				}
			}
		}

		// Satırı olan ve olmayan siparişlerin cevap metası, fatura e-postasına göre (kalıcı hatalılar bu istekte dışlanır).
		$orders_full = false;
		if ( function_exists( 'wc_get_orders' ) ) {
			$orders      = array_map(
				'intval',
				(array) wc_get_orders(
					array(
						'billing_email' => $email,
						'meta_key'      => CheckoutFlow::META_ANSWERS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- yalnız bu anahtarı taşıyan siparişler.
						'meta_compare'  => 'EXISTS',
						'status'        => Anonymiser::orderStatuses(),
						'limit'         => self::PAGE + count( $failed ), // Başarısızlar eşleşmede kalır: sayısı kadar fazla çekilip aşağıda süzülür.
						'orderby'       => 'ID',
						'order'         => 'ASC',
						'return'        => 'ids',
					)
				)
			);
			$orders      = array_slice( array_values( array_diff( $orders, array_map( 'intval', $failed ) ) ), 0, self::PAGE );
			$orders_full = count( $orders ) >= self::PAGE;
			foreach ( $orders as $id ) {
				if ( Anonymiser::scrubOrderAnswers( $id ) ) {
					$removed = true;
				} else {
					$failed[] = $id;
				}
			}
		}

		$messages = array();
		foreach ( array_unique( $failed ) as $id ) {
			/* translators: %d: order number */
			$messages[] = sprintf( __( 'Some booking answers could not be removed from order #%d. Remove them manually.', 'mhm-temzilo' ), $id );
		}
		$retained = $retained || (bool) $messages;
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			// Kalıcı hata varsa WP aracı sonsuza dek sayfa istemesin: biter.
			'done'           => $retained || ( count( $ids ) < self::PAGE && ! $orders_full ),
		);
	}

	/**
	 * `woocommerce_privacy_remove_order_personal_data( $order )`: siparişin rezervasyonlarındaki anlık kopyalar boşalır.
	 *
	 * @param mixed $order Sipariş.
	 */
	public static function onOrder( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$ids = array_map( static fn( $r ): int => $r->id, ReservationRepository::forOrder( $order->get_id() ) );
		if ( $ids ) {
			Anonymiser::reservations( $ids, $order->get_customer_id() > 0 ? $order->get_customer_id() : null ); // Sipariş metasını da siler.
		} else {
			Anonymiser::scrubOrderAnswers( $order->get_id() ); // Satırsız sipariş: meta doğrudan.
		}
	}
}
