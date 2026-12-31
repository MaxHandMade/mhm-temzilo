<?php
/**
 * Sipariş sonrası müşteri ve yönetici görünümü (spec §6.5, kare 4).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Front;

use MhmTemzilo\Admin\Menu;
use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Checkout\BlockRegistration;
use MhmTemzilo\Notify\Emails;
use MhmTemzilo\Notify\Format;
use MhmTemzilo\Notify\Ics;
use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\RefundHint;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\SelfService\Decision;
use MhmTemzilo\SelfService\Policy;
use MhmTemzilo\SelfService\Token;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Support\Download;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Reservation alanları ve yöntemler sözleşmeyle camelCase.

/**
 * 1. Teşekkür sayfası + Hesabım → sipariş ayrıntısı: `woocommerce_order_details_after_order_table` kartı
 *    (`templates/front/appointment-card.php`, temada `woocommerce/front/appointment-card.php` ile ezilir).
 * 2. Korumalı takvim dosyası ucu `?mhmappt_ics={token}[&mhmappt_key={sipariş anahtarı}]` (ikisi de `query_vars` ile
 *    kayıtlı, `get_query_var()` ile okunur): belirteç `hash_equals`; siparişli
 *    randevuda ayrıca sipariş sahibi ya da eşleşen sipariş anahtarı; elle eklenen (siparişsiz) randevuda yalnız 32 hex
 *    belirteç. Her uyuşmazlık aynı 404 (belirtecin var olup olmadığı sızmaz).
 * 3. Kalem metası: `_mhmappt_label` görünür ("Appointment"), diğer `_mhmappt_*` yönetici listesinden gizli.
 * 4. Yönetici sipariş ekranı: "Randevu" kutusu (klasik yazı ekranı ve HPOS ekranı).
 */
final class OrderDisplay {

	public const QUERY_VAR  = 'mhmappt_ics';
	public const KEY_VAR    = 'mhmappt_key';
	public const METABOX_ID = 'mhmtemzilo_appointment';

	/**
	 * Misafir yönetim belirteci sorgu değişkeni (`?mhmappt_auth=`, spec §3.2.6).
	 */
	public const AUTH_VAR = 'mhmappt_auth';

	/**
	 * Yönet parçasının betik/stil tutamacı (`build/front/manage.js`).
	 */
	public const MANAGE_HANDLE = 'mhmtemzilo-manage';

	/**
	 * Kartın stil tutamacı (yalnız satır içi CSS taşır; dosyası yok).
	 */
	public const STYLE_HANDLE = 'mhmtemzilo-appointment';

	/**
	 * Kart stili: `wp_add_inline_style` ile STYLE_HANDLE'a eklenir, şablon `<style>` basmaz. Renkler temanın
	 * `--mhmtemzilo-*` özel özelliklerinden (yoksa blok teması ön ayarlarından) gelir.
	 */
	private const CARD_CSS = ''
		. '.mhmtemzilo-appointment{box-sizing:border-box;margin:1.5em 0 2em}'
		. '.mhmtemzilo-appointment *,.mhmtemzilo-appointment *::before,.mhmtemzilo-appointment *::after{box-sizing:inherit}'
		. '.mhmtemzilo-appointment__title{margin:0 0 .75em}'
		. '.mhmtemzilo-appointment__card{display:flex;gap:18px;align-items:flex-start;margin:0 0 var(--mhmtemzilo-gap,12px);padding:24px;border:1px solid var(--mhmtemzilo-accent,var(--wp--preset--color--primary,var(--wp--preset--color--contrast,currentcolor)));border-radius:var(--mhmtemzilo-radius,10px);background:var(--mhmtemzilo-surface,transparent)}'
		. '.mhmtemzilo-appointment__card--muted{border-color:var(--mhmtemzilo-border,color-mix(in srgb,currentcolor 28%,transparent));opacity:.78}'
		. '.mhmtemzilo-appointment__date{box-sizing:border-box;flex:0 0 auto;min-width:88px;padding:10px 8px;border-radius:calc(var(--mhmtemzilo-radius,10px) - 2px);background:var(--mhmtemzilo-accent,var(--wp--preset--color--primary,var(--wp--preset--color--contrast,currentcolor)));color:var(--mhmtemzilo-on-accent,var(--wp--preset--color--base,#fff));text-align:center;line-height:1.2}'
		. '.mhmtemzilo-appointment__date-month{display:block;font-size:.75em;letter-spacing:.08em}'
		. '.mhmtemzilo-appointment__date-day{display:block;font-size:2.4em;font-weight:800;line-height:1}'
		. '.mhmtemzilo-appointment__date-weekday{display:block;font-size:.75em}'
		. '.mhmtemzilo-appointment__body{min-width:0;display:flex;flex-direction:column;gap:6px}'
		. '.mhmtemzilo-appointment__when{margin:0;font-size:1.35em;font-weight:600;line-height:1.3}'
		. '.mhmtemzilo-appointment__meta{margin:0;color:var(--mhmtemzilo-muted,color-mix(in srgb,currentcolor 72%,transparent));font-size:.9em;overflow-wrap:anywhere}'
		. '.mhmtemzilo-appointment__note{margin:.4em 0 0}'
		. '.mhmtemzilo-appointment__status{margin:.4em 0 0;font-weight:600}'
		. '.mhmtemzilo-appointment__actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:4px}'
		. '.mhmtemzilo-appointment__btn{display:inline-flex;align-items:center;min-height:44px;padding:0 16px;border:1px solid var(--mhmtemzilo-border,color-mix(in srgb,currentcolor 30%,transparent));border-radius:var(--mhmtemzilo-radius,6px);color:inherit;font-size:.9em;text-decoration:none}'
		. '.mhmtemzilo-appointment__btn:hover,.mhmtemzilo-appointment__btn:focus-visible{border-color:var(--mhmtemzilo-accent,var(--wp--preset--color--primary,currentcolor));text-decoration:underline}'
		. '.mhmtemzilo-appointment__policy{margin:0;color:var(--mhmtemzilo-muted,color-mix(in srgb,currentcolor 72%,transparent));font-size:.9em;line-height:1.55}'
		. '.mhmtemzilo-appointment__answers{margin:0 0 var(--mhmtemzilo-gap,12px);padding:12px 16px;border:1px solid var(--mhmtemzilo-border,color-mix(in srgb,currentcolor 28%,transparent));border-radius:var(--mhmtemzilo-radius,10px)}'
		. '.mhmtemzilo-appointment__answers summary{cursor:pointer;min-height:32px;font-weight:600}'
		. '.mhmtemzilo-appointment__answers dl{display:grid;grid-template-columns:auto 1fr;gap:4px 16px;margin:8px 0 0}'
		. '.mhmtemzilo-appointment__answers dt{color:var(--mhmtemzilo-muted,color-mix(in srgb,currentcolor 72%,transparent))}'
		. '.mhmtemzilo-appointment__answers dd{margin:0;overflow-wrap:anywhere}'
		. '@media (max-width:480px){.mhmtemzilo-appointment__card{padding:16px;gap:14px}.mhmtemzilo-appointment__date{min-width:64px;padding:10px 6px}}';

	/**
	 * Kartta gösterilen durumlar (superseded = sipariş yeniden kuruldu, müşteriye anlamsız). `conflict` (ödendi, saat
	 * alınamadı) nötr bir notla görünür: müşteri boş bir sipariş görmesin (final review F10).
	 */
	private const CARD_STATUSES = array( 'held', 'confirmed', 'completed', 'no_show', 'cancelled', 'expired', 'conflict' );

	/**
	 * Bu istekte bir kart basıldı mı (şablonun `$first` değişkeni; eski tema kopyaları için).
	 *
	 * @var bool
	 */
	private static bool $styled = false;

	/**
	 * Kancaları bağlar.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueueStyle' ) );
		add_filter( 'query_vars', array( self::class, 'queryVars' ) );
		add_action( 'template_redirect', array( self::class, 'serveIcs' ), 1 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( self::class, 'hiddenItemMeta' ) );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( self::class, 'showLabel' ), 10, 2 );
		add_filter( 'woocommerce_order_item_display_meta_key', array( self::class, 'labelKey' ), 10, 2 );
		add_action( 'add_meta_boxes', array( self::class, 'addMetabox' ), 10, 2 );
		add_action( 'send_headers', array( self::class, 'noReferrer' ) );
		add_filter( 'woocommerce_order_email_verification_required', array( self::class, 'verificationRequired' ), 10, 3 );
	}

	// ---------------------------------------------------------------------------------------------------------
	// Müşteri kartı.
	// ---------------------------------------------------------------------------------------------------------

	/**
	 * Randevu kartını basar (randevusuz siparişte hiçbir şey).
	 *
	 * @param \WC_Order|int|mixed $order Sipariş.
	 */
	public static function render( $order ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( is_numeric( $order ) ? (int) $order : 0 );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$rows = array_values(
			array_filter(
				ReservationRepository::forOrder( $order->get_id() ),
				static fn( Reservation $r ): bool => in_array( $r->status, self::CARD_STATUSES, true )
			)
		);
		if ( ! $rows ) {
			return;
		}

		$bookings = array();
		$policies = array();
		foreach ( $rows as $r ) {
			$bookings[] = self::cardData( $r, $order );
			$product    = wc_get_product( $r->productId );
			$bp         = $product instanceof \WC_Product ? BookableProduct::from( $product ) : null;
			$text       = null !== $bp ? trim( $bp->policyText ) : '';
			if ( '' !== $text ) {
				$policies[ md5( $text ) ] = $text;
			}
		}

		$first        = ! self::$styled;
		self::$styled = true;
		self::registerStyle();
		// Yedek: sipariş sayfaları dışında (blok teması, kısa kod) gövdede kuyruğa alınır; baş bölümü geçmişse altbilgide basılır.
		wp_enqueue_style( self::STYLE_HANDLE );
		wc_get_template(
			'front/appointment-card.php',
			array(
				'bookings' => $bookings,
				'policies' => array_values( $policies ),
				'order'    => $order,
				'first'    => $first,
			),
			'',
			MHMTEMZILO_DIR . '/templates/'
		);
		self::renderManage( $order, $rows );
	}

	// ---------------------------------------------------------------------------------------------------------
	// Müşteri "yönet" parçası (1.3.0, spec §3.2.5).
	// ---------------------------------------------------------------------------------------------------------

	/**
	 * Kart şablonundan sonra "yönet" parçasını basar (kapalıyken ya da eylem yokken hiçbir şey: kart 1.2.1 ile bayt eşit).
	 *
	 * @param \WC_Order         $o    Sipariş.
	 * @param list<Reservation> $rows Kartta gösterilen satırlar (kart sırasıyla).
	 */
	public static function renderManage( \WC_Order $o, array $rows ): void { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$items   = self::manageItems( $o, $rows );
		$answers = self::answerSets( $rows );
		if ( ! $items && ! $answers ) {
			return; // Ne eylem ne cevap: 1.2.1 ile bayt eşit.
		}
		if ( $items ) {
			self::enqueueManage( (bool) array_filter( $items, static fn( array $i ): bool => 'contact' !== $i['state'] ) );
		}
		wc_get_template(
			'front/appointment-manage.php',
			array(
				'items'       => $items,
				'answers'     => $answers,
				'order'       => $o,
				'contact_url' => BlockRegistration::contact_url(),
			),
			'',
			MHMTEMZILO_DIR . '/templates/'
		);
	}

	/**
	 * Kartta gösterilecek cevap kümeleri: satırların kayıtlı kopyaları, aynı olanlar tek kez (çok dilimli siparişte kopya
	 * her satırda aynıdır). Öz hizmet politikasından BAĞIMSIZ: kapalıyken de görünür.
	 *
	 * @param list<Reservation> $rows Kartta gösterilen satırlar.
	 * @return list<list<array{label:string,value:string}>>
	 */
	private static function answerSets( array $rows ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$sets = array();
		foreach ( $rows as $r ) {
			$set = Format::answers( $r->answers );
			if ( $set ) {
				$sets[ md5( (string) wp_json_encode( $set ) ) ] = $set;
			}
		}
		return array_values( $sets );
	}

	/**
	 * Her satırın yönet durumu: `manage` (düğmeler) | `link` ("Send me a link") | `contact` (mağazayla iletişim).
	 * Kararı yalnız `Policy::decide`, yetkiyi üye oturumu ya da geçerli belirteç verir.
	 *
	 * @param \WC_Order         $o    Sipariş.
	 * @param list<Reservation> $rows Satırlar.
	 * @return list<array<string,mixed>>
	 */
	private static function manageItems( \WC_Order $o, array $rows ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$customer = (int) $o->get_customer_id();
		$guest    = 0 === $customer;
		$auth     = self::authVar();
		$valid    = $guest && '' !== $auth && Token::verify( $auth, $o );
		$member   = ! $guest && get_current_user_id() === $customer;
		$can_link = null;
		$items    = array();
		foreach ( $rows as $index => $r ) {
			if ( 'confirmed' !== $r->status ) {
				continue;
			}
			$decisions = array(
				Policy::CANCEL     => Policy::decide( $r, Policy::CANCEL, $o ),
				Policy::RESCHEDULE => Policy::decide( $r, Policy::RESCHEDULE, $o ),
			);
			$allowed   = array_keys( array_filter( $decisions, static fn( Decision $d ): bool => $d->allowed ) );
			$when      = self::cardData( $r, $o );
			$item      = array(
				'id'       => $r->id,
				'index'    => $index,
				'state'    => 'contact',
				'multi'    => count( $rows ) > 1,
				'when'     => $when['date'] . ', ' . $when['time'],
				'actions'  => $allowed,
				'expired'  => $guest && '' !== $auth && ! $valid,
				'deadline' => '',
			);
			if ( ! $allowed ) {
				// Yalnız "kapalı" gerekçeleri sessizdir; kesim/sınır/ürün değişimi mağazaya yönlendirir.
				$quiet = array( 'disabled', 'not_confirmed', 'no_order' );
				if ( array_diff( array_map( static fn( Decision $d ): string => $d->reason, $decisions ), $quiet ) ) {
					$items[] = $item;
				}
				continue;
			}
			if ( ! ( $guest ? true : $member ) ) {
				continue; // Üye siparişi, oturum yok: ne düğme ne bağlantı isteği.
			}
			$product = wc_get_product( $r->variationId ? $r->variationId : $r->productId );
			$bp      = $product instanceof \WC_Product ? BookableProduct::from( $product ) : null;
			$days    = null !== $bp ? self::manageDays( $bp->horizonDays ) : array(); // Tek saat okuması: şerit ve ilk gün aynı aralıktan.
			$item    = array_merge(
				$item,
				array(
					'sequence'   => $r->sequence,
					'service'    => $when['service'],
					'timezone'   => $when['timezone'],
					'policy'     => null !== $bp ? trim( $bp->policyText ) : '',
					'days'       => $days,
					'firstDay'   => '',
					'closed'     => array(),
					'refundNote' => RefundHint::customerNote( $r, $o ),
				),
				self::manageTimes( $r, $when, $decisions )
			);
			if ( $guest ? $valid : $member ) {
				$item['state'] = 'manage';
				$item['auth']  = $valid ? $auth : '';
				if ( null !== $bp && $decisions[ Policy::RESCHEDULE ]->allowed ) {
					$item = array_merge( $item, self::openings( $bp, $r->resourceId, $days ) ); // Takvimi tarar: yalnız seçici açılabiliyorsa.
				}
				if ( $guest ) {
					// Belirteç oturum ortasında dolarsa 404 sonrası "yeni bağlantı" istenebilsin (anahtar zaten adreste).
					$item['key'] = (string) $o->get_order_key();
				}
			} else {
				$can_link ??= Emails::isEnabled( 'Temzilo_Customer_Manage_Link' );
				if ( ! $can_link ) {
					$item['state']   = 'contact';
					$item['actions'] = array();
				} else {
					$item['state'] = 'link';
					$item['key']   = (string) $o->get_order_key();
				}
			}
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * Yönet bloğunun saate bağlı metinleri. Sayfa çiziminde ve taşımadan sonraki REST yanıtında aynı kaynaktan gelir:
	 * blok, yenilenmeden de yeni saati ve yeni son anı gösterir.
	 *
	 * @param Reservation            $r         Rezervasyon.
	 * @param array<string,mixed>    $card      `cardData()`.
	 * @param array<string,Decision> $decisions Eylem → karar.
	 * @return array{when:string,current:string,deadline:string,cancelDeadline:string}
	 */
	public static function manageTimes( Reservation $r, array $card, array $decisions ): array {
		$when    = $card['date'] . ', ' . $card['time'];
		$allowed = array_filter( $decisions, static fn( Decision $d ): bool => $d->allowed );
		$ends    = array_map( static fn( Decision $d ): int => ( $d->deadline ?? $r->startsAt )->getTimestamp(), $allowed );
		return array(
			'when'           => $when,
			'current'        => $when,
			'deadline'       => $ends ? self::deadlineText( min( $ends ) ) : '',
			'cancelDeadline' => isset( $ends[ Policy::CANCEL ] ) ? self::deadlineText( $ends[ Policy::CANCEL ] ) : '',
		);
	}

	/**
	 * Saat seçicinin gün listesi: bugünden ufka kadar (site saati, en çok 61 gün).
	 *
	 * @param int $horizon Ürün ufku (gün).
	 * @return list<string>
	 */
	private static function manageDays( int $horizon ): array {
		$out  = array();
		$day  = Clock::now()->setTimezone( wp_timezone() )->setTime( 0, 0 ); // Uygunluk hesabıyla aynı saat kaynağı.
		$last = min( 61, max( 1, $horizon ) );
		for ( $i = 0; $i <= $last; $i++ ) {
			$out[] = $day->modify( '+' . $i . ' days' )->format( 'Y-m-d' );
		}
		return $out;
	}

	/**
	 * Seçicinin açılacağı gün (gün şeridindeki ilk aday günü; '' = şeridin ilk günü) ve şeritte saat verilemeyen günler. Şerit
	 * çağırandan gelir: iki ayrı saat okuması gece yarısında şerit dışı bir gün verebilirdi.
	 *
	 * Saat süzgeçlerine bağlı başka bir eklenti hata atarsa sayfa yine çizilir: hata yalnız günlüğe yazılır, hiçbir gün kapalı
	 * sayılmaz.
	 *
	 * @param BookableProduct $bp       Ürün.
	 * @param int             $calendar Randevunun takvimi.
	 * @param list<string>    $days     Şerit günleri (Y-m-d, artan).
	 * @return array{firstDay:string,closed:list<string>}
	 */
	private static function openings( BookableProduct $bp, int $calendar, array $days ): array { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$open = null;
		try {
			$open = $days ? SlotCalculator::openDays( $bp, $calendar, $days[0], $days[ count( $days ) - 1 ] ) : null;
		} catch ( \Throwable $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( sprintf( 'temzilo order page, product #%d: %s: %s', $bp->productId, get_class( $e ), $e->getMessage() ), array( 'source' => 'mhm-temzilo' ) );
			}
		}
		return array(
			'firstDay' => $open[0] ?? '',
			'closed'   => null === $open ? array() : array_values( array_diff( $days, $open ) ),
		);
	}

	/**
	 * Kesim anı, site biçiminde ("November 16, 2026, 10:00").
	 *
	 * @param int $ts Zaman damgası.
	 */
	private static function deadlineText( int $ts ): string {
		return wp_date( (string) get_option( 'date_format', 'F j, Y' ), $ts ) . ', ' . wp_date( (string) get_option( 'time_format', 'H:i' ), $ts );
	}

	/**
	 * İstekteki belirteç ('' = yok).
	 */
	private static function authVar(): string {
		$v = get_query_var( self::AUTH_VAR );
		return is_string( $v ) ? $v : '';
	}

	/**
	 * Yönet parçasının stili (parça basılırken; contact durumu JS'siz de biçimlenir) ve betiği (yalnız eylem varken;
	 * `wp-api-fetch` bağımlılığı asset dosyasından, yoksa yedek liste).
	 *
	 * @param bool $script Betik de kuyruğa alınsın mı.
	 */
	private static function enqueueManage( bool $script ): void {
		if ( ! wp_script_is( self::MANAGE_HANDLE, 'registered' ) ) {
			$asset = MHMTEMZILO_DIR . '/build/front/manage.asset.php';
			$meta  = is_readable( $asset ) ? require $asset : array();
			$deps  = is_array( $meta ) && isset( $meta['dependencies'] ) && is_array( $meta['dependencies'] ) ? $meta['dependencies'] : array();
			$deps  = array_values( array_unique( array_merge( $deps, array( 'wp-element', 'wp-i18n', 'wp-api-fetch' ) ) ) );
			$ver   = is_array( $meta ) && isset( $meta['version'] ) ? (string) $meta['version'] : MHMTEMZILO_VERSION;
			wp_register_script( self::MANAGE_HANDLE, MHMTEMZILO_URL . 'build/front/manage.js', $deps, $ver, true );
			wp_set_script_translations( self::MANAGE_HANDLE, 'mhm-temzilo', MHMTEMZILO_DIR . '/languages' );
			if ( is_readable( MHMTEMZILO_DIR . '/build/front/style-manage.css' ) ) {
				wp_register_style( self::MANAGE_HANDLE, MHMTEMZILO_URL . 'build/front/style-manage.css', array( self::STYLE_HANDLE ), $ver );
				wp_style_add_data( self::MANAGE_HANDLE, 'rtl', 'replace' );
			}
		}
		if ( $script ) {
			wp_enqueue_script( self::MANAGE_HANDLE );
		}
		if ( wp_style_is( self::MANAGE_HANDLE, 'registered' ) ) {
			wp_enqueue_style( self::MANAGE_HANDLE );
		}
	}

	/**
	 * `send_headers`: belirteçli istekte `Referrer-Policy: no-referrer` (anahtar ve belirteç dış kaynaklara sızmaz).
	 * Kanca `WP` nesnesini argüman alır; `query_vars` `parse_request`ten sonra doludur.
	 *
	 * @param mixed $wp `WP` nesnesi.
	 */
	public static function noReferrer( $wp = null ): void {
		if ( self::sendsNoReferrer( $wp ) && ! headers_sent() ) {
			header( 'Referrer-Policy: no-referrer' );
		}
	}

	/**
	 * İstek belirteç taşıyor mu.
	 *
	 * @param mixed $wp `WP` nesnesi.
	 */
	public static function sendsNoReferrer( $wp ): bool {
		if ( ! $wp instanceof \WP ) {
			return false;
		}
		$v = $wp->query_vars[ self::AUTH_VAR ] ?? '';
		return is_string( $v ) && '' !== $v;
	}

	/**
	 * `woocommerce_order_email_verification_required` (K-23, spec §3.2.6 "Belirteçli dönüş"): yalnız dört koşul birlikte
	 * tutunca `false`: misafir siparişi + bu siparişin geçerli belirteci + `key` sorgu değişkeni = sipariş anahtarı + `order-received`
	 * bağlamı. Başka her durumda gelen değer aynen.
	 *
	 * @param mixed $required Gelen değer.
	 * @param mixed $order    Sipariş.
	 * @param mixed $context  Bağlam.
	 * @return mixed
	 */
	public static function verificationRequired( $required, $order = null, $context = '' ) {
		if ( 'order-received' !== $context || ! $order instanceof \WC_Order || 0 !== (int) $order->get_customer_id() ) {
			return $required;
		}
		$auth = self::authVar();
		$key  = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- yetki belirteç + anahtar eşleşmesiyle; salt okuma.
		if ( '' === $auth || '' === $key || ! Token::verify( $auth, $order ) || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
			return $required;
		}
		return false;
	}

	/**
	 * `wp_enqueue_scripts`: stili kaydeder; sipariş alındı ve siparişi görüntüle (Hesabım) sayfalarında baş bölümde kuyruğa alır
	 * (gövdede kuyruğa almak klasik temalarda stilsiz ilk çizim yaratıyordu). Başka yerde `render` gövdede kuyruğa alır
	 * (blok teması, kısa kod); aynı tutamaç olduğundan iki kez eklenmez.
	 */
	public static function enqueueStyle(): void {
		self::registerStyle();
		if ( self::pageOrderHasAppointment() ) {
			wp_enqueue_style( self::STYLE_HANDLE );
		}
	}

	/**
	 * Geçerli sayfa sipariş-alındı ya da siparişi-görüntüle sayfası mı ve o siparişin kartta gösterilecek randevusu var mı?
	 * Randevusuz siparişte kart CSS'i yüklenmez (ilgisiz sayfaya varlık yüklenmez).
	 */
	private static function pageOrderHasAppointment(): bool {
		$received = function_exists( 'is_order_received_page' ) && is_order_received_page();
		$view     = function_exists( 'is_view_order_page' ) && is_view_order_page();
		if ( ! $received && ! $view ) {
			return false;
		}
		$vars     = isset( $GLOBALS['wp'] ) && is_object( $GLOBALS['wp'] ) ? (array) $GLOBALS['wp']->query_vars : array();
		$order_id = absint( $vars[ $received ? 'order-received' : 'view-order' ] ?? 0 );
		if ( $order_id < 1 ) {
			return false;
		}
		foreach ( ReservationRepository::forOrder( $order_id ) as $r ) {
			if ( in_array( $r->status, self::CARD_STATUSES, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Kart stilini (dosyasız tutamaç + satır içi CSS) bir kez kaydeder (kuyruğa alma: `enqueueStyle` ya da kart basılırken).
	 */
	public static function registerStyle(): void {
		if ( wp_style_is( self::STYLE_HANDLE, 'registered' ) ) {
			return;
		}
		wp_register_style( self::STYLE_HANDLE, false, array(), MHMTEMZILO_VERSION );
		wp_add_inline_style( self::STYLE_HANDLE, self::CARD_CSS );
	}

	/**
	 * Şablon için önceden biçimlenmiş satır (şablon hesap yapmaz). Self-servis REST yanıtı da bunu kullanır
	 * (`SelfService\RestController`; e-posta/telefon taşımaz).
	 *
	 * @param Reservation $r     Rezervasyon.
	 * @param \WC_Order   $order Sipariş.
	 * @return array<string,mixed>
	 */
	public static function cardData( Reservation $r, \WC_Order $order ): array {
		$row   = Format::row( $r, $order );
		$start = $r->startsAt->getTimestamp();
		$live  = 'confirmed' === $r->status;
		$note  = '';
		if ( 'held' === $r->status ) {
			$note = __( 'Awaiting payment, your time slot is being held.', 'mhm-temzilo' );
		} elseif ( 'cancelled' === $r->status || 'expired' === $r->status ) {
			$note = self::statusLabel( $r->status );
		} elseif ( 'confirmed' === $r->status ) {
			$note = __( 'Your appointment is confirmed.', 'mhm-temzilo' );
		} elseif ( 'conflict' === $r->status ) {
			$note = __( 'We could not keep this time. The shop will contact you to arrange a new time or a refund.', 'mhm-temzilo' );
		}
		$held_until = '';
		if ( 'held' === $r->status && null !== $r->holdExpiresAt ) {
			$ts         = $r->holdExpiresAt->getTimestamp();
			$held_until = wp_date( (string) get_option( 'date_format', 'F j, Y' ), $ts ) . ' ' . wp_date( (string) get_option( 'time_format', 'H:i' ), $ts );
		}
		return array(
			'id'         => $r->id,
			'status'     => $r->status,
			'service'    => $row['service'],
			'date'       => $row['date'],
			'time'       => $row['time'],
			'timezone'   => $row['timezone'],
			'location'   => $row['location'],
			'sequence'   => $r->sequence,
			'month'      => mb_strtoupper( (string) wp_date( 'M', $start ) ),
			'day'        => (string) wp_date( 'j', $start ),
			'weekday'    => (string) wp_date( 'l', $start ),
			'note'       => $note,
			'held_until' => $held_until,
			'ics_url'    => $live ? self::icsUrl( $r, $order ) : '',
			'gcal_url'   => $live ? self::googleUrl( $r, $row ) : '',
		);
	}

	/**
	 * Korumalı takvim dosyası bağlantısı.
	 *
	 * @param Reservation    $r     Rezervasyon.
	 * @param \WC_Order|null $order Sipariş.
	 */
	public static function icsUrl( Reservation $r, ?\WC_Order $order = null ): string {
		$args = array( self::QUERY_VAR => $r->token );
		if ( null !== $order && null !== $r->orderId ) {
			$args[ self::KEY_VAR ] = $order->get_order_key();
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * Google Takvim "etkinlik ekle" bağlantısı (zamanlar UTC).
	 *
	 * @param Reservation         $r   Rezervasyon.
	 * @param array<string,mixed> $row Notify\Format::row çıktısı.
	 */
	private static function googleUrl( Reservation $r, array $row ): string {
		$utc    = new \DateTimeZone( 'UTC' );
		$format = 'Ymd\THis\Z';
		$query  = array(
			'action'  => 'TEMPLATE',
			'text'    => wp_specialchars_decode( (string) $row['service'], ENT_QUOTES ),
			'dates'   => $r->startsAt->setTimezone( $utc )->format( $format ) . '/' . $r->endsAt->setTimezone( $utc )->format( $format ),
			'details' => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
		);
		if ( '' !== $r->locationText ) {
			$query['location'] = $r->locationText;
		}
		return 'https://calendar.google.com/calendar/render?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Durum etiketi.
	 *
	 * @param string $status Durum.
	 */
	public static function statusLabel( string $status ): string {
		$labels = array(
			'held'       => __( 'Held', 'mhm-temzilo' ),
			'confirmed'  => __( 'Confirmed', 'mhm-temzilo' ),
			'completed'  => __( 'Completed', 'mhm-temzilo' ),
			'no_show'    => __( 'No-show', 'mhm-temzilo' ),
			'cancelled'  => __( 'Cancelled', 'mhm-temzilo' ),
			'expired'    => __( 'Expired', 'mhm-temzilo' ),
			'conflict'   => __( 'Conflict', 'mhm-temzilo' ),
			'superseded' => __( 'Superseded', 'mhm-temzilo' ),
		);
		return $labels[ $status ] ?? $status;
	}

	// ---------------------------------------------------------------------------------------------------------
	// Korumalı .ics ucu.
	// ---------------------------------------------------------------------------------------------------------

	/**
	 * Belirteç (+ sipariş anahtarı / oturum) doğruysa dosya içeriği, aksi halde null (= 404).
	 *
	 * @param string $token Belirteç (32 hex).
	 * @param string $key   Sipariş anahtarı (`wc_order_…`) ya da ''.
	 * @return array{body:string,filename:string}|null
	 */
	public static function icsFor( string $token, string $key ): ?array {
		$r = ReservationRepository::findByToken( $token );
		if ( null === $r || ! hash_equals( $r->token, $token ) ) {
			return null;
		}
		if ( 'confirmed' !== $r->status ) {
			return null;
		}
		if ( null !== $r->orderId ) {
			$order = wc_get_order( $r->orderId );
			if ( ! $order instanceof \WC_Order || ! self::mayAccess( $order, $key ) ) {
				return null;
			}
		}
		return array(
			'body'     => Ics::build( $r, 'REQUEST' ),
			'filename' => Ics::filename( $r ),
		);
	}

	/**
	 * Sipariş sahibi ya da eşleşen sipariş anahtarı.
	 *
	 * @param \WC_Order $order Sipariş.
	 * @param string    $key   Sunulan anahtar.
	 */
	private static function mayAccess( \WC_Order $order, string $key ): bool {
		if ( '' !== $key && hash_equals( (string) $order->get_order_key(), $key ) ) {
			return true;
		}
		$owner = (int) $order->get_customer_id();
		return $owner > 0 && is_user_logged_in() && get_current_user_id() === $owner;
	}

	/**
	 * `query_vars`: takvim ucunun genel GET parametreleri çekirdeğin sorgu listesine kaydedilir.
	 *
	 * @param mixed $vars Kayıtlı sorgu değişkenleri.
	 * @return mixed
	 */
	public static function queryVars( $vars ) {
		if ( ! is_array( $vars ) ) {
			return $vars;
		}
		$vars[] = self::QUERY_VAR;
		$vars[] = self::KEY_VAR;
		$vars[] = self::AUTH_VAR;
		return $vars;
	}

	/**
	 * `template_redirect`: uç noktayı sunar. E-postadaki bağlantı nonce taşıyamaz (süresi dolar); yetki 32 hex belirteç
	 * (`hash_equals`) + sipariş sahibi ya da sipariş anahtarıdır (`mayAccess`). Salt okuma: hiçbir şey yazılmaz.
	 */
	public static function serveIcs(): void {
		$token = get_query_var( self::QUERY_VAR );
		if ( ! is_string( $token ) || '' === $token ) {
			return;
		}
		$key  = get_query_var( self::KEY_VAR );
		$file = self::icsFor( sanitize_text_field( $token ), is_string( $key ) ? sanitize_text_field( $key ) : '' );
		if ( null === $file ) {
			self::notFound();
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $file['filename'] . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		Download::send( $file['body'] );
		exit;
	}

	/**
	 * Tek tip 404 (belirteç var mı yok mu ayırt edilemez).
	 */
	public static function notFound(): void {
		global $wp_query;
		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->set_404();
		}
		status_header( 404 );
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'X-Content-Type-Options: nosniff' );
		}
		// Dönülür: WP şablon yükleyicisi 404 şablonunu kendi kapsamında yükler.
	}

	// ---------------------------------------------------------------------------------------------------------
	// Kalem metası.
	// ---------------------------------------------------------------------------------------------------------

	/**
	 * Yönetici kalem listesinde gizlenecek anahtarlar (`_mhmappt_label` hariç: okunur etiket).
	 *
	 * @param mixed $hidden Mevcut liste.
	 * @return list<string>
	 */
	public static function hiddenItemMeta( $hidden ): array {
		return array_values(
			array_unique(
				array_merge(
					(array) $hidden,
					array( CheckoutFlow::META_DURATION, CheckoutFlow::META_LOCATION, CheckoutFlow::META_REQUESTED )
				)
			)
		);
	}

	/**
	 * Görünür "Randevu" satırı CANLI rezervasyondan üretilir (ödeme sonrası saat değişse de sipariş tablosu ve WC e-postaları
	 * güncel kalır). `_mhmappt_label` yalnız kalemin hiç rezervasyonu yoksa yedek olarak gösterilir. Ön yüzde `_` önekli
	 * metalar gizlidir, bu yüzden satır eklenir; yönetici listesinde zaten vardır, değeri yerinde güncellenir. Kalemin bütün
	 * randevuları iptal edildiyse satır basılmaz (değersiz "Randevu:" kalmasın); saklı değere dokunulmaz.
	 *
	 * @param mixed $formatted Biçimli meta (kimlik → nesne).
	 * @param mixed $item      Kalem.
	 * @return array<int|string,object>
	 */
	public static function showLabel( $formatted, $item ): array {
		$formatted = (array) $formatted;
		if ( ! $item instanceof \WC_Order_Item ) {
			return $formatted;
		}
		$live = self::liveLabel( $item );
		foreach ( $formatted as $id => $meta ) {
			if ( is_object( $meta ) && CheckoutFlow::META_LABEL === ( $meta->key ?? '' ) ) {
				if ( '' === $live ) {
					unset( $formatted[ $id ] );
					return $formatted;
				}
				if ( null !== $live ) {
					$meta->value         = $live;
					$meta->display_value = wpautop( esc_html( $live ) );
				}
				return $formatted;
			}
		}
		if ( '' === $live ) {
			return $formatted;
		}
		foreach ( $item->get_meta_data() as $meta ) {
			$data = $meta->get_data();
			if ( CheckoutFlow::META_LABEL !== $data['key'] || empty( $data['id'] ) || ! is_scalar( $data['value'] ) || '' === $data['value'] ) {
				continue;
			}
			$text                     = $live ?? (string) $data['value'];
			$formatted[ $data['id'] ] = (object) array(
				'key'           => CheckoutFlow::META_LABEL,
				'value'         => $text,
				// WC anahtarı kendisi kaçışlar (wp_kses_post / REST'te wc_clean); display_value ise HTML beklediğinden aşağıda kaçışlı kalır.
				'display_key'   => __( 'Appointment', 'mhm-temzilo' ),
				'display_value' => wpautop( esc_html( $text ) ),
			);
		}
		return $formatted;
	}

	/**
	 * Kalemin canlı randevu etiketi: "Tuesday, November 17, 2026, 10:00–10:30" (birden çok dilim "; " ile).
	 * null = kalemin rezervasyonu yok (yedek: saklı etiket); '' ise rezervasyonlar var ama gösterilecek yok.
	 *
	 * @param \WC_Order_Item $item Kalem.
	 */
	private static function liveLabel( \WC_Order_Item $item ): ?string {
		$order_id = (int) $item->get_order_id();
		if ( $order_id < 1 ) {
			return null;
		}
		$rows = ReservationRepository::forOrder( $order_id );
		$mine = array_values( array_filter( $rows, static fn( Reservation $r ): bool => (int) $r->orderItemId === (int) $item->get_id() ) );
		$pid  = $item instanceof \WC_Order_Item_Product ? (int) $item->get_product_id() : 0;
		$mine = $mine ? $mine : array_values( array_filter( $rows, static fn( Reservation $r ): bool => null === $r->orderItemId && $r->productId === $pid ) );
		if ( ! $mine ) {
			return null;
		}
		$parts = array();
		foreach ( $mine as $r ) {
			if ( in_array( $r->status, array( 'held', 'confirmed', 'completed', 'no_show' ), true ) ) {
				$row     = Format::row( $r );
				$parts[] = $row['date'] . ', ' . $row['time'];
			}
		}
		return implode( '; ', $parts );
	}

	/**
	 * `_mhmappt_label` anahtarının okunur adı.
	 *
	 * @param mixed $display_key Varsayılan ad.
	 * @param mixed $meta        Meta (nesne) ya da anahtar (dize).
	 * @return string
	 */
	public static function labelKey( $display_key, $meta ): string {
		$key = is_object( $meta ) ? (string) ( $meta->key ?? '' ) : (string) $meta;
		return CheckoutFlow::META_LABEL === $key ? __( 'Appointment', 'mhm-temzilo' ) : (string) $display_key; // WC her çıktıda kaçışlar (wp_kses_post); burada ikinci kez değil.
	}

	// ---------------------------------------------------------------------------------------------------------
	// Yönetici sipariş ekranı.
	// ---------------------------------------------------------------------------------------------------------

	/**
	 * `add_meta_boxes`: yalnız Temzilo randevusu olan siparişte "Randevu" kutusu.
	 * Klasik ekran (`shop_order`) ve HPOS ekranı (`wc_get_page_screen_id`) aynı çağrıyla kapsanır.
	 *
	 * @param mixed $screen_or_type Ekran / yazı türü.
	 * @param mixed $post_or_order  `WP_Post` ya da `WC_Order`.
	 */
	public static function addMetabox( $screen_or_type, $post_or_order = null ): void {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : null;
		if ( null === $order && $post_or_order instanceof \WP_Post ) {
			$maybe = wc_get_order( $post_or_order->ID );
			$order = $maybe instanceof \WC_Order ? $maybe : null;
		}
		if ( null === $order || ! ReservationRepository::forOrder( $order->get_id() ) ) {
			return;
		}
		$screens = array_unique( array_filter( array( (string) wc_get_page_screen_id( 'shop-order' ), is_string( $screen_or_type ) && 'shop_order' === $screen_or_type ? 'shop_order' : '' ) ) );
		add_meta_box(
			self::METABOX_ID,
			__( 'Appointment', 'mhm-temzilo' ),
			array( self::class, 'renderMetaboxCallback' ),
			array_values( $screens ),
			'side',
			'default'
		);
	}

	/**
	 * Kutu geri çağrısı (HPOS'ta `WC_Order`, klasik ekranda `WP_Post`).
	 *
	 * @param mixed $post_or_order Sipariş ya da yazı.
	 */
	public static function renderMetaboxCallback( $post_or_order ): void {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order instanceof \WP_Post ? $post_or_order->ID : 0 );
		if ( $order instanceof \WC_Order ) {
			self::renderMetabox( $order );
		}
	}

	/**
	 * Kutu içeriği: tarih/saat, durum + ödeme rozeti, ayrıntı sayfası bağlantısı.
	 *
	 * @param \WC_Order $order Sipariş.
	 */
	public static function renderMetabox( \WC_Order $order ): void {
		foreach ( ReservationRepository::forOrder( $order->get_id() ) as $r ) {
			$row = Format::row( $r, $order );
			$url = Menu::detailUrl( $r->id );
			?>
			<div class="mhmtemzilo-metabox-row" style="margin:0 0 12px;">
				<p style="margin:0 0 4px;"><strong><?php echo esc_html( $row['date'] ); ?></strong><br><?php echo esc_html( $row['time'] ); ?> · <?php echo esc_html( $row['timezone'] ); ?></p>
				<p style="margin:0 0 6px;"><?php echo esc_html( $row['service'] ); ?></p>
				<p style="margin:0 0 6px;">
					<mark class="order-status status-<?php echo esc_attr( sanitize_html_class( $r->status ) ); ?>" style="display:inline-block;padding:2px 8px;border-radius:4px;"><span><?php echo esc_html( self::statusLabel( $r->status ) ); ?></span></mark>
					<mark class="order-status status-processing" style="display:inline-block;padding:2px 8px;border-radius:4px;"><span><?php echo esc_html( Format::paymentLabel( $r->paymentState ) ); ?></span></mark>
				</p>
				<?php if ( $row['answers'] ) : ?>
					<ul class="mhmtemzilo-metabox-answers" style="margin:0 0 6px;padding:0;list-style:none;">
						<?php foreach ( $row['answers'] as $answer ) : ?>
							<li style="margin:0 0 2px;"><strong><?php echo esc_html( $answer['label'] ); ?>:</strong> <?php echo wp_kses( nl2br( esc_html( $answer['value'] ) ), array( 'br' => array() ) ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<p style="margin:0;"><a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Open appointment details', 'mhm-temzilo' ); ?></a></p>
			</div>
			<?php
		}
	}
}
