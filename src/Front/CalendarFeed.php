<?php
/**
 * Takvim aboneliği: mağazanın randevuları gizli bir adresten, yalnız okunur iCalendar olarak (1.5.0).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Front;

use MhmTemzilo\Notify\Contact;
use MhmTemzilo\Notify\Ics;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Support\Download;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Reservation alanları ve yöntemler sözleşmeyle camelCase.

/**
 * Mağaza sahibi adresi kendi takvim programına ekler; program listeyi siteden okur (eklenti dışarıya istek yapmaz).
 *
 * - Adres = 128 rastgele bit (`mhmappt_feed_secret`). Ayar açılınca oluşur, kapanınca silinir, "yeni adres" ile değişir;
 *   eski adres o an ölür. Tahmin edilemez olduğundan istek sınırı yoktur.
 * - Geçersiz her değer aynı düz 404'tür (neden geçersiz olduğu sızmaz).
 * - İçerik: hizmet, saat, yer, sipariş no; ad yalnız ayrı ayarla. E-posta, telefon ve soru cevapları HİÇ okunmaz.
 */
final class CalendarFeed {

	public const QUERY_VAR = 'mhmappt_feed';

	/** Gizli anahtarın seçeneği (otomatik yüklenmez; ayar ekranı yeniden gösterdiği için okunur saklanır). */
	public const OPTION = 'mhmappt_feed_secret';

	/** Geçmişe bakış: yapılmış randevu takvimden hemen kaybolmasın. */
	public const PAST_DAYS = 30;

	/** Tek sorguda okunan satır. */
	private const PAGE = 200;

	/**
	 * Kancaları bağlar.
	 */
	public static function register(): void {
		add_filter( 'query_vars', array( self::class, 'queryVars' ) );
		add_action( 'template_redirect', array( self::class, 'serve' ), 1 ); // Kanonik yönlendirmeden önce.
		Rules::onChange( array( self::class, 'syncSecret' ) );
	}

	/**
	 * Sorgu değişkenini çekirdeğe tanıtır.
	 *
	 * @param mixed $vars Bilinen değişkenler.
	 * @return mixed
	 */
	public static function queryVars( $vars ) {
		if ( is_array( $vars ) ) {
			$vars[] = self::QUERY_VAR;
		}
		return $vars;
	}

	/**
	 * Anahtarı duran ayara uydurur: kapalıysa siler, açıksa (yoksa) oluşturur. Açık mı kararı olayın değerinden değil duran
	 * ayardan verilir; geç gelen bir "kapandı" daha yeni anahtarı silmez. Kapalıdan açığa geçişte anahtar her zaman yenidir:
	 * kapatırken silinememiş eski adres geri gelmez.
	 *
	 * @param Rules $was Değişiklikten önceki ayar.
	 */
	public static function syncSecret( Rules $was ): void {
		if ( ! Rules::load()->calendarFeedOn ) {
			delete_option( self::OPTION );
		} elseif ( ! $was->calendarFeedOn || '' === self::secret() ) {
			self::store();
		}
	}

	/**
	 * Abonelik adresi; kapalıyken ya da anahtar yazılamadıysa boş. Açıkken anahtar eksikse (elle silinmiş) oluşturur.
	 */
	public static function address(): string {
		if ( ! Rules::load()->calendarFeedOn ) {
			return '';
		}
		if ( '' === self::secret() ) {
			self::store();
		}
		$secret = self::secret();
		return '' === $secret ? '' : add_query_arg( self::QUERY_VAR, $secret, home_url( '/' ) );
	}

	/**
	 * Yeni adres üretir; eskisi o an geçersizdir. Kapalıyken hiçbir şey yazmaz, boş döner.
	 *
	 * @throws \RuntimeException Yazılamadı: eski adres hâlâ çalışıyor, "yeni adres hazır" denemez.
	 */
	public static function renew(): string {
		if ( ! Rules::load()->calendarFeedOn ) {
			return '';
		}
		if ( ! self::store() ) {
			throw new \RuntimeException( 'mhmappt_feed_secret' );
		}
		return self::address();
	}

	/**
	 * Gelen değer şu anki anahtar mı.
	 *
	 * @param mixed $given İstekteki ham değer.
	 */
	public static function accepts( $given ): bool {
		if ( ! is_string( $given ) || ! self::isSecret( $given ) || ! Rules::load()->calendarFeedOn ) {
			return false;
		}
		$secret = self::secret();
		return '' !== $secret && hash_equals( $secret, $given );
	}

	/**
	 * `?mhmappt_feed=…` isteğini yanıtlar.
	 */
	public static function serve(): void {
		$given = get_query_var( self::QUERY_VAR );
		if ( '' === $given ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- sayfa önbelleği eklentilerinin ortak sabiti.
		}
		if ( ! self::accepts( $given ) ) {
			OrderDisplay::notFound();
			return;
		}
		$body = self::body();
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="appointments.ics"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		Download::send( $body );
		exit;
	}

	/**
	 * Takvimin metni: son 30 günden başlayarak tüm kesin randevular.
	 */
	public static function body(): string {
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host  = '' !== $host ? $host : 'localhost';
		$name  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$name  = self::text( '' !== $name ? $name : $host );
		$names = Rules::load()->calendarFeedNames;
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//MHM//Temzilo//EN',
			'CALSCALE:GREGORIAN',
			'NAME:' . $name,
			'X-WR-CALNAME:' . $name,
			'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
			'X-PUBLISHED-TTL:PT1H',
		);
		$head  = count( $lines );
		$from  = Clock::now()->modify( '-' . self::PAST_DAYS . ' days' );
		$after = null;
		do {
			$rows = ReservationRepository::feedRows( $from, self::PAGE, $after );
			foreach ( $rows as $r ) {
				array_push( $lines, ...self::event( $r, $host, $names ) );
			}
			$n     = count( $rows );
			$after = $n ? $rows[ $n - 1 ] : null;
		} while ( self::PAGE === $n );

		if ( count( $lines ) === $head ) {
			// RFC 5545 §3.6: takvim en az bir bileşen taşır; randevusu olmayan mağazada bu UTC tanımıdır.
			array_push( $lines, 'BEGIN:VTIMEZONE', 'TZID:UTC', 'BEGIN:STANDARD', 'DTSTART:19700101T000000', 'TZOFFSETFROM:+0000', 'TZOFFSETTO:+0000', 'TZNAME:UTC', 'END:STANDARD', 'END:VTIMEZONE' );
		}
		$lines[] = 'END:VCALENDAR';
		return Ics::render( $lines );
	}

	/**
	 * Bir randevunun satırları. UID kimliktendir, belirteçten DEĞİL: elle eklenen randevuda belirteç tek başına müşterinin
	 * takvim dosyasını (ad, e-posta) açar.
	 *
	 * @param Reservation $r     Rezervasyon.
	 * @param string      $host  Sitenin adı.
	 * @param bool        $names Müşteri adı da yazılsın mı.
	 * @return list<string>
	 */
	private static function event( Reservation $r, string $host, bool $names ): array {
		$found   = null !== $r->orderId ? wc_get_order( $r->orderId ) : null;
		$order   = $found instanceof \WC_Order ? $found : null;
		$who     = $names ? Contact::of( $r, $order )['name'] : '';
		$summary = Ics::summary( $r );
		$notes   = array();
		if ( '' !== $who ) {
			$summary .= ' · ' . $who;
			/* translators: %s: customer name. */
			$notes[] = sprintf( __( 'Customer: %s', 'mhm-temzilo' ), $who );
		}
		if ( null !== $order ) {
			/* translators: %s: order number. */
			$notes[] = sprintf( __( 'Order #%s', 'mhm-temzilo' ), $order->get_order_number() );
		}
		$lines = array(
			'BEGIN:VEVENT',
			'UID:temzilo-' . $r->id . '@' . $host,
			'DTSTAMP:' . Ics::utc( $r->updatedAt ),
			'LAST-MODIFIED:' . Ics::utc( $r->updatedAt ),
			'DTSTART:' . Ics::utc( $r->startsAt ),
			'DTEND:' . Ics::utc( $r->endsAt ),
			'SEQUENCE:' . $r->sequence,
			'SUMMARY:' . self::text( $summary ),
		);
		if ( '' !== $r->locationText ) {
			$lines[] = 'LOCATION:' . self::text( $r->locationText );
		}
		if ( $notes ) {
			$lines[] = 'DESCRIPTION:' . self::text( implode( "\n", $notes ) );
		}
		array_push( $lines, 'STATUS:CONFIRMED', 'TRANSP:OPAQUE', 'END:VEVENT' );
		return $lines;
	}

	/**
	 * TEXT değeri. Adı müşteri yazar: satır sonu sayılabilen karakterler (denetim, U+0085, U+2028, U+2029) boşluğa döner.
	 * Bozuk UTF-8 onarılır; katlama onu boş satıra çevirirdi.
	 *
	 * @param string $s Metin.
	 */
	private static function text( string $s ): string {
		$s = str_replace( array( "\r\n", "\r" ), "\n", wp_scrub_utf8( $s ) );
		return Ics::text( (string) preg_replace( '/[\x00-\x09\x0B-\x1F\x7F\x{0085}\x{2028}\x{2029}]+/u', ' ', $s ) );
	}

	/**
	 * Duran anahtar; yoksa ya da bozuksa boş.
	 */
	private static function secret(): string {
		$stored = get_option( self::OPTION, '' );
		return is_string( $stored ) && self::isSecret( $stored ) ? $stored : '';
	}

	/**
	 * Yeni anahtar yazar.
	 */
	private static function store(): bool {
		return update_option( self::OPTION, bin2hex( random_bytes( 16 ) ), false );
	}

	/**
	 * Anahtar biçimi: 32 küçük harfli onaltılık basamak.
	 *
	 * @param string $s Değer.
	 */
	private static function isSecret( string $s ): bool {
		return 1 === preg_match( '/\A[0-9a-f]{32}\z/', $s );
	}
}
