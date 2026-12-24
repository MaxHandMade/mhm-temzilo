<?php
/**
 * Müşteri self-servis REST uçları: bağlantı, saat ızgarası, iptal, saat değiştirme (spec §3.2.3, §3.2.4, §3.2.6, §3.2.7).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\SelfService;

use MhmTemzilo\Availability\RestController as AvailabilityRest;
use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Checkout\CheckoutFlow;
use MhmTemzilo\Front\OrderDisplay;
use MhmTemzilo\Notify\Emails;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\ChangesUsedException;
use MhmTemzilo\Reservation\LockBusyException;
use MhmTemzilo\Reservation\RefundHint;
use MhmTemzilo\Reservation\Reservation;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SameOrderStartException;
use MhmTemzilo\Reservation\SlotTakenException;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Fresh;
use MhmTemzilo\Support\RateLimit;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Reservation alanları ve yöntem adları sözleşmeyle camelCase (spec §3.2).

/**
 * Sıra (spec §3.2.6 yanıt sözleşmesi):
 * 0. Çekirdek: çerez varsa `X-WP-Nonce`; argüman doğrulaması (eksik `expect_sequence` → 400) izinden ÖNCE, varlıktan bağımsız.
 * 1. `permission_callback` (`permit` / `permitLink`): sahiplik; tutmazsa `mfail` → 404 ya da 429. Tutarsa `mfail`'e bakılmaz.
 * 3. İşleyici: kimlik sonrası kova (`mwrite` randevu başı, `mslots` IP başı; `link`'te `mlink` + `mlinkip`).
 * 4. `Policy::decide` → 409 `mhmtemzilo_not_allowed` + `data.reason`.
 * 5. Biçim / ızgara → 400.
 * 6. Depo → 409 (`slot_taken`, `same_order_start`, `stale`, `busy`).
 *
 * Kişisel veri günlüğe yazılmaz; yanıt e-posta/telefon taşımaz.
 */
final class RestController {

	public const REST_NAMESPACE = 'mhmtemzilo/v1';

	/** Rota öneki: `/manage/{id}/{eylem}`. */
	private const BASE = '/manage/(?P<id>\d+)';

	/**
	 * Kovalar: [sınır, pencere sn].
	 */
	private const MFAIL   = array( 20, 600 );
	private const MWRITE  = array( 5, 3600 );
	private const MLINK   = array( 3, 3600 );
	private const MLINKIP = array( 10, 3600 );
	private const MSLOTS  = array( 60, 60 );

	/** WC sipariş anahtarı biçimi (hash_equals'tan önce eleme). */
	private const KEY_PATTERN = '/^wc_order_[A-Za-z0-9]+$/';

	/**
	 * Kancaları bağlar.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Dört rotayı kaydeder.
	 */
	public static function routes(): void {
		$auth     = array(
			'type'     => 'string',
			'required' => false,
		);
		$sequence = array(
			'type'     => 'integer',
			'required' => true,
		);
		register_rest_route(
			self::REST_NAMESPACE,
			self::BASE . '/link',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'link' ),
				'permission_callback' => array( self::class, 'permitLink' ),
				'args'                => array(
					'key' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			self::BASE . '/slots',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'slots' ),
				'permission_callback' => array( self::class, 'permit' ),
				'args'                => array(
					'day'  => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => array( AvailabilityRest::class, 'validate_date' ),
					),
					'auth' => $auth,
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			self::BASE . '/cancel',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'cancel' ),
				'permission_callback' => array( self::class, 'permit' ),
				'args'                => array(
					'expect_sequence' => $sequence,
					'auth'            => $auth,
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			self::BASE . '/reschedule',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'reschedule' ),
				'permission_callback' => array( self::class, 'permit' ),
				'args'                => array(
					// RFC 3339 biçimi işleyicide denetlenir (sahiplikten sonra → 400 `mhmtemzilo_bad_format`, spec §3.2.6 5. sıra).
					'start'           => array(
						'type'     => 'string',
						'required' => true,
					),
					'expect_sequence' => $sequence,
					'auth'            => $auth,
				),
			)
		);
	}

	// ---------------------------------------------------------------------------------------------------------
	// İzin (spec §3.2.6 1. sıra).
	// ---------------------------------------------------------------------------------------------------------

	/**
	 * `slots` / `cancel` / `reschedule` izni: randevu var, siparişi var ve `Access::resolve` tutuyor.
	 *
	 * NEDEN 401/403 YOK: "giriş yapın" (401) ya da "yetkiniz yok" (403) yanıtı randevunun VAR olduğunu söyler; kimlikleri
	 * sırayla deneyen biri hangi randevuların gerçek olduğunu öğrenirdi. Bu yüzden var olmayan randevu, siparişsiz randevu,
	 * başka üyenin randevusu, eksik/süresi geçmiş/bozuk/başka siparişin belirteci aynı 404 gövdesini alır. Başarısızlık
	 * sayacı (`mfail`) yalnız sahiplik TUTMAYINCA okunur ve artar: gerçek sahip (oturum ya da geçerli belirteç) başkalarının
	 * denemeleriyle kilitlenmez (r3, Ş-A).
	 *
	 * @param \WP_REST_Request $req İstek.
	 * @return true|\WP_Error
	 */
	public static function permit( \WP_REST_Request $req ) {
		$r = ReservationRepository::find( (int) $req['id'] );
		$o = null !== $r && null !== $r->orderId ? wc_get_order( $r->orderId ) : null;
		if ( null !== $r && $o instanceof \WC_Order && Access::resolve( $r, $o, $req ) ) {
			return true;
		}
		return self::fail();
	}

	/**
	 * `link` izni: misafir siparişinin anahtarı. Biçimsiz ya da yanlış anahtar, üye siparişi, randevusuz/siparişsiz kimlik:
	 * hepsi `permit` ile aynı tek tip 404/429 (bkz. `permit` gerekçesi).
	 *
	 * @param \WP_REST_Request $req İstek.
	 * @return true|\WP_Error
	 */
	public static function permitLink( \WP_REST_Request $req ) {
		$key = $req['key'];
		$r   = ReservationRepository::find( (int) $req['id'] );
		$o   = null !== $r && null !== $r->orderId ? wc_get_order( $r->orderId ) : null;
		if (
			is_string( $key ) && 1 === preg_match( self::KEY_PATTERN, $key )
			&& $o instanceof \WC_Order
			// Üye yazma yolu yalnız oturumdur; üye siparişi için bağlantı istenemez (r3, R2-5b).
			&& 0 === (int) $o->get_customer_id()
			&& hash_equals( (string) $o->get_order_key(), $key )
		) {
			return true;
		}
		return self::fail();
	}

	/**
	 * Sahiplik tutmadı: `mfail` +1; sınır aşıldıysa 429, değilse 404. İkisi de varlıktan bağımsız, tek tip gövde.
	 */
	private static function fail(): \WP_Error {
		if ( ! RateLimit::hit( 'mfail', RateLimit::ip(), self::MFAIL[0], self::MFAIL[1] ) ) {
			return self::rateLimited();
		}
		return new \WP_Error( 'mhmtemzilo_not_found', __( 'This link has expired or is not valid. Request a new one.', 'mhm-temzilo' ), array( 'status' => 404 ) );
	}

	// ---------------------------------------------------------------------------------------------------------
	// İşleyiciler.
	// ---------------------------------------------------------------------------------------------------------

	/**
	 * POST /manage/{id}/link: misafire yönetim bağlantısı e-postası (spec §3.2.6 K-17).
	 *
	 * @param \WP_REST_Request $req İstek.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function link( \WP_REST_Request $req ) {
		[ $r, $o ] = self::load( $req );
		if ( null === $r || null === $o ) {
			return self::stale(); // İzin geçti, arada satır/sipariş kayboldu: yarış, sahiplik hatası değil (mfail sayılmaz).
		}
		// Anahtar doğrulandıktan SONRA: sipariş başı ve IP başı.
		if ( ! RateLimit::hit( 'mlink', (string) $o->get_id(), self::MLINK[0], self::MLINK[1] )
			|| ! RateLimit::hit( 'mlinkip', RateLimit::ip(), self::MLINKIP[0], self::MLINKIP[1] ) ) {
			return self::rateLimited();
		}
		if ( ! Policy::anyAllowed( $o ) ) {
			return self::notAllowed( 'not_allowed' );
		}
		if ( ! Emails::isEnabled( 'Temzilo_Customer_Manage_Link' ) ) {
			return self::notAllowed( 'email_disabled' );
		}
		$url = add_query_arg( 'mhmappt_auth', Token::issue( $o ), $o->get_checkout_order_received_url() );
		if ( ! Emails::manageLink( $o, $url ) ) {
			return self::notAllowed( 'email_failed', __( 'We could not send the email. Please contact the shop.', 'mhm-temzilo' ) );
		}
		return new \WP_REST_Response(
			array( 'message' => __( 'We have emailed a secure link to the address on this order. It works for 30 minutes.', 'mhm-temzilo' ) ),
			202
		);
	}

	/**
	 * GET /manage/{id}/slots?day=Y-m-d: müşteri saat ızgarası (spec §3.2.4 adım 2).
	 *
	 * @param \WP_REST_Request $req İstek.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function slots( \WP_REST_Request $req ) {
		[ $r, $o ] = self::load( $req );
		if ( null === $r || null === $o ) {
			return self::stale(); // İzin geçti, arada satır/sipariş kayboldu: yarış, sahiplik hatası değil (mfail sayılmaz).
		}
		if ( ! RateLimit::hit( 'mslots', RateLimit::ip(), self::MSLOTS[0], self::MSLOTS[1] ) ) {
			return self::rateLimited();
		}
		$decision = Policy::decide( $r, Policy::RESCHEDULE, $o );
		$bp       = self::product( $r );
		if ( ! $decision->allowed || null === $bp ) {
			return self::notAllowed( $decision->allowed ? 'product_unavailable' : $decision->reason );
		}
		$day = (string) $req['day'];
		return new \WP_REST_Response(
			array(
				'timezone' => wp_timezone_string(),
				'tz_label' => AvailabilityRest::tz_label(),
				'day'      => $day,
				'slots'    => SlotCalculator::customerSlots( $bp, $r, $day, self::siblingStarts( $r ) ),
			)
		);
	}

	/**
	 * POST /manage/{id}/cancel (spec §3.2.3).
	 *
	 * @param \WP_REST_Request $req İstek.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function cancel( \WP_REST_Request $req ) {
		[ $r, $o ] = self::load( $req );
		if ( null === $r || null === $o ) {
			return self::stale(); // İzin geçti, arada satır/sipariş kayboldu: yarış, sahiplik hatası değil (mfail sayılmaz).
		}
		if ( ! RateLimit::hit( 'mwrite', (string) $r->id, self::MWRITE[0], self::MWRITE[1] ) ) {
			return self::rateLimited();
		}
		$decision = Policy::decide( $r, Policy::CANCEL, $o );
		if ( ! $decision->allowed ) {
			return self::notAllowed( $decision->reason );
		}
		try {
			$done = ReservationRepository::release(
				$r->id,
				'cancelled',
				array(
					'reason'          => 'customer',
					'notify'          => true,
					'expect_status'   => array( 'confirmed' ),
					'expect_sequence' => (int) $req['expect_sequence'],
				)
			);
		} catch ( LockBusyException $e ) {
			return self::busy();
		} catch ( \LogicException $e ) {
			return self::staleOrRethrow( $e ); // Satır, izin denetimi ile kilit arasında silindi/pasifleşti: yarış (500 değil, 409).
		}
		if ( ! $done ) {
			return self::stale();
		}

		// COMMIT sonrası: not, yönetici e-postası, olay. Müşteri iptal e-postası ve hatırlatma durum kancasından gelir.
		$fresh = ReservationRepository::find( $r->id ) ?? $r;
		self::note(
			$o->get_id(),
			sprintf(
				/* translators: 1: booking ID, 2: appointment date and time, 3: sentence about the payment. */
				__( 'MHM Temzilo: booking #%1$d (%2$s) was cancelled by the customer. %3$s', 'mhm-temzilo' ),
				$r->id,
				self::when( $r->startsAt ),
				RefundHint::sentence( $fresh, $o )
			)
		);
		Emails::customerChanged( $fresh, 'cancel', null );
		/**
		 * Müşteri kendi randevusunu iptal etti ya da taşıdı (COMMIT sonrası bilgi olayı; hiçbir yeteneği açmaz).
		 *
		 * @param int                 $id     Rezervasyon.
		 * @param string              $action `cancel` | `reschedule`.
		 * @param array<string,mixed> $data   Taşımada `from`, `to` (ISO 8601 UTC); iptalde boş.
		 */
		do_action( 'mhmtemzilo_customer_changed', $r->id, 'cancel', array() );

		return self::success( $fresh, $o, __( 'Your appointment has been cancelled.', 'mhm-temzilo' ) );
	}

	/**
	 * POST /manage/{id}/reschedule (spec §3.2.4).
	 *
	 * @param \WP_REST_Request $req İstek.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function reschedule( \WP_REST_Request $req ) {
		[ $r, $o ] = self::load( $req );
		if ( null === $r || null === $o ) {
			return self::stale(); // İzin geçti, arada satır/sipariş kayboldu: yarış, sahiplik hatası değil (mfail sayılmaz).
		}
		if ( ! RateLimit::hit( 'mwrite', (string) $r->id, self::MWRITE[0], self::MWRITE[1] ) ) {
			return self::rateLimited();
		}
		$decision = Policy::decide( $r, Policy::RESCHEDULE, $o );
		$bp       = self::product( $r );
		if ( ! $decision->allowed || null === $bp ) {
			return self::notAllowed( $decision->allowed ? 'product_unavailable' : $decision->reason );
		}
		$start = self::parseStart( $req['start'] );
		if ( null === $start ) {
			return new \WP_Error( 'mhmtemzilo_bad_format', __( 'The requested time is not in a valid format.', 'mhm-temzilo' ), array( 'status' => 400 ) );
		}
		// Kendi şimdiki başlangıcı: değişiklik hakkını harcar ve boşuna e-posta gönderirdi (r3, R2-9d).
		if ( $start->getTimestamp() === $r->startsAt->getTimestamp() || ! SlotCalculator::isBookable( $bp, $r->resourceId, $start ) ) {
			return self::notBookable();
		}

		try {
			$done = ReservationRepository::reschedule( $r->id, $start, true, true, (int) $req['expect_sequence'], 'customer', Rules::load()->maxCustomerReschedules );
		} catch ( ChangesUsedException $e ) {
			return self::notAllowed( 'changes_used' );
		} catch ( SlotTakenException $e ) {
			return new \WP_Error( 'mhmtemzilo_slot_taken', __( 'This time was just taken. Please choose another time.', 'mhm-temzilo' ), array( 'status' => 409 ) );
		} catch ( SameOrderStartException $e ) {
			return new \WP_Error( 'mhmtemzilo_same_order_start', __( 'Another appointment in this order already starts at this time. Please choose another time.', 'mhm-temzilo' ), array( 'status' => 409 ) );
		} catch ( LockBusyException $e ) {
			return self::busy();
		} catch ( \LogicException $e ) {
			return self::staleOrRethrow( $e ); // Satır, izin denetimi ile kilit arasında silindi/pasifleşti: yarış (500 değil, 409).
		}
		if ( ! $done ) {
			return self::stale();
		}

		$fresh = ReservationRepository::find( $r->id ) ?? $r;
		CheckoutFlow::syncRequested( $o->get_id() );
		self::note(
			$o->get_id(),
			sprintf(
				/* translators: 1: booking ID, 2: previous date and time, 3: new date and time. */
				__( 'Customer moved booking #%1$d from %2$s to %3$s', 'mhm-temzilo' ),
				$r->id,
				self::when( $r->startsAt ),
				self::when( $fresh->startsAt )
			)
		);
		Emails::customerChanged( $fresh, 'reschedule', $r->startsAt );
		// Belgesi cancel() içinde.
		do_action(
			'mhmtemzilo_customer_changed',
			$r->id,
			'reschedule',
			array(
				'from' => $r->startsAt->format( 'c' ),
				'to'   => $fresh->startsAt->format( 'c' ),
			)
		);

		return self::success( $fresh, $o, __( 'Your appointment has been moved.', 'mhm-temzilo' ) );
	}

	// ---------------------------------------------------------------------------------------------------------
	// Yardımcılar.
	// ---------------------------------------------------------------------------------------------------------

	/**
	 * İzin geçtikten sonra rezervasyon + sipariş (taze okuma).
	 *
	 * @param \WP_REST_Request $req İstek.
	 * @return array{0:Reservation|null,1:\WC_Order|null}
	 */
	private static function load( \WP_REST_Request $req ): array {
		$r = ReservationRepository::find( (int) $req['id'] );
		$o = null !== $r && null !== $r->orderId ? Fresh::order( $r->orderId ) : null;
		return array( $r, $o instanceof \WC_Order ? $o : null );
	}

	/**
	 * Başarı gövdesi: `{ booking, message }`; `booking` = kart verisi + yönet bloğunun saat metinleri + `sequence` + `manage`
	 * (karar özeti).
	 *
	 * @param Reservation $r       Güncel satır.
	 * @param \WC_Order   $o       Sipariş.
	 * @param string      $message İleti.
	 */
	private static function success( Reservation $r, \WC_Order $o, string $message ): \WP_REST_Response {
		$decisions           = array(
			Policy::CANCEL     => Policy::decide( $r, Policy::CANCEL, $o ),
			Policy::RESCHEDULE => Policy::decide( $r, Policy::RESCHEDULE, $o ),
		);
		$card                = OrderDisplay::cardData( $r, $o );
		$booking             = array_merge( $card, OrderDisplay::manageTimes( $r, $card, $decisions ) );
		$booking['sequence'] = $r->sequence;
		$booking['manage']   = array_map( array( self::class, 'summary' ), $decisions );
		return new \WP_REST_Response(
			array(
				'booking' => $booking,
				'message' => $message,
			)
		);
	}

	/**
	 * Karar özeti.
	 *
	 * @param Decision $d Karar.
	 * @return array{allowed:bool,reason:string,deadline:string|null}
	 */
	private static function summary( Decision $d ): array {
		return array(
			'allowed'  => $d->allowed,
			'reason'   => $d->reason,
			'deadline' => $d->deadline?->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
		);
	}

	/**
	 * RFC 3339 başlangıç (saat dilimi zorunlu); UTC'ye çevrilir. Bozuksa null.
	 *
	 * @param mixed $value Değer.
	 */
	private static function parseStart( $value ): ?\DateTimeImmutable {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value ) ) {
			return null;
		}
		try {
			$d = new \DateTimeImmutable( $value );
		} catch ( \Exception $e ) {
			return null;
		}
		// Takvimde olmayan tarih (ör. 02-30) PHP'de taşar; yeniden biçimlenmiş gün girdiyle aynı olmalı.
		if ( $d->format( 'Y-m-d' ) !== substr( $value, 0, 10 ) ) {
			return null;
		}
		return $d->setTimezone( new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Rezervasyonun şimdiki randevulu ürünü (varyasyon dahil); yoksa null.
	 *
	 * @param Reservation $r Rezervasyon.
	 */
	private static function product( Reservation $r ): ?BookableProduct {
		$p = wc_get_product( $r->variationId ? $r->variationId : $r->productId );
		return $p instanceof \WC_Product ? BookableProduct::from( $p ) : null;
	}

	/**
	 * Aynı siparişin diğer etkin satırlarının başlangıçları.
	 *
	 * @param Reservation $r Rezervasyon.
	 * @return list<\DateTimeImmutable>
	 */
	private static function siblingStarts( Reservation $r ): array {
		$out = array();
		foreach ( ReservationRepository::forOrder( (int) $r->orderId, true ) as $s ) {
			if ( $s->id !== $r->id ) {
				$out[] = $s->startsAt;
			}
		}
		return $out;
	}

	/**
	 * Site saatinde tarih + saat (sipariş notu için).
	 *
	 * @param \DateTimeImmutable $d An.
	 */
	private static function when( \DateTimeImmutable $d ): string {
		$ts = $d->getTimestamp();
		return wp_date( (string) get_option( 'date_format', 'F j, Y' ), $ts ) . ' ' . wp_date( (string) get_option( 'time_format', 'H:i' ), $ts );
	}

	/**
	 * Sipariş notu (müşteri adı yazılmaz).
	 *
	 * @param int    $order_id Sipariş.
	 * @param string $text     Metin.
	 */
	private static function note( int $order_id, string $text ): void {
		$o = Fresh::order( $order_id );
		if ( $o instanceof \WC_Order ) {
			$o->add_order_note( $text );
		}
	}

	/** 429. */
	private static function rateLimited(): \WP_Error {
		return new \WP_Error( 'mhmtemzilo_rate_limited', __( 'Too many requests. Please try again later.', 'mhm-temzilo' ), array( 'status' => 429 ) );
	}

	/**
	 * 409 `mhmtemzilo_not_allowed` + gerekçe.
	 *
	 * @param string      $reason  Gerekçe kodu.
	 * @param string|null $message İleti (null = "artık çevrim içi değiştirilemez").
	 */
	private static function notAllowed( string $reason, ?string $message = null ): \WP_Error {
		return new \WP_Error(
			'mhmtemzilo_not_allowed',
			$message ?? __( 'Changes are no longer possible online. Please contact the shop.', 'mhm-temzilo' ),
			array(
				'status' => 409,
				'reason' => $reason,
			)
		);
	}

	/** 400 `mhmtemzilo_not_bookable`. */
	private static function notBookable(): \WP_Error {
		return new \WP_Error( 'mhmtemzilo_not_bookable', __( 'This time cannot be booked. Please choose another time.', 'mhm-temzilo' ), array( 'status' => 400 ) );
	}

	/**
	 * Yalnız kaybolmuş / etkin olmayan satır istisnalarını 409 `stale`e eşler; gerisi (iç içe işlem, üçüncü taraf kanca
	 * istisnası vb.) değişmeden yeniden fırlatılır.
	 *
	 * @param \LogicException $e Yakalanan istisna.
	 * @throws \LogicException Beklenen iki koddan biri değilse.
	 */
	private static function staleOrRethrow( \LogicException $e ): \WP_Error {
		if ( in_array( $e->getMessage(), array( 'mhmtemzilo_reservation_not_found', 'mhmtemzilo_reservation_not_active' ), true ) ) {
			return self::stale();
		}
		throw $e;
	}

	/** 409 `mhmtemzilo_stale`. */
	private static function stale(): \WP_Error {
		return new \WP_Error( 'mhmtemzilo_stale', __( 'This appointment changed in the meantime. Please reload the page.', 'mhm-temzilo' ), array( 'status' => 409 ) );
	}

	/** 409 `mhmtemzilo_busy`. */
	private static function busy(): \WP_Error {
		return new \WP_Error( 'mhmtemzilo_busy', __( 'We could not save your change right now. Please try again in a moment.', 'mhm-temzilo' ), array( 'status' => 409 ) );
	}
}
