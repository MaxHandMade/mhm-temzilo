<?php
/**
 * Kanca izin listesi kapısı: koddaki her önekli `apply_filters(` / `do_action(` adı bin/hook-allowlist.txt'te olmalı.
 *
 *   php bin/check-hook-allowlist.php <dizin> [--allowlist=<dosya>]   0 temiz · 1 bulgu · 2 kurulamadı
 *   php bin/check-hook-allowlist.php --print-prefix                  kod önekini yazar (testler için)
 *
 * Liste satırı: `ad<TAB>tür<TAB>ölçüt`; ad ÖNEKSİZ yazılır, tür filter|action. Ölçüt:
 *   ayar:<ekran alanı>  nötr:<gerekçe>  silinecek:<görev> (izinli ama bildirim yazar).
 * Önekle başlamayan kancalar (çekirdek/WC) kapı dışıdır.
 * Dinamik ad (`do_action( $hook`) yalnız aynı dosyada `self::$pending[] = array( '<ad>'` yazımı varsa kabul edilir;
 * o adlar toplanıp listeye karşı sınanır. Başka dinamik kaynak = çıkış 1 (kapı göremediği yolu sessizce geçmez).
 *
 * @package MhmTemzilo
 */

declare( strict_types=1 );

// TEK KAYNAK: kodun kanca öneki. Ad değişince yalnız bu satır değişir.
define( 'HOOK_PREFIX', 'mhmtemzilo_' );

if ( in_array( '--print-prefix', $argv, true ) ) {
	echo HOOK_PREFIX . "\n";
	exit( 0 );
}

$dir       = '';
$allowlist = __DIR__ . '/hook-allowlist.txt';
foreach ( array_slice( $argv, 1 ) as $a ) {
	if ( 0 === strpos( $a, '--allowlist=' ) ) {
		$allowlist = substr( $a, 12 );
	} elseif ( '' === $dir ) {
		$dir = $a;
	}
}
if ( '' === $dir || ! is_dir( $dir ) || ! is_file( $allowlist ) ) {
	fwrite( STDERR, "check-hook-allowlist KURULAMADI -- kullanim: <dizin> [--allowlist=<dosya>]; dizin ve liste olmali.\n" );
	exit( 2 );
}

// Listeyi oku.
$allowed = array(); // 'ad|tür' => ölçüt.
foreach ( (array) file( $allowlist, FILE_IGNORE_NEW_LINES ) as $i => $line ) {
	if ( '' === trim( $line ) || '#' === ltrim( $line )[0] ) {
		continue;
	}
	$cols = explode( "\t", $line );
	if ( 3 !== count( $cols ) || ! in_array( $cols[1], array( 'filter', 'action' ), true ) || 1 !== preg_match( '/^(ayar|nötr|silinecek):\S/u', $cols[2] ) ) {
		fwrite( STDERR, 'check-hook-allowlist KURULAMADI -- liste satiri ' . ( $i + 1 ) . " gecersiz (ad<TAB>filter|action<TAB>ayar:|nötr:|silinecek:...).\n" );
		exit( 2 );
	}
	$allowed[ $cols[0] . '|' . $cols[1] ] = $cols[2];
}

$problems = array();
$notices  = array();

/**
 * @param array<string,string> $allowed  Liste.
 * @param list<string>         $problems Sorunlar.
 * @param list<string>         $notices  Bildirimler.
 */
function hook_check( string $full, string $type, string $where, array $allowed, array &$problems, array &$notices ): void {
	if ( 0 !== strpos( $full, HOOK_PREFIX ) ) {
		return; // çekirdek/WC kancası: kapı dışı.
	}
	$short = substr( $full, strlen( HOOK_PREFIX ) );
	$key   = $short . '|' . $type;
	if ( ! isset( $allowed[ $key ] ) ) {
		$problems[] = "{$where} listede olmayan {$type}: {$short}";
		return;
	}
	if ( 0 === strpos( $allowed[ $key ], 'silinecek:' ) ) {
		$notices[ $key ] = "bildirim: {$short} ({$type}) silinecek kanca olarak izinli -- {$allowed[ $key ]}";
	}
}

/**
 * Kaynaktan yorumları çıkarır (satır sayısını korur): çok satırlı çağrılar ve yorumdaki sahte eşleşmeler için.
 */
function hook_strip_comments( string $code ): string {
	$out = '';
	foreach ( token_get_all( $code ) as $tok ) {
		if ( is_array( $tok ) ) {
			if ( T_COMMENT === $tok[0] || T_DOC_COMMENT === $tok[0] ) {
				$out .= str_repeat( "\n", substr_count( $tok[1], "\n" ) );
			} else {
				$out .= $tok[1];
			}
		} else {
			$out .= $tok;
		}
	}
	return $out;
}

function hook_line( string $text, int $offset ): int {
	return 1 + substr_count( substr( $text, 0, $offset ), "\n" );
}

$seen = 0; // önekli kanca sayısı (bayat HOOK_PREFIX koruması).
$root = rtrim( str_replace( chr( 92 ), '/', (string) realpath( $dir ) ), '/' );
$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $f ) {
	$p = str_replace( chr( 92 ), '/', $f->getPathname() );
	if ( 'php' !== strtolower( pathinfo( $p, PATHINFO_EXTENSION ) ) ) {
		continue;
	}
	$rel  = ltrim( substr( $p, strlen( $root ) ), '/' );
	$text = hook_strip_comments( (string) file_get_contents( $p ) );

	$dynamic = array();
	preg_match_all( '/\b(apply_filters|do_action)\s*\(/', $text, $calls, PREG_OFFSET_CAPTURE );
	preg_match_all( '/\b(apply_filters|do_action)\s*\(\s*([\'"])([^\'"]+)\2\s*[,)]/', $text, $lits, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	$lit_at  = array();
	foreach ( $lits as $m ) {
		$lit_at[ $m[0][1] ] = true;
		$type               = 'apply_filters' === $m[1][0] ? 'filter' : 'action';
		$where              = $rel . ':' . hook_line( $text, $m[0][1] );
		if ( 0 === strpos( $m[3][0], HOOK_PREFIX ) ) {
			++$seen;
		}
		hook_check( $m[3][0], $type, $where, $allowed, $problems, $notices );
	}
	foreach ( $calls[0] as $i => $c ) {
		if ( isset( $lit_at[ $c[1] ] ) ) {
			continue;
		}
		$where = $rel . ':' . hook_line( $text, $c[1] );
		if ( 'do_action' === $calls[1][ $i ][0] && 1 === preg_match( '/\G\s*\$\w+\s*[,)]/', substr( $text, $c[1] + strlen( $c[0] ), 80 ) ) ) {
			$dynamic[] = $where;
		} else {
			$problems[] = "{$where} dinamik/okunamayan kanca adi ({$calls[1][ $i ][0]})";
		}
	}

	if ( array() !== $dynamic ) {
		$pushes = preg_match_all( '/\$pending\s*\[\s*\]\s*=/', $text );
		$names  = preg_match_all( '/\$pending\s*\[\s*\]\s*=\s*(?:array\s*\(|\[)\s*([\'"])([^\'"]+)\1/', $text, $pm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		if ( 0 === $pushes ) {
			foreach ( $dynamic as $w ) {
				$problems[] = "{$w} dinamik kanca adi, kaynagi bilinmiyor (dosyada \$pending[] yazimi yok)";
			}
		} elseif ( $names < $pushes ) {
			$problems[] = "{$rel} dinamik kanca var; \$pending[] yazimlarinin " . ( $pushes - $names ) . ' tanesi okunamayan biçimde (ad degisken/dizi literal degil)';
		}
		foreach ( $pm as $m ) {
			if ( 0 === strpos( $m[2][0], HOOK_PREFIX ) ) {
				++$seen;
			}
			hook_check( $m[2][0], 'action', $rel . ':' . hook_line( $text, $m[0][1] ), $allowed, $problems, $notices );
		}
	}
}

if ( 0 === $seen ) {
	$problems[] = 'taranan agacta HOOK_PREFIX (' . HOOK_PREFIX . ') ile baslayan hic kanca yok -- HOOK_PREFIX bayat mi?';
}

foreach ( $notices as $msg ) {
	echo $msg . "\n";
}
if ( array() !== $problems ) {
	fwrite( STDERR, "check-hook-allowlist FAILED:\n" . implode( "\n", array_unique( $problems ) ) . "\n" );
	exit( 1 );
}
echo "check-hook-allowlist: temiz\n";
