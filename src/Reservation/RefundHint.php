<?php
/**
 * İptal sonrası mağazaya iade yönlendirmesi (1.4.0).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Reservation;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Reservation alanları ve yöntemler sözleşmeyle camelCase.

/**
 * Salt okunur: iade OLUŞTURMAZ, para hareketi yapmaz. Yönetici e-postası, sipariş notu ve randevu ayrıntısı aynı cümleyi
 * buradan alır.
 */
final class RefundHint {

	/** Ödeme alındı: iade mağazanın kararı. */
	public const REFUND = 'refund';
	/** İşletmede ödenecekti. */
	public const ON_SITE = 'on_site';
	/** Ücretsiz sipariş. */
	public const NONE = 'none';
	/** Belirsiz (sipariş yok, ödenmemiş, elle eklenmiş) ya da parası zaten iade edilmiş: genel cümle. */
	public const CHECK = 'check';

	/**
	 * Durum ve (yalnız `refund` + kanıtlanabiliyorsa) randevunun payı.
	 *
	 * @param Reservation    $r Rezervasyon.
	 * @param \WC_Order|null $o Sipariş.
	 * @return array{kind:string,amount:?float}
	 */
	public static function for( Reservation $r, ?\WC_Order $o ): array {
		$kind = self::CHECK;
		if ( null !== $o ) {
			if ( 'paid' === $r->paymentState ) {
				$kind = self::settled( $r, $o ) ? self::CHECK : self::REFUND;
			} elseif ( 'on_site' === $r->paymentState ) {
				$kind = self::ON_SITE;
			} elseif ( 'free' === $r->paymentState && (float) $o->get_total() <= 0.0 ) {
				$kind = self::NONE;
			}
		}
		return array(
			'kind'   => $kind,
			'amount' => self::REFUND === $kind && null !== $o ? self::share( $r, $o ) : null,
		);
	}

	/**
	 * Müşteriye "ödemen otomatik iade edilmez" denecek mi: ödeme alınmadıysa (ücretsiz ya da işletmede ödenecek) denmez.
	 *
	 * @param Reservation    $r Rezervasyon.
	 * @param \WC_Order|null $o Sipariş.
	 */
	public static function customerNote( Reservation $r, ?\WC_Order $o ): bool {
		return ! in_array( self::for( $r, $o )['kind'], array( self::NONE, self::ON_SITE ), true );
	}

	/**
	 * Mağazaya gösterilen cümle (düz metin; tutar biliniyorsa eklenir).
	 *
	 * @param Reservation    $r Rezervasyon.
	 * @param \WC_Order|null $o Sipariş.
	 */
	public static function sentence( Reservation $r, ?\WC_Order $o ): string {
		$hint = self::for( $r, $o );
		switch ( $hint['kind'] ) {
			case self::REFUND:
				$text = __( 'The customer paid for this booking. Refund it in WooCommerce if your policy allows it.', 'mhm-temzilo' );
				if ( null !== $hint['amount'] && null !== $o ) {
					/* translators: %s: money amount with currency, e.g. "€50.00". */
					$text .= ' ' . sprintf( __( 'This booking\'s share of the order: %s.', 'mhm-temzilo' ), self::format( $hint['amount'], $o ) );
				}
				return $text;
			case self::ON_SITE:
				return __( 'No payment will be collected on site.', 'mhm-temzilo' );
			case self::NONE:
				return __( 'No payment was taken for this booking, so there is nothing to refund.', 'mhm-temzilo' );
			default:
				return __( 'The order itself was not changed; refund it in WooCommerce if needed.', 'mhm-temzilo' );
		}
	}

	/**
	 * Sipariş para biriminde düz metin tutar.
	 *
	 * @param float     $amount Tutar.
	 * @param \WC_Order $o      Sipariş.
	 */
	public static function format( float $amount, \WC_Order $o ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $o->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Bu randevunun parası iade edilmiş görünüyor mu? Kalemin iptal edilmiş ödenmiş randevuları kadar adet ya da onların payı
	 * kadar tutar iade edildiyse evet. Kalem belirtmeyen iade kiminki bilinemez: payı karşılıyorsa çift iade önermemek için
	 * bu randevunun sayılır.
	 *
	 * @param Reservation $r     Rezervasyon.
	 * @param \WC_Order   $o     Sipariş.
	 * @param int|null    $since İptal anı (unix). Verilirse o andan sonraki iade, tutarı düşük de olsa (mağaza kesinti yapabilir) bir randevuyu kapatır.
	 */
	public static function settled( Reservation $r, \WC_Order $o, ?int $since = null ): bool {
		$refunds = $o->get_refunds();
		if ( ! $refunds ) {
			return false;
		}
		$item = null === $r->orderItemId ? null : $o->get_item( $r->orderItemId );
		$due  = $item instanceof \WC_Order_Item_Product ? self::unit( $item ) : null;
		$rows = array_filter(
			ReservationRepository::forOrder( $o->get_id() ),
			static fn( Reservation $x ): bool => $x->orderItemId === $r->orderItemId && 'cancelled' === $x->status && 'paid' === $x->paymentState
		);
		$sold = $item instanceof \WC_Order_Item_Product ? max( 1, (int) $item->get_quantity() ) : PHP_INT_MAX;
		$want = min( $sold, max( 1, count( $rows ) ) ); // Satılan adetten fazlası iade edilemez.

		$half   = 0.5 / 10 ** wc_get_price_decimals(); // Yarım kuruş payı: kayan nokta toplamı eşitliği kaçırmasın.
		$units  = 0;
		$amount = 0.0;
		foreach ( $refunds as $refund ) {
			$created = $refund->get_date_created();
			$after   = null !== $since && null !== $created && $created->getTimestamp() >= $since;
			$lines   = $refund->get_items( array( 'line_item', 'fee', 'shipping' ) );
			if ( $after && ( ! $lines || null === $r->orderItemId ) ) {
				return true;
			}
			if ( ! $lines ) {
				$amount += (float) $refund->get_amount();
				continue;
			}
			foreach ( $lines as $line ) {
				if ( null === $r->orderItemId || ! $line instanceof \WC_Order_Item_Product || absint( $line->get_meta( '_refunded_item_id' ) ) !== $r->orderItemId ) {
					continue;
				}
				$back    = abs( (float) $line->get_total() + (float) $line->get_total_tax() );
				$whole   = null !== $due && $due > 0.0 ? (int) floor( ( $back + $half ) / $due ) : 0; // Adetsiz yazılmış tam tutar.
				$units  += max( (int) abs( $line->get_quantity() ), $whole, (int) $after );
				$amount += $back;
			}
		}
		return $units >= $want || ( null !== $due && $due > 0.0 && $amount + $half >= $due * $want );
	}

	/**
	 * Sipariş yeniden etkinleşti: önceki iadeler, geri alınacak satırların (`$candidates`) parasını mı karşılıyor?
	 * Siparişte tek randevulu kalem vardır. İlk uyan kural karar verir; anlaşılmıyorsa tahmin edilmez, mağazaya sorulur.
	 * Kabul edilen sınır: iade edilen adet önce kişinin iptal ettiği saate sayılır.
	 *
	 * @param list<Reservation> $candidates Süresi dolmuş ya da siparişle birlikte iptal edilmiş satırlar.
	 * @param \WC_Order         $o          Sipariş (taze okunmuş).
	 * @return string `none` (hepsi müşterinin) | `all` (hepsinin parası dönmüş) | `unclear`.
	 */
	public static function covers( array $candidates, \WC_Order $o ): string { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$refunds = $o->get_refunds();
		if ( ! $refunds || ! $candidates ) {
			return 'none';
		}
		$line = $candidates[0]->orderItemId;
		$item = null === $line ? null : $o->get_item( $line );
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return 'unclear';
		}
		$sold  = max( 1, (int) $item->get_quantity() );
		$price = self::unit( $item );
		$half  = 0.5 / 10 ** wc_get_price_decimals(); // Yarım kuruş payı (kayan nokta).

		$units   = 0;
		$no_qty  = 0.0; // Kaleme adetsiz yazılmış tutarlar.
		$no_line = 0.0; // Hiçbir kaleme yazılmamış iadeler.
		$money   = 0.0; // Kaleme yazılmış tutarların tümü.
		foreach ( $refunds as $refund ) {
			$lines = $refund->get_items( array( 'line_item', 'fee', 'shipping' ) );
			if ( ! $lines ) {
				$no_line += (float) $refund->get_amount();
				continue;
			}
			foreach ( $lines as $l ) {
				if ( ! $l instanceof \WC_Order_Item_Product || absint( $l->get_meta( '_refunded_item_id' ) ) !== $line ) {
					continue;
				}
				$qty    = (int) abs( $l->get_quantity() );
				$back   = abs( (float) $l->get_total() + (float) $l->get_total_tax() );
				$units += $qty;
				$money += $back;
				if ( 0 === $qty ) {
					$no_qty += $back;
				}
			}
		}
		$whole  = $price > 0.0 ? (int) floor( ( $no_qty + $half ) / $price ) : 0;
		$units += $whole;
		$rest   = $no_qty - $whole * $price + $no_line;
		// `all` sessizdir: adet dönmüş ama parası eksikse (kesinti yapılmış ya da tutar elle değiştirilmiş) mağazaya sorulur.
		$all = $money + $half >= min( $units, $sold ) * $price ? 'all' : 'unclear';

		if ( $units >= $sold ) {
			return $all;
		}
		if ( $price > 0.0 && $rest + $half >= $price ) {
			return 'unclear';
		}
		if ( 0 === $units ) {
			return 'none'; // Jest iadesi.
		}
		$rows = array_filter(
			ReservationRepository::forOrder( $o->get_id() ),
			static fn( Reservation $x ): bool => $x->orderItemId === $line && 'superseded' !== $x->status
		);
		if ( count( $rows ) !== $sold ) {
			return 'unclear';
		}
		$closed = count(
			array_filter(
				$rows,
				static fn( Reservation $x ): bool => 'cancelled' === $x->status && in_array( EventLog::lastCancel( $x->id )['reason'] ?? null, array( 'admin', 'customer' ), true )
			)
		);
		if ( $units <= $closed ) {
			return 'none';
		}
		return $units - $closed >= count( $candidates ) ? $all : 'unclear';
	}

	/**
	 * Randevunun payı = kalem toplamı (indirim sonrası, vergi dahil) / adet, AŞAĞI yuvarlanır. Kanıtlanamıyorsa null:
	 * siparişte önceki iade ya da eksi ücret (sipariş düzeyinde indirim) var, kalem yok, adet satır sayısıyla uyuşmuyor ya da pay iade edilebilir tutarı aşıyor.
	 * Sipariş toplamı hiçbir zaman önerilmez: tam iade siparişin BÜTÜN randevularını iptal eder (`PaymentListener`).
	 *
	 * @param Reservation $r Rezervasyon.
	 * @param \WC_Order   $o Sipariş.
	 */
	private static function share( Reservation $r, \WC_Order $o ): ?float {
		if ( null === $r->orderItemId || $o->get_refunds() ) {
			return null;
		}
		$item = $o->get_item( $r->orderItemId );
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return null;
		}
		foreach ( $o->get_fees() as $fee ) {
			if ( (float) $fee->get_total() < 0.0 ) {
				return null;
			}
		}
		$rows = array_filter(
			ReservationRepository::forOrder( $o->get_id() ),
			static fn( Reservation $x ): bool => $x->orderItemId === $r->orderItemId && 'superseded' !== $x->status
		);
		if ( count( $rows ) !== (int) $item->get_quantity() ) {
			return null;
		}
		$share = self::unit( $item );
		return $share > 0.0 && $share <= (float) $o->get_remaining_refund_amount() ? $share : null;
	}

	/**
	 * Kalemin adet başına tutarı (vergi dahil), aşağı yuvarlanmış; adet yoksa 0.
	 *
	 * @param \WC_Order_Item_Product $item Kalem.
	 */
	private static function unit( \WC_Order_Item_Product $item ): float {
		$qty = (int) $item->get_quantity();
		if ( $qty < 1 ) {
			return 0.0;
		}
		$scale = 10 ** wc_get_price_decimals();
		$share = ( (float) $item->get_total() + (float) $item->get_total_tax() ) / $qty;
		return floor( round( $share * $scale, 4 ) ) / $scale; // İç round: 19,9 kayan nokta yüzünden 19,89 olmasın.
	}
}
