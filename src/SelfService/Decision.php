<?php
/**
 * Müşteri kendi kendine hizmet kararı: izin ya da gerekçeli ret.
 *
 * @package MhmTemzilo
 */

namespace MhmTemzilo\SelfService;

defined( 'ABSPATH' ) || exit;

/**
 * Değişmez karar nesnesi. `deadline` ilgili kesim anıdır (UTC).
 */
final class Decision {

	/**
	 * Yalnız `allow()`/`deny()` kurar.
	 *
	 * @param bool                    $allowed  İzin var mı.
	 * @param string                  $reason   Ret gerekçesi kodu; izinde boş.
	 * @param \DateTimeImmutable|null $deadline Kesim anı.
	 */
	private function __construct(
		public readonly bool $allowed,
		public readonly string $reason,
		public readonly ?\DateTimeImmutable $deadline
	) {}

	/**
	 * İzin.
	 *
	 * @param \DateTimeImmutable $deadline Kesim anı.
	 */
	public static function allow( \DateTimeImmutable $deadline ): self {
		return new self( true, '', $deadline );
	}

	/**
	 * Ret.
	 *
	 * @param string                  $reason   Gerekçe kodu.
	 * @param \DateTimeImmutable|null $deadline Kesim anı (varsa).
	 */
	public static function deny( string $reason, ?\DateTimeImmutable $deadline = null ): self {
		return new self( false, $reason, $deadline );
	}
}
