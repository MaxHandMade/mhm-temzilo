<?php
/**
 * WP "Kişisel veriyi sil" kaydı ve WC sipariş anonimleştirme kancası.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Privacy;

use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Notify\Format;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Support\Clock;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- yöntem ve Reservation alan adları sözleşmeyle camelCase.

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
		$ids = array_slice( Owner::ids( $email ), 0, self::PAGE );

		$removed  = false;
		$retained = false;
		$failed   = array();
		$ahead    = self::stillBooked( $ids ); // Boşaltmadan ÖNCE okunur.
		$old      = array_slice( Owner::outdated( $email ), 0, self::PAGE );
		$old_full = count( $old ) >= self::PAGE;
		foreach ( $old as $id ) {
			// Başkasının randevusu, yalnız kopyası bu adreste kalmış: randevu silinmez, adres siparişin güncel adresine döner.
			try {
				$removed = ReservationRepository::refreshContact( $id ) || $removed;
			} catch ( \Throwable $e ) {
				$retained = true;
			}
		}
		if ( $retained ) {
			return self::notWritten();
		}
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
					return self::notWritten();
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
		foreach ( $ahead as $id => $text ) {
			if ( ReservationRepository::isAnonymised( $id ) ) {
				$messages[] = $text;
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			// Kalıcı hata varsa WP aracı sonsuza dek sayfa istemesin: biter.
			'done'           => $retained || ( count( $ids ) < self::PAGE && ! $orders_full && ! $old_full ),
		);
	}

	/**
	 * Yazılamadı: WP iletiyi gösterir, sayfa istemeyi bırakır.
	 *
	 * @return array{items_removed:bool,items_retained:bool,messages:list<string>,done:bool}
	 */
	private static function notWritten(): array {
		return array(
			'items_removed'  => false,
			'items_retained' => true,
			'messages'       => array( __( 'MHM Temzilo: some appointment records could not be anonymised. Please try again.', 'mhm-temzilo' ) ),
			'done'           => true,
		);
	}

	/**
	 * Henüz başlamamış, yeri duran randevular için mağazaya söylenecek cümle: müşterisi artık e-posta almaz, saat ise dolu kalır.
	 *
	 * @param list<int> $ids Rezervasyonlar.
	 * @return array<int,string> Rezervasyon kimliği → cümle.
	 */
	private static function stillBooked( array $ids ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$out = array();
		foreach ( $ids as $id ) {
			$r = ReservationRepository::find( $id );
			if ( null !== $r && $r->isActive() && $r->startsAt > Clock::now() ) {
				$out[ $id ] = sprintf(
					/* translators: 1: appointment number, 2: date and time */
					__( 'MHM Temzilo: appointment #%1$d (%2$s) is still booked. Its customer details were erased, so the customer gets no more emails about it. Cancel it if it should not take place.', 'mhm-temzilo' ),
					$id,
					Format::when( $r )
				);
			}
		}
		return $out;
	}

	/**
	 * `woocommerce_privacy_remove_order_personal_data( $order )`: siparişin rezervasyonlarındaki anlık kopyalar boşalır; önündeki
	 * randevular için siparişe not düşer.
	 *
	 * @param mixed $order Sipariş.
	 */
	public static function onOrder( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$ids = array_map( static fn( $r ): int => $r->id, ReservationRepository::forOrder( $order->get_id() ) );
		if ( $ids ) {
			$ahead = self::stillBooked( $ids );
			Anonymiser::reservations( $ids, $order->get_customer_id() > 0 ? $order->get_customer_id() : null ); // Sipariş metasını da siler.
			foreach ( $ahead as $id => $text ) {
				if ( ReservationRepository::isAnonymised( $id ) ) {
					$order->add_order_note( $text );
				}
			}
		} else {
			Anonymiser::scrubOrderAnswers( $order->get_id() ); // Satırsız sipariş: meta doğrudan.
		}
	}
}
