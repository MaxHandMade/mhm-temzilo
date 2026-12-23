<?php
/**
 * Genel kurallar (`mhmappt_rules` seçeneği — tek kaynak; `uninstall.php` de bunu okur).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Schedule;

use MhmTemzilo\Support\Options;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- alan ve yöntem adları sözleşmeyle camelCase (spec §5).

/**
 * Değişmez kural nesnesi; `Rules::load()` ile okunur, `Rules::save()` ile (doğrulanarak) yazılır.
 */
final class Rules {

	public const OPTION = 'mhmappt_rules';

	/** Süre/ara adımı (dakika). */
	public const STEP = 15;

	/** Randevu süresinin üst sınırı (dakika); kurulum sihirbazı (Service.js) ve ürün sekmesi aynı değeri kullanır. */
	public const DURATION_MAX = 480;

	/**
	 * Yalnız `load()`/`save()` kurar.
	 *
	 * @param int    $durationDefault       Varsayılan dilim süresi (dk, 15'in katı).
	 * @param int    $leadHours             En erken rezervasyon önceliği (saat).
	 * @param int    $horizonDays           Ufuk (gün, 1–62).
	 * @param int    $bufferMin             Randevular arası tampon (dk, 15'in katı veya 0).
	 * @param int    $bankHoldHours         Havale için tutma süresi (saat).
	 * @param int    $cardHoldMin           Kart için tutma süresi (dk, en az 15).
	 * @param bool   $reminderOn            Hatırlatma açık mı.
	 * @param int    $reminderHours         Hatırlatma kaç saat önce.
	 * @param string $policyText            Genel iptal/erteleme politikası metni.
	 * @param int    $retentionMonths       Kişisel veri saklama süresi (ay).
	 * @param bool   $deleteDataOnUninstall Silinirken veri de silinsin mi.
	 * @param bool   $selfServiceOn           Müşteri kendi kendine hizmet (iptal/erteleme) açık mı.
	 * @param bool   $selfCancelOn            Müşteri kendisi iptal edebilsin mi.
	 * @param int    $cancelCutoffHours       İptal için son süre (randevuya kaç saat kala, 0–720).
	 * @param int    $rescheduleCutoffHours   Erteleme için son süre (saat, 0–720).
	 * @param int    $maxCustomerReschedules  Müşterinin en çok erteleme sayısı (0–10).
	 * @param bool   $calendarFeedOn          Takvim aboneliği açık mı (gizli adresin kendisi ayrı seçenektedir).
	 * @param bool   $calendarFeedNames       Takvimde müşterinin adı da görünsün mü.
	 */
	private function __construct(
		public readonly int $durationDefault,
		public readonly int $leadHours,
		public readonly int $horizonDays,
		public readonly int $bufferMin,
		public readonly int $bankHoldHours,
		public readonly int $cardHoldMin,
		public readonly bool $reminderOn,
		public readonly int $reminderHours,
		public readonly string $policyText,
		public readonly int $retentionMonths,
		public readonly bool $deleteDataOnUninstall,
		public readonly bool $selfServiceOn,
		public readonly bool $selfCancelOn,
		public readonly int $cancelCutoffHours,
		public readonly int $rescheduleCutoffHours,
		public readonly int $maxCustomerReschedules,
		public readonly bool $calendarFeedOn,
		public readonly bool $calendarFeedNames
	) {}

	/**
	 * Varsayılanlar (anahtar = alan adı).
	 *
	 * @return array<string,int|bool|string>
	 */
	private static function defaults(): array {
		return array(
			'durationDefault'        => 30,
			'leadHours'              => 24,
			'horizonDays'            => 14,
			'bufferMin'              => 0,
			'bankHoldHours'          => 24,
			'cardHoldMin'            => 45,
			'reminderOn'             => true,
			'reminderHours'          => 24,
			'policyText'             => '',
			'retentionMonths'        => 24,
			'deleteDataOnUninstall'  => false,
			'selfServiceOn'          => false,
			'selfCancelOn'           => true,
			'cancelCutoffHours'      => 24,
			'rescheduleCutoffHours'  => 24,
			'maxCustomerReschedules' => 1,
			'calendarFeedOn'         => false,
			'calendarFeedNames'      => false,
		);
	}

	/**
	 * Seçenekten okur; eksik/bozuk alanlar varsayılana düşer.
	 */
	public static function load(): self {
		return self::fromStored( get_option( self::OPTION, array() ) );
	}

	/**
	 * Seçeneğin ham değerinden nesne kurar; eksik alanlar varsayılana düşer, dizi olmayan değer yok sayılır.
	 *
	 * @param mixed $stored Seçenekte duran değer.
	 */
	public static function fromStored( $stored ): self {
		return self::from_array( array_merge( self::defaults(), is_array( $stored ) ? $stored : array() ) );
	}

	/**
	 * Kurallar DEĞİŞTİĞİNDE çağrılır (aynı değerle kayıt tetiklemez); ilk kayıtta eski değer varsayılanlardır. Kaydın
	 * içinde koşar: geri çağrı bittiğinde REST yanıtı henüz gönderilmemiştir.
	 *
	 * @param callable $cb `$cb( Rules $old, Rules $new )`.
	 */
	public static function onChange( callable $cb ): void {
		add_action(
			'update_option_' . self::OPTION,
			static function ( $old, $value ) use ( $cb ): void {
				$cb( self::fromStored( $old ), self::fromStored( $value ) );
			},
			10,
			2
		);
		add_action(
			'add_option_' . self::OPTION,
			static function ( $option, $value ) use ( $cb ): void {
				$cb( self::fromStored( array() ), self::fromStored( $value ) );
			},
			10,
			2
		);
	}

	/**
	 * Alan dizisinden nesne kurar.
	 *
	 * @param array<string,mixed> $d Tam alan dizisi.
	 */
	private static function from_array( array $d ): self {
		return new self(
			(int) $d['durationDefault'],
			(int) $d['leadHours'],
			(int) $d['horizonDays'],
			(int) $d['bufferMin'],
			(int) $d['bankHoldHours'],
			(int) $d['cardHoldMin'],
			(bool) $d['reminderOn'],
			(int) $d['reminderHours'],
			(string) $d['policyText'],
			(int) $d['retentionMonths'],
			(bool) $d['deleteDataOnUninstall'],
			(bool) $d['selfServiceOn'],
			(bool) $d['selfCancelOn'],
			(int) $d['cancelCutoffHours'],
			(int) $d['rescheduleCutoffHours'],
			(int) $d['maxCustomerReschedules'],
			(bool) $d['calendarFeedOn'],
			(bool) $d['calendarFeedNames']
		);
	}

	/**
	 * Verilen alanları mevcut kurallara işleyip doğrular ve kaydeder.
	 *
	 * @param array<string,mixed> $in Değiştirilecek alanlar (camelCase); verilmeyenler korunur.
	 * @return self|\WP_Error
	 */
	public static function save( array $in ) {
		$cur             = self::defaults();
		$have            = get_option( self::OPTION, array() );
		$cur             = array_merge( $cur, is_array( $have ) ? $have : array() );
		$stored_duration = (int) $cur['durationDefault'];

		foreach ( self::defaults() as $key => $default ) {
			if ( ! array_key_exists( $key, $in ) ) {
				continue;
			}
			$cur[ $key ] = is_bool( $default )
				? filter_var( $in[ $key ], FILTER_VALIDATE_BOOLEAN )
				: ( is_int( $default ) ? self::to_int( $in[ $key ] ) : sanitize_textarea_field( (string) $in[ $key ] ) );
		}

		// Üst sınır yalnız süre bu istekte DEĞİŞİYORSA denetlenir: Çalışma saatleri ekranı tüm anahtarları (süre dahil) gönderir,
		// depoda kalmış eski büyük değer aynı değerle geri gelince başka kayıtları engellemez.
		if ( array_key_exists( 'durationDefault', $in ) && $cur['durationDefault'] !== $stored_duration && $cur['durationDefault'] > self::DURATION_MAX ) {
			return new \WP_Error(
				'mhmtemzilo_invalid_value',
				sprintf(
					/* translators: %d: maximum appointment length in minutes. */
					__( 'The appointment length must be at most %d minutes.', 'mhm-temzilo' ),
					self::DURATION_MAX
				)
			);
		}

		$error = self::validate( $cur );
		if ( $error ) {
			return $error;
		}

		$error = Options::write( self::OPTION, $cur );
		if ( $error ) {
			return $error;
		}
		do_action( 'mhmtemzilo_schedule_changed' );
		return self::from_array( $cur );
	}

	/**
	 * Sayısal olmayan girdiyi geçersiz (PHP_INT_MIN) yapar; böylece sınır denetimi reddeder.
	 *
	 * @param mixed $v Ham değer.
	 */
	private static function to_int( $v ): int {
		return is_numeric( $v ) ? (int) $v : PHP_INT_MIN;
	}

	/**
	 * Sınırları denetler.
	 *
	 * @param array<string,mixed> $d Tam alan dizisi.
	 * @return \WP_Error|null
	 */
	private static function validate( array $d ): ?\WP_Error {
		foreach ( array( 'durationDefault', 'bufferMin' ) as $key ) {
			if ( $d[ $key ] < 0 || 0 !== $d[ $key ] % self::STEP ) {
				// Her alanın iletisi tek çevrilebilir cümledir (alan adı cümleye yapıştırılmaz).
				$message = 'durationDefault' === $key
					/* translators: %d: step in minutes. */
					? __( 'The appointment length must be a multiple of %d minutes.', 'mhm-temzilo' )
					/* translators: %d: step in minutes. */
					: __( 'The buffer must be a multiple of %d minutes.', 'mhm-temzilo' );
				return new \WP_Error( 'mhmtemzilo_invalid_step', sprintf( $message, self::STEP ) );
			}
		}
		if ( $d['durationDefault'] < self::STEP ) {
			return new \WP_Error( 'mhmtemzilo_invalid_step', __( 'The appointment length must be at least 15 minutes.', 'mhm-temzilo' ) );
		}
		if ( $d['horizonDays'] < 1 || $d['horizonDays'] > 62 ) {
			return new \WP_Error( 'mhmtemzilo_invalid_value', __( 'The latest booking day must be between 1 and 62 days ahead.', 'mhm-temzilo' ) );
		}
		if ( $d['cardHoldMin'] < 15 ) {
			return new \WP_Error( 'mhmtemzilo_invalid_value', __( 'The card payment hold must be at least 15 minutes.', 'mhm-temzilo' ) );
		}
		if ( $d['leadHours'] < 0 || $d['bankHoldHours'] < 1 || $d['reminderHours'] < 1 || $d['retentionMonths'] < 1 || $d['retentionMonths'] > 120 ) {
			return new \WP_Error( 'mhmtemzilo_invalid_value', __( 'Hour and month values are out of range (data retention: 1 to 120 months).', 'mhm-temzilo' ) );
		}
		foreach ( array( 'cancelCutoffHours', 'rescheduleCutoffHours' ) as $key ) {
			if ( $d[ $key ] < 0 || $d[ $key ] > 720 ) {
				return new \WP_Error( 'mhmtemzilo_invalid_value', __( 'The customer cancel and reschedule deadlines must be between 0 and 720 hours.', 'mhm-temzilo' ) );
			}
		}
		if ( $d['maxCustomerReschedules'] < 0 || $d['maxCustomerReschedules'] > 10 ) {
			return new \WP_Error( 'mhmtemzilo_invalid_value', __( 'The number of customer reschedules must be between 0 and 10.', 'mhm-temzilo' ) );
		}
		return null;
	}
}
