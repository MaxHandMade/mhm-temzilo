<?php
/**
 * Randevu sorularının cevapları: doğrulama ve anlık kopya (spec §3.3.2, §3.3.3 adım 4).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\Checkout;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MhmTemzilo\Product\BookableProduct;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- BookableProduct alanları sözleşmeyle camelCase.

/**
 * İstek `{ id: değer }` nesnesidir (Store API şeması değerleri dizge ya da boolean yapar). Çıktı ürünün soru sırasıyla
 * `list<{id,label,type,value}>`: etiket kopyalanır, bilinmeyen kimlik atılır, boş isteğe bağlı cevap yazılmaz.
 * Hiçbir değer kırpılmaz; sınırı aşan istek 400 alır.
 */
final class AnswerValidator {

	/** Kopyanın JSON_UNESCAPED_UNICODE ile ölçülen üst sınırı (HPOS `wc_orders_meta.meta_value` TEXT). */
	public const MAX_BYTES = 65535;

	/**
	 * Cevapları doğrular ve anlık kopyayı kurar.
	 *
	 * @param BookableProduct             $bp  Ürün görünümü (soruları ebeveynin listesi).
	 * @param array<array-key,mixed>|null $raw İstekteki `answers` (null = gönderilmedi).
	 * @return list<array{id:string,label:string,type:string,value:string|bool}>
	 * @throws RouteException 400 mhmtemzilo_answer_required | mhmtemzilo_answer_invalid | mhmtemzilo_answer_too_long |
	 *                        mhmtemzilo_answers_too_long | süzgeçten gelen kod.
	 */
	public static function validate( BookableProduct $bp, ?array $raw ): array {
		$raw      = $raw ?? array();
		$snapshot = array();
		foreach ( $bp->questions as $q ) {
			$id    = (string) $q['id'];
			$label = (string) $q['label'];
			$type  = (string) $q['type'];
			$value = self::value( $q, $raw[ $id ] ?? null );
			if ( null === $value ) {
				if ( ! empty( $q['required'] ) ) {
					throw self::fail(
						'mhmtemzilo_answer_required',
						/* translators: %s: question label. */
						esc_html( sprintf( __( 'Please answer: %s', 'mhm-temzilo' ), $label ) ),
						esc_html( $id )
					);
				}
				continue;
			}
			$snapshot[] = array(
				'id'    => $id,
				'label' => $label,
				'type'  => $type,
				'value' => $value,
			);
		}

		/**
		 * Ek cevap doğrulaması. Yalnız hata döndürebilir; kopyayı değiştiremez. `\WP_Error` dönerse ödeme 400 ile durur
		 * (kod ve ileti hatadan alınır).
		 *
		 * @since 1.3.0
		 *
		 * @param \WP_Error|null   $error    Önceki hata (varsayılan null).
		 * @param array            $snapshot Doğrulanmış kopya: list<{id,label,type,value}>.
		 * @param BookableProduct  $bp       Ürün görünümü.
		 */
		$error = apply_filters( 'mhmtemzilo_validate_answers', null, $snapshot, $bp );
		if ( $error instanceof \WP_Error && $error->has_errors() ) {
			$code = (string) $error->get_error_code();
			throw self::fail(
				'' === $code ? 'mhmtemzilo_answer_invalid' : esc_html( $code ),
				esc_html( '' === $error->get_error_message() ? __( 'Please check your answers.', 'mhm-temzilo' ) : $error->get_error_message() )
			);
		}

		if ( strlen( self::encode( $snapshot ) ) > self::MAX_BYTES ) {
			throw self::fail( 'mhmtemzilo_answers_too_long', esc_html__( 'Your answers are too long. Please shorten them and try again.', 'mhm-temzilo' ) );
		}
		return $snapshot;
	}

	/**
	 * Kopyanın saklama biçimi (sipariş metası ve `answers` sütunu aynı bayrakla).
	 *
	 * @param array<array-key,mixed> $snapshot Kopya.
	 * @throws RouteException 400 mhmtemzilo_answer_invalid (kodlama başarısız: '' yazılmaz).
	 */
	public static function encode( array $snapshot ): string {
		$json = wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) || '' === $json ) {
			throw self::fail( 'mhmtemzilo_answer_invalid', esc_html__( 'Please check your answers.', 'mhm-temzilo' ) );
		}
		return $json;
	}

	/**
	 * Tek cevabın temiz değeri; boşsa null (zorunluluğu çağıran denetler).
	 *
	 * @param array<string,mixed> $q   Soru.
	 * @param mixed               $raw Ham değer.
	 * @return string|bool|null
	 * @throws RouteException 400 mhmtemzilo_answer_invalid | mhmtemzilo_answer_too_long.
	 */
	private static function value( array $q, mixed $raw ): string|bool|null {
		$id    = (string) $q['id'];
		$label = (string) $q['label'];
		if ( null === $raw ) {
			return null;
		}
		/* translators: %s: question label. */
		$invalid = esc_html( sprintf( __( 'Please choose a valid answer for: %s', 'mhm-temzilo' ), $label ) );
		if ( 'checkbox' === $q['type'] ) {
			if ( ! is_bool( $raw ) ) {
				throw self::fail( 'mhmtemzilo_answer_invalid', $invalid, esc_html( $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $invalid yukarıda esc_html'li.
			}
			// Zorunlu checkbox "işaretli olmalı" demektir; işaretsiz isteğe bağlı cevap "hayır" olarak yazılır.
			return $raw || empty( $q['required'] ) ? $raw : null;
		}
		if ( ! is_string( $raw ) ) {
			throw self::fail( 'mhmtemzilo_answer_invalid', $invalid, esc_html( $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $invalid yukarıda esc_html'li.
		}
		if ( 'select' === $q['type'] ) {
			if ( '' === $raw ) {
				return null;
			}
			if ( ! in_array( $raw, (array) ( $q['options'] ?? array() ), true ) ) {
				throw self::fail( 'mhmtemzilo_answer_invalid', $invalid, esc_html( $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $invalid yukarıda esc_html'li.
			}
			return $raw;
		}
		// Uzunluk müşterinin yazdığı metinle ölçülür (istemci doğrulamasıyla aynı); asla kırpılmaz.
		$max = (int) ( $q['max'] ?? 0 );
		if ( $max > 0 && mb_strlen( $raw ) > $max ) {
			throw self::fail(
				'mhmtemzilo_answer_too_long',
				/* translators: 1: question label, 2: maximum number of characters. */
				esc_html( sprintf( __( 'Your answer to "%1$s" is too long (up to %2$d characters).', 'mhm-temzilo' ), $label, $max ) ),
				esc_html( $id )
			);
		}
		// `sanitize_textarea_field` etiketleri ve NUL'u atar ama diğer denetim karakterlerini (BEL, ESC…) bırakır:
		// satır sonu ve sekme dışındakiler ayrıca atılır (CR de; satır sonu `\n` kalır).
		$clean = trim( (string) preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]/u', '', sanitize_textarea_field( $raw ) ) );
		return '' === $clean ? null : $clean;
	}

	/**
	 * 400 (soruya bağlıysa `data.field` ile).
	 *
	 * @param string      $code    Hata kodu.
	 * @param string      $message İleti (çağıran esc_html'ler: OrderPayGuard bunu wc_add_notice ile basar).
	 * @param string|null $field   Soru kimliği (null = tüm kopya).
	 */
	private static function fail( string $code, string $message, ?string $field = null ): RouteException {
		return new RouteException( $code, $message, 400, null === $field ? array() : array( 'field' => $field ) );
	}
}
