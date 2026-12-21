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
	/** Belirsiz (sipariş yok, ödenmemiş, elle eklenmiş): genel cümle. */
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
				$kind = self::REFUND;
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
	 * Randevunun payı = kalem toplamı (indirim sonrası, vergi dahil) / adet, AŞAĞI yuvarlanır. Kanıtlanamıyorsa null:
	 * siparişte önceki iade var, kalem yok, adet satır sayısıyla uyuşmuyor ya da pay iade edilebilir tutarı aşıyor.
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
		$rows = array_filter(
			ReservationRepository::forOrder( $o->get_id() ),
			static fn( Reservation $x ): bool => $x->orderItemId === $r->orderItemId && 'superseded' !== $x->status
		);
		$qty  = (int) $item->get_quantity();
		if ( $qty < 1 || count( $rows ) !== $qty ) {
			return null;
		}
		$unit  = 10 ** wc_get_price_decimals();
		$share = ( (float) $item->get_total() + (float) $item->get_total_tax() ) / $qty;
		$share = floor( round( $share * $unit, 4 ) ) / $unit; // İç round: 19,9 kayan nokta yüzünden 19,89 olmasın.
		return $share > 0.0 && $share <= (float) $o->get_remaining_refund_amount() ? $share : null;
	}
}
