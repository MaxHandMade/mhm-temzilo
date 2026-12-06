<?php
/**
 * Randevulu ürünün müşteriye soracağı sorular: tanım, okuma ve kayıt doğrulaması (1.3.0).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Product;

defined( 'ABSPATH' ) || exit;

/**
 * Meta `_mhmappt_questions` ebeveyn üründe JSON dizidir; varyasyon ebeveynin listesini kullanır.
 *
 * Okuma (`sanitize`) bozuk girdiyi sessizce atar ve istisna fırlatmaz; kayıt (`validateForSave`) aynı kuralları sıkı uygular
 * ve ilk ihlalde hata döner. İkisi de tek `normalize()` kuralından geçer, böylece geçerli bir kayıt okumada değişmez.
 */
final class Questions {

	public const META            = '_mhmappt_questions';
	public const MAX             = 10;
	public const MAX_TOTAL_CHARS = 8000;

	private const ID_MAX      = 40;
	private const LABEL_MAX   = 190;
	private const HELP_MAX    = 300;
	private const OPTION_MAX  = 100;
	private const OPTIONS_MIN = 2;
	private const OPTIONS_MAX = 20;
	private const TYPES       = array( 'text', 'textarea', 'select', 'checkbox' );
	/**
	 * Metin türlerinin `max` aralığı: tür => [varsayılan, üst sınır].
	 */
	private const TEXT_LIMITS = array(
		'text'     => array( 500, 1000 ),
		'textarea' => array( 1000, 2000 ),
	);

	/**
	 * Okuma: JSON metni ya da dizi alır, geçerli soruların temiz listesini verir (en çok 10; bozuk/yinelenen atılır).
	 *
	 * @param mixed $raw JSON metni veya dizi.
	 * @return list<array<string,mixed>>
	 */
	public static function sanitize( mixed $raw ): array {
		$items = self::toList( $raw );
		if ( null === $items ) {
			return array();
		}
		$out  = array();
		$seen = array();
		foreach ( $items as $entry ) {
			$q = self::normalize( $entry );
			if ( null === $q || isset( $seen[ $q['id'] ] ) ) {
				continue;
			}
			$seen[ $q['id'] ] = true;
			$out[]            = $q;
			if ( count( $out ) >= self::MAX ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Kayıt: listede tek bir ihlal varsa hata döner (sessiz atma yok). `max` toplamı 8000'i aşamaz.
	 *
	 * @param array<mixed> $items Çözülmüş (ham) liste.
	 * @return true|\WP_Error
	 */
	public static function validateForSave( array $items ): bool|\WP_Error { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- yöntem adları sözleşmeyle camelCase.
		if ( ! array_is_list( $items ) || count( $items ) > self::MAX ) {
			return new \WP_Error( 'mhmtemzilo_questions_count', __( 'Temzilo: a service can ask up to 10 questions. Nothing was saved.', 'mhm-temzilo' ) );
		}
		$seen  = array();
		$total = 0;
		foreach ( $items as $i => $entry ) {
			$q = self::normalize( $entry );
			if ( null === $q ) {
				return new \WP_Error(
					'mhmtemzilo_questions_invalid',
					sprintf(
						/* translators: %d: question number. */
						__( 'Temzilo: question %d is incomplete or too long. Nothing was saved.', 'mhm-temzilo' ),
						$i + 1
					)
				);
			}
			if ( isset( $seen[ $q['id'] ] ) ) {
				return new \WP_Error( 'mhmtemzilo_questions_duplicate', __( 'Temzilo: two questions share the same internal ID. Nothing was saved.', 'mhm-temzilo' ) );
			}
			$seen[ $q['id'] ] = true;
			$total           += (int) ( $q['max'] ?? 0 );
		}
		if ( $total > self::MAX_TOTAL_CHARS ) {
			return new \WP_Error(
				'mhmtemzilo_questions_total',
				sprintf(
					/* translators: 1: sum of the text limits, 2: the allowed total. */
					__( 'Temzilo: text limits add up to %1$s characters; keep the total at %2$s or less. Nothing was saved.', 'mhm-temzilo' ),
					number_format_i18n( $total ),
					number_format_i18n( self::MAX_TOTAL_CHARS )
				)
			);
		}
		return true;
	}

	/**
	 * Ürünün (ebeveynin) soru listesi; `mhmtemzilo_product_questions` süzgecinden sonra yeniden temizlenir.
	 *
	 * @param int $parent_id Ebeveyn ürün kimliği.
	 * @return list<array<string,mixed>>
	 */
	public static function forProduct( int $parent_id ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- yöntem adları sözleşmeyle camelCase.
		$items = self::sanitize( get_post_meta( $parent_id, self::META, true ) );
		/**
		 * Ürünün müşteriye soracağı soru listesini değiştirir. Çıktı yeniden temizlenir (en çok 10, geçersiz atılır).
		 *
		 * @since 1.3.0
		 *
		 * @param array<int,array<string,mixed>> $items      Soru listesi.
		 * @param int                            $productId Ebeveyn ürün kimliği.
		 */
		$filtered = apply_filters( 'mhmtemzilo_product_questions', $items, $parent_id );
		return self::sanitize( $filtered );
	}

	/**
	 * Meta'ya yazılacak JSON.
	 *
	 * @param array<int,array<string,mixed>> $items Temiz liste.
	 */
	public static function encode( array $items ): string {
		return (string) wp_json_encode( array_values( $items ), JSON_UNESCAPED_UNICODE );
	}

	/**
	 * JSON metnini ya da diziyi listeye çevirir; liste değilse null.
	 *
	 * @param mixed $raw Ham girdi.
	 * @return array<mixed>|null
	 */
	public static function toList( mixed $raw ): ?array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- yöntem adları sözleşmeyle camelCase.
		if ( is_string( $raw ) ) {
			$raw = '' === trim( $raw ) ? null : json_decode( $raw, true );
		}
		return is_array( $raw ) && array_is_list( $raw ) ? $raw : null;
	}

	/**
	 * Tek soruyu kurala göre temizler; geçersizse null.
	 *
	 * @param mixed $q Ham soru.
	 * @return array<string,mixed>|null
	 */
	private static function normalize( mixed $q ): ?array {
		if ( ! is_array( $q ) ) {
			return null;
		}
		$id    = isset( $q['id'] ) && is_string( $q['id'] ) ? sanitize_key( $q['id'] ) : '';
		$type  = isset( $q['type'] ) && is_string( $q['type'] ) ? $q['type'] : '';
		$label = isset( $q['label'] ) && is_string( $q['label'] ) ? sanitize_text_field( $q['label'] ) : '';
		$help  = isset( $q['help'] ) && is_string( $q['help'] ) ? sanitize_text_field( $q['help'] ) : '';
		if ( '' === $id || mb_strlen( $id ) > self::ID_MAX || ! in_array( $type, self::TYPES, true ) ) {
			return null;
		}
		if ( '' === $label || mb_strlen( $label ) > self::LABEL_MAX || mb_strlen( $help ) > self::HELP_MAX ) {
			return null;
		}
		$out = array(
			'id'       => $id,
			'type'     => $type,
			'label'    => $label,
			'required' => self::strictBool( $q['required'] ?? false ),
			'help'     => $help,
		);
		if ( isset( self::TEXT_LIMITS[ $type ] ) ) {
			list( $default, $ceiling ) = self::TEXT_LIMITS[ $type ];
			$max                       = $default;
			if ( isset( $q['max'] ) && '' !== $q['max'] ) {
				if ( ! is_int( $q['max'] ) && ! ( is_string( $q['max'] ) && ctype_digit( $q['max'] ) ) ) {
					return null;
				}
				$max = (int) $q['max'];
			}
			if ( $max < 1 || $max > $ceiling ) {
				return null;
			}
			$out['max'] = $max;
		} elseif ( 'select' === $type ) {
			$options = self::options( $q['options'] ?? null );
			if ( null === $options ) {
				return null;
			}
			$out['options'] = $options;
		}
		return $out;
	}

	/**
	 * Yalnız gerçek doğru değerler true sayılır ("false", "no", boş metin false'tur).
	 *
	 * @param mixed $v Ham değer.
	 */
	private static function strictBool( mixed $v ): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- yöntem adları sözleşmeyle camelCase.
		return true === $v || 1 === $v || '1' === $v;
	}

	/**
	 * Seçenekleri temizler: boşlar atılır, yinelenenler birleşir; 2–20 adet, her biri ≤ 100 karakter.
	 *
	 * @param mixed $raw Ham seçenekler.
	 * @return list<string>|null
	 */
	private static function options( mixed $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$out = array();
		foreach ( $raw as $o ) {
			if ( ! is_string( $o ) ) {
				return null;
			}
			$o = sanitize_text_field( $o );
			if ( '' === $o ) {
				continue;
			}
			if ( mb_strlen( $o ) > self::OPTION_MAX ) {
				return null;
			}
			$out[ $o ] = $o;
		}
		$out = array_values( $out );
		return count( $out ) >= self::OPTIONS_MIN && count( $out ) <= self::OPTIONS_MAX ? $out : null;
	}
}
