<?php
/**
 * Siparişe bağlı, kısa ömürlü HMAC belirteci: misafirin ikinci etkeni (spec §3.2.6).
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\SelfService;

use MhmTemzilo\Reservation\ReservationRepository;
use MhmTemzilo\Support\Clock;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Reservation alanları sözleşmeyle camelCase.

/**
 * Hiçbir yerde saklanmaz; sipariş anahtarı + siparişin tüm satırlarının `sequence` parmak izine bağlıdır,
 * bu yüzden bir eylem (sequence artışı) ya da satır ekleme/silme eski belirteci düşürür.
 */
final class Token {

	public const TTL = 1800;

	private const PREFIX = 'mhmappt-manage|';

	/**
	 * Belirteç üretir.
	 *
	 * @param \WC_Order $o Sipariş.
	 */
	public static function issue( \WC_Order $o ): string {
		$exp = Clock::now()->getTimestamp() + self::TTL;
		$msg = $o->get_id() . '.' . $exp;
		return self::encode( $msg . '.' . self::sign( $msg, $o ) );
	}

	/**
	 * Belirteci doğrular; her hatada false (asla fırlatmaz).
	 *
	 * @param string    $auth Belirteç.
	 * @param \WC_Order $o    Sipariş.
	 */
	public static function verify( string $auth, \WC_Order $o ): bool {
		$p = self::parse( $auth );
		if ( null === $p || $p['order_id'] !== $o->get_id() || $p['exp'] < Clock::now()->getTimestamp() ) {
			return false;
		}
		return hash_equals( self::sign( $p['order_id'] . '.' . $p['exp'], $o ), $p['sig'] );
	}

	/**
	 * Yalnız ayrıştırır, imzayı DOĞRULAMAZ; yetki için kullanılmaz.
	 *
	 * @param string $auth Belirteç.
	 */
	public static function orderIdOf( string $auth ): ?int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- sözleşme adı (spec §3.2).
		$p = self::parse( $auth );
		return null === $p ? null : $p['order_id'];
	}

	/**
	 * Siparişin TÜM satırları (her durum), kimliğe göre artan `id:sequence` virgüllü dizgesi.
	 *
	 * @param int $orderId Sipariş.
	 */
	public static function fingerprint( int $orderId ): string {
		$rows = ReservationRepository::forOrder( $orderId );
		usort( $rows, static fn( $a, $b ): int => $a->id <=> $b->id );
		return implode( ',', array_map( static fn( $r ): string => $r->id . ':' . $r->sequence, $rows ) );
	}

	/**
	 * İmza.
	 *
	 * @param string    $msg `{order_id}.{exp}`.
	 * @param \WC_Order $o   Sipariş.
	 */
	private static function sign( string $msg, \WC_Order $o ): string {
		return hash_hmac( 'sha256', self::PREFIX . $msg . '|' . self::fingerprint( $o->get_id() ) . '|' . $o->get_order_key(), wp_salt( 'auth' ) );
	}

	/**
	 * Katı biçim ayrıştırması.
	 *
	 * @param string $auth Belirteç.
	 * @return array{order_id:int,exp:int,sig:string}|null
	 */
	private static function parse( string $auth ): ?array {
		if ( '' === $auth || ! preg_match( '/^[A-Za-z0-9_-]+\z/', $auth ) ) {
			return null;
		}
		$raw = base64_decode( strtr( $auth, '-_', '+/' ), true );  // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- URL güvenli taşıma.
		if ( false === $raw ) {
			return null;
		}
		$parts = explode( '.', $raw );
		if ( 3 !== count( $parts ) || ! preg_match( '/^[1-9]\d{0,17}\z/', $parts[0] ) || ! preg_match( '/^[1-9]\d{0,17}\z/', $parts[1] ) || ! preg_match( '/^[0-9a-f]{64}\z/', $parts[2] ) ) {
			return null;
		}
		// Tek geçerli kodlama: yeniden kodlanmış belirteç girdiyle birebir aynı olmalı (artık bit / dolgu varyantı yok).
		if ( self::encode( $raw ) !== $auth ) {
			return null;
		}
		return array(
			'order_id' => (int) $parts[0],
			'exp'      => (int) $parts[1],
			'sig'      => $parts[2],
		);
	}

	/**
	 * Base64url (`+/` → `-_`, dolgu yok).
	 *
	 * @param string $raw Ham dizge.
	 */
	private static function encode( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- kod gizleme değil, URL güvenli taşıma.
	}
}
