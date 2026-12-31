<?php
/**
 * Yöneticinin siparişsiz randevusu: elle ekleme (`POST /admin/appointments`) ile CSV içe aktarma aynı kuralla karar verir ve
 * aynı satırı yazar.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Admin;

use MhmTemzilo\Availability\Calendars;
use MhmTemzilo\Availability\HoursSource;
use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\DuplicateException;
use MhmTemzilo\Reservation\HoldQuotaException;
use MhmTemzilo\Reservation\LockBusyException;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SlotTakenException;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- BookableProduct ve Rules alanları sözleşmeyle camelCase.

/**
 * Takvim seçimi ve yazma. Doluluğa `claim()` bakar.
 */
final class ManualBooking {

	/**
	 * Başlangıcı kabul eden takvimler; hiçbiri etmiyorsa neden (`SlotCalculator::adminRefusal`, ilk takvimin yanıtı).
	 *
	 * @param BookableProduct    $bp      Hizmet.
	 * @param \DateTimeImmutable $start   Başlangıç.
	 * @param \WP_REST_Request   $request İstek (`mhmtemzilo_calendars` süzgecine verilir).
	 * @param HoursSource|null   $hours   Birden çok satır denetleyenin paylaştığı kaynak (null = o gün burada okunur).
	 * @return array{calendars:list<int>,refusal:?string}
	 */
	public static function place( BookableProduct $bp, \DateTimeImmutable $start, \WP_REST_Request $request, ?HoursSource $hours = null ): array {
		$asked = Calendars::candidates(
			array(
				'product_id'   => $bp->productId,
				'variation_id' => $bp->variationId,
				'purpose'      => 'admin',
				'request'      => $request,
			)
		);
		if ( null === $hours && $start->getTimestamp() >= Clock::now()->getTimestamp() ) { // Geçmiş saat, saatlere bakmadan reddedilir.
			$day   = $start->setTimezone( wp_timezone() )->format( 'Y-m-d' );
			$hours = new HoursSource( $day, $day );
		}
		$calendars = array();
		$refusal   = null;
		foreach ( $asked as $calendar ) {
			$reason = SlotCalculator::adminRefusal( $bp->durationMin, $start, $bp->productId, $calendar, $hours );
			if ( null === $reason ) {
				$calendars[] = $calendar;
			}
			$refusal ??= $reason;
		}
		return array(
			'calendars' => $calendars,
			'refusal'   => $calendars ? null : ( $refusal ?? 'outside' ), // Takvim yoksa hizmet o saatte verilmiyor demektir.
		);
	}

	/**
	 * Onaylı, siparişsiz randevuyu yazar.
	 *
	 * @param \WC_Product          $wc        Ürün ya da varyasyon.
	 * @param BookableProduct      $bp        Hizmet.
	 * @param list<int>            $calendars Aday takvimler (`place()`).
	 * @param \DateTimeImmutable   $start     Başlangıç.
	 * @param array<string,string> $customer  name, phone, email (temizlenmiş).
	 * @param bool                 $notify    Müşteriye bildirim tercihi.
	 * @param array<string,mixed>  $extra     `claim()`'in içe aktarma anahtarları (quiet, import, line).
	 * @return int Rezervasyon.
	 * @throws SlotTakenException Saat dolu.
	 * @throws LockBusyException Kilit alınamadı.
	 * @throws HoldQuotaException Kota (siparişsiz onaylı randevuda oluşmaz).
	 * @throws DuplicateException Yalnız `import` ile: zaten kayıtlı.
	 */
	public static function claim( \WC_Product $wc, BookableProduct $bp, array $calendars, \DateTimeImmutable $start, array $customer, bool $notify, array $extra = array() ): int { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		return ReservationRepository::claim(
			array(
				'calendars'     => $calendars,
				'product_id'    => $bp->productId,
				'product_name'  => $wc->get_name(),
				'variation_id'  => $bp->variationId,
				'order_id'      => null,
				'slots'         => array( $start ),
				'duration'      => $bp->durationMin,
				'buffer'        => Rules::load()->bufferMin,
				'status'        => 'confirmed',
				'payment_state' => 'manual',
				'customer'      => $customer,
				'location'      => $bp->location,
				'notify'        => $notify,
				'purpose'       => 'admin',
			) + $extra
		)[0];
	}
}
