<?php
/**
 * Müşteri kendi kendine hizmet politikası: iptal ve taşıma kararı (spec §3.2.2).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\SelfService;

use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\EventLog;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- alan ve yöntem adları sözleşmeyle camelCase (spec §3.2).

/**
 * Salt okunur karar katmanı; hiçbir şey yazmaz.
 */
final class Policy {

	public const CANCEL     = 'cancel';
	public const RESCHEDULE = 'reschedule';

	/**
	 * Müşteri e-postasındaki "View or change" bağlantısı için: kendi kendine hizmet açık ve iptal ya da taşıma izinli mi.
	 * Kapalıyken `decide()` hiç çağrılmaz (e-posta çiziminde süzgeç/okuma yükü olmasın).
	 *
	 * @param Reservation    $r Rezervasyon.
	 * @param \WC_Order|null $o Sipariş.
	 */
	public static function canManage( Reservation $r, ?\WC_Order $o ): bool {
		if ( ! ( self::changeRules( $r )['on'] ?? Rules::load()->selfServiceOn ) ) {
			return false;
		}
		return self::decide( $r, self::CANCEL, $o )->allowed || self::decide( $r, self::RESCHEDULE, $o )->allowed;
	}

	/**
	 * Eylem için karar verir.
	 *
	 * @param Reservation    $r      Rezervasyon.
	 * @param string         $action `cancel` | `reschedule`.
	 * @param \WC_Order|null $o    Sipariş.
	 */
	public static function decide( Reservation $r, string $action, ?\WC_Order $o ): Decision {
		$bp       = self::product( $r );
		$decision = self::evaluate( $r, $action, $o, $bp );

		/**
		 * Kararı yalnız daraltır: `false` dönerse eylem reddedilir; `true` hiçbir şeyi açmaz.
		 *
		 * @param bool        $allowed Karar izin mi.
		 * @param Reservation $r       Rezervasyon.
		 * @param string      $action  `cancel` | `reschedule`.
		 * @param string      $reason  Ret gerekçesi (izinde boş).
		 */
		$filtered = apply_filters( 'mhmtemzilo_self_service_allowed', $decision->allowed, $r, $action, $decision->reason );
		if ( $decision->allowed && true !== $filtered ) {
			return Decision::deny( 'disabled', $decision->deadline );
		}
		return $decision;
	}

	/**
	 * Müşterinin kullandığı değişiklik hakkı: kendi taşımaları ve yöneticinin "Count this as a change (the customer asked)"
	 * işaretiyle yaptığı taşımalar. Mağazanın kendi isteğiyle yaptığı (işaretsiz) taşıma hakkı azaltmaz.
	 *
	 * @param int $id Rezervasyon.
	 */
	public static function customerChanges( int $id ): int {
		return EventLog::customerChanges( $id );
	}

	/**
	 * Siparişin herhangi bir randevusu için iptal ya da taşıma izinli mi.
	 *
	 * @param \WC_Order $o Sipariş.
	 */
	public static function anyAllowed( \WC_Order $o ): bool {
		foreach ( ReservationRepository::forOrder( $o->get_id() ) as $r ) {
			if ( self::decide( $r, self::CANCEL, $o )->allowed || self::decide( $r, self::RESCHEDULE, $o )->allowed ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Süzgeçsiz çekirdek karar.
	 *
	 * @param Reservation          $r      Rezervasyon.
	 * @param string               $action Eylem.
	 * @param \WC_Order|null       $o      Sipariş.
	 * @param BookableProduct|null $bp   Ürün (yoksa null).
	 */
	private static function evaluate( Reservation $r, string $action, ?\WC_Order $o, ?BookableProduct $bp ): Decision {
		$rules = Rules::load();
		$own   = self::changeRules( $r );
		if ( ! ( $own['on'] ?? $rules->selfServiceOn ) ) {
			return Decision::deny( 'disabled' );
		}
		if ( null === $r->orderId || null === $o ) {
			return Decision::deny( 'no_order' );
		}
		if ( 'confirmed' !== $r->status ) {
			return Decision::deny( 'not_confirmed' );
		}
		if ( ReservationRepository::isAnonymised( $r->id ) || in_array( $o->get_status(), array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			return Decision::deny( 'disabled' );
		}

		if ( self::CANCEL === $action ) {
			if ( ! $rules->selfCancelOn ) {
				return Decision::deny( 'disabled' );
			}
			return self::cutoff( $r, $own['cancel'] );
		}
		if ( self::RESCHEDULE !== $action ) {
			return Decision::deny( 'disabled' );
		}

		$deadline = $r->startsAt->modify( '-' . $own['reschedule'] . ' hours' );
		if ( Clock::now() > $deadline ) {
			return Decision::deny( 'past_cutoff', $deadline );
		}
		if ( self::customerChanges( $r->id ) >= $rules->maxCustomerReschedules ) {
			return Decision::deny( 'changes_used', $deadline );
		}
		if ( null === $bp ) {
			return Decision::deny( 'product_unavailable', $deadline );
		}
		// Ürünün süresi randevudan sonra değiştiyse müşteri ızgarası uyuşmaz; yönetici yolu açık kalır.
		if ( (int) ( ( $r->endsAt->getTimestamp() - $r->startsAt->getTimestamp() ) / 60 ) !== $bp->durationMin ) {
			return Decision::deny( 'product_changed', $deadline );
		}
		return Decision::allow( $deadline );
	}

	/**
	 * Kesim anına göre izin ya da `past_cutoff`.
	 *
	 * @param Reservation $r     Rezervasyon.
	 * @param int         $hours Kesim (saat).
	 */
	private static function cutoff( Reservation $r, int $hours ): Decision {
		$deadline = $r->startsAt->modify( '-' . $hours . ' hours' );
		return Clock::now() <= $deadline ? Decision::allow( $deadline ) : Decision::deny( 'past_cutoff', $deadline );
	}

	/**
	 * Rezervasyonun şimdiki randevulu ürünü; yoksa null.
	 *
	 * @param Reservation $r Rezervasyon.
	 */
	private static function product( Reservation $r ): ?BookableProduct {
		$p = wc_get_product( $r->variationId ? $r->variationId : $r->productId );
		return $p ? BookableProduct::from( $p ) : null;
	}

	/**
	 * Ürünün müşteri değişikliği kuralları: randevuya kapatılmış üründe de kendi ayarı geçer; silinmiş üründe genel ayar.
	 *
	 * @param Reservation $r Rezervasyon.
	 * @return array{on:?bool,cancel:int,reschedule:int}
	 */
	private static function changeRules( Reservation $r ): array {
		$p = wc_get_product( $r->productId );
		return BookableProduct::changeRules( $p instanceof \WC_Product ? $p : null );
	}
}
