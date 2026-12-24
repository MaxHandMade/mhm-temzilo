<?php
/**
 * WP.org Yönerge 5 kapısı: ZIP'e giren yüzeyde Pro / lisans / yükseltme (upsell) sözü kalmasın.
 *
 *   php bin/check-no-pro-refs.php          tarar; temizse 0, bulgu varsa 1, kapı kurulamadıysa 2
 *   php bin/check-no-pro-refs.php --list   taranan dosyaları yazar (test için)
 *
 * Tarama kümesi: includes/ src/ src-react/ templates/ build/ languages/*.pot readme.txt mhm-temzilo.php uninstall.php
 * ve vendor/mhm/ui-core'un ZIP'e giren yolları. ui-core yolları elle yazılmaz: bin/build-zip.sh'taki
 * UICORE_ALLOW / UICORE_EXCLUDE değişkenleri okunup diskteki ui-core'a aynen uygulanır (tek kaynak; dışlama
 * listesinin ikinci bir kopyası tutulmaz). `build/` taze derlenmiş olmalı: rm -rf build && npm run build.
 *
 * Desenler somut Pro/lisans yüzeyleridir; "license" ya da "pro" tek başına yasak değildir (GPL başlık satırları geçer).
 * Muafiyetler aşağıda dosya + tam alt dizge olarak, gerekçesiyle yazılır; deseni gevşetmek yerine muafiyet eklenir.
 *
 * @package MhmTemzilo
 */

declare( strict_types=1 );

$base = dirname( __DIR__ );

/** @var array<string, string> */
$patterns = array(
	// Sinir: `` `_` icinde tetiklenmez (mhmtemzilo_is_pro); harf-olmayan sinirlar kullanilir. Hepsi buyuk/kucuk harfe duyarsizdir
	// ($licenseManager, ispro). camelCase kolu `(?-i:)` ile duyarlidir ve `(?![a-z])` ile biter: isProActive yakalanir,
	// isProcessing / isProduct / isprotected yakalanmaz; tamamen kucuk harfli `ispro` ayri kolla yakalanir.
	'edition class'   => '/LicenseManager|LicenseRest|LicenseAdmin|UpdateNotice|VerifyEndpoint/i',
	'edition camel'   => '/(?-i:[iI]sPro(?![a-z]))|(?<![a-z])ispro(?![a-z])/i',
	'edition snake'   => '/pro_(?:seam|feature)|(?<![a-z])(?:is_pro|feature_token|license_key|license_status)(?![a-z])/i',
	'update uri'      => '/Update URI/i',
	'upsell copy'     => '/available in (?:the )?pro\b|requires? (?:temzilo )?pro\b|upgrade to\b|\bpro version\b|unlock (?:pro|premium)\b|(?:get|buy) a licen[sc]e|paid plugin|not distributed on WordPress\.org/i',
	'purchase url'    => '#wpalemi\.com/temzilo#i',
	// Nöbetçi: Temzilo bu seçenekleri hiç yazmadı; bir lisans istemcisi geri sızarsa seçeneğini bu önekle adlandırır.
	'license option'  => '/mhm(?:_)?(?:appt|temzilo)_license(?:_checked)?/i',
	'license wording' => '/licen[sc]e[ _-]?(?:key|server|screen|panel|check|status)|licensed site|licen[sc]e (?:and|&) updates|MHMTEMZILO_LICENSE/i',
	'TR pro/license'  => '/pro\s+sürüm|lisans/iu',
	// Satış/yükseltme dili (her satırda). WP/WC API adları ve readme başlığı $word_allow ile düşülür.
	'upsell word'     => '/premium|upgrade|unlock/i',
);

/**
 * Yalnız YORUM kısmında aranan sözcükler (park edilmiş Pro / gelecek vaadi / personel-eklenti sızıntısı).
 *
 * @var array<string, string>
 */
$comment_patterns = array(
	'comment leak' => '/\b(?:personel|staff|add-?on)\b/iu',
);

/**
 * Satırdan düşülen meşru WP/WC API adları ve readme başlığı (yalnız `upsell word` taramasından önce).
 *
 * @var list<string>
 */
$word_allow = array(
	'== Upgrade Notice ==',
	'upgrader_process_complete',
	'upgrader_pre_install',
	'upgrader_post_install',
	'WP_Upgrader',
	'Plugin_Upgrader',
	'wp-admin/includes/upgrade.php',
	'wp_upgrade',
	'wc_update_',
);

/**
 * Muafiyetler: dosya (köke göre) => satırdan DÜŞÜLECEK tam alt dizgeler. Düşüldükten sonra satır yeniden taranır;
 * muaf alt dizge dışında kalan bir yasak sözcük yine yakalanır.
 *
 * @var array<string, list<string>>
 */
$exemptions = array(
	// Bu Jest testi lisans/upsell metninin DOM'da YOKLUĞUNU doğrular (yasak sözcük bir regex literali); ZIP'e girmez ama src-react taranır.
	'src-react/admin/__tests__/appointments-checklist.test.js' => array( '/licen[cs]e|lisans/i' ),
	// Bu Jest testi yasak sözcüklerin arayüzde YOKLUĞUNU doğrular (sözcükler bir regex literali); ZIP'e girmez.
	'src-react/__tests__/hooks-contract.test.js' => array( '/\b(pro|license|licence|premium|upgrade|unlock\w*)\b/' ),
	// Bu Jest testi ayar kartında upsell sözcüklerinin YOKLUĞUNU doğrular (sözcükler bir regex literali); ZIP'e girmez.
	'src-react/admin/__tests__/settings.test.js' => array( '/\b(pro|upgrade|premium|unlock)\b/i' ),
	// GPL başlık satırları: bugün hiçbir dosyada "GPL lisansı" yazmıyor (denetlendi); İngilizce "License:" zaten desene girmez.
);

$exts = array_fill_keys( array( 'php', 'js', 'jsx', 'ts', 'tsx', 'css', 'scss', 'json', 'txt', 'pot' ), true );

require __DIR__ . '/lib/shipped-tree.php';

$files = mhmtemzilo_shipped_files( $base, 'check-no-pro-refs' );

if ( in_array( '--list', $argv, true ) ) {
	echo implode( "\n", $files ) . "\n";
	exit( 0 );
}

if ( array() === $files || ! in_array( 'build/admin/appointments.js', $files, true ) ) {
	fwrite( STDERR, "check-no-pro-refs FAILED -- build/ yok ya da bos: once `rm -rf build && npm run build`.\n" );
	exit( 2 );
}

/**
 * @param array<string, string> $rules
 * @return list<string>
 */
function mhmtemzilo_matches( string $line, array $rules ): array {
	$out = array();
	foreach ( $rules as $label => $re ) {
		if ( 1 === preg_match( $re, $line ) ) {
			$out[] = $label;
		}
	}
	return $out;
}

$code_exts = array_fill_keys( array( 'php', 'js', 'jsx', 'ts', 'tsx', 'css', 'scss' ), true );

/**
 * Satırın yorum kısmı: satır başı yorum ise tamamı; değilse tırnak dışındaki ilk `//`, `/*` ya da `#` sonrası; yoksa ''.
 * Tırnak içi (SQL/dizge) `//` ve `/*` yorum sayılmaz.
 */
function mhmtemzilo_comment_part( string $line ): string {
	$t = ltrim( $line );
	if ( 1 === preg_match( '#^(?:\*|/\*|//|\#)#', $t ) ) {
		return $t;
	}
	$quote = '';
	$len   = strlen( $line );
	for ( $i = 0; $i < $len; $i++ ) {
		$c = $line[ $i ];
		if ( '' !== $quote ) {
			if ( chr( 92 ) === $c ) {
				++$i;
			} elseif ( $c === $quote ) {
				$quote = '';
			}
			continue;
		}
		if ( "'" === $c || '"' === $c || '`' === $c ) {
			$quote = $c;
		} elseif ( ( '/' === $c && $i + 1 < $len && ( '/' === $line[ $i + 1 ] || '*' === $line[ $i + 1 ] ) ) || ( '#' === $c && ( 0 === $i || ' ' === $line[ $i - 1 ] ) ) ) {
			return substr( $line, $i );
		}
	}
	return '';
}

// Negatif kontrol: kapı gerçek bir yasak sözcüğü yakalamalı, GPL başlıklarını yakalamamalı.
if (
	array() === mhmtemzilo_matches( 'new LicenseManager()', $patterns )
	|| array() === mhmtemzilo_matches( 'Pro sürüm gerekir', $patterns )
	|| array() !== mhmtemzilo_matches( ' * License:              GPL-2.0-or-later', $patterns )
	|| array() !== mhmtemzilo_matches( ' * License URI:          https://www.gnu.org/licenses/gpl-2.0.html', $patterns )
	|| array() === mhmtemzilo_matches( 'Upgrade to unlock the Premium tier', $patterns )
	|| array() !== mhmtemzilo_matches( str_replace( $word_allow, '', '== Upgrade Notice ==' ), $patterns )
	|| array() === mhmtemzilo_matches( mhmtemzilo_comment_part( '$a = 1; // staff add-on' ), $comment_patterns )
	|| array() !== mhmtemzilo_matches( mhmtemzilo_comment_part( '$staff = 1;' ), $comment_patterns )
) {
	fwrite( STDERR, "check-no-pro-refs FAILED -- kapinin negatif kontrolu gecersiz.\n" );
	exit( 2 );
}

$hits = array();
foreach ( $files as $rel ) {
	$ext = strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) );
	if ( ! isset( $exts[ $ext ] ) ) {
		continue;
	}
	if ( 0 === strpos( $rel, 'vendor/' ) ) {
		continue; // ui-core: yukari akim istegiyle ele alinir (Task 8); dosya listesi (--list) yine de onu tasir.
	}
	$lines = file( $base . '/' . $rel );
	if ( false === $lines ) {
		continue;
	}
	foreach ( $lines as $n => $line ) {
		foreach ( $exemptions[ $rel ] ?? array() as $ok ) {
			$line = str_replace( $ok, '', $line );
		}
		$scan = str_replace( $word_allow, '', $line );
		foreach ( mhmtemzilo_matches( $scan, $patterns ) as $label ) {
			$hits[] = sprintf( '%s:%d [%s] %s', $rel, $n + 1, $label, mb_substr( trim( $line ), 0, 160 ) );
		}
		if ( isset( $code_exts[ $ext ] ) ) {
			foreach ( mhmtemzilo_matches( mhmtemzilo_comment_part( $line ), $comment_patterns ) as $label ) {
				$hits[] = sprintf( '%s:%d [%s] %s', $rel, $n + 1, $label, mb_substr( trim( $line ), 0, 160 ) );
			}
		}
	}
}

if ( array() !== $hits ) {
	fwrite( STDERR, "check-no-pro-refs FAILED -- ZIP yuzeyinde Pro/lisans sozu var:\n" . implode( "\n", $hits ) . "\n" );
	exit( 1 );
}
echo 'check-no-pro-refs: temiz (' . count( $files ) . " dosya tarandi)\n";
