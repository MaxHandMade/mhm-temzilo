<?php
/**
 * Herkese açık müsaitlik REST ucu: GET /mhmtemzilo/v1/availability.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Availability;

use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\Capacity;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Support\RateLimit;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- BookableProduct alan adları sözleşmeyle camelCase.

/**
 * Yanıt yalnız beyaz listedeki alanları taşır (kök: timezone, tz_label, days, slots; gün: date, open, free; dilim: start, label; kapasite > 1 iken ayrıca seatsLeft, capacity).
 * Dilime başka alan yalnız `mhmtemzilo_availability_slot` süzgecinden gelir (K8). Rezervasyon ya da müşteri kimliği hiçbir koşulda
 * yanıta girmez.
 */
final class RestController {

	public const REST_NAMESPACE = 'mhmtemzilo/v1';
	public const ROUTE          = '/availability';

	/** Sürüm sayacı seçeneği; birim tablosu ürünler arasında ortak olduğu için tek genel sayaç. */
	public const VERSION_OPTION = 'mhmappt_avail_ver';

	/** IP başına dakikada en çok istek. */
	private const RATE_LIMIT = 60;

	/** Yanıt önbellek ömrü (sn). */
	private const CACHE_TTL = 60;

	/**
	 * Uç ve önbellek geçersiz kılma kancalarını kaydeder.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'mhmtemzilo_reservation_status', array( self::class, 'bump_version' ), 10, 4 );
		add_action( 'mhmtemzilo_reservation_rescheduled', array( self::class, 'bump_version' ), 10, 3 );
		add_action( 'mhmtemzilo_schedule_changed', array( self::class, 'bump_version' ), 10, 0 );
		// K9: kapasiteyi değiştiren taraf (ürün kaydı dışında bir yazma) önbelleği bu eylemle geçersiz kılar.
		add_action( 'mhmtemzilo_flush_availability', array( self::class, 'bump_version' ), 10, 0 );
	}

	/**
	 * İç dilimleri yanıt biçimine çevirir: `start` + `label` (+ varsa `end`, 1.3.1); kapasite 1'den büyükse ayrıca `seatsLeft` + `capacity` (kapasite 1'de
	 * yanıt 1.0.3'ün anahtar kümesi + 1.3.1'den beri `end`; etiket site saat biçiminde, K8 `H:i` sitede sınanır). Başka alan yalnız `mhmtemzilo_availability_slot` süzgecinden gelir; süzgeç dizi
	 * dönmezse dilim değişmeden kalır.
	 *
	 * @param list<array{start:string,label:string,end?:string,seatsLeft:int}> $slots     İç dilimler (`SlotCalculator::seatSlots` / `adminSlots`).
	 * @param int                                                              $capacity  Ürünün şimdiki kapasitesi.
	 * @param int                                                              $product_id Ebeveyn ürün.
	 * @return list<array<string,mixed>>
	 */
	public static function slot_payload( array $slots, int $capacity, int $product_id ): array {
		$out = array();
		foreach ( $slots as $s ) {
			$slot = array(
				'start' => $s['start'],
				'label' => $s['label'],
			);
			if ( isset( $s['end'] ) ) {
				$slot['end'] = $s['end']; // 1.3.1: bitiş, site saat biçiminde (12 saatlik etiket tarayıcıda çözülemez).
			}
			if ( $capacity > 1 ) {
				$slot['seatsLeft'] = $s['seatsLeft'];
				$slot['capacity']  = $capacity;
			}
			$filtered = apply_filters( 'mhmtemzilo_availability_slot', $slot, $s['seatsLeft'], $capacity, $product_id );
			$out[]    = is_array( $filtered ) ? $filtered : $slot;
		}
		return $out;
	}

	/**
	 * Rotayı kaydeder.
	 */
	public static function routes(): void {
		$date = array(
			'type'              => 'string',
			'validate_callback' => array( self::class, 'validate_date' ),
		);
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'handle' ),
				// Herkese açık: yanıt yalnız tarih/sayı/saat taşır; müşteri ya da rezervasyon kimliği (PII) YOKTUR.
				'permission_callback' => '__return_true',
				'args'                => array(
					'product'   => array(
						'type'              => 'integer',
						'required'          => true,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
					'variation' => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'from'      => $date,
					'to'        => $date,
					'day'       => $date,
				),
			)
		);
	}

	/**
	 * Y-m-d biçimi ve gerçek takvim günü.
	 *
	 * @param mixed $value Değer.
	 */
	public static function validate_date( $value ): bool {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * Genel sürüm sayacını artırır (önbellek anahtarlarını eskitir). Olay bağımsız değişkenleri yok sayılır.
	 *
	 * @param mixed ...$args Olay bağımsız değişkenleri.
	 */
	public static function bump_version( ...$args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- kanca imzası: birden çok eyleme bağlı, bağımsız değişkenleri gerekmez.
		update_option( self::VERSION_OPTION, self::version() + 1, true );
	}

	/**
	 * İstek işleyici.
	 *
	 * @param \WP_REST_Request $request İstek.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle( \WP_REST_Request $request ) {
		// 1) Hız sınırı, önbellek aramasından ÖNCE.
		if ( ! RateLimit::hit( 'avail', RateLimit::ip(), self::RATE_LIMIT, 60 ) ) {
			return new \WP_Error( 'mhmtemzilo_rate_limited', __( 'Too many requests. Please try again in a moment.', 'mhm-temzilo' ), array( 'status' => 429 ) );
		}

		// 2) Ürün: randevulu ve yayında olmalı.
		$product = self::resolve_product( (int) $request['product'], (int) $request['variation'] );
		if ( null === $product ) {
			return new \WP_Error( 'mhmtemzilo_not_found', __( 'Product not found.', 'mhm-temzilo' ), array( 'status' => 404 ) );
		}

		// 3) Tarihler.
		$tz    = wp_timezone();
		$now   = Clock::now()->setTimezone( $tz );
		$today = $now->format( 'Y-m-d' );
		$day   = (string) ( $request['day'] ?? '' );
		$from  = (string) ( $request['from'] ?? '' );
		$to    = (string) ( $request['to'] ?? '' );
		if ( '' !== $day ) {
			$from = '' === $from ? $day : $from;
			$to   = '' === $to ? $day : $to;
		}
		$from = '' === $from ? $today : $from;
		if ( '' === $to ) {
			$to = $now->modify( '+' . $product->horizonDays . ' days' )->format( 'Y-m-d' );
		}
		foreach ( array( $from, $to, $day ) as $d ) {
			if ( '' !== $d && $d < $today ) {
				return new \WP_Error( 'mhmtemzilo_past_date', __( 'Past dates cannot be requested.', 'mhm-temzilo' ), array( 'status' => 400 ) );
			}
		}
		if ( $to < $from ) {
			return new \WP_Error( 'mhmtemzilo_bad_range', __( 'The end date cannot be before the start date.', 'mhm-temzilo' ), array( 'status' => 400 ) );
		}

		// Anahtar uzayı sınırlı kalsın: yalnız kırpılmış etkin değerler kullanılır, ufuk ötesi hiç önbelleğe girmez.
		$last = $now->modify( '+' . $product->horizonDays . ' days' )->format( 'Y-m-d' );
		if ( $from > $last ) {
			return new \WP_REST_Response( self::empty_body() );
		}
		$to = min( $to, $last, ( new \DateTimeImmutable( $from, $tz ) )->modify( '+61 days' )->format( 'Y-m-d' ) );
		if ( '' !== $day && $day > $last ) {
			$day = '';
		}

		// 4) Takvimler ve önbellek: liste anahtara girer, iki farklı liste aynı yanıtı paylaşmaz.
		$calendars = Calendars::candidates(
			array(
				'product_id'   => $product->productId,
				'variation_id' => $product->variationId,
				'request'      => $request,
			)
		);

		$key    = sprintf( 'mhmappt_avail_%d_%d-%s-%s-%s_%s_%d', $product->productId, $product->variationId, $from, $to, $day, substr( md5( implode( ',', $calendars ) ), 0, 12 ), self::version() );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return new \WP_REST_Response( $cached );
		}

		// Kapasite istek başına bir kez (ebeveyn ürün; varyasyon aynı ürün, K3).
		$capacity = Capacity::forProduct( $product->productId );
		$body     = array(
			'timezone' => wp_timezone_string(),
			'tz_label' => self::tz_label(),
			'days'     => SlotCalculator::days( $product, $calendars, $from, $to, $capacity ),
			'slots'    => '' === $day ? array() : self::slot_payload( SlotCalculator::seatSlots( $product, $calendars, $day, $capacity ), $capacity, $product->productId ),
		);
		set_transient( $key, $body, self::CACHE_TTL );
		return new \WP_REST_Response( $body );
	}

	/**
	 * Randevulu ve yayında ürünü bulur; aksi null.
	 *
	 * @param int $product_id   Ürün.
	 * @param int $variation_id Varyasyon (0 = yok).
	 */
	private static function resolve_product( int $product_id, int $variation_id ): ?BookableProduct {
		$parent = wc_get_product( $product_id );
		if ( ! $parent || $parent->is_type( 'variation' ) || 'publish' !== get_post_status( $product_id ) || '' !== (string) get_post_field( 'post_password', $product_id ) ) {
			return null;
		}
		if ( 0 === $variation_id ) {
			return BookableProduct::from( $parent );
		}
		$variation = wc_get_product( $variation_id );
		if ( ! $variation || $variation->get_parent_id() !== $product_id || 'publish' !== get_post_status( $variation_id ) ) {
			return null;
		}
		return BookableProduct::from( $variation );
	}

	/**
	 * Ufuk ötesi istek için boş yanıt (önbelleğe girmez).
	 *
	 * @return array{timezone:string,tz_label:string,days:array<never>,slots:array<never>}
	 */
	private static function empty_body(): array {
		return array(
			'timezone' => wp_timezone_string(),
			'tz_label' => self::tz_label(),
			'days'     => array(),
			'slots'    => array(),
		);
	}

	/** Önbellek anahtarı sürümü. */
	private static function version(): int {
		return (int) get_option( self::VERSION_OPTION, 0 );
	}

	/** Ör. "Europe/Istanbul (UTC+03:00)". */
	public static function tz_label(): string {
		$offset = wp_timezone()->getOffset( Clock::now() );
		$sign   = $offset < 0 ? '-' : '+';
		$abs    = abs( $offset );
		return sprintf( '%s (UTC%s%02d:%02d)', wp_timezone_string(), $sign, intdiv( $abs, 3600 ), intdiv( $abs % 3600, 60 ) );
	}
}
