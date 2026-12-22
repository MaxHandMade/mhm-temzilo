<?php
/**
 * Randevu CSV dışa aktarımı (spec §8): Türkçe Excel'de çift tıkla açılır.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Admin;

use MhmTemzilo\Db\Schema;
use MhmTemzilo\Front\OrderDisplay;
use MhmTemzilo\Notify\Contact;
use MhmTemzilo\Notify\Format;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Reservation alanları ve yöntem adları sözleşmeyle camelCase.

/**
 * UTF-8 BOM + `;` ayraç + CRLF satır sonu; sabit sütunlar. Formül enjeksiyonu: `= + - @`, sekme ya da CR ile başlayan hücrenin
 * başına `'` eklenir. Ayraç, tırnak ya da satır sonu içeren hücre RFC 4180 gibi tırnaklanır.
 */
final class Csv {

	public const BOM = "\xEF\xBB\xBF";

	private const SEPARATOR = ';';

	/** Tek sorguda okunan satır. */
	private const PAGE = 1000;

	/** Hücre başında her zaman önek gerektiren denetim karakterleri (spec: sekme, CR; ayrıca LF). */
	private const CONTROL_LEADS = array( "\t", "\r", "\n" );

	/** Baştaki boşluk/denetim karakterleri atlandıktan sonra formül başlatan karakterler (tam genişlik biçimleri dahil). */
	private const FORMULA_LEADS = array( '=', '+', '-', '@', "\u{FF1D}", "\u{FF0B}", "\u{FF0D}", "\u{FF20}" );

	/** `row()` içinde telefon sütununun sırası. */
	private const PHONE_COL = 4;

	/** Excel'in sayı sanıp bozacağı (baştaki 0 düşer, 15 haneden sonrası sıfırlanır) yalnız rakamlı telefon. */
	private const DIGITS_ONLY = '/^[0-9]+$/';

	/**
	 * CSV metni (test edilebilir; uç bunu basar).
	 *
	 * @param array<string,mixed> $filters from, to (Y-m-d yerel, uçlar dahil; boş = sınırsız).
	 */
	public static function build( array $filters ): string {
		$from = isset( $filters['from'] ) && '' !== (string) $filters['from'] ? (string) $filters['from'] : null;
		$to   = isset( $filters['to'] ) && '' !== (string) $filters['to'] ? (string) $filters['to'] : null;

		$extra = self::extraColumns();
		$lines = array( self::line( array_merge( self::headers(), array_keys( $extra ) ) ) );
		wp_raise_memory_limit( 'admin' );
		$last = null;
		do {
			$page = ReservationRepository::exportRows( $from, $to, self::PAGE, $last );
			foreach ( $page as $r ) {
				$row                      = self::row( $r );
				$cells                    = array_map( array( self::class, 'cell' ), $row );
				$cells[ self::PHONE_COL ] = self::phoneCell( $row[ self::PHONE_COL ] ) ?? $cells[ self::PHONE_COL ];
				foreach ( $extra as $make ) {
					$cells[] = self::cell( self::extraValue( $make, $r ) );
				}
				$lines[] = implode( self::SEPARATOR, $cells );
				$last    = $r;
			}
			// Satır başına yüklenen siparişler bellekte birikmesin (kalıcı nesne önbelleğine dokunmaz).
			if ( count( $page ) === self::PAGE && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( count( $page ) === self::PAGE );
		return self::BOM . implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * Sütun başlıkları (İngilizce kaynak, çeviri .po ile).
	 *
	 * @return list<string>
	 */
	public static function headers(): array {
		return array(
			__( 'Date', 'mhm-temzilo' ),
			__( 'Time', 'mhm-temzilo' ),
			__( 'Service', 'mhm-temzilo' ),
			__( 'Name', 'mhm-temzilo' ),
			__( 'Phone', 'mhm-temzilo' ),
			__( 'Email', 'mhm-temzilo' ),
			__( 'Appointment status', 'mhm-temzilo' ),
			__( 'Payment status', 'mhm-temzilo' ),
			__( 'Order no', 'mhm-temzilo' ),
			__( 'Answers', 'mhm-temzilo' ),
		);
	}

	/**
	 * `mhmtemzilo_csv_columns` ile eklenen sütunlar: başlık => çağrılabilir. Dizi olmayan dönüş yok sayılır; çağrılamayan
	 * değerli girdi atılır.
	 *
	 * @return array<string,callable>
	 */
	private static function extraColumns(): array {
		$columns = apply_filters( 'mhmtemzilo_csv_columns', array() );
		if ( ! is_array( $columns ) ) {
			return array();
		}
		$out = array();
		foreach ( $columns as $header => $make ) {
			if ( is_callable( $make ) ) {
				$out[ (string) $header ] = $make;
			}
		}
		return $out;
	}

	/**
	 * Eklenen sütunun değeri (dizgiye çevrilir; istisna ya da dizgeleşemeyen değer boş hücre).
	 *
	 * @param callable    $make Üretici.
	 * @param Reservation $r    Rezervasyon.
	 */
	private static function extraValue( callable $make, Reservation $r ): string {
		try {
			$v = $make( $r );
		} catch ( \Throwable $e ) {
			return '';
		}
		return is_scalar( $v ) ? (string) $v : '';
	}

	/**
	 * "Etiket: değer | Etiket: değer". Şema göçü bitmediyse (`columnsReady()` false) boş.
	 *
	 * @param Reservation $r Rezervasyon.
	 */
	private static function answersText( Reservation $r ): string {
		if ( ! Schema::columnsReady() ) {
			return '';
		}
		return implode(
			' | ',
			array_map( static fn( array $a ): string => $a['label'] . ': ' . $a['value'], Format::answers( $r->answers ) )
		);
	}

	/**
	 * Ödeme durumu etiketi.
	 *
	 * @param string $state Ödeme durumu.
	 */
	public static function paymentLabel( string $state ): string {
		$labels = array(
			'pending'           => __( 'Pending', 'mhm-temzilo' ),
			'paid'              => __( 'Paid', 'mhm-temzilo' ),
			'free'              => _x( 'Free', 'payment state', 'mhm-temzilo' ),
			'on_site'           => __( 'Pay on site', 'mhm-temzilo' ),
			'awaiting_transfer' => __( 'Awaiting transfer', 'mhm-temzilo' ),
			'refunded'          => __( 'Refunded', 'mhm-temzilo' ),
			'manual'            => __( 'Manual', 'mhm-temzilo' ),
		);
		return $labels[ $state ] ?? $state;
	}

	/**
	 * Tek hücreyi güvenli hâle getirir: geçersiz UTF-8 ayıklanır, formül öneki, gerekirse tırnak. Önek: hücre sekme/CR/LF
	 * ile başlıyorsa ya da baştaki boşluk ve denetim karakterleri (NBSP dahil) atlandığında ilk karakter `= + - @` veya
	 * tam genişlik `＝ ＋ － ＠` ise. Güvence yukarı akıştaki temizliğe dayanmaz.
	 *
	 * @param string $value Ham değer.
	 */
	public static function cell( string $value ): string {
		$value = wp_check_invalid_utf8( $value, true );
		if ( '' !== $value ) {
			$probe = (string) preg_replace( '/^[\s\x{00A0}\x{0000}-\x{001F}\x{007F}]+/u', '', $value );
			if ( in_array( $value[0], self::CONTROL_LEADS, true ) || ( '' !== $probe && in_array( mb_substr( $probe, 0, 1 ), self::FORMULA_LEADS, true ) ) ) {
				$value = "'" . $value;
			}
		}
		if ( strpbrk( $value, self::SEPARATOR . "\"\r\n" ) !== false ) {
			$value = '"' . str_replace( '"', '""', $value ) . '"';
		}
		return $value;
	}

	/**
	 * Telefon hücresi (final review F5, §11.16 Türkçe Excel): yalnız rakamdan oluşan ve 0 ile başlayan ya da 15 haneyi
	 * aşan değer `="05551234567"` metin formülü olarak (CSV tırnaklı) yazılır: Excel baştaki 0'ı korur, kesme işareti
	 * görünmez. Değer yalnız rakam olduğundan enjeksiyon taşımaz. Diğer değerler için null (olağan `cell()` yolu).
	 *
	 * @param string $phone Ham telefon.
	 */
	public static function phoneCell( string $phone ): ?string {
		if ( 1 !== preg_match( self::DIGITS_ONLY, $phone ) || ( '0' !== $phone[0] && strlen( $phone ) <= 15 ) ) {
			return null;
		}
		return '"=""' . $phone . '"""';
	}

	/**
	 * Bir satırın hücreleri.
	 *
	 * @param Reservation $r Rezervasyon.
	 * @return list<string>
	 */
	private static function row( Reservation $r ): array {
		$local = $r->startsAt->setTimezone( wp_timezone() );
		$who   = Contact::of( $r );
		return array(
			$local->format( 'Y-m-d' ),
			$local->format( 'H:i' ),
			RestController::productName( $r ),
			$who['name'],
			$who['phone'],
			$who['email'],
			OrderDisplay::statusLabel( $r->status ),
			self::paymentLabel( $r->paymentState ),
			self::orderNumber( $r ),
			self::answersText( $r ),
		);
	}

	/**
	 * Sipariş numarası (WC numara süzgeçleri dahil); sipariş silinmişse kimlik, siparişsizse boş.
	 *
	 * @param Reservation $r Rezervasyon.
	 */
	private static function orderNumber( Reservation $r ): string {
		if ( null === $r->orderId ) {
			return '';
		}
		$order = wc_get_order( $r->orderId );
		return $order instanceof \WC_Order ? (string) $order->get_order_number() : (string) $r->orderId;
	}

	/**
	 * Hücreleri satıra çevirir.
	 *
	 * @param list<string> $cells Hücreler.
	 */
	private static function line( array $cells ): string { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		return implode( self::SEPARATOR, array_map( array( self::class, 'cell' ), $cells ) );
	}
}
