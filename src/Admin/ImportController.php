<?php
/**
 * CSV'den randevu içe aktarma uçları: `POST /admin/import` (başlat), `POST /admin/import/rows` (satır dene / yaz),
 * `DELETE /admin/import/{id}` (geri al). Dosyayı tarayıcı okur; buraya yalnız satırlar gelir ve her biri yeniden denetlenir.
 * Dosya ya da satır hiçbir yerde saklanmaz, günlüğe kişisel veri yazılmaz.
 *
 * Yazan üç yol da istek boyunca tek içe aktarma kilidini tutar (`ReservationRepository::underImportLock`): sınır, kimlik ve
 * kullanıcı kilidin altında, veritabanından okunan duruma göre denetlenir.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Admin;

use MhmTemzilo\Availability\HoursSource;
use MhmTemzilo\Availability\RestController as AvailabilityRest;
use MhmTemzilo\Availability\SlotCalculator;
use MhmTemzilo\Notify\Reminders;
use MhmTemzilo\Product\BookableProduct;
use MhmTemzilo\Reservation\DuplicateException;
use MhmTemzilo\Reservation\LockBusyException;
use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Reservation\SlotTakenException;
use MhmTemzilo\Schedule\Rules;
use MhmTemzilo\Support\Clock;
use MhmTemzilo\Support\Options;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- BookableProduct ve Rules alanları sözleşmeyle camelCase.

/**
 * Satır yanıtı: {line, result: ok|skip|bad, reason, id?, start?, local?, minutes?, file_minutes?}. `reason` ekranın metne
 * çevirdiği sabit koddur; `ok`'ta boştur.
 */
final class ImportController {

	public const BASE = RestController::BASE . '/import';

	/** Bir istekte en çok satır; geri almada da bir çağrının payı. */
	public const BATCH = 25;

	/** Bir isteğin en büyük gövdesi (bayt). */
	private const MAX_BODY = 65536;

	/** Alan → en çok karakter (rezervasyon tablosunun sütunları). */
	private const LENGTHS = array(
		'name'  => 190,
		'phone' => 60,
		'email' => 190,
	);

	/** Kancaları kaydeder. */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/** Rotaları kaydeder. */
	public static function routes(): void {
		$ns   = RestController::REST_NAMESPACE;
		$perm = array( RestController::class, 'can_manage' );
		$text = array(
			'type'    => 'string',
			'default' => '',
		);
		$id   = array(
			'type'    => 'integer',
			'minimum' => 0,
			'default' => 0,
		);
		register_rest_route(
			$ns,
			self::BASE,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'start' ),
				'permission_callback' => $perm,
				'args'                => array(
					'total'  => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'maximum'  => ImportState::MAX_ROWS,
						'required' => true,
					),
					'notify' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			self::BASE . '/rows',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'rows' ),
				'permission_callback' => $perm,
				'args'                => array(
					'import_id' => $text,
					'dry_run'   => array(
						'type'     => 'boolean',
						'required' => true,
					),
					'rows'      => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => self::BATCH,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'line'         => array(
									'type'     => 'integer',
									'minimum'  => 1,
									'required' => true,
								),
								'product_id'   => array( 'required' => true ) + $id,
								'variation_id' => $id,
								'start'        => array( 'required' => true ) + $text,
								'end'          => $text,
								'name'         => $text,
								'phone'        => $text,
								'email'        => $text,
							),
						),
					),
				),
			)
		);
		register_rest_route(
			$ns,
			self::BASE . '/(?P<id>[0-9a-f]{32})',
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( self::class, 'undo' ),
				'permission_callback' => $perm,
				'args'                => array( 'after' => $id ),
			)
		);
	}

	/**
	 * POST /import → 201 {import_id}.
	 *
	 * @param \WP_REST_Request $request İstek.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function start( \WP_REST_Request $request ) {
		return self::locked(
			static function () use ( $request ) {
				$import = ImportState::start( (int) $request['total'], (bool) $request['notify'] );
				return is_wp_error( $import ) ? $import : new \WP_REST_Response( array( 'import_id' => $import['id'] ), 201 );
			}
		);
	}

	/**
	 * POST /import/rows → {rows}. Deneme hiçbir şey yazmaz ve kilit almaz.
	 *
	 * @param \WP_REST_Request $request İstek.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rows( \WP_REST_Request $request ) {
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return new \WP_Error( 'mhmtemzilo_too_large', __( 'Too much data in one request.', 'mhm-temzilo' ), array( 'status' => 413 ) );
		}
		$rows = array_values( (array) $request['rows'] );
		if ( (bool) $request['dry_run'] ) {
			$batch = self::batch( $rows, $request );
			return new \WP_REST_Response( array( 'rows' => array_map( static fn( array $row ): array => self::answer( $row, self::examine( $row, $batch ) ), $rows ) ) );
		}
		$id = (string) $request['import_id'];
		if ( '' === $id ) {
			return new \WP_Error( 'rest_missing_callback_param', 'import_id', array( 'status' => 400 ) );
		}
		return self::locked(
			static function () use ( $id, $rows, $request ) {
				$import = ImportState::mine( $id );
				if ( null === $import || $import['closed'] ) {
					return self::over();
				}
				$known = array();
				$count = 0;
				foreach ( ImportState::written( $import ) as $w ) {
					$known[ $w['line'] ] = $w['reservation'];
					++$count;
				}
				$batch = self::batch( $rows, $request );
				$out   = array();
				foreach ( $rows as $row ) {
					$seen = $known[ $row['line'] ] ?? 0;
					if ( ! $seen && $count >= ImportState::MAX_ROWS ) {
						$out[] = self::answer( $row, self::no( 'bad', 'limit' ) );
						continue;
					}
					$result = $seen ? self::yes( $row, $batch, $seen ) : self::write( $row, $batch, $import );
					if ( ! $seen && isset( $result['id'] ) ) {
						$known[ $row['line'] ] = $result['id'];
						++$count;
					}
					$out[] = self::answer( $row, $result );
				}
				return new \WP_REST_Response( array( 'rows' => $out ) );
			}
		);
	}

	/**
	 * DELETE /import/{id} → {deleted, kept, after, done}: sıradaki 25 yazma olayının dokunulmamış randevularını siler. Kalan
	 * satırların üstünden `after` ile geçilir. İlk çağrı içe aktarmayı yazmaya kapatır.
	 *
	 * @param \WP_REST_Request $request İstek.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function undo( \WP_REST_Request $request ) {
		return self::locked(
			static function () use ( $request ) {
				$import = ImportState::mine( (string) $request['id'] );
				if ( null === $import ) {
					return self::over();
				}
				$failed = ImportState::close( $import );
				if ( null !== $failed ) {
					return $failed;
				}
				$after   = (int) $request['after'];
				$next    = ImportState::written( $import, $after, self::BATCH + 1 );
				$done    = count( $next ) <= self::BATCH;
				$deleted = 0;
				$kept    = 0;
				try {
					foreach ( array_slice( $next, 0, self::BATCH ) as $w ) {
						if ( ReservationRepository::removeImported( $w['reservation'], $import['id'] ) ) {
							++$deleted;
							Reminders::unschedule( $w['reservation'] );
						} else {
							++$kept;
						}
						$after = $w['event'];
					}
				} finally {
					if ( $deleted ) {
						AvailabilityRest::bump_version();
					}
				}
				// Kilit yolda düştüyse seçenek başka bir içe aktarmanın olabilir; kalan kapalı kayıt teklif edilmez.
				if ( $done && ReservationRepository::holdsImportLock() ) {
					ImportState::forget();
				}
				return new \WP_REST_Response(
					array(
						'deleted' => $deleted,
						'kept'    => $kept,
						'after'   => $after,
						'done'    => $done,
					)
				);
			}
		);
	}

	/**
	 * İşi içe aktarma kilidi altında çalıştırır. Meşgul kilit 503'tür: ekran aynı isteği yineler, yazılmış satırlar kendi
	 * kimlikleriyle döner.
	 *
	 * @param callable():(\WP_REST_Response|\WP_Error) $work İş.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function locked( callable $work ) {
		try {
			return ReservationRepository::underImportLock( $work );
		} catch ( LockBusyException $e ) {
			return new \WP_Error( 'mhmtemzilo_import_busy', __( 'The calendar is busy. Please try again in a moment.', 'mhm-temzilo' ), array( 'status' => 503 ) );
		} catch ( \RuntimeException $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( sprintf( 'temzilo import: %s: %s', get_class( $e ), $e->getMessage() ), array( 'source' => 'mhm-temzilo' ) );
			}
			return Options::failed(); // Okunamayan veritabanı: karar verilmedi, aynı istek yinelenebilir.
		}
	}

	/** 409: başka bir içe aktarma başladı, geri alma başladı ya da kimlik bu kullanıcının değil. */
	private static function over(): \WP_Error {
		return new \WP_Error( 'mhmtemzilo_import_over', __( 'This import is no longer the current one. Reload the page to start again; appointments already added are not added twice.', 'mhm-temzilo' ), array( 'status' => 409 ) );
	}

	/**
	 * Partinin ortak okumaları: açık saatler tek kaynaktan, bütün günler için bir kez.
	 *
	 * @param list<array<string,mixed>> $rows    Satırlar.
	 * @param \WP_REST_Request          $request İstek.
	 * @return object{hours:?HoursSource,request:\WP_REST_Request,products:array<string,?array{0:\WC_Product,1:BookableProduct}>,slots:array<string,array<string,true>>}
	 */
	private static function batch( array $rows, \WP_REST_Request $request ): object { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$days = array();
		foreach ( $rows as $row ) {
			$start = self::moment( (string) $row['start'] );
			if ( null !== $start && $start >= Clock::now() ) {
				$days[] = $start->setTimezone( wp_timezone() )->format( 'Y-m-d' );
			}
		}
		return (object) array(
			'hours'    => $days ? new HoursSource( min( $days ), max( $days ) ) : null,
			'request'  => $request,
			'products' => array(),
			'slots'    => array(),
		);
	}

	/**
	 * Satırı yazmadan denetler. Kabulde yazma için gerekenler `write` altında döner.
	 *
	 * @param array<string,mixed> $row   Satır.
	 * @param object              $batch Ortak okumalar.
	 * @param bool                $free  Saatin boşluğuna da bak (deneme); yazmada bunu `claim()` kilit altında söyler.
	 * @return array<string,mixed>
	 */
	private static function examine( array $row, object $batch, bool $free = true ): array {
		$start = self::moment( (string) $row['start'] );
		if ( null === $start ) {
			return self::no( 'bad', 'time' );
		}
		$when = self::when( $start );
		if ( $start < Clock::now() ) {
			return self::no( 'skip', 'past' ) + $when;
		}
		$key = (int) $row['product_id'] . '|' . (int) ( $row['variation_id'] ?? 0 );
		if ( ! array_key_exists( $key, $batch->products ) ) {
			$batch->products[ $key ] = RestController::resolve_product( (int) $row['product_id'], (int) ( $row['variation_id'] ?? 0 ) );
		}
		if ( null === $batch->products[ $key ] ) {
			return self::no( 'bad', 'service' ) + $when;
		}
		[ $wc, $bp ] = $batch->products[ $key ];
		$when       += array( 'minutes' => $bp->durationMin );
		$end         = trim( (string) ( $row['end'] ?? '' ) );
		if ( '' !== $end ) {
			$until = self::moment( $end );
			if ( null === $until || $until <= $start ) {
				return self::no( 'bad', 'end' ) + $when;
			}
			$when['file_minutes'] = (int) ceil( ( $until->getTimestamp() - $start->getTimestamp() ) / 60 );
		}
		$customer = self::customer( $row );
		if ( is_string( $customer ) ) {
			return self::no( 'bad', $customer ) + $when;
		}
		if ( null !== ReservationRepository::sameBooking( $bp->productId, $bp->variationId, $start, $customer ) ) {
			return self::no( 'skip', 'exists' ) + $when;
		}
		if ( ( $when['file_minutes'] ?? 0 ) > $bp->durationMin ) {
			return self::no( 'bad', 'longer' ) + $when;
		}
		$place = ManualBooking::place( $bp, $start, $batch->request, $batch->hours );
		if ( null !== $place['refusal'] ) {
			return self::no( 'bad', $place['refusal'] ) + $when;
		}
		if ( $free && ! self::is_free( $bp, $place['calendars'], $start, $batch ) ) {
			return self::no( 'bad', 'taken' ) + $when;
		}
		return array(
			'result' => 'ok',
			'reason' => '',
			'write'  => array( $wc, $bp, $place['calendars'], $start, $customer ),
		) + $when;
	}

	/**
	 * Satırı yazar. Beklenmeyen hata yalnız bu satırı düşürür; ama COMMIT'ten sonra gelmişse (bir dinleyici hata attı) satır
	 * yazılmıştır ve öyle söylenir.
	 *
	 * @param array<string,mixed> $row    Satır.
	 * @param object              $batch  Ortak okumalar.
	 * @param array               $import İçe aktarma.
	 * @phpstan-param array{id:string,at:int,user:int,total:int,notify:bool,first_event_id:int,closed:bool} $import
	 * @return array<string,mixed>
	 * @throws LockBusyException Kilit alınamadı ya da içe aktarma kilidi bağlantıyla birlikte kayboldu.
	 */
	private static function write( array $row, object $batch, array $import ): array {
		if ( ! ReservationRepository::holdsImportLock() ) {
			throw new LockBusyException( 'mhmtemzilo_import' );
		}
		try {
			$checked = self::examine( $row, $batch, false );
			if ( ! isset( $checked['write'] ) ) {
				return $checked;
			}
			[ $wc, $bp, $calendars, $start, $customer ] = $checked['write'];

			$id = ManualBooking::claim(
				$wc,
				$bp,
				$calendars,
				$start,
				$customer,
				$import['notify'],
				array(
					'quiet'  => true,
					'import' => $import['id'],
					'line'   => (int) $row['line'],
				)
			);
			return array( 'id' => $id ) + $checked;
		} catch ( SlotTakenException $e ) {
			return self::no( 'bad', 'taken' ) + $checked;
		} catch ( DuplicateException $e ) {
			return self::no( 'skip', 'exists' ) + $checked;
		} catch ( LockBusyException $e ) {
			throw $e;
		} catch ( \Throwable $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( sprintf( 'temzilo import line %d: %s: %s', (int) $row['line'], get_class( $e ), $e->getMessage() ), array( 'source' => 'mhm-temzilo' ) );
			}
			foreach ( ImportState::written( $import ) as $w ) {
				if ( $w['line'] === (int) $row['line'] ) {
					return self::yes( $row, $batch, $w['reservation'] );
				}
			}
			return self::no( 'bad', 'failed' );
		}
	}

	/**
	 * Bu içe aktarmanın daha önce yazdığı satırın yanıtı: ilk yazmanınkiyle aynı.
	 *
	 * @param array<string,mixed> $row   Satır.
	 * @param object              $batch Ortak okumalar.
	 * @param int                 $id    Rezervasyon.
	 * @return array<string,mixed>
	 */
	private static function yes( array $row, object $batch, int $id ): array {
		return array(
			'id'     => $id,
			'result' => 'ok',
			'reason' => '',
		) + self::examine( $row, $batch, false );
	}

	/**
	 * Eklenmeyen satır.
	 *
	 * @param string $result skip|bad.
	 * @param string $reason Neden kodu.
	 * @return array{result:string,reason:string}
	 */
	private static function no( string $result, string $reason ): array {
		return array(
			'result' => $result,
			'reason' => $reason,
		);
	}

	/**
	 * Satırın yanıtı, sabit alan sırasıyla.
	 *
	 * @param array<string,mixed> $row    Satır.
	 * @param array<string,mixed> $result Sonuç.
	 * @return array<string,mixed>
	 */
	private static function answer( array $row, array $result ): array {
		$out = array( 'line' => (int) $row['line'] );
		foreach ( array( 'result', 'reason', 'id', 'start', 'local', 'minutes', 'file_minutes' ) as $key ) {
			if ( isset( $result[ $key ] ) ) {
				$out[ $key ] = $result[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Anın iki yazımı: UTC ve sitenin saati.
	 *
	 * @param \DateTimeImmutable $at An (UTC).
	 * @return array{start:string,local:string}
	 */
	private static function when( \DateTimeImmutable $at ): array {
		return array(
			'start' => $at->format( 'Y-m-d\TH:i:s\Z' ),
			'local' => $at->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i' ),
		);
	}

	/**
	 * `2027-01-05T10:00` (sitenin saati) ya da saat farkı taşıyan kesin an. Olmayan gün/saat ve saatlerin değiştiği gece iki
	 * kez yaşanan yerel saat null'dur: hangisi olduğu bilinemez, tahmin edilmez.
	 *
	 * @param string $value Metin.
	 */
	private static function moment( string $value ): ?\DateTimeImmutable {
		if ( 1 !== preg_match( '/^(\d{4})-(\d\d)-(\d\d)T([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?(Z|[+-](?:0\d|1[0-4]):[0-5]\d)?$/D', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		$utc = new \DateTimeZone( 'UTC' );
		if ( '' !== ( $m[7] ?? '' ) ) {
			return ( new \DateTimeImmutable( $value ) )->setTimezone( $utc );
		}
		// Duvar saati UTC sayılıp günün iki yanındaki saat farklarıyla geri çevrilir; tek yanıt yoksa saat belirsizdir.
		$zone  = wp_timezone();
		$wall  = ( new \DateTimeImmutable( $value, $utc ) )->getTimestamp();
		$found = array();
		foreach ( array( -DAY_IN_SECONDS, DAY_IN_SECONDS ) as $aside ) {
			$offset = $zone->getOffset( new \DateTimeImmutable( '@' . ( $wall + $aside ) ) );
			$at     = new \DateTimeImmutable( '@' . ( $wall - $offset ) );
			if ( $zone->getOffset( $at ) === $offset ) {
				$found[ $at->getTimestamp() ] = $at;
			}
		}
		return 1 === count( $found ) ? reset( $found )->setTimezone( $utc ) : null;
	}

	/**
	 * Müşteri alanları; kaydedilemeyecek ya da temizlenince değişecek değer hatadır, sessizce kısaltılmaz. E-posta geldiği
	 * gibi sınanır: `sanitize_email()` "a b@example.com"u başkasının adresine çevirir.
	 *
	 * @param array<string,mixed> $row Satır.
	 * @return array{name:string,phone:string,email:string}|string Hata kodu: name|text|email.
	 */
	private static function customer( array $row ) {
		$out = array();
		foreach ( self::LENGTHS as $field => $max ) {
			$value = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $row[ $field ] ?? '' ) ) );
			if ( 'email' === $field ) {
				if ( '' !== $value && ( mb_strlen( $value ) > $max || ! is_email( $value ) || sanitize_email( $value ) !== $value ) ) {
					return 'email';
				}
			} elseif ( mb_strlen( $value ) > $max || sanitize_text_field( $value ) !== $value ) {
				return 'text';
			}
			$out[ $field ] = $value;
		}
		return '' === $out['name'] ? 'name' : $out;
	}

	/**
	 * Başlangıç, elle eklemede gösterilen boş saatler arasında mı? Hizmet, gün ve takvimler başına bir kez okunur.
	 *
	 * @param BookableProduct    $bp        Hizmet.
	 * @param list<int>          $calendars Takvimler.
	 * @param \DateTimeImmutable $start     Başlangıç (UTC).
	 * @param object             $batch     Ortak okumalar.
	 */
	private static function is_free( BookableProduct $bp, array $calendars, \DateTimeImmutable $start, object $batch ): bool { // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- list<> sözdizimi.
		$day = $start->setTimezone( wp_timezone() )->format( 'Y-m-d' );
		$key = $bp->productId . '|' . $day . '|' . implode( ',', $calendars );
		if ( ! isset( $batch->slots[ $key ] ) ) {
			$free                 = SlotCalculator::adminSlots( $bp->durationMin, Rules::load()->bufferMin, $day, $bp->productId, $calendars );
			$batch->slots[ $key ] = array_fill_keys( array_column( $free, 'start' ), true );
		}
		return isset( $batch->slots[ $key ][ $start->format( 'Y-m-d\TH:i:s\Z' ) ] );
	}
}
