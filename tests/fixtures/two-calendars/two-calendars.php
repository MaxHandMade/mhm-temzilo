<?php
/**
 * Plugin Name: Two Calendars
 * Description: Test add-on for MHM Temzilo: a second calendar with its own working hours, busy periods and a choice at checkout.
 *
 * `docs/hooks.md`'ye bakılarak, dışarıdan bir geliştirici gibi yazılmıştır: MHM Temzilo'nun hiçbir sınıfını kullanmaz. Pakete
 * girmez; `TwoCalendarsTest` yükler, `tests/e2e/race-two-calendars.sh` yerel siteye mu-plugin olarak kurup kaldırır.
 *
 * Müşterinin seçimi üç yoldan geçer: saat listesine istek parametresiyle (`two_calendars_choice`), ödemeye Store API uzantı
 * verisiyle (`two-calendars.calendar`), oradan sipariş metasına. 0 = fark etmez.
 *
 * @package MhmTemzilo\Tests
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- ayrı eklenti, kendi öneki; mhmtemzilo adları MHM Temzilo'nun kancalarıdır.

/** Seçimin yazıldığı sipariş metası. */
const TWO_CALENDARS_META = '_two_calendars_choice';

/** 2. takvimin meşgul aralıkları: `from` ve `to` (ISO 8601). */
const TWO_CALENDARS_BUSY = 'two_calendars_busy';

/** Kancalar. Aynı kancayı iki kez eklemez; testler yeniden çağırır. */
function two_calendars_hooks(): void {
	add_filter( 'mhmtemzilo_calendars', 'two_calendars_answer', 10, 2 );
	add_filter( 'mhmtemzilo_weekly_hours', 'two_calendars_hours', 10, 2 );
	add_filter( 'mhmtemzilo_busy_times', 'two_calendars_busy', 10, 2 );
	add_action( 'woocommerce_store_api_checkout_update_order_from_request', 'two_calendars_remember', 5, 2 );
	if ( did_action( 'woocommerce_blocks_loaded' ) ) {
		two_calendars_schema();
	} else {
		add_action( 'woocommerce_blocks_loaded', 'two_calendars_schema' );
	}
}

/** WooCommerce, ödeme isteğindeki kayıtsız uzantı verisini atar. */
function two_calendars_schema(): void {
	woocommerce_store_api_register_endpoint_data(
		array(
			'endpoint'        => 'checkout',
			'namespace'       => 'two-calendars',
			'schema_callback' => static fn(): array => array(
				'calendar' => array(
					'description' => 'Chosen calendar, 0 for any.',
					'type'        => array( 'integer', 'null' ),
					'context'     => array( 'view', 'edit' ),
				),
			),
			'schema_type'     => ARRAY_A,
		)
	);
}

/**
 * Seçim siparişe yazılır. Veri taşımayan istek (kayıtlı siparişin ödenmesi) eski seçimi değiştirmez.
 *
 * @param WC_Order        $order   Sipariş; WooCommerce kaydeder.
 * @param WP_REST_Request $request Ödeme isteği.
 */
function two_calendars_remember( $order, $request ): void {
	$choice = $request['extensions']['two-calendars']['calendar'] ?? null;
	if ( null !== $choice ) {
		$order->update_meta_data( TWO_CALENDARS_META, (int) $choice );
	}
}

/**
 * Seçilen takvim, seçim yoksa ikisi de. Sipariş varsa yalnız siparişe bakılır: ikinci soruda istek yoktur.
 *
 * @param int[]               $calendars Takvimler.
 * @param array<string,mixed> $context   Bağlam.
 * @return int[]
 */
function two_calendars_answer( $calendars, $context ) {
	$choice = $context['order'] ? $context['order']->get_meta( TWO_CALENDARS_META ) : ( $context['request']['two_calendars_choice'] ?? 0 );
	return in_array( (int) $choice, array( 1, 2 ), true ) ? array( (int) $choice ) : array( 1, 2 );
}

/**
 * 2. takvimin saatleri: her gün 11:00–13:00 ve 14:15–19:15.
 *
 * @param array<int,mixed>    $week    Haftalık saatler.
 * @param array<string,mixed> $context Bağlam.
 * @return array<int,mixed>
 */
function two_calendars_hours( $week, $context ) {
	if ( 2 !== $context['calendar'] ) {
		return $week;
	}
	$day = array(
		array(
			'from' => '11:00',
			'to'   => '13:00',
		),
		array(
			'from' => '14:15',
			'to'   => '19:15',
		),
	);
	return array_fill( 0, 7, $day );
}

/**
 * 2. takvimin sorulan aralığa düşen meşgul saatleri.
 *
 * @param array<int,mixed>    $busy    Meşgul saatler.
 * @param array<string,mixed> $context Bağlam.
 * @return array<int,mixed>
 */
function two_calendars_busy( $busy, $context ) {
	foreach ( 2 === $context['calendar'] ? (array) get_option( TWO_CALENDARS_BUSY, array() ) : array() as $period ) {
		$from = new DateTimeImmutable( $period['from'] );
		$to   = new DateTimeImmutable( $period['to'] );
		if ( $from < $context['to'] && $to > $context['from'] ) {
			$busy[] = array(
				'from' => $from,
				'to'   => $to,
			);
		}
	}
	return $busy;
}

/**
 * Meşgul saatleri kaydeder; saat listesi yenilensin diye haber verir.
 *
 * @param array<int,array{from:string,to:string}> $periods Aralıklar (ISO 8601).
 */
function two_calendars_save_busy( array $periods ): void {
	update_option( TWO_CALENDARS_BUSY, $periods );
	do_action( 'mhmtemzilo_flush_availability' );
}

two_calendars_hooks();
